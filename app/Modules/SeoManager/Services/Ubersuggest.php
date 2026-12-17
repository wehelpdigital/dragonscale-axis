<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ubersuggest through the "DS AXIS SEO Helper" extension. Ubersuggest has no public API: the
 * extension catches the JSON its web app loads while the admin uses it (and while it opens
 * the look-ups queued here), and sends it to capture(). The shapes are not documented, so
 * they are read defensively: the biggest list of objects with keyword / volume / domain /
 * url-like fields is taken, every row is kept as an item, and the raw JSON is kept too.
 */
final class Ubersuggest
{
    /** What each look-up is called on the page. */
    const KINDS = [
        'keyword_ideas' => 'Keyword ideas',
        'keyword_overview' => 'Keyword overview',
        'domain_overview' => 'Site overview',
        'competitors' => 'Competitors',
        'top_pages' => 'Top pages',
        'backlinks' => 'Backlinks',
        'backlink_opportunities' => 'Link-building opportunities',
        'site_audit' => 'Site audit',
        'unknown' => 'Other data',
    ];

    /** Look-ups a site's page can queue (the keyword ones take a phrase, the others the site's domain). */
    const QUEUEABLE = ['keyword_ideas', 'competitors', 'top_pages', 'backlinks', 'backlink_opportunities'];

    // ------------------------------------------------------------------ queued look-ups

    public static function pageUrl(string $kind, string $query): ?string
    {
        $tpl = config('seo.ubersuggest.pages.' . $kind);
        if (!$tpl) {
            return null;
        }

        return rtrim((string) config('seo.ubersuggest.base'), '/') . strtr($tpl, [
            '{q}' => rawurlencode($query),
            '{loc}' => rawurlencode((string) config('seo.ubersuggest.location', '2608')),
            '{lang}' => rawurlencode((string) config('seo.ubersuggest.language', 'en')),
        ]);
    }

    /** Queue a look-up; the same one still waiting is not queued twice. */
    public static function queue(int $userId, ?SeoSite $site, string $kind, string $query): SeoExtJob
    {
        $query = mb_substr(trim($query), 0, 190);
        $existing = SeoExtJob::forUser($userId)->where('kind', $kind)->where('query', $query)
            ->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->first();
        if ($existing) {
            return $existing;
        }

        return SeoExtJob::create([
            'usersId' => $userId, 'siteId' => $site?->id, 'kind' => $kind, 'query' => $query,
            'url' => (string) self::pageUrl($kind, $query), 'status' => SeoExtJob::QUEUED,
        ]);
    }

    /**
     * The next look-up for the extension, or null. One at a time, with a calm gap after the
     * last one; one that was sent and never answered is given up after a while.
     */
    public static function next(int $userId): ?SeoExtJob
    {
        $now = Carbon::now();
        self::expire($userId);

        if (SeoExtJob::forUser($userId)->where('status', SeoExtJob::SENT)->exists()) {
            return null;
        }
        $last = SeoExtJob::forUser($userId)->whereNotNull('sentAt')->max('sentAt');
        if ($last && Carbon::parse($last)->gt($now->copy()->subSeconds((int) config('seo.ubersuggest.job_gap_seconds', 75)))) {
            return null;
        }
        $job = SeoExtJob::forUser($userId)->where('status', SeoExtJob::QUEUED)->orderBy('id')->first();
        if ($job) {
            $job->update(['status' => SeoExtJob::SENT, 'sentAt' => $now]);
        }

        return $job;
    }

    /**
     * Look-ups sent to the extension and never answered (the browser was closed, the tab was shut)
     * are given up after job_timeout_minutes. For one admin, or for everyone (seo:work).
     */
    public static function expire(?int $userId = null): int
    {
        $now = Carbon::now();
        $q = SeoExtJob::where('status', SeoExtJob::SENT)
            ->where('sentAt', '<', $now->copy()->subMinutes((int) config('seo.ubersuggest.job_timeout_minutes', 10)));
        if ($userId !== null) {
            $q->where('usersId', $userId);
        }

        return $q->update(['status' => SeoExtJob::FAILED, 'error' => 'The extension did not send anything back.', 'updated_at' => $now]);
    }

    // ------------------------------------------------------------------ captures

