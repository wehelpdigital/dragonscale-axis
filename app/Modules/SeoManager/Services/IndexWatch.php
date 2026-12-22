<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoIndexCheck;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Is it on Google? (2026-12-23, the autopilot.) Every page DS AXIS put on a website (the content growth's
 * articles, the pages the desktop app wrote or added) is asked of Search Console's URL Inspection two days
 * after it went up, then every few days until Google has it; each site's busiest pages once a week, so a page
 * that falls out of Google is seen. A new page Google still does not have after PROBLEM_DAYS, or a busy page
 * it dropped, is a problem of the next check (Analyzer, "not_indexed"), and so a thing in the action plan.
 * Read-only: Google's inspection never changes anything, and allows 2,000 a day per property.
 */
final class IndexWatch
{
    const FIRST_DAYS = 2;       // a new page is first asked about this long after it went up
    const AGAIN_DAYS = 3;       // then again this often while Google does not have it
    const SLOW_DAYS = 7;        // after a month: once a week
    const TOP_DAYS = 7;         // the busiest pages: once a week
    const PROBLEM_DAYS = 10;    // a new page not on Google this long after it went up is a problem
    const WATCH_DAYS = 60;      // new pages from this far back are watched
    const STOP_DAYS = 90;       // a new page is not asked about any more after this long
    const TOP = 10;             // busiest pages watched per site
    const PER_MINUTE = 6;
    const COLLECT_MINUTES = 15;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('seo_index_checks');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    /** seo:work: the new pages put on the watch list, then the ones that are due asked of Google. */
    public static function work(int $max = self::PER_MINUTE): int
    {
        if (!self::ready()) {
            return 0;
        }
        if (Cache::add('seo:index-watch:collect', 1, now()->addMinutes(self::COLLECT_MINUTES))) {
            self::collect();
        }
        $n = 0;
        $google = [];
        $stopped = [];
        foreach (SeoIndexCheck::active()->whereNotNull('nextAt')->where('nextAt', '<=', Carbon::now())->orderBy('nextAt')->limit($max * 3)->get() as $c) {
            if ($n >= $max) {
                break;
            }
            if (isset($stopped[$c->siteId])) {
                continue;
            }
            $site = SeoSite::active()->find($c->siteId);
            if (!$site) {
                $c->update(['delete_status' => 'deleted', 'nextAt' => null]);
                continue;
            }
            $g = $google[$c->usersId] ??= (Google::for(SeoSetting::for((int) $c->usersId)) ?: false);
            if (!$g || !$site->gscProperty) {
                $c->update(['nextAt' => Carbon::now()->addDay(), 'note' => !$g ? 'No Google key in SEO Manager > Settings.' : 'The next check of the site finds its Search Console property first.']);
                continue;
            }
            if (!self::inProperty($site->gscProperty, $c->url)) {
                $c->update(['state' => SeoIndexCheck::ERROR, 'nextAt' => null, 'note' => 'This address is not in the Search Console property ' . $site->gscProperty . '.']);
                continue;
            }
            $n++;
            if (!self::inspect($c, $site, $g)) {
                $stopped[$c->siteId] = true;   // Google said "too many" or "not allowed": this site waits
            }
        }

        return $n;
    }

