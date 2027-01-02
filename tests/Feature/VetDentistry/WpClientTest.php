<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use Illuminate\Support\Facades\Http;

/** The signed calls to the WordPress plugins (resources/wordpress/CONTRACT.md). */
class WpClientTest extends VetDentistryTestCase
{
    public function test_a_call_is_signed_its_answer_must_be_signed_and_the_other_address_is_tried(): void
    {
        $site = VdWpSite::make('course', 'Courses', 'courses.example.test/');
        $this->assertSame('https://courses.example.test', $site->url);
        $this->assertMatchesRegularExpression('/^ws_[a-z0-9]{24}$/', $site->siteKey);
        $code = json_decode(base64_decode(strtr($site->connectionCode('https://axis.test'), '-_', '+/')), true);
        $this->assertSame(['v' => 1, 'axis' => 'https://axis.test', 'site' => $site->siteKey, 'secret' => $site->secret, 'role' => 'course'], $code);

        Http::fake([
            'https://courses.example.test/wp-json/dsaxis/v1/user_lookup' => Http::response('Not found', 404),
            'https://courses.example.test/?rest_route=*' => WpClient::fakeReply($site, ['found' => true, 'user' => ['id' => 4]]),
        ]);
        $data = WpClient::for($site)->call('user_lookup', ['email' => 'ann@example.com']);
        $this->assertSame(['found' => true, 'user' => ['id' => 4]], $data);
        Http::assertSent(function ($r) use ($site) {
            if (! str_contains($r->url(), 'rest_route')) {
                return false;
            }
            $h = fn ($k) => $r->header($k)[0] ?? '';
            $want = hash_hmac('sha256', $h('X-DSAXIS-Time') . "\n" . $h('X-DSAXIS-Nonce') . "\nuser_lookup\n" . $r->body(), $site->secret);

            return $h('X-DSAXIS-Site') === $site->siteKey && hash_equals($want, $h('X-DSAXIS-Signature')) && json_decode($r->body(), true) === ['email' => 'ann@example.com'];
        });
    }

    public function test_an_unsigned_or_refused_answer_is_an_error_that_says_why(): void
    {
        $site = VdWpSite::make('main', 'Main', 'https://main.example.test');
        $other = VdWpSite::make('main', 'Other', 'https://other.example.test');
        Http::fake([
            'https://main.example.test/wp-json/dsaxis/v1/ping' => WpClient::fakeReply($other, ['plugin' => 'seo']),
            'https://main.example.test/wp-json/dsaxis/v1/content_get' => WpClient::fakeReply($site, [], false, 404, ['code' => 'not_found', 'message' => 'No such post.']),
            'https://main.example.test/wp-json/dsaxis/v1/site_health' => Http::response('<html>Cloudflare</html>', 503),
        ]);
        $this->assertSame(['ok' => false, 'code' => 'unsigned'], array_intersect_key(WpClient::for($site)->check(), ['ok' => 1, 'code' => 1]));
        try {
            WpClient::for($site)->call('content_get', ['id' => 5]);
            $this->fail('not_found should throw');
        } catch (WpError $e) {
            $this->assertSame(['not_found', 'No such post.', 404], [$e->reason, $e->getMessage(), $e->status]);
        }
        $this->expectException(WpError::class);
        WpClient::for($site)->call('site_health');
    }
}
