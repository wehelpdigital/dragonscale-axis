<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\EmailFlowConversion;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\InboundProcessor;
use App\Modules\OutreachEngine\Services\SeedCheckService;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Carbon\Carbon;

/**
 * The email process, now inside Flows (the old Email Flow became the flow "Email Flow"):
 * Email 1, follow-ups as replies in the same thread, the slow start and daily cap, the
 * do-not-email list, unsubscribe (link, one-click, and by reply), a reply or a status
 * set by hand stopping the emails, switched-off templates, a flow that lets no new leads
 * in, the Flows page's sending card / pipeline / spam check endpoints, and editing a
 * template from a flow step. SMTP and IMAP are faked. Every email goes the real way:
 * outreach:flows writes it, outreach:process-queue sends it.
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

    /** The templates become the flow "Email Flow", as the move to Flows made it. */
    private function emailFlow(): OutreachFlow
    {
        (new EmailFlowConversion())->run();

        return OutreachFlow::query()->where('source', EmailFlowConversion::SOURCE)->firstOrFail();
    }

    /** One minute of the real crons: the flows move, one email goes, the flows move again. */
    private function runQueue(): void
    {
        $this->artisan('outreach:flows')->assertExitCode(0);
        $this->artisan('outreach:process-queue')->assertExitCode(0);
        $this->artisan('outreach:flows')->assertExitCode(0);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Manila'));
    }

    // ==================== the emails ====================

    public function test_email_one_goes_out_with_an_unsubscribe_link_and_headers(): void
    {
        $settings = $this->sendingSettings();
        $this->template(1);
        $lead = $this->lead(1);
        $flow = $this->emailFlow();

        $this->assertSame('Email Flow', $flow->name);
        $this->assertTrue($flow->isOn());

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
        $this->assertSame((int) $flow->id, (int) $log->flowId);
        $this->assertNotNull($log->flowRunId);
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
        $this->emailFlow();

        $this->runQueue();
        $first = FakeFlowMailer::$sent[0];

        // Two days later: not due yet, and nobody else to email.
        $this->at('2026-12-03 10:00:00');
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);

        // Three days later: the follow-up goes as a reply to Email 1.
        $this->at('2026-12-04 10:01:00');
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);

        $followUp = FakeFlowMailer::$sent[1];
        $this->assertSame('Re: Quick question about Sunset Resort 1', $followUp['subject']);
        $this->assertSame($first['messageId'], $followUp['inReplyTo']);
        $this->assertSame([$first['messageId']], $followUp['references']);
        $this->assertStringContainsString('message 2', $followUp['body']);
        $this->assertTrue((bool) OutreachEmailLog::orderByDesc('id')->first()->isFollowUp);

        // There is no third email: nothing more is sent, and after "no reply" days it ends.
        $this->at('2026-12-20 10:00:00');
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);
        $this->assertSame(OutreachFlowRun::STATUS_DONE, OutreachFlowRun::first()->status);
    }

    public function test_a_due_follow_up_goes_before_a_new_first_email(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 2]);
        $this->lead(1);
        $this->emailFlow();

        $this->runQueue();
        $this->lead(2);

        $this->at('2026-12-03 11:00:00');
        $this->runQueue();

        $this->assertSame('owner1@resort1.test', FakeFlowMailer::$sent[1]['to']);
        $this->assertStringStartsWith('Re: ', FakeFlowMailer::$sent[1]['subject']);

        $this->at('2026-12-03 11:31:00');
        $this->runQueue();
        $this->assertSame('owner2@resort2.test', FakeFlowMailer::$sent[2]['to']);
        $this->assertStringStartsNotWith('Re: ', FakeFlowMailer::$sent[2]['subject']);
    }

    public function test_a_reply_stops_the_follow_ups(): void
    {
        $settings = $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 1]);
        $lead = $this->lead(1);
        $this->lead(2);
        $this->emailFlow();

        $this->runQueue();
        $this->at('2026-12-01 10:31:00');
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);

        // Lead 1 answers (InboundProcessor, as the IMAP cron does); lead 2 is set to replied elsewhere.
        $processor = new InboundProcessor($settings, new ImapClientService($settings));
        $processor->ingest($this->admin()->id, [
            'uid' => '7',
            'from' => $lead->email,
            'messageId' => 'answer7@resort1.test',
            'inReplyTo' => FakeFlowMailer::$sent[0]['messageId'],
            'subject' => 'Re: Quick question about Sunset Resort 1',
            'text' => 'Sounds interesting, call me.',
            'date' => '2026-12-01 12:00:00',
        ]);
        OutreachLead::query()->where('email', 'owner2@resort2.test')->update(['outreachStatus' => OutreachLead::OUTREACH_REPLIED]);

        $this->at('2026-12-05 10:00:00');
        $this->runQueue();
        $this->runQueue();

        $this->assertCount(2, FakeFlowMailer::$sent);
        $this->assertSame(OutreachLead::OUTREACH_REPLIED, $lead->fresh()->outreachStatus);
        $this->assertSame(0, OutreachFlowRun::query()->live()->count());
    }

    public function test_marking_a_lead_by_hand_stops_its_flow(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 1]);
        $lead = $this->lead(1);
        $this->emailFlow();
        $this->runQueue();

        $this->actingAs($this->admin())->postJson(route('outreach.leads.update'), [
            'id' => $lead->id,
            'businessName' => $lead->businessName,
            'email' => $lead->email,
            'outreachStatus' => OutreachLead::OUTREACH_REPLIED,
        ])->assertOk()->assertJsonPath('message', 'Lead updated successfully! Its flow stopped, so nothing more is sent to it.');

        $run = OutreachFlowRun::first();
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $run->status);
        $this->assertNull($run->activeLeadId);

        $this->at('2026-12-05 10:00:00');
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);
    }

    public function test_the_do_not_email_list_is_respected(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->lead(1);
        $this->emailFlow();
        OutreachSuppression::record($this->admin()->id, 'OWNER1@resort1.test', OutreachSuppression::REASON_UNSUBSCRIBED);

        $this->runQueue();

        $this->assertCount(0, FakeFlowMailer::$sent);
    }

    public function test_an_email_one_with_no_subject_is_never_sent(): void
    {
        $this->sendingSettings();
        $this->template(1, ['subjectTemplate' => '']);
        $this->lead(1);
        $flow = $this->emailFlow();

        $this->runQueue();
        $this->runQueue();

        $this->assertCount(0, FakeFlowMailer::$sent);
        $this->assertSame(0, OutreachEmailLog::count());

        // The flow says why.
        $graph = FlowGraph::from($flow->graph)->validate(['templates' => [
            OutreachEmailTemplate::first()->id => ['subject' => ''],
        ]]);
        $this->assertFalse($graph->isValid());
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
        $this->template(2, ['waitDays' => 1]);
        $this->lead(1);
        $this->emailFlow();

        // Day 1: lead 1's Email 1 and lead 2's Email 1 fill the cap of 2.
        $this->runQueue();
        $this->lead(2);
        $this->at('2026-12-01 10:31:00');
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);

        // Day 2: the cap is 3 (slow start): two follow-ups and one new first email, no more.
        foreach (range(3, 6) as $n) {
            $this->lead($n);
        }
        foreach (['2026-12-02 11:00:00', '2026-12-02 11:31:00', '2026-12-02 12:02:00', '2026-12-02 12:33:00', '2026-12-02 13:04:00'] as $time) {
            $this->at($time);
            $this->runQueue();
        }

        $this->assertCount(5, FakeFlowMailer::$sent);
        $this->assertSame(2, OutreachEmailLog::query()->where('isFollowUp', true)->count());
    }

    public function test_a_switched_off_template_is_skipped_later_never_earlier(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $two = $this->template(2, ['waitDays' => 3]);
        $this->template(3, ['waitDays' => 3]);
        $this->lead(1);
        $this->emailFlow();
        $this->runQueue();

        $two->update(['isActive' => false]);

        // Follow-up 1 is skipped when it is due; Follow-up 2 then waits its own 3 days from there.
        $this->at('2026-12-04 10:01:00');
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);
        $this->assertSame(1, OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_SKIPPED)->count());

        $this->at('2026-12-07 09:59:00');
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);

        $this->at('2026-12-07 10:02:00');
        $this->runQueue();
        $this->assertCount(2, FakeFlowMailer::$sent);
        $this->assertStringContainsString('message 3', FakeFlowMailer::$sent[1]['body']);

        // Email 1's template switched off: nobody new goes in.
        OutreachEmailTemplate::query()->where('sendOrder', 1)->update(['isActive' => false]);
        $newLead = $this->lead(2);
        $this->runQueue();
        $this->assertSame(0, OutreachFlowRun::query()->where('leadId', $newLead->id)->count());
    }

    public function test_a_flow_that_lets_no_new_leads_in_only_carries_on(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $flow = $this->emailFlow();
        $this->lead(1);
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);

        $graph = FlowGraph::from($flow->graph)->toArray();
        $graph['steps'][0]['data']['newLeads'] = false;
        $flow->update(['graph' => FlowGraph::from($graph)->toJson()]);

        $later = $this->lead(2);
        $this->at('2026-12-01 11:00:00');
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);
        $this->assertSame(0, OutreachFlowRun::query()->where('leadId', $later->id)->count());

        $list = $this->actingAs($this->admin())->getJson(route('outreach.aiflows.data'))->assertOk()->json('data.flows');
        $this->assertFalse($list[0]['newLeads']);
        $this->assertTrue($list[0]['emailFlow']);

        $message = $this->actingAs($this->admin())->postJson(route('outreach.aiflows.switch'), ['id' => $flow->id, 'on' => 1])
            ->assertOk()->json('message');
        $this->assertStringStartsWith('The flow is on. Only the leads already in it carry on (its Start lets no new leads in).', $message);
    }

    // ==================== unsubscribe ====================

    public function test_the_unsubscribe_page_only_unsubscribes_on_the_button(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 1]);
        $lead = $this->lead(1);
        $this->emailFlow();
        $this->runQueue();
        $token = OutreachEmailLog::first()->trackingId;

        // A link scanner following the GET changes nothing.
        $this->get('/outreach-unsubscribe?t=' . $token)->assertOk()->assertSee('Unsubscribe?');
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->fresh()->outreachStatus);

        $this->post('/outreach-unsubscribe', ['t' => $token])->assertOk()->assertSee("You're unsubscribed", false);
        $this->assertSame(OutreachLead::OUTREACH_UNSUBSCRIBED, $lead->fresh()->outreachStatus);
        $this->assertTrue(OutreachSuppression::blocks($this->admin()->id, $lead->email));

        // And the follow-up never goes.
        $this->at('2026-12-05 10:00:00');
        $this->runQueue();
        $this->assertCount(1, FakeFlowMailer::$sent);
    }

    public function test_gmail_one_click_unsubscribe_works_without_a_session(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $lead = $this->lead(1);
        $this->emailFlow();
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

    // ==================== the Flows page ====================

    public function test_the_old_email_flow_page_opens_flows(): void
    {
        $this->sendingSettings();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('outreach.flow'))->assertRedirect(route('outreach.aiflows'));

        $this->actingAs($admin)->get(route('outreach.aiflows'))
            ->assertOk()
            ->assertSee('sendingSwitch', false)
            ->assertSee('heldBackModal', false)
            ->assertSee('seedModal', false)
            ->assertSee('From a map pin to a conversation')
            ->assertDontSee('window.confirm', false);
    }

    public function test_the_flow_data_counts_each_stage(): void
    {
        $this->sendingSettings();
        $this->template(1);
        $this->template(2, ['waitDays' => 3]);
        $this->lead(1);
        $this->lead(2);
        $this->lead(3, ['email' => null]);
        $this->lead(4, ['outreachStatus' => OutreachLead::OUTREACH_BOUNCED]);
        $this->emailFlow();
        $this->runQueue();
        $this->lead(5);

        $data = $this->actingAs($this->admin())->getJson(route('outreach.flow.data'))->assertOk()->json('data');

        $this->assertSame(5, $data['counts']['leads']);
        $this->assertSame(4, $data['counts']['withEmail']);
        $this->assertSame(1, $data['counts']['ready']);
        $this->assertSame(2, $data['counts']['inFlows']);
        $this->assertSame(1, $data['counts']['waitingFirst']);
        $this->assertSame(1, $data['counts']['sentTotal']);
        $this->assertSame(1, $data['counts']['emailed']);
        $this->assertSame(1, $data['counts']['bounced']);
        $this->assertTrue($data['status']['enabled']);
        $this->assertSame(1, $data['status']['sentToday']);
        $this->assertSame(1, $data['setup']['flowsOn']);
        $this->assertSame('Email 1 of "Email Flow" (template "Email 1")', $data['setup']['spamEmail']);
        $this->assertSame('email1', $data['activity'][0]['type']);
    }

    public function test_a_template_is_edited_from_a_flow_step(): void
    {
        $this->sendingSettings();
        $one = $this->template(1);
        $two = $this->template(2);
        $this->emailFlow();
        $admin = $this->admin();

        $this->actingAs($admin)->getJson(route('outreach.aiflows.template', ['id' => $two->id]))
            ->assertOk()
            ->assertJsonPath('data.firstEmail', false);
        $this->actingAs($admin)->getJson(route('outreach.aiflows.template', ['id' => $one->id]))
            ->assertOk()
            ->assertJsonPath('data.firstEmail', true);

        // A follow-up may keep an empty subject ("Re: " + Email 1's).
        $this->actingAs($admin)->postJson(route('outreach.aiflows.templateSave'), [
            'id' => $two->id, 'name' => 'Nudge', 'subjectTemplate' => '', 'bodyTemplate' => '<p>Just checking</p>', 'isActive' => 1,
        ])->assertOk()->assertJsonPath('data.template.name', 'Nudge');
        $this->assertSame('<p>Just checking</p>', $two->fresh()->bodyTemplate);

        // Email 1 needs a subject, and every email needs words.
        $this->actingAs($admin)->postJson(route('outreach.aiflows.templateSave'), [
            'id' => $one->id, 'name' => 'Email 1', 'subjectTemplate' => '', 'bodyTemplate' => '<p>Hi</p>',
        ])->assertStatus(422)->assertJsonPath('message', 'A flow sends this as a first email, so it needs a subject line.');
        $this->actingAs($admin)->postJson(route('outreach.aiflows.templateSave'), [
            'id' => $one->id, 'name' => 'Email 1', 'subjectTemplate' => 'Hi', 'bodyTemplate' => '<p> </p>',
        ])->assertStatus(422)->assertJsonPath('message', 'Write the email first.');

        // Switching it off from there shows in the builder's list.
        $this->actingAs($admin)->postJson(route('outreach.aiflows.templateSave'), [
            'id' => $two->id, 'name' => 'Nudge', 'subjectTemplate' => '', 'bodyTemplate' => '<p>Just checking</p>', 'isActive' => 0,
        ])->assertOk()->assertJsonPath('data.template.off', true);

        // Somebody else's template is not found.
        $this->actingAs($this->admin('other@example.test'))->getJson(route('outreach.aiflows.template', ['id' => $one->id]))->assertNotFound();
    }

    public function test_sending_switches_on_only_with_smtp_and_says_when_no_flow_is_on(): void
    {
        $this->sendingSettings(['outreachEnabled' => false, 'smtpHost' => null]);

        $this->actingAs($this->admin())->postJson(route('outreach.flow.sending'), ['enabled' => 1])
            ->assertStatus(422);

        OutreachSetting::query()->update(['smtpHost' => 'smtp.gmail.com']);
        $message = $this->actingAs($this->admin())->postJson(route('outreach.flow.sending'), ['enabled' => 1])
            ->assertOk()->json('message');
        $this->assertStringStartsWith('Automatic sending is on. No flow is on yet, so nothing goes out until you switch one on.', $message);
        $this->assertTrue((bool) OutreachSetting::first()->outreachEnabled);

        // On, with no flow on: process-queue sends nothing (only flows send).
        $this->template(1);
        $this->lead(1);
        $this->artisan('outreach:process-queue')->assertExitCode(0);
        $this->assertCount(0, FakeFlowMailer::$sent);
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

    public function test_the_spam_check_sends_the_first_email_of_the_flow_that_is_on(): void
    {
        $settings = $this->sendingSettings();
        $settings->setSeedInboxList([
            ['email' => 'a@gmail.test', 'password' => 'x', 'host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl'],
        ]);
        $settings->save();
        $this->template(1);
        $this->app->bind(SeedCheckService::class, FakeSeedCheckService::class);

        OutreachFlow::create([
            'usersId' => $this->admin()->id,
            'name' => 'Written here',
            'status' => OutreachFlow::STATUS_ON,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => [
                FlowStarters::start('s1'),
                FlowStarters::send('s2', ['subject' => 'Bookings for {business_name}', 'body' => "Hi {business_name},\n\nA short note.\n\nJohn"]),
                FlowStarters::end('s3'),
            ]])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP,
            'source' => 'test',
            'delete_status' => 'active',
        ]);

        $this->actingAs($this->admin())->postJson(route('outreach.flow.spamcheckStart'))->assertOk();

        $this->assertCount(1, FakeFlowMailer::$sent);
        $this->assertSame('Bookings for Sunrise Beach Resort', FakeFlowMailer::$sent[0]['subject']);
        $this->assertStringContainsString('A short note.', FakeFlowMailer::$sent[0]['body']);
        $this->assertNull(OutreachSeedTest::first()->templateId);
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
