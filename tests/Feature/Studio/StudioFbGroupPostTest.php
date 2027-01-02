<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Services\Studio\Platforms\ExtensionPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioPublisher;

/**
 * 2027-01-02: Facebook groups as a platform of their own (fbgroup), for Veterinary Dentistry's Group
 * Poster (the owner: "using extension, have an option to auto post or schedule a post to an FB group
 * that is selected"). A company's group is added in Studio > Settings with its address; a scheduled
 * post to it goes out in the group's own post box through the Sharer extension (group_post, gp-<id>,
 * 1.22.0), as the Facebook profile signed in to Chrome.
 */
class StudioFbGroupPostTest extends StudioTestCase
{
    private string $key = '';

    private string $version = StudioExtensionPosts::GROUP_POST_AGENT;

    private function paired(string $version = StudioExtensionPosts::GROUP_POST_AGENT): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(['enabled' => false, 'dayStart' => '08:00', 'dayEnd' => '21:00']);
        $this->key = $s->issueAgentToken();
        $this->version = $version;

        return $s->fresh();
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    /** The company with Facebook groups ticked, and one of its groups. */
    private function group(string $url = 'https://www.facebook.com/groups/vetdentstudy/?ref=share', string $name = 'Vet Dentistry Study Group'): StudioAccount
    {
        $b = $this->brand('aneeio');
        $b->update(['platforms' => array_values(array_unique(array_merge($b->platformKeys(), ['fbgroup'])))]);

        return StudioExtensionPosts::addAccount($b->fresh(), 'fbgroup', ['groupUrl' => $url, 'groupName' => $name], $this->admin()->id);
    }

