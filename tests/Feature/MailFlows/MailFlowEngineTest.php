<?php

namespace Tests\Feature\MailFlows;

use App\Models\GameOrder;
use App\Models\MailFlowContact;
use App\Models\MailFlowEvent;
use App\Models\MailFlowRun;
use App\Models\MailFlowSend;
use App\Services\MailFlows\MailFlowEngine;
use App\Services\MailFlows\MailFlows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class MailFlowEngineTest extends MailFlowsTestCase
{
    private function inquiryFlow(array $more = []): \App\Models\MailFlow
    {
        return $this->flow('touristguide', array_merge([
            self::start('inquiry'),
            self::email('e1', 'We got your inquiry, {first_name|there}', "Hi {first_name|there},\n\nThanks for **{business_name|your business}** in {town|your area}.", ['anyHour' => true]),
            self::wait('w1', 2),
            self::check('c1', 'business_account', 0, [self::end('x1', 'Made a business account')], [
                self::email('e2', 'Your free business page', 'Make your account: {signup_link}', ['button' => 'Make my account', 'buttonUrl' => '{signup_link}']),
                self::end('x2', 'Invited'),
            ]),
        ], $more));
    }

    private function inquiry(string $uuid = 'u-1', string $email = 'owner@example.test'): void
    {
        MailFlows::event('touristguide', 'inquiry', $email, 'Ana Cruz', ['business_name' => 'Casa Ana', 'town' => 'El Nido', 'inquired' => true], 'inquiry-' . $uuid);
    }

    public function test_an_inquiry_gets_its_confirmation_then_the_follow_up_after_the_wait(): void
    {
        $this->fakeResend();
        $this->useResend('touristguide', ['postalAddress' => 'Makati City']);
        $this->inquiryFlow();

        $this->inquiry();
        $run = MailFlowRun::firstOrFail();
        $this->assertSame('e1', $run->stepId);
        $this->assertSame('active', $run->status);

        $out = (new MailFlowEngine())->run();
        $this->assertSame(1, $out['sent']);
        $calls = $this->resendCalls();
        $this->assertCount(1, $calls);
        $this->assertSame(['owner@example.test'], $calls[0]['to']);
        $this->assertSame('Test Sender <hello@example.test>', $calls[0]['from']);
        $this->assertSame('We got your inquiry, Ana', $calls[0]['subject']);
        $this->assertStringContainsString('<strong>Casa Ana</strong> in El Nido', $calls[0]['html']);
        $this->assertArrayHasKey('List-Unsubscribe', $calls[0]['headers']);
        $send = MailFlowSend::firstOrFail();
        $this->assertSame('sent', $send->status);
        $this->assertSame('resend-1', $send->messageId);

        // waits 2 days: nothing more until then
        $run->refresh();
        $this->assertSame('w1', $run->stepId);
        Carbon::setTestNow(now()->addDay());
        (new MailFlowEngine())->run();
        $this->assertCount(1, $this->resendCalls());

        // after the wait: no business account yet, so the invitation goes and the run ends
        Carbon::setTestNow(now()->addDays(1)->addMinutes(5));
        (new MailFlowEngine())->run();
        $calls = $this->resendCalls();
        $this->assertCount(2, $calls);
        $this->assertSame('Your free business page', $calls[1]['subject']);
        $this->assertStringContainsString('/register?for=business', $calls[1]['html']);
        $this->assertStringContainsString('Make my account', $calls[1]['html']);
        $run->refresh();
        $this->assertSame('done', $run->status);
        $this->assertSame('Invited', $run->outcome);
    }

    public function test_the_same_inquiry_twice_starts_one_run_and_a_check_follows_what_happened(): void
    {
        $this->fakeResend();
        $this->useResend('touristguide');
        $this->inquiryFlow();

        $this->inquiry('u-1');
        $this->inquiry('u-1');
        $this->assertSame(1, MailFlowEvent::count());
        $this->assertSame(1, MailFlowRun::count());

        (new MailFlowEngine())->run();
        // they make their business account during the wait: the check says yes and the flow ends
        MailFlows::event('touristguide', 'account.created.business', 'owner@example.test', 'Ana Cruz', ['account_id' => '9'], 'rg:a-1');
        Carbon::setTestNow(now()->addDays(2)->addMinutes(1));
        (new MailFlowEngine())->run();
        $run = MailFlowRun::firstOrFail();
        $this->assertSame('done', $run->status);
        $this->assertSame('Made a business account', $run->outcome);
        $this->assertCount(1, $this->resendCalls());
        $this->assertTrue((bool) MailFlowContact::firstOrFail()->data['business_enabled']);
    }

    public function test_emails_wait_for_the_sending_hours_and_the_daily_number(): void
    {
        $this->fakeResend();
        $this->useResend('salpakan', ['dailyCap' => 1]);
        $flow = $this->flow('salpakan', [self::start('new_player', ['backfillDays' => 30]), self::email('e1', 'Welcome, {first_name}', 'Play again: {play_link}'), self::end('x1')]);
        $this->player(1, ['registeredAt' => now()->subDays(2)]);
        $this->player(2, ['registeredAt' => now()->subDay()]);

        // 23:00 in Manila: outside 7:00 - 21:00, so both wait for the morning
        Carbon::setTestNow(Carbon::parse('2026-12-23 23:00:00', 'Asia/Manila'));
        $out = (new MailFlowEngine())->run();
        $this->assertSame(2, $out['enrolled']);
        $this->assertSame(0, $out['sent']);
        $this->assertSame([], $this->resendCalls());
        $next = MailFlowRun::min('nextAt');
        $this->assertSame('2026-12-24 07:00', Carbon::parse($next)->setTimezone('Asia/Manila')->format('Y-m-d H:i'));

        // in the morning: only one email a day (Settings), the other goes tomorrow
        Carbon::setTestNow(Carbon::parse('2026-12-24 07:05:00', 'Asia/Manila'));
        $out = (new MailFlowEngine())->run();
        $this->assertSame(1, $out['sent']);
        $held = MailFlowRun::where('status', 'active')->firstOrFail();
        $this->assertStringContainsString('used up', json_encode($held->trail));
        $this->assertCount(1, $this->resendCalls());
        Carbon::setTestNow(Carbon::parse('2026-12-25 07:05:00', 'Asia/Manila'));
        $this->assertSame(1, (new MailFlowEngine())->run()['sent']);
        $this->assertCount(2, $this->resendCalls());
        $this->assertSame(0, MailFlowRun::where('status', 'active')->count());
        $this->assertNotNull($flow->fresh()->lastEnrollAt);
    }

    public function test_nothing_to_send_with_keeps_people_waiting_at_the_email(): void
    {
        Http::fake();
        MailFlows::saveSettings('touristguide', ['sender' => 'resend', 'resendFrom' => '']);
        $this->inquiryFlow();
        $this->inquiry();

        $out = (new MailFlowEngine())->run();
        $this->assertSame(0, $out['sent']);
        $this->assertSame(0, MailFlowSend::count());
        $run = MailFlowRun::firstOrFail();
        $this->assertSame('e1', $run->stepId);
        $this->assertSame('active', $run->status);
        $this->assertStringContainsString('From address', json_encode($run->trail));
        $this->assertTrue(Carbon::parse($run->nextAt)->gt(now()->addMinutes(50)));
    }

    public function test_a_refused_email_is_tried_three_times_then_the_person_moves_on(): void
    {
        $this->fakeResend(fn () => Http::response(['name' => 'validation_error', 'message' => 'The domain is not verified'], 422));
        $this->useResend('touristguide');
        $this->inquiryFlow();
        $this->inquiry();

        for ($i = 0; $i < 3; $i++) {
            (new MailFlowEngine())->run();
            Carbon::setTestNow(now()->addHour());
        }
        $this->assertSame(3, MailFlowSend::where('status', 'failed')->count());
        $this->assertStringContainsString('not verified', (string) MailFlowSend::first()->error);
        $this->assertSame('w1', MailFlowRun::firstOrFail()->stepId);
    }

    public function test_switched_off_and_unsubscribed_people_get_nothing(): void
    {
        $this->fakeResend();
        $this->useResend('touristguide');
        $flow = $this->inquiryFlow();
        $this->inquiry('u-1', 'one@example.test');
        $this->inquiry('u-2', 'two@example.test');

        $flow->update(['isOn' => false]);
        (new MailFlowEngine())->run();
        $this->assertSame([], $this->resendCalls());
        $this->assertSame(2, MailFlowRun::where('status', 'active')->count());

        $flow->update(['isOn' => true]);
        $two = MailFlowContact::where('email', 'two@example.test')->firstOrFail();
        $two->update(['unsubscribedAt' => now()]);
        Carbon::setTestNow(now()->addHour());
        (new MailFlowEngine())->run();
        $calls = $this->resendCalls();
        $this->assertCount(1, $calls);
        $this->assertSame(['one@example.test'], $calls[0]['to']);
        $this->assertSame('stopped', MailFlowRun::where('contactId', $two->id)->firstOrFail()->status);

        // an unsubscribed person is never started again
        $this->inquiry('u-3', 'two@example.test');
        $this->assertSame(1, MailFlowRun::where('contactId', $two->id)->count());
    }

    public function test_a_player_who_stopped_playing_goes_in_once_per_idle_spell(): void
    {
        $this->fakeResend();
        $this->useResend('salpakan');
        $this->flow('salpakan', [
            self::start('inactive', ['days' => 14, 'minGames' => 3]),
            self::email('e1', 'We miss you, {first_name}', 'You played {games_played} games. {play_link}'),
            self::check('c1', 'played_again', 7, [self::end('x1', 'Came back')], [self::end('x2', 'Still away')]),
        ]);
        $away = $this->player(10, ['lastActiveAt' => now()->subDays(20), 'gamesPlayed' => 40]);
        $playing = $this->player(11, ['lastActiveAt' => now()->subDays(3)]);              // still playing
        $this->player(12, ['lastActiveAt' => now()->subDays(30), 'gamesPlayed' => 1]);   // too few games
        $this->player(13, ['lastActiveAt' => now()->subDays(30), 'marketingOptOut' => true]);
        $this->player(14, ['lastActiveAt' => now()->subDays(30), 'isBanned' => true]);

        $out = (new MailFlowEngine())->run();
        $this->assertSame(1, $out['enrolled']);
        $this->assertSame(1, $out['sent']);
        $this->assertSame('We miss you, Player10', $this->resendCalls()[0]['subject']);
        $this->assertStringContainsString('You played 40 games.', $this->resendCalls()[0]['html']);

        // they come back and play: the check says yes
        $away->update(['lastActiveAt' => now()->addDay()]);
        Carbon::setTestNow(now()->addDays(1)->addMinutes(20));
        (new MailFlowEngine())->run();
        $run = MailFlowRun::firstOrFail();
        $this->assertSame('Came back', $run->outcome);

        // the same spell never starts again; a new spell (stopped again later) does
        Carbon::setTestNow(now()->addDays(10));
        $playing->update(['lastActiveAt' => now()]);
        $this->assertSame(0, (new MailFlowEngine())->run()['enrolled']);
        Carbon::setTestNow(now()->addDays(20));
        $playing->update(['lastActiveAt' => now()]);
        $this->assertSame(1, (new MailFlowEngine())->run()['enrolled']);
        $this->assertSame(2, MailFlowRun::count());
    }

    public function test_a_buyer_gets_a_thank_you_and_a_newsletter_reaches_its_group_once(): void
    {
        $this->fakeResend();
        $this->useResend('salpakan');
        $this->player(20, ['lastActiveAt' => now()->subHour()]);
        $this->player(21, ['lastActiveAt' => now()->subDays(40)]);
        GameOrder::create(['gameKey' => 'salpakan', 'remoteOrderId' => 'o-1', 'remotePlayerId' => 20, 'store' => 'web', 'orderKind' => 'item',
            'orderStatus' => 'completed', 'isTestPurchase' => false, 'completedAt' => now()->addMinute(), 'delete_status' => 'active']);
        $this->flow('salpakan', [self::start('purchase'), self::email('e1', 'Thank you, {first_name}', 'Enjoy it.')]);
        $this->flow('salpakan', [self::start('newsletter', ['segment' => 'active']), self::email('e1', 'News', 'What is new.')]);

        Carbon::setTestNow(now()->addMinutes(2));
        (new MailFlowEngine())->run();
        $subjects = array_column($this->resendCalls(), 'subject');
        sort($subjects);
        $this->assertSame(['News', 'Thank you, Player20'], $subjects);

        Carbon::setTestNow(now()->addHour());
        (new MailFlowEngine())->run();
        $this->assertCount(2, $this->resendCalls());
    }
}
