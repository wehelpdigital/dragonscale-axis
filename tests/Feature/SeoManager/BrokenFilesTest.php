<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Autopilot;
use App\Modules\SeoManager\Services\Crawler;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\PictureMend;
use App\Modules\SeoManager\Services\Plans\PlanChecks;
use App\Modules\SeoManager\Services\Plans\PlanIntake;
use App\Modules\SeoManager\Support\SeoExport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Pictures and files that do not load (2026-12-23): every check asks for each picture, style file,
 * script, font and share picture of the pages read; a broken one is a problem (one for the layout's,
 * one per page for the others); a fixed one is gone at the next check; the action plan asks again
 * after a fix; on anee.io's pages DS AXIS mends a broken picture by itself, with Undo.
 */
class BrokenFilesTest extends SeoTestCase
{
    private const BASE = 'https://beachguide.ph';

    public function test_the_crawler_lists_what_a_page_loads(): void
    {
        $html = '<!doctype html><html><head><base href="https://beachguide.ph/guide/"><link rel="stylesheet" href="/css/site.css"><link rel="icon" href="/favicon.png">'
            . '<link rel="preload" as="font" href="/fonts/a.woff2" crossorigin><script src="../js/app.js"></script><script async src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>'
            . '<meta property="og:image" content="https://beachguide.ph/share.jpg"><style>.hero{background:url("/img/bg.jpg")}</style>'
            . '<script type="application/ld+json">{"@type":"Organization","logo":"https:\/\/beachguide.ph\/logo.png","image":["https://beachguide.ph/a.jpg"]}</script></head><body>'
            . '<img src="data:image/gif;base64,R0lGOD" data-src="pics/lazy.jpg" alt="x"><img src="pic one.jpg" srcset="w_300,h_200.jpg 1x, big.jpg 2x" alt="y">'
            . '<img src="a.jpg" srcset="s.jpg 300w,m.jpg 600w" alt="z"><picture><source srcset="p.webp 1x"></picture><noscript><img src="https://www.facebook.com/tr?id=1"></noscript>'
            . '<div style="background-image: url(\'../img/tile.png\')">x</div><video poster="/v.jpg"><source src="/v.mp4"></video></body></html>';
        $files = collect((new Crawler())->read($html, self::BASE . '/guide/page')['facts']['resources'])->keyBy('url');

        $g = self::BASE . '/guide/';
        foreach ([$g . 'pics/lazy.jpg' => 'picture', $g . 'pic%20one.jpg' => 'picture', $g . 'w_300,h_200.jpg' => 'picture (one of its sizes)', $g . 'big.jpg' => 'picture (one of its sizes)',
            $g . 's.jpg' => 'picture (one of its sizes)', $g . 'm.jpg' => 'picture (one of its sizes)', $g . 'p.webp' => 'picture (one of its sizes)',
            self::BASE . '/img/tile.png' => 'background picture', self::BASE . '/v.jpg' => 'video poster', self::BASE . '/v.mp4' => 'video',
            self::BASE . '/css/site.css' => 'style file', self::BASE . '/favicon.png' => 'site icon', self::BASE . '/fonts/a.woff2' => 'font', self::BASE . '/js/app.js' => 'script',
            self::BASE . '/share.jpg' => 'share picture (og:image)', self::BASE . '/img/bg.jpg' => 'background picture', self::BASE . '/logo.png' => 'picture in the structured data',
            self::BASE . '/a.jpg' => 'picture in the structured data', $g . 'a.jpg' => 'picture'] as $url => $where) {
            $this->assertTrue($files->has($url), $url . ' was not listed: ' . implode(', ', $files->keys()->all()));
            $this->assertSame($where, $files[$url]['where'], $url);
        }
        $this->assertSame('script', $files[self::BASE . '/js/app.js']['kind'], '"../js" from /guide/ is /js');
        $this->assertSame('font', $files[self::BASE . '/fonts/a.woff2']['kind']);
        $this->assertFalse($files->keys()->contains(fn ($u) => str_contains($u, 'googletagmanager') || str_contains($u, 'facebook.com') || str_starts_with($u, 'data:')),
            'trackers, pixels in <noscript> and inline pictures are not asked for');
        $this->assertSame(['a.jpg', 'b,c.jpg'], Crawler::srcset('a.jpg 1x,b,c.jpg 2x'));
        $this->assertSame('https://x.ph/b/c.jpg', Crawler::tidy('https://x.ph/a/../b/./c.jpg#top'));
        $this->assertSame([], \App\Modules\SeoManager\Services\Checks\PageFiles::look([self::BASE . '/x.jpg' => ['kind' => 'image', 'referer' => null]], -1),
            'out of time: nothing is asked, so nothing is called broken (asked at the next check)');
    }

