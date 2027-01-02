<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use App\Modules\VetDentistry\Services\WordPress\WpSites;
use App\Modules\VetDentistry\Services\WordPress\WpWorker;
use Illuminate\Support\Facades\Http;

/**
 * Veterinary Dentistry > WordPress sites (2027-01-02): the main website (DS AXIS SEO Connector) and the
 * course site (DS AXIS Course Connector): added here, connected by the code pasted into the plugin, the
 * plugin's hello (POST /api/vd-wp/v1/hello, resources/wordpress/CONTRACT.md section 4), Check connection
 * and the plugins' .zip files.
 */
class VdWordPressTest extends VetDentistryTestCase
{
    /** The plugin's hello, signed as the plugin signs it (the same helper the plugins' own tests use). */
    private function hello(VdWpSite $site, array $info, ?int $time = null, ?string $nonce = null, ?string $secret = null)
    {
        $body = json_encode($info, JSON_UNESCAPED_SLASHES);
        $headers = WpClient::sign($secret ?? (string) $site->secret, (string) $site->siteKey, 'hello', $body, $time, $nonce);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('POST', '/api/vd-wp/v1/hello', [], [], [], $server, $body);
    }

    public function test_a_site_is_added_and_its_connection_code_is_only_for_who_manages_it(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('vd-wordpress.save'), ['role' => 'main', 'name' => 'Main site', 'url' => 'not a url'])->assertStatus(422);
        $r = $this->actingAs($admin)->postJson(route('vd-wordpress.save'), ['role' => 'main', 'name' => 'Main site', 'url' => 'vetdentistry.example.test/'])->assertOk();
        $site = VdWpSite::findOrFail($r->json('data.id'));
        $this->assertSame(['main', 'https://vetdentistry.example.test', 'new'], [$site->role, $site->url, $site->status]);
        $code = json_decode(base64_decode(strtr((string) $r->json('data.code'), '-_', '+/')), true);
        $this->assertSame(['main', $site->siteKey, $site->secret], [$code['role'], $code['site'], $code['secret']]);
        $this->actingAs($admin)->postJson(route('vd-wordpress.save'), ['role' => 'main', 'name' => 'Again', 'url' => 'https://vetdentistry.example.test'])->assertStatus(422);

        // a new code: the old secret stops working
        $old = $site->secret;
        $this->actingAs($admin)->postJson(route('vd-wordpress.code'), ['id' => $site->id, 'fresh' => 1])->assertOk();
        $this->assertNotSame($old, $site->fresh()->secret);

        // Email support manages the course site, not the main website (SEO Manager's)
        $support = $this->subAccount(['vd.support']);
        $this->actingAs($support)->postJson(route('vd-wordpress.code'), ['id' => $site->id])->assertStatus(403);
        $this->actingAs($support)->postJson(route('vd-wordpress.save'), ['role' => 'main', 'name' => 'Mine', 'url' => 'https://other.example.test'])->assertStatus(403);
        $this->actingAs($support)->postJson(route('vd-wordpress.delete'), ['id' => $site->id])->assertStatus(403);
        $this->actingAs($support)->postJson(route('vd-wordpress.save'), ['role' => 'course', 'name' => 'Courses', 'url' => 'https://learn.example.test'])->assertOk();
    }

    public function test_the_plugins_hello_connects_the_site_and_is_refused_when_it_is_not_signed_fresh_and_once(): void
    {
        $site = VdWpSite::make('main', 'Main site', 'https://vetdentistry.example.test');
        $info = ['plugin' => 'seo', 'version' => '1.0.0', 'wp' => '6.9', 'php' => '8.2.12', 'seo_plugin' => 'yoast', 'secret_thing' => 'never kept'];

        $nonce = str_repeat('ab', 16);
        $r = $this->hello($site, $info, null, $nonce)->assertOk()->assertJsonPath('ok', true)->assertJsonPath('data.name', 'Main site');
        // signed like the plugin's own answers, so the plugin can tell it is ours
        $this->assertSame(WpClient::replySignature((string) $site->secret, $nonce, (string) $r->getContent()), $r->headers->get('X-DSAXIS-Reply'));
        $site->refresh();
        $this->assertSame(['connected', 'seo', '6.9', 'yoast'], [$site->status, $site->info['plugin'], $site->info['wp'], $site->info['seo_plugin']]);
        $this->assertArrayNotHasKey('secret_thing', $site->info);

        // the same call again, an old one, another secret, the other plugin's code
        $this->hello($site, $info, null, $nonce)->assertStatus(401)->assertJsonPath('error.code', 'replay');
        $this->hello($site, $info, time() - 400)->assertStatus(401)->assertJsonPath('error.code', 'clock');
        $this->hello($site, $info, null, null, 'not-the-secret')->assertStatus(401)->assertJsonPath('error.code', 'bad_signature');
        $this->hello($site, ['plugin' => 'course'] + $info)->assertStatus(403)->assertJsonPath('error.code', 'not_allowed');
        $this->call('POST', '/api/vd-wp/v1/hello', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);
    }

    public function test_check_connection_reads_the_plugin_and_says_why_when_it_cannot(): void
    {
        $admin = $this->admin();
        $site = VdWpSite::make('course', 'Courses', 'https://learn.example.test');
        $other = VdWpSite::make('main', 'Main site', 'https://vetdentistry.example.test');
        $down = false;
        $up = WpClient::fakeReply($site, ['plugin' => 'course', 'version' => '1.0.0', 'wp' => '6.9', 'learndash' => '4.20', 'keap_bridge' => 'wpfusion']);
        Http::fake([
            'https://learn.example.test/wp-json/dsaxis/v1/ping' => function ($request) use (&$down, $up) {
                return $down ? Http::response('down', 503) : $up($request);
            },
            'https://vetdentistry.example.test/wp-json/dsaxis/v1/ping' => WpClient::fakeReply($other, ['plugin' => 'course']),
        ]);

        $this->actingAs($admin)->postJson(route('vd-wordpress.check'), ['id' => $site->id])->assertOk()
            ->assertJsonPath('message', 'Connected (WordPress 6.9, plugin 1.0.0, LearnDash 4.20, Keap bridge: wpfusion).');
        $this->assertSame('connected', $site->fresh()->status);

        // the main website answered with the course plugin
        $this->actingAs($admin)->postJson(route('vd-wordpress.check'), ['id' => $other->id])->assertStatus(422);
        $this->assertSame('error', $other->fresh()->status);
        $this->assertStringContainsString('DS AXIS SEO Connector', (string) $other->fresh()->lastError);

        // the worker checks connected sites again every 30 minutes, two a minute
        $down = true;
        $this->travel(31)->minutes();
        (new WpWorker())->minute(now('Asia/Manila'));
        $this->assertSame('error', $site->fresh()->status);
    }

    public function test_the_plugins_download_as_zip_files_wordpress_can_install(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('No zip extension here.');
        }
        $this->assertNotNull(WpSites::pluginVersion('seo'));
        $this->assertNotNull(WpSites::pluginVersion('course'));
        $r = $this->actingAs($this->admin())->get(route('vd-wordpress.plugin', ['plugin' => 'seo']))->assertOk();
        $file = $r->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $this->assertNotFalse($zip->locateName('dsaxis-seo-connector/dsaxis-seo-connector.php'));
        $zip->close();
        $this->actingAs($this->admin())->get(route('vd-wordpress.plugin', ['plugin' => 'nope']))->assertNotFound();
    }
}
