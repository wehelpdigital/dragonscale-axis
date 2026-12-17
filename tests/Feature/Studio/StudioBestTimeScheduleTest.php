<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioBestTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-18, the user: "in the scheduler, i selected ai will choose best time and date it
 * it always goes to 12p of december 18 which has a conflict. i tried to repick but still
 * doing that. please fix, ai should see possible conflicts and schedules already in those
 * days, etc. when selecting".
 *
 * The composer's picks (StudioBestTime::pickSet with the schedule on) keep clear of what is
 * already on the calendar: the same place (also the same profile under another company), the
 * company's other posts, busy days; "Pick again" never gives back a time it showed; a time
 * the composer showed is checked again when the post is saved.
 *
 * The clock stands at Friday 2026-12-18 09:00 (Philippine time).
 */
class StudioBestTimeScheduleTest extends StudioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StudioBestTime::$explore = 0.0;
        $this->travelTo(Carbon::parse('2026-12-18 09:00:00', 'Asia/Manila'));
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

    /** A post already waiting on the account at $when (a time the admin set). */
    private function existing(StudioAccount $a, string $when, array $post = []): StudioPostTarget
    {
        $at = $this->at($when);
        $p = StudioPost::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $a->brandId, 'caption' => 'Already planned',
            'scheduledAt' => $at, 'status' => 'scheduled', 'delete_status' => 'active'], $post));

        return StudioPostTarget::create(['postId' => $p->id, 'accountId' => $a->id, 'platform' => $a->platform, 'status' => 'scheduled',
            'scheduledAt' => $at, 'attempts' => 0, 'delete_status' => 'active']);
    }

    private function bestTime(array $body): array
    {
        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.best-time'), $body)->assertOk()->json('data.picks');
    }

    private function save(array $body)
    {
        $pic = $this->media('image', 900, ['width' => 1080, 'height' => 1350]);

        return $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), array_merge([
            'group' => true, 'caption' => 'Bagong tips para sa farm mo!', 'when' => 'autoday', 'scheduledAt' => null, 'mediaIds' => [$pic->id],
        ], $body));
    }

    private function gap(string $a, string $b): int
    {
        return (int) abs($this->at($a)->getTimestamp() - $this->at($b)->getTimestamp());
    }

    // ------------------------------------------------------------------

    public function test_the_reported_case_a_company_post_at_noon_is_kept_clear_of(): void
    {
        $fb = $this->account('facebook');
        $ig = $this->account('instagram');

        // with nothing else on the calendar it is noon today (the platform's usual hour, no results yet)
        $this->assertSame('2026-12-18T12:00', $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day'])[$fb->id]['at']);

        // the company already posts at noon on Instagram: noon is not offered, and it says why
        $this->existing($ig, '2026-12-18 12:00');
        $day = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day'])[$fb->id];
        $this->assertGreaterThanOrEqual(3600, $this->gap($day['at'], '2026-12-18 12:00'));
        $this->assertSame('2026-12-19T12:00', $day['at'], 'a day with none of the company\'s posts yet, at the usual hour');
        $this->assertStringStartsWith('Not Fri, Dec 18, 12 PM: anee.io already has another post at 12 PM (', $day['avoided']);
        $this->assertStringContainsString('clear of your other posts', $day['reason']);
        $this->assertSame([['at' => '2026-12-19T12:00', 'text' => 'Sat, Dec 19, 12:00 PM']], $day['times']);

        $time = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'time'])[$fb->id];
        $this->assertSame('2026-12-18T19:00', $time['at'], 'Best time: the soonest good time clear of it');
        $this->assertNotNull($time['avoided']);

        // another company's post at noon is no conflict, only a busier hour: among times that do as
        // well it takes one with none of the admin's posts, and says so
        $other = $this->account('facebook', ['brandId' => $this->brand('johntugare')->id, 'externalId' => 'jt-page']);
        $jt = $this->bestTime(['accountIds' => [$other->id], 'mode' => 'time'])[$other->id];
        $this->assertSame('2026-12-18T19:00', $jt['at']);
        $this->assertSame('Not Fri, Dec 18, 12 PM: another of your posts goes out around then.', $jt['avoided']);
    }

    public function test_the_companys_other_post_is_kept_clear_of_even_at_the_accounts_best_hour(): void
    {
        $fb = $this->account('facebook');
        // noon does far better than nine at night on this account
        $i = 0;
        for ($d = $this->at('2026-11-23'); $d->lt($this->at('2026-12-12')); $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            $at = $d->copy()->setTime($i++ % 2 ? 21 : 12, 0);
            $p = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $fb->brandId, 'caption' => 'Old', 'scheduledAt' => $at,
                'status' => 'published', 'publishedAt' => $at, 'delete_status' => 'active']);
            StudioPostTarget::create(['postId' => $p->id, 'accountId' => $fb->id, 'platform' => 'facebook', 'status' => 'published', 'externalId' => 'x' . $i,
                'scheduledAt' => $at, 'publishedAt' => $at, 'metrics' => ['likes' => $at->hour === 12 ? 40 : 10, 'comments' => 0, 'shares' => 0], 'delete_status' => 'active']);
        }
        $this->assertSame('2026-12-18T12:00', $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'time'])[$fb->id]['at']);

        // the company's Instagram post at 12:30: a busier hour alone would not move it, the company's own post does
        $this->existing($this->account('instagram'), '2026-12-18 12:30');
        $pick = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'time'])[$fb->id];
        $this->assertGreaterThanOrEqual(StudioBestTime::COMPANY_GAP_MINUTES * 60, $this->gap($pick['at'], '2026-12-18 12:30'));
        $this->assertStringStartsWith('Not Fri, Dec 18, 12 PM: anee.io already has another post at 12:30 PM (', $pick['avoided']);
    }

    public function test_the_same_profile_under_another_company_is_the_same_place(): void
    {
        // the LinkedIn profile is one account row for each company
        $li = $this->account('linkedin', ['externalId' => 'urn:li:person:jt']);
        $liJt = $this->account('linkedin', ['externalId' => 'urn:li:person:jt', 'brandId' => $this->brand('johntugare')->id]);
        $this->existing($liJt, '2026-12-18 12:00');

        $pick = $this->bestTime(['accountIds' => [$li->id], 'mode' => 'time'])[$li->id];
        $this->assertGreaterThanOrEqual(StudioBestTime::SPACING_HOURS * 3600, $this->gap($pick['at'], '2026-12-18 12:00'));
        $this->assertStringContainsString('John Tugare\'s post at 12 PM', $pick['avoided']);

        // the engine's own pick sees it too (and the daily re-pick, and Priority)
        $plain = (new StudioBestTime())->pick($li);
        $this->assertGreaterThanOrEqual(StudioBestTime::SPACING_HOURS * 3600, abs($plain['at']->getTimestamp() - $this->at('2026-12-18 12:00')->getTimestamp()));
    }

    public function test_pick_again_never_gives_back_a_time_it_showed(): void
    {
        $fb = $this->account('facebook');

        $first = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day'])[$fb->id]['at'];
        $this->assertSame($first, $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day'])[$fb->id]['at'], 'the same question, the same answer');

        $second = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day', 'avoid' => [$fb->id => [$first]]])[$fb->id];
        $this->assertNotSame($first, $second['at']);
        $this->assertSame('Not Fri, Dec 18, 12 PM: it was offered before.', $second['avoided']);

        $third = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day', 'avoid' => [$fb->id => [$first, $second['at']]]])[$fb->id]['at'];
        $this->assertNotContains($third, [$first, $second['at']]);

        // an account not asked about keeps its own best time
        $ig = $this->account('instagram');
        $both = $this->bestTime(['accountIds' => [$fb->id, $ig->id], 'mode' => 'day', 'avoid' => [$fb->id => [$first]]]);
        $this->assertNotSame($first, $both[$fb->id]['at']);
        $this->assertNull($both[$ig->id]['avoided']);
    }

    public function test_an_account_ticked_twice_gets_two_times_apart_and_a_saved_clash_is_moved(): void
    {
        $fb = $this->account('facebook');

        $pick = $this->bestTime(['accountIds' => [$fb->id, $fb->id], 'mode' => 'time'])[$fb->id];
        $this->assertCount(2, $pick['times']);
        $this->assertGreaterThanOrEqual(StudioBestTime::SPACING_HOURS * 3600, $this->gap($pick['times'][0]['at'], $pick['times'][1]['at']));

        // an older page sends one time for both: the second is moved, and its reason says so
        $res = $this->save(['when' => 'auto', 'targets' => [
            ['accountId' => $fb->id, 'scheduledAt' => '2026-12-18 12:00', 'timeReason' => 'A usual good time.'],
            ['accountId' => $fb->id, 'scheduledAt' => '2026-12-18 12:00', 'timeReason' => 'A usual good time.'],
        ]])->assertOk();
        $targets = StudioPost::findOrFail($res->json('data.id'))->targets->sortBy('id')->values();
        $this->assertSame('2026-12-18 12:00', $targets[0]->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('A usual good time.', $targets[0]->timeReason);
        $this->assertGreaterThanOrEqual(StudioBestTime::SPACING_HOURS * 3600, abs($targets[1]->scheduledAt->getTimestamp() - $targets[0]->scheduledAt->getTimestamp()));
        $this->assertStringStartsWith('Moved from Fri, Dec 18, 12:00 PM (another post on it was given 12 PM just now). ', $targets[1]->timeReason);
    }

    public function test_a_shown_time_that_went_stale_or_was_taken_is_picked_again_when_saved(): void
    {
        $fb = $this->account('facebook');

        // gone by, or too soon to go out
        foreach (['2026-12-18 08:00' => 'Fri, Dec 18, 8:00 AM', '2026-12-18 09:05' => 'Fri, Dec 18, 9:05 AM'] as $asked => $text) {
            $res = $this->save(['targets' => [['accountId' => $fb->id, 'scheduledAt' => $asked, 'timeReason' => 'Old pick.']]])->assertOk();
            $t = StudioPost::findOrFail($res->json('data.id'))->targets->first();
            $this->assertTrue($t->scheduledAt->gte(now('Asia/Manila')->addMinutes(StudioBestTime::LEAD_MINUTES)), $asked);
            $this->assertStringStartsWith('Moved from ' . $text . ' (too soon to go out). ', $t->timeReason);
            $t->post->update(['status' => 'canceled']);
        }

        // another post took the time after it was shown
        $this->existing($fb, '2026-12-19 12:00');
        $res = $this->save(['targets' => [['accountId' => $fb->id, 'scheduledAt' => '2026-12-19 12:00', 'timeReason' => 'Old pick.']]])->assertOk();
        $t = StudioPost::findOrFail($res->json('data.id'))->targets->first();
        $this->assertGreaterThanOrEqual(StudioBestTime::SPACING_HOURS * 3600, abs($t->scheduledAt->getTimestamp() - $this->at('2026-12-19 12:00')->getTimestamp()));
        $this->assertStringStartsWith('Moved from Sat, Dec 19, 12:00 PM (this account already has a post at 12 PM). ', $t->timeReason);

        // a clear time is kept as shown
        $res = $this->save(['targets' => [['accountId' => $fb->id, 'scheduledAt' => '2026-12-21 19:00', 'timeReason' => 'Monday evening.']]])->assertOk();
        $t = StudioPost::findOrFail($res->json('data.id'))->targets->first();
        $this->assertSame(['2026-12-21 19:00', 'Monday evening.'], [$t->scheduledAt->format('Y-m-d H:i'), $t->timeReason]);
    }

    public function test_a_post_being_edited_is_not_in_its_own_way(): void
    {
        $fb = $this->account('facebook');
        $own = $this->existing($fb, '2026-12-18 12:00', ['groupKey' => 'g-edit', 'autoTime' => true, 'autoDay' => true]);

        // asked for the post itself: its own noon is free
        $this->assertSame('2026-12-18T12:00', $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day', 'groupKey' => 'g-edit'])[$fb->id]['at']);
        // asked for a new post: noon is taken
        $this->assertNotSame('2026-12-18T12:00', $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day'])[$fb->id]['at']);

        // saved again with its own time: kept
        $res = $this->save(['groupKey' => 'g-edit', 'targets' => [['accountId' => $fb->id, 'scheduledAt' => '2026-12-18 12:00', 'timeReason' => 'Kept.']]])->assertOk();
        $this->assertSame('2026-12-18 12:00', StudioPost::findOrFail($res->json('data.id'))->targets->first()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame($own->postId, $res->json('data.id'));
    }

    public function test_it_needs_no_ai_key_and_calls_nothing_outside(): void
    {
        Http::fake();
        $fb = $this->account('facebook');
        $this->existing($this->account('instagram'), '2026-12-18 12:00');

        $picks = $this->bestTime(['accountIds' => [$fb->id], 'mode' => 'day']);
        $this->assertNotSame('2026-12-18T12:00', $picks[$fb->id]['at']);
        Http::assertNothingSent();
    }
}
