<?php

namespace App\Services\Meetly;

use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Events to Meetly: a signed POST {MEETLY_APP_URL}/api/axis/v1/events with
 * body {id: "evt_<uuid>", type, occurredAt, data} (the contract's AXIS → Meetly §1).
 *
 *   payment.updated  data = the Payment (MeetlyPayments::view), whenever a
 *                    payment's status becomes paid, rejected or review
 *   client.plan      {ref, plan, endsAt|null, reason}   an admin set a plan
 *   client.status    {ref, status, reason}              suspended / active again
 *   client.hours     {ref, hours, validDays, reason}    large-room hours granted (legacy)
 *   client.credits   {ref, credits, validDays, reason}  credits added (credits > 0) or taken away (< 0)
 *
 * Every event is a meetly_events row first (the body kept exactly as sent, so
 * a retry carries the same id: Meetly is idempotent by id), then delivered at
 * once: in the admin's request, or after the response when Meetly itself made
 * the request (it could be waiting on us). A failed delivery is tried again
 * on config('meetly.callback_retry_minutes') (1 min, 5 min, 30 min, 2 h, 12 h)
 * by `meetly:run`, then left "failed" (Resend makes a new event).
 *
 * Never throws.
 */
class MeetlyCallbacks
{
    public const PATH = '/api/axis/v1/events';

    public function configured(): bool
    {
        return (string) config('meetly.app_url', '') !== '' && trim((string) config('meetly.api_token', '')) !== '';
    }

    public function paymentUpdated(MeetlyPayment $payment, bool $defer = false, ?int $by = null): ?MeetlyEvent
    {
        return $this->emit('payment.updated', MeetlyPayments::view($payment), $payment->id, $payment->ref, $defer, $by);
    }

    public function clientPlan(string $ref, string $plan, ?string $endsAt, string $reason, ?int $by = null): ?MeetlyEvent
    {
        return $this->emit('client.plan', ['ref' => $ref, 'plan' => $plan, 'endsAt' => $endsAt, 'reason' => $reason], null, $ref, false, $by);
    }

    public function clientStatus(string $ref, string $status, string $reason, ?int $by = null): ?MeetlyEvent
    {
        return $this->emit('client.status', ['ref' => $ref, 'status' => $status, 'reason' => $reason], null, $ref, false, $by);
    }

    public function clientHours(string $ref, int $hours, int $validDays, string $reason, ?int $by = null): ?MeetlyEvent
    {
        return $this->emit('client.hours', ['ref' => $ref, 'hours' => $hours, 'validDays' => $validDays, 'reason' => $reason], null, $ref, false, $by);
    }

    /** Credits added ($credits > 0, valid $validDays days) or taken away ($credits < 0, unused ones only). */
    public function clientCredits(string $ref, int $credits, int $validDays, string $reason, ?int $by = null): ?MeetlyEvent
    {
        return $this->emit('client.credits', ['ref' => $ref, 'credits' => $credits, 'validDays' => $validDays, 'reason' => $reason], null, $ref, false, $by);
    }

    /** Make the event and deliver it (now, or after the response with $defer). */
    public function emit(string $type, array $data, ?int $paymentId, ?string $ref, bool $defer = false, ?int $by = null): ?MeetlyEvent
    {
        try {
            $body = [
                'id' => 'evt_'.Str::uuid(),
                'type' => $type,
                'occurredAt' => MeetlyTime::now()->toIso8601String(),
                'data' => $data,
            ];
            $event = MeetlyEvent::create([
                'eventId' => $body['id'],
                'type' => $type,
                'paymentId' => $paymentId,
                'clientRef' => $ref !== null ? mb_substr($ref, 0, 64) : null,
                'body' => (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'status' => MeetlyEvent::PENDING,
                'attempts' => 0,
                // A deferred delivery the request never got to is picked up by meetly:run.
                'nextAttemptAt' => $defer ? MeetlyTime::now()->addMinute() : MeetlyTime::now(),
                'createdBy' => $by,
                'delete_status' => 'active',
            ]);
            $this->mirror($event);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        if ($defer) {
            $id = $event->id;
            dispatch(function () use ($id) {
                $event = MeetlyEvent::find($id);
                if ($event && $event->status === MeetlyEvent::PENDING && $event->attempts === 0) {
                    app(MeetlyCallbacks::class)->deliver($event);
                }
            })->afterResponse();

            return $event;
        }

        return $this->deliver($event);
    }

    /** One delivery attempt: delivered, or the next retry booked (or failed when the schedule is used up). */
    public function deliver(MeetlyEvent $event): MeetlyEvent
    {
        if ($event->status === MeetlyEvent::DELIVERED) {
            return $event;
        }

        $base = rtrim((string) config('meetly.app_url', ''), '/');
        $secret = trim((string) config('meetly.api_token', ''));
        $started = microtime(true);
        $status = null;
        $error = null;

        if ($base === '' || $secret === '') {
            $error = 'Meetly is not linked yet: set MEETLY_APP_URL and MEETLY_API_TOKEN.';
        } else {
            $json = (string) $event->body;
            $headers = MeetlySignature::headers($secret, 'POST', self::PATH, $json);
            try {
                $response = Http::withHeaders($headers)
                    ->connectTimeout(min(5, $this->timeout()))
                    ->timeout($this->timeout())
                    ->withOptions(['allow_redirects' => false])
                    ->withBody($json, 'application/json')
                    ->post($base.self::PATH);
                $status = $response->status();
                $decoded = $response->json();
                if (! $response->successful()) {
                    $said = is_array($decoded) ? trim((string) ($decoded['message'] ?? '')) : '';
                    $error = $status === 401
                        ? 'Meetly refused the signature: check MEETLY_API_TOKEN and both servers\' clocks.'
                        : 'Meetly answered '.$status.($said !== '' ? ': '.$said : '.');
                } elseif (is_array($decoded) && ($decoded['ok'] ?? true) === false) {
                    $error = 'Meetly did not accept it: '.trim((string) ($decoded['message'] ?? 'ok was false'));
                }
                MeetlyApiLog::record('out', 'POST', self::PATH, $status, $error ? 'event_failed' : null, $this->ms($started),
                    ['note' => $event->type, 'request_id' => $headers[MeetlySignature::HEADER_REQUEST_ID]]);
            } catch (\Throwable $e) {
                if (class_exists(\Illuminate\Http\Client\StrayRequestException::class) && $e instanceof \Illuminate\Http\Client\StrayRequestException) {
                    throw $e; // Tests only: a call nobody faked must fail the test.
                }
                $error = 'Meetly is not reachable just now.';
                MeetlyApiLog::record('out', 'POST', self::PATH, null, 'unreachable', $this->ms($started),
                    ['note' => $event->type, 'request_id' => $headers[MeetlySignature::HEADER_REQUEST_ID]]);
            }
        }

        return $this->record($event, $status, $error, $this->ms($started));
    }

    /** meetly:run: deliveries whose retry is due (each claimed first, so two runs never send one twice). */
    public function retryDue(int $limit = 50): array
    {
        $done = ['delivered' => 0, 'failed' => 0, 'waiting' => 0];
        try {
            $due = MeetlyEvent::active()->where('status', MeetlyEvent::PENDING)
                ->whereNotNull('nextAttemptAt')->where('nextAttemptAt', '<=', MeetlyTime::now())
                ->orderBy('nextAttemptAt')->limit($limit)->get();
        } catch (\Throwable $e) {
            return $done;
        }

        foreach ($due as $event) {
            $claimed = MeetlyEvent::whereKey($event->id)->where('status', MeetlyEvent::PENDING)
                ->where('nextAttemptAt', '<=', MeetlyTime::now())
                ->update(['nextAttemptAt' => MeetlyTime::now()->addMinutes(2)]);
            if (! $claimed) {
                continue;
            }
            $after = $this->deliver($event->fresh());
            $key = $after->status === MeetlyEvent::DELIVERED ? 'delivered' : ($after->status === MeetlyEvent::FAILED ? 'failed' : 'waiting');
            $done[$key]++;
        }

        return $done;
    }

    /** Resend a payment's state as a NEW event (a fresh id, so Meetly does not drop it as seen). */
    public function resendPayment(MeetlyPayment $payment, ?int $by = null): ?MeetlyEvent
    {
        return $this->paymentUpdated($payment->fresh(), false, $by);
    }

    /** The minutes before retry n (1-based); null when the schedule is used up. */
    public static function retryDelay(int $failedAttempts): ?int
    {
        $schedule = array_values(array_map('intval', (array) config('meetly.callback_retry_minutes', [1, 5, 30, 120, 720])));

        return $schedule[$failedAttempts - 1] ?? null;
    }

    // ------------------------------------------------------------------

    private function record(MeetlyEvent $event, ?int $status, ?string $error, int $ms): MeetlyEvent
    {
        $now = MeetlyTime::now();
        $attempts = (int) $event->attempts + 1;
        $log = array_slice(array_merge((array) ($event->attemptLog ?? []), [[
            'at' => $now->toIso8601String(), 'status' => $status, 'error' => $error, 'ms' => $ms,
        ]]), -10);

        if ($error === null) {
            $changes = ['status' => MeetlyEvent::DELIVERED, 'deliveredAt' => $now, 'nextAttemptAt' => null, 'lastError' => null];
        } else {
            $delay = self::retryDelay($attempts);
            $changes = $delay === null
                ? ['status' => MeetlyEvent::FAILED, 'nextAttemptAt' => null, 'lastError' => mb_substr($error, 0, 1000)]
                : ['status' => MeetlyEvent::PENDING, 'nextAttemptAt' => $now->copy()->addMinutes($delay), 'lastError' => mb_substr($error, 0, 1000)];
        }

        try {
            $event->forceFill($changes + [
                'attempts' => $attempts,
                'lastHttpStatus' => $status,
                'lastAttemptAt' => $now,
                'attemptLog' => $log,
            ])->save();
            $this->mirror($event);
        } catch (\Throwable $e) {
            report($e);
        }

        return $event;
    }

    /** A payment shows how its latest payment.updated went. */
    private function mirror(MeetlyEvent $event): void
    {
        if (! $event->paymentId || $event->type !== 'payment.updated') {
            return;
        }
        $latest = MeetlyEvent::where('paymentId', $event->paymentId)->where('type', 'payment.updated')->max('id');
        if ((int) $latest !== (int) $event->id) {
            return;
        }
        MeetlyPayment::whereKey($event->paymentId)->toBase()->update([
            'callbackStatus' => $event->status,
            'callbackAttempts' => (int) $event->attempts,
            'callbackLastError' => $event->lastError,
            'callbackNextAt' => $event->nextAttemptAt?->format('Y-m-d H:i:s'),
        ]);
    }

    private function timeout(): int
    {
        return max(1, (int) config('meetly.callback_timeout', 8));
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