    public function test_a_check_finds_the_pictures_and_files_that_do_not_load_and_sees_them_mended(): void
    {
        $fixed = false;
        $asked = [];
        Http::fake(function (Request $r) use (&$fixed, &$asked) {
            $url = $r->url();
            $asked[] = [$r->method(), $url, $r->header('Referer')[0] ?? null, $r->header('User-Agent')[0] ?? null];
            $base = self::BASE;
            $layout = fn (string $body, string $head = '') => '<!doctype html><html lang="en"><head><title>Beach Guide Philippines: every beach worth a trip</title>'
                . '<link rel="stylesheet" href="/css/site.css"><script async src="https://www.googletagmanager.com/gtag/js?id=G-1"></script>' . $head . '</head>'
                . '<body><header><img src="/img/logo.png" alt="Beach Guide"></header><h1>Beaches</h1><p>' . str_repeat('sand ', 400) . '</p>' . $body . '</body></html>';
            $img = fn (string $type = 'image/jpeg') => Http::response('', 200, ['Content-Type' => $type]);
            $page = [
                $base . '/' => $layout('<a href="/a">A</a><a href="/b">B</a><a href="/c">C</a>'),
                $base . '/a' => $layout('<img src="/uploads/gone.jpg" alt="gone"><img src="data:image/gif;base64,R0lGOD" data-src="/uploads/soft.jpg" alt="lazy"><noscript><img src="https://www.facebook.com/tr?id=1"></noscript>',
                    '<meta property="og:image" content="https://beachguide.ph/uploads/share.jpg">'),
                $base . '/b' => $layout('<img src="https://cdn.example/pic.jpg" alt="hotlinked"><div style="background-image:url(\'../img/bg.jpg\')">x</div>'),
                $base . '/c' => $layout('<script src="/js/old.js"></script><video poster="/img/poster.jpg"></video>'),
            ];
            if (isset($page[$url])) {
                return Http::response($page[$url], 200, ['Content-Type' => 'text/html; charset=utf-8']);
            }

            return match (true) {
                $url === $base . '/sitemap.xml' => Http::response(self::sitemap([$base . '/', $base . '/a', $base . '/b', $base . '/c'])),
                $url === $base . '/robots.txt' => Http::response("User-agent: *\nAllow: /\nSitemap: " . $base . "/sitemap.xml\n"),
                $url === 'http://beachguide.ph/' => Http::response('', 301, ['Location' => $base . '/']),
                $url === 'https://www.beachguide.ph/' => Http::response('', 301, ['Location' => $base . '/']),
                str_starts_with($url, $base . '/axis-seo-check-'), $url === $base . '/favicon.ico' => Http::response('Not found', 404),
                $url === $base . '/css/site.css' => Http::response('@font-face{font-family:B;src:url("../fonts/brand.woff2?v=2#iefix") format("woff2")} .x{background:url(/img/bg.jpg)}', 200, ['Content-Type' => 'text/css']),
                $url === $base . '/img/logo.png' => $fixed ? $img('image/png') : Http::response('Not found', 404),
                str_starts_with($url, $base . '/fonts/brand.woff2') => $fixed ? $img('font/woff2') : Http::response('Not found', 404),
                $url === $base . '/uploads/gone.jpg' => Http::response('Not found', 404),
                // a missing file the site answers with a page (status 200)
                $url === $base . '/uploads/soft.jpg' => $fixed ? $img() : Http::response('<html>Home</html>', 200, ['Content-Type' => 'text/html']),
                $url === $base . '/js/old.js' => $fixed ? $img('application/javascript') : Http::response('Not found', 404),
                // a CDN that refuses a robot's HEAD but gives the picture to a visitor of the page
                $url === 'https://cdn.example/pic.jpg' => $r->method() === 'HEAD' ? Http::response('', 403) : $img(),
                in_array($url, [$base . '/uploads/share.jpg', $base . '/img/bg.jpg', $base . '/img/poster.jpg'], true) => $img(),
                default => null,   // anything else is a stray request (Http::preventStrayRequests)
            };
        });

        $admin = $this->admin();
        $site = $this->site('touristguideph', self::BASE);
        $run = Analyzer::queue($site, 'manual');
        (new Analyzer($run))->handle();
        $run->refresh();
        $this->assertSame(SeoRun::DONE, $run->status, (string) $run->error);

        $issues = SeoIssue::where('siteId', $site->id)->whereIn('code', ['broken_images', 'broken_files'])->get();
        // the layout's logo: one problem listing the pages
        $logo = $issues->first(fn ($i) => $i->code === 'broken_images' && $i->url === null);
        $this->assertNotNull($logo, 'the logo on every page');
        $this->assertSame(self::BASE . '/img/logo.png', $logo->subject);
        $this->assertSame('A picture on 4 pages does not load: /img/logo.png', $logo->title);
        $this->assertSame('high', $logo->severity);
        $this->assertSame(4, $logo->evidence['total']);
        $this->assertSame('is not there (404)', $logo->evidence['files'][0]['why']);
        $this->assertSame(Analyzer::HOW['broken_images'], $logo->instructions);
        // the font named in the site's style file
        $font = $issues->first(fn ($i) => $i->code === 'broken_files' && $i->url === null);
        $this->assertSame(self::BASE . '/fonts/brand.woff2?v=2', $font->subject);
        $this->assertSame('font (named in site.css)', $font->evidence['files'][0]['where']);
        $this->assertSame('medium', $font->severity);
        // one page's own pictures: one missing, one answered with a web page
        $a = $issues->first(fn ($i) => $i->code === 'broken_images' && $i->url === self::BASE . '/a');
        $this->assertSame('2 pictures do not load', $a->title);
        $why = collect($a->evidence['files'])->pluck('why', 'url');
        $this->assertSame('is not there (404)', $why[self::BASE . '/uploads/gone.jpg']);
        $this->assertSame('answers with a web page, not the picture', $why[self::BASE . '/uploads/soft.jpg']);
        // one page's script
        $c = $issues->first(fn ($i) => $i->code === 'broken_files' && $i->url === self::BASE . '/c');
        $this->assertSame('1 file does not load (script)', $c->title);
        $this->assertSame('high', $c->severity);
        $this->assertCount(4, $issues, 'the hotlinked picture loads for a visitor; trackers are not asked for: ' . $issues->pluck('title')->implode(' | '));
        $this->assertFalse(collect($asked)->contains(fn ($x) => str_contains($x[1], 'googletagmanager') || str_contains($x[1], 'facebook.com')));
        $cdn = collect($asked)->first(fn ($x) => $x[0] === 'GET' && $x[1] === 'https://cdn.example/pic.jpg');
        $this->assertSame(self::BASE . '/b', $cdn[2], 'asked again like a browser on the page');
        $this->assertStringContainsString('Chrome', (string) $cdn[3]);

        $health = collect($run->stats['health'])->keyBy('key');
        $this->assertSame('fail', $health['files']['state']);
        $this->assertStringContainsString('5 pictures and files do not load, on 4 pages', $health['files']['note']);
        $steps = collect($run->toBrief()['steps'])->keyBy('key');
        $this->assertSame('done', $steps['files']['state']);
        $this->assertStringContainsString('5 do not load', (string) $steps['files']['note']);
        $facts = SeoPage::where('siteId', $site->id)->where('urlHash', sha1(self::BASE . '/a'))->first()->facts;
        $this->assertArrayNotHasKey('resources', $facts, 'the list of files is not kept');
        $this->assertCount(4, $facts['broken'], 'its own two pictures, and the layout\'s logo and font');
        $this->assertContains('broken_images', SeoPage::where('siteId', $site->id)->where('urlHash', sha1(self::BASE . '/b'))->first()->codes, 'the logo is on the Pages tab of every page');
        $this->assertStringContainsString('Files that do not load: ' . self::BASE . '/uploads/gone.jpg (picture, is not there (404))', SeoExport::evidence($a->evidence));
        $this->assertSame('technical', \App\Modules\SeoManager\Services\Plans\TaskGroups::ofCode('broken_files'));

        // the action plan looks again after it is marked done
        $item = (new SeoPlanItem())->forceFill(['usersId' => $admin->id, 'siteId' => $site->id, 'issueIds' => [$a->id], 'checkRule' => ['type' => 'problem', 'value' => null]]);
        $look = (new PlanChecks())->judge($item, $site);
        $this->assertSame(SeoPlanItem::MISSING, $look['state']);
        $this->assertStringContainsString('2 still do not load: beachguide.ph/uploads/gone.jpg (is not there (404))', $look['note']);

        // the site is mended, all but one picture: the next check closes the rest
        $fixed = true;
        $this->travel(1)->days();
        $run2 = Analyzer::queue($site, 'manual');
        (new Analyzer($run2))->handle();
        $this->assertSame(SeoRun::DONE, $run2->refresh()->status, (string) $run2->error);
        $this->assertSame(SeoIssue::GONE, $logo->refresh()->status);
        $this->assertSame(SeoIssue::GONE, $font->refresh()->status);
        $this->assertSame(SeoIssue::GONE, $c->refresh()->status);
        $a->refresh();
        $this->assertSame(SeoIssue::OPEN, $a->status);
        $this->assertSame('1 picture does not load', $a->title);
        $this->assertSame([self::BASE . '/uploads/gone.jpg'], array_column($a->evidence['files'], 'url'));
        $look = (new PlanChecks())->judge($item, $site);
        $this->assertSame('Still does not load: beachguide.ph/uploads/gone.jpg (is not there (404)).', $look['note']);
    }

