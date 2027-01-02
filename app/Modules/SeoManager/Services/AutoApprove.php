<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use App\Modules\SeoManager\Services\Plans\Plans;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The autopilot's Approve (2026-12-23; Settings > Checks, on by default). A page title or meta description that
 * Claude wrote (or the admin wrote without pressing Approve) for a page DS AXIS keeps (TouristGuide.ph's rg_*
 * pages, anee.io's website pages) is put on the page by DS AXIS itself, the same way Approve does: written,
 * read back, logged with before / after, Undo in the action plan and on the problem.
 *
 * Careful by design: only a value of a sound length; never a page field the admin undid DS AXIS's change on;
 * never the same page field twice within SAME_PAGE_DAYS (Google needs time to show what a new title does);
 * at most PER_SITE_DAY changes a site a day. A change that fails is not tried again for a day.
 */
final class AutoApprove
{
    const WHO = 'DS AXIS (automatic)';
    const FROM = ['ai', 'you'];                  // a rule's cut-off title is not good enough to go by itself
    const LENGTHS = ['title' => [25, 65], 'description' => [70, 170]];
    const PER_SITE_DAY = 10;
    const SAME_PAGE_DAYS = 28;
    const PER_MINUTE = 8;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('seo_settings') && Schema::hasColumn('seo_settings', 'autoApprove');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    /** seo:work: the open proposals that may go, put on their pages. Returns how many pages changed. */
    public static function work(int $max = self::PER_MINUTE): int
    {
        if (!self::ready()) {
            return 0;
        }
        $n = 0;
        foreach (SeoSetting::active()->where('autoApprove', true)->get() as $s) {
            // (2027-01-02) a WordPress site's changes wait for a person's Approve (the owner: "fix it upon approval of the user")
            $sites = SeoSite::active()->forUser($s->usersId)->get()->filter(fn (SeoSite $site) => ($f = Fixer::for($site)) !== null && !$f instanceof \App\Modules\SeoManager\Services\Fixers\WordPressFixer)->keyBy('id');
            if ($sites->isEmpty()) {
                continue;
            }
            $mine = 0;
            $issues = SeoIssue::active()->whereIn('siteId', $sites->keys())->where('status', SeoIssue::OPEN)->where('fixType', 'auto')
                ->whereIn('fixField', array_keys(self::LENGTHS))->whereIn('proposedBy', self::FROM)->whereNotNull('proposedValue')
                ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")->orderBy('id')->limit(60)->get();
            foreach ($issues as $i) {
                if ($n >= $max) {
                    break 2;
                }
                if (Cache::has('seo:auto-approve:skip:' . $i->id) || self::why($i) !== null) {
                    continue;
                }
                try {
                    $r = DB::transaction(fn () => Fixes::approve($i, null, (int) $s->usersId, self::WHO));
                    if ($r['applied']) {
                        $n++;
                        $mine++;
                    }
                } catch (\Throwable $e) {
                    Cache::put('seo:auto-approve:skip:' . $i->id, 1, now()->addDay());
                    Log::info('SEO autopilot: a title or description did not go on its page', ['issue' => $i->id, 'error' => $e->getMessage()]);
                }
            }
            if ($mine) {
                Plans::sync((int) $s->usersId);
            }
        }

        return $n;
    }

    /** Why DS AXIS leaves this one to the admin, or null when it may put it on the page. */
    public static function why(SeoIssue $i): ?string
    {
        $v = trim((string) $i->proposedValue);
        [$min, $max] = self::LENGTHS[$i->fixField] ?? [0, 0];
        $len = mb_strlen($v);
        if ($len < $min || $len > $max || preg_match('/[<>\n\r]|\{\{|\[\[/u', $v)) {
            return 'its new ' . $i->fixField . ' is ' . $len . ' characters (' . $min . '-' . $max . ' go by themselves)';
        }
        if (mb_strtolower($v) === mb_strtolower(trim((string) $i->currentValue))) {
            return 'it is what the page has already';
        }
        $logs = SeoFixLog::where('siteId', $i->siteId)->where('appliedAt', '>=', Carbon::now()->subDays(120))->get(['issueId', 'target', 'appliedBy', 'appliedAt', 'undoneAt']);
        $same = $logs->filter(fn ($l) => (int) $l->issueId === (int) $i->id
            || (($l->target['url'] ?? null) === $i->url && ($l->target['field'] ?? null) === $i->fixField));
        if ($same->contains(fn ($l) => $l->undoneAt !== null)) {
            return 'a change of this ' . $i->fixField . ' was undone before';
        }
        if ($same->contains(fn ($l) => $l->appliedAt && $l->appliedAt->gt(Carbon::now()->subDays(self::SAME_PAGE_DAYS)))) {
            return 'this ' . $i->fixField . ' was changed less than ' . self::SAME_PAGE_DAYS . ' days ago';
        }
        $today = Carbon::now('Asia/Manila')->startOfDay()->timezone(config('app.timezone'));
        if ($logs->filter(fn ($l) => $l->appliedBy === self::WHO && $l->appliedAt && $l->appliedAt->gte($today))->count() >= self::PER_SITE_DAY) {
            return 'DS AXIS changed ' . self::PER_SITE_DAY . ' pages of this site today already';
        }

        return null;
    }

    /** For the Autopilot card: the titles and descriptions DS AXIS put on pages by itself since a time. */
    public static function since(array $siteIds, Carbon $from): int
    {
        return $siteIds ? SeoFixLog::whereIn('siteId', $siteIds)->where('appliedBy', self::WHO)->whereNull('undoneAt')->where('appliedAt', '>=', $from)->count() : 0;
    }
}
