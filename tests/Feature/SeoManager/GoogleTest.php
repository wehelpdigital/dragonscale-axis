<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Google;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Support\GoogleAuth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class GoogleTest extends SeoTestCase
{
    public function test_a_service_account_key_is_read_as_json_or_base64_and_anything_else_is_refused(): void
    {
        $json = json_encode($this->serviceAccount());

        $this->assertSame('seo-reader@axis-seo-test.iam.gserviceaccount.com', GoogleAuth::parse($json)['client_email']);
        $this->assertSame('seo-reader@axis-seo-test.iam.gserviceaccount.com', GoogleAuth::parse(base64_encode($json))['client_email']);
        $this->assertNull(GoogleAuth::parse('{"client_email":"x@y.z"}'));
        $this->assertNull(GoogleAuth::parse('{"client_email":"x@y.z","private_key":"not a key"}'));
        $this->assertNull(GoogleAuth::parse('hello'));
        $this->assertNull(GoogleAuth::parse(''));
    }

    public function test_the_key_is_kept_encrypted_and_never_sent_back_to_the_page(): void
    {
        $admin = $this->admin();
        $sa = $this->serviceAccount();

        $res = $this->actingAs($admin)->postJson('/seo-settings-google', ['json' => json_encode($sa)])->assertOk()->assertJsonPath('success', true);
        $this->assertStringNotContainsString('PRIVATE KEY', $res->getContent());
        $this->assertSame($sa['client_email'], $res->json('data.google.email'));

        $stored = (string) DB::table('seo_settings')->where('usersId', $admin->id)->value('googleCredentials');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('PRIVATE KEY', $stored);
        $this->assertStringNotContainsString($sa['client_email'], $stored);
        $this->assertSame($sa['private_key'], SeoSetting::for($admin->id)->google()['private_key']);

        $page = $this->actingAs($admin)->get('/seo-settings')->assertOk()->getContent();
        $this->assertStringNotContainsString('PRIVATE KEY', $page);
        $this->assertStringContainsString($sa['client_email'], $page);

        $this->actingAs($admin)->postJson('/seo-settings-google', ['json' => '{"nope":1}'])->assertStatus(422);
    }

    public function test_search_console_rows_come_back_by_dimension_with_a_signed_token(): void
    {
        $this->withGoogle();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => [
                ['keys' => ['resort in batangas', 'https://touristguide.ph/batangas-resorts'], 'clicks' => 12, 'impressions' => 640, 'ctr' => 0.01875, 'position' => 6.43],
                ['keys' => ['la union surf', 'https://touristguide.ph/la-union'], 'clicks' => 3.0, 'impressions' => 90, 'ctr' => 0.0333, 'position' => 11.0],
            ]]),
        ]);
        $google = Google::for(SeoSetting::for($this->admin()->id));

        $rows = $google->gscQuery('sc-domain:touristguide.ph', '2026-11-18', '2026-12-15', ['query', 'page'], 100);

        $this->assertSame([
            'query' => 'resort in batangas', 'page' => 'https://touristguide.ph/batangas-resorts',
            'clicks' => 12, 'impressions' => 640, 'ctr' => 0.01875, 'position' => 6.43,
        ], $rows[0]);
        $this->assertSame(3, $rows[1]['clicks']);

        Http::assertSent(function (Request $r) {
            if (!str_contains($r->url(), 'oauth2.googleapis.com/token')) {
                return false;
            }
            [$head, $claims, $sig] = explode('.', $r['assertion']);
            $c = json_decode(base64_decode(strtr($claims, '-_', '+/')), true);

            return $r['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer' && $sig !== ''
                && $c['scope'] === GoogleAuth::GSC && $c['iss'] === 'seo-reader@axis-seo-test.iam.gserviceaccount.com';
        });
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/sites/sc-domain%3Atouristguide.ph/searchAnalytics/query')
            && $r['dimensions'] === ['query', 'page'] && $r['startDate'] === '2026-11-18' && $r->hasHeader('Authorization', 'Bearer ya29.test'));
    }

    public function test_ga4_rows_are_named_by_their_headers_and_key_events_are_dropped_when_the_property_does_not_know_them(): void
    {
        $this->withGoogle();
        $calls = 0;
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'analyticsdata.googleapis.com/v1beta/properties/412345678:runReport' => function (Request $r) use (&$calls) {
                $calls++;
                if (collect($r['metrics'])->pluck('name')->contains('keyEvents')) {
                    return Http::response(['error' => ['code' => 400, 'message' => 'Field keyEvents is not a valid metric.']], 400);
                }

                return Http::response([
                    'dimensionHeaders' => [['name' => 'date']],
                    'metricHeaders' => [['name' => 'sessions', 'type' => 'TYPE_INTEGER'], ['name' => 'engagementRate', 'type' => 'TYPE_FLOAT']],
                    'rows' => [
                        ['dimensionValues' => [['value' => '20261215']], 'metricValues' => [['value' => '41'], ['value' => '0.61']]],
                    ],
                ]);
            },
        ]);
        $google = Google::for(SeoSetting::for($this->admin()->id));

        $rows = $google->gaReportWithKeyEvents('properties/412345678', '2026-11-20', '2026-12-17', ['date'], ['sessions', 'engagementRate']);

        $this->assertSame(2, $calls);
        $this->assertSame([['date' => '20261215', 'sessions' => 41.0, 'engagementRate' => 0.61]], $rows);
        $this->assertSame('2026-12-15', Google::gaDate('20261215'));
    }

    public function test_the_claude_key_comes_from_settings_and_is_checked_before_it_is_saved(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/seo-settings-ai', ['key' => 'hello', 'model' => 'claude-opus-5-5', 'effort' => 'medium'])
            ->assertStatus(422);
        $this->actingAs($admin)->postJson('/seo-settings-ai', ['key' => 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz', 'model' => 'gpt-4', 'effort' => 'medium'])
            ->assertStatus(422);
        $res = $this->actingAs($admin)->postJson('/seo-settings-ai', ['key' => 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz', 'model' => 'claude-sonnet-5-5', 'effort' => 'high'])
            ->assertOk()->assertJsonPath('data.ai.source', 'SEO Manager')->assertJsonPath('data.ai.model', 'claude-sonnet-5-5');
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz', $res->getContent());
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz', (string) DB::table('seo_settings')->value('aiKey'));

        Http::fake(['api.anthropic.com/*' => Http::response(self::claudeAnswer(['ok' => true]))]);
        $ai = new SeoAi(SeoSetting::for($admin->id));
        $ai->json('system', 'user', ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok'], 'additionalProperties' => false]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-api-key', 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz')
            && $r['model'] === 'claude-sonnet-5-5' && $r['output_config']['effort'] === 'high'
            && $r['output_config']['format']['type'] === 'json_schema' && $r['fallbacks'] === 'default'
            && $r->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01'));
    }
}
