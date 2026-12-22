<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Checks\PageFiles;
use App\Modules\SeoManager\Services\Desktop\Content\AneePages;
use App\Modules\SeoManager\Services\Desktop\Content\ContentError;
use App\Modules\SeoManager\Services\Plans\PlanIntake;
use App\Modules\SeoManager\Services\Plans\Plans;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pictures that do not load, mended by DS AXIS itself on the pages it keeps (2026-12-23, the user: "check
 * potential broken images as well or resources ... and fix as well"). anee.io's website pages
 * (as_site_pages, through Desktop\Content\AneePages, the same checks and read-back as every page DS AXIS
 * writes): a broken main picture or picture block gets the address where the same picture does load (on
 * anee.io itself, as https, or saved as .webp / .jpg / .png); a picture found nowhere is taken off the page,
 * but only once two checks at least TWO_CHECKS_HOURS apart found it broken. Each page changed is kept
 * with what it was (SeoPageChange): it shows under its thing in the Action plan with Undo, and a page
 * whose change was undone is never mended by itself again.
 *
 * Settings > Checks, the same switch as the automatic titles (autoApprove). Every other site's broken
 * pictures and files are things in the action plan, for the desktop app or by hand.
 */
final class PictureMend
{
    const WHO = 'DS AXIS (pictures)';
    const DONE_BY = 'DS AXIS by itself (pictures that did not load)';
    const PER_MINUTE = 4;
    const PER_SITE_DAY = 20;
    const TWO_CHECKS_HOURS = 12;
    const EXT = ['webp', 'jpg', 'jpeg', 'png', 'gif'];

    public static function ready(): bool
    {
        return AutoApprove::ready() && Schema::hasTable('seo_page_changes') && Schema::hasTable('as_site_pages');
    }

    /** seo:work: the broken pictures of anee.io's pages, mended. Returns how many pages changed. */
    public static function work(int $max = self::PER_MINUTE): int
    {
        if (!self::ready()) {
            return 0;
        }
        $n = 0;
        $tried = 0;
        foreach (SeoSetting::active()->where('autoApprove', true)->get() as $s) {
            $sites = SeoSite::active()->forUser($s->usersId)->get()->filter(fn (SeoSite $x) => AneePages::owns($x))->keyBy('id');
            if ($sites->isEmpty()) {
                continue;
            }
            $issues = SeoIssue::active()->whereIn('siteId', $sites->keys())->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->where('code', 'broken_images')
                ->when(PlanIntake::ready(), fn ($q) => $q->whereNotNull('plannedAt'))   // in the plan first, so the change shows there with Undo
                ->orderBy('id')->limit(40)->get();
            $mine = 0;
            foreach ($issues as $i) {
                $key = 'seo:picture-mend:' . $i->id . ':' . $i->lastSeenRunId;   // tried once per check that found it
                if ($tried >= $max || Cache::has($key)) {
                    continue;
                }
                $tried++;
                Cache::put($key, 1, now()->addDays(3));
                try {
                    $changed = self::mend($i, $sites[$i->siteId]);
                } catch (\Throwable $e) {
                    $changed = 0;
                    Log::info('SEO autopilot: a broken picture was not mended', ['issue' => $i->id, 'error' => $e->getMessage()]);
                }
                $n += $changed;
                $mine += $changed;
            }
            if ($mine) {
                Plans::sync((int) $s->usersId);
            }
        }

        return $n;
    }

    /** Mends what it can of one problem. Returns how many pages changed; the problem is "changed on the page" when nothing of it is left. */
    public static function mend(SeoIssue $i, SeoSite $site): int
    {
        $files = array_values(array_filter((array) ($i->evidence['files'] ?? []), fn ($f) => ($f['kind'] ?? '') === 'image' && !empty($f['url'])));
        $pages = $i->url ? [$i->url] : array_values(array_filter(array_column((array) ($i->evidence['affected'] ?? []), 'url')));
        if (!$files || !$pages) {
            return 0;
        }
        $store = new AneePages();
        $twice = $i->runId && $i->lastSeenRunId && (int) $i->runId !== (int) $i->lastSeenRunId
            && $i->created_at && $i->created_at->lte(Carbon::now()->subHours(self::TWO_CHECKS_HOURS));
        $place = Plans::installed() ? (Plans::places([$site->id])['issues'][$i->id] ?? null) : null;
        $today = SeoPageChange::where('siteId', $site->id)->where('appliedBy', self::WHO)
            ->where('appliedAt', '>=', Carbon::now('Asia/Manila')->startOfDay()->timezone(config('app.timezone')))->count();
        $changed = 0;
        $left = 0;
        $done = [];
        foreach (array_slice($pages, 0, 20) as $url) {
            $id = $store->find($url);
            if (!$id || self::wasUndone($site->id, $id) || $today >= self::PER_SITE_DAY || !($one = $store->one($id))) {
                $left++;   // not a page DS AXIS keeps (the layout's pictures, the home page), or one to leave to the admin
                continue;
            }
            [$page, $notes, $open, $verified] = self::fix($one['page'], $files, $url, $twice);
            $left += $open;
            if (!$notes) {
                continue;
            }
            $store->verified = $verified;
            try {
                DB::transaction(function () use ($store, $one, $page, $site, $i, $place) {
                    $r = $store->save($one['file'], json_encode($page, AneePages::FLAGS), $one['id'], $one['v'], self::WHO);
                    SeoPageChange::create([
                        'usersId' => $site->usersId, 'siteId' => $site->id, 'runId' => null, 'itemIds' => $place ? [(int) $place['itemId']] : [], 'store' => $store->key(),
                        'pageId' => $r['id'], 'url' => mb_substr($r['url'], 0, 500), 'title' => mb_substr($r['title'], 0, 255), 'isNew' => false,
                        'before' => $r['before'], 'after' => $r['after'], 'sources' => [], 'appliedBy' => self::WHO, 'appliedAt' => Carbon::now(), 'delete_status' => 'active',
                    ]);
                });
            } catch (ContentError $e) {
                $left++;
                Log::info('SEO autopilot: anee.io did not take a mended picture', ['issue' => $i->id, 'page' => $one['id'], 'problems' => $e->problems]);
                continue;
            }
            $changed++;
            $today++;
            $done = array_merge($done, $notes);
        }
        if ($changed && !$left) {
            $i->update(['status' => SeoIssue::APPLIED, 'appliedAt' => Carbon::now(),
                'detail' => mb_substr(trim((string) $i->detail) . ' DS AXIS mended it by itself: ' . implode('; ', array_slice(array_unique($done), 0, 5)) . '.', 0, 2000)]);
        }

        return $changed;
    }

    /**
     * The page with its broken pictures mended: [page, what was done (lines), how many are left, the new
     * addresses seen to load]. A picture is matched to a broken file by its address (relative or not), or by
     * its path inside the broken address (a picture shown through a resizer).
     */
    private static function fix(array $page, array $files, string $pageUrl, bool $twice): array
    {
        $broken = array_column($files, null, 'url');
        $notes = [];
        $left = 0;
        $verified = [];
        $memo = [];
        $matched = [];
        $mend = function (string $src) use ($broken, $pageUrl, $twice, &$notes, &$left, &$verified, &$memo, &$matched): ?string {
            if (array_key_exists($src, $memo)) {
                return $memo[$src];
            }
            $file = self::match($src, $broken, $pageUrl);
            if ($file === null) {
                return $memo[$src] = null;
            }
            $matched[$file] = true;
            if ($alt = self::working($src, $pageUrl)) {
                $verified[] = $alt;
                $notes[] = $src . ' is ' . $alt . ' now';

                return $memo[$src] = $alt;
            }
            if ($twice) {
                $notes[] = $src . ' was taken off the page (it is nowhere on the website any more)';

                return $memo[$src] = '';
            }
            $left++;   // taken off only when the next check finds it broken too

            return $memo[$src] = null;
        };
        $hero = (string) ($page['heroImage']['src'] ?? '');
        if ($hero !== '' && ($new = $mend($hero)) !== null) {
            $page['heroImage'] = $new === '' ? null : ['src' => $new] + (array) $page['heroImage'];
        }
        $blocks = [];
        foreach ((array) $page['blocks'] as $b) {
            if (is_array($b) && ($b['type'] ?? '') === 'image' && ($src = (string) ($b['src'] ?? '')) !== '' && ($new = $mend($src)) !== null) {
                if ($new === '') {
                    continue;
                }
                $b['src'] = $new;
            }
            $blocks[] = $b;
        }
        $page['blocks'] = $blocks;
        $left += count(array_diff_key($broken, $matched));   // not in the page's own pictures: the layout's, or another's

        return [$page, array_values(array_unique($notes)), $left, array_values(array_unique($verified))];
    }

    private static function match(string $src, array $broken, string $pageUrl): ?string
    {
        $abs = Crawler::tidy(Crawler::absolute($src, $pageUrl) ?? $src);
        if (isset($broken[$abs])) {
            return $abs;
        }
        $path = (string) parse_url($abs, PHP_URL_PATH);
        if ($path === '' || $path === '/') {
            return null;
        }
        foreach (array_keys($broken) as $u) {
            if ((string) parse_url($u, PHP_URL_PATH) === $path || str_contains(rawurldecode($u), $path)) {
                return $u;
            }
        }

        return null;
    }

    /** Where the same picture loads: on anee.io itself, over https, or saved as another kind of file. Null when nowhere. */
    private static function working(string $src, string $pageUrl): ?string
    {
        $abs = Crawler::tidy(Crawler::absolute($src, $pageUrl) ?? $src);
        $p = parse_url($abs) ?: [];
        $path = (string) ($p['path'] ?? '');
        $query = isset($p['query']) ? '?' . $p['query'] : '';
        $live = rtrim(AneePages::LIVE, '/');
        $c = [];
        if ($path !== '' && $path !== '/') {
            $c[] = $live . $path . $query;   // a copy of the page that named a developer's or another app's address
            if (preg_match('#/storage/(.+)$#', $path, $m)) {
                $c[] = $live . '/storage/' . $m[1];
            }
        }
        if (str_starts_with(strtolower($abs), 'http://')) {
            $c[] = 'https://' . substr($abs, 7);
        }
        if (preg_match('/^(.*)\.(webp|jpe?g|png|gif)$/i', $path, $m)) {
            foreach (self::EXT as $e) {
                if (strtolower($e) !== strtolower($m[2])) {
                    $c[] = $live . $m[1] . '.' . $e;
                }
            }
        }
        if ($path !== strtolower($path)) {
            $c[] = $live . strtolower($path);
        }
        $c = array_values(array_diff(array_unique($c), [$abs]));
        if (!$c) {
            return null;
        }
        $seen = PageFiles::look(array_fill_keys($c, ['kind' => 'image', 'referer' => $pageUrl]), 40);
        foreach ($c as $u) {
            $r = $seen[$u] ?? null;
            if ($r && !$r['broken'] && str_starts_with((string) $r['type'], 'image/')) {
                // anee.io's own pictures are kept as /images/... like the rest of its pages
                return str_starts_with($u, $live . '/images/') && $query === '' ? substr($u, strlen($live)) : $u;
            }
        }

        return null;
    }

    /** A page of this site whose picture change by DS AXIS the admin undid: left alone. */
    private static function wasUndone(int $siteId, int $pageId): bool
    {
        return SeoPageChange::where('siteId', $siteId)->where('store', (new AneePages())->key())->where('pageId', $pageId)
            ->where('appliedBy', self::WHO)->whereNotNull('undoneAt')->exists();
    }

    /** A picture change undone (Action plan > Undo): its problems are open again. */
    public static function undone(SeoPageChange $c): void
    {
        if ($c->appliedBy !== self::WHO || !$c->itemIds) {
            return;
        }
        $ids = SeoPlanItem::whereIn('id', $c->itemIds)->get(['issueIds'])->pluck('issueIds')->flatten()->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        SeoIssue::whereIn('id', $ids ?: [0])->where('code', 'broken_images')->where('status', SeoIssue::APPLIED)
            ->update(['status' => SeoIssue::OPEN, 'appliedAt' => null, 'updated_at' => Carbon::now()]);
    }

    /** For the Autopilot card: pages whose pictures DS AXIS mended since a time. */
    public static function since(array $siteIds, Carbon $from): int
    {
        return $siteIds && Schema::hasTable('seo_page_changes')
            ? SeoPageChange::whereIn('siteId', $siteIds)->where('appliedBy', self::WHO)->whereNull('undoneAt')->where('appliedAt', '>=', $from)->count() : 0;
    }
}
