<?php

namespace App\Services\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * The client registry (meetly_clients) and the admin's client actions.
 *
 *   upsert()      POST /api/meetly/v1/clients: Meetly's description of one user
 *                 (profile, plan, end date, dates, usage stats). Status and notes
 *                 are never changed by it: those are decided here.
 *   ensure()      the row for a ref, made from a checkout when Meetly has not sent it yet
 *   setPlan()     an admin sets / extends / comps a plan     → client.plan
 *   setStatus()   an admin suspends or reactivates           → client.status
 *   grantHours()  an admin grants large-room hours (legacy)  → client.hours
 *   addCredits()  an admin adds or takes away credits        → client.credits
 *
 * The local row changes at once; the event goes to Meetly signed, with retries.
 */
class MeetlyClients
{
    public function __construct(private MeetlyCallbacks $callbacks) {}

    public function upsert(array $data): MeetlyClient
    {
        $ref = (string) $data['ref'];
        $stats = is_array($data['stats'] ?? null) ? $data['stats'] : [];
        $values = [
            'name' => self::short($data['name'] ?? null, 150),
            'email' => self::short($data['email'] ?? null, 191),
            'phone' => self::short($data['phone'] ?? null, 30),
            'plan' => self::short($data['plan'] ?? null, 20) ?? 'free',
            'planEndsAt' => MeetlyTime::parse($data['planEndsAt'] ?? null),
            'registeredAt' => MeetlyTime::parse($data['registeredAt'] ?? null),
            'lastSeenAt' => MeetlyTime::parse($data['lastSeenAt'] ?? null),
            'stats' => [
                'meetings' => max(0, (int) ($stats['meetings'] ?? 0)),
                'meetingMinutes' => max(0, (int) ($stats['meetingMinutes'] ?? 0)),
                'largeRoomMinutes' => max(0, (int) ($stats['largeRoomMinutes'] ?? 0)),
                'recordings' => max(0, (int) ($stats['recordings'] ?? 0)),
                'storageBytes' => max(0, (int) ($stats['storageBytes'] ?? 0)),
            ],
            'syncedAt' => MeetlyTime::now(),
            'delete_status' => 'active',
        ];

        $client = MeetlyClient::where('ref', $ref)->first();
        if ($client) {
            $client->update($values);

            return $client->fresh();
        }

        try {
            return MeetlyClient::create($values + ['ref' => $ref, 'status' => MeetlyClient::ACTIVE]);
        } catch (QueryException $e) {
            // Sent twice at once: the other request made it.
            $client = MeetlyClient::where('ref', $ref)->firstOrFail();
            $client->update($values);

            return $client->fresh();
        }
    }

    /** The row for a ref (made from a checkout's name and email when Meetly has not sent it yet). */
    public function ensure(string $ref, ?string $name, ?string $email): MeetlyClient
    {
        $client = MeetlyClient::where('ref', $ref)->first();
        if ($client) {
            $fill = [];
            if (! $client->name && self::short($name, 150)) {
                $fill['name'] = self::short($name, 150);
            }
            if (! $client->email && self::short($email, 191)) {
                $fill['email'] = self::short($email, 191);
            }
            if ($client->delete_status !== 'active') {
                $fill['delete_status'] = 'active';
            }
            if ($fill) {
                $client->update($fill);
            }

            return $client;
        }

        try {
            return MeetlyClient::create([
                'ref' => $ref,
                'name' => self::short($name, 150),
                'email' => self::short($email, 191),
                'plan' => 'free',
                'status' => MeetlyClient::ACTIVE,
                'delete_status' => 'active',
            ]);
        } catch (QueryException $e) {
            return MeetlyClient::where('ref', $ref)->firstOrFail();
        }
    }

    /** What POST /clients answers: {ref, status, note}. */
    public static function answer(MeetlyClient $client): array
    {
        return [
            'ref' => $client->ref,
            'status' => $client->status === MeetlyClient::SUSPENDED ? MeetlyClient::SUSPENDED : MeetlyClient::ACTIVE,
            'note' => $client->status === MeetlyClient::SUSPENDED && $client->statusReason ? $client->statusReason : null,
        ];
    }

    public function setPlan(MeetlyClient $client, string $plan, ?Carbon $endsAt, string $reason, ?int $by = null): ?MeetlyEvent
    {
        $endsAt = $plan === 'free' ? null : $endsAt;
        $client->update(['plan' => $plan, 'planEndsAt' => $endsAt]);

        return $this->callbacks->clientPlan($client->ref, $plan, $endsAt ? MeetlyTime::iso($endsAt) : null, $reason, $by);
    }

    public function setStatus(MeetlyClient $client, string $status, string $reason, ?int $by = null): ?MeetlyEvent
    {
        $client->update([
            'status' => $status,
            'statusReason' => $status === MeetlyClient::SUSPENDED ? mb_substr($reason, 0, 500) : null,
        ]);

        return $this->callbacks->clientStatus($client->ref, $status, $reason, $by);
    }

    public function grantHours(MeetlyClient $client, int $hours, int $validDays, string $reason, ?int $by = null): ?MeetlyEvent
    {
        return $this->callbacks->clientHours($client->ref, $hours, $validDays, $reason, $by);
    }

    /** $credits > 0 adds them (valid $validDays days); $credits < 0 takes unused ones away in Meetly. */
    public function addCredits(MeetlyClient $client, int $credits, int $validDays, string $reason, ?int $by = null): ?MeetlyEvent
    {
        return $this->callbacks->clientCredits($client->ref, $credits, $validDays, $reason, $by);
    }

    /** What a client has paid in total (paid payments). */
    public static function lifetimePaid(string $ref): float
    {
        return (float) MeetlyPayment::active()->where('ref', $ref)->where('status', MeetlyPayment::PAID)->sum('amount');
    }

    private static function short($value, int $max): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
