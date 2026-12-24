<?php

namespace App\Modules\SeoManager\Services\SiteTags;

use App\Http\Controllers\aniSensoAdmin\AnisystemLandingController;
use App\Models\AsSiteSetting;
use Illuminate\Support\Facades\Http;

/**
 * anee.io's tags (2026-12-24, the owner: "the setting should be in the seo manager settings in the mother app for the
 * analytics and others like search console"). On the shelf both apps share (as_site_settings):
 *
 *   site.tags         the Google Analytics switch, the container, the GA4 id and the search engines' codes;
 *                     anee's App\Support\SiteTags reads it on every page
 *   landing.tracking  the Meta Pixel and the Google Ads ids (anee's AdTags, MetaAds), which AniSystem > Landing page
 *                     used to edit
 *
 * Until site.tags is saved once, anee.io uses the values built into its code, BUILT_IN here, so the boxes show those.
 * Secrets stay in anee.io's server environment (the Measurement Protocol secret, Meta's Conversions API token): its
 * /deploy-check says whether they are set, never what they are.
 */
final class AneeTags extends SiteTagStore
{
    public const KEY = 'site.tags';

    /** What anee.io's code uses until site.tags is saved (config services.analytics, partials.site-verification). */
    public const BUILT_IN = [
        'analytics' => true,
        'container' => 'GTM-NSBBVB84',
        'measurement' => 'G-373SEEW76Y',
        'verify' => ['google' => '', 'bing' => '', 'yandex' => '', 'pinterest' => '', 'facebook' => 'x56ropjnzahu3j2kt9usfjx9s9l3vu', 'other' => ''],
    ];

    /** box => [label, the meta name, where to find the code] */
    public const VERIFY = [
        'google' => ['Google Search Console', 'google-site-verification', 'HTML tag method: paste the code, or the whole meta tag.'],
        'bing' => ['Bing Webmaster Tools', 'msvalidate.01', 'The msvalidate.01 code, or the whole meta tag. Bing can also bring the site in from Search Console, with no code.'],
        'yandex' => ['Yandex Webmaster', 'yandex-verification', 'The yandex-verification code, or the whole meta tag.'],
        'pinterest' => ['Pinterest', 'p:domain_verify', 'Claim your website: the p:domain_verify code, or the whole meta tag.'],
        'facebook' => ['Meta domain verification', 'facebook-domain-verification', 'Meta Business Suite > Brand safety > Domains: the code, or the whole meta tag.'],
    ];

    /** Names an "other" tag may never carry (anee's SiteTags::NOT_OTHER leaves them out too): a robots noindex would take the site out of Google. */
    public const NOT_OTHER = '~^(robots|[a-z]*bot|slurp|viewport|referrer|description|keywords|author|title|theme-color|color-scheme|format-detection|csrf-token|og:.*|twitter:.*|fb:.*|article:.*)$~i';

    private function stored(): ?array
    {
        $s = json_decode((string) AsSiteSetting::get(self::KEY, ''), true);

        return is_array($s) ? $s : null;
    }

    /** What anee.io uses now: the saved values, or its built in ones. */
    private function tags(): array
    {
        $s = $this->stored() ?? self::BUILT_IN;

        return [
            'analytics' => !array_key_exists('analytics', $s) || filter_var($s['analytics'], FILTER_VALIDATE_BOOLEAN),
            'container' => (string) ($s['container'] ?? ''),
            'measurement' => (string) ($s['measurement'] ?? ''),
            'verify' => array_map('strval', array_replace(array_fill_keys(['google', 'bing', 'yandex', 'pinterest', 'facebook', 'other'], ''), array_intersect_key((array) ($s['verify'] ?? []), self::BUILT_IN['verify']))),
        ];
    }

    private function tracking(): array
    {
        $t = json_decode((string) AsSiteSetting::get(AnisystemLandingController::TRACKING_KEY, ''), true);

        return array_map('strval', array_replace(array_fill_keys(array_keys(AnisystemLandingController::TRACKING), ''), array_intersect_key(is_array($t) ? $t : [], AnisystemLandingController::TRACKING)));
    }

