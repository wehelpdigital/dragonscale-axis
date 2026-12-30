<?php

namespace Tests\Feature\Studio;

use App\Models\FbfSelfStat;
use App\Models\StudioAccountStat;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\FbFriends\FbFriends;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioProfilePostReads;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-30, the user: "not all posts that i have are counted correctly and being updated because
 * my latest posts are not really there" ("In DS AXIS Studio, John Tugare's profile"), and "because of
 * this it might also affect page growth data". The profile's posts get their numbers from the Sharer
 * extension, the Page's photo and words posts get theirs without pages_read_user_content, and Page
 * growth counts one profile connected for several companies once.
 * 2026-12-31, the user: "cant we use the extension to check these": the posts and shares whose own
 * link was never read are looked for by their words (extension 1.20.0), and the profile's followers
 * go into Page growth.
 */
class StudioProfilePostReadsTest extends StudioTestCase
{
    private string $key = '';

    private string $version = '1.20.0';

    protected function tearDown(): void
    {
        FbFriends::forget();
        parent::tearDown();
    }

    private function paired(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(['dayStart' => '08:00', 'dayEnd' => '21:00', 'metricsDays' => '1,3,7', 'groupsEnabled' => true]);
        $this->key = $s->issueAgentToken();

        return $s->fresh();
    }

    private function nextTask(): ?array
    {
        return $this->api('/next')->assertOk()->json('data.task');
    }

    private function api(string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json('POST', '/api/studio-share/v1' . $path, $body);
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->api('/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    /** A post the extension put on the profile $minutesAgo, with the link it read (or none: facebook.com/me). */
    private function profilePost(int $minutesAgo, ?string $url, string $caption = 'Tatlong paraan ng AI sa marketing. https://anee.io/ai', array $target = []): StudioPostTarget
    {
        $jt = $this->brand('johntugare');
        $acc = $this->account('fbprofile', ['brandId' => $jt->id, 'externalId' => 'me-' . uniqid()]);
        $at = now('Asia/Manila')->subMinutes($minutesAgo);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $jt->id, 'mediaId' => $this->media('image')->id, 'caption' => $caption,
            'scheduledAt' => $at, 'status' => 'published', 'publishedAt' => $at, 'delete_status' => 'active']);

        return StudioPostTarget::create(array_merge(['postId' => $post->id, 'accountId' => $acc->id, 'platform' => 'fbprofile', 'status' => 'published',
            'externalId' => $url ? 'pfbid0' . substr(md5((string) $url), 0, 20) : 'ext-1', 'externalUrl' => $url ?: 'https://www.facebook.com/me',
            'publishedAt' => $at, 'delete_status' => 'active'], $target));
    }

