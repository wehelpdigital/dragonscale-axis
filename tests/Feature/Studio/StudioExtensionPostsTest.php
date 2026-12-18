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
use Carbon\Carbon;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 2026-12-09: scheduled posts on the admin's own Facebook PROFILE and on REDDIT,
 * which have no usable API, go out through the "DS AXIS Facebook Sharer" Chrome
 * extension: the publisher queues them, the extension asks for them
 * (/api/studio-share/v1/next: profile_post / reddit_post), posts them and reports.
 */
class StudioExtensionPostsTest extends StudioTestCase
{
    private string $key = '';

    // (2026-12-15: Reddit posts need REDDIT_AGENT, 2026-12-17: profile videos PROFILE_VIDEO_AGENT; older versions are tested on their own)
    private string $version = StudioExtensionPosts::PROFILE_VIDEO_AGENT;

    protected function tearDown(): void
    {
        StudioExtensionPosts::$maxVideoBytes = StudioExtensionPosts::MAX_VIDEO_BYTES;

        parent::tearDown();
    }

    private function paired(string $version = StudioExtensionPosts::PROFILE_VIDEO_AGENT): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        // profile sharing off: scheduled posts go anyway (the admin picked their time)
        $s->update(['enabled' => false, 'dayStart' => '08:00', 'dayEnd' => '21:00']);
        $this->key = $s->issueAgentToken();
        $this->version = $version;

        return $s->fresh();
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    private function profile(): StudioAccount
    {
        return StudioExtensionPosts::addAccount($this->brand('johntugare'), 'fbprofile', [], $this->admin()->id);
    }

    private function subreddit(string $sub = 'PHFarming', array $over = [], string $brand = 'aneeio'): StudioAccount
    {
        return StudioExtensionPosts::addAccount($this->brand($brand), 'reddit', array_merge(['subreddit' => 'r/' . $sub, 'username' => 'u/anee_io', 'postAs' => 'image'], $over), $this->admin()->id);
    }

