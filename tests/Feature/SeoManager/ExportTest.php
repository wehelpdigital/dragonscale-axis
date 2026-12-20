<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use Carbon\Carbon;

/** Problems and Tracked keywords as CSV files, with how to fix each row and a brief for an AI. */
class ExportTest extends SeoTestCase
{
    private int $fp = 0;

    public function test_guests_cannot_export(): void
    {
        $this->get('/seo-issues-export')->assertRedirect();
        $this->get('/seo-keywords-export?siteId=1')->assertRedirect();
    }

    public function test_problems_export_has_every_detail_and_a_brief_for_an_ai(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph', ['name' => 'TouristGuide.ph']);
        $url = 'https://touristguide.ph/beaches/batangas';
        SeoPage::create(['siteId' => $site->id, 'url' => $url, 'urlHash' => sha1($url), 'httpStatus' => 200, 'title' => 'Batangas Beaches',
            'metaDescription' => 'Beaches near Manila.', 'h1' => 'Batangas beaches', 'words' => 412, 'loadMs' => 1234, 'checkedAt' => Carbon::now()]);

        $title = $this->issue($site, ['code' => 'title_short', 'category' => 'content', 'severity' => 'low', 'title' => 'Title too short (16 characters)',
            'detail' => '"Batangas Beaches" says little about the page.', 'url' => $url, 'fixType' => 'auto', 'fixer' => 'touristguideph.rg_seo_pages',
            'fixField' => 'title', 'currentValue' => 'Batangas Beaches', 'proposedValue' => 'Batangas Beaches: 25 Resorts Near Manila (2026 Guide)',
            'proposedBy' => 'ai', 'instructions' => 'Use the new title in the page editor.', 'evidence' => ['length' => 16]]);
        $broken = $this->issue($site, ['code' => 'broken_links', 'category' => 'links', 'severity' => 'high', 'title' => '2 broken link(s)',
            'detail' => 'Links on this page go to pages that do not work.', 'url' => $url, 'instructions' => Analyzer::HOW['broken_links'],
            'evidence' => ['links' => [['url' => 'https://touristguide.ph/old', 'status' => 404], ['url' => 'https://gone.example/x', 'status' => null]]]]);
        $search = $this->issue($site, ['code' => 'striking_distance', 'category' => 'search', 'severity' => 'critical',
            'title' => 'Close to the top for "batangas beach resorts" (position 7.2)', 'url' => $url, 'subject' => 'batangas beach resorts',
            'instructions' => Analyzer::HOW['striking_distance'], 'evidence' => ['impressions' => 2400, 'clicks' => 31, 'position' => 7.2]]);
        // a title a spreadsheet would run as a formula
        $formula = $this->issue($site, ['code' => 'title_long', 'category' => 'content', 'severity' => 'low', 'title' => '=HYPERLINK("http://evil.example","x")']);
        $this->issue($site, ['code' => 'h1_missing', 'category' => 'content', 'severity' => 'medium', 'title' => 'No H1 heading', 'status' => SeoIssue::DONE]);

        // someone else's problem never shows
        $other = $this->admin('someone@example.test');
        $theirs = SeoSite::create(['usersId' => $other->id, 'businessKey' => 'anee', 'name' => 'theirs.example', 'url' => 'https://theirs.example', 'host' => 'theirs.example', 'delete_status' => 'active']);
        $this->issue($theirs, ['code' => 'title_short', 'category' => 'content', 'severity' => 'critical', 'title' => 'Their problem', 'usersId' => $other->id]);

        $res = $this->actingAs($admin)->get('/seo-issues-export?view=open');
        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=seo-problems-all-sites-still-to-fix-2026-12-18.csv', $res->headers->get('Content-Disposition'));
        $csv = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv, 'a BOM so Excel reads UTF-8');
        $rows = self::parse($csv);

        $this->assertSame(['Problem ID', 'Site', 'Site address', 'Business'], array_slice(array_keys($rows[0]), 0, 4));
        $this->assertSame('Brief for an AI', array_key_last($rows[0]));
        $this->assertSame([$search->id, $broken->id, $title->id, $formula->id], array_map(fn ($r) => (int) $r['Problem ID'], $rows), 'open only, most serious first, the ones DS AXIS can change before the others');

