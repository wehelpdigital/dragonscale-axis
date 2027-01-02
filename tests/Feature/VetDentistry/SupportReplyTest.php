<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportDraft;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Support\SupportSettings;
use App\Modules\VetDentistry\Services\Support\SupportWorker;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/** The AI's research and draft, ids checked, and nothing sent or changed until a person approves (then once). */
class SupportReplyTest extends SupportTestCase
{
    private function ticket(): VdSupportTicket
    {
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'I paid but cannot see the course',
            "Hello,\nI paid for Canine Dental Basics yesterday but it is not in my account. I also forgot my password.\nRhea");
        SupportWorker::minute(Carbon::now('Asia/Manila'));

        return VdSupportTicket::firstOrFail();
    }

    /** Keap, the course site and the AI, faked; $state['synced'] flips the course access once sync_tags ran. */
    private function fakeAll(array $writeAnswer, array &$state): void
    {
        $site = $this->withCourseSite();
        $this->withKeap();
        $this->withAi();
        $state = ['synced' => false];
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push($this->aiAnswer(['lookups' => [['tool' => 'keap_contact', 'args' => (object) []], ['tool' => 'keap_search_tags', 'args' => ['name' => 'canine']], ['tool' => 'not_a_tool', 'args' => []]], 'why' => 'Check the purchase and the tag.']))
                ->push($this->aiAnswer($writeAnswer)),
            self::KEAP . 'contacts/model*' => Http::response(['custom_fields' => [['id' => '7', 'label' => 'Clinic name', 'field_name' => 'Clinic']]]),
            self::KEAP . 'contacts/321/tags*' => Http::response(['tags' => [['tag' => ['id' => '55', 'name' => 'Newsletter'], 'applied_time' => '2026-11-01T00:00:00Z']], 'next_page_token' => '']),
            self::KEAP . 'contacts/321?*' => Http::response($this->keapContact()),
            self::KEAP . 'contacts?*' => Http::response(['contacts' => [$this->keapContact()], 'next_page_token' => '']),
            self::KEAP . 'tags/101/contacts:applyTags' => function () use (&$state) {
                return empty($state['keapRefuses']) ? Http::response(['results' => ['321' => 'SUCCESS']]) : Http::response(['message' => 'Invalid key'], 401);
            },
            self::KEAP . 'tags?*' => Http::response(['tags' => [['id' => '101', 'name' => 'Canine Course Buyer'], ['id' => '55', 'name' => 'Newsletter']], 'next_page_token' => '']),
            self::COURSE . 'user_lookup' => function ($request) use ($site, &$state) {
                return WpClient::fakeReply($site, $this->lookupAnswer($state['synced']))($request);
            },
            self::COURSE . 'sync_tags' => function ($request) use ($site, &$state) {
                $state['synced'] = true;

                return WpClient::fakeReply($site, ['tags' => [['id' => '101']], 'courses' => $this->lookupAnswer(true)['courses']])($request);
            },
            self::COURSE . 'password_link' => WpClient::fakeReply($site, ['url' => 'https://learn.example.test/wp-login.php?action=rp&key=SECRETKEY123&login=rhea', 'expires_hours' => 24]),
        ]);
    }

    private function writeAnswer(): array
    {
        return ['summary' => 'Paid for the canine course, cannot see it, forgot the password.',
            'reply' => "Hi {customer.first_name},\n\nThank you for your patience. You can now open **Canine Dental Basics**.\n\nSet a new password here: {password_link}",
            'actions' => [
                ['kind' => 'keap_apply_tag', 'params' => ['tagId' => '101'], 'why' => 'The course needs tag 101.'],
                ['kind' => 'wp_sync_tags', 'params' => (object) [], 'why' => 'So the course site reads the new tag.'],
                ['kind' => 'include_password_link', 'params' => (object) [], 'why' => 'She forgot her password.'],
                ['kind' => 'keap_apply_tag', 'params' => ['tagId' => '999'], 'why' => 'An id no lookup returned.'],
                ['kind' => 'wp_enroll', 'params' => ['courseId' => 777], 'why' => 'A course that does not exist.'],
                ['kind' => 'delete_contact', 'params' => [], 'why' => 'Not on the list.'],
                ['kind' => 'set_status', 'params' => ['status' => 'solved'], 'why' => 'Done once sent.'],
            ]];
    }

    public function test_the_ai_looks_up_writes_and_proposes_only_checked_ids_and_nothing_happens_before_approval(): void
    {
        $t = $this->ticket();
        $state = [];
        $this->fakeAll($this->writeAnswer(), $state);
        $admin = $this->admin();

        $r = $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'ai', 'note' => 'be warm'])->assertOk();
        $draft = VdSupportDraft::where('ticketId', $t->id)->firstOrFail();
        $this->assertSame(['ai', 'draft'], [$draft->source, $draft->status]);
        $this->assertStringNotContainsString('**', $draft->body);
        $this->assertSame(['keap_find_contact', 'wp_user_lookup', 'keap_contact', 'keap_search_tags'], array_slice(array_column($draft->research, 'tool'), 0, 4));
        $this->assertTrue(collect($draft->research)->every(fn ($i) => $i['tool'] === 'check' || $i['ok']), json_encode($draft->research));
        $left = collect($draft->research)->where('tool', 'check')->pluck('summary')->implode(' | ');
        $this->assertStringContainsString('tag 999 was not in what the lookups returned', $left);
        $this->assertStringContainsString('course 777 was not in what the lookups returned', $left);
        $this->assertStringContainsString('delete_contact', $left);

        $actions = VdSupportAction::where('draftId', $draft->id)->orderBy('id')->get();
        $this->assertSame(['keap_apply_tag', 'wp_sync_tags', 'include_password_link', 'set_status'], $actions->pluck('kind')->all());
        $this->assertSame(['contactId' => '321', 'tagId' => '101', 'tagName' => 'Canine Course Buyer', 'email' => 'rhea@clinic.example.test'], $actions[0]->params);
        $this->assertTrue($actions->every(fn ($a) => $a->status === 'proposed'));

        // nothing sent, nothing changed in Keap or on the course site
        $this->assertSame([], $this->outbox->sent);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'applyTags') || str_contains($req->url(), 'sync_tags') || str_contains($req->url(), 'password_link'));
        // the research call saw the prompts and the thread, the write call the lookups and the note
        $bodies = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($req) => str_contains($req->url(), 'anthropic'))->map(fn ($req) => json_decode($req->body(), true))->values();
        $this->assertStringContainsString('The customer cannot log in', $bodies[0]['messages'][0]['content']);
        $this->assertStringContainsString('I paid for Canine Dental Basics', $bodies[0]['messages'][0]['content']);
        $this->assertStringContainsString('Canine Course Buyer', $bodies[1]['messages'][0]['content']);
        $this->assertStringContainsString('be warm', $bodies[1]['messages'][0]['content']);
        $r->assertJsonPath('data.draft.id', $draft->id);
    }

    public function test_approve_runs_the_ticked_changes_then_sends_once_with_the_number_threading_and_the_password_link(): void
    {
        $t = $this->ticket();
        $state = [];
        $this->fakeAll($this->writeAnswer(), $state);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'ai'])->assertOk();
        $draft = VdSupportDraft::where('ticketId', $t->id)->firstOrFail();
        $ids = VdSupportAction::where('draftId', $draft->id)->pluck('id')->all();

        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), [
            'id' => $t->id, 'action' => 'send', 'draftId' => $draft->id, 'subject' => $draft->subject, 'body' => $draft->body, 'actionIds' => $ids,
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertCount(1, $this->outbox->sent);
        $sent = $this->outbox->sent[0];
        $this->assertSame('rhea@clinic.example.test', $sent['to']);
        $this->assertSame('Re: I paid but cannot see the course [' . $t->number . ']', $sent['subject']);
        $this->assertSame('m1@mail.example.test', $sent['inReplyTo']);
        $this->assertSame(['m1@mail.example.test'], $sent['references']);
        $this->assertStringContainsString('Hi Rhea,', $sent['html']);
        $this->assertStringContainsString('https://learn.example.test/wp-login.php?action=rp&amp;key=SECRETKEY123', $sent['html']);
        $this->assertStringContainsString('Rhea Santos wrote:', $sent['html']);

        $this->assertCount(1, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'applyTags')));
        Http::assertSent(fn ($req) => str_contains($req->url(), 'tags/101/contacts:applyTags') && json_decode($req->body(), true) === ['contact_ids' => ['321']]
            && $req->header('X-Keap-API-Key')[0] === 'KeapAK-test-0000-secret-key-value');
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'sync_tags')));

        $out = VdSupportMessage::where('ticketId', $t->id)->where('kind', 'out')->firstOrFail();
        $this->assertSame('out1.1767585600@support.example.test', $out->messageId);
        $this->assertSame($admin->id, $out->approvedBy);
        $this->assertStringNotContainsString('SECRETKEY123', $out->bodyText . $out->bodyHtml);
        $this->assertStringContainsString('a link to set a new password', $out->bodyText);
        $this->assertSame(['sent', $admin->id], [$draft->refresh()->status, $draft->approvedBy]);
        $this->assertSame(['done', 'done', 'done', 'done'], VdSupportAction::whereIn('id', $ids)->orderBy('id')->pluck('status')->all());
        $this->assertSame(['solved', 'agent'], [$t->refresh()->status, $t->lastFrom]);
        $this->assertTrue(VdSupportEvent::where('ticketId', $t->id)->where('kind', 'action_done')->where('message', 'like', '%Canine Course Buyer%')->exists());

        // pressing it again never sends twice
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'draftId' => $draft->id, 'body' => 'again'])->assertStatus(422);
        $this->assertCount(1, $this->outbox->sent);

        // the customer's answer threads back by In-Reply-To (no number, new subject) and reopens it
        $this->mail->messages[] = $this->email(2, 'rhea@clinic.example.test', 'thanks!', 'It works now', ['inReplyTo' => '<out1.1767585600@support.example.test>']);
        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $this->assertSame(1, VdSupportTicket::count());
        $this->assertSame('open', $t->refresh()->status);
    }

    public function test_a_failed_change_stops_the_email_and_a_refused_send_can_be_tried_again(): void
    {
        $t = $this->ticket();
        $state = [];
        $this->fakeAll($this->writeAnswer(), $state);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'ai'])->assertOk();
        $draft = VdSupportDraft::where('ticketId', $t->id)->firstOrFail();
        $tag = VdSupportAction::where('draftId', $draft->id)->where('kind', 'keap_apply_tag')->firstOrFail();

        // Keap refuses the key: the change fails, the email is not sent
        $state['keapRefuses'] = true;
        $r = $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'draftId' => $draft->id, 'body' => $draft->body, 'actionIds' => [$tag->id]])->assertStatus(422);
        $this->assertStringContainsString('was not sent', $r->json('message'));
        $this->assertStringContainsString('401', $r->json('message'));
        $this->assertSame([], $this->outbox->sent);
        $this->assertSame('failed', $tag->refresh()->status);
        $this->assertSame('draft', $draft->refresh()->status);

        // the mail server refuses: failed, then tried again
        $this->outbox->refuse = '550 mailbox unavailable';
        $body = "Hi {customer.first_name}, we are on it.";
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'draftId' => $draft->id, 'body' => $body])->assertStatus(422);
        $this->assertSame('failed', $draft->refresh()->status);
        $this->outbox->refuse = null;
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'draftId' => $draft->id, 'body' => $body])->assertOk();
        $this->assertCount(1, $this->outbox->sent);
        $this->assertSame(2, $draft->refresh()->attempts);
    }

    public function test_an_unclear_send_is_never_sent_again_by_itself(): void
    {
        $t = $this->ticket();
        $admin = $this->admin();
        $this->outbox->explode = true;
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'body' => 'Hello Rhea'])->assertStatus(422);
        $draft = VdSupportDraft::where('ticketId', $t->id)->firstOrFail();
        $this->assertSame('unknown', $draft->status);
        $this->outbox->explode = false;

        // a plain Approve is refused; "It went" marks it sent without sending
        $r = $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'draftId' => $draft->id, 'body' => 'Hello Rhea'])->assertStatus(422);
        $this->assertStringContainsString('Sent folder', $r->json('message'));
        $this->assertSame([], $this->outbox->sent);
        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'sent', 'draftId' => $draft->id])->assertOk();
        $this->assertSame('sent', $draft->refresh()->status);
        $this->assertSame([], $this->outbox->sent);

        // a send cut off half way becomes unknown by the minute
        $d2 = VdSupportDraft::create(['ticketId' => $t->id, 'source' => 'agent', 'status' => 'sending', 'body' => 'x', 'sendingAt' => Carbon::now('Asia/Manila')->subMinutes(30), 'delete_status' => 'active']);
        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $this->assertSame('unknown', $d2->refresh()->status);
    }

    public function test_merge_fields_are_filled_and_unknown_ones_are_asked_about_first(): void
    {
        $t = $this->ticket();
        $admin = $this->admin();
        $body = "Dear {customer.first_name} ({customer.email}),\nTicket {ticket.number} from {company.name}. {agent.name}\n{customer.shoe_size}";
        $r = $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'body' => $body])->assertStatus(422);
        $r->assertJsonPath('data.needsConfirm', true)->assertJsonPath('data.unknown', ['{customer.shoe_size}']);
        $this->assertSame([], $this->outbox->sent);

        $this->actingAs($admin)->postJson(route('vd-support.ticket-act'), ['id' => $t->id, 'action' => 'send', 'body' => $body, 'confirmed' => 1, 'statusAfter' => 'solved'])->assertOk();
        $html = $this->outbox->sent[0]['html'];
        $this->assertStringContainsString('Dear Rhea (rhea@clinic.example.test)', $html);
        $this->assertStringContainsString('Ticket ' . $t->number . ' from Veterinary Dentistry. Test Admin', $html);
        $this->assertStringContainsString('{customer.shoe_size}', $html);
        $this->assertSame('solved', $t->refresh()->status);
    }

    public function test_the_worker_drafts_new_emails_by_itself_only_when_switched_on(): void
    {
        $t = $this->ticket();
        $this->withAi();
        // no Keap and no course site: nothing to look up, so the AI is asked once, to write
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->aiAnswer(['summary' => 'x', 'reply' => "Hi Rhea,\n\nWe will look into it.", 'actions' => [['kind' => 'keap_apply_tag', 'params' => ['tagId' => '5']]]]))]);

        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $this->assertSame(0, VdSupportDraft::count());

        SupportSettings::put('ai.autoDraft', true);
        $said = SupportWorker::minute(Carbon::now('Asia/Manila'));
        $this->assertStringContainsString('the AI wrote 1 draft', $said, (string) $t->refresh()->aiError);
        $this->assertSame(1, VdSupportDraft::where('ticketId', $t->id)->where('source', 'ai')->count());
        $this->assertSame(0, VdSupportAction::count(), 'a Keap change without a Keap lookup is left out');
        Http::assertSentCount(1);
        // the same email is never drafted twice
        SupportWorker::minute(Carbon::now('Asia/Manila'));
        $this->assertSame(1, VdSupportDraft::count());
        $this->assertSame([], $this->outbox->sent);
    }
}
