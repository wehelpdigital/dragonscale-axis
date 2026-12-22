<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Checks\Robots;
use App\Modules\SeoManager\Services\Checks\StructuredData;
use App\Modules\SeoManager\Services\PageSpeed;
use Illuminate\Support\Facades\Http;

/**
 * The deeper checks: structured data, robots.txt, the site as a whole (https, one address,
 * soft 404s, icon), the template-wide problems counted once, the sitemap's bad addresses,
 * redirect chains, keywords missing from their page, and speed on phones (PageSpeed, faked).
 */
class DeepChecksTest extends SeoTestCase
{
    private const BASE = 'https://beachguide.ph';

    public function test_structured_data_is_read_and_checked_like_google_does(): void
    {
        $r = StructuredData::check([
            '{"@context":"https://schema.org","@type":"Product","name":"Day pass","image":"x.jpg"}',
            '{"@context":"https://schema.org","@graph":[{"@type":"Organization","name":"Beach Guide"},{"@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"Home"},{"@type":"ListItem","position":2,"name":"Batangas"}]},{"@type":"Hotel","name":"Sea Breeze"}]}',
            '{"@context":"https://schema.org", "@type": "FAQPage", "mainEntity": [ {"@type":"Question","name":"Open?"} ] ',
            '{"@type":"WebSite","name":"x","url":"https://x"}',
        ], ['https://schema.org/Event']);

        $this->assertSame(4, $r['blocks']);
        $this->assertCount(1, $r['invalid']);
        $this->assertStringContainsString('Block 3 is not valid JSON', $r['invalid'][0]);
        $errors = collect($r['errors'])->keyBy('type');
        $this->assertSame(['offers or review or aggregateRating'], $errors['Product']['missing'], 'a Product needs an offer, a review or a rating');
        $this->assertSame(['item (the link)'], $errors['BreadcrumbList step 1']['missing'], 'every step but the last links somewhere');
        $this->assertSame(['address'], $errors['Hotel']['missing'], 'a Hotel is checked as a LocalBusiness');
        $this->assertSame(['@context (https://schema.org)'], $errors['WebSite']['missing']);
        $warnings = collect($r['warnings'])->keyBy('type');
        $this->assertSame(['url', 'logo'], $warnings['Organization']['missing']);
        $this->assertEqualsCanonicalizing(['Product', 'Organization', 'BreadcrumbList', 'Hotel', 'WebSite', 'Event'], $r['types']);
    }

    public function test_facts_only_the_business_knows_are_never_counted_as_missing(): void
    {
        $steps = '"step":[{"@type":"HowToStep","text":"Soak the seeds."}]';
        $r = StructuredData::check([
            '{"@context":"https://schema.org","@type":"HowTo","name":"Plant rice","image":"rice.jpg",' . $steps . '}',
            '{"@context":"https://schema.org","@type":"MobileApplication","name":"anee.io","offers":{"@type":"Offer","price":"0","priceCurrency":"PHP"},"applicationCategory":"BusinessApplication","operatingSystem":"Android"}',
        ]);
        $this->assertSame([], $r['errors']);
        $this->assertSame([], $r['warnings'], 'no total time and no ratings: the pages do not have them, so nothing is missing');

        $r = StructuredData::check(['{"@context":"https://schema.org","@type":"HowTo","name":"Plant rice",' . $steps . '}']);
        $this->assertSame(['image'], $r['warnings'][0]['missing'], 'a picture is still asked for, the total time is not');
        $r = StructuredData::check(['{"@context":"https://schema.org","@type":"HowTo","name":"Plant rice","totalTime":"PT2H",' . $steps . '}']);
        $this->assertSame([], $r['errors'], 'a page that does state a time may still say it');
    }

    public function test_robots_txt_is_read_the_way_google_reads_it(): void
    {
        $r = new Robots("User-agent: *\nDisallow: /\n\nUser-agent: Googlebot\nDisallow: /private\nAllow: /private/open\nDisallow: /*.pdf$\n\nSitemap: https://x.ph/sitemap.xml\n");
        $this->assertTrue($r->allows('https://x.ph/'), 'the Googlebot group wins over *');
        $this->assertFalse($r->allows('https://x.ph/private/a'));
        $this->assertTrue($r->allows('https://x.ph/private/open/b'), 'the longer Allow wins');
        $this->assertFalse($r->allows('https://x.ph/files/a.pdf'));
        $this->assertTrue($r->allows('https://x.ph/files/a.pdf?x=1'), '$ ends the address');
        $this->assertFalse($r->blocksAll());
        $this->assertSame(['https://x.ph/sitemap.xml'], $r->sitemaps());

        $all = new Robots("User-agent: *\nDisallow: /\n");
        $this->assertTrue($all->blocksAll());
        $this->assertTrue((new Robots("User-agent: *\nDisallow:\n"))->allows('https://x.ph/a'), 'an empty Disallow allows everything');
    }

