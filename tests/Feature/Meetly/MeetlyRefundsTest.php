<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

/**
 * Refunds (2026-12-31): after sending a paid payment's money back, a person marks it refunded in LemonJuice >
 * Payments, or refunds its order in /ecom-orders. Either way the payment, its order and its sale become refunded and
 * Meetly hears about it (payment.updated, status refunded), where what it gave is taken back by itself.
 */
class MeetlyRefundsTest extends MeetlyTestCase
{
    /** A team-accounts payment paid with GCash (its order logged into /ecom-orders). */
    private function paidTeamPayment(): MeetlyPayment
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $token = $this->checkoutToken(['type' => 'team', 'months' => 1]);
        $this->reading = $this->goodReading(349.0);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        return MeetlyPayment::where('token', $token)->firstOrFail();
    }

    public function test_a_refunded_team_payment_tells_meetly_and_refunds_its_order(): void
    {
        $payment = $this->paidTeamPayment();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()
            ->assertSee('Mark as refunded')
            ->assertSee('LemonJuice takes back the months of team accounts it paid for');

        $this->actingAs($admin)->post(route('meetly-payments.refund'), ['id' => $payment->id, 'note' => 'Sent back to your GCash.', 'adminNote' => 'Asked within 7 days.'])
            ->assertRedirect(route('meetly-payments.show', ['id' => $payment->id]))
            ->assertSessionHas('success', 'Refunded and Meetly was told. LemonJuice takes back the months of team accounts it paid for: the members go back to their own accounts.');

        $payment->refresh();
        $this->assertSame(['refunded', 'Sent back to your GCash.'], [$payment->status, $payment->note]);
        $this->assertStringEndsWith('by Test Admin: Asked within 7 days.', $payment->adminNote);
        $this->assertNotNull($payment->paidAt);

        [$request, $body] = collect($this->meetlyEvents('payment.updated'))->last();
        $this->assertSignedForMeetly($request);
        $this->assertSame([$payment->token, 'refunded', 'team', 'Sent back to your GCash.'], [$body['data']['token'], $body['data']['status'], $body['data']['item']['type'], $body['data']['note']]);

        $this->assertSame('refunded', DB::table('ecom_orders')->where('id', $payment->ecomOrderId)->value('orderStatus'));
        $this->assertSame(['actionType' => 'order_refunded', 'userName' => 'Test Admin', 'previousValue' => 'complete'], (array) DB::table('ecom_order_audit_logs')->where('actionType', 'order_refunded')
            ->select('actionType', 'userName', 'previousValue')->first());
        $this->assertSame(SalesOrder::REFUNDED, SalesOrder::where('source', 'lemonjuice')->where('sourceId', $payment->id)->value('status'));

        // Refunded is final: not refunded again, nor approved.
        $events = count($this->meetlyEvents());
        $this->actingAs($admin)->post(route('meetly-payments.refund'), ['id' => $payment->id])
            ->assertSessionHas('error', 'Only a paid payment can be refunded; this one is "Refunded".');
        $this->actingAs($admin)->post(route('meetly-payments.approve'), ['id' => $payment->id])->assertSessionHas('error');
        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertCount($events, $this->meetlyEvents());
    }

    public function test_only_a_paid_payment_can_be_refunded(): void
    {
        $token = $this->checkoutToken();
        $this->reading = $this->goodReading(899.0, ['authenticity' => 40]);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'review');
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()->assertDontSee('Mark as refunded');
        $this->actingAs($admin)->post(route('meetly-payments.refund'), ['id' => $payment->id])
            ->assertSessionHas('error', 'Only a paid payment can be refunded; this one is "Needs a person".');
        $this->assertSame('review', $payment->fresh()->status);
    }

    public function test_a_refunded_plan_says_what_lemonjuice_takes_back(): void
    {
        $this->upsertClient('u_123', 'free')->assertOk();
        $token = $this->checkoutToken();
        $this->reading = $this->goodReading(899.0);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()
            ->assertSee('LemonJuice takes back the plan time it bought');
        $this->actingAs($admin)->post(route('meetly-payments.refund'), ['id' => $payment->id])
            ->assertSessionHas('success', 'Refunded and Meetly was told. LemonJuice takes back the plan time it bought: the account goes back to the plan it would otherwise have.');

        $this->assertSame('refunded', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->note);
    }

    public function test_refunding_its_order_in_ecom_orders_refunds_the_payment(): void
    {
        $payment = $this->paidTeamPayment();
        $admin = $this->admin();

        $this->actingAs($admin)->putJson(route('ecom-orders.update-status', $payment->ecomOrderId), ['status' => 'refunded', 'confirmationToken' => 'CONFIRM'])
            ->assertOk()->assertJsonPath('success', true);

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertStringEndsWith('by Test Admin: From its order in /ecom-orders.', $payment->adminNote);
        $this->assertSame('refunded', collect($this->meetlyEvents('payment.updated'))->last()[1]['data']['status']);
        $this->assertSame('refunded', DB::table('ecom_orders')->where('id', $payment->ecomOrderId)->value('orderStatus'));
        $this->assertSame(0, DB::table('ecom_order_audit_logs')->where('actionType', 'order_refunded')->count());   // the store logged its own change
    }
}
