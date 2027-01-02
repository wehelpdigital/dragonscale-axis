<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioLinkClick;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioSetting;
use App\Models\StudioShortLink;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Tracked links (2026-12-04): every link in a post that goes out from the
 * Studio becomes a short link, {base}/go?c={code}, that counts the click and
 * sends the person on. Links to a company website (any StudioBrand `website`
 * host, subdomains too) also get UTM codes, so the website's GA4 sees where
 * the visit came from.
 *
 *   trackCaption()     a post's caption with its links shortened (StudioPublisher)
 *   forGroupShare()    the link in the words shared into a Facebook group
 *   forProfileShare()  the link in the words shared to the admin's own profile
 *   record()           one visit to /go (StudioLinkController): bots kept apart
 *   report()           the numbers for Studio > Results
 *
 * Settings (Studio > Settings > Links, shared by every admin): `links.enabled`
 * (default on), `links.utm` (default on), `links.base` (the short address, e.g.
 * https://go.anee.io pointed at this app; else config('app.url')).
 */
class StudioLinks
{
    public const CODE_LENGTH = 7;

    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** Where a link was posted, with how Results shows it. */
    public const CHANNELS = [
        'facebook' => ['Facebook Page', 'bxl-facebook-circle', '#1877f2'],
        'instagram' => ['Instagram', 'bxl-instagram', '#e1306c'],
        'youtube' => ['YouTube', 'bxl-youtube', '#ff0000'],
        'tiktok' => ['TikTok', 'bxl-tiktok', '#111111'],
        'linkedin' => ['LinkedIn', 'bxl-linkedin-square', '#0a66c2'],
        'x' => ['X', 'bx-x-logo', '#000000'],
        // 2026-12-09
        'fbprofile' => ['Facebook profile', 'bxl-facebook-square', '#1659c7'],
        'linkedin_page' => ['LinkedIn Page', 'bxl-linkedin', '#004182'],
        'pinterest' => ['Pinterest', 'bxl-pinterest', '#e60023'],
        'reddit' => ['Reddit', 'bxl-reddit', '#ff4500'],
        'fbgroup' => ['Facebook group post', 'bx-group', '#4267b2'], // 2027-01-02
        'group' => ['Facebook groups', 'bx-group', '#4267b2'],
        'profile' => ['My Facebook profile', 'bx-user-circle', '#5b7bd5'],
    ];

    public const DEVICES = ['mobile' => 'Phones', 'tablet' => 'Tablets', 'desktop' => 'Computers'];

    /** Link previews, crawlers and scripts: logged, never counted as a click. */
    private const BOT_PATTERN = '~(?<!cu)bot\b|(?<!cu)bot/|crawl|spider|slurp|facebookexternalhit|facebot|facebookcatalog|meta-external|whatsapp'
        . '|twitterbot|linkedinbot|slackbot|slack-imgproxy|telegrambot|discordbot|googlebot|google-inspectiontool|googleother|adsbot|mediapartners'
        . '|apis-google|feedfetcher|bingbot|bingpreview|msnbot|applebot|yandex|baiduspider|duckduckbot|sogou|exabot|petalbot|bytespider'
        . '|gptbot|chatgpt|oai-searchbot|claudebot|claude-web|anthropic|perplexity|amazonbot|ccbot|semrush|ahrefs|mj12bot|dotbot|rogerbot'
        . '|embedly|iframely|outbrain|quora link preview|redditbot|pinterestbot|skypeuripreview|vkshare|bitlybot|nuzzel|w3c_validator'
        . '|headlesschrome|phantomjs|puppeteer|playwright|selenium|lighthouse|pagespeed|preview|validator|monitor|uptime|pingdom'
        . '|curl|wget|python|httpclient|http_request|okhttp|java/|go-http-client|libwww|perl|ruby|php/|guzzle|axios|node-fetch|undici'
        . '|scrapy|postman|insomnia|httpie|powershell|winhttp|dataprovider|zgrab|masscan|nmap~i';

    private static bool $installed = false;

    /** The tables are there (php artisan migrate has run). */
    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = Schema::hasTable('studio_short_links') && Schema::hasTable('studio_link_clicks')
                && Schema::hasColumn('studio_post_targets', 'publishedCaption');
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Shorten the links in posts (Settings > Links; on unless switched off). */
    public static function enabled(): bool
    {
        return StudioSetting::get('links.enabled') !== '0';
    }

    /** Add UTM codes to company-website links (on unless switched off). */
    public static function utmOn(): bool
    {
        return StudioSetting::get('links.utm') !== '0';
    }

    /** The short links' address, without a trailing slash: `links.base`, else the app's own. */
    public static function base(): string
    {
        $base = self::cleanBase((string) StudioSetting::get('links.base', ''));

        return $base ?? rtrim((string) config('app.url'), '/');
    }

    /** "https://go.anee.io/" → "https://go.anee.io"; null when it is not a plain http(s) address. */
    public static function cleanBase(string $base): ?string
    {
        $base = trim($base);
        if ($base === '') {
            return null;
        }
        $p = parse_url($base);
        if (! $p || empty($p['host']) || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)
            || isset($p['query']) || isset($p['fragment']) || isset($p['user']) || trim($p['path'] ?? '', '/') !== '') {
            return null;
        }

        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    public static function shortUrl(StudioShortLink $l): string
    {
        return self::base() . '/go?c=' . $l->code;
    }

    // ------------------------------------------------------------------
    // Making short links

    /**
     * The caption with every http(s) link turned into a short link: one
     * studio_short_links row per link per target (the same rows again when the
     * target is published again), channel = the platform. Company-website
     * links get UTM codes unless they carry a utm_source already; links that
     * are short already (our own /go) are left alone.
     */
    public static function trackCaption(string $caption, StudioPostTarget $t): string
    {
        if (trim($caption) === '' || ! self::installed()) {
            return $caption;
        }
        $found = self::findUrls($caption);
        if ($found === []) {
            return $caption;
        }
        $post = $t->post;
        $brand = $post ? $post->brand : null;
        $hosts = self::companyHosts();
        $own = self::ownHosts();
        $channel = (string) $t->platform;
        $fields = [
            'usersId' => $post ? $post->usersId : null,
            'brandId' => $post ? $post->brandId : null,
            'postId' => $t->postId,
            'channel' => $channel,
        ];

        // a link post's own address stays the real one (2026-12-18): the platform's preview card reads it
        $linkUrl = $t->linkData()['url'] ?? null;
        $kept = null;

        $out = '';
        $pos = 0;
        $made = [];
        foreach ($found as [$url, $offset]) {
            $out .= substr($caption, $pos, $offset - $pos);
            $pos = $offset + strlen($url);
            if (self::isShort($url, $own)) {
                $out .= $url;
                continue;
            }
            if ($linkUrl !== null && self::sameAddress($url, $linkUrl)) {
                $out .= $kept ??= (self::linkFor($t) ?? $url);
                continue;
            }
            if (! isset($made[$url])) {
                $utm = self::utmFor($url, $hosts, $channel, 'social', $t->postId, self::brandTag($brand));
                $link = self::link(
                    fn ($q) => $q->where('targetId', $t->id)->where('channel', $channel)->whereNull('groupShareId')->whereNull('profileShareId'),
                    $url,
                    $fields + ['targetId' => $t->id],
                    $utm
                );
                $made[$url] = self::shortUrl($link);
            }
            $out .= $made[$url];
        }

        return $out . substr($caption, $pos);
    }

    /**
     * A link post's link as it goes out (2026-12-18): the real address, never a /go short
     * link, so the platform's preview card (Facebook's link card, LinkedIn's article, the pin,
     * Reddit's link post) reads the real page; a company-website address gets the UTM codes
     * (utm_medium=social) when they are on. Null when the target's post is not a link post.
     */
    public static function linkFor(StudioPostTarget $t): ?string
    {
        $url = trim((string) ($t->linkData()['url'] ?? ''));
        if ($url === '' || ! preg_match('~^https?://~i', $url) || self::host($url) === null) {
            return null;
        }
        try {
            $post = $t->post;
            $utm = self::utmFor($url, self::companyHosts(), (string) $t->platform, 'social', $t->postId, self::brandTag($post ? $post->brand : null));

            return $utm ? self::withUtm($url, $utm) : $url;
        } catch (Throwable $e) {
            return $url;
        }
    }

    /** The same web address, give or take "www.", the scheme, a trailing slash and the host's case. */
    public static function sameAddress(string $a, string $b): bool
    {
        $norm = function (string $u): string {
            $u = trim($u);
            $host = self::host($u) ?? '';
            $rest = (string) preg_replace('~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', $u);
            $rest = (string) preg_replace('~/+(?=$|[?#])~', '', $rest);

            return $host . $rest;
        };

        return $norm($a) === $norm($b);
    }

    /**
     * The short link for the words shared into a Facebook group: channel
     * 'group', utm_source=facebook, utm_medium=group, utm_content = the group's
     * slug or id. One per share and address (save the share first, so it is
     * found again; an unsaved share gets a new link each time).
     */
    public static function forGroupShare(StudioGroupShare $s, string $url): StudioShortLink
    {
        $url = self::checkUrl($url);
        $group = $s->groupId ? StudioFbGroup::find($s->groupId) : null;
        $tag = $group ? (self::slugTag((string) $group->fbGroupId) ?: 'group-' . $group->id) : 'group';
        $postId = $s->postId ?: null;
        $post = $postId ? StudioPost::find($postId) : null;

        return self::link(
            $s->exists ? fn ($q) => $q->where('groupShareId', $s->id) : null,
            $url,
            [
                'usersId' => $s->usersId,
                'brandId' => $s->brandId ?: ($post ? $post->brandId : null),
                'postId' => $postId,
                'targetId' => $s->targetId ?: null,
                'groupShareId' => $s->exists ? $s->id : null,
                'channel' => 'group',
            ],
            self::utmFor($url, self::companyHosts(), 'facebook', 'group', $postId, $tag)
        );
    }

    /** The short link for words shared to the admin's own Facebook profile: channel 'profile', utm_medium=profile. */
    public static function forProfileShare(StudioProfileShare $s, string $url): StudioShortLink
    {
        $url = self::checkUrl($url);
        $postId = $s->postId ?: null;
        $post = $postId ? StudioPost::find($postId) : null;
        $brandId = $s->brandId ?: ($post ? $post->brandId : null);

        return self::link(
            $s->exists ? fn ($q) => $q->where('profileShareId', $s->id) : null,
            $url,
            [
                'usersId' => $s->usersId,
                'brandId' => $brandId,
                'postId' => $postId,
                'targetId' => $s->targetId ?: null,
                'profileShareId' => $s->exists ? $s->id : null,
                'channel' => 'profile',
            ],
            self::utmFor($url, self::companyHosts(), 'facebook', 'profile', $postId, self::brandTag($brandId ? StudioBrand::find($brandId) : null))
        );
    }

    /**
     * Where a share's link should go: the first company-website link in the
     * text (e.g. the post's caption), else the company's website; null when
     * there is neither.
     */
    public static function destination(string $text, ?StudioBrand $brand): ?string
    {
        $hosts = self::companyHosts();
        foreach (self::findUrls($text) as [$url]) {
            if (self::onHosts($url, $hosts)) {
                return $url;
            }
        }
        $site = $brand ? trim((string) $brand->website) : '';

        return $site !== '' && preg_match('~^https?://~i', $site) ? $site : null;
    }

    /** A new code: 7 letters/digits (62^7, about 3.5 trillion), not used yet. */
    public static function newCode(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        for ($try = 0; $try < 10; $try++) {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, $max)];
            }
            if (! StudioShortLink::where('code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('Could not find a free short link code. Try again.');
    }

    /**
     * Every http(s) address in the text as [url, byte offset]. Punctuation
     * that ends a sentence is not part of it ("see https://anee.io." → without
     * the dot); a closing bracket stays when the address opened one.
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function findUrls(string $text): array
    {
        if (! preg_match_all('~https?://[^\s<>"\'`{}|\\\\^\x{00A0}\x{2000}-\x{206F}\x{3000}-\x{303F}\x{2600}-\x{27BF}\x{FE00}-\x{FE0F}\x{1F000}-\x{1FAFF}]+~iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $out = [];
        foreach ($m[0] as [$url, $offset]) {
            while ($url !== '' && preg_match('~[.,;:!?*_)\]>»”’…]$~u', $url)) {
                $last = mb_substr($url, -1);
                if (($last === ')' && substr_count($url, '(') >= substr_count($url, ')'))
                    || ($last === ']' && substr_count($url, '[') >= substr_count($url, ']'))) {
                    break;
                }
                $url = mb_substr($url, 0, -1);
            }
            $host = parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $out[] = [$url, $offset];
            }
        }

        return $out;
    }

    /** The url with the UTM codes it does not have yet (a #fragment stays at the end). */
    public static function withUtm(string $url, array $utm): string
    {
        $hash = strpos($url, '#');
        $fragment = $hash === false ? '' : substr($url, $hash);
        $base = $hash === false ? $url : substr($url, 0, $hash);
        $have = [];
        parse_str((string) parse_url($base, PHP_URL_QUERY), $have);
        $have = array_change_key_case($have, CASE_LOWER);
        $add = array_filter(array_diff_key($utm, $have), fn ($v) => $v !== null && $v !== '');
        if ($add === []) {
            return $url;
        }
        $glue = ! str_contains($base, '?') ? '?' : (str_ends_with($base, '?') || str_ends_with($base, '&') ? '' : '&');

        return $base . $glue . http_build_query($add, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }

    /** Hosts of the companies' websites ("anee.io"), without "www.". */
    public static function companyHosts(): array
    {
        $hosts = [];
        foreach (StudioBrand::active()->whereNotNull('website')->pluck('website') as $site) {
            $host = self::host((string) $site);
            if ($host !== null && str_contains($host, '.')) {
                $hosts[$host] = true;
            }
        }

        return array_keys($hosts);
    }

    // ------------------------------------------------------------------
    // Clicks

    /**
     * One visit to a short link: logged with no raw IP (sha256 with the app
     * key), the country from Cloudflare's CF-IPCountry, the kind of device,
     * system and browser, and the referring site. Bots and link previews
     * (Facebook's crawler fetches every link when a post goes out) are logged
     * as bots and not counted; a person counts once a day per link (unique).
     */
    public static function record(StudioShortLink $link, Request $request): StudioLinkClick
    {
        $ua = mb_substr((string) $request->userAgent(), 0, 500);
        $client = self::client($ua);
        $bot = $client['bot'] || ! $request->isMethod('GET') || self::isPrefetch($request);
        $now = Carbon::now('Asia/Manila');
        $ipHash = hash('sha256', self::ip($request) . (string) config('app.key'));

        $unique = false;
        if (! $bot) {
            $unique = ! StudioLinkClick::where('linkId', $link->id)
                ->where('ipHash', $ipHash)
                ->where('isBot', false)
                ->where('clickedAt', '>=', $now->copy()->subDay())
                ->where(fn ($q) => $client['device'] === null ? $q->whereNull('device') : $q->where('device', $client['device']))
                ->where(fn ($q) => $client['os'] === null ? $q->whereNull('os') : $q->where('os', $client['os']))
                ->where(fn ($q) => $client['browser'] === null ? $q->whereNull('browser') : $q->where('browser', $client['browser']))
                ->exists();
        }

        $click = StudioLinkClick::create([
            'linkId' => $link->id,
            'clickedAt' => $now,
            'ipHash' => $ipHash,
            'country' => self::country($request),
            'device' => $client['device'],
            'os' => $client['os'],
            'browser' => $client['browser'],
            'referrerHost' => self::referrerHost($request),
            'isBot' => $bot,
            'isUnique' => $unique,
        ]);

        if (! $bot) {
            StudioShortLink::whereKey($link->id)->update([
                'clicks' => DB::raw('clicks + 1'),
                'uniqueClicks' => DB::raw($unique ? 'uniqueClicks + 1' : 'uniqueClicks'),
                'lastClickAt' => $now,
            ]);
        }

        return $click;
    }

    /**
     * What the user agent says: device (mobile|tablet|desktop), os, browser
     * (the in-app browsers of Facebook, Instagram, TikTok... by name) and
     * whether it is a bot (an empty agent is one too).
     *
     * @return array{bot: bool, device: ?string, os: ?string, browser: ?string}
     */
    public static function client(string $ua): array
    {
        $ua = trim($ua);
        $bot = $ua === '' || (bool) preg_match(self::BOT_PATTERN, $ua);

        $device = null;
        $os = null;
        $browser = null;
        if ($ua !== '') {
            $device = match (true) {
                (bool) preg_match('~ipad|tablet|kindle|silk/|playbook|nexus (7|9|10)|sm-t\d|tab\b~i', $ua),
                (bool) preg_match('~android~i', $ua) && ! preg_match('~mobi~i', $ua) => 'tablet',
                (bool) preg_match('~mobi|iphone|ipod|android|blackberry|bb10|opera mini|windows phone|iemobile|fban/fbios|instagram~i', $ua) => 'mobile',
                default => 'desktop',
            };
            $os = match (true) {
                (bool) preg_match('~windows phone~i', $ua) => 'Windows Phone',
                (bool) preg_match('~iphone|ipad|ipod|\bios\b~i', $ua) => 'iOS',
                (bool) preg_match('~android~i', $ua) => 'Android',
                (bool) preg_match('~cros~i', $ua) => 'ChromeOS',
                (bool) preg_match('~windows~i', $ua) => 'Windows',
                (bool) preg_match('~mac os x|macintosh~i', $ua) => 'macOS',
                (bool) preg_match('~linux|x11~i', $ua) => 'Linux',
                default => null,
            };
            $browser = match (true) {
                (bool) preg_match('~messengerforios|orca-android|fb_iab/messenger~i', $ua) => 'Messenger',
                (bool) preg_match('~fban|fbav|fb_iab|fbios~i', $ua) => 'Facebook app',
                (bool) preg_match('~instagram~i', $ua) => 'Instagram app',
                (bool) preg_match('~musical_ly|bytedancewebview|tiktok|trill_~i', $ua) => 'TikTok app',
                (bool) preg_match('~linkedinapp~i', $ua) => 'LinkedIn app',
                (bool) preg_match('~twitter for|twitterandroid~i', $ua) => 'X app',
                (bool) preg_match('~\bline/~i', $ua) => 'LINE app',
                (bool) preg_match('~edg(e|a|ios)?/~i', $ua) => 'Edge',
                (bool) preg_match('~opr/|opera~i', $ua) => 'Opera',
                (bool) preg_match('~samsungbrowser~i', $ua) => 'Samsung Internet',
                (bool) preg_match('~ucbrowser~i', $ua) => 'UC Browser',
                (bool) preg_match('~firefox|fxios~i', $ua) => 'Firefox',
                (bool) preg_match('~chrome|crios|chromium~i', $ua) => 'Chrome',
                (bool) preg_match('~safari~i', $ua) && preg_match('~version/~i', $ua) => 'Safari',
                default => null,
            };
        }

        return ['bot' => $bot, 'device' => $device, 'os' => $os, 'browser' => $browser];
    }

    // ------------------------------------------------------------------
    // Results

    /**
     * Link clicks for Studio > Results: the admin's own links, in the last
     * $days days, for one company and/or channel.
     */
    public static function report(int $userId, int $days, ?int $brandId = null, ?string $channel = null): array
    {
        $now = Carbon::now('Asia/Manila');
        $since = $now->copy()->subDays($days)->startOfDay();
        $out = [
            'days' => $days,
            'enabled' => self::enabled(),
            'utm' => self::utmOn(),
            'base' => self::base(),
            'totals' => ['clicks' => 0, 'unique' => 0, 'bots' => 0, 'links' => 0, 'posts' => 0],
            'byDay' => [],
            'byChannel' => [],
            'byDevice' => [],
            'byCountry' => [],
            'byReferrer' => [],
            'topPosts' => [],
            'topGroups' => [],
            'recent' => [],
        ];
        for ($d = $since->copy(); $d->lte($now); $d->addDay()) {
            $out['byDay'][$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('M j'), 'clicks' => 0, 'unique' => 0];
        }
        if (! self::installed()) {
            $out['byDay'] = array_values($out['byDay']);

            return $out;
        }

        $links = fn () => DB::table('studio_short_links as l')->where('l.usersId', $userId)->where('l.delete_status', 'active')
            ->when($brandId, fn ($q) => $q->where('l.brandId', $brandId))
            ->when($channel, fn ($q) => $q->where('l.channel', $channel));
        $clicks = fn () => $links()->join('studio_link_clicks as c', 'c.linkId', '=', 'l.id')->where('c.clickedAt', '>=', $since);
        $people = fn () => $clicks()->where('c.isBot', false);

        $t = $clicks()->selectRaw('SUM(CASE WHEN c.isBot = 0 THEN 1 ELSE 0 END) as clicks, SUM(CASE WHEN c.isBot = 0 AND c.isUnique = 1 THEN 1 ELSE 0 END) as uniq, SUM(CASE WHEN c.isBot = 1 THEN 1 ELSE 0 END) as bots')->first();
        $out['totals']['clicks'] = (int) ($t->clicks ?? 0);
        $out['totals']['unique'] = (int) ($t->uniq ?? 0);
        $out['totals']['bots'] = (int) ($t->bots ?? 0);
        $out['totals']['links'] = (int) $links()->where('l.created_at', '>=', $since)->count();
        $out['totals']['posts'] = (int) $links()->where('l.created_at', '>=', $since)->whereNotNull('l.postId')->distinct()->count('l.postId');

        foreach ($people()->selectRaw('DATE(c.clickedAt) as d, COUNT(*) as n, SUM(CASE WHEN c.isUnique = 1 THEN 1 ELSE 0 END) as u')->groupBy('d')->get() as $r) {
            $key = substr((string) $r->d, 0, 10);
            if (isset($out['byDay'][$key])) {
                $out['byDay'][$key]['clicks'] = (int) $r->n;
                $out['byDay'][$key]['unique'] = (int) $r->u;
            }
        }
        $out['byDay'] = array_values($out['byDay']);

        foreach ($people()->selectRaw('l.channel as k, COUNT(*) as n, SUM(CASE WHEN c.isUnique = 1 THEN 1 ELSE 0 END) as u')->groupBy('l.channel')->orderByDesc('n')->get() as $r) {
            [$label, $icon, $color] = self::CHANNELS[(string) $r->k] ?? [ucfirst((string) ($r->k ?: 'other')), 'bx-link', '#74788d'];
            $out['byChannel'][] = ['key' => (string) ($r->k ?: 'other'), 'label' => $label, 'icon' => $icon, 'color' => $color, 'clicks' => (int) $r->n, 'unique' => (int) $r->u];
        }
        foreach ($people()->selectRaw('c.device as k, COUNT(*) as n')->groupBy('c.device')->orderByDesc('n')->get() as $r) {
            $out['byDevice'][] = ['key' => (string) ($r->k ?: 'other'), 'label' => self::DEVICES[(string) $r->k] ?? 'Other', 'clicks' => (int) $r->n];
        }
        foreach ($people()->selectRaw('c.country as k, COUNT(*) as n')->whereNotNull('c.country')->groupBy('c.country')->orderByDesc('n')->limit(8)->get() as $r) {
            $out['byCountry'][] = ['key' => (string) $r->k, 'clicks' => (int) $r->n];
        }
        foreach ($people()->selectRaw('c.referrerHost as k, COUNT(*) as n')->whereNotNull('c.referrerHost')->groupBy('c.referrerHost')->orderByDesc('n')->limit(8)->get() as $r) {
            $out['byReferrer'][] = ['key' => (string) $r->k, 'clicks' => (int) $r->n];
        }

        // top posts: every link of the post (each platform, groups, profile)
        $top = $people()->whereNotNull('l.postId')->selectRaw('l.postId as k, COUNT(*) as n, SUM(CASE WHEN c.isUnique = 1 THEN 1 ELSE 0 END) as u')
            ->groupBy('l.postId')->orderByDesc('n')->limit(8)->get();
        if ($top->isNotEmpty()) {
            $posts = StudioPost::with(['brand', 'media'])->whereIn('id', $top->pluck('k')->all())->get()->keyBy('id');
            $channels = $people()->whereIn('l.postId', $top->pluck('k')->all())->selectRaw('l.postId as p, l.channel as ch, COUNT(*) as n')->groupBy('l.postId', 'l.channel')->get()->groupBy('p');
            foreach ($top as $r) {
                $p = $posts->get((int) $r->k);
                $out['topPosts'][] = [
                    'postId' => (int) $r->k,
                    'excerpt' => $p ? (Str::limit(preg_replace('/\s+/u', ' ', (string) $p->caption), 90) ?: '(no caption)') : '(post removed)',
                    'brand' => $p ? optional($p->brand)->name : null,
                    'thumb' => $p && $p->media ? $p->media->thumbUrl() : null,
                    'kind' => $p && $p->media ? $p->media->kind : null,
                    'clicks' => (int) $r->n,
                    'unique' => (int) $r->u,
                    'channels' => collect($channels->get($r->k, []))->sortByDesc('n')->map(fn ($c) => ['key' => (string) $c->ch, 'clicks' => (int) $c->n])->values()->all(),
                ];
            }
        }

        // top groups: the clicks on each group share's link, by group
        if (Schema::hasTable('studio_group_shares') && Schema::hasTable('studio_fb_groups')) {
            $groups = $people()->join('studio_group_shares as s', 's.id', '=', 'l.groupShareId')
                ->selectRaw('s.groupId as k, COUNT(*) as n, SUM(CASE WHEN c.isUnique = 1 THEN 1 ELSE 0 END) as u, COUNT(DISTINCT s.id) as shares')
                ->groupBy('s.groupId')->orderByDesc('n')->limit(8)->get();
            if ($groups->isNotEmpty()) {
                $named = StudioFbGroup::whereIn('id', $groups->pluck('k')->all())->get()->keyBy('id');
                foreach ($groups as $r) {
                    $g = $named->get((int) $r->k);
                    $out['topGroups'][] = [
                        'groupId' => (int) $r->k,
                        'name' => $g ? ($g->name ?: ($g->fbGroupId ?: 'Group ' . $g->id)) : 'Group removed',
                        'url' => $g ? $g->url : null,
                        'brandId' => $g ? $g->brandId : null,
                        'clicks' => (int) $r->n,
                        'unique' => (int) $r->u,
                        'shares' => (int) $r->shares,
                    ];
                }
            }
        }

        $recent = $people()->select('c.clickedAt', 'c.country', 'c.device', 'c.os', 'c.browser', 'c.referrerHost', 'c.isUnique', 'l.channel', 'l.postId', 'l.originalUrl', 'l.code')
            ->orderByDesc('c.clickedAt')->orderByDesc('c.id')->limit(25)->get();
        $excerpts = $recent->isEmpty() ? collect() : StudioPost::whereIn('id', $recent->pluck('postId')->filter()->unique()->all())->pluck('caption', 'id');
        foreach ($recent as $r) {
            $at = Carbon::parse($r->clickedAt, 'Asia/Manila');
            $out['recent'][] = [
                'at' => $at->format('M j, g:i A'),
                'ago' => $at->diffForHumans(),
                'channel' => (string) $r->channel,
                'channelLabel' => (self::CHANNELS[(string) $r->channel] ?? [ucfirst((string) $r->channel)])[0],
                'device' => self::DEVICES[(string) $r->device] ?? null,
                'os' => $r->os,
                'browser' => $r->browser,
                'country' => $r->country,
                'referrer' => $r->referrerHost,
                'unique' => (bool) $r->isUnique,
                'postId' => $r->postId ? (int) $r->postId : null,
                'post' => $r->postId && $excerpts->has($r->postId) ? Str::limit(preg_replace('/\s+/u', ' ', (string) $excerpts->get($r->postId)), 60) : null,
                'url' => (string) $r->originalUrl,
                'code' => (string) $r->code,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------

    /**
     * Finds the link ($scope narrows the search; null always makes a new one)
     * or makes it with a fresh code; a code taken in the meantime is retried.
     */
    private static function link(?callable $scope, string $url, array $fields, ?array $utm): StudioShortLink
    {
        $target = $utm ? self::withUtm($url, $utm) : $url;
        if ($scope) {
            $q = StudioShortLink::active()->where('originalUrl', $url);
            $scope($q);
            $found = $q->orderBy('id')->first();
            if ($found) {
                // the settings may have changed since (UTM codes switched off or on)
                if ($found->targetUrl !== $target || $found->utm != $utm) {
                    $found->forceFill(['targetUrl' => $target, 'utm' => $utm])->save();
                }

                return $found;
            }
        }
        for ($try = 0; $try < 5; $try++) {
            try {
                return StudioShortLink::create($fields + [
                    'code' => self::newCode(),
                    'originalUrl' => $url,
                    'targetUrl' => $target,
                    'utm' => $utm,
                    'clicks' => 0,
                    'uniqueClicks' => 0,
                    'delete_status' => 'active',
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // another link took the code between the check and the insert: draw again
            }
        }

        throw new RuntimeException('Could not make a short link. Try again.');
    }

    /** The UTM codes for a company-website link that has no utm_source yet; null otherwise (or when switched off). */
    private static function utmFor(string $url, array $hosts, string $source, string $medium, ?int $postId, ?string $content): ?array
    {
        if (! self::utmOn() || ! self::onHosts($url, $hosts)) {
            return null;
        }
        $query = [];
        parse_str((string) parse_url(explode('#', $url, 2)[0], PHP_URL_QUERY), $query);
        if (array_key_exists('utm_source', array_change_key_case($query, CASE_LOWER))) {
            return null;
        }

        return array_filter([
            'utm_source' => $source,
            'utm_medium' => $medium,
            'utm_campaign' => $postId ? 'studio-' . $postId : 'studio',
            'utm_content' => $content,
        ], fn ($v) => $v !== null && $v !== '');
    }

    private static function onHosts(string $url, array $hosts): bool
    {
        $host = self::host($url);
        if ($host === null) {
            return false;
        }
        foreach ($hosts as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }

        return false;
    }

    /** Hosts that serve /go: the short address and the app's own. */
    private static function ownHosts(): array
    {
        return array_values(array_filter(array_unique([self::host(self::base()), self::host((string) config('app.url'))])));
    }

    /** Our own /go link: on the short address or the app's, or (an older short address) a code we made. */
    private static function isShort(string $url, array $own): bool
    {
        $host = self::host($url);
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if ($host === null || $path !== '/go' || ! isset($query['c']) || ! is_string($query['c'])) {
            return false;
        }

        return in_array($host, $own, true)
            || (preg_match('/^[A-Za-z0-9]{' . self::CODE_LENGTH . '}$/', $query['c']) && StudioShortLink::where('code', $query['c'])->exists());
    }

    /** "https://www.Anee.io/x" → "anee.io". */
    private static function host(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
            $url = 'https://' . $url;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function brandTag(?StudioBrand $brand): ?string
    {
        if (! $brand) {
            return null;
        }

        return self::slugTag((string) $brand->brandKey) ?: (Str::slug((string) $brand->name) ?: null);
    }

    /** A group slug ("anee.farmers") or id kept as it is when it is URL-safe, else slugged. */
    private static function slugTag(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return preg_match('~^[A-Za-z0-9._-]{1,80}$~', $value) ? $value : (Str::slug($value) ?: null);
    }

    private static function checkUrl(string $url): string
    {
        $url = trim($url);
        if (! preg_match('~^https?://~i', $url) || self::host($url) === null) {
            throw new RuntimeException('A short link needs a full web address (https://...).');
        }

        return $url;
    }

    private static function ip(Request $request): string
    {
        $cf = trim((string) $request->header('CF-Connecting-IP'));

        return filter_var($cf, FILTER_VALIDATE_IP) ? $cf : (string) $request->ip();
    }

    private static function country(Request $request): ?string
    {
        $c = strtoupper(trim((string) $request->header('CF-IPCountry')));

        return preg_match('/^[A-Z]{2}$/', $c) && ! in_array($c, ['XX', 'T1'], true) ? $c : null;
    }

    private static function referrerHost(Request $request): ?string
    {
        $ref = (string) $request->headers->get('referer');
        if ($ref === '') {
            return null;
        }
        $host = parse_url($ref, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? mb_substr(strtolower($host), 0, 120) : null;
    }

    /** A browser loading the page ahead of a click (link prefetch) is not a click. */
    private static function isPrefetch(Request $request): bool
    {
        $purpose = strtolower((string) ($request->header('Sec-Purpose') ?: $request->header('Purpose') ?: $request->header('X-Moz')));

        return str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender');
    }
}
