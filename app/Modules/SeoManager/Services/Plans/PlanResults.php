<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\FixImpact;
use App\Modules\SeoManager\Services\Growth\AneeRefit;
use App\Modules\SeoManager\Services\Reports;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reports > Batches: what changed after a batch of the action plan was marked done.
 *
 * Marking it done keeps the "before": the 28 days before the first thing in it was done (clicks,
 * times seen, click rate, position, visits, visits that stay, goals, each as a daily average), the
 * sites' scores and where the tracked keywords stood. Then 1, 2, 4, 8 and 12 weeks later the same
 * numbers are recorded against it (three days late: Search Console's delay), so the report keeps how
 * a batch did after a week and after three months, also when later batches move the numbers again.
 * In between the report compares with the newest numbers there are.
 *
 * Same arithmetic and verdicts as Fix impact (FixImpact::window / changes / verdict).
 */
final class PlanResults
{
    const DAYS = [7, 14, 28, 56, 84];
    const WINDOW = 28;

    /** Who marked a finished batch done, and how long after its last thing was done (archiveFinished). */
    const ARCHIVER = 'DS AXIS (everything in it was done)';
    const SETTLE_MINUTES = 60;

    // ------------------------------------------------------------------ closing and opening a batch

    /** Mark the batch done. What is still to do stays in it as not done (the next analysis plans it again). Returns how many. */
    public static function close(SeoPlanBatch $b, string $who): int
    {
        $now = Carbon::now();
        $start = $b->startedAt ?: $now;
        $b->update([
            'status' => SeoPlanBatch::DONE, 'doneAt' => $now, 'doneBy' => mb_substr($who, 0, 120), 'startedAt' => $start,
            'baseline' => self::baseline($b, $start), 'records' => [], 'nextRecordAt' => self::due($now, self::DAYS[0]),
        ]);

        return SeoPlanItem::active()->where('batchId', $b->id)->where('status', SeoPlanItem::TODO)->count();
    }

    /**
     * A finished batch goes to Archived by itself (2026-12-24; the user: "for completed batch auto move it to archives
     * (have an archived in action plan)"). Finished: nothing in it is to do, something in it is done, DS AXIS has looked
     * at every done thing on the website and none is missing there (a missing one keeps it in Batches, where it shows),
     * and the last was done an hour ago or more (time to change one's mind). It is marked done as by the button: Reports >
     * Batches records what changed after it. Left alone: a batch the analysis may still be reading (the company is being
     * analyzed), one whose Content growth run still puts things in it, anee.io's "Recommend anee.io" batch, which
     * closes itself when every post is read (AneeRefit), and a batch switched "Ready to be fixed", which the desktop app's
     * own closer marks done a day after its last fix (DesktopApp::closeFinished: an undo can still put a thing back on the
     * list until then). seo:work runs it every minute. Returns how many.
     */
    public static function archiveFinished(int $max = 50): int
    {
        if (!Plans::installed()) {
            return 0;
        }
        $ids = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)
            ->whereNotIn('id', SeoPlanItem::active()->where('status', SeoPlanItem::TODO)->select('batchId'))
            ->whereIn('id', SeoPlanItem::active()->where('status', SeoPlanItem::DONE)->select('batchId'))
            ->when(PlanOwn::ready(), fn ($q) => $q->where(fn ($w) => $w->whereNull('madeBy')->orWhere('madeBy', '!=', AneeRefit::WHO)))
            ->when(DesktopApp::ready(), fn ($q) => $q->where('readyToFix', false))
            ->orderBy('id')->limit($max)->pluck('id');
        $n = 0;
        foreach (SeoPlanBatch::whereIn('id', $ids->all() ?: [0])->orderBy('id')->get() as $b) {
            if (self::finished($b) !== null) {
                continue;
            }
            $closed = DB::transaction(function () use ($b) {
                $b = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->lockForUpdate()->find($b->id);
                if (!$b || self::finished($b) !== null) {
                    return false;
                }
                self::close($b, self::ARCHIVER);

                return true;
            });
            if ($closed) {
                Plans::forget((int) $b->usersId);
                $n++;
            }
        }

        return $n;
    }

    /** How long after its last done thing a finished batch moves to Archived: a day for one the desktop app fixes, else an hour. */
    public static function settleMinutes(SeoPlanBatch $b): int
    {
        return $b->readyToFix && DesktopApp::ready() ? DesktopApp::CLOSE_HOURS * 60 : self::SETTLE_MINUTES;
    }

    /**
     * Why an open batch is not archived yet, or null when it is finished. For the page: 'todo' (something is to do),
     * 'nothing' (nothing in it is done), 'looking' (DS AXIS has not looked at a done thing yet), 'missing' (a done thing is
     * not on the website), 'settling' (its last thing was done less than settleMinutes() ago), 'busy' (an analysis or a
     * Content growth run still works on it), 'own' (anee.io's rewrites, closed by themselves). A batch switched ready
     * for the desktop app: only 'todo', 'nothing' and 'settling' (its closer does not wait for the looks).
     */
    public static function finished(SeoPlanBatch $b): ?string
    {
        if ($b->status !== SeoPlanBatch::OPEN) {
            return 'todo';
        }
        if (PlanOwn::ready() && $b->madeBy === AneeRefit::WHO) {
            return 'own';
        }
        $items = SeoPlanItem::active()->where('batchId', $b->id)->get(['id', 'status', 'checkState', 'doneAt']);
        $done = $items->where('status', SeoPlanItem::DONE);
        if ($items->contains('status', SeoPlanItem::TODO)) {
            return 'todo';
        }
        if ($done->isEmpty()) {
            return 'nothing';
        }
        $last = $done->max('doneAt');
        $settling = $last && $last->gt(Carbon::now()->subMinutes(self::settleMinutes($b)));
        if ($b->readyToFix && DesktopApp::ready()) {
            return $settling ? 'settling' : null;
        }
        if ($done->contains(fn ($i) => $i->checkState === SeoPlanItem::WAITING)) {
            return 'looking';
        }
        if ($done->contains(fn ($i) => in_array($i->checkState, [SeoPlanItem::MISSING, SeoPlanItem::BACK], true))) {
            return 'missing';
        }
        if ($settling) {
            return 'settling';
        }
        if (SeoPlan::active()->where('usersId', $b->usersId)->where('businessKey', $b->businessKey)->whereIn('status', [SeoPlan::COLLECTING, SeoPlan::ANALYZING])->exists()) {
            return 'busy';
        }
        if (Schema::hasTable('seo_growth_runs') && SeoGrowthRun::active()->where('batchId', $b->id)->whereIn('status', [SeoGrowthRun::QUEUED, SeoGrowthRun::RUNNING])->exists()) {
            return 'busy';
        }

        return null;
    }

    /** Open it again: its results start over when it is marked done again. Returns how many things left it, because a newer batch has them. */
    public static function reopen(SeoPlanBatch $b): int
    {
        $b->update(['status' => SeoPlanBatch::OPEN, 'doneAt' => null, 'doneBy' => null, 'baseline' => null, 'records' => null, 'nextRecordAt' => null]);

        return PlanMaker::dropHeld($b);
    }

    /** The day a record can be made: N full days after, plus Search Console's delay. */
    private static function due(Carbon $doneAt, int $days): Carbon
    {
        return $doneAt->copy()->timezone('Asia/Manila')->startOfDay()->addDays($days + FixImpact::GSC_LAG + 1)->setTimezone(config('app.timezone'));
    }

    /** The sites the batch changed (else all it is about). */
    public static function siteIds(SeoPlanBatch $b): array
    {
        $items = SeoPlanItem::active()->where('batchId', $b->id)->get(['siteId', 'status']);
        $ids = $items->where('status', SeoPlanItem::DONE)->pluck('siteId')->unique()->values()->all() ?: $items->pluck('siteId')->unique()->values()->all();

        return SeoSite::active()->whereIn('id', $ids ?: [0])->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    private static function baseline(SeoPlanBatch $b, Carbon $start): array
    {
        $ids = self::siteIds($b);
        $pivot = $start->copy()->timezone('Asia/Manila')->startOfDay();
        $from = $pivot->copy()->subDays(self::WINDOW);
        $to = $pivot->copy()->subDay();
        $sites = [];
        foreach ($ids as $id) {
            $sites[$id] = self::numbers([$id], $from, $to) + ['score' => self::scoreBefore($id, $start)];
        }

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'pivot' => $pivot->toDateString(), 'siteIds' => $ids,
            'total' => self::numbers($ids, $from, $to), 'sites' => $sites, 'keywords' => self::positionsBefore($ids, $pivot),
            'problems' => self::openProblems($ids),
        ];
    }

    private static function numbers(array $ids, Carbon $from, Carbon $to): array
    {
        $days = $ids ? Reports::daily($ids, $from->copy(), $to->copy()) : [];
        $k = array_filter(array_column($days, 'keyEvents'), fn ($v) => $v !== null);

        return FixImpact::window($days) + ['keyEvents' => $k ? round(array_sum($k) / count($k), 2) : null, 'keyDays' => count($k)];
    }

    /** The score of the last check before the batch began. */
    private static function scoreBefore(int $siteId, Carbon $start): ?int
    {
        $s = SeoRun::where('siteId', $siteId)->where('status', SeoRun::DONE)->where('finishedAt', '<=', $start)->orderByDesc('id')->value('score');
        $s ??= SeoSite::where('id', $siteId)->value('score');

        return $s !== null ? (int) $s : null;
    }

    private static function openProblems(array $ids): int
    {
        return SeoIssue::active()->whereIn('siteId', $ids ?: [0])->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->where('category', '!=', SeoIssue::GROWTH)->count();
    }

    /** keywordId => the position it had when the batch began (null = not on Google). */
    private static function positionsBefore(array $ids, Carbon $pivot): array
    {
        $out = [];
        $kws = SeoKeyword::active()->whereIn('siteId', $ids ?: [0])->orderByRaw('COALESCE(volume, 0) DESC')->limit(300)->get(['id', 'position', 'positionAt']);
        $last = SeoKeywordPosition::whereIn('keywordId', $kws->pluck('id'))->whereDate('day', '<=', $pivot->toDateString())
            ->selectRaw('keywordId, MAX(day) as day')->groupBy('keywordId')->get()->mapWithKeys(fn ($r) => [(int) $r->keywordId => substr((string) $r->day, 0, 10)]);
        $rows = SeoKeywordPosition::whereIn('keywordId', $last->keys())->whereIn('day', $last->values()->unique())->get(['keywordId', 'day', 'position'])
            ->keyBy(fn ($r) => $r->keywordId . '|' . substr((string) $r->day, 0, 10));
        foreach ($kws as $k) {
            if (isset($last[$k->id])) {
                $p = $rows[$k->id . '|' . $last[$k->id]] ?? null;
                $out[$k->id] = $p && $p->position !== null ? round((float) $p->position, 1) : null;
            } elseif ($k->positionAt) {
                $out[$k->id] = $k->position !== null ? round((float) $k->position, 1) : null;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ the records

    /** Record what is due (seo:work). */
    public static function work(int $max = 10): int
    {
        $n = 0;
        foreach (SeoPlanBatch::active()->where('status', SeoPlanBatch::DONE)->whereNotNull('nextRecordAt')->where('nextRecordAt', '<=', Carbon::now())->orderBy('nextRecordAt')->limit($max)->get() as $b) {
            self::record($b);
            $n++;
        }

        return $n;
    }

    /** Every record whose day has come. */
    public static function record(SeoPlanBatch $b): void
    {
        $records = $b->records ?: [];
        $have = array_column($records, 'day');
        $next = null;
        foreach (self::DAYS as $day) {
            if (in_array($day, $have, true)) {
                continue;
            }
            $due = self::due($b->doneAt, $day);
            if ($due->gt(Carbon::now())) {
                $next = $due;
                break;
            }
            $records[] = self::at($b, $day);
        }
        $b->update(['records' => $records, 'nextRecordAt' => $next]);
    }

    /** The numbers N days after: the last 28 of those days (fewer when N is less) against the ones before the batch. */
    private static function at(SeoPlanBatch $b, int $day): array
    {
        $done = $b->doneAt->copy()->timezone('Asia/Manila')->startOfDay();
        $to = $done->copy()->addDays($day);
        $from = $to->copy()->subDays(min($day, self::WINDOW) - 1);

        return ['day' => $day, 'at' => Carbon::now('Asia/Manila')->format('Y-m-d H:i')] + self::compare($b, $from, $to, min($day, self::WINDOW));
    }

    private static function compare(SeoPlanBatch $b, Carbon $from, ?Carbon $to, int $days): array
    {
        $base = $b->baseline ?: [];
        $ids = array_map('intval', $base['siteIds'] ?? []);
        $one = function (array $ids, array $before) use ($from, $to, $days) {
            $now = $to && $to->gte($from) ? self::numbers($ids, $from, $to) : FixImpact::window([]) + ['keyEvents' => null, 'keyDays' => 0];

            return ['now' => $now, 'changes' => self::changes($before, $now), 'verdict' => self::verdict($before, $now, $days)];
        };
        $sites = [];
        foreach ($ids as $id) {
            $s = $base['sites'][$id] ?? $base['sites'][(string) $id] ?? [];
            $score = SeoSite::where('id', $id)->value('score');
            $sites[$id] = $one([$id], $s) + ['score' => $score !== null ? (int) $score : null];
        }

        return [
            'from' => $from->toDateString(), 'to' => $to ? $to->toDateString() : null, 'days' => $days,
        ] + $one($ids, $base['total'] ?? []) + ['sites' => $sites, 'keywords' => self::moved($base['keywords'] ?? []), 'problems' => self::openProblems($ids)];
    }

    private static function changes(array $b, array $a): array
    {
        $empty = FixImpact::window([]);
        $pct = ($b['keyEvents'] ?? null) !== null && ($a['keyEvents'] ?? null) !== null && $b['keyEvents'] > 0 ? round(($a['keyEvents'] - $b['keyEvents']) / $b['keyEvents'] * 100, 1) : null;

        return FixImpact::changes($b + $empty, $a + $empty) + ['keyEvents' => $pct];
    }

    /** Fix impact's verdict by Google's clicks; without Search Console, by visits (10% either way). */
    private static function verdict(array $b, array $a, int $days): string
    {
        $empty = FixImpact::window([]);
        $b += $empty;
        $a += $empty;
        $v = FixImpact::verdict($b, $a, $days);
        if ($v === 'nodata' && $b['sessions'] !== null) {
            if ($days < FixImpact::MIN_AFTER || $a['sessions'] === null) {
                return 'early';
            }
            if ($b['sessions'] * max(1, $b['gaDays']) < 20 && $a['sessions'] * max(1, $a['gaDays']) < 20) {
                return 'little';
            }
            $c = $b['sessions'] > 0 ? ($a['sessions'] - $b['sessions']) / $b['sessions'] : 1;

            return $c >= 0.1 ? 'better' : ($c <= -0.1 ? 'worse' : 'same');
        }

        return $v;
    }

    /** How the keywords moved since: [up, down, same, new (on Google now), lost]. */
    private static function moved(array $before): array
    {
        $out = ['up' => 0, 'down' => 0, 'same' => 0, 'new' => 0, 'lost' => 0];
        foreach (SeoKeyword::active()->whereIn('id', array_keys($before) ?: [0])->get(['id', 'position']) as $k) {
            $out[self::move($before[$k->id] ?? null, $k->position !== null ? (float) $k->position : null) ?? 'same']++;
        }

        return $out;
    }

    private static function move(?float $was, ?float $now): ?string
    {
        if ($was === null && $now === null) {
            return null;
        }
        if ($was === null) {
            return 'new';
        }
        if ($now === null) {
            return 'lost';
        }

        return $was - $now >= 0.5 ? 'up' : ($now - $was >= 0.5 ? 'down' : 'same');
    }

    // ------------------------------------------------------------------ the report

    /** The newest numbers there are against the ones before the batch: after it was done, at most 28 days. */
    public static function now(SeoPlanBatch $b): array
    {
        $done = $b->doneAt->copy()->timezone('Asia/Manila')->startOfDay();
        $first = $done->copy()->addDay();
        $yesterday = Carbon::now('Asia/Manila')->startOfDay()->subDay();
        $ids = array_map('intval', $b->baseline['siteIds'] ?? []);
        $g = $a = null;
        foreach ($ids && $first->lte($yesterday) ? Reports::daily($ids, $first->copy()->max($yesterday->copy()->subDays(60)), $yesterday->copy()) : [] as $day => $d) {
            $g = $d['impressions'] !== null ? $day : $g;
            $a = $d['sessions'] !== null ? $day : $a;
        }
        // without Search Console before, the visits' newest day counts
        $last = ($b->baseline['total']['impressions'] ?? null) !== null || $g ? $g : $a;
        $to = $last ? Carbon::parse($last, 'Asia/Manila') : null;
        $days = $to ? (int) $first->diffInDays($to) + 1 : 0;
        $from = $to ? $to->copy()->subDays(min(self::WINDOW, max(1, $days)) - 1)->max($first) : $first->copy();
        $r = self::compare($b, $from, $to, $days);
        $r['readyOn'] = $r['verdict'] === 'early' ? $first->copy()->addDays(FixImpact::MIN_AFTER - 1 + FixImpact::GSC_LAG)->max($yesterday->copy()->addDays(2))->toDateString() : null;

        return $r;
    }

    /** The result in a sentence or two. */
    private static function sentence(SeoPlanBatch $b, array $now): string
    {
        $was = ($b->baseline['total'] ?? []) + FixImpact::window([]) + ['keyEvents' => null];
        $is = $now['now'];
        $c = $now['changes'];
        $name = $b->name();
        if ($now['verdict'] === 'early') {
            return $name . ' was marked done on ' . $b->doneAt->copy()->timezone('Asia/Manila')->format('j M Y') . '. The first comparison is there around '
                . Carbon::parse($now['readyOn'])->format('j M Y') . ', when a week of numbers is in.';
        }
        if ($now['verdict'] === 'nodata') {
            return 'There are no numbers to compare: connect Search Console or Google Analytics for this company\'s websites (Sites), and run a check.';
        }
        if ($now['verdict'] === 'little') {
            return 'Too few people saw or visited the website before and after ' . $name . ' to say if it helped.';
        }
        $parts = [];
        foreach (['clicks' => 'clicks from Google went', 'sessions' => 'visits went', 'keyEvents' => 'goals reached went'] as $k => $label) {
            if ($was[$k] !== null && $is[$k] !== null && ($was[$k] > 0 || $is[$k] > 0)) {
                $parts[] = $label . ' from ' . self::plainNumber($was[$k]) . ' to ' . self::plainNumber($is[$k]) . ' a day' . self::plainPct($c[$k]);
            }
        }
        if (!$parts) {
            return 'Since ' . $name . ' nobody came from Google or visited, before or after it.';
        }
        $last = array_pop($parts);

        return 'Since ' . $name . ', ' . ($parts ? implode(', ', $parts) . ' and ' : '') . $last . '.';
    }

    private static function plainNumber($v): string
    {
        return (float) $v >= 100 ? number_format((float) $v) : (string) round((float) $v, 1);
    }

    private static function plainPct(?float $v): string
    {
        return $v === null ? '' : (abs($v) < 0.5 ? ' (the same)' : ' (' . ($v > 0 ? 'up ' : 'down ') . (abs($v) < 10 ? round(abs($v), 1) : number_format(abs($v))) . '%)');
    }

    /** The done batches of a company (or of all), the newest first, each with its newest numbers. */
    public static function list(int $userId, ?string $businessKey = null): array
    {
        $batches = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::DONE)->when($businessKey, fn ($q) => $q->where('businessKey', $businessKey))
            ->orderByDesc('doneAt')->orderByDesc('id')->limit(60)->get();
        $items = SeoPlanItem::active()->whereIn('batchId', $batches->pluck('id'))->get(['id', 'batchId', 'status', 'checkState', 'siteId'])->groupBy('batchId');

        return $batches->map(function (SeoPlanBatch $b) use ($items) {
            $now = self::now($b);

            return $b->toBrief($items[$b->id] ?? []) + ['business' => $b->business(), 'verdict' => $now['verdict'], 'readyOn' => $now['readyOn'], 'changes' => $now['changes'], 'after' => $now['now'],
                'before' => $b->baseline['total'] ?? null, 'days' => $now['days'], 'records' => count($b->records ?: []), 'keywords' => $now['keywords']];
        })->values()->all();
    }

    /** One done batch, everything the report shows but its pages (those ask Search Console). */
    public static function detail(SeoPlanBatch $b): array
    {
        $base = $b->baseline ?: [];
        $ids = array_map('intval', $base['siteIds'] ?? []);
        $sites = SeoSite::whereIn('id', $ids ?: [0])->get()->keyBy('id');
        $items = SeoPlanItem::active()->where('batchId', $b->id)->orderBy('itemOrder')->get();
        $now = self::now($b);
        $from = Carbon::parse($base['from'] ?? $b->doneAt, 'Asia/Manila');
        $to = Carbon::now('Asia/Manila')->startOfDay()->subDay();
        if ($from->diffInDays($to) > 200) {
            $to = $from->copy()->addDays(200);
        }
        $others = SeoPlanBatch::active()->forUser($b->usersId)->where('businessKey', $b->businessKey)->where('status', SeoPlanBatch::DONE)->where('id', '!=', $b->id)
            ->where('doneAt', '>=', $from)->orderBy('doneAt')->get();
        $records = $b->records ?: [];
        $upcoming = [];
        foreach (self::DAYS as $d) {
            if (!in_array($d, array_column($records, 'day'), true)) {
                $upcoming[] = ['day' => $d, 'on' => self::due($b->doneAt, $d)->timezone('Asia/Manila')->toDateString()];
            }
        }

        return [
            'batch' => $b->toBrief($items) + ['business' => $b->business()],
            'before' => $base['total'] ?? null, 'range' => ['from' => $base['from'] ?? null, 'to' => $base['to'] ?? null], 'pivot' => $base['pivot'] ?? null,
            'now' => $now, 'summary' => self::sentence($b, $now), 'records' => $records, 'upcoming' => $upcoming,
            'problems' => ['before' => $base['problems'] ?? null, 'now' => $now['problems']],
            'sites' => array_values(array_filter(array_map(fn ($id) => isset($sites[$id]) ? [
                'id' => $id, 'name' => $sites[$id]->name, 'before' => $base['sites'][$id] ?? null, 'scoreBefore' => $base['sites'][$id]['score'] ?? null,
            ] + ($now['sites'][$id] ?? []) : null, $ids))),
            'daily' => array_map(fn ($d) => array_intersect_key($d, array_flip(['day', 'clicks', 'impressions', 'ctr', 'position', 'sessions', 'engagementRate', 'keyEvents'])),
                $ids && $from->lte($to) ? array_values(Reports::daily($ids, $from->copy(), $to->copy())) : []),
            'others' => $others->map(fn ($o) => ['id' => $o->id, 'name' => $o->name(), 'day' => $o->doneAt->timezone('Asia/Manila')->toDateString()])->all(),
            'items' => $items->map(fn (SeoPlanItem $i) => [
                'id' => $i->id, 'title' => $i->title, 'area' => $i->area, 'group' => TaskGroups::name($i->group()), 'site' => optional($sites[$i->siteId] ?? null)->name, 'url' => $i->url, 'resultUrl' => $i->resultUrl, 'status' => $i->status,
                'doneAt' => $i->doneAt ? $i->doneAt->timezone('Asia/Manila')->format('Y-m-d') : null, 'state' => $i->checkState, 'note' => $i->checkNote,
            ])->all(),
            'keywords' => self::keywords($b, $items, $sites),
        ];
    }

    /** The keywords the batch worked on, then the ones that moved most: where they stood and stand. */
    private static function keywords(SeoPlanBatch $b, Collection $items, Collection $sites): array
    {
        $before = (array) ($b->baseline['keywords'] ?? []);
        $mine = $items->where('status', SeoPlanItem::DONE)->pluck('keyword')->filter()->map(fn ($k) => SeoKeyword::clean($k))->flip();
        $rows = [];
        foreach (SeoKeyword::active()->whereIn('siteId', $sites->keys()->all() ?: [0])->get(['id', 'siteId', 'keyword', 'position', 'volume', 'clicks']) as $k) {
            $known = array_key_exists($k->id, $before);
            $worked = isset($mine[SeoKeyword::clean($k->keyword)]);
            if (!$known && !$worked) {
                continue;
            }
            $was = $known && $before[$k->id] !== null ? (float) $before[$k->id] : null;
            $now = $k->position !== null ? round((float) $k->position, 1) : null;
            $move = self::move($was, $now);
            if (!$worked && in_array($move, [null, 'same'], true)) {
                continue;
            }
            $rows[] = ['keyword' => $k->keyword, 'site' => $sites[$k->siteId]->name, 'before' => $was, 'now' => $now, 'move' => $move, 'places' => $was !== null && $now !== null ? round($was - $now, 1) : null,
                'volume' => $k->volume, 'clicks' => $k->clicks, 'worked' => $worked];
        }
        usort($rows, fn ($x, $y) => [$y['worked'], $y['move'] === 'new' ? 50 : abs((float) $y['places']), $y['volume']] <=> [$x['worked'], $x['move'] === 'new' ? 50 : abs((float) $x['places']), $x['volume']]);

        return array_slice($rows, 0, 40);
    }

    /** Each page the batch changed, before and after (Search Console). */
    public static function pages(SeoPlanBatch $b): array
    {
        $fixes = [];
        foreach (SeoPlanItem::active()->where('batchId', $b->id)->where('status', SeoPlanItem::DONE)->get() as $i) {
            $urls = array_filter([$i->resultUrl && ($i->checkRule['type'] ?? '') !== 'link_from' ? $i->resultUrl : null, $i->url]);
            $urls = $urls ?: ($i->issueIds ? PlanMaker::issueUrls($i->issueIds) : []);
            foreach (array_slice(array_unique($urls), 0, 10) as $u) {
                $fixes[] = ['issueId' => $i->id, 'siteId' => (int) $i->siteId, 'url' => $u, 'title' => $i->title, 'how' => 'done',
                    'day' => ($i->doneAt ?: $b->doneAt)->copy()->timezone('Asia/Manila')->toDateString()];
            }
        }
        usort($fixes, fn ($x, $y) => [$x['day'], $x['issueId']] <=> [$y['day'], $y['issueId']]);
        $sites = SeoSite::active()->whereIn('id', array_unique(array_column($fixes, 'siteId')) ?: [0])->get()->keyBy('id');
        $out = FixImpact::pages((int) $b->usersId, $sites, $fixes);
        if ($out['status'] === 'none') {
            $out['note'] = 'Nothing done in this batch is about one page.';
        }

        return $out;
    }
}