    public function test_the_profile_posts_numbers_are_read_by_the_extension_3_hours_then_on_the_metrics_days(): void
    {
        $this->paired();
        $t = $this->profilePost(10, 'https://www.facebook.com/jtugare/posts/pfbid0abcDEF123456789xyz');
        $published = $t->publishedAt->copy();

        // planned, not read by the platforms' reader (Facebook has no API for a profile's posts)
        $this->assertNull($this->nextTask(), 'not before 3 hours');
        $t->refresh();
        $this->assertSame($published->copy()->addHours(3)->format('Y-m-d H:i'), $t->metricsNextAt->format('Y-m-d H:i'));
        $this->assertSame(StudioProfilePostReads::WAITING, $t->metricsNote);
        $this->travel(3)->hours();
        StudioInsights::refreshDue(20);
        $this->assertNull($t->fresh()->metricsAt, 'studio:run leaves it to the extension');

        $this->assertSame(['id' => 'pm-t' . $t->id, 'type' => 'post_metrics', 'url' => 'https://www.facebook.com/jtugare/posts/pfbid0abcDEF123456789xyz',
            'kind' => 'profile', 'match' => 'Tatlong paraan ng AI sa marketing.', 'who' => false], $this->nextTask());
        $this->report('pm-t' . $t->id, true, ['reactions' => 14, 'comments' => 3, 'shares' => 1, 'views' => null])->assertOk();
        $t->refresh();
        $this->assertSame(['likes' => 14, 'comments' => 3, 'shares' => 1], $t->metrics);
        $this->assertNull($t->metricsNote);
        $this->assertSame($published->copy()->addDay()->format('Y-m-d H:i'), $t->metricsNextAt->format('Y-m-d H:i'));

        // Studio > Results has them
        $d = $this->actingAs($this->admin())->getJson(route('studio-analytics.data', ['days' => 30]))->assertOk()->json('data');
        $row = collect($d['rows'])->firstWhere('id', $t->id);
        $this->assertNotNull($row, 'the post is on Results');
        $this->assertSame([true, 14, 3, 18], [$row['has'], $row['likes'], $row['comments'], $row['engagements']]);

        // day 1: it could not be read (tried again on day 3); a number not shown keeps the last one
        $this->travelTo($published->copy()->addDay()->addMinute());
        $this->assertSame('pm-t' . $t->id, $this->nextTask()['id']);
        $this->report('pm-t' . $t->id, false, [], ['code' => 'not_on_page', 'message' => 'The post was not found on its page.'])->assertOk();
        $t->refresh();
        $this->assertSame(14, $t->metrics['likes']);
        $this->assertStringContainsString('could not read its numbers: The post was not found on its page', $t->metricsNote);
        $this->assertSame($published->copy()->addDays(3)->format('Y-m-d H:i'), $t->metricsNextAt->format('Y-m-d H:i'));

        // day 3: read; day 7: it is gone from Facebook, so it is not read again
        $this->travelTo($published->copy()->addDays(3)->addMinute());
        $this->assertSame('pm-t' . $t->id, $this->nextTask()['id']);
        $this->report('pm-t' . $t->id, true, ['reactions' => 20, 'comments' => null, 'shares' => 2])->assertOk();
        $this->assertSame(['likes' => 20, 'comments' => 3, 'shares' => 2], $t->fresh()->metrics);
        $this->travelTo($published->copy()->addDays(7)->addMinute());
        $this->assertSame('pm-t' . $t->id, $this->nextTask()['id']);
        $this->report('pm-t' . $t->id, false, [], ['code' => 'post_missing', 'message' => 'Facebook says this post is not available.'])->assertOk();
        $this->assertNull($t->fresh()->metricsNextAt);
        $this->assertStringContainsString('not there any more', $t->fresh()->metricsNote);
        $this->travel(10)->minutes();
        $this->assertNull($this->nextTask());

        // a task id for another admin's post, or no post, is refused
        $this->report('pm-t999999', true, ['reactions' => 1])->assertStatus(404);
    }

    public function test_refresh_asks_the_extension_for_the_profile_posts(): void
    {
        $this->paired();
        $read = $this->profilePost(60 * 48, 'https://www.facebook.com/photo/?fbid=1234567890123');
        $read->forceFill(['metrics' => ['likes' => 2], 'metricsAt' => now('Asia/Manila')->subDay(), 'metricsNextAt' => now('Asia/Manila')->addDay()])->save();
        $this->assertNull($this->nextTask());

        // "Refresh numbers": no API call for the profile (none is faked), the extension reads it at its next turn
        $res = $this->actingAs($this->admin())->postJson(route('studio-analytics.refresh'), ['days' => 30])->assertOk();
        $this->assertSame(1, $res->json('data.asked'));
        $this->assertStringContainsString('read by the Sharer extension', (string) $res->json('message'));
        $this->assertTrue($read->fresh()->metricsNextAt->lte(now('Asia/Manila')));
        $this->assertSame(['id' => 'pm-t' . $read->id, 'url' => 'https://www.facebook.com/photo/?fbid=1234567890123'], array_intersect_key($this->nextTask(), ['id' => 1, 'url' => 1]));
    }

