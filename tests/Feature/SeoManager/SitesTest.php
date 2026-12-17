<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Support\Facades\Http;

class SitesTest extends SeoTestCase
{
    public function test_a_business_can_have_several_sites_and_each_host_is_added_once(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/seo-sites-save', [
            'businessKey' => 'touristguideph', 'name' => 'TouristGuide.ph', 'url' => 'https://www.TouristGuide.ph/',
            'ga4PropertyId' => 'properties/412345678',
        ])->assertOk()->assertJsonPath('success', true);

        $this->actingAs($admin)->postJson('/seo-sites-save', [
            'businessKey' => 'touristguideph', 'name' => 'Blog', 'url' => 'blog.touristguide.ph',
        ])->assertOk()->assertJsonPath('success', true);

        $this->actingAs($admin)->postJson('/seo-sites-save', [
            'businessKey' => 'anee', 'name' => 'anee.io', 'url' => 'https://anee.io',
        ])->assertOk();

        $sites = SeoSite::active()->orderBy('id')->get();
        $this->assertCount(3, $sites);
        $this->assertSame('touristguide.ph', $sites[0]->host);
        $this->assertSame('https://www.touristguide.ph', $sites[0]->url);
        $this->assertSame('412345678', $sites[0]->ga4PropertyId);
        $this->assertSame(['touristguideph', 'touristguideph', 'anee'], $sites->pluck('businessKey')->all());

        // the same host again (with or without www) is refused
        $this->actingAs($admin)->postJson('/seo-sites-save', [
            'businessKey' => 'anee', 'name' => 'Again', 'url' => 'http://touristguide.ph',
        ])->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame(3, SeoSite::active()->count());

        // the list groups them by business
        $data = $this->actingAs($admin)->getJson('/seo-sites-data')->assertOk()->json('data');
        $this->assertNotEmpty($data);
    }

    public function test_only_our_businesses_and_real_addresses_are_accepted(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->postJson('/seo-sites-save', ['businessKey' => 'nope', 'name' => 'X', 'url' => 'https://x.com'])
            ->assertStatus(422)->assertJsonPath('message', 'Pick one of our businesses.');
        $this->actingAs($admin)->postJson('/seo-sites-save', ['businessKey' => 'anee', 'name' => 'X', 'url' => 'not a site'])
            ->assertStatus(422);
        $this->actingAs($admin)->postJson('/seo-sites-save', ['businessKey' => 'anee', 'name' => 'X', 'url' => 'https://anee.io', 'ga4PropertyId' => 'G-ABC123'])
            ->assertStatus(422);
        $this->assertSame(0, SeoSite::count());
    }

    public function test_editing_a_property_clears_its_old_status_and_removing_a_site_takes_its_keywords_and_problems(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://anee.io', ['gscProperty' => 'sc-domain:anee.io', 'gscStatus' => 'error', 'gscError' => 'No access']);
        SeoKeyword::create(['usersId' => $admin->id, 'siteId' => $site->id, 'keyword' => 'palay', 'source' => 'csv', 'delete_status' => 'active']);
        SeoIssue::create(['usersId' => $admin->id, 'siteId' => $site->id, 'fingerprint' => 'f1', 'code' => 'title_missing', 'category' => 'content',
            'severity' => 'high', 'title' => 'No title', 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active']);

        $this->actingAs($admin)->postJson('/seo-sites-save', [
            'id' => $site->id, 'businessKey' => 'anee', 'name' => 'anee.io', 'url' => 'https://anee.io', 'gscProperty' => 'https://anee.io/',
        ])->assertOk();
        $site->refresh();
        $this->assertSame('https://anee.io/', $site->gscProperty);
        $this->assertNull($site->gscStatus);
        $this->assertNull($site->gscError);

        $this->actingAs($admin)->postJson('/seo-sites-delete', ['id' => $site->id])->assertOk();
        $this->assertSame('deleted', $site->fresh()->delete_status);
        $this->assertSame(0, SeoKeyword::active()->count());
        $this->assertSame(0, SeoIssue::active()->count());
    }

    public function test_another_admins_site_cannot_be_seen_or_changed(): void
    {
        $other = $this->admin('other@example.test');
        $site = $this->site('anee', 'https://anee.io', ['usersId' => $other->id]);
        $me = $this->admin();

        $this->actingAs($me)->postJson('/seo-sites-delete', ['id' => $site->id])->assertStatus(404);
        $this->actingAs($me)->postJson('/seo-sites-analyze', ['id' => $site->id])->assertStatus(404);
        $this->actingAs($me)->get('/seo-site?id=' . $site->id)->assertRedirect();
        $this->assertSame('active', $site->fresh()->delete_status);
    }

    public function test_check_now_queues_one_run_and_the_test_button_says_what_google_answers(): void
    {
        $admin = $this->admin();
        $site = $this->site('anee', 'https://anee.io', ['ga4PropertyId' => '412345678']);

        $this->actingAs($admin)->postJson('/seo-sites-analyze', ['id' => $site->id])->assertOk()->assertJsonPath('success', true);
        $this->actingAs($admin)->postJson('/seo-sites-analyze', ['id' => $site->id])->assertOk();
        $this->assertSame(1, SeoRun::where('siteId', $site->id)->where('status', SeoRun::QUEUED)->count());

        // no Google key: the test says so
        $this->actingAs($admin)->postJson('/seo-sites-test', ['id' => $site->id])->assertStatus(422);

        $this->withGoogle();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'www.googleapis.com/webmasters/v3/sites' => Http::response(['siteEntry' => [
                ['siteUrl' => 'sc-domain:anee.io', 'permissionLevel' => 'siteRestrictedUser'],
                ['siteUrl' => 'https://other.example/', 'permissionLevel' => 'siteUnverifiedUser'],
            ]]),
            'www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => [['clicks' => 321, 'impressions' => 9000, 'ctr' => 0.035, 'position' => 8.2]]]),
            'analyticsdata.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'User does not have sufficient permissions for this property.']], 403),
        ]);
        $res = $this->actingAs($admin)->postJson('/seo-sites-test', ['id' => $site->id])->assertOk()->assertJsonPath('success', false)->json('data');
        $this->assertSame(['sc-domain:anee.io'], $res['properties']);
        $this->assertTrue($res['gsc']['ok']);
        $this->assertStringContainsString('321 clicks', $res['gsc']['message']);
        $this->assertFalse($res['ga']['ok']);
        $site->refresh();
        $this->assertSame('ok', $site->gscStatus);
        $this->assertSame('sc-domain:anee.io', $site->gscProperty);
        $this->assertSame('error', $site->gaStatus);
        $this->assertStringContainsString('sufficient permissions', (string) $site->gaError);
    }
}
