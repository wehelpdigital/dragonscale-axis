<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Modules\OutreachEngine\Support\Businesses;

/**
 * The Mailbox as its own module (2026-12-23): its own sidebar entry with the Inbox (/mailbox)
 * and Mailbox > Settings (/mailbox-settings: the main mailbox, the company mailboxes, the
 * webhook, DNS & DMARC), the old Lead Finder addresses sending a 302 there, Lead Finder's own
 * save leaving the mailbox alone, and MailboxInbox::handOver, the door other modules use.
 */
class LeadFinderMailboxTest extends OutreachTestCase
{
    private function mainMailbox(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'smtpHost' => 'smtp.johntugare.test', 'smtpPort' => 587, 'smtpUsername' => 'john@johntugare.test',
            'smtpPassword' => 'app-password', 'smtpEncryption' => 'tls', 'smtpFromName' => 'John', 'smtpFromEmail' => 'john@johntugare.test',
            'imapHost' => 'imap.johntugare.test', 'imapPort' => 993, 'imapUsername' => 'john@johntugare.test',
            'imapPassword' => 'imap-password', 'imapEncryption' => 'ssl', 'imapFolder' => 'INBOX', 'dailySendCap' => 20,
            'lastTestStatus' => OutreachSetting::STATUS_SUCCESS,
        ], $over));
    }

    private function company(string $name, string $mode = OutreachCompany::MAILBOX_OWN): OutreachCompany
    {
        return OutreachCompany::create([
            'usersId' => $this->admin()->id, 'businessKey' => Businesses::guess($name, null), 'name' => $name, 'color' => '#34c38f',
            'autoTag' => OutreachCompany::TAG_OFF, 'mailboxMode' => $mode, 'fromName' => $name, 'fromEmail' => 'hello@touristguide.test',
            'smtpHost' => 'smtp.example.test', 'smtpPort' => 587, 'smtpUsername' => 'hello@touristguide.test', 'smtpPassword' => 'secret',
            'smtpEncryption' => 'tls', 'dailySendCap' => 20, 'delete_status' => 'active',
        ]);
    }

    /** Lead Finder > Settings' own fields, without a mailbox field. */
    private function leadFinderForm(array $over = []): array
    {
        return array_merge([
            'llmProvider' => 'claude', 'dailySendCap' => 25,
            'sendWindowStart' => '08:30', 'sendWindowEnd' => '17:00', 'sendDays' => [1, 2, 3, 4, 5],
            'minDelayMinutes' => 3, 'maxDelayMinutes' => 17, 'defaultGridRadiusKm' => 30, 'minGridRadiusKm' => 0.25,
            'maxSubdivisionDepth' => 7, 'warmupStartCap' => 5, 'warmupIncrementPerDay' => 2,
        ], $over);
    }

    public function test_the_mailbox_has_its_own_pages_and_the_old_addresses_lead_there(): void
    {
        $this->get('/mailbox')->assertRedirect(route('login'));
        $this->get('/mailbox-settings')->assertRedirect(route('login'));

        $settings = $this->mainMailbox();
        $this->actingAs($this->admin());

        // the Inbox, under Mailbox in the sidebar (no longer in Lead Finder's menu)
        $inbox = $this->get('/mailbox')->assertOk()
            ->assertSee('Mailbox Inbox')
            ->assertSee('images/ventures/mailbox.svg', false)
            ->assertSee('t-mailbox-inbox', false)
            ->assertSee(route('mailbox.settings'), false)
            ->assertDontSee('t-outreach-inbox', false);
        $this->assertStringContainsString(route('mailbox.threads'), $inbox->getContent());
        $this->assertStringNotContainsString('/outreach-inbox', $inbox->getContent());

        // Mailbox > Settings: the main mailbox, the company mailboxes, the webhook, DNS & DMARC
        $this->get('/mailbox-settings')->assertOk()
            ->assertSee('Mailbox Settings')
            ->assertSee('id="smtpHost"', false)->assertSee('smtp.johntugare.test')
            ->assertSee('id="imapHost"', false)->assertSee('imap.johntugare.test')
            ->assertSee('companyCards', false)->assertSee('Company mailboxes')
            ->assertSee('id="senderDnsModal"', false)
            ->assertSee(route('mailbox.settings.testSmtp'), false)->assertSee(route('mailbox.settings.testImap'), false)
            ->assertSee(route('mailbox.webhook') . '?s=' . $settings->id, false)
            ->assertDontSee('app-password')->assertDontSee('imap-password');
        $this->get(route('mailbox.settings', ['tab' => 'webhook']))->assertOk();
        $this->get(route('mailbox.settings', ['tab' => 'nonsense']))->assertOk();

        // the old addresses: a 302 to the new ones, the query kept
        $this->get('/outreach-inbox')->assertRedirect(route('mailbox.index'));
        $this->get('/outreach-inbox?lead=5&mailbox=c2')->assertRedirect(route('mailbox.index', ['lead' => 5, 'mailbox' => 'c2']));
        foreach (['smtp', 'imap', 'companies'] as $tab) {
            $this->get('/outreach-settings?tab=' . $tab)->assertRedirect(route('mailbox.settings', ['tab' => $tab]));
        }

        // Lead Finder > Settings has its own tabs only, and points to the mailboxes
        $this->get('/outreach-settings')->assertOk()
            ->assertDontSee('id="smtpHost"', false)->assertDontSee('companyCards', false)->assertDontSee('id="senderDnsModal"', false)
            ->assertSee(route('mailbox.settings'), false)
            ->assertSee('Reading times (Asia/Manila)');
        $this->get('/outreach-settings?tab=spending')->assertOk();
    }

    public function test_mailbox_settings_save_the_main_mailbox_and_lead_finder_leaves_it_alone(): void
    {
        $this->mainMailbox();
        $this->actingAs($this->admin());

        $this->postJson(route('mailbox.settings.save'), ['smtpHost' => 'smtp.x.test', 'smtpEncryption' => 'tls', 'smtpFromEmail' => 'not-an-address'])
            ->assertStatus(422)->assertJsonPath('message', 'The From address must be a valid email address.');

        $this->postJson(route('mailbox.settings.save'), [
            'smtpHost' => 'smtp.new.test', 'smtpPort' => 465, 'smtpUsername' => 'rina@johntugare.test', 'smtpPassword' => '',
            'smtpEncryption' => 'ssl', 'smtpFromName' => 'Rina', 'smtpFromEmail' => 'rina@johntugare.test',
            'imapHost' => 'imap.new.test', 'imapPort' => 993, 'imapUsername' => 'rina@johntugare.test', 'imapPassword' => 'new-imap',
            'imapEncryption' => 'ssl', 'imapFolder' => '',
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.smtpConfigured', true);

        $saved = OutreachSetting::query()->first();
        $this->assertSame('smtp.new.test', $saved->smtpHost);
        $this->assertSame(465, (int) $saved->smtpPort);
        $this->assertSame('ssl', $saved->smtpEncryption);
        $this->assertSame('rina@johntugare.test', $saved->smtpFromEmail);
        $this->assertSame('app-password', $saved->smtpPassword, 'a blank password keeps the stored one');
        $this->assertSame('new-imap', $saved->imapPassword);
        $this->assertSame('INBOX', $saved->imapFolder);
        $this->assertSame(OutreachSetting::STATUS_PENDING, $saved->lastTestStatus, 'a changed connection is tested again');
        $this->assertSame(20, (int) $saved->dailySendCap, 'nothing of Lead Finder\'s is touched');

        // Lead Finder's own save, which has no mailbox fields any more, keeps the mailbox as it is
        $this->postJson(route('outreach.settings.save'), $this->leadFinderForm())->assertOk()->assertJsonPath('success', true);
        $after = OutreachSetting::query()->first();
        $this->assertSame(25, (int) $after->dailySendCap);
        $this->assertSame('smtp.new.test', $after->smtpHost);
        $this->assertSame('ssl', $after->smtpEncryption);
        $this->assertSame('rina@johntugare.test', $after->smtpUsername);
        $this->assertSame('imap.new.test', $after->imapHost);
        $this->assertSame('app-password', $after->smtpPassword);
        $this->assertSame('new-imap', $after->imapPassword);
    }

    public function test_other_modules_hand_their_conversations_to_the_mailbox(): void
    {
        $this->mainMailbox();
        $userId = (int) $this->admin()->id;
        $own = $this->company('TouristGuide.ph');
        $onMain = $this->company('Friday Tech Tambayan', OutreachCompany::MAILBOX_MAIN);

        // a person who is not a lead yet becomes a contact; the conversation says which module
        $first = MailboxInbox::handOver($userId, ['module' => 'touristguide', 'email' => ' Owner@Resort.test ', 'name' => 'Ana Cruz', 'note' => 'Asked about the business account']);
        $this->assertInstanceOf(OutreachConversation::class, $first);
        $lead = OutreachLead::query()->findOrFail($first->leadId);
        $this->assertSame('owner@resort.test', $lead->email);
        $this->assertSame('Ana Cruz', $lead->businessName);
        $this->assertSame(OutreachLead::SOURCE_INBOX, $lead->emailSource);
        $this->assertSame('touristguide', $first->module);
        $this->assertSame('main', $first->mailbox);
        $this->assertSame(OutreachConversation::SOURCE_HANDOFF, $first->source);
        $this->assertSame(OutreachConversation::STATUS_OPEN, $first->status);
        $this->assertSame('Asked about the business account', $first->note);

        // the same person in the same mailbox: the same conversation, opened again, now the newest module's
        $first->update(['status' => OutreachConversation::STATUS_DONE]);
        $again = MailboxInbox::handOver($userId, ['module' => MailboxInbox::MODULE_LEAD_FINDER, 'leadId' => $lead->id, 'note' => 'Back again']);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(OutreachConversation::STATUS_OPEN, $again->fresh()->status);
        $this->assertSame('lead_finder', $again->fresh()->module);
        $this->assertSame(1, OutreachLead::query()->count());

        // a company's own mailbox, or the main one for a company set to use it
        $this->assertSame('c' . $own->id, MailboxInbox::handOver($userId, ['module' => 'touristguide', 'email' => 'b@resort.test', 'companyId' => $own->id])->mailbox);
        $viaMain = MailboxInbox::handOver($userId, ['module' => 'touristguide', 'email' => 'c@resort.test', 'companyId' => $onMain->id]);
        $this->assertSame('main', $viaMain->mailbox);
        $this->assertSame((int) $onMain->id, (int) $viaMain->companyId);
        $this->assertSame('c' . $own->id, MailboxInbox::handOver($userId, ['module' => 'touristguide', 'email' => 'd@resort.test', 'mailbox' => 'c' . $own->id])->mailbox);

        // what is refused
        $this->assertNull(MailboxInbox::handOver($userId, ['email' => 'e@resort.test']), 'no module');
        $this->assertNull(MailboxInbox::handOver($userId, ['module' => 'Not a key!', 'email' => 'e@resort.test']));
        $this->assertNull(MailboxInbox::handOver($userId, ['module' => 'touristguide', 'email' => 'not-an-address']));
        $someoneElse = $this->admin('other@example.test');
        $theirs = MailboxInbox::handOver((int) $someoneElse->id, ['module' => 'touristguide', 'email' => 'f@resort.test']);
        $this->assertNull(MailboxInbox::handOver($userId, ['module' => 'touristguide', 'leadId' => $theirs->leadId]), 'another user\'s lead');

        // the Inbox shows which module put each one in
        $this->actingAs($this->admin());
        $threads = collect($this->getJson(route('mailbox.threads', ['mailbox' => 'all', 'status' => 'all']))->assertOk()->json('data.threads'))->keyBy('id');
        $this->assertSame('lead_finder', $threads[$first->id]['module']);
        $this->assertSame('Lead Finder', $threads[$first->id]['moduleLabel']);
        $this->assertSame('TouristGuide.ph', $threads[$viaMain->id]['moduleLabel']);
        $this->assertSame('My module', MailboxInbox::moduleLabel('my_module'), 'a module not listed: its key in words');
        $this->getJson(route('mailbox.thread', ['conversationId' => $viaMain->id]))->assertOk()->assertJsonPath('data.conversation.module', 'touristguide');
        $this->get(route('mailbox.index', ['c' => $viaMain->id]))->assertOk();
    }

    public function test_the_webhook_answers_at_its_new_address_and_the_old_one(): void
    {
        $this->mainMailbox();

        // no session, no CSRF token: a wrong token is refused (403), never a missing page or a 419
        $this->postJson('/mailbox-webhook?s=1&token=wrong', ['from' => 'a@b.test'])->assertStatus(403);
        $this->postJson('/outreach-inbox-webhook?s=1&token=wrong', ['from' => 'a@b.test'])->assertStatus(403);
    }
}
