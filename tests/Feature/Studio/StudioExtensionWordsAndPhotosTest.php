<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioExtensionPosts;
use App\Services\Studio\StudioPublisher;

/**
 * 2026-12-14: posts with words only and with several photos on the admin's
 * Facebook profile and on Reddit, through the Sharer extension (1.6.0):
 * the task carries every file (`media`), a profile post with none says
 * `textOnly`, several photos on Reddit are a gallery on Reddit's own submit
 * page (falling back to the first picture alone when the gallery form cannot
 * be used). Only those new kinds wait for 1.6.0: an older extension keeps
 * posting what it already could. Since 2026-12-15 every Reddit post waits for
 * 1.7.0 (www.reddit.com: Reddit closed old.reddit.com, where older ones posted).
 */
class StudioExtensionWordsAndPhotosTest extends StudioTestCase
{
    private string $key = '';

    private string $version = StudioExtensionPosts::NEW_KINDS_AGENT;

    private function paired(string $version = StudioExtensionPosts::NEW_KINDS_AGENT): void
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(['enabled' => false, 'dayStart' => '08:00', 'dayEnd' => '21:00']);
        $this->key = $s->issueAgentToken();
        $this->version = $version;
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    private function profile(): StudioAccount
    {
        return StudioExtensionPosts::addAccount($this->brand('johntugare'), 'fbprofile', [], $this->admin()->id);
    }

    private function subreddit(string $postAs = 'image'): StudioAccount
    {
        return StudioExtensionPosts::addAccount($this->brand(), 'reddit', ['subreddit' => 'r/PHFarming', 'username' => 'u/anee_io', 'postAs' => $postAs], $this->admin()->id);
    }

