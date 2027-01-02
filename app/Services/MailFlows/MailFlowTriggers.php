<?php

namespace App\Services\MailFlows;

use App\Models\GameOrder;
use App\Models\GamePlayer;
use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowEvent;
use App\Models\MailFlowRun;
use App\Modules\Crm\Services\CrmFlows;
use App\Services\Sales\SalesFlows;
use App\Support\RgDb;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Email flows: who goes into a switched-on flow that does not wait for an event.
 *
 * Salpakan Generals (from games_players, kept in step with the game server by games:sync):
 *   new_player  players who signed up after the flow was switched on (or in the last N days)
 *   inactive    players who have not played for N days (once per idle spell: back and away
 *               again later is a new spell)
 *   purchase    every completed, real purchase after the flow was switched on
 *   newsletter  the group picked (every player, played lately, stopped playing, buyers, never bought)
 *
 * TouristGuide.ph:
 *   inquiry / traveler_signup / business_signup / business_published start at the event
 *   (MailFlows::event); here only the "people from the last N days" when it is switched on
 *   newsletter  travelers / business owners / inquiries / everyone known here
 *
 * Sales & Orders' companies (sales_*): unfinished checkouts, receipts that wait, payments not
 * accepted and paid sales, from the sales ledger (App\Services\Sales\SalesFlows), every 5 minutes.
 *
 * The CRM's companies (crm_*): new contacts, a tag put on, a group (App\Modules\Crm\Services\CrmFlows);
 * "People I put in from the CRM" takes nobody here.
 *
 * Players who opted out of marketing in the game, banned players and anyone without an
 * email are never picked.
 */
class MailFlowTriggers
{
    /** How often a flow looks for new people (minutes). */
    public const EVERY = 15;

    /** How often a flow of this audience looks (a sales reminder should not wait 15 minutes). */
    public static function every(string $audience): int
    {
        return SalesFlows::is($audience) ? SalesFlows::EVERY : self::EVERY;
    }

    /** Puts the people a flow's trigger finds now into it. Returns how many went in. */
    public static function enroll(MailFlow $flow, Carbon $now, int $limit = 200): int
    {
        $graph = MailFlowGraph::from($flow->graph);
        $d = (array) ($graph->start()['data'] ?? []);
        $trigger = (string) ($d['trigger'] ?? '');
        $since = $flow->startedAt ?? $now;
        $perDay = max(1, (int) ($d['perDay'] ?? 200));
        $today = MailFlowRun::where('flowId', $flow->id)->where('enteredAt', '>=', $now->copy()->startOfDay())->count();
        $limit = min($limit, max(0, $perDay - $today));
        if ($limit <= 0) {
            return 0;
        }
        $found = SalesFlows::is($flow->audience) ? SalesFlows::find($flow, $d, $now, $limit) : (CrmFlows::is($flow->audience) ? CrmFlows::find($flow, $d, $now, $limit) : match ($flow->audience . ':' . $trigger) {
            'salpakan:new_player' => self::newPlayers($flow, $d, $since, $now, $limit),
            'salpakan:inactive' => self::inactivePlayers($flow, $d, $now, $limit),
            'salpakan:purchase' => self::buyers($flow, $since, $limit),
            'salpakan:newsletter' => self::playerGroup($flow, $d, $now, $limit),
            'touristguide:newsletter' => self::siteGroup($flow, $d, $limit),
            'touristguide:inquiry', 'touristguide:traveler_signup', 'touristguide:business_signup', 'touristguide:business_published' => self::backfill($flow, $d, $trigger, $now, $limit),
            default => [],
        });
        $n = 0;
        foreach ($found as [$contact, $cycle, $context]) {
            if ($contact && MailFlows::start($flow, $contact, $cycle, $context, $now)) {
                $n++;
            }
        }

        return $n;
    }

