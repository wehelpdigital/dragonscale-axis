<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlySupportMessage;
use App\Models\MeetlySupportTicket;

/**
 * Tickets as threads, both ways: staff reply on the ticket's page here
 * (ticket.message to Meetly, which e-mails the customer), the customer answers
 * from Meetly (POST /support/{number}/messages, only on their own ticket), and
 * a new status goes to Meetly as ticket.status.
 */
class MeetlySupportThreadTest extends MeetlyTestCase
{
    private function ticket(array $over = []): MeetlySupportTicket
    {
        $id = $this->signedJson('POST', '/api/meetly/v1/support', array_replace([
            'ref' => 'u_123', 'name' => 'Lia Santos', 'email' => 'lia@example.ph',
            'subject' => 'Charged twice', 'message' => 'I paid with GCash twice.', 'category' => 'billing',
        ], $over))->assertOk()->json('data.id');

        return MeetlySupportTicket::findOrFail($id);
    }

    public function test_staff_reply_on_the_ticket_page_and_meetly_hears_it(): void
    {
        $ticket = $this->ticket();
        $admin = $this->admin('Ana Cruz', 'ana@example.test');

        $this->actingAs($admin)->post(route('meetly-support.reply'), ['id' => $ticket->id, 'body' => "Hi Lia,\nWe refunded the second payment."])
            ->assertRedirect(route('meetly-support.show', ['id' => $ticket->id]))
            ->assertSessionHas('success', 'Reply sent. The client sees it in Meetly and gets an e-mail.');

        $message = MeetlySupportMessage::firstOrFail();
        $this->assertSame(['staff', 'axis', 'Ana Cruz', $admin->id], [$message->author, $message->via, $message->authorName, $message->createdBy]);
        $ticket->refresh();
        $this->assertSame(['answered', $admin->id], [$ticket->status, (int) $ticket->handledBy]);

        [$request, $event] = $this->meetlyEvents('ticket.message')[0];
        $this->assertSignedForMeetly($request);
        $this->assertSame(['Ana', "Hi Lia,\nWe refunded the second payment.", 'Charged twice', 'I paid with GCash twice.'],
            [$event['data']['message']['name'], $event['data']['message']['body'], $event['data']['subject'], $event['data']['firstMessage']]);
        $this->assertArrayNotHasKey('internalNotes', $event['data']);

        // The page shows the thread and the reply form.
        $this->actingAs($admin)->get(route('meetly-support.show', ['id' => $ticket->id]))->assertOk()
            ->assertSee('Conversation')->assertSee('We refunded the second payment.')->assertSee('Send reply');

        // Meetly down: the reply is kept and sent again later.
        $this->meetlyStatus = 503;
        $this->actingAs($admin)->post(route('meetly-support.reply'), ['id' => $ticket->id, 'body' => 'One more thing.'])->assertSessionHas('warning');
        $this->assertSame(2, MeetlySupportMessage::count());

        $this->actingAs($admin)->post(route('meetly-support.reply'), ['id' => $ticket->id, 'body' => ''])->assertSessionHas('error', 'Write the reply first.');
        $this->actingAs($admin)->post(route('meetly-support.reply'), ['id' => 999, 'body' => 'Hello'])->assertRedirect(route('meetly-support.index'));
    }

    public function test_saving_a_new_status_tells_meetly_but_never_the_notes(): void
    {
        $ticket = $this->ticket();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('meetly-support.save'), ['id' => $ticket->id, 'status' => 'closed', 'internalNotes' => 'Refund ref 12345'])
            ->assertSessionHas('success', 'Ticket saved.');
        [, $event] = $this->meetlyEvents('ticket.status')[0];
        $this->assertSame(['ref' => 'u_123', 'ticketId' => $ticket->id, 'number' => $ticket->number, 'status' => 'closed'], $event['data']);

        // Only the notes changed: no event.
        $this->actingAs($admin)->post(route('meetly-support.save'), ['id' => $ticket->id, 'status' => 'closed', 'internalNotes' => 'Refund ref 67890'])->assertSessionHas('success');
        $this->assertCount(1, $this->meetlyEvents('ticket.status'));
        $this->assertSame('Refund ref 67890', $ticket->fresh()->internalNotes);
        foreach ($this->meetlyEvents() as [$request]) {
            $this->assertStringNotContainsString('Refund ref', $request->body());
        }
    }

    public function test_the_customer_answers_from_meetly_on_their_own_ticket_only(): void
    {
        $ticket = $this->ticket();
        $ticket->update(['status' => 'closed', 'closedAt' => now()]);
        $uri = '/api/meetly/v1/support/'.$ticket->number.'/messages';

        $this->postJson($uri, ['ref' => 'u_123', 'body' => 'Still waiting.'])->assertStatus(401);
        $this->signedJson('POST', $uri, ['ref' => 'u_999', 'name' => 'Someone', 'email' => 'x@example.ph', 'body' => 'Not mine.'])->assertNotFound();
        $this->signedJson('POST', '/api/meetly/v1/support/MTL-999999/messages', ['ref' => 'u_123', 'body' => 'Nope.'])->assertNotFound();
        $this->signedJson('POST', $uri, ['ref' => 'u_123', 'body' => ''])->assertStatus(422);
        $this->assertSame(0, MeetlySupportMessage::count());

        $data = $this->signedJson('POST', $uri, ['ref' => 'u_123', 'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'body' => 'It happened again today.'])
            ->assertOk()->json('data');
        $message = MeetlySupportMessage::firstOrFail();
        $this->assertSame(['id' => $message->id, 'ticketId' => $ticket->id, 'status' => 'open'], $data);
        $this->assertSame(['customer', 'meetly', 'It happened again today.'], [$message->author, $message->via, $message->body]);
        $this->assertNull($ticket->fresh()->closedAt);
        $this->assertSame([], $this->meetlyEvents('ticket.message'));

        // A ticket sent without signing in: the e-mail must match.
        $guest = $this->ticket(['ref' => null, 'email' => 'guest@example.ph']);
        $guestUri = '/api/meetly/v1/support/'.$guest->number.'/messages';
        $this->signedJson('POST', $guestUri, ['email' => 'other@example.ph', 'body' => 'Hi'])->assertNotFound();
        $this->signedJson('POST', $guestUri, ['ref' => 'u_123', 'body' => 'Hi'])->assertNotFound();
        $this->signedJson('POST', $guestUri, ['email' => 'Guest@Example.ph', 'body' => 'Any news?'])->assertOk();

        $this->actingAs($this->admin())->get(route('meetly-support.show', ['id' => $ticket->id]))->assertOk()->assertSee('It happened again today.');
    }
}