    public function test_a_post_without_its_own_link_is_looked_for_on_the_profile_by_its_words(): void
    {
        $this->paired();
        $lost = $this->profilePost(60 * 30, null);
        $short = $this->profilePost(60 * 29, null, 'Hi! https://anee.io/x');
        $taken = 'https://www.facebook.com/jtugare/posts/pfbid0later123456789abcdef';
        $this->profilePost(60 * 5, $taken, 'Mamaya na lang po ito', ['metrics' => ['likes' => 1], 'metricsAt' => now('Asia/Manila')->subHour(), 'metricsNote' => 'Read.']);

        // an older extension cannot look for it: it is told to download the new one, and nothing goes
        $this->version = '1.19.0';
        $res = $this->api('/next')->assertOk();
        $this->assertNull($res->json('data.task'));
        $this->assertStringContainsString(StudioGroupShares::FIND_AGENT, (string) $res->json('data.message'));
        $this->assertSame([StudioProfilePostReads::FINDING, StudioProfilePostReads::NO_LINK], [$lost->fresh()->metricsNote, $short->fresh()->metricsNote]);
        $this->assertNull($short->fresh()->metricsNextAt, 'too few words to be found by');
        $d = $this->actingAs($this->admin())->getJson(route('studio-analytics.data', ['days' => 30]))->assertOk()->json('data');
        $this->assertSame([false, StudioProfilePostReads::FINDING], array_values(array_intersect_key(collect($d['rows'])->firstWhere('id', $lost->id), ['has' => 1, 'note' => 1])));

        // 1.20.0: your profile is opened and the post looked for by its words, two screens for each later post
        $this->version = '1.20.0';
        $this->assertSame(['id' => 'pm-t' . $lost->id, 'type' => 'post_metrics', 'url' => 'https://www.facebook.com/me', 'kind' => 'profile',
            'match' => 'Tatlong paraan ng AI sa marketing.', 'who' => false, 'find' => true, 'depth' => 10], $this->nextTask());

        // not found this time: looked for again on its next read day
        $this->report('pm-t' . $lost->id, false, [], ['code' => 'not_found_here', 'message' => 'The post was not found on your profile by its words.'])->assertOk();
        $lost->refresh();
        $this->assertSame($lost->publishedAt->copy()->addDays(3)->format('Y-m-d H:i'), $lost->metricsNextAt->format('Y-m-d H:i'));
        $this->assertStringContainsString('looked for it on your profile by its words and did not find it. It looks again', $lost->metricsNote);

        // found, with a link another post has: the numbers are kept, not the link
        // (it went out at 4 AM: its read days wait for the sharing hours, 8 AM)
        $this->travelTo($lost->publishedAt->copy()->addDays(3)->setTime(10, 0));
        $this->assertTrue($this->nextTask()['find']);
        $this->report('pm-t' . $lost->id, true, ['reactions' => 9, 'comments' => 2, 'shares' => 0, 'permalink' => $taken])->assertOk();
        $lost->refresh();
        $this->assertSame(['ext-1', ['likes' => 9, 'comments' => 2, 'shares' => 0]], [$lost->externalId, $lost->metrics]);

        // found with its own link: kept, and the next read (day 7) opens the post itself
        $this->travelTo($lost->publishedAt->copy()->addDays(7)->setTime(10, 0));
        $this->assertTrue($this->nextTask()['find']);
        $this->report('pm-t' . $lost->id, true, ['reactions' => 12, 'comments' => null, 'shares' => 1, 'permalink' => 'https://www.facebook.com/jtugare/posts/pfbid0found123456789abcdef'])->assertOk();
        $lost->refresh();
        $this->assertSame(['https://www.facebook.com/jtugare/posts/pfbid0found123456789abcdef', 'pfbid0found123456789abcdef', ['likes' => 12, 'comments' => 2, 'shares' => 1]],
            [$lost->externalUrl, $lost->externalId, $lost->metrics]);
        $this->assertNull($lost->metricsNextAt, 'day 7 was the last read');
        // the next day, "Refresh numbers" reads it again by its own link
        $this->travelTo($lost->publishedAt->copy()->addDays(8)->setTime(10, 0));
        $res = $this->actingAs($this->admin())->postJson(route('studio-analytics.refresh'), ['days' => 30])->assertOk();
        $this->assertSame(2, $res->json('data.asked'));
        $task = $this->nextTask();
        $this->assertSame(['pm-t' . $lost->id, 'https://www.facebook.com/jtugare/posts/pfbid0found123456789abcdef', false], [$task['id'], $task['url'], isset($task['find'])]);
    }

