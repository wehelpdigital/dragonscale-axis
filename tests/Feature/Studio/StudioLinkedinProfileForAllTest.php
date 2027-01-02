<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\StudioPlatforms;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-09, the user: "it should be posted for linkedin in my own profile
 * account regardless of the company. only fb pages, ig pages, youtube,
 * tiktok, and reddit it differs." Every company posts to LinkedIn on the
 * admin's own profile: connected once, the same sign-in is put on every
 * company that posts to LinkedIn (config oneForAll). LinkedIn Pages are off.
 */
class StudioLinkedinProfileForAllTest extends StudioTestCase
{
    private function as()
    {
        return $this->actingAs($this->admin());
    }

    /** The profile's rows: brandKey => [externalId, accessToken], for the companies that have one. */
    private function profiles(): array
    {
        return StudioAccount::active()->where('platform', 'linkedin')->with('brand')->orderBy('id')->get()
            ->mapToGroups(fn (StudioAccount $a) => [$a->brand->brandKey => [$a->externalId, $a->accessToken]])->map->all()->all();
    }

    public function test_every_company_posts_to_linkedin_on_your_profile_and_linkedin_pages_are_off(): void
    {
        foreach (['johntugare', 'aneeio', 'dragonscalegames', 'fridaytechtambayan'] as $key) {
            $this->assertTrue($this->brand($key)->usesPlatform('linkedin'), $key);
            $this->assertFalse($this->brand($key)->usesPlatform('linkedin_page'), $key);
        }
        $this->assertTrue(StudioPlatforms::oneForAll('linkedin'));
        $this->assertFalse(StudioPlatforms::oneForAll('facebook'));
        $this->assertArrayNotHasKey('linkedin_page', StudioPlatforms::offered());
        $this->assertArrayNotHasKey('linkedin_pages', StudioPlatforms::offeredApps());
        $this->brand()->update(['platforms' => ['facebook', 'linkedin_page']]);
        $this->assertSame(['facebook'], $this->brand()->fresh()->platformKeys(), 'a company that had a LinkedIn Page ticked does not get it');

        $this->app('linkedin');
        $this->as()->get(route('studio-settings.index'))->assertOk()
            ->assertSee(route('studio-oauth.start', ['app' => 'linkedin', 'brand' => $this->brand('dragonscalegames')->id]))
            ->assertDontSee('LinkedIn Pages (companies)')
            ->assertDontSee('app=linkedin_pages', false)
            ->assertSee('Every company posts to LinkedIn on <b>your own profile</b>', false);
        $this->as()->get(route('studio-oauth.start', ['app' => 'linkedin_pages', 'brand' => $this->brand('dragonscalegames')->id]))
            ->assertRedirect(route('studio-settings.index'))->assertSessionHas('error');

        // a LinkedIn Page connected before is not posted to
        $page = $this->account('linkedin_page', ['brandId' => $this->brand('dragonscalegames')->id, 'externalId' => '222']);
        $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand('dragonscalegames')->id, 'mediaId' => $this->media('image')->id, 'caption' => 'Hi', 'when' => 'later',
            'scheduledAt' => now('Asia/Manila')->addDay()->format('Y-m-d H:i'), 'targets' => [['accountId' => $page->id]]])
            ->assertStatus(422)->assertSee('turned off in Studio');
    }

    public function test_connecting_the_profile_on_one_company_connects_it_on_every_company_that_posts_to_linkedin(): void
    {
        $jt = $this->brand('johntugare');
        $dsg = $this->brand('dragonscalegames');
        $dsg->update(['platforms' => ['facebook', 'instagram']]); // not on LinkedIn
        $this->account('linkedin', ['externalId' => 'other-member', 'accessToken' => 'other-token']); // anee.io has a LinkedIn account of its own
        $this->app('linkedin', 'li-id', 'li-secret');

        $start = $this->as()->get(route('studio-oauth.start', ['app' => 'linkedin', 'brand' => $jt->id]));
        $this->assertStringStartsWith('https://www.linkedin.com/oauth/v2/authorization?', (string) $start->headers->get('Location'));
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'li-token', 'expires_in' => 5184000, 'scope' => 'openid,profile,w_member_social']),
            'api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'abc123', 'name' => 'John Tugare', 'picture' => 'https://li.test/p.jpg']),
        ]);
        $this->as()->get(route('studio-oauth.callback', ['code' => 'c1', 'state' => (string) session('studio_oauth.state')]))
            ->assertRedirect(route('studio-settings.index'))
            ->assertSessionHas('success', 'LinkedIn profile John Tugare connected to John Tugare, and to every other company that posts to LinkedIn: your own profile, for the posts you make (each admin connects their own).');

        $this->assertSame([
            'aneeio' => [['other-member', 'other-token']],
            'johntugare' => [['abc123', 'li-token']],
            'fridaytechtambayan' => [['abc123', 'li-token']],
            'touristguideph' => [['abc123', 'li-token']], // (2027-01-02) TouristGuide.ph posts to LinkedIn; Veterinary Dentistry does not
        ], $this->profiles(), 'a company with its own LinkedIn account keeps it; one not on LinkedIn gets none');
        $ftt = StudioAccount::active()->where('brandId', $this->brand('fridaytechtambayan')->id)->where('platform', 'linkedin')->firstOrFail();
        $this->assertSame(['John Tugare', 'connected', 60], [$ftt->name, $ftt->status, (int) round(now('Asia/Manila')->diffInDays($ftt->tokenExpiresAt))]);
        $this->as()->get(route('studio-settings.index'))->assertOk()->assertSee('all companies');

        // reconnecting after 60 days renews it on every company
        StudioAccount::where('externalId', 'abc123')->update(['status' => 'expired']);
        StudioPlatforms::saveAccount($this->brand('fridaytechtambayan'), ['platform' => 'linkedin', 'externalId' => 'abc123', 'name' => 'John Tugare', 'accessToken' => 'li-token-2',
            'tokenExpiresAt' => now('Asia/Manila')->addDays(60)], $this->admin()->id);
        $this->assertSame([['abc123', 'li-token-2']], $this->profiles()['johntugare']);
        $this->assertSame([['abc123', 'li-token-2']], $this->profiles()['fridaytechtambayan']);
        $this->assertSame(0, StudioAccount::active()->where('externalId', 'abc123')->where('status', '!=', 'connected')->count());

        // a company that starts posting to LinkedIn gets the profile when saved
        $this->as()->postJson(route('studio-settings.brand'), ['id' => $dsg->id, 'name' => $dsg->name, 'platformsField' => 1, 'platforms' => ['facebook', 'linkedin']])->assertOk();
        $this->assertSame([['abc123', 'li-token-2']], $this->profiles()['dragonscalegames']);
        StudioPlatforms::shareTo($dsg->fresh());
        $this->assertSame(4, StudioAccount::active()->where('externalId', 'abc123')->count(), 'shared once'); // John Tugare, Friday Tech Tambayan, TouristGuide.ph, Dragon Scale Games

        // disconnecting it on one company takes it off all of them
        $this->as()->postJson(route('studio-settings.account'), ['id' => $ftt->id, 'action' => 'disconnect'])->assertOk()
            ->assertJson(['message' => 'LinkedIn profile John Tugare disconnected from every company. Scheduled posts to it will fail until it is connected again.']);
        $this->assertSame(['aneeio' => [['other-member', 'other-token']]], $this->profiles());

        // other platforms stay one company's own
        $fb = $this->account('facebook', ['externalId' => 'page-1']);
        StudioPlatforms::saveAccount($this->brand(), ['platform' => 'facebook', 'externalId' => 'page-1', 'name' => 'anee.io', 'accessToken' => 'fb'], $this->admin()->id);
        $this->assertSame(1, StudioAccount::active()->where('platform', 'facebook')->count());
        $this->as()->postJson(route('studio-settings.account'), ['id' => $fb->id, 'action' => 'disconnect'])->assertOk()
            ->assertJson(['message' => 'Facebook Page anee.io disconnected. Scheduled posts to it will fail until it is connected again.']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/v2/accessToken') && $r['client_id'] === 'li-id');
    }

    public function test_the_migration_moves_the_companies_to_your_profile(): void
    {
        $jt = $this->brand('johntugare');
        $dsg = $this->brand('dragonscalegames');
        $this->account('linkedin', ['brandId' => $jt->id, 'externalId' => 'abc123', 'accessToken' => 'li-token', 'connectedAt' => now('Asia/Manila')->subDay()]);
        $page = $this->account('linkedin_page', ['brandId' => $dsg->id, 'externalId' => '222']);
        $fb = $this->account('facebook', ['brandId' => $dsg->id]);
        $dsg->refresh()->update(['platforms' => ['facebook', 'linkedin_page', 'reddit']]);
        $mk = function (array $accounts) use ($dsg) {
            $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $dsg->id, 'mediaId' => $this->media('image')->id, 'caption' => 'c', 'status' => 'scheduled',
                'scheduledAt' => now('Asia/Manila')->addDay(), 'delete_status' => 'active']);
            foreach ($accounts as $a) {
                StudioPostTarget::create(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled', 'scheduledAt' => $post->scheduledAt, 'delete_status' => 'active']);
            }

            return $post;
        };
        $onlyPage = $mk([$page]);
        $both = $mk([$page, $fb]);

        foreach ([1, 2] as $run) {
            (require base_path('database/migrations/2026_12_09_500000_studio_linkedin_profile_for_all.php'))->up();
        }

        $this->assertSame(['facebook', 'linkedin', 'reddit'], $dsg->fresh()->platforms, 'its LinkedIn Page became your profile');
        $this->assertSame(['canceled', 'scheduled'], [$onlyPage->fresh()->status, $both->fresh()->status]);
        $this->assertStringContainsString('LinkedIn posts go on your own profile', $onlyPage->targets()->first()->lastError);
        $this->assertSame(['canceled', 'scheduled'], $both->targets()->orderBy('id')->pluck('status')->all());

        $this->assertSame([
            'johntugare' => [['abc123', 'li-token']],
            'aneeio' => [['abc123', 'li-token']],
            'dragonscalegames' => [['abc123', 'li-token']],
            'fridaytechtambayan' => [['abc123', 'li-token']],
            'touristguideph' => [['abc123', 'li-token']],
        ], $this->profiles(), 'every company gets the profile once, its token still readable');
    }
}
