<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyPayment;
use App\Models\MeetlySupportMessage;
use App\Models\MeetlySupportTicket;
use App\Services\Meetly\MeetlyTime;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * /api/meetly/v1/admin: what Meetly's own /admin reads and does here. Signed
 * like every Meetly call; approving or rejecting from Meetly runs the same
 * review as Meetly > Payments (payment.updated) and says who did it; staff
 * replies go back to Meetly as ticket.message, status changes as ticket.status.
 */
class MeetlyAdminApiTest extends MeetlyTestCase
{
    private const BY = ['name' => 'Mia Reyes', 'email' => 'mia@meetly.test'];

    /** A Starter checkout paid with a receipt the AI is unsure about (a person must look). */
    private function reviewPayment(string $reference = self::REF_NO, string $receipt = 'review'): MeetlyPayment
    {
        $this->upsertClient()->assertOk();
        $token = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->reading = $this->goodReading(199.0, ['referenceNumber' => $reference, 'authenticity' => 50]);
        $this->payGcash($token, ['reference' => $reference], $this->receiptBytes($receipt))->assertOk()->assertJsonPath('data.status', 'review');

        return MeetlyPayment::where('token', $token)->firstOrFail();
    }

    /** A settled payment, written straight to the table (the sales report only reads). */
    private function sale(array $over): MeetlyPayment
    {
        $payment = new MeetlyPayment;
        $payment->forceFill(array_replace([
            'token' => Str::random(40), 'ref' => 'u_123', 'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'itemType' => 'plan', 'plan' => 'starter',
            'months' => 1, 'title' => 'Meetly Starter — 1 month', 'amount' => 200, 'currency' => 'PHP', 'status' => 'paid', 'method' => 'gcash',
            'reference' => '1023 796 539709', 'paidAt' => MeetlyTime::now(), 'delete_status' => 'active',
        ], $over))->save();

        return $payment;
    }

    private function ticket(array $over = []): MeetlySupportTicket
    {
        $id = $this->signedJson('POST', '/api/meetly/v1/support', array_replace([
            'ref' => 'u_123', 'name' => 'Lia Santos', 'email' => 'lia@example.ph',
            'subject' => 'Recording has no sound', 'message' => 'My recording from today is silent.', 'category' => 'technical',
        ], $over))->assertOk()->json('data.id');

        return MeetlySupportTicket::findOrFail($id);
    }

