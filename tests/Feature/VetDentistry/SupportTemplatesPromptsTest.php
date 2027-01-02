<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdSupportPrompt;
use App\Modules\VetDentistry\Models\VdSupportTemplate;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Support\SupportAi;
use App\Modules\VetDentistry\Services\Support\SupportMerge;
use App\Modules\VetDentistry\Services\Support\SupportSettings;
use App\Modules\VetDentistry\Services\Support\SupportWorker;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/** Templates and their merge fields, "Teach the AI", the Settings page (secrets never shown) and who may open Email support. */
class SupportTemplatesPromptsTest extends SupportTestCase
{
    private function ticket(): VdSupportTicket
    {
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Cannot log in', 'I forgot my password.');
        SupportWorker::minute(Carbon::now('Asia/Manila'));

        return VdSupportTicket::firstOrFail();
    }

    public function test_templates_are_made_changed_used_and_deleted_with_their_merge_fields(): void
    {
        $admin = $this->admin();
        $t = $this->ticket();
        $this->actingAs($admin)->get(route('vd-support.templates'))->assertOk()->assertSee('{customer.first_name}', false)->assertSee('{password_link}', false);
        $this->assertSame(3, count($this->actingAs($admin)->getJson(route('vd-support.templates-data'))->json('data.items')), 'three ready-made ones');

        $this->assertSame('Write the template\'s words.', $this->actingAs($admin)->postJson(route('vd-support.templates-save'), ['name' => 'Empty'])->assertStatus(422)->json('message'));
        $r = $this->actingAs($admin)->postJson(route('vd-support.templates-save'), [
            'name' => 'Refund asked', 'subject' => 'About your refund, {customer.first_name}',
            'body' => "Hi {customer.first_name},\n\nTicket {ticket.number} ({ticket.subject}) for {customer.email}.\n{agent.first_name} from {company.name} · {shoe.size}", 'order' => 1,
        ])->assertOk();
        $this->assertSame(['{shoe.size}'], $r->json('data.unknown'));
        $this->assertStringContainsString('does not know {shoe.size}', $r->json('message'));
        $id = $r->json('data.id');

        $use = $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'template', 'templateId' => $id])->assertOk();
        $this->assertSame("Hi Rhea,\n\nTicket {$t->number} (Cannot log in) for rhea@clinic.example.test.\nTest from Veterinary Dentistry · {shoe.size}", $use->json('data.body'));
        $this->assertSame('About your refund, Rhea [' . $t->number . ']', $use->json('data.subject'));
        $this->assertSame(['{shoe.size}'], $use->json('data.unknown'));

        $this->actingAs($admin)->postJson(route('vd-support.templates-save'), ['id' => $id, 'name' => 'Refund asked', 'body' => 'Hi {customer.name}', 'isOn' => 0])->assertOk();
        $this->assertFalse((bool) VdSupportTemplate::find($id)->isOn);
        $this->assertNotContains($id, array_column($this->actingAs($admin)->getJson(route('vd-support.ticket-data', ['id' => $t->id]))->json('data.templates'), 'id'), 'a hidden one is not in the reply box');
        $this->actingAs($admin)->postJson(route('vd-support.templates-delete'), ['id' => $id])->assertOk();
        $this->assertSame('deleted', VdSupportTemplate::find($id)->delete_status);
    }

    public function test_merge_fields_fill_in_keap_and_course_values_and_keep_the_password_link_for_sending(): void
    {
        $t = $this->ticket();
        $admin = $this->admin();
        $site = $this->withCourseSite();
        $this->withKeap();
        Http::fake([
            self::COURSE . 'user_lookup' => \App\Modules\VetDentistry\Services\WordPress\WpClient::fakeReply($site, $this->lookupAnswer(false)),
            self::KEAP . 'contacts/321/tags*' => Http::response(['tags' => [['tag' => ['id' => '55', 'name' => 'Newsletter'], 'applied_time' => '2026-11-01T00:00:00Z']], 'next_page_token' => '']),
            self::KEAP . 'contacts?*' => Http::response(['contacts' => [$this->keapContact()], 'next_page_token' => '']),
        ]);
        $r = SupportMerge::render("{customer.name} {keap.contact_id} {keap.tags} | {course.list} | {course.missing} | {password_link} | {today}", $t, $admin);
        $this->assertSame('Rhea Santos 321 Newsletter | none yet | Canine Dental Basics | {password_link} | January 5, 2027', $r['text']);
        $this->assertSame([], $r['unknown']);
        $this->assertSame([], $r['empty']);
        $this->assertSame('321', $t->refresh()->keapContactId);
        $this->assertSame(array_keys(SupportMerge::fields()), array_values(array_intersect(array_keys(SupportMerge::fields()), [
            'customer.first_name', 'customer.last_name', 'customer.name', 'customer.email', 'ticket.number', 'ticket.subject', 'agent.name', 'agent.first_name',
            'company.name', 'keap.contact_id', 'keap.tags', 'course.list', 'course.missing', 'password_link', 'today',
        ])));
    }

    public function test_the_ai_is_taught_by_the_switched_on_prompts_in_their_order(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('vd-support.prompts'))->assertOk()->assertSee('What the AI should know')->assertSee('keap_find_contact');
        $items = $this->actingAs($admin)->getJson(route('vd-support.prompts-data'))->assertOk()->json('data.items');
        $this->assertSame('about', $items[0]['kind']);

        $this->assertSame('Write at least what to do.', $this->actingAs($admin)->postJson(route('vd-support.prompts-save'), ['title' => 'Nothing'])->assertStatus(422)->json('message'));
        $a = $this->actingAs($admin)->postJson(route('vd-support.prompts-save'), ['title' => 'Refunds', 'whenText' => 'They ask for money back.',
            'lookText' => 'keap_orders', 'doText' => 'Say a person will answer within a day.', 'avoidText' => 'Never promise a refund.'])->assertOk()->json('data.id');
        $b = $this->actingAs($admin)->postJson(route('vd-support.prompts-save'), ['title' => 'Certificates', 'doText' => 'Send them to the certificate page.', 'isOn' => 0])->assertOk()->json('data.id');

        $text = SupportAi::prompts();
        $this->assertStringContainsString('About us and our tone', $text);
        $this->assertStringContainsString('Refunds', $text);
        $this->assertStringContainsString('Never: Never promise a refund.', $text);
        $this->assertStringNotContainsString('Certificates', $text, 'a switched-off entry is not read');

        // the order: Refunds first when asked
        $rules = VdSupportPrompt::active()->where('kind', 'rule')->pluck('id')->all();
        $order = array_values(array_merge([$a], array_diff($rules, [$a])));
        $this->actingAs($admin)->postJson(route('vd-support.prompts-order'), ['ids' => $order])->assertOk();
        $this->assertMatchesRegularExpression('/1\. Refunds/', SupportAi::prompts());

        // the about entry stays
        $about = VdSupportPrompt::where('kind', 'about')->value('id');
        $this->assertStringContainsString('stays', $this->actingAs($admin)->postJson(route('vd-support.prompts-delete'), ['id' => $about])->assertStatus(422)->json('message'));
        $this->actingAs($admin)->postJson(route('vd-support.prompts-delete'), ['id' => $b])->assertOk();

        // what the AI is sent
        $t = $this->ticket();
        $this->withAi();
        Http::fake(['api.anthropic.com/*' => Http::response($this->aiAnswer(['summary' => 'x', 'reply' => 'Hi Rhea,', 'actions' => []]))]);
        SupportAi::draft($t, $admin, null);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'anthropic') && str_contains($r->body(), 'Never promise a refund.') && str_contains($r->body(), 'I forgot my password.'));
    }

    public function test_the_settings_page_keeps_secrets_encrypted_and_never_prints_them(): void
    {
        $admin = $this->admin();
        $r = $this->actingAs($admin)->postJson(route('vd-support.settings-save'), [
            'section' => 'mailbox', 'fromEmail' => 'help@vetdent.example.test', 'fromName' => 'VetDent Support',
            'imapHost' => 'mail.vetdent.example.test', 'imapPort' => 993, 'imapEncryption' => 'ssl', 'imapUsername' => 'help@vetdent.example.test', 'imapPassword' => 'mail-password',
            'imapFolder' => 'INBOX', 'smtpHost' => 'mail.vetdent.example.test', 'smtpPort' => 587, 'smtpEncryption' => 'tls', 'smtpUsername' => 'help@vetdent.example.test',
            'smtpPassword' => 'mail-password', 'signature' => 'The VetDent team', 'mailOn' => 1, 'firstDays' => 3,
        ])->assertOk();
        $this->assertSame('Saved. The mailbox is read every minute.', $r->json('message'));
        $this->assertStringNotContainsString('mail-password', (string) $this->settingRaw('mail.imap.password'));
        $this->assertSame('mail-password', SupportSettings::outreach()->imapPassword);
        $this->assertSame(['mail.vetdent.example.test', 993, 'ssl'], [SupportSettings::outreach()->imapHost, (int) SupportSettings::outreach()->imapPort, SupportSettings::outreach()->imapEncryption]);

        // an empty password keeps the saved one
        $this->actingAs($admin)->postJson(route('vd-support.settings-save'), ['section' => 'mailbox', 'imapHost' => 'mail.vetdent.example.test', 'imapUsername' => 'help@vetdent.example.test',
            'imapPassword' => '', 'smtpPassword' => '', 'mailOn' => 1])->assertOk();
        $this->assertSame('mail-password', SupportSettings::outreach()->smtpPassword);

        $this->withKeap();
        $page = $this->actingAs($admin)->get(route('vd-support.settings'))->assertOk()->assertSee('The support mailbox')->assertSee('Saved (type to change it)');
        $this->secretNeverShown($page->getContent());

        $this->assertStringContainsString('The IMAP host is a name', $this->actingAs($admin)->postJson(route('vd-support.settings-save'), ['section' => 'mailbox', 'imapHost' => 'bad host/..'])->assertStatus(422)->json('message'));

        // the tests go to the bound fake mailbox; Read now reads it
        $this->actingAs($admin)->postJson(route('vd-support.settings-test'), ['what' => 'imap'])->assertOk();
        $this->actingAs($admin)->postJson(route('vd-support.settings-test'), ['what' => 'smtp'])->assertOk();
        $this->mail->messages[] = $this->email(5, 'ben@clinic.example.test', 'Hello', 'Hi');
        $this->assertSame('Read 1 email (1 new ticket, 0 replies).', $this->actingAs($admin)->postJson(route('vd-support.settings-test'), ['what' => 'read'])->assertOk()->json('message'));

        $this->actingAs($admin)->postJson(route('vd-support.settings-save'), ['section' => 'ai', 'autoDraft' => 1, 'perMinute' => 50, 'maxLookups' => 0])->assertOk();
        $this->assertSame([true, 10, 1], [(bool) SupportSettings::get('ai.autoDraft'), (int) SupportSettings::get('ai.perMinute'), (int) SupportSettings::get('ai.maxLookups')]);
        $this->actingAs($admin)->postJson(route('vd-support.settings-save'), ['section' => 'tickets', 'defaultAssignee' => $admin->id, 'threadDays' => 5])->assertOk();
        $this->mail->messages[] = $this->email(6, 'cora@clinic.example.test', 'New one', 'Hi');
        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $this->assertSame($admin->id, (int) VdSupportTicket::where('customerEmail', 'cora@clinic.example.test')->value('assigneeId'));
    }

    public function test_every_page_opens_and_only_accounts_with_email_support_get_in(): void
    {
        $admin = $this->admin();
        $t = $this->ticket();
        foreach (['vd-support.index' => 'Tickets', 'vd-support.keap' => 'Keap is not connected yet', 'vd-support.access' => 'No course site is connected yet',
            'vd-support.templates' => 'Merge fields', 'vd-support.prompts' => 'Situations', 'vd-support.settings' => 'The AI writer'] as $route => $see) {
            $this->actingAs($admin)->get(route($route))->assertOk()->assertSee($see);
        }
        $this->actingAs($admin)->get(route('vd-support.ticket', ['id' => $t->id]))->assertOk()->assertSee($t->number)->assertSee('Approve and send');
        $this->actingAs($admin)->get(route('vd-support.ticket', ['id' => 999]))->assertRedirect(route('vd-support.index'));

        $helper = $this->subAccount(['vd.support']);
        $this->actingAs($helper)->get(route('vd-support.index'))->assertOk();
        $this->actingAs($helper)->getJson(route('vd-support.waiting'))->assertOk()->assertJsonPath('data.count', 1);

        $other = $this->subAccount(['vd.classmarker'], 'other@example.test');
        $this->actingAs($other)->get(route('vd-support.index'))->assertStatus(403);
        $this->actingAs($other)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'status', 'status' => 'closed'])->assertStatus(403);
        $this->assertSame('new', $t->refresh()->status);

        auth()->logout();
        $this->get(route('vd-support.index'))->assertRedirect();
    }
}
