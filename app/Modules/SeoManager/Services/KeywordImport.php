<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoSite;
use App\Support\RgDb;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tracked keywords in: a CSV (Ubersuggest's export, anee.io's list, Google Keyword Planner's,
 * or our own shape), pasted lines ("keyword, volume" or one per line), and the keyword lists
 * DS AXIS already has: anee.io's as_seo_keywords and TouristGuide.ph's rg_keywords. A
 * keyword already tracked for the site is updated, never added twice.
 */
final class KeywordImport
{
    /** Header names (lower case, letters only) -> our field. */
    const HEADERS = [
        'keyword' => 'keyword', 'keywords' => 'keyword', 'keyphrase' => 'keyword', 'phrase' => 'keyword', 'query' => 'keyword', 'searchterm' => 'keyword', 'term' => 'keyword',
        'volume' => 'volume', 'searchvolume' => 'volume', 'avgmonthlysearches' => 'volume', 'monthlysearches' => 'volume', 'vol' => 'volume', 'searchvolumemonthly' => 'volume',
        'seodifficulty' => 'difficulty', 'difficulty' => 'difficulty', 'sd' => 'difficulty', 'kd' => 'difficulty', 'keyworddifficulty' => 'difficulty',
        'cpc' => 'cpc', 'costperclick' => 'cpc', 'topofpagebidhighrange' => 'cpc',
        'url' => 'targetUrl', 'targeturl' => 'targetUrl', 'page' => 'targetUrl', 'landingpage' => 'targetUrl', 'target' => 'targetUrl',
        'position' => 'position', 'rank' => 'position', 'ranking' => 'position',
    ];

