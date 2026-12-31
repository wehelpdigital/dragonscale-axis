<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachInboxFolder;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowGraph;
use App\Modules\OutreachEngine\Services\Flows\FlowStarters;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\Inbox\Conversations;
use App\Modules\OutreachEngine\Services\InboundProcessor;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Support\Businesses;
use Carbon\Carbon;

/**
 * Lead Finder Inbox as a mailbox (2026-12-17): a new email to a lead or any address (which
 * becomes a contact no flow writes to), copies (Cc), forwarding an email outside the lead's
 * thread, folders, stars, the Trash and the bulk actions, the list's views and search, and
 * "Other mail" (senders that match no lead: answered or deleted). SMTP and IMAP are faked.
 */
class LeadFinderInboxMailTest extends OutreachTestCase
{
    private int $uid = 0;

    protected function setUp(): void
    {
        parent::setUp();

        FakeInboxMailer::$sent = [];
        $this->app->bind(SmtpMailerService::class, function ($app, $params) {
            return new FakeInboxMailer($params['settings']);
        });
        // no DNS lookup leaves the test (the spam check, where email to a domain goes)
        InboxDns::$records = [];
        $this->app->instance(DnsAuthService::class, new InboxDns());
        $this->actingAs($this->admin());
    }

    // ==================== helpers ====================

    private function sendingSettings(): OutreachSetting
    {
        return $this->settings([
            'smtpHost' => 'smtp.gmail.com', 'smtpPort' => 587, 'smtpUsername' => 'john@johntugare.test', 'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@johntugare.test', 'smtpFromName' => 'John',
            'imapHost' => 'imap.gmail.com', 'imapPort' => 993, 'imapUsername' => 'john@johntugare.test', 'imapPassword' => 'app-password',
            'outreachEnabled' => true, 'sendDays' => '1,2,3,4,5,6,7', 'sendWindowStart' => '00:00:00', 'sendWindowEnd' => '23:59:59',
            'minDelayMinutes' => 0, 'maxDelayMinutes' => 0, 'dailySendCap' => 20,
            'verificationEnabled' => false, 'requireVerifiedEmail' => false, 'aiRephraseEnabled' => false,
        ]);
    }

    private function company(string $name): OutreachCompany
    {
        $slug = strtolower(preg_replace('/[^a-z]/i', '', $name));

        return OutreachCompany::create([
            'usersId' => $this->admin()->id, 'businessKey' => Businesses::guess($name, null), 'name' => $name, 'color' => '#34c38f',
            'autoTag' => OutreachCompany::TAG_OFF, 'mailboxMode' => OutreachCompany::MAILBOX_OWN,
            'fromName' => $name, 'fromEmail' => 'hello@' . $slug . '.test',
            'smtpHost' => 'smtp.' . $slug . '.test', 'smtpPort' => 587, 'smtpUsername' => 'hello@' . $slug . '.test',
            'smtpPassword' => 'company-secret', 'smtpEncryption' => 'tls', 'dailySendCap' => 20, 'delete_status' => 'active',
        ]);
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id, 'placeId' => 'ChIJmail' . $n, 'businessName' => 'Sunset Resort ' . $n,
            'city' => 'Bauang', 'province' => 'La Union', 'email' => 'owner' . $n . '@resort' . $n . '.test',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED, 'outreachStatus' => OutreachLead::OUTREACH_UNCONTACTED,
            'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    /** An email read from the main mailbox. */
    private function incoming(string $from, string $text, array $over = []): ?OutreachInboundMessage
    {
        $settings = OutreachSetting::query()->where('usersId', $this->admin()->id)->first();
        $box = (new Mailboxes($settings))->byKey('main');
        $this->uid++;

        return (new InboundProcessor($box->settings, new ImapClientService($box->settings), $box))->ingest($this->admin()->id, array_merge([
            'uid' => (string) $this->uid, 'from' => $from, 'fromName' => 'Someone', 'messageId' => 'in' . $this->uid . '@them.test',
            'subject' => 'Hello there', 'text' => $text, 'date' => Carbon::now('Asia/Manila')->format('Y-m-d H:i:s'),
        ], $over));
    }

    /** A conversation with one email from the lead in it. */
    private function talking(OutreachLead $lead, string $text = 'How much is a listing?'): OutreachConversation
    {
        $message = $this->incoming($lead->email, $text, ['subject' => 'Re: Quick question']);
        $this->assertSame((int) $lead->id, (int) $message->leadId);

        return Conversations::open($this->admin()->id, (int) $lead->id, 'main', null, OutreachConversation::SOURCE_REPLY);
    }

    private function ids(array $query): array
    {
        return array_column($this->getJson(route('mailbox.threads', $query))->assertOk()->json('data.threads'), 'id');
    }

    private function organize(array $ids, string $action, array $extra = [])
    {
        return $this->postJson(route('mailbox.organize'), array_merge(['ids' => $ids, 'action' => $action], $extra));
    }

    // ==================== writing ====================

    public function test_a_new_email_to_any_address_makes_a_contact_and_opens_its_conversation(): void
    {
        $this->sendingSettings();

        $this->postJson(route('mailbox.compose'), [
            'mailbox' => 'main', 'to' => 'Owner@NewPlace.test', 'toName' => 'New Place Inn', 'cc' => 'boss@ours.test',
            'subject' => 'Your listing', 'body' => "Hi,\n\nSee www.touristguide.ph for your page.\n\nJohn",
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.newContact', true);

        $this->assertCount(1, FakeInboxMailer::$sent);
        $mail = FakeInboxMailer::$sent[0];
        $this->assertSame('owner@newplace.test', $mail['to']);
        $this->assertSame('john@johntugare.test', $mail['from']);
        $this->assertSame(['boss@ours.test'], $mail['cc']);
        $this->assertNull($mail['inReplyTo']);
        $this->assertStringContainsString('<a href="https://www.touristguide.ph"', $mail['body']);

        // the address is a contact now: a lead no flow starts on
        $contact = OutreachLead::query()->where('email', 'owner@newplace.test')->firstOrFail();
        $this->assertSame('New Place Inn', $contact->businessName);
        $this->assertSame('inbox', $contact->emailSource);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $contact->outreachStatus);
        $this->assertStringStartsWith('inbox:', $contact->placeId);

        $conversation = OutreachConversation::query()->where('leadId', $contact->id)->firstOrFail();
        $this->assertSame(OutreachConversation::SOURCE_COMPOSED, $conversation->source);
        $this->assertSame('main', $conversation->mailbox);
        $this->assertContains((int) $conversation->id, $this->ids(['view' => 'sent']));
        $this->assertContains((int) $conversation->id, $this->ids(['view' => 'inbox']));

        $entry = collect($this->getJson(route('mailbox.thread', ['conversationId' => $conversation->id]))->assertOk()->json('data.entries'))
            ->firstWhere('type', 'reply');
        $this->assertSame('new', $entry['outKind']);
        $this->assertSame('owner@newplace.test', $entry['to']);
        $this->assertSame('boss@ours.test', $entry['cc']);

        $flow = OutreachFlow::create([
            'usersId' => $this->admin()->id, 'name' => 'Cold', 'status' => OutreachFlow::STATUS_ON, 'source' => 'test',
            'graph' => FlowGraph::from(['version' => 1, 'steps' => [
                ['id' => 's1', 'kind' => 'start', 'data' => ['onlyVerified' => false]],
                FlowStarters::send('s2', ['subject' => 'Hi', 'body' => 'Hello']), FlowStarters::end('s3'),
            ]])->toJson(), 'replyRule' => OutreachFlow::REPLY_STOP, 'delete_status' => 'active',
        ]);
        $this->artisan('outreach:flows')->assertExitCode(0);
        $this->assertSame(0, OutreachFlowRun::query()->where('flowId', $flow->id)->where('leadId', $contact->id)->count());

        // a lead from a search, picked in "To": no new contact; it is "contacted" now
        $lead = $this->lead(1);
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => $lead->email, 'leadId' => $lead->id, 'subject' => 'Hello', 'body' => 'Hi there, a question.'])
            ->assertOk()->assertJsonPath('data.newContact', false)->assertJsonPath('data.leadId', $lead->id);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->fresh()->outreachStatus);
        $this->assertSame(2, OutreachLead::query()->count());

