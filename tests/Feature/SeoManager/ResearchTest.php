<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\UbResearch;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * The automatic Ubersuggest research: one button (or by itself, every few days), every look-up
 * asked over the admin's Ubersuggest connection, the closest competitors looked at next, then the
 * AI (or the rules) reading it all together: a report, growth to-dos, keywords tracked.
 */
class ResearchTest extends SeoTestCase
{
    use FakesUbersuggest;

    private const HOST = 'touristguide.ph';

    private static function jobs(SeoResearch $r): array
    {
        return SeoExtJob::where('researchId', $r->id)->orderBy('id')->get()->map(fn ($j) => $j->kind . ':' . $j->query)->all();
    }

    private static function aiReport(): array
    {
        return [
            'summary' => 'TouristGuide.ph gets about 5,400 visits a month from Google; travelph.com gets eight times more with diving and beach guides.',
            'strengths' => ['Ranks for "beach resorts batangas" already.'],
            'weaknesses' => ['Few sites link to it (140 domains).'],
            'competitors' => [['domain' => 'travelph.com', 'takeaway' => 'Its Anilao diving guide brings 3,200 visits a month.']],
            'keywordGaps' => [
                ['keyword' => 'Calatagan Beach Resort', 'why' => 'Many searches, low difficulty.', 'page' => 'https://touristguide.ph/batangas'],
                ['keyword' => 'anilao diving resort', 'why' => 'Competitors win it with a guide.', 'page' => 'new page'],
            ],
            'contentPlan' => [['title' => 'Anilao diving guide', 'keyword' => 'anilao diving resort', 'action' => 'new', 'url' => '', 'outline' => "Best dive sites\nResorts and prices", 'priority' => 'high']],
            'linkBuilding' => [['domain' => 'lakwatsero.ph', 'url' => 'https://lakwatsero.ph/best-resorts', 'pitch' => 'They list resorts and link to travelph.com.', 'priority' => 'high']],
            'quickWins' => [['title' => 'Add "Calatagan" to the Batangas page title', 'how' => 'Put the words in the title.', 'priority' => 'medium']],
            'trackKeywords' => ['Calatagan Beach Resort', 'anilao diving resort'],
        ];
    }

