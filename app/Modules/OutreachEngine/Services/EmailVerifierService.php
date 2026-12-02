<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checks whether an address will actually accept mail, via Reoon Email Verifier.
 *
 * This is the "Check the email" step of Lead Finder > Email Flow: every address
 * found (by the website pass, the AI research or by hand) goes through it before
 * Email 1, because a bounce is not free - it flips the lead to 'bounced', and
 * enough of them cost the sending domain its reputation.
 *
 * The key: one saved in Lead Finder > Settings, else REOON_API from the
 * environment (config('outreach.reoon.api_key'); set in Laravel Cloud 2026-12-03).
 *
 * Only a confirmed-deliverable address sets isEmailValid. Reoon's other verdicts
 * are recorded but not promoted:
 *
 *   catch_all     the server accepts everything, so the mailbox is unproven
 *   role_account  info@ / sales@ - real, but routinely unread and quick to
 *                 attract a spam complaint
 *   disposable    a throwaway domain
 *   disabled      the mailbox exists but is switched off
 *   inbox_full    real, but currently refusing mail
 *   spamtrap      never send - this is what burns a sending domain
 *   unknown       the server would not say
 *
 * Quick mode answers valid / invalid / disposable / spamtrap; power mode answers
 * safe / invalid / disabled / disposable / inbox_full / catch_all / role_account /
 * spamtrap / unknown (Reoon's API documentation, read 2026-12-03). Anything else
 * - notably {"status":"error","reason":...}, Reoon's error shape - is NOT a
 * verdict: before 2026-12-03 it would have been stored as the verdict "error"
 * and the address held back for good.
 *
 * Failures come in three kinds. An account problem (bad key, no credits, too
 * many requests) says nothing about the address: the lead goes back to the
 * queue without losing an attempt, the pass stops, and checking pauses for a
 * while (pauseInfo(), shown on the Email Flow). A server error (HTTP 5xx; a
 * gateway timing out on a slow mail server is the usual one) or our own
 * timeout is about that address: it uses an attempt, and the queue moves on -
 * unless every call of the round failed that way, which is an outage: no
 * attempt is used and checking pauses briefly. Retried addresses go to the back
 * of the queue (attempts first), so one bad address never blocks the rest.
 * (2026-12-03: the first live run paused on "Reoon answered HTTP 5xx" because
 * every 5xx used to count as an account problem, retrying the same address.)
 */
class EmailVerifierService
{
    const ENDPOINT = 'https://emailverifier.reoon.com/api/v1/verify';

    const BALANCE_ENDPOINT = 'https://emailverifier.reoon.com/api/v1/check-account-balance/';

    /** Default seconds per call; power mode can take over a minute. */
    const TIMEOUT_SECONDS = 90;

    /** Verdicts that mean "send to this": quick mode's "valid", power mode's "safe". */
    const GOOD_RESULTS = ['valid', 'safe'];

    /** Every verdict Reoon documents. Anything else is an error, not a verdict. */
    const VERDICTS = ['valid', 'safe', 'invalid', 'disabled', 'disposable', 'inbox_full', 'catch_all', 'role_account', 'spamtrap', 'unknown'];

    /** Give up on an address after this many timed-out calls about it. */
    const MAX_ATTEMPTS = 3;

    /** How long checking waits after an account problem (key, credits). */
    const PAUSE_MINUTES = 15;

    /** How long checking waits after Reoon itself failed every call of a round, or said "too many requests". */
    const OUTAGE_PAUSE_MINUTES = 5;

    /** Plain words for the server errors seen in front of Reoon. */
    const SERVER_ERRORS = [
        500 => 'Reoon had an internal error', 502 => 'bad gateway', 503 => 'Reoon is unavailable', 504 => 'gateway timeout: the mail server was too slow',
        520 => 'unknown error', 521 => 'Reoon is down', 522 => 'connection timed out', 523 => 'Reoon is unreachable', 524 => 'timeout: the mail server was too slow',
    ];

    protected OutreachSetting $settings;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
    }

    // ==================== KEY AND STATE ====================

    /** The key to use: one saved in Settings, else REOON_API from the environment. */
    public function apiKey(): string
    {
        $saved = trim((string) $this->settings->reoonApiKey);

        return $saved !== '' ? $saved : trim((string) config('outreach.reoon.api_key'));
    }

    /** Where the key comes from: 'settings', 'environment' or null (none). */
    public function keySource(): ?string
    {
        if (trim((string) $this->settings->reoonApiKey) !== '') {
            return 'settings';
        }

        return trim((string) config('outreach.reoon.api_key')) !== '' ? 'environment' : null;
    }

    /** Is there a key to verify with, and is verification switched on? */
    public function isConfigured(): bool
    {
        return $this->verificationEnabled() && $this->apiKey() !== '';
    }

    /** Has the admin asked for verification at all? */
    public function verificationEnabled(): bool
    {
        return (bool) ($this->settings->verificationEnabled ?? true);
    }

    /** Which Reoon mode to call. */
    public function mode(): string
    {
        $mode = strtolower(trim((string) ($this->settings->verifierMode ?? 'power')));

        return in_array($mode, ['quick', 'power'], true) ? $mode : 'power';
    }

    protected function timeout(): int
    {
        return max(10, (int) config('outreach.reoon.timeout_seconds', self::TIMEOUT_SECONDS));
    }

    public function concurrency(): int
    {
        // Reoon: "You should not verify continuously in more than 5 threads".
        return max(1, min(5, (int) config('outreach.reoon.concurrency', 3)));
    }

    protected function pauseKey(): string
    {
        return 'outreach:reoon-pause:' . (int) $this->settings->usersId;
    }

    /** ['until' => ISO time, 'reason' => text] while checking waits after an account problem, else null. */
    public function pauseInfo(): ?array
    {
        $pause = Cache::get($this->pauseKey());

        return is_array($pause) ? $pause : null;
    }

    public function pause(string $reason, int $minutes = self::PAUSE_MINUTES): void
    {
        Cache::put($this->pauseKey(), [
            'until' => now('Asia/Manila')->addMinutes($minutes)->toIso8601String(),
            'reason' => mb_substr($reason, 0, 300),
        ], now()->addMinutes($minutes));
    }

    /**
     * Before a round: no credits, or an inactive key, pause with a clear reason
     * instead of calling (the balance call is free and cached).
     */
    public function preflight(): ?string
    {
        $b = $this->balance();
        if (!$b['ok']) {
            return null; // the balance call failing says little; the round finds out for itself
        }
        if (!$b['active']) {
            $reason = 'Reoon says this API key is not active.';
            $this->pause($reason);

            return $reason;
        }
        if ((int) $b['total'] <= 0) {
            $reason = 'Your Reoon account has no credits left (0 daily, 0 instant). Add credits at reoon.com; checking resumes by itself.';
            $this->pause($reason);

            return $reason;
        }

        return null;
    }

    public function clearPause(): void
    {
        Cache::forget($this->pauseKey());
    }

    // ==================== ONE ADDRESS ====================

    /**
     * Verify one address. Never throws: a verifier outage must not take down the
     * cron tick that called it.
     *
     * @return array{ok:bool,result:?string,valid:bool,raw:array,error:?string,kind:string}
     *   kind: verdict | account (key, credits, limits) | server (Reoon's HTTP 5xx) | address (our timeout)
     */
    public function verify(string $email): array
    {
        $email = trim($email);

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // No need to spend a credit on something that cannot be an address.
            return $this->verdict('invalid', []);
        }

        if ($this->apiKey() === '') {
            return $this->failure('account', 'No Reoon API key: set REOON_API in the environment or save one in Lead Finder > Settings.');
        }

        try {
            $response = Http::timeout($this->timeout())->get(self::ENDPOINT, $this->query($email));

            return $this->interpret($response);
        } catch (\Throwable $e) {
            return $this->fromException($e, $email);
        }
    }

    /**
     * Verify one lead and write the outcome to it.
     *
     * @return array{ok:bool,result:?string,valid:bool,error:?string,kind:string}
     */
    public function verifyLead(OutreachLead $lead): array
    {
        $lead->forceFill(['verificationStatus' => OutreachLead::VERIFY_PROCESSING])->save();

        return $this->store($lead, $this->verify((string) $lead->email));
    }

    // ==================== MANY ADDRESSES ====================

    /**
     * Verify leads up to concurrency() at a time (Reoon allows 5), stopping at
     * an account problem or when $deadline (a microtime) passes.
     *
     * @param  iterable<OutreachLead>  $leads
     * @return array{checked:int,valid:int,rejected:int,failed:int,stopped:?string}
     */
    public function verifyLeads(iterable $leads, ?float $deadline = null): array
    {
        $tally = ['checked' => 0, 'valid' => 0, 'rejected' => 0, 'failed' => 0, 'stopped' => null];
        $queue = is_array($leads) ? $leads : collect($leads)->all();

        foreach (array_chunk($queue, $this->concurrency()) as $chunk) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }

            $byEmail = [];
            $outcomes = [];

            foreach ($chunk as $i => $lead) {
                $lead->forceFill(['verificationStatus' => OutreachLead::VERIFY_PROCESSING])->save();
                $email = trim((string) $lead->email);

                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $outcomes[$i] = $this->verdict('invalid', []);
                } else {
                    $byEmail[$i] = $email;
                }
            }

            if ($byEmail !== []) {
                $timeout = $this->timeout();
                $responses = Http::pool(function (Pool $pool) use ($byEmail, $timeout) {
                    $calls = [];
                    foreach ($byEmail as $i => $email) {
                        $calls[] = $pool->as((string) $i)->timeout($timeout)->get(self::ENDPOINT, $this->query($email));
                    }

                    return $calls;
                });

                foreach ($byEmail as $i => $email) {
                    $r = $responses[(string) $i] ?? null;
                    $outcomes[$i] = $r instanceof Response ? $this->interpret($r)
                        : $this->fromException($r instanceof \Throwable ? $r : new \RuntimeException('No answer from the verifier.'), $email);
                }
            }

            // Every call of the round failed on Reoon's side: an outage, not these addresses.
            $serverFails = count(array_filter($outcomes, fn ($o) => !$o['ok'] && in_array($o['kind'], ['server', 'address'], true)));
            $outage = count($outcomes) >= 2 && $serverFails === count($outcomes);

            $accountProblem = null;
            foreach ($chunk as $i => $lead) {
                $outcome = $outcomes[$i];
                $this->store($lead, $outcome, !$outage);
                $tally['checked']++;

                if (!$outcome['ok']) {
                    $tally['failed']++;
                    if ($outcome['kind'] === 'account') {
                        $accountProblem = $outcome['error'];
                    }
                } elseif ($outcome['valid']) {
                    $tally['valid']++;
                } else {
                    $tally['rejected']++;
                }
            }

            if ($accountProblem !== null) {
                $rate = stripos($accountProblem, 'too many') !== false;
                $this->pause($accountProblem, $rate ? self::OUTAGE_PAUSE_MINUTES : self::PAUSE_MINUTES);
                $tally['stopped'] = $accountProblem;
                break;
            }
            if ($outage) {
                $reason = 'Reoon failed every check of a round: ' . $outcomes[array_key_first($outcomes)]['error'];
                $this->pause($reason, self::OUTAGE_PAUSE_MINUTES);
                $tally['stopped'] = $reason;
                break;
            }
        }

        if ($tally['stopped'] === null && $tally['checked'] > 0) {
            $this->clearPause();
        }

        return $tally;
    }

    // ==================== CREDITS ====================

    /**
     * Credits left on the Reoon account (free to ask; cached a few minutes).
     *
     * @return array{ok:bool,daily:?int,instant:?int,total:?int,active:bool,error:?string}
     */
    public function balance(bool $fresh = false): array
    {
        $key = $this->apiKey();
        if ($key === '') {
            return ['ok' => false, 'daily' => null, 'instant' => null, 'total' => null, 'active' => false, 'error' => 'No Reoon API key.'];
        }

        $cacheKey = 'outreach:reoon-balance:' . substr(hash('sha256', $key), 0, 16);
        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($key) {
            try {
                $res = Http::timeout(15)->get(self::BALANCE_ENDPOINT, ['key' => $key]);
                $body = $res->json();
                if (!$res->successful() || !is_array($body) || strtolower((string) ($body['status'] ?? '')) !== 'success') {
                    $reason = is_array($body) ? (string) ($body['reason'] ?? $body['message'] ?? '') : '';

                    return ['ok' => false, 'daily' => null, 'instant' => null, 'total' => null, 'active' => false,
                        'error' => $reason !== '' ? 'Reoon: ' . mb_substr($reason, 0, 200) : 'Reoon answered HTTP ' . $res->status() . '.'];
                }
                $daily = isset($body['remaining_daily_credits']) ? (int) $body['remaining_daily_credits'] : null;
                $instant = isset($body['remaining_instant_credits']) ? (int) $body['remaining_instant_credits'] : null;

                return ['ok' => true, 'daily' => $daily, 'instant' => $instant, 'total' => (int) $daily + (int) $instant,
                    'active' => strtolower((string) ($body['api_status'] ?? 'active')) === 'active', 'error' => null];
            } catch (\Throwable $e) {
                return ['ok' => false, 'daily' => null, 'instant' => null, 'total' => null, 'active' => false,
                    'error' => 'Could not reach Reoon: ' . mb_substr($e->getMessage(), 0, 150)];
            }
        });
    }

    /**
     * Check the key without spending it on a real lead (the balance call is
     * free; falls back to verifying test@example.com when it does not answer).
     *
     * @return array{success:bool,message:string,raw:array}
     */
    public function testConnection(): array
    {
        if ($this->apiKey() === '') {
            return ['success' => false, 'message' => 'No Reoon API key: set REOON_API in the environment or save one here.', 'raw' => []];
        }

        $from = $this->keySource() === 'environment' ? ' (key from the REOON_API environment variable)' : '';
        $balance = $this->balance(true);
        if ($balance['ok']) {
            return [
                'success' => $balance['active'],
                'message' => ($balance['active'] ? 'Connected' : 'Reoon says this API key is not active') . $from . '. Credits left: '
                    . number_format((int) $balance['total']) . ' (' . number_format((int) $balance['daily']) . ' daily, ' . number_format((int) $balance['instant']) . ' instant).',
                'raw' => $balance,
            ];
        }

        $outcome = $this->verify('test@example.com');
        if (!$outcome['ok']) {
            return ['success' => false, 'message' => (string) $outcome['error'], 'raw' => $outcome['raw']];
        }

        return ['success' => true, 'message' => 'Connected' . $from . '. The verifier answered "' . $outcome['result'] . '" for the test address.', 'raw' => $outcome['raw']];
    }

    // ==================== INTERNALS ====================

    protected function query(string $email): array
    {
        return ['email' => $email, 'key' => $this->apiKey(), 'mode' => $this->mode()];
    }

    /** A Reoon answer: a verdict, or an account problem (HTTP error, error body, unknown status). */
    protected function interpret(Response $response): array
    {
        $body = $response->json();

        if (!$response->successful()) {
            $code = $response->status();
            $reason = is_array($body) ? (string) ($body['reason'] ?? $body['message'] ?? $body['error'] ?? '') : '';
            if ($reason === '' && preg_match('/error code:?\s*(\d{3})/i', (string) $response->body(), $m)) {
                $reason = 'error code ' . $m[1]; // a gateway's own page (Cloudflare)
            }
            $credits = stripos($reason, 'credit') !== false || stripos($reason, 'balance') !== false || $code === 402;
            if ($code >= 500 && !$credits) {
                $words = self::SERVER_ERRORS[$code] ?? 'server error';
                $extra = $reason !== '' && stripos($reason, 'error code') === false ? ' - ' . mb_substr($reason, 0, 160) : '';

                return $this->failure('server', 'Reoon answered HTTP ' . $code . ' (' . $words . ')' . $extra . '.', is_array($body) ? $body : []);
            }
            $hint = in_array($code, [401, 403], true) ? ' Check the API key.' : ($code === 429 ? ' Too many requests.' : '');

            return $this->failure('account', 'Reoon answered HTTP ' . $code . ($reason !== '' ? ': ' . mb_substr($reason, 0, 200) : '.') . $hint, is_array($body) ? $body : []);
        }

        if (!is_array($body)) {
            return $this->failure('account', 'Reoon answered with something that is not JSON.');
        }

        $status = str_replace('-', '_', strtolower(trim((string) ($body['status'] ?? ''))));
        if (!empty($body['error']) || $status === 'error' || ($status !== '' && !in_array($status, self::VERDICTS, true))) {
            $reason = (string) ($body['reason'] ?? (is_string($body['error'] ?? null) ? $body['error'] : '') ?: ($body['message'] ?? ''));

            return $this->failure('account', 'Reoon: ' . ($reason !== '' ? mb_substr($reason, 0, 200) : 'it reported an error (' . ($status ?: 'no status') . ').'), $body);
        }

        // A verdict spent a Reoon credit; the failures above did not.
        ApiUsageService::record((int) $this->settings->usersId, OutreachApiUsage::API_EMAIL_VERIFY);

        return $this->verdict($status !== '' ? $status : $this->readFlags($body), $body);
    }

    protected function fromException(\Throwable $e, string $email): array
    {
        Log::warning('[OutreachEngine] Email verification call failed: ' . $e->getMessage(), ['email' => $email]);
        $timedOut = $e instanceof ConnectionException && stripos($e->getMessage(), 'timed out') !== false;

        // A timeout is usually this address's mail server being slow; anything else is the connection.
        return $this->failure($timedOut ? 'address' : 'account', ($timedOut ? 'Reoon took too long on this address: ' : 'Could not reach Reoon: ') . mb_substr($e->getMessage(), 0, 200));
    }

    protected function verdict(string $result, array $raw): array
    {
        return ['ok' => true, 'result' => $result, 'valid' => in_array($result, self::GOOD_RESULTS, true), 'raw' => $raw, 'error' => null, 'kind' => 'verdict'];
    }

    protected function failure(string $kind, string $error, array $raw = []): array
    {
        return ['ok' => false, 'result' => null, 'valid' => false, 'raw' => $raw, 'error' => $error, 'kind' => $kind];
    }

    /**
     * Writes an outcome to the lead. An account problem puts it back in the
     * queue without using an attempt; a timeout about it uses one.
     */
    protected function store(OutreachLead $lead, array $outcome, bool $countAttempt = true): array
    {
        if (!$outcome['ok']) {
            $attempts = (int) $lead->verificationAttempts + ($countAttempt && in_array($outcome['kind'], ['address', 'server'], true) ? 1 : 0);
            $lead->forceFill([
                'verificationAttempts' => $attempts,
                'verificationStatus' => $attempts >= self::MAX_ATTEMPTS ? OutreachLead::VERIFY_FAILED : OutreachLead::VERIFY_PENDING,
                'verificationError' => mb_substr((string) $outcome['error'], 0, 500),
            ])->save();

            return ['ok' => false, 'result' => null, 'valid' => false, 'error' => $outcome['error'], 'kind' => $outcome['kind']];
        }

        $lead->forceFill([
            'verificationStatus' => OutreachLead::VERIFY_VERIFIED,
            'verificationResult' => mb_substr((string) $outcome['result'], 0, 40),
            'verificationAttempts' => (int) $lead->verificationAttempts + 1,
            'isEmailValid' => $outcome['valid'],
            'verifiedAt' => now('Asia/Manila'),
            'verificationError' => null,
        ])->save();

        return ['ok' => true, 'result' => $outcome['result'], 'valid' => $outcome['valid'], 'error' => null, 'kind' => 'verdict'];
    }

    /**
     * A verdict rebuilt from the flags when there is no status field, rather
     * than throwing a paid call away. is_safe_to_send (power mode) first.
     *
     * @param  array<string, mixed>  $body
     */
    protected function readFlags(array $body): string
    {
        if (array_key_exists('is_safe_to_send', $body)) {
            return $body['is_safe_to_send'] ? 'safe' : 'invalid';
        }
        foreach (['is_spamtrap' => 'spamtrap', 'is_disposable' => 'disposable', 'is_disabled' => 'disabled', 'has_inbox_full' => 'inbox_full',
            'is_catch_all' => 'catch_all', 'is_role_account' => 'role_account'] as $flag => $verdict) {
            if (!empty($body[$flag]) && $body[$flag] !== 'None') {
                return $verdict;
            }
        }
        if (array_key_exists('is_deliverable', $body)) {
            return $body['is_deliverable'] ? 'safe' : 'invalid';
        }
        if (array_key_exists('is_valid_syntax', $body) && !$body['is_valid_syntax']) {
            return 'invalid';
        }

        return 'unknown';
    }
}
