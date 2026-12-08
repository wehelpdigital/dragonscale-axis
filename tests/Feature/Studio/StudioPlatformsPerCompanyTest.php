<?php

namespace Tests\Feature\Studio;

use App\Models\StudioBrand;
use App\Models\StudioLibraryPost;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioPostLibrary;

/**
 * 2026-12-09, the user: "for John Tugare, its more of a personal profile right?
 * So the posting will be or should be in my personal Facebook, IG, and
 * LinkedIn. No need for YouTube and TikTok and X for this ... for company
 * accounts, let's also put pinterest and reddit to automate. we can remove X
 * or twitter on all". Each company posts to its own platforms
 * (studio_brands.platforms); X is turned off.
 */
class StudioPlatformsPerCompanyTest extends StudioTestCase
{
    private function as()
    {
        return $this->actingAs($this->admin());
    }

    public function test_john_tugare_posts_on_his_own_profiles_and_companies_get_pinterest_and_reddit(): void
    {
        $this->assertSame(['fbprofile', 'instagram', 'linkedin'], $this->brand('johntugare')->platformKeys());
        $this->assertTrue($this->brand('johntugare')->isPersonal());
        $this->assertSame(['facebook', 'instagram', 'youtube', 'tiktok', 'linkedin', 'pinterest', 'reddit'], $this->brand()->platformKeys(), 'LinkedIn on your own profile (2026-12-09)');
        $this->assertSame($this->brand()->platformKeys(), $this->brand('dragonscalegames')->platformKeys());
        $this->assertFalse($this->brand()->usesPlatform('x'));

        // X is turned off everywhere: not offered, not an app to set up, a company that had it ticked does not get it
        $this->assertArrayNotHasKey('x', StudioPlatforms::offered());
        $this->assertArrayNotHasKey('x', StudioPlatforms::offeredApps());
        $this->brand()->update(['platforms' => ['facebook', 'x']]);
        $this->assertSame(['facebook'], $this->brand()->fresh()->platformKeys());
        $this->assertTrue(StudioPlatforms::viaExtension('fbprofile') && StudioPlatforms::viaExtension('reddit'));
        $this->assertFalse(StudioPlatforms::viaExtension('pinterest'));
    }

    /** 2026-12-09: "create me a company for the friday tech tambayan which is more of a personal podcast i am building". */
    public function test_friday_tech_tambayan_is_a_company_with_its_own_look(): void
    {
        $ftt = $this->brand('fridaytechtambayan');
        $this->assertSame(['Friday Tech Tambayan', ['facebook', 'instagram', 'youtube', 'tiktok', 'linkedin']], [$ftt->name, $ftt->platformKeys()]);
        $theme = $ftt->theme;
        $this->assertSame(['fridaytech', 'glass', 'Montserrat', '#ff6a3a'], [$theme->themeKey, $theme->style['card'], $theme->headingFont, $theme->colors['accent']]);
        foreach ([$theme->logoPath, $theme->style['longLogo'], $theme->style['longLogoOnLight']] as $file) {
            $this->assertFileExists(public_path($file));
        }
        $this->assertNotNull($ftt->iconUrl(), 'its tile shows the mark');
        $this->assertSame(['facebook', 'instagram', 'linkedin'], StudioPostLibrary::filePlatforms($ftt), 'its photo posts: Facebook, Instagram and LinkedIn files');

        // added once: running it again changes nothing
        (require base_path('database/migrations/2026_12_09_400000_studio_friday_tech_tambayan.php'))->up();
        $this->assertSame(1, StudioBrand::where('brandKey', 'fridaytechtambayan')->count());
        $this->as()->get(route('studio-settings.index'))->assertOk()->assertSee('Friday Tech Tambayan');
    }

