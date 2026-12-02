<?php

namespace Tests\Feature\Studio;

use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioSetting;
use App\Services\Studio\StudioInsights;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: "can we also get analytics of these posts to see which works and
 * does not?" Each platform's numbers are read back (StudioInsights), shown on
 * Studio > Results and in the scheduler's flow picture.
 */
class StudioInsightsTest extends StudioTestCase
{
    private function live(string $platform, string $externalId, array $post = [], array $target = [], array $account = []): StudioPostTarget
    {
        $acc = $this->account($platform, array_merge(['externalId' => $platform . '-' . uniqid()], $account));
        $p = StudioPost::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media()->id, 'caption' => 'A ' . $platform . ' post',
            'scheduledAt' => now('Asia/Manila')->subHours(30), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subHours(30), 'delete_status' => 'active'], $post));

        return StudioPostTarget::create(array_merge(['postId' => $p->id, 'accountId' => $acc->id, 'platform' => $platform, 'status' => 'published', 'externalId' => $externalId,
            'externalUrl' => 'https://example.test/' . $externalId, 'publishedAt' => $p->publishedAt, 'delete_status' => 'active'], $target));
    }

    public function test_each_platform_gives_its_numbers(): void
    {
        $this->app('tiktok');
        $this->app('x');
        $fbPhoto = $this->live('facebook', '111_222');
        $fbReel = $this->live('facebook', '9001');
        $ig = $this->live('instagram', '1788');
        $yt = $this->live('youtube', 'yt-77');
        $tt = $this->live('tiktok', '7311', [], [], ['scopes' => 'user.info.basic,video.publish,video.upload,video.list', 'tokenExpiresAt' => now('Asia/Manila')->addDay()]);
        $ttNoScope = $this->live('tiktok', '7312', [], [], ['scopes' => 'user.info.basic,video.publish,video.upload']);
        $x = $this->live('x', '1855', [], [], ['tokenExpiresAt' => now('Asia/Manila')->addDay()]);
        Http::fake([
            'graph.facebook.com/*/111_222*' => Http::response(['shares' => ['count' => 4], 'reactions' => ['data' => [], 'summary' => ['total_count' => 31]], 'comments' => ['data' => [], 'summary' => ['total_count' => 6]], 'id' => '111_222']),
            'graph.facebook.com/*/9001*' => Http::response(['likes' => ['data' => [], 'summary' => ['total_count' => 12]], 'comments' => ['data' => [], 'summary' => ['total_count' => 2]], 'id' => '9001']),
            'graph.facebook.com/*/1788*' => Http::response(['like_count' => 50, 'comments_count' => 7, 'shares_count' => 3, 'saved_count' => 9, 'total_views_count' => 1200, 'media_product_type' => 'REELS', 'id' => '1788']),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [['id' => 'yt-77', 'statistics' => ['viewCount' => '880', 'likeCount' => '40', 'commentCount' => '5']]]]),
            'open.tiktokapis.com/v2/video/query/*' => Http::response(['data' => ['videos' => [['id' => '7311', 'view_count' => 2300, 'like_count' => 210, 'comment_count' => 14, 'share_count' => 8]]], 'error' => ['code' => 'ok']]),
            'api.x.com/2/tweets*' => Http::response(['data' => [['id' => '1855', 'text' => 'hi', 'public_metrics' => ['impression_count' => 640, 'like_count' => 11, 'reply_count' => 2, 'repost_count' => 3, 'quote_count' => 1, 'bookmark_count' => 4]]]]),
        ]);

        $this->assertSame(7, StudioInsights::refreshDue(20));

        $m = fn (StudioPostTarget $t) => $t->fresh()->metrics;
        $this->assertSame(['likes' => 31, 'comments' => 6, 'shares' => 4], $m($fbPhoto));
        $this->assertStringContainsString('Read views and reach', $fbPhoto->fresh()->metricsNote);
        $this->assertSame(['likes' => 12, 'comments' => 2], $m($fbReel));
        $this->assertSame(['likes' => 50, 'comments' => 7, 'shares' => 3, 'saves' => 9, 'views' => 1200], $m($ig));
        $this->assertSame(['views' => 880, 'likes' => 40, 'comments' => 5], $m($yt));
        $this->assertSame(['views' => 2300, 'likes' => 210, 'comments' => 14, 'shares' => 8], $m($tt));
        $this->assertSame([], (array) $m($ttNoScope));
        $this->assertStringContainsString('video.list', $ttNoScope->fresh()->metricsNote);
        $this->assertSame(['views' => 640, 'likes' => 11, 'comments' => 2, 'shares' => 4, 'saves' => 4], $m($x));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com') && str_contains(urldecode($r->url()), 'reactions.summary(total_count).limit(0)'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'video/query') && $r['filters']['video_ids'] === ['7311']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.x.com/2/tweets') && str_contains(urldecode($r->url()), 'tweet.fields=public_metrics'));

        // read again in a few hours while new; X (paid reads) only in two days
        $this->assertTrue($yt->fresh()->metricsNextAt->between(now('Asia/Manila')->addHours(11), now('Asia/Manila')->addHours(13)));
        $this->assertTrue($x->fresh()->metricsNextAt->gte(now('Asia/Manila')->addHours(47)));
        $this->assertSame(0, StudioInsights::refreshDue(20), 'nothing is due again yet');
    }

    public function test_with_insights_on_meta_also_gives_views_and_reach(): void
    {
        StudioSetting::put('app.meta.insights', '1');
        $this->app('meta');
        $this->assertStringContainsString('business_management,read_insights,instagram_manage_insights', urldecode((new \App\Services\Studio\Platforms\MetaPlatform())->authorizeUrl('s', 'https://x.test/cb')));
        $post = $this->live('facebook', '111_333');
        $ig = $this->live('instagram', '1799');
        Http::fake([
            'graph.facebook.com/*/111_333/insights*' => Http::response(['data' => [['name' => 'post_media_view', 'period' => 'lifetime', 'values' => [['value' => 4100]]], ['name' => 'post_total_media_view_unique', 'period' => 'lifetime', 'values' => [['value' => 2900]]]]]),
            'graph.facebook.com/*/111_333*' => Http::response(['reactions' => ['summary' => ['total_count' => 80]], 'comments' => ['summary' => ['total_count' => 9]]]),
            'graph.facebook.com/*/1799/insights*' => Http::response(['data' => [['name' => 'reach', 'values' => [['value' => 700]]], ['name' => 'views', 'values' => [['value' => 950]]]]]),
            'graph.facebook.com/*/1799*' => Http::response(['like_count' => 20, 'comments_count' => 1]),
        ]);
        StudioInsights::refreshDue();
        $this->assertSame(['likes' => 80, 'comments' => 9, 'shares' => 0, 'views' => 4100, 'reach' => 2900], $post->fresh()->metrics);
        $this->assertNull($post->fresh()->metricsNote);
        $this->assertSame(['likes' => 20, 'comments' => 1, 'views' => 950, 'reach' => 700], $ig->fresh()->metrics);
    }

    public function test_results_page_ranks_posts_against_their_own_platform(): void
    {
        $mk = function (string $platform, string $id, array $metrics, string $caption, int $hoursAgo = 48) {
            $t = $this->live($platform, $id, ['caption' => $caption, 'publishedAt' => now('Asia/Manila')->subHours($hoursAgo)], ['publishedAt' => now('Asia/Manila')->subHours($hoursAgo)]);
            $t->forceFill(['metrics' => $metrics, 'metricsAt' => now('Asia/Manila'), 'metricsNextAt' => now('Asia/Manila')->addDay()])->save();

            return $t;
        };
        // YouTube gets many more views; each post is judged within its platform
        $mk('youtube', 'y1', ['views' => 10000, 'likes' => 100, 'comments' => 0], 'Long tutorial');
        $mk('youtube', 'y2', ['views' => 10000, 'likes' => 500, 'comments' => 100], 'Who wins? Comment below?');
        $mk('instagram', 'i1', ['views' => 500, 'likes' => 100, 'comments' => 25], 'Behind the scenes?');
        $mk('instagram', 'i2', ['views' => 500, 'likes' => 5, 'comments' => 0], 'Promo');

        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $this->actingAs($this->admin())->get(route('studio-analytics.index'))->assertOk()->assertSee('What works')->assertSee('Ask AI what\'s working', false);
        $d = $this->actingAs($this->admin())->getJson(route('studio-analytics.data', ['days' => 30]))->assertOk()->json('data');
        $this->assertSame([4, 21000, 830], [$d['totals']['posts'], $d['totals']['views'], $d['totals']['engagements']]);
        $this->assertSame('YouTube', $d['totals']['bestPlatform']);
        $this->assertSame(['Behind the scenes?', 'Who wins? Comment below?'], array_slice(array_column($d['best'], 'caption'), 0, 2));
        $this->assertSame('Promo', $d['worst'][0]['caption']);
        $this->assertSame('Captions with a question', collect($d['patterns'])->firstWhere('title', 'Asking a question')['best']);
        $this->actingAs($this->admin())->getJson(route('studio-analytics.data', ['days' => 30, 'platform' => 'instagram']))->assertOk()->assertJsonPath('data.totals.live', 2);

        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => "- Questions in captions get more comments.\n- Try more behind-the-scenes Reels."]], 'stop_reason' => 'end_turn'])]);
        $this->actingAs($this->admin())->postJson(route('studio-analytics.ai'), ['days' => 30])->assertOk()->assertJsonPath('data.text', "- Questions in captions get more comments.\n- Try more behind-the-scenes Reels.");
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], 'Best posts:') && str_contains((string) $r['system'], 'From the numbers given ONLY'));
    }

    public function test_the_scheduler_flow_shows_each_post_its_platforms_numbers_and_share(): void
    {
        $t = $this->live('facebook', '111_444', [], ['metrics' => ['views' => 300, 'likes' => 12, 'comments' => 3], 'metricsAt' => now('Asia/Manila')]);
        $failed = $this->live('instagram', '', ['status' => 'failed'], ['status' => 'failed', 'externalId' => null, 'lastError' => 'Instagram takes JPEG photos only.']);
        StudioProfileShare::create(['usersId' => $this->admin()->id, 'postId' => $t->postId, 'targetId' => $t->id, 'brandId' => $this->brand()->id, 'postUrl' => $t->externalUrl,
            'caption' => 'Proud of this!', 'status' => 'review', 'dueAt' => now('Asia/Manila')->addHour(), 'delete_status' => 'active']);

        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()->assertSee('Post flow')->assertSee('sfCols', false);
        $d = $this->actingAs($this->admin())->getJson(route('studio-scheduler.flow', ['days' => 7]))->assertOk()->json('data');
        $row = collect($d['posts'])->firstWhere('id', $t->postId);
        $this->assertSame(['facebook', 'published', 300, 15], [$row['targets'][0]['platform'], $row['targets'][0]['status'], $row['targets'][0]['metrics']['views'], $row['targets'][0]['metrics']['engagements']]);
        $this->assertSame(['review', 'Proud of this!'], [$row['share']['status'], $row['share']['caption']]);
        $this->assertSame('Instagram takes JPEG photos only.', collect($d['posts'])->firstWhere('id', $failed->postId)['targets'][0]['error']);
        $this->assertSame([true, false], [$d['share']['installed'], $d['share']['paired']]);
    }
}