    /** Asks Google about one page. False when Google refused (the site's others wait). */
    public static function inspect(SeoIndexCheck $c, SeoSite $site, Google $g): bool
    {
        $now = Carbon::now();
        try {
            $r = $g->inspect((string) $site->gscProperty, $c->url);
        } catch (\Throwable $e) {
            $code = (int) $e->getCode();
            $tries = $c->tries + 1;
            $c->update(['state' => $c->state === SeoIndexCheck::WAITING ? SeoIndexCheck::ERROR : $c->state, 'tries' => $tries, 'inspectedAt' => $now,
                'note' => mb_substr($e->getMessage() . ($code === 403 ? ' Give ' . $g->email() . ' access to this property in Search Console > Settings > Users and permissions.' : ''), 0, 500),
                'nextAt' => $now->copy()->addDays($tries >= 5 ? 7 : 1)]);
            if (!in_array($code, [403, 429], true)) {
                Log::info('SEO index watch: Google did not answer', ['url' => $c->url, 'error' => $e->getMessage()]);
            }

            return !in_array($code, [403, 429], true);
        }
        $age = $c->firstAt ? (int) $c->firstAt->diffInDays($now) : 0;
        $set = ['verdict' => $r['verdict'], 'coverage' => $r['coverage'] ? mb_substr($r['coverage'], 0, 160) : null, 'link' => $r['link'] ? mb_substr($r['link'], 0, 500) : $c->link,
            'lastCrawlAt' => $r['lastCrawl'] ? Carbon::parse($r['lastCrawl']) : $c->lastCrawlAt, 'inspectedAt' => $now, 'tries' => 0, 'note' => null];
        if ($r['indexed']) {
            $set += ['state' => SeoIndexCheck::INDEXED, 'indexedAt' => $c->indexedAt ?: $now, 'nextAt' => $c->source === 'top' ? $now->copy()->addDays(self::TOP_DAYS) : null];
        } else {
            $next = match (true) {
                $c->source === 'top' => $now->copy()->addDays(self::AGAIN_DAYS),
                $age >= self::STOP_DAYS => null,
                $age >= 30 => $now->copy()->addDays(self::SLOW_DAYS),
                default => $now->copy()->addDays(self::AGAIN_DAYS),
            };
            $set += ['state' => SeoIndexCheck::NOT_INDEXED, 'indexedAt' => null, 'nextAt' => $next];
        }
        $c->update($set);

        return true;
    }

    /** The pages DS AXIS put on the websites lately, on the watch list. Returns how many are new on it. */
    public static function collect(): int
    {
        $from = Carbon::now()->subDays(self::WATCH_DAYS);
        $n = 0;
        $sites = SeoSite::active()->get()->keyBy('id');
        $add = function (int $siteId, ?string $url, string $source, int $refId, $at) use ($sites, &$n) {
            $site = $sites[$siteId] ?? null;
            $url = trim((string) $url);
            if (!$site || !preg_match('#^https?://#i', $url) || SeoSite::hostOf($url) !== SeoSite::hostOf($site->url)) {
                return;
            }
            $n += self::watch($site, $url, $source, $refId, $at ? Carbon::parse($at) : Carbon::now()) ? 1 : 0;
        };
        if (Schema::hasTable('seo_contents')) {
            foreach (SeoContent::active()->whereIn('status', [SeoContent::PUBLISHED, SeoContent::PLACED])->whereNotNull('target')->where('updated_at', '>=', $from)->get(['id', 'siteId', 'target', 'publishedAt', 'updated_at']) as $c) {
                $add((int) $c->siteId, $c->target, 'article', (int) $c->id, $c->publishedAt ?: $c->updated_at);
            }
        }
        if (Schema::hasTable('seo_page_changes')) {
            foreach (SeoPageChange::where('isNew', true)->whereNull('undoneAt')->where('created_at', '>=', $from)->get(['id', 'siteId', 'url', 'appliedAt', 'created_at']) as $p) {
                $add((int) $p->siteId, $p->url, 'page', (int) $p->id, $p->appliedAt ?: $p->created_at);
            }
        }
        foreach (SeoPlanItem::active()->where('status', SeoPlanItem::DONE)->whereNotNull('resultUrl')->where('doneAt', '>=', $from)->get(['id', 'siteId', 'resultUrl', 'checkRule', 'doneAt']) as $i) {
            if (($i->checkRule['type'] ?? null) === 'new_page') {
                $add((int) $i->siteId, $i->resultUrl, 'thing', (int) $i->id, $i->doneAt);
            }
        }

        return $n;
    }

    /** The busiest pages of a site (the check gives them), watched once a week. */
    public static function watchTop(SeoSite $site, array $urls): void
    {
        if (!self::ready()) {
            return;
        }
        foreach (array_slice(array_values(array_unique(array_filter($urls))), 0, self::TOP) as $u) {
            if (preg_match('#^https?://#i', (string) $u)) {
                self::watch($site, (string) $u, 'top', null, null);
            }
        }
    }

