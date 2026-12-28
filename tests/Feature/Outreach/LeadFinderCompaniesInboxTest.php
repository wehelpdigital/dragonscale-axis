<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachBatchCompany;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\InboundProcessor;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Support\Businesses;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Lead Finder companies, mailboxes and the Inbox: searches tagged per company (by rule, by
 * hand, past ones on request), a company's flow sending from its own mailbox at its own
 * slow pace, the "Hand over to me" step, replies no flow takes opening a conversation,
 * replies into another mailbox, moving a lead into another company's flow from the Inbox,
 * a flow that takes only its company's searches, Settings > Companies, and the Inbox's
 * spam scorer (SpamAssassin through Postmark, faked; DNS answers put in the cache).
 * SMTP and IMAP are faked.
 */
class LeadFinderCompaniesInboxTest extends OutreachTestCase
{
    private int $uid = 0;

    protected function setUp(): void
    {
        parent::setUp();

        FakeCompanyMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeCompanyMailer($params['settings']);
        });
    }

    // ==================== helpers ====================

    private function sendingSettings(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'smtpHost' => 'smtp.gmail.com',
            'smtpPort' => 587,
            'smtpUsername' => 'john@johntugare.test',
            'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@johntugare.test',
            'smtpFromName' => 'John',
            'imapHost' => 'imap.gmail.com',
            'imapPort' => 993,
            'imapUsername' => 'john@johntugare.test',
            'imapPassword' => 'app-password',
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
        ], $over));
    }

    private function company(string $name, array $over = []): OutreachCompany
    {
        $slug = Str::slug($name, '');

        return OutreachCompany::create(array_merge([
            'usersId' => $this->admin()->id,
            'businessKey' => Businesses::guess($name, null),
            'name' => $name,
            'color' => '#34c38f',
            'autoTag' => OutreachCompany::TAG_OFF,
            'mailboxMode' => OutreachCompany::MAILBOX_OWN,
            'fromName' => $name,
            'fromEmail' => 'hello@' . $slug . '.test',
            'smtpHost' => 'smtp.' . $slug . '.test',
            'smtpPort' => 587,
            'smtpUsername' => 'hello@' . $slug . '.test',
            'smtpPassword' => 'company-secret',
            'smtpEncryption' => 'tls',
            'imapHost' => 'imap.' . $slug . '.test',
            'imapPort' => 993,
            'imapUsername' => 'hello@' . $slug . '.test',
            'imapPassword' => 'company-secret',
            'imapEncryption' => 'ssl',
            'imapFolder' => 'INBOX',
            'dailySendCap' => 20,
            'warmupEnabled' => true,
            'warmupStartCap' => 2,
            'warmupIncrementPerDay' => 1,
            'delete_status' => 'active',
        ], $over));
    }

    private function batch(string $businessType, array $over = []): OutreachBatch
    {
        return OutreachBatch::create(array_merge([
            'usersId' => $this->admin()->id,
            'batchId' => (string) Str::uuid(),
            'businessType' => $businessType,
            'regionLabel' => 'La Union',
            'radiusKm' => 30,
            'status' => 'complete',
            'delete_status' => 'active',
        ], $over));
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id,
            'placeId' => 'ChIJcompany' . $n,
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

    private function start(array $over = []): array
    {
        return ['id' => 's1', 'kind' => 'start', 'data' => array_merge(['onlyVerified' => false], $over)];
    }

    private function email1(string $subject = 'Quick question about {business_name}'): array
    {
        return FlowStarters::send('s2', ['subject' => $subject, 'body' => "Hi {business_name},\n\nA quick idea for your resort.\n\nJohn"]);
    }

    private function handoff(string $id, string $note = ''): array
    {
        return ['id' => $id, 'kind' => 'handoff', 'data' => ['note' => $note]];
    }

    private function flow(string $name, array $steps, ?OutreachCompany $company = null, array $over = []): OutreachFlow
    {
        $graph = FlowGraph::from(['version' => 1, 'steps' => $steps]);
        $this->assertTrue($graph->validate(['templates' => [0 => ['subject' => '']]])->isValid(), 'The test flow is not valid: ' . $graph->firstError());

        return OutreachFlow::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => $name,
            'status' => OutreachFlow::STATUS_ON,
            'graph' => $graph->toJson(),
            'replyRule' => OutreachFlow::REPLY_STOP,
            'source' => 'test',
            'companyId' => $company ? $company->id : null,
            'delete_status' => 'active',
        ], $over));
    }

    /** send, then wait for a reply: a reply hands them over; no reply ends it. */
    private function handOverFlow(string $name, ?OutreachCompany $company = null, array $start = [], string $subject = 'Quick question about {business_name}'): OutreachFlow
    {
        return $this->flow($name, [
            $this->start($start),
            $this->email1($subject),
            FlowStarters::waitReply('s3', 3, false, [$this->handoff('s4', 'Wants to talk')], [FlowStarters::end('s5', 'No reply')]),
        ], $company);
    }

    private function tick(): void
    {
        $this->artisan('outreach:flows')->assertExitCode(0);
    }

    private function sendAll(int $times = 6): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->artisan('outreach:process-queue')->assertExitCode(0);
        }
    }

    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse($time, 'Asia/Manila'));
    }

    /** A reply read from a mailbox ('main' or a company's key). */
    private function reply(OutreachLead $lead, string $text, string $mailbox = 'main', array $over = []): void
    {
        $settings = OutreachSetting::query()->where('usersId', $this->admin()->id)->first();
        $box = (new Mailboxes($settings))->byKey($mailbox);
        $processor = new InboundProcessor($box->settings, new ImapClientService($box->settings), $box);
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

    private function sentFrom(string $address): array
    {
        return array_values(array_filter(FakeCompanyMailer::$sent, function ($sent) use ($address) {
            return $sent['from'] === $address;
        }));
    }

    private function conversation(OutreachLead $lead, string $mailbox = 'main'): ?OutreachConversation
    {
        return OutreachConversation::query()->where('leadId', $lead->id)->where('mailbox', $mailbox)->first();
    }

    // ==================== tagging searches ====================

    public function test_new_searches_are_tagged_by_each_companys_rule_and_past_ones_on_request(): void
    {
        $this->sendingSettings();
        $jt = $this->company('John Tugare', ['autoTag' => OutreachCompany::TAG_ALL]);
        $tg = $this->company('TouristGuide', ['autoTag' => OutreachCompany::TAG_WORDS, 'autoTagWords' => "resort, hotel\nbeach"]);
        $this->company('Manual Only', ['autoTag' => OutreachCompany::TAG_OFF]);

        $resorts = $this->batch('beach resorts');
        $dentists = $this->batch('dental clinic');
        $hotels = $this->batch('Hotel');

        $tags = function (OutreachBatch $batch) {
            return OutreachBatchCompany::query()->where('batchId', $batch->batchId)->orderBy('companyId')->pluck('companyId')->map(function ($id) {
                return (int) $id;
            })->all();
        };

        // A resort search is for both companies; a dentist search only for "every search".
        $this->assertSame([(int) $jt->id, (int) $tg->id], $tags($resorts));
        $this->assertSame([(int) $jt->id], $tags($dentists));
        $this->assertSame([(int) $jt->id, (int) $tg->id], $tags($hotels));

        // A company added later tags the past searches its rule matches, when asked.
        $clinics = $this->company('Clinic Co', ['autoTag' => OutreachCompany::TAG_WORDS, 'autoTagWords' => 'clinic']);
        $this->actingAs($this->admin())->postJson(route('outreach.companies.applyTags'), ['id' => $clinics->id])
            ->assertOk()->assertJson(['success' => true])->assertJsonPath('data.searches', 1);
        $this->assertContains((int) $clinics->id, $tags($dentists));
        $this->assertNotContains((int) $clinics->id, $tags($resorts));

        // By hand on the Batch Search page: exactly these companies.
        $this->postJson(route('outreach.batches.companies'), ['id' => $dentists->id, 'companyIds' => [$tg->id]])
            ->assertOk()->assertJsonPath('data.companyIds', [(int) $tg->id]);
        $this->assertSame([(int) $tg->id], $tags($dentists));
        $this->assertSame('manual', OutreachBatchCompany::query()->where('batchId', $dentists->batchId)->value('source'));

        // The list shows them, and filters by company or "no company yet".
        $untagged = $this->batch('veterinary');
        OutreachBatchCompany::query()->where('batchId', $untagged->batchId)->delete();
        $rows = $this->getJson(route('outreach.batches.data', ['company' => 'none']))->assertOk()->json('data.data');
        $this->assertSame([$untagged->batchId], array_column($rows, 'batchId'));
        $rows = collect($this->getJson(route('outreach.batches.data', ['company' => $tg->id]))->json('data.data'));
        $this->assertEqualsCanonicalizing([$resorts->batchId, $hotels->batchId, $dentists->batchId], $rows->pluck('batchId')->all());
        $this->assertContains((int) $tg->id, $rows->firstWhere('batchId', $resorts->batchId)['companyIds']);
    }

    // ==================== sending from a company's mailbox ====================

    public function test_sending_comes_on_with_only_a_company_s_own_mailbox_set_up(): void
    {
        // (2026-12-17, the user: "it says - Add your sending email (SMTP) in Lead Finder > Settings first.
        // but the one in the company for cold email + ai replies is already set")
        $this->sendingSettings(['smtpHost' => null, 'smtpUsername' => null, 'smtpPassword' => null, 'smtpFromEmail' => null,
            'imapHost' => null, 'imapUsername' => null, 'imapPassword' => null, 'outreachEnabled' => false]);
        $tg = $this->company('TouristGuide');
        $this->flow('Guide flow', [$this->start(), $this->email1('Your resort on TouristGuide'), FlowStarters::end('s3')], $tg);
        $this->lead(1);
        $this->actingAs($this->admin());

        // the Flows page asks for nothing the flow does not use
        $setup = $this->getJson(route('outreach.flow.data'))->assertOk()->json('data.setup');
        $this->assertTrue($setup['smtp']);
        $this->assertTrue($setup['imap']);

        $message = $this->postJson(route('outreach.flow.sending'), ['enabled' => 1])->assertOk()->json('message');
        $this->assertStringStartsWith('Automatic sending is on.', $message);
        $this->assertStringNotContainsString('IMAP', $message);
        $this->assertTrue((bool) OutreachSetting::query()->first()->outreachEnabled);

        // and it sends, from the company's mailbox
        $this->tick();
        $this->sendAll(2);
        $this->assertCount(1, $this->sentFrom('hello@touristguide.test'));

        // a company mailbox with no reading details is named
        $tg->update(['imapHost' => null, 'imapUsername' => null, 'imapPassword' => null]);
        $setup = $this->getJson(route('outreach.flow.data'))->assertOk()->json('data.setup');
        $this->assertFalse($setup['imap']);
        $this->assertSame(['TouristGuide <hello@touristguide.test>'], $setup['noImap']);

        // with no mailbox able to send, it stays off
        $this->postJson(route('outreach.flow.sending'), ['enabled' => 0])->assertOk();
        $tg->update(['smtpHost' => null, 'smtpUsername' => null, 'smtpPassword' => null]);
        $this->postJson(route('outreach.flow.sending'), ['enabled' => 1])->assertStatus(422)
            ->assertJsonPath('message', 'Add a sending email (SMTP) first: the main one in Mailbox > Settings, or a company\'s own in Mailbox > Settings > Company mailboxes.');
    }

    public function test_a_companys_flow_sends_from_its_own_mailbox_at_its_own_slow_pace(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide');
        $main = $this->flow('Main flow', [$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $guide = $this->flow('Guide flow', [$this->start(), $this->email1('Your resort on TouristGuide'), FlowStarters::end('s3')], $tg);

        for ($n = 1; $n <= 20; $n++) {
            $this->lead($n);
        }

        for ($round = 0; $round < 4; $round++) {
            $this->tick();
            $this->sendAll(4);
        }

        // Each mailbox let in and sent its own day-1 number: 5 from the main one, 2 from TouristGuide's.
        $this->assertSame(5, OutreachFlowRun::query()->where('flowId', $main->id)->count());
        $this->assertSame(2, OutreachFlowRun::query()->where('flowId', $guide->id)->count());
        $this->assertCount(5, $this->sentFrom('john@johntugare.test'));
        $this->assertCount(2, $this->sentFrom('hello@touristguide.test'));
        $this->assertSame('Your resort on TouristGuide', $this->sentFrom('hello@touristguide.test')[0]['subject']);

        $box = 'c' . $tg->id;
        $this->assertSame(2, OutreachEmailLog::query()->where('mailbox', $box)->where('companyId', $tg->id)->count());
        $this->assertSame(5, OutreachEmailLog::query()->where('mailbox', 'main')->whereNull('companyId')->count());

        // Each slow start began with its own first email.
        $this->assertSame('2026-12-01', Carbon::parse($tg->fresh()->warmupStartedOn)->toDateString());
        $this->assertSame('2026-12-01', Carbon::parse(OutreachSetting::query()->first()->warmupStartedOn)->toDateString());

        // Nothing more today, from either.
        $this->tick();
        $this->sendAll(3);
        $this->assertCount(7, FakeCompanyMailer::$sent);

        // Day 2: each mailbox's limit grows by one (6 and 3).
        $this->at('2026-12-02 10:00:00');
        for ($round = 0; $round < 5; $round++) {
            $this->tick();
            $this->sendAll(4);
        }
        $this->assertCount(11, $this->sentFrom('john@johntugare.test'));
        $this->assertCount(5, $this->sentFrom('hello@touristguide.test'));

        // The Flows page shows each mailbox's own count.
        $boxes = collect($this->actingAs($this->admin())->getJson(route('outreach.flow.data'))->assertOk()->json('data.mailboxes'))->keyBy('key');
        $this->assertSame(6, $boxes['main']['sentToday']);
        $this->assertSame(6, $boxes['main']['cap']);
        $this->assertSame(3, $boxes[$box]['sentToday']);
        $this->assertSame(3, $boxes[$box]['cap']);
    }

    public function test_a_company_mailbox_that_is_not_set_up_sends_nothing_and_cannot_be_switched_on(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide', ['smtpHost' => null]);
        $flow = $this->flow('Guide flow', [$this->start(), $this->email1(), FlowStarters::end('s3')], $tg, ['status' => OutreachFlow::STATUS_OFF]);
        $this->lead(1);

        $this->actingAs($this->admin())->postJson(route('outreach.aiflows.switch'), ['id' => $flow->id, 'on' => 1])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);
        $this->assertStringContainsString('Mailbox > Settings > Company mailboxes', $this->postJson(route('outreach.aiflows.switch'), ['id' => $flow->id, 'on' => 1])->json('message'));

        $flow->update(['status' => OutreachFlow::STATUS_ON]);
        $this->tick();
        $this->sendAll(2);
        $this->assertSame(0, OutreachFlowRun::query()->count());
        $this->assertCount(0, FakeCompanyMailer::$sent);
    }

    // ==================== hand over to me ====================

    public function test_the_hand_over_step_opens_an_inbox_conversation_and_ends_the_flow(): void
    {
        $this->sendingSettings();
        $flow = $this->handOverFlow('Main flow');
        $lead = $this->lead(1);

        $this->tick();
        $this->sendAll(1);
        $this->assertCount(1, FakeCompanyMailer::$sent);

        $this->at('2026-12-01 11:00:00');
        $this->reply($lead, "Yes, let's talk. Call me tomorrow?");
        $this->tick();

        $run = OutreachFlowRun::query()->where('leadId', $lead->id)->first();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('handoff', $run->currentKind);
        $this->assertStringContainsString('Handed over to you', $run->endReason);
        $this->assertTrue(OutreachFlowEvent::query()->where('runId', $run->id)->where('type', OutreachFlowEvent::TYPE_NOTIFY)->exists());

        $conversation = $this->conversation($lead);
        $this->assertNotNull($conversation);
        $this->assertSame(OutreachConversation::STATUS_OPEN, $conversation->status);
        $this->assertSame(OutreachConversation::SOURCE_HANDOFF, $conversation->source);
        $this->assertSame((int) $flow->id, (int) $conversation->flowId);
        $this->assertSame('Wants to talk', $conversation->note);
        // handed over through the Mailbox's door (MailboxInbox), as Lead Finder's
        $this->assertSame('lead_finder', $conversation->module);

        // The Inbox lists it with its unread reply; the flow's email is folded in the thread.
        $this->actingAs($this->admin());
        $list = $this->getJson(route('mailbox.threads', ['mailbox' => 'main', 'status' => 'open']))->assertOk();
        $list->assertJsonPath('data.threads.0.id', (int) $conversation->id)
            ->assertJsonPath('data.threads.0.sourceLabel', 'Handed to you')
            ->assertJsonPath('data.threads.0.unreadCount', 1)
            ->assertJsonPath('data.counts.mailboxes.main.unread', 1);

        $thread = $this->getJson(route('mailbox.thread', ['conversationId' => $conversation->id]))->assertOk();
        $types = array_column($thread->json('data.entries'), 'type');
        $this->assertSame(['flow', 'received', 'marker'], $types);
        $this->assertTrue($thread->json('data.compose.canReply'));
        $this->assertSame('john@johntugare.test', $thread->json('data.compose.fromEmail'));
        $this->assertSame('Re: Quick question about Sunset Resort 1', $thread->json('data.compose.subject'));

        // A reply from the Inbox goes from the same mailbox, threaded, outside the daily limit.
        $logs = OutreachEmailLog::query()->count();
        $this->postJson(route('mailbox.reply'), [
            'conversationId' => $conversation->id,
            'subject' => 'Re: Quick question about Sunset Resort 1',
            'body' => "Hi!\n\nTomorrow at 10 works.\n\nJohn",
        ])->assertOk()->assertJson(['success' => true]);

        $sent = end(FakeCompanyMailer::$sent);
        $this->assertSame('john@johntugare.test', $sent['from']);
        $this->assertSame($lead->email, $sent['to']);
        $this->assertSame('reply1@resort.test', $sent['inReplyTo']);
        $this->assertStringContainsString('<p>Tomorrow at 10 works.</p>', $sent['body']);
        $this->assertSame($logs, OutreachEmailLog::query()->count());
        $this->assertSame(1, OutreachInboundMessage::query()->where('direction', 'outbound')->where('mailbox', 'main')->count());
        $this->assertSame(0, OutreachInboundMessage::query()->unread()->count());

        // Done puts it away; their next email opens it again.
        $this->postJson(route('mailbox.status'), ['conversationId' => $conversation->id, 'status' => 'done'])->assertOk();
        $this->assertSame(OutreachConversation::STATUS_DONE, $conversation->fresh()->status);
        $this->reply($lead, 'Great, talk then.');
        $this->assertSame(OutreachConversation::STATUS_OPEN, $conversation->fresh()->status);
        $this->assertSame(1, OutreachConversation::query()->count());
    }

    public function test_the_follow_ups_starter_hands_a_reply_over_to_the_inbox(): void
    {
        $this->sendingSettings();
        $steps = FlowStarters::graph(FlowStarters::FOLLOWUPS)['steps'];
        $steps[0] = $this->start();
        $flow = $this->flow('Follow-ups', $steps);
        $lead = $this->lead(1);

        // every "Replied" path ends with "Hand over to me", not an End step
        $replied = array_map(function (array $branch) {
            return $branch['steps'][0]['kind'] ?? null;
        }, array_filter(FlowGraph::from($flow->graph)->toArray()['steps'][2]['branches'], function ($branch) {
            return $branch['key'] === 'replied';
        }));
        $this->assertSame(['handoff'], array_values($replied));

        $this->tick();
        $this->sendAll(1);
        $this->at('2026-12-01 11:00:00');
        $this->reply($lead, 'How much is it?');
        $this->tick();

        $run = OutreachFlowRun::query()->where('leadId', $lead->id)->first();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->status);
        $this->assertSame('handoff', $run->currentKind);

        $conversation = $this->conversation($lead);
        $this->assertNotNull($conversation);
        $this->assertSame(OutreachConversation::SOURCE_HANDOFF, $conversation->source);
        $this->assertSame('They replied', $conversation->note);
        $this->assertSame(1, OutreachFlowEvent::query()->where('runId', $run->id)->where('type', OutreachFlowEvent::TYPE_NOTIFY)->count());
    }

    public function test_old_replied_end_steps_become_hand_over_and_their_replies_get_a_conversation(): void
    {
        $this->sendingSettings();
        $flow = $this->flow('Old flow', [
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 3, false,
                [FlowStarters::mark('s4', ['notify' => true, 'message' => 'They replied. It is in your Inbox.']), FlowStarters::end('s5', 'Replied (in your Inbox)')],
                [FlowStarters::wait('s6', 1), FlowStarters::waitReply('s7', 3, false,
                    [FlowStarters::end('s8', 'Replied (in your Inbox)')],
                    [FlowStarters::end('s9', 'No reply')])]
            ),
        ]);
        $other = $this->flow('Cold AI', [
            $this->start(),
            $this->email1(),
            FlowStarters::waitReply('s3', 3, false, [FlowStarters::end('s4', 'Handed to you')], [FlowStarters::goto('s5', 's4')]),
        ], null, ['status' => OutreachFlow::STATUS_OFF]);
        $lead = $this->lead(1);

        // Before: an End step took the reply, and nothing reached the Inbox.
        $this->tick();
        $this->sendAll(1);
        $this->at('2026-12-01 11:00:00');
        $this->reply($lead, 'Yes, send the example.');
        $this->tick();
        $this->assertSame('end', OutreachFlowRun::query()->where('leadId', $lead->id)->value('currentKind'));
        $this->assertNull($this->conversation($lead));

        (require base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_17_100000_replied_paths_hand_over.php'))->up();

        $graph = FlowGraph::from($flow->fresh()->graph);
        $this->assertSame('handoff', $graph->node('s5')['kind']);
        $this->assertSame('They replied', $graph->node('s5')['data']['note']);
        $this->assertFalse($graph->node('s5')['data']['notify']);    // the Mark before it notifies
        $this->assertSame('mark', $graph->node('s4')['kind']);
        $this->assertSame('handoff', $graph->node('s8')['kind']);
        $this->assertTrue($graph->node('s8')['data']['notify']);
        $this->assertSame('end', $graph->node('s9')['kind']);
        $this->assertTrue($graph->validate(['templates' => [0 => ['subject' => '']]])->isValid());

        $otherGraph = FlowGraph::from($other->fresh()->graph);
        $this->assertSame('handoff', $otherGraph->node('s4')['kind']);
        $this->assertSame('', $otherGraph->node('s4')['data']['note']);
        $this->assertSame('s4', $otherGraph->node('s5')['data']['target']);
        $this->assertTrue($otherGraph->validate(['templates' => [0 => ['subject' => '']]])->isValid());

        // The swallowed reply is in the Inbox now, unread; running it again adds nothing.
        $conversation = $this->conversation($lead);
        $this->assertNotNull($conversation);
        $this->assertSame(OutreachConversation::STATUS_OPEN, $conversation->status);
        $this->assertSame(OutreachConversation::SOURCE_REPLY, $conversation->source);

        (require base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_17_100000_replied_paths_hand_over.php'))->up();
        $this->assertSame(1, OutreachConversation::query()->count());
    }

    public function test_a_reply_no_flow_takes_opens_a_conversation_in_the_mailbox_it_came_into(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide');
        $this->flow('Main flow', [$this->start(), $this->email1(), FlowStarters::end('s3')]);
        $guide = $this->handOverFlow('Guide flow', $tg);
        $guide->update(['status' => OutreachFlow::STATUS_OFF]);
        $one = $this->lead(1);

        // Lead 1 went through the main flow, which has ended: their reply is the owner's.
        $this->tick();
        $this->sendAll(2);
        $this->tick();
        $this->assertSame((int) OutreachFlowRun::query()->where('leadId', $one->id)->value('flowId'), (int) OutreachFlow::query()->where('name', 'Main flow')->value('id'));
        $this->assertSame(OutreachFlowRun::STATUS_DONE, OutreachFlowRun::query()->where('leadId', $one->id)->value('status'));

        $this->reply($one, 'Who is this?');
        $conversation = $this->conversation($one);
        $this->assertNotNull($conversation);
        $this->assertSame(OutreachConversation::SOURCE_REPLY, $conversation->source);

        // Lead 2 is in TouristGuide's flow (its own mailbox). A reply into the MAIN mailbox
        // (to an older email) is not a reply to that flow: the flow keeps waiting.
        $two = $this->lead(2);
        $guide->update(['status' => OutreachFlow::STATUS_ON]);
        OutreachFlow::query()->where('name', 'Main flow')->update(['status' => OutreachFlow::STATUS_OFF]);
        $this->tick();
        $this->sendAll(2);
        $run = OutreachFlowRun::query()->where('leadId', $two->id)->first();
        $this->assertSame((int) $guide->id, (int) $run->flowId);
        $this->assertCount(1, $this->sentFrom('hello@touristguide.test'));

        $this->reply($two, 'Answering your other email');
        $this->tick();
        $this->assertTrue($run->fresh()->isLive());
        $this->assertNotNull($this->conversation($two, 'main'));
        $this->assertNull($this->conversation($two, 'c' . $tg->id));

        // Their reply into TouristGuide's mailbox is the flow's: it hands them over there.
        $this->reply($two, 'Yes please, list us', 'c' . $tg->id);
        $this->tick();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->fresh()->status);
        $guideConversation = $this->conversation($two, 'c' . $tg->id);
        $this->assertSame(OutreachConversation::SOURCE_HANDOFF, $guideConversation->source);
        $this->assertSame((int) $tg->id, (int) $guideConversation->companyId);

        // The Inbox keeps the two mailboxes apart.
        $this->actingAs($this->admin());
        $ids = array_column($this->getJson(route('mailbox.threads', ['mailbox' => 'c' . $tg->id, 'status' => 'all']))->json('data.threads'), 'id');
        $this->assertSame([(int) $guideConversation->id], $ids);
        $thread = $this->getJson(route('mailbox.thread', ['conversationId' => $guideConversation->id]))->assertOk();
        $this->assertSame('hello@touristguide.test', $thread->json('data.compose.fromEmail'));
        $this->assertSame(['flow', 'received', 'marker'], array_column($thread->json('data.entries'), 'type'));
    }

    // ==================== moving a lead to another company's flow ====================

    public function test_a_lead_who_said_no_moves_into_another_companys_flow(): void
    {
        $this->sendingSettings();
        $jt = $this->company('John Tugare', ['mailboxMode' => OutreachCompany::MAILBOX_MAIN, 'autoTag' => OutreachCompany::TAG_ALL]);
        $tg = $this->company('TouristGuide', ['autoTag' => OutreachCompany::TAG_WORDS, 'autoTagWords' => 'resort']);
        $resorts = $this->batch('resort');
        $jtFlow = $this->handOverFlow('JT flow', $jt);
        $tgFlow = $this->handOverFlow('TG flow', $tg, [], 'Get {business_name} on TouristGuide');
        $tgFlow->update(['status' => OutreachFlow::STATUS_OFF]);
        $lead = $this->lead(1, ['batchId' => $resorts->batchId]);

        $this->tick();
        $this->sendAll(2);
        $this->assertCount(1, $this->sentFrom('john@johntugare.test'));
        $this->reply($lead, 'Not interested, thanks.');
        $this->tick();
        $conversation = $this->conversation($lead);
        $this->assertSame((int) $jt->id, (int) $conversation->companyId);

        // The move list puts TouristGuide's flow first; the flow they went through is out.
        $this->actingAs($this->admin());
        $flows = collect($this->getJson(route('mailbox.moveOptions', ['conversationId' => $conversation->id]))->assertOk()->json('data.flows'))->keyBy('id');
        $this->assertTrue($flows[$tgFlow->id]['suggested']);
        $this->assertSame('c' . $tg->id, $flows[$tgFlow->id]['mailbox']);
        $this->assertTrue($flows[$jtFlow->id]['alreadyRan']);

        $this->postJson(route('mailbox.move'), ['conversationId' => $conversation->id, 'flowId' => $jtFlow->id])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);

        $moved = $this->postJson(route('mailbox.move'), ['conversationId' => $conversation->id, 'flowId' => $tgFlow->id])->assertOk();
        $this->assertStringContainsString('hello@touristguide.test', $moved->json('message'));
        $this->assertStringContainsString('flow is off', $moved->json('message'));
        $this->assertSame(OutreachConversation::STATUS_MOVED, $conversation->fresh()->status);
        $run = OutreachFlowRun::query()->where('flowId', $tgFlow->id)->where('leadId', $lead->id)->first();
        $this->assertSame(OutreachFlowRun::ENTRY_MOVED, $run->entry);

        // It goes out from TouristGuide's own address as a new email, even though they
        // replied to John Tugare and were emailed before.
        $tgFlow->update(['status' => OutreachFlow::STATUS_ON]);
        $this->at('2026-12-01 12:00:00');
        $this->tick();
        $this->sendAll(3);
        $sent = $this->sentFrom('hello@touristguide.test');
        $this->assertCount(1, $sent);
        $this->assertSame('Get Sunset Resort 1 on TouristGuide', $sent[0]['subject']);
        $this->assertNull($sent[0]['inReplyTo']);
        $this->assertSame(1, OutreachEmailLog::query()->where('mailbox', 'c' . $tg->id)->where('flowRunId', $run->id)->count());

        // A reply into TouristGuide's mailbox now belongs to that flow.
        $this->reply($lead, 'Ok, how much is a listing?', 'c' . $tg->id);
        $this->tick();
        $this->assertSame(OutreachFlowRun::STATUS_DONE, $run->fresh()->status);
        $this->assertSame(OutreachConversation::STATUS_OPEN, $this->conversation($lead, 'c' . $tg->id)->status);
    }

    public function test_a_move_is_refused_for_the_do_not_email_list_and_unready_mailboxes(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide');
        $empty = $this->company('Not Ready', ['smtpHost' => null]);
        $mainFlow = $this->handOverFlow('Main flow');
        $tgFlow = $this->handOverFlow('TG flow', $tg);
        $tgFlow->update(['status' => OutreachFlow::STATUS_OFF]);
        $notReady = $this->handOverFlow('Not ready flow', $empty, [], 'Hello');
        $lead = $this->lead(1);

        $this->tick();
        $this->sendAll(2);
        $this->reply($lead, 'Maybe later');
        $this->tick();
        $conversation = $this->conversation($lead);
        $this->actingAs($this->admin());

        $this->postJson(route('mailbox.move'), ['conversationId' => $conversation->id, 'flowId' => $notReady->id])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);

        OutreachSuppression::record($this->admin()->id, $lead->email, OutreachSuppression::REASON_UNSUBSCRIBED);
        $this->postJson(route('mailbox.move'), ['conversationId' => $conversation->id, 'flowId' => $tgFlow->id])
            ->assertStatus(422);
        $this->assertNotNull($this->getJson(route('mailbox.moveOptions', ['conversationId' => $conversation->id]))->json('data.blocked'));
        $this->assertSame(0, OutreachFlowRun::query()->where('flowId', $tgFlow->id)->count());

        // And no reply can go to them from the Inbox either.
        $this->postJson(route('mailbox.reply'), ['conversationId' => $conversation->id, 'subject' => 'Re: hi', 'body' => 'Hello again'])
            ->assertStatus(422);
        $this->assertSame((int) $mainFlow->id, (int) $conversation->flowId);
    }

    public function test_a_please_stop_into_any_mailbox_stops_every_companys_emails(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide');
        $this->handOverFlow('Main flow');
        $tgFlow = $this->handOverFlow('TG flow', $tg, [], 'Get {business_name} on TouristGuide');
        $tgFlow->update(['status' => OutreachFlow::STATUS_OFF]);
        $moved = $this->lead(1);
        $handed = $this->lead(2);

        $this->tick();
        $this->sendAll(3);
        $this->assertCount(2, $this->sentFrom('john@johntugare.test'));
        $this->reply($moved, 'Not interested, thanks.');
        $this->reply($handed, 'Sounds good, tell me more.');
        $this->tick();

        $this->actingAs($this->admin());
        $this->postJson(route('mailbox.move'), ['conversationId' => $this->conversation($moved)->id, 'flowId' => $tgFlow->id])->assertOk();
        $run = OutreachFlowRun::query()->where('flowId', $tgFlow->id)->where('leadId', $moved->id)->first();

        // They answer John Tugare's old email: TouristGuide's flow stops too.
        $this->reply($moved, 'Please stop emailing us.');
        $this->assertSame(OutreachFlowRun::STATUS_STOPPED, $run->fresh()->status);
        $this->assertTrue(OutreachSuppression::blocks($this->admin()->id, $moved->email));
        $this->assertSame(OutreachLead::OUTREACH_UNSUBSCRIBED, $moved->fresh()->outreachStatus);
        $this->assertSame(OutreachConversation::STATUS_OPEN, $this->conversation($moved)->status);

        $tgFlow->update(['status' => OutreachFlow::STATUS_ON]);
        $this->at('2026-12-01 12:00:00');
        $this->tick();
        $this->sendAll(3);
        $this->assertCount(0, $this->sentFrom('hello@touristguide.test'));

        // No flow is talking to them any more: "remove us" still puts them on the list.
        $this->reply($handed, 'Actually, please remove us from your list.');
        $this->assertTrue(OutreachSuppression::blocks($this->admin()->id, $handed->email));
        $this->postJson(route('mailbox.reply'), ['conversationId' => $this->conversation($handed)->id, 'subject' => 'Re: hi', 'body' => 'Sorry to hear that'])
            ->assertStatus(422);
    }

    // ==================== a flow for its company's searches ====================

    public function test_a_flow_can_take_only_its_companys_searches(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide', ['autoTag' => OutreachCompany::TAG_WORDS, 'autoTagWords' => 'resort']);
        $resorts = $this->batch('resort');
        $dentists = $this->batch('dentist');
        $resortLead = $this->lead(1, ['batchId' => $resorts->batchId]);
        $this->lead(2, ['batchId' => $dentists->batchId]);
        $this->lead(3);

        $flow = $this->flow('Guide flow', [$this->start(['companyBatches' => true]), $this->email1(), FlowStarters::end('s3')], $tg);
        $this->tick();
        $this->assertSame([(int) $resortLead->id], OutreachFlowRun::query()->pluck('leadId')->map(function ($id) {
            return (int) $id;
        })->all());

        // Without a company it lets nobody in, and cannot be switched on.
        OutreachFlowRun::query()->delete();
        $flow->update(['companyId' => null, 'status' => OutreachFlow::STATUS_OFF]);
        $this->actingAs($this->admin())->postJson(route('outreach.aiflows.switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422);
        $flow->update(['status' => OutreachFlow::STATUS_ON]);
        $this->tick();
        $this->assertSame(0, OutreachFlowRun::query()->count());
    }

    // ==================== Settings > Companies ====================

    public function test_companies_are_saved_tested_and_deleted_from_settings(): void
    {
        $this->sendingSettings();
        $this->actingAs($this->admin());
        $base = [
            'businessKey' => 'touristguideph',
            'autoTag' => 'words',
            'autoTagWords' => 'resort, hotel',
            'mailboxMode' => 'own',
            'fromName' => 'Rina',
            'fromEmail' => 'hello@touristguide.test',
            'smtpHost' => 'smtp.gmail.com',
            'smtpPort' => 587,
            'smtpEncryption' => 'tls',
            'smtpUsername' => 'hello@touristguide.test',
            'smtpPassword' => 'tg-app-password',
            'imapHost' => 'imap.gmail.com',
            'imapPort' => 993,
            'imapEncryption' => 'ssl',
            'imapSameLogin' => 1,
            'dailySendCap' => 20,
            'warmupEnabled' => 1,
            'warmupStartCap' => 3,
            'warmupIncrementPerDay' => 1,
            'signature' => "Rina\nTouristGuide.ph",
        ];

        // The main mailbox's own address cannot be a company's own mailbox.
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['fromEmail' => 'john@johntugare.test']))->assertStatus(422);
        // "Searches with these words" needs the words.
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['autoTagWords' => '']))->assertStatus(422);
        // More than 50 a day is never allowed.
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['dailySendCap' => 80]))->assertStatus(422);
        // A company is one of our businesses, picked, never typed in.
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['businessKey' => '']))->assertStatus(422)
            ->assertJson(['message' => 'Choose which of our businesses this is.']);
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['businessKey' => 'acme']))->assertStatus(422);

        $saved = $this->postJson(route('outreach.companies.save'), array_merge($base, ['name' => 'Typed in', 'website' => 'https://typed.test', 'color' => '#000000']))
            ->assertOk()->assertJson(['success' => true, 'message' => 'Set up TouristGuide.ph.']);
        $id = $saved->json('data.id');
        $company = OutreachCompany::find($id);
        // The name, website and colour come from the business, whatever the form sends.
        $this->assertSame('touristguideph', $company->businessKey);
        $this->assertSame('TouristGuide.ph', $company->name);
        $this->assertSame('https://touristguide.ph', $company->website);
        $this->assertSame('#1f6fa3', $company->color);
        $this->assertSame('tg-app-password', $company->smtpPassword);
        $this->assertSame('tg-app-password', $company->imapPassword);
        $this->assertSame('hello@touristguide.test', $company->imapUsername);
        $this->assertSame('c' . $id, $company->mailboxKey());

        // The browser never gets a password back; a blank one keeps what is stored.
        $data = $this->getJson(route('outreach.companies.data'))->assertOk();
        $this->assertStringNotContainsString('tg-app-password', $data->getContent());
        $this->assertTrue($data->json('data.companies.0.smtpPasswordSet'));
        $this->assertSame('touristguideph', $data->json('data.companies.0.businessKey'));
        // Every business is listed; the ones not set up yet have no company.
        $listed = collect($data->json('data.businesses'))->keyBy('key');
        $this->assertSame(Businesses::keys(), collect($data->json('data.businesses'))->pluck('key')->all());
        $this->assertSame($id, $listed['touristguideph']['companyId']);
        $this->assertNull($listed['meetly']['companyId']);
        $this->assertSame('main', $listed['johntugare']['mailboxMode']);
        $this->assertStringEndsWith('/images/ventures/lemonjuice.svg', $listed['meetly']['icon']);
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['id' => $id, 'smtpPassword' => '', 'dailySendCap' => 30]))->assertOk();
        $this->assertSame('tg-app-password', $company->fresh()->smtpPassword);
        $this->assertSame(30, $company->fresh()->dailySendCap);

        // Another business cannot take the same address, and a business is set up once.
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['businessKey' => 'meetly']))->assertStatus(422);
        $this->postJson(route('outreach.companies.save'), array_merge($base, ['fromEmail' => 'other@touristguide.test', 'smtpUsername' => 'other@touristguide.test']))
            ->assertStatus(422)->assertJson(['message' => 'TouristGuide.ph is already set up. Edit it instead.']);

        // A business renamed in the list is shown so everywhere.
        config(['outreach.businesses.touristguideph.name' => 'TouristGuide PH']);
        $this->assertSame('TouristGuide PH', $this->getJson(route('outreach.companies.data'))->json('data.companies.0.name'));
        $this->assertSame('TouristGuide PH', $company->fresh()->name);
        config(['outreach.businesses.touristguideph.name' => 'TouristGuide.ph']);

        // Test sending: through the company's own server and address.
        $this->postJson(route('outreach.companies.testSmtp'), ['id' => $id, 'testEmail' => 'me@owner.test'])
            ->assertOk()->assertJson(['success' => true]);
        $this->assertSame('hello@touristguide.test', end(FakeCompanyMailer::$sent)['from']);
        $this->assertSame('success', $company->fresh()->smtpTestStatus);

        // A flow emails for it; it cannot be deleted until the flow has another company.
        $flow = $this->flow('Guide flow', [$this->start(), $this->email1(), FlowStarters::end('s3')], $company, ['status' => OutreachFlow::STATUS_OFF]);
        $this->postJson(route('outreach.companies.destroy'), ['id' => $id])->assertStatus(422);

        // A flow cannot pick another account's company.
        $other = OutreachCompany::create(['usersId' => $this->admin('other@example.test')->id, 'name' => 'Not mine', 'mailboxMode' => 'main', 'delete_status' => 'active']);
        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Guide flow', 'graph' => $flow->graph, 'companyId' => $other->id])
            ->assertStatus(422);

        $this->postJson(route('outreach.aiflows.save'), ['id' => $flow->id, 'name' => 'Guide flow', 'graph' => $flow->graph, 'companyId' => ''])
            ->assertOk();
        $this->assertNull($flow->fresh()->companyId);
        $this->postJson(route('outreach.companies.destroy'), ['id' => $id])->assertOk();
        $this->assertSame('deleted', $company->fresh()->delete_status);

        // Once removed, it can be set up again.
        $this->postJson(route('outreach.companies.save'), $base)->assertOk();
    }

    public function test_a_company_typed_in_before_is_matched_to_our_business_and_others_are_asked(): void
    {
        $this->assertSame('touristguideph', Businesses::guess('TouristGuide.ph', null));
        $this->assertSame('touristguideph', Businesses::guess('Tourist Guide PH', ''));
        $this->assertSame('johntugare', Businesses::guess('Cold email', 'https://www.johntugare.com/contact'));
        $this->assertSame('anee', Businesses::guess('Anee', null));
        $this->assertSame('dragonscalegames', Businesses::guess('DSG', null));
        $this->assertSame('meetly', Businesses::guess('LemonJuice', null));
        $this->assertSame('meetly', Businesses::guess('Meetly', null));
        $this->assertNull(Businesses::guess('Acme Hotels', 'https://acme.test'));
        $this->assertNull(Businesses::guess('', null));

        // A row from before the list has no business: the page says so and asks for one on Edit.
        $this->sendingSettings();
        $this->actingAs($this->admin());
        $old = $this->company('Acme Hotels');
        $this->assertNull($old->businessKey);
        $data = $this->getJson(route('outreach.companies.data'))->assertOk();
        $this->assertNull($data->json('data.companies.0.businessKey'));
        $this->assertSame('Acme Hotels', $data->json('data.companies.0.name'));

        $this->postJson(route('outreach.companies.save'), [
            'id' => $old->id, 'businessKey' => 'meetly', 'autoTag' => 'off', 'mailboxMode' => 'main',
            'dailySendCap' => 20, 'warmupStartCap' => 5, 'warmupIncrementPerDay' => 1,
        ])->assertOk();
        $this->assertSame('meetly', $old->fresh()->businessKey);
        $this->assertSame('LemonJuice.io', $old->fresh()->name);
    }

    // ==================== the spam scorer ====================

    public function test_the_inbox_spam_check_asks_spamassassin_and_nothing_else(): void
    {
        $this->sendingSettings();
        $this->handOverFlow('Main flow');
        $lead = $this->lead(1);
        $this->tick();
        $this->sendAll(1);
        $this->reply($lead, 'Tell me more');
        $this->tick();
        $conversation = $this->conversation($lead);

        $down = false;
        Http::fake([
            'spamcheck.postmarkapp.com/*' => function () use (&$down) {
                return $down ? Http::response('down', 503) : Http::response([
                    'success' => true,
                    'score' => '3.4',
                    'report' => " pts rule name              description\n"
                        . "---- ---------------------- --------------------------------------------------\n"
                        . " 1.5 SUBJ_ALL_CAPS          Subject is all capitals\n"
                        . " 0.0 HTML_MESSAGE           BODY: HTML included in message\n"
                        . " 1.9 LOTS_OF_MONEY          Huge... sums of money\n"
                        . "                            and more words\n",
                ]);
            },
        ]);

        $this->actingAs($this->admin());
        $payload = ['conversationId' => $conversation->id, 'subject' => 'BIG MONEY OFFER', 'body' => "Hi,\n\nEarn millions in cash with us.\n\nJohn"];
        $res = $this->postJson(route('mailbox.spamcheck'), $payload)->assertOk();

        $this->assertTrue($res->json('data.assassin.available'));
        $this->assertSame(3.4, $res->json('data.assassin.score'));
        $rules = collect($res->json('data.assassin.rules'))->keyBy('name');
        $this->assertSame(['LOTS_OF_MONEY', 'SUBJ_ALL_CAPS'], $rules->keys()->all());
        $this->assertSame('The subject is in capital letters.', $rules['SUBJ_ALL_CAPS']['plain']);
        $this->assertStringContainsString('and more words', $rules['LOTS_OF_MONEY']['says']);
        // the sending address's SPF / DMARC / MX are not read for it (2026-12-17: "make the spam score simpler")
        $this->assertArrayNotHasKey('sender', $res->json('data'));

        // What goes to Postmark is the reply from the mailbox, never the lead's address.
        Http::assertSent(function ($request) use ($lead) {
            $raw = (string) ($request->data()['email'] ?? '');

            return str_contains($raw, 'From: "John" <john@johntugare.test>')
                && str_contains($raw, 'To: Owner <owner@example.com>')
                && str_contains($raw, 'Subject: BIG MONEY OFFER')
                && !str_contains($raw, $lead->email);
        });

        // The same words are not asked twice.
        $this->postJson(route('mailbox.spamcheck'), $payload)->assertOk();
        Http::assertSentCount(1);

        // When the checker is down, the page still gets an answer.
        $down = true;
        $down = $this->postJson(route('mailbox.spamcheck'), array_merge($payload, ['body' => 'Something else entirely, John']))->assertOk();
        $this->assertFalse($down->json('data.assassin.available'));
        $this->assertNotEmpty($down->json('data.assassin.error'));
    }

    // ==================== the pages ====================

    public function test_the_inbox_settings_searches_and_flow_editor_pages_open(): void
    {
        $this->sendingSettings();
        $tg = $this->company('TouristGuide.ph');
        $flow = $this->handOverFlow('Guide flow', $tg);
        $lead = $this->lead(1);
        $this->tick();
        $this->sendAll(1);
        $this->reply($lead, 'Tell me more', 'c' . $tg->id);
        $this->tick();
        $conversation = $this->conversation($lead, 'c' . $tg->id);
        $this->assertNotNull($conversation);

        $this->actingAs($this->admin());
        $this->get(route('mailbox.index'))->assertOk()->assertSee('TouristGuide.ph');
        $this->get(route('mailbox.index', ['c' => $conversation->id]))->assertOk();
        $this->get(route('mailbox.index', ['lead' => $lead->id]))->assertOk();
        // the company mailboxes are in Mailbox > Settings; Lead Finder's old tab link lands there
        $this->get(route('mailbox.settings'))->assertOk()->assertSee('companyCards', false);
        $this->get(route('outreach.settings', ['tab' => 'companies']))->assertRedirect(route('mailbox.settings', ['tab' => 'companies']));
        $this->get(route('outreach.settings'))->assertOk()->assertDontSee('companyCards', false);
        $this->get(route('outreach.batches'))->assertOk()->assertSee('TouristGuide.ph');
        $this->get(route('outreach.aiflows'))->assertOk();
        $this->get(route('outreach.aiflows.edit', ['id' => $flow->id]))->assertOk()->assertSee('flowCompany', false);
    }
}

/** Records each email with the address it was sent from. */
class FakeCompanyMailer extends SmtpMailerService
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
        $messageId = 'co' . (count(self::$sent) + 1) . '@sender.test';

        self::$sent[] = [
            'from' => (string) $this->settings->smtpFromEmail,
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

    public function testConnection(): array
    {
        return ['success' => true, 'error' => null];
    }
}
