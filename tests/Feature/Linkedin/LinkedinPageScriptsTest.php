<?php

namespace Tests\Feature\Linkedin;

/**
 * 2026-12-02: the Campaigns page only showed "loading": a line break inside a
 * JavaScript string broke the page's whole script. Every LinkedIn page's
 * inline scripts are now checked to parse (with Node, when it is installed).
 */
class LinkedinPageScriptsTest extends LinkedinTestCase
{
    private const PAGES = ['linkedin.index', 'linkedin-flows.index', 'linkedin-flows.review', 'linkedin-prospects.index', 'linkedin-messages.index',
        'linkedin-comments.index', 'linkedin-settings.index'];

    public function test_every_linkedin_page_script_parses(): void
    {
        $node = trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('Node is not installed here.');
        }
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        // A campaign and Engage as flows (2026-12-15): their builder pages are checked too.
        $flow = $this->searchFlow();
        $pages = array_merge(array_map(fn ($r) => route($r), self::PAGES), [route('linkedin-flows.edit', ['id' => $flow->id]), $this->postsFlowUrl()]);

        $checker = tempnam(sys_get_temp_dir(), 'li-js') . '.js';
        file_put_contents($checker, 'const fs = require("fs"); const src = fs.readFileSync(process.argv[2], "utf8");'
            . ' try { new Function(src); } catch (e) { console.log(e.message); process.exit(1); }');
        try {
            foreach ($pages as $route) {
                $html = $this->actingAs($this->admin())->get($route)->assertOk()->getContent();
                preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#is', $html, $m);
                foreach ($m[1] as $i => $script) {
                    $file = tempnam(sys_get_temp_dir(), 'li-page');
                    file_put_contents($file, $script);
                    $out = [];
                    exec('node ' . escapeshellarg($checker) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
                    @unlink($file);
                    $this->assertSame(0, $code, $route . ' script ' . ($i + 1) . ': ' . implode(' ', $out));
                }
            }
        } finally {
            @unlink($checker);
        }
    }
}