    public function test_a_check_finds_the_deeper_problems_and_the_health_list(): void
    {
        $base = self::BASE;
        $page = fn (string $head, string $body = '', string $lang = '') => '<!doctype html><html' . ($lang ? ' lang="' . $lang . '"' : '') . '><head>' . $head . '</head><body>' . $body . '</body></html>';
        $words = implode(' ', array_fill(0, 400, 'word'));
        $good = '<meta name="viewport" content="width=device-width, initial-scale=1"><meta property="og:title" content="x"><meta property="og:description" content="x"><meta property="og:image" content="https://beachguide.ph/a.jpg"><meta name="twitter:card" content="summary_large_image">';

        Http::fake([
            $base . '/sitemap.xml' => Http::response(self::sitemap([$base . '/', $base . '/batangas', $base . '/Old_Page', $base . '/private/deal', $base . '/moved'])),
            $base . '/robots.txt' => Http::response("User-agent: *\nDisallow: /private\n"),
            'http://beachguide.ph/' => Http::response('<html>same site on http</html>', 200),
            'https://www.beachguide.ph/' => Http::response('', 301, ['Location' => $base . '/']),
            $base . '/axis-seo-check-*' => Http::response('<html>Home</html>', 200),
            $base . '/favicon.ico' => Http::response('', 404),
            // the home page: no viewport, no Open Graph, no language, no identity schema, a script-heavy head
            $base . '/' => Http::response($page('<title>Beach Guide Philippines: every beach worth the trip</title><meta name="description" content="' . str_repeat('Beaches. ', 12) . '"><script src="/a.js"></script><script src="/b.js"></script><script src="/c.js"></script>',
                '<h1>Beach Guide</h1><h3>Skipped a level</h3><p>' . $words . '</p><a href="/batangas">Batangas</a><a href="/Old_Page">click here</a><a href="/private/deal">read more</a><img src="http://cdn.example/x.jpg" alt="x">')),
            // a page with broken JSON-LD and a Product missing its offer, mixed content, a canonical twice
            $base . '/batangas' => Http::response($page('<title>Batangas beaches: the 20 best for a weekend</title><meta name="description" content="' . str_repeat('Batangas. ', 12) . '">' . $good
                . '<link rel="canonical" href="' . $base . '/batangas"><link rel="canonical" href="' . $base . '/batangas?x=1">'
                . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Day pass"}</script><script type="application/ld+json">{"@context": "https://schema.org", "@type": </script>',
                '<h1>Batangas</h1><p>' . $words . '</p><a href="/">Home</a>', 'en')),
            $base . '/Old_Page' => Http::response($page('<title>An old page with a long enough title here</title>' . $good, '<h1>Old</h1><p>' . $words . '</p><a href="/">Home</a>', 'en')),
            $base . '/private/deal' => Http::response($page('<title>A private deal page with a long title</title>' . $good, '<h1>Deal</h1><p>' . $words . '</p><a href="/">Home</a>', 'en')),
            $base . '/moved' => Http::response('', 301, ['Location' => $base . '/moved-2']),
            $base . '/moved-2' => Http::response('', 301, ['Location' => $base . '/batangas']),
        ]);

        $admin = $this->admin();
        $site = $this->site('touristguideph', $base);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'snorkeling batangas', 'volume' => 900, 'targetUrl' => $base . '/batangas', 'source' => 'csv', 'delete_status' => 'active']);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'batangas beaches', 'volume' => 900, 'targetUrl' => $base . '/batangas', 'source' => 'csv', 'delete_status' => 'active']);

        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $run->refresh();
        $this->assertSame(SeoRun::DONE, $run->status, (string) $run->error);

        $issues = SeoIssue::where('siteId', $site->id)->get();
        $codes = $issues->pluck('code')->all();
        foreach (['schema_invalid', 'schema_errors', 'schema_missing', 'schema_identity', 'og_missing', 'lang_missing', 'viewport_missing', 'canonical_multiple',
            'headings_order', 'render_blocking', 'mixed_content', 'generic_anchors', 'url_format', 'sitemap_bad_urls', 'redirect_chain',
            'robots_blocked_pages', 'robots_no_sitemap', 'http_no_redirect', 'soft_404', 'favicon_missing', 'keyword_not_in_title'] as $code) {
            $this->assertContains($code, $codes, $code . ' was not found');
        }
        foreach (['https_missing', 'host_duplicate', 'robots_blocks_all', 'robots_missing', 'sitemap_missing', 'core_web_vitals'] as $code) {
            $this->assertNotContains($code, $codes, $code . ' should not be there');
        }

        // a template fault is one problem listing the pages
        $vp = $issues->firstWhere('code', 'viewport_missing');
        $this->assertNull($vp->url);
        $this->assertSame('high', $vp->severity);
        $this->assertSame(1, $issues->where('code', 'viewport_missing')->count());
        $this->assertSame($base . '/', $vp->evidence['affected'][0]['url']);
        $this->assertSame('1 page(s) are not set up for phones', $vp->title);
        // per page: the broken structured data
        $bad = $issues->firstWhere('code', 'schema_invalid');
        $this->assertSame($base . '/batangas', $bad->url);
        $this->assertSame('schema', $bad->category);
        $this->assertSame(Analyzer::HOW['schema_invalid'], $bad->instructions);
        $this->assertSame(['offers or review or aggregateRating'], $issues->firstWhere('code', 'schema_errors')->evidence['schema'][0]['missing']);
        // /moved lands on /batangas, which was read under its own address: its problems are not counted twice
        $this->assertSame([$base . '/batangas'], $issues->where('code', 'schema_errors')->pluck('url')->values()->all());
        $this->assertSame([], $issues->where('url', $base . '/moved')->pluck('code')->values()->all());
        // the sitemap's bad addresses say why each is bad
        $notes = collect($issues->firstWhere('code', 'sitemap_bad_urls')->evidence['affected'])->pluck('note', 'url');
        $this->assertStringContainsString('redirects to ' . $base . '/batangas', $notes[$base . '/moved']);
        $this->assertStringContainsString('2 redirects', collect($issues->firstWhere('code', 'redirect_chain')->evidence['affected'])->first()['note']);
        $this->assertSame([$base . '/private/deal'], collect($issues->firstWhere('code', 'robots_blocked_pages')->evidence['affected'])->pluck('url')->all());
        $this->assertSame([$base . '/Old_Page'], collect($issues->firstWhere('code', 'url_format')->evidence['affected'])->pluck('url')->all());
        // the keyword whose words are missing from the title, and it can be fixed like a title
        $kw = $issues->firstWhere('code', 'keyword_not_in_title');
        $this->assertSame('snorkeling batangas', $kw->subject);
        $this->assertSame('title', $kw->fixField);
        $this->assertSame(1, $issues->where('code', 'keyword_not_in_title')->count(), '"batangas beaches" is in the title');

        // the facts are kept with the page
        $facts = SeoPage::where('siteId', $site->id)->where('urlHash', sha1($base . '/batangas'))->first()->facts;
        $this->assertSame(['Product'], $facts['schema']['types']);
        $this->assertSame(2, $facts['canonicalCount']);
        $this->assertSame('en', $facts['lang']);
        $home = SeoPage::where('siteId', $site->id)->where('urlHash', sha1($base . '/'))->first();
        $this->assertContains('viewport_missing', $home->codes, 'the Pages tab lists the problems counted once for many pages too');
        $this->assertContains('schema_identity', $home->codes);
        $data = $this->actingAs($admin)->getJson('/seo-site-data?id=' . $site->id)->assertOk();
        $row = collect($data->json('data.pages'))->firstWhere('url', $base . '/batangas');
        $this->assertSame(['Product'], $row['schema']);
        $this->assertSame(2, $row['schemaErrors'], 'one block with errors, one not valid JSON');

        // the health list for the site's page
        $health = collect($run->stats['health'])->keyBy('key');
        $this->assertSame('fail', $health['https']['state']);
        $this->assertSame('pass', $health['host']['state']);
        $this->assertSame('fail', $health['notfound']['state']);
        $this->assertSame('fail', $health['robots']['state']);
        $this->assertSame('fail', $health['schema']['state']);
        $this->assertSame('fail', $health['mobile']['state']);
        $this->assertSame('warn', $health['redirects']['state']);
        $this->assertArrayNotHasKey('speed', $health->all(), 'no PageSpeed key: not tested');
        $steps = collect($run->toBrief()['steps'])->keyBy('key');
        $this->assertSame('done', $steps['site']['state']);
        $this->assertSame('skipped', $steps['speed']['state']);

        // growth ideas never lower the score
        $before = $run->score;
        SeoIssue::create(['usersId' => $admin->id, 'siteId' => $site->id, 'fingerprint' => sha1('g'), 'code' => 'ub_content_idea', 'category' => SeoIssue::GROWTH,
            'severity' => 'medium', 'title' => 'Write about Anilao', 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active']);
        $run2 = Analyzer::queue($site, 'manual');
        (new Analyzer($run2))->handle();
        $this->assertSame($before, $run2->refresh()->score);
    }

    public function test_speed_on_phones_with_a_pagespeed_key(): void
    {
        $base = self::BASE;
        $psi = fn (int $lcp, float $score) => [
            'loadingExperience' => ['metrics' => [
                'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => $lcp], 'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 180], 'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 5],
            ]],
            'lighthouseResult' => ['categories' => ['performance' => ['score' => $score]], 'audits' => [
                'render-blocking-resources' => ['title' => 'Eliminate render-blocking resources', 'details' => ['type' => 'opportunity', 'overallSavingsMs' => 1200]],
                'uses-webp-images' => ['title' => 'Serve images in next-gen formats', 'details' => ['type' => 'opportunity', 'overallSavingsMs' => 2100]],
                'tiny' => ['title' => 'Tiny saving', 'details' => ['type' => 'opportunity', 'overallSavingsMs' => 50]],
            ]],
        ];
        $sent = [];
        Http::fake([
            'www.googleapis.com/pagespeedonline/*' => function ($r) use ($psi, &$sent) {
                $sent[] = $r['url'];
                $this->assertSame('mobile', $r['strategy']);
                $this->assertSame(['AIzaSyTestKey0123456789abcdefghijklmnopq'], $r->header('X-Goog-Api-Key'));

                return Http::response($psi(5200, 0.31));
            },
            $base . '/sitemap.xml' => Http::response(self::sitemap([$base . '/'])),
            $base . '/' => Http::response(self::html('Beach Guide Philippines: every beach worth the trip', str_repeat('Beaches near Manila. ', 8))),
        ]);
        $site = $this->site('touristguideph', $base);

        // no key: skipped, nothing sent
        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $this->assertSame([], $sent);

        $s = SeoSetting::for($this->admin()->id);
        $s->setPsiKey('AIzaSyTestKey0123456789abcdefghijklmnopq');
        $s->save();
        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $run->refresh();
        $this->assertSame([$base . '/'], $sent, 'the home page is tested');
        $cwv = SeoIssue::where('siteId', $site->id)->where('code', 'core_web_vitals')->first();
        $this->assertNotNull($cwv);
        $this->assertSame('high', $cwv->severity, 'LCP 5.2 s is poor');
        $this->assertSame('Slow on phones (speed score 31)', $cwv->title);
        $this->assertStringContainsString('loads its main content in 5.2 s', $cwv->detail);
        $this->assertSame(['Serve images in next-gen formats (saves about 2.1 s)', 'Eliminate render-blocking resources (saves about 1.2 s)'], $cwv->evidence['fixes']);
        $this->assertSame('field', $cwv->evidence['source']);
        $this->assertSame('fail', collect($run->stats['health'])->keyBy('key')['speed']['state']);
        $this->assertSame(31, SeoPage::where('siteId', $site->id)->first()->facts['speed']['score']);

        // read() on its own: lab numbers when there are no real visitors' numbers
        $lab = PageSpeed::read(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.92]], 'audits' => [
            'largest-contentful-paint' => ['numericValue' => 1800], 'cumulative-layout-shift' => ['numericValue' => 0.02], 'total-blocking-time' => ['numericValue' => 90],
        ]]]);
        $this->assertSame('lab', $lab['source']);
        $this->assertSame('good', $lab['verdict']);
    }

    public function test_settings_keep_the_pagespeed_key_secret_and_the_research_options(): void
    {
        $admin = $this->admin();
        Http::fake(['www.googleapis.com/pagespeedonline/*' => Http::response(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.9]]]]), 'chromeuxreport.googleapis.com/*' => Http::response([], 404)]);
        $this->actingAs($admin)->postJson('/seo-settings-psi', ['key' => 'not-a-key'])->assertStatus(422);
        $res = $this->actingAs($admin)->postJson('/seo-settings-psi', ['key' => 'AIzaSyTestKey0123456789abcdefghijklmnopq'])->assertOk();
        $this->assertTrue($res->json('data.speed.own'));
        $this->assertStringNotContainsString('AIzaSyTestKey', $res->getContent());
        $s = SeoSetting::for($admin->id);
        $this->assertSame('AIzaSyTestKey0123456789abcdefghijklmnopq', $s->psiKey());
        $this->assertStringNotContainsString('AIzaSy', (string) $s->getRawOriginal('psiKey'), 'kept encrypted');
        $this->assertStringNotContainsString('AIzaSy', json_encode($s->toArray()));
        $this->actingAs($admin)->postJson('/seo-settings-psi', ['clear' => 1])->assertOk()->assertJsonPath('data.speed.own', false);

        $this->actingAs($admin)->postJson('/seo-settings-options', ['crawlLimit' => 30, 'autoResearch' => 0, 'researchDays' => 14])->assertOk()
            ->assertJsonPath('data.options.autoResearch', false)->assertJsonPath('data.options.researchDays', 14);
        $this->actingAs($admin)->postJson('/seo-settings-options', ['crawlLimit' => 30, 'researchDays' => 1])->assertStatus(422);
    }
}