    /** How many people the Start step would put in now (for the editor). */
    public static function preview(string $audience, array $d, ?Carbon $since = null): ?int
    {
        $now = now();
        $trigger = (string) ($d['trigger'] ?? '');
        if (SalesFlows::is($audience)) {
            return SalesFlows::preview($audience, $d, $since);
        }
        if (CrmFlows::is($audience)) {
            return CrmFlows::preview($audience, $d, $since);
        }
        try {
            if ($audience === 'salpakan') {
                $q = self::players();
                return match ($trigger) {
                    'inactive' => (clone $q)->where('lastActiveAt', '<', $now->copy()->subDays(max(1, (int) ($d['days'] ?? 14))))
                        ->where('gamesPlayed', '>=', (int) ($d['minGames'] ?? 0))->count(),
                    'newsletter' => self::groupQuery($d, $now)->count(),
                    'new_player' => (clone $q)->where('registeredAt', '>=', $now->copy()->subDays((int) ($d['backfillDays'] ?? 0)))->count(),
                    default => null,
                };
            }
            if ($trigger === 'newsletter') {
                return self::siteGroupQuery((string) ($d['segment'] ?? ''))->count();
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    // ==================== Salpakan Generals ====================

    private static function gameKey(): string
    {
        return 'salpakan';
    }

    private static function players()
    {
        return GamePlayer::query()->where('gameKey', self::gameKey())->where('delete_status', 'active')
            ->whereNotNull('email')->where('email', '!=', '')->where('marketingOptOut', false)->where('isBanned', false);
    }

    /** Players not in this flow yet (any cycle), so each query brings new ones. */
    private static function notInFlow($q, MailFlow $flow)
    {
        return $q->whereNotIn('email', function ($sub) use ($flow) {
            $sub->select('mailflow_contacts.email')->from('mailflow_contacts')
                ->join('mailflow_runs', 'mailflow_runs.contactId', '=', 'mailflow_contacts.id')
                ->where('mailflow_runs.flowId', $flow->id)->where('mailflow_contacts.audience', 'salpakan');
        });
    }

    public static function playerContact(GamePlayer $p, array $extra = []): ?MailFlowContact
    {
        $days = $p->lastActiveAt ? (int) $p->lastActiveAt->diffInDays(now()) : null;

        return MailFlows::contact('salpakan', (string) $p->email, (string) $p->username, array_merge([
            'username' => (string) $p->username,
            'games_played' => (string) (int) $p->gamesPlayed,
            'wins' => (string) (int) $p->wins,
            'rank' => (string) ($p->rankName ?? ''),
            'country' => (string) ($p->country ?? ''),
            'days_away' => $days !== null ? (string) $days : '',
        ], $extra), 'game_player', (string) $p->remotePlayerId);
    }

    private static function newPlayers(MailFlow $flow, array $d, Carbon $since, Carbon $now, int $limit): array
    {
        $from = $since->copy()->subDays((int) ($d['backfillDays'] ?? 0));
        $q = self::notInFlow(self::players()->where('registeredAt', '>=', $from), $flow)->orderBy('registeredAt')->limit($limit);

        return $q->get()->map(fn ($p) => [self::playerContact($p), 'once', ['why' => 'signed up ' . optional($p->registeredAt)->format('M j')]])->all();
    }

    private static function inactivePlayers(MailFlow $flow, array $d, Carbon $now, int $limit): array
    {
        $days = max(1, (int) ($d['days'] ?? 14));
        $q = self::players()->whereNotNull('lastActiveAt')->where('lastActiveAt', '<', $now->copy()->subDays($days))
            ->where('gamesPlayed', '>=', (int) ($d['minGames'] ?? 0))
            // not sent off on an idle spell already: their spell is the day they last played
            ->whereNotExists(function ($sub) use ($flow) {
                $sub->selectRaw('1')->from('mailflow_runs')->join('mailflow_contacts', 'mailflow_contacts.id', '=', 'mailflow_runs.contactId')
                    ->where('mailflow_runs.flowId', $flow->id)->whereColumn('mailflow_contacts.email', 'games_players.email')
                    ->where(function ($w) {
                        $w->where('mailflow_runs.status', 'active')
                            ->orWhereRaw("mailflow_runs.cycleKey = CONCAT('idle:', DATE_FORMAT(games_players.lastActiveAt, '%Y-%m-%d'))");
                    });
            })
            ->orderByDesc('lastActiveAt')->limit($limit);
        if (DB::connection()->getDriverName() === 'sqlite') {
            // (tests) the same rule without MySQL's CONCAT / DATE_FORMAT
            $q = self::players()->whereNotNull('lastActiveAt')->where('lastActiveAt', '<', $now->copy()->subDays($days))
                ->where('gamesPlayed', '>=', (int) ($d['minGames'] ?? 0))->orderByDesc('lastActiveAt')->limit($limit * 3);
        }

        $out = [];
        foreach ($q->get() as $p) {
            $cycle = 'idle:' . $p->lastActiveAt->format('Y-m-d');
            $out[] = [self::playerContact($p), $cycle, ['why' => 'last played ' . $p->lastActiveAt->format('M j'), 'lastActiveAt' => $p->lastActiveAt->format('Y-m-d H:i:s')]];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private static function buyers(MailFlow $flow, Carbon $since, int $limit): array
    {
        $orders = GameOrder::query()->where('gameKey', self::gameKey())->where('orderStatus', 'completed')->where('isTestPurchase', false)
            ->whereNotNull('remotePlayerId')->where('completedAt', '>=', $since)
            ->whereNotExists(function ($sub) use ($flow) {
                $sub->selectRaw('1')->from('mailflow_runs')->where('mailflow_runs.flowId', $flow->id)
                    ->whereRaw("mailflow_runs.cycleKey = " . (DB::connection()->getDriverName() === 'sqlite' ? "('order:' || games_orders.id)" : "CONCAT('order:', games_orders.id)"));
            })
            ->orderBy('completedAt')->limit($limit)->get();
        $players = self::players()->whereIn('remotePlayerId', $orders->pluck('remotePlayerId')->unique()->all())->get()->keyBy('remotePlayerId');
        $out = [];
        foreach ($orders as $o) {
            $p = $players[$o->remotePlayerId] ?? null;
            if ($p) {
                $out[] = [self::playerContact($p, ['item' => (string) ($o->itemName ?: $o->itemSlug ?: 'your purchase')]), 'order:' . $o->id,
                    ['why' => 'bought ' . ($o->itemName ?: 'something'), 'orderId' => $o->id]];
            }
        }

        return $out;
    }

    private static function groupQuery(array $d, Carbon $now)
    {
        $days = max(1, (int) ($d['days'] ?? 30));
        $q = self::players();

        return match ((string) ($d['segment'] ?? 'all')) {
            'active' => $q->where('lastActiveAt', '>=', $now->copy()->subDays($days)),
            'inactive' => $q->where(fn ($w) => $w->whereNull('lastActiveAt')->orWhere('lastActiveAt', '<', $now->copy()->subDays($days))),
            'buyers' => $q->where('purchasesCount', '>', 0),
            'never_bought' => $q->where('purchasesCount', 0),
            default => $q,
        };
    }

    private static function playerGroup(MailFlow $flow, array $d, Carbon $now, int $limit): array
    {
        // a newsletter goes to the players there were when it was switched on, unless "people who join later" is ticked
        $q = self::notInFlow(self::groupQuery($d, $now), $flow)->orderBy('id')->limit($limit);
        if (empty($d['ongoing']) && $flow->startedAt) {
            $q->where('created_at', '<=', $flow->startedAt);
        }

        return $q->get()->map(fn ($p) => [self::playerContact($p), 'once', ['why' => 'newsletter']])->all();
    }

    // ==================== TouristGuide.ph ====================

    private static function siteGroupQuery(string $segment)
    {
        $q = MailFlowContact::query()->for('touristguide')->active()->whereNull('unsubscribedAt')->whereNull('bouncedAt');

        return match ($segment) {
            'travelers' => $q->where('data->traveler', true),
            'businesses' => $q->where('data->business_enabled', true),
            'inquiries' => $q->where('data->inquired', true),
            default => $q,
        };
    }

    private static function siteGroup(MailFlow $flow, array $d, int $limit): array
    {
        $q = self::siteGroupQuery((string) ($d['segment'] ?? 'everyone'))
            ->whereNotIn('id', MailFlowRun::where('flowId', $flow->id)->select('contactId'))->orderBy('id')->limit($limit);
        if (empty($d['ongoing']) && $flow->startedAt) {
            $q->where('created_at', '<=', $flow->startedAt);
        }

        return $q->get()->map(fn ($c) => [$c, 'once', ['why' => 'newsletter']])->all();
    }

    /** An event trigger switched on with "people from the last N days": those people, once. */
    private static function backfill(MailFlow $flow, array $d, string $trigger, Carbon $now, int $limit): array
    {
        $days = (int) ($d['backfillDays'] ?? 0);
        if ($days <= 0 || ! $flow->startedAt || ($flow->lastEnrollAt && $flow->lastEnrollAt->gt($flow->startedAt->copy()->addHour()))) {
            return [];
        }
        $from = $flow->startedAt->copy()->subDays($days);
        $out = [];
        if ($trigger === 'inquiry') {
            try {
                $rows = RgDb::schema()->hasTable('rg_business_inquiries')
                    ? RgDb::table('rg_business_inquiries')->where('created_at', '>=', $from)->where('created_at', '<=', $flow->startedAt)->orderBy('id')->limit($limit)->get()
                    : collect();
            } catch (\Throwable $e) {
                $rows = collect();
            }
            foreach ($rows as $r) {
                $c = MailFlows::contact('touristguide', (string) $r->email, (string) $r->contact_name, self::inquiryData($r), 'rg_inquiry', (string) $r->id);
                $out[] = [$c, 'event:inquiry-' . ($r->uuid ?? $r->id), ['why' => 'inquiry ' . \Illuminate\Support\Carbon::parse($r->created_at)->format('M j')]];
            }

            return $out;
        }
        $types = match ($trigger) {
            'traveler_signup' => ['account.created.traveler'],
            'business_signup' => ['account.created.business', 'account.business_enabled'],
            default => ['business.published'],
        };
        foreach (MailFlowEvent::where('audience', 'touristguide')->whereIn('type', $types)->whereBetween('receivedAt', [$from, $flow->startedAt])->orderBy('id')->limit($limit)->get() as $e) {
            $c = $e->email ? MailFlowContact::for('touristguide')->where('email', $e->email)->first() : null;
            $out[] = [$c, 'event:' . ($e->uuid ?: $e->id), ['why' => str_replace('.', ' ', $e->type), 'eventId' => $e->id]];
        }

        return $out;
    }

    /** What an inquiry row says, as contact data. */
    public static function inquiryData($r): array
    {
        return [
            'business_name' => (string) ($r->business_name ?? ''),
            // the form's kind ("vacation_rental") as words ("vacation rental or homestay")
            'business_type' => mb_strtolower(\App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::TYPES[(string) ($r->business_type ?? '')]
                ?? str_replace('_', ' ', (string) ($r->business_type ?? ''))),
            'town' => (string) ($r->town ?? ''),
            'province' => (string) ($r->province ?? ''),
            'phone' => (string) ($r->phone ?? ''),
            'website' => (string) ($r->website ?? ''),
            'inquired' => true,
        ];
    }
}
