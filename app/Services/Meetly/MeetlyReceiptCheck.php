<?php

namespace App\Services\Meetly;

use App\Models\AsAiSetting;
use App\Models\MeetlyPayment;
use App\Services\AniSensoAiClient;
use App\Services\Games\GamesReceipt;
use App\Services\Games\GamesReceiptAi;
use App\Services\Games\GamesReceiptCheck;
use App\Support\AiPricingModel;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The AI reads a Meetly GCash receipt; the code decides. The twin of
 * App\Services\Games\GamesReceiptCheck (same approach, same AI and the same
 * reading guide, GamesReceipt::GUIDE), judged against a MeetlyPayment and
 * Meetly's own GCash account (MeetlySettings).
 *
 * The AI is never told what the payment expects; it only READS the picture.
 * Then every check is made here:
 *
 *   a receipt of GCash, Maya or a bank app, sent/successful; no editing seen;
 *   the AI is sure of it; the amount is the payment's to the centavo; the
 *   recipient is our account (its number, or when no number shows, our masked
 *   name); a reference never used on another payment (Meetly's, the web
 *   games' or anee.io's: a GCash reference is one transaction) and matching
 *   the one the buyer typed; the same file never sent before; paid after the
 *   checkout was opened. A sender number that differs is for a person.
 *
 * Only when all pass is the verdict "pass". A clear contradiction is "fail";
 * anything unread is "unsure". A fail or unsure waits for a person.
 */
class MeetlyReceiptCheck
{
    /** How sure the AI must say it is, 0-100, before a pass. */
    public const SURE = 80;

    public const APPS = ['gcash' => 'GCash', 'maya' => 'Maya', 'bank' => 'bank app', 'wallet' => 'wallet app'];

    public function __construct(private AniSensoAiClient $ai) {}

    /** Read the payment's receipt and judge it: the report saved on the payment. */
    public function run(MeetlyPayment $payment): array
    {
        $bytes = $payment->proofPath ? Storage::disk('public')->get($payment->proofPath) : null;
        if (! $bytes) {
            return $this->report('skipped', 'There was no picture to read.', [], null);
        }

        $settings = AsAiSetting::current();
        if (! $settings->isUsable()) {
            return $this->report('error', 'The AI is not switched on (AniSystem > AI Settings), so this payment waits for a person.', [], null);
        }

        $result = $this->ai->ask(
            GamesReceiptAi::from($settings, 'You examine payment receipts for a small Philippine business. You read one uploaded image and report exactly what it shows, in JSON. You never guess a value that is not clearly visible; when unsure, you say so.'),
            [],
            $this->prompt(),
            ['mime' => (string) $payment->proofMime, 'data' => base64_encode($bytes)]
        );

        if (empty($result['ok'])) {
            return $this->report('error', 'The AI could not read the receipt just now ('.($result['error'] ?? 'no answer').'). A person will check it.', [], null);
        }
        $read = GamesReceiptCheck::parse((string) $result['text']);
        if (! $read) {
            return $this->report('error', 'The AI\'s reading came back unreadable. A person will check it.', [], null);
        }

        $report = $this->judge($payment, $read);
        $report['tokens'] = ['in' => (int) ($result['tokensIn'] ?? 0), 'out' => (int) ($result['tokensOut'] ?? 0)];
        try {
            $report['cost'] = [
                'php' => AiPricingModel::runCost($settings->provider, $settings->effectiveModel(), $report['tokens']['in'], $report['tokens']['out'], false),
                'model' => $settings->effectiveModel(),
            ];
        } catch (\Throwable $e) {
            $report['cost'] = ['php' => null, 'model' => $settings->effectiveModel()];
        }

        return $report;
    }

