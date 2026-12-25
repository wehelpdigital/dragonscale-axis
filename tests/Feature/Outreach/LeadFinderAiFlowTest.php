<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowEngine;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\Flows\SendTime;
use App\Modules\OutreachEngine\Services\InboundProcessor;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Lead Finder > AI Flows: saving and checking a flow, a lead going send -> wait for a reply
 * -> reply -> AI decision -> AI reply (approved, and on its own after a random delay), the
 * no-reply path, caps / do-not-email list / unsubscribe / "please stop" inside flows, one
 * run per lead and the gap between emails, replies at other steps, the AI failing, and
 * the old Email Flow sequence (imported as an OFF flow, and never mixed with a flow).
 * SMTP, IMAP and the AI (Claude) are faked.
 */
class LeadFinderAiFlowTest extends OutreachTestCase
{
    private int $uid = 0;

    /** @var array<int, string> which AI prompt each call was: decide | reply | email */
    private array $aiCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeAiFlowMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeAiFlowMailer($params['settings']);
        });
    }

    // ==================== helpers ====================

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

    private function withClaude(array $over = []): array
    {
        return array_merge(['llmProvider' => 'claude', 'llmApiKey' => 'sk-ant-test-key', 'llmModel' => null], $over);
    }

    /**
     * Claude answers by prompt: the decision, the reply writer, the email writer.
     */
    private function fakeClaude(?array $decision, string $reply = "Hi,\n\nHappy to show you.\n\nJohn", ?array $email = null): void
    {
        Http::fake([
            'api.anthropic.com/*' => function ($request) use ($decision, $reply, $email) {
                $body = $request->body();

                if (str_contains($body, 'You sort email replies')) {
                    $this->aiCalls[] = 'decide';
                    $json = $decision;
                } elseif (str_contains($body, 'writing a reply')) {
                    $this->aiCalls[] = 'reply';
                    $json = ['body' => $reply];
                } else {
                    $this->aiCalls[] = 'email';
                    $json = $email ?? ['subject' => 'A quick idea', 'body' => 'Hi there'];
                }

                return Http::response([
                    'id' => 'msg_test',
                    'type' => 'message',
                    'role' => 'assistant',
                    'model' => 'claude-opus-5-5',
                    'content' => [['type' => 'text', 'text' => json_encode($json)]],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 120, 'output_tokens' => 40],
                ]);
            },
        ]);
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id,
            'placeId' => 'ChIJaiflow' . $n,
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

    private function start(): array
    {
        return ['id' => 's1', 'kind' => 'start', 'data' => ['onlyVerified' => false]];
    }

    private function email1(string $id = 's2'): array
    {
        return FlowStarters::send($id, [
            'subject' => 'Quick question about {business_name}',
            'body' => "Hi {business_name},\n\nWe help resorts take bookings online.\n\nJohn",
        ]);
    }

    private function flow(array $steps, array $over = []): OutreachFlow
    {
        return OutreachFlow::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => 'Test flow',
            'status' => OutreachFlow::STATUS_ON,
            'graph' => FlowGraph::from(['version' => 1, 'steps' => $steps])->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP,
            'source' => 'test',
            'delete_status' => 'active',
        ], $over));
    }

    private function tick(): void
    {
        $this->artisan('outreach:flows')->assertExitCode(0);
    }

    private function sendOne(): void
    {
        $this->artisan('outreach:process-queue')->assertExitCode(0);
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Manila'));
    }

    private function reply(OutreachLead $lead, string $text, array $over = []): void
    {
        $settings = OutreachSetting::query()->where('usersId', $this->admin()->id)->first();
        $processor = new InboundProcessor($settings, new ImapClientService($settings));
        $this->uid++;

        $processor->ingest($this->admin()->id, array_merge([
            'uid' => (string) $this->uid,
            'from' => $lead->email,
            'messageId' => 'reply' . $this->uid . '@resort.test',
            'subject' => 'Re: Quick question about ' . $lead->businessName,
            'text' => $text,
            'date' => Carbon::now('Asia/Manila')->format('Y-m-d H:i:s'),
        ], $over));
    }

    private function decisionFlow(string $approval = 'approve', int $delay = 10): OutreachFlow
    {
        return $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 3, false,
                [FlowStarters::decision('s4', '', [
                    ['key' => 'interested', 'label' => 'Interested', 'description' => 'They want to know more.'],
                    ['key' => 'no', 'label' => 'Not interested', 'description' => 'They say no.'],
                ], [
                    'interested' => [FlowStarters::aiReply('s5', 'Offer a short call.', $approval, $delay, $delay), FlowStarters::end('s6', 'Answered')],
                    'no' => [FlowStarters::mark('s7', ['interest' => 'not_interested']), FlowStarters::end('s8', 'Not interested')],
                ])],
                [FlowStarters::end('s9', 'No reply')]
            ),
        ]);
    }

    // ==================== saving and checking ====================

    public function test_a_starter_flow_saves_checks_and_switches_on(): void
    {
        $this->sendingSettings();
        $this->actingAs($this->admin());

        $id = $this->postJson(route('outreach.aiflows.create'), ['starter' => 'cold_ai'])
            ->assertOk()->assertJsonPath('success', true)->json('data.id');

        $flow = OutreachFlow::findOrFail($id);
        $this->assertSame(OutreachFlow::STATUS_OFF, $flow->status);
        $graph = FlowGraph::from($flow->graph)->validate();
        $this->assertTrue($graph->isValid(), json_encode($graph->errors()));
        $this->assertTrue($graph->usesAi());

        $this->getJson(route('outreach.aiflows.get', ['id' => $id]))->assertOk()
            ->assertJsonPath('data.flow.on', false)
            ->assertJsonPath('data.graph.steps.0.kind', 'start');

        // AI steps need an AI provider before the flow can go on.
        $this->postJson(route('outreach.aiflows.switch'), ['id' => $id, 'on' => 1])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->assertSame(OutreachFlow::STATUS_OFF, $flow->fresh()->status);

        // A broken flow still saves while it is off, with its problems listed.
        $broken = ['version' => 1, 'steps' => [
            $this->start(),
            FlowStarters::send('s2', ['subject' => '', 'body' => '']),
            FlowStarters::goto('s3', 'nowhere'),
        ]];
        $saved = $this->postJson(route('outreach.aiflows.save'), ['id' => $id, 'name' => 'Draft flow', 'graph' => json_encode($broken)])
            ->assertOk()->assertJsonPath('success', true);
        $messages = collect($saved->json('data.errors'))->pluck('message')->all();
        $this->assertContains('Write the email.', $messages);
        $this->assertContains('This can be the first email they get, so it needs a subject line.', $messages);
        $this->assertGreaterThanOrEqual(3, count($messages));

        $this->postJson(route('outreach.aiflows.check'), ['graph' => json_encode($broken)])
            ->assertOk()->assertJsonPath('data.valid', false);

        // Branching and End steps are always last in their lane: anything after is an error.
        $after = ['version' => 1, 'steps' => [$this->start(), $this->email1(), FlowStarters::end('s3'), $this->email1('s4')]];
        $this->assertFalse(FlowGraph::from($after)->validate()->isValid());

        // A valid flow with no AI step goes on without an AI provider.
        $plain = ['version' => 1, 'steps' => [$this->start(), $this->email1(), FlowStarters::end('s3')]];
        $this->postJson(route('outreach.aiflows.save'), ['id' => $id, 'name' => 'Plain', 'graph' => json_encode($plain), 'aboutOffer' => 'Booking software, 1,500 pesos a month.'])
            ->assertOk()->assertJsonPath('data.errors', []);
        $this->postJson(route('outreach.aiflows.switch'), ['id' => $id, 'on' => 1])
            ->assertOk()->assertJsonPath('data.flow.on', true);

        // While on, a broken flow is refused and the saved one stays.
        $this->postJson(route('outreach.aiflows.save'), ['id' => $id, 'name' => 'Broken', 'graph' => json_encode($broken)])
            ->assertStatus(422);
        $this->assertSame('Plain', $flow->fresh()->name);
        $this->assertSame('Booking software, 1,500 pesos a month.', $flow->fresh()->aboutOffer);

        // Another account cannot see or change it.
        $this->actingAs($this->admin('other@example.test'));
        $this->getJson(route('outreach.aiflows.get', ['id' => $id]))->assertNotFound();
        $this->postJson(route('outreach.aiflows.destroy'), ['id' => $id])->assertNotFound();
    }

    // ==================== send -> wait for a reply -> AI decision -> AI reply ====================

    public function test_a_reply_goes_through_the_ai_decision_to_an_ai_reply_you_approve(): void
    {
        $this->sendingSettings($this->withClaude());
        $this->fakeClaude(['branch' => 'interested', 'reason' => 'They asked for a demo.', 'optOut' => false],
            "Hi,\n\nSure, I can show you on a short call. Does Thursday 3 PM work?\n\nJohn");
        $this->decisionFlow('approve', 10);
        $lead = $this->lead(1);

        $this->tick();
        $run = OutreachFlowRun::query()->firstOrFail();
        $this->assertSame('send', $run->currentKind);
        $this->assertSame(OutreachLead::OUTREACH_QUEUED, $lead->fresh()->outreachStatus);

        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $first = FakeAiFlowMailer::$sent[0];
        $this->assertSame('Quick question about Sunset Resort 1', $first['subject']);
        $this->assertNull($first['inReplyTo']);
        $this->assertStringContainsString('Hi Sunset Resort 1,', $first['body']);
        $this->assertStringContainsString('/outreach-unsubscribe?t=', $first['body']);
        $this->assertArrayHasKey('List-Unsubscribe', $first['headers']);

        $log = OutreachEmailLog::query()->firstOrFail();
        $this->assertSame($run->id, (int) $log->flowRunId);
        $this->assertSame('s2', $log->flowNodeId);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->fresh()->outreachStatus);
        $this->assertSame('wait_reply', $run->fresh()->currentKind);

        $this->tick();
        $this->assertSame('2026-12-04 10:00', $run->fresh()->waitUntil->format('Y-m-d H:i'));

        // The next day they reply.
        $this->at('2026-12-02 09:00:00');
        $this->reply($lead, "Hi John, sounds interesting. Can you show me a demo?\n\nOn Tue, John wrote:\n> Hi", ['inReplyTo' => $first['messageId']]);
        $this->assertNotNull($run->fresh()->replyId);

        $this->tick();
        $run->refresh();
        $this->assertSame(OutreachFlowRun::STATUS_APPROVAL, $run->status);
        $this->assertSame('s5', $run->currentNodeId);
        $this->assertSame(['decide', 'reply'], $this->aiCalls);

        $draft = OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->firstOrFail();
        $this->assertSame(OutreachFlowDraft::PURPOSE_REPLY, $draft->purpose);
        $this->assertSame('Interested', $draft->branchLabel);
        $this->assertSame('They asked for a demo.', $draft->branchReason);
        $this->assertTrue((bool) $draft->aiWritten);

        // Nothing goes out without the OK.
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        // The review list shows their reply, the AI's choice and the draft.
        $this->actingAs($this->admin());
        $review = $this->getJson(route('outreach.aiflows.reviewData'))->assertOk()
            ->assertJsonPath('data.counts.approvals', 1)
            ->assertJsonPath('data.approvals.0.choice.label', 'Interested')
            ->assertJsonPath('data.approvals.0.subject', 'Re: Quick question about Sunset Resort 1');
        $this->assertStringContainsString('Can you show me a demo?', $review->json('data.approvals.0.reply.text'));
        $this->assertStringNotContainsString('wrote:', $review->json('data.approvals.0.reply.text'));
        $this->assertStringContainsString('Thursday 3 PM', $review->json('data.approvals.0.text'));

        // Approve with an edit.
        $this->postJson(route('outreach.aiflows.draftAction'), [
            'id' => $draft->id,
            'action' => 'send',
            'text' => "Hi,\n\nSure. Does Friday 10 AM work for a 15-minute call?\n\nJohn",
        ])->assertOk()->assertJsonPath('success', true);

        // It still waits for its random delay (10 minutes after it was written).
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        $this->at('2026-12-02 09:11:00');
        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $answer = FakeAiFlowMailer::$sent[1];
        $this->assertSame('Re: Quick question about Sunset Resort 1', $answer['subject']);
        $this->assertSame('reply1@resort.test', $answer['inReplyTo']);
        $this->assertStringContainsString('Friday 10 AM', $answer['body']);
        $this->assertStringNotContainsString('Thursday', $answer['body']);
        $this->assertStringContainsString('/outreach-unsubscribe?t=', $answer['body']);

        $this->tick();
        $run->refresh();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('Answered', $run->endReason);
        $this->assertNull($run->activeLeadId);

        // The timeline tells the story.
        $timeline = $this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->assertOk();
        $types = collect($timeline->json('data.events'))->pluck('type')->all();
        foreach (['enter', 'sent', 'reply', 'branch', 'draft', 'approved', 'end'] as $type) {
            $this->assertContains($type, $types);
        }
        $choice = collect($timeline->json('data.events'))->first(function ($event) {
            return $event['type'] === 'branch' && $event['kind'] === 'decision';
        });
        $this->assertTrue($choice['ai']);
        $this->assertStringContainsString('Interested', $choice['summary']);

        // And the numbers.
        $this->getJson(route('outreach.aiflows.get', ['id' => $run->flowId]))->assertOk()
            ->assertJsonPath('data.stats.totals.sent', 2)
            ->assertJsonPath('data.stats.totals.finished', 1);
    }

    public function test_review_can_write_again_or_skip_and_try_it_shows_the_ai_answer(): void
    {
        $this->sendingSettings($this->withClaude());
        $this->fakeClaude(['branch' => 'interested', 'reason' => 'Wants a demo.', 'optOut' => false], "Hi,\n\nShorter answer.\n\nJohn");
        $this->decisionFlow('approve', 10);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->at('2026-12-01 12:00:00');
        $this->reply($lead, 'Interesting, show me.');
        $this->tick();

        $draft = OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->firstOrFail();
        $this->actingAs($this->admin());

        $this->postJson(route('outreach.aiflows.draftAction'), ['id' => $draft->id, 'action' => 'rewrite', 'note' => 'Shorter please'])
            ->assertOk()->assertJsonPath('data.bodyText', "Hi,\n\nShorter answer.\n\nJohn");
        $this->assertSame(['decide', 'reply', 'reply'], $this->aiCalls);
        $this->assertSame(OutreachFlowDraft::STATUS_APPROVAL, $draft->fresh()->status);

        $this->postJson(route('outreach.aiflows.draftAction'), ['id' => $draft->id, 'action' => 'skip'])->assertOk();
        $this->assertSame(OutreachFlowDraft::STATUS_SKIPPED, $draft->fresh()->status);
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, OutreachFlowRun::query()->first()->status);
        $this->postJson(route('outreach.aiflows.draftAction'), ['id' => $draft->id, 'action' => 'send', 'text' => 'Hi'])->assertStatus(422);

        $this->at('2026-12-02 12:00:00');
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        // "Try it" on an AI decision step, with a sample reply.
        $this->postJson(route('outreach.aiflows.try'), [
            'kind' => 'decision',
            'data' => json_encode(['instruction' => '', 'branches' => [['key' => 'interested', 'label' => 'Interested', 'description' => '']]]),
            'sampleReply' => 'Can I see a demo?',
        ])->assertOk()->assertJsonPath('data.title', 'The AI picks "Interested"');

        // "Try it" on a written email fills in a sample business, with no AI.
        $this->postJson(route('outreach.aiflows.try'), [
            'kind' => 'send',
            'data' => json_encode(['mode' => 'write', 'subject' => 'Hello {business_name}', 'body' => 'Hi {business_name}!']),
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertSame(['decide', 'reply', 'reply', 'decide'], $this->aiCalls);
    }

    public function test_an_ai_reply_set_to_go_on_its_own_waits_its_random_delay(): void
    {
        $this->sendingSettings($this->withClaude());
        $this->fakeClaude(['branch' => 'interested', 'reason' => 'Asked the price.', 'optOut' => false], "Hi,\n\nIt is 1,500 pesos a month.\n\nJohn");
        $this->decisionFlow('auto', 20);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();

        $this->at('2026-12-01 11:00:00');
        $this->reply($lead, 'How much is it?', ['inReplyTo' => FakeAiFlowMailer::$sent[0]['messageId']]);
        $this->tick();

        $draft = OutreachFlowDraft::query()->where('kind', 'ai_reply')->firstOrFail();
        $this->assertSame(OutreachFlowDraft::STATUS_READY, $draft->status);
        $this->assertSame('2026-12-01 11:20', $draft->sendAfter->format('Y-m-d H:i'));
        $this->assertSame(OutreachFlowRun::STATUS_ACTIVE, OutreachFlowRun::query()->first()->status);

        $this->at('2026-12-01 11:10:00');
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        $this->at('2026-12-01 11:21:00');
        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $this->assertStringContainsString('1,500 pesos a month', FakeAiFlowMailer::$sent[1]['body']);
    }

    public function test_no_reply_in_time_takes_the_no_reply_path_with_a_follow_up_in_the_thread(): void
    {
        $this->sendingSettings();
        $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 3, false,
                [FlowStarters::end('s4', 'Replied')],
                [FlowStarters::send('s5', ['body' => 'Just checking in, {business_name}.', 'thread' => 'reply']), FlowStarters::end('s6', 'No reply')]
            ),
        ]);
        $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();

        $this->at('2026-12-03 10:00:00');
        $this->tick();
        $this->assertSame(0, OutreachFlowDraft::query()->where('nodeId', 's5')->count());

        $this->at('2026-12-04 10:01:00');
        $this->tick();
        $this->assertSame(1, OutreachFlowDraft::query()->where('nodeId', 's5')->count());
        $this->assertTrue(OutreachFlowEvent::query()->where('type', 'branch')->where('branch', 'no_reply')->exists());

        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $follow = FakeAiFlowMailer::$sent[1];
        $this->assertSame('Re: Quick question about Sunset Resort 1', $follow['subject']);
        $this->assertSame(FakeAiFlowMailer::$sent[0]['messageId'], $follow['inReplyTo']);
        $this->assertContains(FakeAiFlowMailer::$sent[0]['messageId'], $follow['references']);
        $this->assertStringContainsString('Just checking in, Sunset Resort 1.', $follow['body']);
        $this->assertTrue((bool) OutreachEmailLog::query()->orderByDesc('id')->first()->isFollowUp);

        $this->tick();
        $run = OutreachFlowRun::query()->first();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('No reply', $run->endReason);
    }

    // ==================== safety inside flows ====================

    public function test_the_daily_limit_and_the_do_not_email_list_hold_inside_flows(): void
    {
        $settings = $this->sendingSettings(['warmupEnabled' => false, 'dailySendCap' => 2]);
        $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 1, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up, {business_name}.']),
            FlowStarters::end('s5'),
        ]);
        $leads = [];
        for ($n = 1; $n <= 5; $n++) {
            $leads[$n] = $this->lead($n);
        }
        OutreachSuppression::record($this->admin()->id, $leads[1]->email, OutreachSuppression::REASON_UNSUBSCRIBED);

        // Only as many go in a day as the daily limit, and never a blocked address.
        $this->tick();
        $this->assertSame([(int) $leads[2]->id, (int) $leads[3]->id], OutreachFlowRun::query()->orderBy('leadId')->pluck('leadId')->map(function ($id) {
            return (int) $id;
        })->all());
        $this->assertSame(0, OutreachFlowRun::query()->where('leadId', $leads[1]->id)->count());

        // An address blocked after its email was ready is not emailed; its run stops.
        OutreachSuppression::record($this->admin()->id, $leads[3]->email, OutreachSuppression::REASON_UNSUBSCRIBED);
        $this->sendOne();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $this->assertSame($leads[2]->email, FakeAiFlowMailer::$sent[0]['to']);
        $stopped = OutreachFlowRun::query()->where('leadId', $leads[3]->id)->first();
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $stopped->status);
        $this->assertStringContainsString('do-not-email', $stopped->endReason);

        // Nobody else goes in today: the day's room is used.
        $this->tick();
        $this->assertSame(2, OutreachFlowRun::query()->count());

        // Next day: lead 2's follow-up and two new leads are ready, but only 2 emails may go.
        $this->at('2026-12-02 10:01:00');
        $this->tick();
        $this->assertSame(2, OutreachFlowRun::query()->where('startedAt', '>=', '2026-12-02 00:00:00')->count());
        $this->assertSame(3, OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_READY)->count());

        for ($i = 0; $i < 4; $i++) {
            $this->sendOne();
        }
        $today = collect(FakeAiFlowMailer::$sent)->slice(1)->values();
        $this->assertCount(2, $today);
        // The follow-up goes before first emails.
        $this->assertSame('Re: Quick question about Sunset Resort 2', $today[0]['subject']);
        $this->assertSame(2, OutreachEmailLog::query()->where('sentAt', '>=', '2026-12-02 00:00:00')->count());
    }

    public function test_unsubscribe_and_stop_replies_end_the_flow_and_block_the_address(): void
    {
        $this->sendingSettings($this->withClaude());
        // For the Tagalog reply the AI is the one that sees "please take me off".
        $this->fakeClaude(['branch' => 'other', 'reason' => 'They want to be removed.', 'optOut' => true]);
        $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 3, false,
                [FlowStarters::decision('s4', '', [['key' => 'interested', 'label' => 'Interested', 'description' => '']], [
                    'interested' => [FlowStarters::end('s5')],
                ])],
                [FlowStarters::send('s6', ['body' => 'Following up.']), FlowStarters::end('s7')]
            ),
        ]);
        $one = $this->lead(1);
        $two = $this->lead(2);
        $three = $this->lead(3);

        $this->tick();
        $this->sendOne();
        $this->sendOne();
        $this->sendOne();
        $this->assertCount(3, FakeAiFlowMailer::$sent);
        $this->tick();

        $this->at('2026-12-01 14:00:00');
        $this->reply($one, '', ['subject' => 'unsubscribe']);
        $this->reply($two, "Please remove me from your list.\n\nThanks");
        $this->reply($three, 'Pakitanggal na lang po kami sa listahan ninyo, salamat.');
        $this->tick();

        foreach ([$one, $two, $three] as $lead) {
            $run = OutreachFlowRun::query()->where('leadId', $lead->id)->first();
            $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $run->status, $lead->email);
            $this->assertTrue(OutreachSuppression::blocks($this->admin()->id, $lead->email), $lead->email);
            $this->assertSame(OutreachLead::OUTREACH_UNSUBSCRIBED, $lead->fresh()->outreachStatus, $lead->email);
        }
        // The plain "remove me" never reached the AI; only the Tagalog one did.
        $this->assertSame(['decide'], $this->aiCalls);

        $this->at('2026-12-05 10:00:00');
        $this->tick();
        $this->sendOne();
        $this->sendOne();
        $this->assertCount(3, FakeAiFlowMailer::$sent);
    }

    public function test_one_live_run_per_lead_and_a_gap_between_flow_emails(): void
    {
        $settings = $this->sendingSettings();
        $first = $this->flow([$this->start(), $this->email1(), FlowStarters::send('s3', ['body' => 'One more thing.']), FlowStarters::end('s4')]);
        $second = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')], ['name' => 'Second flow']);
        $lead = $this->lead(1);

        $this->tick();
        $this->assertSame(1, OutreachFlowRun::query()->where('leadId', $lead->id)->count());
        $this->assertSame((int) $first->id, (int) OutreachFlowRun::query()->first()->flowId);

        // The database refuses a second live run for the same lead.
        $engine = new FlowEngine($settings);
        $this->assertNull($engine->startRun($second, FlowGraph::from($second->graph), $lead->fresh()));

        $this->sendOne();
        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $draft = OutreachFlowDraft::query()->where('nodeId', 's3')->firstOrFail();
        $this->assertSame('2026-12-01 10:30', $draft->sendAfter->format('Y-m-d H:i'));

        $this->at('2026-12-01 10:31:00');
        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $this->assertSame('Re: Quick question about Sunset Resort 1', FakeAiFlowMailer::$sent[1]['subject']);
    }

    public function test_a_reply_during_a_wait_stops_the_flow_and_cancels_what_was_next(): void
    {
        $this->sendingSettings();
        $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 2, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up.']),
            FlowStarters::end('s5'),
        ]);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();

        $this->at('2026-12-01 15:00:00');
        $this->reply($lead, 'Thanks, I will look at it.');
        $this->tick();

        $run = OutreachFlowRun::query()->first();
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $run->status);
        $this->assertStringContainsString('They replied', $run->endReason);
        $this->assertTrue(OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_NOTIFY)->exists());

        $this->at('2026-12-04 10:00:00');
        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
    }

    public function test_the_when_they_reply_rule_can_send_the_lead_to_a_step(): void
    {
        $this->sendingSettings();
        $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 1, false,
                [FlowStarters::mark('s4', ['notify' => true, 'message' => 'They replied', 'interest' => 'interested', 'stage' => 'Talking']), FlowStarters::end('s5', 'Handed over')],
                [FlowStarters::wait('s6', 3, 'days'), FlowStarters::send('s7', ['body' => 'Following up.']), FlowStarters::end('s8')]
            ),
        ], ['replyRule' => OutreachFlow::REPLY_GOTO, 'replyTarget' => 's4']);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $this->at('2026-12-02 10:01:00');
        $this->tick();
        $this->assertSame('s6', OutreachFlowRun::query()->first()->currentNodeId);

        // A late reply during the 3-day wait goes to "Notify me / mark".
        $this->at('2026-12-03 09:00:00');
        $this->reply($lead, 'Sorry for the late reply. Yes, interested.');
        $this->tick();

        $run = OutreachFlowRun::query()->first();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('Handed over', $run->endReason);
        $lead->refresh();
        $this->assertSame('interested', $lead->interestStatus);
        $this->assertSame('Talking', $lead->flowStage);

        $this->actingAs($this->admin());
        $this->getJson(route('outreach.aiflows.reviewData'))->assertOk()
            ->assertJsonPath('data.counts.notices', 1)
            ->assertJsonPath('data.notices.0.text', 'Sunset Resort 1: They replied');
    }

    public function test_when_the_ai_keeps_failing_the_lead_waits_for_you_to_pick_the_path(): void
    {
        $this->sendingSettings($this->withClaude());
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Overloaded']], 500)]);
        $this->decisionFlow();
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $this->at('2026-12-01 12:00:00');
        $this->reply($lead, 'Not for us, thanks.');

        $this->tick();
        $this->assertSame(OutreachFlowRun::STATUS_ACTIVE, OutreachFlowRun::query()->first()->status);
        $this->at('2026-12-01 12:06:00');
        $this->tick();
        $this->at('2026-12-01 12:17:00');
        $this->tick();

        $run = OutreachFlowRun::query()->first();
        $this->assertSame(OutreachFlowRun::STATUS_NEEDS_YOU, $run->status);
        $this->assertSame('s4', $run->currentNodeId);

        $this->actingAs($this->admin());
        $this->getJson(route('outreach.aiflows.reviewData'))->assertOk()
            ->assertJsonPath('data.counts.needsYou', 1)
            ->assertJsonPath('data.needsYou.0.branches.no', 'Not interested');

        $this->postJson(route('outreach.aiflows.runAction'), ['runId' => $run->id, 'action' => 'branch', 'branch' => 'no'])
            ->assertOk()->assertJsonPath('success', true);
        $this->tick();

        $run->refresh();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('Not interested', $run->endReason);
        $this->assertSame('not_interested', $lead->fresh()->interestStatus);
    }

    public function test_stop_replies_are_recognised_without_the_ai(): void
    {
        foreach (['unsubscribe', 'STOP', 'Please remove me from your list.', 'Do not email me again.', 'This is spam', 'Wag niyo na akong i-email'] as $text) {
            $this->assertTrue(FlowText::looksLikeOptOut($text), $text);
        }
        foreach (['Can our guests unsubscribe from your app?', 'How much is it?', 'Stop by our resort sometime!', 'Not interested, thanks.'] as $text) {
            $this->assertFalse(FlowText::looksLikeOptOut($text), $text);
        }
    }

    // ==================== the old Email Flow sequence ====================

    public function test_the_old_sequence_moves_into_one_email_flow_and_only_flows_send(): void
    {
        $this->sendingSettings();
        $one = $this->template(1);
        $two = $this->template(2, ['waitDays' => 3]);
        $import = base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_14_160010_import_email_sequences_into_flows.php');
        $move = base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_14_160020_fold_email_flow_into_flows.php');

        // 160010 (already run on production) made an OFF copy.
        (require $import)->up();
        (require $import)->up();
        $this->assertSame(1, OutreachFlow::query()->count());
        $copy = OutreachFlow::query()->firstOrFail();
        $this->assertSame('My Email Flow emails', $copy->name);
        $this->assertSame(OutreachFlow::STATUS_OFF, $copy->status);

        // With no flow on, nothing sends any more: the old sequence is gone.
        $a = $this->lead(1);
        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);

        // 160020 turns that untouched copy into "Email Flow", on (sending was on). No duplicate.
        (require $move)->up();
        (require $move)->up();
        $this->assertSame(1, OutreachFlow::query()->count());
        $flow = OutreachFlow::query()->firstOrFail();
        $this->assertSame((int) $copy->id, (int) $flow->id);
        $this->assertSame('Email Flow', $flow->name);
        $this->assertSame('email_flow', $flow->source);
        $this->assertSame(OutreachFlow::STATUS_ON, $flow->status);

        $graph = FlowGraph::from($flow->graph)->validate(['templates' => [
            $one->id => ['subject' => $one->subjectTemplate],
            $two->id => ['subject' => ''],
        ]]);
        $this->assertTrue($graph->isValid(), json_encode($graph->errors()));
        $this->assertSame([(int) $one->id, (int) $two->id], array_map(function ($send) use ($graph) {
            return (int) $graph->node($send['id'])['data']['templateId'];
        }, $graph->mainSends()));
        $waits = array_values(array_filter($graph->nodes(), function ($node) {
            return $node['kind'] === 'wait_reply';
        }));
        $this->assertSame([3, 14], array_map(function ($node) {
            return (int) $node['data']['amount'];
        }, $waits));

        // Lead A goes in as a new lead and gets Email 1 from the flow.
        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $this->assertSame($a->email, FakeAiFlowMailer::$sent[0]['to']);
        $this->assertSame('Quick question about Sunset Resort 1', FakeAiFlowMailer::$sent[0]['subject']);
        $this->assertNotNull(OutreachEmailLog::query()->firstOrFail()->flowRunId);

        // Flow off: nothing goes, not even A's follow-up.
        $flow->update(['status' => OutreachFlow::STATUS_OFF]);
        $this->at('2026-12-04 10:05:00');
        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
    }

    // ==================== weekends ====================

    public function test_a_flow_set_to_send_nothing_on_weekends_keeps_its_emails_until_monday(): void
    {
        // (sending days in Settings are every day here: only the flow's own rule holds them)
        $this->sendingSettings();
        $this->at('2026-12-19 10:00:00'); // Saturday
        $email = $this->email1();
        $email['data']['approval'] = 'approve';
        $this->flow([$this->start(), $email, FlowStarters::end('s3')], ['weekends' => OutreachFlow::WEEKENDS_NO_SEND]);
        $this->lead(1);

        // the flow still runs: the lead goes in and the email waits for my OK
        $this->tick();
        $this->assertSame(1, OutreachFlowRun::query()->count());
        $draft = OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->firstOrFail();

        // approved on Saturday: ready, but it does not go out
        $said = (new FlowEngine(OutreachSetting::query()->where('usersId', $this->admin()->id)->first()))->approve($draft, null, null);
        $this->assertTrue($said['ok']);
        $this->assertStringContainsString('sends no emails on weekends, so it goes out from Monday', $said['message']);
        $this->sendOne();
        $this->assertSame(OutreachFlowDraft::STATUS_READY, $draft->fresh()->status);
        $this->assertCount(0, FakeAiFlowMailer::$sent);

        $this->at('2026-12-20 16:00:00'); // Sunday
        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);

        $this->at('2026-12-21 08:00:00'); // Monday
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
    }

    public function test_a_flow_set_to_pause_on_weekends_does_nothing_until_monday(): void
    {
        $this->sendingSettings();
        $this->at('2026-12-18 10:00:00'); // Friday
        $flow = $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 1, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up.']),
            FlowStarters::end('s5'),
        ], ['weekends' => OutreachFlow::WEEKENDS_PAUSE]);
        $first = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $run = OutreachFlowRun::query()->where('leadId', $first->id)->first();
        $this->assertSame('s3', $run->currentNodeId);

        // Saturday: the wait is over, but nothing moves and nobody new goes in
        $this->at('2026-12-19 11:00:00');
        $second = $this->lead(2);
        $this->tick();
        $this->sendOne();
        $this->assertSame('s3', $run->fresh()->currentNodeId);
        $this->assertNull(OutreachFlowRun::query()->where('leadId', $second->id)->first());
        $this->assertSame(0, OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_READY)->count());
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        // Monday: it carries on: the follow-up, and the new lead's first email
        $this->at('2026-12-21 09:00:00');
        $this->tick();
        $this->sendOne();
        $this->at('2026-12-21 09:45:00');
        $this->sendOne();
        $this->assertNotNull(OutreachFlowRun::query()->where('leadId', $second->id)->first());
        $this->assertCount(3, FakeAiFlowMailer::$sent);
        $toFirst = array_values(array_filter(FakeAiFlowMailer::$sent, function ($sent) use ($first) {
            return $sent['to'] === $first->email;
        }));
        $this->assertCount(2, $toFirst);
        $this->assertStringContainsString('Following up.', $toFirst[1]['body']);

        // The editor saves the rule; the list shows it; anything else is refused
        $this->actingAs($this->admin());
        $graph = $flow->fresh()->graph;
        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $graph, 'weekends' => 'nosend'])
            ->assertOk()->assertJsonPath('data.flow.weekends', 'nosend')->assertJsonPath('data.flow.weekendsLabel', 'No emails on weekends');
        $this->assertSame(OutreachFlow::WEEKENDS_NO_SEND, $flow->fresh()->weekends);
        $this->getJson(route('outreach.aiflows.data'))->assertOk()->assertJsonPath('data.flows.0.weekendsLabel', 'No emails on weekends');
        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $graph, 'weekends' => 'sometimes'])
            ->assertStatus(422)->assertJsonPath('message', 'Pick what the flow does on weekends.');
        // a save without it keeps it
        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $graph])->assertOk();
        $this->assertSame(OutreachFlow::WEEKENDS_NO_SEND, $flow->fresh()->weekends);
    }

    // ==================== reading times ====================

    /** Sending hours 8:30-17:00 on weekdays, as an account usually has them. */
    private function officeHours(array $over = []): OutreachSetting
    {
        return $this->sendingSettings(array_merge(['sendWindowStart' => '08:30:00', 'sendWindowEnd' => '17:00:00', 'sendDays' => '1,2,3,4,5'], $over));
    }

    private function readingFlow(array $steps = null, array $over = []): OutreachFlow
    {
        return $this->flow($steps ?? [$this->start(), $this->email1(), FlowStarters::end('s3')], array_merge(['sendTimes' => OutreachFlow::SEND_READING], $over));
    }

    private function between(Carbon $at, string $from, string $to): void
    {
        $clock = $at->copy()->timezone('Asia/Manila')->format('H:i');
        $this->assertTrue($clock >= $from && $clock <= $to, 'Expected a time from ' . $from . ' to ' . $to . ', got ' . $clock . '.');
    }

    public function test_each_kind_of_business_gets_its_reading_time(): void
    {
        $kinds = [
            'Beach Resort' => 'stay', 'resort_hotel' => 'stay', 'Pension House' => 'stay',
            'Dental Clinic' => 'health', 'veterinary_care' => 'health', 'Pharmacy' => 'health',
            'Coffee shop' => 'food', 'restaurant' => 'food', 'meal_takeaway' => 'food', 'Resto Bar' => 'food',
            'Barber shop' => 'beauty', 'Gym' => 'beauty', 'Nail salon' => 'beauty',
            'Law firm' => 'office', 'Real estate agency' => 'office',
            'Hardware store' => 'shop', 'Car wash' => 'shop',
            'Barangay hall' => 'other', '' => 'other',
        ];
        foreach ($kinds as $kind => $group) {
            $this->assertSame($group, SendTime::groupOfText($kind), $kind);
        }

        // the AI's kind of business first, Google's type when the AI's says nothing
        $this->assertSame('food', SendTime::groupOf($this->lead(1, ['aiCategory' => 'Restaurant', 'category' => 'lodging'])));
        $this->assertSame('health', SendTime::groupOf($this->lead(2, ['aiCategory' => 'Something odd', 'category' => 'dentist'])));
        $this->assertSame('other', SendTime::groupOf($this->lead(3)));
    }

    public function test_a_flow_at_reading_times_sends_the_first_email_in_the_lead_s_reading_time(): void
    {
        $settings = $this->officeHours();
        $this->readingFlow();
        $this->lead(1, ['category' => 'resort_hotel']);

        // Tuesday 10:00: the email is ready, for a minute in tomorrow's reading time
        $this->tick();
        $draft = OutreachFlowDraft::query()->firstOrFail();
        $at = Carbon::parse($draft->sendAfter, 'Asia/Manila');
        $this->assertSame('2026-12-02', $at->toDateString());
        $this->between($at, '05:30', '07:15');
        $event = OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_DRAFT)->firstOrFail();
        $this->assertSame('Email ready. Goes out tomorrow ' . $at->format('g:i A')
            . ", in the lead's reading time (Resorts, hotels and places to stay: 5:30 AM to 7:30 AM, a starting guess).", $event->summary);
        $this->assertSame("Waiting for the lead's reading time: tomorrow " . $at->format('g:i A') . '.', OutreachFlowRun::query()->first()->note);

        // in the sending hours, but not its time
        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);

        // the sending gate opens at the first reading time, before the sending hours
        $this->at('2026-12-02 05:29:00');
        $window = (new OutreachDecisionService($settings->fresh()))->evaluateWindow();
        $this->assertFalse($window['allowed']);
        $this->assertSame('2026-12-02 05:30', $window['nextEligibleAt']->format('Y-m-d H:i'));
        $this->at('2026-12-02 05:30:00');
        $this->assertTrue((new OutreachDecisionService($settings->fresh()))->evaluateWindow()['allowed']);

        $this->travelTo($at->copy()->subMinute());
        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);
        $this->travelTo($at);
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
    }

    public function test_an_email_that_missed_its_reading_time_goes_first_in_the_next_one(): void
    {
        $this->officeHours();
        $this->readingFlow();
        $this->lead(1, ['category' => 'resort_hotel']);
        $this->tick();
        $draft = OutreachFlowDraft::query()->firstOrFail();
        $draft->update(['sendAfter' => '2026-12-02 06:00:00']);   // say the daily limit was spent then

        // Wednesday 9:00: in the sending hours, after the resorts' reading time
        $this->at('2026-12-02 09:00:00');
        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);
        $this->assertSame('2026-12-03 05:30', $draft->fresh()->sendAfter->format('Y-m-d H:i'));
        $this->assertSame("Waiting for the lead's reading time: tomorrow 5:30 AM.", OutreachFlowRun::query()->first()->note);

        $this->at('2026-12-03 05:30:00');
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
    }

    public function test_a_flow_at_sending_hours_sends_as_before_and_opens_no_reading_times(): void
    {
        $settings = $this->officeHours();
        $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')], ['sendTimes' => OutreachFlow::SEND_HOURS]);
        $this->lead(1, ['category' => 'resort_hotel']);

        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $this->assertSame('Email ready. Goes out at the next free sending minute.',
            OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_DRAFT)->value('summary'));

        $this->at('2026-12-02 06:00:00');
        $window = (new OutreachDecisionService($settings->fresh()))->evaluateWindow();
        $this->assertFalse($window['allowed']);
        $this->assertSame(OutreachDecisionService::REASON_OUTSIDE_HOURS, $window['reason']);
        $this->assertSame('2026-12-02 08:30', $window['nextEligibleAt']->format('Y-m-d H:i'));
    }

    public function test_replies_to_people_who_wrote_back_keep_to_the_sending_hours(): void
    {
        $this->officeHours($this->withClaude());
        $this->fakeClaude(['branch' => 'interested', 'reason' => 'Asked the price.', 'optOut' => false], "Hi,\n\nIt is 1,500 pesos a month.\n\nJohn");
        $this->decisionFlow('auto', 10)->update(['sendTimes' => OutreachFlow::SEND_READING]);
        $lead = $this->lead(1, ['category' => 'resort_hotel']);

        $this->tick();
        $this->travelTo(Carbon::parse(OutreachFlowDraft::query()->firstOrFail()->sendAfter, 'Asia/Manila'));
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        // they answer at 7:20; the AI's reply is due at 7:30, before the sending hours
        $this->at('2026-12-02 07:20:00');
        $this->reply($lead, 'How much is it?', ['inReplyTo' => FakeAiFlowMailer::$sent[0]['messageId']]);
        $this->tick();
        $draft = OutreachFlowDraft::query()->where('kind', 'ai_reply')->firstOrFail();
        $this->assertSame('2026-12-02 07:30', $draft->sendAfter->format('Y-m-d H:i'));

        // 7:35: the gate is open (other kinds' reading times), the reply waits for 8:30
        $this->at('2026-12-02 07:35:00');
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $this->assertSame('2026-12-02 08:30', $draft->fresh()->sendAfter->format('Y-m-d H:i'));

        $this->at('2026-12-02 08:30:00');
        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $this->assertStringContainsString('1,500 pesos a month', FakeAiFlowMailer::$sent[1]['body']);
    }

    public function test_the_picked_time_skips_days_the_flow_sends_nothing(): void
    {
        $this->officeHours(['sendDays' => '1,2,3,4,5,6,7']);
        $this->readingFlow(null, ['weekends' => OutreachFlow::WEEKENDS_NO_SEND]);
        $this->lead(1, ['aiCategory' => 'Dental Clinic']);

        $this->at('2026-12-04 10:00:00'); // Friday
        $this->tick();
        $at = Carbon::parse(OutreachFlowDraft::query()->firstOrFail()->sendAfter, 'Asia/Manila');
        $this->assertSame('2026-12-07', $at->toDateString()); // Monday
        $this->between($at, '05:30', '07:15');
    }

    public function test_an_email_approved_after_its_reading_time_goes_in_the_next_one(): void
    {
        $this->officeHours();
        $email = $this->email1();
        $email['data']['approval'] = 'approve';
        $this->readingFlow([$this->start(), $email, FlowStarters::end('s3')]);
        $this->lead(1, ['category' => 'resort_hotel']);

        $this->tick();
        $this->assertSame("Email ready. Waiting for your OK, then it goes out in the lead's reading time (Resorts, hotels and places to stay: 5:30 AM to 7:30 AM, a starting guess).",
            OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_DRAFT)->value('summary'));
        $draft = OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->firstOrFail();

        $this->at('2026-12-02 15:00:00');
        $said = (new FlowEngine(OutreachSetting::query()->where('usersId', $this->admin()->id)->first()))->approve($draft, null, null);
        $this->assertSame("Approved. It goes out tomorrow 5:30 AM, in the lead's reading time (within your daily limit).", $said['message']);
        $this->assertSame('2026-12-03 05:30', $draft->fresh()->sendAfter->format('Y-m-d H:i'));
        $this->assertSame("Approved. Goes out tomorrow 5:30 AM, in the lead's reading time.", OutreachFlowRun::query()->first()->note);

        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);
        $this->at('2026-12-03 05:31:00');
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
    }

    public function test_reading_times_are_learned_from_the_opens_of_each_kind_of_business(): void
    {
        $this->officeHours();
        $open = function (int $n, string $sent, string $opened) {
            $lead = $this->lead($n, ['category' => 'restaurant']);
            OutreachEmailLog::create([
                'usersId' => $lead->usersId, 'leadId' => $lead->id, 'subjectUsed' => 'Hello', 'bodyUsed' => '<p>Hi</p>',
                'status' => OutreachEmailLog::STATUS_SENT, 'sentAt' => $sent, 'openedAt' => $opened, 'openCount' => 1,
                'openTracked' => true, 'delete_status' => 'active',
            ]);
        };

        // restaurant owners open at lunch, 13:20 to 13:53; one open came a minute after
        // sending (a mail app fetching pictures) and does not count
        for ($i = 0; $i < 11; $i++) {
            $open($i + 1, '2026-11-20 07:45:00', '2026-11-' . (20 + $i % 5) . ' 13:' . (20 + $i * 3) . ':00');
        }
        $open(20, '2026-11-25 08:00:00', '2026-11-25 08:01:00');

        $food = (new SendTime(OutreachSetting::query()->first()))->windows()['food'];
        $this->assertFalse($food['learned']);
        $this->assertSame(11, $food['opens']);
        $this->assertSame('7:30 AM to 9:30 AM', $food['text']);

        $open(12, '2026-11-26 07:45:00', '2026-11-26 13:53:00');
        $food = (new SendTime(OutreachSetting::query()->first()))->windows()['food'];
        $this->assertTrue($food['learned']);
        $this->assertSame(12, $food['opens']);
        $this->assertSame('12:00 PM to 2:00 PM', $food['text']);
        $this->assertFalse((new SendTime(OutreachSetting::query()->first()))->windows()['stay']['learned']);

        // a restaurant's email now goes at lunch
        $this->readingFlow();
        $this->lead(30, ['category' => 'restaurant', 'email' => 'owner@newresto.test']);
        $this->tick();
        $draft = OutreachFlowDraft::query()->firstOrFail();
        $this->assertStringContainsString('Restaurants, cafés and bars: 12:00 PM to 2:00 PM, learned from 12 opens',
            OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_DRAFT)->value('summary'));
        $this->assertSame('2026-12-01', $draft->sendAfter->toDateString());
        $this->between($draft->sendAfter, '12:00', '13:45');
    }

    public function test_the_flow_editor_saves_when_emails_go_out_and_shows_the_reading_times(): void
    {
        $this->sendingSettings();
        $this->actingAs($this->admin());
        $flow = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')], ['status' => OutreachFlow::STATUS_OFF]);
        $graph = $flow->graph;

        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $graph, 'sendTimes' => 'reading'])
            ->assertOk()->assertJsonPath('data.flow.sendTimes', 'reading')->assertJsonPath('data.flow.sendTimesLabel', 'At reading times');
        $this->assertTrue($flow->fresh()->usesReadingTimes());
        $this->getJson(route('outreach.aiflows.data'))->assertOk()->assertJsonPath('data.flows.0.sendTimes', 'reading');
        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $graph, 'sendTimes' => 'whenever'])
            ->assertStatus(422)->assertJsonPath('message', "Pick when the flow's emails go out.");
        // a save without it keeps it
        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $graph])->assertOk();
        $this->assertTrue($flow->fresh()->usesReadingTimes());

        $this->get(route('outreach.aiflows.edit', ['id' => $flow->id]))->assertOk()
            ->assertSee("At each lead's reading time (the system picks)", false)
            ->assertSee('Resorts, hotels and places to stay')->assertSee('5:30 AM to 7:30 AM');
        $this->get(route('outreach.settings'))->assertOk()
            ->assertSee('Reading times (Asia/Manila)')->assertSee('Restaurants, cafés and bars')->assertSee('A starting guess');

        // a row from before (no choice stored) reads as reading times
        $this->assertTrue((new OutreachFlow())->usesReadingTimes());
    }

    // ==================== addresses as links ====================

    public function test_web_and_email_addresses_in_flow_emails_go_out_as_links_and_try_it_shows_them(): void
    {
        $this->sendingSettings();
        $this->at('2026-12-15 09:00:00');
        $body = "Hi {business_name},\n\nHere is an example: https://johntugare.com/demo. Or see www.touristguide.ph and anee.io.\n"
            . "Write to john@johntugare.com (or not: {unsubscribe_link})\n\nJohn";
        $this->flow([$this->start(), FlowStarters::send('s2', ['subject' => 'Quick question about {business_name}', 'body' => $body]), FlowStarters::end('s3')]);
        $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $sent = FakeAiFlowMailer::$sent[0]['body'];

        $this->assertStringContainsString('example: <a href="https://johntugare.com/demo">https://johntugare.com/demo</a>. Or', $sent);
        $this->assertStringContainsString('<a href="https://www.touristguide.ph">www.touristguide.ph</a>', $sent);
        $this->assertStringContainsString('<a href="https://anee.io">anee.io</a>.', $sent);
        $this->assertStringContainsString('<a href="mailto:john@johntugare.com">john@johntugare.com</a>', $sent);
        // the unsubscribe link written in the text is a link too; the footer one is not wrapped twice
        $this->assertMatchesRegularExpression('#\(or not: <a href="(http[^"]+/outreach-unsubscribe\?t=[a-f0-9]{32})">\1</a>\)#', $sent);
        $this->assertStringNotContainsString('<a href="<a', $sent);
        $this->assertSame(1, substr_count($sent, 'If you would rather not') + substr_count($sent, '(or not:'));
        // the kept copy is the email as it went (links, no open tracker picture)
        $kept = (string) OutreachEmailLog::query()->firstOrFail()->bodyUsed;
        $this->assertStringContainsString('<a href="https://www.touristguide.ph">www.touristguide.ph</a>', $kept);

        // "Try it" shows the same links (html) and the plain text
        $this->actingAs($this->admin());
        $try = $this->postJson(route('outreach.aiflows.try'), [
            'kind' => 'send',
            'data' => json_encode(['mode' => 'write', 'subject' => 'Hello {business_name}', 'body' => 'Book at https://anee.io/book?ref=lf&x=1, or email john@johntugare.com.']),
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertStringContainsString('<a href="https://anee.io/book?ref=lf&amp;x=1">https://anee.io/book?ref=lf&amp;x=1</a>, or email <a href="mailto:john@johntugare.com">john@johntugare.com</a>.', $try->json('data.html'));
        $this->assertSame('Book at https://anee.io/book?ref=lf&x=1, or email john@johntugare.com.', $try->json('data.text'));

        // Inbox replies (plain text) go out the same way
        $this->assertSame('<p>See <a href="https://johntugare.com">johntugare.com</a>.</p>', \App\Modules\OutreachEngine\Services\SpamScore::toHtml('See johntugare.com.'));
    }

    public function test_linkify_changes_only_addresses_in_text(): void
    {
        $same = [
            '<p><a href="https://x.com">https://x.com</a> and <img src="https://x.com/a.png" alt="www.x.com"></p>',
            '<p>e.g. Node.js 3.14 example.community a.m. U.S. 9.30am</p>',
            '<style>a{background:url(https://x.com/b.png)}</style><p>x</p>',
            '<p>https:// and www. alone</p>',
            '<p>No addresses here.</p>',
        ];
        foreach ($same as $html) {
            $this->assertSame($html, FlowText::linkify($html));
        }

        $this->assertSame(
            '<p>(see <a href="https://x.com/a">https://x.com/a</a>) and &quot;<a href="https://y.com">https://y.com</a>&quot; and &#039;<a href="https://anee.io">anee.io</a>&#039;</p>',
            FlowText::linkify('<p>(see https://x.com/a) and &quot;https://y.com&quot; and &#039;anee.io&#039;</p>')
        );
        $this->assertSame(
            '<p><a href="https://TouristGuide.ph/claim?x=1&amp;y=2">TouristGuide.ph/claim?x=1&amp;y=2</a>, <a href="https://x.com/path_(foo)">https://x.com/path_(foo)</a>!</p>',
            FlowText::linkify('<p>TouristGuide.ph/claim?x=1&amp;y=2, https://x.com/path_(foo)!</p>')
        );
        $once = FlowText::linkify('<p>Visit https://johntugare.com or mail me@johntugare.com.</p>');
        $this->assertSame('<p>Visit <a href="https://johntugare.com">https://johntugare.com</a> or mail <a href="mailto:me@johntugare.com">me@johntugare.com</a>.</p>', $once);
        $this->assertSame($once, FlowText::linkify($once));
    }

    // ==================== the open tracker ====================

    private function pixel(string $trackingId, string $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36')
    {
        return $this->withHeaders(['User-Agent' => $userAgent])->get('/outreach-open?t=' . $trackingId);
    }

    public function test_the_open_tracker_marks_a_flow_email_opened_and_shows_it(): void
    {
        $this->sendingSettings();
        $this->at('2026-12-15 09:00:00');
        $flow = $this->flow([$this->start(), $this->email1(), FlowStarters::handoff('s3')]);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $log = OutreachEmailLog::query()->firstOrFail();

        // The email carries the picture (its address has only the send's random id); the
        // copy kept here does not, so looking at it in the admin never counts as an open.
        $body = FakeAiFlowMailer::$sent[0]['body'];
        $this->assertMatchesRegularExpression('#<img src="[^"]*/outreach-open\?t=' . $log->trackingId . '" width="1" height="1" alt=""#', $body);
        $this->assertStringNotContainsString($lead->email, substr($body, strpos($body, '<img')));
        $this->assertTrue($log->openTracked);
        $this->assertStringNotContainsString('outreach-open', (string) $log->bodyUsed);
        $this->assertStringContainsString('/outreach-unsubscribe?t=', (string) $log->bodyUsed);

        // A mail scanner loading it right when the email arrives is not an open; the answer
        // is always the same tiny GIF, with no cookie and no caching.
        $this->at('2026-12-15 09:00:40');
        $hit = $this->pixel($log->trackingId)->assertOk();
        $this->assertSame('image/gif', $hit->headers->get('Content-Type'));
        $this->assertSame(base64_decode(\App\Modules\OutreachEngine\Services\OpenTracker::GIF), $hit->getContent());
        $this->assertStringContainsString('no-store', (string) $hit->headers->get('Cache-Control'));
        $this->assertEmpty($hit->headers->getCookies());
        $this->assertNull($log->fresh()->openedAt);

        // Opened two hours later, then again (from Apple Mail): one timeline line, two opens.
        $this->at('2026-12-15 11:00:00');
        $this->pixel($log->trackingId)->assertOk();
        $this->at('2026-12-15 12:30:00');
        $this->pixel(strtoupper($log->trackingId), 'Mozilla/5.0')->assertOk();
        $this->call('HEAD', '/outreach-open?t=' . $log->trackingId)->assertOk();

        $log->refresh();
        $this->assertSame('2026-12-15 11:00:00', (string) $log->openedAt);
        $this->assertSame('2026-12-15 12:30:00', (string) $log->lastOpenedAt);
        $this->assertSame(2, (int) $log->openCount);
        $opened = OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_OPENED)->get();
        $this->assertCount(1, $opened);
        $this->assertSame('s2', $opened[0]->nodeId);
        $this->assertSame((int) $log->id, (int) $opened[0]->emailLogId);
        $this->assertSame('Opened the email "Quick question about Sunset Resort 1".', $opened[0]->summary);

        // Unknown or broken ids get the same picture and change nothing.
        $this->pixel(str_repeat('a', 32))->assertOk();
        $this->pixel('not-an-id')->assertOk();
        $this->get('/outreach-open')->assertOk();

        // Shown in the flow (step, totals, list, the lead's row and timeline), the Inbox and Reports.
        $this->actingAs($this->admin());
        $this->getJson(route('outreach.aiflows.get', ['id' => $flow->id]))->assertOk()
            ->assertJsonPath('data.stats.totals.opened', 1)
            ->assertJsonPath('data.stats.nodes.s2.text', '1 sent · 1 opened');
        $this->getJson(route('outreach.aiflows.data'))->assertOk()->assertJsonPath('data.flows.0.opened', 1);
        $run = OutreachFlowRun::query()->firstOrFail();
        $this->getJson(route('outreach.aiflows.runs', ['id' => $flow->id, 'show' => 'all']))->assertOk()
            ->assertJsonPath('data.runs.0.opened', 1);
        $events = collect($this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->assertOk()->json('data.events'));
        $this->assertSame(2, $events->firstWhere('type', 'sent')['opens']);
        $this->assertNotNull($events->firstWhere('type', 'opened'));

        $conversation = \App\Modules\OutreachEngine\Models\OutreachConversation::query()->where('leadId', $lead->id)->firstOrFail();
        $entries = collect($this->getJson(route('mailbox.thread', ['conversationId' => $conversation->id]))->assertOk()->json('data.entries'));
        $this->assertSame(2, $entries->firstWhere('type', 'flow')['opens']);

        $report = $this->getJson(route('outreach.aiflows.report', ['range' => '7']))->assertOk();
        $report->assertJsonPath('data.kpis.tracked', 1)->assertJsonPath('data.kpis.opened', 1);
        $this->assertEquals(100, $report->json('data.kpis.openRate'));
        $this->assertSame(1, $report->json('data.steps.0.opened'));
    }

    public function test_with_the_open_tracker_off_emails_go_without_the_picture(): void
    {
        $settings = $this->sendingSettings(['trackOpens' => false]);
        $this->at('2026-12-15 09:00:00');
        $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $this->assertStringNotContainsString('outreach-open', FakeAiFlowMailer::$sent[0]['body']);
        $log = OutreachEmailLog::query()->firstOrFail();
        $this->assertFalse($log->openTracked);

        // its id (it is also in the unsubscribe link) cannot mark it opened
        $this->at('2026-12-15 11:00:00');
        $this->pixel($log->trackingId)->assertOk();
        $this->assertNull($log->fresh()->openedAt);
        $this->assertSame(0, OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_OPENED)->count());

        // Reports count opens only out of the emails that carried the picture.
        $this->actingAs($this->admin());
        $this->getJson(route('outreach.aiflows.report', ['range' => '7']))->assertOk()
            ->assertJsonPath('data.kpis.tracked', 0)->assertJsonPath('data.kpis.openRate', null);

        // Settings > Sending switches it (on here; a save without it turns it off).
        $form = [
            'llmProvider' => 'claude', 'smtpEncryption' => 'tls', 'imapEncryption' => 'ssl', 'dailySendCap' => 20,
            'sendWindowStart' => '08:30', 'sendWindowEnd' => '17:00', 'sendDays' => [1, 2, 3, 4, 5],
            'minDelayMinutes' => 3, 'maxDelayMinutes' => 17, 'defaultGridRadiusKm' => 30, 'minGridRadiusKm' => 0.25,
            'maxSubdivisionDepth' => 7, 'warmupStartCap' => 5, 'warmupIncrementPerDay' => 2,
        ];
        $this->postJson(route('outreach.settings.save'), $form + ['trackOpens' => '1'])->assertOk()->assertJsonPath('success', true);
        $this->assertTrue((bool) $settings->fresh()->trackOpens);
        $this->postJson(route('outreach.settings.save'), $form)->assertOk();
        $this->assertFalse((bool) $settings->fresh()->trackOpens);
    }

    // ==================== a flow works once it is on (2026-12-17) ====================
    // (the user: "now that the emails are working, make sure that the flows will work when i turn it on")

    public function test_one_email_per_address_and_the_do_not_email_list_never_holds_up_the_line(): void
    {
        $this->sendingSettings();
        $flow = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')]);

        // fifty leads on the do-not-email list at the front of the line used to fill every look
        for ($n = 1; $n <= 50; $n++) {
            $blocked = $this->lead($n);
            OutreachSuppression::record($this->admin()->id, (string) $blocked->email, OutreachSuppression::REASON_UNSUBSCRIBED);
        }
        // two listings of one business with one address, and another business
        $branch = $this->lead(51, ['email' => 'info@group.test', 'businessName' => 'Group Resort Bauang']);
        $other = $this->lead(52, ['email' => 'info@group.test', 'businessName' => 'Group Resort San Juan']);
        $third = $this->lead(53);

        $engine = new FlowEngine(OutreachSetting::query()->first());
        $this->assertSame(['count' => 2, 'why' => null], $engine->canEnter($flow));

        $this->tick();
        $this->assertSame([(int) $branch->id, (int) $third->id], OutreachFlowRun::query()->orderBy('leadId')->pluck('leadId')->map(function ($id) {
            return (int) $id;
        })->all());

        $this->sendOne();
        $this->at('2026-12-01 10:05:00');
        $this->sendOne();
        $this->assertSame(['info@group.test', $third->email], array_column(FakeAiFlowMailer::$sent, 'to'));

        // the other listing never goes in, and the page says why nobody can
        $this->at('2026-12-02 10:00:00');
        $this->tick();
        $this->assertFalse(OutreachFlowRun::query()->where('leadId', $other->id)->exists());
        $enter = $engine->canEnter($flow);
        $this->assertSame(0, $enter['count']);
        $this->assertStringContainsString('shares an address', $enter['why']);
        $this->actingAs($this->admin());
        $this->assertSame(0, $this->getJson(route('outreach.aiflows.data'))->assertOk()->json('data.flows.0.canEnter.count'));
    }

    public function test_a_lead_sharing_an_address_that_already_got_an_email_gets_no_first_email(): void
    {
        $this->sendingSettings();
        $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $first = $this->lead(1, ['email' => 'info@group.test']);
        $this->tick();

        // a second listing of the address came in after: its run was started by hand
        $second = $this->lead(2, ['email' => 'info@group.test']);
        $this->sendOne();
        $flow = OutreachFlow::query()->first();
        $engine = new FlowEngine(OutreachSetting::query()->first());
        $this->assertNotNull($engine->startRun($flow, FlowGraph::from($flow->graph), $second));
        $this->tick();
        $this->at('2026-12-01 11:00:00');
        $this->sendOne();

        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $run = OutreachFlowRun::query()->where('leadId', $second->id)->first();
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $run->status);
        $this->assertStringContainsString('same address', $run->endReason);
    }

    public function test_the_flows_page_says_when_no_lead_has_passed_the_email_check(): void
    {
        $this->sendingSettings();
        // its Start takes only checked addresses (the default)
        $flow = $this->flow([['id' => 's1', 'kind' => 'start', 'data' => []], $this->email1(), FlowStarters::end('s3')]);
        $this->lead(1);
        $this->lead(2);

        $enter = (new FlowEngine(OutreachSetting::query()->first()))->canEnter($flow);
        $this->assertSame(0, $enter['count']);
        $this->assertStringContainsString('2 leads fit its Start, but none has passed the email check', $enter['why']);

        // switching it on says so too
        $flow->update(['status' => OutreachFlow::STATUS_OFF]);
        $this->actingAs($this->admin());
        $message = $this->postJson(route('outreach.aiflows.switch'), ['id' => $flow->id, 'on' => 1])->assertOk()->json('message');
        $this->assertStringContainsString('no lead can go in yet', $message);

        OutreachLead::query()->where('placeId', 'ChIJaiflow1')->update(['isEmailValid' => true]);
        $this->assertSame(['count' => 1, 'why' => null], (new FlowEngine(OutreachSetting::query()->first()))->canEnter($flow->fresh()));
    }

    public function test_an_email_whose_sending_was_cut_off_is_never_sent_again_by_itself(): void
    {
        $settings = $this->sendingSettings();
        $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $lead = $this->lead(1);
        $this->tick();

        // the server restarted while it was sending: it stays "sending"
        $draft = OutreachFlowDraft::query()->firstOrFail();
        $draft->update(['status' => OutreachFlowDraft::STATUS_SENDING]);
        $this->at('2026-12-01 10:10:00');
        $this->tick();
        $this->assertSame(OutreachFlowDraft::STATUS_SENDING, $draft->fresh()->status);   // not yet: it may still be going

        $this->at('2026-12-01 10:20:00');
        $this->tick();
        $run = OutreachFlowRun::query()->firstOrFail();
        $this->assertSame(OutreachFlowRun::STATUS_NEEDS_YOU, $run->status);
        $this->assertStringContainsString('cut off', $run->note);
        $this->assertSame(OutreachFlowDraft::STATUS_FAILED, $draft->fresh()->status);
        $this->sendOne();
        $this->assertCount(0, FakeAiFlowMailer::$sent);

        // Try again sends it
        $this->assertTrue((new FlowEngine($settings))->retry($run)['ok']);
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        // cut off after it went: its log says so, and the flow carries on
        $two = $this->lead(2);
        $this->at('2026-12-02 10:00:00');
        $this->tick();
        $second = OutreachFlowDraft::query()->where('leadId', $two->id)->firstOrFail();
        $second->update(['status' => OutreachFlowDraft::STATUS_SENDING]);
        OutreachEmailLog::create([
            'usersId' => $this->admin()->id, 'leadId' => $two->id, 'subjectUsed' => 'Quick question about Sunset Resort 2', 'bodyUsed' => 'Hi',
            'status' => OutreachEmailLog::STATUS_SENT, 'sentAt' => Carbon::now('Asia/Manila'), 'flowId' => $second->flowId,
            'flowRunId' => $second->runId, 'flowNodeId' => $second->nodeId, 'flowDraftId' => $second->id, 'mailbox' => 'main', 'delete_status' => 'active',
        ]);
        $this->at('2026-12-02 10:20:00');
        $this->tick();
        $this->assertSame(OutreachFlowDraft::STATUS_SENT, $second->fresh()->status);
        $run = OutreachFlowRun::query()->where('leadId', $two->id)->firstOrFail();
        $this->assertSame(1, (int) $run->sentCount);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $two->fresh()->outreachStatus);
    }

    public function test_a_follow_up_due_when_a_reply_comes_in_waits_for_the_flow_to_act_on_it(): void
    {
        $this->sendingSettings();
        $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 2, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up.']),
            FlowStarters::end('s5'),
        ]);
        $lead = $this->lead(1);
        $this->tick();
        $this->sendOne();
        $this->tick();

        // the follow-up is due
        $this->at('2026-12-03 11:00:00');
        $this->tick();
        $this->assertSame(OutreachFlowDraft::STATUS_READY, OutreachFlowDraft::query()->where('nodeId', 's4')->firstOrFail()->status);

        // a reply comes in, and the sending job runs before the flows job in that minute
        $this->reply($lead, 'Thanks, I will look at it.');
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);

        $this->tick();
        $this->sendOne();
        $this->assertCount(1, FakeAiFlowMailer::$sent);
        $this->assertSame(OutreachFlowDraft::STATUS_CANCELLED, OutreachFlowDraft::query()->where('nodeId', 's4')->firstOrFail()->status);
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, OutreachFlowRun::query()->firstOrFail()->status);
    }

    public function test_the_sending_job_s_lock_lasts_minutes_not_a_day(): void
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $events = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events());

        foreach (['outreach:process-queue' => 'outreach-process-queue-15m', 'outreach:fetch-replies' => 'outreach-fetch-replies-15m'] as $command => $mutex) {
            $event = $events->first(function ($e) use ($command) {
                return str_contains((string) $e->command, $command);
            });
            $this->assertNotNull($event, $command);
            $this->assertTrue($event->withoutOverlapping, $command);
            $this->assertSame(15, $event->expiresAt, $command);
            $this->assertSame($mutex, $event->mutexName(), $command);
        }
    }
    // ==================== moving a lead to another step (2026-12-25) ====================

    public function test_a_lead_the_ai_put_on_one_path_can_be_moved_to_another_step_and_goes_on_from_there(): void
    {
        $this->sendingSettings($this->withClaude());
        $this->fakeClaude(['branch' => 'no', 'reason' => 'They said not now.', 'optOut' => false],
            "Hi,\n\nSure, I can show you on a short call. Does Thursday 3 PM work?\n\nJohn");
        $this->decisionFlow('approve', 10);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $first = FakeAiFlowMailer::$sent[0];

        $this->at('2026-12-02 09:00:00');
        $this->reply($lead, 'Not right now, but can you show me a demo next month?', ['inReplyTo' => $first['messageId']]);
        $this->tick();

        // The AI read it as a no: the lead went down "Not interested" to its end.
        $run = OutreachFlowRun::query()->firstOrFail();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('Not interested', $run->endReason);
        $this->assertNull($run->activeLeadId);
        $this->assertSame(['decide'], $this->aiCalls);
        $replyId = (int) OutreachInboundMessage::query()->where('leadId', $lead->id)->max('id');
        $this->assertGreaterThan(0, $replyId);

        // The timeline offers every step but Start, each with the path it sits on, and their reply.
        $this->actingAs($this->admin());
        $timeline = $this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->assertOk()
            ->assertJsonPath('data.run.canMove', true)
            ->assertJsonPath('data.run.moveWhy', '');
        $steps = collect($timeline->json('data.steps'))->keyBy('id');
        $this->assertFalse($steps->has('s1'));
        $this->assertSame(['s2', 's3', 's4', 's5', 's6', 's7', 's8', 's9'], $steps->keys()->sort()->values()->all());
        $this->assertSame('ai_reply', $steps['s5']['kind']);
        $this->assertContains('Interested', $steps['s5']['path']);
        $this->assertContains('Not interested', $steps['s7']['path']);
        $this->assertTrue($steps['s5']['approval']);
        $this->assertSame([], $steps['s2']['path']);
        $this->assertFalse($steps['s8']['here']);
        $this->assertStringContainsString('demo next month', $timeline->json('data.lastReply.text'));

        // The replies list says where they are now, with the run to move.
        $row = $this->getJson(route('outreach.aiflows.emails', ['flowId' => $run->flowId, 'kind' => 'replied']))->assertOk()
            ->json('data.rows.0');
        $this->assertSame($run->id, $row['runId']);
        $this->assertSame('Ended: Not interested', $row['now']);

        // Put back into the flow at the AI reply on the "Interested" path: it answers their newest reply.
        $this->postJson(route('outreach.aiflows.runAction'), ['runId' => $run->id, 'action' => 'move', 'nodeId' => 's5'])
            ->assertOk()->assertJsonPath('success', true);

        $run->refresh();
        $this->assertSame(OutreachFlowRun::STATUS_APPROVAL, $run->status);
        $this->assertSame('s5', $run->currentNodeId);
        $this->assertSame($lead->id, (int) $run->activeLeadId);
        $this->assertNull($run->endReason);
        $this->assertNull($run->finishedAt);
        $this->assertSame($replyId, (int) $run->lastReplyId);
        $this->assertSame(['decide', 'reply'], $this->aiCalls);
        $draft = OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->firstOrFail();
        $this->assertSame(OutreachFlowDraft::PURPOSE_REPLY, $draft->purpose);
        $this->assertSame('s5', $draft->nodeId);

        $moved = OutreachFlowEvent::query()->where('runId', $run->id)->where('type', OutreachFlowEvent::TYPE_MOVED)->firstOrFail();
        $this->assertStringContainsString('You put them back into the flow at Step', $moved->summary);
        $this->assertSame($replyId, (int) $moved->inboundId);
        $now = $this->getJson(route('outreach.aiflows.emails', ['flowId' => $run->flowId, 'kind' => 'replied']))->json('data.rows.0.now');
        $this->assertStringStartsWith('Now at Step', $now);
        $this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->assertOk()
            ->assertJsonPath('data.run.live', true);
        $this->assertTrue(collect($this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->json('data.steps'))->firstWhere('id', 's5')['here']);

        // A live lead moves too: what waited for the OK is cancelled and the other path runs.
        $this->postJson(route('outreach.aiflows.runAction'), ['runId' => $run->id, 'action' => 'move', 'nodeId' => 's7'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame(OutreachFlowDraft::STATUS_CANCELLED, $draft->fresh()->status);
        $run->refresh();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('Not interested', $run->endReason);
        $this->assertTrue(OutreachFlowEvent::query()->where('runId', $run->id)->where('type', OutreachFlowEvent::TYPE_MOVED)
            ->where('summary', 'like', 'You moved them from Step 5%')->exists());

        // And back to the AI reply, approved and sent as the answer to their reply.
        $this->postJson(route('outreach.aiflows.runAction'), ['runId' => $run->id, 'action' => 'move', 'nodeId' => 's5'])
            ->assertOk();
        $draft = OutreachFlowDraft::query()->where('status', OutreachFlowDraft::STATUS_APPROVAL)->firstOrFail();
        $this->postJson(route('outreach.aiflows.draftAction'), ['id' => $draft->id, 'action' => 'send', 'text' => "Hi,\n\nSure, I can show you on a short call. Does Thursday 3 PM work?\n\nJohn"])
            ->assertOk()->assertJsonPath('success', true);
        $this->at('2026-12-02 09:11:00');
        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $this->assertSame('reply1@resort.test', FakeAiFlowMailer::$sent[1]['inReplyTo']);
        $this->assertStringContainsString('Thursday 3 PM', FakeAiFlowMailer::$sent[1]['body']);

        $this->tick();
        $run->refresh();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('Answered', $run->endReason);
        $this->assertSame(1, OutreachFlowRun::query()->count());
    }

    public function test_a_lead_whose_reply_stopped_the_flow_goes_back_in_and_out_of_the_inbox(): void
    {
        $this->sendingSettings();
        $flow = $this->flow([
            $this->start(),
            $this->email1(),
            FlowStarters::wait('s3', 3, 'days'),
            FlowStarters::send('s4', ['body' => 'Following up on my note.']),
            FlowStarters::end('s5'),
        ]);
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $first = FakeAiFlowMailer::$sent[0];

        $this->at('2026-12-02 09:00:00');
        $this->reply($lead, 'Who is this?', ['inReplyTo' => $first['messageId']]);
        $this->tick();

        $run = OutreachFlowRun::query()->firstOrFail();
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $run->status);
        $conversation = OutreachConversation::query()->where('leadId', $lead->id)->firstOrFail();
        $this->assertSame(OutreachConversation::STATUS_OPEN, $conversation->status);

        $this->actingAs($this->admin());
        $this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->assertOk()
            ->assertJsonPath('data.run.canMove', true)
            ->assertJsonPath('data.run.live', false);
        $this->postJson(route('outreach.aiflows.runAction'), ['runId' => $run->id, 'action' => 'move', 'nodeId' => 's4'])
            ->assertOk()->assertJsonPath('success', true);

        $run->refresh();
        $this->assertTrue($run->isLive());
        $this->assertSame('s4', $run->currentNodeId);
        $conversation->refresh();
        $this->assertSame(OutreachConversation::STATUS_MOVED, $conversation->status);
        $this->assertSame((int) $flow->id, (int) $conversation->movedToFlowId);
        $this->assertSame((int) $run->id, (int) $conversation->movedRunId);

        $this->sendOne();
        $this->assertCount(2, FakeAiFlowMailer::$sent);
        $this->assertStringContainsString('Following up on my note.', FakeAiFlowMailer::$sent[1]['body']);
        $this->tick();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->fresh()->status);
    }

    public function test_a_lead_is_not_moved_to_start_while_in_another_flow_or_on_the_do_not_email_list(): void
    {
        $this->sendingSettings($this->withClaude());
        $this->fakeClaude(['branch' => 'no', 'reason' => 'No.', 'optOut' => false]);
        $this->decisionFlow();
        $lead = $this->lead(1);

        $this->tick();
        $this->sendOne();
        $this->tick();
        $this->at('2026-12-02 09:00:00');
        $this->reply($lead, 'Not for us, thanks.');
        $this->tick();
        $run = OutreachFlowRun::query()->firstOrFail();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);

        $this->actingAs($this->admin());
        $move = function (string $nodeId) use ($run) {
            return $this->postJson(route('outreach.aiflows.runAction'), ['runId' => $run->id, 'action' => 'move', 'nodeId' => $nodeId]);
        };

        // Start is not a step to move to, nor one the flow does not have.
        foreach (['s1', 'nope'] as $nodeId) {
            $move($nodeId)->assertStatus(422)->assertJsonPath('success', false);
        }

        // In another flow now: stop it there first.
        $other = $this->flow([$this->start(), $this->email1(), FlowStarters::end('s3')], ['name' => 'Second flow', 'status' => OutreachFlow::STATUS_OFF]);
        $live = OutreachFlowRun::create([
            'usersId' => $this->admin()->id, 'flowId' => $other->id, 'leadId' => $lead->id, 'activeLeadId' => $lead->id,
            'status' => OutreachFlowRun::STATUS_ACTIVE, 'currentNodeId' => 's2', 'currentKind' => 'send', 'delete_status' => 'active',
        ]);
        $why = 'This lead is in the flow "Second flow" now. Stop it there first.';
        $move('s5')->assertStatus(422)->assertJsonPath('message', $why);
        $this->getJson(route('outreach.aiflows.timeline', ['runId' => $run->id]))->assertOk()
            ->assertJsonPath('data.run.canMove', false)
            ->assertJsonPath('data.run.moveWhy', $why);
        $live->update(['status' => OutreachFlowRun::STATUS_STOPPED, 'activeLeadId' => null]);

        // On the do-not-email list: a flow never emails them again.
        OutreachSuppression::record($this->admin()->id, $lead->email, OutreachSuppression::REASON_MANUAL);
        $this->assertStringContainsString('do-not-email list', $move('s5')->assertStatus(422)->json('message'));
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->fresh()->status);
        $this->assertNull($run->fresh()->activeLeadId);
        $this->assertSame(['decide'], $this->aiCalls);
        $this->assertFalse(OutreachFlowEvent::query()->where('type', OutreachFlowEvent::TYPE_MOVED)->exists());

        // Another account cannot move it.
        $this->actingAs($this->admin('other@example.test'));
        $move('s5')->assertNotFound();
    }

}

class FakeAiFlowMailer extends SmtpMailerService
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
        $messageId = 'flow' . (count(self::$sent) + 1) . '@sender.test';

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
