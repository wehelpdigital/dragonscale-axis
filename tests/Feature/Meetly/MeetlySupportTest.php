<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlySupportTicket;

/**
 * POST /support (a ticket numbered MTL-000123) and the support desk: the list
 * (open first), a ticket's page, status and internal notes.
 */
class MeetlySupportTest extends MeetlyTestCase
{
    private function ticket(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->signedJson('POST', '/api/meetly/v1/support', array_replace([
            'ref' => 'u_123', 'name' => 'Lia Santos', 'email' => 'lia@example.ph',
            'subject' => 'Charged twice', 'message' => "I paid with GCash twice.\nPlease refund one.", 'category' => 'billing',
        ], $over));
    }

    public function test_a_ticket_is_made_and_numbered(): void
    {
        $this->upsertClient()->assertOk();

        $data = $this->ticket()->assertOk()->json('data');
        $this->assertSame(['id', 'number'], array_keys($data));
        $this->assertSame('MTL-'.str_pad((string) $data['id'], 6, '0', STR_PAD_LEFT), $data['number']);
        $this->assertMatchesRegularExpression('/^MTL-\d{6}$/', $data['number']);

        $ticket = MeetlySupportTicket::findOrFail($data['id']);
        $this->assertSame(['u_123', 'billing', 'open', 'Charged twice'], [$ticket->ref, $ticket->category, $ticket->status, $ticket->subject]);
        $this->assertNotNull($ticket->clientId);

        // Without a ref (a visitor), and every category.
        foreach (['technical', 'account', 'sales', 'other'] as $category) {
            $this->ticket(['ref' => null, 'category' => $category])->assertOk();
        }
        $this->assertSame(5, MeetlySupportTicket::count());
        $this->assertNull(MeetlySupportTicket::latest('id')->first()->ref);
    }