    /** Compare what the AI read with the payment. Pure apart from the duplicate lookups. */
    public function judge(MeetlyPayment $payment, array $read): array
    {
        $pay = MeetlySettings::pay();
        $checks = [];
        $add = function (string $key, string $label, ?bool $ok, string $detail, bool $hard = true) use (&$checks) {
            $checks[] = ['key' => $key, 'label' => $label, 'ok' => $ok, 'detail' => $detail, 'hard' => $hard];
        };
        $txt = fn ($v) => trim((string) ($v ?? ''));

        // 1. A receipt of a sent, successful payment, from GCash, Maya or a bank's app.
        $isReceipt = (bool) ($read['isReceipt'] ?? false);
        $app = strtolower($txt($read['app'] ?? ''));
        $isGcash = $app === 'gcash';
        $known = isset(self::APPS[$app]);
        $add('receipt', 'A payment receipt (GCash, Maya or a bank app)', $isReceipt && $known ? true : ($isReceipt ? null : false),
            ! $isReceipt ? 'This does not look like a payment receipt.'
                : ($known ? 'A '.self::APPS[$app].' '.str_replace('_', ' ', $txt($read['kind'] ?? 'receipt')).'.' : 'A receipt from '.($app ?: 'an app').' the AI does not know: checked by hand.'));
        $status = strtolower($txt($read['status'] ?? ''));
        $add('status', 'Sent successfully', in_array($status, ['success', 'successful', 'sent', 'completed'], true) ? true : ($status === '' || $status === 'unknown' ? null : false),
            $status === '' || $status === 'unknown' ? 'No status could be read.' : 'It says: '.$status.'.');

        // 2. No sign of editing, and the AI is sure.
        $signs = array_values(array_filter(array_map('strval', (array) ($read['editingSigns'] ?? [])),
            fn ($s) => trim($s) !== '' && ! GamesReceiptCheck::onlyAboutWhen($s)));
        $add('edits', 'No sign of editing', $signs ? false : true, $signs ? implode('; ', $signs) : 'Nothing looked altered.');
        $score = max(0, min(100, (int) ($read['authenticity'] ?? 0)));
        $add('sure', 'The AI is sure it is genuine', $score >= self::SURE ? true : null, 'It rates it '.$score.' out of 100 (needs '.self::SURE.').', false);

        // 3. The amount: the payment's, to the centavo.
        $amount = self::money($read['amountToRecipient'] ?? $read['amount'] ?? null);
        $want = (float) $payment->amount;
        $add('amount', 'The amount is ₱'.number_format($want, 2), $amount === null ? null : abs($amount - $want) < 0.01,
            $amount === null ? 'No amount could be read.' : 'The receipt shows ₱'.number_format($amount, 2).'.');

        // 4. The recipient: our number, or (when hidden) our masked name.
        $numOk = GamesReceipt::numberMatches($read['recipientNumber'] ?? null, (string) $pay['gcashNumber']);
        $nameRead = $read['recipientName'] ?? null;
        $nameOk = GamesReceipt::nameMatches($nameRead, MeetlySettings::receiptName(), $isGcash);
        $toGcash = (bool) preg_match('/g\s*cash|g\s*xchange/i', $txt($read['recipientBank'] ?? ''));
        if ($numOk === false) {
            $recipOk = false;
        } elseif ($numOk === true) {
            $recipOk = $nameOk === false ? ($isGcash ? false : null) : true;
        } else {
            $recipOk = $nameOk === true ? ($isGcash || $toGcash ? true : null) : ($nameOk === false ? false : null);
        }
        $add('recipient', 'Sent to our account (GCash '.MeetlySettings::spacedNumber().')', $recipOk,
            'Read: '.($txt($nameRead) ?: 'no name').', '.($txt($read['recipientNumber'] ?? '') ?: 'no number')
            .($txt($read['recipientBank'] ?? '') !== '' ? ', at '.$txt($read['recipientBank']) : '').'.');

        // 5. The reference: new, the one the buyer typed, of the app's shape.
        $ref = GamesReceipt::refKey($read['referenceNumber'] ?? null);
        $typed = GamesReceipt::refKey($payment->reference);
        $refUsed = $ref !== '' && self::referenceUsed($ref, $payment->id);
        $shapeOk = $isGcash ? (strlen($ref) === 13 && ctype_digit($ref)) : (strlen($ref) >= 6 && strlen($ref) <= 32);
        $typedOff = $typed !== '' && $typed !== $ref;
        $refOk = $ref === '' ? null : ($refUsed || ! $shapeOk ? false : ($typedOff ? ($isGcash ? false : null) : true));
        $add('ref', $isGcash ? 'A new Ref No. (13 digits)' : 'A new reference number', $refOk,
            $ref === '' ? 'No reference number could be read.'
                : ($refUsed ? 'Reference '.$ref.' was already used on another payment.'
                    : (! $shapeOk ? 'Reference '.$ref.($isGcash ? ' is not 13 digits.' : ' is not the shape of a reference (6 to 32 letters and digits).')
                        : ($typedOff ? 'The typed reference ('.$typed.') is not the one on the receipt ('.$ref.').' : 'Reference '.$ref.'.'))));

        // 5b. The sender, when the receipt shows a mobile number: the one the buyer said they paid from.
        $senderRead = $txt($read['senderNumber'] ?? '');
        if ($senderRead !== '' && $payment->senderNumber && preg_match('/^\s*(\+?\s*63|0)\s*9/', $senderRead)) {
            $senderOk = GamesReceipt::numberMatches($senderRead, (string) $payment->senderNumber);
            if ($senderOk !== null) {
                $add('sender', 'Sent from the number the buyer gave ('.MeetlySettings::spacedNumber($payment->senderNumber).')', $senderOk ? true : null,
                    'The receipt shows '.$senderRead.'.', false);
            }
        }

        // 6. The same file never sent before.
        $dupe = $payment->proofSha && MeetlyPayment::where('proofSha', $payment->proofSha)->where('id', '!=', $payment->id)->exists();
        $add('file', 'A receipt not sent before', ! $dupe, $dupe ? 'This exact file was already sent with another payment.' : 'First time this file is seen.');

        // 7. Paid after the checkout was opened, and not in the future.
        $when = self::when($read['dateTime'] ?? null);
        $opened = Carbon::parse($payment->created_at)->timezone('Asia/Manila');
        $timeOk = $when === null ? null : ($when->gte($opened->copy()->subMinutes(15)) && $when->lte(Carbon::now('Asia/Manila')->addMinutes(15)));
        $add('time', 'Paid after the checkout was opened', $timeOk,
            $when === null ? 'No date and time could be read.'
                : 'Paid '.$when->format('M j, Y g:i A').'; the checkout was opened '.$opened->format('M j, Y g:i A').'.');

        $hardNo = collect($checks)->contains(fn ($c) => $c['ok'] === false && $c['hard']);
        $unsure = collect($checks)->contains(fn ($c) => $c['ok'] !== true);
        $verdict = $hardNo ? 'fail' : ($unsure ? 'unsure' : 'pass');
        $summary = match ($verdict) {
            'pass' => 'Every check passed.',
            'fail' => 'Something on the receipt does not match this payment.',
            default => 'The AI could not confirm everything, so a person will look.',
        };

        return $this->report($verdict, $summary, $checks, [
            'app' => $app, 'kind' => $txt($read['kind'] ?? ''), 'status' => $status,
            'amount' => $amount, 'recipientName' => $txt($read['recipientName'] ?? ''), 'recipientNumber' => $txt($read['recipientNumber'] ?? ''),
            'recipientBank' => $txt($read['recipientBank'] ?? ''), 'senderName' => $txt($read['senderName'] ?? ''),
            'senderNumber' => $txt($read['senderNumber'] ?? ''),
            'ref' => $ref, 'dateTime' => $when?->toDateTimeString(), 'authenticity' => $score,
            'notes' => mb_substr($txt($read['notes'] ?? ''), 0, 500),
        ]);
    }