        $r = $rows[2];   // the title one
        $this->assertSame('TouristGuide.ph', $r['Site']);
        $this->assertSame('https://touristguide.ph', $r['Site address']);
        $this->assertSame($url, $r['Page']);
        $this->assertSame('Low', $r['How serious']);
        $this->assertSame('Content', $r['Kind']);
        $this->assertSame('Open', $r['Status']);
        $this->assertStringContainsString('DS AXIS can change it', $r['Who fixes it']);
        $this->assertSame('Page title', $r['What to change']);
        $this->assertSame('Batangas Beaches', $r['Now']);
        $this->assertSame('Batangas Beaches: 25 Resorts Near Manila (2026 Guide)', $r['Suggested new value']);
        $this->assertSame('Written by the AI', $r['Suggested by']);
        $this->assertSame('Use the new title in the page editor.', $r['How to fix']);
        $this->assertSame(Analyzer::HOW['title_short'], $r['Rule of thumb'], 'the rule shows too when the AI wrote the how-to');
        $this->assertSame('Length: 16 characters', $r['Evidence']);
        $this->assertSame('Batangas beaches', $r['H1 (last check)']);
        $this->assertSame('412', $r['Words on the page']);
        $this->assertSame('1.2', $r['Load time (s)']);
        $this->assertSame('200', $r['HTTP status']);
        $this->assertSame('2026-12-18', $r['Found on']);
        foreach (['Fix this SEO problem on the website TouristGuide.ph (https://touristguide.ph)', 'Page: ' . $url,
            'Change the page title (50-60 characters', 'Now: "Batangas Beaches"', 'Suggested: "Batangas Beaches: 25 Resorts Near Manila (2026 Guide)"',
            'How to fix: Use the new title in the page editor.', 'H1 "Batangas beaches", 412 words'] as $want) {
            $this->assertStringContainsString($want, $r['Brief for an AI']);
        }