    /** A post due a minute ago with these files (none = words only). */
    private function due(StudioAccount $a, array $files, string $caption = "Plant before the rains.\n\nWater at dusk."): StudioPostTarget
    {
        $ids = array_map(fn (StudioMedia $m) => $m->id, $files);
        $at = now('Asia/Manila')->subMinute();
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $a->brandId, 'mediaId' => $ids[0] ?? null, 'mediaIds' => $ids ?: null,
            'caption' => $caption, 'scheduledAt' => $at, 'status' => 'scheduled', 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled',
            'scheduledAt' => $at, 'delete_status' => 'active']);
    }

    private function photos(int $n): array
    {
        return array_map(fn ($i) => $this->media('image', 900 + $i, ['name' => 'photo ' . $i . '.jpg']), range(1, $n));
    }

    public function test_a_profile_post_with_words_only_is_a_text_only_task(): void
    {
        $this->paired();
        $t = $this->due($this->profile(), []);

        StudioPublisher::publishDue();
        $this->assertSame('processing', $t->fresh()->status, (string) $t->fresh()->lastError);

        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['pp-' . $t->id, 'profile_post', true, [], "Plant before the rains.\n\nWater at dusk."],
            [$task['id'], $task['type'], $task['textOnly'], $task['media'], $task['caption']]);
        $this->assertArrayNotHasKey('mediaUrl', $task);

        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true, 'result' => ['permalink' => 'https://www.facebook.com/john.tugare/posts/pfbid0Words']])->assertOk();
        $this->assertSame('published', $t->fresh()->status);
    }

    public function test_several_photos_on_the_profile_go_in_one_task_in_order(): void
    {
        $this->paired();
        $files = $this->photos(3);
        $t = $this->due($this->profile(), $files);
        StudioPublisher::publishDue();

        $task = $this->api('POST', '/next')->json('data.task');

        $this->assertCount(3, $task['media']);
        $this->assertSame(['image', 'image/jpeg', 'photo-1.jpg', 901], [$task['media'][0]['mediaKind'], $task['media'][0]['mime'], $task['media'][0]['fileName'], $task['media'][0]['sizeBytes']]);
        $this->assertSame('photo-3.jpg', $task['media'][2]['fileName']);
        $this->assertStringContainsString('/studio-public/' . $files[2]->id . '/', $task['media'][2]['mediaUrl']);
        // the first file's fields stay at the top too (what older extensions read)
        $this->assertSame([$task['media'][0]['mediaUrl'], 'image'], [$task['mediaUrl'], $task['mediaKind']]);
        $this->assertArrayNotHasKey('textOnly', $task);
    }

    public function test_an_older_extension_waits_only_for_the_new_kinds(): void
    {
        $this->paired('1.5.1');
        $profile = $this->profile();
        $words = $this->due($profile, []);
        StudioPublisher::publishDue();

        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)
            ->assertJsonPath('data.message', 'Download the extension again (Studio > Settings) and reload it: version 1.6.0 is needed to post a post with words only on your Facebook profile.');
        $this->assertStringContainsString('Waiting: the extension in your Chrome is version 1.5.1.', (string) ((array) $words->fresh()->processing)['note']);
        $this->assertStringContainsString('version 1.6.0 is needed to post a post with words only', (string) StudioExtensionPosts::extensionNote($this->admin()->id, 'fbprofile', $words->fresh()));

        // one photo is what 1.5.x already does: it goes out while the words-only post waits
        $one = $this->due($profile, $this->photos(1));
        StudioPublisher::publishDue();
        $this->assertSame('pp-' . $one->id, $this->api('POST', '/next')->json('data.task.id'));
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'fbprofile', $one->fresh()));

        // once the extension is 1.6.0, the words-only post goes
        $this->api('POST', '/report', ['taskId' => 'pp-' . $one->id, 'ok' => true])->assertOk();
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->version = '1.6.0';
        $this->assertSame('pp-' . $words->id, $this->api('POST', '/next')->json('data.task.id'));
    }

    public function test_several_photos_on_reddit_are_a_gallery_on_reddits_own_submit_page(): void
    {
        $this->paired(StudioExtensionPosts::REDDIT_AGENT);
        $t = $this->due($this->subreddit(), $this->photos(2), "Soil test results\nWhat I learned this season. #farm");
        StudioPublisher::publishDue();

        $task = $this->api('POST', '/next')->json('data.task');

        $this->assertSame(['rp-' . $t->id, 'reddit_post', 'gallery', 'https://www.reddit.com/r/PHFarming/submit/?type=IMAGE', 'Soil test results', true],
            [$task['id'], $task['type'], $task['kind'], $task['url'], $task['title'], $task['bodyAsComment']]);
        $this->assertCount(2, $task['media']);
        $this->assertSame('What I learned this season.', $task['body']);
        // old.reddit has no galleries: no fallback there
        $this->assertNull($task['fallbackUrl']);
    }

    public function test_a_gallery_reddit_cannot_take_goes_as_its_first_picture_next_time(): void
    {
        $this->paired(StudioExtensionPosts::REDDIT_AGENT);
        $t = $this->due($this->subreddit(), $this->photos(3), 'Soil test results');
        StudioPublisher::publishDue();
        $this->assertSame('gallery', $this->api('POST', '/next')->json('data.task.kind'));

        $msg = $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => false, 'error' => ['code' => 'no_file_input', 'message' => 'The picture upload was not found.']])
            ->assertOk()->json('data.message');
        $this->assertStringContainsString('Posting the first picture instead at', $msg);
        $p = (array) $t->fresh()->processing;
        $this->assertSame(['waiting', true], [$p['step'], $p['single']]);
        $this->assertSame('processing', $t->fresh()->status);

        $this->travel(11)->minutes();
        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame(['image', 'https://www.reddit.com/r/PHFarming/submit/?type=IMAGE', 'https://old.reddit.com/r/PHFarming/submit'], [$task['kind'], $task['url'], $task['fallbackUrl']]);
        $this->assertCount(1, $task['media']);

        $msg = $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => true, 'result' => ['permalink' => 'https://old.reddit.com/r/PHFarming/comments/1h9x/soil/']])
            ->json('data.message');
        $this->assertStringContainsString('only the first picture went out', $msg);
        $this->assertSame('published', $t->fresh()->status);
    }

    public function test_words_only_on_reddit_is_a_text_post(): void
    {
        $this->paired(StudioExtensionPosts::REDDIT_AGENT);
        $t = $this->due($this->subreddit(), [], "Asking the community\nHow do you test your soil?");
        StudioPublisher::publishDue();

        $task = $this->api('POST', '/next')->json('data.task');

        $this->assertSame(['text', 'https://www.reddit.com/r/PHFarming/submit/?type=TEXT', 'https://old.reddit.com/r/PHFarming/submit?selftext=true', 'Asking the community', 'How do you test your soil?', [], false],
            [$task['kind'], $task['url'], $task['fallbackUrl'], $task['title'], $task['body'], $task['media'], $task['bodyAsComment']]);
        $this->assertSame('rp-' . $t->id, $task['id']);
    }

    /** 2026-12-24: photos and videos together on the profile: one task with every file in order, for Sharer 1.17.0. */
    public function test_photos_and_videos_together_on_the_profile_wait_for_1_17_0(): void
    {
        $this->paired('1.16.0');
        [$a, $b] = $this->photos(2);
        $clip = $this->media('video', 900, ['name' => 'tour.mp4']);
        $t = $this->due($this->profile(), [$a, $clip, $b]);
        StudioPublisher::publishDue();

        $this->assertSame(['processing', 'mixed', StudioExtensionPosts::MIXED_AGENT], [$t->fresh()->status, StudioExtensionPosts::shape($t->fresh()), StudioExtensionPosts::agentFor($t->fresh())], (string) $t->fresh()->lastError);
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)
            ->assertJsonPath('data.message', 'Download the extension again (Studio > Settings) and reload it: version 1.17.0 is needed to post photos and videos together in one post on your Facebook profile.');

        $this->version = StudioExtensionPosts::MIXED_AGENT;
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame('pp-' . $t->id, $task['id']);
        $this->assertSame(['image', 'video', 'image'], array_column($task['media'], 'mediaKind'));
        $this->assertSame(['photo-1.jpg', 'tour.mp4', 'photo-2.jpg'], array_column($task['media'], 'fileName'));
        $this->assertSame(StudioExtensionPosts::$maxVideoBytes, $task['maxBytes']);

        // several photos alone still go with an older extension, capped at a photo's size
        $photos = $this->due($this->profile(), $this->photos(2));
        $this->assertSame('photos', StudioExtensionPosts::shape($photos));
        $this->assertSame(StudioExtensionPosts::NEW_KINDS_AGENT, StudioExtensionPosts::agentFor($photos));
    }

    /** A Reddit gallery takes pictures only: a video among them is refused before it is queued. */
    public function test_a_video_in_a_reddit_gallery_is_refused(): void
    {
        $this->paired(StudioExtensionPosts::REDDIT_AGENT);
        $mixed = $this->due($this->subreddit(), [$this->photos(1)[0], $this->media('video', 900)]);

        StudioPublisher::publishDue();

        $this->assertSame('failed', $mixed->fresh()->status);
        $this->assertSame('Reddit takes photos only, and this post has photos and videos together. Edit the post and pick what goes to Reddit in step 4 (Finish for each), then retry.', (string) $mixed->fresh()->lastError);
    }

    public function test_what_the_extension_cannot_post_fails_before_it_is_queued(): void
    {
        $this->paired();
        $profile = $this->profile();
        $tooMany = $this->due($profile, $this->photos(11));
        $nothing = $this->due($profile, [], '  ');

        StudioPublisher::publishDue();

        $this->assertStringContainsString('at most 10 photos', (string) $tooMany->fresh()->lastError);
        $this->assertStringStartsWith('This post has no photo, no video and no words.', (string) $nothing->fresh()->lastError);
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
    }
}
