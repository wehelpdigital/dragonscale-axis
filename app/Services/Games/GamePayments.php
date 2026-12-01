<?php

namespace App\Services\Games;

use App\Models\GamePayment;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The web checkout (Games > Website > Payments): a purchase in a web game,
 * paid on the studio website, checked here, and granted by the game server.
 *
 *   1. The game opens an order and sends the player to the website's
 *      /pay/{token}. The website asks open(): the order is read from the game
 *      server (its price, never the website's), and the payment row is made.
 *
 *   GCash (pesos, plus the AI fee: GamesSiteSettings::gcashFee)
 *   2. The buyer sends money to the GCash account and uploads the receipt,
 *      its reference number and the number that sent it: submitGcash()
 *      keeps them and marks the payment "checking".
 *   3. check() has the AI read the receipt and the code judge it
 *      (GamesReceiptCheck). Every check passed and auto-approve on: approved.
 *      Otherwise it waits for a person (review), who approves or rejects.
 *
 *   PayPal (USD or PHP, no fee: PayPal confirms the money itself)
 *   2. startPaypal() creates a PayPal order for the payment's price and hands
 *      the website PayPal's page; the buyer approves it there.
 *   3. They come back and capturePaypal() checks the order is this payment's
 *      (custom_id), takes the money, and approves when PayPal says completed
 *      for the right amount. A buyer who never comes back is caught up by
 *      sweep(); PayPal holding the money (pending) waits in "checking".
 *
 *   4. approve() tells the game server to complete the order and grant the
 *      item (fulfill()). Only then is the payment "paid". A game server that
 *      can't be reached is tried again by sweep().
 *
 * Nothing the buyer sends decides anything: a token from the address bar only
 * finds the payment; the price, the item and the player come from the game.
 */
class GamePayments
{
    public const GAME = 'salpakan';

    public function __construct(private SalpakanApiClient $game, private GamesReceiptCheck $receipts, private GamesPaypal $paypal) {}

    /**
     * The payment for a checkout link, made from the game's order the first
     * time. Expired links and orders the game no longer sells are refused.
     *
     * @throws GamePaymentException
     */
    public function open(string $token, ?string $ip = null): GamePayment
    {
        if (! preg_match('/^[A-Za-z0-9]{20,64}$/', $token)) {
            throw new GamePaymentException('That payment link is not right. Open the shop in the game and try again.', 404);
        }

        $existing = GamePayment::active()->where('checkoutToken', $token)->first();
        if ($existing) {
            return $this->expireIfDue($existing);
        }

        try {
            $order = $this->game->checkout($token);
        } catch (SalpakanApiException $e) {
            if ($e->status === 404) {
                throw new GamePaymentException('That payment link was not found. Open the shop in the game and buy it again.', 404);
            }
            report($e);

            throw new GamePaymentException('The game could not be reached just now. Please try again in a moment.', 503);
        }

        $completed = ($order['status'] ?? '') === 'completed';
        if (! $completed && ! ($order['payable'] ?? false)) {
            throw new GamePaymentException('This payment link has run out. Open the shop in the game and buy it again.', 410);
        }

        $cents = (int) ($order['price_cents'] ?? 0);
        $price = (float) ($order['price_php'] ?? 0) ?: (float) ceil($cents / 100 * (float) config('games.salpakan.usd_to_php_rate', 58));
        $fee = GamesSiteSettings::gcashFee();

        try {
            return GamePayment::create([
                'gameKey' => self::GAME,
                'checkoutToken' => $token,
                'orderId' => $order['order_id'] ?? null,
                'playerId' => $order['player_id'] ?? null,
                'username' => mb_substr((string) ($order['username'] ?? ''), 0, 100) ?: null,
                'email' => mb_substr((string) ($order['email'] ?? ''), 0, 255) ?: null,
                'itemName' => mb_substr((string) ($order['item_name'] ?? 'Item'), 0, 160),
                'itemCategory' => $order['item_category'] ?? null,
                'itemSlug' => $order['item_slug'] ?? null,
                'priceUsdCents' => $cents,
                'pricePhp' => $price,
                'feePhp' => $fee,
                'totalPhp' => $price + $fee,
                'method' => 'gcash',
                'status' => $completed ? GamePayment::PAID : GamePayment::AWAITING,
                'fulfilledAt' => $completed ? now() : null,
                'buyerIp' => $ip,
                'expiresAt' => isset($order['expires_at']) ? \Carbon\Carbon::parse($order['expires_at']) : now()->addHours(48),
            ]);
        } catch (QueryException $e) {
            // The same link opened twice at once: the other request made it.
            return GamePayment::where('checkoutToken', $token)->firstOrFail();
        }
    }

    /**
     * The buyer's GCash receipt: kept on the public disk under a random name
     * (shown to admins only through Games > Website > Payments), then checked.
     * With it, the reference number they typed and the number (and name) that
     * sent the money, so a person can find it in the GCash wallet.
     *
     * @throws GamePaymentException
     */
    public function submitGcash(GamePayment $payment, UploadedFile $file, ?string $reference, ?string $ip = null, ?string $senderNumber = null, ?string $senderName = null): GamePayment
    {
        $payment = $this->expireIfDue($payment);
        $this->assertPayable($payment);
        if (! GamesSiteSettings::gcashReady()) {
            throw new GamePaymentException('GCash payments are not open just now. Please try again later.', 503);
        }

        $bytes = (string) file_get_contents($file->getRealPath());
        $mime = (string) $file->getMimeType();
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
        if ($ext === null || $bytes === '') {
            throw new GamePaymentException('Upload the receipt as a picture (JPG, PNG or WebP).', 422);
        }

        $path = 'games/payments/' . now()->format('Y/m') . '/' . Str::random(40) . '.' . $ext;
        Storage::disk('public')->put($path, $bytes);

        $payment->update([
            'method' => 'gcash',
            'refNumber' => $reference !== null && trim($reference) !== '' ? mb_substr(trim($reference), 0, 64) : null,
            'senderNumber' => self::mobile($senderNumber) ?? $payment->senderNumber,
            'senderName' => $senderName !== null && trim($senderName) !== '' ? mb_substr(trim($senderName), 0, 100) : $payment->senderName,
            'proofPath' => $path,
            'proofMime' => $mime,
            'proofSha' => hash('sha256', $bytes),
            'proofUploadedAt' => now(),
            'proofUploads' => $payment->proofUploads + 1,
            'status' => GamePayment::CHECKING,
            'aiStatus' => null,
            'aiScore' => null,
            'aiReport' => null,
            'aiCheckedAt' => null,
            'buyerIp' => $ip ?? $payment->buyerIp,
        ]);

        return $payment->fresh();
    }

    /**
     * Read and judge a payment in "checking" (once: a run claims it, so the
     * request that took the receipt and the scheduler never both read it).
     */
    public function check(GamePayment $payment): GamePayment
    {
        if ($payment->method === 'paypal') {
            return $payment;  // PayPal confirms its own payments: nothing to read.
        }
        $stale = now()->subSeconds((int) config('games.site.check_stale_seconds', 180));
        $claimed = GamePayment::whereKey($payment->id)->where('status', GamePayment::CHECKING)
            ->where(fn ($q) => $q->whereNull('aiStatus')->orWhere(fn ($q) => $q->where('aiStatus', 'running')->where('aiCheckedAt', '<', $stale)))
            ->update(['aiStatus' => 'running', 'aiCheckedAt' => now()]);
        if (! $claimed) {
            return $payment->fresh();
        }
        $payment = $payment->fresh();
        $pay = GamesSiteSettings::pay();

        try {
            $report = $pay['aiCheck']
                ? $this->receipts->run($payment)
                : ['verdict' => 'skipped', 'summary' => 'The AI check is switched off: a person checks every payment.', 'at' => now()->toDateTimeString()];
        } catch (\Throwable $e) {
            report($e);
            $report = ['verdict' => 'error', 'summary' => 'The check stopped with an error. A person will look.', 'at' => now()->toDateTimeString()];
        }

        $payment->update([
            'aiStatus' => $report['verdict'],
            'aiScore' => $report['read']['authenticity'] ?? null,
            'aiReport' => $report,
            'aiCheckedAt' => now(),
            'status' => GamePayment::REVIEW,
        ]);

        if ($report['verdict'] === 'pass' && $pay['aiAutoApprove']) {
            return $this->approve($payment, 'ai');
        }

        return $payment->fresh();
    }

    /**
     * Accept a payment ($by: 'ai', 'paypal', or the admin's id) and have the
     * game grant the item.
     *
     * @throws GamePaymentException
     */
    public function approve(GamePayment $payment, string|int $by, ?string $note = null): GamePayment
    {
        if (in_array($payment->status, [GamePayment::PAID, GamePayment::EXPIRED], true)) {
            throw new GamePaymentException('This payment is ' . strtolower(GamePayment::STATUSES[$payment->status]) . ' already.', 409);
        }
        $auto = in_array($by, ['ai', 'paypal'], true);

        $payment->update([
            'status' => GamePayment::APPROVED,
            'reviewedBy' => $auto ? null : (int) $by,
            'reviewedAt' => $auto ? null : now(),
            'reviewNote' => $note !== null && trim($note) !== '' ? trim($note) : ($by === 'ai' ? 'Approved by the AI: every check passed.' : $payment->reviewNote),
        ]);

        return $this->fulfill($payment->fresh());
    }

    /**
     * Turn a payment down with a reason the buyer sees.
     *
     * @throws GamePaymentException
     */
    public function reject(GamePayment $payment, int $by, string $note): GamePayment
    {
        if (in_array($payment->status, [GamePayment::PAID, GamePayment::APPROVED], true)) {
            throw new GamePaymentException('This payment was accepted and the item given; it can no longer be rejected here.', 409);
        }

        $payment->update(['status' => GamePayment::REJECTED, 'reviewNote' => trim($note), 'reviewedBy' => $by, 'reviewedAt' => now()]);

        return $payment->fresh();
    }

    /** Read the receipt again (a person's request). */
    public function recheck(GamePayment $payment): GamePayment
    {
        if (! in_array($payment->status, [GamePayment::REVIEW, GamePayment::CHECKING], true) || ! $payment->proofPath) {
            return $payment;
        }
        $payment->update(['status' => GamePayment::CHECKING, 'aiStatus' => null]);

        return $this->check($payment->fresh());
    }

    /** Tell the game to complete the order and grant the item; paid once it has. */
    public function fulfill(GamePayment $payment): GamePayment
    {
        if ($payment->status !== GamePayment::APPROVED) {
            return $payment;
        }

        $reference = $payment->refNumber ?: ($payment->aiReport['read']['ref'] ?? null);

        try {
            $this->game->fulfill($payment->checkoutToken, (string) $payment->method, $reference ? (string) $reference : null);
            $payment->update(['status' => GamePayment::PAID, 'fulfilledAt' => now(), 'fulfillError' => null, 'fulfillAttempts' => $payment->fulfillAttempts + 1]);
        } catch (SalpakanApiException $e) {
            $payment->update(['fulfillAttempts' => $payment->fulfillAttempts + 1, 'fulfillError' => mb_substr($e->getMessage(), 0, 1000)]);
        }

        return $payment->fresh();
    }

    /**
     * The scheduler's round (games:payments): checkings no request finished,
     * approvals the game didn't hear about yet, and links that ran out unpaid.
     */
    public function sweep(): array
    {
        $done = ['checked' => 0, 'fulfilled' => 0, 'expired' => 0, 'paypal' => 0];

        $stale = now()->subSeconds((int) config('games.site.check_stale_seconds', 180));
        GamePayment::active()->where('status', GamePayment::CHECKING)->where('method', '!=', 'paypal')
            ->where(fn ($q) => $q->whereNull('aiStatus')->orWhere('aiCheckedAt', '<', $stale))
            ->orderBy('id')->limit(10)->get()
            ->each(function (GamePayment $p) use (&$done) {
                $this->check($p);
                $done['checked']++;
            });

        GamePayment::active()->where('status', GamePayment::APPROVED)
            ->where('fulfillAttempts', '<', (int) config('games.site.fulfill_max_attempts', 30))
            ->orderBy('id')->limit(20)->get()
            ->each(function (GamePayment $p) use (&$done) {
                if ($this->fulfill($p)->status === GamePayment::PAID) {
                    $done['fulfilled']++;
                }
            });

        // PayPal orders a buyer approved but never came back from (closed the tab, lost the
        // signal), and payments PayPal was holding: asked about at most every two minutes.
        GamePayment::active()->whereNotNull('paypalOrderId')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', GamePayment::AWAITING)->where('updated_at', '>', now()->subHours(6)))
                ->orWhere(fn ($q) => $q->where('status', GamePayment::CHECKING)->where('method', 'paypal')->where('updated_at', '>', now()->subDays(30))))
            ->where(fn ($q) => $q->whereNull('paypalCheckedAt')->orWhere('paypalCheckedAt', '<', now()->subMinutes(2)))
            ->orderByRaw('CASE WHEN paypalCheckedAt IS NULL THEN 0 ELSE 1 END')->orderBy('paypalCheckedAt')->limit(10)->get()
            ->each(function (GamePayment $p) use (&$done) {
                GamePayment::whereKey($p->id)->toBase()->update(['paypalCheckedAt' => now()]);  // Not updated_at: that keeps the window.
                try {
                    if ($this->capturePaypal($p, (string) $p->paypalOrderId)->status === GamePayment::PAID) {
                        $done['paypal']++;
                    }
                } catch (GamePaymentException $e) {
                    // Not approved yet, declined or cancelled: the buyer can try again.
                }
            });

        $done['expired'] = GamePayment::active()->where('status', GamePayment::AWAITING)
            ->whereNotNull('expiresAt')->where('expiresAt', '<', now())
            ->update(['status' => GamePayment::EXPIRED]);

        return $done;
    }

    /** What the website shows for a payment. */
    public function view(GamePayment $payment): array
    {
        $pay = GamesSiteSettings::pay();
        $report = is_array($payment->aiReport) ? $payment->aiReport : [];
        $problems = collect($report['checks'] ?? [])->filter(fn ($c) => ($c['ok'] ?? null) !== true)
            ->map(fn ($c) => ['label' => (string) ($c['label'] ?? ''), 'detail' => (string) ($c['detail'] ?? '')])->values()->all();

        return [
            'token' => $payment->checkoutToken,
            'status' => $payment->status,
            'statusLabel' => GamePayment::STATUSES[$payment->status] ?? $payment->status,
            'game' => ['key' => $payment->gameKey, 'name' => (string) config('games.' . $payment->gameKey . '.name', $payment->gameKey)],
            'player' => $payment->username,
            'item' => ['name' => $payment->itemName, 'category' => $payment->itemCategory],
            'amounts' => [
                'currency' => 'PHP',
                'price' => (float) $payment->pricePhp,
                'fee' => (float) $payment->feePhp,
                'total' => (float) $payment->totalPhp,
                'usd' => round($payment->priceUsdCents / 100, 2),
            ],
            'methods' => [
                'gcash' => [
                    'ready' => GamesSiteSettings::gcashReady(),
                    'number' => GamesSiteSettings::spacedNumber(),
                    'name' => $pay['gcashName'],
                    'qrUrl' => GamesSiteSettings::qrUrl(),
                    'currency' => 'PHP',
                    'fee' => (float) $payment->feePhp,
                    'total' => (float) $payment->totalPhp,
                ],
                'paypal' => ['ready' => GamesSiteSettings::paypalReady(), 'soon' => false, 'fee' => 0.0] + self::paypalPrice($payment),
            ],
            'method' => $payment->method,
            'canUpload' => $payment->takesProof(),
            'canPay' => $payment->takesProof(),
            'uploads' => (int) $payment->proofUploads,
            'maxUploads' => GamePayment::MAX_UPLOADS,
            'refNumber' => $payment->method === 'paypal' ? null : $payment->refNumber,
            'senderNumber' => $payment->senderNumber,
            'senderName' => $payment->senderName,
            'paypal' => $payment->paypalCaptureId ? ['capture' => $payment->paypalCaptureId, 'payer' => $payment->paypalPayer] : null,
            'check' => $payment->aiStatus && $payment->aiStatus !== 'running' ? [
                'verdict' => $payment->aiStatus,
                'summary' => (string) ($report['summary'] ?? ''),
                'problems' => $problems,
            ] : null,
            'reviewHours' => (int) $pay['reviewHours'],
            'note' => in_array($payment->status, [GamePayment::REJECTED], true) ? $payment->reviewNote : null,
            'expiresAt' => $payment->expiresAt?->toIso8601String(),
            'paidAt' => $payment->fulfilledAt?->toIso8601String(),
            'returnUrl' => rtrim((string) config('games.' . $payment->gameKey . '.api_url'), '/') . '/play/?paid=' . urlencode((string) $payment->orderId),
        ];
    }

    /**
     * PayPal: an order for this payment's price, and the PayPal page the buyer
     * approves it on. Every click makes a new order; any of them still counts
     * when it comes back (capturePaypal() knows them by custom_id), and a
     * payment already paid refuses the rest.
     *
     * @return array{payment: GamePayment, approveUrl: string}
     *
     * @throws GamePaymentException
     */
    public function startPaypal(GamePayment $payment, string $returnUrl, string $cancelUrl): array
    {
        $payment = $this->expireIfDue($payment);
        $this->assertPayable($payment);
        if (! GamesSiteSettings::paypalReady()) {
            throw new GamePaymentException('PayPal payments are not open just now. Please pay with GCash, or try again later.', 503);
        }

        $price = self::paypalPrice($payment, true);
        $money = ['currency_code' => $price['currency'], 'value' => number_format($price['amount'], 2, '.', '')];
        $game = (string) config('games.' . $payment->gameKey . '.name', $payment->gameKey);
        $site = GamesSiteSettings::site()['siteName'] ?: 'DragonScaleGames';

        $answer = $this->paypal->createOrder([
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $payment->gameKey,
                'custom_id' => self::paypalRef($payment),
                // The game's order id: PayPal refuses a second payment with the same invoice id.
                'invoice_id' => (string) ($payment->orderId ?: 'DSG-' . $payment->id),
                'description' => mb_substr($game . ': ' . $payment->itemName, 0, 127),
                'amount' => $money + ['breakdown' => ['item_total' => $money]],
                'items' => [[
                    'name' => mb_substr((string) $payment->itemName, 0, 127),
                    'quantity' => '1',
                    'unit_amount' => $money,
                    'category' => 'DIGITAL_GOODS',
                    'sku' => mb_substr((string) ($payment->itemSlug ?: 'item'), 0, 127),
                ]],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => mb_substr($site, 0, 127),
                'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'PAY_NOW',
                'landing_page' => 'NO_PREFERENCE',
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
            ]]],
        ], 'dsg-' . $payment->id . '-' . Str::random(12));

        $approve = $answer['ok'] ? GamesPaypal::approveUrl($answer['json']) : null;
        if (! $answer['ok'] || $approve === null || empty($answer['json']['id'])) {
            report(new \RuntimeException('PayPal order for games payment ' . $payment->id . ' failed: ' . ($answer['issue'] ?? 'no approve link')));

            throw new GamePaymentException('PayPal could not start the payment just now. Please try again in a moment, or pay with GCash.', 502);
        }

        $payment->update([
            'paypalOrderId' => mb_substr((string) $answer['json']['id'], 0, 40),
            'paypalAmount' => $price['amount'],
            'paypalCurrency' => $price['currency'],
            'paypalCheckedAt' => null,
        ]);

        return ['payment' => $payment->fresh(), 'approveUrl' => $approve];
    }

    /**
     * The buyer came back from PayPal (or the scheduler asks after them): the
     * order must be this payment's; an approved one is captured; a completed
     * capture of the right amount approves the payment and the game gives the
     * item. Asked again, it answers the payment as it is.
     *
     * @throws GamePaymentException
     */
    public function capturePaypal(GamePayment $payment, string $orderId): GamePayment
    {
        if (! preg_match('/^[A-Z0-9]{5,40}$/', $orderId)) {
            throw new GamePaymentException('That PayPal payment was not found.', 404);
        }

        return Cache::lock('games-payment-' . $payment->id, 60)->block(20, function () use ($payment, $orderId) {
            $payment = $payment->fresh();
            if (in_array($payment->status, [GamePayment::PAID, GamePayment::APPROVED], true)) {
                return $payment;
            }

            $read = $this->paypal->order($orderId);
            if (! $read['ok']) {
                if ($read['status'] === 404) {
                    throw new GamePaymentException('That PayPal payment was not found.', 404);
                }

                throw new GamePaymentException('PayPal could not be reached just now. If you paid, it will show here in a few minutes.', 503);
            }
            $order = $read['json'];
            if (($order['purchase_units'][0]['custom_id'] ?? null) !== self::paypalRef($payment)) {
                throw new GamePaymentException('That PayPal payment is not for this order.', 404);
            }

            $status = (string) ($order['status'] ?? '');
            if ($status === 'APPROVED') {
                $payment = $this->expireIfDue($payment);
                if (! $payment->takesProof()) {
                    throw new GamePaymentException($this->refusal($payment), 409);
                }
                $captured = $this->paypal->capture($orderId);
                if (! $captured['ok'] && $captured['issue'] !== 'ORDER_ALREADY_CAPTURED') {
                    if (in_array($captured['issue'], ['INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'PAYER_CANNOT_PAY', 'TRANSACTION_REFUSED'], true)) {
                        throw new GamePaymentException('PayPal declined that way of paying. Choose PayPal again and pick another card or balance, or pay with GCash.', 402);
                    }
                    if ($captured['issue'] === 'DUPLICATE_INVOICE_ID') {
                        throw new GamePaymentException('This order was already paid with PayPal. If the item is not in your account yet, write to us.', 409);
                    }
                    report(new \RuntimeException('PayPal capture for games payment ' . $payment->id . ' failed: ' . $captured['issue']));

                    throw new GamePaymentException('PayPal could not finish the payment just now. If you were charged, it will show here in a few minutes.', 503);
                }
                $order = $captured['ok'] && isset($captured['json']['status']) ? $captured['json'] : ($this->paypal->order($orderId)['json'] ?: $order);
                $status = (string) ($order['status'] ?? '');
            }

            return match ($status) {
                'COMPLETED' => $this->settlePaypal($payment, $order),
                'VOIDED' => throw new GamePaymentException('That PayPal payment was cancelled. Choose a way to pay again.', 410),
                default => throw new GamePaymentException('The payment is not approved on PayPal yet. Finish it there, or choose a way to pay again.', 409),
            };
        });
    }

    /** A completed PayPal order: its capture decides. */
    private function settlePaypal(GamePayment $payment, array $order): GamePayment
    {
        $captures = (array) ($order['purchase_units'][0]['payments']['captures'] ?? []);
        $capture = (array) (end($captures) ?: []);
        $state = strtoupper((string) ($capture['status'] ?? ''));
        $amount = round((float) ($capture['amount']['value'] ?? 0), 2);
        $currency = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));
        $payer = trim((string) ($order['payer']['email_address'] ?? ''));
        $name = trim(((string) ($order['payer']['name']['given_name'] ?? '')) . ' ' . ((string) ($order['payer']['name']['surname'] ?? '')));

        $seen = [
            'paypalOrderId' => mb_substr((string) ($order['id'] ?? $payment->paypalOrderId), 0, 40),
            'paypalCaptureId' => isset($capture['id']) ? mb_substr((string) $capture['id'], 0, 40) : $payment->paypalCaptureId,
            'paypalPayer' => $payer !== '' ? mb_substr($payer . ($name !== '' ? ' (' . $name . ')' : ''), 0, 255) : $payment->paypalPayer,
            'paypalCheckedAt' => now(),
        ];
        $paid = $seen + ['method' => 'paypal', 'refNumber' => isset($capture['id']) ? mb_substr((string) $capture['id'], 0, 64) : $payment->refNumber];

        if ($state === 'PENDING') {
            $reason = (string) ($capture['status_details']['reason'] ?? 'PENDING_REVIEW');
            $payment->update($paid + ['status' => GamePayment::CHECKING, 'reviewNote' => 'PayPal is holding this payment (' . $reason . '). It is asked again every few minutes.']);

            return $payment->fresh();
        }
        if ($state !== 'COMPLETED') {
            $payment->update($seen + ['status' => $payment->status === GamePayment::CHECKING ? GamePayment::AWAITING : $payment->status]);

            throw new GamePaymentException('PayPal did not take the payment (' . strtolower($state ?: 'declined') . '). Choose a way to pay again.', 402);
        }

        $want = round((float) $payment->paypalAmount, 2);
        $wantCurrency = (string) $payment->paypalCurrency;
        if (abs($amount - $want) >= 0.005 || $currency !== $wantCurrency) {
            $payment->update($paid + ['status' => GamePayment::REVIEW, 'reviewNote' => 'PayPal took ' . $currency . ' ' . number_format($amount, 2)
                . ', the order asked ' . $wantCurrency . ' ' . number_format($want, 2) . '. Check it in PayPal before giving the item.']);

            return $payment->fresh();
        }

        // No AI fee with PayPal: the total is the price.
        $payment->update($paid + ['feePhp' => 0, 'totalPhp' => $payment->pricePhp]);

        return $this->approve($payment->fresh(), 'paypal', 'Paid with PayPal: ' . $currency . ' ' . number_format($amount, 2) . ($payer !== '' ? ' from ' . $payer : '') . '.');
    }

    /**
     * What PayPal charges for a payment: the game's USD price or the peso price, in the
     * currency set in Payments. Once an order was made, its own amount ($forNewOrder: the
     * setting as it is now).
     */
    public static function paypalPrice(GamePayment $payment, bool $forNewOrder = false): array
    {
        if (! $forNewOrder && $payment->paypalOrderId && $payment->paypalCurrency && $payment->paypalAmount !== null) {
            $amount = (float) $payment->paypalAmount;
            $currency = (string) $payment->paypalCurrency;
        } else {
            $currency = GamesSiteSettings::paypal()['currency'];
            $amount = $currency === 'PHP' ? (float) $payment->pricePhp : round($payment->priceUsdCents / 100, 2);
        }

        return ['amount' => $amount, 'currency' => $currency, 'label' => ($currency === 'USD' ? '$' : '₱') . number_format($amount, 2)];
    }

    /** How a PayPal order names its payment (custom_id): set here, never by the buyer. */
    public static function paypalRef(GamePayment $payment): string
    {
        return 'games_payments:' . $payment->id;
    }

    /** '+63 917 123 4567', '0917-123-4567' -> '09171234567'; anything else -> null. */
    public static function mobile(?string $number): ?string
    {
        $d = preg_replace('/\D/', '', (string) $number);
        if (str_starts_with($d, '639') && strlen($d) === 12) {
            $d = '0' . substr($d, 2);
        }

        return preg_match('/^09\d{9}$/', $d) ? $d : null;
    }

    /** @throws GamePaymentException when the payment no longer takes a payment. */
    private function assertPayable(GamePayment $payment): void
    {
        if (! $payment->takesProof()) {
            throw new GamePaymentException($this->refusal($payment), 409);
        }
    }

    private function refusal(GamePayment $payment): string
    {
        return match ($payment->status) {
            GamePayment::PAID, GamePayment::APPROVED => 'This payment is already accepted.',
            GamePayment::CHECKING => $payment->method === 'paypal' ? 'PayPal is still confirming your payment.' : 'Your receipt is being checked.',
            GamePayment::EXPIRED => 'This payment link has run out. Open the shop in the game and buy it again.',
            GamePayment::REJECTED => 'This payment was not accepted. Open the shop in the game to try again.',
            default => 'A person is already checking your payment.',
        };
    }

    /** The same receipt file sent with another payment (here) before. */
    public static function shaSeenElsewhere(string $sha, int $paymentId): bool
    {
        return GamePayment::where('proofSha', $sha)->where('id', '!=', $paymentId)->exists();
    }

    private function expireIfDue(GamePayment $payment): GamePayment
    {
        if ($payment->status === GamePayment::AWAITING && $payment->isExpired()) {
            $payment->update(['status' => GamePayment::EXPIRED]);

            return $payment->fresh();
        }

        return $payment;
    }
}
