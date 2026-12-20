<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\GoalAdvisor;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * SEO Manager > Goals: GA4 key events by page, channel and device, TouristGuide.ph's own behaviour
 * reports, the rule list, Claude's list only on the button, and "Add to the action plan".
 * The window: 2026-11-20 .. 2026-12-17 (28 days ending yesterday) against 2026-10-23 .. 2026-11-19.
 */
class GoalsTest extends SeoTestCase
{
    private int $gaCalls = 0;
    private int $claudeCalls = 0;

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/seo-goals')->assertRedirect();
        $this->get('/seo-goals-data?siteId=1')->assertRedirect();
        $this->post('/seo-goals-ai', ['siteId' => 1])->assertRedirect();
        $this->post('/seo-goals-add', ['siteId' => 1])->assertRedirect();
    }

    public function test_the_page_opens_with_the_admins_sites(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get('/seo-goals')->assertOk()->assertSee('Add a website first.');

        $site = $this->site('anee', 'https://shop.example', ['name' => 'Shop Example']);
        $this->actingAs($admin)->get('/seo-goals')->assertOk()
            ->assertSee('What to change to get more')
            ->assertSee('Shop Example')
            ->assertSee('seo-goals-data', false)
            ->assertSee('seo-goals-ai', false)
            ->assertSee('seo-goals-add', false);
        // the nav has the page
        $this->actingAs($admin)->get('/seo-goals')->assertSee('bx-target-lock', false);
        $this->assertNotNull($site->id);
    }

    public function test_ga4_numbers_become_kpis_tables_and_the_rule_list_without_claude(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $this->withClaude();
        $site = $this->site('anee', 'https://shop.example', ['name' => 'Shop Example', 'ga4PropertyId' => '345678901']);
        $this->fakeGoogle();

        $res = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->assertJson(['success' => true]);
        $d = $res->json('data');
        $ga = $d['ga'];

        $this->assertSame('ok', $ga['status']);
        $this->assertTrue($ga['keyEventsKnown']);
        $this->assertEquals(['sessions' => 2800, 'keyEvents' => 84, 'rate' => 0.03, 'engagementRate' => 0.6, 'avgSeconds' => 60], $ga['totals']);
        $this->assertSame(112, $ga['previous']['keyEvents']);
        $this->assertCount(28, $ga['daily']);
        $this->assertSame(['day' => '2026-11-20', 'prevDay' => '2026-10-23', 'sessions' => 100, 'keyEvents' => 3, 'prevSessions' => 90, 'prevKeyEvents' => 4], $ga['daily'][0]);
        $this->assertSame('2026-12-17', $ga['daily'][27]['day']);

        $this->assertSame('sign_up', $ga['goals'][0]['name']);
        $this->assertSame('Sign-ups', $ga['goals'][0]['label']);
        $this->assertSame([84, 112], [$ga['goals'][0]['keyEvents'], $ga['goals'][0]['prevKeyEvents']]);
        $this->assertSame(['contact_form_submit'], array_column($ga['likelyGoals'], 'name'), 'form_start and page_view are never goals');

        // landing pages, the biggest chance first (key events missed against the site's 3%)
        $this->assertSame(['/pricing', '/blog/post', '/', '/old-page'], array_column($ga['landing'], 'page'));
        $this->assertSame(16.0, (float) $ga['landing'][0]['chance']);
        $this->assertSame('https://shop.example/pricing', $ga['landing'][0]['url']);
        $this->assertSame(['Organic Search', 'Direct', 'Organic Social'], array_column($ga['channels'], 'name'));
        $this->assertSame(['Mobile', 'Desktop'], array_column($ga['devices'], 'name'));

        $titles = array_column($d['rules'], 'title');
        foreach ([
            'Find out why sign-ups fell',
            'Make it easier to reach "Sign-ups" from /pricing',
            'Make it easier to reach "Sign-ups" from /blog/post',
            'Make "Sign-ups" easier on phones',
            'Keep the visitors who land on /old-page',
            'Visitors from Organic Social rarely reach "Sign-ups"',
            'Also count "Contact form submit" as a goal',
        ] as $t) {
            $this->assertContains($t, $titles);
        }
        $this->assertSame('high', $d['rules'][0]['impact'], 'high impact first');
        $pricing = collect($d['rules'])->firstWhere('title', 'Make it easier to reach "Sign-ups" from /pricing');
        $this->assertStringContainsString('600 visits started on this page', $pricing['why']);
        $this->assertStringContainsString('about 16 more', $pricing['why']);
        $this->assertSame('https://shop.example/pricing', $pricing['url']);
        $this->assertSame(GoalAdvisor::fingerprint('https://shop.example/pricing', $pricing['title']), $pricing['fp']);
        $this->assertFalse($pricing['added']);
        $this->assertSame('rule', $pricing['source']);
        $this->assertNull($d['ai']);
        $this->assertFalse($d['behaviour']['applies'], 'only TouristGuide.ph has its own behaviour reports');

        // Claude is never asked on page load, and the numbers are kept an hour
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'anthropic'));
        $this->assertSame(6, $this->gaCalls);
        $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk();
        $this->assertSame(6, $this->gaCalls);
        $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id . '&fresh=1')->assertOk();
        $this->assertSame(12, $this->gaCalls);
    }

    public function test_without_google_it_says_how_to_connect_and_shows_what_the_checks_saved(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://shop.example', ['ga4PropertyId' => '345678901']);
        foreach (['2026-12-01' => [120, 5], '2026-12-02' => [80, 3], '2026-11-01' => [100, 2]] as $day => [$s, $ke]) {
            SeoDaily::create(['siteId' => $site->id, 'day' => $day, 'gaSessions' => $s, 'gaEngagedSessions' => (int) ($s / 2),
                'gaEngagementRate' => 0.5, 'gaAvgEngagementSec' => 30, 'gaKeyEvents' => $ke]);
        }

        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertSame('no_key', $d['ga']['status']);
        $this->assertStringContainsString('SEO Manager > Settings', $d['ga']['message']);
        $this->assertSame('saved', $d['ga']['source']);
        $this->assertSame(200, $d['ga']['totals']['sessions']);
        $this->assertSame(8, $d['ga']['totals']['keyEvents']);
        $this->assertSame(2, $d['ga']['previous']['keyEvents']);
        $this->assertSame('Connect Google Analytics to count your goals', $d['rules'][0]['title']);
        Http::assertNothingSent();

        // a key but no property id on the site
        $this->withGoogle();
        $other = $this->site('anee', 'https://other.example');
        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $other->id)->assertOk()->json('data');
        $this->assertSame('no_property', $d['ga']['status']);
        $this->assertStringContainsString('SEO Manager > Sites', $d['ga']['message']);
        $this->assertNull($d['ga']['source'], 'nothing saved for this site');
        $this->assertSame([], $d['ga']['landing']);
    }

    public function test_a_google_error_is_said_in_words_and_the_page_still_answers(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('anee', 'https://shop.example', ['ga4PropertyId' => '345678901']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'analyticsdata.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'User does not have sufficient permissions for this property.']], 403),
        ]);

        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertSame('error', $d['ga']['status']);
        $this->assertStringContainsString('sufficient permissions', $d['ga']['message']);
        $this->assertSame('Fix the Google Analytics connection', $d['rules'][0]['title']);
    }

    public function test_an_older_property_without_key_events_is_told_to_mark_them(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('anee', 'https://shop.example', ['ga4PropertyId' => '345678901']);
        $this->fakeGoogle(false);

        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertFalse($d['ga']['keyEventsKnown']);
        $this->assertNull($d['ga']['totals']['keyEvents']);
        $this->assertSame('unengaged', $d['ga']['chance']);
        $this->assertSame('/', $d['ga']['landing'][0]['page'], 'most visits that did nothing first');
        $mark = collect($d['rules'])->firstWhere('title', 'Mark your goals as key events in GA4');
        $this->assertNotNull($mark);
        $this->assertStringContainsString('sign_up', $mark['change']);
        $this->assertStringContainsString('contact_form_submit', $mark['change']);
    }

    public function test_touristguide_behaviour_reports_feed_the_list(): void
    {
        $admin = $this->admin();
        config(['services.resort_guru.insights_key' => 'insights-test-key', 'services.resort_guru.insights_url' => 'https://tg.example']);
        $site = $this->site('touristguideph', 'https://touristguide.ph', ['name' => 'TouristGuide.ph']);
        Http::fake([
            'tg.example/bh/api/overview*' => Http::response(['ok' => true,
                'kpis' => ['visitors' => 1200, 'sessions' => 1500, 'views' => 4000, 'bounce_rate' => 55, 'avg_scroll' => 40, 'read_rate' => 20, 'avg_session_s' => 70, 'pages_per_session' => 2.1, 'secret' => 'x'],
                'previous' => ['visitors' => 1000, 'sessions' => 1300, 'views' => 3500, 'bounce_rate' => 58, 'avg_scroll' => 38, 'read_rate' => 18, 'avg_session_s' => 65, 'pages_per_session' => 2]]),
            'tg.example/bh/api/events*' => Http::response(['ok' => true,
                'funnel' => [['step' => 'Opened the planner', 'n' => 200], ['step' => 'Picked a destination', 'n' => 150], ['step' => 'Picked dates', 'n' => 40], ['step' => 'Created the trip', 'n' => 30]],
                'totals' => [['name' => 'sign_up_click', 'n' => 80, 'sessions' => 70], ['name' => 'sign_up_submit', 'n' => 12, 'sessions' => 12], ['name' => 'rage_click', 'n' => 30, 'sessions' => 20]],
                'searches' => [], 'search_picks' => [], 'cta' => [['name' => 'plan_trip_click', 'path' => '/', 'n' => 90]],
                'no_results' => [['label' => 'siargao glamping', 'n' => 9, 'sessions' => 8], ['label' => 'bohol', 'n' => 4, 'sessions' => 4], ['label' => 'x', 'n' => 1, 'sessions' => 1]],
                'rage' => [['path' => '/beaches', 'text' => 'See all resorts', 'sel' => 'div.card', 'n' => 25]]]),
            'tg.example/bh/api/pages*' => Http::response(['ok' => true, 'total' => 1, 'rows' => [
                ['path' => '/guides/boracay', 'title' => 'Boracay guide', 'type' => 'guide', 'views' => 900, 'visitors' => 700, 'avg_s' => 40, 'avg_scroll' => 22, 'read_rate' => 10, 'entries' => 400, 'exit_rate' => 60, 'clicks_per_view' => 0.2, 'interest' => 1],
            ]]),
        ]);

        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $bh = $d['behaviour'];
        $this->assertTrue($bh['applies']);
        $this->assertTrue($bh['available']);
        $this->assertSame([], $bh['errors']);
        $this->assertArrayNotHasKey('secret', $bh['kpis'], 'only the numbers the page uses are kept');
        $this->assertCount(4, $bh['funnel']);
        $this->assertSame('Clicked sign up', $bh['events'][0]['label']);
        $this->assertStringContainsString('/resort-guru-behavior/heatmap', $bh['rage'][0]['heatmap']);
        $this->assertStringContainsString('path=%2Fbeaches', $bh['rage'][0]['heatmap']);

        $titles = array_column($d['rules'], 'title');
        foreach ([
            'Connect Google Analytics to count your goals',
            'Shorten the sign-up form',
            'Help people past "Picked dates" in the trip planner',
            'Fix what people keep clicking on /beaches',
            'Add what people search for and do not find',
            'Bring the next step higher on /guides/boracay',
        ] as $t) {
            $this->assertContains($t, $titles);
        }
        $signUp = collect($d['rules'])->firstWhere('title', 'Shorten the sign-up form');
        $this->assertSame('Clicked sign up: 80 times in the last 28 days. Sent the sign-up form: only 12 (15% of them).', $signUp['why']);
        $search = collect($d['rules'])->firstWhere('title', 'Add what people search for and do not find');
        $this->assertStringContainsString('"siargao glamping", "bohol"', $search['change']);
        $this->assertStringNotContainsString('"x"', $search['change'], 'one search is not a pattern');
        $rage = collect($d['rules'])->firstWhere('title', 'Fix what people keep clicking on /beaches');
        $this->assertSame('https://touristguide.ph/beaches', $rage['url']);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://tg.example/bh/api/events')
            && $r->hasHeader('X-RG-Insights-Key', 'insights-test-key') && str_contains($r->url(), 'from=2026-11-21') && str_contains($r->url(), 'to=2026-12-18'));
    }

    public function test_behaviour_reports_that_fail_do_not_break_the_page(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');

        // no key at all
        config(['services.resort_guru.insights_key' => null, 'services.resort_guru.inquiry_key' => null]);
        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertTrue($d['behaviour']['applies']);
        $this->assertFalse($d['behaviour']['available']);
        $this->assertStringContainsString('No key is set', $d['behaviour']['errors']['overview']);

        // the site answers with an error
        config(['services.resort_guru.insights_key' => 'k', 'services.resort_guru.insights_url' => 'https://tg.example']);
        Http::fake(['tg.example/*' => Http::response(['ok' => false, 'message' => 'Database is down.'], 500)]);
        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id . '&fresh=1')->assertOk()->json('data');
        $this->assertFalse($d['behaviour']['available']);
        $this->assertSame('Database is down.', $d['behaviour']['errors']['events']);
        $this->assertNotEmpty($d['rules']);
    }

    public function test_claude_writes_the_list_only_when_asked_and_it_is_kept(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $this->withClaude();
        $site = $this->site('anee', 'https://shop.example', ['ga4PropertyId' => '345678901']);
        $this->fakeGoogle(true, [
            'summary' => 'Most visits start on the homepage; phones reach a goal far less often.',
            'items' => [
                ['title' => 'Put the sign-up button on /pricing', 'goal' => 'Sign-ups', 'page' => '/pricing', 'change' => 'Add a "Start free" button under the price table.',
                    'why' => '600 visits, 2 sign-ups.', 'impact' => 'high', 'effort' => 'small'],
                ['title' => 'Shorter form on phones', 'goal' => 'Sign-ups', 'page' => 'site-wide', 'change' => 'Ask only for the email first.',
                    'why' => 'Phones 1.5%, computers 6.8%.', 'impact' => 'medium', 'effort' => 'medium'],
                ['title' => '', 'goal' => 'x', 'page' => '', 'change' => '', 'why' => '', 'impact' => 'low', 'effort' => 'small'],
            ],
        ]);

        $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk();
        $this->assertSame(0, $this->claudeCalls);

        $res = $this->actingAs($admin)->postJson('/seo-goals-ai', ['siteId' => $site->id])->assertOk()->assertJson(['success' => true]);
        $this->assertSame(1, $this->claudeCalls);
        $ai = $res->json('data');
        $this->assertSame('Most visits start on the homepage; phones reach a goal far less often.', $ai['summary']);
        $this->assertCount(2, $ai['items'], 'an empty item is dropped');
        $this->assertSame('https://shop.example/pricing', $ai['items'][0]['url']);
        $this->assertNull($ai['items'][1]['url']);
        $this->assertSame('ai', $ai['items'][0]['source']);
        $this->assertStringContainsString('SEO Manager key', $ai['by']);

        // what Claude was sent: the numbers and the rule ideas, never the Google key
        Http::assertSent(function (Request $r) {
            if (!str_contains($r->url(), 'anthropic')) {
                return false;
            }
            $in = json_decode($r['messages'][0]['content'], true);

            return $in['googleAnalytics']['last28Days']['sessions'] === 2800 && $in['googleAnalytics']['goals'][0]['name'] === 'sign_up'
                && count($in['ruleIdeas']) > 3 && !str_contains($r->body(), 'PRIVATE KEY')
                && $r['output_config']['format']['schema'] === GoalAdvisor::SCHEMA;
        });

        // kept: the page shows it without asking again
        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertSame('Put the sign-up button on /pricing', $d['ai']['items'][0]['title']);
        $this->assertSame(1, $this->claudeCalls);

        // until 12 hours later
        $this->travel(13)->hours();
        $this->assertNull(GoalAdvisor::cachedAi($site->id));
    }

    public function test_without_a_claude_key_or_when_claude_fails_it_says_so(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://shop.example');
        $this->actingAs($admin)->postJson('/seo-goals-ai', ['siteId' => $site->id])->assertStatus(422)
            ->assertJson(['success' => false, 'message' => 'Add your Claude API key in SEO Manager > Settings first.']);

        $this->withClaude();
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'Overloaded']], 529)]);
        $res = $this->actingAs($admin)->postJson('/seo-goals-ai', ['siteId' => $site->id])->assertStatus(422);
        $this->assertStringContainsString('Overloaded', $res->json('message'));
        $this->assertNull(GoalAdvisor::cachedAi($site->id));
    }

    public function test_add_to_the_action_plan_makes_one_thing_to_do(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://shop.example');
        Cache::put('seo_badge:' . $admin->id, 99, 600);

        $idea = ['siteId' => $site->id, 'title' => 'Put the sign-up button on /pricing', 'goal' => 'Sign-ups', 'page' => '/pricing',
            'change' => 'Add a "Start free" button under the price table.', 'why' => '600 visits, 2 sign-ups.', 'impact' => 'high'];
        $res = $this->actingAs($admin)->postJson('/seo-goals-add', $idea)->assertOk()->assertJson(['success' => true, 'message' => 'Added to Batch 1 of the action plan.']);
        $fp = sha1('goal_idea|https://shop.example/pricing|put the sign-up button on /pricing');
        $this->assertSame($fp, $res->json('data.fp'));

        $issue = SeoIssue::sole();
        $this->assertSame([$admin->id, $site->id, 'goal_idea', 'growth', 'medium', 'manual', 'https://shop.example/pricing', $fp, 'open', 'active'],
            [(int) $issue->usersId, (int) $issue->siteId, $issue->code, $issue->category, $issue->severity, $issue->fixType, $issue->url, $issue->fingerprint, $issue->status, $issue->delete_status]);
        $this->assertSame('Put the sign-up button on /pricing', $issue->title);
        $this->assertSame('600 visits, 2 sign-ups.', $issue->detail);
        $this->assertSame('Add a "Start free" button under the price table.', $issue->instructions);
        $this->assertSame('Sign-ups', $issue->evidence['goal']);
        $this->assertNull(Cache::get('seo_badge:' . $admin->id), 'the sidebar count is worked out again');
        $thing = SeoPlanItem::sole();
        $this->assertSame([[$issue->id], 'Put the sign-up button on /pricing', SeoPlanItem::TODO, 'high'], [$thing->issueIds, $thing->title, $thing->status, $thing->impact]);

        // twice: still one
        $this->actingAs($admin)->postJson('/seo-goals-add', $idea)->assertOk()->assertJson(['message' => 'It is already in the action plan.', 'data' => ['already' => true]]);
        $this->assertSame([1, 1], [SeoIssue::count(), SeoPlanItem::count()]);

        // dismissed, then added again: it is to do again, not a second time
        $this->actingAs($admin)->postJson('/seo-issues-dismiss', ['id' => $issue->id])->assertOk();
        $this->assertSame(SeoPlanItem::SKIPPED, $thing->refresh()->status);
        $this->actingAs($admin)->postJson('/seo-goals-add', $idea)->assertOk()->assertJson(['message' => 'Added to Batch 1 of the action plan.']);
        $this->assertSame([1, 'open', 1, SeoPlanItem::TODO], [SeoIssue::count(), $issue->fresh()->status, SeoPlanItem::count(), $thing->refresh()->status]);

        // the Goals data does not mark an idea that is not in the plan
        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertSame('Connect Google Analytics to count your goals', $d['rules'][0]['title']);
        $this->assertFalse($d['rules'][0]['added']);

        // a site-wide, low-impact idea: no page address, low
        $this->actingAs($admin)->postJson('/seo-goals-add', ['siteId' => $site->id, 'title' => $d['rules'][0]['title'], 'goal' => $d['rules'][0]['goal'],
            'page' => $d['rules'][0]['page'], 'change' => $d['rules'][0]['change'], 'why' => $d['rules'][0]['why'], 'impact' => 'low'])->assertOk();
        $wide = SeoIssue::where('title', 'Connect Google Analytics to count your goals')->sole();
        $this->assertNull($wide->url);
        $this->assertSame('low', $wide->severity);

        // and now it is marked as added
        $d = $this->actingAs($admin)->getJson('/seo-goals-data?siteId=' . $site->id)->assertOk()->json('data');
        $this->assertTrue($d['rules'][0]['added']);
        $this->assertSame($wide->fingerprint, $d['rules'][0]['fp']);

        // nothing to add without a change to make
        $this->actingAs($admin)->postJson('/seo-goals-add', ['siteId' => $site->id, 'title' => 'x'])->assertStatus(422)
            ->assertJson(['message' => 'The idea has no change to make.']);
    }

    public function test_another_admins_site_is_not_found(): void
    {
        $this->admin();
        $other = $this->admin('someone@example.test');
        $theirs = SeoSite::create(['usersId' => $other->id, 'businessKey' => 'anee', 'name' => 'theirs.example', 'url' => 'https://theirs.example',
            'host' => 'theirs.example', 'delete_status' => 'active']);
        $me = $this->admin();

        $this->actingAs($me)->getJson('/seo-goals-data?siteId=' . $theirs->id)->assertNotFound();
        $this->actingAs($me)->postJson('/seo-goals-ai', ['siteId' => $theirs->id])->assertNotFound();
        $this->actingAs($me)->postJson('/seo-goals-add', ['siteId' => $theirs->id, 'title' => 'x', 'change' => 'y'])->assertNotFound();
        $this->actingAs($me)->get('/seo-goals?siteId=' . $theirs->id)->assertOk()->assertDontSee('theirs.example');
        $this->assertSame(0, SeoIssue::count());
    }

    /* ------------------------------------------------------------ fakes */

    /** GA4 (and Claude, when $claude is given). $keyEvents false = an older property that does not know the metric. */
    private function fakeGoogle(bool $keyEvents = true, ?array $claude = null): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'analyticsdata.googleapis.com/*' => function (Request $r) use ($keyEvents) {
                $this->gaCalls++;
                $dims = array_column($r['dimensions'], 'name');
                $metrics = array_column($r['metrics'], 'name');
                if (!$keyEvents && in_array('keyEvents', $metrics, true)) {
                    return Http::response(['error' => ['code' => 400, 'message' => 'Field keyEvents is not a valid metric. Did you mean conversions?']], 400);
                }
                $previous = $r['dateRanges'][0]['startDate'] < '2026-11-20' && $r['dateRanges'][0]['endDate'] < '2026-11-20';

                return Http::response(self::gaResponse($dims, $metrics, self::gaRows($dims[0], $previous)));
            },
            'api.anthropic.com/*' => function () use ($claude) {
                $this->claudeCalls++;

                return Http::response(self::claudeAnswer($claude ?? ['summary' => '', 'items' => []]));
            },
        ]);
    }

    /** [dimension value => [metric => value]] for the 28 days, or the 28 days before. */
    private static function gaRows(string $dim, bool $previous): array
    {
        $row = fn ($s, $er, $ke, $sec = 60) => ['sessions' => $s, 'engagementRate' => $er, 'keyEvents' => $ke, 'userEngagementDuration' => $s * $sec];

        switch ($dim) {
            case 'date':
                $out = [];
                for ($d = Carbon::parse('2026-10-23'); $d->lte(Carbon::parse('2026-12-17')); $d->addDay()) {
                    $before = $d->lt(Carbon::parse('2026-11-20'));
                    $out[$d->format('Ymd')] = ['sessions' => $before ? 90 : 100, 'engagedSessions' => $before ? 50 : 60,
                        'userEngagementDuration' => $before ? 5400 : 6000, 'keyEvents' => $before ? 4 : 3];
                }

                return $out;
            case 'eventName':
                return $previous
                    ? ['page_view' => ['eventCount' => 4800, 'keyEvents' => 0], 'sign_up' => ['eventCount' => 112, 'keyEvents' => 112]]
                    : ['page_view' => ['eventCount' => 5000, 'keyEvents' => 0], 'sign_up' => ['eventCount' => 84, 'keyEvents' => 84],
                        'form_start' => ['eventCount' => 30, 'keyEvents' => 0], 'contact_form_submit' => ['eventCount' => 20, 'keyEvents' => 0]];
            case 'landingPage':
                return ['/' => $row(1500, 0.6, 60), '/pricing' => $row(600, 0.5, 2), '/blog/post' => $row(400, 0.2, 0, 10),
                    '/old-page' => $row(100, 0.25, 3, 8), '(not set)' => $row(50, 0.1, 0)];
            case 'sessionDefaultChannelGroup':
                return ['Organic Search' => $row(1800, 0.55, 40), 'Direct' => $row(700, 0.6, 40), 'Organic Social' => $row(300, 0.3, 1)];
            case 'deviceCategory':
                return ['mobile' => $row(2000, 0.45, 30), 'desktop' => $row(800, 0.7, 54)];
        }

        return [];
    }

    private static function gaResponse(array $dims, array $metrics, array $rows): array
    {
        return [
            'dimensionHeaders' => array_map(fn ($d) => ['name' => $d], $dims),
            'metricHeaders' => array_map(fn ($m) => ['name' => $m, 'type' => 'TYPE_INTEGER'], $metrics),
            'rows' => array_map(fn ($k, $vals) => [
                'dimensionValues' => [['value' => (string) $k]],
                'metricValues' => array_map(fn ($m) => ['value' => (string) ($vals[$m] ?? 0)], $metrics),
            ], array_keys($rows), array_values($rows)),
            'rowCount' => count($rows),
        ];
    }
}
