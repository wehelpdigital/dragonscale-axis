<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\FixImpact;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Reports > Fix impact: Google and visitors before and after the problems were fixed, for the
 * whole site (seo_daily) and each fixed page (one cached Search Console query per site).
 * "Today" is 2026-12-18 (SeoTestCase::NOW), so the default 28 days are 2026-11-20 .. 2026-12-17.
 */
class FixImpactTest extends SeoTestCase
{
    private int $fp = 0;

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/seo-reports-impact')->assertRedirect();
    }

    public function test_the_reports_page_has_the_fix_impact_tab(): void
    {
        $admin = $this->admin();
        $page = $this->actingAs($admin)->get('/seo-reports')->assertOk()->getContent();
        $this->assertStringContainsString('data-tab="impact"', $page);
        $this->assertMatchesRegularExpression('/id="rp-impact" role="tabpanel"\s+hidden/', $page);
        $this->assertStringContainsString('/seo-reports-impact', $page);

        $page = $this->actingAs($admin)->get('/seo-reports?tab=impact')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="rp-overview" role="tabpanel"\s+hidden/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="rp-impact" role="tabpanel"\s+hidden/', $page);
        $this->assertMatchesRegularExpression('/class="nav-link active" data-tab="impact"/', $page);
    }

    public function test_no_fixes_says_so_and_points_at_the_last_one(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-09-01 15:00:00']);

        $d = $this->actingAs($admin)->getJson('/seo-reports-impact?range=28')->assertOk()->assertJsonPath('success', true)->json('data');
        $this->assertSame(0, $d['fixes']['total']);
        $this->assertNull($d['site']);
        $this->assertSame('2026-09-01', $d['lastFixEver']);
        $this->assertSame('none', $d['pages']['status']);
        $this->assertStringContainsString('No problems were fixed between 20 Nov and 17 Dec', $d['summary']);
        $this->assertStringContainsString('The last fix was on 1 Sep 2026', $d['summary']);
        $this->assertCount(28, $d['daily']);
    }

    public function test_the_whole_site_before_and_after_the_first_fix(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        // Search Console has days up to 14 Dec; before the fix on 25 Nov: 10 clicks, 1000 seen, position 12; after: 15, 1200, 9
        for ($d = Carbon::parse('2026-10-01'); $d->lte(Carbon::parse('2026-12-14')); $d->addDay()) {
            $after = $d->toDateString() > '2026-11-25';
            $on = $d->toDateString() === '2026-11-25';
            SeoDaily::create(['siteId' => $site->id, 'day' => $d->toDateString(),
                'gscClicks' => $on ? 99 : ($after ? 15 : 10), 'gscImpressions' => $after ? 1200 : 1000, 'gscCtr' => 0.01, 'gscPosition' => $after ? 9 : 12,
                'gaSessions' => $after ? 30 : 20, 'gaUsers' => 10, 'gaEngagedSessions' => $after ? 18 : 10, 'gaEngagementRate' => 0.5, 'gaAvgEngagementSec' => 40]);
        }
        $applied = $this->issue($site, ['status' => SeoIssue::APPLIED, 'appliedAt' => '2026-11-25 14:00:00', 'url' => 'https://touristguide.ph/beaches', 'title' => 'Title too short']);
        $this->fixLog($applied, '2026-11-25 14:00:00');
        $this->fixLog($applied, '2026-11-27 09:00:00');                         // the same problem changed again: counted once
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-11-28 10:00:00', 'url' => 'https://touristguide.ph/la-union']);
        $undone = $this->issue($site, ['status' => SeoIssue::OPEN]);
        $this->fixLog($undone, '2026-11-30 10:00:00', '2026-12-01 10:00:00');      // undone: not a fix
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-11-29 10:00:00', 'delete_status' => 'deleted']);
        $other = $this->site('touristguideph', 'https://other.example', ['usersId' => $this->admin('someone@example.test')->id]);
        $this->issue($other, ['usersId' => $other->usersId, 'status' => SeoIssue::DONE, 'doneAt' => '2026-11-26 10:00:00']);

        $d = $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->json('data');

        $this->assertSame(['total' => 2, 'applied' => 1, 'done' => 1, 'first' => '2026-11-25', 'last' => '2026-11-28', 'pages' => 2,
            'days' => [['day' => '2026-11-25', 'applied' => 1, 'done' => 0], ['day' => '2026-11-28', 'applied' => 0, 'done' => 1]]], $d['fixes']);
        $s = $d['site'];
        $this->assertSame('2026-11-25', $s['pivot']);
        // after: 26 Nov .. 14 Dec (the last day with numbers) = 19 days; before: as many days before the fix
        $this->assertSame(['2026-11-26', '2026-12-14', 19], [$s['after']['from'], $s['after']['to'], $s['after']['days']]);
        $this->assertSame(['2026-11-06', '2026-11-24', 19], [$s['before']['from'], $s['before']['to'], $s['before']['days']]);
        $this->assertEquals([10, 1000, 0.01, 12, 20, 0.5], [$s['before']['clicks'], $s['before']['impressions'], $s['before']['ctr'], $s['before']['position'], $s['before']['sessions'], $s['before']['engagementRate']]);
        $this->assertEquals([15, 1200, 0.0125, 9, 30, 0.6], [$s['after']['clicks'], $s['after']['impressions'], $s['after']['ctr'], $s['after']['position'], $s['after']['sessions'], $s['after']['engagementRate']]);
        $this->assertEquals(['clicks' => 50, 'impressions' => 20, 'ctr' => 0.25, 'position' => 3, 'sessions' => 50, 'engagementRate' => 10], $s['changes']);
        $this->assertSame('better', $s['verdict']);
        $this->assertSame(0, $s['waitDays']);
        $this->assertStringContainsString('Since you fixed 2 problems (1 changed by DS AXIS, 1 by hand) from 25 Nov to 28 Nov', $d['summary']);
        $this->assertStringContainsString('Google clicks are up 50% a day (10 → 15)', $d['summary']);
        $this->assertStringContainsString('its average position improved by 3 places', $d['summary']);
        $this->assertStringContainsString('Visits are up 50% a day', $d['summary']);
        $this->assertStringContainsString('(19 days before against 19 days after, per day.)', $d['summary']);

        // the chart starts with the "before" days, even before the chosen dates
        $this->assertSame('2026-11-06', $d['range']['chartFrom']);
        $this->assertSame('2026-11-06', $d['daily'][0]['day']);
        $this->assertSame('2026-12-17', end($d['daily'])['day']);
        $this->assertNull(end($d['daily'])['clicks']);
        // no Google key: the page part says what to do
        $this->assertSame('no-google', $d['pages']['status']);
        $this->assertStringContainsString('Settings', $d['pages']['note']);

        // one site only, and another admin's site is not found
        $this->actingAs($admin)->getJson('/seo-reports-impact?siteId=' . $site->id)->assertOk()->assertJsonPath('data.fixes.total', 2);
        $this->actingAs($admin)->getJson('/seo-reports-impact?siteId=' . $other->id)->assertNotFound()->assertJsonPath('success', false);
    }

    public function test_a_drop_after_the_fixes_is_called_worse(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        for ($d = Carbon::parse('2026-10-20'); $d->lte(Carbon::parse('2026-12-14')); $d->addDay()) {
            $after = $d->toDateString() > '2026-11-22';
            SeoDaily::create(['siteId' => $site->id, 'day' => $d->toDateString(), 'gscClicks' => $after ? 8 : 10, 'gscImpressions' => 900, 'gscCtr' => 0.01, 'gscPosition' => 10]);
        }
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-11-22 10:00:00']);

        $d = $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->json('data');
        $this->assertSame('worse', $d['site']['verdict']);
        $this->assertEquals(-20, $d['site']['changes']['clicks']);
        $this->assertNull($d['site']['changes']['sessions']);                    // GA4 not connected
        $this->assertStringContainsString('Google clicks are down 20% a day', $d['summary']);
        $this->assertStringNotContainsString('Visits', $d['summary']);
    }

    public function test_too_early_after_a_recent_fix(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        for ($d = Carbon::parse('2026-11-01'); $d->lte(Carbon::parse('2026-12-14')); $d->addDay()) {
            SeoDaily::create(['siteId' => $site->id, 'day' => $d->toDateString(), 'gscClicks' => 10, 'gscImpressions' => 1000, 'gscCtr' => 0.01, 'gscPosition' => 12]);
        }
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-12-14 16:00:00']);

        $s = $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->json('data.site');
        $this->assertSame('early', $s['verdict']);
        $this->assertSame(0, $s['after']['days']);
        $this->assertSame(7, $s['waitDays']);
        $this->assertSame(7, $s['before']['days']);
        // the 7th day after the fix (21 Dec) plus Search Console's 3 days
        $this->assertSame('2026-12-24', $s['readyOn']);
        $summary = $this->actingAs($admin)->getJson('/seo-reports-impact')->json('data.summary');
        $this->assertStringContainsString('Look again around 24 Dec', $summary);
    }

    public function test_each_fixed_page_from_one_cached_search_console_query(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('touristguideph', 'https://touristguide.ph', ['gscProperty' => 'sc-domain:touristguide.ph']);
        $beaches = $this->issue($site, ['status' => SeoIssue::APPLIED, 'url' => 'https://touristguide.ph/beaches/', 'title' => 'Title too short']);
        $this->fixLog($beaches, '2026-11-20 09:00:00');
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-12-12 11:00:00', 'url' => 'https://touristguide.ph/', 'title' => 'No description']);

        // /beaches: 2 clicks, 100 seen, position 15 a day before 20 Nov; 5, 150, 8 after (Search Console has up to 15 Dec)
        $rows = [];
        for ($d = Carbon::parse('2026-10-23'); $d->lte(Carbon::parse('2026-12-15')); $d->addDay()) {
            $day = $d->toDateString();
            if ($day === '2026-11-20') {
                continue;
            }
            $after = $day > '2026-11-20';
            $rows[] = ['keys' => ['https://touristguide.ph/beaches', $day], 'clicks' => $after ? 5 : 2, 'impressions' => $after ? 150 : 100, 'ctr' => 0.02, 'position' => $after ? 8 : 15];
        }
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => $rows]),
        ]);

        $p = $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->json('data.pages');
        $this->assertSame('ok', $p['status']);
        $this->assertCount(2, $p['rows']);
        [$home, $b] = $p['rows'];                                                  // the newest fix first

        $this->assertSame(['/beaches', '2026-11-20', 'Title too short', 'applied'], [$b['path'], $b['day'], $b['fixes'][0]['title'], $b['fixes'][0]['how']]);
        $this->assertEquals([2, 100, 15], [$b['before']['clicks'], $b['before']['impressions'], $b['before']['position']]);
        $this->assertSame(['2026-11-21', '2026-12-15', 25], [$b['after']['from'], $b['after']['to'], $b['after']['days']]);
        $this->assertEquals([5, 150, 8], [$b['after']['clicks'], $b['after']['impressions'], $b['after']['position']]);
        $this->assertEquals(150, $b['changes']['clicks']);
        $this->assertEquals(7, $b['changes']['position']);
        $this->assertSame('better', $b['verdict']);
        $this->assertCount(54, $b['series']);                                      // 23 Oct .. 15 Dec
        $this->assertSame(['day' => '2026-11-20', 'clicks' => 0, 'impressions' => 0, 'position' => null], $b['series'][28]);

        $this->assertSame(['/', '2026-12-12', 'done'], [$home['path'], $home['day'], $home['fixes'][0]['how']]);
        $this->assertSame('early', $home['verdict']);
        $this->assertSame(3, $home['after']['days']);
        $this->assertSame(4, $home['waitDays']);
        $this->assertEquals(0, $home['before']['clicks']);

        // one query: pages by day, only the fixed pages, from 28 days before the first fix to Search Console's last day
        $sent = Http::recorded(fn (Request $r) => str_contains($r->url(), '/searchAnalytics/query'))->values();
        $this->assertCount(1, $sent);
        $body = $sent[0][0]->data();
        $this->assertStringContainsString('/sites/sc-domain%3Atouristguide.ph/searchAnalytics/query', $sent[0][0]->url());
        $this->assertSame(['2026-10-23', '2026-12-15', ['page', 'date']], [$body['startDate'], $body['endDate'], $body['dimensions']]);
        $filter = $body['dimensionFilterGroups'][0]['filters'][0];
        $this->assertSame(['page', 'includingRegex'], [$filter['dimension'], $filter['operator']]);
        $this->assertSame('^https?://[^/]+(|/beaches)/?([?#].*)?$', $filter['expression']);
        $re = '#' . str_replace('#', '\#', $filter['expression']) . '#';
        foreach (['https://touristguide.ph/beaches', 'https://www.touristguide.ph/beaches/', 'https://touristguide.ph/beaches?x=1', 'https://touristguide.ph/', 'https://touristguide.ph'] as $u) {
            $this->assertMatchesRegularExpression($re, $u);
        }
        foreach (['https://touristguide.ph/beaches-old', 'https://touristguide.ph/la-union', 'https://touristguide.ph/x/beaches'] as $u) {
            $this->assertDoesNotMatchRegularExpression($re, $u);
        }

        // cached: opening the tab again asks Google nothing
        $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->assertJsonPath('data.pages.rows.1.verdict', 'better');
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/searchAnalytics/query')));
    }

    public function test_days_search_console_has_not_filled_in_yet_are_left_out(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('touristguideph', 'https://touristguide.ph', ['gscProperty' => 'sc-domain:touristguide.ph']);
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-12-01 11:00:00', 'url' => 'https://touristguide.ph/beaches']);
        $rows = [];
        for ($d = Carbon::parse('2026-11-03'); $d->lte(Carbon::parse('2026-12-13')); $d->addDay()) {     // nothing after 13 Dec yet
            $rows[] = ['keys' => ['https://touristguide.ph/beaches', $d->toDateString()], 'clicks' => 4, 'impressions' => 100, 'ctr' => 0.04, 'position' => 7];
        }
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => $rows]),
        ]);

        $r = $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->json('data.pages.rows.0');
        $this->assertSame(['2026-12-02', '2026-12-13', 12], [$r['after']['from'], $r['after']['to'], $r['after']['days']]);
        $this->assertEquals(4, $r['after']['clicks']);                              // not pulled down by 14-15 Dec counted as 0
        $this->assertSame('same', $r['verdict']);
        $this->assertSame('2026-12-13', end($r['series'])['day']);
    }

    public function test_search_console_trouble_does_not_break_the_tab(): void
    {
        $admin = $this->admin();
        $this->withGoogle();
        $site = $this->site('touristguideph', 'https://touristguide.ph', ['gscProperty' => 'sc-domain:touristguide.ph']);
        $this->issue($site, ['status' => SeoIssue::DONE, 'doneAt' => '2026-11-25 11:00:00', 'url' => 'https://touristguide.ph/beaches']);
        $new = $this->site('anisenso', 'https://anee.io');                         // no property yet
        $this->issue($new, ['status' => SeoIssue::DONE, 'doneAt' => '2026-11-26 11:00:00', 'url' => 'https://anee.io/news']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['error' => ['message' => 'User does not have sufficient permission']], 403),
        ]);

        $d = $this->actingAs($admin)->getJson('/seo-reports-impact')->assertOk()->json('data');
        $this->assertSame('error', $d['pages']['status']);
        $this->assertStringContainsString('Search Console did not answer (Search Console: User does not have sufficient permission)', $d['pages']['note']);
        $this->assertStringContainsString('anee.io: run a check first', $d['pages']['note']);
        $this->assertSame([], $d['pages']['rows']);
        $this->assertSame(2, $d['fixes']['total']);
        $this->assertSame('nodata', $d['site']['verdict']);                       // no seo_daily rows at all
    }

    public function test_regex_and_path_helpers(): void
    {
        $this->assertSame('/a\.b/c\(1\)\+x\|y\\\\z', FixImpact::re2('/a.b/c(1)+x|y\z'));
        $this->assertSame('/a/b', FixImpact::pathOf('https://x.ph/a/b/?q=1#top'));
        $this->assertSame('/', FixImpact::pathOf('https://x.ph'));
        $this->assertSame('/', FixImpact::pathOf('https://x.ph/?utm=1'));
        $this->assertSame('/news', FixImpact::pathOf('/news/'));
    }

    // ------------------------------------------------------------------ helpers

    private function issue(SeoSite $site, array $over = []): SeoIssue
    {
        $this->fp++;

        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => sha1('fix-impact-' . $this->fp), 'code' => 'title_short',
            'category' => 'content', 'severity' => 'medium', 'title' => 'Problem ' . $this->fp, 'url' => $site->url, 'status' => SeoIssue::OPEN,
            'delete_status' => 'active',
        ], $over));
    }

    private function fixLog(SeoIssue $issue, string $at, ?string $undoneAt = null): SeoFixLog
    {
        return SeoFixLog::create([
            'usersId' => $issue->usersId, 'siteId' => $issue->siteId, 'issueId' => $issue->id, 'fixer' => 'touristguideph.rg_seo_pages',
            'target' => ['table' => 'rg_seo_pages', 'id' => 1, 'column' => 'meta_title'], 'before' => 'Old', 'after' => 'New',
            'appliedBy' => 'Test Admin', 'appliedAt' => $at, 'undoneAt' => $undoneAt,
        ]);
    }
}
