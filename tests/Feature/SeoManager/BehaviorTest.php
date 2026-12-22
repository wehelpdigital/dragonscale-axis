<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use App\Modules\SeoManager\Services\GoalAdvisor;
use App\Modules\SeoManager\Services\Plans\PlanChecks;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager > Visitor behavior (2026-12-23): the dsbh.js collector, the reports, the pages for every
 * website, TouristGuide.ph through its own recording, and the old TouristGuidePh addresses.
 */
class BehaviorTest extends SeoTestCase
{
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const DAY = ['from' => '2026-12-18', 'to' => '2026-12-18'];

    /** dsbh.js's beacon from one of the site's pages. */
    private function beacon(SeoSite $site, array $body, array $server = [], ?string $key = null, ?string $raw = null)
    {
        $server = array_merge(['HTTP_ORIGIN' => 'https://anee.io', 'HTTP_USER_AGENT' => self::UA, 'CONTENT_TYPE' => 'text/plain', 'HTTP_CF_IPCOUNTRY' => 'PH'], $server);

        return $this->call('POST', '/api/seo-bh/v1/c?k=' . ($key ?? SiteBehavior::key($site)), [], [], [], $server, $raw ?? json_encode($body));
    }

    /** One page view: the first beacon of a view carries its info (i). */
    private static function pageView(string $sid, string $pid, string $path, array $over = []): array
    {
        return array_merge([
            's' => $sid, 'v' => 'visitor000000001', 'n' => 1, 'p' => $pid, 'e' => 42, 'd' => 80, 'h' => 3000, 'w' => 1440, 'vh' => 900,
            'i' => ['u' => $path, 't' => 'Title of ' . $path, 'k' => 'blog', 'r' => 'https://www.google.com/', 'l' => 'en-PH', 'sw' => 1920,
                'm' => 0, 'q' => [], 'g' => 0, 'f' => 0, 'lt' => 1200],
            'c' => [[700, 400, 'body>main>a.2', 500, 500, 'a', 'Sign up', '/register', 0], [710, 405, 'body>main>button', 300, 600, 'button', 'Menu', '', 1]],
            'x' => [['sign_up_click', 'Sign up', null], ['search', 'rice planting', null], ['rage_click', 'Menu', null]],
            'a' => [['Top of page', 10, 1], ['How to plant', 30, 1]],
        ], $over);
    }

