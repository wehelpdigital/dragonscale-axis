<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostPillar;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioProject;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioBestTime;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioMediaUses;
use App\Services\Studio\StudioProfileShares;
use Carbon\Carbon;

/**
 * 2026-12-14, the user: "i can't create a post with just text, or multiple
 * images"; "do not lock per company ... first step is to select which
 * platforms ... then where it will be shared ... finalize the images first for
 * each platform"; "have an option that the system or ai will select when to
 * post it". The Scheduler's composer (studio-scheduler.js) saves one post per
 * company, all with one groupKey; words only, several photos, each platform's
 * own finished files, the Facebook sharing choices and the AI's best times.
 *
 * The clock stands at Wednesday 2026-11-25 10:00 (Philippine time).
 */
class StudioComposerTest extends StudioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StudioBestTime::$explore = 0.0;
    }

    protected function tearDown(): void
    {
        StudioBestTime::$explore = 0.15;
        parent::tearDown();
    }

    private function photo(array $over = []): StudioMedia
    {
        return $this->media('image', 900, array_merge(['width' => 1080, 'height' => 1350], $over));
    }

    private function save(array $body)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => 'Bagong tips para sa farm mo!', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00',
        ], $body));
    }

    public function test_a_post_can_be_words_only(): void
    {
        $fb = $this->account('facebook');
        $li = $this->account('linkedin');
        $ig = $this->account('instagram');

        $res = $this->save(['mediaIds' => [], 'targets' => [['accountId' => $fb->id], ['accountId' => $li->id]]])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertNull($post->mediaId);
        $this->assertNull($post->mediaIds);
        $this->assertSame([], $post->mediaIdList());
        $this->assertSame('scheduled', $post->status);
        $this->assertSame(36, strlen((string) $post->groupKey));
        $this->assertSame([[], []], $post->targets->map(fn ($t) => $t->mediaIdList())->all());
        $this->assertSame('2026-11-26 19:00', $post->targets->first()->scheduledAt->format('Y-m-d H:i'));

        // Instagram takes no post without a photo or video; words-only needs words
        $this->save(['mediaIds' => [], 'targets' => [['accountId' => $ig->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Instagram (anee.io: Instagram Account) needs a photo or video: it does not take a post with words only.');
        $this->save(['mediaIds' => [], 'caption' => '  ', 'targets' => [['accountId' => $fb->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Facebook Page (anee.io: Facebook Account): a post with no photo or video needs words. Write the caption.');
    }

    public function test_several_photos_go_as_one_post_in_their_order(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $pin = $this->account('pinterest', ['meta' => ['boardId' => 'b1']]);
        $yt = $this->account('youtube');
        [$a, $b, $c] = [$this->photo(), $this->photo(), $this->photo()];

        $res = $this->save(['mediaIds' => [$c->id, $a->id, $b->id], 'targets' => [['accountId' => $fb->id], ['accountId' => $ig->id]]])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame($c->id, $post->mediaId, 'the first file stays in mediaId for older code');
        $this->assertSame([$c->id, $a->id, $b->id], $post->mediaIdList());
        $this->assertSame([$c->id, $a->id, $b->id], $post->targets->firstWhere('platform', 'instagram')->mediaIdList());

        $six = collect(range(1, 6))->map(fn () => $this->photo()->id)->all();
        $this->save(['mediaIds' => $six, 'targets' => [['accountId' => $pin->id, 'options' => ['title' => 'Tips']]]])->assertStatus(422)
            ->assertJsonPath('message', 'Pinterest (anee.io: Pinterest Account) takes up to 5 photos in one post; this one has 6.');
        $this->save(['mediaIds' => [$a->id], 'targets' => [['accountId' => $yt->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'YouTube (anee.io: Youtube Account) does not take photos from the Studio.');
        $this->save(['mediaIds' => [$a->id, $this->media('video')->id], 'targets' => [['accountId' => $fb->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Facebook Page (anee.io: Facebook Account) takes photos or one video in a post, not both together. Pick what goes to it in step 4 (Finish for each).');
        $other = $this->media('image', 900, ['usersId' => $this->admin('other@example.test')->id]);
        $this->save(['mediaIds' => [$other->id], 'targets' => [['accountId' => $fb->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Pick finished videos or photos from your library (one of them is not ready or was deleted).');
    }

    /**
     * 2026-12-24: photos and videos together: Instagram and the Facebook profile take them all in one post;
     * every other platform needs its own pick (step 4): photos only, or one video.
     */
    public function test_photos_and_videos_together_go_where_they_can_and_each_other_platform_gets_its_own_pick(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $yt = $this->account('youtube');
        [$a, $b] = [$this->photo(), $this->photo()];
        $clip = $this->media('video', 900, ['durationMs' => 20000]);
        $all = [$a->id, $clip->id, $b->id];

        $this->save(['mediaIds' => $all, 'targets' => [['accountId' => $ig->id], ['accountId' => $yt->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'YouTube (anee.io: Youtube Account) takes one video per post, not photos. Pick what goes to it in step 4 (Finish for each).');
        $long = $this->media('video', 900, ['durationMs' => 75000]);
        $this->save(['mediaIds' => [$a->id, $long->id], 'targets' => [['accountId' => $ig->id]]])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Instagram (anee.io: Instagram Account) takes videos up to 01:00 in a post with several files'));

        $res = $this->save(['mediaIds' => $all, 'targets' => [
            ['accountId' => $ig->id],
            ['accountId' => $fb->id, 'mediaIds' => [$a->id, $b->id]],
            ['accountId' => $yt->id, 'mediaIds' => [$clip->id]],
        ]])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame($all, $post->mediaIdList());
        $this->assertSame($all, $post->targets->firstWhere('platform', 'instagram')->mediaIdList());
        $this->assertNull($post->targets->firstWhere('platform', 'instagram')->mediaIds);
        $this->assertSame([$a->id, $b->id], $post->targets->firstWhere('platform', 'facebook')->mediaIdList());
        $this->assertSame([$clip->id], $post->targets->firstWhere('platform', 'youtube')->mediaIdList());
    }

    public function test_each_platform_can_carry_its_own_finished_photos(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $wide = $this->media('image', 900, ['mime' => 'image/png', 'width' => 1920, 'height' => 1080]);
        $square = $this->photo(['height' => 1080]);

        // the PNG goes to Facebook as it is; Instagram gets the photo finished for it (a square JPEG)
        $this->save(['mediaIds' => [$wide->id], 'targets' => [['accountId' => $ig->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Instagram (anee.io: Instagram Account) takes JPEG photos only. Finish the photos for Instagram (step 4), or export the frame as JPG.');
        $res = $this->save(['mediaIds' => [$wide->id], 'targets' => [['accountId' => $fb->id], ['accountId' => $ig->id, 'mediaIds' => [$square->id]]]])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame([$wide->id], $post->targets->firstWhere('platform', 'facebook')->mediaIdList());
        $this->assertSame([$square->id], $post->targets->firstWhere('platform', 'instagram')->mediaIdList());
        $this->assertNull($post->targets->firstWhere('platform', 'facebook')->mediaIds);

        // the post's window and the composer get each platform's own files back
        $detail = $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $post->id]))->assertOk()->json('data');
        $this->assertSame([$wide->id], $detail['postMediaIds']);
        $this->assertSame([$square->id], collect($detail['targets'])->firstWhere('platform', 'instagram')['mediaIds']);

        // every file of the post counts as used: none can be deleted while it waits
        $uses = StudioMediaUses::forUser($this->admin()->id);
        $this->assertSame('scheduled', $uses[$wide->id][0]['type']);
        $this->assertSame('scheduled', $uses[$square->id][0]['type']);
        $this->assertTrue($uses[$square->id][0]['blocks']);
    }

    public function test_accounts_of_several_companies_make_one_post_each_made_together(): void
    {
        $anee = $this->brand();
        $dsg = $this->brand('dragonscalegames');
        $jt = $this->brand('johntugare');
        $fbA = $this->account('facebook');
        $fbD = $this->account('facebook', ['brandId' => $dsg->id, 'externalId' => 'fb-dsg']);
        $prof = $this->account('fbprofile', ['brandId' => $jt->id, 'externalId' => 'me']);
        // the LinkedIn profile: one sign-in, a copy under each company; it goes with Dragon Scale Games' post
        $this->account('linkedin', ['externalId' => 'li-me']);
        $liD = $this->account('linkedin', ['brandId' => $dsg->id, 'externalId' => 'li-me']);
        $pic = $this->photo();

        $res = $this->save(['mediaIds' => [$pic->id], 'targets' => [['accountId' => $fbA->id], ['accountId' => $fbD->id, 'caption' => 'Para sa mga gamer!'], ['accountId' => $liD->id], ['accountId' => $prof->id]]])->assertOk();
        $this->assertStringContainsString('(3 companies)', $res->json('message'));
        $ids = $res->json('data.ids');
        $this->assertCount(3, $ids);
        $posts = StudioPost::whereIn('id', $ids)->get()->keyBy('brandId');
        $this->assertSame(1, $posts->pluck('groupKey')->unique()->count());
        $this->assertSame($res->json('data.groupKey'), $posts->first()->groupKey);
        $this->assertSame([$anee->id => $posts[$anee->id]->id, $dsg->id => $posts[$dsg->id]->id, $jt->id => $posts[$jt->id]->id], $res->json('data.posts'));
        $this->assertSame(['facebook', 'linkedin'], $posts[$dsg->id]->targets->pluck('platform')->sort()->values()->all());
        $this->assertSame('Para sa mga gamer!', $posts[$dsg->id]->targets->firstWhere('platform', 'facebook')->caption);

        // the list and the calendar say they were made together
        // (2026-12-15: an event per account, so one per post here)
        $events = collect($this->actingAs($this->admin())->getJson(route('studio-scheduler.data', ['start' => '2026-11-20', 'end' => '2026-12-05']))->assertOk()->json('data.events'));
        $this->assertSame([3, 3, 3], $events->unique('extendedProps.postId')->pluck('extendedProps.group')->values()->all());
        // (2026-12-16: the page lists only posts that wait for the admin; a scheduled group is on the calendar)
        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()->assertDontSee('with Dragon Scale Games, John Tugare');

        // editing opens the whole group; John Tugare taken out, the rest changed
        $group = $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $posts[$anee->id]->id, 'group' => 1]))->assertOk()->json('data');
        $this->assertCount(3, $group['posts']);
        $this->save(['groupKey' => $group['groupKey'], 'mediaIds' => [$pic->id], 'caption' => 'Changed', 'targets' => [['accountId' => $fbA->id], ['accountId' => $fbD->id]]])->assertOk();
        $this->assertSame('deleted', $posts[$jt->id]->fresh()->delete_status);
        $this->assertSame(['Changed', 'Changed'], [$posts[$anee->id]->fresh()->caption, $posts[$dsg->id]->fresh()->caption]);
        $this->assertSame(['facebook'], $posts[$dsg->id]->fresh()->targets()->where('delete_status', 'active')->pluck('platform')->all());

        // cancel all made together, or just one; delete asks which too
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $posts[$dsg->id]->id, 'action' => 'cancel', 'scope' => 'group'])->assertOk()
            ->assertJsonPath('message', 'Canceled 2 posts. Nothing more of them will be posted.');
        $this->assertSame(['canceled', 'canceled'], [$posts[$anee->id]->fresh()->status, $posts[$dsg->id]->fresh()->status]);
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $posts[$anee->id]->id, 'action' => 'delete'])->assertOk()->assertJsonPath('message', 'Deleted. Posts already published stay on the platforms.');
        $this->assertSame(['deleted', 'active'], [$posts[$anee->id]->fresh()->delete_status, $posts[$dsg->id]->fresh()->delete_status]);
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $posts[$dsg->id]->id, 'action' => 'delete', 'scope' => 'group'])->assertOk();
        $this->assertSame('deleted', $posts[$dsg->id]->fresh()->delete_status);
    }

    public function test_a_post_that_started_going_out_keeps_its_company_out_of_the_edit(): void
    {
        $dsg = $this->brand('dragonscalegames');
        $fbA = $this->account('facebook');
        $fbD = $this->account('facebook', ['brandId' => $dsg->id, 'externalId' => 'fb-dsg']);
        $res = $this->save(['mediaIds' => [], 'targets' => [['accountId' => $fbA->id], ['accountId' => $fbD->id]]])->assertOk();
        $posts = StudioPost::whereIn('id', $res->json('data.ids'))->get()->keyBy('brandId');
        $posts[$dsg->id]->update(['status' => 'published']);

        $this->save(['groupKey' => $res->json('data.groupKey'), 'mediaIds' => [], 'targets' => [['accountId' => $fbA->id], ['accountId' => $fbD->id]]])->assertStatus(422)
            ->assertJsonPath('message', 'Dragon Scale Games\'s post has started going out; it cannot be changed. Untick its accounts.');
        $this->save(['groupKey' => $res->json('data.groupKey'), 'mediaIds' => [], 'caption' => 'Only anee.io', 'targets' => [['accountId' => $fbA->id]]])->assertOk();
        $this->assertSame(['Only anee.io', 'active'], [$posts[$this->brand()->id]->fresh()->caption, $posts[$dsg->id]->fresh()->delete_status]);
    }

    public function test_share_choices_are_kept_and_the_shares_follow_them(): void
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(['enabled' => true, 'dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsDailyMax' => 5, 'groupsGapDays' => 7, 'groupsMinGapMinutes' => 30,
            'brandIds' => [$this->brand('dragonscalegames')->id]]); // anee.io is not shared to the profile by default
        $this->travel(-1)->days();
        $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $mk = fn (string $id) => StudioFbGroup::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'member', 'checkedAt' => now('Asia/Manila')->subDay(), 'delete_status' => 'active']);
        [$g1, $g2, $g3] = [$mk('7001'), $mk('7002'), $mk('7003')];
        $foreign = StudioFbGroup::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand('dragonscalegames')->id, 'name' => 'Gamers', 'url' => 'https://www.facebook.com/groups/9001/',
            'fbGroupId' => '9001', 'status' => 'active', 'membership' => 'member', 'delete_status' => 'active']);
        $fb = $this->account('facebook');

        // only the company's own groups are kept; none left is a plain error
        $this->save(['mediaIds' => [], 'targets' => [['accountId' => $fb->id, 'options' => ['shareGroups' => [$foreign->id]]]]])->assertStatus(422)
            ->assertJsonPath('message', 'Facebook Page (anee.io: Facebook Account): pick at least one Facebook group to share it in, or let the system pick, or choose no groups.');
        $yes = StudioPostTarget::findOrFail(StudioPost::findOrFail($this->save(['mediaIds' => [], 'targets' => [['accountId' => $fb->id, 'options' => ['shareProfile' => true, 'shareGroups' => [$g2->id, $foreign->id]]]]])->assertOk()->json('data.id'))->targets->first()->id);
        $this->assertSame(['shareProfile' => true, 'shareGroups' => [$g2->id]], $yes->options);
        $no = StudioPost::findOrFail($this->save(['mediaIds' => [], 'targets' => [['accountId' => $fb->id, 'options' => ['shareProfile' => false, 'shareGroups' => 'none']]]])->assertOk()->json('data.id'))->targets->first();
        $plain = StudioPost::findOrFail($this->save(['mediaIds' => [], 'targets' => [['accountId' => $fb->id]]])->assertOk()->json('data.id'))->targets->first();
        $this->assertSame([], (array) $plain->options, 'nothing chosen: the settings decide, as before');

        // they go out on the Page
        foreach ([$yes, $no, $plain] as $i => $t) {
            $t->update(['status' => 'published', 'externalUrl' => 'https://www.facebook.com/111_' . $i, 'publishedAt' => now('Asia/Manila')->subMinutes(5)]);
            $t->post->update(['status' => 'published', 'publishedAt' => now('Asia/Manila')->subMinutes(5)]);
        }

        // the profile: only the one that asked for it (anee.io is not among the companies in Settings)
        StudioProfileShares::plan();
        $this->assertSame([$yes->id], StudioProfileShare::pluck('targetId')->all());

        // the groups: the one that named a group goes only there, "none" goes nowhere, the plain one anywhere
        StudioGroupShares::plan();
        $shares = StudioGroupShare::get();
        $this->assertSame([$g2->id], $shares->where('targetId', $yes->id)->pluck('groupId')->values()->all());
        $this->assertCount(0, $shares->where('targetId', $no->id));
        $this->assertNotContains($foreign->id, $shares->pluck('groupId')->all());
        $this->assertSame($shares->count(), $shares->pluck('groupId')->unique()->count(), 'a group once a day');
        $this->assertTrue($shares->where('targetId', $plain->id)->every(fn ($x) => in_array($x->groupId, [$g1->id, $g3->id], true)));
    }

    public function test_best_time_picks_a_time_for_each_account_and_saves_it_as_ai_picked(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $pic = $this->photo();

        $picks = $this->actingAs($this->admin())->postJson(route('studio-scheduler.best-time'), ['accountIds' => [$fb->id, $ig->id]])->assertOk()->json('data.picks');
        $this->assertSame([(string) $fb->id, (string) $ig->id], array_map('strval', array_keys($picks)));
        foreach ($picks as $p) {
            $at = Carbon::parse($p['at'], 'Asia/Manila');
            $this->assertTrue($at->gt(now('Asia/Manila')), 'never in the past');
            $this->assertNotSame('', $p['reason']);
            $this->assertNull($p['warn']);
        }
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.best-time'), ['accountIds' => []])->assertStatus(422)->assertJsonPath('message', 'Tick at least one account first.');

        // saved with the times the composer showed (Instagram's), or picked on the spot (Facebook's)
        $res = $this->save(['when' => 'auto', 'scheduledAt' => null, 'mediaIds' => [$pic->id], 'targets' => [
            ['accountId' => $fb->id],
            ['accountId' => $ig->id, 'scheduledAt' => '2026-11-27 20:00', 'timeReason' => 'Its posts do best on Friday evenings.'],
        ]])->assertOk();
        $this->assertStringStartsWith('Scheduled at the best times the AI picked', $res->json('message'));
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertTrue((bool) $post->autoTime);
        $igT = $post->targets->firstWhere('platform', 'instagram');
        $fbT = $post->targets->firstWhere('platform', 'facebook');
        $this->assertSame(['2026-11-27 20:00', 'Its posts do best on Friday evenings.', true], [$igT->scheduledAt->format('Y-m-d H:i'), $igT->timeReason, (bool) $igT->autoTime]);
        $this->assertTrue((bool) $fbT->autoTime);
        $this->assertNotNull($fbT->timeReason);
        $this->assertTrue($fbT->scheduledAt->gt(now('Asia/Manila')));
        $this->assertSame(min($igT->scheduledAt->timestamp, $fbT->scheduledAt->timestamp), $post->scheduledAt->timestamp, 'the post shows its first time');

        // the calendar and the list say the time was AI-picked
        $this->assertTrue(collect($this->actingAs($this->admin())->getJson(route('studio-scheduler.data', ['start' => '2026-11-20', 'end' => '2026-12-31']))->json('data.events'))->firstWhere('extendedProps.postId', $post->id)['extendedProps']['auto']);
        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk();
    }

    public function test_best_day_and_time_picks_a_day_and_hour_and_saves_it_as_ai_picked(): void
    {
        $fb = $this->account('facebook');
        $li = $this->account('linkedin');
        $pic = $this->photo();

        $route = route('studio-scheduler.best-time');
        $picks = $this->actingAs($this->admin())->postJson($route, ['accountIds' => [$fb->id, $li->id], 'mode' => 'day'])->assertOk()->json('data.picks');
        $this->assertCount(2, $picks);
        foreach ($picks as $p) {
            $this->assertTrue(Carbon::parse($p['at'], 'Asia/Manila')->gt(now('Asia/Manila')), 'never in the past');
            $this->assertStringContainsString('no day stands out', $p['reason']);
        }
        $this->actingAs($this->admin())->postJson($route, ['accountIds' => [$fb->id], 'mode' => 'month'])->assertStatus(422);
        $time = $this->actingAs($this->admin())->postJson($route, ['accountIds' => [$fb->id], 'mode' => 'time'])->assertOk()->json('data.picks');
        $this->assertStringNotContainsString('no day stands out', $time[$fb->id]['reason']);

        // saved with the day the composer showed (LinkedIn's), or picked on the spot (Facebook's)
        $res = $this->save(['when' => 'autoday', 'scheduledAt' => null, 'mediaIds' => [$pic->id], 'targets' => [
            ['accountId' => $fb->id],
            ['accountId' => $li->id, 'scheduledAt' => '2026-11-29 08:00', 'timeReason' => 'Sunday is its best day this week.'],
        ]])->assertOk();
        $this->assertStringStartsWith('Scheduled at the best days and times the AI picked', $res->json('message'));
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertTrue((bool) $post->autoTime);
        $this->assertTrue((bool) $post->autoDay);
        $liT = $post->targets->firstWhere('platform', 'linkedin');
        $fbT = $post->targets->firstWhere('platform', 'facebook');
        $this->assertSame(['2026-11-29 08:00', true], [$liT->scheduledAt->format('Y-m-d H:i'), (bool) $liT->autoTime]);
        $this->assertTrue((bool) $fbT->autoTime);
        $this->assertStringContainsString('no day stands out', $fbT->timeReason);

        // the post's details say so, so editing it keeps the choice
        $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $post->id]))->assertOk()
            ->assertJsonPath('data.autoTime', true)->assertJsonPath('data.autoDay', true);

        // plain Best time is not a best-day post
        $plain = $this->save(['when' => 'auto', 'scheduledAt' => null, 'mediaIds' => [$pic->id], 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->assertStringStartsWith('Scheduled at the best times the AI picked', $plain->json('message'));
        $this->assertFalse((bool) StudioPost::findOrFail($plain->json('data.id'))->autoDay);
    }

    public function test_the_older_one_company_shape_still_saves(): void
    {
        $fb = $this->account('facebook');
        $pic = $this->photo();
        $res = $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), [
            'brandId' => $this->brand()->id, 'mediaId' => $pic->id, 'caption' => 'c', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'targets' => [['accountId' => $fb->id]],
        ])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame([$pic->id, null, false], [$post->mediaId, $post->groupKey, (bool) $post->autoTime]);
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'caption' => 'c', 'when' => 'draft', 'targets' => []])->assertStatus(422)
            ->assertJsonPath('message', 'Pick the video or photo to post.');
    }

    public function test_the_page_opens_with_several_files_a_company_or_a_library_post(): void
    {
        $a = $this->photo();
        $b = $this->photo();
        $theirs = $this->media('image', 900, ['usersId' => $this->admin('other@example.test')->id]);
        $design = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Tips', 'kind' => 'design', 'presetKey' => 'ig_portrait', 'width' => 1080, 'height' => 1350, 'fps' => 30, 'delete_status' => 'active']);
        $a->update(['projectId' => $design->id]);

        $html = $this->actingAs($this->admin())->get(route('studio-scheduler.index', ['media' => $b->id . ',' . $a->id . ',' . $theirs->id, 'brand' => $this->brand('dragonscalegames')->id]))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/window\.STUDIO_SCHED = (\{.*?\});\s*<\/script>/s', $html, $m));
        $data = json_decode($m[1], true);
        $this->assertSame([$b->id, $a->id], $data['preMediaIds']);
        $this->assertSame([$b->id, $this->brand('dragonscalegames')->id], [$data['preMedia'], $data['preBrand']]);
        $this->assertSame([$design->id], $data['designs'], 'a photo made in the Post designer can be opened there at a platform\'s size');
        $this->assertSame('ig_portrait', $data['shapes']['instagram'][0]);
        $this->assertSame(1350, $data['sizes']['ig_portrait']['height']);
        $this->assertSame('facebook', $data['fileFor']['fbprofile']);
        $this->assertSame(route('studio-scheduler.best-time'), $data['routes']['bestTime']);

        $one = $this->actingAs($this->admin())->get(route('studio-scheduler.index', ['media' => $a->id]))->assertOk()->getContent();
        preg_match('/window\.STUDIO_SCHED = (\{.*?\});\s*<\/script>/s', $one, $m);
        $this->assertSame([$a->id, [$a->id], null], [json_decode($m[1], true)['preMedia'], json_decode($m[1], true)['preMediaIds'], json_decode($m[1], true)['preLibrary']]);

        $lib = $this->actingAs($this->admin())->get(route('studio-scheduler.index', ['library' => 42]))->assertOk()->getContent();
        preg_match('/window\.STUDIO_SCHED = (\{.*?\});\s*<\/script>/s', $lib, $m);
        $this->assertSame(42, json_decode($m[1], true)['preLibrary']);
    }

    public function test_a_library_post_can_be_words_only_or_carry_more_photos(): void
    {
        $admin = $this->admin();
        $pillar = StudioPostPillar::where('pillarKey', 'educational')->firstOrFail();
        $url = $this->actingAs($admin)->postJson(route('studio-posts.create'), ['brandId' => $this->brand()->id, 'pillarId' => $pillar->id, 'headline' => 'Test the *soil* first'])->assertOk()->json('data.url');
        $post = StudioLibraryPost::latest('id')->firstOrFail();
        $this->assertStringContainsString('id=' . $post->id, $url);
        $fb = $post->files->firstWhere('platform', 'facebook');
        $ig = $post->files->firstWhere('platform', 'instagram');
        [$p1, $p2] = [$this->photo(), $this->photo()];
        $theirs = $this->media('image', 900, ['usersId' => $this->admin('other@example.test')->id]);

        $out = $this->actingAs($admin)->postJson(route('studio-posts.save'), [
            'id' => $post->id, 'title' => 'Soil', 'pillarId' => $pillar->id, 'words' => ['headline' => 'Test the *soil* first'], 'format' => 'words',
            'files' => [['id' => $fb->id, 'caption' => 'Words only!', 'mediaIds' => []], ['id' => $ig->id, 'caption' => 'IG', 'mediaIds' => [$p2->id, $theirs->id, $p1->id]]],
        ])->assertOk()->json('data');
        $this->assertSame('words', $out['format']);
        $this->assertSame('words', $post->fresh()->format);
        $this->assertSame([$p2->id, $p1->id], StudioLibraryFile::find($ig->id)->mediaIds, 'only the admin\'s own photos, in order');
        $this->assertNull(StudioLibraryFile::find($fb->id)->mediaIds);
        $igOut = collect($out['files'])->firstWhere('platform', 'instagram');
        $this->assertSame([$p2->id, $p1->id], $igOut['mediaIds']);
        $this->assertSame([$p2->id, $p1->id], array_column($igOut['extras'], 'id'));
        $this->assertSame('words', collect($this->actingAs($admin)->getJson(route('studio-posts.data', ['brandId' => $this->brand()->id]))->json('data.posts'))->firstWhere('id', $post->id)['format']);

        // the more photos are the post's own: the Media library keeps them
        $uses = StudioMediaUses::forUser($admin->id);
        $this->assertSame('library', $uses[$p1->id][0]['type']);
        $this->assertTrue($uses[$p1->id][0]['needed']);

        // a file's last Scheduler post opens the post's window on the Scheduler
        $sp = StudioPost::create(['usersId' => $admin->id, 'brandId' => $this->brand()->id, 'caption' => 'c', 'status' => 'scheduled', 'scheduledAt' => now('Asia/Manila')->addDay(), 'delete_status' => 'active']);
        $files = $this->actingAs($admin)->postJson(route('studio-posts.action'), ['id' => $post->id, 'action' => 'scheduled', 'media' => [], 'postFor' => [$fb->id => $sp->id]])->assertOk()->json('data.files');
        $this->assertSame(route('studio-scheduler.index', ['post' => $sp->id]), collect($files)->firstWhere('platform', 'facebook')['lastPost']['url']);

        // the Post designer's Back returns to ?id=N#file-<id>: each file card carries that id (drawn by the page script)
        $js = file_get_contents(public_path('studio-app/js/studio-post-item.js'));
        $this->assertStringContainsString('id="file-\' + f.id + \'"', $js);
        $this->assertStringContainsString('#file-(\d+)', $js);
    }
}
