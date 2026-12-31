<?php

namespace App\Services\Meetly;

use App\Models\AiCurrencySetting;
use App\Models\MeetlyPayment;
use App\Models\PayAccount;
use App\Services\Games\GamesReceipt;
use App\Services\Payments\PaySettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Meetly checkouts (the contract's Meetly → AXIS §3-§9). Modelled on the web
 * games' checkout (App\Services\Games\GamePayments), with Meetly's statuses:
 *
 *   1. create()          Meetly asks for a plan (1 or 12 months), webinar time
 *                        (the "hours" item), AI credits (the "ai" item), team accounts
 *                        (the "team" item, 1 or 12 months) or extra storage.
 *                        The amount is computed HERE from Meetly > Settings
 *                        (never from what Meetly sends); the payment is
 *                        "pending" for 72 hours under a 40-character token.
 *
 *   GCash or a bank transfer (Settings > Payments: several accounts of each)
 *   2. submitProof()     the account the buyer sent the money to, the receipt's
 *                        screenshot, the reference and (GCash) the number that
 *                        paid. A reference already used elsewhere is refused (422).
 *   3. check()           the AI reads the receipt (MeetlyReceiptCheck): every
 *                        check passed and auto-approve on → "paid"; otherwise
 *                        "review" for a person, who approves or rejects.
 *
 *   PayPal
 *   2. startPaypal()     a PayPal order (company account, PHP) and its page;
 *                        the payment keeps the account's mode (paypalMode), and
 *                        every later call about it goes to that account.
 *   3. capturePaypal()   the buyer came back: the order must be this payment's,
 *                        it is captured, and a completed capture of the right
 *                        amount makes the payment "paid". PayPal holding the
 *                        money, or a wrong amount, goes to "review". PayPal's
 *                        Sandbox (Settings' test switch) took it: isTest, not
 *                        logged into /ecom-orders, in no money total.
 *
 *   cancel()             a pending payment Meetly gives up ("cancelled").
 *   refund()             a person sent a paid payment's money back ("refunded"):
 *                        in LemonJuice > Payments, or by refunding its order in
 *                        /ecom-orders (orderRefunded()). LemonJuice then takes
 *                        back what it gave by itself (refundTakesBack()). Part
 *                        of it can go back too (refundedAmount; still paid):
 *                        LemonJuice takes back the same share.
 *   sweep()              meetly:run: pending payments past 72 h → "expired";
 *                        PayPal orders a buyer approved but never came back from.
 *
 * Every change of status to paid, rejected, review or refunded is sent to Meetly as a
 * payment.updated event (MeetlyCallbacks); a paid payment is logged into
 * /ecom-orders (MeetlyEcomOrderLogger).
 */
class MeetlyPayments
{
    /** What a buyer sees of the account a payment was sent to. */
    private const BUYER_ACCOUNT = ['id', 'method', 'bankName', 'accountName', 'accountNumber', 'accountNumberShown', 'branch', 'qrUrl', 'note'];

    public function __construct(
        private MeetlyReceiptCheck $receipts,
        private MeetlyPaypal $paypal,
        private MeetlyCallbacks $callbacks,
        private MeetlyEcomOrderLogger $ecom,
        private MeetlyClients $clients,
    ) {}

    /**
     * POST /checkouts: {ref, name, email, item, ip}. Validated shape (MeetlyApiController);
     * the business rules are here.
     *
     * @throws MeetlyPaymentException
     */
    public function create(string $ref, ?string $name, ?string $email, array $item, ?string $ip): MeetlyPayment
    {
        $client = $this->clients->ensure($ref, $name, $email);
        if ($client->isSuspended()) {
            throw new MeetlyPaymentException('This account is suspended. Please contact LemonJuice support.', 403);
        }

        $type = (string) ($item['type'] ?? '');
        // Outside the Philippines: US dollars, paid with PayPal only (priceUsd; 0 = not sold in dollars).
        $currency = strtoupper((string) ($item['currency'] ?? '')) === 'USD' ? 'USD' : 'PHP';
        $usd = $currency === 'USD';
        $noUsd = fn (string $field, string $what) => new MeetlyPaymentException($what.' is not sold in US dollars just now.', 422, [$field => [$what.' is not sold in US dollars just now.']]);
        if ($usd && ! MeetlySettings::paypalReady()) {
            throw new MeetlyPaymentException('Paying in US dollars is done with PayPal, which is not open just now. Please try again later.', 503);
        }
        if ($type === 'plan') {
            $plan = MeetlySettings::plan((string) ($item['plan'] ?? ''));
            $months = (int) ($item['months'] ?? 0);
            if (! $plan || $plan['key'] === 'free') {
                throw new MeetlyPaymentException('That plan cannot be bought.', 422, ['item.plan' => ['That plan cannot be bought.']]);
            }
            if (! $plan['active']) {
                throw new MeetlyPaymentException('The '.$plan['name'].' plan is not on sale just now.', 422, ['item.plan' => ['That plan is not on sale just now.']]);
            }
            if (! in_array($months, [1, 12], true)) {
                throw new MeetlyPaymentException('A plan is bought for 1 or 12 months.', 422, ['item.months' => ['A plan is bought for 1 or 12 months.']]);
            }
            $amount = MeetlySettings::planAmount($plan, $months, $currency);
            if ($amount <= 0 && $usd) {
                throw $noUsd('item.plan', 'The '.$plan['name'].' plan');
            }
            if ($amount <= 0) {
                throw new MeetlyPaymentException('The '.$plan['name'].' plan has no price set.', 422, ['item.plan' => ['That plan has no price set.']]);
            }
            $fields = ['itemType' => 'plan', 'plan' => $plan['key'], 'months' => $months, 'title' => self::planTitle($plan['name'], $months)];
        } elseif ($type === 'hours') {
            $packs = (int) ($item['packs'] ?? 0);
            $pack = MeetlySettings::hourPack();
            if (! $pack['enabled'] || $pack['price'] <= 0) {
                throw new MeetlyPaymentException('Webinar time is not on sale just now.', 422, ['item.type' => ['Webinar time is not on sale just now.']]);
            }
            if ($packs < 1 || $packs > $pack['maxPacks']) {
                $range = 'Choose 1 to '.$pack['maxPacks'].' packs of webinar time.';
                throw new MeetlyPaymentException($range, 422, ['item.packs' => [$range]]);
            }
            if ($usd && $pack['priceUsd'] <= 0) {
                throw $noUsd('item.type', 'Webinar time');
            }
            $hours = $packs * $pack['hours'];
            $amount = round($packs * ($usd ? $pack['priceUsd'] : $pack['price']), 2);
            $fields = ['itemType' => 'hours', 'packs' => $packs, 'hours' => $hours, 'validDays' => $pack['validDays'], 'title' => self::hoursTitle($hours)];
        } elseif ($type === 'ai') {
            $packs = (int) ($item['packs'] ?? 0);
            $pack = MeetlySettings::aiPack();
            if (! $pack['enabled'] || $pack['price'] <= 0) {
                throw new MeetlyPaymentException('AI credits are not on sale just now.', 422, ['item.type' => ['AI credits are not on sale just now.']]);
            }
            if ($packs < 1 || $packs > $pack['maxPacks']) {
                $range = 'Choose 1 to '.$pack['maxPacks'].' packs of AI credits.';
                throw new MeetlyPaymentException($range, 422, ['item.packs' => [$range]]);
            }
            if ($usd && $pack['priceUsd'] <= 0) {
                throw new MeetlyPaymentException('AI credits are not sold in US dollars just now.', 422, ['item.type' => ['AI credits are not sold in US dollars just now.']]);
            }
            $credits = $packs * $pack['credits'];
            $amount = round($packs * ($usd ? $pack['priceUsd'] : $pack['price']), 2);
            $fields = ['itemType' => 'ai', 'packs' => $packs, 'credits' => $credits, 'validDays' => $pack['validDays'], 'title' => self::aiTitle($credits)];
        } elseif ($type === 'team') {
            $months = (int) ($item['months'] ?? 0);
            $pack = MeetlySettings::teamPack();
            if (! $pack['enabled'] || $pack['price'] <= 0) {
                throw new MeetlyPaymentException('Team accounts are not on sale just now.', 422, ['item.type' => ['Team accounts are not on sale just now.']]);
            }
            if (! in_array($months, [1, 12], true)) {
                throw new MeetlyPaymentException('Team accounts are bought for 1 or 12 months.', 422, ['item.months' => ['Team accounts are bought for 1 or 12 months.']]);
            }
            if ($usd && $pack['priceUsd'] <= 0) {
                throw new MeetlyPaymentException('Team accounts are not sold in US dollars just now.', 422, ['item.type' => ['Team accounts are not sold in US dollars just now.']]);
            }
            $amount = round($months * ($usd ? $pack['priceUsd'] : $pack['price']), 2);
            $fields = ['itemType' => 'team', 'months' => $months, 'title' => self::teamTitle($months)];
        } elseif ($type === 'storage') {
            $pack = MeetlySettings::storagePack((string) ($item['pack'] ?? ''));
            if (! $pack || $pack['price'] <= 0) {
                throw new MeetlyPaymentException('That storage pack is not on sale just now.', 422, ['item.pack' => ['That storage pack is not on sale just now.']]);
            }
            if ($usd && $pack['priceUsd'] <= 0) {
                throw $noUsd('item.pack', 'That storage pack');
            }
            $amount = $usd ? $pack['priceUsd'] : $pack['price'];
            $fields = ['itemType' => 'storage', 'storagePack' => $pack['key'], 'storageMb' => $pack['mb'], 'validDays' => $pack['validDays'],
                'title' => self::storageTitle($pack['label'], $pack['validDays'])];
        } else {
            throw new MeetlyPaymentException('Choose a plan, webinar time, AI credits, team accounts or storage.', 422, ['item.type' => ['Choose a plan, webinar time, AI credits, team accounts or storage.']]);
        }

        for ($try = 0; $try < 3; $try++) {
            try {
                return MeetlyPayment::create($fields + [
                    'token' => self::newToken(),
                    'clientId' => $client->id,
                    'ref' => $client->ref,
                    'name' => $name !== null && trim($name) !== '' ? mb_substr(trim($name), 0, 150) : $client->name,
                    'email' => $email !== null && trim($email) !== '' ? mb_substr(trim($email), 0, 191) : $client->email,
                    'amount' => $amount,
                    'amountPhp' => $usd ? round($amount * self::phpPerUsd(), 2) : null,
                    'currency' => $usd ? 'USD' : (string) config('meetly.currency', 'PHP'),
                    'status' => MeetlyPayment::PENDING,
                    'ip' => $ip,
                    'expiresAt' => MeetlyTime::now()->addHours(max(1, (int) config('meetly.pending_expiry_hours', 72))),
                    'callbackAttempts' => 0,
                    'delete_status' => 'active',
                ]);
            } catch (QueryException $e) {
                if ($try === 2) {
                    throw $e;  // Three token collisions in a row: something else is wrong.
                }
            }
        }

        throw new MeetlyPaymentException('The checkout could not be made just now.', 500);
    }

    /** A payment by its token (a pending one past its time is marked expired first). */
    public function find(string $token): ?MeetlyPayment
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }
        $payment = MeetlyPayment::active()->where('token', $token)->first();

        return $payment ? $this->expireIfDue($payment) : null;
    }

    /** The buyer's GCash receipt (the main GCash account, or the one given), then the AI check. */
    public function submitGcash(MeetlyPayment $payment, UploadedFile $file, string $reference, string $senderNumber, ?string $senderName, ?string $ip, ?int $accountId = null): MeetlyPayment
    {
        return $this->submitProof($payment, PayAccount::GCASH, $accountId, $file, $reference, $senderNumber, $senderName, $ip);
    }

    /**
     * The buyer's receipt of a GCash payment or a bank transfer to one of our
     * accounts (Settings > Payments: the one picked, else the main one of that
     * kind), then the AI check (in this request: the answer is already "paid" or
     * "review"). The payment keeps the account as it was (payAccount).
     *
     * @throws MeetlyPaymentException
     */
    public function submitProof(MeetlyPayment $payment, string $method, ?int $accountId, UploadedFile $file, string $reference, ?string $senderNumber, ?string $senderName, ?string $ip): MeetlyPayment
    {
        $payment = Cache::lock('meetly-payment-'.$payment->id, 120)->block(30, function () use ($payment, $method, $accountId, $file, $reference, $senderNumber, $senderName, $ip) {
            $payment = $this->expireIfDue($payment->fresh());
            $this->assertPending($payment);
            if (self::inDollars($payment)) {
                throw new MeetlyPaymentException('This payment is in US dollars: pay it with PayPal.', 422);
            }
            $method = $method === PayAccount::BANK ? PayAccount::BANK : PayAccount::GCASH;
            $account = $accountId ? PaySettings::readyAccount($accountId, $method) : PaySettings::main($method);
            if (! $account) {
                if ($accountId && PaySettings::hasReady($method)) {
                    throw new MeetlyPaymentException('That account no longer takes payments. Reload the page and choose one of the accounts shown.', 422,
                        ['accountId' => ['That account no longer takes payments.']]);
                }
                throw new MeetlyPaymentException($method === PayAccount::BANK
                    ? 'Bank transfers are not open just now. Please try again later or choose another way to pay.'
                    : 'GCash payments are not open just now. Please try again later or choose another way to pay.', 503);
            }

            $key = GamesReceipt::refKey($reference);
            if ($key === '') {
                throw new MeetlyPaymentException('Type the reference number from your receipt.', 422, ['reference' => ['Type the reference number from your receipt.']]);
            }
            if (MeetlyReceiptCheck::referenceUsed($key, $payment->id)) {
                throw new MeetlyPaymentException('That reference number was already used for another payment. Check the number on your receipt.', 422,
                    ['reference' => ['That reference number was already used for another payment.']]);
            }

            $bytes = (string) file_get_contents($file->getRealPath());
            $mime = (string) $file->getMimeType();
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if ($ext === null || $bytes === '') {
                throw new MeetlyPaymentException('Upload the receipt as a picture (JPG, PNG or WebP).', 422, ['proof' => ['Upload the receipt as a picture (JPG, PNG or WebP).']]);
            }

            $path = 'meetly/payments/'.now()->format('Y/m').'/'.Str::random(40).'.'.$ext;
            Storage::disk('public')->put($path, $bytes);

            $sender = trim((string) $senderNumber);
            $payment->update([
                'method' => $method,
                'payAccountId' => $account->id,
                'payAccount' => PaySettings::snapshot($account),
                'reference' => mb_substr(trim($reference), 0, 64),
                'referenceKey' => mb_substr($key, 0, 64),
                'senderNumber' => $sender === '' ? null : (self::mobile($sender) ?? mb_substr($sender, 0, 20)),
                'senderName' => $senderName !== null && trim($senderName) !== '' ? mb_substr(trim($senderName), 0, 100) : null,
                'proofPath' => $path,
                'proofMime' => $mime,
                'proofSha' => hash('sha256', $bytes),
                'aiStatus' => 'running',
                'aiVerdict' => null,
                'ip' => $ip ?? $payment->ip,
            ]);

            return $payment->fresh();
        });

        return $this->check($payment, true);
    }

    /** The AI reads the receipt; the payment becomes paid (all passed, auto-approve on) or review. */
    public function check(MeetlyPayment $payment, bool $defer = false, ?int $by = null): MeetlyPayment
    {
        $pay = PaySettings::settings();
        try {
            $report = $pay['aiCheck']
                ? $this->receipts->run($payment)
                : ['verdict' => 'skipped', 'summary' => 'The AI check is switched off: a person checks every payment.', 'at' => now()->toDateTimeString()];
        } catch (\Throwable $e) {
            report($e);
            $report = ['verdict' => 'error', 'summary' => 'The check stopped with an error. A person will look.', 'at' => now()->toDateTimeString()];
        }

        $payment->update(['aiVerdict' => $report, 'aiStatus' => mb_substr((string) $report['verdict'], 0, 12)]);

        if ($report['verdict'] === 'pass' && $pay['aiCheck'] && $pay['aiAutoApprove']) {
            return $this->transition($payment, [
                'status' => MeetlyPayment::PAID,
                'paidAt' => MeetlyTime::now(),
                'note' => null,
                'adminNote' => 'Approved by the AI: every check passed.',
            ], $defer, $by);
        }

        return $this->transition($payment, [
            'status' => MeetlyPayment::REVIEW,
            'note' => 'Thank you! A person is checking your payment. This usually takes up to '.$pay['reviewHours'].' hours.',
        ], $defer, $by);
    }

    /**
     * PayPal: an order for this payment's amount (in its currency: pesos, or US dollars) and the paypal.com page
     * the buyer approves it on.
     *
     * @return array{payment: MeetlyPayment, approveUrl: string}
     *
     * @throws MeetlyPaymentException
     */
    public function startPaypal(MeetlyPayment $payment, string $returnUrl, string $cancelUrl, ?string $ip): array
    {
        $payment = $this->expireIfDue($payment);
        $this->assertPending($payment);
        if (self::gcashOnly($payment)) {
            throw new MeetlyPaymentException('This storage pack is paid with GCash only: PayPal\'s fee is more than the pack costs.', 422);
        }
        if (! MeetlySettings::paypalReady()) {
            throw new MeetlyPaymentException(self::inDollars($payment)
                ? 'PayPal payments are not open just now. Please try again later.'
                : 'PayPal payments are not open just now. Please pay with GCash, or try again later.', 503);
        }

        // The account checkouts use now, kept on the payment: the order is captured there even if Settings change meanwhile.
        $paypal = $this->paypal->on($this->paypal->mode());
        $money = ['currency_code' => (string) $payment->currency, 'value' => number_format((float) $payment->amount, 2, '.', '')];
        $answer = $paypal->createOrder([
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => 'meetly',
                'custom_id' => self::paypalRef($payment),
                // One invoice per payment: PayPal refuses a second capture with the same invoice id.
                'invoice_id' => 'MEETLY-'.$payment->token,
                'description' => mb_substr((string) $payment->title, 0, 127),
                'amount' => $money + ['breakdown' => ['item_total' => $money]],
                'items' => [[
                    'name' => mb_substr((string) $payment->title, 0, 127),
                    'quantity' => '1',
                    'unit_amount' => $money,
                    'category' => 'DIGITAL_GOODS',
                    'sku' => self::sku($payment),
                ]],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => 'LemonJuice.io',
                'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'PAY_NOW',
                'landing_page' => 'NO_PREFERENCE',
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
            ]]],
        ], 'meetly-'.$payment->id.'-'.Str::random(12));

        $approve = $answer['ok'] ? MeetlyPaypal::approveUrl($answer['json']) : null;
        if (! $answer['ok'] || $approve === null || empty($answer['json']['id'])) {
            report(new \RuntimeException('PayPal order for Meetly payment '.$payment->id.' failed: '.($answer['issue'] ?? 'no paypal.com approve link')));

            throw new MeetlyPaymentException('PayPal could not start the payment just now. Please try again in a moment, or pay with GCash.', 502);
        }

        $payment->update([
            'paypalOrderId' => mb_substr((string) $answer['json']['id'], 0, 40),
            'paypalMode' => $paypal->mode(),
            'paypalCheckedAt' => null,
            'ip' => $ip ?? $payment->ip,
        ]);

        return ['payment' => $payment->fresh(), 'approveUrl' => $approve];
    }

    /**
     * The buyer came back from PayPal (or meetly:run asks after them): the order
     * must be this payment's; an approved one is captured; a completed capture
     * of the right amount pays it. Asked again, it answers the payment as it is.
     *
     * @throws MeetlyPaymentException
     */
    public function capturePaypal(MeetlyPayment $payment, string $orderId, bool $defer = true): MeetlyPayment
    {
        if (! preg_match('/^[A-Z0-9]{5,40}$/', $orderId)) {
            throw new MeetlyPaymentException('That PayPal payment was not found.', 404);
        }

        return Cache::lock('meetly-payment-'.$payment->id, 60)->block(20, function () use ($payment, $orderId, $defer) {
            $payment = $payment->fresh();
            if ($payment->status === MeetlyPayment::PAID) {
                return $payment;
            }
            // The account the order was made on (none kept: made before 2026-12-29, the account in use now).
            $paypal = $this->paypal->on($payment->paypalMode);

            $read = $paypal->order($orderId);
            if (! $read['ok']) {
                if ($read['status'] === 404) {
                    throw new MeetlyPaymentException('That PayPal payment was not found.', 404);
                }

                throw new MeetlyPaymentException('PayPal could not be reached just now. If you paid, it will show here in a few minutes.', 503);
            }
            $order = $read['json'];
            if (($order['purchase_units'][0]['custom_id'] ?? null) !== self::paypalRef($payment)) {
                throw new MeetlyPaymentException('That PayPal payment is not for this checkout.', 404);
            }

            $status = (string) ($order['status'] ?? '');
            if ($status === 'APPROVED') {
                $payment = $this->expireIfDue($payment);
                $this->assertPending($payment);
                $captured = $paypal->capture($orderId);
                if (! $captured['ok'] && $captured['issue'] !== 'ORDER_ALREADY_CAPTURED') {
                    if (in_array($captured['issue'], ['INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'PAYER_CANNOT_PAY', 'TRANSACTION_REFUSED'], true)) {
                        throw new MeetlyPaymentException('PayPal declined that way of paying. Choose PayPal again and pick another card or balance, or pay with GCash.', 402);
                    }
                    if ($captured['issue'] === 'DUPLICATE_INVOICE_ID') {
                        throw new MeetlyPaymentException('This checkout was already paid with PayPal. If your plan has not changed yet, write to us.', 409);
                    }
                    report(new \RuntimeException('PayPal capture for Meetly payment '.$payment->id.' failed: '.$captured['issue']));

                    throw new MeetlyPaymentException('PayPal could not finish the payment just now. If you were charged, it will show here in a few minutes.', 503);
                }
                $order = $captured['ok'] && isset($captured['json']['status']) ? $captured['json'] : ($paypal->order($orderId)['json'] ?: $order);
                $status = (string) ($order['status'] ?? '');
            }

            return match ($status) {
                'COMPLETED' => $this->settlePaypal($payment, $order, $defer, $paypal->mode() === 'sandbox'),
                'VOIDED' => throw new MeetlyPaymentException('That PayPal payment was cancelled. Choose a way to pay again.', 410),
                default => throw new MeetlyPaymentException('The payment is not approved on PayPal yet. Finish it there, or choose a way to pay again.', 409),
            };
        });
    }

    /**
     * A pending payment Meetly gives up on. Asked again once cancelled, it answers it as it is.
     *
     * @throws MeetlyPaymentException
     */
    public function cancel(MeetlyPayment $payment): MeetlyPayment
    {
        return Cache::lock('meetly-payment-'.$payment->id, 30)->block(15, function () use ($payment) {
            $payment = $this->expireIfDue($payment->fresh());
            if ($payment->status === MeetlyPayment::CANCELLED) {
                return $payment;
            }
            if ($payment->status !== MeetlyPayment::PENDING) {
                throw new MeetlyPaymentException('Only a payment that is still waiting can be cancelled (this one is '.strtolower($payment->statusLabel()).').', 409);
            }
            $payment->update(['status' => MeetlyPayment::CANCELLED]);

            return $payment->fresh();
        });
    }

    /**
     * A person accepts a payment (Meetly > Payments, or Meetly's /admin with $defer).
     *
     * @throws MeetlyPaymentException
     */
    public function approve(MeetlyPayment $payment, int $by, ?string $note = null, ?string $adminNote = null, bool $defer = false): MeetlyPayment
    {
        $payment = $payment->fresh();
        $hasProof = $payment->proofPath || $payment->paypalCaptureId;
        $allowed = in_array($payment->status, [MeetlyPayment::REVIEW, MeetlyPayment::REJECTED], true)
            || ($payment->status === MeetlyPayment::PENDING && $hasProof);
        if (! $allowed) {
            throw new MeetlyPaymentException('A payment that is '.strtolower($payment->statusLabel()).' cannot be approved here.', 409);
        }

        return $this->transition($payment, [
            'status' => MeetlyPayment::PAID,
            'paidAt' => MeetlyTime::now(),
            'reviewedAt' => MeetlyTime::now(),
            'reviewedBy' => $by,
            'note' => self::clean($note, 1000),
            'adminNote' => self::clean($adminNote, 5000) ?? $payment->adminNote,
        ], $defer, $by);
    }

    /**
     * A person turns a payment down, with a reason the buyer reads.
     *
     * @throws MeetlyPaymentException
     */
    public function reject(MeetlyPayment $payment, int $by, string $note, ?string $adminNote = null, bool $defer = false): MeetlyPayment
    {
        $payment = $payment->fresh();
        if (! in_array($payment->status, [MeetlyPayment::PENDING, MeetlyPayment::REVIEW], true)) {
            throw new MeetlyPaymentException('A payment that is '.strtolower($payment->statusLabel()).' cannot be rejected here.', 409);
        }
        if (trim($note) === '') {
            throw new MeetlyPaymentException('Say why, in words the buyer will read.', 422);
        }

        return $this->transition($payment, [
            'status' => MeetlyPayment::REJECTED,
            'reviewedAt' => MeetlyTime::now(),
            'reviewedBy' => $by,
            'note' => self::clean($note, 1000),
            'adminNote' => self::clean($adminNote, 5000) ?? $payment->adminNote,
        ], $defer, $by);
    }

    /**
     * A person sent the money of a paid payment back (in GCash, the bank or PayPal) and marks it here: all of what is
     * left ($amount null), or part of it ($amount, in the payment's currency). All of it makes the payment refunded;
     * part of it keeps it paid with refundedAmount grown. Meetly hears about it each time and takes back the same
     * share of what the payment gave. Its /ecom-orders order is marked too, unless that is where it was refunded
     * ($fromOrder).
     *
     * @throws MeetlyPaymentException
     */
    public function refund(MeetlyPayment $payment, int $by, ?string $note = null, ?string $adminNote = null, bool $defer = false, bool $fromOrder = false, ?float $amount = null): MeetlyPayment
    {
        $payment = $payment->fresh();
        if ($payment->status !== MeetlyPayment::PAID) {
            throw new MeetlyPaymentException('Only a paid payment can be refunded; this one is "'.$payment->statusLabel().'".', 409);
        }
        $left = $payment->refundable();
        $amount = $amount === null ? $left : round($amount, 2);
        if ($amount <= 0 || $amount > $left) {
            throw new MeetlyPaymentException('Refund more than 0 and at most the '.MeetlyPayment::money($left, $payment->currency).' not refunded yet.', 422);
        }
        $all = $amount >= $left;

        $who = $by ? DB::table('users')->where('id', $by)->value('name') : null;
        $line = 'Refunded '.MeetlyPayment::money($amount, $payment->currency).($all ? '' : ' of '.$payment->amountLabel()).' '.MeetlyTime::show(MeetlyTime::now())
            .($who ? ' by '.$who : '').(($adminNote = self::clean($adminNote, 4000)) ? ': '.$adminNote : '.');
        $notes = trim(($payment->adminNote ? $payment->adminNote."\n" : '').$line);
        $changes = [
            'refundedAmount' => round((float) $payment->refundedAmount + $amount, 2),
            'note' => self::clean($note, 1000) ?? ($all ? null : $payment->note),
            'adminNote' => mb_substr($notes, max(0, mb_strlen($notes) - 5000)),
        ];

        if ($all) {
            $payment = $this->transition($payment, ['status' => MeetlyPayment::REFUNDED] + $changes, $defer, $by);
        } else {
            $payment->update($changes);
            $this->callbacks->paymentUpdated($payment->fresh(), $defer, $by);
            $payment = $payment->fresh();
        }
        if (! $fromOrder) {
            $this->ecom->refunded($payment, $by, $amount);
        }

        return $payment;
    }

    /** What LemonJuice takes back by itself once a payment is refunded, in a sentence for the person refunding it. */
    public static function refundTakesBack(MeetlyPayment $payment): string
    {
        return match ($payment->itemType) {
            'team' => 'LemonJuice takes back the months of team accounts it paid for: the members go back to their own accounts.',
            'hours', 'credits' => 'LemonJuice takes back the webinar time it bought that is not used yet.',
            'ai' => 'LemonJuice takes back the AI credits it bought that are not used yet.',
            'storage' => 'LemonJuice ends the extra storage it bought.',
            default => 'LemonJuice takes back the plan time it bought: the account goes back to the plan it would otherwise have.',
        };
    }

    /** The same, for part of a payment sent back. */
    public static function partRefundTakesBack(MeetlyPayment $payment): string
    {
        return 'LemonJuice takes back the same share of '.match ($payment->itemType) {
            'team' => 'the team accounts’ months',
            'hours', 'credits' => 'the webinar time',
            'ai' => 'the AI credits',
            'storage' => 'the extra storage’s days',
            default => 'the plan time',
        }.' it bought, from what is not used yet.';
    }

    /**
     * An order refunded in /ecom-orders (its status set to refunded, or a refund request processed): the LemonJuice
     * payment it was logged from is refunded too, all of what is left, or the $pesos a partial refund request sent
     * back (the order is in pesos; a dollar payment takes the same share). Never throws: the store's own refund always
     * goes on.
     */
    public function orderRefunded(int $ecomOrderId, int $by, ?float $pesos = null): ?MeetlyPayment
    {
        try {
            $payment = MeetlyPayment::active()->where('ecomOrderId', $ecomOrderId)->where('status', MeetlyPayment::PAID)->first();
            if (! $payment) {
                return null;
            }
            $amount = $pesos === null || $payment->pesos() <= 0 ? null
                : min($payment->refundable(), round($pesos * (float) $payment->amount / $payment->pesos(), 2));

            return $this->refund($payment, $by, null, 'From its order in /ecom-orders.', false, true, $amount);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Read the receipt again (a person's request). */
    public function recheck(MeetlyPayment $payment, int $by, bool $defer = false): MeetlyPayment
    {
        $payment = $payment->fresh();
        if ($payment->status !== MeetlyPayment::REVIEW || ! in_array($payment->method, MeetlyPayment::TRANSFERS, true) || ! $payment->proofPath) {
            throw new MeetlyPaymentException('Only a GCash payment waiting for a person can be read again.', 409);
        }

        return $this->check($payment, $defer, $by);
    }

    /** meetly:run: expire pending checkouts past their time; follow PayPal orders up. */
    public function sweep(): array
    {
        $done = ['expired' => 0, 'paypal' => 0];

        $done['expired'] = MeetlyPayment::active()->where('status', MeetlyPayment::PENDING)
            ->whereNotNull('expiresAt')->where('expiresAt', '<', MeetlyTime::now())
            ->update(['status' => MeetlyPayment::EXPIRED, 'updated_at' => MeetlyTime::now()]);

        if (! PaySettings::settings()['paypalEnabled']) {
            return $done;
        }

        // Orders a buyer approved but never came back from, and payments PayPal was holding:
        // asked about at most every two minutes, each on the account its order was made on.
        MeetlyPayment::active()->whereNotNull('paypalOrderId')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', MeetlyPayment::PENDING)->where('updated_at', '>', MeetlyTime::now()->subHours(6)))
                ->orWhere(fn ($q) => $q->where('status', MeetlyPayment::REVIEW)->where('aiStatus', 'paypal_hold')->where('updated_at', '>', MeetlyTime::now()->subDays(30))))
            ->where(fn ($q) => $q->whereNull('paypalCheckedAt')->orWhere('paypalCheckedAt', '<', MeetlyTime::now()->subMinutes(2)))
            ->orderBy('id')->limit(10)->get()
            ->each(function (MeetlyPayment $p) use (&$done) {
                MeetlyPayment::whereKey($p->id)->toBase()->update(['paypalCheckedAt' => MeetlyTime::now()->format('Y-m-d H:i:s')]);
                if (MeetlySettings::paypalAccount($p->paypalMode)['clientId'] === '') {
                    return;  // That account's credentials are gone: nothing to ask.
                }
                try {
                    if ($this->capturePaypal($p, (string) $p->paypalOrderId, false)->status === MeetlyPayment::PAID) {
                        $done['paypal']++;
                    }
                } catch (MeetlyPaymentException $e) {
                    // Not approved yet, declined or cancelled: the buyer can try again.
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        return $done;
    }

    /**
     * The Payment object of the contract:
     * {token, ref, status, item, title, amount, currency, method, reference, note,
     *  gcash|null, accounts {gcash: [], bank: []}, bankEnabled, payAccount|null, paypalEnabled, gcashOnly,
     *  createdAt, paidAt|null, reviewedAt|null, expiresAt|null}
     *
     * method: gcash | bank | paypal. accounts: every ready account of Settings > Payments, each
     * {id, method, bankName, accountName, accountNumber, accountNumberShown, branch, qrUrl, note}; payAccount:
     * the one this payment was sent to. gcashOnly: a small storage pack PayPal is not offered for (its fee
     * is more than the pack costs): GCash or a bank transfer only. A payment in US dollars (currency USD, a
     * buyer outside the Philippines) is paid with PayPal only: gcash is null and there are no accounts.
     *
     * item: {type: plan, plan, months} | {type: hours, packs, hours, validDays} (webinar time)
     *     | {type: ai, packs, credits, validDays} (AI credits) | {type: team, months, seats} (team accounts)
     *     | {type: storage, pack, mb, validDays} | {type: credits, credits, validDays} (retired)
     */
    public static function view(MeetlyPayment $payment): array
    {
        $item = match ($payment->itemType) {
            'hours' => ['type' => 'hours', 'packs' => (int) $payment->packs, 'hours' => (int) $payment->hours, 'validDays' => (int) $payment->validDays],
            'ai' => ['type' => 'ai', 'packs' => (int) $payment->packs, 'credits' => (int) $payment->credits, 'validDays' => (int) $payment->validDays],
            'team' => ['type' => 'team', 'months' => (int) $payment->months, 'seats' => MeetlySettings::teamPack()['seats']],
            'storage' => ['type' => 'storage', 'pack' => (string) $payment->storagePack, 'mb' => (int) $payment->storageMb, 'validDays' => (int) $payment->validDays],
            'credits' => ['type' => 'credits', 'credits' => (int) $payment->credits, 'validDays' => (int) $payment->validDays],
            default => ['type' => 'plan', 'plan' => (string) $payment->plan, 'months' => (int) $payment->months],
        };

        $options = PaySettings::options(! self::gcashOnly($payment));
        $dollars = self::inDollars($payment);

        return [
            'token' => $payment->token,
            'ref' => $payment->ref,
            'status' => $payment->status,
            'item' => $item,
            'title' => $payment->title,
            'amount' => round((float) $payment->amount, 2),
            'currency' => (string) ($payment->currency ?: 'PHP'),
            // Sent back so far, in the same currency (all of it once the status is refunded).
            'refundedAmount' => round((float) $payment->refundedAmount, 2),
            'method' => $payment->method,
            'reference' => $payment->reference,
            'note' => $payment->note,
            'gcash' => $dollars ? null : MeetlySettings::gcash(),
            // Every ready account the buyer may pay into (Settings > Payments); "gcash" above is the main GCash one.
            'accounts' => $dollars ? ['gcash' => [], 'bank' => []] : ['gcash' => $options['gcash'], 'bank' => $options['bank']],
            'bankEnabled' => ! $dollars && $options['bank'] !== [],
            'payAccount' => $payment->payAccount ? array_intersect_key((array) $payment->payAccount, array_flip(self::BUYER_ACCOUNT)) : null,
            'paypalEnabled' => $options['paypal']['enabled'],
            'gcashOnly' => self::gcashOnly($payment),
            'createdAt' => MeetlyTime::iso($payment->created_at),
            'paidAt' => MeetlyTime::iso($payment->paidAt),
            'reviewedAt' => MeetlyTime::iso($payment->reviewedAt),
            'expiresAt' => MeetlyTime::iso($payment->expiresAt),
        ];
    }

    /** A payment in US dollars (a buyer outside the Philippines): PayPal only. */
    public static function inDollars(MeetlyPayment $payment): bool
    {
        return strtoupper((string) $payment->currency) === 'USD';
    }

    /** Pesos per US dollar today (AI settings' rate, refreshed daily), else config meetly.usd_php_rate. */
    public static function phpPerUsd(): float
    {
        try {
            $rate = (float) AiCurrencySetting::getOrCreate()->getRate();
        } catch (\Throwable $e) {
            $rate = 0.0;
        }

        return $rate > 1 && $rate < 1000 ? $rate : (float) config('meetly.usd_php_rate', 58.0);
    }

    /** A storage pack that is paid with GCash only (config meetly.storage_packs, gcashOnly). */
    public static function gcashOnly(MeetlyPayment $payment): bool
    {
        return $payment->itemType === 'storage'
            && (bool) config('meetly.storage_packs.packs.'.$payment->storagePack.'.gcashOnly', false);
    }

    public static function planTitle(string $planName, int $months): string
    {
        return 'LemonJuice '.$planName.' — '.($months === 12 ? '1 year' : $months.' month'.($months === 1 ? '' : 's'));
    }

    /** "LemonJuice webinar time — 4 hours". */
    public static function hoursTitle(int $hours): string
    {
        return 'LemonJuice webinar time — '.self::hoursText($hours);
    }

    /** "LemonJuice AI credits — 200 credits". */
    public static function aiTitle(int $credits): string
    {
        return 'LemonJuice AI credits — '.self::aiText($credits);
    }

    /** "200 AI credits". */
    public static function aiText(int $credits): string
    {
        return number_format($credits).' AI credit'.($credits === 1 ? '' : 's');
    }

    /** "LemonJuice team accounts — 1 month". */
    public static function teamTitle(int $months): string
    {
        return 'LemonJuice team accounts — '.self::monthsText($months);
    }

    /** "1 month", "1 year". */
    public static function monthsText(int $months): string
    {
        return $months === 12 ? '1 year' : $months.' month'.($months === 1 ? '' : 's');
    }

    /** "LemonJuice extra storage — 20 GB for 30 days". */
    public static function storageTitle(string $label, int $validDays): string
    {
        return 'LemonJuice extra storage — '.$label.' for '.$validDays.' days';
    }

    public static function hoursText(int $hours): string
    {
        return number_format($hours).' hour'.($hours === 1 ? '' : 's');
    }

    /** "20 GB" from 20480 MB. */
    public static function storageText(int $mb): string
    {
        return rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.').' GB';
    }

    /** What a payment is, in a few words: "Starter · 1 month", "4 hours of webinar time · 365 days", "20 GB extra storage · 30 days". */
    public static function itemLabel(MeetlyPayment $payment): string
    {
        return match ($payment->itemType) {
            'credits' => number_format((int) $payment->credits).' credit'.((int) $payment->credits === 1 ? '' : 's').' · '.(int) $payment->validDays.' days',
            'hours' => self::hoursText((int) $payment->hours).' of webinar time · '.(int) $payment->validDays.' days',
            'ai' => self::aiText((int) $payment->credits).' · '.(int) $payment->validDays.' days',
            'team' => 'Team accounts · '.self::monthsText((int) $payment->months),
            'storage' => self::storageText((int) $payment->storageMb).' extra storage · '.(int) $payment->validDays.' days',
            default => ucfirst((string) $payment->plan).' · '.((int) $payment->months === 12 ? '12 months' : (int) $payment->months.' month'.((int) $payment->months === 1 ? '' : 's')),
        };
    }

    /** The item's code for PayPal: meetly-starter-1, meetly-webinar-4h, meetly-storage-20gb. */
    public static function sku(MeetlyPayment $payment): string
    {
        return match ($payment->itemType) {
            'credits' => 'meetly-credits-'.(int) $payment->credits,
            'hours' => 'meetly-webinar-'.(int) $payment->hours.'h',
            'ai' => 'meetly-ai-'.(int) $payment->credits,
            'team' => 'meetly-team-'.(int) $payment->months,
            'storage' => 'meetly-storage-'.$payment->storagePack,
            default => 'meetly-'.$payment->plan.'-'.$payment->months,
        };
    }

    /** How a PayPal order names its payment (custom_id): set here, never by the buyer. */
    public static function paypalRef(MeetlyPayment $payment): string
    {
        return 'meetly_payments:'.$payment->id;
    }

    /** '+63 917 123 4567', '0917-123-4567' -> '09171234567'; anything else -> null. */
    public static function mobile(?string $number): ?string
    {
        $d = (string) preg_replace('/\D/', '', (string) $number);
        if (str_starts_with($d, '639') && strlen($d) === 12) {
            $d = '0'.substr($d, 2);
        }

        return preg_match('/^09\d{9}$/', $d) ? $d : null;
    }

    public static function newToken(): string
    {
        do {
            $token = Str::random(40);
        } while (MeetlyPayment::where('token', $token)->exists());

        return $token;
    }

    // ------------------------------------------------------------------

    /** A completed PayPal order: its capture decides. */
    private function settlePaypal(MeetlyPayment $payment, array $order, bool $defer, bool $sandbox): MeetlyPayment
    {
        $captures = (array) ($order['purchase_units'][0]['payments']['captures'] ?? []);
        $capture = (array) (end($captures) ?: []);
        $state = strtoupper((string) ($capture['status'] ?? ''));
        $amount = round((float) ($capture['amount']['value'] ?? 0), 2);
        $currency = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));
        $payer = trim((string) ($order['payer']['email_address'] ?? ''));
        $name = trim(((string) ($order['payer']['name']['given_name'] ?? '')).' '.((string) ($order['payer']['name']['surname'] ?? '')));

        $seen = [
            'method' => 'paypal',
            'paypalOrderId' => mb_substr((string) ($order['id'] ?? $payment->paypalOrderId), 0, 40),
            'paypalCaptureId' => isset($capture['id']) ? mb_substr((string) $capture['id'], 0, 40) : $payment->paypalCaptureId,
            'paypalPayer' => $payer !== '' ? mb_substr($payer.($name !== '' ? ' ('.$name.')' : ''), 0, 255) : $payment->paypalPayer,
            'reference' => isset($capture['id']) ? mb_substr((string) $capture['id'], 0, 64) : $payment->reference,
            'paypalCheckedAt' => MeetlyTime::now(),
            // PayPal's Sandbox took it: fake money, a test (never a sale).
            'isTest' => $sandbox,
        ];
        $test = $sandbox ? ' Test: PayPal\'s Sandbox, fake money.' : '';

        if ($state === 'PENDING') {
            $reason = (string) ($capture['status_details']['reason'] ?? 'PENDING_REVIEW');

            return $this->transition($payment, $seen + [
                'status' => MeetlyPayment::REVIEW,
                'aiStatus' => 'paypal_hold',
                'note' => 'PayPal is still confirming your payment. It shows here as soon as PayPal releases it.',
                'adminNote' => 'PayPal is holding this payment ('.$reason.'). It is asked again every few minutes.'.$test,
            ], $defer);
        }
        if ($state !== 'COMPLETED') {
            $payment->update(array_diff_key($seen, ['method' => 1, 'reference' => 1]));

            throw new MeetlyPaymentException('PayPal did not take the payment ('.strtolower($state ?: 'declined').'). Choose a way to pay again.', 402);
        }

        $want = round((float) $payment->amount, 2);
        if (abs($amount - $want) >= 0.005 || $currency !== strtoupper((string) $payment->currency)) {
            return $this->transition($payment, $seen + [
                'status' => MeetlyPayment::REVIEW,
                'aiStatus' => null,
                'note' => 'Thank you! A person is checking your payment.',
                'adminNote' => 'PayPal took '.$currency.' '.number_format($amount, 2).', the checkout asked '
                    .$payment->currency.' '.number_format($want, 2).'. Check it in PayPal before approving.'.$test,
            ], $defer);
        }

        if (! in_array($payment->status, [MeetlyPayment::PENDING, MeetlyPayment::REVIEW], true)) {
            // The money is in, but the checkout was cancelled, expired or rejected meanwhile: a person decides.
            return $this->transition($payment, $seen + [
                'status' => MeetlyPayment::REVIEW,
                'aiStatus' => null,
                'note' => 'Thank you! A person is checking your payment.',
                'adminNote' => 'PayPal took the money ('.$currency.' '.number_format($amount, 2).') after this checkout was '
                    .strtolower($payment->statusLabel()).'. Approve it, or refund it in PayPal and reject it.'.$test,
            ], $defer);
        }

        return $this->transition($payment, $seen + [
            'status' => MeetlyPayment::PAID,
            'aiStatus' => null,
            'paidAt' => MeetlyTime::now(),
            'note' => null,
            'adminNote' => 'Paid with PayPal: '.$currency.' '.number_format($amount, 2).($payer !== '' ? ' from '.$payer : '').'.'.$test,
        ], $defer);
    }

    /** Save a change; when the status moved, log a sale and tell Meetly. */
    private function transition(MeetlyPayment $payment, array $changes, bool $defer, ?int $by = null): MeetlyPayment
    {
        $before = $payment->status;
        $payment->update($changes);
        $payment = $payment->fresh();

        if ($payment->status !== $before) {
            if ($payment->status === MeetlyPayment::PAID) {
                $this->ecom->log($payment);
                $payment = $payment->fresh();
            }
            if (in_array($payment->status, MeetlyPayment::NOTIFY, true)) {
                $this->callbacks->paymentUpdated($payment, $defer, $by);
                $payment = $payment->fresh();
            }
            MeetlyBadges::forget();
        }

        return $payment;
    }

    /** @throws MeetlyPaymentException when the payment no longer takes a payment. */
    private function assertPending(MeetlyPayment $payment): void
    {
        if ($payment->status === MeetlyPayment::PENDING) {
            return;
        }

        throw new MeetlyPaymentException(match ($payment->status) {
            MeetlyPayment::PAID => 'This checkout is already paid.',
            MeetlyPayment::REVIEW => 'A person is already checking the payment for this checkout.',
            MeetlyPayment::EXPIRED => 'This checkout has run out. Start a new one in LemonJuice.',
            MeetlyPayment::CANCELLED => 'This checkout was cancelled. Start a new one in LemonJuice.',
            MeetlyPayment::REJECTED => 'This payment was not accepted. Start a new checkout in LemonJuice.',
            default => 'This checkout does not take a payment now.',
        }, 409);
    }

    private function expireIfDue(MeetlyPayment $payment): MeetlyPayment
    {
        if ($payment->isDue()) {
            $payment->update(['status' => MeetlyPayment::EXPIRED]);

            return $payment->fresh();
        }

        return $payment;
    }

    private static function clean(?string $text, int $max): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
