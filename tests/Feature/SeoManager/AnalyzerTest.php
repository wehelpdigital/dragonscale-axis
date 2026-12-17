<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Support\RgDb;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * One whole check of a TouristGuide.ph site: the sitemap and pages, Search Console, GA4, the
 * tracked keywords and Claude, all faked. It must find the problems the data shows, propose
 * fixes, mark the TouristGuide.ph keyword page as fixable here, and on the next check close
 * what was fixed.
 */
class AnalyzerTest extends SeoTestCase
{
    private const BASE = 'https://touristguide.ph';
    private bool $fixed = false;
    private bool $googleDown = false;
    private array $aiInput = [];

    private function fakeEverything(bool $withAi = true): void
    {
        $base = self::BASE;
        [$prevFrom] = Analyzer::gscRange(1);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),

            'www.googleapis.com/webmasters/v3/sites/*' => function (Request $r) use ($base, $prevFrom) {
                if ($this->googleDown) {
                    return Http::response(['error' => ['code' => 503, 'message' => 'The service is currently unavailable.']], 503);
                }
                $dims = $r['dimensions'] ?? [];
                $prev = $r['startDate'] === $prevFrom;
                $page = $base . '/batangas-resorts';
                $rows = match ($dims) {
                    ['date'] => [
                        ['keys' => ['2026-12-13'], 'clicks' => 2, 'impressions' => 110, 'ctr' => 0.018, 'position' => 6.0],
                        ['keys' => ['2026-12-14'], 'clicks' => 1, 'impressions' => 95, 'ctr' => 0.0105, 'position' => 6.4],
                    ],
                    ['page'] => [['keys' => [$page], 'clicks' => $prev ? 100 : 40, 'impressions' => 3000, 'ctr' => $prev ? 0.033 : 0.0133, 'position' => 6.2]],
                    ['query'] => [['keys' => ['resorts in batangas'], 'clicks' => $prev ? 100 : 40, 'impressions' => 3000, 'ctr' => 0.0133, 'position' => $prev ? 5.1 : 6.2]],
                    ['query', 'page'] => [['keys' => ['resorts in batangas', $page], 'clicks' => 40, 'impressions' => 3000, 'ctr' => 0.0133, 'position' => 6.2]],
                    default => [],
                };

                return Http::response(['rows' => $rows]);
            },

            'analyticsdata.googleapis.com/*' => function (Request $r) {
                if ($this->googleDown) {
                    return Http::response(['error' => ['code' => 503, 'message' => 'The service is currently unavailable.']], 503);
                }
                $dims = array_column($r['dimensions'], 'name');
                $metrics = array_column($r['metrics'], 'name');
                $data = match ($dims) {
                    ['date'] => [['20261214', ['sessions' => 60, 'totalUsers' => 50, 'engagedSessions' => 15, 'engagementRate' => 0.25, 'userEngagementDuration' => 600, 'screenPageViews' => 90, 'keyEvents' => 1]]],
                    ['landingPage'] => [
                        ['/batangas-resorts', ['sessions' => 120, 'engagementRate' => 0.2, 'userEngagementDuration' => 1200, 'bounceRate' => 0.8, 'keyEvents' => 0]],
                        ['(not set)', ['sessions' => 300, 'engagementRate' => 0.01, 'userEngagementDuration' => 3, 'bounceRate' => 0.99, 'keyEvents' => 0]],
                    ],
                    ['sessionDefaultChannelGroup'] => [['Organic Search', ['sessions' => 100, 'engagementRate' => 0.3]], ['Direct', ['sessions' => 20, 'engagementRate' => 0.5]]],
                    default => [],
                };

                return Http::response([
                    'dimensionHeaders' => array_map(fn ($d) => ['name' => $d], $dims),
                    'metricHeaders' => array_map(fn ($m) => ['name' => $m, 'type' => 'TYPE_FLOAT'], $metrics),
                    'rows' => array_map(fn ($row) => [
                        'dimensionValues' => [['value' => $row[0]]],
                        'metricValues' => array_map(fn ($m) => ['value' => (string) ($row[1][$m] ?? 0)], $metrics),
                    ], $data),
                ]);
            },

