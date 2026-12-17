<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccountStat;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\StudioAccountStats;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-09: "i also want you to create a feature where i can see the history
 * of performance of each page, its engagement, likes, followers". Studio >
 * Page growth: each connected account's numbers, read once a day
 * (StudioAccountStats), shown over time.
 */
class StudioAccountStatsTest extends StudioTestCase
{
    private function fakePlatforms(int $fbFollowers = 1520): void
    {
        Http::fake([
            'graph.facebook.com/*/fb-page/insights*' => Http::response(['data' => [
                ['name' => 'page_media_view', 'period' => 'day', 'values' => [['value' => 4100, 'end_time' => '2026-11-25T08:00:00+0000']]],
                ['name' => 'page_total_media_view_unique', 'period' => 'day', 'values' => [['value' => 2300, 'end_time' => '2026-11-25T08:00:00+0000']]],
                ['name' => 'page_post_engagements', 'period' => 'day', 'values' => [['value' => 180, 'end_time' => '2026-11-25T08:00:00+0000']]],
            ]]),
            'graph.facebook.com/*/fb-page*' => Http::response(['followers_count' => $fbFollowers, 'fan_count' => 1400, 'id' => 'fb-page']),
            'graph.facebook.com/*/ig-user/insights*' => Http::response(['data' => [
                ['name' => 'views', 'period' => 'day', 'total_value' => ['value' => 900]],
                ['name' => 'reach', 'period' => 'day', 'total_value' => ['value' => 610]],
                ['name' => 'total_interactions', 'period' => 'day', 'total_value' => ['value' => 75]],
            ]]),
            'graph.facebook.com/*/ig-user*' => Http::response(['followers_count' => 830, 'follows_count' => 120, 'media_count' => 64, 'id' => 'ig-user']),
            'www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['id' => 'yt-chan', 'statistics' => ['subscriberCount' => '2100', 'viewCount' => '98000', 'videoCount' => '41', 'hiddenSubscriberCount' => false]]]]),
            'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['follower_count' => 5100, 'following_count' => 12, 'likes_count' => 40200, 'video_count' => 88]], 'error' => ['code' => 'ok']]),
            'api.x.com/2/users/*' => Http::response(['data' => ['id' => '4455', 'public_metrics' => ['followers_count' => 310, 'following_count' => 90, 'tweet_count' => 1200, 'like_count' => 50]]]),
        ]);
    }

    private function accounts(): array
    {
        $this->app('tiktok');
        $this->app('x');
        $later = ['tokenExpiresAt' => now('Asia/Manila')->addDay()];

        return [
            'facebook' => $this->account('facebook', ['externalId' => 'fb-page', 'name' => 'anee.io']),
            'instagram' => $this->account('instagram', ['externalId' => 'ig-user', 'name' => 'anee.io IG']),
            'youtube' => $this->account('youtube', ['externalId' => 'yt-chan'] + $later),
            'tiktok' => $this->account('tiktok', ['externalId' => 'tt-open', 'scopes' => 'user.info.basic,user.info.stats,video.publish'] + $later),
            'linkedin' => $this->account('linkedin', ['externalId' => 'li-member']),
        ];
    }

