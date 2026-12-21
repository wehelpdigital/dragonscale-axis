<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\PageSpeed;
use App\Modules\SeoManager\Services\PageSpeedError;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Speed on phones: Google PageSpeed Insights as it answers since Lighthouse 13 (the "-insight"
 * findings), the real visitors' numbers from the Chrome UX Report when an answer has none, what
 * Google says about a key that does not work, and the key's place in Settings and the action plan.
 */
class PageSpeedTest extends SeoTestCase
{
    private const KEY = 'AIzaSyTestKey0123456789abcdefghijklmnopq';
    private const BASE = 'https://beachguide.example';

    /** An answer of today's PageSpeed Insights: insight findings, and unused JavaScript as an "opportunity". */
    private static function answer(float $score = 0.41, array $over = []): array
    {
        return array_replace_recursive([
            'loadingExperience' => ['initial_url' => self::BASE . '/'],
            'lighthouseResult' => ['lighthouseVersion' => '13.0.1', 'categories' => ['performance' => ['score' => $score]], 'audits' => [
                'largest-contentful-paint' => ['score' => 0.1, 'numericValue' => 5230.4], 'cumulative-layout-shift' => ['score' => 0.9, 'numericValue' => 0.0812], 'total-blocking-time' => ['score' => 0.4, 'numericValue' => 412.7],
                'image-delivery-insight' => ['title' => 'Improve image delivery', 'score' => 0, 'scoreDisplayMode' => 'metricSavings', 'metricSavings' => ['FCP' => 0, 'LCP' => 1850], 'displayValue' => 'Est savings of 840 KiB',
                    'details' => ['type' => 'table', 'debugData' => ['type' => 'debugdata', 'wastedBytes' => 860160], 'items' => [
                        ['url' => self::BASE . '/img/small.png', 'totalBytes' => 90000, 'wastedBytes' => 60000], ['url' => self::BASE . '/img/hero.jpg?v=2', 'totalBytes' => 900000, 'wastedBytes' => 700000], ['url' => 'data:image/png;base64,xx', 'wastedBytes' => 9],
                    ]]],
                'render-blocking-insight' => ['title' => 'Render blocking requests', 'score' => 0, 'metricSavings' => ['FCP' => 620, 'LCP' => 600], 'details' => ['type' => 'table', 'items' => [['url' => self::BASE . '/css/app.css', 'wastedMs' => 600]]]],
                'cls-culprits-insight' => ['title' => 'Layout shift culprits', 'score' => 0, 'metricSavings' => ['CLS' => 0.05], 'details' => ['type' => 'list', 'items' => []]],
                'cache-insight' => ['title' => 'Use efficient cache lifetimes', 'score' => 1, 'metricSavings' => ['LCP' => 900], 'details' => ['type' => 'table', 'items' => []]],
                'lcp-breakdown-insight' => ['title' => 'LCP breakdown', 'score' => null, 'scoreDisplayMode' => 'informative', 'metricSavings' => ['LCP' => 0], 'details' => ['type' => 'list', 'items' => []]],
                'font-display-insight' => ['title' => 'Font display', 'score' => null, 'scoreDisplayMode' => 'notApplicable'],
                'unused-javascript' => ['title' => 'Reduce unused JavaScript', 'score' => 0, 'metricSavings' => ['FCP' => 0, 'LCP' => 450], 'details' => ['type' => 'opportunity', 'overallSavingsMs' => 450, 'overallSavingsBytes' => 122880,
                    'items' => [['url' => self::BASE . '/js/vendor.js', 'wastedBytes' => 122880]]]],
                'network-requests' => ['title' => 'Network Requests', 'score' => 1, 'details' => ['type' => 'table', 'items' => [['url' => self::BASE . '/']]]],
            ]],
        ], $over);
    }