    private function schedule(StudioAccount $account, ?StudioMedia $media = null, string $caption = 'Bakit mahalaga ang dental check ng alagang aso? Tatlong senyales na dapat bantayan.'): StudioPostTarget
    {
        $at = now('Asia/Manila')->subMinute();
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $account->brandId, 'mediaId' => $media?->id,
            'caption' => $caption, 'scheduledAt' => $at, 'status' => 'scheduled', 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => 'fbgroup', 'status' => 'scheduled',
            'options' => [], 'scheduledAt' => $at, 'delete_status' => 'active']);
    }

    private function step(StudioPostTarget $t): ?string
    {
        return ((array) $t->fresh()->processing)['step'] ?? null;
    }

    public function test_a_group_is_added_in_settings_for_a_company_that_posts_in_groups(): void
    {
        $b = $this->brand('aneeio');
        $add = fn (array $in) => $this->actingAs($this->admin())->postJson(route('studio-settings.account'), array_merge(['action' => 'add', 'brand' => $b->id, 'platform' => 'fbgroup'], $in));

        $add(['groupUrl' => 'https://www.facebook.com/groups/vetdentstudy/'])->assertStatus(422)
            ->assertJsonPath('message', $b->name . ' does not post to Facebook group yet: tick it under the company (change) first.');

        $b->update(['platforms' => array_values(array_merge($b->platformKeys(), ['fbgroup']))]);
        $add(['groupUrl' => 'https://www.facebook.com/VetDentPage'])->assertStatus(422);
        $id = $add(['groupUrl' => 'https://web.facebook.com/groups/VetDentStudy/posts/123?ref=share', 'groupName' => '  Vet   Dentistry Study Group '])->assertOk()->json('data.id');
        $a = StudioAccount::findOrFail($id);
        $this->assertSame(['fbgroup', 'g_vetdentstudy', 'Vet Dentistry Study Group', 'https://www.facebook.com/groups/VetDentStudy/', 'connected'],
            [$a->platform, $a->externalId, $a->name, $a->profileUrl, $a->status]);
        $this->assertSame(['extension', 'VetDentStudy'], [$a->meta['via'] ?? null, $a->meta['groupId'] ?? null]);
        $this->assertSame($id, $add(['groupUrl' => 'https://www.facebook.com/groups/vetdentstudy'])->assertOk()->json('data.id'), 'the same group (any case) is the same account');

        // a second group is its own account; both are posted by the extension
        $two = $add(['groupUrl' => 'https://www.facebook.com/groups/1234567890/'])->assertOk()->json('data.id');
        $this->assertNotSame($id, $two);
        $this->assertSame('Facebook group 1234567890', StudioAccount::findOrFail($two)->name);
        $this->assertTrue(StudioPlatforms::viaExtension('fbgroup'));
        $this->assertInstanceOf(ExtensionPlatform::class, StudioPlatforms::forAccount($a));
    }

    public function test_a_scheduled_post_goes_in_the_group_through_the_extension(): void
    {
        $this->paired('1.21.0');
        $acc = $this->group();
        $t = $this->schedule($acc, $this->media('image', 2000));

        $this->assertSame(1, StudioPublisher::publishDue());
        $t->refresh();
        $this->assertSame(['processing', 'extension', 'waiting'], [$t->status, $t->processing['via'], $t->processing['step']]);
        $this->assertTrue(StudioExtensionPosts::isTarget($t));

        // an older extension cannot post in groups: it waits, saying why
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $this->assertSame('waiting', $this->step($t));
        $this->assertStringContainsString('version ' . StudioExtensionPosts::GROUP_POST_AGENT . ' is needed to post in Facebook groups', (string) StudioExtensionPosts::note($t->fresh()));

        $this->version = StudioExtensionPosts::GROUP_POST_AGENT;
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['gp-' . $t->id, 'group_post', 'https://www.facebook.com/groups/vetdentstudy/', 'Vet Dentistry Study Group', 'image', false],
            [$task['id'], $task['type'], $task['url'], $task['groupName'], $task['mediaKind'], $task['again']]);
        $this->assertSame('Bakit mahalaga ang dental check ng alagang aso? Tatlong senyales na dapat bantayan.', $task['caption']);
        $this->assertCount(1, $task['media']);
        $this->assertArrayNotHasKey('textOnly', $task);
        $this->assertSame('leased', $this->step($t));

        // a report with another step's prefix is not this post
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true])->assertStatus(404);
        $this->assertSame('leased', $this->step($t));

        $this->api('POST', '/report', ['taskId' => 'gp-' . $t->id, 'ok' => true, 'result' => ['posted' => true, 'permalink' => 'https://www.facebook.com/groups/vetdentstudy/permalink/987654321012/']])
            ->assertOk()->assertJsonPath('data.message', 'Posted in the Facebook group "Vet Dentistry Study Group".');
        $t->refresh();
        $this->assertSame(['published', '987654321012'], [$t->status, $t->externalId]);
        $this->assertStringContainsString('/groups/vetdentstudy/permalink/987654321012', (string) $t->externalUrl);
        $this->assertSame('published', $t->post->fresh()->status);
    }

    public function test_a_post_the_group_holds_for_its_admins_is_posted_and_says_so(): void
    {
        $this->paired();
        $t = $this->schedule($this->group(), null, 'Tanong ng linggo: gaano kadalas ninyo pinapalinis ang ngipin ng pusa?');
        StudioPublisher::publishDue();

        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['gp-' . $t->id, true, []], [$task['id'], $task['textOnly'], $task['media']]);

        $message = $this->api('POST', '/report', ['taskId' => 'gp-' . $t->id, 'ok' => true, 'result' => ['posted' => true, 'pending' => true, 'permalink' => null]])
            ->assertOk()->json('data.message');
        $this->assertStringContainsString('The group holds new posts for its admins', (string) $message);
        $this->assertStringNotContainsString('could not read the post', (string) $message);
        $t->refresh();
        $this->assertSame(['published', 'https://www.facebook.com/groups/vetdentstudy/'], [$t->status, $t->externalUrl]);
    }

    public function test_a_hand_out_that_never_reports_is_not_posted_again_blind_and_a_non_member_is_told(): void
    {
        // a post waiting for the group's admins is not in the group: the extension cannot look for a lost try
        $this->paired();
        $acc = $this->group();
        $t = $this->schedule($acc, null, 'Isang paalala tungkol sa dental cleaning ng mga alaga.');
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task.id', 'gp-' . $t->id);
        $this->travel(StudioExtensionPosts::LEASE_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('the Facebook group "Vet Dentistry Study Group"', (string) $t->lastError);

        // not a member: failed with the extension's own words
        $two = $this->schedule($acc, null, 'Pangalawang paalala para sa grupo.');
        StudioPublisher::publishDue();
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task.id', 'gp-' . $two->id);
        $this->api('POST', '/report', ['taskId' => 'gp-' . $two->id, 'ok' => false, 'error' => ['code' => 'not_member',
            'message' => 'The Facebook account signed in to Chrome is not a member of this group (Facebook shows "Join group"). Join it first, then press Retry.']])->assertOk();
        $two->refresh();
        $this->assertSame('failed', $two->status);
        $this->assertStringContainsString('not a member of this group', (string) $two->lastError);
    }

    public function test_a_group_poster_sub_account_sees_only_veterinary_dentistry_and_adds_its_groups_there(): void
    {
        \App\Support\ModuleAccess::forget();
        $helper = new \App\Models\User();
        $helper->forceFill(['name' => 'Mira Santos', 'email' => 'mira@example.test', 'password' => bcrypt('secret-password'), 'delete_status' => 'active',
            'allow_multiple_logins' => true, 'accountType' => 'sub', 'modules' => ['vd.poster']])->save();
        $vd = $this->brand('vetdentistry');

        $this->assertSame(['vetdentistry'], \App\Models\StudioBrand::active()->visibleTo($helper->id)->pluck('brandKey')->all());
        $this->assertFalse($this->brand('aneeio')->visibleTo($helper->id));
        $add = fn (int $brand) => $this->actingAs($helper)->postJson(route('studio-settings.account'),
            ['action' => 'add', 'brand' => $brand, 'platform' => 'fbgroup', 'groupUrl' => 'https://www.facebook.com/groups/vetdentstudy/', 'groupName' => 'Vet Dentistry Study Group']);

        // its own company posts in groups from the start; another company is not its to change
        $id = $add($vd->id)->assertOk()->json('data.id');
        $this->assertSame([$vd->id, 'fbgroup'], [(int) StudioAccount::findOrFail($id)->brandId, StudioAccount::findOrFail($id)->platform]);
        $a = $this->brand('aneeio');
        $a->update(['platforms' => array_values(array_merge($a->platformKeys(), ['fbgroup']))]);
        $add($a->id)->assertStatus(422);
        // the Group manager (shared groups of every company) is not part of the Group Poster
        $this->actingAs($helper)->getJson('/studio-groups')->assertStatus(403);
    }

    public function test_a_group_without_its_address_is_refused_before_it_is_queued(): void
    {
        $this->paired();
        $acc = $this->group();
        $acc->forceFill(['profileUrl' => 'https://www.facebook.com/VetDentPage'])->save();
        $t = $this->schedule($acc->fresh());
        StudioPublisher::publishDue();
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('has no Facebook group address', (string) $t->lastError);
    }
}
