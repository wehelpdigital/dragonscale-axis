<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Support\SeoExtension;
use ZipArchive;

/** Every SEO Manager page opens, signed in only, and none uses a browser dialog. */
class PagesTest extends SeoTestCase
{
    private const PAGES = ['/seo-manager', '/seo-sites', '/seo-plans', '/seo-keywords', '/seo-research', '/seo-reports', '/seo-reports?tab=impact', '/seo-reports?tab=batches', '/seo-goals', '/seo-growth', '/seo-settings',
        '/seo-behavior', '/seo-behavior-pages', '/seo-behavior-page?path=%2F', '/seo-behavior-heatmap', '/seo-behavior-journeys', '/seo-behavior-visits', '/seo-behavior-visit?id=1',
        '/seo-behavior-actions', '/seo-behavior-live', '/seo-behavior-search', '/seo-behavior-setup'];

    public function test_guests_are_sent_to_sign_in(): void
    {
        foreach (self::PAGES as $p) {
            $this->get($p)->assertRedirect();
        }
        $this->get('/seo-issues')->assertRedirect(route('login'));
        $this->getJson('/seo-sites-data')->assertStatus(401);
    }

    public function test_every_page_opens_empty_and_with_data_without_browser_dialogs(): void
    {
        $admin = $this->admin();
        $pages = self::PAGES;
        foreach ($pages as $p) {
            $this->assertPageIsClean($this->actingAs($admin)->get($p)->assertOk()->getContent(), $p . ' (empty)');
        }

        $site = $this->site('touristguideph', 'https://touristguide.ph');
        SeoIssue::create(['usersId' => $admin->id, 'siteId' => $site->id, 'fingerprint' => 'f', 'code' => 'title_short', 'category' => 'content',
            'severity' => 'low', 'title' => 'Title too short', 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'fixField' => 'title', 'delete_status' => 'active']);
        SeoRun::create(['usersId' => $admin->id, 'siteId' => $site->id, 'trigger' => 'manual', 'status' => SeoRun::DONE, 'score' => 88,
            'summary' => 'Fine.', 'stats' => ['ran' => []], 'steps' => []]);
        $pages[] = '/seo-site?id=' . $site->id;
        $pages[] = '/seo-keywords?siteId=' . $site->id;
        $pages[] = '/seo-plans?siteId=' . $site->id;
        foreach ($pages as $p) {
            $html = $this->actingAs($admin)->get($p)->assertOk()->getContent();
            $this->assertPageIsClean($html, $p);
        }

        // the data each page loads
        foreach (['/seo-sites-data', '/seo-issues-data', '/seo-issues-data?view=fixed', '/seo-keywords-data?siteId=' . $site->id,
            '/seo-research-data', '/seo-research-data?tab=backlink', '/seo-reports-data?range=7', '/seo-plans-data?business=touristguideph', '/seo-reports-batches', '/seo-pipeline-data', '/seo-fixes-data', '/seo-site-data?id=' . $site->id] as $u) {
            $this->actingAs($admin)->getJson($u)->assertOk()->assertJsonPath('success', true);
        }
        $this->actingAs($admin)->getJson('/seo-reports-data?range=custom&from=2026-12-01&to=2026-12-10')->assertOk();
    }

    /** The Problems page became part of the action plan on 2026-12-21: no menu has it, old links still arrive. */
    public function test_the_problems_page_is_the_action_plan_now(): void
    {
        $admin = $this->admin();
        $site = $this->site('meetly', 'https://meetly.example');
        $this->site('anee', 'https://anee.io');
        $this->actingAs($admin)->get('/seo-issues')->assertRedirect(route('seo.plans'));
        $this->actingAs($admin)->get('/seo-issues?siteId=' . $site->id . '&category=growth')->assertRedirect(route('seo.plans', ['siteId' => $site->id]));
        $html = $this->actingAs($admin)->get('/seo-plans?siteId=' . $site->id)->assertOk()->getContent();
        $this->assertStringContainsString('business: "meetly"', $html, 'the company of that website');
        foreach (['/seo-manager', '/seo-plans', '/seo-site?id=' . $site->id, '/seo-goals', '/seo-research'] as $p) {
            $html = $this->actingAs($admin)->get($p)->assertOk()->getContent();
            $this->assertStringNotContainsString(route('seo.issues') . '"', str_replace('\/', '/', $html), $p . ' still links to the Problems page');
        }
    }

