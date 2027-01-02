<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportSeen;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Support\SupportTickets;
use App\Modules\VetDentistry\Services\Support\SupportWorker;
use App\Modules\VetDentistry\Services\VdWork;
use Carbon\Carbon;

/** Email support: the mailbox read every minute, emails into tickets, replies into their ticket. */
class SupportThreadingTest extends SupportTestCase
{
    private function minute(): string
    {
        return SupportWorker::minute(Carbon::now('Asia/Manila'));
    }

    public function test_a_new_email_opens_a_numbered_ticket_and_is_read_only_once(): void
    {
        $this->mail->messages[] = $this->email(10, 'Rhea@Clinic.example.test', 'Cannot log in', "Hi,\nI cannot log in to my course.\nRhea");

        $said = $this->minute();
        $this->assertStringContainsString('1 new ticket', $said);
        $t = VdSupportTicket::first();
        $this->assertSame('VD-' . str_pad((string) $t->id, 6, '0', STR_PAD_LEFT), $t->number);
        $this->assertSame(['rhea@clinic.example.test', 'Rhea Santos', 'new', 'customer', true], [$t->customerEmail, $t->customerName, $t->status, $t->lastFrom, $t->unread]);
        $this->assertSame(1, VdSupportMessage::where('ticketId', $t->id)->where('kind', 'in')->count());
        $this->assertTrue(VdSupportSeen::where('uid', '10')->where('uidValidity', '77')->exists());
        $this->assertSame(1, SupportTickets::waitingCount());

        // the next minute the same UID is known: asked to be skipped, nothing new
        $this->minute();
        $this->assertContains('10@77', end($this->mail->calls)['known']);
        $this->assertSame(1, VdSupportTicket::count());
        $this->assertSame(1, VdSupportMessage::count());

        // the module's minute runs the support worker too
        $this->assertArrayHasKey('support', VdWork::run(Carbon::now('Asia/Manila'), ['support']));
    }

    public function test_replies_thread_by_number_then_by_in_reply_to_then_by_sender_and_subject(): void
    {
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Cannot log in', 'first');
        $this->minute();
        $t = VdSupportTicket::first();

        // 1. the number in the subject (another person, another subject)
        $this->mail->messages[] = $this->email(2, 'office@clinic.example.test', 'Re: Something else [' . $t->number . ']', 'from the office');
        // 2. In-Reply-To the customer's first email
        $this->mail->messages[] = $this->email(3, 'rhea.other@example.test', 'A different subject', 'answer', ['inReplyTo' => '<m1@mail.example.test>']);
        // 3. same sender and subject with Re:
        $this->mail->messages[] = $this->email(4, 'rhea@clinic.example.test', 'RE: Fwd: cannot LOG in', 'third');
        // a new subject from the same person: a new ticket
        $this->mail->messages[] = $this->email(5, 'rhea@clinic.example.test', 'Invoice question', 'other topic');
        $this->minute();

        $this->assertSame(4, VdSupportMessage::where('ticketId', $t->id)->count());
        $this->assertSame(2, VdSupportTicket::count());
        $this->assertSame('Invoice question', VdSupportTicket::orderByDesc('id')->first()->subject);
        $this->assertStringContainsString('matched by the number in the subject', \App\Modules\VetDentistry\Models\VdSupportEvent::where('ticketId', $t->id)->where('kind', 'received')->orderBy('id')->first()->message);

        // the same Message-ID under another UID is not kept twice
        $this->mail->messages[] = $this->email(6, 'rhea@clinic.example.test', 'Cannot log in', 'first', ['messageId' => '<m1@mail.example.test>']);
        $this->minute();
        $this->assertSame(4, VdSupportMessage::where('ticketId', $t->id)->count());
    }

