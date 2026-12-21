<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The action plan is the one list of things to do, so a problem found after an analysis (by a
 * daily check, an Ubersuggest research, or added from Goals) goes into it by itself: in the newest
 * open batch of its company, written by the rules, or in a batch of its own when none is open. The
 * next analysis reads it with everything else. Things put in here have planId 0.
 *
 * seo_issues.plannedAt says the plan knows a problem: what an analysis left out on purpose, or was
 * in a batch the admin deleted, does not come back by itself. A problem a check opens again after
 * it was fixed is new again (Analyzer empties plannedAt).
 */
final class PlanIntake
{
    private static bool $ready = false;

    /** The tables and the column are there (the code can be on a server a moment before its migration). */
    public static function ready(): bool
    {
        return self::$ready = self::$ready || (Plans::installed() && Schema::hasColumn('seo_issues', 'plannedAt'));
    }

    /** seo:work: every open problem no plan knows yet. Returns how many things it added. */
    public static function work(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $new = SeoIssue::active()->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->whereNull('plannedAt')
            ->whereIn('siteId', SeoSite::active()->select('id'))->orderBy('id')->get();
        if ($new->isEmpty()) {
            return 0;
        }
        // a check that is on its way may still change or close them
        $busy = SeoRun::whereIn('siteId', $new->pluck('siteId')->unique())->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->pluck('siteId')->flip();
        $sites = SeoSite::whereIn('id', $new->pluck('siteId')->unique())->get()->keyBy('id');
        $n = 0;
        foreach ($new->reject(fn ($i) => isset($busy[$i->siteId]))->groupBy(fn ($i) => $sites[$i->siteId]->usersId . '|' . $sites[$i->siteId]->businessKey) as $rows) {
            $site = $sites[$rows->first()->siteId];
            $n += self::add((int) $site->usersId, (string) $site->businessKey, $rows)['added'];
        }

        return $n;
    }

    /**
     * Put problems of one company in its plan.
     *
     * @param bool $asked the admin wants it there (opened again, added from Goals): also when they skipped it, or an old batch has it
     * @return array{added: int, batch: ?SeoPlanBatch} batch null = an analysis is being written (what it does not see comes after it), or nothing was new
     */
    public static function add(int $userId, string $businessKey, Collection $issues, bool $asked = false): array
    {
        $later = function () use ($issues, $asked) {
            if ($asked) {   // seo:work puts them in, when the analysis did not
                SeoIssue::whereIn('id', $issues->pluck('id'))->toBase()->update(['plannedAt' => null]);
            }

            return ['added' => 0, 'batch' => null];
        };
        if (!self::ready() || $issues->isEmpty()) {
            return ['added' => 0, 'batch' => null];
        }
        if (PlanMaker::running($userId, $businessKey)) {
            return $later();
        }
        $lock = Cache::lock('seo-plan-intake-' . $userId . '-' . $businessKey, 300);
        try {
            $lock->block(5);
        } catch (LockTimeoutException $e) {
            return $later();
        }
        try {
            // as they are now: another worker may have been here first
            $issues = SeoIssue::active()->whereIn('id', $issues->pluck('id'))->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])
                ->when(!$asked, fn ($q) => $q->whereNull('plannedAt'))->orderBy('id')->get();
            $has = self::covered($issues->pluck('siteId')->unique()->all(), $asked);
            $new = $issues->reject(fn ($i) => isset($has[$i->id]));
            $batch = null;
            $items = [];
            if ($new->isNotEmpty()) {
                $sites = SeoSite::whereIn('id', $new->pluck('siteId')->unique())->orderBy('id')->get()->keyBy('id');
                foreach ($new->groupBy('siteId') as $sid => $rows) {
                    foreach (PlanDrafts::fromIssues($rows) as $n => $x) {
                        $items[] = PlanMaker::asItem($x) + ['siteId' => (int) $sid, 'order' => $n];
                    }
                }
                $items = PlanMaker::inOrder($items);
                $before = PlanMaker::before($sites, $items, $asked ? 0 : 8);   // asked = the admin waits for the answer: no page is opened
                $batch = DB::transaction(function () use ($userId, $businessKey, $items, $before) {
                    $b = SeoPlanBatch::active()->forUser($userId)->where('businessKey', $businessKey)->where('status', SeoPlanBatch::OPEN)
                        ->when(PlanOwn::ready(), fn ($q) => $q->whereNull('madeBy'))->orderByDesc('number')->lockForUpdate()->first()   // a batch the admin made is theirs
                        ?: PlanMaker::newBatch($userId, $businessKey, 0);
                    PlanMaker::write($b, $items, $before, 0);

                    return $b;
                });
            }
            self::known($issues->pluck('id')->all());
            Plans::forget($userId);

            return ['added' => count($items), 'batch' => $batch];
        } finally {
            $lock->release();
        }
    }

    /** The plan knows these problems now (not through the model: updated_at is when a check last changed them). */
    public static function known(array $issueIds): void
    {
        if (self::ready()) {
            foreach (array_chunk(array_values(array_unique(array_map('intval', $issueIds))), 500) as $c) {
                SeoIssue::whereIn('id', $c)->toBase()->update(['plannedAt' => Carbon::now()]);
            }
        }
    }

    /** issueId => true for what a batch has or the admin skipped; $todo = only what is to do in an open batch. */
    private static function covered(array $siteIds, bool $todo): array
    {
        $q = SeoPlanItem::whereIn('siteId', $siteIds ?: [0])->whereNotNull('issueIds');
        $q = $todo
            ? $q->active()->where('status', SeoPlanItem::TODO)->whereIn('batchId', SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->select('id'))
            : $q->where(fn ($w) => $w->where('status', SeoPlanItem::SKIPPED)->orWhere(fn ($x) => $x->where('delete_status', 'active')->whereIn('batchId', SeoPlanBatch::active()->select('id'))));

        return array_fill_keys($q->pluck('issueIds')->flatten()->map(fn ($v) => (int) $v)->all(), true);
    }
}