        // a second email to them joins the same conversation
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => $lead->email, 'subject' => 'Again', 'body' => 'One more thing.'])->assertOk();
        $this->assertSame(1, OutreachConversation::query()->where('leadId', $lead->id)->count());

        // from a company's own mailbox
        $co = $this->company('TouristGuide');
        $res = $this->postJson(route('mailbox.compose'), ['mailbox' => 'c' . $co->id, 'to' => $lead->email, 'subject' => 'From the guide', 'body' => 'Hello from the guide.'])->assertOk();
        $this->assertSame('hello@touristguide.test', end(FakeInboxMailer::$sent)['from']);
        $this->assertSame('c' . $co->id, OutreachConversation::query()->find($res->json('data.conversationId'))->mailbox);

        // refused: the do-not-email list, a bad copy, too many copies, a mailbox that cannot send
        OutreachSuppression::create(['usersId' => $this->admin()->id, 'email' => 'gone@away.test', 'reason' => 'unsubscribed', 'delete_status' => 'active']);
        $before = count(FakeInboxMailer::$sent);
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'gone@away.test', 'subject' => 'Hi', 'body' => 'Hello'])->assertStatus(422);
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'a@b.test', 'cc' => 'not-an-address', 'subject' => 'Hi', 'body' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('message', '"not-an-address" in Cc is not an email address.');
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'a@b.test', 'cc' => 'a1@x.test, a2@x.test, a3@x.test, a4@x.test, a5@x.test, a6@x.test', 'subject' => 'Hi', 'body' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('message', 'At most 5 addresses in Cc.');
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'c999', 'to' => 'a@b.test', 'subject' => 'Hi', 'body' => 'Hello'])->assertStatus(422);
        $this->assertCount($before, FakeInboxMailer::$sent);

        // "To" suggestions
        $this->getJson(route('mailbox.contacts', ['q' => 'sunset']))->assertOk()->assertJsonPath('data.contacts.0.email', $lead->email);
    }

    public function test_a_reply_can_carry_copies(): void
    {
        $this->sendingSettings();
        $conversation = $this->talking($this->lead(1));

        $this->postJson(route('mailbox.reply'), ['conversationId' => $conversation->id, 'subject' => 'Re: Quick question', 'body' => 'It is 1,500 a month.', 'cc' => 'maria@ours.test; boss@ours.test'])
            ->assertOk();

        $this->assertSame(['maria@ours.test', 'boss@ours.test'], FakeInboxMailer::$sent[0]['cc']);
        $row = OutreachInboundMessage::query()->outbound()->firstOrFail();
        $this->assertSame('reply', $row->outKind);
        $this->assertSame('maria@ours.test, boss@ours.test', $row->ccEmails);
    }

    public function test_forwarding_sends_an_email_to_someone_else_outside_the_lead_s_thread(): void
    {
        $this->sendingSettings();
        $lead = $this->lead(1);
        $conversation = $this->talking($lead, "Do you list resorts in Bauang?\n\nMaria");
        $message = OutreachInboundMessage::query()->inbound()->firstOrFail();

        $this->postJson(route('mailbox.forward'), [
            'conversationId' => $conversation->id, 'entryId' => 'msg-' . $message->id, 'to' => 'colleague@ours.test', 'note' => 'Can you take this one?',
        ])->assertOk()->assertJsonPath('success', true);

        $mail = FakeInboxMailer::$sent[0];
        $this->assertSame('colleague@ours.test', $mail['to']);
        $this->assertSame('Fwd: Re: Quick question', $mail['subject']);
        $this->assertStringContainsString('Can you take this one?', $mail['body']);
        $this->assertStringContainsString('Forwarded message', $mail['body']);
        $this->assertStringContainsString('Do you list resorts in Bauang?', $mail['body']);
        $this->assertNull($mail['inReplyTo']);

        $forward = OutreachInboundMessage::query()->outbound()->firstOrFail();
        $this->assertSame('forward', $forward->outKind);
        $this->assertSame('colleague@ours.test', $forward->toEmail);
        $entry = collect($this->getJson(route('mailbox.thread', ['conversationId' => $conversation->id]))->json('data.entries'))->firstWhere('outKind', 'forward');
        $this->assertSame('colleague@ours.test', $entry['to']);

        // the next reply to the lead threads onto their email, never the forward
        $this->postJson(route('mailbox.reply'), ['conversationId' => $conversation->id, 'subject' => 'Re: Quick question', 'body' => 'Yes we do.'])->assertOk();
        $reply = FakeInboxMailer::$sent[1];
        $this->assertSame($message->messageId, $reply['inReplyTo']);
        $this->assertNotContains($mail['messageId'], $reply['references']);

        // only this conversation's emails can be forwarded
        $other = $this->talking($this->lead(2), 'Another question');
        $theirs = OutreachInboundMessage::query()->where('leadId', $other->leadId)->firstOrFail();
        $this->postJson(route('mailbox.forward'), ['conversationId' => $conversation->id, 'entryId' => 'msg-' . $theirs->id, 'to' => 'colleague@ours.test'])
            ->assertStatus(404);
    }

    // ==================== answers ====================

    public function test_an_answer_from_another_address_joins_the_conversation_of_the_email_it_answers(): void
    {
        $this->sendingSettings();

        $res = $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'owner@newplace.test', 'subject' => 'Your listing', 'body' => 'Hello there.'])
            ->assertOk();
        $conversationId = (int) $res->json('data.conversationId');
        $ours = FakeInboxMailer::$sent[0]['messageId'];
        $contact = OutreachLead::query()->where('email', 'owner@newplace.test')->firstOrFail();

        // from the address it went to
        $this->assertSame((int) $contact->id, (int) $this->incoming('owner@newplace.test', 'Thanks!', ['subject' => 'Re: Your listing'])->leadId);

        // from their other address, threaded on our email: the same conversation, not Other mail
        $answer = $this->incoming('maria.owner@gmail.test', "Yes, send the details.\n\nOn Wed, John wrote:\n> Hello there.", [
            'subject' => 'Re: Your listing', 'inReplyTo' => $ours, 'references' => '<' . $ours . '>',
        ]);
        $this->assertSame((int) $contact->id, (int) $answer->leadId);
        $bodies = array_column(array_filter(
            $this->getJson(route('mailbox.thread', ['conversationId' => $conversationId]))->assertOk()->json('data.entries'),
            function ($e) { return $e['type'] === 'received'; }
        ), 'newPart');
        $this->assertContains('Yes, send the details.', array_map('trim', $bodies));
        $this->assertSame([], $this->getJson(route('mailbox.other'))->assertOk()->json('data.senders'));

        // an answer to a forward is the colleague's: their own conversation, not the lead's
        $lead = $this->lead(1);
        $conversation = $this->talking($lead, 'Do you list resorts?');
        $message = OutreachInboundMessage::query()->inbound()->where('leadId', $lead->id)->firstOrFail();
        $this->postJson(route('mailbox.forward'), ['conversationId' => $conversation->id, 'entryId' => 'msg-' . $message->id, 'to' => 'colleague@ours.test'])
            ->assertOk();
        $forwardId = end(FakeInboxMailer::$sent)['messageId'];
        $theirs = $this->incoming('colleague@ours.test', 'I will call them.', ['subject' => 'Re: Fwd: Re: Quick question', 'inReplyTo' => $forwardId]);
        $this->assertNotSame((int) $lead->id, (int) $theirs->leadId);
        $this->assertSame('colleague@ours.test', OutreachLead::query()->find($theirs->leadId)->email);
    }

    public function test_an_answer_goes_to_the_lead_whose_email_it_answers_when_several_share_the_address(): void
    {
        $this->sendingSettings();
        $first = $this->lead(1, ['email' => 'tester@gmail.test']);
        $second = $this->lead(2, ['email' => 'tester@gmail.test']);

        // written to the second one (picked in To)
        $conversationId = (int) $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'tester@gmail.test', 'leadId' => $second->id,
            'subject' => 'Test', 'body' => 'Hello there.'])->assertOk()->json('data.conversationId');
        $ours = FakeInboxMailer::$sent[0]['messageId'];

        $answer = $this->incoming('tester@gmail.test', 'Got it.', ['subject' => 'Re: Test', 'inReplyTo' => $ours]);
        $this->assertSame((int) $second->id, (int) $answer->leadId);
        $this->assertContains('received', array_column($this->getJson(route('mailbox.thread', ['conversationId' => $conversationId]))->json('data.entries'), 'type'));

        // with nothing to thread on: the one talked with in this mailbox
        $this->assertSame((int) $second->id, (int) $this->incoming('tester@gmail.test', 'One more thing.')->leadId);
        $this->assertNotSame((int) $first->id, (int) $second->id);
    }

    public function test_an_email_is_stored_once_and_a_number_another_email_holds_does_not_drop_it(): void
    {
        $this->sendingSettings();
        $lead = $this->lead(1);

        $first = $this->incoming($lead->email, 'First.', ['uid' => '7', 'uidValidity' => '100', 'messageId' => 'one@them.test']);
        $this->assertSame('7', $first->messageUid);
        // the same email under another number (moved out of Spam): once
        $this->assertNull($this->incoming($lead->email, 'First.', ['uid' => '9', 'uidValidity' => '100', 'messageId' => 'one@them.test']));

        // the mailbox switched to another account: its UID 7 is another email
        $other = $this->incoming($lead->email, 'Second.', ['uid' => '7', 'uidValidity' => '555', 'messageId' => 'two@them.test']);
        $this->assertNotNull($other);
        $this->assertSame('7#555', $other->messageUid);
        $this->assertNull($this->incoming($lead->email, 'Second.', ['uid' => '7', 'uidValidity' => '555', 'messageId' => 'two@them.test']));
        $this->assertSame(2, OutreachInboundMessage::query()->inbound()->count());

        // the next check skips a number only while the folder keeps its UIDVALIDITY
        $settings = OutreachSetting::query()->where('usersId', $this->admin()->id)->first();
        $box = (new Mailboxes($settings))->main();
        $imap = new RecordingImap($box->settings);
        (new InboundProcessor($box->settings, $imap, $box))->run($this->admin()->id);
        // (9 was never stored: the same email as 7)
        $this->assertEqualsCanonicalizing(['7@100', '7@555'], $imap->skipped);
        $this->assertSame(['5', '7', '8'], ImapClientService::withoutKnown(['5', '7', '8'], ['7@100'], '555'));
        $this->assertSame(['5', '8'], ImapClientService::withoutKnown(['5', '7', '8'], ['7@100'], '100'));
        $this->assertSame(['5', '8'], ImapClientService::withoutKnown(['5', '7', '8'], ['7'], '555'));
    }

    public function test_missing_an_answer_finds_each_email_from_an_address_and_brings_one_in(): void
    {
        $this->sendingSettings();
        $this->company('TouristGuide'); // sends, no IMAP
        $this->app->bind(ImapClientService::class, function ($app, $params) {
            return new FakeLookImap($params['settings']);
        });

        $conversationId = (int) $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'wehelp@gmail.test', 'subject' => 'Test', 'body' => 'Hello there.'])
            ->assertOk()->json('data.conversationId');
        $ours = FakeInboxMailer::$sent[0]['messageId'];
        $in = $this->incoming('wehelp@gmail.test', 'It came in.', ['uid' => '11', 'uidValidity' => '1', 'messageId' => 'came@gmail.test', 'inReplyTo' => $ours]);
        $now = Carbon::now('Asia/Manila');
        $mail = function ($uid, $id, $date, $subject) use ($ours) {
            return ['uid' => $uid, 'uidValidity' => '1', 'messageId' => $id, 'inReplyTo' => $ours, 'references' => '<' . $ours . '>', 'from' => 'wehelp@gmail.test',
                'fromName' => 'We Help', 'subject' => $subject, 'text' => 'Answer ' . $uid, 'html' => null, 'date' => $date->format('Y-m-d H:i:s'), 'isBounce' => false];
        };
        FakeLookImap::$folders = [
            ['kind' => 'inbox', 'folder' => 'INBOX', 'uidValidity' => '1', 'messages' => [
                $mail('11', 'came@gmail.test', $now->copy()->subHour(), 'Re: Test'),
                $mail('12', 'waiting@gmail.test', $now->copy()->subMinutes(2), 'Re: Test again'),
                $mail('3', 'old@gmail.test', $now->copy()->subDays(5), 'Re: Old'),
            ]],
            ['kind' => 'spam', 'folder' => '[Gmail]/Spam', 'uidValidity' => '9', 'messages' => [$mail('40', 'spam@gmail.test', $now->copy()->subMinutes(30), 'Re: In spam')]],
            ['kind' => 'all', 'folder' => '[Gmail]/All Mail', 'uidValidity' => '2', 'messages' => [$mail('900', 'came@gmail.test', $now->copy()->subHour(), 'Re: Test')]],
        ];

        $this->postJson(route('mailbox.look'), ['email' => 'nope'])->assertStatus(422);
        $data = $this->postJson(route('mailbox.look'), ['email' => 'WeHelp@gmail.test', 'days' => 7])->assertOk()->json('data');

        $main = collect($data['mailboxes'])->firstWhere('key', 'main');
        $states = collect($main['emails'])->pluck('state', 'subject')->all();
        $this->assertSame(['Re: Test' => 'in', 'Re: Test again' => 'waiting', 'Re: Old' => 'old', 'Re: In spam' => 'spam'], $states);
        $this->assertSame($conversationId, collect($main['emails'])->firstWhere('state', 'in')['conversationId']);
        $this->assertFalse(collect($main['emails'])->firstWhere('state', 'in')['canBring']);
        $this->assertTrue(collect($main['emails'])->firstWhere('state', 'spam')['canBring']);

        $company = collect($data['mailboxes'])->first(function ($m) { return $m['key'] !== 'main'; });
        $this->assertStringContainsString('no IMAP (reading) details', $company['note']);
        $this->assertSame('wehelp@gmail.test', $data['leads'][0]['name']);
        $this->assertSame('john@johntugare.test', $data['sent'][0]['from']);

        // bring in the one from Spam: it joins the conversation
        $res = $this->postJson(route('mailbox.bring'), ['mailbox' => 'main', 'folder' => 'spam', 'uid' => '40'])->assertOk();
        $this->assertSame('in', $res->json('data.state'));
        $this->assertSame($conversationId, $res->json('data.conversationId'));
        $this->assertStringStartsWith('Brought in.', $res->json('message'));
        $this->assertSame('spam-40', OutreachInboundMessage::query()->where('messageId', 'spam@gmail.test')->value('messageUid'));
        $this->assertStringStartsWith('It was already in.', $this->postJson(route('mailbox.bring'), ['mailbox' => 'main', 'folder' => 'spam', 'uid' => '40'])->assertOk()->json('message'));
        $this->postJson(route('mailbox.bring'), ['mailbox' => 'main', 'folder' => 'spam', 'uid' => '41'])->assertStatus(404);
        $this->postJson(route('mailbox.bring'), ['mailbox' => 'main', 'folder' => 'drafts', 'uid' => '40'])->assertStatus(422);

        // nothing from an address
        FakeLookImap::$folders = [['kind' => 'inbox', 'folder' => 'INBOX', 'uidValidity' => '1', 'messages' => []]];
        $main = collect($this->postJson(route('mailbox.look'), ['email' => 'nobody@gmail.test'])->assertOk()->json('data.mailboxes'))->firstWhere('key', 'main');
        $this->assertStringContainsString('No email from nobody@gmail.test reached this mailbox', $main['note']);

        $this->get(route('mailbox.index'))->assertOk()->assertSee('id="lookModal"', false)->assertSee('Missing an answer?');
    }

    public function test_check_for_replies_says_what_each_mailbox_saw_and_where_the_newest_emails_are(): void
    {
        $this->sendingSettings();
        $this->app->bind(ImapClientService::class, function ($app, $params) {
            return new FakeCheckImap($params['settings']);
        });
        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'wehelp@gmail.test', 'subject' => 'Test', 'body' => 'Hello there.'])->assertOk();

        // a new email from the lead (not an answer), and one from someone who is no lead
        $now = Carbon::now('Asia/Manila');
        $mail = function ($uid, $from, $subject, $minutes) use ($now) {
            return ['uid' => $uid, 'uidValidity' => '1', 'messageId' => 'm' . $uid . '@mail.test', 'inReplyTo' => null, 'references' => '', 'from' => $from,
                'fromName' => '', 'subject' => $subject, 'text' => 'Hello', 'html' => null, 'date' => $now->copy()->subMinutes($minutes)->format('Y-m-d H:i:s'), 'isBounce' => false];
        };
        FakeCheckImap::$found = 4;
        FakeCheckImap::$messages = [$mail('21', 'wehelp@gmail.test', 'A new email', 5), $mail('22', 'stranger@else.test', 'Who is this', 1)];

        $res = $this->postJson(route('mailbox.fetch'))->assertOk()->assertJsonPath('message', '2 new messages.');
        $lines = $res->json('data.lines');
        $this->assertSame('Main mailbox <john@johntugare.test>: 4 emails in INBOX in the last 3 days, 2 new.', $lines[0]);
        $this->assertStringStartsWith('· stranger@else.test "Who is this"', $lines[1]);
        $this->assertStringEndsWith(': in the conversation with stranger@else.test, in the Inbox.', $lines[1]);
        $this->assertStringStartsWith('· wehelp@gmail.test "A new email"', $lines[2]);
        $this->assertStringEndsWith(': in the conversation with wehelp@gmail.test, in the Inbox.', $lines[2]);
        // the automatic check never read it
        $this->assertStringContainsString('The automatic check (every minute) had never read it', end($lines));

        // read again by the automatic check; the folder is empty now
        $settings = OutreachSetting::query()->where('usersId', $this->admin()->id)->first();
        (new Mailboxes($settings))->byKey('main')->recordCheck(null);
        FakeCheckImap::$found = 0;
        FakeCheckImap::$messages = [];
        $lines = $this->postJson(route('mailbox.fetch'))->assertOk()->json('data.lines');
        $this->assertSame('Main mailbox <john@johntugare.test>: 0 emails in INBOX in the last 3 days, nothing new.', $lines[0]);
        $this->assertCount(4, $lines); // the two stored still listed
        $this->assertSame('Nothing at all came into INBOX in the last 3 days: mail sent to john@johntugare.test is not reaching it (another folder, or a forward?).', $lines[3]);
        $this->assertStringNotContainsString('automatic check', implode("\n", $lines));

        // it reads another account than the one it sends from
        $settings->update(['imapUsername' => 'me@gmail.test']);
        $lines = $this->postJson(route('mailbox.fetch'))->assertOk()->json('data.lines');
        $this->assertStringStartsWith('Main mailbox <john@johntugare.test> (signed in as me@gmail.test): 0 emails', $lines[0]);
        $this->assertStringEndsWith('check that me@gmail.test is the account that gets john@johntugare.test\'s mail.', $lines[3]);

        // a sign-in that fails says so
        FakeCheckImap::$error = 'IMAP login failed.';
        $res = $this->postJson(route('mailbox.fetch'))->assertStatus(422);
        $this->assertSame(['Main mailbox <john@johntugare.test> (signed in as me@gmail.test): could not check: IMAP login failed.'], $res->json('data.lines'));
        $this->assertStringContainsString('IMAP login failed.', $res->json('message'));
        FakeCheckImap::$error = null;
    }

    public function test_a_mailbox_whose_domain_sends_its_email_to_the_website_says_so(): void
    {
        // (johntugare.com: the MX named the domain itself, which had moved to the website's server)
        $settings = $this->sendingSettings();
        $settings->update(['imapHost' => 'mail.johntugare.test']);
        InboxDns::$records = [
            'johntugare.test' => [DNS_MX => [['host' => 'johntugare.test', 'type' => 'MX', 'pri' => 0, 'target' => 'johntugare.test']],
                DNS_A => [['host' => 'johntugare.test', 'type' => 'A', 'ip' => '103.133.1.1']]],
            'mail.johntugare.test' => [DNS_A => [['host' => 'mail.johntugare.test', 'type' => 'A', 'ip' => '15.235.219.232']]],
        ];
        $flag = 'Email to johntugare.test is delivered to johntugare.test (103.133.1.1), which is your website\'s address, not the mail server this mailbox reads (mail.johntugare.test, 15.235.219.232).';

        // "Missing an answer?" finds nothing, and says why
        $this->app->bind(ImapClientService::class, function ($app, $params) {
            return new FakeLookImap($params['settings']);
        });
        FakeLookImap::$folders = [['kind' => 'inbox', 'folder' => 'INBOX', 'uidValidity' => '1', 'messages' => []]];
        $main = collect($this->postJson(route('mailbox.look'), ['email' => 'wehelp@gmail.test'])->assertOk()->json('data.mailboxes'))->firstWhere('key', 'main');
        $this->assertStringContainsString('No email from wehelp@gmail.test reached this mailbox', $main['note']);
        $this->assertStringContainsString($flag . ' So no email sent to a johntugare.test address reaches it. Change the MX record to mail.johntugare.test.', $main['note']);
        $this->assertStringNotContainsString('check the answer was sent to that address', $main['note']);

        // so does Check for replies, right under what it read
        $this->app->bind(ImapClientService::class, function ($app, $params) {
            return new FakeCheckImap($params['settings']);
        });
        FakeCheckImap::$found = 0;
        FakeCheckImap::$messages = [];
        $lines = $this->postJson(route('mailbox.fetch'))->assertOk()->json('data.lines');
        $this->assertStringStartsWith('Answers do not arrive: ' . $flag, $lines[1]);

        // fixed: neither says it
        InboxDns::$records['johntugare.test'][DNS_MX][0]['target'] = 'mail.johntugare.test';
        $lines = $this->postJson(route('mailbox.fetch'))->assertOk()->json('data.lines');
        $this->assertStringNotContainsString('Answers do not arrive', implode("\n", $lines));
    }

    public function test_the_inbox_says_when_a_mailbox_cannot_read_its_replies(): void
    {
        // the main mailbox sends but has no IMAP
        $this->settings([
            'smtpHost' => 'smtp.gmail.com', 'smtpPort' => 587, 'smtpUsername' => 'john@johntugare.test', 'smtpPassword' => 'app-password',
            'smtpFromEmail' => 'john@johntugare.test', 'smtpFromName' => 'John',
            'outreachEnabled' => true, 'sendDays' => '1,2,3,4,5,6,7', 'sendWindowStart' => '00:00:00', 'sendWindowEnd' => '23:59:59',
            'minDelayMinutes' => 0, 'maxDelayMinutes' => 0, 'dailySendCap' => 20,
            'verificationEnabled' => false, 'requireVerifiedEmail' => false, 'aiRephraseEnabled' => false,
        ]);
        $co = $this->company('TouristGuide');

        $this->postJson(route('mailbox.compose'), ['mailbox' => 'main', 'to' => 'owner@newplace.test', 'subject' => 'Hi', 'body' => 'Hello there.'])
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'john@johntugare.test has no IMAP (reading) details yet'));

        // "Check now" names both, and reads nothing
        $res = $this->postJson(route('mailbox.fetch'))->assertStatus(422);
        $this->assertStringContainsString('Replies to the main mailbox, TouristGuide are not read', $res->json('message'));

        // the last check of each mailbox is kept: a company's on its row, the main one's in the cache
        $boxes = new Mailboxes(OutreachSetting::query()->where('usersId', $this->admin()->id)->first());
        $main = $boxes->main();
        $this->assertNull($main->present()['checkedAt']);
        $main->recordCheck('Authentication failed.');
        $shown = (new Mailboxes(OutreachSetting::query()->where('usersId', $this->admin()->id)->first()))->main()->present();
        $this->assertNotNull($shown['checkedAt']);
        $this->assertSame('Authentication failed.', $shown['checkError']);

        $own = $boxes->byKey('c' . $co->id);
        $this->assertInstanceOf(Mailbox::class, $own);
        $own->recordCheck(null);
        $this->assertNotNull($co->fresh()->lastFetchAt);
        $this->assertNull($co->fresh()->lastFetchError);

        // the page carries the mailbox list with it
        $this->get(route('mailbox.index'))->assertOk()->assertSee('id="cmpFromNote"', false);
    }

    // ==================== organizing ====================

    public function test_folders_stars_the_trash_and_bulk_actions_organize_the_inbox(): void
    {
        $this->sendingSettings();
        $a = $this->talking($this->lead(1), 'We want the premium listing.');
        $b = $this->talking($this->lead(2));
        $c = $this->talking($this->lead(3));

        $folder = $this->postJson(route('mailbox.folderSave'), ['name' => 'Hot leads', 'color' => '#f46a6a'])->assertOk()->json('data.id');
        $this->postJson(route('mailbox.folderSave'), ['name' => 'hot  LEADS'])->assertStatus(422);
        $this->postJson(route('mailbox.folderSave'), ['name' => 'Bad colour', 'color' => 'red'])->assertStatus(422);

        $this->organize([$a->id, $b->id], 'folder', ['folderId' => $folder])->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids(['view' => 'folder', 'folderId' => $folder]));
        $list = $this->getJson(route('mailbox.threads', ['view' => 'inbox']))->json('data');
        $this->assertSame(2, $list['folders'][0]['count']);
        $this->assertSame('Hot leads', collect($list['threads'])->firstWhere('id', $a->id)['folderName']);

        $this->organize([$a->id], 'star')->assertOk();
        $this->assertSame([$a->id], $this->ids(['view' => 'starred']));

        // the Trash: out of every other view; a new email from them brings it back
        $this->organize([$b->id], 'trash')->assertOk();
        $this->assertNotContains($b->id, $this->ids(['view' => 'inbox']));
        $this->assertNotContains($b->id, $this->ids(['view' => 'all']));
        $this->assertSame([$b->id], $this->ids(['view' => 'trash']));
        $this->assertSame(1, $this->getJson(route('mailbox.threads', ['view' => 'inbox']))->json('data.folders.0.count'));
        Conversations::open($this->admin()->id, (int) $b->leadId, 'main', null, OutreachConversation::SOURCE_REPLY);
        $this->assertNull($b->fresh()->trashedAt);
        $this->assertContains($b->id, $this->ids(['view' => 'inbox']));

        // done / open
        $this->organize([$c->id], 'done')->assertOk();
        $this->assertSame([$c->id], $this->ids(['view' => 'done']));
        $this->organize([$c->id], 'open')->assertOk();
        $this->assertContains($c->id, $this->ids(['view' => 'inbox']));

        // unread / read
        $this->organize([$a->id], 'read')->assertOk();
        $this->assertSame(0, OutreachInboundMessage::query()->where('leadId', $a->leadId)->unread()->count());
        $this->organize([$a->id], 'unread')->assertOk();
        $this->assertSame(1, OutreachInboundMessage::query()->where('leadId', $a->leadId)->unread()->count());

        // search finds words in the emails, not only the lead
        $this->assertSame([$a->id], $this->ids(['view' => 'all', 'search' => 'premium listing']));

        // delete forever: only from the Trash
        $this->organize([$c->id], 'forget')->assertStatus(422);
        $this->organize([$c->id], 'trash')->assertOk();
        $this->organize([$c->id], 'forget')->assertOk();
        $this->assertSame('deleted', $c->fresh()->delete_status);
        $this->assertNotContains($c->id, $this->ids(['view' => 'trash']));

        // deleting the folder keeps its conversations
        $this->postJson(route('mailbox.folderDelete'), ['id' => $folder])->assertOk();
        $this->assertNull($a->fresh()->folderId);
        $this->assertSame('deleted', OutreachInboxFolder::query()->find($folder)->delete_status);

        // never someone else's
        $stranger = $this->admin('other@example.test');
        $theirs = OutreachConversation::create(['usersId' => $stranger->id, 'leadId' => 999, 'mailbox' => 'main', 'status' => 'open', 'source' => 'manual', 'delete_status' => 'active']);
        $this->organize([$theirs->id], 'trash')->assertStatus(404);
        $this->organize([$a->id], 'folder', ['folderId' => 12345])->assertStatus(404);
        $this->organize([$a->id], 'explode')->assertStatus(422);
    }

    // ==================== other mail ====================

    public function test_every_email_that_comes_in_shows_in_the_inbox(): void
    {
        // (the user: "any email should also go to the inbox as long as it is sent to hello@...")
        $this->sendingSettings();
        $this->incoming('new.client@gmail.test', 'Hi, can you list my homestay?', ['fromName' => 'Ana Cruz', 'subject' => 'Listing']);
        $this->incoming('new.client@gmail.test', 'Hello? Any news?', ['fromName' => 'Ana Cruz', 'subject' => 'Re: Listing']);
        $this->incoming('noreply-dmarc-support@google.test', 'Report', ['fromName' => 'Google DMARC', 'subject' => 'Report domain: johntugare.test']);
        $bounce = $this->incoming('mailer-daemon@mail.test', 'Undelivered', ['subject' => 'Mail delivery failed', 'isBounce' => true]);

        // Ana is a contact (no flow writes to her), her two emails one conversation in the Inbox
        $ana = OutreachLead::query()->where('email', 'new.client@gmail.test')->firstOrFail();
        $this->assertSame(['Ana Cruz', OutreachLead::OUTREACH_REPLIED, 'inbox'], [$ana->businessName, $ana->outreachStatus, $ana->emailSource]);
        $this->assertSame(2, OutreachInboundMessage::query()->where('leadId', $ana->id)->count());
        $threads = collect($this->getJson(route('mailbox.threads'))->assertOk()->json('data.threads'));
        $this->assertSame(['Ana Cruz'], $threads->pluck('businessName')->all());   // the DMARC report went to the Trash
        $this->assertSame(2, $threads->firstWhere('businessName', 'Ana Cruz')['unreadCount']);
        $this->assertSame(1, OutreachLead::query()->where('email', 'new.client@gmail.test')->count());

        // a bounce that matches no lead stays in Other mail
        $this->assertNull($bounce->leadId);
        $this->assertSame(['mailer-daemon@mail.test'], collect($this->getJson(route('mailbox.other'))->assertOk()->json('data.senders'))->pluck('email')->all());

        // Other mail stored before this: the next check takes the last 30 days into the Inbox (bounces stay)
        $old = function ($email, $subject, $days) {
            return OutreachInboundMessage::create(['usersId' => $this->admin()->id, 'leadId' => null, 'mailbox' => 'main', 'senderEmail' => $email,
                'senderName' => 'Old Sender', 'subject' => $subject, 'bodyText' => 'Hello', 'direction' => OutreachInboundMessage::DIRECTION_INBOUND,
                'isBounce' => false, 'isReplied' => false, 'receivedAt' => Carbon::now('Asia/Manila')->subDays($days), 'delete_status' => 'active']);
        };
        $recent = $old('gowebdevhero@gmail.test', 'Hello Sir,', 0);
        $stale = $old('long.ago@gmail.test', 'Old', 0);
        $stale->forceFill(['created_at' => Carbon::now('Asia/Manila')->subDays(40)])->save();
        $this->app->bind(ImapClientService::class, function ($app, $params) {
            return new FakeCheckImap($params['settings']);
        });
        FakeCheckImap::$found = 0;
        FakeCheckImap::$messages = [];
        $this->postJson(route('mailbox.fetch'))->assertOk();
        $this->assertNotNull($recent->fresh()->leadId);
        $this->assertContains('Old Sender', collect($this->getJson(route('mailbox.threads'))->json('data.threads'))->pluck('businessName')->all());
        $this->assertNull($stale->fresh()->leadId);
        $this->assertNull($bounce->fresh()->leadId);
    }

    public function test_dmarc_reports_go_to_the_trash_and_count_nowhere(): void
    {
        // (the user: "all dmarc emails should not be counted and should be auto put to trash")
        $this->sendingSettings();
        $ana = $this->incoming('new.client@gmail.test', 'Hi, can you list my homestay?', ['fromName' => 'Ana Cruz', 'subject' => 'Listing']);
        $google = $this->incoming('noreply-dmarc-support@google.com', 'Attached.', ['fromName' => 'Google DMARC', 'subject' => 'Report domain: johntugare.test Submitter: google.com Report-ID: 123']);
        $this->incoming('noreply@dmarc.yahoo.com', 'This is an aggregate report', ['fromName' => 'Yahoo', 'subject' => 'Report Domain: johntugare.test Submitter: Yahoo']);
        $this->incoming('postmaster@amazonses.com', 'Attached.', ['fromName' => 'Amazon SES', 'subject' => 'Dmarc Aggregate Report Domain: {johntugare.test} Submitter: {Amazon SES}']);
        // a person who writes about DMARC, and a lead of a search, stay
        $this->incoming('it.guy@office.test', 'Your DMARC reports say p=none.', ['fromName' => 'Ben IT', 'subject' => 'Re: DMARC report settings']);
        $resort = $this->lead(4);
        $this->incoming($resort->email, 'See our report', ['subject' => 'DMARC report for you']);

        $data = $this->getJson(route('mailbox.threads'))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Ana Cruz', 'Ben IT', 'Sunset Resort 4'], array_column($data['threads'], 'businessName'));
        $this->assertSame(3, $data['unreadTotal']);
        $this->assertSame(0, $data['unmatchedCount']);
        $this->assertSame(3, $this->getJson(route('mailbox.waiting'))->json('data.count'));

        // in the Trash, read, and they open
        $trash = collect($this->getJson(route('mailbox.threads', ['view' => 'trash']))->assertOk()->json('data.threads'));
        $this->assertEqualsCanonicalizing(['Google DMARC', 'Yahoo', 'Amazon SES'], $trash->pluck('businessName')->all());
        $this->assertSame([0, 0, 0], $trash->pluck('unreadCount')->all());
        $open = $this->getJson(route('mailbox.thread', ['conversationId' => $trash->firstWhere('businessName', 'Google DMARC')['id']]))->assertOk()->json('data');
        $this->assertStringContainsString('Report domain: johntugare.test', json_encode($open['entries']));

        // no lead, no reply, no unread email anywhere
        $this->assertNotNull($google->fresh()->readAt);
        $this->assertSame(0, OutreachLead::query()->active()->where('email', 'like', '%dmarc%')->count());
        $this->assertSame(3, OutreachLead::query()->active()->count());
        $this->assertSame(3, OutreachInboundMessage::query()->active()->inbound()->fromPeople($this->admin()->id)->count());
        $this->assertSame(0, OutreachInboundMessage::query()->active()->unread()->where('senderEmail', 'like', '%dmarc%')->count());

        // the next one of the same sender stays there too, also after the Trash was emptied
        $this->incoming('noreply-dmarc-support@google.com', 'Attached.', ['fromName' => 'Google DMARC', 'subject' => 'Report domain: johntugare.test Submitter: google.com Report-ID: 124']);
        $this->assertCount(3, $this->ids(['view' => 'trash']));
        $this->organize($trash->pluck('id')->all(), 'forget')->assertOk();
        $this->assertCount(0, $this->ids(['view' => 'trash']));
        $this->incoming('noreply-dmarc-support@google.com', 'Attached.', ['fromName' => 'Google DMARC', 'subject' => 'Report domain: johntugare.test Submitter: google.com Report-ID: 125']);
        $this->assertCount(1, $this->ids(['view' => 'trash']));
        $this->assertCount(3, $this->ids([]));
        $this->assertNotNull($ana->fresh()->leadId);
    }

    public function test_checking_the_mailbox_does_not_count_dmarc_reports_as_new(): void
    {
        $this->sendingSettings();
        $this->app->bind(ImapClientService::class, function ($app, $params) {
            return new FakeCheckImap($params['settings']);
        });
        FakeCheckImap::$found = 1;
        FakeCheckImap::$messages = [['uid' => '901', 'uidValidity' => '7', 'from' => 'dmarcreport@microsoft.com', 'fromName' => 'DMARC Aggregate Report', 'messageId' => 'ms1@them.test',
            'subject' => 'Report Domain: johntugare.test Submitter: enterprise.protection.outlook.com', 'text' => 'Attached.', 'date' => Carbon::now('Asia/Manila')->format('Y-m-d H:i:s')]];

        $res = $this->postJson(route('mailbox.fetch'))->assertOk();
        $this->assertSame(0, $res->json('data.stored'));
        $this->assertStringContainsString('nothing new. 1 DMARC report went to the Trash.', $res->json('message'));
        $this->assertStringContainsString('in the Trash', implode(' ', $res->json('data.lines')));
        $this->assertCount(0, $this->ids([]));
    }

    public function test_the_dmarc_reports_that_came_in_before_are_moved_to_the_trash(): void
    {
        $this->sendingSettings();
        $me = $this->admin()->id;
        // as they were stored until now: a contact each, with an open conversation
        $old = function ($email, $name, $subject, ?OutreachLead $lead) use ($me) {
            $lead = $lead ?: \App\Modules\OutreachEngine\Services\Inbox\Contacts::forSender($me, $email, $name);
            Conversations::open($me, (int) $lead->id, 'main', null, OutreachConversation::SOURCE_REPLY);

            return OutreachInboundMessage::create(['usersId' => $me, 'leadId' => $lead->id, 'mailbox' => 'main', 'senderEmail' => $email, 'senderName' => $name, 'subject' => $subject,
                'bodyText' => 'x', 'direction' => OutreachInboundMessage::DIRECTION_INBOUND, 'isBounce' => false, 'isReplied' => false, 'receivedAt' => Carbon::now('Asia/Manila')->subDay(), 'delete_status' => 'active']);
        };
        $google = $old('noreply-dmarc-support@google.com', 'Google DMARC', 'Report domain: a.test Submitter: google.com', null);
        $old('noreply-dmarc-support@google.com', 'Google DMARC', 'Report domain: b.test Submitter: google.com', null);
        // the same address also sent a real email: that stays
        $mixed = $old('postmaster@host.test', 'Host', 'Report Domain: a.test Submitter: host.test', null);
        $real = $old('postmaster@host.test', 'Host', 'Your server was moved', null);
        $person = $old('ana@client.test', 'Ana', 'Listing', null);
        $oldGoogle = (int) $google->leadId;

        $this->assertSame(3, \App\Modules\OutreachEngine\Services\Inbox\DmarcReports::sweep());
        $this->assertSame(0, \App\Modules\OutreachEngine\Services\Inbox\DmarcReports::sweep());   // again: nothing left to move

        $this->assertEqualsCanonicalizing(['Host', 'Ana'], array_column($this->getJson(route('mailbox.threads'))->json('data.threads'), 'businessName'));
        $this->assertCount(2, $this->ids(['view' => 'trash']));
        $this->assertSame('deleted', OutreachLead::query()->find($oldGoogle)->delete_status);
        $this->assertNotSame($oldGoogle, (int) $google->fresh()->leadId);
        $this->assertSame((int) $real->leadId, (int) $real->fresh()->leadId);
        $this->assertNotSame((int) $real->leadId, (int) $mixed->fresh()->leadId);
        $this->assertSame((int) $person->leadId, (int) $person->fresh()->leadId);
        $this->assertSame(5, OutreachInboundMessage::query()->active()->count());   // nothing was deleted
    }

    public function test_other_mail_lists_senders_that_match_no_lead_to_answer_or_delete(): void
    {
        $this->sendingSettings();
        // stored before every email came into the Inbox
        $other = function ($email, $name, $text, $subject) {
            return OutreachInboundMessage::create(['usersId' => $this->admin()->id, 'leadId' => null, 'mailbox' => 'main', 'messageUid' => (string) (++$this->uid),
                'senderEmail' => $email, 'senderName' => $name, 'subject' => $subject, 'bodyText' => $text, 'direction' => OutreachInboundMessage::DIRECTION_INBOUND,
                'isBounce' => false, 'isReplied' => false, 'receivedAt' => Carbon::now('Asia/Manila'), 'delete_status' => 'active']);
        };
        $other('new.client@gmail.test', 'Ana Cruz', 'Hi, can you list my homestay?', 'Listing');
        $other('new.client@gmail.test', 'Ana Cruz', 'Hello? Any news?', 'Re: Listing');
        $other('promo@spammy.test', '', 'Buy followers now', 'Promo');

        $senders = collect($this->getJson(route('mailbox.other'))->assertOk()->json('data.senders'));
        $this->assertCount(2, $senders);
        $ana = $senders->firstWhere('email', 'new.client@gmail.test');
        $this->assertSame(2, $ana['count']);
        $this->assertSame(2, $ana['unreadCount']);
        $this->assertSame('Ana Cruz', $ana['name']);
        $this->assertSame(3, $this->getJson(route('mailbox.threads'))->json('data.unmatchedCount'));

        $thread = $this->getJson(route('mailbox.otherThread', ['email' => 'new.client@gmail.test', 'mailbox' => 'main']))->assertOk()->json('data');
        $this->assertCount(2, $thread['entries']);
        $this->assertSame('Hi, can you list my homestay?', $thread['entries'][0]['body']);
        $this->assertSame(0, OutreachInboundMessage::query()->where('senderEmail', 'new.client@gmail.test')->unread()->count());

        // answer Ana: she becomes a contact and her emails a conversation
        $res = $this->postJson(route('mailbox.otherClaim'), ['email' => 'new.client@gmail.test', 'mailbox' => 'main'])->assertOk();
        $contact = OutreachLead::query()->where('email', 'new.client@gmail.test')->firstOrFail();
        $this->assertSame('Ana Cruz', $contact->businessName);
        $this->assertSame(OutreachLead::OUTREACH_REPLIED, $contact->outreachStatus);
        $this->assertSame(2, OutreachInboundMessage::query()->where('leadId', $contact->id)->count());
        $conversationId = $res->json('data.conversationId');
        $this->assertContains($conversationId, $this->ids(['view' => 'inbox']));
        $this->assertCount(2, collect($this->getJson(route('mailbox.thread', ['conversationId' => $conversationId]))->json('data.entries'))->where('type', 'received'));

        // and a later email from her goes straight to her conversation
        $this->incoming('new.client@gmail.test', 'Thanks!');
        $this->assertSame(3, OutreachInboundMessage::query()->where('leadId', $contact->id)->count());

        // delete the promo
        $this->postJson(route('mailbox.otherDelete'), ['email' => 'promo@spammy.test', 'mailbox' => 'main'])->assertOk();
        $this->assertCount(0, $this->getJson(route('mailbox.other'))->json('data.senders'));
        $this->postJson(route('mailbox.otherDelete'), ['email' => 'promo@spammy.test', 'mailbox' => 'main'])->assertStatus(404);
    }

    public function test_the_envelope_counts_what_waits_for_an_answer_until_it_is_answered(): void
    {
        // (the user: "if there's a pending message or new message ... have a notification number icon")
        $this->sendingSettings();
        $waiting = function () {
            return $this->getJson(route('mailbox.waiting'))->assertOk()->json('data');
        };
        $this->assertSame(0, $waiting()['count']);

        $one = $this->lead(1);
        $first = $this->talking($one, 'How much is a listing?');
        $second = $this->talking($this->lead(2), 'Do you have a brochure?');
        // mail no one can answer is in the Inbox, but never waits for an answer
        $this->incoming('noreply-dmarc-support@google.com', 'The report is attached.', ['fromName' => 'Google DMARC', 'subject' => 'Report domain: johntugare.test Submitter: google.com']);
        $this->incoming('mailer-daemon@mx.them.test', 'Your email could not be delivered.', ['fromName' => 'Mail Delivery System', 'subject' => 'Undelivered Mail']);

        $data = $waiting();
        $this->assertSame(2, $data['count']);
        $this->assertSame(2, $data['unread']);
        $this->assertSame([$second->id, $first->id], array_column($data['items'], 'conversationId'));
        $this->assertSame('Sunset Resort 2', $data['items'][0]['name']);
        $this->assertTrue($data['items'][0]['unread']);
        $this->assertStringContainsString('c=' . $second->id, $data['items'][0]['url']);

        // read, it still waits for an answer; answered, it does not
        $this->postJson(route('mailbox.read'), ['conversationId' => $first->id])->assertOk();
        $data = $waiting();
        $this->assertSame(2, $data['count']);
        $this->assertSame(1, $data['unread']);
        $this->postJson(route('mailbox.reply'), ['conversationId' => $first->id, 'subject' => 'Re: Quick question', 'body' => 'It is 1,500 a month.'])->assertOk();
        $this->assertSame([$second->id], array_column($waiting()['items'], 'conversationId'));

        // they write again: it waits again
        $this->incoming($one->email, 'Can I pay monthly?', ['subject' => 'Re: Quick question']);
        $this->assertSame(2, $waiting()['count']);

        // Done and the Trash take one off too
        $this->postJson(route('mailbox.status'), ['conversationId' => $second->id, 'status' => 'done'])->assertOk();
        $this->assertSame([$first->id], array_column($waiting()['items'], 'conversationId'));
        $this->organize([$first->id], 'trash')->assertOk();
        $this->assertSame(0, $waiting()['count']);

        // every page shows the number: the top bar's envelope and the sidebar
        $three = $this->lead(3);
        $this->incoming($three->email, 'Is there a free trial?');
        $this->assertSame(1, $waiting()['count']);
        $this->get(route('mailbox.index'))->assertOk()
            ->assertSee('id="lfWaitingBtn"', false)->assertSee('Waiting for your answer')
            ->assertSee('<span class="badge bg-danger rounded-pill" data-lf-waiting-count title="New emails waiting for your answer">1</span>', false)
            ->assertSee('<span class="badge rounded-pill bg-danger float-end ms-auto me-2" data-lf-waiting-count title="New emails waiting for your answer">1</span>', false);

        // read, it still waits in the envelope's list, but the red numbers leave it out
        // (the user: "if emails are set as read no need to put the red counter of those in the navigation")
        $this->postJson(route('mailbox.read'), ['conversationId' => $waiting()['items'][0]['conversationId']])->assertOk();
        $data = $waiting();
        $this->assertSame(1, $data['count']);
        $this->assertSame(0, $data['unread']);
        $this->assertFalse($data['items'][0]['unread']);
        $this->get(route('mailbox.index'))->assertOk()
            ->assertSee('<span class="badge bg-danger rounded-pill d-none" data-lf-waiting-count title="New emails waiting for your answer">0</span>', false)
            ->assertSee('<span class="badge rounded-pill bg-danger float-end ms-auto me-2 d-none" data-lf-waiting-count title="New emails waiting for your answer">0</span>', false)
            ->assertDontSee('data-lf-waiting-count title="New emails waiting for your answer">1</span>', false);

        // a new email from them is not read yet: the red number is back
        $this->incoming($three->email, 'And how long is it?', ['subject' => 'Re: Hello there']);
        $this->assertSame(1, $waiting()['unread']);
    }

    public function test_the_inbox_page_has_the_mailbox_tools(): void
    {
        $this->sendingSettings();

        $this->get(route('mailbox.index'))->assertOk()
            ->assertSee('New email')->assertSee('Starred')->assertSee('Trash')->assertSee('Other mail')
            ->assertSee('id="composeModal"', false)->assertSee('id="forwardModal"', false)->assertSee('id="folderModal"', false);
    }
}