    public function test_settings_save_a_companys_platforms_and_show_only_its_own(): void
    {
        $brand = $this->brand('dragonscalegames');
        $save = fn (array $platforms) => $this->as()->postJson(route('studio-settings.brand'), ['id' => $brand->id, 'name' => $brand->name, 'platformsField' => 1, 'platforms' => $platforms]);

        $save(['facebook', 'pinterest'])->assertOk();
        $this->assertSame(['facebook', 'pinterest'], $brand->fresh()->platformKeys());
        $save([])->assertStatus(422)->assertSee('Tick at least one platform');
        $save(['facebook', 'x'])->assertStatus(422);
        $this->assertSame(['facebook', 'pinterest'], $brand->fresh()->platformKeys());
        // a form without the platform boxes leaves them alone
        $this->as()->postJson(route('studio-settings.brand'), ['id' => $brand->id, 'name' => 'Dragon Scale Games'])->assertOk();
        $this->assertSame(['facebook', 'pinterest'], $brand->fresh()->platformKeys());

        $this->as()->get(route('studio-settings.index'))->assertOk()->assertSee('Posts to')->assertSee('My Facebook profile')->assertSee('Add a subreddit')
            ->assertSee(route('studio-oauth.start', ['app' => 'pinterest', 'brand' => $brand->id]))
            ->assertDontSee(route('studio-oauth.start', ['app' => 'google', 'brand' => $brand->id]))
            ->assertDontSee(route('studio-oauth.start', ['app' => 'google', 'brand' => $this->brand('johntugare')->id]))
            ->assertSee(route('studio-oauth.start', ['app' => 'linkedin', 'brand' => $this->brand('johntugare')->id]))
            ->assertDontSee('console.x.com');
        // the X app is not taken any more
        $this->as()->get(route('studio-oauth.start', ['app' => 'x', 'brand' => $brand->id]))->assertRedirect(route('studio-settings.index'))->assertSessionHas('error');
    }

