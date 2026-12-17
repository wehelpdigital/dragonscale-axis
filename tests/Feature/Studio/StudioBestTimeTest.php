<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioBestTime;
use Carbon\Carbon;

/**
 * 2026-12-14: "have an option that the system or ai will select when to post
 * it and what time, then based on the results of the posts, the time and date
 * auto adjusts". StudioBestTime learns each account's best hours of the week
 * from its posts' numbers, and studio:run moves waiting Best-time posts once a
 * day when a clearly better time turns up.
 *
 * The clock stands at Wednesday 2026-11-25 10:00 (Philippine time).
 */
class StudioBestTimeTest extends StudioTestCase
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

    private function engine(): StudioBestTime
    {
        return new StudioBestTime();
    }

    private function at(string $when): Carbon
    {
        return Carbon::parse($when, 'Asia/Manila');
    }

    /** A post that went out at $when and got $likes reactions. */
    private function wentOut(StudioAccount $a, string $when, int $likes, array $more = []): StudioPostTarget
    {
        $at = $this->at($when);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'caption' => 'Old post',
            'scheduledAt' => $at, 'status' => 'published', 'publishedAt' => $at, 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'published',
            'externalId' => '1_' . uniqid(), 'scheduledAt' => $at, 'publishedAt' => $at, 'delete_status' => 'active',
            'metrics' => array_merge(['likes' => $likes, 'comments' => 0, 'shares' => 0], $more)]);
    }

    /** The weekdays (Mon-Fri) of the three weeks before the clock: 15 days. */
    private function pastWeekdays(): array
    {
        $days = [];
        for ($d = $this->at('2026-11-02'); $d->lt($this->at('2026-11-21')); $d->addDay()) {
            if (! $d->isWeekend()) {
                $days[] = $d->toDateString();
            }
        }

        return $days;
    }

    /** Nine at night does far better than noon on this account. */
    private function nightsWin(StudioAccount $a): void
    {
        foreach ($this->pastWeekdays() as $i => $day) {
            if ($i % 2 === 0) {
                $this->wentOut($a, $day . ' 21:00', 40);
            } else {
                $this->wentOut($a, $day . ' 12:00', 10);
            }
        }
    }

    /** A waiting Best-time post on the account at $when. */
    private function waiting(StudioAccount $a, string $when, array $over = []): StudioPostTarget
    {
        $at = $this->at($when);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'caption' => 'Soon',
            'scheduledAt' => $at, 'autoTime' => true, 'status' => 'scheduled', 'delete_status' => 'active']);

        return StudioPostTarget::create(array_merge(['postId' => $post->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled',
            'scheduledAt' => $at, 'autoTime' => true, 'timeReason' => 'A usual good time.', 'attempts' => 0, 'delete_status' => 'active'], $over));
    }

    public function test_with_no_results_it_takes_the_platforms_usual_hour(): void
    {
        $pick = $this->engine()->pick($this->account('facebook'));

        $this->assertSame('2026-11-25 12:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertSame('Asia/Manila', $pick['at']->getTimezone()->getName());
        $this->assertSame('A usual good time for Facebook Page in the Philippines (no results of your own yet).', $pick['reason']);

        $li = $this->engine()->pick($this->account('linkedin'));
        $this->assertSame('2026-11-25 12:00', $li['at']->format('Y-m-d H:i'), 'LinkedIn: 8 AM has passed, noon is next');
    }

    public function test_it_learns_the_accounts_better_hour_and_says_why(): void
    {
        $fb = $this->account('facebook');
        $this->nightsWin($fb);

        $pick = $this->engine()->pick($fb);

        $this->assertSame('2026-11-25 21:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertStringStartsWith('Your Facebook Page posts around 9 PM on weekdays get about ', $pick['reason']);
        $this->assertMatchesRegularExpression('/\d+ posts\)\.$/', $pick['reason']);
        $this->assertStringContainsString('reactions', $pick['reason']);
        $this->assertStringNotContainsString('Pagulayan', $pick['reason']);
    }

    public function test_a_few_results_do_not_swing_it(): void
    {
        $fb = $this->account('facebook');
        // three great 3 PM posts: not enough to leave the usual hours yet
        $this->wentOut($fb, '2026-11-16 15:00', 300);
        $this->wentOut($fb, '2026-11-17 15:00', 280);
        $this->wentOut($fb, '2026-11-18 15:00', 310);

        $pick = $this->engine()->pick($fb);

        $this->assertSame('2026-11-25 12:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertStringContainsString('3 results of your own so far', $pick['reason']);
    }

    public function test_one_lucky_post_does_not_win_against_the_rest(): void
    {
        $fb = $this->account('facebook');
        foreach (['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20'] as $day) {
            $this->wentOut($fb, $day . ' 12:00', 20);
        }
        $this->wentOut($fb, '2026-11-18 03:00', 400); // one night post went viral

        $pick = $this->engine()->pick($fb);

        $this->assertSame('2026-11-25', $pick['at']->toDateString());
        $this->assertContains($pick['at']->hour, [12, 19, 20], 'one of the usual hours, not 3 AM: ' . $pick['at']->format('H:i'));
    }

    public function test_a_later_day_is_taken_when_it_is_clearly_better(): void
    {
        $fb = $this->account('facebook');
        // weekdays go badly at every hour; weekends do far better
        foreach ($this->pastWeekdays() as $day) {
            foreach ([9, 12, 15, 19, 21] as $h) {
                $this->wentOut($fb, sprintf('%s %02d:00', $day, $h), 5);
            }
        }
        foreach (['2026-11-07', '2026-11-14', '2026-11-21', '2026-11-08', '2026-11-15', '2026-11-22'] as $day) {
            $this->wentOut($fb, $day . ' 12:00', 60);
            $this->wentOut($fb, $day . ' 19:00', 60);
        }

        $pick = $this->engine()->pick($fb, $this->at('2026-11-25 10:20'), $this->at('2026-11-29 23:00'));

        $this->assertTrue($pick['at']->isWeekend(), 'picked ' . $pick['at']->format('D H:i'));
        $this->assertSame('2026-11-28', $pick['at']->toDateString(), 'the first weekend day in the window');
        $this->assertStringContainsString('on weekends', $pick['reason']);
    }

    public function test_the_soonest_good_day_wins_when_later_days_are_no_better(): void
    {
        $fb = $this->account('facebook');
        foreach ($this->pastWeekdays() as $day) {
            $this->wentOut($fb, $day . ' 19:00', 30);
            $this->wentOut($fb, $day . ' 13:00', 10);
        }

        $pick = $this->engine()->pick($fb, $this->at('2026-11-25 10:20'), $this->at('2026-11-28 23:00'));

        $this->assertSame('2026-11-25', $pick['at']->toDateString());
        $this->assertSame(19, $pick['at']->hour);
    }

    public function test_the_window_is_kept(): void
    {
        $fb = $this->account('facebook');
        $this->nightsWin($fb);

        $pick = $this->engine()->pick($fb, $this->at('2026-11-26 13:10'), $this->at('2026-11-26 18:30'));
        $this->assertTrue($pick['at']->between($this->at('2026-11-26 13:10'), $this->at('2026-11-26 18:30')), $pick['at']->format('H:i'));
        $this->assertSame(0, $pick['at']->minute);

        $tight = $this->engine()->pick($fb, $this->at('2026-11-26 13:10'), $this->at('2026-11-26 13:40'));
        $this->assertSame('2026-11-26 13:10', $tight['at']->format('Y-m-d H:i'));
        $this->assertSame('The soonest time allowed.', $tight['reason']);
    }

    public function test_it_keeps_hours_away_from_another_post_on_the_account(): void
    {
        $fb = $this->account('facebook');
        $this->waiting($fb, '2026-11-25 12:00', ['autoTime' => false]);

        $pick = $this->engine()->pick($fb);

        $this->assertSame('2026-11-25 19:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertStringContainsString('Kept 3 hours away from your other post on this account.', $pick['reason']);

        // another account's post does not count
        $other = $this->account('facebook', ['externalId' => 'page-2']);
        $this->assertSame('2026-11-25 12:00', $this->engine()->pick($other)['at']->format('Y-m-d H:i'));

        // every hour taken: it still gives a time
        $busy = $this->engine()->pick($fb, $this->at('2026-11-25 11:00'), $this->at('2026-11-25 13:00'));
        $this->assertTrue($busy['at']->between($this->at('2026-11-25 11:00'), $this->at('2026-11-25 13:00')));
    }

    public function test_now_and_then_it_tries_a_promising_untested_time(): void
    {
        $fb = $this->account('facebook');
        foreach ($this->pastWeekdays() as $day) {
            $this->wentOut($fb, $day . ' 12:00', 20);
        }

        StudioBestTime::$explore = 1.0;
        $try = $this->engine()->pick($fb);
        $this->assertStringStartsWith('Trying a new time: your Facebook Page posts have not gone out around ', $try['reason']);
        $this->assertNotContains($try['at']->hour, [10, 11, 12, 13, 14], 'an hour with no posts near it');
        $this->assertGreaterThanOrEqual(6, $try['at']->hour, 'never the middle of the night');

        StudioBestTime::$explore = 0.0;
        $this->assertStringStartsNotWith('Trying', $this->engine()->pick($fb)['reason']);

        // a new account with few results is never used to experiment
        StudioBestTime::$explore = 1.0;
        $new = $this->account('facebook', ['externalId' => 'page-new']);
        $this->wentOut($new, '2026-11-20 12:00', 4);
        $this->assertStringStartsNotWith('Trying', $this->engine()->pick($new)['reason']);
    }

    public function test_a_new_account_learns_from_the_admins_other_accounts_on_the_platform(): void
    {
        $old = $this->account('facebook', ['externalId' => 'page-old']);
        $this->nightsWin($old);
        $new = $this->account('facebook', ['externalId' => 'page-new', 'brandId' => $this->brand('johntugare')->id]);

        $pick = $this->engine()->pick($new);

        $this->assertSame('2026-11-25 21:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertStringStartsWith("Your other Facebook Page accounts' posts around 9 PM on weekdays get about ", $pick['reason']);
        $this->assertStringContainsString('This account has no results of its own so far.', $pick['reason']);

        // another platform learns nothing from Facebook
        $ig = $this->account('instagram');
        $this->assertStringContainsString('no results of your own yet', $this->engine()->pick($ig)['reason']);
    }

    public function test_views_are_used_when_an_account_has_no_reactions(): void
    {
        $yt = $this->account('youtube');
        foreach ($this->pastWeekdays() as $i => $day) {
            $this->wentOut($yt, $day . ($i % 2 ? ' 12:00' : ' 21:00'), 0, ['views' => $i % 2 ? 100 : 900]);
        }

        $pick = $this->engine()->pick($yt);

        $this->assertSame(21, $pick['at']->hour);
        $this->assertStringContainsString('your usual views', $pick['reason']);
    }

    public function test_old_and_too_new_results_are_not_used(): void
    {
        $fb = $this->account('facebook');
        foreach (range(1, 8) as $i) {
            $this->wentOut($fb, '2026-06-' . sprintf('%02d', $i) . ' 21:00', 90); // older than 120 days
        }
        foreach (range(1, 4) as $i) {
            $this->wentOut($fb, '2026-07-' . sprintf('%02d', $i) . ' 12:00', 5);
        }
        $this->wentOut($fb, '2026-11-25 07:00', 500); // three hours old: its numbers are still growing

        $pick = $this->engine()->pick($fb);

        $this->assertSame('2026-11-25 12:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertStringContainsString('no results of your own yet', $pick['reason']);
    }

    public function test_pick_many_gives_each_account_its_time(): void
    {
        $fb = $this->account('facebook');
        $this->nightsWin($fb);
        $li = $this->account('linkedin');

        $picks = $this->engine()->pickMany([$fb, $li]);

        $this->assertSame([$fb->id, $li->id], array_keys($picks));
        $this->assertSame(21, $picks[$fb->id]['at']->hour);
        $this->assertSame(12, $picks[$li->id]['at']->hour);
        $this->assertSame(['at', 'reason', 'avoided'], array_keys($picks[$li->id]));
        $this->assertNull($picks[$li->id]['avoided'], 'nothing in its way');
    }

    /*
     * 2026-12-16, the user: "in scheduler, have best day and time not only best
     * time option when posting". pickDay looks a whole week ahead and takes the
     * best day and hour in it, however far off; pick takes the soonest good time.
     */

    public function test_best_day_takes_a_later_day_when_it_does_better(): void
    {
        $fb = $this->account('facebook');
        foreach ($this->pastWeekdays() as $day) {
            $this->wentOut($fb, $day . ' 19:00', 20);
        }
        foreach (['2026-11-07', '2026-11-08', '2026-11-14', '2026-11-15', '2026-11-21', '2026-11-22'] as $day) {
            $this->wentOut($fb, $day . ' 19:00', 60);
        }

        $soon = $this->engine()->pick($fb);
        $this->assertSame('2026-11-25', $soon['at']->toDateString(), 'Best time stays soon');

        $day = $this->engine()->pickDay($fb);
        $this->assertSame('2026-11-28 19:00', $day['at']->format('Y-m-d H:i'), 'the first weekend day, at its best hour');
        $this->assertSame('Asia/Manila', $day['at']->getTimezone()->getName());
        $this->assertStringStartsWith('Saturday is its best day this week. Your Facebook Page posts around 7 PM on weekends get about ', $day['reason']);

        // a later start moves the week with it
        $next = $this->engine()->pickDay($fb, $this->at('2026-11-30 08:00'));
        $this->assertSame('2026-12-05 19:00', $next['at']->format('Y-m-d H:i'));

        $many = $this->engine()->pickManyDays([$fb, $this->account('linkedin')]);
        $this->assertSame('2026-11-28 19:00', $many[$fb->id]['at']->format('Y-m-d H:i'));
        $this->assertCount(2, $many);

        // it never experiments: the admin asked for the best day (Best time does the trying)
        StudioBestTime::$explore = 1.0;
        $this->assertStringStartsWith('Trying a new time', $this->engine()->pick($fb)['reason']);
        $this->assertSame('2026-11-28 19:00', $this->engine()->pickDay($fb)['at']->format('Y-m-d H:i'));
        StudioBestTime::$explore = 0.0;

        // Saturday evening already has a post: Sunday does as well, and it says so
        $this->waiting($fb, '2026-11-28 19:00', ['autoTime' => false]);
        $sun = $this->engine()->pickDay($fb);
        $this->assertSame('2026-11-29 19:00', $sun['at']->format('Y-m-d H:i'));
        $this->assertStringStartsWith('Sunday is one of its best days this week (another already has a post on this account). Your Facebook Page posts around 7 PM on weekends ', $sun['reason']);

        // both weekend evenings already have a post: the best hour left, and it says why first
        $this->waiting($fb, '2026-11-29 19:00', ['autoTime' => false]);
        $left = $this->engine()->pickDay($fb);
        $this->assertStringStartsWith('Its best times this week already have a post on this account, so ' . $left['at']->format('l') . ' at the best hour left. ', $left['reason']);
        $this->assertStringNotContainsString('Kept 3 hours', $left['reason']);
        foreach (['2026-11-28 19:00', '2026-11-29 19:00'] as $taken) {
            $this->assertGreaterThanOrEqual(3 * 3600, abs($left['at']->getTimestamp() - $this->at($taken)->getTimestamp()), $left['at']->format('D H:i'));
        }
    }

    public function test_best_day_with_no_results_is_the_soonest_good_time_and_says_so(): void
    {
        $pick = $this->engine()->pickDay($this->account('facebook'));

        $this->assertSame('2026-11-25 12:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertSame('A usual good time for Facebook Page in the Philippines (no results of your own yet). Until its posts have results no day stands out, so it is the soonest good time.', $pick['reason']);
    }

    public function test_best_day_keeps_the_soonest_day_when_no_later_day_does_better(): void
    {
        $fb = $this->account('facebook');
        foreach ($this->pastWeekdays() as $day) {
            $this->wentOut($fb, $day . ' 19:00', 30);
            $this->wentOut($fb, $day . ' 13:00', 10);
        }

        $pick = $this->engine()->pickDay($fb);

        $this->assertSame('2026-11-25 19:00', $pick['at']->format('Y-m-d H:i'));
        $this->assertStringStartsWith('No later day this week does better, so the soonest best time. Your Facebook Page posts around 7 PM on weekdays ', $pick['reason']);
        $this->assertLessThanOrEqual(255, mb_strlen($pick['reason']));
    }

    public function test_the_results_page_shows_each_accounts_best_times(): void
    {
        $fb = $this->account('facebook', ['name' => 'anee Page']);
        $this->nightsWin($fb);
        $this->account('instagram', ['name' => 'anee IG']);
        $this->account('fbprofile', ['name' => 'John profile']);

        $page = $this->actingAs($this->admin())->get(route('studio-analytics.index'))->assertOk();

        $page->assertSee('Best times')
            ->assertSee('anee Page')
            ->assertSee('around 9 PM')
            ->assertSee('your usual reactions (', false)
            ->assertSee('Still learning: 0 of 5 posts with numbers.', false)
            ->assertSee('reads no numbers back', false)
            ->assertSee('Wed, Nov 25, 9:00 PM');
        $html = $page->getContent();
        $card = substr($html, strpos($html, 'id="saBestTimes"'), 6000);
        $this->assertStringNotContainsString('text-muted', substr($card, 0, strpos($card, '</table>')));
    }

    // ------------------------------------------------------------------
    // The daily re-pick (studio:run)
    // ------------------------------------------------------------------

    public function test_the_daily_repick_moves_a_waiting_post_to_a_clearly_better_time(): void
    {
        $fb = $this->account('facebook');
        $this->nightsWin($fb);
        $t = $this->waiting($fb, '2026-11-26 12:00');

        $this->assertSame(1, StudioBestTime::repickDue());

        $t->refresh();
        $this->assertSame(21, $t->scheduledAt->hour, 'moved to the evening');
        $this->assertTrue($t->scheduledAt->between($this->at('2026-11-25 12:00'), $this->at('2026-11-27 12:00')), 'within a day of its time');
        $this->assertStringStartsWith('Moved to a better time. Your Facebook Page posts around 9 PM', $t->timeReason);
        $this->assertSame($t->scheduledAt->format('Y-m-d H:i'), $t->post->fresh()->scheduledAt->format('Y-m-d H:i'), 'the post follows');
        $this->assertSame('scheduled', $t->status);

        // once a day only
        $t->update(['scheduledAt' => $this->at('2026-11-26 12:00')]);
        $this->assertSame(0, StudioBestTime::repickDue());
        $this->assertSame(12, $t->fresh()->scheduledAt->hour);

        // the next day it runs again
        $this->travelTo($this->at('2026-11-26 00:05'));
        $this->assertSame(1, StudioBestTime::repickDue());
    }

    public function test_the_repick_leaves_posts_it_must_not_move(): void
    {
        $fb = $this->account('facebook');
        $this->nightsWin($fb);
        $page2 = $this->account('facebook', ['externalId' => 'page-2']);
        $this->nightsWin($page2);

        $chosen = $this->waiting($fb, '2026-11-26 12:00', ['autoTime' => false]);           // a time the admin set
        $soon = $this->waiting($fb, '2026-11-25 11:30');                                     // inside two hours
        $retry = $this->waiting($page2, '2026-11-27 12:00', ['attempts' => 1]);              // already tried once
        $started = $this->waiting($page2, '2026-11-28 12:00', ['status' => 'publishing']);   // going out
        $best = $this->waiting($page2, '2026-11-26 21:00');                                  // already at its best
        $draft = $this->waiting($page2, '2026-11-29 12:00');
        $draft->post->update(['status' => 'draft']);

        $this->assertSame(0, (new StudioBestTime())->repick());

        foreach ([[$chosen, '2026-11-26 12:00'], [$soon, '2026-11-25 11:30'], [$retry, '2026-11-27 12:00'],
            [$started, '2026-11-28 12:00'], [$best, '2026-11-26 21:00'], [$draft, '2026-11-29 12:00']] as [$t, $when]) {
            $this->assertSame($when, $t->fresh()->scheduledAt->format('Y-m-d H:i'));
            $this->assertSame($t->timeReason, $t->fresh()->timeReason);
        }
    }

    public function test_the_repick_keeps_a_post_when_nothing_is_clearly_better(): void
    {
        $fb = $this->account('facebook'); // no results: every day looks the same
        $t = $this->waiting($fb, '2026-11-26 12:00');

        $this->assertSame(0, (new StudioBestTime())->repick());
        $this->assertSame('2026-11-26 12:00', $t->fresh()->scheduledAt->format('Y-m-d H:i'));
    }

    public function test_the_repick_never_moves_into_the_past_or_the_next_two_hours(): void
    {
        $fb = $this->account('facebook');
        // the best hour by far is 11 AM, which today is inside the next two hours
        foreach ($this->pastWeekdays() as $i => $day) {
            $this->wentOut($fb, $day . ($i % 2 ? ' 11:00' : ' 17:00'), $i % 2 ? 80 : 5);
        }
        $t = $this->waiting($fb, '2026-11-25 17:00');

        (new StudioBestTime())->repick();

        $at = $t->fresh()->scheduledAt;
        $this->assertTrue($at->gt($this->at('2026-11-25 12:00')), 'never inside two hours: ' . $at->format('Y-m-d H:i'));
        $this->assertSame('2026-11-26 11:00', $at->format('Y-m-d H:i'), 'the next good 11 AM');
    }

    public function test_studio_run_does_the_daily_repick(): void
    {
        $fb = $this->account('facebook');
        $this->nightsWin($fb);
        $t = $this->waiting($fb, '2026-11-26 12:00');

        $this->artisan('studio:run')->expectsOutputToContain('Best-time posts moved: 1.')->assertSuccessful();

        $this->assertSame(21, $t->fresh()->scheduledAt->hour);
    }
}
