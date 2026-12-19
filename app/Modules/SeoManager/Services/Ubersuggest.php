<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What comes from Ubersuggest, and how it is kept. Two ways in:
 *
 *  - the look-ups queued here (queue()), by the automatic research or by hand, which
 *    Services\UbLookups asks Ubersuggest for over its official connection (Services\UbConnect);
 *  - the "DS AXIS SEO Helper" extension, which copies the JSON Ubersuggest's web app loads while
 *    the admin looks around there (capture()).
 *
 * Either way the answer goes through keep(). The shapes are read defensively: the biggest list
 * of objects with keyword / volume / domain / url-like fields is taken, every row is kept as an
 * item, and the raw JSON is kept too.
 */
final class Ubersuggest
{
    /** What each look-up is called on the page. */
    const KINDS = [
        'keyword_ideas' => 'Keyword ideas',
        'keyword_overview' => 'Keyword overview',
        'domain_overview' => 'Site overview',
        'domain_keywords' => 'Keywords it ranks for',
        'competitors' => 'Competitors',
        'top_pages' => 'Top pages',
        'backlinks' => 'Backlinks',
        'backlink_opportunities' => 'Link-building opportunities',
        'site_audit' => 'Site audit',
        'unknown' => 'Other data',
    ];

    /** Look-ups a site's page can queue (the keyword ones take a phrase, the others the site's domain). */
    const QUEUEABLE = ['keyword_ideas', 'domain_overview', 'domain_keywords', 'competitors', 'top_pages', 'backlinks', 'backlink_opportunities'];

    /** Sites nobody can ask for a link (link shorteners, giants, free hosting): never kept as a link opportunity. */
    const NOT_LINK_SITES = [
        'facebook.com', 'youtube.com', 'youtu.be', 'instagram.com', 'twitter.com', 'x.com', 't.co', 'tiktok.com', 'pinterest.com', 'reddit.com', 'linkedin.com',
        'wikipedia.org', 'wikimedia.org', 'wikidata.org', 'google.com', 'goo.gl', 'bing.com', 'yahoo.com', 'duckduckgo.com', 'baidu.com', 'amazon.com', 'apple.com',
        'microsoft.com', 'whatsapp.com', 'telegram.org', 't.me', 'archive.org', 'cloudflare.com', 'bit.ly', 'tinyurl.com', 'ow.ly', 'is.gd', 'cutt.ly', 'rebrand.ly',
        'linktr.ee', 'lnkd.in', 'pages.dev', 'workers.dev', 'vercel.app', 'netlify.app', 'web.app', 'github.io', 'herokuapp.com', 'amazonaws.com',
    ];

    /** Look-ups whose answer can be a page of numbers rather than a list (kept when it has SEO numbers). */
    const OVERVIEWS = ['domain_overview', 'keyword_overview', 'site_audit'];

    // ------------------------------------------------------------------ queued look-ups

    /** The same report on Ubersuggest's own site, to look at there. */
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

    /**
     * Queue a look-up; the same one still waiting is not queued twice. For an automatic research
     * ($researchId), the same look-up answered in the last $reuseHours is used again instead of
     * spending another Ubersuggest search on it.
     */
    public static function queue(int $userId, ?SeoSite $site, string $kind, string $query, ?int $researchId = null, int $reuseHours = 0): SeoExtJob
    {
        $query = mb_substr(trim($query), 0, 190);
        $existing = SeoExtJob::forUser($userId)->where('kind', $kind)->where('query', $query)
            ->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->first();
        if (!$existing && $researchId && $reuseHours > 0) {
            $existing = SeoExtJob::forUser($userId)->where('kind', $kind)->where('query', $query)->where('status', SeoExtJob::DONE)
                ->where('doneAt', '>=', Carbon::now()->subHours($reuseHours))->orderByDesc('id')->first();
        }
        if ($existing) {
            if ($researchId && (int) $existing->researchId !== $researchId) {
                $existing->update(['researchId' => $researchId] + ($site && !$existing->siteId ? ['siteId' => $site->id] : []));
            }

            return $existing;
        }

        return SeoExtJob::create([
            'usersId' => $userId, 'siteId' => $site?->id, 'researchId' => $researchId, 'kind' => $kind, 'query' => $query,
            'url' => (string) self::pageUrl($kind, $query), 'status' => SeoExtJob::QUEUED,
        ]);
    }