    public function test_every_admin_endpoint_needs_the_signature(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'meetly-api.admin.'));
        // with LemonJuice's video editor sending a video into Studio and scheduling it (2026-12-30, MeetlyStudioApiController)
        $this->assertCount(19, $routes);

        $token = str_repeat('a', 40);
        $calls = [
            ['GET', '/api/meetly/v1/admin/overview'], ['GET', '/api/meetly/v1/admin/payments'], ['GET', '/api/meetly/v1/admin/payments/'.$token],
            ['GET', '/api/meetly/v1/admin/payments/'.$token.'/proof'], ['POST', '/api/meetly/v1/admin/payments/'.$token.'/approve'],
            ['POST', '/api/meetly/v1/admin/payments/'.$token.'/reject'], ['POST', '/api/meetly/v1/admin/payments/'.$token.'/recheck'],
            ['GET', '/api/meetly/v1/admin/tickets'], ['GET', '/api/meetly/v1/admin/tickets/1'], ['POST', '/api/meetly/v1/admin/tickets/1/reply'],
            ['POST', '/api/meetly/v1/admin/tickets/1/status'], ['GET', '/api/meetly/v1/admin/sales'], ['POST', '/api/meetly/v1/admin/clients/u_123/status'],
            ['GET', '/api/meetly/v1/admin/studio'], ['POST', '/api/meetly/v1/admin/studio/uploads'], ['POST', '/api/meetly/v1/admin/studio/uploads/chunk'],
            ['POST', '/api/meetly/v1/admin/studio/uploads/finish'], ['POST', '/api/meetly/v1/admin/studio/uploads/abort'], ['POST', '/api/meetly/v1/admin/studio/posts'],
        ];
        foreach ($calls as [$method, $uri]) {
            $this->json($method, $uri, ['by' => self::BY])->assertStatus(401);
            $headers = $this->signedHeaders($method, $uri, '{"by":{}}', [], null, 'wrong-secret');
            $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers), '{"by":{}}')->assertStatus(401);
        }
        $this->signedGet('/api/meetly/v1/admin/overview', [], [], time() - 900)->assertStatus(401);
        $this->assertSame([], $this->meetlyEvents());
    }

    public function test_the_overview_counts_what_waits_here(): void
    {
        $this->reviewPayment();
        $this->ticket();
        $this->ticket(['subject' => 'Another']);

        $data = $this->signedGet('/api/meetly/v1/admin/overview')->assertOk()->json('data');
        $this->assertSame([1, 2, 1], [$data['reviews'], $data['openTickets'], $data['clients']]);
        $this->assertSame(0, $data['paidThisMonth']['count']);
    }

    public function test_payments_are_listed_shown_and_the_receipt_is_served(): void
    {
        $payment = $this->reviewPayment();

        $list = $this->signedGet('/api/meetly/v1/admin/payments', ['status' => 'review'])->assertOk()->json('data');
        $this->assertSame([1, 1, 1], [$list['total'], $list['page'], $list['pages']]);
        $this->assertSame($payment->token, $list['items'][0]['token']);
        $this->assertSame(['review' => 1], $list['counts']);
        $this->assertSame(0, $this->signedGet('/api/meetly/v1/admin/payments', ['status' => 'paid'])->json('data.total'));
        $this->assertSame(1, $this->signedGet('/api/meetly/v1/admin/payments', ['q' => '0917'])->json('data.total'));

        $view = $this->signedGet('/api/meetly/v1/admin/payments/'.$payment->token)->assertOk()->json('data');
        $this->assertSame(['review', true, true, true, true], [$view['payment']['status'], $view['payment']['hasProof'],
            $view['payment']['can']['approve'], $view['payment']['can']['reject'], $view['payment']['can']['recheck']]);
        $this->assertSame('09171234567', $view['payment']['senderNumber']);
        $this->assertNotEmpty($view['payment']['aiVerdict']['checks']);
        $this->assertArrayHasKey('hard', $view['payment']['aiVerdict']['checks'][0]);
        $this->assertSame('payment.updated', $view['events'][0]['type']);

        $proof = $this->signedGet('/api/meetly/v1/admin/payments/'.$payment->token.'/proof')->assertOk();
        $proof->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', (string) $proof->headers->get('Cache-Control'));

        $this->signedGet('/api/meetly/v1/admin/payments/'.str_repeat('Z', 40))->assertNotFound();
        $this->signedGet('/api/meetly/v1/admin/payments/'.str_repeat('Z', 40).'/proof')->assertNotFound();
    }

    public function test_approving_from_meetly_sends_payment_updated_and_says_who(): void
    {
        $payment = $this->reviewPayment();
        $before = count($this->meetlyEvents('payment.updated'));

        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$payment->token.'/approve', ['note' => null, 'adminNote' => 'Called the buyer.', 'by' => self::BY])
            ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.reviewedBy', 'LemonJuice admin');

        $payment->refresh();
        $this->assertSame(['paid', 0], [$payment->status, (int) $payment->reviewedBy]);
        $this->assertStringContainsString('Called the buyer.', (string) $payment->adminNote);
        $this->assertStringContainsString('Approved from LemonJuice admin by Mia Reyes (mia@meetly.test)', (string) $payment->adminNote);

        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount($before + 1, $events);
        [$request, $body] = end($events);
        $this->assertSame(['paid', $payment->token], [$body['data']['status'], $body['data']['token']]);
        $this->assertSignedForMeetly($request);
        $this->assertSame(1, \App\Models\EcomOrder::count());

        // Once paid it cannot be approved or rejected again.
        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$payment->token.'/approve', ['by' => self::BY])->assertStatus(409);
        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$payment->token.'/reject', ['note' => 'No', 'by' => self::BY])->assertStatus(409);
        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$payment->token.'/approve', [])->assertStatus(422);
    }

    public function test_rejecting_needs_a_note_and_recheck_reads_the_receipt_again(): void
    {
        $payment = $this->reviewPayment();

        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$payment->token.'/reject', ['note' => '', 'by' => self::BY])
            ->assertStatus(422)->assertJsonPath('message', 'Say why, in words the buyer will read.');

        $this->reading = $this->goodReading(199.0);
        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$payment->token.'/recheck', ['by' => self::BY])
            ->assertOk()->assertJsonPath('data.status', 'paid');

        $second = $this->reviewPayment('2023 796 539709', 'second');
        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$second->token.'/reject', ['note' => 'The amount is short.', 'by' => self::BY])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('The amount is short.', $second->fresh()->note);
        [, $body] = collect($this->meetlyEvents('payment.updated'))->last();
        $this->assertSame(['rejected', 'The amount is short.'], [$body['data']['status'], $body['data']['note']]);
        $this->signedJson('POST', '/api/meetly/v1/admin/payments/'.$second->token.'/recheck', ['by' => self::BY])->assertStatus(409);
    }

    public function test_tickets_list_show_reply_and_status_go_back_to_meetly(): void
    {
        $ticket = $this->ticket();
        $this->ticket(['subject' => 'Closed one'])->update(['status' => 'closed']);

        $list = $this->signedGet('/api/meetly/v1/admin/tickets')->assertOk()->json('data');
        $this->assertSame(2, $list['total']);
        $this->assertEquals(['open' => 1, 'closed' => 1], $list['counts']);
        $this->assertSame($ticket->number, $list['items'][0]['number']);
        $this->assertSame(1, $this->signedGet('/api/meetly/v1/admin/tickets', ['status' => 'open'])->json('data.total'));
        $this->assertSame(1, $this->signedGet('/api/meetly/v1/admin/tickets', ['q' => 'Closed'])->json('data.total'));

        $show = $this->signedGet('/api/meetly/v1/admin/tickets/'.$ticket->id)->assertOk()->json('data');
        $this->assertSame(['u_123', $ticket->number, 'My recording from today is silent.', []], [$show['ref'], $show['number'], $show['ticket']['message'], $show['messages']]);
        $this->signedGet('/api/meetly/v1/admin/tickets/999')->assertNotFound();

        // A reply from Meetly's /admin.
        $reply = $this->signedJson('POST', '/api/meetly/v1/admin/tickets/'.$ticket->id.'/reply', ['body' => "Hi Lia,\nPlease update Chrome and record again.", 'by' => self::BY])
            ->assertOk()->json('data');
        $this->assertSame(['staff', 'meetly', 'Mia Reyes'], [$reply['messages'][0]['author'], $reply['messages'][0]['via'], $reply['messages'][0]['name']]);
        $this->assertSame('answered', $reply['ticket']['status']);
        $this->assertNotNull($ticket->fresh()->answeredAt);

        [$request, $event] = $this->meetlyEvents('ticket.message')[0];
        $this->assertSignedForMeetly($request);
        $this->assertSame(['u_123', $ticket->id, $ticket->number, 'answered', 'lia@example.ph'], [$event['data']['ref'], $event['data']['ticketId'], $event['data']['number'], $event['data']['status'], $event['data']['email']]);
        $this->assertSame(['staff', 'Mia', "Hi Lia,\nPlease update Chrome and record again."], [$event['data']['message']['author'], $event['data']['message']['name'], $event['data']['message']['body']]);
        $this->assertSame(MeetlySupportMessage::firstOrFail()->id, $event['data']['message']['id']);
        $this->assertSame($event['id'], MeetlySupportMessage::firstOrFail()->eventId);

        $this->signedJson('POST', '/api/meetly/v1/admin/tickets/'.$ticket->id.'/reply', ['body' => '', 'by' => self::BY])->assertStatus(422);

        // Status and internal notes: Meetly hears the status, never the notes.
        $this->signedJson('POST', '/api/meetly/v1/admin/tickets/'.$ticket->id.'/status', ['status' => 'closed', 'internalNotes' => 'Chrome 119 bug.', 'by' => self::BY])
            ->assertOk()->assertJsonPath('data.ticket.status', 'closed')->assertJsonPath('data.ticket.internalNotes', 'Chrome 119 bug.');
        $this->assertNotNull($ticket->fresh()->closedAt);
        [, $status] = $this->meetlyEvents('ticket.status')[0];
        $this->assertSame(['ref' => 'u_123', 'ticketId' => $ticket->id, 'number' => $ticket->number, 'status' => 'closed'], $status['data']);
        foreach ($this->meetlyEvents() as [$sent]) {
            $this->assertStringNotContainsString('Chrome 119 bug', $sent->body());
        }
        // The same status again: no new event.
        $this->signedJson('POST', '/api/meetly/v1/admin/tickets/'.$ticket->id.'/status', ['status' => 'closed', 'by' => self::BY])->assertOk();
        $this->assertCount(1, $this->meetlyEvents('ticket.status'));
        $this->signedJson('POST', '/api/meetly/v1/admin/tickets/'.$ticket->id.'/status', ['status' => 'lost', 'by' => self::BY])->assertStatus(422);
    }

    public function test_a_suspension_from_meetly_is_decided_here(): void
    {
        $this->upsertClient()->assertOk();

        $this->signedJson('POST', '/api/meetly/v1/admin/clients/u_123/status', ['status' => 'suspended', 'reason' => 'Chargeback', 'by' => self::BY])
            ->assertOk()->assertJsonPath('data', ['ref' => 'u_123', 'status' => 'suspended']);
        $client = MeetlyClient::where('ref', 'u_123')->firstOrFail();
        $this->assertSame(['suspended', 'Chargeback'], [$client->status, $client->statusReason]);
        [, $event] = $this->meetlyEvents('client.status')[0];
        $this->assertSame(['ref' => 'u_123', 'status' => 'suspended', 'reason' => 'Chargeback'], $event['data']);
        // Meetly's next sync answers with the status decided here.
        $this->upsertClient()->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->signedJson('POST', '/api/meetly/v1/admin/clients/u_123/status', ['status' => 'active', 'reason' => 'Sorted out', 'by' => self::BY])->assertOk();
        $this->assertSame(['active', null], [$client->fresh()->status, $client->fresh()->statusReason]);

        // A client Meetly never sent yet is made.
        $this->signedJson('POST', '/api/meetly/v1/admin/clients/u_new/status', ['status' => 'suspended', 'reason' => 'Spam', 'by' => self::BY])->assertOk();
        $this->assertTrue(MeetlyClient::where('ref', 'u_new')->firstOrFail()->isSuspended());
        $this->signedJson('POST', '/api/meetly/v1/admin/clients/u_123/status', ['status' => 'banned', 'reason' => 'x', 'by' => self::BY])->assertStatus(422);
        $this->signedJson('POST', '/api/meetly/v1/admin/clients/u_123/status', ['status' => 'active', 'reason' => 'x'])->assertStatus(422);
    }

    public function test_the_sales_report_counts_paid_rejected_and_groups(): void
    {
        $now = MeetlyTime::now();
        $this->sale(['amount' => 200]);
        $this->sale(['itemType' => 'credits', 'plan' => null, 'months' => null, 'title' => 'Meetly credits — 100', 'amount' => 1000, 'method' => 'paypal', 'paypalCaptureId' => 'CAP1']);
        $this->sale(['itemType' => 'hours', 'plan' => null, 'months' => null, 'packs' => 1, 'title' => 'Meetly webinar time — 2 hours', 'amount' => 399]);
        $this->sale(['status' => 'rejected', 'paidAt' => null, 'reviewedAt' => $now, 'amount' => 200]);
        $this->sale(['status' => 'review', 'paidAt' => null, 'amount' => 200]);
        $this->sale(['amount' => 500, 'paidAt' => $now->copy()->subYears(2)]);

        $today = $now->format('Y-m-d');
        $data = $this->signedGet('/api/meetly/v1/admin/sales', ['from' => $today, 'to' => $today, 'group' => 'day'])->assertOk()->json('data');

        $this->assertEquals(['paidCount' => 3, 'paidAmount' => 1599.0, 'averageOrder' => 533.0, 'rejectedCount' => 1,
            'rejectedAmount' => 200.0, 'refundedCount' => 0, 'refundedAmount' => 0.0], $data['totals']);
        $this->assertCount(1, $data['rows']);
        $this->assertEquals(['period' => $today, 'count' => 3, 'amount' => 1599.0, 'plans' => 200.0, 'extras' => 1399.0, 'gcash' => 599.0, 'paypal' => 1000.0, 'bank' => 0.0],
            array_diff_key($data['rows'][0], ['label' => true]));
        $this->assertEquals([
            ['key' => 'credits', 'label' => 'Credits (retired)', 'count' => 1, 'amount' => 1000.0],
            ['key' => 'hours', 'label' => 'Webinar time', 'count' => 1, 'amount' => 399.0],
            ['key' => 'plan:starter', 'label' => 'Starter plan', 'count' => 1, 'amount' => 200.0],
        ], $data['byItem']);
        $this->assertEquals([['key' => 'paypal', 'label' => 'PayPal', 'count' => 1, 'amount' => 1000.0], ['key' => 'gcash', 'label' => 'GCash', 'count' => 2, 'amount' => 599.0]], $data['byMethod']);
        $this->assertCount(3, $data['lines']);
        $this->assertSame('CAP1', collect($data['lines'])->firstWhere('method', 'PayPal')['reference']);

        // By month; nothing in an old month; a reversed range is put right.
        $month = $this->signedGet('/api/meetly/v1/admin/sales', ['from' => $now->copy()->startOfMonth()->format('Y-m-d'), 'to' => $today, 'group' => 'month'])->json('data');
        $this->assertCount(1, $month['rows']);
        $this->assertEquals(1599.0, $month['rows'][0]['amount']);
        $past = $this->signedGet('/api/meetly/v1/admin/sales', ['from' => '2020-01-31', 'to' => '2020-01-01'])->json('data');
        $this->assertSame(['2020-01-01', '2020-01-31', 0, 31], [$past['from'], $past['to'], $past['totals']['paidCount'], count($past['rows'])]);
    }
}