    public function groups(): array
    {
        $t = $this->tags();
        $ads = $this->tracking();
        $gsc = (string) $this->site->gscProperty;
        $domain = str_starts_with($gsc, 'sc-domain:');

        $verify = [];
        foreach (self::VERIFY as $box => [$label, $name, $help]) {
            if ($box === 'google' && $domain) {
                $help = 'anee.io\'s Search Console is a Domain property (' . $gsc . '), which Google proves with a DNS record, so it needs no code here. Paste a code only for a URL prefix property: ' . $help;
            }
            $verify[] = self::field('verify.' . $box, $label, 'text', $help . ' Several codes can be separated by commas.', $t['verify'][$box]);
        }
        $verify[] = self::field('verify.other', 'Other verification tags', 'code', 'Any other <meta name="..." content="..."> ownership tag, one per line. Only the name and the code are kept. Tags that change how pages are indexed or shared (robots, description, og:...) are refused.', $t['verify']['other'], '<meta name="..." content="...">');

        return [
            ['key' => 'analytics', 'title' => 'Google Analytics', 'icon' => 'bx-line-chart', 'fields' => [
                self::field('analytics', 'Load Google Analytics', 'switch', 'Off: no tag loads on any page, and the server tells Google Analytics nothing. The verification codes stay.', $t['analytics']),
                self::field('container', 'Google tag or Tag Manager ID', 'text', 'Loads on every public page and sends the page views, scrolls, clicks and form starts by itself (GTM-... or GT-...). Leave it empty to load the GA4 ID below by itself instead.', $t['container'], 'GTM-XXXXXXX'),
                self::field('measurement', 'GA4 measurement ID', 'text', 'GA4 > Admin > Data streams > the web stream (G-...). Signups, confirmed accounts, orders and purchases are sent to it from the server, so it must be the property the tag above sends to.', $t['measurement'], 'G-XXXXXXXXXX'),
            ]],
            ['key' => 'ads', 'title' => 'Ads', 'icon' => 'bx-target-lock', 'fields' => [
                self::field('metaPixel', 'Meta Pixel ID', 'text', 'Facebook and Instagram ads: Events Manager > Data sources > your dataset > its ID. It runs on every public page, never inside the app. For purchases the server also needs the Conversions API token, which is set on anee.io\'s server, never here.', $ads['metaPixel'], '123456789012345'),
                self::field('googleAdsSendTo', 'Google Ads conversion', 'text', 'Optional: the "send to" of a sign up conversion action. It is reported when the email is confirmed.', $ads['googleAdsSendTo'], 'AW-1234567890/AbCdEfGh'),
                self::field('googleTag', 'Extra Google tag on the signup pages', 'text', 'Only for a Google Ads tag (AW-...), loaded on the landing page, the signup form and the page after it. Never the GA4 ID: those pages would count twice.', $ads['googleTag'], 'AW-1234567890'),
            ]],
            ['key' => 'verification', 'title' => 'Search verification', 'icon' => 'bx-badge-check', 'fields' => $verify],
        ];
    }

    public function about(): array
    {
        $saved = $this->stored() !== null;

        return [
            $saved
                ? ['kind' => 'ok', 'text' => 'Kept here. anee.io reads them on every page, so a change shows at once.']
                : ['kind' => 'info', 'text' => 'Not saved here yet: anee.io uses the values built into its code, shown below. Once you save, it uses these.'],
            ['kind' => 'info', 'text' => 'Two secrets stay on anee.io\'s server, never here: the GA4 Measurement Protocol secret (ANALYTICS_API_SECRET) and Meta\'s Conversions API token (META_CAPI_TOKEN). Check the live site says whether they are set.'],
        ];
    }

