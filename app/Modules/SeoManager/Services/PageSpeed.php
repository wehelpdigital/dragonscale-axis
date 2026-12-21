<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Support\GoogleAuth;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google PageSpeed Insights (v5) on a phone: Core Web Vitals from real Chrome users when Google
 * has them (the field data, 28 days), else the lab test's numbers, the performance score, and what
 * it says to fix first. Google wants to know who asks (without that it allows zero tests a day):
 *  - an API key (free, Settings has the steps), or
 *  - the Google service account DS AXIS has for Search Console anyway (2026-12-21; "key: required
 *    unless you provide an OAuth 2.0 token", scope openid): nothing to paste, only the API to turn
 *    on in its project. Tried when there is no key, and when the key is refused.
 *
 * What it says to fix comes in two shapes: since Lighthouse 13 (PageSpeed Insights: October 2025)
 * the "...-insight" audits with metricSavings; a few older ones (unused JavaScript and CSS) are
 * still "opportunities" with overallSavingsMs. Google plans to leave the real visitors' numbers out
 * of this API and keep them in the Chrome UX Report API: when an answer has none, that one is asked
 * with the same key (it works when the admin turned it on too; if not, the lab numbers do).
 */
final class PageSpeed
{
    const API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
    const CRUX = 'https://chromeuxreport.googleapis.com/v1/records:queryRecord';

    const LIBRARY = 'https://console.cloud.google.com/apis/library/pagespeedonline.googleapis.com';
    const LIBRARY_CRUX = 'https://console.cloud.google.com/apis/library/chromeuxreport.googleapis.com';
    const CREDENTIALS = 'https://console.cloud.google.com/apis/credentials';
    const SCOPE = 'openid';

    /** Google's thresholds: [good up to, poor from]. */
    const LIMITS = ['lcp' => [2500, 4000], 'inp' => [200, 500], 'cls' => [0.1, 0.25], 'tbt' => [200, 600]];

    /** What each finding asks for, in plain words (others keep Google's title). */
    const DO = [
        'image-delivery-insight' => 'Make the pictures lighter: WebP or AVIF, in the size they are shown at',
        'render-blocking-insight' => 'Do not let styles and scripts hold up the page: load them later or put the first ones in the page',
        'document-latency-insight' => 'Make the server answer faster: no redirects, a page cache, compression on',
        'cache-insight' => 'Let browsers keep pictures, styles and scripts longer (cache headers)',
        'font-display-insight' => 'Show the text before its font has loaded (font-display: swap)',
        'lcp-discovery-insight' => 'Load the main picture first: named in the HTML, not lazy, with fetchpriority="high"',
        'legacy-javascript-insight' => 'Do not send JavaScript made for browsers nobody uses any more',
        'duplicated-javascript-insight' => 'Remove JavaScript that is sent twice',
        'modern-http-insight' => 'Serve the files over HTTP/2 or HTTP/3',
        'dom-size-insight' => 'Make the page lighter: fewer elements on it',
        'cls-culprits-insight' => 'Keep the space of pictures, ads and fonts free before they load, so nothing jumps',
        'forced-reflow-insight' => 'Fix the scripts that make the browser lay the page out again and again',
        'network-dependency-tree-insight' => 'Shorten the chain of files that wait for each other',
        'viewport-insight' => 'Set the page width for phones (the viewport tag)',
        'unused-javascript' => 'Load less JavaScript: much of these files is not used on the page',
        'unused-css-rules' => 'Load less CSS: much of these files is not used on the page',
        'unminified-javascript' => 'Minify the JavaScript',
        'unminified-css' => 'Minify the CSS',
    ];

    private bool $askCrux = true;

    /** How it signs in, in the order tried: key, account. The one that works is kept for the rest. */
    private array $ways = [];

    /** Why each way was refused, the last time: ['key' => PageSpeedError, 'account' => PageSpeedError]. */
    public array $refused = [];

    /** @param ?array $account a service account key (GoogleAuth::credentials) */
    public function __construct(?string $key, private ?array $account = null)
    {
        if ($key) {
            $this->ways['key'] = fn () => ['X-Goog-Api-Key' => $key];
        }
        if ($account) {
            $this->ways['account'] = fn () => ['Authorization' => 'Bearer ' . GoogleAuth::token($account, self::SCOPE)];
        }
    }

    /** With what this admin has saved; null = neither a key nor a service account. */
    public static function for(SeoSetting $s): ?self
    {
        $account = GoogleAuth::credentials($s)[0];

        return $s->psiKey() || $account ? new self($s->psiKey(), $account) : null;
    }

    /** key | account: what the last answer came through. */
    public function way(): ?string
    {
        return array_key_first($this->ways);
    }

    // ------------------------------------------------------------------ asking Google

    /** One page. @return array what read() gives */
    public function test(string $url): array
    {
        $r = $this->tests([$url])[$url];
        if ($r instanceof PageSpeedError) {
            throw $r;
        }

        return $r;
    }

    /**
     * Several pages at the same time (each test takes Google 10 to 60 seconds). $again: what Google
     * itself failed at (its test does now and then: "Something went wrong") is asked once more.
     *
     * @return array<string, array|PageSpeedError> by address, in the order given
     */
    public function tests(array $urls, int $seconds = 0, bool $again = true): array
    {
        $urls = array_values(array_unique($urls));
        $first = null;
        foreach ($this->ways as $way => $sign) {
            try {
                $out = $this->ask($urls, $sign(), $seconds, $again);
            } catch (RuntimeException $e) {   // the service account could not sign in
                $out = array_fill_keys($urls, new PageSpeedError('account', 'The Google service account could not sign in.', null, mb_substr($e->getMessage(), 0, 200)));
            }
            $no = collect($out)->first(fn ($m) => $m instanceof PageSpeedError && $m->aboutKey());
            if (!$no || collect($out)->contains(fn ($m) => is_array($m))) {
                $this->ways = [$way => $sign];   // this one works: the other is not asked any more

                return $out;
            }
            $this->refused[$way] = $no;
            $first ??= $out;
        }

        return $first ?? array_fill_keys($urls, new PageSpeedError('key', 'There is no Google key and no service account in Settings.'));
    }

    /** One way of signing in. */
    private function ask(array $urls, array $headers, int $seconds, bool $again): array
    {
        $out = array_fill_keys($urls, null);
        for ($round = 0; $round < ($again ? 2 : 1); $round++) {
            $ask = array_values(array_filter($urls, fn ($u) => $out[$u] === null || ($out[$u] instanceof PageSpeedError && $out[$u]->kind === 'page')));
            if (!$ask) {
                break;
            }
            $res = Http::pool(fn (Pool $p) => array_map(fn ($i) => $p->as((string) $i)->withHeaders($headers)->acceptJson()
                ->timeout($seconds ?: (int) config('seo.speed.timeout', 90))
                ->get(self::API, ['url' => $ask[$i], 'strategy' => 'mobile', 'category' => 'performance']), array_keys($ask)));
            foreach ($ask as $i => $u) {
                $out[$u] = self::answer($res[(string) $i] ?? null);
            }
        }
        foreach ($out as $u => $m) {
            if (is_array($m) && $m['source'] === 'lab') {
                $out[$u] = $this->withVisitors($u, $m, $headers);
            }
        }

        return $out;
    }

    /** One answer: the numbers, or why there are none. */
    private static function answer($res): array|PageSpeedError
    {
        if (!$res instanceof Response) {
            // never its message: it can hold the whole request
            return $res instanceof ConnectionException && preg_match('/(operation|request) timed out/i', $res->getMessage())
                ? new PageSpeedError('slow', 'Google took too long to test this page.') : new PageSpeedError('down', 'Google could not be reached. Try again in a minute.');
        }
        if (!$res->successful()) {
            return self::why($res);
        }
        $m = self::read((array) $res->json());

        return $m['score'] === null && $m['lcp'] === null ? new PageSpeedError('page', 'Google could not test this page' . (($e = $res->json('lighthouseResult.runtimeError.message')) ? ': ' . mb_substr((string) $e, 0, 160) : '.')) : $m;
    }

    /** Google's refusals in words, with where to put it right. */
    public static function why(Response $res): PageSpeedError
    {
        $said = (string) $res->json('error.message');
        $info = collect((array) $res->json('error.details'))->first(fn ($d) => is_array($d) && !empty($d['reason'])) ?: [];
        $reason = (string) ($info['reason'] ?? '');
        $own = mb_substr(trim('HTTP ' . $res->status() . ($reason !== '' ? ' ' . $reason : '') . ($said !== '' ? ': ' . $said : '')), 0, 300);
        $project = preg_match('/^projects\/(\d+)$/', (string) ($info['metadata']['consumer'] ?? ''), $m) || preg_match('/project (\d{6,})/', $said, $m) ? '?project=' . $m[1] : '';

        if ($reason === 'API_KEY_INVALID' || stripos($said, 'API key not valid') !== false || stripos($said, 'API key expired') !== false) {
            return new PageSpeedError('key', 'Google does not know this key. Copy it again: Google Cloud > APIs & Services > Credentials > your key > Show key.', self::CREDENTIALS, $own);
        }
        if ($reason === 'CREDENTIALS_MISSING' || stripos($said, 'API keys are not supported by this API') !== false) {
            return new PageSpeedError('type', 'PageSpeed does not take this kind of key: it is tied to a service account. Make a new one and leave "Authenticate API calls through a service account" unticked.', self::CREDENTIALS, $own);
        }
        if ($reason === 'SERVICE_DISABLED' || stripos($said, 'has not been used in project') !== false || stripos($said, 'it is disabled') !== false) {
            return new PageSpeedError('off', 'The PageSpeed Insights API is not turned on in the Google Cloud project. Open that page, press Enable, wait two minutes and press Test.', self::LIBRARY . $project, $own);
        }
        if ($reason === 'API_KEY_SERVICE_BLOCKED') {
            return new PageSpeedError('limited', 'The key may only be used for other APIs. Open it in Credentials and add PageSpeed Insights API under "API restrictions". A change takes up to five minutes.', self::CREDENTIALS . $project, $own);
        }
        if (in_array($reason, ['API_KEY_HTTP_REFERRER_BLOCKED', 'API_KEY_IP_ADDRESS_BLOCKED', 'API_KEY_ANDROID_APP_BLOCKED', 'API_KEY_IOS_APP_BLOCKED'], true)) {
            return new PageSpeedError('limited', 'The key only works from certain websites, addresses or apps, and DS AXIS is not one of them. Open it in Credentials and choose None under "Application restrictions". A change takes up to five minutes.', self::CREDENTIALS . $project, $own);
        }
        if ($res->status() === 429 || $reason === 'RATE_LIMIT_EXCEEDED') {
            return new PageSpeedError('quota', 'Google\'s number of tests is used up for now. The next check tries again.', null, $own);
        }
        if ($res->status() === 403 || $res->status() === 401) {
            return new PageSpeedError('limited', 'Google refuses it.', self::CREDENTIALS . $project, $own);
        }

        return new PageSpeedError($res->status() >= 500 ? 'page' : 'down', 'Google could not test this page.', null, $own);
    }

    /** The real visitors' numbers of the page (else of the whole site) from the Chrome UX Report, over a lab answer. */
    private function withVisitors(string $url, array $m, array $headers): array
    {
        $p = parse_url($url);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        foreach (['page' => ['url' => $url], 'site' => ['origin' => $origin]] as $scope => $ask) {
            if (!$this->askCrux) {
                break;
            }
            try {
                $res = Http::withHeaders($headers)->acceptJson()->timeout(15)->post(self::CRUX, $ask + [
                    'formFactor' => 'PHONE', 'metrics' => ['largest_contentful_paint', 'interaction_to_next_paint', 'cumulative_layout_shift'],
                ]);
            } catch (ConnectionException) {
                break;
            }
            if ($res->status() === 404) {
                continue;   // not enough visitors on it
            }
            if (!$res->successful()) {
                $this->askCrux = false;   // not turned on for this key: the lab numbers do
                break;
            }
            $x = fn (string $k) => ($v = $res->json('record.metrics.' . $k . '.percentiles.p75')) !== null && is_numeric($v) ? (float) $v : null;
            [$lcp, $inp, $cls] = [$x('largest_contentful_paint'), $x('interaction_to_next_paint'), $x('cumulative_layout_shift')];
            if ($lcp === null && $inp === null && $cls === null) {
                continue;
            }
            $m = ['source' => 'field', 'scope' => $scope, 'lcp' => $lcp, 'inp' => $inp, 'cls' => $cls] + $m;
            $m['verdict'] = self::verdict($m);

            return $m;
        }

        return $m;
    }

    // ------------------------------------------------------------------ does it work?

    /**
     * Tries it on one page. A wrong or blocked key is refused at once (well under a second); a test
     * takes Google up to a minute, and a page must not wait for that (the server stops a request that
     * takes long, and the admin saw "Something went wrong"). So: no refusal in $seconds = Google let us
     * in ("pending"), and finish() gets the numbers after the answer.
     *
     * @return array what report() gives
     */
    public function check(string $url, int $seconds = 8): array
    {
        $r = $this->tests([$url], $seconds, false)[$url];
        $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
        if (is_array($r)) {
            return $this->report('It works: ' . $host . ' has a speed score of ' . ($r['score'] ?? '?') . ' of 100 on a phone' . ($r['source'] === 'field' ? ', with real visitors\' numbers' : '') . '.');
        }
        if ($r->kind === 'slow') {
            return $seconds > 30 ? $this->report('Google let us in. Its test of ' . $host . ' takes very long now: the next check shows the numbers.')
                : $this->report('Google let us in. It tests ' . $host . ' on a phone now: the score is here in about a minute.') + ['pending' => true];
        }
        if ($r->kind === 'page') {
            return $this->report('Google let us in, but could not test ' . $host . ' now. The next check tries again.');
        }

        return $this->report($r);
    }

    /** The rest of a pending check, after the page got its answer. */
    public static function finish(int $userId, string $url): void
    {
        $s = SeoSetting::for($userId);
        $psi = self::for($s);
        if (!$psi) {
            return;   // the key was removed meanwhile
        }
        $t = $psi->check($url, 90);
        self::remember($userId, $t);
    }

    /**
     * How it went, for Settings: ok with the way that worked, or every way that was tried with why
     * Google refused it.
     *
     * @return array{ok: bool, way: ?string, message: string, kind: ?string, tries: array<int, array{way: string, kind: string, message: string, link: ?string, said: ?string}>}
     */
    public function report(string|PageSpeedError $result): array
    {
        $tries = [];
        foreach ($this->refused as $way => $e) {
            $tries[] = ['way' => $way, 'kind' => $e->kind, 'message' => $e->getMessage(), 'link' => $e->link, 'said' => $e->said];
        }
        if (is_string($result)) {
            return ['ok' => true, 'way' => $this->way(), 'message' => $result, 'kind' => null, 'tries' => $tries];
        }
        if (!$tries) {
            $tries[] = ['way' => $this->way() ?: 'key', 'kind' => $result->kind, 'message' => $result->getMessage(), 'link' => $result->link, 'said' => $result->said];
        }

        return ['ok' => false, 'way' => null, 'message' => $result->getMessage(), 'kind' => $result->kind, 'tries' => $tries];
    }

    /** Keeps how it went last, for Settings (its test there, and each check). */
    public static function remember(int $userId, array $report): void
    {
        Cache::put('seo:psi:state:' . $userId, $report + ['at' => Carbon::now('Asia/Manila')->format('Y-m-d H:i')], Carbon::now()->addDays(120));
    }

    public static function forget(int $userId): void
    {
        Cache::forget('seo:psi:state:' . $userId);
    }

    /** Speed is tested: it worked last time, or there is a key that was not tried yet. */
    public static function works(SeoSetting $s): bool
    {
        $last = Cache::get('seo:psi:state:' . $s->usersId);

        return is_array($last) ? !empty($last['ok']) : (bool) $s->psiKey();
    }

    public static function state(SeoSetting $s): array
    {
        $account = GoogleAuth::credentials($s)[0];
        $last = $account || $s->psiKey() ? Cache::get('seo:psi:state:' . $s->usersId) : null;
        $last = is_array($last) && isset($last['tries']) ? $last : null;   // else kept by an older release
        if (!empty($last['pending']) && ($last['at'] ?? '') < Carbon::now('Asia/Manila')->subMinutes(5)->format('Y-m-d H:i')) {
            $last = ['pending' => false, 'message' => 'Google let us in. The next check shows the numbers.'] + $last;   // the rest of the test never came back
        }
        $in = !empty($account['project_id']) && preg_match('/^[a-z0-9:.\-]{4,80}$/', (string) $account['project_id']) ? '?project=' . $account['project_id'] : '';

        return [
            'own' => (bool) $s->psiKey(),
            'account' => $account ? ['email' => $account['client_email'], 'project' => $account['project_id'] ?? null] : null,
            'last' => $last,
            'links' => ['library' => self::LIBRARY . $in, 'visitors' => self::LIBRARY_CRUX . $in, 'credentials' => self::CREDENTIALS . $in],
        ];
    }

    // ------------------------------------------------------------------ reading an answer

    /**
     * The numbers of one PageSpeed answer.
     *
     * @return array{score: ?int, source: string, scope: string, lcp: ?float, inp: ?float, cls: ?float, tbt: ?float, verdict: string, fixes: string[]}
     */
    public static function read(array $j): array
    {
        $field = $j['loadingExperience']['metrics'] ?? [];
        $audits = $j['lighthouseResult']['audits'] ?? [];
        $score = $j['lighthouseResult']['categories']['performance']['score'] ?? null;

        $fLcp = $field['LARGEST_CONTENTFUL_PAINT_MS']['percentile'] ?? null;
        $fInp = $field['INTERACTION_TO_NEXT_PAINT']['percentile'] ?? null;
        $fCls = $field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] ?? null;
        $hasField = $fLcp !== null || $fInp !== null || $fCls !== null;

        $out = [
            'score' => $score !== null ? (int) round((float) $score * 100) : null,
            'source' => $hasField ? 'field' : 'lab',
            'scope' => $hasField && !empty($j['loadingExperience']['origin_fallback']) ? 'site' : 'page',
            'lcp' => $hasField ? ($fLcp !== null ? (float) $fLcp : null) : self::num($audits['largest-contentful-paint']['numericValue'] ?? null),
            'inp' => $hasField && $fInp !== null ? (float) $fInp : null,
            'cls' => $hasField ? ($fCls !== null ? round((float) $fCls / 100, 3) : null) : self::num($audits['cumulative-layout-shift']['numericValue'] ?? null, 3),
            'tbt' => self::num($audits['total-blocking-time']['numericValue'] ?? null),
            'fixes' => self::fixes($audits),
        ];
        $out['verdict'] = self::verdict($out);

        return $out;
    }

    /** What to fix, the biggest saving first: "Make the pictures lighter (saves about 1.2 s, 840 KB): /img/hero.jpg". */
    private static function fixes(array $audits): array
    {
        $found = [];
        foreach ($audits as $id => $a) {
            if (!is_array($a)) {
                continue;
            }
            $d = is_array($a['details'] ?? null) ? $a['details'] : [];
            $savings = array_filter((array) ($a['metricSavings'] ?? []), 'is_numeric');
            $cls = (float) ($savings['CLS'] ?? 0);
            unset($savings['CLS']);
            $ms = max(0.0, (float) ($d['overallSavingsMs'] ?? 0), ...array_map('floatval', array_values($savings)));
            $bytes = max((float) ($d['overallSavingsBytes'] ?? 0), (float) ($d['debugData']['wastedBytes'] ?? 0));
            $failed = isset($a['score']) && is_numeric($a['score']) && $a['score'] < 0.9;
            $known = self::DO[$id] ?? null;
            if (($d['type'] ?? '') === 'opportunity') {
                $take = $ms >= 300 || ($failed && $bytes >= 50000);
            } else {
                // an insight: it failed, and it is one we know or it saves something
                $take = $failed && str_ends_with((string) $id, '-insight') && ($known || $ms >= 50 || $bytes >= 20000);
            }
            if (!$take || (!$known && empty($a['title']))) {
                continue;
            }
            $save = array_filter([$ms >= 50 ? max(0.1, round($ms / 1000, 1)) . ' s' : null, $bytes >= 20000 ? number_format(round($bytes / 1024)) . ' KB' : null]);
            $files = self::files($d);
            $found[] = [$ms + $cls * 5000, $bytes, ($known ?: rtrim((string) $a['title'], '.')) . ($save ? ' (saves about ' . implode(', ', $save) . ')' : '') . ($files ? ': ' . implode(', ', $files) : '')];
        }
        usort($found, fn ($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        return array_slice(array_column($found, 2), 0, 5);
    }

    /** The two files that matter most in a finding, short. */
    private static function files(array $details): array
    {
        $rows = array_filter((array) ($details['items'] ?? []), fn ($r) => is_array($r) && is_string($r['url'] ?? null) && preg_match('#^https?://#i', $r['url']));
        usort($rows, fn ($a, $b) => (float) ($b['wastedBytes'] ?? 0) <=> (float) ($a['wastedBytes'] ?? 0));
        $out = array_map(function ($r) {
            $path = (string) parse_url($r['url'], PHP_URL_PATH);

            return mb_strlen($path) > 70 ? '…' . mb_substr($path, -69) : $path;
        }, $rows);

        return array_slice(array_values(array_unique(array_filter($out, fn ($p) => $p !== '' && $p !== '/'))), 0, 2);
    }

    /** good | needs_work | poor: the worst of the metrics measured. */
    public static function verdict(array $m): string
    {
        $worst = 'good';
        foreach (['lcp', 'inp', 'cls', 'tbt'] as $k) {
            if ($k === 'tbt' && $m['source'] === 'field') {
                continue;   // a lab number: only when there is no field data
            }
            $v = $m[$k] ?? null;
            if ($v === null) {
                continue;
            }
            [$good, $poor] = self::LIMITS[$k];
            if ($v >= $poor) {
                return 'poor';
            }
            if ($v > $good) {
                $worst = 'needs_work';
            }
        }
        if ($worst === 'good' && $m['source'] === 'lab' && $m['score'] !== null && $m['score'] < 50) {
            $worst = 'needs_work';
        }

        return $worst;
    }

    /** "LCP 3.1 s, INP 240 ms, CLS 0.12" */
    public static function describe(array $m): string
    {
        return implode(', ', array_filter([
            ($m['lcp'] ?? null) !== null ? 'loads its main content in ' . round($m['lcp'] / 1000, 1) . ' s (LCP; good is under 2.5 s)' : null,
            ($m['inp'] ?? null) !== null ? 'answers a tap in ' . (int) $m['inp'] . ' ms (INP; good is under 200 ms)' : null,
            ($m['cls'] ?? null) !== null ? 'moves around by ' . $m['cls'] . ' while loading (CLS; good is under 0.1)' : null,
            ($m['source'] ?? '') === 'lab' && ($m['tbt'] ?? null) !== null ? 'is blocked for ' . (int) $m['tbt'] . ' ms by scripts (good is under 200 ms)' : null,
            ($m['score'] ?? null) !== null ? 'phone speed score ' . $m['score'] . '/100' : null,
        ]));
    }

    /** Whose numbers they are: "real visitors, last 28 days". */
    public static function whose(array $m): string
    {
        return ($m['source'] ?? '') !== 'field' ? 'Google\'s test; not enough real visitors for their numbers'
            : (($m['scope'] ?? 'page') === 'site' ? 'real visitors of the whole site, last 28 days' : 'real visitors, last 28 days');
    }

    private static function num($v, int $dec = 0): ?float
    {
        return is_numeric($v) ? round((float) $v, $dec) : null;
    }
}