    /** What an Ubersuggest address is about: [kind, query]. */
    public static function classify(string $pageUrl, string $apiUrl, ?SeoExtJob $job = null): array
    {
        if ($job) {
            return [$job->kind, $job->query];
        }
        $hay = strtolower($apiUrl . ' ' . $pageUrl);
        $kind = 'unknown';
        foreach ([
            'backlink_opportunities' => '/backlink[_-]?opportunit|link[_-]?opportunit|backlink[_-]?gap/',
            'backlinks' => '/backlink/',
            'competitors' => '/competitor|similar[_-]?(sites|websites|domains)/',
            'top_pages' => '/top[_-]?pages|toppages/',
            'site_audit' => '/site[_-]?audit|seo[_-]?analyzer/',
            'keyword_ideas' => '/keyword[_-]?ideas|keyword[_-]?suggest|related[_-]?keywords|suggestions|questions|prepositions|comparisons/',
            'keyword_overview' => '/ubersuggest\/overview|keyword[_-]?overview|keyword[_-]?data/',
            'domain_overview' => '/traffic[_-]?analyzer\/overview|domain[_-]?overview|traffic[_-]?overview/',
        ] as $k => $re) {
            if (preg_match($re, $hay)) {
                $kind = $k;
                break;
            }
        }
        $query = null;
        foreach ([$apiUrl, $pageUrl] as $u) {
            parse_str((string) parse_url($u, PHP_URL_QUERY), $q);
            foreach (['keyword', 'kw', 'query', 'q', 'domain', 'url', 'target', 'site'] as $p) {
                if (!empty($q[$p]) && is_string($q[$p])) {
                    $query = mb_substr(trim($q[$p]), 0, 190);
                    break 2;
                }
            }
        }

        return [$kind, $query];
    }