    /** Two visits on anee.io: the homepage then a blog post, and a second visitor on the blog post. */
    private function seedVisits(SeoSite $site): void
    {
        $this->beacon($site, self::pageView('sessionaaaaaaaa1', 'pageviewaaaaaaa1', '/', ['i' => ['u' => '/', 't' => 'anee.io', 'k' => 'home', 'r' => '', 'l' => 'en', 'sw' => 1920, 'q' => []]]))->assertNoContent();
        $this->beacon($site, self::pageView('sessionaaaaaaaa1', 'pageviewaaaaaaa2', '/blog/how-to-plant-rice'))->assertNoContent();
        $this->beacon($site, self::pageView('sessionbbbbbbbb1', 'pageviewbbbbbbb1', '/blog/how-to-plant-rice', ['v' => 'visitor000000002', 'w' => 390, 'vh' => 844]), ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'])->assertNoContent();
    }

    private static function assertKeys(array $have, array $keys, string $what): void
    {
        foreach ($keys as $k) {
            self::assertArrayHasKey($k, $have, $what . ' has no "' . $k . '"');
        }
    }

    // ------------------------------------------------------------------ the collector

    public function test_a_page_view_from_the_sites_own_pages_is_recorded(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $res = $this->beacon($site, self::pageView('sessionaaaaaaaa1', 'pageviewaaaaaaa1', '/blog/how-to-plant-rice'));
        $res->assertNoContent();
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertSame('https://anee.io', $res->headers->get('Access-Control-Allow-Origin'));

        $visit = DB::table('seo_bh_visits')->first();
        $this->assertSame($site->id, (int) $visit->siteId);
        $this->assertSame('PH', $visit->country);
        $this->assertSame('search', $visit->source);
        $this->assertSame('desktop', $visit->device);
        $this->assertSame(1, DB::table('seo_bh_views')->where('siteId', $site->id)->count());
        $this->assertSame(2, DB::table('seo_bh_clicks')->where('siteId', $site->id)->count());
        $this->assertSame(3, DB::table('seo_bh_events')->where('siteId', $site->id)->count());
        $this->assertNotNull(DB::table('seo_sites')->where('id', $site->id)->value('bhSeenAt'));

        // later beacons of the same view only move its numbers
        $this->beacon($site, ['s' => 'sessionaaaaaaaa1', 'v' => 'visitor000000001', 'p' => 'pageviewaaaaaaa1', 'e' => 75, 'd' => 100, 'h' => 3000, 'w' => 1440])->assertNoContent();
        $view = DB::table('seo_bh_views')->first();
        $this->assertSame(75, (int) $view->engagedS);
        $this->assertSame(100, (int) $view->scrollPct);
        $this->assertSame(1, DB::table('seo_bh_views')->count());

        // the www. address is the same website; a Referer is enough when the browser sends no Origin
        $this->beacon($site, self::pageView('sessioncccccccc1', 'pageviewccccccc1', '/'), ['HTTP_ORIGIN' => 'https://www.anee.io'])->assertNoContent();
        $this->beacon($site, self::pageView('sessiondddddddd1', 'pageviewddddddd1', '/'), ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => 'https://anee.io/blog'])->assertNoContent();
        $this->assertSame(3, DB::table('seo_bh_visits')->count());

        // no IP address is kept anywhere
        foreach (['seo_bh_visits', 'seo_bh_views', 'seo_bh_clicks', 'seo_bh_events'] as $t) {
            foreach (Schema::getColumnListing($t) as $col) {
                $this->assertDoesNotMatchRegularExpression('/^ip/i', $col, $t . '.' . $col);
            }
        }
    }

