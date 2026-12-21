<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Accounts\AccountWork;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The admin's own things to do (2026-12-22; the user: "in the action plan, have an option to create a new
 * item in a batch, or create a new batch with custom item inside"). A thing they write has writtenBy
 * 'you': it can be edited and removed, the next analysis takes it over to its new batch
 * (PlanNotes::ideas), and the desktop app gets it as the owner's instruction (DesktopApp::codeJob).
 * A batch they make has madeBy: an analysis never replaces it (PlanMaker::replaceable) and the checks do
 * not put what they find in it (PlanIntake).
 */
final class PlanOwn
{
    const BY = 'you';
    const MAX_WHAT = 4000;

    /** The kinds of work to pick from (not "setup": that is about this program, not about a website). */
    const GROUPS = ['pages', 'titles', 'new', 'technical', 'goals', 'links', 'looks'];
    const AREA = ['pages' => 'content', 'titles' => 'search', 'new' => 'content', 'technical' => 'technical', 'goals' => 'goals', 'links' => 'links', 'looks' => 'schema'];

    private static ?bool $ready = null;

    /** The columns are there (the code can be live a moment before its migration). */
    public static function ready(): bool
    {
        return self::$ready ??= Plans::installed() && Schema::hasColumn('seo_plan_batches', 'madeBy') && Schema::hasColumn('seo_plan_batches', 'label');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    /**
     * A new thing in a batch, or in a new batch ($batch null).
     *
     * @param array{title: string, what: ?string, url: ?string, keyword: ?string, group: string, impact: string} $in checked by the controller
     * @param array{label?: ?string, ready?: bool} $new the new batch's name, and may the desktop app fix it
     */
    public static function add(SeoSite $site, ?SeoPlanBatch $batch, array $in, string $who, array $new = []): SeoPlanItem
    {
        $x = self::row($site, $in);
        $before = PlanMaker::before(collect([$site->id => $site]), [$x + ['siteId' => (int) $site->id, 'order' => 0]], 1);

        return DB::transaction(function () use ($site, $batch, $x, $before, $who, $new) {
            if ($batch) {
                $batch = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->lockForUpdate()->find($batch->id);
                if (!$batch) {
                    throw new RuntimeException('This batch is not open any more. Reload the page.');
                }
            } else {
                $batch = PlanMaker::newBatch((int) $site->usersId, $site->businessKey, 0);
                $ready = !empty($new['ready']) && DesktopApp::ready();
                $batch->update(['madeBy' => mb_substr($who, 0, 120), 'label' => mb_substr(trim((string) ($new['label'] ?? '')), 0, 120) ?: null]
                    + (DesktopApp::ready() ? ['readyToFix' => $ready, 'readyAt' => $ready ? Carbon::now() : null, 'readyBy' => $ready ? mb_substr($who, 0, 120) : null] : []));
            }

            return SeoPlanItem::create(self::columns($x) + [
                'usersId' => $site->usersId, 'planId' => 0, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => 1 + (int) SeoPlanItem::where('batchId', $batch->id)->max('itemOrder'),
                'effort' => 'medium', 'issueIds' => [], 'sources' => [], 'writtenBy' => self::BY, 'before' => $before[$site->id . '|0'] ?? null, 'status' => SeoPlanItem::TODO, 'delete_status' => 'active',
            ]);
        });
    }

    /** Written differently. What the desktop app said about it before does not count any more. */
    public static function edit(SeoPlanItem $i, SeoSite $site, array $in): void
    {
        $x = self::row($site, $in);
        $moved = (int) $i->siteId !== (int) $site->id || (string) $i->url !== (string) $x['url'] || (string) $i->keyword !== (string) $x['keyword'];
        $before = $moved ? PlanMaker::before(collect([$site->id => $site]), [$x + ['siteId' => (int) $site->id, 'order' => 0]], 1) : null;
        $i->update(self::columns($x) + ['siteId' => $site->id] + ($moved ? ['before' => $before[$site->id . '|0'] ?? null] : [])
            + (DesktopApp::ready() ? ['agentState' => null, 'agentNote' => null, 'agentAt' => null, 'agentTries' => 0] : []));
        AccountWork::reset($i);
    }

    /** Gone, and not brought back by an analysis. An own batch with nothing left in it goes with it. Returns true then. */
    public static function remove(SeoPlanItem $i): bool
    {
        $i->update(['delete_status' => 'deleted']);
        $batch = SeoPlanBatch::active()->find($i->batchId);
        if ($batch && $batch->madeBy !== null && !SeoPlanItem::active()->where('batchId', $batch->id)->exists()) {
            $batch->update(['delete_status' => 'deleted']);

            return true;
        }

        return false;
    }

    public static function isOwn(SeoPlanItem $i): bool
    {
        return $i->writtenBy === self::BY;
    }

    private static function row(SeoSite $site, array $in): array
    {
        $title = trim((string) $in['title']);
        $url = $in['url'] ?? null;
        $keyword = trim((string) ($in['keyword'] ?? '')) ?: null;
        $group = in_array($in['group'] ?? '', self::GROUPS, true) ? $in['group'] : 'pages';

        return [
            'title' => mb_substr($title, 0, 255), 'what' => mb_substr(trim((string) ($in['what'] ?? '')), 0, self::MAX_WHAT) ?: $title, 'url' => $url, 'keyword' => $keyword, 'taskGroup' => $group,
            'impact' => isset(SeoPlanItem::IMPACT[$in['impact'] ?? '']) ? $in['impact'] : 'medium', 'issueIds' => [],
            // how DS AXIS looks at it once it is done
            'check' => $group === 'new' ? ['type' => 'new_page', 'value' => $keyword ? mb_substr($keyword, 0, 190) : null] : ['type' => $url ? 'page_changed' : 'none', 'value' => null],
        ];
    }

    private static function columns(array $x): array
    {
        return ['title' => $x['title'], 'what' => $x['what'], 'why' => null, 'url' => $x['url'], 'keyword' => $x['keyword'], 'taskGroup' => $x['taskGroup'], 'area' => self::AREA[$x['taskGroup']],
            'impact' => $x['impact'], 'checkRule' => $x['check']];
    }
}
