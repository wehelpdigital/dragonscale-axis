<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\InboundProcessor;
use App\Modules\OutreachEngine\Services\SeedCheckService;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Carbon\Carbon;

/**
 * The email flow: Email 1, follow-ups as replies in the same thread, the slow start,
 * unsubscribe (link, one-click, and by reply), the do-not-email list, the Email Flow
 * page's endpoints, and the read-only spam check. SMTP and IMAP are faked.
 */
class LeadFinderEmailFlowTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FakeFlowMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeFlowMailer($params['settings']);
        });
    }

    private function sendingSettings(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'smtpHost' => 'smtp.gmail.com',
            'smtpPort' => 587,
            'smtpUsername' => 'john@sender.test',
            'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@sender.test',
            'smtpFromName' => 'John',
            'outreachEnabled' => true,
            'sendDays' => '1,2,3,4,5,6,7',
            'sendWindowStart' => '00:00:00',
            'sendWindowEnd' => '23:59:59',
            'minDelayMinutes' => 0,
            'maxDelayMinutes' => 0,
            'dailySendCap' => 20,
            'warmupEnabled' => true,
            'warmupStartCap' => 5,
            'warmupIncrementPerDay' => 1,
            'verificationEnabled' => false,
            'requireVerifiedEmail' => false,
            'aiRephraseEnabled' => false,
            'noReplyAfterDays' => 14,
        ], $over));
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id,
            'placeId' => 'ChIJflow' . $n,
            'businessName' => 'Sunset Resort ' . $n,
            'city' => 'Bauang',
            'province' => 'La Union',
            'email' => 'owner' . $n . '@resort' . $n . '.test',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED,
            'outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED,
            'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    private function template(int $order, array $over = []): OutreachEmailTemplate
    {
        return OutreachEmailTemplate::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => $order === 1 ? 'Email 1' : 'Follow-up ' . ($order - 1),
            'subjectTemplate' => $order === 1 ? 'Quick question about {business_name}' : '',
            'bodyTemplate' => '<p>Hi {business_name}, message ' . $order . '.</p>',
            'isActive' => true,
            'sendOrder' => $order,
            'waitDays' => 3,
            'timesUsed' => 0,
            'delete_status' => 'active',
        ], $over));
    }

    private function runQueue(): void
    {
        $this->artisan('outreach:process-queue')->assertExitCode(0);
    }

    // ==================== sequence ====================

    public function test_email_one_goes_out_with_an_unsubscribe_link_and_headers(): void
    {
        $settings = $this->sendingSettings();
        $this->template(1);
        $lead = $this->lead(1);

        $this->runQueue();

        $this->assertCount(1, FakeFlowMailer::$sent);
        $mail = FakeFlowMailer::$sent[0];
        $this->assertSame($lead->email, $mail['to']);
        $this->assertSame('Quick question about Sunset Resort 1', $mail['subject']);
        $this->assertNull($mail['inReplyTo']);
        $this->assertStringContainsString('/outreach-unsubscribe?t=', $mail['body']);
        $this->assertStringContainsString('unsubscribe here', $mail['body']);
        $this->assertStringContainsString('mailto:john@sender.test?subject=unsubscribe', $mail['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $mail['headers']['List-Unsubscribe-Post']);

        $log = OutreachEmailLog::first();
        $this->assertSame(32, strlen((string) $log->trackingId));
        $this->assertStringContainsString($log->trackingId, $mail['headers']['List-Unsubscribe']);
        $this->assertFalse((bool) $log->isFollowUp);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->fresh()->outreachStatus);

        // The slow start begins on the first real send.
        $this->assertSame('2026-12-01', $settings->fresh()->warmupStartedOn->format('Y-m-d'));
    }

    public function test_a_follow_up_waits_its_days_then_replies_in_the_same_thread(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 3]);
        $this->lead(1);

        $this->runQueue();
        $first = FakeFlowMailer::$sent[0];

        // Two days later: not due yet, and nobody else to email.
        $this->travelTo(Carbon::parse('2026-12-03 10:00:00', 'Asia/Manila'));
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);

        // Three days later: the follow-up goes as a reply to Email 1.
        $this->travelTo(Carbon::parse('2026-12-04 10:01:00', 'Asia/Manila'));
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);

        $followUp = FakeFlowMailer::$sent[1];
        $this->assertSame('Re: Quick question about Sunset Resort 1', $followUp['subject']);
        $this->assertSame($first['messageId'], $followUp['inReplyTo']);
        $this->assertSame([$first['messageId']], $followUp['references']);
        $this->assertStringContainsString('message 2', $followUp['body']);
        $this->assertTrue((bool) OutreachEmailLog::orderByDesc('id')->first()->isFollowUp);

        // The sequence has no third email: nothing more is sent.
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'Asia/Manila'));
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);
    }

    public function test_a_due_follow_up_goes_before_a_new_first_email(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 2]);
        $this->lead(1);

        $this->runQueue();
        $this->lead(2);

        $this->travelTo(Carbon::parse('2026-12-03 11:00:00', 'Asia/Manila'));
        $this->runQueue();

        $this->assertSame('owner1@resort1.test', FakeFlowMailer::$sent[1]['to']);
        $this->assertStringStartsWith('Re: ', FakeFlowMailer::$sent[1]['subject']);

        $this->runQueue();
        $this->assertSame('owner2@resort2.test', FakeFlowMailer::$sent[2]['to']);
    }

    public function test_a_reply_stops_the_follow_ups(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 1]);
        $lead = $this->lead(1);

        $this->runQueue();
        $lead->fresh()->update(['outreachStatus' => OutreachLead::OUTREACH_REPLIED]);

        $this->travelTo(Carbon::parse('2026-12-05 10:00:00', 'Asia/Manila'));
        $this->runQueue();

        $this->assertCount(1, FakeFlowMailer::$sent);
    }

    public function test_the_do_not_email_list_is_respected(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->lead(1);
        OutreachSuppression::record($this->admin()->id, 'OWNER1@resort1.test', OutreachSuppression::REASON_UNSUBSCRIBED);

        $this->runQueue();

        $this->assertCount(0, FakeFlowMailer::$sent);
    }

    public function test_an_email_one_with_no_subject_is_never_sent(): void
    {
        $this->sendingSettings();
        $this->template(1, ['subjectTemplate' => '']);
        $this->lead(1);

        $this->runQueue();

        $this->assertCount(0, FakeFlowMailer::$sent);
        $this->assertSame(0, OutreachEmailLog::count());
    }

    public function test_the_slow_start_ramps_from_five_to_the_daily_cap(): void
    {
        $settings = $this->sendingSettings();
        $this->assertSame(5, $settings->effectiveDailyCap());
        $this->assertSame(1, $settings->slowStartDay());
        $this->assertSame(16, $settings->slowStartFullDay());

        $settings->warmupStartedOn = '2026-11-29';
        $this->assertSame(7, $settings->effectiveDailyCap());

        $settings->warmupStartedOn = '2026-10-01';
        $this->assertSame(20, $settings->effectiveDailyCap());
    }

    public function test_the_daily_cap_counts_follow_ups_too(): void
    {
        $this->sendingSettings(['warmupStartCap' => 2]);
        $this->template(1);
        foreach (range(1, 4) as $n) {
            $this->lead($n);
        }

        foreach (range(1, 4) as $ignored) {
            $this->runQueue();
        }

        $this->assertCount(2, FakeFlowMailer::$sent);
    }

    // ==================== unsubscribe ====================

    public function test_the_unsubscribe_page_only_unsubscribes_on_the_button(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 1]);
        $lead = $this->lead(1);
        $this->runQueue();
        $token = OutreachEmailLog::first()->trackingId;

        // A link scanner following the GET changes nothing.
        $this->get('/outreach-unsubscribe?t=' . $token)->assertOk()->assertSee('Unsubscribe?');
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->fresh()->outreachStatus);

        $this->post('/outreach-unsubscribe', ['t' => $token])->assertOk()->assertSee("You're unsubscribed", false);
        $this->assertSame(OutreachLead::OUTREACH_UNSUBSCRIBED, $lead->fresh()->outreachStatus);
        $this->assertTrue(OutreachSuppression::blocks($this->admin()->id, $lead->email));

        // And the follow-up never goes.
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00', 'Asia/Manila'));
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);
    }

    public function test_gmail_one_click_unsubscribe_works_without_a_session(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $lead = $this->lead(1);
        $this->runQueue();
        $token = OutreachEmailLog::first()->trackingId;

        $this->post('/outreach-unsubscribe?t=' . $token, ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()
            ->assertSee('Unsubscribed');

        $this->assertSame(OutreachLead::OUTREACH_UNSUBSCRIBED, $lead->fresh()->outreachStatus);
        $this->post('/outreach-unsubscribe?t=' . str_repeat('a', 32), ['List-Unsubscribe' => 'One-Click'])->assertNotFound();
    }

    public function test_replying_unsubscribe_unsubscribes(): void
    {
        $settings = $this->sendingSettings();
        $lead = $this->lead(1, ['outreachStatus' => OutreachLead::OUTREACH_CONTACTED]);
        $processor = new InboundProcessor($settings, new ImapClientService($settings));

        $processor->ingest($this->admin()->id, [
            'uid' => '10',
            'from' => $lead->email,
            'subject' => 'unsubscribe',
            'text' => '',
            'date' => '2026-12-01 10:00:00',
        ]);

        $this->assertSame(OutreachLead::OUTREACH_UNSUBSCRIBED, $lead->fresh()->outreachStatus);
        $this->assertTrue(OutreachSuppression::blocks($this->admin()->id, $lead->email));

        // A real reply that merely mentions the word stays a reply.
        $other = $this->lead(2, ['outreachStatus' => OutreachLead::OUTREACH_CONTACTED]);
        $processor->ingest($this->admin()->id, [
            'uid' => '11',
            'from' => $other->email,
            'subject' => 'Re: Quick question',
            'text' => "Can our guests unsubscribe from your app?\n\nOn Tue, John wrote:\n> Hi",
            'date' => '2026-12-01 10:05:00',
        ]);

        $this->assertSame(OutreachLead::OUTREACH_REPLIED, $other->fresh()->outreachStatus);
    }

    // ==================== Email Flow page ====================

    public function test_the_flow_data_counts_each_stage(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 3]);
        $this->lead(1);
        $this->lead(2);
        $this->lead(3, ['email' => null]);
        $this->lead(4, ['outreachStatus' => OutreachLead::OUTREACH_BOUNCED]);
        $this->runQueue();

        $data = $this->actingAs($this->admin())->getJson(route('outreach.flow.data'))->assertOk()->json('data');

        $this->assertSame(4, $data['counts']['leads']);
        $this->assertSame(3, $data['counts']['withEmail']);
        $this->assertSame(1, $data['counts']['ready']);
        $this->assertSame([1, 0], $data['counts']['reached']);
        $this->assertSame([1, 0], $data['counts']['waitingAfter']);
        $this->assertSame(1, $data['counts']['bounced']);
        $this->assertSame([1, 2], array_column($data['steps'], 'step'));
        $this->assertTrue($data['status']['enabled']);
        $this->assertSame(1, $data['status']['sentToday']);
        $this->assertSame('email1', $data['activity'][0]['type']);
    }

    public function test_steps_are_saved_from_the_flow_page(): void
    {
        $this->sendingSettings();
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(route('outreach.flow.stepSave'), ['bodyTemplate' => '<p>Hi</p>'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Email 1 needs a subject line.');

        $this->actingAs($admin)->postJson(route('outreach.flow.stepSave'), [
            'subjectTemplate' => 'Hello {business_name}',
            'bodyTemplate' => '<p>Hi</p>',
        ])->assertOk();

        $this->actingAs($admin)->postJson(route('outreach.flow.stepSave'), [
            'bodyTemplate' => '<p>Just checking</p>',
            'waitDays' => 4,
        ])->assertOk();

        $templates = OutreachEmailTemplate::orderBy('sendOrder')->get();
        $this->assertSame(['Email 1', 'Follow-up 1'], $templates->pluck('name')->all());
        $this->assertSame('', $templates[1]->subjectTemplate);
        $this->assertSame(4, $templates[1]->waitDays);
    }

    public function test_sending_cannot_be_switched_on_without_email_one(): void
    {
        $this->sendingSettings(['outreachEnabled' => false]);

        $this->actingAs($this->admin())->postJson(route('outreach.flow.sending'), ['enabled' => 1])
            ->assertStatus(422);

        $this->template(1);
        $this->actingAs($this->admin())->postJson(route('outreach.flow.sending'), ['enabled' => 1])->assertOk();
        $this->assertTrue((bool) OutreachSetting::first()->outreachEnabled);
    }

    public function test_test_inbox_passwords_are_encrypted_and_never_sent_to_the_browser(): void
    {
        $this->sendingSettings();
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(route('outreach.flow.seedsSave'), [
            'seeds' => [['email' => 'Me@Gmail.test', 'password' => 'abcd efgh ijkl mnop']],
        ])->assertOk();

        $raw = \DB::table('outreach_settings')->value('seedInboxes');
        $this->assertStringNotContainsString('abcdefghijklmnop', (string) $raw);
        $this->assertSame('abcdefghijklmnop', OutreachSetting::first()->seedInboxList()[0]['password']);

        $json = $this->actingAs($admin)->getJson(route('outreach.flow.data'))->assertOk()->getContent();
        $this->assertStringNotContainsString('abcdefghijklmnop', $json);
        $this->assertStringContainsString('me@gmail.test', $json);

        // Saving again without a password keeps the stored one.
        $this->actingAs($admin)->postJson(route('outreach.flow.seedsSave'), [
            'seeds' => [['email' => 'me@gmail.test']],
        ])->assertOk();
        $this->assertSame('abcdefghijklmnop', OutreachSetting::first()->seedInboxList()[0]['password']);
    }

    // ==================== spam check ====================

    public function test_the_spam_check_reports_inbox_spam_and_missing(): void
    {
        $settings = $this->sendingSettings();
        $settings->setSeedInboxList([
            ['email' => 'a@gmail.test', 'password' => 'x', 'host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl'],
            ['email' => 'b@gmail.test', 'password' => 'y', 'host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl'],
            ['email' => 'c@gmail.test', 'password' => 'z', 'host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl'],
        ]);
        $settings->save();
        $this->template(1);

        $service = new FakeSeedCheckService();
        $test = $service->start($settings->fresh());

        $this->assertCount(3, FakeFlowMailer::$sent);
        $this->assertStringContainsString('Sunrise Beach Resort', FakeFlowMailer::$sent[0]['subject']);
        $this->assertSame(OutreachSeedTest::STATUS_CHECKING, $test->status);

        FakeSeedCheckService::$where = [
            'a@gmail.test' => 'inbox',
            'b@gmail.test' => 'spam',
            'c@gmail.test' => null,
        ];
        $test = $service->check($test, $settings->fresh());
        $this->assertSame(OutreachSeedTest::STATUS_CHECKING, $test->status);

        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila')->addMinutes(6));
        $test = $service->check($test, $settings->fresh());

        $present = $test->present();
        $this->assertSame(OutreachSeedTest::STATUS_DONE, $present['status']);
        $this->assertSame(['inbox', 'spam', 'missing'], array_column($present['results'], 'result'));
        $this->assertSame(1, $present['inbox']);
    }
}

/**
 * Records what would have been sent instead of opening an SMTP connection.
 */
class FakeFlowMailer extends SmtpMailerService
{
    public static array $sent = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        ?string $inReplyTo = null,
        array $references = [],
        array $headers = []
    ): array {
        $messageId = 'msg' . (count(self::$sent) + 1) . '@sender.test';

        self::$sent[] = [
            'to' => $toEmail,
            'subject' => $subject,
            'body' => $htmlBody,
            'inReplyTo' => $inReplyTo,
            'references' => $references,
            'headers' => $headers,
            'messageId' => $messageId,
        ];

        return ['success' => true, 'messageId' => $messageId, 'response' => '250 OK', 'error' => null];
    }
}

/**
 * The spam check with its IMAP lookups answered from a table instead of a server.
 */
class FakeSeedCheckService extends SeedCheckService
{
    /** @var array<string, ?string> seed email => 'inbox' | 'spam' | null */
    public static array $where = [];

    protected function imapFor(array $seed): ImapClientService
    {
        $where = self::$where[$seed['email']] ?? null;

        return new class(new OutreachSetting(), $where) extends ImapClientService {
            private ?string $answer;

            public function __construct(OutreachSetting $settings, ?string $answer)
            {
                parent::__construct($settings);
                $this->answer = $answer;
            }

            public function locate(string $messageId): array
            {
                return ['found' => $this->answer, 'error' => null];
            }
        };
    }
}