    public function test_nothing_is_recorded_from_another_website_a_bot_an_unknown_key_or_a_huge_body(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $tg = $this->site('touristguideph', 'https://touristguide.ph');
        $gone = $this->site('meetly', 'https://meetly.example', ['delete_status' => 'deleted']);
        $v = self::pageView('sessionaaaaaaaa1', 'pageviewaaaaaaa1', '/');

        $cases = [
            'another website' => $this->beacon($site, $v, ['HTTP_ORIGIN' => 'https://anee.io.evil.example']),
            'a look-alike' => $this->beacon($site, $v, ['HTTP_ORIGIN' => 'https://notanee.io']),
            'no origin, no referer' => $this->beacon($site, $v, ['HTTP_ORIGIN' => '', 'HTTP_REFERER' => '']),
            'a bot' => $this->beacon($site, $v, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']),
            'an unknown key' => $this->beacon($site, $v, [], 'dsbhunknownkey0000000000000000'),
            'a bad key' => $this->beacon($site, $v, [], '../../etc'),
            'too big' => $this->beacon($site, $v + ['pad' => str_repeat('a', 70000)]),
            'not JSON' => $this->beacon($site, [], [], null, 'not json'),
            'TouristGuide.ph (records itself)' => $this->beacon($tg, $v, ['HTTP_ORIGIN' => 'https://touristguide.ph']),
            'a deleted website' => $this->beacon($gone, $v, ['HTTP_ORIGIN' => 'https://meetly.example']),
        ];
        foreach ($cases as $what => $res) {
            $this->assertSame(204, $res->getStatusCode(), $what);
            $this->assertNotSame('*', $res->headers->get('Access-Control-Allow-Origin'), $what);
        }
        $this->assertNull($cases['another website']->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(0, DB::table('seo_bh_visits')->count());
        $this->assertSame(0, DB::table('seo_bh_views')->count());
        $this->assertNull(DB::table('seo_sites')->where('id', $site->id)->value('bhSeenAt'));
    }

    public function test_cors_answers_the_websites_own_origin_only(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $key = SiteBehavior::key($site);
        $pre = ['HTTP_ORIGIN' => 'https://anee.io', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type'];

        $ok = $this->call('OPTIONS', '/api/seo-bh/v1/c?k=' . $key, [], [], [], $pre);
        $this->assertContains($ok->getStatusCode(), [200, 204]);
        $this->assertSame('https://anee.io', $ok->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('POST', (string) $ok->headers->get('Access-Control-Allow-Methods'));

        $bad = $this->call('OPTIONS', '/api/seo-bh/v1/c?k=' . $key, [], [], [], ['HTTP_ORIGIN' => 'https://evil.example'] + $pre);
        $this->assertNull($bad->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($bad->headers->get('Access-Control-Allow-Methods'));

        // the rest of the API keeps the app's own CORS
        $this->assertSame('*', $this->call('OPTIONS', '/api/seo-ext/v1/ping', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example'] + $pre)->headers->get('Access-Control-Allow-Origin'));
    }

    // ------------------------------------------------------------------ the reports

    public function test_each_report_has_the_shape_the_pages_draw(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->seedVisits($site);
        $get = function (string $report, array $params = []) use ($site) {
            $res = SiteBehavior::get($site, $report, $params, 0);
            $this->assertTrue($res['ok'], $report . ': ' . ($res['error'] ?? ''));

            return $res['data'];
        };

        $o = $get('overview', self::DAY);
        self::assertKeys($o, ['kpis', 'previous', 'live', 'days', 'channels', 'top_pages', 'sources', 'hours', 'devices', 'browsers', 'countries', 'os', 'page_types', 'landing', 'events'], 'overview');
        self::assertKeys($o['kpis'], ['visitors', 'new_visitors', 'returning_visitors', 'sessions', 'pages_per_session', 'views', 'engaged_hours', 'avg_view_s', 'avg_session_s', 'avg_scroll', 'read_rate', 'bounce_rate', 'interest'], 'overview kpis');
        $this->assertSame(2, (int) $o['kpis']['visitors']);
        $this->assertSame(2, (int) $o['kpis']['sessions']);
        $this->assertSame(3, (int) $o['kpis']['views']);
        $this->assertCount(7, $o['hours']);
        self::assertKeys($o['top_pages'][0], ['path', 'title', 'views', 'avg_s', 'avg_scroll', 'interest'], 'overview top page');
        $this->assertSame('/blog/how-to-plant-rice', $o['top_pages'][0]['path']);
        self::assertKeys($o['sources'][0], ['source', 'name', 'sessions', 'share', 'avg_s', 'pages', 'bounce'], 'overview source');
        self::assertKeys($o['page_types'][0], ['type', 'views', 'avg_s', 'interest'], 'overview page type');
        self::assertKeys($o['landing'][0], ['path', 'sessions', 'bounce'], 'overview landing');
        self::assertKeys($o['events'][0], ['name', 'n', 'sessions'], 'overview event');
        self::assertKeys($o['devices'][0], ['k', 'share'], 'overview device');
        self::assertKeys($o['days'][0], ['d', 'visitors', 'views', 'avg_s'], 'overview day');

        $p = $get('pages', self::DAY + ['per' => 50]);
        self::assertKeys($p, ['rows', 'total', 'page', 'per', 'sort', 'dir', 'types'], 'pages');
        self::assertKeys($p['rows'][0], ['path', 'title', 'type', 'views', 'visitors', 'avg_s', 'avg_scroll', 'read_rate', 'entries', 'exit_rate', 'clicks_per_view', 'interest'], 'pages row');
        $this->assertSame(2, (int) $p['total']);
        $this->assertContains('blog', $p['types']);

        $paths = $get('paths', self::DAY);
        self::assertKeys($paths['rows'][0], ['path', 'title', 'views'], 'paths row');

        $one = $get('page', self::DAY + ['path' => '/blog/how-to-plant-rice']);
        self::assertKeys($one, ['title', 'type', 'kpis', 'days', 'scroll', 'sections', 'elements', 'prev', 'sources', 'next', 'devices', 'events'], 'page');
        self::assertKeys($one['kpis'], ['views', 'visitors', 'avg_s', 'avg_scroll', 'read_rate', 'entries', 'bounce_rate', 'exit_rate', 'clicks_per_view', 'avg_load_ms', 'interest'], 'page kpis');
        $this->assertSame(2, (int) $one['kpis']['views']);
        self::assertKeys($one['sections'], ['views', 'rows'], 'page sections');
        self::assertKeys($one['sections']['rows'][0], ['label', 'avg_s', 'reach'], 'page section');
        self::assertKeys($one['elements'], ['total', 'rows'], 'page elements');
        self::assertKeys($one['elements']['rows'][0], ['tag', 'text', 'href', 'n', 'share', 'rage'], 'page element');
        self::assertKeys($one['devices'][0], ['k', 'n', 'avg_s', 'avg_scroll'], 'page device');
        self::assertKeys($one['prev'][0], ['path', 'n'], 'page before');

        $h = $get('heatmap', self::DAY + ['path' => '/blog/how-to-plant-rice', 'device' => 'desktop']);
        self::assertKeys($h, ['views', 'by_device', 'fold', 'doc_h', 'avg_s', 'avg_scroll', 'points', 'scroll', 'sections', 'elements'], 'heatmap');
        $this->assertSame(1, (int) $h['by_device']['desktop']);
        $this->assertSame(1, (int) $h['by_device']['mobile']);
        $this->assertNotEmpty($h['points']);
        $this->assertCount(101, $h['scroll']);

        $s = $get('sessions', self::DAY);
        self::assertKeys($s, ['rows', 'total', 'page', 'per'], 'sessions');
        self::assertKeys($s['rows'][0], ['id', 'started_at', 'is_new', 'member', 'vid', 'country', 'source_name', 'source', 'utm_campaign', 'device', 'os', 'browser', 'paths', 'views', 'engaged_s', 'events'], 'sessions row');
        $this->assertSame(2, (int) $s['total']);
        $filtered = $get('sessions', self::DAY + ['device' => 'mobile']);
        $this->assertSame(1, (int) $filtered['total']);

        $first = DB::table('seo_bh_visits')->where('sid', 'sessionaaaaaaaa1')->value('id');
        $one = $get('session', ['id' => $first]);
        self::assertKeys($one, ['session', 'history', 'views', 'events', 'clicks'], 'session');
        self::assertKeys($one['session'], ['id', 'started_at', 'last_at', 'vid', 'is_new', 'member', 'source_name', 'source', 'referrer_host', 'utm_campaign', 'utm_source', 'utm_medium', 'device', 'os', 'browser', 'screen_w', 'country', 'lang', 'views', 'engaged_s'], 'session visit');
        $this->assertCount(2, $one['views']);
        self::assertKeys($one['views'][0], ['id', 'created_at', 'seq', 'page_type', 'path', 'title', 'engaged_s', 'scroll_pct', 'clicks', 'sections'], 'session view');
        $this->assertTrue((bool) $get('session', ['id' => 999999])['missing']);

        $e = $get('events', self::DAY);
        self::assertKeys($e, ['totals', 'searches', 'no_results', 'search_picks', 'cta', 'rage', 'destinations', 'saved', 'map', 'videos', 'outbound', 'funnel', 'downloads', 'forms'], 'events');
        $this->assertSame('rice planting', $e['searches'][0]['label']);
        self::assertKeys($e['cta'][0], ['name', 'path', 'n'], 'events cta');
        self::assertKeys($e['rage'][0], ['path', 'text', 'sel', 'n'], 'events rage');
        self::assertKeys($e['totals'][0], ['name', 'n', 'sessions'], 'events total');

        $f = $get('flows', self::DAY);
        self::assertKeys($f, ['journeys', 'transitions', 'landing', 'exits'], 'flows');
        $this->assertSame(['/', '/blog/how-to-plant-rice'], $f['journeys'][0]['steps']);
        self::assertKeys($f['transitions'][0], ['a', 'b', 'n'], 'flows transition');
        self::assertKeys($f['landing'][0], ['path', 'sessions', 'pages', 'avg_s', 'bounce'], 'flows landing');
        self::assertKeys($f['exits'][0], ['path', 'exits', 'views', 'rate'], 'flows exit');

        $l = $get('live');
        self::assertKeys($l, ['active', 'minutes', 'now'], 'live');
        $this->assertCount(2, $l['active']);
        self::assertKeys($l['active'][0], ['id', 'path', 'title', 'source', 'source_name', 'is_new', 'country', 'device', 'views', 'engaged_s', 'last_at'], 'live visitor');

        $st = $get('status');
        $this->assertTrue($st['tables']);
        $this->assertSame(3, (int) $st['views_24h']);
        $this->assertTrue($st['collecting']);

        // the reports are the website's own: another site's numbers stay out
        $other = $this->site('meetly', 'https://meetly.example');
        $this->assertSame(0, (int) SiteBehavior::get($other, 'overview', self::DAY, 0)['data']['kpis']['views']);
        $this->assertFalse(SiteBehavior::get($site, 'nonsense', [], 0)['ok']);
    }

    // ------------------------------------------------------------------ key, snippet, recording

    public function test_the_snippet_carries_the_websites_own_key_and_recording_follows_the_last_beacon(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $key = SiteBehavior::key($site);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{20,40}$/', $key);
        $this->assertSame($key, SiteBehavior::key($site->fresh()), 'made once');
        $this->assertNotSame($key, SiteBehavior::key($this->site('meetly', 'https://meetly.example')));
        $snippet = SiteBehavior::snippet($site->fresh());
        $this->assertStringContainsString('/seo-app/dsbh.js?v=', $snippet);
        $this->assertStringContainsString('data-k="' . $key . '"', $snippet);
        $this->assertStringContainsString('defer', $snippet);
        $this->assertFileExists(public_path('seo-app/dsbh.js'));
        $this->assertFileExists(public_path('seo-app/dsbh-heat.js'));

        $this->assertFalse(SiteBehavior::recording($site->fresh()));
        $this->beacon($site, self::pageView('sessionaaaaaaaa1', 'pageviewaaaaaaa1', '/'))->assertNoContent();
        $this->assertTrue(SiteBehavior::recording($site->fresh()));
        $this->travel(8)->days();
        $this->assertFalse(SiteBehavior::recording($site->fresh()), 'nothing for 7 days');
    }

    public function test_goals_and_the_action_plan_read_the_recording_of_any_website(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $settings = SeoSetting::for($site->usersId);
        $thing = SeoPlanItem::create(['usersId' => $site->usersId, 'planId' => 1, 'batchId' => 1, 'siteId' => $site->id, 'itemOrder' => 1, 'title' => 'Put DS AXIS\'s visitor recording on anee.io',
            'area' => 'visitors', 'what' => 'Add the line.', 'issueIds' => [], 'checkRule' => ['type' => 'bh_recording', 'value' => null], 'taskGroup' => 'technical', 'impact' => 'medium',
            'effort' => 'small', 'writtenBy' => 'rule', 'status' => SeoPlanItem::DONE, 'delete_status' => 'active']);

        // nothing recorded yet: Goals has no behaviour for it, and the thing is not seen on the website
        $this->assertFalse((new GoalAdvisor($site, $settings))->data(true)['behaviour']['applies']);
        $this->assertSame(SeoPlanItem::MISSING, (new PlanChecks())->judge($thing, $site->fresh())['state']);

        $this->seedVisits($site);
        $bh = (new GoalAdvisor($site->fresh(), $settings))->data(true)['behaviour'];
        $this->assertSame([true, true], [$bh['applies'], $bh['available']]);
        $this->assertSame(2, (int) $bh['kpis']['visitors']);
        $this->assertStringContainsString('/seo-behavior?siteId=' . $site->id, $bh['links']['overview']);
        $this->assertSame(SeoPlanItem::OK, (new PlanChecks())->judge($thing, $site->fresh())['state']);
    }

    public function test_old_records_are_pruned(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $this->seedVisits($site);
        $this->travel(130)->days();
        $this->artisan('seo:bh-prune')->assertSuccessful();
        $this->assertSame(0, DB::table('seo_bh_clicks')->count(), 'clicks after 120 days');
        $this->assertSame(3, DB::table('seo_bh_views')->count());
        $this->travel(300)->days();
        $this->artisan('seo:bh-prune')->assertSuccessful();
        $this->assertSame(0, DB::table('seo_bh_views')->count());
        $this->assertSame(0, DB::table('seo_bh_visits')->count());
        $this->assertSame(0, DB::table('seo_bh_events')->count());
    }

    // ------------------------------------------------------------------ the pages

    public function test_every_tab_opens_for_the_owner_and_never_shows_another_admins_site(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://anee.io');
        $this->seedVisits($site);
        $other = $this->admin('other@example.test');
        $theirs = $this->site('meetly', 'https://meetly.example', ['usersId' => $other->id]);
        $visit = DB::table('seo_bh_visits')->where('sid', 'sessionaaaaaaaa1')->value('id');

        $tabs = ['/seo-behavior', '/seo-behavior-pages', '/seo-behavior-page?path=%2Fblog%2Fhow-to-plant-rice', '/seo-behavior-heatmap', '/seo-behavior-journeys',
            '/seo-behavior-visits', '/seo-behavior-visit?id=' . $visit, '/seo-behavior-actions', '/seo-behavior-live', '/seo-behavior-search', '/seo-behavior-setup'];
        foreach ($tabs as $t) {
            $sep = str_contains($t, '?') ? '&' : '?';
            $html = $this->actingAs($admin)->get($t . $sep . 'siteId=' . $theirs->id)->assertOk()->getContent();
            $this->assertStringNotContainsString('meetly.example', $html, $t . ' shows another admin\'s website');
            $this->assertStringContainsString('anee.io', $html, $t);
            $this->assertStringContainsString('aria-label="SEO Manager pages"', $html, $t);
            $this->assertStringNotContainsString('resort-guru-behavior', $html, $t);
        }
        $this->actingAs($admin)->getJson('/seo-behavior-heatmap-data?siteId=' . $theirs->id . '&path=%2F')->assertNotFound();
        $this->actingAs($admin)->getJson('/seo-behavior-live-data?siteId=' . $theirs->id)->assertNotFound();
        $this->actingAs($other)->get('/seo-behavior-visit?siteId=' . $theirs->id . '&id=' . $visit)->assertOk()->assertSee('That visit is not in the records');

        // with data: the numbers, the visit and the heatmap's data
        $this->actingAs($admin)->get('/seo-behavior?siteId=' . $site->id)->assertOk()->assertSee('/blog/how-to-plant-rice')->assertSee('Most viewed pages');
        $this->actingAs($admin)->get('/seo-behavior-visit?siteId=' . $site->id . '&id=' . $visit)->assertOk()->assertSee('Visit #' . $visit)->assertSee('Sign up');
        $this->actingAs($admin)->getJson('/seo-behavior-heatmap-data?siteId=' . $site->id . '&path=%2Fblog%2Fhow-to-plant-rice&device=desktop&from=2026-12-18&to=2026-12-18')
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('data.views', 1);
        $this->actingAs($admin)->getJson('/seo-behavior-live-data?siteId=' . $site->id)->assertOk()->assertJsonPath('ok', true)->assertJsonCount(2, 'data.active');
        $heat = $this->actingAs($admin)->get('/seo-behavior-heatmap?siteId=' . $site->id)->assertOk()->getContent();
        $this->assertStringContainsString('_dsbh_hm', $heat);
        $this->assertStringContainsString('/blog/how-to-plant-rice', $heat, 'the most viewed page first');

        // the setup tab: the snippet with this website's key, where it goes, and a Copy button (no browser dialog)
        $setup = $this->actingAs($admin)->get('/seo-behavior-setup?siteId=' . $site->id)->assertOk()->getContent();
        $this->assertStringContainsString(e(SiteBehavior::snippet($site->fresh())), $setup);
        $this->assertStringContainsString('Copy the snippet', $setup);
        $this->assertStringContainsString('&lt;/head&gt;', $setup);
        $this->assertStringContainsString('Recording', $setup);

        // the website picker: the admin's own websites only, by company
        $this->site('anee', 'https://app.anee.io');
        $html = $this->actingAs($admin)->get('/seo-behavior-pages?siteId=' . $site->id)->assertOk()->getContent();
        $this->assertStringContainsString('app.anee.io', $html);
        $this->assertStringContainsString('<optgroup', $html);
        $this->assertStringNotContainsString('meetly.example', $html);
    }

    public function test_an_admin_without_websites_is_asked_to_add_one_and_guests_sign_in(): void
    {
        $this->get('/seo-behavior')->assertRedirect();
        $this->get('/seo-behavior-setup')->assertRedirect();
        $this->getJson('/seo-behavior-live-data')->assertStatus(401);
        $this->actingAs($this->admin())->get('/seo-behavior')->assertOk()->assertSee('Add a website first');
        $this->actingAs($this->admin())->getJson('/seo-behavior-heatmap-data?siteId=1')->assertNotFound();
    }

    public function test_the_search_console_tab_reads_any_website_through_seo_managers_google(): void
    {
        $this->withGoogle();
        $site = $this->site('anee', 'https://anee.io');
        Http::fake(function (HttpRequest $r) {
            if (str_contains($r->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]);
            }
            if ($r->method() === 'GET' && str_ends_with($r->url(), '/webmasters/v3/sites')) {
                return Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteFullUser']]]);
            }
            if (str_contains($r->url(), 'sc-domain%3Aanee.io/searchAnalytics/query')) {
                $dims = $r['dimensions'] ?? [];
                $key = ['date' => '2026-12-10', 'query' => 'how to plant rice', 'page' => 'https://anee.io/blog/how-to-plant-rice', 'device' => 'MOBILE', 'country' => 'phl'];

                return Http::response(['rows' => [['keys' => array_map(fn ($d) => $key[$d], $dims), 'clicks' => 12, 'impressions' => 340, 'ctr' => 0.035, 'position' => 9.4]]]);
            }

            return Http::response([], 404);
        });

        $html = $this->actingAs($this->admin())->get('/seo-behavior-search?siteId=' . $site->id)->assertOk()->getContent();
        $this->assertStringContainsString('sc-domain:anee.io', $html);
        $this->assertStringContainsString('how to plant rice', $html);
        $this->assertStringContainsString('Close to page one', $html);
        $this->assertStringContainsString('/blog/how-to-plant-rice', $html);

        $page = $this->actingAs($this->admin())->get('/seo-behavior-page?siteId=' . $site->id . '&path=%2Fblog%2Fhow-to-plant-rice')->assertOk()->getContent();
        $this->assertStringContainsString('Google searches that led here', $page);
        $this->assertStringContainsString('how to plant rice', $page);
    }

    // ------------------------------------------------------------------ TouristGuide.ph

    public function test_touristguide_ph_reads_its_own_recording_with_the_local_live_switch(): void
    {
        config(['services.resort_guru.insights_key' => 'insights-test-key', 'services.resort_guru.insights_url' => 'https://tg.example', 'services.resort_guru.insights_live_url' => 'https://tg.example']);
        $tg = $this->site('touristguideph', 'https://tg.example');
        $this->site('anee', 'https://anee.io');
        $asked = [];
        Http::fake(function (HttpRequest $r) use (&$asked) {
            $asked[] = $r->url();
            $this->assertSame('insights-test-key', $r->header('X-RG-Insights-Key')[0] ?? null);
            if (str_contains($r->url(), '/bh/api/overview')) {
                return Http::response(['ok' => true, 'kpis' => ['visitors' => 1234, 'new_visitors' => 1000, 'returning_visitors' => 234, 'sessions' => 1500, 'pages_per_session' => 2.1,
                    'views' => 3150, 'engaged_hours' => 40, 'avg_view_s' => 45, 'avg_session_s' => 95, 'avg_scroll' => 61, 'read_rate' => 33, 'bounce_rate' => 41, 'interest' => 58],
                    'previous' => ['visitors' => 1000, 'sessions' => 1200, 'views' => 3000, 'avg_view_s' => 40, 'avg_scroll' => 60, 'bounce_rate' => 45, 'interest' => 55],
                    'live' => 3, 'days' => [], 'channels' => [], 'top_pages' => [['path' => '/beaches', 'title' => 'Beaches', 'views' => 800, 'avg_s' => 50, 'avg_scroll' => 70, 'interest' => 66]],
                    'sources' => [], 'hours' => array_fill(0, 7, array_fill(0, 24, 0)), 'devices' => [], 'browsers' => [], 'countries' => [], 'os' => [],
                    'page_types' => [['type' => 'beach', 'views' => 800, 'avg_s' => 50, 'interest' => 66]], 'landing' => [], 'events' => []]);
            }

            return Http::response(['ok' => true, 'tables' => true, 'behavior_enabled' => true, 'collecting' => true, 'views_24h' => 10, 'sessions_24h' => 4,
                'last_view_at' => '2026-12-18 01:00:00', 'url' => 'https://tg.example', 'app_env' => 'production', 'ga4' => [], 'clarity' => null,
                'verify_google' => null, 'verify_bing' => null, 'canonical_host' => 'tg.example']);
        });

        $this->assertTrue(SiteBehavior::isTouristGuide($tg));
        $html = $this->actingAs($this->admin())->get('/seo-behavior')->assertOk()->getContent();   // TouristGuide.ph is the default
        $this->assertStringContainsString('1,234', $html);
        $this->assertStringContainsString('/beaches', $html);
        $this->assertStringContainsString('itself (no cookies', $html);
        $this->assertNotEmpty(array_filter($asked, fn ($u) => str_starts_with($u, 'https://tg.example/bh/api/overview')));
        $this->assertSame(0, DB::table('seo_bh_views')->count(), 'nothing of TouristGuide.ph is kept here');

        $setup = $this->actingAs($this->admin())->get('/seo-behavior-setup?siteId=' . $tg->id)->assertOk()->getContent();
        $this->assertStringContainsString('recorded by the site itself', $setup);
        $this->assertStringNotContainsString('Copy the snippet', $setup);

        $heat = $this->actingAs($this->admin())->get('/seo-behavior-heatmap?siteId=' . $tg->id . '&path=%2Fbeaches')->assertOk()->getContent();
        $this->assertStringContainsString("'_hm'", $heat);
    }

    public function test_the_old_touristguide_addresses_go_to_the_same_tab_here(): void
    {
        $this->get('/resort-guru-behavior-pages')->assertRedirect(route('login'));
        $admin = $this->admin();
        config(['services.resort_guru.insights_url' => 'https://tg.example']);
        $tg = $this->site('touristguideph', 'https://touristguide.ph');

        $this->actingAs($admin)->get('/resort-guru-behavior')->assertRedirect(url('/seo-behavior') . '?siteId=' . $tg->id);
        $this->actingAs($admin)->get('/resort-guru-behavior-heatmap?path=%2Fbeaches&range=28')
            ->assertRedirect(url('/seo-behavior-heatmap') . '?path=%2Fbeaches&range=28&siteId=' . $tg->id);
        $this->actingAs($admin)->get('/resort-guru-behavior-visit?id=7')->assertRedirect(url('/seo-behavior-visit') . '?id=7&siteId=' . $tg->id);
        $this->assertSame(302, $this->actingAs($admin)->get('/resort-guru-behavior-setup')->getStatusCode());

        // the old names still build (old links), the new ones are SEO Manager's
        $this->assertSame(url('/resort-guru-behavior-pages'), route('resort-guru-behavior.pages'));
        $this->assertSame(url('/seo-behavior-pages'), route('seo.behavior.pages'));
    }

    public function test_the_menu_has_it_under_seo_manager_and_no_longer_under_touristguide(): void
    {
        $this->site('anee', 'https://anee.io');
        $html = $this->actingAs($this->admin())->get('/seo-goals')->assertOk()->getContent();
        $this->assertStringContainsString(route('seo.behavior'), $html);
        $this->assertStringContainsString('Visitor behavior', $html);
        $this->assertStringNotContainsString('resort-guru-behavior', $html);

        $sidebar = (string) file_get_contents(resource_path('views/layouts/sidebar.blade.php'));
        $this->assertStringNotContainsString('resort-guru-behavior', $sidebar);
        $this->assertStringContainsString("route('seo.behavior')", $sidebar);
    }
}