            'api.anthropic.com/*' => function (Request $r) {
                $this->aiInput = json_decode($r['messages'][0]['content'], true);
                $issues = [];
                foreach ($this->aiInput['issues'] as $i) {
                    if ($i['code'] === 'title_short') {
                        $issues[] = ['id' => $i['id'], 'proposedValue' => 'Resorts in Batangas: Best Beach and Pool Stays for 2026', 'instructions' => ''];
                    }
                }

                return Http::response(self::claudeAnswer([
                    'summary' => 'Batangas resorts brings most visits but people leave quickly.',
                    'actions' => [['title' => 'Rewrite the Batangas page title', 'why' => '3,000 people saw it, 40 clicked.', 'impact' => 'high', 'effort' => 'small', 'issueIds' => array_column($issues, 'id')]],
                    'keywords' => [['keyword' => 'resorts in batangas', 'verdict' => 'leave', 'note' => 'The page lists no prices.']],
                    'issues' => $issues,
                ]));
            },

            $base . '/sitemap.xml' => Http::response(self::sitemap([$base . '/batangas-resorts', $base . '/la-union', $base . '/blog/thin-post'])),
            $base . '/batangas-resorts' => fn () => $this->fixed
                ? Http::response(self::html('Resorts in Batangas: Best Beach and Pool Stays for 2026', str_repeat('Batangas resorts with prices. ', 5)))
                : Http::response(self::html('Resorts', null)),
            $base . '/la-union' => fn () => $this->fixed ? Http::response(self::html('La Union: where to surf, eat and stay this year', str_repeat('La Union surf guide. ', 6))) : Http::response('Not found', 404),
            $base . '/blog/thin-post' => Http::response(self::html('A short post about beaches in the Philippines', str_repeat('Beaches near Manila. ', 6), 'Beaches', 40, [$base . '/broken-page', $base . '/batangas-resorts'])),
            $base . '/broken-page' => Http::response('', 404),
        ]);

        if ($withAi) {
            $this->withClaude();
        }
    }

    private function tgSite(): SeoSite
    {
        $this->withGoogle();

        return $this->site('touristguideph', self::BASE, ['gscProperty' => 'sc-domain:touristguide.ph', 'ga4PropertyId' => '412345678']);
    }

    public function test_a_check_finds_the_problems_the_data_shows_and_claude_proposes_the_fixes(): void
    {
        $admin = $this->admin();
        $site = $this->tgSite();
        $pageId = RgDb::table('rg_seo_pages')->insertGetId(['slug' => 'batangas-resorts', 'meta_title' => 'Resorts']);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'resorts in batangas', 'volume' => 9900, 'targetUrl' => self::BASE . '/batangas-resorts', 'delete_status' => 'active']);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'hotels in baguio', 'volume' => 4400, 'delete_status' => 'active']);
        $this->fakeEverything();

        $this->actingAs($admin)->postJson('/seo-sites-analyze', ['id' => $site->id])->assertOk();
        $this->artisan('seo:work')->assertExitCode(0);

        $run = SeoRun::where('siteId', $site->id)->latest('id')->first();
        $this->assertSame(SeoRun::DONE, $run->status, (string) $run->error);
        foreach (['crawl', 'gsc', 'ga', 'keywords', 'issues', 'ai'] as $step) {
            $this->assertSame('done', $run->steps[$step]['state'] ?? null, $step . ': ' . json_encode($run->steps[$step] ?? null));
        }
        $this->assertSame('skipped', $run->steps['ubersuggest']['state']);
        $this->assertSame('Batangas resorts brings most visits but people leave quickly.', $run->summary);
        $this->assertSame('Rewrite the Batangas page title', $run->actions[0]['title']);

        $codes = SeoIssue::where('siteId', $site->id)->pluck('code')->all();
        foreach (['title_short', 'desc_missing', 'http_error', 'thin_content', 'broken_links', 'low_ctr', 'losing_clicks', 'striking_distance', 'high_leave', 'keyword_leave', 'keyword_not_ranking'] as $code) {
            $this->assertContains($code, $codes, $code . ' was not found (found: ' . implode(', ', $codes) . ')');
        }
        // GA4's "(not set)" landing page is not a page
        $this->assertSame(1, SeoIssue::where('code', 'high_leave')->count());
        $this->assertSame(self::BASE . '/batangas-resorts', SeoIssue::where('code', 'high_leave')->value('url'));

        // the keyword page's title can be changed here; the 404 page cannot
        $title = SeoIssue::where('code', 'title_short')->first();
        $this->assertSame('auto', $title->fixType);
        $this->assertSame('touristguideph.rg_seo_pages', $title->fixer);
        $this->assertSame('Resorts', $title->currentValue);
        $this->assertSame('Resorts in Batangas: Best Beach and Pool Stays for 2026', $title->proposedValue);
        $this->assertSame('ai', $title->proposedBy);
        $this->assertSame('manual', SeoIssue::where('code', 'http_error')->value('fixType'));
        $this->assertSame('auto', SeoIssue::where('code', 'desc_missing')->value('fixType'));
        $this->assertNull(SeoIssue::where('code', 'thin_content')->value('fixField'));

        // Claude was given the data, never the keys
        $this->assertSame('TouristGuide.ph', $this->aiInput['site']['business']);
        $this->assertSame(40, $this->aiInput['searchConsole28Days']['clicks']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'anthropic') && str_contains($r->body(), 'PRIVATE KEY'));

        // the numbers are kept for the charts
        $this->assertSame(2, (int) SeoDaily::where('siteId', $site->id)->where('day', '2026-12-13')->value('gscClicks'));
        $this->assertSame(60, (int) SeoDaily::where('siteId', $site->id)->where('day', '2026-12-14')->value('gaSessions'));
        $kw = SeoKeyword::where('keyword', 'resorts in batangas')->first();
        $this->assertEqualsWithDelta(6.2, (float) $kw->position, 0.001);
        $this->assertEqualsWithDelta(5.1, (float) $kw->previousPosition, 0.001);
        $this->assertSame(1, SeoKeywordPosition::where('keywordId', $kw->id)->count());
        $this->assertSame(3, SeoPage::where('siteId', $site->id)->count());
        $site->refresh();
        $this->assertNotNull($site->score);
        $this->assertLessThan(100, $site->score);
        $this->assertSame('ok', $site->gscStatus);
        $this->assertSame('ok', $site->gaStatus);
        $rel = collect($run->stats['relations'])->firstWhere('query', 'resorts in batangas');
        $this->assertSame('leave', $rel['verdict']);

        // Approve applies the AI's title to the page TouristGuide.ph reads
        $this->actingAs($admin)->postJson('/seo-issues-approve', ['id' => $title->id])->assertOk()->assertJsonPath('data.applied', true);
        $this->assertSame('Resorts in Batangas: Best Beach and Pool Stays for 2026', RgDb::table('rg_seo_pages')->where('id', $pageId)->value('meta_title'));

        // the pages and reports read it all
        $this->actingAs($admin)->getJson('/seo-site-data?id=' . $site->id)->assertOk()->assertJsonPath('success', true);
        $this->actingAs($admin)->getJson('/seo-reports-data?range=28')->assertOk()->assertJsonPath('success', true);
        $this->actingAs($admin)->getJson('/seo-reports-data?range=90&siteId=' . $site->id)->assertOk();
        $this->actingAs($admin)->getJson('/seo-pipeline-data')->assertOk()->assertJsonPath('success', true);
        $this->actingAs($admin)->getJson('/seo-run-status?id=' . $run->id)->assertOk()->assertJsonPath('data.status', SeoRun::DONE);
    }

    public function test_the_next_check_closes_what_was_fixed_brings_back_what_returned_and_leaves_dismissed_alone(): void
    {
        $site = $this->tgSite();
        $this->fakeEverything(false);
        Analyzer::queue($site, 'manual');
        Analyzer::work();

        $notFound = SeoIssue::where('code', 'http_error')->first();
        $thin = SeoIssue::where('code', 'thin_content')->first();
        $thin->update(['status' => SeoIssue::DISMISSED]);
        $notFoundId = $notFound->id;

        $this->fixed = true;
        $this->travel(1)->days();
        Analyzer::queue($site, 'manual');
        Analyzer::work();

        $this->assertSame(SeoIssue::GONE, SeoIssue::find($notFoundId)->status);
        $this->assertSame(SeoIssue::GONE, SeoIssue::where('code', 'title_short')->value('status'));
        $this->assertSame(SeoIssue::DISMISSED, $thin->fresh()->status);   // still there, still dismissed

        // the page breaks again: the same problem comes back open
        $this->fixed = false;
        $this->travel(1)->days();
        Analyzer::queue($site, 'manual');
        Analyzer::work();
        $back = SeoIssue::find($notFoundId);
        $this->assertSame(SeoIssue::OPEN, $back->status);
        $this->assertStringContainsString('came back', $back->detail);
        $this->assertSame(1, SeoIssue::where('code', 'http_error')->count());
    }

    public function test_problems_from_a_source_that_did_not_answer_stay_open(): void
    {
        $site = $this->tgSite();
        $this->fakeEverything(false);
        Analyzer::queue($site, 'manual');
        Analyzer::work();
        $lowCtr = SeoIssue::where('code', 'low_ctr')->first();
        $leave = SeoIssue::where('code', 'high_leave')->first();
        $this->assertSame(SeoIssue::OPEN, $lowCtr->status);

        // next day Google is down: what only Google shows is not "gone"
        $this->googleDown = true;
        $this->travel(1)->days();
        $run = Analyzer::queue($site, 'manual');
        Analyzer::work();
        $run->refresh();

        $this->assertSame(SeoRun::DONE, $run->status, (string) $run->error);
        $this->assertSame('failed', $run->steps['gsc']['state']);
        $this->assertSame('failed', $run->steps['ga']['state']);
        $this->assertSame(SeoIssue::OPEN, $lowCtr->fresh()->status);
        $this->assertSame(SeoIssue::OPEN, $leave->fresh()->status);
        $this->assertSame('error', $site->fresh()->gscStatus);
    }

    public function test_without_google_or_claude_the_check_still_reads_the_pages_and_says_what_it_skipped(): void
    {
        $site = $this->site('johntugare', 'https://johntugare.com');
        Http::fake([
            'johntugare.com/sitemap.xml' => Http::response('', 404),
            'johntugare.com/' => Http::response(self::html(null, null, 'John', 500)),
        ]);
        $run = Analyzer::queue($site, 'manual');
        Analyzer::work();
        $run->refresh();

        $this->assertSame(SeoRun::DONE, $run->status, (string) $run->error);
        $this->assertSame('skipped', $run->steps['gsc']['state']);
        $this->assertSame('skipped', $run->steps['ga']['state']);
        $this->assertSame('skipped', $run->steps['ai']['state']);
        $this->assertNotEmpty($run->summary);   // the rules' own summary
        $issue = SeoIssue::where('code', 'title_missing')->first();
        $this->assertSame('manual', $issue->fixType);   // johntugare.com's pages are not kept here
        $this->assertSame('https://johntugare.com/', $issue->url);
    }

    public function test_a_queued_check_is_taken_once_and_a_stuck_one_is_failed(): void
    {
        $site = $this->site('johntugare', 'https://johntugare.com');
        $a = Analyzer::queue($site, 'manual');
        $b = Analyzer::queue($site, 'daily');
        $this->assertSame($a->id, $b->id);

        $a->update(['status' => SeoRun::RUNNING, 'startedAt' => now()->subMinutes(40)]);
        Analyzer::work();
        $this->assertSame(SeoRun::FAILED, $a->fresh()->status);

        // a run another worker already took is left alone
        $c = Analyzer::queue($site, 'manual');
        $c->update(['status' => SeoRun::RUNNING, 'startedAt' => now()]);
        (new Analyzer($c->fresh()))->handle();
        $this->assertSame(SeoRun::RUNNING, $c->fresh()->status);
    }
}