    public function test_shares_without_their_own_link_are_looked_for_by_their_words(): void
    {
        $this->paired();
        $page = $this->account('facebook', ['externalId' => 'page-9']);
        $at = now('Asia/Manila')->subDays(2);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media('image')->id, 'caption' => 'Bagong tips',
            'scheduledAt' => $at, 'status' => 'published', 'publishedAt' => $at, 'delete_status' => 'active']);
        $pageUrl = 'https://www.facebook.com/aneeio/posts/pfbid0pagepost123456789ab';
        $t = StudioPostTarget::create(['postId' => $post->id, 'accountId' => $page->id, 'platform' => 'facebook', 'status' => 'published', 'externalId' => '111_9',
            'externalUrl' => $pageUrl, 'publishedAt' => $at, 'delete_status' => 'active']);
        $g = StudioFbGroup::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'Rice Hub', 'url' => 'https://www.facebook.com/groups/700100/',
            'fbGroupId' => '700100', 'status' => 'active', 'membership' => 'member', 'checkedAt' => $at, 'delete_status' => 'active']);
        $group = StudioGroupShare::create(['usersId' => $this->admin()->id, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $post->id, 'targetId' => $t->id,
            'postUrl' => $pageUrl, 'text' => 'Mga ka-farmer, baka makatulong ito sa inyo.', 'status' => 'ready', 'dueAt' => $at, 'delete_status' => 'active']);
        $profile = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $post->id, 'targetId' => $t->id, 'brandId' => $this->brand()->id,
            'postUrl' => $pageUrl, 'caption' => 'Sobrang useful nito para sa mga farmers natin.', 'status' => 'sharing', 'dueAt' => $at, 'delete_status' => 'active']);

        // they went up without their own link: their reads are planned all the same (day 1)
        $this->travelTo($at);
        StudioGroupShares::report(StudioShareSetting::for($this->admin()->id), 'gs-' . $group->id, true, [], ['posted' => true, 'pending' => false, 'permalink' => null]);
        StudioGroupShares::report(StudioShareSetting::for($this->admin()->id), (string) $profile->id, true, [], ['permalink' => null]);
        $this->assertSame([$at->copy()->addDay()->format('Y-m-d H:i'), $at->copy()->addDay()->format('Y-m-d H:i')],
            [$group->fresh()->nextMetricsAt->format('Y-m-d H:i'), $profile->fresh()->nextMetricsAt->format('Y-m-d H:i')]);
        $this->assertTrue(StudioGroupShares::canRead($group->fresh()));
        $group->update(['nextCheckAt' => null]);

        // day 1: the group share is looked for in the group's "your posts" list, by its words
        $this->travelTo($at->copy()->addDay()->addMinutes(5));
        $task = $this->nextTask();
        $this->assertSame(['pm-g' . $group->id, 'https://www.facebook.com/groups/700100/my_posted_content', 'group', 'Mga ka-farmer, baka makatulong ito sa inyo.', true, 4, $pageUrl],
            [$task['id'], $task['url'], $task['kind'], $task['match'], $task['find'], $task['depth'], $task['postUrl']]);
        // the link it saw is the Page post's (not the group post's): the numbers are kept, not the link
        $this->report('pm-g' . $group->id, true, ['reactions' => 5, 'comments' => 1, 'shares' => 0, 'permalink' => 'https://www.facebook.com/groups/700100/posts/pfbid0pagepost123456789ab/'])->assertOk();
        $group->refresh();
        $this->assertSame([null, 5, 1], [$group->permalink, $group->metrics['reactions'], $group->metricsReads]);
        $this->assertSame($at->copy()->addDays(3)->format('Y-m-d H:i'), $group->nextMetricsAt->format('Y-m-d H:i'));

        // the profile share: looked for down the profile, never taking the Page post's link
        $this->travel(10)->minutes();
        $task = $this->nextTask();
        $this->assertSame(['pm-p' . $profile->id, 'https://www.facebook.com/me', 'profile', true, $pageUrl], [$task['id'], $task['url'], $task['kind'], $task['find'], $task['postUrl']]);
        // never a link of the Page's own posts, nor one a Page post has
        $this->assertNull(StudioGroupShares::foundShareLink($profile, 'https://www.facebook.com/aneeio/posts/pfbid0otherpost123456789ab'));
        $this->assertNull(StudioGroupShares::foundShareLink($profile, 'https://www.facebook.com/aneeio/videos/1234567890'));
        // its numbers did not show there, its link did: read on its own page at the next turn
        $this->report('pm-p' . $profile->id, true, ['reactions' => null, 'comments' => null, 'shares' => null, 'permalink' => 'https://www.facebook.com/jtugare/posts/pfbid0share123456789abcdef'])->assertOk();
        $profile->refresh();
        $this->assertSame(['https://www.facebook.com/jtugare/posts/pfbid0share123456789abcdef', 0], [$profile->permalink, (int) $profile->metricsReads]);
        $this->assertTrue($profile->nextMetricsAt->lte(now('Asia/Manila')));
        $this->travel(10)->minutes();
        $task = $this->nextTask();
        $this->assertSame(['pm-p' . $profile->id, 'https://www.facebook.com/jtugare/posts/pfbid0share123456789abcdef', false], [$task['id'], $task['url'], isset($task['find'])]);

        // day 3: the group share is not in its list (looked for again on day 7), and too few words are never looked for
        $this->report('pm-p' . $profile->id, true, ['reactions' => 3, 'comments' => 0, 'shares' => 0])->assertOk();
        $this->travelTo($at->copy()->addDays(3)->addMinutes(5));
        $this->assertSame('pm-g' . $group->id, $this->nextTask()['id']);
        $this->report('pm-g' . $group->id, false, [], ['code' => 'not_found_here', 'message' => 'The post was not found on your posts in the group by its words.'])->assertOk();
        $this->assertSame($at->copy()->addDays(7)->format('Y-m-d H:i'), $group->fresh()->nextMetricsAt->format('Y-m-d H:i'));
        $profile->update(['nextMetricsAt' => null]);
        $group->update(['text' => 'Hi po', 'nextMetricsAt' => now('Asia/Manila')->subMinute()]);
        $this->travel(10)->minutes();
        $this->assertNull($this->nextTask());
        $this->assertNull($group->fresh()->nextMetricsAt);
        $this->assertFalse(StudioGroupShares::askRead($group->fresh()));
    }

    public function test_the_profiles_followers_go_into_page_growth(): void
    {
        (require base_path('database/migrations/2026_12_17_970000_create_fb_friend_finder.php'))->up();
        (require base_path('database/migrations/2026_12_18_200000_fb_friend_finder_batches.php'))->up();
        (require base_path('database/migrations/2026_12_20_500000_fb_friend_finder_influencers_and_friends.php'))->up();
        FbFriends::forget();
        $this->paired();
        $jt = $this->brand('johntugare');
        $one = $this->account('fbprofile', ['brandId' => $jt->id, 'externalId' => 'me', 'accessToken' => null]);
        $two = $this->account('fbprofile', ['externalId' => 'me', 'accessToken' => null]);

        // 06:00: Page growth's read has no count yet (no API for a profile)
        StudioAccountStats::snapshotDue(10);
        $row = StudioAccountStat::where('accountId', $one->id)->first();
        $this->assertSame([null, true], [$row->followers, str_contains((string) $row->note, 'Sharer extension reads them on your profile once a day')]);

        // the extension reads the profile once a day, with the friend finder off too
        $task = $this->nextTask();
        $this->assertSame(['id' => 'fm-' . $this->admin()->id, 'type' => 'friend_self', 'url' => 'https://www.facebook.com/me'], $task);
        $this->report('fm-' . $this->admin()->id, true, ['followers' => 1874, 'friends' => 912, 'name' => 'John', 'url' => 'https://www.facebook.com/jtugare'])->assertOk();
        $this->assertSame(1874, FbfSelfStat::where('usersId', $this->admin()->id)->value('followers'));
        $this->assertSame([1874, 1874], [StudioAccountStat::where('accountId', $one->id)->value('followers'), StudioAccountStat::where('accountId', $two->id)->value('followers')]);
        $this->travel(10)->minutes();
        $this->assertNull($this->nextTask(), 'once a day');

        // Page growth: both companies' cards, the profile counted once in the totals
        $d = $this->actingAs($this->admin())->getJson(route('studio-growth.data', ['days' => 30]))->assertOk()->json('data');
        $cards = collect($d['accounts'])->where('platform', 'fbprofile');
        $this->assertCount(2, $cards);
        $this->assertSame([1874, 1], [$d['totals']['followers'], $d['totals']['accounts']]);
    }

    public function test_a_page_photo_post_gets_its_numbers_without_pages_read_user_content(): void
    {
        StudioSetting::put('app.meta.insights', '1');
        $acc = $this->account('facebook', ['externalId' => 'page-1']);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media('image')->id, 'caption' => 'Photo',
            'scheduledAt' => now('Asia/Manila')->subDay(), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subDay(), 'delete_status' => 'active']);
        $t = StudioPostTarget::create(['postId' => $post->id, 'accountId' => $acc->id, 'platform' => 'facebook', 'status' => 'published', 'externalId' => '111_555',
            'externalUrl' => 'https://www.facebook.com/111_555', 'publishedAt' => now('Asia/Manila')->subDay(), 'delete_status' => 'active']);
        $none = false; // a post nobody reacted to yet
        Http::fake(function (Request $r) use (&$none) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if ($none && str_contains($r->url(), '/insights')) {
                return Http::response(['data' => [['name' => 'post_media_view', 'values' => [['value' => 18]]], ['name' => 'post_reactions_by_type_total', 'values' => [['value' => []]]],
                    ['name' => 'post_activity_by_action_type', 'values' => [['value' => []]]]]]);
            }
            if ($none && ($q['fields'] ?? '') === 'shares') {
                return Http::response(['id' => '111_555']);
            }
            if (str_contains($r->url(), '/111_555/insights')) {
                return str_contains((string) ($q['metric'] ?? ''), 'post_media_view')
                    ? Http::response(['data' => [['name' => 'post_media_view', 'values' => [['value' => 388]]], ['name' => 'post_total_media_view_unique', 'values' => [['value' => 131]]]]])
                    : Http::response(['data' => [['name' => 'post_reactions_by_type_total', 'values' => [['value' => ['like' => 2, 'love' => 4]]]],
                        ['name' => 'post_activity_by_action_type', 'values' => [['value' => ['share' => 1, 'like' => 6, 'comment' => 3]]]]]]);
            }
            if (str_contains($r->url(), '/111_555')) {
                return ($q['fields'] ?? '') === 'shares'
                    ? Http::response(['id' => '111_555', 'shares' => ['count' => 1]])
                    : Http::response(['error' => ['code' => 10, 'message' => "(#10) This endpoint requires the 'pages_read_user_content' permission or the 'Page Public Content Access' feature."]], 400);
            }

            return Http::response([], 404);
        });

        StudioInsights::refreshDue();
        $t->refresh();
        $this->assertSame(['likes' => 6, 'comments' => 3, 'shares' => 1, 'views' => 388, 'reach' => 131], $t->metrics);
        $this->assertStringContainsString('pages_read_user_content', (string) $t->metricsNote);
        $this->assertNotNull($t->metricsNextAt);

        // nobody reacted yet: Facebook's empty breakdown is 0
        $none = true;
        $t->forceFill(['metrics' => null, 'metricsNextAt' => now('Asia/Manila')->subMinute()])->save();
        StudioInsights::refreshDue();
        $this->assertSame(['likes' => 0, 'comments' => 0, 'shares' => 0, 'views' => 18], $t->fresh()->metrics);
    }

    public function test_page_growth_counts_one_profile_connected_for_several_companies_once(): void
    {
        $other = $this->brand('dragonscalegames');
        $fb = $this->account('facebook', ['externalId' => 'fb-page']);
        $li1 = $this->account('linkedin', ['externalId' => 'li-member']);
        $li2 = $this->account('linkedin', ['externalId' => 'li-member', 'brandId' => $other->id]);
        $row = fn ($acc, string $date, int $followers) => StudioAccountStat::create(['usersId' => $this->admin()->id, 'accountId' => $acc->id,
            'brandId' => $acc->brandId, 'platform' => $acc->platform, 'statDate' => $date, 'followers' => $followers,
            'readAt' => Carbon::parse($date . ' 06:10:00', 'Asia/Manila'), 'delete_status' => 'active']);
        $row($fb, '2026-11-20', 1400);
        $row($fb, '2026-11-25', 1520);
        foreach ([$li1, $li2] as $li) {
            $row($li, '2026-11-20', 5100);
            $row($li, '2026-11-25', 5185);
        }

        $d = $this->actingAs($this->admin())->getJson(route('studio-growth.data', ['days' => 30]))->assertOk()->json('data');
        $this->assertCount(3, $d['accounts'], 'each company still has its card');
        $this->assertSame([1520 + 5185, 120 + 85, 2, 2], [$d['totals']['followers'], $d['totals']['gained'], $d['totals']['accounts'], $d['totals']['withNumbers']]);
        $same = collect($d['accounts'])->where('platform', 'linkedin')->pluck('same')->unique()->values()->all();
        $this->assertSame(['linkedin:li-member'], $same);
        $this->actingAs($this->admin())->get(route('studio-growth.index'))->assertOk()->assertSee('g.seen.has(a.same)', false);
    }

    public function test_the_migration_reads_the_old_posts_again(): void
    {
        $readable = $this->profilePost(60 * 24 * 5, 'https://www.facebook.com/jtugare/posts/pfbid0zzzYYY123456789abc', 'Old one',
            ['metrics' => [], 'metricsAt' => now('Asia/Manila')->subHour(), 'metricsNextAt' => now('Asia/Manila')->addDays(2), 'metricsNote' => 'Posted by the Chrome extension: this platform gives Studio no numbers.']);
        $noLink = $this->profilePost(60 * 24 * 5, null, 'No link',
            ['metrics' => [], 'metricsAt' => now('Asia/Manila')->subHour(), 'metricsNextAt' => now('Asia/Manila')->addDays(2), 'metricsNote' => 'Posted by the Chrome extension: this platform gives Studio no numbers.']);
        $toFind = $this->profilePost(60 * 24 * 5, null, 'Words enough to find it by',
            ['metrics' => [], 'metricsAt' => now('Asia/Manila')->subHour(), 'metricsNextAt' => now('Asia/Manila')->addDays(2), 'metricsNote' => 'Posted by the Chrome extension: this platform gives Studio no numbers.']);
        $g = StudioFbGroup::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'G', 'url' => 'https://www.facebook.com/groups/1/',
            'fbGroupId' => '1', 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active']);
        $shared = fn (array $over) => StudioGroupShare::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $g->brandId, 'groupId' => $g->id, 'postId' => $readable->postId,
            'postUrl' => 'https://www.facebook.com/aneeio/posts/1', 'text' => 'Mga ka-farmer, para sa inyo ito.', 'status' => 'published', 'sharedAt' => now('Asia/Manila')->subDays(4), 'publishedAt' => now('Asia/Manila')->subDays(4),
            'delete_status' => 'active'], $over));
        $groupLost = $shared([]);
        $groupLinked = $shared(['permalink' => 'https://www.facebook.com/groups/1/posts/9/']);
        $groupOld = $shared(['sharedAt' => now('Asia/Manila')->subDays(90), 'publishedAt' => now('Asia/Manila')->subDays(90)]);
        $profileLost = StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $readable->postId, 'targetId' => $readable->id, 'brandId' => $this->brand()->id, 'postUrl' => 'https://www.facebook.com/aneeio/posts/1',
            'caption' => 'Sobrang useful nito sa ating lahat.', 'status' => 'shared', 'sharedAt' => now('Asia/Manila')->subDays(3), 'delete_status' => 'active']);
        $counted = $this->profilePost(60 * 24 * 5, 'https://www.facebook.com/jtugare/posts/pfbid0counted123456789abc', 'Counted',
            ['metrics' => ['likes' => 4], 'metricsAt' => now('Asia/Manila')->subHour(), 'metricsNextAt' => now('Asia/Manila')->addDays(2)]);
        $acc = $this->account('facebook', ['externalId' => 'page-2']);
        $page = StudioPostTarget::create(['postId' => $readable->postId, 'accountId' => $acc->id, 'platform' => 'facebook', 'status' => 'published', 'externalId' => '222_333',
            'publishedAt' => now('Asia/Manila')->subDays(5), 'metricsNextAt' => now('Asia/Manila')->addHours(12), 'delete_status' => 'active',
            'metricsNote' => "Facebook did not give the post's numbers (400: (#10) This endpoint requires the 'pages_read_user_content' permission)."]);

        $migration = require base_path('database/migrations/2026_12_30_200000_studio_profile_post_reads.php');
        $migration->up();
        $migration->up(); // twice is the same

        $now = now('Asia/Manila');
        $this->assertTrue($readable->fresh()->metricsNextAt->lte($now));
        $this->assertSame(StudioProfilePostReads::WAITING, $readable->fresh()->metricsNote);
        $this->assertSame([null, StudioProfilePostReads::NO_LINK], [$noLink->fresh()->metricsNextAt, $noLink->fresh()->metricsNote]);
        $this->assertSame(StudioProfilePostReads::FINDING, $toFind->fresh()->metricsNote);
        $this->assertTrue($toFind->fresh()->metricsNextAt->lte($now));
        $this->assertTrue($groupLost->fresh()->nextMetricsAt->lte($now));
        $this->assertTrue($profileLost->fresh()->nextMetricsAt->lte($now));
        $this->assertSame([null, null], [$groupLinked->fresh()->nextMetricsAt, $groupOld->fresh()->nextMetricsAt], 'one with its link, and one older than 60 days, as they were');
        $this->assertTrue($counted->fresh()->metricsNextAt->gt($now), 'one with numbers keeps its next read');
        $this->assertTrue($page->fresh()->metricsNextAt->lte($now));
    }
}
