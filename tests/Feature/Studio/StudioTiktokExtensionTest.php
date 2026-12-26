<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Services\Studio\Platforms\ExtensionPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\Platforms\TiktokPlatform;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioPublisher;

/**
 * 2026-12-26: TikTok as a platform of its own through the Sharer extension (the user: "allow user to
 * upload to tiktok as a separate platform"). TikTok's API needs an audited developer app and posts
 * only privately until then, so a TikTok account can also be added in Studio > Settings as
 * "My TikTok (through the extension)": its videos go out on TikTok Studio's upload page in the
 * admin's signed-in Chrome (tiktok_post, tp-<id>, Sharer 1.18.0). TikTok accounts signed in with
 * the API stay as they were.
 */
class StudioTiktokExtensionTest extends StudioTestCase
{
    private string $key = '';

    private string $version = StudioExtensionPosts::TIKTOK_AGENT;

    private function paired(string $version = StudioExtensionPosts::TIKTOK_AGENT): StudioShareSetting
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

    /** The company with TikTok ticked, and its TikTok added through the extension. */
    private function tiktok(string $brand = 'johntugare', string $user = '@john.tugare'): StudioAccount
    {
        $b = $this->brand($brand);
        $b->update(['platforms' => array_values(array_unique(array_merge($b->platformKeys(), ['tiktok'])))]);

        return StudioExtensionPosts::addAccount($b->fresh(), 'tiktok', ['username' => $user], $this->admin()->id);
    }

