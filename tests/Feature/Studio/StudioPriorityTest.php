<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioBestTime;
use App\Services\Studio\StudioPriority;
use Carbon\Carbon;

/**
 * 2026-12-17, the user: "have an option to post a post in prioritize option. the
 * prioritize option will fit it to the next scheduled ai decided post, and move or adjust
 * the supposedly scheduled posts after that new prioritized scheduled post. it does not
 * have to be "now" ... but ai decides when is the best schedule nearest to post it."
 * The composer's "Priority (AI picks)" (StudioPriority): on each account the post takes the
 * nearest AI time, and the AI-picked posts waiting after it move back one time each.
 *
 * The clock stands at Wednesday 2026-11-25 10:00 (Philippine time). With no results of its
 * own a Facebook Page's usual good hours are noon, 7 PM and 8 PM, kept 3 hours apart.
 */
class StudioPriorityTest extends StudioTestCase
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

    private function at(string $when): Carbon
    {
        return Carbon::parse($when, 'Asia/Manila');
    }

    private function service(): StudioPriority
    {
        return app(StudioPriority::class);
    }

    /** A waiting post on the account at $when: AI-picked unless $over says otherwise. */
    private function waiting(StudioAccount $a, string $when, array $over = [], string $caption = 'Waiting post'): StudioPostTarget
    {
        $at = $this->at($when);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $a->brandId, 'caption' => $caption,
            'scheduledAt' => $at, 'autoTime' => $over['autoTime'] ?? true, 'priority' => $over['priority'] ?? false,
            'status' => 'scheduled', 'delete_status' => 'active']);

        return StudioPostTarget::create(array_merge(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled',
            'scheduledAt' => $at, 'autoTime' => true, 'priority' => false, 'timeReason' => 'A usual good time.', 'attempts' => 0, 'delete_status' => 'active'], $over));
    }

    private function photo(): StudioMedia
    {
        return $this->media('image', 900, ['width' => 1080, 'height' => 1350]);
    }

    private function save(array $body)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => 'Importante: bukas na ang sale!', 'when' => 'priority', 'scheduledAt' => null,
        ], $body));
    }

    private function hm(?Carbon $at): string
    {
        return $at ? $at->copy()->timezone('Asia/Manila')->format('D H:i') : '-';
    }

    public function test_with_nothing_waiting_it_takes_the_soonest_good_time_and_nothing_moves(): void
    {
        $fb = $this->account('facebook');

        $plan = $this->service()->plan($fb);

        $this->assertSame(['Wed 12:00'], array_map(fn ($t) => $this->hm($t), $plan['times']));
        $this->assertSame([], $plan['moves']);
        $this->assertStringStartsWith('Priority: the soonest good time on this account; nothing else had to move. A usual good time for Facebook Page', $plan['reason']);
        $this->assertSame(0, $this->service()->apply($plan));
    }

    public function test_it_takes_the_next_ai_picked_time_and_the_waiting_posts_move_back_one_time_each(): void
    {
        $fb = $this->account('facebook');
        $a = $this->waiting($fb, '2026-11-25 12:00', [], 'First AI post');
        $b = $this->waiting($fb, '2026-11-25 19:00', [], 'Second AI post');
        $c = $this->waiting($fb, '2026-11-26 12:00', [], 'Third AI post');

        $plan = $this->service()->plan($fb);

        $this->assertSame(['Wed 12:00'], array_map(fn ($t) => $this->hm($t), $plan['times']), 'the next AI-picked time');
        $moves = collect($plan['moves'])->keyBy('targetId');
        $this->assertSame(['Wed 12:00', 'Wed 19:00'], [$this->hm($moves[$a->id]['from']), $this->hm($moves[$a->id]['to'])]);
        $this->assertSame(['Wed 19:00', 'Thu 12:00'], [$this->hm($moves[$b->id]['from']), $this->hm($moves[$b->id]['to'])]);
        $this->assertSame('Thu 12:00', $this->hm($moves[$c->id]['from']));
        $last = $moves[$c->id]['to'];
        $this->assertTrue($last->gt($this->at('2026-11-26 12:00')), 'the last one gets a fresh time after the rest: ' . $this->hm($last));
        $this->assertGreaterThanOrEqual(3 * 3600, $last->getTimestamp() - $this->at('2026-11-26 12:00')->getTimestamp(), 'kept 3 hours away');
        $this->assertStringStartsWith('Moved back for a priority post. ', $moves[$c->id]['reason']);
        $this->assertSame('Moved back for a priority post: it now goes at the next time the AI picked on this account.', $moves[$a->id]['reason']);
        $this->assertSame('First AI post', $moves[$a->id]['title']);
        $this->assertSame('Priority: took the next AI-picked time on this account (from "First AI post"); 3 waiting posts moved back one time each to make room.', $plan['reason']);

        // nothing moved until it is applied
        $this->assertSame('2026-11-25 12:00', $a->fresh()->scheduledAt->format('Y-m-d H:i'));

        $this->assertSame(3, $this->service()->apply($plan));
        $this->assertSame('2026-11-25 19:00', $a->fresh()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('2026-11-26 12:00', $b->fresh()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame($last->format('Y-m-d H:i'), $c->fresh()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame($moves[$b->id]['reason'], $b->fresh()->timeReason);
        $this->assertSame('2026-11-25 19:00', $a->post->fresh()->scheduledAt->format('Y-m-d H:i'), 'the post follows its platform');
        $this->assertTrue((bool) $a->fresh()->autoTime, 'still AI-picked: the daily re-pick may still move it');
    }

    public function test_a_free_good_time_before_the_waiting_posts_is_taken_without_moving_them(): void
    {
        $fb = $this->account('facebook');
        $later = $this->waiting($fb, '2026-11-25 19:00');

        $plan = $this->service()->plan($fb);

        $this->assertSame(['Wed 12:00'], array_map(fn ($t) => $this->hm($t), $plan['times']));
        $this->assertSame([], $plan['moves']);
        $this->assertSame(0, $this->service()->apply($plan));
        $this->assertSame('2026-11-25 19:00', $later->fresh()->scheduledAt->format('Y-m-d H:i'));
    }

    public function test_posts_at_a_set_time_priority_posts_and_started_posts_never_move(): void
    {
        $fb = $this->account('facebook');
        $set = $this->waiting($fb, '2026-11-25 12:00', ['autoTime' => false]);           // a time the admin set
        $prio = $this->waiting($fb, '2026-11-25 19:00', ['priority' => true]);            // an earlier priority post
        $tried = $this->waiting($fb, '2026-11-26 12:00', ['attempts' => 1]);               // tried once already
        $going = $this->waiting($fb, '2026-11-26 19:00', ['status' => 'publishing']);      // going out
        $soon = $this->waiting($fb, '2026-11-25 10:10');                                   // inside 20 minutes
        $draft = $this->waiting($fb, '2026-11-27 12:00');
        $draft->post->update(['status' => 'draft']);
        $queued = $this->waiting($fb, '2026-11-25 15:00');                                 // the only one that may move
        $fixed = ['2026-11-25 12:00', '2026-11-25 19:00', '2026-11-26 12:00', '2026-11-26 19:00', '2026-11-25 10:10'];

        $plan = $this->service()->plan($fb);

        // the nearest time 3 hours from the posts that stay is the queued post's (3 PM or 4 PM), so it takes that
        $this->assertSame('Wed 15:00', $this->hm($plan['times'][0]), 'it takes the queued post\'s time');
        $this->assertSame([$queued->id], array_column($plan['moves'], 'targetId'));
        $this->assertSame(1, $this->service()->apply($plan));
        foreach ([[$set, '2026-11-25 12:00'], [$prio, '2026-11-25 19:00'], [$tried, '2026-11-26 12:00'],
            [$going, '2026-11-26 19:00'], [$soon, '2026-11-25 10:10'], [$draft, '2026-11-27 12:00']] as [$t, $when]) {
            $this->assertSame($when, $t->fresh()->scheduledAt->format('Y-m-d H:i'));
        }
        $moved = $queued->fresh()->scheduledAt;
        $this->assertTrue($moved->gt($this->at('2026-11-25 15:00')), 'moved back: ' . $this->hm($moved));
        foreach (array_merge($fixed, ['2026-11-25 15:00']) as $busy) {
            $this->assertGreaterThanOrEqual(3 * 3600, abs($moved->getTimestamp() - $this->at($busy)->getTimestamp()), 'kept 3 hours from ' . $busy . ': ' . $this->hm($moved));
        }
    }

    public function test_other_accounts_are_left_alone(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $igPost = $this->waiting($ig, '2026-11-25 12:00');

        $plan = $this->service()->plan($fb);

        $this->assertSame([], $plan['moves']);
        $this->service()->apply($plan);
        $this->assertSame('2026-11-25 12:00', $igPost->fresh()->scheduledAt->format('Y-m-d H:i'));
    }

    public function test_a_post_that_started_after_the_plan_was_made_stays(): void
    {
        $fb = $this->account('facebook');
        $a = $this->waiting($fb, '2026-11-25 12:00');
        $plan = $this->service()->plan($fb);
        $this->assertCount(1, $plan['moves']);

        $a->update(['attempts' => 1]);

        $this->assertSame(0, $this->service()->apply($plan));
        $this->assertSame('2026-11-25 12:00', $a->fresh()->scheduledAt->format('Y-m-d H:i'));
    }

    public function test_two_places_on_one_account_take_the_two_next_times(): void
    {
        $fb = $this->account('facebook');
        $a = $this->waiting($fb, '2026-11-25 12:00');
        $b = $this->waiting($fb, '2026-11-25 19:00');

        $plan = $this->service()->plan($fb, 2);

        $this->assertSame(['Wed 12:00', 'Wed 19:00'], array_map(fn ($t) => $this->hm($t), $plan['times']));
        $moves = collect($plan['moves'])->keyBy('targetId');
        $this->assertTrue($moves[$a->id]['to']->gt($this->at('2026-11-25 19:00')));
        $this->assertTrue($moves[$b->id]['to']->gt($moves[$a->id]['to']), 'their order is kept');
    }

    public function test_reddit_keeps_its_own_order(): void
    {
        $reddit = $this->account('reddit');
        $waiting = $this->waiting($reddit, '2026-11-25 12:00');

        $plan = $this->service()->plan($reddit);

        $this->assertSame([], $plan['moves']);
        $this->assertStringContainsString('Reddit\'s posting limits decide the order of its posts', $plan['reason']);
        $this->assertGreaterThanOrEqual(3 * 3600, abs($plan['times'][0]->getTimestamp() - $this->at('2026-11-25 12:00')->getTimestamp()), 'kept away from its waiting post');
        $this->assertSame('2026-11-25 12:00', $waiting->fresh()->scheduledAt->format('Y-m-d H:i'));
    }

    public function test_the_daily_repick_leaves_a_priority_time_where_it_is(): void
    {
        $fb = $this->account('facebook');
        // nine at night does far better than noon on this account
        for ($d = $this->at('2026-11-02'), $i = 0; $d->lt($this->at('2026-11-21')); $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            $when = $d->copy()->setTime($i++ % 2 === 0 ? 21 : 12, 0);
            $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $fb->brandId, 'caption' => 'Old',
                'scheduledAt' => $when, 'status' => 'published', 'publishedAt' => $when, 'delete_status' => 'active']);
            StudioPostTarget::create(['postId' => $post->id, 'accountId' => $fb->id, 'platform' => 'facebook', 'status' => 'published',
                'externalId' => '1_' . uniqid(), 'scheduledAt' => $when, 'publishedAt' => $when, 'delete_status' => 'active',
                'metrics' => ['likes' => $when->hour === 21 ? 40 : 10, 'comments' => 0, 'shares' => 0]]);
        }
        $prio = $this->waiting($fb, '2026-11-26 12:00', ['priority' => true]);
        $plain = $this->waiting($fb, '2026-11-28 12:00');

        $this->assertSame(1, (new StudioBestTime())->repick());

        $this->assertSame('2026-11-26 12:00', $prio->fresh()->scheduledAt->format('Y-m-d H:i'), 'the priority time stays');
        $this->assertSame(21, $plain->fresh()->scheduledAt->hour, 'the plain AI-picked one still moves to a better time');
    }

    public function test_saving_a_priority_post_moves_the_waiting_ones_and_says_so(): void
    {
        $fb = $this->account('facebook');
        $a = $this->waiting($fb, '2026-11-25 12:00', [], 'Weekly tips');
        $b = $this->waiting($fb, '2026-11-25 19:00');
        $set = $this->waiting($fb, '2026-11-26 19:00', ['autoTime' => false]);

        $res = $this->save(['mediaIds' => [$this->photo()->id], 'targets' => [['accountId' => $fb->id, 'scheduledAt' => '2026-12-01 12:00', 'timeReason' => 'ignored']]])->assertOk();

        $this->assertSame('Scheduled as a priority post: it goes out Wed, Nov 25, 12:00 PM. 2 waiting AI-picked posts moved back to make room.', $res->json('message'));
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame([true, true, false], [(bool) $post->priority, (bool) $post->autoTime, (bool) $post->autoDay]);
        $t = $post->targets->first();
        $this->assertSame(['2026-11-25 12:00', true, true], [$t->scheduledAt->format('Y-m-d H:i'), (bool) $t->priority, (bool) $t->autoTime]);
        $this->assertStringStartsWith('Priority: took the next AI-picked time on this account (from "Weekly tips")', $t->timeReason);
        $this->assertSame('2026-11-25 19:00', $a->fresh()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('2026-11-26 12:00', $b->fresh()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('2026-11-26 19:00', $set->fresh()->scheduledAt->format('Y-m-d H:i'), 'a time the admin set stays');

        // its details and the calendar say it is a priority post
        $this->actingAs($this->admin())->getJson(route('studio-scheduler.show', ['id' => $post->id]))->assertOk()
            ->assertJsonPath('data.priority', true)->assertJsonPath('data.targets.0.priority', true);
        $ev = collect($this->actingAs($this->admin())->getJson(route('studio-scheduler.data', ['start' => '2026-11-20', 'end' => '2026-12-31']))->json('data.events'))
            ->firstWhere('extendedProps.postId', $post->id);
        $this->assertTrue($ev['extendedProps']['priority']);
        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()->assertSee('Priority (AI picks)');

        // saved again (an edit) when its hour is nearly here, it keeps its time and nothing is pushed back twice
        $this->travelTo($this->at('2026-11-25 11:45'));
        $again = $this->save(['groupKey' => $post->groupKey, 'caption' => 'Importante: bukas na ang sale! (edited)', 'mediaIds' => [$this->photo()->id],
            'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->assertStringEndsWith('Nothing else had to move.', $again->json('message'));
        $t2 = StudioPost::findOrFail($again->json('data.id'))->targets()->active()->first();
        $this->assertSame('2026-11-25 12:00', $t2->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('2026-11-25 19:00', $a->fresh()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('2026-11-26 12:00', $b->fresh()->scheduledAt->format('Y-m-d H:i'));

        // a copy is not a priority post
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.action'), ['id' => $post->id, 'action' => 'duplicate'])->assertOk();
        $copy = StudioPost::where('id', '!=', $post->id)->where('caption', 'Importante: bukas na ang sale! (edited)')->latest('id')->firstOrFail();
        $this->assertFalse((bool) $copy->priority);
        $this->assertTrue($copy->targets->every(fn ($x) => ! $x->priority));
    }

    public function test_editing_an_ai_post_into_a_priority_one_does_not_bump_itself(): void
    {
        $fb = $this->account('facebook');
        $first = $this->save(['when' => 'auto', 'mediaIds' => [$this->photo()->id], 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $post = StudioPost::findOrFail($first->json('data.id'));
        $this->assertSame('2026-11-25 12:00', $post->targets->first()->scheduledAt->format('Y-m-d H:i'));
        $other = $this->waiting($fb, '2026-11-25 19:00');

        $res = $this->save(['groupKey' => $post->groupKey, 'mediaIds' => [$this->photo()->id], 'targets' => [['accountId' => $fb->id]]])->assertOk();

        $this->assertStringEndsWith('Nothing else had to move.', $res->json('message'));
        $t = StudioPost::findOrFail($res->json('data.id'))->targets()->active()->first();
        $this->assertSame(['2026-11-25 12:00', true], [$t->scheduledAt->format('Y-m-d H:i'), (bool) $t->priority]);
        $this->assertSame('2026-11-25 19:00', $other->fresh()->scheduledAt->format('Y-m-d H:i'));
    }

    public function test_the_composer_preview_shows_the_time_and_what_moves_without_saving(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');
        $a = $this->waiting($fb, '2026-11-25 12:00', [], 'Weekly tips');
        $route = route('studio-scheduler.best-time');

        // Facebook twice (a picture and a reel): two times
        $picks = $this->actingAs($this->admin())->postJson($route, ['accountIds' => [$fb->id, $fb->id, $ig->id], 'mode' => 'priority'])->assertOk()->json('data.picks');

        $p = $picks[$fb->id];
        $this->assertSame(['2026-11-25T12:00', 'Wed, Nov 25, 12:00 PM', false], [$p['at'], $p['text'], $p['kept']]);
        $this->assertCount(2, $p['times']);
        $this->assertSame('Wed, Nov 25, 7:00 PM', $p['times'][1]['text']);
        $this->assertCount(1, $p['moves']);
        $this->assertSame(['Weekly tips', 'Wed, Nov 25, 12:00 PM'], [$p['moves'][0]['title'], $p['moves'][0]['from']]);
        $this->assertTrue(Carbon::parse($p['moves'][0]['to'], 'Asia/Manila')->gt($this->at('2026-11-25 19:00')), 'after both new times: ' . $p['moves'][0]['to']);
        $this->assertStringStartsWith('Priority: took the next AI-picked time', $p['reason']);
        $this->assertSame([], $picks[$ig->id]['moves']);
        $this->assertNull($picks[$ig->id]['warn']);
        $this->assertSame('2026-11-25 12:00', $a->fresh()->scheduledAt->format('Y-m-d H:i'), 'the preview saves nothing');

        // an edited priority post keeps its time
        $saved = $this->save(['mediaIds' => [$this->photo()->id], 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $again = $this->actingAs($this->admin())->postJson($route, ['accountIds' => [$fb->id], 'mode' => 'priority', 'groupKey' => $saved->json('data.groupKey')])
            ->assertOk()->json('data.picks.' . $fb->id);
        $this->assertSame(['2026-11-25T12:00', true, []], [$again['at'], $again['kept'], $again['moves']]);

        $this->actingAs($this->admin())->postJson($route, ['accountIds' => [$fb->id], 'mode' => 'soonish'])->assertStatus(422);
    }
}
