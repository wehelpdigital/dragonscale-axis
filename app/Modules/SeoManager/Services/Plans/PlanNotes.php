<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The admin's own instruction for the AI on one thing to do ("write it in Taglish", "keep the
 * brand first"): seo_plan_items.aiNote. Every AI that works on the thing gets it: Write with AI
 * (Fixes::suggest), the AI step of a check (Analyzer), a new analysis (PlanMaker), and the brief of
 * "Copy for an AI" and of the CSV and ZIP files (SeoExport).
 *
 * What the admin wrote is not lost when a new analysis writes the thing again: the new one takes
 * the note over (carried), and an idea of Claude's own that has a note is kept as it is (ideas).
 */
final class PlanNotes
{
    const MAX = 2000;

    /** For the instructions of an AI that gets "ownerNote" in its data. */
    const RULE = 'ownerNote, where there is one, is the owner\'s special instruction for that one: follow it, also where it goes against the guidance here (language, tone, length, words to use or to leave out). It is never a reason to invent facts.';

    private static bool $ready = false;

    /** The column is there (the code can be on a server a moment before its migration). */
    public static function ready(): bool
    {
        return self::$ready = self::$ready || (Plans::installed() && Schema::hasColumn('seo_plan_items', 'aiNote'));
    }

    /** Keep the note, or take it away (empty). */
    public static function save(SeoPlanItem $i, ?string $note): void
    {
        $i->update(['aiNote' => mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string) $note)), 0, self::MAX) ?: null]);
    }

    /** The notes of the things these problems (of one or more sites) are in: issueId => note. */
    public static function forIssues(Collection $issues): array
    {
        if ($issues->isEmpty() || !self::ready() || !SeoPlanItem::active()->whereIn('siteId', $sites = $issues->pluck('siteId')->unique()->values()->all())->whereNotNull('aiNote')->exists()) {
            return [];
        }
        $places = Plans::places($sites)['issues'];   // the thing in an open batch, else the newest
        $item = [];
        foreach ($issues as $x) {
            if (isset($places[$x->id])) {
                $item[$x->id] = $places[$x->id]['itemId'];
            }
        }
        $notes = SeoPlanItem::whereIn('id', array_values(array_unique($item)) ?: [0])->whereNotNull('aiNote')->pluck('aiNote', 'id');

        return array_filter(array_map(fn ($id) => $notes[$id] ?? null, $item));
    }

    /**
     * The note a thing written now takes over from the one there was before it: about the same
     * problem or the same draft, else with the same title. The newest decides, also when its note
     * was taken away. Returns fn (int $siteId, string $title, array $issueIds, array $keys): ?string.
     */
    public static function carried(array $siteIds): callable
    {
        if (!$siteIds || !self::ready() || !SeoPlanItem::whereIn('siteId', $siteIds)->whereNotNull('aiNote')->exists()) {
            return fn () => null;
        }
        $by = [];
        foreach (SeoPlanItem::whereIn('siteId', $siteIds)->orderBy('id')->get(['id', 'siteId', 'title', 'issueIds', 'checkRule', 'aiNote']) as $i) {
            foreach (self::names((int) $i->siteId, (string) $i->title, $i->issueIds ?: [], (array) ($i->checkRule['keys'] ?? [])) as $k) {
                $by[$k] = $i->aiNote;
            }
        }

        return function (int $siteId, string $title, array $issueIds, array $keys) use ($by) {
            $found = array_filter(array_map(fn ($k) => $by[$k] ?? null, self::names($siteId, $title, $issueIds, $keys)));

            return mb_substr(implode("\n", array_unique($found)), 0, self::MAX) ?: null;
        };
    }

    /**
     * The admin's own things (PlanOwn), and Claude's own ideas with a note: no problem and no draft is
     * behind them, so nothing would find them again. Still to do in a batch the next analysis
     * replaces, or left in one marked done.
     */
    public static function ideas(int $userId, array $siteIds): Collection
    {
        if (!$siteIds || !self::ready() || !SeoPlanItem::active()->forUser($userId)->whereIn('siteId', $siteIds)->where(fn ($q) => $q->whereNotNull('aiNote')->orWhere('writtenBy', PlanOwn::BY))->exists()) {
            return collect();
        }
        $newest = SeoPlanItem::forUser($userId)->whereIn('siteId', $siteIds)->orderBy('id')->get()
            ->filter(fn (SeoPlanItem $i) => !$i->issueIds && empty($i->checkRule['keys']))
            // the admin can write the same words for two pages: those are two things
            ->keyBy(fn (SeoPlanItem $i) => self::names((int) $i->siteId, (string) $i->title, [], [])[0] . (PlanOwn::isOwn($i) ? '|' . $i->url : ''));
        $mine = $newest->filter(fn (SeoPlanItem $i) => ($i->aiNote !== null || PlanOwn::isOwn($i)) && $i->status === SeoPlanItem::TODO && $i->delete_status === 'active');
        $batches = SeoPlanBatch::active()->whereIn('id', $mine->pluck('batchId')->unique()->values())->get()->keyBy('id');
        $since = Carbon::now()->subDays(PlanMaker::REMEMBER_DAYS);

        return $mine->filter(function (SeoPlanItem $i) use ($batches, $since) {
            $b = $batches[$i->batchId] ?? null;

            return $b && (PlanMaker::replaceable($b) || ($b->status === SeoPlanBatch::DONE && $b->doneAt && $b->doneAt->gt($since)));
        })->values();
    }

    /** What a thing is known by from one analysis to the next. */
    private static function names(int $siteId, string $title, array $issueIds, array $keys): array
    {
        return array_merge(array_map(fn ($id) => 'issue|' . (int) $id, array_values($issueIds)), array_map(fn ($k) => $siteId . '|key|' . $k, array_values($keys)))
            ?: [$siteId . '|title|' . mb_strtolower($title)];
    }
}