    /**
     * Whether a reference (as GamesReceipt::refKey) was already used: on another
     * Meetly payment (not cancelled or expired, whether typed or read by the AI),
     * on a web games payment, or on anee.io. A GCash reference is one transaction.
     */
    public static function referenceUsed(string $ref, ?int $paymentId = null): bool
    {
        if ($ref === '') {
            return false;
        }
        $here = MeetlyPayment::query()
            ->when($paymentId, fn ($q) => $q->where('id', '!=', $paymentId))
            ->whereNotIn('status', [MeetlyPayment::CANCELLED, MeetlyPayment::EXPIRED])
            ->where(fn ($q) => $q->where('referenceKey', $ref)->orWhere('aiVerdict', 'like', '%"ref":"'.$ref.'"%'))
            ->exists();
        if ($here) {
            return true;
        }

        $norm = fn (string $column) => "UPPER(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '.', ''))";
        try {
            if (Schema::hasTable('games_payments')
                && DB::table('games_payments')->where('status', '!=', 'expired')->whereRaw($norm('refNumber').' = ?', [$ref])->exists()) {
                return true;
            }
        } catch (\Throwable $e) {
            // Another module's table: never the reason a payment cannot go on.
        }
        try {
            return Schema::hasTable('as_orders')
                && DB::table('as_orders')->where('status', '!=', 'cancelled')->whereRaw($norm('refNumber').' = ?', [$ref])->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function prompt(): string
    {
        $now = Carbon::now('Asia/Manila');
        $extra = trim((string) MeetlySettings::pay()['receiptGuide']);
        $guide = GamesReceipt::GUIDE.($extra !== '' ? "\n\nMORE FROM THE OWNER:\n".$extra : '');
        $today = "\n\nTODAY\nIt is ".$now->format('l, F j, Y, g:i A').' in the Philippines (Asia/Manila, UTC+8). '
            .'Your own sense of the current date may be out of date: trust this one. Read the receipt\'s date and time exactly as printed. '
            .'Whether that date is right for this payment is checked by our system, so never list a date or a year as a sign of editing '
            .'because it seems to be in the future or the past, and do not lower your authenticity score for it.';

        return $guide.$today.<<<'TXT'


THE TASK
Read the attached image. Report ONLY what is visible. Do not correct or
complete anything. Reply with one JSON object and nothing else:

{
  "isReceipt": true or false,
  "app": "gcash" | "maya" | "bank" | "wallet" | "other" | "unknown",
  "kind": "express_send" | "qr_payment" | "instapay_transfer" | "bank_transfer" | "transaction_detail" | "sms" | "other",
  "status": "success" | "pending" | "failed" | "unknown",
  "amountToRecipient": number or null,
  "amount": number or null,
  "currency": "PHP" | "other",
  "recipientName": "as printed, keeping its masking" or null,
  "recipientNumber": "as printed, keeping its masking" or null,
  "recipientBank": "the destination bank or wallet as printed" or null,
  "senderName": "as printed" or null,
  "senderNumber": "the sender's mobile or account number as printed, keeping its masking" or null,
  "referenceNumber": "exactly as printed" or null,
  "dateTime": "YYYY-MM-DD HH:MM (24-hour, as printed, Philippine time)" or null,
  "editingSigns": ["each concrete sign of alteration you can point at"],
  "authenticity": 0-100,
  "notes": "one short sentence"
}
TXT;
    }

    private static function money(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $n = (float) preg_replace('/[^0-9.]/', '', (string) $v);

        return $n > 0 ? round($n, 2) : null;
    }

    private static function when(mixed $v): ?Carbon
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '') {
            return null;
        }
        try {
            return Carbon::parse($v, 'Asia/Manila');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function report(string $verdict, string $summary, array $checks, ?array $read): array
    {
        return array_filter([
            'verdict' => $verdict,
            'summary' => $summary,
            'checks' => $checks,
            'read' => $read,
            'at' => now()->toDateTimeString(),
        ], fn ($v) => $v !== null);
    }
}
