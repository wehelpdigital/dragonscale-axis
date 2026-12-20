<?php

namespace App\Services\FbFriends;

use App\Models\FbfBatch;
use App\Models\FbfFriend;
use App\Models\FbfLog;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSelfStat;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioShareSetting;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Facebook > Friend finder: the numbers for its pages (2026-12-17; by batch since
 * 2026-12-18). The batches with their goal and how far each is, one batch's own picture
 * (its flow, its days, its groups, its AI scores, its log), the status line (what runs,
 * paused, the day's requests, what the extension was last told), the groups to pick
 * from, by company, and the Reports tab (requests sent, accepted and cancelled over
 * time, the acceptance rate by batch and by group, the goals, the AI scores and the
 * admin's own followers by day). Since 2026-12-20 by division too (influencers in groups,
 * friends of friends): what each runs, its rules, why people were left out, the friends
 * whose lists were read and who is next in line for a request.
 */
class FbFriendReports
{
    public const RANGES = [7, 30, 90, 365];

    /** A batch's own days at most (its last ones). */
    public const BATCH_DAYS = 120;

    private const TZ = 'Asia/Manila';

    /** People shown as next in line for a request on a batch's page. */
    public const NEXT_SHOWN = 12;

    /** People of the admin, of one batch when $batchId is given, or of one division's batches. */
    private static function people(int $uid, ?int $batchId, ?string $source = null)
    {
        return FbfPerson::active()->forUser($uid)->when($batchId, fn ($q) => $q->where('batchId', $batchId))
            ->when($source, fn ($q) => $q->whereIn('batchId', FbfBatch::forUser($uid)->where('source', $source)->select('id')));
    }

    private static function when(?Carbon $d, string $format = 'M j, g:i A'): ?string
    {
        return $d ? $d->copy()->timezone(self::TZ)->format($format) : null;
    }

    /** Counts at each step of the flow, and through it. */
    public static function flow(int $uid, ?int $batchId): array
    {
        $by = self::people($uid, $batchId)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($v) => (int) $v)->all();
        $n = fn (array $keys) => array_sum(array_map(fn ($k) => $by[$k] ?? 0, $keys));
        $skip = self::people($uid, $batchId)->where('status', 'skipped')->selectRaw('skipCode, count(*) as n, sum(case when lookedAt is not null then 1 else 0 end) as readN')
            ->groupBy('skipCode')->get()->toBase()->keyBy(fn ($r) => (string) $r->skipCode);
        $code = fn (array $keys, string $what = 'n') => (int) $skip->only($keys)->sum($what);
        $aiLow = $code(['score']);
        $scans = FbfScan::active()->forUser($uid)->where('status', 'done')->when($batchId, fn ($q) => $q->where('batchId', $batchId));
        $read = self::people($uid, $batchId)->whereNotNull('lookedAt')->count();

        return [
            'groupsRead' => (clone $scans)->where('kind', 'group')->distinct()->count('groupId'),
            'listsRead' => (clone $scans)->where('kind', 'friend')->where('peopleSeen', '>', 0)->distinct()->count('friendId'),
            'listsHidden' => (clone $scans)->where('kind', 'friend')->where('peopleSeen', 0)->distinct()->count('friendId'),
            'scans' => (clone $scans)->count(),
            'found' => array_sum($by),
            'toRead' => $n(['found', 'looking']),
            'read' => $read,
            'skippedBeforeAi' => (int) $skip->sum('n') - $aiLow,
            'passed' => max(0, $read - ((int) $skip->sum('readN') - $code(['score'], 'readN'))),
            'why' => collect(FbfPerson::SKIP_CODES)->map(fn ($label, $k) => ['code' => $k, 'label' => $label, 'n' => $code([$k])])->where('n', '>', 0)->sortByDesc('n')->values()->all(),
            'toScore' => $n(['looked']),
            'scored' => self::people($uid, $batchId)->whereNotNull('scoredAt')->count(),
            // left out later (new rules, or by the admin), or being read again: not "scored high enough" any more
            'high' => self::people($uid, $batchId)->whereNotNull('scoredAt')->whereNotIn('status', ['skipped', 'found', 'looking', 'looked'])->count(),
            'aiLow' => $aiLow,
            'queued' => $n(['queued', 'requesting']),
            'sent' => self::people($uid, $batchId)->whereNotNull('requestedAt')->count(),
            'waiting' => $n(['requested', 'unsure']),
            'accepted' => $n(['accepted']),
            'cancelled' => $n(['cancelled']),
            'declined' => $n(['declined']),
            'failed' => $n(['failed']),
            'reach' => (int) self::people($uid, $batchId)->where('status', 'accepted')->sum('followers'),
            'byStatus' => $by,
        ];
    }

    /** The status line: the batch running, paused, hours, today's requests, the extension. */
    public static function status(int $uid, Carbon $now): array
    {
        $s = FbFriends::settings($uid);
        $c = FbFriendPace::cfg($s);
        $ss = StudioShareSetting::where('usersId', $uid)->first();
        $running = FbFriends::runningAll($uid)->keyBy('source');
        $sources = FbfBatch::forUser($uid)->pluck('source', 'id');
        $count = fn (iterable $byBatch, string $source) => (int) collect($byBatch)->filter(fn ($n, $id) => ($sources[$id] ?? 'groups') === $source)->sum();
        $sentBy = FbFriendPace::todayByBatch($uid, $now, 'sent');
        $waitingBy = FbfPerson::active()->forUser($uid)->where('status', 'requested')->whereNotNull('batchId')->selectRaw('batchId, count(*) as n')->groupBy('batchId')->pluck('n', 'batchId');
        $paused = $s->pausedUntil && $s->pausedUntil->gt($now);
        $next = $s->nextRequestAt ? $s->nextRequestAt->copy()->timezone(self::TZ) : null;

        return [
            'running' => $running->isNotEmpty(),
            // each division: the batch it runs, and its share of what the account sent today and has waiting
            'divisions' => collect(FbfBatch::SOURCES)->map(fn ($d, $key) => [
                'key' => $key, 'label' => $d['label'], 'icon' => $d['icon'],
                'batch' => isset($running[$key]) ? ['id' => (int) $running[$key]->id, 'name' => $running[$key]->name] : null,
                'sentToday' => $count($sentBy, $key), 'waiting' => $count($waitingBy, $key),
            ])->values()->all(),
            'followUps' => FbfPerson::active()->forUser($uid)->whereIn('status', ['requested', 'unsure'])->count(),
            'paused' => $paused,
            'pausedUntil' => $paused ? self::when($s->pausedUntil) : null,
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
            'cancelAfterDays' => $c['cancelAfterDays'],
            'paceMin' => $c['dailyMin'], 'paceMax' => $c['dailyMax'], 'gapMin' => $c['gapMin'], 'gapMax' => $c['gapMax'],
            'scansPerDay' => $c['scansPerDay'], 'listsPerDay' => $c['listsPerDay'],
            'extension' => [
                'connected' => (bool) ($ss && $ss->agentTokenHash),
                'seen' => $ss && $ss->agentSeenAt ? $ss->agentSeenAt->copy()->timezone(self::TZ)->diffForHumans() : null,
                'online' => (bool) ($ss && $ss->agentSeenAt && $ss->agentSeenAt->gt($now->copy()->subMinutes(5))),
                'version' => $ss ? $ss->agentVersion : null,
                'ok' => $ss ? FbFriends::agentReads($ss) : false,
                'min' => FbFriends::READ_AGENT,
                'state' => $ss ? $ss->agentState : null,
                'said' => $ss ? \App\Services\Studio\StudioGroupShares::heldBecause($ss) : null,
            ],
            'ai' => \App\Services\Studio\StudioText::available(),
        ];
    }

    // ------------------------------------------------------------------
    // Companies and their groups (the batch form's tabs)
    // ------------------------------------------------------------------

    /** A company as the pages show it: logo (or initials on its colour). */
    public static function brand(?StudioBrand $b): array
    {
        if (! $b) {
            return ['id' => 0, 'name' => 'No company', 'icon' => null, 'initials' => '?', 'bg' => '#74788d', 'ink' => '#ffffff'];
        }
        $tile = $b->tileColors();

        return ['id' => (int) $b->id, 'name' => (string) $b->name, 'icon' => $b->iconUrl(), 'initials' => $b->initials(), 'bg' => $tile['bg'], 'ink' => $tile['ink']];
    }

    /**
     * Every joined group, by company, for picking a batch's groups: its members, how
     * active it is, when the finder last read it, the people found in it, the friends
     * made from it, and the other batches that use it.
     */
    public static function companies(int $uid): array
    {
        $groups = FbFriends::joinedGroups($uid)->orderBy('name')->get(['id', 'brandId', 'name', 'url', 'privacy', 'memberCount', 'postsWeek', 'rankStanding']);
        $lastRead = FbfScan::active()->forUser($uid)->where('status', 'done')->whereNotNull('groupId')->selectRaw('groupId, max(startedAt) as at')->groupBy('groupId')->pluck('at', 'groupId');
        $found = FbfPerson::active()->forUser($uid)->whereNotNull('groupId')->selectRaw('groupId, count(*) as n, sum(case when status = ? then 1 else 0 end) as friends', ['accepted'])
            ->groupBy('groupId')->get()->keyBy('groupId');
        $usedBy = [];
        foreach (FbfBatch::active()->forUser($uid)->where('status', '!=', 'done')->orderBy('id')->get(['id', 'name', 'groupIds']) as $b) {
            foreach ($b->groupList() as $gid) {
                $usedBy[$gid][] = ['id' => (int) $b->id, 'name' => $b->name];
            }
        }
        $brands = StudioBrand::active()->whereIn('id', $groups->pluck('brandId')->filter()->unique())->with('theme')->get()->keyBy('id');
        $order = StudioBrand::active()->ordered()->pluck('id')->map(fn ($v) => (int) $v)->flip();

        return $groups->groupBy(fn ($g) => (int) ($g->brandId ?: 0))
            ->sortBy(fn ($rows, $bid) => $bid === 0 ? PHP_INT_MAX : ($order[$bid] ?? PHP_INT_MAX - 1))
            ->map(function ($rows, $bid) use ($brands, $lastRead, $found, $usedBy) {
                return self::brand($brands[$bid] ?? null) + [
                    'groups' => $rows->map(function ($g) use ($lastRead, $found, $usedBy) {
                        $read = $lastRead[$g->id] ?? null;

                        return [
                            'id' => (int) $g->id, 'name' => $g->name ?: 'A Facebook group', 'url' => $g->url,
                            'members' => $g->memberCount !== null ? (int) $g->memberCount : null,
                            'postsWeek' => $g->postsWeek !== null ? (int) $g->postsWeek : null,
                            'privacy' => $g->privacy, 'standing' => $g->rankStanding,
                            'lastRead' => $read ? Carbon::parse($read, self::TZ)->format('M j') : null,
                            'found' => (int) optional($found[$g->id] ?? null)->n,
                            'friends' => (int) optional($found[$g->id] ?? null)->friends,
                            'usedBy' => $usedBy[$g->id] ?? [],
                        ];
                    })->values()->all(),
                ];
            })->values()->all();
    }

    // ------------------------------------------------------------------
    // Batches
    // ------------------------------------------------------------------

    /** The numbers of each batch at once: {batchId: {status counts, sent, read, reach}}. */
    private static function batchNumbers(int $uid): array
    {
        $out = [];
        $base = fn () => FbfPerson::active()->forUser($uid)->whereNotNull('batchId');
        foreach ($base()->selectRaw('batchId, status, count(*) as n')->groupBy('batchId', 'status')->get() as $r) {
            $out[(int) $r->batchId]['by'][$r->status] = (int) $r->n;
        }
        foreach ($base()->selectRaw('batchId, sum(case when requestedAt is not null then 1 else 0 end) as sent, sum(case when lookedAt is not null then 1 else 0 end) as readN, '
            . 'sum(case when status = ? then coalesce(followers, 0) else 0 end) as reach', ['accepted'])->groupBy('batchId')->get() as $r) {
            $out[(int) $r->batchId] = ($out[(int) $r->batchId] ?? []) + ['sent' => (int) $r->sent, 'read' => (int) $r->readN, 'reach' => (int) $r->reach];
        }

        return $out;
    }

    /** One batch for the pages: where it is, its goal and how far, its numbers, its companies. */
    public static function summary(FbfBatch $b, array $n, $brandsByGroup, Carbon $now, array $c): array
    {
        $by = $n['by'] ?? [];
        $count = fn (array $keys) => array_sum(array_map(fn ($k) => $by[$k] ?? 0, $keys));
        $accepted = $count(['accepted']);
        $sent = (int) ($n['sent'] ?? 0);
        $goal = FbFriends::goalOf($b, ['sent' => $sent, 'accepted' => $accepted, 'reach' => (int) ($n['reach'] ?? 0)]);
        $g = FbfBatch::GOALS[$goal['kind']];
        $companies = collect($b->groupList())->map(fn ($id) => $brandsByGroup[$id] ?? null)->filter()->unique('id')->values()->all();
        $need = FbFriendRules::needs($b, $c);
        $division = FbfBatch::SOURCES[$need['source']];
        $days = $b->startedAt ? max(1, (int) $b->startedAt->copy()->startOfDay()->diffInDays($now->copy()->startOfDay()) + 1) : 0;
        $eta = null;
        if ($b->status === 'running' && $goal['target'] && ! $goal['reached'] && $days >= 3 && $goal['value'] > 0) {
            $eta = (int) ceil(($goal['target'] - $goal['value']) / ($goal['value'] / $days));
        }

        return [
            'id' => (int) $b->id, 'name' => $b->name, 'status' => $b->status, 'statusLabel' => FbfBatch::STATUSES[$b->status] ?? ucfirst($b->status),
            'source' => $need['source'], 'sourceLabel' => $division['label'], 'sourceIcon' => $division['icon'], 'topics' => $b->topicList(),
            'goal' => $goal + ['label' => $g['label'], 'unit' => $g['unit'], 'icon' => $g['icon'], 'eta' => $eta],
            'goalKind' => $b->goalKind, 'goalTarget' => $b->goalTarget,
            'lookFor' => (string) $b->lookFor, 'groupIds' => $b->groupList(), 'groups' => count($b->groupList()),
            'scoreMin' => $b->scoreMin, 'minFollowers' => $b->minFollowers, 'minFriends' => $b->minFriends, 'needPro' => $b->needPro, 'minPostsWeek' => $b->minPostsWeek,
            'needs' => $need, 'rules' => FbFriendRules::words($need),
            'companies' => $companies,
            'numbers' => [
                'found' => array_sum($by), 'read' => (int) ($n['read'] ?? 0), 'toSend' => $count(['queued', 'requesting']), 'sent' => $sent,
                'waiting' => $count(['requested', 'unsure']), 'accepted' => $accepted, 'cancelled' => $count(['cancelled']), 'declined' => $count(['declined']),
                'reach' => (int) ($n['reach'] ?? 0),
                'rate' => $sent ? round(100 * $accepted / $sent, 1) : null,
            ],
            'startedAt' => self::when($b->startedAt, 'M j, Y'), 'days' => $days,
            'finishedAt' => self::when($b->finishedAt, 'M j, Y'), 'note' => $b->finishReason,
            'createdAt' => self::when($b->created_at, 'M j, Y'),
        ];
    }

    /** Each group's company, for the batches' logos. */
    private static function brandsByGroup(int $uid): array
    {
        $groups = StudioFbGroup::forUser($uid)->whereNotNull('brandId')->get(['id', 'brandId']);
        $brands = StudioBrand::whereIn('id', $groups->pluck('brandId')->unique())->with('theme')->get()->keyBy('id')->map(fn ($b) => self::brand($b));

        return $groups->mapWithKeys(fn ($g) => [(int) $g->id => $brands[$g->brandId] ?? null])->all();
    }

    /** Every batch: running first, then paused, not run yet, finished; newest first in each. */
    public static function batches(int $uid, Carbon $now): array
    {
        $n = self::batchNumbers($uid);
        $brands = self::brandsByGroup($uid);
        $c = FbFriendPace::cfg(FbFriends::settings($uid));
        $rank = ['running' => 0, 'paused' => 1, 'draft' => 2, 'done' => 3];

        return FbfBatch::active()->forUser($uid)->orderByDesc('id')->get()
            ->sortBy(fn ($b) => $rank[$b->status] ?? 4, SORT_REGULAR)->values()
            ->map(fn ($b) => self::summary($b, $n[(int) $b->id] ?? [], $brands, $now, $c))->all();
    }

    /** One batch's own picture: its summary, flow, days, groups, AI scores and log. */
    public static function batch(int $uid, FbfBatch $b, Carbon $now): array
    {
        $n = self::batchNumbers($uid);
        $c = FbFriendPace::cfg(FbFriends::settings($uid));
        $people = fn () => self::people($uid, (int) $b->id);

        // its days: from the first run (or when it was made), the last BATCH_DAYS at most
        $start = ($b->startedAt ?: $b->created_at ?: $now)->copy()->timezone(self::TZ)->startOfDay();
        $from = $start->max($now->copy()->startOfDay()->subDays(self::BATCH_DAYS - 1));
        $dates = [];
        foreach (CarbonPeriod::create($from, $now->copy()->startOfDay()) as $d) {
            $dates[] = $d->format('Y-m-d');
        }
        $series = [];
        foreach (['found' => ['created_at', null], 'sent' => ['requestedAt', null], 'accepted' => ['acceptedAt', null], 'cancelled' => ['cancelledAt', null]] as $key => [$col, $status]) {
            $series[$key] = self::perDay($people()->when($status, fn ($q) => $q->where('status', $status)), $col, $from, $dates);
        }

        // its groups, every one picked (read or not)
        $groups = StudioFbGroup::forUser($uid)->whereIn('id', $b->groupList() ?: [0])->get(['id', 'brandId', 'name', 'url', 'memberCount', 'membership', 'status']);
        $brands = StudioBrand::whereIn('id', $groups->pluck('brandId')->filter()->unique())->with('theme')->get()->keyBy('id');
        $reads = FbfScan::active()->forUser($uid)->where('batchId', $b->id)->get(['groupId', 'status', 'startedAt', 'peopleAdded'])->groupBy('groupId');
        $byGroup = $people()->whereNotNull('groupId')->get(['groupId', 'status', 'requestedAt'])->groupBy('groupId');
        $groupRows = $groups->map(function ($g) use ($brands, $reads, $byGroup) {
            $r = $reads[$g->id] ?? collect();
            $p = $byGroup[$g->id] ?? collect();
            $sent = $p->whereNotNull('requestedAt')->count();
            $acc = $p->where('status', 'accepted')->count();
            $last = $r->sortBy('startedAt')->last();

            return [
                'id' => (int) $g->id, 'name' => $g->name ?: 'A Facebook group', 'url' => $g->url, 'company' => self::brand($brands[$g->brandId] ?? null),
                'members' => $g->memberCount !== null ? (int) $g->memberCount : null,
                'joined' => $g->membership === 'member' && $g->status !== 'removed',
                'reads' => $r->where('status', 'done')->count(), 'lastRead' => $last && $last->startedAt ? self::when($last->startedAt, 'M j') : null,
                'found' => $p->count(), 'sent' => $sent, 'accepted' => $acc, 'rate' => $sent ? round(100 * $acc / $sent, 1) : null,
            ];
        })->sortByDesc(fn ($r) => [$r['found'], $r['members'] ?? 0])->values()->all();

        $scores = array_fill(0, 10, 0);
        foreach ($people()->whereNotNull('score')->pluck('score') as $sc) {
            $scores[min(9, intdiv((int) $sc, 10))]++;
        }

        return [
            'batch' => self::summary($b, $n[(int) $b->id] ?? [], self::brandsByGroup($uid), $now, $c),
            'flow' => self::flow($uid, (int) $b->id),
            'dates' => $dates,
            'series' => $series,
            'groups' => $groupRows,
            'lists' => $b->fromFriends() ? self::lists($uid, $b, $now) : null,
            'next' => self::next($people()),
            'scores' => ['labels' => ['0-9', '10-19', '20-29', '30-39', '40-49', '50-59', '60-69', '70-79', '80-89', '90-100'], 'counts' => $scores],
            'top' => $people()->where('status', 'accepted')->orderByDesc('followers')->limit(5)->get(['id', 'name', 'profileUrl', 'fbKey', 'followers', 'score'])
                ->map(fn ($p) => ['name' => $p->name ?: 'Someone on Facebook', 'url' => $p->profileUrl ?: FbFriends::profileUrl($p->fbKey), 'followers' => $p->followers, 'score' => $p->score])->all(),
            'log' => self::log($uid, 14, (int) $b->id),
        ];
    }

    /** Who is in line for a request: the recommended people, best score first, with the reason. */
    private static function next($people): array
    {
        $rows = (clone $people)->whereIn('status', ['queued', 'requesting']);

        return [
            'total' => (clone $rows)->count(),
            'rows' => $rows->with('friend:id,name')->orderByDesc('score')->orderBy('id')->limit(self::NEXT_SHOWN)->get()->map(fn ($p) => [
                'id' => (int) $p->id, 'name' => $p->name ?: 'Someone on Facebook', 'url' => $p->profileUrl ?: FbFriends::profileUrl($p->fbKey),
                'followers' => $p->followers, 'friends' => $p->friendsCount, 'pro' => (bool) $p->creator, 'postsWeek' => $p->postsWeek, 'mutual' => $p->mutualFriends,
                'friendOf' => optional($p->friend)->name, 'topics' => $p->topics ?: [], 'work' => $p->work ?: $p->category, 'score' => $p->score, 'reason' => $p->scoreReason,
                'now' => $p->status === 'requesting',
            ])->all(),
        ];
    }

    /** Friends of friends: the friends whose lists this batch read (latest first), and how many are left. */
    private static function lists(int $uid, FbfBatch $b, Carbon $now): array
    {
        $scans = FbfScan::active()->forUser($uid)->where('batchId', $b->id)->where('kind', 'friend')->whereIn('status', ['done', 'scanning'])
            ->orderByDesc('startedAt')->orderByDesc('id')->get(['friendId', 'status', 'startedAt', 'peopleSeen'])->unique('friendId');
        $friends = FbfFriend::forUser($uid)->whereIn('id', $scans->pluck('friendId')->filter())->get()->keyBy('id');
        $people = self::people($uid, (int) $b->id)->whereNotNull('friendId')->get(['friendId', 'status', 'requestedAt', 'lookedAt', 'skipCode'])->groupBy('friendId');
        $known = FbfFriend::active()->forUser($uid);

        return [
            'known' => (clone $known)->count(), 'hidden' => (clone $known)->where('listState', 'hidden')->count(), 'left' => FbFriendLists::left($uid, $b, $now),
            'mineReadAt' => self::when(FbFriends::settings($uid)->myFriendsReadAt, 'M j'),
            'rows' => $scans->take(40)->filter(fn ($r) => isset($friends[$r->friendId]))->map(function ($r) use ($friends, $people) {
                $f = $friends[$r->friendId];
                $p = $people[$r->friendId] ?? collect();
                $sent = $p->whereNotNull('requestedAt')->count();
                $acc = $p->where('status', 'accepted')->count();

                return ['name' => $f->name ?: 'A friend', 'url' => $f->profileUrl, 'about' => $f->about, 'made' => $f->personId !== null,
                    'at' => self::when($r->startedAt, 'M j'), 'state' => $r->status === 'scanning' ? 'reading' : ((int) $r->peopleSeen > 0 ? 'open' : 'hidden'),
                    'people' => (int) $r->peopleSeen, 'found' => $p->count(), 'sent' => $sent, 'accepted' => $acc, 'rate' => $sent ? round(100 * $acc / $sent, 1) : null];
            })->values()->all(),
        ];
    }

    /** How many of a query's rows fall on each day ($col, Manila days). */
    private static function perDay($query, string $col, Carbon $from, array $dates): array
    {
        $map = array_fill_keys($dates, 0);
        foreach ($query->where($col, '>=', $from)->get([$col]) as $r) {
            $k = $r->{$col}->copy()->timezone(self::TZ)->format('Y-m-d');
            if (isset($map[$k])) {
                $map[$k]++;
            }
        }

        return array_values($map);
    }

    public static function log(int $uid, int $limit = 12, ?int $batchId = null): array
    {
        return FbfLog::forUser($uid)->when($batchId, fn ($q) => $q->where('batchId', $batchId))->orderByDesc('at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($l) => ['kind' => $l->kind, 'message' => $l->message, 'at' => self::when($l->at)])->all();
    }

    // ------------------------------------------------------------------
    // The Reports tab
    // ------------------------------------------------------------------

    /** The Reports tab for the last $days days (one batch, or one division, when given). */
    public static function reports(int $uid, int $days, ?int $batchId, Carbon $now, ?string $source = null): array
    {
        $source = $batchId ? null : $source;
        $days = in_array($days, self::RANGES, true) ? $days : 30;
        $from = $now->copy()->startOfDay()->subDays($days - 1);
        $people = fn () => self::people($uid, $batchId, $source);
        $dates = [];
        foreach (CarbonPeriod::create($from, $now->copy()->startOfDay()) as $d) {
            $dates[] = $d->format('Y-m-d');
        }
        $sent = self::perDay($people(), 'requestedAt', $from, $dates);
        $accepted = self::perDay($people(), 'acceptedAt', $from, $dates);
        $cancelled = self::perDay($people(), 'cancelledAt', $from, $dates);
        $declined = self::perDay($people()->where('status', 'declined'), 'endedAt', $from, $dates);

        $cohort = $people()->where('requestedAt', '>=', $from)->get(['status', 'batchId', 'groupId', 'friendId', 'followers']);
        $rate = fn ($rows) => $rows->count() ? round(100 * $rows->where('status', 'accepted')->count() / $rows->count(), 1) : null;
        $row = fn (string $name, $rows) => ['name' => $name, 'sent' => $rows->count(), 'accepted' => $rows->where('status', 'accepted')->count(), 'rate' => $rate($rows)];

        $all = FbfBatch::active()->forUser($uid)->when($source, fn ($q) => $q->where('source', $source))->orderBy('id')->get(['id', 'name', 'source']);
        $inRange = FbfPerson::active()->forUser($uid)->whereNotNull('batchId')->where('requestedAt', '>=', $from)->get(['status', 'batchId'])->groupBy('batchId');
        $byBatch = $all->map(fn ($b) => $row($b->name, $inRange[$b->id] ?? collect()))->filter(fn ($r) => $r['sent'] > 0)->values()->all();
        $sourceOf = FbfBatch::forUser($uid)->pluck('source', 'id');
        $byDivision = $inRange->flatten(1)->groupBy(fn ($p) => $sourceOf[$p->batchId] ?? 'groups');
        $byDivision = collect(FbfBatch::SOURCES)->map(fn ($d, $key) => $row($d['label'], $byDivision[$key] ?? collect()))->filter(fn ($r) => $r['sent'] > 0)->values()->all();

        $groupNames = StudioFbGroup::forUser($uid)->whereIn('id', $cohort->pluck('groupId')->filter()->unique())->pluck('name', 'id');
        $byGroup = $cohort->filter(fn ($p) => $p->groupId)->groupBy('groupId')->map(fn ($rows, $gid) => $row((string) ($groupNames[$gid] ?? 'A Facebook group'), $rows))
            ->sortByDesc('sent')->take(10)->values()->all();
        $friendNames = FbfFriend::forUser($uid)->whereIn('id', $cohort->pluck('friendId')->filter()->unique())->pluck('name', 'id');
        $byFriend = $cohort->filter(fn ($p) => $p->friendId)->groupBy('friendId')->map(fn ($rows, $id) => $row('Friends of ' . ($friendNames[$id] ?? 'a friend'), $rows))
            ->sortByDesc('sent')->take(10)->values()->all();
        $why = $people()->where('status', 'skipped')->where('lookedAt', '>=', $from)->selectRaw('skipCode, count(*) as n')->groupBy('skipCode')->pluck('n', 'skipCode');
        $why = collect(FbfPerson::SKIP_CODES)->map(fn ($label, $k) => ['name' => $label, 'n' => (int) ($why[$k] ?? 0)])->where('n', '>', 0)->sortByDesc('n')->values()->all();

        // the goals: every batch with a number, by what it aims for (all time: a goal is the batch's whole life)
        $all = collect(self::batches($uid, $now))->when($batchId, fn ($c) => $c->where('id', $batchId))->when($source, fn ($c) => $c->where('source', $source));
        $byGoal = [];
        foreach (FbfBatch::GOALS as $kind => $g) {
            $rows = $all->filter(fn ($b) => $b['goal']['kind'] === $kind && $b['goal']['target'])->values();
            if ($rows->isNotEmpty()) {
                $byGoal[] = ['kind' => $kind, 'label' => $g['label'], 'unit' => $g['unit'], 'icon' => $g['icon'],
                    'value' => (int) $rows->sum(fn ($b) => $b['goal']['value']), 'target' => (int) $rows->sum(fn ($b) => $b['goal']['target']),
                    'reached' => $rows->filter(fn ($b) => $b['goal']['reached'])->count(),
                    'batches' => $rows->map(fn ($b) => ['id' => $b['id'], 'name' => $b['name'], 'status' => $b['status'], 'statusLabel' => $b['statusLabel'],
                        'value' => $b['goal']['value'], 'target' => $b['goal']['target'], 'pct' => $b['goal']['pct'], 'reached' => $b['goal']['reached']])->all()];
            }
        }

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
            'byBatch' => $byBatch,
            'byGoal' => $byGoal,
            'byGroup' => $byGroup,
            'byFriend' => $byFriend,
            'byDivision' => $byDivision,
            'why' => $why,
            'read' => $people()->where('lookedAt', '>=', $from)->count(),
            'scores' => ['labels' => ['0-9', '10-19', '20-29', '30-39', '40-49', '50-59', '60-69', '70-79', '80-89', '90-100'], 'counts' => $scores],
            'self' => [
                'followers' => array_map(fn ($d) => isset($selfMap[$d]) && $selfMap[$d]->followers !== null ? (int) $selfMap[$d]->followers : null, $dates),
                'friends' => array_map(fn ($d) => isset($selfMap[$d]) && $selfMap[$d]->friendsCount !== null ? (int) $selfMap[$d]->friendsCount : null, $dates),
                'latest' => $self->last() ? ['followers' => $self->last()->followers, 'friends' => $self->last()->friendsCount] : null,
            ],
        ];
    }
}