    /**
     * Look-ups that were being asked when the worker died (a restart, a deploy) wait their turn
     * again, three times at most. For one admin, or for everyone (seo:work).
     */
    public static function expire(?int $userId = null): int
    {
        $now = Carbon::now();
        $stuck = fn () => SeoExtJob::where('status', SeoExtJob::SENT)
            ->where('sentAt', '<', $now->copy()->subMinutes((int) config('seo.ubersuggest.job_timeout_minutes', 10)))
            ->when($userId !== null, fn ($q) => $q->where('usersId', $userId));
        $n = $stuck()->where('tries', '>=', 3)->update(['status' => SeoExtJob::FAILED, 'error' => 'Ubersuggest did not answer.', 'updated_at' => $now]);

        return $n + $stuck()->update(['status' => SeoExtJob::QUEUED, 'nextAt' => null, 'updated_at' => $now]);
    }

    // ------------------------------------------------------------------ captures

    /**
     * What an answer the extension copied is about: [kind, query]. The answer's own address comes
     * first, then what the page asked with ($request: the JSON it posted, when it posted), then
     * the page: one page loads several lists (the overview also loads the site's top pages and
     * keywords), and each must be kept as what it is. keep() then takes only the rows that fit.
     */
    public static function classify(string $pageUrl, string $apiUrl, ?string $request = null): array
    {
        $kind = self::kindOf($apiUrl);
        if ($kind === 'unknown') {
            $kind = self::kindOf($pageUrl);
        }
        $query = self::queryOf($apiUrl) ?? self::queryIn((string) $request) ?? self::queryOf($pageUrl);
        if ($query !== null && !in_array($kind, ['keyword_ideas', 'keyword_overview', 'unknown'], true) && str_contains($query, '.')) {
            $query = SeoSite::hostOf($query) ?: $query;   // a domain look-up: the host, however Ubersuggest wrote it
        }

        return [$kind, $query];
    }

    private static function kindOf(string $url): string
    {
        $hay = strtolower($url);
        $kind = 'unknown';
        foreach ([
            'backlink_opportunities' => '/backlinks?[_\/-]?opportunit|link[_-]?opportunit|backlink[_-]?gap/',
            'domain_overview' => '/traffic[_-]?analyzer\/overview|domain[_-]?overview|traffic[_-]?overview|\/backlinks_overview/',
            'domain_keywords' => '/domain[_-]?keywords|keyword[_-]?coverage/',
            'backlinks' => '/backlink/',
            'competitors' => '/competitor|similar[_-]?(sites|websites|domains)/',
            'top_pages' => '/top[_-]?pages|toppages/',
            'site_audit' => '/site[_-]?audit|seo[_-]?analyzer/',
            'keyword_ideas' => '/keyword[_-]?ideas|keyword[_-]?suggest|match[_-]?keywords|related[_-]?keywords|suggestions|questions|prepositions|comparisons/',
            'keyword_overview' => '/ubersuggest\/overview|keyword[_-]?overview|keyword[_-]?data|keyword[_-]?info/',
        ] as $k => $re) {
            if (preg_match($re, $hay)) {
                $kind = $k;
                break;
            }
        }

        return $kind;
    }

    private static function queryOf(string $url): ?string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        foreach (['keyword', 'kw', 'query', 'q', 'domain', 'url', 'target', 'site'] as $p) {
            if (!empty($q[$p]) && is_string($q[$p])) {
                return mb_substr(trim($q[$p]), 0, 190);
            }
        }

