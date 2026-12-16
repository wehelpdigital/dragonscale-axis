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
        return array_column($this->getJson(route('outreach.inbox.threads', $query))->assertOk()->json('data.threads'), 'id');
    }

    private function organize(array $ids, string $action, array $extra = [])
    {
        return $this->postJson(route('outreach.inbox.organize'), array_merge(['ids' => $ids, 'action' => $action], $extra));
    }

    // ==================== writing ====================

    public function test_a_new_email_to_any_address_makes_a_contact_and_opens_its_conversation(): void
    {
        $this->sendingSettings();

        $this->postJson(route('outreach.inbox.compose'), [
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

        $entry = collect($this->getJson(route('outreach.inbox.thread', ['conversationId' => $conversation->id]))->assertOk()->json('data.entries'))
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
        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => $lead->email, 'leadId' => $lead->id, 'subject' => 'Hello', 'body' => 'Hi there, a question.'])
            ->assertOk()->assertJsonPath('data.newContact', false)->assertJsonPath('data.leadId', $lead->id);
        $this->assertSame(OutreachLead::OUTREACH_CONTACTED, $lead->fresh()->outreachStatus);
        $this->assertSame(2, OutreachLead::query()->count());

        // a second email to them joins the same conversation
        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => $lead->email, 'subject' => 'Again', 'body' => 'One more thing.'])->assertOk();
        $this->assertSame(1, OutreachConversation::query()->where('leadId', $lead->id)->count());

        // from a company's own mailbox
        $co = $this->company('TouristGuide');
        $res = $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'c' . $co->id, 'to' => $lead->email, 'subject' => 'From the guide', 'body' => 'Hello from the guide.'])->assertOk();
        $this->assertSame('hello@touristguide.test', end(FakeInboxMailer::$sent)['from']);
        $this->assertSame('c' . $co->id, OutreachConversation::query()->find($res->json('data.conversationId'))->mailbox);

        // refused: the do-not-email list, a bad copy, too many copies, a mailbox that cannot send
        OutreachSuppression::create(['usersId' => $this->admin()->id, 'email' => 'gone@away.test', 'reason' => 'unsubscribed', 'delete_status' => 'active']);
        $before = count(FakeInboxMailer::$sent);
        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => 'gone@away.test', 'subject' => 'Hi', 'body' => 'Hello'])->assertStatus(422);
        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => 'a@b.test', 'cc' => 'not-an-address', 'subject' => 'Hi', 'body' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('message', '"not-an-address" in Cc is not an email address.');
        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => 'a@b.test', 'cc' => 'a1@x.test, a2@x.test, a3@x.test, a4@x.test, a5@x.test, a6@x.test', 'subject' => 'Hi', 'body' => 'Hello'])
            ->assertStatus(422)->assertJsonPath('message', 'At most 5 addresses in Cc.');
        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'c999', 'to' => 'a@b.test', 'subject' => 'Hi', 'body' => 'Hello'])->assertStatus(422);
        $this->assertCount($before, FakeInboxMailer::$sent);

        // "To" suggestions
        $this->getJson(route('outreach.inbox.contacts', ['q' => 'sunset']))->assertOk()->assertJsonPath('data.contacts.0.email', $lead->email);
    }

    public function test_a_reply_can_carry_copies(): void
    {
        $this->sendingSettings();
        $conversation = $this->talking($this->lead(1));

        $this->postJson(route('outreach.inbox.reply'), ['conversationId' => $conversation->id, 'subject' => 'Re: Quick question', 'body' => 'It is 1,500 a month.', 'cc' => 'maria@ours.test; boss@ours.test'])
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

        $this->postJson(route('outreach.inbox.forward'), [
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
        $entry = collect($this->getJson(route('outreach.inbox.thread', ['conversationId' => $conversation->id]))->json('data.entries'))->firstWhere('outKind', 'forward');
        $this->assertSame('colleague@ours.test', $entry['to']);

        // the next reply to the lead threads onto their email, never the forward
        $this->postJson(route('outreach.inbox.reply'), ['conversationId' => $conversation->id, 'subject' => 'Re: Quick question', 'body' => 'Yes we do.'])->assertOk();
        $reply = FakeInboxMailer::$sent[1];
        $this->assertSame($message->messageId, $reply['inReplyTo']);
        $this->assertNotContains($mail['messageId'], $reply['references']);

        // only this conversation's emails can be forwarded
        $other = $this->talking($this->lead(2), 'Another question');
        $theirs = OutreachInboundMessage::query()->where('leadId', $other->leadId)->firstOrFail();
        $this->postJson(route('outreach.inbox.forward'), ['conversationId' => $conversation->id, 'entryId' => 'msg-' . $theirs->id, 'to' => 'colleague@ours.test'])
            ->assertStatus(404);
    }

    // ==================== answers ====================

    public function test_an_answer_from_another_address_joins_the_conversation_of_the_email_it_answers(): void
    {
        $this->sendingSettings();

        $res = $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => 'owner@newplace.test', 'subject' => 'Your listing', 'body' => 'Hello there.'])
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
            $this->getJson(route('outreach.inbox.thread', ['conversationId' => $conversationId]))->assertOk()->json('data.entries'),
            function ($e) { return $e['type'] === 'received'; }
        ), 'newPart');
        $this->assertContains('Yes, send the details.', array_map('trim', $bodies));
        $this->assertSame([], $this->getJson(route('outreach.inbox.other'))->assertOk()->json('data.senders'));

        // an answer to a forward is the colleague's: Other mail, not the lead's conversation
        $lead = $this->lead(1);
        $conversation = $this->talking($lead, 'Do you list resorts?');
        $message = OutreachInboundMessage::query()->inbound()->where('leadId', $lead->id)->firstOrFail();
        $this->postJson(route('outreach.inbox.forward'), ['conversationId' => $conversation->id, 'entryId' => 'msg-' . $message->id, 'to' => 'colleague@ours.test'])
            ->assertOk();
        $forwardId = end(FakeInboxMailer::$sent)['messageId'];
        $theirs = $this->incoming('colleague@ours.test', 'I will call them.', ['subject' => 'Re: Fwd: Re: Quick question', 'inReplyTo' => $forwardId]);
        $this->assertNull($theirs->leadId);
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

        $this->postJson(route('outreach.inbox.compose'), ['mailbox' => 'main', 'to' => 'owner@newplace.test', 'subject' => 'Hi', 'body' => 'Hello there.'])
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'john@johntugare.test has no IMAP (reading) details yet'));

        // "Check now" names both, and reads nothing
        $res = $this->postJson(route('outreach.inbox.fetch'))->assertStatus(422);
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
        $this->get(route('outreach.inbox'))->assertOk()->assertSee('id="cmpFromNote"', false);
    }

    // ==================== organizing ====================

    public function test_folders_stars_the_trash_and_bulk_actions_organize_the_inbox(): void
    {
        $this->sendingSettings();
        $a = $this->talking($this->lead(1), 'We want the premium listing.');
        $b = $this->talking($this->lead(2));
        $c = $this->talking($this->lead(3));

        $folder = $this->postJson(route('outreach.inbox.folderSave'), ['name' => 'Hot leads', 'color' => '#f46a6a'])->assertOk()->json('data.id');
        $this->postJson(route('outreach.inbox.folderSave'), ['name' => 'hot  LEADS'])->assertStatus(422);
        $this->postJson(route('outreach.inbox.folderSave'), ['name' => 'Bad colour', 'color' => 'red'])->assertStatus(422);

        $this->organize([$a->id, $b->id], 'folder', ['folderId' => $folder])->assertOk();
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->ids(['view' => 'folder', 'folderId' => $folder]));
        $list = $this->getJson(route('outreach.inbox.threads', ['view' => 'inbox']))->json('data');
        $this->assertSame(2, $list['folders'][0]['count']);
        $this->assertSame('Hot leads', collect($list['threads'])->firstWhere('id', $a->id)['folderName']);

        $this->organize([$a->id], 'star')->assertOk();
        $this->assertSame([$a->id], $this->ids(['view' => 'starred']));

        // the Trash: out of every other view; a new email from them brings it back
        $this->organize([$b->id], 'trash')->assertOk();
        $this->assertNotContains($b->id, $this->ids(['view' => 'inbox']));
        $this->assertNotContains($b->id, $this->ids(['view' => 'all']));
        $this->assertSame([$b->id], $this->ids(['view' => 'trash']));
        $this->assertSame(1, $this->getJson(route('outreach.inbox.threads', ['view' => 'inbox']))->json('data.folders.0.count'));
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
        $this->postJson(route('outreach.inbox.folderDelete'), ['id' => $folder])->assertOk();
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

    public function test_other_mail_lists_senders_that_match_no_lead_to_answer_or_delete(): void
    {
        $this->sendingSettings();
        $this->incoming('new.client@gmail.test', 'Hi, can you list my homestay?', ['fromName' => 'Ana Cruz', 'subject' => 'Listing']);
        $this->incoming('new.client@gmail.test', 'Hello? Any news?', ['fromName' => 'Ana Cruz', 'subject' => 'Re: Listing']);
        $this->incoming('promo@spammy.test', 'Buy followers now', ['subject' => 'Promo']);

        $senders = collect($this->getJson(route('outreach.inbox.other'))->assertOk()->json('data.senders'));
        $this->assertCount(2, $senders);
        $ana = $senders->firstWhere('email', 'new.client@gmail.test');
        $this->assertSame(2, $ana['count']);
        $this->assertSame(2, $ana['unreadCount']);
        $this->assertSame('Ana Cruz', $ana['name']);
        $this->assertSame(3, $this->getJson(route('outreach.inbox.threads'))->json('data.unmatchedCount'));

        $thread = $this->getJson(route('outreach.inbox.otherThread', ['email' => 'new.client@gmail.test', 'mailbox' => 'main']))->assertOk()->json('data');
        $this->assertCount(2, $thread['entries']);
        $this->assertSame('Hi, can you list my homestay?', $thread['entries'][0]['body']);
        $this->assertSame(0, OutreachInboundMessage::query()->where('senderEmail', 'new.client@gmail.test')->unread()->count());

        // answer Ana: she becomes a contact and her emails a conversation
        $res = $this->postJson(route('outreach.inbox.otherClaim'), ['email' => 'new.client@gmail.test', 'mailbox' => 'main'])->assertOk();
        $contact = OutreachLead::query()->where('email', 'new.client@gmail.test')->firstOrFail();
        $this->assertSame('Ana Cruz', $contact->businessName);
        $this->assertSame(OutreachLead::OUTREACH_REPLIED, $contact->outreachStatus);
        $this->assertSame(2, OutreachInboundMessage::query()->where('leadId', $contact->id)->count());
        $conversationId = $res->json('data.conversationId');
        $this->assertContains($conversationId, $this->ids(['view' => 'inbox']));
        $this->assertCount(2, collect($this->getJson(route('outreach.inbox.thread', ['conversationId' => $conversationId]))->json('data.entries'))->where('type', 'received'));

        // and a later email from her goes straight to her conversation
        $this->incoming('new.client@gmail.test', 'Thanks!');
        $this->assertSame(3, OutreachInboundMessage::query()->where('leadId', $contact->id)->count());

        // delete the promo
        $this->postJson(route('outreach.inbox.otherDelete'), ['email' => 'promo@spammy.test', 'mailbox' => 'main'])->assertOk();
        $this->assertCount(0, $this->getJson(route('outreach.inbox.other'))->json('data.senders'));
        $this->postJson(route('outreach.inbox.otherDelete'), ['email' => 'promo@spammy.test', 'mailbox' => 'main'])->assertStatus(404);
    }

    public function test_the_inbox_page_has_the_mailbox_tools(): void
    {
        $this->sendingSettings();

        $this->get(route('outreach.inbox'))->assertOk()
            ->assertSee('New email')->assertSee('Starred')->assertSee('Trash')->assertSee('Other mail')
            ->assertSee('id="composeModal"', false)->assertSee('id="forwardModal"', false)->assertSee('id="folderModal"', false);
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