    /** On the watch list (once per page and site). True when it is new there. */
    public static function watch(SeoSite $site, string $url, string $source, ?int $refId, ?Carbon $at): bool
    {
        $url = mb_substr(trim($url), 0, 500);
        $hash = SeoIndexCheck::hashOf($url);
        $have = SeoIndexCheck::where('siteId', $site->id)->where('urlHash', $hash)->first();
        if ($have) {
            // a page that was busy and is now written again (or the other way round): the newer reason counts
            if ($source !== 'top' && $have->source === 'top') {
                $have->update(['source' => $source, 'refId' => $refId, 'firstAt' => $at, 'nextAt' => $have->nextAt ?: Carbon::now(), 'delete_status' => 'active']);
            } elseif ($have->delete_status !== 'active') {
                $have->update(['delete_status' => 'active', 'nextAt' => Carbon::now()]);
            }

            return false;
        }
        SeoIndexCheck::create([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'url' => $url, 'urlHash' => $hash, 'source' => $source, 'refId' => $refId,
            'state' => SeoIndexCheck::WAITING, 'firstAt' => $at, 'tries' => 0, 'delete_status' => 'active',
            'nextAt' => $source === 'top' || !$at ? Carbon::now() : $at->copy()->addDays(self::FIRST_DAYS)->max(Carbon::now()),
        ]);

        return true;
    }

    /**
     * The pages of a site Google does not have that are a problem now: a new one PROBLEM_DAYS after it went up,
     * a busy one at once. For Analyzer (code not_indexed).
     */
    public static function problems(SeoSite $site): array
    {
        if (!self::ready()) {
            return [];
        }
        $late = Carbon::now()->subDays(self::PROBLEM_DAYS);

        return SeoIndexCheck::active()->where('siteId', $site->id)->where('state', SeoIndexCheck::NOT_INDEXED)
            ->where(fn ($q) => $q->where('source', 'top')->orWhere('firstAt', '<=', $late))->orderBy('id')->limit(50)->get()->all();
    }

    /** What is known of a page, for the action plan's look at a done thing (PlanChecks). */
    public static function of(int $siteId, string $url): ?SeoIndexCheck
    {
        return self::ready() ? SeoIndexCheck::active()->where('siteId', $siteId)->where('urlHash', SeoIndexCheck::hashOf($url))->first() : null;
    }

    /** "sc-domain:anee.io" holds every address of anee.io; "https://anee.io/" the ones that begin with it. */
    public static function inProperty(string $property, string $url): bool
    {
        if (str_starts_with($property, 'sc-domain:')) {
            $d = strtolower(substr($property, 10));
            $h = strtolower((string) parse_url($url, PHP_URL_HOST));

            return $h === $d || str_ends_with($h, '.' . $d);
        }

        return str_starts_with(strtolower($url), strtolower(rtrim($property, '/')) . '/') || strtolower(rtrim($url, '/')) === strtolower(rtrim($property, '/'));
    }

    /** For the Autopilot card: pages watched, on Google, not on Google, waiting. */
    public static function counts(array $siteIds): array
    {
        if (!self::ready() || !$siteIds) {
            return ['watched' => 0, 'indexed' => 0, 'not' => 0, 'waiting' => 0, 'last' => null];
        }
        $q = SeoIndexCheck::active()->whereIn('siteId', $siteIds);

        return [
            'watched' => (clone $q)->count(), 'indexed' => (clone $q)->where('state', SeoIndexCheck::INDEXED)->count(),
            'not' => (clone $q)->where('state', SeoIndexCheck::NOT_INDEXED)->count(), 'waiting' => (clone $q)->whereIn('state', [SeoIndexCheck::WAITING, SeoIndexCheck::ERROR])->count(),
            'last' => (clone $q)->max('inspectedAt'),
        ];
    }
}
