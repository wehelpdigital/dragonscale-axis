<?php

namespace App\Http\Controllers\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyEvent;
use App\Models\MeetlyPayment;
use App\Models\MeetlySupportTicket;
use App\Services\Meetly\MeetlyApp;
use App\Services\Meetly\MeetlyClients;
use App\Services\Meetly\MeetlySettings;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Yajra\DataTables\Facades\DataTables;

/**
 * Meetly > Clients: every Meetly user as Meetly last described them, a client
 * page with their live usage (read from Meetly's GET /clients/{ref}, Meetly
 * being down never breaks the page), their payments and the events sent, and
 * the actions: set a plan and end date (client.plan), suspend / reactivate
 * (client.status), add or take away webinar time (client.hours), admin notes.
 */
class MeetlyClientsController extends MeetlyController
{
    public const ACTIONS = ['plan', 'suspend', 'activate', 'hours', 'notes'];

    public function __construct(private MeetlyClients $clients) {}

    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Clients');
        }

        $base = MeetlyClient::active();

        return view('meetly.clients', [
            'stats' => [
                'clients' => (clone $base)->count(),
                'paying' => (clone $base)->paying()->count(),
                'suspended' => (clone $base)->where('status', MeetlyClient::SUSPENDED)->count(),
                'new7' => (clone $base)->where('registeredAt', '>=', MeetlyTime::now()->subDays(7))->count(),
            ],
            'plans' => MeetlySettings::plans(),
        ]);
    }

    /** DataTables (server-side) rows. */
    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The Meetly tables are not installed yet.', 503);
        }

        $paid = DB::table('meetly_payments')->select('ref', DB::raw('SUM(amount) as lifetimePaid'))
            ->where('delete_status', 'active')->where('status', MeetlyPayment::PAID)->groupBy('ref');

        $query = MeetlyClient::query()
            ->from('meetly_clients')
            ->leftJoinSub($paid, 'mp', 'mp.ref', '=', 'meetly_clients.ref')
            ->select('meetly_clients.*', DB::raw('COALESCE(mp.lifetimePaid, 0) as lifetimePaid'))
            ->where('meetly_clients.delete_status', 'active');

        $search = trim((string) $request->input('searchFilter', ''));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('meetly_clients.name', 'like', '%'.$search.'%')
                ->orWhere('meetly_clients.email', 'like', '%'.$search.'%')
                ->orWhere('meetly_clients.ref', 'like', '%'.$search.'%'));
        }
        $plan = (string) $request->input('plan', '');
        if ($plan !== '') {
            $query->where('meetly_clients.plan', $plan);
        }
        $status = (string) $request->input('status', '');
        if (isset(MeetlyClient::STATUSES[$status])) {
            $query->where('meetly_clients.status', $status);
        }

        $plans = MeetlySettings::plans();

        return DataTables::of($query)
            ->filterColumn('lifetimePaid', fn () => null)
            ->orderColumn('lifetimePaid', 'lifetimePaid $1')
            ->addColumn('planLabel', fn (MeetlyClient $c) => $plans[$c->plan]['name'] ?? ucfirst((string) $c->plan))
            ->addColumn('planExpired', fn (MeetlyClient $c) => $c->effectivePlan() !== $c->plan)
            ->addColumn('endsFormatted', fn (MeetlyClient $c) => $c->planEndsAt ? MeetlyTime::show($c->planEndsAt, '', 'M j, Y') : null)
            ->addColumn('statusLabel', fn (MeetlyClient $c) => MeetlyClient::STATUSES[$c->status] ?? $c->status)
            ->addColumn('statusBadge', fn (MeetlyClient $c) => MeetlyClient::STATUS_BADGES[$c->status] ?? 'bg-secondary')
            ->addColumn('lastSeenFormatted', fn (MeetlyClient $c) => $c->lastSeenAt ? MeetlyTime::show($c->lastSeenAt) : null)
            ->addColumn('registeredFormatted', fn (MeetlyClient $c) => $c->registeredAt ? MeetlyTime::show($c->registeredAt, '', 'M j, Y') : null)
            ->addColumn('paidFormatted', fn (MeetlyClient $c) => self::peso($c->lifetimePaid ?? 0))
            ->addColumn('url', fn (MeetlyClient $c) => route('meetly-clients.show', ['ref' => $c->ref]))
            ->escapeColumns([])
            ->make(true);
    }

    public function show(Request $request)
    {
        if (! $this->installed()) {
            return $this->notInstalled('Client');
        }
        $client = MeetlyClient::active()->where('ref', (string) $request->query('ref', ''))->first();
        if (! $client) {
            return redirect()->route('meetly-clients.index')->with('error', 'That Meetly client was not found.');
        }

        return view('meetly.client', [
            'client' => $client,
            'plans' => MeetlySettings::plans(),
            'hourPack' => MeetlySettings::hourPack(),
            'payments' => MeetlyPayment::active()->where('ref', $client->ref)->orderByDesc('id')->limit(50)->get(),
            'events' => MeetlyEvent::active()->where('clientRef', $client->ref)->orderByDesc('id')->limit(20)->get(),
            'tickets' => MeetlySupportTicket::active()->where('ref', $client->ref)->orderByDesc('id')->limit(10)->get(),
            'lifetimePaid' => MeetlyClients::lifetimePaid($client->ref),
            'linked' => app(MeetlyApp::class)->configured(),
        ]);
    }

    /** The client as Meetly sees them right now (GET /clients/{ref} on Meetly). */
    public function live(Request $request, MeetlyApp $app)
    {
        $client = MeetlyClient::active()->where('ref', (string) $request->query('ref', ''))->first();
        if (! $client) {
            return $this->fail('That Meetly client was not found.', 404);
        }
        $result = $app->client($client->ref);
        if (! $result['ok']) {
            return $this->fail($result['message'] ?: 'Meetly is not reachable just now.', 502);
        }

        $d = $result['data'];
        $u = is_array($d['usage'] ?? null) ? $d['usage'] : [];
        $meetings = array_values(array_filter((array) ($d['meetings'] ?? []), 'is_array'));

        return $this->json([
            'plan' => (string) ($d['plan'] ?? ''),
            'planEndsAt' => MeetlyTime::show($d['planEndsAt'] ?? null, ''),
            'status' => (string) ($d['status'] ?? ''),
            'lastSeenAt' => MeetlyTime::show($d['lastSeenAt'] ?? null, ''),
            'period' => trim(MeetlyTime::show($u['periodStart'] ?? null, '', 'M j').' – '.MeetlyTime::show($u['periodEnd'] ?? null, '', 'M j, Y'), ' –'),
            'meetingMinutes' => ['used' => (int) ($u['meetingMinutes'] ?? 0), 'cap' => (int) ($u['meetingCapMinutes'] ?? 0)],
            'storage' => ['used' => self::bytes((int) ($u['storageBytes'] ?? 0)), 'cap' => self::bytes((int) ($u['storageCapBytes'] ?? 0)),
                'pct' => (int) ($u['storageCapBytes'] ?? 0) > 0 ? min(100, (int) round(100 * (int) ($u['storageBytes'] ?? 0) / (int) $u['storageCapBytes'])) : 0],
            'transcription' => ['used' => (int) ($u['transcriptionMinutes'] ?? 0), 'cap' => (int) ($u['transcriptionCapMinutes'] ?? 0)],
            'webinarTime' => self::liveWebinarTime(is_array($d['webinarTime'] ?? null) ? $d['webinarTime'] : []),
            'recordings' => is_array($d['recordings'] ?? null) ? count($d['recordings']) : (int) ($d['recordings'] ?? 0),
            'meetings' => array_map(fn ($m) => [
                'title' => (string) ($m['title'] ?? 'Meeting'),
                'startedAt' => MeetlyTime::show($m['startedAt'] ?? null, ''),
                'minutes' => (int) ($m['minutes'] ?? 0),
                'peak' => (int) ($m['peak'] ?? 0),
                'engine' => (string) ($m['engine'] ?? ''),
            ], array_slice($meetings, 0, 10)),
        ]);
    }

    /** One action from the client page (a form post; back to the page with a message). */
    public function action(Request $request)
    {
        $client = MeetlyClient::active()->where('ref', (string) $request->input('ref', ''))->first();
        if (! $client) {
            return redirect()->route('meetly-clients.index')->with('error', 'That Meetly client was not found.');
        }
        $action = (string) $request->input('action', '');
        $back = redirect()->route('meetly-clients.show', ['ref' => $client->ref]);
        $by = (int) Auth::id();

        if ($action === 'notes') {
            $client->update(['notes' => mb_substr(trim((string) $request->input('notes', '')), 0, 10000) ?: null]);

            return $back->with('success', 'Notes saved (only admins see them).');
        }

        $rules = match ($action) {
            'plan' => [
                'plan' => ['required', 'in:'.implode(',', MeetlySettings::livePlanKeys())],
                'endsAt' => ['nullable', 'required_unless:plan,free', 'date', 'after:today'],
                'reason' => ['required', 'string', 'max:500'],
            ],
            'suspend', 'activate' => ['reason' => ['required', 'string', 'max:500']],
            'hours' => [
                'direction' => ['required', 'in:add,remove'],
                'hours' => ['required', 'numeric', 'min:0.5', 'max:10000', 'multiple_of:0.5'],
                'validDays' => ['nullable', 'required_if:direction,add', 'integer', 'min:1', 'max:3650'],
                'reason' => ['required', 'string', 'max:500'],
            ],
            default => null,
        };
        if ($rules === null) {
            return $back->with('error', 'Unknown action.');
        }
        $validator = Validator::make($request->all(), $rules, [
            'plan.in' => 'Choose Free or Starter. Pro and Business are retired.',
            'endsAt.required_unless' => 'A paid plan needs an end date.',
            'endsAt.after' => 'The end date must be after today.',
            'reason.required' => 'Say why (Meetly keeps the reason).',
            'hours.min' => 'Add or take away at least half an hour.',
            'hours.multiple_of' => 'Use whole or half hours, such as 2 or 1.5.',
            'validDays.required_if' => 'Say how many days the webinar time is valid.',
        ]);
        if ($validator->fails()) {
            return $back->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }

        $reason = trim((string) $request->input('reason'));
        $event = match ($action) {
            'plan' => $this->clients->setPlan($client, (string) $request->input('plan'),
                $request->filled('endsAt') ? Carbon::parse((string) $request->input('endsAt'), MeetlyTime::ZONE)->endOfDay() : null, $reason, $by),
            'suspend' => $this->clients->setStatus($client, MeetlyClient::SUSPENDED, $reason, $by),
            'activate' => $this->clients->setStatus($client, MeetlyClient::ACTIVE, $reason, $by),
            'hours' => $this->clients->grantHours($client,
                ($request->input('direction') === 'remove' ? -1 : 1) * (float) $request->input('hours'),
                (int) ($request->input('validDays') ?: MeetlySettings::hourPack()['validDays']), $reason, $by),
        };

        $done = match ($action) {
            'plan' => 'Plan set.',
            'suspend' => 'Client suspended.',
            'activate' => 'Client active again.',
            'hours' => $request->input('direction') === 'remove' ? 'Webinar time taken away.' : 'Webinar time added.',
        };
        if (! $event) {
            return $back->with('error', $done.' Saved here, but the event to Meetly could not be made.');
        }
        if ($event->status === MeetlyEvent::DELIVERED) {
            return $back->with('success', $done.' Meetly has it.');
        }

        return $back->with('warning', $done.' Saved here; Meetly did not take it yet ('.($event->lastError ?: 'no answer')
            .'). It is sent again automatically'.($event->nextAttemptAt ? ' at '.MeetlyTime::show($event->nextAttemptAt, '', 'g:i A') : '').'.');
    }

    /**
     * Meetly's webinar time block ({minutesLeft, minutesUsedThisCycle, lots: [{minutes, left, expiresAt, source, note}]}) for the page.
     *
     * @param  array<string, mixed>  $time
     * @return array{left: int, usedThisCycle: int, lots: list<array{minutes: int, left: int, expiresAt: string, source: string, note: string}>}
     */
    private static function liveWebinarTime(array $time): array
    {
        $lots = array_values(array_filter((array) ($time['lots'] ?? []), 'is_array'));

        return [
            'left' => (int) ($time['minutesLeft'] ?? 0),
            'usedThisCycle' => (int) ($time['minutesUsedThisCycle'] ?? 0),
            'lots' => array_map(fn (array $lot) => [
                'minutes' => (int) ($lot['minutes'] ?? 0),
                'left' => (int) ($lot['left'] ?? 0),
                'expiresAt' => MeetlyTime::show($lot['expiresAt'] ?? null, '', 'M j, Y'),
                'source' => ($lot['source'] ?? '') === 'payment' ? 'Bought' : 'Added by support',
                'note' => (string) ($lot['note'] ?? ''),
            ], array_slice($lots, 0, 20)),
        ];
    }
}