/** Notes the UIDs a check would skip; reads nothing. */
class RecordingImap extends ImapClientService
{
    public array $skipped = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function fetchUnseen(int $limit = 50, int $sinceDays = 0, array $skipUids = []): array
    {
        $this->skipped = $skipUids;

        return [];
    }
}

/** DNS without the network: the records set by the test (none by default). */
class InboxDns extends DnsAuthService
{
    public static array $records = [];

    protected function rawLookup(string $name, int $type): ?array
    {
        return self::$records[strtolower($name)][$type] ?? [];
    }
}

/** "Check for replies" without a mail server: the emails in the window and how many the folder has. */
class FakeCheckImap extends ImapClientService
{
    public static array $messages = [];

    public static int $found = 0;

    public static ?string $error = null;

    public function isConfigured(): bool
    {
        return true;
    }

    public function fetchUnseen(int $limit = 50, int $sinceDays = 0, array $skipUids = []): array
    {
        return array_values(array_filter(self::$messages, function ($m) use ($skipUids) {
            return !in_array($m['uid'] . '@' . $m['uidValidity'], $skipUids, true) && !in_array($m['uid'], $skipUids, true);
        }));
    }

    public function lastFound(): ?int
    {
        return self::$error ? null : self::$found;
    }

    public function lastError(): ?string
    {
        return self::$error;
    }
}

/** "Missing an answer?" without a mail server: the folders and emails set by the test. */
class FakeLookImap extends ImapClientService
{
    public static array $folders = [];

    public function findFrom(string $email, int $days = 7, int $max = 10): array
    {
        return ['folders' => self::$folders, 'error' => null];
    }

    public function fetchOne(string $kind, string $uid): ?array
    {
        foreach (self::$folders as $folder) {
            foreach ($folder['messages'] as $message) {
                if ($folder['kind'] === $kind && (string) $message['uid'] === $uid) {
                    return $message;
                }
            }
        }

        return null;
    }
}

/** Records each email with the address it was sent from and its copies. */
class FakeInboxMailer extends SmtpMailerService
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
        $messageId = 'ibx' . (count(self::$sent) + 1) . '@sender.test';

        self::$sent[] = [
            'from' => (string) $this->settings->smtpFromEmail,
            'to' => $toEmail,
            'cc' => $this->cc,
            'subject' => $subject,
            'body' => $htmlBody,
            'inReplyTo' => $inReplyTo,
            'references' => $references,
            'messageId' => $messageId,
        ];
        $this->cc = [];

        return ['success' => true, 'messageId' => $messageId, 'response' => '250 OK', 'error' => null];
    }
}