    /**
     * A folder in public/ with a page's name is served by the web server before Laravel:
     * /seo-manager became /seo-manager/ and was refused while the module's own files sat in
     * public/seo-manager. Checks every page address of the app, not only this module's.
     */
    public function test_no_public_folder_has_the_name_of_a_page(): void
    {
        $clashes = [];
        foreach (app('router')->getRoutes() as $route) {
            $uri = trim($route->uri(), '/');
            if ($uri === '' || str_contains($uri, '{') || !in_array('GET', $route->methods(), true)) {
                continue;
            }
            if (is_dir(public_path($uri))) {
                $clashes[] = '/' . $uri;
            }
        }
        $this->assertSame([], $clashes, 'these pages share their address with a folder in public/');
    }

    public function test_the_shared_script_and_the_extension_use_no_browser_dialogs(): void
    {
        $files = array_merge([public_path('seo-app/seo-manager.js')], glob(resource_path('seo-extension/*.js')));
        foreach ($files as $f) {
            $js = self::withoutComments((string) file_get_contents($f));
            $this->assertDoesNotMatchRegularExpression('/(?<![\w.])(alert|confirm|prompt)\s*\(/', $js, basename($f));
            $this->assertDoesNotMatchRegularExpression('/window\.(alert|confirm|prompt)\b/', $js, basename($f));
        }
    }

    public function test_the_extension_downloads_as_a_zip_aimed_at_this_server(): void
    {
        $res = $this->actingAs($this->admin())->get('/seo-settings-ext-download')->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'seo') . '.zip';
        file_put_contents($path, $res->streamedContent() ?: $res->getContent());
        if (!file_exists($path) || filesize($path) === 0) {
            $file = $res->baseResponse->getFile()->getPathname();
            copy($file, $path);
        }

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $manifest = json_decode((string) $zip->getFromName('ds-axis-seo-helper/manifest.json'), true);
        $this->assertSame(SeoExtension::version(), $manifest['version']);
        $this->assertSame(3, $manifest['manifest_version']);
        $this->assertStringContainsString(url('/'), (string) $zip->getFromName('ds-axis-seo-helper/config.js'));
        $this->assertNotFalse($zip->getFromName('ds-axis-seo-helper/background.js'));
        $this->assertNotFalse($zip->getFromName('ds-axis-seo-helper/icons/icon128.png'));
        $zip->close();
        @unlink($path);
    }

    private function assertPageIsClean(string $html, string $page): void
    {
        // the page's own scripts (the layout's vendor scripts are not ours)
        preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#s', $html, $m);
        $inline = self::withoutComments(implode("\n", $m[1]));
        $this->assertDoesNotMatchRegularExpression('/(?<![\w.])(alert|confirm|prompt)\s*\(/', $inline, $page . ' uses a browser dialog');
        $this->assertStringContainsString('seo-app/seo-manager.js', $html, $page);
        $part = $this->seoPart($html);
        $this->assertNotSame('', $part, $page . ' has no SEO Manager page links');
        $this->assertStringNotContainsString('text-muted', $part, $page . ' uses text-muted');
    }

    private static function withoutComments(string $js): string
    {
        $js = preg_replace('#/\*.*?\*/#s', '', $js);

        return preg_replace('#(?<![:"\'\\\\])//[^\n]*#', '', $js);
    }

    /** The part of the page the module draws (after its nav). */
    private function seoPart(string $html): string
    {
        $i = strpos($html, 'aria-label="SEO Manager pages"');

        return $i === false ? '' : substr($html, $i);
    }
}
