<?php

namespace App\Services\FbFriends;

use App\Models\FbfIndustry;
use App\Models\FbfLog;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSelfStat;
use App\Models\FbfSetting;
use App\Models\StudioFbGroup;
use App\Models\StudioShareSetting;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Facebook > Friend finder: the numbers for its pages (2026-12-17). The flow (how many
 * people are at each step now and went through it), the status line (on, paused, the
 * day's requests, what the extension was last told) and the Reports tab (requests sent,
 * accepted and cancelled over time, the acceptance rate by industry and by group, the
 * AI scores, the followers of the new friends and the admin's own followers by day).
 */
class FbFriendReports
{
    public const RANGES = [7, 30, 90, 365];

    /** People of the admin, of one industry when $industryId is given. */
    private static function people(int $uid, ?int $industryId)
    {
        return FbfPerson::active()->forUser($uid)->when($industryId, fn ($q) => $q->where('industryId', $industryId));
    }

    /** Counts at each step of the flow, and through it. */
    public static function flow(int $uid, ?int $industryId): array
    {
        $by = self::people($uid, $industryId)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($v) => (int) $v)->all();
        $n = fn (array $keys) => array_sum(array_map(fn ($k) => $by[$k] ?? 0, $keys));
        $skip = self::people($uid, $industryId)->where('status', 'skipped')->get(['skipReason', 'scoredAt']);
        $aiLow = $skip->filter(fn ($p) => $p->scoredAt !== null)->count();
        $scans = FbfScan::active()->forUser($uid)->when($industryId, fn ($q) => $q->where('industryId', $industryId));

        return [
            'groupsRead' => (clone $scans)->where('status', 'done')->distinct()->count('groupId'),
            'scans' => (clone $scans)->where('status', 'done')->count(),
            'found' => array_sum($by),
            'toRead' => $n(['found', 'looking']),
            'read' => self::people($uid, $industryId)->whereNotNull('lookedAt')->count(),
            'skippedBeforeAi' => $skip->count() - $aiLow,
            'toScore' => $n(['looked']),
            'scored' => self::people($uid, $industryId)->whereNotNull('scoredAt')->count(),
            'aiLow' => $aiLow,
            'queued' => $n(['queued', 'requesting']),
            'sent' => self::people($uid, $industryId)->whereNotNull('requestedAt')->count(),
            'waiting' => $n(['requested', 'unsure']),
            'accepted' => $n(['accepted']),
            'cancelled' => $n(['cancelled']),
            'declined' => $n(['declined']),
            'failed' => $n(['failed']),
            'byStatus' => $by,
        ];
    }

    /** The status line: on/off, paused, hours, today's requests, the extension. */
    public static function status(int $uid, Carbon $now): array
    {
        $s = FbFriends::settings($uid);
        $c = FbFriendPace::cfg($s);
        $ss = StudioShareSetting::where('usersId', $uid)->first();
        $industry = FbFriends::current($s);
        $paused = $s->pausedUntil && $s->pausedUntil->gt($now);
        $next = $s->nextRequestAt ? $s->nextRequestAt->copy()->timezone('Asia/Manila') : null;

        return [
            'enabled' => $c['enabled'],
            'paused' => $paused,
            'pausedUntil' => $paused ? $s->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A') : null,
            'pauseReason' => $paused ? $s->pauseReason : null,
            'inHours' => FbFriendPace::inHours($c, $now),
            'hours' => $c['dayStart'] . '–' . $c['dayEnd'],
            'restDay' => FbFriendPace::isRestDay($uid, $c, $now),
            'todayCap' => FbFriendPace::todayCap($s, $c, $now),
            'warmup' => FbFriendPace::warmup($s, $c, $now),
            'sentToday' => FbFriendPace::sentToday($uid, $now),
            'pending' => FbFriendPace::pending($uid),
            'pendingMax' => $c['pendingMax'],
            'nextRequest' => $next && $next->gt($now) ? $next->format('g:i A') : null,
            'scoreMin' => $c['scoreMin'],
            'cancelAfterDays' => $c['cancelAfterDays'],
            'paceMin' => $c['dailyMin'], 'paceMax' => $c['dailyMax'], 'gapMin' => $c['gapMin'], 'gapMax' => $c['gapMax'],
            'scansPerDay' => $c['scansPerDay'], 'minFollowers' => $c['minFollowers'],
            'industry' => $industry ? ['id' => $industry->id, 'name' => $industry->name] : null,
            'extension' => [
                'connected' => (bool) ($ss && $ss->agentTokenHash),
                'seen' => $ss && $ss->agentSeenAt ? $ss->agentSeenAt->copy()->timezone('Asia/Manila')->diffForHumans() : null,
                'online' => (bool) ($ss && $ss->agentSeenAt && $ss->agentSeenAt->gt($now->copy()->subMinutes(5))),
                'version' => $ss ? $ss->agentVersion : null,
                'ok' => $ss ? FbFriends::agentCan($ss) : false,
                'min' => FbFriends::MIN_AGENT,
                'state' => $ss ? $ss->agentState : null,
                'said' => $ss ? \App\Services\Studio\StudioGroupShares::heldBecause($ss) : null,
            ],
            'ai' => \App\Services\Studio\StudioText::available(),
        ];
    }

    public static function industries(int $uid): array
    {
        FbFriends::syncIndustries($uid);
        $counts = FbfPerson::active()->forUser($uid)->selectRaw('industryId, status, count(*) as n')->groupBy('industryId', 'status')->get()
            ->groupBy('industryId');
        $s = FbFriends::settings($uid);
        $current = FbFriends::current($s);

        return FbFriends::industries($uid)->map(function (FbfIndustry $i) use ($counts, $current) {
            $c = ($counts[$i->id] ?? collect())->pluck('n', 'status')->map(fn ($v) => (int) $v);
            $groups = FbFriends::groupsQuery($i)->count();
            $all = StudioFbGroup::active()->forUser($i->usersId)->where('brandId', $i->brandId)->where('membership', 'member')->where('status', '!=', 'removed')
                ->orderBy('name')->get(['id', 'name', 'memberCount']);

            return [
                'id' => $i->id, 'name' => $i->name, 'brandId' => $i->brandId, 'lookFor' => (string) $i->lookFor, 'status' => $i->status,
                'groupIds' => is_array($i->groupIds) ? array_map('intval', $i->groupIds) : null, 'groupsUsed' => $groups,
                'groups' => $all->map(fn ($g) => ['id' => $g->id, 'name' => $g->name ?: 'A Facebook group', 'members' => $g->memberCount])->values(),
                'current' => $current && (int) $current->id === (int) $i->id,
                'poolDone' => $i->poolDoneAt ? $i->poolDoneAt->copy()->timezone('Asia/Manila')->format('M j') : null,
                'found' => (int) $c->sum(), 'queued' => (int) ($c['queued'] ?? 0), 'waiting' => (int) ($c['requested'] ?? 0),
                'accepted' => (int) ($c['accepted'] ?? 0),
            ];
        })->values()->all();
    }

    public static function log(int $uid, int $limit = 12): array
    {
        return FbfLog::forUser($uid)->orderByDesc('at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($l) => ['kind' => $l->kind, 'message' => $l->message, 'at' => $l->at ? $l->at->copy()->timezone('Asia/Manila')->format('M j, g:i A') : null])->all();
    }

    /** The Reports tab for the last $days days (one industry when given). */
    public static function reports(int $uid, int $days, ?int $industryId, Carbon $now): array
    {
        $days = in_array($days, self::RANGES, true) ? $days : 30;
        $from = $now->copy()->startOfDay()->subDays($days - 1);
        $people = fn () => self::people($uid, $industryId);
        $dates = [];
        foreach (CarbonPeriod::create($from, $now->copy()->startOfDay()) as $d) {
            $dates[] = $d->format('Y-m-d');
        }
        $perDay = function (string $col, ?string $status = null) use ($people, $from, $dates) {
            $rows = $people()->where($col, '>=', $from)->when($status, fn ($q) => $q->where('status', $status))->get([$col]);
            $map = array_fill_keys($dates, 0);
            foreach ($rows as $r) {
                $k = $r->{$col}->copy()->timezone('Asia/Manila')->format('Y-m-d');
                if (isset($map[$k])) {
                    $map[$k]++;
                }
            }

            return array_values($map);
        };
        $sent = $perDay('requestedAt');
        $accepted = $perDay('acceptedAt');
        $cancelled = $perDay('cancelledAt');
        $declined = $perDay('endedAt', 'declined');

        $cohort = $people()->where('requestedAt', '>=', $from)->get(['status', 'industryId', 'groupId', 'followers']);
        $rate = fn ($rows) => $rows->count() ? round(100 * $rows->where('status', 'accepted')->count() / $rows->count(), 1) : null;

        $industries = FbfIndustry::active()->forUser($uid)->orderBy('sortOrder')->orderBy('id')->get(['id', 'name']);
        $byIndustry = $industries->map(function ($i) use ($uid, $from) {
            $rows = FbfPerson::active()->forUser($uid)->where('industryId', $i->id)->where('requestedAt', '>=', $from)->get(['status']);
            $n = $rows->count();

            return ['name' => $i->name, 'sent' => $n, 'accepted' => $rows->where('status', 'accepted')->count(),
                'rate' => $n ? round(100 * $rows->where('status', 'accepted')->count() / $n, 1) : null];
        })->filter(fn ($r) => $r['sent'] > 0)->values()->all();

        $groupNames = StudioFbGroup::forUser($uid)->whereIn('id', $cohort->pluck('groupId')->filter()->unique())->pluck('name', 'id');
        $byGroup = $cohort->filter(fn ($p) => $p->groupId)->groupBy('groupId')->map(function ($rows, $gid) use ($groupNames) {
            $n = $rows->count();

            return ['name' => (string) ($groupNames[$gid] ?? 'A Facebook group'), 'sent' => $n, 'accepted' => $rows->where('status', 'accepted')->count(),
                'rate' => $n ? round(100 * $rows->where('status', 'accepted')->count() / $n, 1) : null];
        })->sortByDesc('sent')->take(10)->values()->all();

        $scores = array_fill(0, 10, 0);
        foreach ($people()->whereNotNull('score')->where('scoredAt', '>=', $from)->pluck('score') as $sc) {
            $scores[min(9, intdiv((int) $sc, 10))]++;
        }

        $acceptedRows = $people()->where('status', 'accepted');
        $self = FbfSelfStat::forUser($uid)->where('day', '>=', $from->format('Y-m-d'))->orderBy('day')->get(['day', 'followers', 'friendsCount']);
        $selfMap = $self->keyBy(fn ($r) => substr((string) $r->day, 0, 10));

        return [
            'days' => $days,
            'dates' => $dates,
            'kpis' => [
                'sent' => array_sum($sent),
                'accepted' => array_sum($accepted),
                'cancelled' => array_sum($cancelled),
                'declined' => array_sum($declined),
                'waiting' => $cohort->whereIn('status', ['requested', 'unsure'])->count(),
                'rate' => $rate($cohort),
                'followersReached' => (int) (clone $acceptedRows)->sum('followers'),
                'followersReachedRange' => (int) (clone $acceptedRows)->where('acceptedAt', '>=', $from)->sum('followers'),
                'friendsMade' => (clone $acceptedRows)->count(),
            ],
            'series' => ['sent' => $sent, 'accepted' => $accepted, 'cancelled' => $cancelled, 'declined' => $declined],
            'byIndustry' => $byIndustry,
            'byGroup' => $byGroup,
            'scores' => ['labels' => ['0-9', '10-19', '20-29', '30-39', '40-49', '50-59', '60-69', '70-79', '80-89', '90-100'], 'counts' => $scores],
            'self' => [
                'followers' => array_map(fn ($d) => isset($selfMap[$d]) && $selfMap[$d]->followers !== null ? (int) $selfMap[$d]->followers : null, $dates),
                'friends' => array_map(fn ($d) => isset($selfMap[$d]) && $selfMap[$d]->friendsCount !== null ? (int) $selfMap[$d]->friendsCount : null, $dates),
                'latest' => $self->last() ? ['followers' => $self->last()->followers, 'friends' => $self->last()->friendsCount] : null,
            ],
        ];
    }
}