        return null;
    }

    /** The keyword or domain in what the page posted ({"keywords": ["rice"], "locId": ...}). */
    private static function queryIn(string $request): ?string
    {
        $q = json_decode($request, true);
        if (!is_array($q)) {
            return null;
        }
        foreach ([$q['keyword'] ?? null, data_get($q, 'keywords.0'), $q['domain'] ?? null, data_get($q, 'negative_targets.0.target'), $q['url'] ?? null] as $v) {
            if (is_string($v) && trim($v) !== '') {
                return mb_substr(trim($v), 0, 190);
            }
        }

        return null;
    }

    /**
     * Keep an answer the extension copied. $body is the JSON text the page loaded, $request what
     * the page posted for it. Null when it is not SEO data.
     */
    public static function capture(int $userId, string $pageUrl, string $apiUrl, string $body, ?string $request = null): ?SeoUbCapture
    {
        if (self::isPrivate($apiUrl)) {
            return null;   // sign-in, account, billing...: never kept
        }
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $body), true);
        if (!is_array($data)) {
            return null;
        }
        [$kind, $query] = self::classify($pageUrl, $apiUrl, $request);
        if (!self::rows($data) && (!in_array($kind, self::OVERVIEWS, true) || !self::numbers($data))) {
            return null;   // a settings, account or translation call: nothing to keep
        }

        return self::keep($userId, self::siteFor($userId, $query), $kind, $query, $pageUrl, $apiUrl, $data, $body);
    }

    /**
     * Keep an answer and read its rows. $from is where it came from (the address the page loaded,
     * or the official connection's tool). Returns the capture (rows = items read).
     */
    public static function keep(int $userId, ?SeoSite $site, string $kind, ?string $query, string $pageUrl, string $from, array $data, ?string $body = null, ?SeoExtJob $job = null): SeoUbCapture
    {
        $body ??= (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rows = self::rows($data);
        $max = (int) config('seo.ubersuggest.max_payload', 2 * 1024 * 1024);

        return DB::transaction(function () use ($userId, $site, $job, $kind, $query, $pageUrl, $from, $body, $rows, $max) {
            $cap = SeoUbCapture::create([
                'usersId' => $userId, 'siteId' => $site?->id, 'jobId' => $job?->id, 'kind' => $kind, 'query' => $query,
                'pageUrl' => mb_substr($pageUrl, 0, 1000), 'apiUrl' => mb_substr($from, 0, 1000),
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
                // a row that does not fit what the answer is said to be is kept as what it looks like, or left out
                $k = $itemKind !== null && self::fits($itemKind, $r) ? $itemKind : self::shapeKind($r);
                if ($k === null) {
                    continue;
                }
                if ($k === 'opportunity' && self::among((string) ($r['domain'] ?: SeoSite::hostOf((string) $r['url'])), self::NOT_LINK_SITES)) {
                    continue;
                }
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

    /** Is $host one of $sites, or a part of one ("m.facebook.com")? */
    public static function among(string $host, array $sites): bool
    {
        foreach ($sites as $s) {
            if ($host === $s || str_ends_with($host, '.' . $s)) {
                return true;
            }
        }

        return false;
    }

    /** Was this looked up as a domain ("the keywords anee.io ranks for"), not a phrase? */
    public static function isDomain(?string $query): bool
    {
        return (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/i', (string) $query);
    }

    /** An address about the Ubersuggest account itself, not SEO data (the extension skips these too). */
    public static function isPrivate(string $apiUrl): bool
    {
        $path = (string) parse_url($apiUrl, PHP_URL_PATH);

        return (bool) preg_match('#/(auth|login|logout|signin|signup|register|account|accounts|user|users|me|profile|billing|subscriptions?|payments?|checkout|invoices?|notifications?|translations?|i18n|locales?|settings|tokens?|get_token|user_action|search_history|geolocation|projects?|sessions?|intercom)(/|$)#i', $path);
    }

    /** Does a row read from an answer have what an item of $kind needs? */
    public static function fits(string $kind, array $r): bool
    {
        return match ($kind) {
            'keyword' => $r['keyword'] !== null,
            'competitor' => $r['domain'] !== null && $r['keyword'] === null,
            'top_page' => $r['url'] !== null,
            'backlink', 'opportunity' => ($r['url'] !== null || $r['domain'] !== null) && $r['keyword'] === null,
            default => false,
        };
    }

    /** What a row is by its fields alone, when the answer's kind says nothing (or not this): null = not kept. */
    private static function shapeKind(array $r): ?string
    {
        if ($r['keyword'] !== null) {
            return 'keyword';
        }
        if ($r['url'] !== null && $r['traffic'] !== null) {
            return 'top_page';
        }
        if ($r['domain'] !== null && $r['url'] === null && ($r['traffic'] !== null || $r['authority'] !== null)) {
            return 'competitor';
        }

        return null;
    }

    /**
     * The SEO numbers in an overview answer (organic traffic, keywords, backlinks, authority...),
     * as "path.to.value" => number, for the research's analysis. Lists are left out.
     */
    public static function numbers(array $data, int $max = 60): array
    {
        $out = [];
        $walk = function ($node, string $path, int $depth) use (&$walk, &$out, $max) {
            if (!is_array($node) || $depth > 5 || count($out) >= $max || (array_is_list($node) && count($node) > 3)) {
                return;
            }
            foreach ($node as $k => $v) {
                if (count($out) >= $max) {
                    return;
                }
                $p = $path === '' ? (string) $k : $path . '.' . $k;
                if (is_array($v)) {
                    $walk($v, $p, $depth + 1);
                    continue;
                }
                $name = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $k));
                if ((is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)))
                    && preg_match('/traffic|organic|keyword|backlink|refdomain|referring|domainauthority|^da$|^ds$|domainscore|authority|volume|cpc|difficulty|^sd$|rank|pages|visits|clicks|paid|score|position/', $name)) {
                    $out[$p] = $v + 0;
                }
            }
        };
        $walk($data, '', 0);

        return $out;
    }

    private static function itemKind(string $kind): ?string
    {
        return match ($kind) {
            'keyword_ideas', 'keyword_overview', 'domain_keywords' => 'keyword',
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
        $url = $pick(['url', 'page', 'pageurl', 'sourceurl', 'source', 'targeturl', 'link', 'urlfrom', 'fromurl', 'backlink']);
        $volume = $num($pick(['volume', 'searchvolume', 'vol', 'sv', 'monthlysearches', 'avgmonthlysearches']));
        $difficulty = $num($pick(['seodifficulty', 'sd', 'difficulty', 'keyworddifficulty', 'kd']));
        $cpc = $num($pick(['cpcdollars', 'cpc', 'costperclick']));   // Ubersuggest's "cpc" can be in pesos
        $traffic = $num($pick(['traffic', 'estimatedvisits', 'visits', 'organictraffic', 'monthlyvisits']));
        $authority = $num($pick(['domainauthority', 'da', 'domainscore', 'authority', 'ds', 'domaininlinkrank', 'pageauthority', 'pa', 'inlinkrank']));
        if (is_string($domain)) {
            $domain = preg_replace('/:(organic|paid):.*$/', '', $domain);   // "anee.io:organic:en:2608"
        }

        if (!is_string($keyword) && !is_string($domain) && !is_string($url)) {
            return null;
        }
        if ($keyword === null && $volume === null && $traffic === null && $authority === null && $url === null) {
            return null;
        }
        if (is_string($url) && !preg_match('#^https?://#i', $url) && !str_contains($url, '.')) {
            $url = null;
        } elseif (is_string($url) && preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}(:\d+)?([/?\#]|$)#i', trim($url))) {
            $url = 'https://' . trim($url);   // "example.com/page"
        }
        if ($domain === null && is_string($url)) {
            $domain = SeoSite::hostOf($url) ?: null;
        }

        $extra = [];
        foreach ($o as $k => $v) {
            if (!is_array($v) && count($extra) < 20) {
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