        $this->assertSame("Broken links: https://touristguide.ph/old (answers 404); https://gone.example/x (no answer)", $rows[1]['Evidence']);
        $this->assertSame('', $rows[1]['What to change']);
        $this->assertSame('', $rows[1]['Rule of thumb'], 'no repeat when the how-to is the rule');
        $this->assertStringContainsString('By hand', $rows[1]['Who fixes it']);
        $this->assertSame('batangas beach resorts', $rows[0]['Search phrase']);
        $this->assertSame("Seen on Google: 2,400 times (28 days)\nClicks: 31\nAverage position on Google: 7.2", $rows[0]['Evidence'], 'line breaks kept inside a cell');
        $this->assertStringContainsString('Search phrase: "batangas beach resorts"', $rows[0]['Brief for an AI']);
        $this->assertSame("'=HYPERLINK(\"http://evil.example\",\"x\")", $rows[3]['Problem'], 'a formula is defused');
        $this->assertStringNotContainsString('Their problem', $csv);
    }

    public function test_problems_export_follows_the_company_the_site_and_the_filters(): void
    {
        $admin = $this->admin();
        $a = $this->site('touristguideph', 'https://touristguide.ph');
        $b = $this->site('anee', 'https://anee.io');
        $open = $this->issue($a, ['severity' => 'high', 'title' => 'Slow page (4.1 s)', 'code' => 'slow_page', 'category' => 'technical']);
        $todo = $this->issue($a, ['severity' => 'low', 'title' => 'No meta description', 'status' => SeoIssue::MANUAL]);
        $applied = $this->issue($a, ['severity' => 'low', 'title' => 'Title too long', 'status' => SeoIssue::APPLIED, 'appliedAt' => Carbon::now()]);
        $gone = $this->issue($a, ['severity' => 'low', 'title' => 'Thin content', 'status' => SeoIssue::GONE]);
        $onB = $this->issue($b, ['severity' => 'high', 'title' => 'Slow page on anee', 'code' => 'slow_page', 'category' => 'technical']);
        $this->issue($a, ['severity' => 'low', 'title' => 'Dismissed one', 'status' => SeoIssue::DISMISSED]);

        $ids = fn (string $q) => array_map(fn ($r) => (int) $r['Problem ID'], self::parse($this->actingAs($admin)->get('/seo-issues-export?' . $q)->assertOk()->streamedContent()));

        $this->assertSame([$onB->id, $open->id, $todo->id], $ids('view=open'), 'everything still to fix');
        $this->assertSame([$onB->id, $open->id, $todo->id], $ids(''), 'also when no view is asked for');
        $this->assertSame([$open->id, $todo->id], $ids('view=open&siteId=' . $a->id));
        $this->assertSame([$onB->id], $ids('business=anee'), 'one company, as the action plan downloads it');
        $this->assertSame([], $ids('business=meetly'));
        $this->assertEqualsCanonicalizing([$applied->id, $gone->id], $ids('view=fixed'));
        $this->assertSame([$open->id], $ids('siteId=' . $a->id . '&severity=high'));
        $this->assertSame([$open->id], $ids('q=slow&siteId=' . $a->id));
        $this->assertSame([$onB->id, $open->id], $ids('category=technical'));
        $this->assertSame([], $ids('view=open&siteId=999'), 'a site that is not yours: the header only');

        $res = $this->actingAs($admin)->get('/seo-issues-export?view=open&siteId=' . $a->id);
        $this->assertStringContainsString('filename=seo-problems-touristguide.ph-still-to-fix-2026-12-18.csv', $res->headers->get('Content-Disposition'));
        $res = $this->actingAs($admin)->get('/seo-issues-export?business=anee');
        $this->assertStringContainsString('filename=seo-problems-anee-still-to-fix-2026-12-18.csv', $res->headers->get('Content-Disposition'));
        $fixed = collect(self::parse($this->actingAs($admin)->get('/seo-issues-export?view=fixed')->streamedContent()))->keyBy('Problem ID');
        $this->assertSame('Changed on the page by DS AXIS', $fixed[$applied->id]['Status']);
        $this->assertSame('2026-12-18 10:00', $fixed[$applied->id]['Changed on the page on']);
        $this->assertStringContainsString('Status: Changed on the page by DS AXIS.', $fixed[$applied->id]['Brief for an AI']);
    }

    public function test_keywords_export_says_where_each_stands_and_what_to_do(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph', ['name' => 'TouristGuide.ph']);
        $page = 'https://touristguide.ph/beaches/batangas';
        SeoPage::create(['siteId' => $site->id, 'url' => $page, 'urlHash' => sha1($page), 'httpStatus' => 200, 'title' => 'Batangas Beaches',
            'h1' => 'Batangas beaches', 'words' => 412, 'checkedAt' => Carbon::now()]);

        $top = $this->keyword($site, ['keyword' => 'batangas beaches', 'volume' => 5400, 'position' => 2.4, 'previousPosition' => 3.1, 'clicks' => 900, 'impressions' => 4000,
            'targetUrl' => $page, 'rankingUrl' => $page, 'difficulty' => 41, 'cpc' => 0.35, 'positionAt' => '2026-12-17']);
        $close = $this->keyword($site, ['keyword' => 'batangas beach resorts', 'volume' => 2400, 'position' => 12.6, 'previousPosition' => 6.2, 'clicks' => 4, 'impressions' => 800,
            'targetUrl' => 'https://touristguide.ph/resorts/batangas', 'rankingUrl' => $page]);
        $missing = $this->keyword($site, ['keyword' => 'anilao diving resort', 'volume' => 880]);
        foreach (['2026-12-01' => 14.0, '2026-12-10' => 13.1, '2026-12-17' => 12.6, '2026-11-01' => 30.0] as $day => $pos) {
            SeoKeywordPosition::create(['keywordId' => $close->id, 'siteId' => $site->id, 'day' => $day, 'position' => $pos, 'clicks' => 1, 'impressions' => 30]);
        }
        $this->issue($site, ['code' => 'keyword_not_ranking', 'category' => 'keywords', 'severity' => 'medium', 'title' => 'Not on Google yet: "anilao diving resort"',
            'subject' => 'anilao diving resort', 'instructions' => 'Write a page about diving resorts in Anilao.']);
        $this->issue($site, ['code' => 'keyword_not_ranking', 'category' => 'keywords', 'severity' => 'medium', 'title' => 'A closed one',
            'subject' => 'anilao diving resort', 'status' => SeoIssue::DISMISSED]);

        $res = $this->actingAs($admin)->get('/seo-keywords-export?siteId=' . $site->id . '&sort=volume&dir=desc');
        $res->assertOk();
        $this->assertStringContainsString('filename=seo-keywords-touristguide.ph-all-2026-12-18.csv', $res->headers->get('Content-Disposition'));
        $rows = collect(self::parse($res->streamedContent()))->keyBy('Keyword');
        $this->assertSame(['batangas beaches', 'batangas beach resorts', 'anilao diving resort'], $rows->keys()->all(), 'the sort of the page');

        $t = $rows['batangas beaches'];
        $this->assertSame('2.4', $t['Position on Google']);
        $this->assertSame('0.7', $t['Change (places, + is up)']);
        $this->assertSame('22.5', $t['Click rate (%)']);
        $this->assertSame('0.35', $t['Cost per click']);
        $this->assertSame('Yes', $t['Right page?']);
        $this->assertSame('Top 3', $t['Where it stands']);
        $this->assertStringStartsWith('Keep it there', $t['What to do']);
        $this->assertSame('Batangas Beaches', $t['Page title (last check)']);
        $this->assertSame('2026-12-17', $t['Position read on']);

        $c = $rows['batangas beach resorts'];
        $this->assertSame('-6.4', $c['Change (places, + is up)'], 'a number, not defused text');
        $this->assertSame('No: Google shows another page', $c['Right page?']);
        $this->assertSame('Second page (11-20), close to the top', $c['Where it stands']);
        foreach (['striking_distance', 'keyword_wrong_page', 'keyword_dropped', 'low_ctr'] as $code) {
            $this->assertStringContainsString(Analyzer::HOW[$code], $c['What to do'], $code);
        }
        $this->assertSame("2026-12-01: 14\n2026-12-10: 13.1\n2026-12-17: 12.6", $c['Position, last 30 days'], 'the last 30 days only');
        $this->assertStringContainsString('Help the website TouristGuide.ph (https://touristguide.ph) rank higher on Google for the search "batangas beach resorts".', $c['Brief for an AI']);
        $this->assertStringContainsString('(but Google shows ' . $page . ')', $c['Brief for an AI']);

        $m = $rows['anilao diving resort'];
        $this->assertSame('', $m['Position on Google']);
        $this->assertSame('Not on Google yet', $m['Where it stands']);
        $this->assertStringContainsString(Analyzer::HOW['keyword_not_ranking'], $m['What to do']);
        $this->assertStringContainsString('Choose the page for it', $m['What to do']);
        $this->assertStringContainsString('Not on Google yet: "anilao diving resort" (Medium, problem #', $m['Open problems about it']);
        $this->assertStringContainsString('Write a page about diving resorts in Anilao.', $m['Open problems about it']);
        $this->assertStringNotContainsString('A closed one', $m['Open problems about it']);
        $this->assertStringContainsString('Open problems about it:', $m['Brief for an AI']);

        // the page's "which keywords" button and search box
        $only = fn (string $q) => array_column(self::parse($this->actingAs($admin)->get('/seo-keywords-export?siteId=' . $site->id . '&' . $q)->streamedContent()), 'Keyword');
        $this->assertSame(['anilao diving resort'], $only('show=missing'));
        $this->assertSame(['batangas beaches'], $only('show=top10'));
        $this->assertSame(['batangas beach resorts'], $only('show=striking'));
        $this->assertSame(['batangas beach resorts', 'batangas beaches'], $only('q=batangas&sort=keyword&dir=asc'));
        $this->assertStringContainsString('seo-keywords-touristguide.ph-not-on-google-', $this->actingAs($admin)->get('/seo-keywords-export?siteId=' . $site->id . '&show=missing')->headers->get('Content-Disposition'));

        // someone else's site
        $other = $this->admin('someone@example.test');
        $theirs = SeoSite::create(['usersId' => $other->id, 'businessKey' => 'anee', 'name' => 'theirs.example', 'url' => 'https://theirs.example', 'host' => 'theirs.example', 'delete_status' => 'active']);
        $this->actingAs($admin)->get('/seo-keywords-export?siteId=' . $theirs->id)->assertNotFound();
    }

    public function test_the_pages_offer_the_export(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $html = $this->actingAs($admin)->get('/seo-plans')->assertOk()->getContent();
        $this->assertStringContainsString('id="apCsvProblems"', $html);
        $this->assertStringContainsString(route('seo.issues.export'), str_replace('\/', '/', $html));
        $html = $this->actingAs($admin)->get('/seo-keywords?siteId=' . $site->id)->assertOk()->getContent();
        $this->assertStringContainsString('id="kwExport"', $html);
        $this->assertStringContainsString(route('seo.keywords.export'), str_replace('\/', '/', $html));
    }

    // ------------------------------------------------------------------ helpers

    private function issue(SeoSite $site, array $over): SeoIssue
    {
        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => sha1('fp' . ++$this->fp), 'code' => 'title_short',
            'category' => 'content', 'severity' => 'low', 'title' => 'A problem', 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active',
        ], $over));
    }

    private function keyword(SeoSite $site, array $over): SeoKeyword
    {
        return SeoKeyword::create(array_merge(['usersId' => $site->usersId, 'siteId' => $site->id, 'source' => 'csv', 'delete_status' => 'active'], $over));
    }

    /** The CSV as rows keyed by the header (cells may hold line breaks). */
    private static function parse(string $csv): array
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($h);
        $head = fgetcsv($h, null, ',', '"', '');
        $rows = [];
        while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
            if ($r === [null]) {
                continue;
            }
            $rows[] = array_combine($head, $r);
        }
        fclose($h);

        return $rows;
    }
}