    public function save(array $in): array
    {
        $notes = [];
        // the page sends flat keys ("verify.google"); a nested array works too
        $get = fn (string $k, $default = '') => array_key_exists($k, $in) ? $in[$k] : data_get($in, $k, $default);
        $text = fn (string $k, int $max = 300) => mb_substr(trim((string) (is_scalar($get($k)) ? $get($k) : '')), 0, $max);

        // the Google tag: also found inside a pasted snippet
        $container = strtoupper($text('container', 4000));
        if ($container !== '') {
            if (!preg_match('~\b(GTM|GT)-[A-Z0-9]{4,12}\b~', $container, $m)) {
                throw new SiteTagError('The Google tag or Tag Manager ID looks like GTM-XXXXXXX or GT-XXXXXXX. Nothing was saved.');
            }
            $container = $m[0];
        }
        $measurement = strtoupper($text('measurement', 4000));
        if ($measurement !== '') {
            if (!preg_match('~\bG-[A-Z0-9]{4,20}\b~', $measurement, $m)) {
                throw new SiteTagError('The GA4 measurement ID looks like G-XXXXXXXXXX (GA4 > Admin > Data streams). Nothing was saved.');
            }
            $measurement = $m[0];
        }
        $on = filter_var($get('analytics', true), FILTER_VALIDATE_BOOLEAN);
        if ($on && $container === '' && $measurement === '') {
            $notes[] = 'No Google ID is set, so no Google Analytics tag loads.';
        } elseif ($on && $measurement === '') {
            $notes[] = 'Without the GA4 measurement ID, signups and purchases are not sent to Google Analytics from the server.';
        }

        // the ads' ids, under landing.tracking as before
        $ads = [];
        $pixel = $text('metaPixel', 4000);
        if (preg_match('~fbq\(\s*["\']init["\']\s*,\s*["\'](\d{5,20})~', $pixel, $m)) {
            $pixel = $m[1];
        }
        $raw = ['metaPixel' => $pixel, 'googleTag' => strtoupper($text('googleTag')), 'googleAdsSendTo' => $text('googleAdsSendTo')];
        foreach (AnisystemLandingController::TRACKING as $k => [$re, $say]) {
            $v = $raw[$k] ?? '';
            if ($v !== '' && !preg_match($re, $v)) {
                throw new SiteTagError($say . ' Nothing was saved.');
            }
            $ads[$k] = $v;
        }
        if ($ads['googleTag'] !== '' && $ads['googleTag'] === $measurement) {
            throw new SiteTagError('The extra Google tag is the GA4 measurement ID, which loads on every page already: the signup pages would count twice. Leave it empty, or use a Google Ads tag (AW-...). Nothing was saved.');
        }

        // the search engines' codes
        $verify = [];
        foreach (self::VERIFY as $box => [$label]) {
            $codes = self::codes($text('verify.' . $box, 4000));
            $bad = array_values(array_filter($codes, fn ($c) => !self::isCode($c)));
            if ($bad) {
                throw new SiteTagError($label . ': "' . mb_substr($bad[0], 0, 60) . '" is not a verification code. Paste the code from content="...", or the whole meta tag. Nothing was saved.');
            }
            $verify[$box] = implode(', ', $codes);
        }
        $other = $text('verify.other', 8000);
        $kept = [];
        if ($other !== '') {
            preg_match_all('~<meta\b[^>]*>~i', $other, $tags);
            if (!$tags[0]) {
                throw new SiteTagError('Other verification tags: paste whole meta tags, like <meta name="..." content="...">. Nothing was saved.');
            }
            foreach ($tags[0] as $tag) {
                preg_match_all('~\b(name|property|content)\s*=\s*(["\'])(.*?)\2~is', $tag, $m, PREG_SET_ORDER);
                $a = [];
                foreach ($m as $x) {
                    $a[strtolower($x[1])] = trim(html_entity_decode($x[3], ENT_QUOTES));
                }
                $attr = isset($a['name']) ? 'name' : (isset($a['property']) ? 'property' : null);
                if ($attr === null || ($a['content'] ?? '') === '' || strlen($a['content']) > 300 || !preg_match('~^[A-Za-z0-9_.:\-]{1,60}$~', $a[$attr])) {
                    throw new SiteTagError('Other verification tags: "' . mb_substr($tag, 0, 80) . '" needs a name and a content. Nothing was saved.');
                }
                if (preg_match(self::NOT_OTHER, $a[$attr])) {
                    throw new SiteTagError('Other verification tags: a "' . $a[$attr] . '" tag changes how the pages are indexed or shared, and the pages set it themselves. Take it out. Nothing was saved.');
                }
                $kept[] = '<meta ' . $attr . '="' . e($a[$attr]) . '" content="' . e($a['content']) . '">';
            }
        }
        $verify['other'] = implode("\n", array_unique($kept));

        AsSiteSetting::put(self::KEY, json_encode(['analytics' => $on, 'container' => $container, 'measurement' => $measurement, 'verify' => $verify], JSON_UNESCAPED_SLASHES));
        if (array_filter($ads) === []) {
            AsSiteSetting::query()->where('key', AnisystemLandingController::TRACKING_KEY)->delete();
        } else {
            AsSiteSetting::put(AnisystemLandingController::TRACKING_KEY, json_encode($ads, JSON_UNESCAPED_SLASHES));
        }

        return $notes;
    }