    /**
     * Keep a capture and read its rows. $body is the JSON text the page loaded. Returns the
     * capture (rows = items read).
     */
    public static function capture(int $userId, string $pageUrl, string $apiUrl, string $body, ?SeoExtJob $job = null): ?SeoUbCapture
    {
        if (self::isPrivate($apiUrl)) {
            return null;   // sign-in, account, billing...: never kept
        }
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $body), true);
        if (!is_array($data)) {
            return null;
        }
        [$kind, $query] = self::classify($pageUrl, $apiUrl, $job);
        $site = $job && $job->siteId ? SeoSite::find($job->siteId) : self::siteFor($userId, $query);

        $rows = self::rows($data);
        if (!$rows && !in_array($kind, ['domain_overview', 'keyword_overview', 'site_audit'], true)) {
            return null;   // a settings, account or translation call: nothing to keep
        }

        $max = (int) config('seo.ubersuggest.max_payload', 2 * 1024 * 1024);

        return DB::transaction(function () use ($userId, $site, $job, $kind, $query, $pageUrl, $apiUrl, $body, $rows, $max) {
            $cap = SeoUbCapture::create([
                'usersId' => $userId, 'siteId' => $site?->id, 'jobId' => $job?->id, 'kind' => $kind, 'query' => $query,
                'pageUrl' => mb_substr($pageUrl, 0, 1000), 'apiUrl' => mb_substr($apiUrl, 0, 1000),
                'payload' => strlen($body) > $max ? substr($body, 0, $max) : $body, 'rows' => count($rows),
            ]);
            // a new look-up of the same thing replaces the rows of the one before; the several
            // lists one page loads (ideas, related, questions...) within a few minutes add up
            $recent = collect();
            if ($query !== null) {
                $same = SeoUbCapture::forUser($userId)->where('kind', $kind)->where('query', $query)->where('id', '<', $cap->id);
                $older = (clone $same)->where('created_at', '<', now()->subMinutes(15))->pluck('id');
                if ($older->isNotEmpty()) {
                    SeoUbItem::whereIn('captureId', $older)->delete();
                }
                $recent = SeoUbItem::whereIn('captureId', (clone $same)->where('created_at', '>=', now()->subMinutes(15))->pluck('id'))
                    ->get(['kind', 'keyword', 'domain', 'url'])->map(fn ($i) => $i->kind . '|' . $i->keyword . '|' . $i->domain . '|' . $i->url)->flip();
            }
            $itemKind = self::itemKind($kind);
            $now = now();
            $insert = [];
            foreach (array_slice($rows, 0, 1000) as $r) {
                $k = $itemKind ?? ($r['keyword'] !== null ? 'keyword' : ($r['url'] !== null ? 'top_page' : 'competitor'));
                $key = $k . '|' . $r['keyword'] . '|' . $r['domain'] . '|' . $r['url'];
                if (isset($recent[$key])) {
                    continue;
                }
                $recent[$key] = true;
                $insert[] = [
                    'usersId' => $userId, 'siteId' => $site?->id, 'captureId' => $cap->id, 'kind' => $k, 'query' => $query,
                    'keyword' => $r['keyword'], 'domain' => $r['domain'], 'url' => $r['url'], 'volume' => $r['volume'],
                    'difficulty' => $r['difficulty'], 'cpc' => $r['cpc'], 'traffic' => $r['traffic'], 'authority' => $r['authority'],
                    'extra' => json_encode($r['extra'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            foreach (array_chunk($insert, 200) as $chunk) {
                SeoUbItem::insert($chunk);
            }

            return $cap;
        });
    }

    /** An address about the Ubersuggest account itself, not SEO data (the extension skips these too). */
    public static function isPrivate(string $apiUrl): bool
    {
        $path = (string) parse_url($apiUrl, PHP_URL_PATH);

        return (bool) preg_match('#/(auth|login|logout|signin|signup|register|account|accounts|user|users|me|profile|billing|subscriptions?|payments?|checkout|invoices?|notifications?|translations?|i18n|locales?|settings|tokens?|sessions?|intercom)(/|$)#i', $path);
    }

    private static function itemKind(string $kind): ?string
    {
        return match ($kind) {
            'keyword_ideas', 'keyword_overview' => 'keyword',
            'competitors' => 'competitor',
            'backlinks' => 'backlink',
            'backlink_opportunities' => 'opportunity',
            'top_pages' => 'top_page',
            default => null,
        };
    }

    /** The site a domain look-up is about, by its host. */
    public static function siteFor(int $userId, ?string $query): ?SeoSite
    {
        $host = SeoSite::hostOf((string) $query);
        if ($host === '' || !str_contains($host, '.')) {
            return null;
        }

        return SeoSite::active()->forUser($userId)->where('host', $host)->first();
    }

    /**
     * The rows of the biggest list of objects in $data that look like SEO rows, each as
     * [keyword, domain, url, volume, difficulty, cpc, traffic, authority, extra].
     */
    public static function rows(array $data): array
    {
        $best = [];
        $bestScore = 0;
        $walk = function ($node, int $depth) use (&$walk, &$best, &$bestScore) {
            if (!is_array($node) || $depth > 8) {
                return;
            }
            if (array_is_list($node) && $node && is_array($node[0] ?? null)) {
                $read = [];
                foreach ($node as $item) {
                    if (is_array($item) && ($row = self::row($item))) {
                        $read[] = $row;
                    }
                }
                $score = count($read);
                if ($score > $bestScore) {
                    $best = $read;
                    $bestScore = $score;
                }
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child, $depth + 1);
                }
            }
        };
        $walk($data, 0);

        return $best;
    }

    private static function row(array $o): ?array
    {
        $flat = [];
        foreach ($o as $k => $v) {
            $flat[strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $k))] = $v;
        }
        $pick = function (array $names) use ($flat) {
            foreach ($names as $n) {
                if (array_key_exists($n, $flat) && $flat[$n] !== null && $flat[$n] !== '' && !is_array($flat[$n])) {
                    return $flat[$n];
                }
            }

            return null;
        };
        $num = function ($v) {
            if ($v === null) {
                return null;
            }
            $s = preg_replace('/[^0-9.\-]/', '', (string) $v);

            return is_numeric($s) ? (float) $s : null;
        };

        $keyword = $pick(['keyword', 'kw', 'term', 'phrase', 'query', 'searchterm']);
        $domain = $pick(['domain', 'competitor', 'website', 'sourcedomain', 'targetdomain', 'host', 'site', 'refdomain', 'referringdomain']);
        $url = $pick(['url', 'page', 'pageurl', 'sourceurl', 'source', 'targeturl', 'link', 'urlfrom', 'fromurl']);
        $volume = $num($pick(['volume', 'searchvolume', 'vol', 'sv', 'monthlysearches', 'avgmonthlysearches']));
        $difficulty = $num($pick(['seodifficulty', 'sd', 'difficulty', 'keyworddifficulty', 'kd']));
        $cpc = $num($pick(['cpc', 'costperclick']));
        $traffic = $num($pick(['traffic', 'estimatedvisits', 'visits', 'organictraffic', 'monthlyvisits']));
        $authority = $num($pick(['domainauthority', 'da', 'domainscore', 'authority', 'ds', 'pageauthority', 'pa']));

        if (!is_string($keyword) && !is_string($domain) && !is_string($url)) {
            return null;
        }
        if ($keyword === null && $volume === null && $traffic === null && $authority === null && $url === null) {
            return null;
        }
        if (is_string($url) && !preg_match('#^https?://#i', $url) && !str_contains($url, '.')) {
            $url = null;
        }
        if ($domain === null && is_string($url)) {
            $domain = SeoSite::hostOf($url) ?: null;
        }

        $extra = [];
        foreach ($o as $k => $v) {
            if (!is_array($v) && count($extra) < 15) {
                $extra[(string) $k] = is_string($v) ? mb_substr($v, 0, 200) : $v;
            }
        }

        return [
            'keyword' => is_string($keyword) ? mb_substr(trim($keyword), 0, 190) : null,
            'domain' => is_string($domain) ? mb_substr(SeoSite::hostOf($domain) ?: trim($domain), 0, 190) : null,
            'url' => is_string($url) ? mb_substr(trim($url), 0, 1000) : null,
            'volume' => $volume !== null ? (int) max(0, min(4294967295, $volume)) : null,
            'difficulty' => $difficulty !== null ? (int) max(0, min(100, $difficulty)) : null,
            'cpc' => $cpc !== null ? round(max(0, $cpc), 2) : null,
            'traffic' => $traffic !== null ? (int) max(0, min(4294967295, $traffic)) : null,
            'authority' => $authority !== null ? (int) max(0, min(1000, $authority)) : null,
            'extra' => $extra,
        ];
    }
}
