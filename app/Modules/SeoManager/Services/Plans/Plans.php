<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Support\SeoBadge;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The action plan's everyday work: work() is what seo:work runs every minute (write the plans whose
 * data is in, put new problems in the plan, look at the things marked done that are due, move the
 * finished batches to Archived, record the done batches' results), done() / reopen() / skip() what the page's buttons do to one thing, and
 * sync() keeps the things to do and the problems they are about telling the same story.
 */
final class Plans
{
    public static function installed(): bool
    {
        return Schema::hasTable('seo_plans') && Schema::hasTable('seo_plan_batches') && Schema::hasTable('seo_plan_items');
    }

    /** seo:work. Returns what it did: [plans, added, looked, archived (finished batches moved to Archived), recorded]. */
    public static function work(): array
    {
        $out = ['plans' => 0, 'added' => 0, 'looked' => 0, 'archived' => 0, 'recorded' => 0];
        if (!self::installed()) {
            return $out;
        }
        foreach (SeoPlan::active()->where('status', SeoPlan::COLLECTING)->orderBy('id')->get() as $p) {
            PlanMaker::tick($p);
        }
        foreach (['plans' => fn () => self::write(), 'synced' => fn () => self::sync(), 'added' => fn () => PlanIntake::work(), 'looked' => fn () => PlanChecks::work(), 'archived' => fn () => PlanResults::archiveFinished(), 'recorded' => fn () => PlanResults::work()] as $k => $do) {
            try {
                $out[$k] = $do();
            } catch (\Throwable $e) {
                Log::error('SEO action plan work failed', ['step' => $k, 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            }
        }

        return $out;
    }

    /** Right after "Analyze everything": the site checks it waits for, then the plan itself (seo:work goes on with what is left). */
    public static function push(int $planId): void
    {
        $p = SeoPlan::active()->find($planId);
        if (!$p) {
            return;
        }
        if ($p->status === SeoPlan::COLLECTING) {
            foreach (SeoRun::whereIn('id', array_filter(array_column($p->waits ?: [], 'run')) ?: [0])->where('status', SeoRun::QUEUED)->orderBy('id')->get() as $run) {
                (new Analyzer($run))->handle();   // takes it only when no worker has it
            }
            $p = PlanMaker::tick($p->refresh());
        }
        if ($p->status === SeoPlan::ANALYZING) {
            PlanMaker::analyze($p);
        }
    }

    private static function write(): int
    {
        $p = SeoPlan::active()->where('status', SeoPlan::ANALYZING)->orderBy('id')->first();

        return $p && PlanMaker::analyze($p) ? 1 : 0;
    }

    // ------------------------------------------------------------------ one thing

    /** Marked done: it is looked at now, its problems are done too, and the batch has begun. */
    public static function done(SeoPlanItem $i, string $who, ?string $url = null, ?string $note = null, ?Carbon $at = null): void
    {
        $now = $at ?: Carbon::now();
        $i->update([
            'status' => SeoPlanItem::DONE, 'doneAt' => $now, 'doneBy' => mb_substr($who, 0, 120), 'resultUrl' => $url ?: $i->resultUrl, 'note' => $note ?: $i->note,
            'checkState' => SeoPlanItem::WAITING, 'checkNote' => null, 'checkDetails' => null, 'checks' => 0, 'checkedAt' => null, 'confirmedAt' => null, 'nextCheckAt' => Carbon::now(), 'history' => [],
        ]);
        SeoPlanBatch::where('id', $i->batchId)->where(fn ($q) => $q->whereNull('startedAt')->orWhere('startedAt', '>', $now))->update(['startedAt' => $now, 'updated_at' => Carbon::now()]);
        if ($i->issueIds) {
            SeoIssue::whereIn('id', $i->issueIds)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->update(['status' => SeoIssue::DONE, 'doneAt' => $now, 'updated_at' => Carbon::now()]);
        }
        self::forget((int) $i->usersId);
    }

    /**
     * To do again. The problems it had marked done are open again too, and so are the dismissed ones
     * when dismissing them is what skipped it. $problems false = only this thing (one of its problems
     * was opened again by itself).
     */
    public static function reopen(SeoPlanItem $i, bool $problems = true): void
    {
        // a batch DS AXIS archived by itself comes back to Batches with it (2026-12-29: batches close as soon as all is done)
        if ($i->batchId && ($b = SeoPlanBatch::active()->find($i->batchId))) {
            PlanResults::bringBack($b);
        }
        $was = $i->status;
        $i->update(['status' => SeoPlanItem::TODO, 'doneAt' => null, 'doneBy' => null, 'checkState' => null, 'checkNote' => null, 'checkDetails' => null, 'checks' => 0,
            'checkedAt' => null, 'confirmedAt' => null, 'nextCheckAt' => null, 'history' => []]);
        if ($problems && $i->issueIds) {
            $mine = SeoIssue::whereIn('id', $i->issueIds)->get(['id', 'status']);
            $closed = $was === SeoPlanItem::DONE ? SeoIssue::DONE : ($mine->contains(fn ($x) => $x->isOpenish()) ? null : SeoIssue::DISMISSED);
            SeoIssue::whereIn('id', $mine->where('status', $closed)->pluck('id'))->update(['status' => SeoIssue::OPEN, 'doneAt' => null, 'updated_at' => Carbon::now()]);
        }
        $first = SeoPlanItem::active()->where('batchId', $i->batchId)->where('status', SeoPlanItem::DONE)->min('doneAt');
        SeoPlanBatch::where('id', $i->batchId)->where('status', SeoPlanBatch::OPEN)->update(['startedAt' => $first, 'updated_at' => Carbon::now()]);
        self::forget((int) $i->usersId);
    }

    /** Google tests the speed now: "Turn on the phone speed check" in the open batches is done. Returns how many. */
    public static function speedIsOn(int $userId, string $who): int
    {
        if (!self::installed()) {
            return 0;
        }
        $open = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::OPEN)->pluck('id');
        $items = SeoPlanItem::active()->whereIn('batchId', $open)->where('status', SeoPlanItem::TODO)->get()->filter(fn ($i) => ($i->checkRule['type'] ?? '') === 'psi_key');
        $items->each(fn ($i) => self::done($i, $who));

        return $items->count();
    }

    /** Not doing it: later plans leave it out. Its problem stays on the site's page, and in its score. */
    public static function skip(SeoPlanItem $i, ?string $note = null): void
    {
        $i->update(['status' => SeoPlanItem::SKIPPED, 'note' => $note ?: $i->note, 'nextCheckAt' => null]);
        self::forget((int) $i->usersId);
    }

    // ------------------------------------------------------------------ the plan and the problems

    /**
     * Problems the admin opened again (a dismissed one, a change undone) or wants in the plan: what
     * an open batch has of them is to do again, the rest goes into the plan. Returns the batch they
     * are in, or null when an analysis is being written (they come after that).
     */
    public static function bringBack(Collection $issues): ?SeoPlanBatch
    {
        $site = $issues->isNotEmpty() ? SeoSite::find($issues->first()->siteId) : null;
        if (!$site || !self::installed()) {
            return null;
        }
        $open = SeoPlanBatch::active()->where('usersId', $site->usersId)->where('status', SeoPlanBatch::OPEN)->get()->keyBy('id');
        $items = SeoPlanItem::active()->whereIn('batchId', $open->keys())->where('siteId', $site->id)->orderByDesc('batchId')->get();
        $new = collect();
        $batch = null;
        foreach ($issues as $x) {
            $i = $items->first(fn ($i) => in_array((int) $x->id, array_map('intval', $i->issueIds ?: []), true));
            if (!$i) {
                $new->push($x);
                continue;
            }
            if ($i->status !== SeoPlanItem::TODO) {
                self::reopen($i, false);
            }
            $batch = $open[$i->batchId];
        }

        return $new->isEmpty() ? $batch : PlanIntake::add((int) $site->usersId, (string) $site->businessKey, $new, true)['batch'];
    }

    /**
     * Where things are in the plan: [issues => [issueId => place], keys => ["siteId|key" => place]],
     * place = {batchId, itemId, batch, status, open}. An open batch wins over a done one, then the newest.
     */
    public static function places(array $siteIds): array
    {
        $out = ['issues' => [], 'keys' => []];
        if (!self::installed() || !$siteIds) {
            return $out;
        }
        $items = SeoPlanItem::active()->whereIn('siteId', $siteIds)->get(['id', 'batchId', 'siteId', 'issueIds', 'checkRule', 'status']);
        $batches = SeoPlanBatch::active()->whereIn('id', $items->pluck('batchId')->unique())->get(['id', 'number', 'status'])->keyBy('id');
        $items = $items->filter(fn ($i) => isset($batches[$i->batchId]))->sortBy(fn ($i) => [$batches[$i->batchId]->status === SeoPlanBatch::OPEN ? 1 : 0, $i->batchId]);
        foreach ($items as $i) {
            $b = $batches[$i->batchId];
            $place = ['batchId' => $b->id, 'itemId' => $i->id, 'batch' => $b->name(), 'status' => $i->status, 'open' => $b->status === SeoPlanBatch::OPEN];
            foreach ($i->issueIds ?: [] as $id) {
                $out['issues'][(int) $id] = $place;
            }
            foreach ((array) ($i->checkRule['keys'] ?? []) as $k) {
                $out['keys'][$i->siteId . '|' . $k] = $place;
            }
        }

        return $out;
    }

    /** The first things to do of these sites, the biggest impact first, then the least work: for the dashboard and a site's page. */
    public static function first(array $siteIds, int $n = 8): array
    {
        if (!self::installed() || !$siteIds) {
            return [];
        }
        $sites = SeoSite::whereIn('id', $siteIds)->get()->keyBy('id');

        return SeoPlanItem::active()->whereIn('siteId', $siteIds)->where('status', SeoPlanItem::TODO)
            ->whereIn('batchId', SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->select('id'))
            ->get(['id', 'batchId', 'siteId', 'itemOrder', 'title', 'why', 'impact', 'effort'])
            ->sortBy(fn ($i) => [SeoPlanItem::IMPACT[$i->impact] ?? 1, SeoPlanItem::EFFORT[$i->effort] ?? 1, $i->itemOrder, $i->id])->take($n)
            ->map(fn ($i) => ['itemId' => $i->id, 'batchId' => (int) $i->batchId, 'siteId' => (int) $i->siteId, 'site' => $sites[$i->siteId]->name, 'business' => $sites[$i->siteId]->businessKey,
                'title' => $i->title, 'why' => $i->why, 'impact' => $i->impact, 'effort' => $i->effort])->values()->all();
    }

    /**
     * What was done or dismissed on one of its problems (or fixed by an Approve button) counts for
     * the thing to do too, and a problem a full check opened again is looked at right away. Returns
     * how many things changed.
     */
    public static function sync(?int $userId = null): int
    {
        // what was left to do when its batch was marked done stays "not done": the next analysis has it again
        $mine = fn (?string $status = null) => SeoPlanBatch::active()->when($userId, fn ($q) => $q->where('usersId', $userId))->when($status, fn ($q) => $q->where('status', $status))->select('id');
        $items = SeoPlanItem::active()->when($userId, fn ($q) => $q->where('usersId', $userId))
            ->where(fn ($q) => $q->where(fn ($x) => $x->where('status', SeoPlanItem::DONE)->whereIn('batchId', $mine()))
                ->orWhere(fn ($x) => $x->where('status', SeoPlanItem::TODO)->whereIn('batchId', $mine(SeoPlanBatch::OPEN))))
            ->where('issueIds', 'like', '[%')->where('issueIds', '!=', '[]')->get(['id', 'usersId', 'batchId', 'issueIds', 'status', 'resultUrl', 'note', 'checkState', 'doneAt', 'checkedAt', 'nextCheckAt']);
        $ids = $items->pluck('issueIds')->flatten()->unique()->values();
        $issues = collect();
        foreach ($ids->chunk(500) as $c) {
            $issues = $issues->concat(SeoIssue::whereIn('id', $c)->get(['id', 'code', 'category', 'status', 'appliedAt', 'doneAt', 'updated_at']));
        }
        $issues = $issues->keyBy('id');
        $n = 0;
        foreach ($items as $i) {
            $mine = collect($i->issueIds)->map(fn ($id) => $issues[$id] ?? null)->filter();
            if ($mine->isEmpty()) {
                continue;
            }
            $open = $mine->filter(fn ($x) => $x->isOpenish());
            if ($i->status === SeoPlanItem::DONE) {
                // a check opened it again after the last look here: look now instead of next week
                if ($open->isNotEmpty() && $i->checkedAt && in_array($i->checkState, [SeoPlanItem::OK, SeoPlanItem::CHANGED], true)
                    && $i->nextCheckAt && $i->nextCheckAt->gt(Carbon::now()) && $open->max('updated_at') > $i->checkedAt) {
                    $i->update(['nextCheckAt' => Carbon::now()]);
                    $n++;
                }
                continue;
            }
            if ($open->isNotEmpty()) {
                continue;
            }
            // an idea a newer research no longer lists was not "done"
            if ($mine->contains(fn ($x) => $x->status === SeoIssue::GONE && ($x->category === SeoIssue::GROWTH || $x->code === 'link_opportunities'))) {
                continue;
            }
            $done = $mine->filter(fn ($x) => in_array($x->status, [SeoIssue::APPLIED, SeoIssue::DONE, SeoIssue::GONE], true));
            if ($done->isEmpty()) {
                self::skip($i, 'Its problem was dismissed.');
            } else {
                $at = $done->map(fn ($x) => $x->appliedAt ?: $x->doneAt)->filter()->max();
                $applied = $done->filter(fn ($x) => $x->status === SeoIssue::APPLIED)->pluck('id');
                $who = $applied->isNotEmpty() && $done->contains(fn ($x) => $x->status === SeoIssue::APPLIED && $x->code === 'broken_images') ? \App\Modules\SeoManager\Services\PictureMend::DONE_BY
                    : ($applied->isNotEmpty() ? (\App\Modules\SeoManager\Models\SeoFixLog::whereIn('issueId', $applied)->whereNull('undoneAt')->where('appliedBy', '!=', \App\Modules\SeoManager\Services\AutoApprove::WHO)->exists()
                    ? 'DS AXIS, as you approved' : 'DS AXIS by itself (Settings > Checks: titles and descriptions)')
                    : ($done->contains(fn ($x) => $x->status === SeoIssue::DONE) ? 'you, problem by problem' : 'a check that did not find it any more'));
                self::done($i, $who, null, null, $at ? Carbon::parse($at) : null);
            }
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------------ the number in the menu

    /** Things marked done whose change is not on the website (or not any more). Never throws: it is on every page. */
    public static function attention(?int $userId): int
    {
        if (!$userId) {
            return 0;
        }
        try {
            return (int) Cache::remember('seo_plan_badge:' . $userId, 60, fn () => self::installed()
                ? SeoPlanItem::active()->forUser($userId)->where('status', SeoPlanItem::DONE)->whereIn('checkState', [SeoPlanItem::MISSING, SeoPlanItem::BACK])
                    ->whereIn('batchId', SeoPlanBatch::active()->forUser($userId)->select('id'))->count() : 0);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function forget(int $userId): void
    {
        Cache::forget('seo_plan_badge:' . $userId);
        SeoBadge::forget($userId);
    }
}
