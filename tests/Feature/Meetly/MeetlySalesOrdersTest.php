<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

/**
 * A LemonJuice payment decided in Sales & Orders: LemonJuice's own approval runs
 * (the payment is paid, LemonJuice is told and gives what was bought, a storage
 * pack here), and the one list shows it at once.
 */
class MeetlySalesOrdersTest extends MeetlyTestCase
{
    private function reviewPayment(array $item = ['type' => 'plan', 'plan' => 'pro', 'months' => 1]): MeetlyPayment
    {
        $token = $this->checkoutToken($item);
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $this->reading = $this->goodReading((float) $payment->amount, ['authenticity' => 40]);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'review');

        return $payment->fresh();
    }

    public function test_a_storage_pack_is_approved_from_sales_and_orders_and_lemonjuice_gives_it(): void
    {
        $payment = $this->reviewPayment(['type' => 'storage', 'pack' => '50gb']);
        $admin = $this->admin();

        // In the one list as soon as it waits for a person.
        $order = SalesOrder::where('source', 'lemonjuice')->where('sourceId', $payment->id)->firstOrFail();
        $this->assertSame(['review', 'meetly', 'storage', 'gcash'], [$order->status, $order->businessKey, $order->itemType, $order->method]);

        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $order->id]))->assertOk()
            ->assertSee('data-bs-target="#approveModal"', false)->assertSee($order->itemTitle);

        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id, 'note' => 'Enjoy the space!'])->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Approved: the payment is paid and LemonJuice was told, which gives '));

        $payment->refresh();
        $this->assertSame(['paid', (int) $admin->id, 'Enjoy the space!'], [$payment->status, (int) $payment->reviewedBy, $payment->note]);
        $this->assertStringContainsString('Approved in Sales & Orders by', (string) $payment->adminNote);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(1, DB::table('ecom_orders')->count());

        $events = $this->meetlyEvents('payment.updated');
        $this->assertSame(['review', 'paid'], array_map(fn ($e) => $e[1]['data']['status'], $events));
        [$request, $body] = end($events);
        $this->assertSignedForMeetly($request);
        $this->assertSame([$payment->token, 'storage', '50gb'], [$body['data']['token'], $body['data']['item']['type'], $body['data']['item']['pack']]);

        // Paid: not again.
        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id])->assertStatus(409);
        $this->assertCount(2, $this->meetlyEvents('payment.updated'));
    }

    public function test_a_rejection_from_sales_and_orders_reaches_the_buyer(): void
    {
        $payment = $this->reviewPayment();
        $admin = $this->admin();
        $order = SalesOrder::where('source', 'lemonjuice')->where('sourceId', $payment->id)->firstOrFail();

        $this->actingAs($admin)->postJson(route('sales-orders.reject'), ['id' => $order->id, 'reason' => 'The receipt is for another account.'])->assertOk()
            ->assertJsonPath('message', 'Rejected. The buyer sees your reason in LemonJuice.');
        $this->assertSame(['rejected', 'rejected'], [$payment->fresh()->status, $order->fresh()->status]);
        $last = collect($this->meetlyEvents('payment.updated'))->last();
        $this->assertSame(['rejected', 'The receipt is for another account.'], [$last[1]['data']['status'], $last[1]['data']['note']]);
        $this->assertSame(0, DB::table('ecom_orders')->count());

        // The person changed their mind: a rejected payment can still be approved.
        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id])->assertOk();
        $this->assertSame('paid', $order->fresh()->status);
    }
}
