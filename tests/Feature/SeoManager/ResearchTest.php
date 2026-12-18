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
use App\Modules\SeoManager\Services\Ubersuggest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The automatic Ubersuggest research: one button (or by itself, every few days), every look-up
 * queued for the SEO Helper, each answer kept as what it is, the competitors' pages looked up
 * next, then the AI (or the rules) reading it all together: a report, growth to-dos, keywords
 * tracked.
 */
class ResearchTest extends SeoTestCase
{
    private const HOST = 'touristguide.ph';
    private const UB = 'https://app.neilpatel.com';

    private function token(): string
    {
        return $this->actingAs($this->admin())->postJson('/seo-settings-ext-key')->assertOk()->json('data.token');
    }

    private function ext(string $token): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'X-Agent-Version' => '1.0.0', 'Accept' => 'application/json']);
    }

    /** What Ubersuggest's pages load for each look-up (a made-up but realistic shape). */
    private static function answers(string $kind, string $query): array
    {
        $kw = fn (array $words) => json_encode(['data' => ['suggestions' => array_map(fn ($w) => ['keyword' => $w[0], 'searchVolume' => $w[1], 'seoDifficulty' => $w[2], 'cpc' => '0.30'], $words)]]);

        return match ($kind) {
            'domain_overview' => [
                ['/api/domain_overview?domain=' . $query, json_encode(['domain' => $query, 'organicTraffic' => 5400, 'organicKeywords' => 812, 'domainAuthority' => 24, 'backlinks' => 1310, 'refDomains' => 140])],
                // the overview page also loads the site's ranking keywords (an answer whose address says nothing)
                ['/api/v2/list?id=77', $kw([['beach resorts batangas', 2900, 38], ['tourist spots in batangas', 1900, 30]])],
                ['/api/flags', json_encode(['features' => ['newNav' => true], 'note' => 'nothing to see here at all, really nothing'])],
            ],
            'competitors' => [
                ['/api/competitors?domain=' . $query, json_encode(['competitors' => [
                    ['domain' => 'facebook.com', 'organicTraffic' => 9000000, 'domainAuthority' => 96],
                    ['domain' => 'www.' . self::HOST, 'organicTraffic' => 5400, 'domainAuthority' => 24],
                    ['domain' => 'travelph.com', 'organicTraffic' => 42000, 'domainAuthority' => 41],
                    ['domain' => 'beachhopper.ph', 'organicTraffic' => 18000, 'domainAuthority' => 33],
                    ['domain' => 'smallblog.ph', 'organicTraffic' => 900, 'domainAuthority' => 12],
                ]])],
                // the competitors page loads the site's keywords too: they are keywords, not competitors
                ['/api/v2/list?id=78', $kw([['batangas day tour', 1300, 25]])],
            ],
            'top_pages' => [['/api/top_pages?domain=' . $query, json_encode(['pages' => [
                ['url' => 'https://' . $query . '/anilao-diving-guide', 'estimatedVisits' => 3200],
                ['url' => 'https://' . $query . '/calatagan-beaches', 'estimatedVisits' => 1500],
            ]])]],
            'backlinks' => [['/api/backlinks?domain=' . $query, json_encode(['backlinks' => [
                ['sourceUrl' => 'https://news.ph/top-beaches', 'domainAuthority' => 55],
                ['sourceUrl' => 'https://blog.example.ph/trip', 'domainAuthority' => 18],
            ]])]],
            'backlink_opportunities' => [['/api/backlink_opportunity?domain=' . $query, json_encode(['opportunities' => [
                ['sourceUrl' => 'https://lakwatsero.ph/best-resorts', 'domainAuthority' => 47],
                ['sourceUrl' => 'https://pinoytravel.ph/batangas', 'domainAuthority' => 39],
            ]])]],
            'keyword_ideas' => [['/api/keyword_suggestions?keyword=' . rawurlencode($query), $kw([
                ['anilao diving resort', 880, 22], ['calatagan beach resort', 1600, 31], ['batangas private resort', 2400, 44],
                ['batangas beach resort with pool', 720, 60], [$query . ' price', 40, 10], ['tiny search', 10, 5],
            ])]],
            default => [],
        };
    }

    /** Play the extension: take each queued look-up, send what its page loads, say it is done. */
    private function runExtension(string $token, int $max = 30): array
    {
        $ran = [];
        for ($i = 0; $i < $max; $i++) {
            $this->travel(80)->seconds();
            $this->actingAs($this->admin())->getJson('/seo-research-auto')->assertOk();   // the page moves the research on
            $job = $this->ext($token)->getJson('/api/seo-ext/v1/next')->assertOk()->json('data.job');
            if (!$job) {
                break;
            }
            foreach (self::answers($job['kind'], $job['query']) as [$api, $body]) {
                $this->ext($token)->postJson('/api/seo-ext/v1/capture', ['pageUrl' => $job['url'], 'apiUrl' => self::UB . $api, 'body' => $body, 'jobId' => $job['id']])->assertOk();
            }
            $this->ext($token)->postJson('/api/seo-ext/v1/done', ['jobId' => $job['id'], 'ok' => true])->assertOk();
            $ran[] = $job['kind'] . ':' . $job['query'];
        }
        $this->actingAs($this->admin())->getJson('/seo-research-auto')->assertOk();

        return $ran;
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

    public function test_each_answer_is_kept_as_what_it_is_even_in_a_look_ups_tab(): void
    {
        $token = $this->token();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $job = Ubersuggest::queue($admin->id, $site, 'competitors', self::HOST);
        $job->update(['status' => SeoExtJob::SENT, 'sentAt' => now()]);
        foreach (self::answers('competitors', self::HOST) as [$api, $body]) {
            $this->ext($token)->postJson('/api/seo-ext/v1/capture', ['pageUrl' => $job->url, 'apiUrl' => self::UB . $api, 'body' => $body, 'jobId' => $job->id])->assertOk();
        }
        $this->assertSame(['batangas day tour'], SeoUbItem::where('kind', 'keyword')->pluck('keyword')->all(), 'the page\'s keyword list stays keywords');
        $this->assertSame(self::HOST, SeoUbItem::where('kind', 'keyword')->value('query'), 'keywords the site ranks for');
        $this->assertSame(5, SeoUbItem::where('kind', 'competitor')->count());

        // an overview: no list, but its numbers are kept; an answer with no SEO numbers is not
        $ov = Ubersuggest::queue($admin->id, $site, 'domain_overview', self::HOST);
        foreach (self::answers('domain_overview', self::HOST) as [$api, $body]) {
            $this->ext($token)->postJson('/api/seo-ext/v1/capture', ['pageUrl' => $ov->url, 'apiUrl' => self::UB . $api, 'body' => $body, 'jobId' => $ov->id])->assertOk();
        }
        $caps = SeoUbCapture::where('jobId', $ov->id)->get();
        $this->assertSame(['domain_overview', 'domain_overview'], $caps->pluck('kind')->all(), 'the flags answer is not kept');
        $numbers = Ubersuggest::numbers(json_decode($caps->first()->payload, true));
        $this->assertSame(['organicTraffic' => 5400, 'organicKeywords' => 812, 'domainAuthority' => 24, 'backlinks' => 1310, 'refDomains' => 140], $numbers);
        $this->assertSame(0, SeoUbItem::where('kind', 'competitor')->whereIn('captureId', $caps->pluck('id'))->count(), 'keywords never become competitors');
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
        $token = $this->token();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'batangas resort', 'volume' => 5000, 'position' => 14.2, 'source' => 'csv', 'delete_status' => 'active']);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'beach in batangas', 'volume' => 3000, 'source' => 'csv', 'delete_status' => 'active']);

        $res = $this->actingAs($admin)->postJson('/seo-research-start', ['siteId' => $site->id])->assertOk();
        $this->assertStringStartsWith('Research started.', $res->json('message'));
        $r = SeoResearch::findOrFail($res->json('data.id'));
        $this->assertSame(['batangas resort', 'beach in batangas'], $r->plan['seeds'], 'the main searches: tracked keywords with the most searches');
        $this->assertEqualsCanonicalizing(
            ['domain_overview:' . self::HOST, 'competitors:' . self::HOST, 'top_pages:' . self::HOST, 'backlinks:' . self::HOST, 'backlink_opportunities:' . self::HOST, 'keyword_ideas:batangas resort', 'keyword_ideas:beach in batangas'],
            SeoExtJob::where('researchId', $r->id)->get()->map(fn ($j) => $j->kind . ':' . $j->query)->all()
        );
        // pressing it again does not queue it twice
        $this->actingAs($admin)->postJson('/seo-research-start', ['siteId' => $site->id])->assertOk()->assertJsonPath('message', 'A research of this site is already on its way.');

        $ran = $this->runExtension($token);
        $this->assertContains('top_pages:travelph.com', $ran, 'the biggest real competitors are looked at closer');
        $this->assertContains('top_pages:beachhopper.ph', $ran);
        $this->assertNotContains('top_pages:facebook.com', $ran);
        $this->assertCount(9, $ran);
        $this->assertSame(SeoResearch::ANALYZING, $r->refresh()->status);
        $this->assertSame(['travelph.com', 'beachhopper.ph'], $r->plan['competitors']);

        $this->artisan('seo:work')->assertExitCode(0);
        $r->refresh();
        $this->assertSame(SeoResearch::DONE, $r->status, (string) $r->error);
        $this->assertStringContainsString('5,400 visits', $r->summary);
        $this->assertStringContainsString('SEO Manager', $r->aiSource);

        // the AI got everything at once: the overview's numbers, competitors' pages, ideas, opportunities
        $this->assertCount(1, $sent);
        $prompt = $sent[0]['messages'][0]['content'];
        foreach (['"organicTraffic":5400', 'travelph.com/anilao-diving-guide', 'calatagan beach resort', 'lakwatsero.ph', 'batangas day tour', '"position":14.2'] as $needle) {
            $this->assertStringContainsString($needle, $prompt, $needle);
        }
        $this->assertSame('json_schema', $sent[0]['output_config']['format']['type']);

        // Ubersuggest's numbers, never the AI's, on the keywords
        $gap = collect($r->report['keywordGaps'])->firstWhere('keyword', 'calatagan beach resort');
        $this->assertSame(1600, $gap['volume']);
        $this->assertSame(31, $gap['difficulty']);
        $this->assertSame(47, $r->report['linkBuilding'][0]['authority']);

        // to-dos in Problems, as growth ideas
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
        $this->assertSame(9, $auto->json('data.sites.0.research.progress.done'));

        // the site page: its own top pages apart from the competitors'
        $data = $this->actingAs($admin)->getJson('/seo-site-data?id=' . $site->id)->assertOk();
        $this->assertSame(['https://touristguide.ph/anilao-diving-guide', 'https://touristguide.ph/calatagan-beaches'], collect($data->json('data.ubersuggest.topPages'))->pluck('url')->all());
        $this->assertCount(4, $data->json('data.ubersuggest.competitorPages'));
        $this->assertSame('done', $data->json('data.research.status'));

        // the next research: what it no longer recommends is closed, what the admin dismissed stays dismissed
        $todos->firstWhere('code', 'ub_link_target')->update(['status' => SeoIssue::DISMISSED]);
        $answer['keywordGaps'] = [$answer['keywordGaps'][1]];
        $answer['quickWins'] = [];
        $this->travel(1)->days();
        $r2 = UbResearch::start($site->refresh());
        $this->runExtension($token);
        UbResearch::work();
        $this->assertSame(SeoResearch::DONE, $r2->refresh()->status);
        $this->assertSame(SeoIssue::GONE, $cal->refresh()->status);
        $this->assertSame(SeoIssue::GONE, SeoIssue::where('siteId', $site->id)->where('code', 'ub_quick_win')->value('status'));
        $this->assertSame(SeoIssue::DISMISSED, SeoIssue::where('siteId', $site->id)->where('code', 'ub_link_target')->value('status'));
        $this->assertSame(SeoIssue::OPEN, SeoIssue::where('siteId', $site->id)->where('subject', 'anilao diving resort')->where('code', 'ub_keyword_gap')->value('status'));
    }

    public function test_without_claude_the_rules_write_the_report_and_fresh_look_ups_are_reused(): void
    {
        $token = $this->token();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $r = UbResearch::start($site);
        $this->assertSame(['touristguide'], $r->plan['seeds'], 'no keywords, no Search Console: the site\'s name');
        $this->runExtension($token);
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
        $this->assertSame(['batangas private resort', 'calatagan beach resort'], $again->plan['seeds']);
        $this->assertSame(['keyword_ideas:batangas private resort', 'keyword_ideas:calatagan beach resort'],
            SeoExtJob::whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->orderBy('id')->get()->map(fn ($j) => $j->kind . ':' . $j->query)->all());
        $this->assertSame($before + 2, SeoExtJob::count());
        $this->assertSame(9, SeoExtJob::where('researchId', $again->id)->count(), 'the 7 answered look-ups are its own now too');
        $this->assertTrue($again->plan['chained'], 'the competitors were in already');
    }

    public function test_research_runs_by_itself_one_site_at_a_time_while_the_helper_is_on(): void
    {
        $token = $this->token();
        $admin = $this->admin();
        $a = $this->site('touristguideph', 'https://' . self::HOST);
        $b = $this->site('anisenso', 'https://anee.io');

        // the helper is off: nothing starts
        $this->assertNull(UbResearch::autoStart());
        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertOk();

        $first = UbResearch::autoStart();
        $this->assertSame($a->id, (int) $first->siteId);
        $this->assertSame('auto', $first->trigger);
        $this->assertNull(UbResearch::autoStart(), 'one at a time');

        $first->update(['status' => SeoResearch::DONE]);
        SeoExtJob::query()->update(['status' => SeoExtJob::DONE]);
        $second = UbResearch::autoStart();
        $this->assertSame($b->id, (int) $second->siteId);
        $second->update(['status' => SeoResearch::DONE]);
        $this->assertNull(UbResearch::autoStart(), 'both researched within the week');

        // after "every N days", the oldest first; never while switched off
        $this->travel(8)->days();
        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertOk();
        SeoSetting::for($admin->id)->update(['autoResearch' => false]);
        $this->assertNull(UbResearch::autoStart());
        SeoSetting::for($admin->id)->update(['autoResearch' => true, 'researchDays' => 7]);
        $third = UbResearch::autoStart();
        $this->assertSame($a->id, (int) $third->siteId);

        // nobody answers for hours: it fails with a reason, and is not retried every minute
        $this->travel(7)->hours();
        $this->ext($token)->getJson('/api/seo-ext/v1/ping')->assertOk();
        UbResearch::work();   // seo:work: moves it on, then starts the next one that is due
        $third->refresh();
        $this->assertSame(SeoResearch::FAILED, $third->status);
        $this->assertStringContainsString('SEO Helper', $third->error);
        $fourth = SeoResearch::orderByDesc('id')->first();
        $this->assertNotSame($third->id, $fourth->id);
        $this->assertSame($b->id, (int) $fourth->siteId, 'the failed site waits a day; the other one is due');
        $this->assertSame(SeoResearch::COLLECTING, $fourth->status);
    }

    public function test_analyze_now_and_the_pages(): void
    {
        $token = $this->token();
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://' . self::HOST);
        $this->actingAs($admin)->get('/seo-research')->assertOk()->assertSee('Automatic research')->assertSee('Research every site now')->assertSee('Look up something else by hand');

        $this->actingAs($admin)->postJson('/seo-research-start', ['all' => 1])->assertOk()->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Research started for 1 site(s).'));
        $r = SeoResearch::firstOrFail();
        // nothing in yet: analyzing now is refused with a reason
        $this->actingAs($admin)->postJson('/seo-research-finish', ['id' => $r->id])->assertOk()->assertJsonPath('message', 'Nothing had come in yet, so there is nothing to analyze.');
        $this->assertSame(SeoResearch::FAILED, $r->refresh()->status);

        // one answer in: "Analyze now" stops waiting for the rest
        $this->travel(2)->days();
        $r = UbResearch::start($site->refresh());
        $this->runExtension($token, 1);
        $this->actingAs($admin)->postJson('/seo-research-finish', ['id' => $r->id])->assertOk();
        $this->assertSame(SeoResearch::ANALYZING, $r->refresh()->status);
        $this->assertSame(0, SeoExtJob::where('researchId', $r->id)->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->count());
        UbResearch::work();
        $this->assertSame(SeoResearch::DONE, $r->refresh()->status);
        $this->assertSame(1, $r->stats['answered']);

        // someone else's research is not theirs to read
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson('/seo-research-report?id=' . $r->id)->assertStatus(404);
        $this->actingAs($other)->postJson('/seo-research-start', ['siteId' => $site->id])->assertStatus(404);
    }
}