    public function test_one_button_researches_the_site_and_the_ai_reads_it_all_together(): void
    {
        $sent = [];
        $answer = self::aiReport();
        Http::fake(['api.anthropic.com/*' => function (Request $r) use (&$sent, &$answer) {
            $sent[] = $r->data();

            return Http::response(self::claudeAnswer($answer));
        }]);
        $this->withClaude();
        $this->connectUbersuggest();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'batangas resort', 'volume' => 5000, 'position' => 14.2, 'source' => 'csv', 'delete_status' => 'active']);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'beach in batangas', 'volume' => 3000, 'source' => 'csv', 'delete_status' => 'active']);

        $res = $this->actingAs($admin)->postJson('/seo-research-start', ['siteId' => $site->id])->assertOk();
        $this->assertStringStartsWith('Research started.', $res->json('message'));
        $r = SeoResearch::findOrFail($res->json('data.id'));
        $this->assertSame(['batangas resort', 'beach in batangas', 'touristguide'], $r->plan['seeds'], 'the main searches: tracked keywords with the most searches, then its name');
        $this->assertSame([
            'domain_overview:touristguide.ph', 'domain_keywords:touristguide.ph', 'competitors:touristguide.ph', 'top_pages:touristguide.ph', 'backlinks:touristguide.ph',
            'keyword_ideas:batangas resort', 'keyword_ideas:beach in batangas', 'keyword_ideas:touristguide',
        ], self::jobs($r));
        // pressing it again does not queue it twice
        $this->actingAs($admin)->postJson('/seo-research-start', ['siteId' => $site->id])->assertOk()->assertJsonPath('message', 'A research of this site is already on its way.');

        // one run of the worker does all of it: the look-ups, the competitors' ones, the analysis
        $this->artisan('seo:work')->assertExitCode(0);
        $r->refresh();
        $this->assertSame(SeoResearch::DONE, $r->status, (string) $r->error);
        $this->assertSame(['travelph.com', 'beachhopper.ph', 'bignews.ph'], $r->plan['competitors'], 'the ones sharing the most keywords, not the giants or the biggest');
        $this->assertSame([
            'top_pages:travelph.com', 'domain_keywords:travelph.com', 'top_pages:beachhopper.ph', 'domain_keywords:beachhopper.ph', 'top_pages:bignews.ph', 'domain_keywords:bignews.ph',
            'backlink_opportunities:touristguide.ph',
        ], array_slice(self::jobs($r), 8));
        $this->assertSame([SeoExtJob::DONE], SeoExtJob::where('researchId', $r->id)->distinct()->pluck('status')->all());

        // what it asked with: the Philippines, in English; links compared with the competitors
        $asked = $this->asked('domain_overview');
        $this->assertCount(1, $asked);
        $this->assertSame([self::HOST, 2608, 'en'], [$asked[0]['domain'], $asked[0]['locId'], $asked[0]['language']]);
        $this->assertSame([['batangas resort'], ['beach in batangas'], ['touristguide']], array_column($this->asked('match_keywords'), 'keywords'));
        $gap = $this->asked('backlink_opportunity')[0];
        $this->assertSame(['travelph.com', 'beachhopper.ph', 'bignews.ph'], array_column($gap['positive_targets'], 'target'));
        $this->assertSame([['target' => self::HOST, 'scope' => 'domain']], $gap['negative_targets']);
        $this->assertCount(1, array_keys($this->ubMethods, 'initialize'), 'one hello per run');

        // the AI got everything at once: the overview's numbers, competitors' pages, ideas, opportunities
        $this->assertStringContainsString('5,400 visits', $r->summary);
        $this->assertStringContainsString('SEO Manager', $r->aiSource);
        $this->assertCount(1, $sent);
        $prompt = $sent[0]['messages'][0]['content'];
        foreach (['"traffic":5400', '"2026-11":{"visits":5400,"keywords":812}', 'travelph.com/anilao-diving-guide', 'calatagan beach resort', 'lakwatsero.ph', 'tourist spots in batangas',
            '"position":14.2', '"position":11', '"sharedKeywords":310', '"linksTo":"travelph.com,beachhopper.ph"', 'diving in anilao travelph'] as $needle) {
            $this->assertStringContainsString($needle, $prompt, $needle);
        }
        foreach (['wikipedia', 'bit.ly', 'searchTraffic', ':organic:en'] as $junk) {
            $this->assertStringNotContainsString($junk, $prompt, $junk);
        }
        $this->assertLessThan(strpos($prompt, 'pinoytravel.ph'), strpos($prompt, 'lakwatsero.ph'), 'a site linking to two competitors before a stronger one linking to one');
        $this->assertSame('json_schema', $sent[0]['output_config']['format']['type']);

        // Ubersuggest's numbers, never the AI's, on the keywords
        $gap = collect($r->report['keywordGaps'])->firstWhere('keyword', 'calatagan beach resort');
        $this->assertSame(1600, $gap['volume']);
        $this->assertSame(31, $gap['difficulty']);
        $this->assertSame(47, $r->report['linkBuilding'][0]['authority']);

        // things to do, as growth ideas (seo:work puts them in the action plan)
        $todos = SeoIssue::where('siteId', $site->id)->whereIn('code', UbResearch::CODES)->get();
        $this->assertEqualsCanonicalizing(['ub_keyword_gap', 'ub_keyword_gap', 'ub_content_idea', 'ub_link_target', 'ub_quick_win'], $todos->pluck('code')->all());
        $this->assertSame([SeoIssue::GROWTH], $todos->pluck('category')->unique()->values()->all());
        $cal = $todos->firstWhere('subject', 'calatagan beach resort');
        $this->assertSame('Rank for "calatagan beach resort" (1,600 searches a month)', $cal->title);
        $this->assertSame('https://touristguide.ph/batangas', $cal->url);
        $this->assertNotEmpty($cal->instructions);
        $this->assertSame(5, $r->stats['todos']);

        // the keywords it recommends are tracked, with Ubersuggest's numbers
        $this->assertSame(2, $r->stats['tracked']);
        $k = SeoKeyword::where('siteId', $site->id)->where('keyword', 'anilao diving resort')->first();
        $this->assertSame('ubersuggest', $k->source);
        $this->assertSame(880, $k->volume);

        // the report as the page reads it
        $rep = $this->actingAs($admin)->getJson('/seo-research-report?id=' . $r->id)->assertOk();
        $this->assertTrue($rep->json('data.research.report.keywordGaps.0.tracked'));
        $this->assertSame(5, $rep->json('data.research.openTodos'));
        $auto = $this->actingAs($admin)->getJson('/seo-research-auto')->assertOk();
        $this->assertSame('done', $auto->json('data.sites.0.research.status'));
        $this->assertSame(15, $auto->json('data.sites.0.research.progress.done'));
        $this->assertTrue($auto->json('data.ub.connected'));

        // the site page: its own pages and keywords apart from the competitors'
        $data = $this->actingAs($admin)->getJson('/seo-site-data?id=' . $site->id)->assertOk();
        $this->assertSame(['https://touristguide.ph/anilao-diving-guide', 'https://touristguide.ph/calatagan-beaches'], collect($data->json('data.ubersuggest.topPages'))->pluck('url')->all());
        $this->assertCount(6, $data->json('data.ubersuggest.competitorPages'));
        $this->assertSame(['beach resorts batangas', 'tourist spots in batangas'], collect($data->json('data.ubersuggest.ranking'))->pluck('keyword')->all());
        $this->assertSame(6, $data->json('data.ubersuggest.ranking.0.extra.position'));
        $this->assertCount(3, $data->json('data.ubersuggest.competitorKeywords'));
        $this->assertNotContains('beach resorts batangas', collect($data->json('data.ubersuggest.keywords'))->pluck('keyword')->all());
        $this->assertSame(['https://pinoytravel.ph/batangas', 'https://lakwatsero.ph/best-resorts'], collect($data->json('data.ubersuggest.opportunities'))->pluck('url')->all(), 'real sites to ask, with addresses that open');
        $this->assertSame('done', $data->json('data.research.status'));

        // the next research: what it no longer recommends is closed, what the admin dismissed stays dismissed
        $todos->firstWhere('code', 'ub_link_target')->update(['status' => SeoIssue::DISMISSED]);
        $answer['keywordGaps'] = [$answer['keywordGaps'][1]];
        $answer['quickWins'] = [];
        $this->travel(1)->days();
        $r2 = UbResearch::start($site->refresh());
        UbResearch::work();
        $this->assertSame(SeoResearch::DONE, $r2->refresh()->status);
        $this->assertSame(SeoIssue::GONE, $cal->refresh()->status);
        $this->assertSame(SeoIssue::GONE, SeoIssue::where('siteId', $site->id)->where('code', 'ub_quick_win')->value('status'));
        $this->assertSame(SeoIssue::DISMISSED, SeoIssue::where('siteId', $site->id)->where('code', 'ub_link_target')->value('status'));
        $this->assertSame(SeoIssue::OPEN, SeoIssue::where('siteId', $site->id)->where('subject', 'anilao diving resort')->where('code', 'ub_keyword_gap')->value('status'));
    }

    public function test_without_claude_the_rules_write_the_report_and_fresh_look_ups_are_reused(): void
    {
        $this->connectUbersuggest();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $r = UbResearch::start($site);
        $this->assertSame(['touristguide'], $r->plan['seeds'], 'no keywords, no Search Console: the site\'s name');
        UbResearch::work();
        $r->refresh();
        $this->assertSame(SeoResearch::DONE, $r->status, (string) $r->error);
        $this->assertNull($r->aiSource);
        $this->assertStringContainsString('Add a Claude key', $r->summary);
        // ideas with real searches and low difficulty, best first; too hard / too few left out
        $gaps = collect($r->report['keywordGaps'])->pluck('keyword')->all();
        $this->assertSame(['batangas private resort', 'calatagan beach resort', 'anilao diving resort', 'touristguide price'], $gaps, 'searches per point of difficulty');
        $this->assertNotContains('beach resorts batangas', $gaps, 'keywords it ranks for already are not gaps');
        $this->assertSame(['lakwatsero.ph', 'pinoytravel.ph'], collect($r->report['linkBuilding'])->pluck('domain')->all());
        $this->assertNotEmpty($r->report['contentPlan'], 'the competitors\' best pages become ideas');
        $this->assertSame(4, SeoKeyword::where('siteId', $site->id)->where('source', 'ubersuggest')->count());

        // the same research again within the day spends no new Ubersuggest searches on what was
        // answered in the last hours; only the new main searches (the keywords it now tracks) are looked up
        $r->update(['created_at' => now()->subDays(2)]);
        $before = SeoExtJob::count();
        $again = UbResearch::start($site);
        $this->assertNotSame($r->id, $again->id);
        $this->assertSame(['batangas private resort', 'calatagan beach resort', 'anilao diving resort'], $again->plan['seeds']);
        $this->assertSame(['keyword_ideas:batangas private resort', 'keyword_ideas:calatagan beach resort', 'keyword_ideas:anilao diving resort'],
            SeoExtJob::whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->orderBy('id')->get()->map(fn ($j) => $j->kind . ':' . $j->query)->all());
        $this->assertSame($before + 3, SeoExtJob::count());
        $this->assertSame(15, SeoExtJob::where('researchId', $again->id)->count(), 'the 12 answered look-ups are its own now too');
        $this->assertTrue($again->plan['chained'], 'the competitors were in already');
    }

    public function test_a_young_site_ubersuggest_hardly_knows_still_gets_a_report(): void
    {
        // what a new site of ours really got: nothing in the Philippines, a little worldwide, no competitors
        $this->ubAnswers = [
            'domain_overview' => fn ($a) => isset($a['locId']) ? [] : ['domain' => $a['domain'], 'organic' => 3, 'traffic' => 1, 'domainAuthority' => 2, 'backlinks' => 12, 'refDomains' => 5, 'domainTraffic' => [], 'organicKeywords' => []],
            'domain_keywords' => ['results' => [], 'reason' => 'no data for this location'],
            'domain_top_pages' => [],
            'competitors' => ['results' => [], 'reason' => 'no competitors found'],
            'backlinks' => fn ($a, $nth) => $nth < 3 ? ['done' => false, 'backlinks' => []] : self::ubReal('backlinks', $a),
        ];
        $this->connectUbersuggest();
        Sleep::fake(syncWithCarbon: true);
        $site = $this->site('anisenso', 'https://anee.io');
        $r = UbResearch::start($site);
        UbResearch::work();
        $r->refresh();
        $this->assertSame(SeoResearch::DONE, $r->status, (string) $r->error);
        $this->assertSame([], $r->plan['competitors']);
        $jobs = SeoExtJob::where('researchId', $r->id)->get()->keyBy('kind');
        $this->assertSame([SeoExtJob::DONE], $jobs->pluck('status')->unique()->values()->all(), '"nothing yet" is an answer, not a failure');
        $this->assertStringContainsString('no competitors yet', $jobs['competitors']->error);
        $this->assertArrayNotHasKey('backlink_opportunities', $jobs->all(), 'nobody to compare with');
        $this->assertSame(3, $jobs['backlinks']->tries, 'a report being prepared is asked for again');
        $this->assertSame(2, $jobs['backlinks']->captured);
        $this->assertStringContainsString('(world)', SeoUbCapture::where('kind', 'domain_overview')->value('apiUrl'));
        $data = UbResearch::collect($r, $site);
        $this->assertSame(['Site overview of anee.io'], $data['numbersForTheWholeWorld']);
        $this->assertSame(12, $data['overview']['backlinks']);
    }

    public function test_the_competitors_picked_on_ubersuggest_come_first(): void
    {
        $this->ubAnswers = [
            'user_limits' => ['usage' => ['account' => ['reports' => ['used' => 1, 'limit' => 300]], 'projects' => [['id' => 'p-other', 'domain' => 'anee.io'], ['id' => 'p-77', 'domain' => 'www.touristguide.ph']]]],
            'get_project' => fn ($a) => ['project' => ['id' => $a['project_id'], 'competitors' => ['choosephilippines.com' => ['x' => 1], 'guidetothephilippines.ph' => ['x' => 1]]]],
            'competitors' => fn ($a) => isset($a['competitors'])
                ? ['results' => [['domain' => 'choosephilippines.com', 'commonKeywordCount' => 2, 'gapKeywordCount' => 900, 'traffic' => 700, 'domainAuthority' => 44], ['domain' => 'guidetothephilippines.ph', 'commonKeywordCount' => 9, 'gapKeywordCount' => 4000, 'traffic' => 90000, 'domainAuthority' => 50]]]
                : self::ubReal('competitors', $a),
        ];
        $this->connectUbersuggest();
        $r = UbResearch::start($this->site('touristguideph', 'https://' . self::HOST));
        UbResearch::work();
        $this->assertSame(['guidetothephilippines.ph', 'choosephilippines.com', 'travelph.com'], $r->refresh()->plan['competitors']);
        $this->assertSame(['p-77'], array_column($this->asked('get_project'), 'project_id'));
        $this->assertSame(['choosephilippines.com', 'guidetothephilippines.ph'], $this->asked('competitors')[0]['competitors']);
    }

    public function test_it_fails_with_ubersuggests_reason_and_goes_on_with_what_came_in(): void
    {
        $over = 'Error: 403 Client Error: daily report limit reached for your plan';
        $this->ubAnswers = array_fill_keys(['domain_overview', 'domain_keywords', 'competitors', 'domain_top_pages', 'backlinks', 'match_keywords'], $over);
        $this->connectUbersuggest();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $r = UbResearch::start($site);
        UbResearch::work();
        $this->assertSame(SeoResearch::FAILED, $r->refresh()->status);
        $this->assertStringContainsString('today\'s searches are used up, or your plan does not cover it', $r->error);
        $this->assertStringContainsString('daily report limit reached', $r->error);

        // only some refused: the report is made from the rest
        $this->travel(1)->days();
        $this->ubAnswers = ['backlinks' => $over];
        $r = UbResearch::start($site->refresh());
        UbResearch::work();
        $this->assertSame(SeoResearch::DONE, $r->refresh()->status);
        $this->assertSame(1, SeoExtJob::where('researchId', $r->id)->where('status', SeoExtJob::FAILED)->count());
        $this->assertSame($r->stats['lookups'] - 1, $r->stats['answered']);
    }

    public function test_research_runs_by_itself_one_site_at_a_time_once_ubersuggest_is_connected(): void
    {
        $admin = $this->admin();
        $a = $this->site('touristguideph', 'https://' . self::HOST);
        $b = $this->site('anisenso', 'https://anee.io');
        SeoSetting::for($admin->id);

        // not connected: nothing starts by itself, and the buttons say what to do
        $this->assertNull(UbResearch::autoStart());
        $res = $this->actingAs($admin)->postJson('/seo-research-start', ['siteId' => $a->id])->assertStatus(422);
        $this->assertStringContainsString('Connect Ubersuggest first', $res->json('message'));
        $this->assertStringEndsWith('/seo-ubersuggest-connect', $res->json('data.connect'));
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'rice'])->assertStatus(422);
        $this->assertSame(0, SeoExtJob::count() + SeoResearch::count());

        // one that failed a moment ago, before it was connected, does not hold the site back
        SeoResearch::create(['usersId' => $admin->id, 'siteId' => $a->id, 'trigger' => 'auto', 'status' => SeoResearch::FAILED, 'plan' => [], 'delete_status' => 'active']);
        $this->travel(5)->minutes();
        $this->connectUbersuggest();

        $first = UbResearch::autoStart();
        $this->assertSame($b->id, (int) $first->siteId, 'never researched: first');
        $this->assertSame('auto', $first->trigger);
        $this->assertNull(UbResearch::autoStart(), 'one at a time');
        $first->update(['status' => SeoResearch::DONE]);
        SeoExtJob::query()->update(['status' => SeoExtJob::DONE, 'doneAt' => now()]);
        $second = UbResearch::autoStart();
        $this->assertSame($a->id, (int) $second->siteId);
        $second->update(['status' => SeoResearch::DONE]);
        SeoExtJob::query()->update(['status' => SeoExtJob::DONE, 'doneAt' => now()]);
        $this->assertNull(UbResearch::autoStart(), 'both researched within the week');

        // after "every N days", never while switched off
        $this->travel(8)->days();
        SeoSetting::for($admin->id)->update(['autoResearch' => false]);
        $this->assertNull(UbResearch::autoStart());
        SeoSetting::for($admin->id)->update(['autoResearch' => true, 'researchDays' => 7]);

        // the worker starts it and does it in the same minute, the other site the next one
        UbResearch::work();
        $third = SeoResearch::orderByDesc('id')->first();
        $this->assertSame(SeoResearch::DONE, $third->status, (string) $third->error);
        UbResearch::work();
        $fourth = SeoResearch::orderByDesc('id')->first();
        $this->assertSame(SeoResearch::DONE, $fourth->status);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], [(int) $third->siteId, (int) $fourth->siteId]);
        UbResearch::work();
        $this->assertSame($fourth->id, SeoResearch::max('id'));
    }

    public function test_a_connection_that_ended_waits_for_the_admin_then_goes_on(): void
    {
        $this->connectUbersuggest();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $r = UbResearch::start($site);
        $this->ubToken = 'at-elsewhere';   // Ubersuggest no longer takes our token...
        $this->ubRefresh = null;           // ...nor renews it
        UbResearch::work();
        $this->assertSame(SeoResearch::COLLECTING, $r->refresh()->status);
        $this->assertSame([SeoExtJob::QUEUED], SeoExtJob::distinct()->pluck('status')->all(), 'nothing is lost');
        $auto = $this->actingAs($admin)->getJson('/seo-research-auto')->assertOk();
        $this->assertFalse($auto->json('data.ub.connected'));
        $this->assertStringContainsString('sign in again', $auto->json('data.ub.problem'));
        $this->actingAs($admin)->get('/seo-research')->assertOk()->assertSee('Ubersuggest is not connected.')->assertSee('/seo-ubersuggest-connect');
        $this->actingAs($admin)->get('/seo-manager')->assertOk();
        $calls = count($this->ubCalls);
        UbResearch::work();
        $this->assertCount($calls, $this->ubCalls, 'not asked while signed out');

        // nobody signs in for hours: it fails, and says why
        $this->travel(7)->hours();
        UbResearch::work();
        $this->assertSame(SeoResearch::FAILED, $r->refresh()->status);
        $this->assertStringContainsString('not connected', $r->error);

        // connected again: the research starts by itself
        $this->ubRefresh = 'rt-1';
        $this->connectUbersuggest();
        UbResearch::work();
        $this->assertSame(SeoResearch::DONE, SeoResearch::orderByDesc('id')->value('status'));
    }

    public function test_analyze_now_look_ups_by_hand_and_the_pages(): void
    {
        $this->connectUbersuggest();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $this->actingAs($admin)->get('/seo-research')->assertOk()->assertSee('Automatic research')->assertSee('Research every site now')->assertSee('Look up something else by hand')
            ->assertSee('Ubersuggest is connected')->assertSee('owner@example.test')->assertDontSee('SEO Helper');

        $this->actingAs($admin)->postJson('/seo-research-start', ['all' => 1])->assertOk()->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Research started for 1 site(s).'));
        $r = SeoResearch::firstOrFail();
        // nothing in yet: analyzing now is refused with a reason
        $this->actingAs($admin)->postJson('/seo-research-finish', ['id' => $r->id])->assertOk()->assertJsonPath('message', 'Nothing had come in yet, so there is nothing to analyze.');
        $this->assertSame(SeoResearch::FAILED, $r->refresh()->status);

        // one answer in: "Analyze now" stops waiting for the rest
        $this->travel(2)->days();
        $r = UbResearch::start($site->refresh());
        SeoExtJob::where('researchId', $r->id)->where('kind', 'top_pages')->update(['status' => SeoExtJob::DONE, 'doneAt' => now()]);
        $this->actingAs($admin)->postJson('/seo-research-finish', ['id' => $r->id])->assertOk();
        $this->assertSame(SeoResearch::ANALYZING, $r->refresh()->status);
        $this->assertSame(0, SeoExtJob::where('researchId', $r->id)->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->count());
        UbResearch::work();
        $this->assertSame(SeoResearch::DONE, $r->refresh()->status);
        $this->assertSame(1, $r->stats['answered']);

        // by hand: a keyword, and who links to the competitors of a site never researched
        $this->travel(1)->days();
        SeoSetting::for($admin->id)->update(['autoResearch' => false]);
        SeoUbItem::query()->delete();
        $this->ubCalls = [];
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'organic rice', 'siteId' => $site->id])->assertOk()->assertJsonPath('message', 'Asking Ubersuggest. The answer is here in a moment.');
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'keyword_ideas', 'query' => 'organic rice', 'siteId' => $site->id])->assertOk()->assertJsonPath('message', 'That look-up is already on its way.');
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'backlink_opportunities', 'siteId' => $site->id])->assertOk();
        $this->actingAs($admin)->postJson('/seo-research-queue', ['kind' => 'competitors', 'query' => 'nope'])->assertStatus(422);
        UbResearch::work();
        $this->assertSame(['travelph.com', 'beachhopper.ph', 'bignews.ph', 'smallblog.ph'], array_column($this->asked('backlink_opportunity')[0]['positive_targets'], 'target'));
        $data = $this->actingAs($admin)->getJson('/seo-research-data?tab=keyword&siteId=' . $site->id)->assertOk();
        $this->assertContains('organic rice price', collect($data->json('data.rows'))->pluck('keyword')->all());
        $this->assertSame(['done', 'done'], collect($data->json('data.jobs'))->take(2)->pluck('status')->all());

        // someone else's research is not theirs to read
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson('/seo-research-report?id=' . $r->id)->assertStatus(404);
        $this->actingAs($other)->postJson('/seo-research-start', ['siteId' => $site->id])->assertStatus(404);
        $this->assertFalse($this->actingAs($other)->getJson('/seo-research-auto')->json('data.ub.connected'));
    }
}