    public function test_scheduling_refuses_a_platform_the_company_does_not_post_to_and_x(): void
    {
        $this->app('x');
        $video = $this->media('video');
        $jt = $this->brand('johntugare');
        $yt = $this->account('youtube', ['brandId' => $jt->id]); // the helper ticks it; untick it again
        $jt->refresh()->update(['platforms' => ['fbprofile', 'instagram', 'linkedin']]);
        $x = $this->account('x');
        $at = now('Asia/Manila')->addDay()->format('Y-m-d H:i');

        $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $jt->id, 'mediaId' => $video->id, 'caption' => 'Hi', 'when' => 'later', 'scheduledAt' => $at, 'targets' => [['accountId' => $yt->id]]])
            ->assertStatus(422)->assertSee('is not one of John Tugare')->assertSee('Settings first');
        $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $video->id, 'caption' => 'Hi', 'when' => 'later', 'scheduledAt' => $at, 'targets' => [['accountId' => $x->id]]])
            ->assertStatus(422)->assertSee('turned off in Studio');
        $this->assertSame(0, StudioPost::count());

        // the scheduler page lists only the company's own accounts
        $this->as()->get(route('studio-scheduler.index'))->assertOk();
    }

    public function test_a_pin_gets_a_title_and_a_checked_link(): void
    {
        $photo = $this->media('image', 600, ['mime' => 'image/jpeg', 'width' => 1000, 'height' => 1500]);
        $pin = $this->account('pinterest', ['externalId' => 'board-1', 'name' => 'Farm tips']);
        $at = now('Asia/Manila')->addDay()->format('Y-m-d H:i');
        $send = fn (array $options, string $caption = "Soil first\nThen seeds") => $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $photo->id,
            'caption' => $caption, 'when' => 'later', 'scheduledAt' => $at, 'targets' => [['accountId' => $pin->id, 'options' => $options]]]);

        $send(['link' => 'not a link'])->assertStatus(422)->assertSee('full address');
        $send(['title' => str_repeat('a', 101)])->assertStatus(422)->assertSee('100 characters');
        $send(['link' => 'https://anee.io/soil', 'alt' => 'A field', 'bogus' => 1])->assertOk();
        $target = StudioPostTarget::where('platform', 'pinterest')->firstOrFail();
        $this->assertEquals(['title' => 'Soil first', 'link' => 'https://anee.io/soil', 'alt' => 'A field'], $target->options);
        $send([], str_repeat('word ', 120))->assertStatus(422)->assertSee('the most it takes is 500');

        // a board made with a Trial-access app is in Pinterest's sandbox, which takes no videos
        $sandbox = $this->account('pinterest', ['externalId' => 'board-2', 'meta' => ['sandbox' => true]]);
        $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $this->media('video')->id, 'caption' => 'Clip', 'when' => 'later', 'scheduledAt' => $at,
            'targets' => [['accountId' => $sandbox->id]]])->assertStatus(422)->assertSee('takes photos only');
    }

    public function test_turning_x_off_cancels_its_scheduled_posts(): void
    {
        $this->app('x');
        $media = $this->media('image');
        $x = $this->account('x');
        $fb = $this->account('facebook');
        $mk = function (array $targets) use ($media) {
            $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $media->id, 'caption' => 'c', 'status' => 'scheduled',
                'scheduledAt' => now('Asia/Manila')->addDay(), 'delete_status' => 'active']);
            foreach ($targets as [$account, $status]) {
                StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => $account->platform, 'status' => $status, 'scheduledAt' => $post->scheduledAt, 'delete_status' => 'active']);
            }

            return $post;
        };
        $onlyX = $mk([[$x, 'scheduled']]);
        $both = $mk([[$x, 'scheduled'], [$fb, 'scheduled']]);
        $done = $mk([[$x, 'published']]);

        (require base_path('database/migrations/2026_12_09_300000_studio_platforms_per_company.php'))->up();

        $this->assertSame(['canceled', 'scheduled', 'scheduled'], [$onlyX->fresh()->status, $both->fresh()->status, $done->fresh()->status]);
        $this->assertSame(['canceled', 'scheduled'], $both->targets()->orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString('X is turned off', $onlyX->targets()->first()->lastError);
        $this->assertSame('published', $done->targets()->first()->status, 'what went out stays as it was');
    }

    public function test_library_files_follow_the_companys_platforms(): void
    {
        $jt = $this->brand('johntugare');
        $this->assertSame(['facebook', 'instagram', 'linkedin'], StudioPostLibrary::filePlatforms($jt), 'the Facebook profile posts the Facebook file');
        $this->assertSame(['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit'], StudioPostLibrary::filePlatforms($this->brand()), 'YouTube and TikTok take no photo posts');
        $this->assertSame(['facebook', 'linkedin'], [StudioPostLibrary::fileFor('fbprofile'), StudioPostLibrary::fileFor('linkedin_page')]);
        $this->assertArrayNotHasKey('x', StudioPostLibrary::platforms());

        // a post made before Pinterest and Reddit gets their files when opened, captions made from the others
        $post = StudioLibraryPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'pillarId' => StudioPostPillar::where('pillarKey', 'educational')->value('id'), 'title' => 'Soil', 'template' => 'libtop', 'words' => ['headline' => 'Soil'],
            'source' => 'manual', 'delete_status' => 'active']);
        StudioPostLibrary::makeFiles($post, ['facebook' => 'Test the soil 🌱 #farming #soil', 'x' => 'old'], ['facebook', 'x']);
        $this->assertSame(['facebook'], $post->files()->pluck('platform')->all(), 'no new X files');
        $this->assertSame(4, StudioPostLibrary::ensureFiles($post, $this->brand()));
        $this->assertSame(0, StudioPostLibrary::ensureFiles($post->fresh(), $this->brand()));
        $files = $post->fresh()->files->keyBy('platform');
        $this->assertSame(['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit'], $post->fresh()->files->pluck('platform')->all());
        $this->assertSame('Test the soil 🌱 #farming #soil', $files['instagram']->caption);
        $this->assertSame("Test the soil 🌱\n\n#farming #soil", $files['pinterest']->caption);
        $this->assertSame('Test the soil 🌱', $files['reddit']->caption);
    }

    public function test_an_instagram_account_reconnected_through_its_page_forgets_the_instagram_login(): void
    {
        $jt = $this->brand('johntugare');
        $a = StudioPlatforms::saveAccount($jt, ['platform' => 'instagram', 'externalId' => '1789', 'name' => 'jt', 'accessToken' => 'ig-login', 'meta' => ['app' => 'instagram']], $this->admin()->id);
        $this->assertInstanceOf(\App\Services\Studio\Platforms\InstagramLoginPlatform::class, StudioPlatforms::forAccount($a));

        $a = StudioPlatforms::saveAccount($jt, ['platform' => 'instagram', 'externalId' => '1789', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']], $this->admin()->id);
        $this->assertSame(['pageId' => '111'], $a->fresh()->meta);
        $this->assertInstanceOf(\App\Services\Studio\Platforms\MetaPlatform::class, StudioPlatforms::forAccount($a->fresh()));
    }

    /** The Scheduler's Stop / Delete / "It went out" on a post the Sharer extension makes. */
    public function test_a_waiting_extension_post_can_be_stopped_deleted_or_marked_as_posted(): void
    {
        \App\Models\StudioShareSetting::for($this->admin()->id)->issueAgentToken();
        $profile = \App\Services\Studio\StudioExtensionPosts::addAccount($this->brand('johntugare'), 'fbprofile', [], $this->admin()->id);
        $mk = function () use ($profile) {
            $at = now('Asia/Manila')->subMinute();
            $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $profile->brandId, 'mediaId' => $this->media('image')->id, 'caption' => 'Hi',
                'scheduledAt' => $at, 'status' => 'scheduled', 'delete_status' => 'active']);
            $t = StudioPostTarget::create(['postId' => $post->id, 'accountId' => $profile->id, 'platform' => 'fbprofile', 'status' => 'scheduled', 'scheduledAt' => $at, 'delete_status' => 'active']);
            \App\Services\Studio\StudioPublisher::publishDue();
            $this->assertSame('processing', $t->fresh()->status);

            return $t->fresh();
        };

        $t = $mk();
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $t->postId, 'action' => 'stopTarget', 'targetId' => $t->id])->assertOk();
        $this->assertSame(['canceled', 'canceled'], [$t->fresh()->status, $t->post->fresh()->status]);
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $t->postId, 'action' => 'stopTarget', 'targetId' => $t->id])->assertStatus(422);

        $u = $mk();
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $u->postId, 'action' => 'delete'])->assertOk();
        $this->assertSame(['canceled', 'deleted'], [$u->fresh()->status, $u->post->fresh()->delete_status]);

        $w = $mk();
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $w->postId, 'action' => 'markPosted', 'targetId' => $w->id, 'url' => 'not a link'])->assertStatus(422);
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $w->postId, 'action' => 'markPosted', 'targetId' => $w->id, 'url' => ''])->assertOk();
        $this->assertSame(['published', 'published'], [$w->fresh()->status, $w->post->fresh()->status]);
    }

    public function test_pinterest_and_reddit_captions_are_made_to_their_rules(): void
    {
        $fb = "Big news! 🎉\n\nWe tested 40 fields this year. #farming #soil #philippines #agri #rice\n\n🌾🌾🌾\n\nRead more: https://anee.io";
        $out = StudioPostLibrary::derivedCaptions(['facebook' => $fb, 'instagram' => 'IG words'], ['pinterest', 'reddit', 'instagram']);

        $this->assertArrayNotHasKey('instagram', $out, 'a platform with its own caption keeps it');
        $this->assertStringNotContainsString('#', explode("\n\n#", $out['pinterest'])[0]);
        $this->assertStringEndsWith("\n\n#farming #soil #philippines", $out['pinterest'], 'at most 3 hashtags, at the end');
        $this->assertSame("Big news! 🎉\n\nWe tested 40 fields this year.\n\nRead more: https://anee.io", $out['reddit'], 'no hashtags or emoji-only lines on Reddit');

        $long = StudioPostLibrary::derivedCaptions(['facebook' => str_repeat('Soil matters a lot. ', 60) . '#farming'], ['pinterest'])['pinterest'];
        $this->assertLessThanOrEqual(500, mb_strlen($long));
        $this->assertStringContainsString("…\n\n#farming", $long);
        $this->assertSame([], StudioPostLibrary::derivedCaptions([], ['pinterest']), 'nothing to make it from');
    }
}
