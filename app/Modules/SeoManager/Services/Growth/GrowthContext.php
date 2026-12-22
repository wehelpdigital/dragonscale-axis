<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController as AneeEditor;
use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\Content\AneePages;
use App\Modules\SeoManager\Services\Desktop\Content\ContentStore;
use App\Support\RgDb;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the content growth knows about a website before it researches or writes: what the site is,
 * the pages it has (so nothing is written twice and links go to real pages), what people search
 * for it (Search Console), the keywords tracked, the last Ubersuggest research, and its pictures.
 */
final class GrowthContext
{
    /** anee = anee.io's pages (as_site_pages, DS AXIS publishes), tg = TouristGuide.ph's blog (rg_blog_posts, DS AXIS publishes), article = the desktop app puts it in the site's code. */
    public static function format(SeoSite $site): string
    {
        if (ContentStore::for($site) instanceof AneePages) {
            return 'anee';
        }
        if ($site->businessKey === 'touristguideph' && self::rgBlog()) {
            return 'tg';
        }

        return 'article';
    }

    public static function rgBlog(): bool
    {
        try {
            return RgDb::schema()->hasTable('rg_blog_posts');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Where a format's articles go, in words. */
    public static function where(string $format): string
    {
        return match ($format) {
            'anee' => 'anee.io\'s blog (DS AXIS publishes it)',
            'tg' => 'TouristGuide.ph\'s blog (DS AXIS publishes it; the live site has it after its next database sync)',
            default => 'the website\'s code (the desktop app adds it and pushes)',
        };
    }

    public static function site(SeoSite $site): array
    {
        return ['name' => $site->name, 'address' => $site->url, 'company' => $site->business()['name'] ?? $site->businessKey, 'country' => 'Philippines'];
    }

    /** The site's own pages: [{url, title, keyword}] (at most $n). */
    public static function pages(SeoSite $site, int $n = 150): array
    {
        $out = [];
        $format = self::format($site);
        try {
            if ($format === 'anee' && Schema::hasTable('as_site_pages')) {
                foreach (DB::table('as_site_pages')->where('deleteStatus', 1)->where('status', 'published')->orderByDesc('updated_at')->limit($n)->get(['section', 'slug', 'title', 'focusKeyword']) as $r) {
                    $out[] = ['url' => '/' . ($r->section === 'questions' ? 'question' : $r->section) . '/' . $r->slug, 'title' => (string) $r->title, 'keyword' => (string) $r->focusKeyword];
                }
            } elseif ($format === 'tg') {
                foreach (RgDb::table('rg_blog_posts')->where('status', 'published')->orderByDesc('id')->limit((int) ceil($n / 2))->get(['slug', 'title']) as $r) {
                    $out[] = ['url' => '/blog/' . $r->slug, 'title' => (string) $r->title, 'keyword' => ''];
                }
                if (RgDb::schema()->hasTable('rg_seo_pages')) {
                    foreach (RgDb::table('rg_seo_pages')->orderByDesc('id')->limit((int) floor($n / 2))->get() as $r) {
                        $out[] = ['url' => '/' . $r->slug, 'title' => (string) ($r->title ?? $r->meta_title ?? $r->slug), 'keyword' => (string) ($r->keyword ?? '')];
                    }
                }
            }
        } catch (\Throwable) {
            // the site's own tables are not reachable: the crawled pages below
        }
        if (count($out) < $n) {
            foreach (SeoPage::where('siteId', $site->id)->where('httpStatus', '<', 400)->orderByDesc('checkedAt')->limit($n - count($out))->get(['url', 'title', 'h1']) as $p) {
                $path = parse_url((string) $p->url, PHP_URL_PATH) ?: '/';
                if (!in_array($path, array_column($out, 'url'), true)) {
                    $out[] = ['url' => $path, 'title' => (string) ($p->title ?: $p->h1), 'keyword' => ''];
                }
            }
        }
        foreach (SeoContent::active()->where('siteId', $site->id)->whereIn('status', [SeoContent::PUBLISHED, SeoContent::PLACED])->whereNotNull('target')->get(['target', 'title', 'focusKeyword']) as $c) {
            $path = parse_url((string) $c->target, PHP_URL_PATH) ?: '/';
            if (!in_array($path, array_column($out, 'url'), true)) {
                $out[] = ['url' => $path, 'title' => (string) $c->title, 'keyword' => (string) $c->focusKeyword];
            }
        }

        return array_slice($out, 0, $n);
    }

    /** Search Console's searches of the last check: [{query, clicks, impressions, position}]. */
    public static function searches(SeoSite $site, int $n = 40): array
    {
        $run = SeoRun::where('siteId', $site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();

        return array_map(fn ($q) => array_intersect_key((array) $q, array_flip(['query', 'clicks', 'impressions', 'position'])),
            array_slice((array) data_get($run?->stats, 'gsc.topQueries', []), 0, $n));
    }

    public static function tracked(SeoSite $site, int $n = 40): array
    {
        return SeoKeyword::active()->where('siteId', $site->id)->orderByRaw('volume IS NULL')->orderByDesc('volume')->limit($n)->get(['keyword', 'volume', 'difficulty', 'position'])
            ->map(fn ($k) => array_filter(['keyword' => $k->keyword, 'volume' => $k->volume, 'difficulty' => $k->difficulty, 'position' => $k->position], fn ($v) => $v !== null))->all();
    }

    /** The last Ubersuggest research's summary, keyword gaps and content plan. */
    public static function research(SeoSite $site): ?array
    {
        $r = SeoResearch::active()->where('siteId', $site->id)->where('status', SeoResearch::DONE)->orderByDesc('id')->first();
        if (!$r) {
            return null;
        }

        return ['summary' => mb_substr((string) $r->summary, 0, 1500), 'keywordGaps' => array_slice((array) data_get($r->report, 'keywordGaps', []), 0, 12),
            'contentPlan' => array_slice((array) data_get($r->report, 'contentPlan', []), 0, 8)];
    }

    /**
     * Pictures the site already shows, the nearest to the words first: [{src, alt}]. An article only
     * uses one of these (anee.io refuses a picture it does not have; nothing is made up).
     */
    public static function pictures(SeoSite $site, string $words, int $n = 30): array
    {
        $all = [];
        try {
            $format = self::format($site);
            if ($format === 'anee' && Schema::hasTable('as_site_pages')) {
                foreach (DB::table('as_site_pages')->where('deleteStatus', 1)->where('status', 'published')->whereNotNull('heroImage')->orderByDesc('id')->limit(600)->pluck('heroImage') as $h) {
                    $h = json_decode((string) $h, true);
                    if (is_array($h) && !empty($h['src'])) {
                        $all[$h['src']] = ['src' => (string) $h['src'], 'alt' => (string) ($h['alt'] ?? ''), 'credit' => (string) ($h['credit'] ?? '')];
                    }
                }
            } elseif ($format === 'tg' && RgDb::schema()->hasTable('rg_media')) {
                foreach (RgDb::table('rg_media')->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', 'image'))->orderByDesc('id')->limit(800)->get(['path', 'alt', 'caption', 'credit']) as $m) {
                    if ($m->path) {
                        $all[$m->path] = ['src' => (string) $m->path, 'alt' => (string) ($m->alt ?: $m->caption), 'credit' => (string) $m->credit];
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }
        $want = ContentRules::contentWords($words);
        $scored = array_map(function ($p) use ($want) {
            $have = ContentRules::contentWords($p['alt'] . ' ' . preg_replace('/[\/_.-]+/', ' ', $p['src']));

            return $p + ['score' => count(array_intersect($want, $have))];
        }, array_values($all));
        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(fn ($p) => array_diff_key($p, ['score' => 1]), array_slice(array_values(array_filter($scored, fn ($p) => $p['score'] > 0)), 0, $n));
    }

    /** Where an anee.io page lives. */
    public static function aneeUrl(string $section, string $slug): string
    {
        return AneeEditor::liveUrl($section, $slug);
    }
}