    public function test_a_reply_reopens_a_solved_ticket_and_one_to_a_closed_ticket_opens_a_follow_up(): void
    {
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Cannot log in', 'first');
        $this->minute();
        $t = VdSupportTicket::first();
        $t->forceFill(['status' => 'solved', 'lastFrom' => 'agent'])->save();

        $this->mail->messages[] = $this->email(2, 'rhea@clinic.example.test', 'Re: Cannot log in [' . $t->number . ']', 'still broken');
        $this->minute();
        $this->assertSame(['open', 'customer'], [$t->refresh()->status, $t->lastFrom]);

        $t->forceFill(['status' => 'closed'])->save();
        $this->mail->messages[] = $this->email(3, 'rhea@clinic.example.test', 'Re: Cannot log in [' . $t->number . ']', 'one more thing');
        $this->minute();
        $follow = VdSupportTicket::where('followUpOf', $t->id)->first();
        $this->assertNotNull($follow);
        $this->assertSame('closed', $t->refresh()->status);
        $this->assertSame(1, VdSupportMessage::where('ticketId', $follow->id)->count());
    }

    public function test_our_own_emails_a_bounce_and_a_broken_mailbox_are_handled(): void
    {
        $this->mail->messages[] = $this->email(1, 'help@vetdent.example.test', 'Re: x', 'our own copy');
        $this->mail->messages[] = $this->email(2, 'mailer-daemon@mx.example.test', 'Undelivered Mail Returned to Sender', 'no such user', ['isBounce' => true]);
        $this->minute();
        $this->assertSame(0, VdSupportTicket::count());
        $this->assertSame(['ours', 'bounce'], VdSupportSeen::orderBy('uid')->pluck('result')->all());

        $this->mail->error = 'IMAP login failed: bad password';
        $said = $this->minute();
        $this->assertStringContainsString('IMAP login failed', $said);
        $this->assertSame('IMAP login failed: bad password', \App\Modules\VetDentistry\Services\Support\SupportSettings::get('mail.lastError'));
    }

    public function test_the_ticket_list_filters_and_counts(): void
    {
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Cannot log in', 'my password fails');
        $this->mail->messages[] = $this->email(2, 'ben@farm.example.test', 'Certificate', 'Where is my certificate?', ['fromName' => 'Ben Cruz']);
        $this->minute();
        $admin = $this->admin();
        $ben = VdSupportTicket::where('customerEmail', 'ben@farm.example.test')->first();

        $r = $this->actingAs($admin)->getJson(route('vd-support.data', ['q' => 'certificate']))->assertOk();
        $this->assertSame([$ben->number], array_column($r->json('data.items'), 'number'));
        $r = $this->actingAs($admin)->getJson(route('vd-support.data', ['q' => (string) $ben->id]))->assertOk();
        $this->assertSame([$ben->number], array_column($r->json('data.items'), 'number'));
        $r = $this->actingAs($admin)->getJson(route('vd-support.data', ['q' => 'rhea@clinic']))->assertOk();
        $this->assertCount(1, $r->json('data.items'));
        $this->assertSame(2, $r->json('data.counts.new'));
        $this->assertSame(2, $r->json('data.counts.waiting_for_us'));

        $this->actingAs($admin)->getJson(route('vd-support.ticket-data', ['id' => $ben->id, 'seen' => 1]))->assertOk()->assertJsonPath('data.ticket.number', $ben->number);
        $this->assertFalse($ben->refresh()->unread);
        $this->actingAs($admin)->get(route('vd-support.index'))->assertOk()->assertSee('Tickets');
        $this->actingAs($admin)->get(route('vd-support.ticket', ['id' => $ben->id]))->assertOk()->assertSee($ben->number);
    }

    public function test_html_from_a_customer_is_cleaned_before_it_is_shown(): void
    {
        $this->mail->messages[] = $this->email(1, 'rhea@clinic.example.test', 'Look', '', ['text' => null,
            'html' => '<p onclick="steal()">Hello <b>there</b></p><script>alert(1)</script><a href="javascript:alert(2)">x</a><a href="https://ok.example.test">ok</a><img src="http://track.example.test/p.gif"><iframe src="https://x"></iframe>']);
        $this->minute();
        $t = VdSupportTicket::first();
        $r = $this->actingAs($this->admin())->getJson(route('vd-support.ticket-data', ['id' => $t->id]))->assertOk();
        $html = $r->json('data.messages.0.html');
        $this->assertStringContainsString('<b>there</b>', $html);
        $this->assertStringContainsString('href="https://ok.example.test"', $html);
        foreach (['script', 'onclick', 'javascript:', 'iframe', 'track.example.test'] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
        $this->assertStringContainsString('Hello there', $r->json('data.messages.0.text'));
    }
}
