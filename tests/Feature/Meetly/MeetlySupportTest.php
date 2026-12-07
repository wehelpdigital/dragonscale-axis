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
}