    /** A post due $minutesAgo, going to $account. */
    private function schedule(StudioAccount $account, ?StudioMedia $media = null, string $caption = 'Plant before the rains #anee', array $options = [], int $minutesAgo = 1): StudioPostTarget
    {
        $at = now('Asia/Manila')->subMinutes($minutesAgo);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $account->brandId, 'mediaId' => ($media ?: $this->media('image'))->id,
            'caption' => $caption, 'scheduledAt' => $at, 'status' => 'scheduled', 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => $account->platform, 'status' => 'scheduled',
            'options' => $options, 'scheduledAt' => $at, 'delete_status' => 'active']);
    }

    /** A Reddit post that went out at $at. */
    private function postedReddit(StudioAccount $account, Carbon $at): StudioPostTarget
    {
        $t = $this->schedule($account);
        $t->update(['status' => 'published', 'publishedAt' => $at, 'scheduledAt' => $at, 'externalId' => 't3_abc' . $t->id]);
        $t->post->update(['status' => 'published', 'publishedAt' => $at, 'scheduledAt' => $at]);

        return $t;
    }

    private function step(StudioPostTarget $t): ?string
    {
        return ((array) $t->fresh()->processing)['step'] ?? null;
    }

    public function test_a_scheduled_profile_post_is_handed_to_the_extension_and_published_with_its_link(): void
    {
        $this->paired();
        $video = $this->media('video', 4000);
        $t = $this->schedule($this->profile(), $video, 'Behind the scenes of today\'s shoot. Salamat sa lahat!');

        $this->assertSame(1, StudioPublisher::publishDue());
        $t->refresh();
        $this->assertSame('processing', $t->status);
        $this->assertSame(['extension', 'waiting', 0], [$t->processing['via'], $t->processing['step'], $t->processing['tries']]);
        $this->assertSame('publishing', $t->post->fresh()->status);

        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['pp-' . $t->id, 'profile_post', 'https://www.facebook.com/me', 'video', 'video/mp4', 4000, false],
            [$task['id'], $task['type'], $task['url'], $task['mediaKind'], $task['mime'], $task['sizeBytes'], $task['again']]);
        $this->assertSame('Behind the scenes of today\'s shoot. Salamat sa lahat!', $task['caption']);
        $this->assertStringEndsWith('.mp4', $task['fileName']);
        // the worker downloads the file from a signed address of this server
        $download = $this->get(str_replace('http://localhost', '', $task['mediaUrl']));
        $download->assertOk();
        $base = $download->baseResponse;
        $this->assertSame(str_repeat('v', 4000), $base instanceof BinaryFileResponse ? file_get_contents($base->getFile()->getPathname()) : $download->streamedContent());
        $this->get(preg_replace('/signature=[^&]+/', 'signature=nope', str_replace('http://localhost', '', $task['mediaUrl'])))->assertForbidden();
        $this->assertSame('leased', $this->step($t));

        // one at a time
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)->assertJsonPath('data.message', 'A scheduled post is still going.');

        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true, 'result' => ['permalink' => 'https://www.facebook.com/john.tugare/posts/pfbid02AbCdEfGhIjKlMnOp', 'steps' => ['Pressed Post']]])
            ->assertOk()->assertJsonPath('data.message', 'Posted on your Facebook profile.');
        $t->refresh();
        $this->assertSame(['published', 'pfbid02AbCdEfGhIjKlMnOp', 'https://www.facebook.com/john.tugare/posts/pfbid02AbCdEfGhIjKlMnOp'], [$t->status, $t->externalId, $t->externalUrl]);
        $this->assertNull($t->processing);
        $this->assertSame('published', $t->post->fresh()->status);
        $this->assertSame('ok', StudioShareSetting::for($this->admin()->id)->agentState);
        // a late copy of the same report changes nothing
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true])->assertOk();
    }

    public function test_without_a_link_it_still_publishes_and_links_to_the_profile(): void
    {
        $this->paired();
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk();
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true, 'result' => ['permalink' => 'https://evil.example/x']])->assertOk()
            ->assertJsonPath('data.message', fn ($m) => str_contains($m, 'could not read the post\'s own link'));
        $t->refresh();
        $this->assertSame(['published', 'https://www.facebook.com/me', 'ext-' . $t->id], [$t->status, $t->externalUrl, $t->externalId]);
    }

    public function test_failures_before_post_are_tried_again_at_most_three_times(): void
    {
        $this->paired();
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();

        foreach ([1, 2] as $try) {
            $task = $this->api('POST', '/next')->json('data.task');
            $this->assertSame('pp-' . $t->id, $task['id'], 'try ' . $try);
            $this->api('POST', '/report', ['taskId' => $task['id'], 'ok' => false, 'error' => ['code' => 'no_composer', 'message' => 'The "What\'s on your mind?" box was not found.']])
                ->assertOk()->assertJsonPath('data.message', fn ($m) => str_contains($m, 'Trying again at'));
            $t->refresh();
            $this->assertSame(['processing', 'waiting', $try], [$t->status, $t->processing['step'], $t->processing['tries']]);
            // not at once: 10-20 minutes later
            $this->travel(6)->minutes();
            $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
            // the publisher's own look shows what the last try said
            StudioPublisher::checkTarget($t->fresh());
            $this->assertStringContainsString('Last try: The "What\'s on your mind?" box was not found', (string) $t->fresh()->lastError);
            $this->travel(15)->minutes();
        }

        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame('pp-' . $t->id, $task['id']);
        $this->api('POST', '/report', ['taskId' => $task['id'], 'ok' => false, 'error' => ['code' => 'no_composer', 'message' => 'The box was not found.']])->assertOk();
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('tried 3 times', $t->lastError);
        $this->assertSame('failed', $t->post->fresh()->status);
        $this->travel(30)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);

        // Retry starts it over
        $this->assertTrue(StudioPublisher::retry($t->fresh()));
        StudioPublisher::publishDue();
        $this->assertSame('pp-' . $t->id, $this->api('POST', '/next')->json('data.task.id'));
    }

    public function test_an_unsure_post_fails_and_is_never_handed_out_again(): void
    {
        $this->paired();
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk();
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => false, 'error' => ['code' => 'unsure', 'message' => 'Post was pressed, then the step ran out of time.']])->assertOk();
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('If you see it on your Facebook profile, press "It went out". If not, press Retry: it looks there first, so it does not go out twice', $t->lastError);
        $this->travel(2)->hours();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);

        // ... and if it did go out after all, a late "posted" report still marks it published
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true, 'result' => ['permalink' => 'https://www.facebook.com/permalink.php?story_fbid=1234567890&id=42']])->assertOk();
        $this->assertSame(['published', '1234567890'], [$t->fresh()->status, $t->fresh()->externalId]);
    }

    public function test_a_hand_out_with_no_report_is_looked_for_and_tried_once_more_then_fails_unsure(): void
    {
        $this->paired();
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        $this->assertFalse($this->api('POST', '/next')->json('data.task.again'));

        $this->travel(StudioExtensionPosts::LEASE_MINUTES - 1)->minutes();
        $this->api('POST', '/next')->assertJsonPath('data.message', 'A scheduled post is still going.');
        $this->travel(2)->minutes();
        // back once, and the extension looks whether it is already there before posting
        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame(['pp-' . $t->id, true], [$task['id'], $task['again']]);
        $this->assertSame(2, $t->fresh()->processing['tries']);

        $this->travel(StudioExtensionPosts::LEASE_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('never said how it went', $t->lastError);
        $this->assertStringContainsString('press Retry: it looks there first', $t->lastError);
    }

    /** One post handed out and answered with $code / $message. */
    private function answered(StudioPostTarget $t, string $code, string $message): StudioPostTarget
    {
        StudioPublisher::publishDue();
        $this->assertSame('pp-' . $t->id, $this->api('POST', '/next')->assertOk()->json('data.task.id'));
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => false, 'error' => ['code' => $code, 'message' => $message]])->assertOk();

        return $t->fresh();
    }

    private const STILL = 'Post was pressed and Facebook was still posting after 40 seconds (its box did not close). Look at your profile; the box is left open in Chrome.';

    public function test_retry_of_a_post_that_may_have_gone_out_looks_for_it_first(): void
    {
        $this->paired('1.9.1');
        $t = $this->answered($this->schedule($this->profile(), $this->media('video', 4000), 'Freelancers! I built a flow that comments on LinkedIn for me.'), 'unsure', self::STILL);
        $this->assertSame('failed', $t->status);

        // The admin's Retry (the Scheduler, Flows, Logs): the extension is told to look for it before posting.
        $this->travel(10)->minutes();
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $t->postId, 'action' => 'retry', 'targetId' => $t->id])
            ->assertOk()->assertJsonPath('message', 'Trying Facebook profile again. It first looks whether the post is already there, so it does not go out twice.');
        app()->terminate();
        StudioPublisher::publishDue();
        $this->assertSame(['waiting', true], [$this->step($t), $t->fresh()->processing['again']]);
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['pp-' . $t->id, true], [$task['id'], $task['again']]);

        // it was there: marked as posted, not posted again
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true, 'result' => ['already' => true, 'permalink' => 'https://www.facebook.com/reel/1234567890123/']])
            ->assertOk()->assertJsonPath('data.message', fn ($m) => str_contains($m, 'already there from an earlier try'));
        $this->assertSame('published', $t->fresh()->status);
    }

    public function test_a_retry_keeps_looking_first_until_it_is_settled(): void
    {
        $this->paired('1.9.1');
        $t = $this->answered($this->schedule($this->profile()), 'unsure', self::STILL);
        $this->assertTrue(StudioExtensionPosts::lookFirst($t));
        StudioPublisher::retry($t);

        // a try that broke before anything was pressed is handed out again: still looked for first
        $this->travel(10)->minutes();
        $t = $this->answered($t, 'no_composer', 'The box was not found.');
        $this->assertSame(['processing', true], [$t->status, $t->processing['again']]);
        $this->travel(25)->minutes();
        $this->assertTrue($this->api('POST', '/next')->json('data.task.again'));

        // the account was away when it was due: failed on the server, and the next Retry still looks first
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => false, 'error' => ['code' => 'unsure', 'message' => self::STILL]])->assertOk();
        StudioPublisher::retry($t->fresh());
        $t->account->update(['delete_status' => 'deleted']);
        StudioPublisher::publishDue();
        $this->assertSame(['failed', ['lookFirst' => true]], [$t->fresh()->status, $t->fresh()->processing]);
        $this->assertTrue(StudioExtensionPosts::lookFirst($t->fresh()));
    }

    public function test_a_retry_does_not_look_first_when_nothing_was_posted_or_it_cannot_look(): void
    {
        $this->paired('1.9.1');
        // Facebook refused it: nothing went out
        $t = $this->answered($this->schedule($this->profile()), 'fb_refused', 'Facebook did not post it: something went wrong.');
        $this->assertFalse(StudioExtensionPosts::lookFirst($t));
        StudioPublisher::retry($t);
        $this->assertNull($t->fresh()->processing);

        // too few words to look for: the admin looks, then Retry posts it
        $this->travel(10)->minutes();
        $short = $this->schedule($this->profile(), null, '🌾 Oo! https://anee.io/a-long-address');
        $t->fresh()->update(['status' => 'canceled']);
        $short = $this->answered($short, 'unsure', self::STILL);
        $this->assertStringContainsString('Look at your Facebook profile before pressing Retry, so it does not go out twice', $short->lastError);
        $this->assertFalse(StudioExtensionPosts::lookFirst($short));

        // the extension tried to look and could not: the admin was asked to, so their Retry posts it (never stuck)
        $this->travel(10)->minutes();
        $t = $this->answered($this->schedule($this->profile()), 'unsure', 'An earlier try may have posted this and the list could not be read. Look at your profile; press Retry only if it is not there.');
        $this->assertStringContainsString('before pressing Retry', $t->lastError);
        $this->assertFalse(StudioExtensionPosts::lookFirst($t));
    }

    public function test_retry_says_when_the_extension_in_chrome_is_too_old(): void
    {
        $this->paired('1.9.1');
        $t = $this->answered($this->schedule($this->profile(), $this->media('video', 4000)), 'unsure', self::STILL);
        StudioShareSetting::for($this->admin()->id)->update(['agentVersion' => '1.9.0']);
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $t->postId, 'action' => 'retry', 'targetId' => $t->id])
            ->assertOk()->assertJsonPath('message', fn ($m) => str_contains($m, 'version 1.9.1 is needed to post a video') && str_contains($m, '(yours is 1.9.0)'));
    }

    public function test_the_freelancers_post_is_put_back_in_the_queue_once_and_nothing_else_is(): void
    {
        $this->paired('1.9.1');
        $this->travelTo(\Carbon\Carbon::parse('2026-12-18 19:20:00', 'Asia/Manila'));
        $words = "Freelancers! \n\nI built a flow that comments on LinkedIn for me. 🤖💬\n\nEvery day, it:\n\n✅ Finds fresh posts";
        $mine = $this->answered($this->schedule($this->profile(), $this->media('video', 4000), $words), 'unsure', self::STILL);
        $this->travel(10)->minutes();
        $other = $this->answered($this->schedule($this->profile(), null, 'Another post that failed the same way'), 'unsure', self::STILL);
        $this->travel(10)->minutes();
        $run = fn () => (require database_path('migrations/2026_12_18_300000_retry_the_freelancers_profile_post.php'))->up();

        $run();
        $this->assertSame(['scheduled', 'failed'], [$mine->fresh()->status, $other->fresh()->status]);
        $this->assertSame('scheduled', $mine->post->fresh()->status);
        StudioPublisher::publishDue();
        $task = $this->api('POST', '/next')->assertOk()->json('data.task');
        $this->assertSame(['pp-' . $mine->id, true, $words], [$task['id'], $task['again'], $task['caption']]);

        // run again (or once it was settled by hand): nothing
        $run();
        $this->assertSame('processing', $mine->fresh()->status);
        $this->api('POST', '/report', ['taskId' => 'pp-' . $mine->id, 'ok' => true, 'result' => ['permalink' => null]])->assertOk();
        $run();
        $this->assertSame(['published', 'failed'], [$mine->fresh()->status, $other->fresh()->status]);
    }

    public function test_a_post_the_extension_never_takes_fails_after_twelve_hours_saying_what_to_check(): void
    {
        $this->paired();
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();

        // two hours (when a platform's processing gives up) is not enough: Chrome may be closed
        $this->travel(3)->hours();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $t->fresh()->status);

        $this->travel(StudioExtensionPosts::WAIT_HOURS - 3)->hours();
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('did not post this on your Facebook profile within 12 hours', $t->lastError);
        $this->assertStringContainsString('Chrome is open', $t->lastError);
        $this->assertStringContainsString('signed in to Facebook', $t->lastError);

        // it went out late after all (Chrome opened): it still counts
        $this->api('POST', '/report', ['taskId' => 'pp-' . $t->id, 'ok' => true])->assertOk();
        $this->assertSame('published', $t->fresh()->status);
    }

    public function test_an_older_extension_is_told_to_update_and_nothing_is_handed_out(): void
    {
        $this->paired('1.3.2');
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)
            ->assertJsonPath('data.message', 'Download the extension again (Studio > Settings) and reload it: version 1.5.0 is needed to post on your Facebook profile.');
        $this->assertSame('waiting', $this->step($t));
        StudioPublisher::checkTarget($t->fresh());
        $this->assertStringContainsString('version 1.3.2', (string) $t->fresh()->lastError);

        $this->assertStringContainsString('version 1.5.0 is needed', StudioExtensionPosts::extensionNote($this->admin()->id, 'reddit'));
        // 1.4.0 ran a post's lines together in Facebook's editor: it waits too
        $this->version = '1.4.0';
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
        // 1.4.1 gave up on a video once Facebook opened its reel editor (and closed the tab): it waits too
        $this->version = '1.4.1';
        $this->assertNull($this->api('POST', '/next')->json('data.task'));
        $this->version = '1.5.0';
        $this->assertSame('pp-' . $t->id, $this->api('POST', '/next')->json('data.task.id'));
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'fbprofile'));
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'instagram'));
    }

    public function test_reddit_posts_wait_for_the_extension_that_posts_on_www_reddit(): void
    {
        // 2026-12-15: Reddit closed old.reddit.com, where 1.4-1.6 posted ("forbidden"): Reddit posts wait for 1.7.0
        $this->paired('1.6.0');
        $t = $this->schedule($this->subreddit('PHFarming'));
        $p = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        // the profile's post still goes to 1.6.0; the Reddit one waits, saying why
        $this->assertSame('pp-' . $p->id, $this->api('POST', '/next')->json('data.task.id'));
        $this->api('POST', '/report', ['taskId' => 'pp-' . $p->id, 'ok' => true])->assertOk();
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)
            ->assertJsonPath('data.message', 'Download the extension again (Studio > Settings) and reload it: version 1.7.0 is needed to post to r/PHFarming (Reddit closed old.reddit.com, where older versions posted).');
        $this->assertSame('waiting', $this->step($t));
        $this->assertStringContainsString('the extension in your Chrome is version 1.6.0', (string) StudioExtensionPosts::note($t->fresh()));
        $this->assertStringContainsString('version 1.7.0 is needed to post to Reddit (Reddit closed old.reddit.com', (string) StudioExtensionPosts::extensionNote($this->admin()->id, 'reddit'));
        $this->assertStringContainsString('version 1.7.0 is needed to post to r/PHFarming', (string) StudioExtensionPosts::extensionNote($this->admin()->id, 'reddit', $t->fresh()));
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'fbprofile'));

        $this->version = StudioExtensionPosts::REDDIT_AGENT;
        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame(['rp-' . $t->id, 'https://www.reddit.com/r/PHFarming/submit/?type=IMAGE'], [$task['id'], $task['url']]);
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'reddit'));
    }

    public function test_a_video_on_the_profile_waits_for_the_extension_that_sees_it_in_facebooks_newer_post_box(): void
    {
        // 2026-12-17: Facebook's /post/create box shows a video as a still with "Edit video" / "Remove video";
        // 1.7.0 looked for a <video>, gave up after 2 minutes ("did not show the video"): videos wait for 1.7.1 (2026-12-18: for 1.9.1, which keeps its tab awake so the video loads)
        $this->paired(StudioExtensionPosts::REDDIT_AGENT);
        $video = $this->schedule($this->profile(), $this->media('video', 4000), 'A video for the profile.');
        $photo = $this->schedule($this->profile(), null, 'A photo for the profile.');
        StudioPublisher::publishDue();

        // the photo still goes to 1.7.0; the video waits, saying why
        $this->assertSame('pp-' . $photo->id, $this->api('POST', '/next')->json('data.task.id'));
        $this->api('POST', '/report', ['taskId' => 'pp-' . $photo->id, 'ok' => true])->assertOk();
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)
            ->assertJsonPath('data.message', 'Download the extension again (Studio > Settings) and reload it: version 1.9.1 is needed to post a video (Facebook\'s newer post box) on your Facebook profile.');
        $this->assertSame('waiting', $this->step($video));
        $this->assertStringContainsString('the extension in your Chrome is version 1.7.0', (string) StudioExtensionPosts::note($video->fresh()));
        $this->assertStringContainsString('version 1.9.1 is needed to post a video', (string) StudioExtensionPosts::extensionNote($this->admin()->id, 'fbprofile', $video->fresh()));
        $this->assertNull(StudioExtensionPosts::extensionNote($this->admin()->id, 'fbprofile'));

        $this->version = StudioExtensionPosts::PROFILE_VIDEO_AGENT;
        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame(['pp-' . $video->id, 'video'], [$task['id'], $task['mediaKind']]);
    }

    public function test_a_failure_that_already_says_what_to_do_is_not_told_twice(): void
    {
        $this->paired();
        $t = $this->schedule($this->subreddit('PHFarming', ['postAs' => 'text']), null, "Soil tips\nTest it first.");
        StudioPublisher::publishDue();
        $said = 'Reddit\'s submit page showed no title box (page www.reddit.com/r/PHFarming/submit/, tab hidden). Open www.reddit.com/r/PHFarming/submit/ in this Chrome: if Reddit shows a message there, do what it says; once it shows the post form, press Retry.';
        foreach ([1, 2, 3] as $try) {
            $task = $this->api('POST', '/next')->json('data.task');
            $this->assertSame('rp-' . $t->id, $task['id'], 'try ' . $try);
            $this->assertSame('https://old.reddit.com/r/PHFarming/submit?selftext=true', $task['fallbackUrl']);
            $this->api('POST', '/report', ['taskId' => $task['id'], 'ok' => false, 'error' => ['code' => 'no_form', 'message' => $said]])->assertOk();
            $this->travel(25)->minutes();
        }
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertSame('Tried 3 times. ' . $said, $t->lastError);
    }

    public function test_it_waits_a_few_minutes_after_the_last_step_and_before_anything_else(): void
    {
        $this->paired();
        $a = $this->schedule($this->profile());
        $b = $this->schedule($this->profile(), null, 'Second post');
        StudioPublisher::publishDue();
        $this->assertSame('pp-' . $a->id, $this->api('POST', '/next')->json('data.task.id'));
        $this->api('POST', '/report', ['taskId' => 'pp-' . $a->id, 'ok' => true])->assertOk();

        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null)
            ->assertJsonPath('data.message', fn ($m) => str_contains($m, 'A scheduled post on your Facebook profile goes after'));
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->assertSame('pp-' . $b->id, $this->api('POST', '/next')->json('data.task.id'));
    }

    public function test_a_canceled_post_is_never_handed_out(): void
    {
        $this->paired();
        $t = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        $this->assertTrue(StudioExtensionPosts::cancel($t->fresh()));
        $this->assertSame('canceled', $t->fresh()->status);
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);

        // one the extension is posting right now cannot be taken back
        $u = $this->schedule($this->profile());
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk();
        $this->assertFalse(StudioExtensionPosts::cancel($u->fresh()));
    }

    public function test_a_reddit_task_has_the_title_the_words_without_hashtags_and_the_picture(): void
    {
        $this->paired();
        $sub = $this->subreddit('PHFarming', ['flair' => 'Tips']);
        $caption = "Plant before the rains #farming\nWater at dusk, not at noon. #anee #tips\nIt saves water.\n\nMore on anee.io https://anee.io/rains";
        $t = $this->schedule($sub, $this->media('image', 2000), $caption);
        StudioPublisher::publishDue();
        $this->assertSame('processing', $t->fresh()->status, (string) $t->fresh()->lastError);

        $task = $this->api('POST', '/next')->json('data.task');
        // 2026-12-15: www.reddit.com's submit page (Reddit closed old.reddit.com); old.reddit's form only as the fallback
        $this->assertSame(['rp-' . $t->id, 'reddit_post', 'https://www.reddit.com/r/PHFarming/submit/?type=IMAGE', 'https://old.reddit.com/r/PHFarming/submit', 'PHFarming', 'anee_io', 'image', 'Tips'],
            [$task['id'], $task['type'], $task['url'], $task['fallbackUrl'], $task['subreddit'], $task['username'], $task['kind'], $task['flair']]);
        $this->assertSame('Plant before the rains', $task['title']);
        $this->assertSame("Water at dusk, not at noon.  \nIt saves water.\n\nMore on anee.io https://anee.io/rains", $task['body']);
        $this->assertTrue($task['bodyAsComment']);
        $this->assertSame('image/jpeg', $task['mime']);
        $this->assertNotEmpty($task['mediaUrl']);

        $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => true, 'result' => ['permalink' => 'https://old.reddit.com/r/PHFarming/comments/1h2x3y/plant_before_the_rains/']])
            ->assertOk()->assertJsonPath('data.message', 'Posted to r/PHFarming.');
        $t->refresh();
        $this->assertSame(['published', 't3_1h2x3y', 'https://www.reddit.com/r/PHFarming/comments/1h2x3y/plant_before_the_rains/'], [$t->status, $t->externalId, $t->externalUrl]);
    }

    public function test_a_reddit_title_option_and_text_posts(): void
    {
        $this->paired();
        $sub = $this->subreddit('anee', ['subreddit' => 'u/anee_io', 'postAs' => 'text']);
        $this->assertSame(['u_anee_io', 'u/anee_io'], [$sub->externalId, $sub->name]);
        $t = $this->schedule($sub, null, "First line stays in the text #x\nSecond line", ['title' => 'My own #title for Reddit']);
        StudioPublisher::publishDue();
        $task = $this->api('POST', '/next')->json('data.task');
        $this->assertSame(['My own for Reddit', "First line stays in the text  \nSecond line", 'text', false],
            [$task['title'], $task['body'], $task['kind'], $task['bodyAsComment']]);
        // the account's own profile has its own submit page on www.reddit.com
        $this->assertSame(['https://www.reddit.com/user/anee_io/submit/?type=TEXT', 'https://old.reddit.com/r/u_anee_io/submit?selftext=true'], [$task['url'], $task['fallbackUrl']]);
        $this->assertArrayNotHasKey('mediaUrl', $task);

        // a very long first line: cut at 300, and the whole line starts the text
        $long = str_repeat('word ', 80);
        $u = $this->schedule($sub, null, $long . "\nnext");
        $this->assertLessThanOrEqual(StudioExtensionPosts::TITLE_MAX, mb_strlen(StudioExtensionPosts::redditTitle($u)));
        $this->assertGreaterThan(200, mb_strlen(StudioExtensionPosts::redditTitle($u)));
        $this->assertStringEndsWith('…', StudioExtensionPosts::redditTitle($u));
        $this->assertStringStartsWith(trim($long), StudioExtensionPosts::redditBody($u));
    }

    public function test_reddit_keeps_days_between_posts_to_a_subreddit_and_two_a_day_per_company(): void
    {
        $this->paired();
        $farming = $this->subreddit('PHFarming');
        $now = now('Asia/Manila');
        $this->postedReddit($farming, $now->copy()->subDays(2));

        $why = StudioExtensionPosts::redditHold($farming, $now);
        $this->assertStringContainsString('r/PHFarming already has a Reddit post on Nov 23', $why);
        $this->assertStringContainsString('Studio keeps 7 days between posts to the same subreddit', $why);
        $this->assertStringContainsString('pick Nov 30', $why);
        $this->assertNull(StudioExtensionPosts::redditHold($farming, $now->copy()->addDays(5)->addHour()));
        // a different subreddit is fine; the gap is the account's own
        $other = $this->subreddit('gardening', ['gapDays' => 1]);
        $this->assertNull(StudioExtensionPosts::redditHold($other, $now));

        // two Reddit posts that day for the company: no third
        $this->schedule($other, null, 'one')->update(['scheduledAt' => $now->copy()->setTime(15, 0)]);
        $edited = $this->schedule($this->subreddit('plants', ['gapDays' => 1]), null, 'two');
        $edited->update(['scheduledAt' => $now->copy()->setTime(18, 0)]);
        $third = $this->subreddit('herbs', ['gapDays' => 1]);
        $this->assertStringContainsString('already has 2 Reddit posts on Nov 25', StudioExtensionPosts::redditHold($third, $now->copy()->setTime(20, 0)));
        // ... unless one of them is the post being edited
        $this->assertNull(StudioExtensionPosts::redditHold($third, $now->copy()->setTime(20, 0), $edited->postId));
        // canceled and failed ones do not count
        $edited->update(['status' => 'canceled']);
        $this->assertNull(StudioExtensionPosts::redditHold($third, $now->copy()->setTime(20, 0)));
        // another company has its own two
        $dsg = $this->subreddit('boardgames', ['gapDays' => 1], 'dragonscalegames');
        $this->assertNull(StudioExtensionPosts::redditHold($dsg, $now->copy()->setTime(20, 0)));
    }

    public function test_a_due_reddit_post_that_breaks_the_rules_is_not_posted(): void
    {
        $this->paired();
        $farming = $this->subreddit('PHFarming');
        $this->postedReddit($farming, now('Asia/Manila')->subDays(3));
        $t = $this->schedule($farming);
        StudioPublisher::publishDue();
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringStartsWith('Not posted: r/PHFarming had a post on Nov 22', $t->lastError);
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);

        // two waiting for the same subreddit (Chrome was closed): the first goes, the second is refused
        $herbs = $this->subreddit('herbs');
        $a = $this->schedule($herbs, null, 'first');
        StudioPublisher::publishDue();
        $b = $this->schedule($herbs, null, 'second');
        StudioPublisher::publishDue();
        $this->assertSame(['processing', 'failed'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertSame('rp-' . $a->id, $this->api('POST', '/next')->json('data.task.id'));
    }

    public function test_a_reddit_post_from_the_wrong_account_fails_with_what_to_do(): void
    {
        $this->paired();
        $t = $this->schedule($this->subreddit('PHFarming'));
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk();
        $said = 'Chrome is signed in to Reddit as u/someone_else, not u/anee_io: switch accounts on reddit.com, then press Retry.';
        $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => false, 'error' => ['code' => 'wrong_account', 'message' => $said]])->assertOk();
        $t->refresh();
        $this->assertSame(['failed', $said], [$t->status, $t->lastError]);
        // Reddit's sign-in is not Facebook's
        $this->assertNotSame('logged_out', StudioShareSetting::for($this->admin()->id)->agentState);

        // signed out of Reddit: failed at once too (sign in, then Retry), not tried again on its own
        StudioPublisher::retry($t->fresh());
        StudioPublisher::publishDue();
        $this->travel(StudioExtensionPosts::GAP_MINUTES + 1)->minutes();
        $this->api('POST', '/next')->assertOk();
        $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => false, 'error' => ['code' => 'logged_out', 'message' => '']])->assertOk();
        $this->assertStringContainsString('not signed in to Reddit as u/anee_io', $t->fresh()->lastError);
        $this->assertNotSame('logged_out', StudioShareSetting::for($this->admin()->id)->agentState);
    }

    public function test_reddit_rate_limits_wait_as_long_as_reddit_says(): void
    {
        $this->paired();
        $t = $this->schedule($this->subreddit('PHFarming'));
        StudioPublisher::publishDue();
        $this->api('POST', '/next')->assertOk();
        $this->api('POST', '/report', ['taskId' => 'rp-' . $t->id, 'ok' => false,
            'error' => ['code' => 'rate_limited', 'message' => 'Reddit says: you are doing that too much. try again in 9 minutes.'], 'result' => ['retryMinutes' => 9]])->assertOk();
        $p = $t->fresh()->processing;
        $this->assertSame('waiting', $p['step']);
        $this->assertSame(now('Asia/Manila')->addMinutes(11)->format('Y-m-d H:i:s'), $p['notBefore']);
    }

    public function test_adding_accounts_checks_the_input(): void
    {
        $uid = $this->admin()->id;
        $profile = $this->profile();
        $this->assertSame(['fbprofile', 'me', 'My Facebook profile', 'connected'], [$profile->platform, $profile->externalId, $profile->name, $profile->status]);
        $this->assertSame($profile->id, $this->profile()->id, 'one per company');

        $b = $this->brand();
        $a = StudioExtensionPosts::addAccount($b, 'reddit', ['subreddit' => ' /r/PHFarming/ ', 'username' => '/u/Anee_IO', 'postAs' => 'text', 'gapDays' => '3', 'flair' => 'Tips', 'notes' => 'No self-promo on weekdays.'], $uid);
        $this->assertSame(['PHFarming', 'r/PHFarming', 'Anee_IO', 'https://www.reddit.com/r/PHFarming/'], [$a->externalId, $a->name, $a->username, $a->profileUrl]);
        $this->assertSame(['username' => 'Anee_IO', 'postAs' => 'text', 'gapDays' => 3, 'flair' => 'Tips', 'notes' => 'No self-promo on weekdays.'],
            array_intersect_key($a->meta, array_flip(['username', 'postAs', 'gapDays', 'flair', 'notes'])));
        // the same subreddit in another case is the same account
        $again = StudioExtensionPosts::addAccount($b, 'reddit', ['subreddit' => 'https://www.reddit.com/r/phfarming/', 'username' => 'Anee_IO'], $uid);
        $this->assertSame([$a->id, 'image', 7, null], [$again->id, $again->meta['postAs'], $again->meta['gapDays'], $again->meta['flair']]);

        $bad = [
            [[], 'Type the Reddit username'],
            [['username' => 'a'], 'does not look like a Reddit username'],
            [['username' => 'anee_io'], 'Type the subreddit'],
            [['username' => 'anee_io', 'subreddit' => 'r/has space'], 'does not look like a subreddit name'],
            [['username' => 'anee_io', 'subreddit' => 'r/' . str_repeat('x', 22)], 'does not look like a subreddit name'],
            [['username' => 'anee_io', 'subreddit' => 'u/someone'], 'only post on your own Reddit profile'],
            [['username' => 'anee_io', 'subreddit' => 'x1', 'postAs' => 'video'], 'Post as'],
            [['username' => 'anee_io', 'subreddit' => 'x1', 'gapDays' => 0], '1 to 60'],
            [['username' => 'anee_io', 'subreddit' => 'x1', 'gapDays' => '61'], '1 to 60'],
            [['username' => 'anee_io', 'subreddit' => 'x1', 'gapDays' => '2.5'], '1 to 60'],
            [['username' => 'anee_io', 'subreddit' => 'x1', 'flair' => str_repeat('f', 65)], 'flair'],
            [['username' => 'anee_io', 'subreddit' => 'x1', 'notes' => str_repeat('n', 501)], '500 characters'],
        ];
        foreach ($bad as [$input, $words]) {
            try {
                StudioExtensionPosts::addAccount($b, 'reddit', $input, $uid);
                $this->fail('accepted ' . json_encode($input));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        StudioExtensionPosts::addAccount($b, 'instagram', [], $uid);
    }

    public function test_there_is_nothing_to_sign_in_to(): void
    {
        $platform = StudioPlatforms::forPlatform('reddit');
        $this->assertInstanceOf(ExtensionPlatform::class, $platform);
        $this->assertTrue($platform->configured());
        $this->assertTrue(StudioPlatforms::viaExtension('fbprofile'));
        try {
            $platform->authorizeUrl('state', 'https://x.test/cb');
            $this->fail('no sign-in');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('posted by the DS AXIS Facebook Sharer Chrome extension', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $platform->connect('code', 'https://x.test/cb');
    }

    public function test_a_video_too_big_for_the_extension_fails_before_it_is_queued(): void
    {
        $this->paired();
        StudioExtensionPosts::$maxVideoBytes = 1024 * 1024;
        $t = $this->schedule($this->profile(), $this->media('video', 1024 * 1024 + 1));
        StudioPublisher::publishDue();
        $t->refresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('posts videos of up to 1.0 MB on your Facebook profile', $t->lastError);
        $this->assertStringContainsString('Press Optimize video', $t->lastError);
        $this->assertStringContainsString('export a shorter or smaller one', $t->lastError);
        $this->api('POST', '/next')->assertOk()->assertJsonPath('data.task', null);
    }

    public function test_a_video_too_big_is_optimized_in_the_browser_and_posted_again(): void
    {
        $this->paired();
        StudioExtensionPosts::$maxVideoBytes = 1024 * 1024;
        $big = $this->media('video', 1024 * 1024 + 1, ['meta' => ['attributions' => ['Music: Kevin MacLeod'], 'coverMs' => 1200]]);
        $t = $this->schedule($this->profile(), $big);
        StudioPublisher::publishDue();
        $this->assertSame('failed', $t->fresh()->status);
        $post = $t->post;
        $this->actingAs($this->admin());

        // The post window learns what to make smaller, and to what size.
        $shrink = $this->getJson(route('studio-scheduler.show', ['id' => $post->id]))->assertOk()->json('data.targets.0.shrink');
        $this->assertSame($big->id, $shrink['mediaId']);
        $this->assertSame(1024 * 1024, $shrink['maxBytes']);
        $this->assertSame(1024 * 1024 + 1, $shrink['size']);
        $this->assertSame(['Music: Kevin MacLeod'], $shrink['credits']);
        $this->assertSame(1200, $shrink['coverMs']);
        $this->assertSame($big->fileUrl(), $shrink['url']);

        // A copy still too big, or someone else's file, is refused.
        $still = $this->media('video', 1024 * 1024 + 5);
        $this->postJson(route('studio-scheduler.action'), ['id' => $post->id, 'action' => 'useSmaller', 'targetId' => $t->id, 'mediaId' => $still->id])
            ->assertStatus(422)->assertJsonPath('message', 'The smaller video is still 1 MB; Facebook profile takes up to 1 MB. Trim it in the editor and post that.');
        $other = $this->media('video', 500, ['usersId' => $this->admin('someone@example.test')->id]);
        $this->postJson(route('studio-scheduler.action'), ['id' => $post->id, 'action' => 'useSmaller', 'targetId' => $t->id, 'mediaId' => $other->id])
            ->assertStatus(422);
        $this->assertSame('failed', $t->fresh()->status);

        // The smaller copy goes on this platform, and it is posted again.
        $small = $this->media('video', 800 * 1024);
        $this->postJson(route('studio-scheduler.action'), ['id' => $post->id, 'action' => 'useSmaller', 'targetId' => $t->id, 'mediaId' => $small->id])
            ->assertOk()->assertJsonPath('message', 'Posting the smaller video (800 KB) to Facebook profile again.');
        $t->refresh();
        $this->assertSame([$small->id], $t->mediaIdList());
        // posted again at once (the publisher runs when the request ends): it passed the size check
        // and waits for the extension
        $this->assertSame('processing', $t->status);
        $this->assertNull($t->lastError);
        $this->assertSame($big->id, (int) $post->fresh()->mediaId); // the post keeps its own file
        $this->assertSame($big->id, ((array) $small->fresh()->meta)['shrunkFrom']);
        $this->assertNull($this->getJson(route('studio-scheduler.show', ['id' => $post->id]))->json('data.targets.0.shrink'));

        // Only a failed platform takes a smaller copy.
        $this->postJson(route('studio-scheduler.action'), ['id' => $post->id, 'action' => 'useSmaller', 'targetId' => $t->id, 'mediaId' => $small->id])
            ->assertStatus(422);
    }
}