    public function expected(): array
    {
        $t = $this->tags();
        $ads = $this->tracking();
        $out = [];
        if ($t['analytics'] && $t['container'] !== '') {
            $out[] = ['Google tag ' . $t['container'], 'text', $t['container']];
        } elseif ($t['analytics'] && $t['measurement'] !== '') {
            $out[] = ['GA4 tag ' . $t['measurement'], 'text', $t['measurement']];
        }
        if ($ads['metaPixel'] !== '') {
            $out[] = ['Meta Pixel ' . $ads['metaPixel'], 'text', $ads['metaPixel']];
        }
        foreach (self::VERIFY as $box => [$label, $name]) {
            foreach (self::codes($t['verify'][$box]) as $code) {
                $out[] = [$label . ' code', 'meta', $name, $code];
            }
        }
        if (preg_match_all('~<meta (name|property)="([^"]+)" content="([^"]*)">~', $t['verify']['other'], $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = ['Tag ' . html_entity_decode($x[2]), 'meta', html_entity_decode($x[2]), html_entity_decode($x[3])];
            }
        }

        return $out;
    }

    /** anee.io's /deploy-check: where it takes the ids from, and whether the server's secrets are set. */
    public function liveExtra(): array
    {
        try {
            $d = Http::timeout(15)->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent'), 'Accept' => 'application/json'])
                ->get(rtrim($this->site->url, '/') . '/deploy-check')->json();
        } catch (\Throwable $e) {
            $d = null;
        }
        if (!is_array($d) || !is_array($d['analytics'] ?? null)) {
            return [['label' => 'anee.io\'s own report', 'state' => 'info', 'detail' => 'It did not answer, so the server\'s secrets could not be checked.']];
        }
        $a = $d['analytics'];
        $saved = $this->stored() !== null;
        $from = $a['from'] ?? null;
        $out = [];
        if ($from === null) {
            $out[] = ['label' => 'Where anee.io takes these from', 'state' => 'missing', 'detail' => 'anee.io is not updated yet, so it still uses the values built into its code.'];
        } elseif ($from === 'mother') {
            $out[] = ['label' => 'Where anee.io takes these from', 'state' => 'ok', 'detail' => 'From here, SEO Manager.'];
        } else {
            $out[] = ['label' => 'Where anee.io takes these from', 'state' => $saved ? 'missing' : 'info', 'detail' => $saved ? 'It still uses its built in values. Check again in a minute.' : 'Its built in values, until you save here.'];
        }
        $out[] = !empty($a['serverEvents'])
            ? ['label' => 'Signups and purchases sent to GA4 from the server', 'state' => 'ok', 'detail' => 'The Measurement Protocol secret is set on anee.io\'s server.']
            : ['label' => 'Signups and purchases sent to GA4 from the server', 'state' => 'missing', 'detail' => 'ANALYTICS_API_SECRET is not set on anee.io\'s server (Laravel Cloud > Environment).'];
        if ($this->tracking()['metaPixel'] !== '' && is_array($d['meta'] ?? null)) {
            $out[] = !empty($d['meta']['serverEvents'])
                ? ['label' => 'Purchases sent to Meta from the server', 'state' => 'ok', 'detail' => 'The Conversions API token is set on anee.io\'s server' . (!empty($d['meta']['testMode']) ? ', in test mode (META_TEST_EVENT_CODE): the events go to Test events, not to the ads.' : '.')]
                : ['label' => 'Purchases sent to Meta from the server', 'state' => 'missing', 'detail' => 'META_CAPI_TOKEN is not set on anee.io\'s server, so Meta only sees what the browser sends.'];
        }

        return $out;
    }
}