    private static function refused(int $status, string $reason, string $message, array $meta = []): array
    {
        return ['error' => ['code' => $status, 'message' => $message, 'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason, 'domain' => 'googleapis.com', 'metadata' => $meta + ['service' => 'pagespeedonline.googleapis.com']]]]];
    }

    public function test_what_to_fix_is_read_from_todays_answers(): void
    {
        $m = PageSpeed::read(self::answer());
        $this->assertSame([41, 'lab', 5230.0, 0.081, 413.0, 'poor'], [$m['score'], $m['source'], $m['lcp'], $m['cls'], $m['tbt'], $m['verdict']]);
        $this->assertSame([
            'Make the pictures lighter: WebP or AVIF, in the size they are shown at (saves about 1.9 s, 840 KB): /img/hero.jpg, /img/small.png',
            'Do not let styles and scripts hold up the page: load them later or put the first ones in the page (saves about 0.6 s): /css/app.css',
            'Load less JavaScript: much of these files is not used on the page (saves about 0.5 s, 120 KB): /js/vendor.js',
            'Keep the space of pictures, ads and fonts free before they load, so nothing jumps',
        ], $m['fixes'], 'the biggest saving first; what passed or does not apply is left out');

        // Google gave the whole site's numbers, because the page has too few visitors
        $site = PageSpeed::read(self::answer(0.41, ['loadingExperience' => ['origin_fallback' => true, 'metrics' => ['LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 2100]]]]));
        $this->assertSame(['field', 'site', 'good'], [$site['source'], $site['scope'], $site['verdict']]);
        $this->assertSame('real visitors of the whole site, last 28 days', PageSpeed::whose($site));
    }

    public function test_real_visitors_numbers_come_from_the_chrome_ux_report_when_the_answer_has_none(): void
    {
        $asked = [];
        $crux = ['on' => true];
        Http::fake([
            'www.googleapis.com/pagespeedonline/*' => function ($r) {
                $this->assertSame([self::KEY], $r->header('X-Goog-Api-Key'));
                $this->assertStringNotContainsString(self::KEY, $r->url(), 'an address ends up in logs');

                return Http::response(self::answer());
            },
            'chromeuxreport.googleapis.com/*' => function ($r) use (&$asked, &$crux) {
                $asked[] = $r['url'] ?? $r['origin'];
                $this->assertSame('PHONE', $r['formFactor']);
                if (!$crux['on']) {
                    return Http::response(self::refused(403, 'SERVICE_DISABLED', 'Chrome UX Report API has not been used in project 1 before or it is disabled.'), 403);
                }

                return isset($r['url']) ? Http::response(['error' => ['code' => 404, 'message' => 'chrome ux report data not found', 'status' => 'NOT_FOUND']], 404)
                    : Http::response(['record' => ['metrics' => ['largest_contentful_paint' => ['percentiles' => ['p75' => 2300]], 'cumulative_layout_shift' => ['percentiles' => ['p75' => '0.02']], 'interaction_to_next_paint' => ['percentiles' => ['p75' => 240]]]]]);
            },
        ]);
        $m = (new PageSpeed(self::KEY))->test(self::BASE . '/a');
        $this->assertSame(['field', 'site', 2300.0, 240.0, 0.02, 'needs_work', 41], [$m['source'], $m['scope'], $m['lcp'], $m['inp'], $m['cls'], $m['verdict'], $m['score']]);
        $this->assertSame([self::BASE . '/a', self::BASE], $asked, 'the page first, then the whole site');
        $this->assertCount(4, $m['fixes']);

        // not turned on for this key: the test's own numbers, and it is not asked again
        [$asked, $crux['on']] = [[], false];
        $all = (new PageSpeed(self::KEY))->tests([self::BASE . '/a', self::BASE . '/b']);
        $this->assertSame(['lab', 'lab'], array_column($all, 'source'));
        $this->assertCount(1, $asked);
    }

    public function test_googles_refusals_say_what_to_do(): void
    {
        $now = null;
        Http::fake(['www.googleapis.com/pagespeedonline/*' => function () use (&$now) {
            return $now instanceof \Closure ? $now() : Http::response($now[1], $now[0]);
        }]);
        $why = function ($answer) use (&$now): PageSpeedError {
            $now = $answer;
            $r = (new PageSpeed(self::KEY))->tests([self::BASE . '/'])[self::BASE . '/'];
            $this->assertInstanceOf(PageSpeedError::class, $r);

            return $r;
        };
        $e = $why([400, self::refused(400, 'API_KEY_INVALID', 'API key not valid. Please pass a valid API key.')]);
        $this->assertSame(['key', PageSpeed::CREDENTIALS, true], [$e->kind, $e->link, $e->aboutKey()]);
        $e = $why([403, self::refused(403, 'SERVICE_DISABLED', 'PageSpeed Insights API has not been used in project 123456789 before or it is disabled.', ['consumer' => 'projects/123456789'])]);
        $this->assertSame(['off', PageSpeed::LIBRARY . '?project=123456789'], [$e->kind, $e->link]);
        $this->assertStringContainsString('press Enable', $e->getMessage());
        $e = $why([403, self::refused(403, 'API_KEY_SERVICE_BLOCKED', 'Requests to this API are blocked.')]);
        $this->assertStringContainsString('API restrictions', $e->getMessage());
        $e = $why([403, self::refused(403, 'API_KEY_HTTP_REFERRER_BLOCKED', 'Requests from referer <empty> are blocked.')]);
        $this->assertStringContainsString('Application restrictions', $e->getMessage());
        $this->assertSame('quota', $why([429, self::refused(429, 'RATE_LIMIT_EXCEEDED', 'Quota exceeded')])->kind);
        $this->assertSame('page', $why([500, ['error' => ['code' => 500, 'message' => 'Lighthouse returned error: Something went wrong.']]])->kind);
        $this->assertSame('page', $why([200, ['lighthouseResult' => ['runtimeError' => ['code' => 'NO_FCP', 'message' => 'The page did not paint any content.']]]])->kind);
        $slow = $why(fn () => Http::failedConnection('cURL error 28: Operation timed out after 90000 milliseconds for ' . PageSpeed::API . '?key=' . self::KEY));
        $this->assertSame('slow', $slow->kind);
        $this->assertStringNotContainsString(self::KEY, $slow->getMessage());
        $this->assertSame('down', $why(fn () => Http::failedConnection('cURL error 6: Could not resolve host'))->kind);
    }

    public function test_a_check_tests_the_home_page_and_the_next_pages_together_and_the_plan_gets_what_to_fix(): void
    {
        $paths = ['/', '/a', '/b', '/c', '/d', '/e', '/f'];
        $sent = [];
        $fail = ['/b' => 1];   // Google's own test fails once on it
        $down = false;
        Http::fake([
            'www.googleapis.com/pagespeedonline/*' => function ($r) use (&$sent, &$fail, &$down) {
                $sent[] = $p = parse_url($r['url'], PHP_URL_PATH) ?: '/';
                if ($down) {
                    return Http::response(self::refused(403, 'SERVICE_DISABLED', 'It is disabled.', ['consumer' => 'projects/123456789']), 403);
                }
                if (($fail[$p] ?? 0) > 0) {
                    $fail[$p]--;

                    return Http::response(['error' => ['code' => 500, 'message' => 'Lighthouse returned error: Something went wrong.']], 500);
                }

                return Http::response(self::answer($p === '/' ? 0.41 : 0.97, $p === '/' ? [] : ['lighthouseResult' => ['audits' => ['largest-contentful-paint' => ['numericValue' => 1200], 'total-blocking-time' => ['numericValue' => 20]]]]));
            },
            'chromeuxreport.googleapis.com/*' => Http::response(['error' => ['code' => 404]], 404),
            self::BASE . '/sitemap.xml' => Http::response(self::sitemap(array_map(fn ($p) => self::BASE . $p, $paths))),
            self::BASE . '/*' => fn ($r) => in_array(parse_url($r->url(), PHP_URL_PATH) ?: '/', $paths, true) ? Http::response(self::html('Beach guide ' . $r->url(), str_repeat('Beaches near Manila. ', 8))) : Http::response('', 404),
        ]);
        $site = $this->site('touristguideph', self::BASE);
        $s = SeoSetting::for($this->admin()->id);
        $s->setPsiKey(self::KEY);
        $s->save();
        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $run->refresh();
        $this->assertSame(['/', '/a', '/b', '/c', '/d', '/b'], $sent, 'five pages, the home page first, and the one Google stumbled on once more');
        $step = $run->steps['speed'];
        $this->assertSame(['done', '5 page(s) tested on a phone, 1 slow'], [$step['state'], $step['note']]);
        $x = SeoIssue::where('siteId', $site->id)->where('code', 'core_web_vitals')->get();
        $this->assertCount(1, $x);
        $this->assertStringContainsString('What to fix first: Make the pictures lighter', $x[0]->detail);
        $this->assertStringContainsString('/img/hero.jpg', $x[0]->detail);
        $this->assertTrue(PageSpeed::state($s)['last']['ok']);

        // turned off in Google Cloud meanwhile: the check says so, and so does Settings
        [$down, $sent] = [true, []];
        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $step = $run->refresh()->steps['speed'];
        $this->assertSame('failed', $step['state']);
        $this->assertStringContainsString('not turned on', $step['note']);
        $this->assertCount(5, $sent, 'a refused key is not tried twice');
        $this->assertSame([false, 'off'], [PageSpeed::state($s)['last']['ok'], PageSpeed::state($s)['last']['kind']]);
        $this->assertSame('open', $x[0]->refresh()->status, 'not tested is not fixed');
    }

    public function test_settings_try_the_key_and_the_plans_item_is_done(): void
    {
        $now = Http::response(self::refused(400, 'API_KEY_INVALID', 'API key not valid. Please pass a valid API key.'), 400);
        $asked = $waits = [];
        Http::fake([
            'www.googleapis.com/pagespeedonline/*' => function ($r, $options) use (&$now, &$asked, &$waits) {
                $asked[] = $r['url'];
                $waits[] = $options['timeout'];

                return $now;
            },
            'chromeuxreport.googleapis.com/*' => Http::response(['error' => ['code' => 404]], 404),
        ]);
        $site = $this->site('anee', 'https://anee.io');
        $b = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $i = SeoPlanItem::create(['usersId' => $site->usersId, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $site->id, 'itemOrder' => 1, 'title' => 'Turn on the phone speed check', 'area' => 'technical', 'what' => 'x', 'issueIds' => [],
            'checkRule' => ['type' => 'psi_key', 'value' => null], 'taskGroup' => 'setup', 'impact' => 'low', 'effort' => 'small', 'writtenBy' => 'rule', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
        $save = fn (array $d) => $this->actingAs($this->admin())->postJson('/seo-settings-psi', $d);

        $this->assertStringContainsString('Save the Google service account key', $save(['test' => 1])->assertStatus(422)->json('message'));
        $save(['key' => 'too short'])->assertStatus(422);
        $this->assertSame([], $asked);
        $r = $save(['key' => self::KEY])->assertStatus(422);
        $this->assertStringContainsString('Google does not know this key', $r->json('message'));
        $this->assertFalse($r->json('data.speed.own'), 'a wrong key is not kept');

        $now = Http::response(self::refused(403, 'SERVICE_DISABLED', 'It is disabled.', ['consumer' => 'projects/123456789']), 403);
        $r = $save(['key' => self::KEY])->assertOk()->assertJsonPath('data.works', false)->assertJsonPath('data.speed.own', true)->assertJsonPath('data.speed.last.tries.0.link', PageSpeed::LIBRARY . '?project=123456789');
        $this->assertStringStartsWith('The key is saved, but it does not work yet.', $r->json('message'));
        $this->assertSame(SeoPlanItem::TODO, $i->refresh()->status);

        // a wrong one pasted later leaves the saved key and what is known about it
        $now = Http::response(self::refused(400, 'API_KEY_INVALID', 'API key not valid.'), 400);
        $save(['key' => str_replace('Test', 'Else', self::KEY)])->assertStatus(422)->assertJsonPath('data.speed.last.kind', 'off');
        $this->assertSame(self::KEY, SeoSetting::for($site->usersId)->psiKey());

        $now = Http::response(self::answer(0.63));
        $r = $save(['test' => 1])->assertOk()->assertJsonPath('data.works', true)->assertJsonPath('data.speed.last.ok', true);
        $this->assertStringStartsWith('It works: anee.io has a speed score of 63 of 100 on a phone.', $r->json('message'));
        $this->assertStringContainsString('marked done in the Action plan', $r->json('message'));
        $this->assertStringNotContainsString(self::KEY, $r->getContent());
        $this->assertSame(SeoPlanItem::DONE, $i->refresh()->status);
        $this->assertSame('https://anee.io', rtrim(end($asked), '/'));

        // the newer kind of key, tied to a service account: PageSpeed does not take it (Google's real answer)
        $now = Http::response(['error' => ['code' => 401, 'message' => 'API keys are not supported by this API. Expected OAuth2 access token or other authentication credentials that assert a principal.', 'status' => 'UNAUTHENTICATED',
            'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'CREDENTIALS_MISSING']]]], 401);
        $r = $save(['key' => 'AQ.not-a-real-key-only-for-this-test-000000000'])->assertStatus(422);
        $this->assertStringContainsString('leave "Authenticate API calls through a service account" unticked. It is not saved. Google said: HTTP 401 CREDENTIALS_MISSING', $r->json('message'));
        $this->assertSame(self::KEY, SeoSetting::for($site->usersId)->psiKey());

        // slower than we wait: Google took it (a wrong key is refused at once)
        // and the page does not wait for its test: the server stops a request that takes long
        $now = Http::failedConnection('cURL error 28: Operation timed out after 8000 milliseconds');
        $r = $save(['test' => 1])->assertOk()->assertJsonPath('data.works', true)->assertJsonPath('data.speed.last.pending', true);
        $this->assertStringContainsString('the score is here in about a minute', $r->json('message'));
        $this->assertLessThanOrEqual(8, max($waits), 'the page never waits longer');
        $now = Http::response(self::answer(0.71));   // the rest, after the answer
        PageSpeed::finish($site->usersId, 'https://anee.io');
        $r = $save(['look' => 1])->assertOk();
        $this->assertStringStartsWith('It works: anee.io has a speed score of 71', $r->json('data.speed.last.message'));
        $this->assertNull($r->json('data.speed.last.pending'));
        $this->assertSame(90, end($waits));

        // it never came back: no "in a minute" for ever; and refused after all: told
        $now = Http::failedConnection('cURL error 28: Operation timed out after 8000 milliseconds');
        $save(['test' => 1])->assertOk();
        Carbon::setTestNow(Carbon::now()->addMinutes(7));
        $this->assertSame([false, 'Google let us in. The next check shows the numbers.'], array_values(\Illuminate\Support\Arr::only($save(['look' => 1])->json('data.speed.last'), ['pending', 'message'])));
        $now = Http::response(self::refused(403, 'API_KEY_SERVICE_BLOCKED', 'Requests to this API are blocked.'), 403);
        PageSpeed::finish($site->usersId, 'https://anee.io');
        $save(['look' => 1])->assertJsonPath('data.speed.last.ok', false)->assertJsonPath('data.speed.last.tries.0.kind', 'limited');

        $page = $this->actingAs($this->admin())->get('/seo-settings')->assertOk();
        foreach ([PageSpeed::LIBRARY, PageSpeed::LIBRARY_CRUX, PageSpeed::CREDENTIALS] as $u) {   // the way with a key
            $page->assertSee('href="' . $u . '"', false);
        }
        $save(['clear' => 1])->assertOk()->assertJsonPath('data.speed.own', false)->assertJsonPath('data.speed.last', null);
    }

    /** Google's own words: "key: required unless you provide an OAuth 2.0 token". */
    public function test_the_service_account_signs_in_when_there_is_no_key_or_google_refuses_it(): void
    {
        $on = false;
        $key = fn () => Http::response(self::refused(403, 'API_KEY_SERVICE_BLOCKED', 'Requests to this API pagespeedonline method runPagespeed are blocked.'), 403);
        $via = [];
        Http::fake([
            'oauth2.googleapis.com/token' => function ($r) {
                $claims = json_decode(base64_decode(strtr(explode('.', $r['assertion'])[1], '-_', '+/')), true);

                return $claims['scope'] === 'openid' ? Http::response(['access_token' => 'ya29.speed', 'expires_in' => 3600]) : Http::response(['error' => 'invalid_scope'], 400);
            },
            'www.googleapis.com/pagespeedonline/*' => function ($r) use (&$on, &$via, $key) {
                if ($r->hasHeader('X-Goog-Api-Key')) {
                    $via[] = 'key';

                    return $key();
                }
                $via[] = 'account';
                $this->assertSame(['Bearer ya29.speed'], $r->header('Authorization'));

                return $on ? Http::response(self::answer(0.55)) : Http::response(self::refused(403, 'SERVICE_DISABLED', 'PageSpeed Insights API has not been used in project 987654321 before or it is disabled.', ['consumer' => 'projects/987654321']), 403);
            },
            'chromeuxreport.googleapis.com/*' => Http::response(['error' => ['code' => 404]], 404),
        ]);
        $site = $this->site('anee', 'https://anee.io');
        $b = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $i = SeoPlanItem::create(['usersId' => $site->usersId, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $site->id, 'itemOrder' => 1, 'title' => 'Turn on the phone speed check', 'area' => 'technical', 'what' => 'x', 'issueIds' => [],
            'checkRule' => ['type' => 'psi_key', 'value' => null], 'taskGroup' => 'setup', 'impact' => 'low', 'effort' => 'small', 'writtenBy' => 'rule', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
        $s = SeoSetting::for($site->usersId);
        $s->setGoogle($this->serviceAccount());
        $s->save();
        $post = fn (array $d) => $this->actingAs($this->admin())->postJson('/seo-settings-psi', $d);
        $this->assertFalse(PageSpeed::works($s));

        // no key: only the API to turn on, with the link to the right project
        $r = $post(['test' => 1])->assertOk()->assertJsonPath('data.works', false)->assertJsonPath('data.speed.last.tries.0.way', 'account')->assertJsonPath('data.speed.last.tries.0.link', PageSpeed::LIBRARY . '?project=987654321');
        $this->assertCount(1, $r->json('data.speed.last.tries'));
        $this->assertSame('HTTP 403 SERVICE_DISABLED: PageSpeed Insights API has not been used in project 987654321 before or it is disabled.', $r->json('data.speed.last.tries.0.said'));
        $this->assertStringNotContainsString('ya29', $r->getContent());

        // a key Google refuses too: both reasons are told
        $r = $post(['key' => self::KEY])->assertOk()->assertJsonPath('data.works', false);
        $this->assertSame(['key', 'account'], array_column($r->json('data.speed.last.tries'), 'way'));
        $this->assertStringContainsString('API restrictions', $r->json('data.speed.last.tries.0.message'));
        $this->assertSame(self::KEY, $s->fresh()->psiKey(), 'it can start working: it is kept');

        // turned on: the refused key does not matter
        [$on, $via] = [true, []];
        $r = $post(['test' => 1])->assertOk()->assertJsonPath('data.works', true)->assertJsonPath('data.speed.last.way', 'account');
        $this->assertStringStartsWith('It works: anee.io has a speed score of 55', $r->json('message'));
        $this->assertSame(['key', 'account'], $via);
        $this->assertTrue(PageSpeed::works($s));
        $this->assertSame(SeoPlanItem::DONE, $i->refresh()->status);

        // several pages: the way that works is found once
        $via = [];
        $psi = PageSpeed::for($s->fresh());
        $psi->tests(['https://anee.io/a', 'https://anee.io/b']);
        $psi->tests(['https://anee.io/c']);
        $this->assertSame(['key', 'key', 'account', 'account', 'account'], $via);

        // a new key that is refused is not kept when it works without one
        $post(['clear' => 1])->assertOk()->assertJsonPath('data.speed.last', null);
        $r = $post(['key' => self::KEY])->assertOk()->assertJsonPath('data.works', true)->assertJsonPath('data.speed.own', false);
        $this->assertStringStartsWith('Google refuses this key, but it works without one', $r->json('message'));

        // kept by the release before: asked again, not shown without its reason
        \Illuminate\Support\Facades\Cache::put('seo:psi:state:' . $site->usersId, ['ok' => false, 'kind' => 'limited', 'message' => 'x', 'link' => null, 'at' => '2026-12-21 21:00'], 60);
        $this->assertNull(PageSpeed::state($s)['last']);
    }

    public function test_a_check_without_a_key_says_what_to_turn_on(): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.speed', 'expires_in' => 3600]),
            'www.googleapis.com/pagespeedonline/*' => Http::response(self::refused(403, 'SERVICE_DISABLED', 'It is disabled.', ['consumer' => 'projects/987654321']), 403),
            self::BASE . '/sitemap.xml' => Http::response(self::sitemap([self::BASE . '/'])),
            self::BASE . '/' => Http::response(self::html('Beach guide', str_repeat('Beaches near Manila. ', 8))),
            '*' => Http::response('', 404),
        ]);
        $site = $this->site('touristguideph', self::BASE);
        $s = SeoSetting::for($site->usersId);
        $s->setGoogle($this->serviceAccount());
        $s->save();
        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $step = $run->refresh()->steps['speed'];
        $this->assertSame('skipped', $step['state'], 'not set up is not a failure');
        $this->assertStringContainsString('press Enable', $step['note']);
        $this->assertStringContainsString('Settings > Speed on phones', $step['note']);
    }
}