    public function test_a_bad_ticket_is_refused_with_errors(): void
    {
        $this->ticket(['category' => 'complaints'])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['category']]);
        $this->ticket(['email' => 'nope', 'subject' => ''])->assertStatus(422)->assertJsonStructure(['errors' => ['email', 'subject']]);
        $this->ticket(['message' => str_repeat('a', 10001)])->assertStatus(422);
        $this->assertSame(0, MeetlySupportTicket::count());
    }

    public function test_the_desk_lists_shows_and_saves_a_ticket(): void
    {
        $id = $this->ticket(['subject' => 'Cannot start a large room'])->assertOk()->json('data.id');
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('meetly-support.index'))->assertOk()->assertSee('Cannot start a large room')->assertSee('MTL-');
        $this->actingAs($admin)->get(route('meetly-support.show', ['id' => $id]))->assertOk()
            ->assertSee('Cannot start a large room')->assertSee('Please refund one.')->assertSee('lia@example.ph');

        $this->actingAs($admin)->post(route('meetly-support.save'), ['id' => $id, 'status' => 'answered', 'internalNotes' => 'Refund sent via GCash.'])
            ->assertRedirect(route('meetly-support.show', ['id' => $id]))->assertSessionHas('success', 'Ticket saved.');
        $ticket = MeetlySupportTicket::findOrFail($id);
        $this->assertSame(['answered', 'Refund sent via GCash.', $admin->id], [$ticket->status, $ticket->internalNotes, (int) $ticket->handledBy]);
        $this->assertNotNull($ticket->answeredAt);
        $this->assertNull($ticket->closedAt);

        $this->actingAs($admin)->post(route('meetly-support.save'), ['id' => $id, 'status' => 'closed'])->assertSessionHas('success');
        $this->assertNotNull(MeetlySupportTicket::findOrFail($id)->closedAt);
        $this->actingAs($admin)->post(route('meetly-support.save'), ['id' => $id, 'status' => 'lost'])->assertSessionHas('error');

        // Closed tickets leave the default (open) list.
        $this->actingAs($admin)->get(route('meetly-support.index'))->assertOk()->assertDontSee('Cannot start a large room');
        $this->actingAs($admin)->get(route('meetly-support.index', ['status' => 'closed']))->assertOk()->assertSee('Cannot start a large room');
    }

    /**
     * The user (2026-12-31): "for the support like in lemon juice, also have an option to close it
     * and have a check multiple to close as well and it should remove the counter as well".
     */
    public function test_tickets_are_closed_one_or_ticked_many_and_leave_the_sidebar_number(): void
    {
        $admin = $this->admin();
        $one = $this->ticket(['subject' => 'Cannot share my screen'])->assertOk()->json('data.id');
        $two = $this->ticket(['subject' => 'Invoice please'])->assertOk()->json('data.id');
        $three = $this->ticket(['subject' => 'Change my plan'])->assertOk()->json('data.id');
        $this->assertSame(3, \App\Services\Meetly\MeetlyBadges::counts()['support']);

        $list = $this->actingAs($admin)->get(route('meetly-support.index'))->assertOk();
        $list->assertSee('id="tkTickAll"', false)->assertSee('value="'.$one.'"', false)->assertSee('Close them')
            ->assertSee('title="Open support tickets">3</span>', false);
        $this->actingAs($admin)->get(route('meetly-support.show', ['id' => $one]))->assertOk()->assertSee('Close ticket')
            ->assertSee('action="'.route('meetly-support.close').'"', false);

        // one, from its page: back to the page, closed, and Meetly hears it
        $this->actingAs($admin)->post(route('meetly-support.close'), ['id' => $one])
            ->assertRedirect(route('meetly-support.show', ['id' => $one]))->assertSessionHas('success');
        $ticket = MeetlySupportTicket::findOrFail($one);
        $this->assertSame(['closed', $admin->id], [$ticket->status, (int) $ticket->handledBy]);
        $this->assertNotNull($ticket->closedAt);
        $this->assertSame(2, \App\Services\Meetly\MeetlyBadges::counts()['support']);
        $this->actingAs($admin)->get(route('meetly-support.show', ['id' => $one]))->assertOk()->assertDontSee('data-bs-target="#tkCloseModal"', false);
        $this->assertSame('closed', collect($this->meetlyEvents('ticket.status'))->last()[1]['data']['status']);

        // the ticked ones from the list, with the closed one among them skipped
        $this->actingAs($admin)->postJson(route('meetly-support.close'), ['ids' => [$one, $two, $three]])->assertOk()
            ->assertJsonPath('data.closed', 2)->assertJsonPath('data.skipped', 1)
            ->assertJsonPath('message', '2 tickets are closed. The clients see them as closed in Meetly. 1 was closed already.');
        $this->assertSame(['closed', 'closed'], MeetlySupportTicket::whereIn('id', [$two, $three])->pluck('status')->all());
        $this->assertSame(0, \App\Services\Meetly\MeetlyBadges::counts()['support']);
        $this->actingAs($admin)->get(route('meetly-support.index'))->assertOk()
            ->assertDontSee('title="Open support tickets"', false)->assertDontSee('Invoice please');

        // nothing left to close, or nothing ticked
        $this->actingAs($admin)->postJson(route('meetly-support.close'), ['ids' => [$two]])->assertStatus(409)->assertJsonPath('success', false);
        $this->actingAs($admin)->postJson(route('meetly-support.close'), ['ids' => []])->assertStatus(422);

        // the client writes again: it opens again and is counted again
        $this->signedJson('POST', '/api/meetly/v1/support/'.MeetlySupportTicket::findOrFail($two)->number.'/messages', [
            'ref' => 'u_123', 'body' => 'Still waiting for the invoice.',
        ])->assertOk();
        $this->assertSame('open', MeetlySupportTicket::findOrFail($two)->status);
        $this->assertSame(1, \App\Services\Meetly\MeetlyBadges::counts()['support']);
    }
}