    public function test_each_platform_gives_its_page_numbers_once_a_day(): void
    {
        StudioSetting::put('app.meta.insights', '1');
        $a = $this->accounts();
        $this->fakePlatforms();

        $this->travelTo(Carbon::parse('2026-11-25 05:30:00', 'Asia/Manila'));
        $this->assertSame(0, StudioAccountStats::snapshotDue(10), 'not before 6 AM');
        $this->travelTo(Carbon::parse('2026-11-25 06:05:00', 'Asia/Manila'));
        $this->assertSame(5, StudioAccountStats::snapshotDue(10));
        $this->assertSame(0, StudioAccountStats::snapshotDue(10), 'once a day');

        $row = fn (string $p) => StudioAccountStat::where('accountId', $a[$p]->id)->whereDate('statDate', '2026-11-25')->first();
        $fb = $row('facebook');
        $this->assertSame([1520, 1400, '2026-11-24', 4100, 2300, 180, null], [$fb->followers, $fb->pageLikes, $fb->insightsDate->toDateString(), $fb->dayViews, $fb->dayReach, $fb->dayEngagements, $fb->note]);
        $ig = $row('instagram');
        $this->assertSame([830, 120, 64, 900, 610, 75], [$ig->followers, $ig->following, $ig->posts, $ig->dayViews, $ig->dayReach, $ig->dayEngagements]);
        $yt = $row('youtube');
        $this->assertSame([2100, 98000, 41], [$yt->followers, $yt->totalViews, $yt->posts]);
        $tt = $row('tiktok');
        $this->assertSame([5100, 40200, 88], [$tt->followers, $tt->pageLikes, $tt->posts]);
        $li = $row('linkedin');
        $this->assertFalse($li->hasNumbers());
        // LinkedIn's API gives a personal profile no follower count: the LinkedIn module's extension reads it
        // (tests/Feature/Linkedin/LinkedinMyStatsTest). Without that module here, Page growth says so.
        $this->assertStringContainsString('The LinkedIn module is not set up here', $li->note);

        // Yesterday as a full Manila day, and Instagram's totals for it.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fb-page/insights') && $r['period'] === 'day'
            && (int) $r['since'] === Carbon::parse('2026-11-24 00:00:00', 'Asia/Manila')->getTimestamp() && (int) $r['until'] === Carbon::parse('2026-11-25 00:00:00', 'Asia/Manila')->getTimestamp());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'ig-user/insights') && $r['metric_type'] === 'total_value');

        // The next day, a new row.
        $this->travelTo(Carbon::parse('2026-11-26 07:00:00', 'Asia/Manila'));
        $this->assertSame(5, StudioAccountStats::snapshotDue(10));
        $this->assertSame(10, StudioAccountStat::count());
    }

    public function test_without_the_permissions_it_says_what_is_missing(): void
    {
        $this->app('tiktok');
        $fb = $this->account('facebook', ['externalId' => 'fb-page']);
        $tt = $this->account('tiktok', ['externalId' => 'tt-open', 'scopes' => 'user.info.basic,video.publish', 'tokenExpiresAt' => now('Asia/Manila')->addDay()]);
        $this->fakePlatforms();

        StudioAccountStats::snapshot($fb);
        StudioAccountStats::snapshot($tt);
        $f = StudioAccountStat::where('accountId', $fb->id)->first();
        $this->assertSame([1520, 1400, null], [$f->followers, $f->pageLikes, $f->dayViews]);
        $this->assertStringContainsString('Read views and reach', $f->note);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/insights'));
        $t = StudioAccountStat::where('accountId', $tt->id)->first();
        $this->assertFalse($t->hasNumbers());
        $this->assertStringContainsString('user.info.stats', $t->note);
        $this->assertSame(0, StudioAccountStats::snapshotDue(10), 'a platform that gives nothing is not asked again today');
    }

    public function test_one_metric_meta_does_not_know_does_not_lose_the_others(): void
    {
        StudioSetting::put('app.meta.insights', '1');
        $fb = $this->account('facebook', ['externalId' => 'fb-page']);
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'fb-page/insights')) {
                $metric = (string) $r['metric'];
                if (str_contains($metric, 'page_post_engagements')) {
                    return Http::response(['error' => ['message' => '(#100) The value must be a valid insights metric', 'code' => 100]], 400);
                }

                return Http::response(['data' => [['name' => $metric, 'period' => 'day', 'values' => [['value' => $metric === 'page_media_view' ? 700 : 500]]]]]);
            }

            return Http::response(['followers_count' => 99, 'fan_count' => 80]);
        });
        StudioAccountStats::snapshot($fb);
        $row = StudioAccountStat::first();
        $this->assertSame([99, 700, 500, null, null], [$row->followers, $row->dayViews, $row->dayReach, $row->dayEngagements, $row->note]);
    }

    public function test_a_failed_read_is_tried_again_later_and_keeps_numbers_already_read(): void
    {
        $fb = $this->account('facebook', ['externalId' => 'fb-page']);
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Please retry', 'code' => 2]], 500)
            ->push(['followers_count' => 1500, 'fan_count' => 1400])
            ->push(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400)]);
        $this->travelTo(Carbon::parse('2026-11-25 08:00:00', 'Asia/Manila'));

        $this->assertSame(1, StudioAccountStats::snapshotDue());
        $row = StudioAccountStat::first();
        $this->assertSame([1, null], [$row->attempts, $row->followers]);
        $this->assertStringContainsString('Please retry', $row->note);
        $this->assertSame(0, StudioAccountStats::snapshotDue(), 'waits half an hour');
        $this->travel(31)->minutes();
        $this->assertSame(1, StudioAccountStats::snapshotDue());
        $this->assertSame([1500, 0], [$row->fresh()->followers, $row->fresh()->attempts]);

        // "Read now" that fails keeps the day's numbers and says why.
        $this->actingAs($this->admin())->postJson(route('studio-growth.refresh'))->assertOk();
        $this->assertSame(1500, $row->fresh()->followers);
        $this->assertStringContainsString('Reconnect the account', $row->fresh()->note);
    }

    public function test_the_page_shows_each_accounts_history_and_how_much_it_grew(): void
    {
        $a = $this->accounts();
        $make = fn (string $p, string $date, array $v) => StudioAccountStat::create(array_merge(['usersId' => $this->admin()->id, 'accountId' => $a[$p]->id,
            'brandId' => $a[$p]->brandId, 'platform' => $p, 'statDate' => $date, 'readAt' => Carbon::parse($date . ' 06:10:00', 'Asia/Manila'), 'delete_status' => 'active'], $v));
        $make('facebook', '2026-10-20', ['followers' => 1000, 'pageLikes' => 950]); // before the 30 days: the change counts from it
        $make('facebook', '2026-11-20', ['followers' => 1400, 'pageLikes' => 1300, 'insightsDate' => '2026-11-19', 'dayViews' => 3000, 'dayEngagements' => 120]);
        $make('facebook', '2026-11-25', ['followers' => 1520, 'pageLikes' => 1400, 'insightsDate' => '2026-11-24', 'dayViews' => 4100, 'dayEngagements' => 180]);
        $make('youtube', '2026-11-24', ['followers' => 2000, 'totalViews' => 90000]);
        $make('youtube', '2026-11-25', ['followers' => 2100, 'totalViews' => 98000]);
        $make('linkedin', '2026-11-25', ['note' => 'LinkedIn gives apps no follower count for a personal profile.']);
        // a Studio post that went out on the Page
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media()->id, 'caption' => 'Hi',
            'scheduledAt' => '2026-11-24 09:00:00', 'status' => 'published', 'publishedAt' => '2026-11-24 09:00:00', 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $post->id, 'accountId' => $a['facebook']->id, 'platform' => 'facebook', 'status' => 'published', 'externalId' => '1_2',
            'publishedAt' => '2026-11-24 09:00:00', 'delete_status' => 'active']);

        $this->actingAs($this->admin())->get(route('studio-growth.index'))->assertOk()->assertSee('Followers over time')->assertSee('Read now');
        $d = $this->actingAs($this->admin())->getJson(route('studio-growth.data', ['days' => 30]))->assertOk()->json('data');
        $this->assertCount(30, $d['dates']);
        $this->assertSame('2026-11-25', end($d['dates']));
        $fb = collect($d['accounts'])->firstWhere('platform', 'facebook');
        $this->assertSame([1520, 520, 52, 450, 'Oct 20, 2026'], [$fb['latest']['followers'], $fb['gained'], $fb['gainedPct'], $fb['likesGained'], $fb['since']]);
        $this->assertSame(['views' => 7100, 'reach' => null, 'engagements' => 300, 'studioPosts' => 1], $fb['sums']);
        $day = collect($fb['days'])->firstWhere('date', '2026-11-24');
        $this->assertSame([null, 4100, 180, 1], [$day['followers'], $day['views'], $day['engagements'], $day['studioPosts']], 'the day numbers sit on the day they are for');
        $yt = collect($d['accounts'])->firstWhere('platform', 'youtube');
        $this->assertSame([2100, 100], [$yt['latest']['followers'], $yt['gained']]);
        $this->assertSame([3620, 620, 7100], [$d['totals']['followers'], $d['totals']['gained'], $d['totals']['views']]);
        $li = collect($d['accounts'])->firstWhere('platform', 'linkedin');
        $this->assertNull($li['latest']['followers']);
        $this->assertStringContainsString('personal profile', $li['note']);

        // One company only.
        $other = \App\Models\StudioBrand::where('id', '!=', $this->brand()->id)->first();
        $a['youtube']->update(['brandId' => $other->id]);
        $d = $this->actingAs($this->admin())->getJson(route('studio-growth.data', ['days' => 30, 'brand' => $this->brand()->id]))->assertOk()->json('data');
        $this->assertNotContains('youtube', collect($d['accounts'])->pluck('platform')->all());
    }

    /**
     * 2026-12-17: "an option to specify the date filter, and to multi level filter like what company and what
     * social media, or social media type only": a from-to period and filters that narrow one another.
     */
    public function test_the_filters_narrow_the_period_the_companies_the_social_media_and_the_pages(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00', 'Asia/Manila'));
        $jt = $this->brand('johntugare');
        $fb = $this->account('facebook', ['externalId' => 'fb-page', 'name' => 'anee.io']);
        $yt = $this->account('youtube', ['externalId' => 'yt-chan', 'name' => 'anee.io YT']);
        $li = $this->account('linkedin', ['externalId' => 'li-member', 'name' => 'John on LinkedIn']);
        $ig = $this->account('instagram', ['externalId' => 'ig-jt', 'name' => 'John on IG', 'brandId' => $jt->id]);
        $row = fn ($acc, string $date, int $followers) => StudioAccountStat::create(['usersId' => $this->admin()->id, 'accountId' => $acc->id,
            'brandId' => $acc->brandId, 'platform' => $acc->platform, 'statDate' => $date, 'followers' => $followers,
            'readAt' => Carbon::parse($date . ' 06:10:00', 'Asia/Manila'), 'delete_status' => 'active']);
        $row($fb, '2026-11-10', 1000);
        $row($fb, '2026-11-20', 1400);
        $row($fb, '2026-11-25', 1520);
        $row($ig, '2026-11-20', 800);
        $row($ig, '2026-11-25', 830);
        $row($yt, '2026-11-25', 2100);
        $get = fn (array $q) => $this->actingAs($this->admin())->getJson(route('studio-growth.data', $q))->assertOk()->json('data');
        $platforms = fn (array $d) => collect($d['accounts'])->pluck('platform')->sort()->values()->all();

        // a from-to period: nothing after its last day counts
        $d = $get(['from' => '2026-11-01', 'to' => '2026-11-20']);
        $this->assertSame([20, '2026-11-01', '2026-11-20'], [$d['days'], $d['from'], $d['to']]);
        $this->assertCount(20, $d['dates']);
        $this->assertSame(1400, collect($d['accounts'])->firstWhere('platform', 'facebook')['latest']['followers']);
        $this->assertSame(7, $get(['days' => 7])['days']);
        // a "to" after today stops at today; a period over two years is cut; a "from" after the "to" falls back to 30 days
        $this->assertSame('2026-11-25', $get(['from' => '2026-11-01', 'to' => '2027-01-01'])['to']);
        $this->assertSame(730, $get(['from' => '2023-01-01', 'to' => '2026-11-25'])['days']);
        $this->assertSame(30, $get(['from' => '2026-11-24', 'to' => '2026-11-02'])['days']);

        // social media only (Facebook), and two of them
        $this->assertSame(['facebook'], $platforms($get(['networks' => 'facebook'])));
        $this->assertSame(['facebook', 'youtube'], $platforms($get(['networks' => 'facebook,youtube'])));
        // a company: its pages only, and only its pages to pick from
        $d = $get(['brands' => (string) $jt->id]);
        $this->assertSame(['instagram'], $platforms($d));
        $this->assertSame([$ig->id], collect($d['options']['accounts'])->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$this->brand()->id, $jt->id], collect($d['options']['brands'])->pluck('id')->all());
        // the kind of account: personal profiles are John's own and the LinkedIn profile
        $this->assertSame(['instagram', 'linkedin'], $platforms($get(['kinds' => 'profile'])));
        $this->assertSame(['facebook', 'youtube'], $platforms($get(['kinds' => 'page', 'networks' => 'facebook,youtube,linkedin'])));
        // single pages; a page outside the chosen company drops out
        $d = $get(['accounts' => $fb->id . ',' . $yt->id]);
        $this->assertSame(['facebook', 'youtube'], $platforms($d));
        $this->assertCount(4, $d['options']['accounts'], 'every page stays there to pick');
        $d = $get(['brands' => (string) $jt->id, 'accounts' => (string) $fb->id]);
        $this->assertSame([], $d['accounts']);
        $this->assertSame([], $d['filters']['accounts']);
        // the totals follow the filters
        $this->assertSame(1520 + 2100, $get(['networks' => 'facebook,youtube'])['totals']['followers']);
        // the page has the controls
        $this->actingAs($this->admin())->get(route('studio-growth.index'))->assertOk()
            ->assertSee('pgDates', false)->assertSee('pgNetworks', false)->assertSee('Per company')->assertSee('Per social media')->assertSee('Personal profiles');
    }

    /** 2026-12-09: "we can remove X or twitter on all": an X account left connected is never read. */
    public function test_x_is_turned_off_so_it_is_never_read(): void
    {
        $this->app('x');
        $x = $this->account('x', ['externalId' => '4455', 'tokenExpiresAt' => now('Asia/Manila')->addDay()]);
        $this->fakePlatforms();
        $this->travelTo(Carbon::parse('2026-11-25 07:00:00', 'Asia/Manila'));

        $this->assertSame(0, StudioAccountStats::snapshotDue(10));
        $this->actingAs($this->admin())->postJson(route('studio-growth.refresh'))->assertOk()->assertJsonPath('data.read', 0);
        Http::assertNothingSent();
        $this->assertSame(0, StudioAccountStat::where('accountId', $x->id)->count());
        $this->actingAs($this->admin())->getJson(route('studio-growth.data', ['days' => 30]))->assertOk()->assertJsonPath('data.accounts', []);
    }
}