    public function test_anee_pages_get_their_broken_pictures_mended_by_ds_axis_with_undo(): void
    {
        config(['anisystem.url' => 'https://anee.io']);
        $id = (int) DB::table('as_site_pages')->insertGetId([
            'section' => 'blog', 'slug' => 'rice-pest', 'lang' => 'en', 'category' => 'Palay', 'title' => 'Rice pests', 'metaTitle' => 'Rice pests in the Philippines', 'metaDescription' => 'The pests of palay and what to do.',
            'focusKeyword' => 'rice pest', 'keywords' => json_encode(['rice pest']), 'excerpt' => 'Pests of palay.',
            'heroImage' => json_encode(['src' => '/images/site/rice.jpg', 'alt' => 'Palay', 'credit' => '']),
            'blocks' => json_encode([
                ['type' => 'text', 'text' => 'The rice bug sucks the grains.'],
                ['type' => 'image', 'src' => 'https://media.example/storage/anisystem/site/blog/rice-pest/bug-abc123.jpg', 'alt' => 'Rice bug', 'caption' => ''],
                ['type' => 'text', 'text' => 'Plant at the same time as your neighbours.'],
            ]),
            'status' => 'published', 'deleteStatus' => 1, 'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30),
        ]);
        $live = 'https://anee.io/blog/rice-pest';
        Http::fake(function (Request $r) use ($id, $live) {
            $url = $r->url();
            if ($url === $live) {
                $p = DB::table('as_site_pages')->find($id);
                $hero = json_decode((string) $p->heroImage, true);
                $abs = fn ($s) => str_starts_with($s, '/') ? 'https://anee.io' . $s : $s;
                $body = '';
                foreach (json_decode((string) $p->blocks, true) as $b) {
                    $body .= $b['type'] === 'image' ? '<img src="' . $b['src'] . '" alt="' . $b['alt'] . '">' : '<p>' . $b['text'] . '</p>';
                }

                return Http::response('<!doctype html><html lang="en"><head><title>' . $p->metaTitle . '</title>' . ($hero ? '<meta property="og:image" content="' . $abs($hero['src']) . '">' : '') . '</head><body><h1>Rice pests</h1>'
                    . ($hero ? '<img src="' . $hero['src'] . '" alt="' . $hero['alt'] . '">' : '') . $body . '<p>' . str_repeat('palay ', 400) . '</p></body></html>', 200, ['Content-Type' => 'text/html']);
            }
            if ($url === 'https://anee.io/sitemap.xml') {
                return Http::response(self::sitemap([$live]));
            }
            if ($url === 'https://anee.io/images/site/rice.webp') {
                return Http::response('', 200, ['Content-Type' => 'image/webp']);   // the same picture, saved as .webp
            }

            return str_contains($url, 'anee.io') || str_contains($url, 'media.example') ? Http::response('Not found', 404) : null;
        });

        $admin = $this->admin();
        $site = $this->site('anee', 'https://anee.io');
        SeoSetting::for($admin->id)->update(['autoApprove' => true]);
        (new Analyzer(Analyzer::queue($site, 'manual')))->handle();
        $issue = SeoIssue::where('siteId', $site->id)->where('code', 'broken_images')->firstOrFail();
        $this->assertSame($live, $issue->url);
        $this->assertSame('2 pictures do not load', $issue->title, 'the main picture (also the share picture) and the picture block');

        // into the action plan first, so the change shows there with Undo
        $this->assertSame(0, PictureMend::work(), 'not in the plan yet');
        PlanIntake::work();
        $item = SeoPlanItem::where('siteId', $site->id)->get()->first(fn ($i) => in_array($issue->id, $i->issueIds ?: [], true));
        $this->assertSame('Make the pictures on /blog/rice-pest load again', $item->title);

        // the main picture loads as .webp; the other is nowhere, but one check is not enough to take it off
        $this->assertSame(1, PictureMend::work());
        $row = DB::table('as_site_pages')->find($id);
        $this->assertSame('/images/site/rice.webp', json_decode($row->heroImage, true)['src']);
        $this->assertSame('Palay', json_decode($row->heroImage, true)['alt']);
        $this->assertCount(3, json_decode($row->blocks, true));
        $this->assertSame(PictureMend::WHO, $row->editedBy);
        $first = SeoPageChange::where('appliedBy', PictureMend::WHO)->firstOrFail();
        $this->assertSame([$item->id], $first->itemIds);
        $this->assertSame(SeoIssue::OPEN, $issue->refresh()->status);
        $this->assertSame(0, PictureMend::work(), 'tried once per check');

        // the next check, half a day later, finds the picture block broken again: it is taken off
        $this->travel(13)->hours();
        (new Analyzer(Analyzer::queue($site, 'manual')))->handle();
        $issue->refresh();
        $this->assertSame('1 picture does not load', $issue->title);
        $this->assertSame(1, PictureMend::work());
        $blocks = json_decode(DB::table('as_site_pages')->find($id)->blocks, true);
        $this->assertSame(['text', 'text'], array_column($blocks, 'type'));
        $issue->refresh();
        $this->assertSame(SeoIssue::APPLIED, $issue->status);
        $this->assertStringContainsString('was taken off the page', $issue->detail);
        $item->refresh();
        $this->assertSame(SeoPlanItem::DONE, $item->status);
        $this->assertSame(PictureMend::DONE_BY, $item->doneBy);
        $job = collect(Autopilot::status($admin->id)['jobs'])->firstWhere('key', 'pictures');
        $this->assertSame(['on', '2 page changes this week'], [$job['state'], $job['last']]);

        // Undo: the picture is back, the problem and its thing are open again, and DS AXIS leaves that page alone
        $second = SeoPageChange::where('appliedBy', PictureMend::WHO)->orderByDesc('id')->first();
        DB::transaction(fn () => DesktopApp::undoPage($second, 'Test Admin'));
        $this->assertCount(3, json_decode(DB::table('as_site_pages')->find($id)->blocks, true));
        $this->assertSame(SeoIssue::OPEN, $issue->refresh()->status);
        $this->assertSame(SeoPlanItem::TODO, $item->refresh()->status);
        Cache::flush();
        $this->assertSame(0, PictureMend::work());
        $this->assertSame(2, SeoPageChange::where('appliedBy', PictureMend::WHO)->count());
    }
}
