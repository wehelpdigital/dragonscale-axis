<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyPlanReminder;
use App\Services\Meetly\MeetlyPlanReminders;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The e-mails before a client's plan ends and after it ended (MeetlyPlanReminders): off until switched on with
 * a Resend key and a sender, only the closest day, each once per plan period, a renewal starting over, who
 * gets none, a failure tried again, meetly:run sending them, and the Settings form with its test send.
 */
class MeetlyPlanRemindersTest extends MeetlyTestCase
{
    /** What Resend was asked to send. */
    private array $resendCalls = [];

    private bool $resendDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['meetly.resend.key' => 're_test_key']);
        Http::fake(['api.resend.com/*' => function (Request $request) {
            $this->resendCalls[] = $request->data() + ['authorization' => $request->header('Authorization')[0] ?? ''];

            return $this->resendDown
                ? Http::response(['name' => 'validation_error', 'message' => 'The meetly.test domain is not verified.'], 422)
                : Http::response(['id' => 'em_'.count($this->resendCalls)]);
        }]);
        $this->travelTo(Carbon::parse('2026-12-10 09:00:00', 'Asia/Manila'));
    }

    public function test_nothing_goes_out_until_switched_on_with_a_resend_key_and_a_sender(): void
    {
        $this->client('u_1', 'starter', now()->addDays(5));

        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sendDue());
        $this->assertFalse(MeetlyPlanReminders::settings()['enabled']);

        MeetlyPlanReminders::save(['enabled' => true]);
        $this->assertSame(0, $this->sendDue()['sent'], 'no sender yet');

        $this->turnOn();
        config(['meetly.resend.key' => '']);
        $this->assertSame(0, $this->sendDue()['sent'], 'no Resend key');
        $this->assertSame([], $this->resendCalls);

        config(['meetly.resend.key' => 're_test_key']);
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sendDue());

        $mail = $this->resendCalls[0];
        $this->assertSame('Bearer re_test_key', $mail['authorization']);
        $this->assertSame(['LemonJuice.io <billing@meetly.test>', ['u_1@example.ph'], 'help@meetly.test'], [$mail['from'], $mail['to'], $mail['reply_to']]);
        $this->assertSame('Your LemonJuice Starter plan ends in 5 days', $mail['subject']);
        $this->assertStringContainsString('Hi Lia,', $mail['html']);
        $this->assertStringContainsString('December 15, 2026', $mail['html']);
        $this->assertStringContainsString('href="'.self::MEETLY.'/billing?plan=starter#plans"', $mail['html']);
        $this->assertStringContainsString('Renew my plan: '.self::MEETLY.'/billing?plan=starter#plans', $mail['text']);

        $row = MeetlyPlanReminder::sole();
        $this->assertSame(['before:7', 'sent', 'em_1', 1], [$row->kind, $row->status, $row->providerId, $row->attempts]);
    }

    public function test_only_the_closest_day_goes_and_each_once_per_plan_period(): void
    {
        $this->turnOn();
        $soon = $this->client('u_soon', 'starter', now()->addHours(12));
        $later = $this->client('u_later', 'starter', now()->addDays(6));

        $this->assertSame(2, $this->sendDue()['sent']);
        $this->assertSame(['before:1'], MeetlyPlanReminder::where('clientId', $soon->id)->pluck('kind')->all(), 'not the 7-day one too');
        $this->assertSame(['before:7'], MeetlyPlanReminder::where('clientId', $later->id)->pluck('kind')->all());
        $this->assertSame('Your LemonJuice Starter plan ends in 1 day', $this->resendCalls[0]['subject']);

        $this->assertSame(0, $this->sendDue()['sent'], 'once');

        $this->travel(5)->days();
        $this->travel(2)->hours();
        $this->assertSame(1, $this->sendDue()['sent']);
        $this->assertSame(['before:7', 'before:1'], MeetlyPlanReminder::where('clientId', $later->id)->orderBy('id')->pluck('kind')->all());
        $this->assertSame(0, $this->sendDue()['sent']);
    }

    public function test_a_renewal_starts_over_and_an_ended_plan_gets_one_e_mail_for_three_days(): void
    {
        $this->turnOn(['days' => [1]]);
        $client = $this->client('u_1', 'starter', now()->addHours(20));
        $this->client('u_long_gone', 'starter', now()->subDays(4));

        $this->assertSame(1, $this->sendDue()['sent']);

        $client->update(['planEndsAt' => now()->addHours(10)->addMonth()]);
        $this->assertSame(0, $this->sendDue()['sent'], 'a month left: not due');
        $this->travel(1)->months();
        $this->assertSame(1, $this->sendDue()['sent'], 'the new period gets its own');

        $this->travel(11)->hours();
        $this->assertSame(1, $this->sendDue()['sent']);
        $this->assertSame('Your LemonJuice Starter plan has ended', end($this->resendCalls)['subject']);
        $this->assertStringContainsString('Get my plan back', end($this->resendCalls)['html']);
        $this->assertSame(0, $this->sendDue()['sent'], 'once');

        $this->assertSame(['before:1', 'before:1', 'ended'], MeetlyPlanReminder::orderBy('id')->pluck('kind')->all());
        $this->assertSame(0, MeetlyPlanReminder::whereHas('client', fn ($q) => $q->where('ref', 'u_long_gone'))->count());
    }

    public function test_free_suspended_deleted_and_placeholder_clients_get_none(): void
    {
        $this->turnOn(['days' => [7, 1]]);
        $ends = now()->addDays(2);
        $this->client('u_free', 'free', null);
        $this->client('u_free_dated', 'free', $ends);
        $this->client('u_suspended', 'starter', $ends, ['status' => MeetlyClient::SUSPENDED]);
        $this->client('u_deleted', 'starter', $ends, ['delete_status' => 'deleted']);
        $this->client('u_placeholder', 'starter', $ends, ['email' => 'u_placeholder@meetly.invalid']);
        $this->client('u_no_email', 'starter', $ends, ['email' => null]);
        $this->client('u_off', 'starter', $ends);
        MeetlyPlanReminders::save(['days' => [], 'ended' => false]);

        $this->assertSame(0, $this->sendDue()['sent']);
        $this->turnOn(['days' => [7, 1]]);
        $this->assertSame(1, $this->sendDue()['sent']);
        $this->assertSame(['u_off@example.ph'], $this->resendCalls[0]['to']);
    }

    public function test_a_failed_e_mail_is_tried_twice_more_fifteen_minutes_apart(): void
    {
        $this->turnOn();
        $this->client('u_1', 'starter', now()->addDays(3));
        $this->resendDown = true;

        $this->assertSame(['sent' => 0, 'failed' => 1], $this->sendDue());
        $row = MeetlyPlanReminder::sole();
        $this->assertSame([MeetlyPlanReminder::FAILED, 1], [$row->status, $row->attempts]);
        $this->assertStringContainsString('not verified', $row->lastError);

        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sendDue(), 'not before 15 minutes');
        $this->travel(16)->minutes();
        $this->assertSame(['sent' => 0, 'failed' => 1], $this->sendDue());
        $this->travel(16)->minutes();
        $this->resendDown = false;
        $this->assertSame(['sent' => 1, 'failed' => 0], $this->sendDue());
        $this->assertSame([MeetlyPlanReminder::SENT, 3, null], [$row->fresh()->status, $row->fresh()->attempts, $row->fresh()->lastError]);

        $this->travel(1)->hours();
        $this->assertSame(['sent' => 0, 'failed' => 0], $this->sendDue());
        $this->assertCount(3, $this->resendCalls);
    }

    public function test_a_failed_e_mail_stops_after_three_tries(): void
    {
        $this->turnOn();
        $this->client('u_1', 'starter', now()->addDays(3));
        $this->resendDown = true;

        foreach (range(1, 5) as $round) {
            $this->sendDue();
            $this->travel(16)->minutes();
        }

        $this->assertSame(3, MeetlyPlanReminder::sole()->attempts);
        $this->assertCount(3, $this->resendCalls);
    }

    public function test_meetly_run_sends_what_is_due(): void
    {
        $this->turnOn();
        $this->client('u_1', 'starter', now()->addDays(1));

        $this->artisan('meetly:run')->expectsOutputToContain('Plan reminders: sent 1, failed 0.')->assertSuccessful();
        $this->assertCount(1, $this->resendCalls);
    }

    public function test_the_settings_form_saves_and_checks_what_it_is_given(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()
            ->assertSee('Reminder e-mails')->assertSee('7 days before')->assertSee('When it has ended')->assertSee('{renew_link}');

        $form = ['enabled' => '1', 'days' => ['14', '1'], 'ended' => '1', 'from' => 'Meetly <billing@meetly.test>',
            'beforeSubject' => 'Ends in {days}', 'beforeBody' => 'Hi {first_name}', 'endedSubject' => 'Ended', 'endedBody' => 'Bye {name}'];
        $this->actingAs($admin)->post(route('meetly-settings.reminders'), $form)
            ->assertRedirect(route('meetly-settings.index').'#reminders')->assertSessionHas('success');

        $saved = MeetlyPlanReminders::settings();
        $this->assertSame([true, [14, 1], true, 'LemonJuice.io <billing@meetly.test>', 'Ends in {days}'],
            [$saved['enabled'], $saved['days'], $saved['ended'], $saved['from'], $saved['beforeSubject']]);

        foreach ([
            ['from' => 'not an address'],
            ['from' => ''],
            ['days' => ['5']],
            ['days' => [], 'ended' => null],
            ['beforeSubject' => ''],
            ['endedBody' => str_repeat('x', 4001)],
        ] as $bad) {
            $this->actingAs($admin)->post(route('meetly-settings.reminders'), array_filter(array_replace($form, $bad), fn ($v) => $v !== null))
                ->assertSessionHas('error');
        }
        $this->assertSame([14, 1], MeetlyPlanReminders::settings()['days'], 'unchanged by the bad ones');

        $this->actingAs($admin)->post(route('meetly-settings.reminders'), array_replace($form, ['enabled' => null, 'from' => 'billing@meetly.test']))
            ->assertSessionHas('success');
        $this->assertFalse(MeetlyPlanReminders::settings()['enabled']);
        $this->assertSame('billing@meetly.test', MeetlyPlanReminders::settings()['from']);
    }

    public function test_a_test_send_goes_to_the_address_given(): void
    {
        $admin = $this->admin();
        $this->turnOn();

        $this->actingAs($admin)->post(route('meetly-settings.reminders-test'), ['to' => 'boss@example.ph', 'which' => 'ended'])
            ->assertRedirect(route('meetly-settings.index').'#reminders')->assertSessionHas('success', 'Test e-mail sent to boss@example.ph.');
        $this->assertSame(['boss@example.ph'], $this->resendCalls[0]['to']);
        $this->assertSame('Your LemonJuice Starter plan has ended', $this->resendCalls[0]['subject']);
        $this->assertStringContainsString('Hi Juan,', $this->resendCalls[0]['html']);
        $this->assertSame(0, MeetlyPlanReminder::count(), 'a test is not a reminder');

        $this->resendDown = true;
        $this->actingAs($admin)->post(route('meetly-settings.reminders-test'), ['to' => 'boss@example.ph', 'which' => 'before'])
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'not verified'));

        config(['meetly.resend.key' => '']);
        $this->actingAs($admin)->post(route('meetly-settings.reminders-test'), ['to' => 'boss@example.ph', 'which' => 'before'])
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'MEETLY_RESEND_KEY'));
        $this->actingAs($admin)->post(route('meetly-settings.reminders-test'), ['to' => 'nope', 'which' => 'before'])->assertSessionHas('error');
        $this->assertCount(2, $this->resendCalls);
    }

    public function test_the_page_shows_the_latest_reminders(): void
    {
        $this->turnOn();
        $this->client('u_1', 'starter', now()->addDays(1), ['name' => 'Ana Reyes']);
        $this->sendDue();

        $this->actingAs($this->admin())->get(route('meetly-settings.index'))->assertOk()
            ->assertSee('Ana Reyes')->assertSee('u_1@example.ph · 1 day before');
    }

    // ------------------------------------------------------------------

    private function turnOn(array $over = []): void
    {
        MeetlyPlanReminders::save(array_replace(['enabled' => true, 'days' => [7, 1], 'ended' => true, 'from' => 'Meetly <billing@meetly.test>'], $over));
    }

    private function client(string $ref, string $plan, ?Carbon $endsAt, array $over = []): MeetlyClient
    {
        return MeetlyClient::create(array_replace([
            'ref' => $ref, 'name' => 'Lia Santos', 'email' => $ref.'@example.ph', 'plan' => $plan, 'planEndsAt' => $endsAt,
            'status' => MeetlyClient::ACTIVE, 'delete_status' => 'active',
        ], $over));
    }

    /** @return array{sent: int, failed: int} */
    private function sendDue(): array
    {
        return app(MeetlyPlanReminders::class)->run();
    }
}