    /** @return array{added:int, updated:int, skipped:int} */
    public static function csv(SeoSite $site, string $text, string $source = 'csv'): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        // Google Keyword Planner exports UTF-16 with tabs
        if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-16');
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($text));
        $lines = array_values(array_filter($lines, fn ($l) => trim($l) !== ''));
        if (!$lines) {
            return ['added' => 0, 'updated' => 0, 'skipped' => 0];
        }
        $delim = substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t" : (substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',');

        // a header row: any known column name in the first row
        $head = array_map(fn ($h) => strtolower(preg_replace('/[^a-z]/i', '', (string) $h)), str_getcsv($lines[0], $delim));
        $map = [];
        foreach ($head as $i => $h) {
            if (isset(self::HEADERS[$h]) && !in_array(self::HEADERS[$h], $map, true)) {
                $map[$i] = self::HEADERS[$h];
            }
        }
        $start = 0;
        if (in_array('keyword', $map, true)) {
            $start = 1;
        } else {
            $map = [0 => 'keyword', 1 => 'volume', 2 => 'difficulty', 3 => 'cpc'];   // no header: keyword, volume, ...
        }

        $rows = [];
        for ($i = $start; $i < count($lines); $i++) {
            $cells = str_getcsv($lines[$i], $delim);
            $row = [];
            foreach ($map as $idx => $field) {
                $row[$field] = $cells[$idx] ?? null;
            }
            $rows[] = $row;
        }

        return self::save($site, $rows, $source);
    }

    /** @return array{added:int, updated:int, skipped:int} */
    public static function save(SeoSite $site, array $rows, string $source): array
    {
        $n = ['added' => 0, 'updated' => 0, 'skipped' => 0];
        $num = function ($v, bool $int = true) {
            if ($v === null || $v === '') {
                return null;
            }
            $s = preg_replace('/[^0-9.]/', '', str_replace(',', '', (string) $v));
            if (!is_numeric($s)) {
                return null;
            }

            return $int ? (int) round((float) $s) : round((float) $s, 2);
        };
        $existing = SeoKeyword::active()->where('siteId', $site->id)->get()->keyBy(fn ($k) => SeoKeyword::clean($k->keyword));

        foreach (array_slice($rows, 0, 5000) as $r) {
            $kw = SeoKeyword::clean((string) ($r['keyword'] ?? ''));
            if ($kw === '' || mb_strlen($kw) < 2 || preg_match('/^(keyword|keywords|no|#)$/i', $kw)) {
                $n['skipped']++;
                continue;
            }
            $data = array_filter([
                'volume' => $num($r['volume'] ?? null),
                'difficulty' => ($d = $num($r['difficulty'] ?? null)) !== null ? max(0, min(100, $d)) : null,
                'cpc' => $num($r['cpc'] ?? null, false),
                'targetUrl' => !empty($r['targetUrl']) && preg_match('#^https?://#i', trim((string) $r['targetUrl'])) ? mb_substr(trim((string) $r['targetUrl']), 0, 500) : null,
            ], fn ($v) => $v !== null);

            if (isset($existing[$kw])) {
                if ($data) {
                    $existing[$kw]->update($data);
                }
                $n['updated']++;
                continue;
            }
            $existing[$kw] = SeoKeyword::create(array_merge([
                'usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => $kw, 'source' => $source, 'delete_status' => 'active',
            ], $data));
            $n['added']++;
        }

        return $n;
    }

    /** The keyword lists DS AXIS already keeps, by business: [key => [label, count|null]]. */
    public static function sources(SeoSite $site): array
    {
        $out = [];
        if ($site->businessKey === 'anee') {
            $out['anee'] = ['anee.io SEO keywords (AniSystem > SEO keywords)', self::count(fn () => Schema::hasTable('as_seo_keywords') ? DB::table('as_seo_keywords')->where('deleteStatus', 1)->count() : null)];
        }
        if ($site->businessKey === 'touristguideph') {
            $out['touristguideph'] = ['TouristGuide.ph keywords (TouristGuidePh > Keywords)', self::count(fn () => RgDb::schema()->hasTable('rg_keywords') ? RgDb::table('rg_keywords')->count() : null)];
        }

        return $out;
    }

    /** Import one of sources(). @return array{added:int, updated:int, skipped:int} */
    public static function fromSource(SeoSite $site, string $source): array
    {
        $rows = [];
        if ($source === 'anee' && $site->businessKey === 'anee' && Schema::hasTable('as_seo_keywords')) {
            foreach (DB::table('as_seo_keywords')->where('deleteStatus', 1)->orderByDesc('volume')->limit(5000)->get() as $k) {
                $rows[] = ['keyword' => $k->keyword, 'volume' => $k->volume ?? null, 'difficulty' => $k->seoDifficulty ?? null, 'cpc' => $k->cpc ?? null];
            }
        } elseif ($source === 'touristguideph' && $site->businessKey === 'touristguideph' && RgDb::schema()->hasTable('rg_keywords')) {
            // each keyword's page (its primary one when it has several), read once
            $slugs = [];
            if (RgDb::schema()->hasTable('rg_seo_pages')) {
                foreach (RgDb::table('rg_seo_pages')->whereNotNull('keyword_id')->orderBy('is_primary')->orderByDesc('id')->get(['keyword_id', 'slug']) as $p) {
                    $slugs[(int) $p->keyword_id] = $p->slug;   // primary rows come last and win
                }
            }
            foreach (RgDb::table('rg_keywords')->orderByDesc('search_volume_monthly')->limit(5000)->get() as $k) {
                $slug = $slugs[(int) $k->id] ?? null;
                $rows[] = ['keyword' => $k->phrase, 'volume' => $k->search_volume_monthly ?? null, 'difficulty' => $k->keyword_difficulty ?? null,
                    'targetUrl' => $slug !== null && $slug !== '' ? rtrim($site->url, '/') . '/' . ltrim($slug, '/') : null];
            }
        } else {
            return ['added' => 0, 'updated' => 0, 'skipped' => 0];
        }

        return self::save($site, $rows, $source);
    }

    private static function count(callable $f): ?int
    {
        try {
            return $f();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