    private function schedule(StudioAccount $account, ?StudioMedia $media = null, string $caption = 'Ang bagong episode ng Friday Tech Tambayan #ai', array $options = []): StudioPostTarget
    {
        $at = now('Asia/Manila')->subMinute();
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $account->brandId, 'mediaId' => ($media ?: $this->media('video', 3000))->id,
            'caption' => $caption, 'scheduledAt' => $at, 'status' => 'scheduled', 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => 'tiktok', 'status' => 'scheduled',
            'options' => $options, 'scheduledAt' => $at, 'delete_status' => 'active']);
    }

    private function step(StudioPostTarget $t): ?string
    {
        return ((array) $t->fresh()->processing)['step'] ?? null;
    }

    public function test_a_tiktok_account_is_added_in_settings_for_a_company_that_posts_to_tiktok(): void
    {
        $jt = $this->brand('johntugare');
        $jt->update(['platforms' => array_values(array_diff($jt->platformKeys(), ['tiktok']))]);
        $add = fn (array $in) => $this->actingAs($this->admin())->postJson(route('studio-settings.account'), array_merge(['action' => 'add', 'brand' => $jt->id, 'platform' => 'tiktok'], $in));

        $add(['username' => '@john.tugare'])->assertStatus(422)->assertJsonPath('message', 'John Tugare does not post to TikTok yet: tick it under the company (change) first.');

        $jt->update(['platforms' => array_values(array_merge($jt->fresh()->platformKeys(), ['tiktok']))]);
        $add(['username' => 'a'])->assertStatus(422);
        $id = $add(['username' => 'https://www.tiktok.com/@John.Tugare?lang=en'])->assertOk()->json('data.id');
        $a = StudioAccount::findOrFail($id);
        $this->assertSame(['tiktok', 'ext_john.tugare', '@John.Tugare', 'John.Tugare', 'https://www.tiktok.com/@John.Tugare', 'connected'],
            [$a->platform, $a->externalId, $a->name, $a->username, $a->profileUrl, $a->status]);
        $this->assertSame(['extension', 'extension', 'John.Tugare'], [$a->meta['via'] ?? null, $a->meta['app'] ?? null, $a->meta['username'] ?? null]);
        $this->assertSame($id, $add(['username' => '@john.tugare'])->assertOk()->json('data.id'), 'the same TikTok (any case) is the same account');

        // posted by the extension; a TikTok signed in with the API stays TikTok's API
        $this->assertInstanceOf(ExtensionPlatform::class, StudioPlatforms::forAccount($a));
        $this->assertTrue(StudioPlatforms::viaExtensionAccount($a));
        $this->assertFalse(StudioPlatforms::viaExtension('tiktok'));
        $api = $this->account('tiktok', ['meta' => ['app' => 'tiktok']]);
        $this->assertInstanceOf(TiktokPlatform::class, StudioPlatforms::forAccount($api));
        $this->assertFalse(StudioPlatforms::viaExtensionAccount($api));

        // the scheduler asks nothing of TikTok's API for it
        $this->actingAs($this->admin())->getJson(route('studio-scheduler.tiktok', ['account' => $a->id]))->assertOk()
            ->assertJsonPath('data.via', 'extension')->assertJsonPath('data.privacy', ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY']);
    }

    public function test_a_scheduled_video_is_posted_on_tiktok_by_the_extension(): void
    {
        $this->paired('1.17.1');
        $acc = $this->tiktok();
        $t = $this->schedule($acc, null, 'Ang bagong episode ng Friday Tech Tambayan #ai', ['privacy' => 'SELF_ONLY', 'disableDuet' => true, 'aiGenerated' => true]);

        $this->assertSame(1, StudioPublisher::publishDue());
        $t->refresh();
        $this->assertSame(['processing', 'extension', 'waiting'], [$t->status, $t->processing['via'], $t->processing['step']]);
        $this->assertTrue(StudioExtensionPosts::isTarget($t));

        // an older extension cannot post on TikTok: it waits, saying why
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $this->assertSame('waiting', $this->step($t));
        $this->assertStringContainsString('version ' . StudioExtensionPosts::TIKTOK_AGENT . ' is needed', (string) StudioExtensionPosts::extensionNote($this->admin()->id, 'tiktok', $t->fresh()));

        $this->version = StudioExtensionPosts::TIKTOK_AGENT;
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['tp-' . $t->id, 'tiktok_post', 'https://www.tiktok.com/tiktokstudio/upload?from=webapp', 'john.tugare', 'video'],
            [$task['id'], $task['type'], $task['url'], $task['username'], $task['mediaKind']]);
        $this->assertSame(['self', true, false, true, true, false], [$task['who'], $task['comments'], $task['duet'], $task['stitch'], $task['aiGenerated'], $task['again']]);
        $this->assertSame('Ang bagong episode ng Friday Tech Tambayan #ai', $task['caption']);
        $this->assertCount(1, $task['media']);
        $this->assertSame('leased', $this->step($t));

        // a report with another step's prefix is not this post
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true])->assertStatus(404);
        $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => true])->assertStatus(404);
        $this->assertSame('leased', $this->step($t));

        $this->api('POST', '/report', ['taskId' => 'tp-' . $t->id, 'ok' => true, 'result' => ['posted' => true, 'permalink' => 'https://www.tiktok.com/@john.tugare/video/7451234567890123456?lang=en']])
            ->assertOk()->assertJsonPath('data.message', 'Posted on TikTok (@john.tugare).');
        $t->refresh();
        $this->assertSame(['published', '7451234567890123456', 'https://www.tiktok.com/@john.tugare/video/7451234567890123456'], [$t->status, $t->externalId, $t->externalUrl]);
        $this->assertSame('published', $t->post->fresh()->status);
    }

    public function test_without_its_own_link_it_links_the_profile_and_a_signed_out_chrome_never_touches_facebooks_state(): void
    {
        $this->paired();
        $acc = $this->tiktok();
        $t = $this->schedule($acc);
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task.id', 'tp-' . $t->id);
        $this->api('POST', '/report', ['taskId' => 'tp-' . $t->id, 'ok' => true, 'result' => ['posted' => true, 'permalink' => null]])->assertOk();
        $t->refresh();
        $this->assertSame(['published', 'https://www.tiktok.com/@john.tugare'], [$t->status, $t->externalUrl]);

        // signed out of TikTok: failed at once (sign in, then Retry), and it says nothing about Facebook
        $two = $this->schedule($acc, null, 'Part two of the episode');
        StudioPublisher::publishDue();
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task.id', 'tp-' . $two->id);
        $this->api('POST', '/report', ['taskId' => 'tp-' . $two->id, 'ok' => false, 'error' => ['code' => 'logged_out', 'message' => '']])->assertOk();
        $two->refresh();
        $this->assertSame('failed', $two->status);
        $this->assertStringContainsString('not signed in to TikTok as @john.tugare', (string) $two->lastError);
        $this->assertNotSame('logged_out', StudioShareSetting::for($this->admin()->id)->agentState);
    }

    public function test_a_hand_out_that_never_reports_is_not_posted_again_blind(): void
    {
        // the extension cannot find an earlier try's TikTok video: the admin looks before Retry
        $this->paired();
        $t = $this->schedule($this->tiktok());
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task.id', 'tp-' . $t->id);
        $this->travel(StudioExtensionPosts::LEASE_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('The extension took this post and never said how it went', (string) $t->lastError);
        $this->assertStringContainsString('Look at your TikTok profile (@john.tugare) before pressing Retry', (string) $t->lastError);
    }

    public function test_tiktok_takes_one_video_and_an_api_tiktok_target_is_never_the_extensions(): void
    {
        $this->paired();
        $photo = $this->schedule($this->tiktok(), $this->media('image', 800));
        StudioPublisher::publishDue();
        $photo->refresh();
        $this->assertSame('failed', $photo->status);
        $this->assertStringContainsString('TikTok does not take photos', (string) $photo->lastError);

        // a TikTok signed in with the API: its targets are not the extension's, queued or not
        $api = $this->account('tiktok', ['meta' => ['app' => 'tiktok']]);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $api->brandId, 'mediaId' => $this->media('video')->id, 'caption' => 'x',
            'scheduledAt' => now('Asia/Manila')->addDay(), 'status' => 'scheduled', 'delete_status' => 'active']);
        $target = StudioPostTarget::create(['postId' => $post->id, 'accountId' => $api->id, 'platform' => 'tiktok', 'status' => 'processing',
            'processing' => ['publishId' => 'v_pub_1'], 'scheduledAt' => now('Asia/Manila'), 'delete_status' => 'active']);
        $this->assertFalse(StudioExtensionPosts::isTarget($target));
        $this->assertFalse(StudioExtensionPosts::posts($target));
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'tiktok', $target));
        $this->api('POST', '/report', ['taskId' => 'tp-' . $target->id, 'ok' => true])->assertStatus(404);
        $this->assertSame('processing', $target->fresh()->status);
    }
}
