<?php

namespace Tests\Feature\Sales;

use App\Models\MeetlyPayment;
use App\Models\SalesOrder;
use App\Services\Sales\SalesLedger;
use App\Services\Sales\SalesReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Refunds in Sales & Orders: a sale refunded in full is "refunded"; one refunded in part
 * (a LemonJuice payment, or a store order in E-commerce › Refunds) stays paid with what
 * was sent back beside it, and every total counts what was kept.
 */
class SalesRefundsTest extends SalesTestCase
{
    private function filters(array $query = []): array
    {
        return SalesReport::filters(Request::create('/sales-orders', 'GET', $query));
    }

    private function sale(string $source, int $sourceId): SalesOrder
    {
        return SalesOrder::where('source', $source)->where('sourceId', $sourceId)->firstOrFail();
    }

    private function storeRefund(int $orderId, float $amount, string $type, string $status = 'processed', ?string $at = null): void
    {
        $at ??= $this->ago(1);
        DB::table('ecom_refund_requests')->insert([
            'orderId' => $orderId, 'refundNumber' => 'RF-'.$orderId.'-'.DB::table('ecom_refund_requests')->count(), 'status' => $status,
            'refundType' => $type, 'orderSubtotal' => 1000, 'approvedAmount' => $amount, 'deleteStatus' => 1, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    public function test_a_lemonjuice_payment_refunded_in_part_stays_paid_and_the_totals_count_what_was_kept(): void
    {
        $part = $this->meetlyPayment(349, 'paid', $this->ago(1), ['refundedAmount' => 100]);
        $this->meetlyPayment(899, 'paid', $this->ago(2));
        $all = $this->meetlyPayment(500, 'refunded', $this->ago(3), ['refundedAmount' => 500]);
        $dollars = $this->meetlyPayment(6, 'paid', $this->ago(1), ['currency' => 'USD', 'amountPhp' => 348, 'refundedAmount' => 3, 'method' => 'paypal']);
        SalesLedger::sync();

        $row = $this->sale('lemonjuice', $part);
        $this->assertSame([SalesOrder::PAID, '100.00', '100.00'], [$row->status, $row->refundedAmount, $row->refundedPhp]);
        $this->assertTrue($row->isPartlyRefunded());
        $this->assertSame(['₱100.00', '₱249.00'], [$row->refundedMoney(), $row->keptMoney()]);
        $usd = $this->sale('lemonjuice', $dollars);
        $this->assertSame(['3.00', '174.00'], [$usd->refundedAmount, $usd->refundedPhp]);   // at the payment's own rate
        $full = $this->sale('lemonjuice', $all);
        $this->assertSame([SalesOrder::REFUNDED, null], [$full->status, $full->refundedAmount]);
        $this->assertFalse($full->isPartlyRefunded());

        $kpis = SalesReport::kpis($this->filters());
        $this->assertSame(249.0 + 899.0 + 174.0, $kpis['sales']);
        $this->assertSame(3, $kpis['orders']);
        $this->assertSame(round((249 + 899 + 174) / 3, 2), $kpis['average']);
        $this->assertSame([3, 500.0 + 100.0 + 174.0, 2, 274.0], [$kpis['refunded'], $kpis['refundedPhp'], $kpis['partlyRefunded'], $kpis['partlyRefundedPhp']]);

        $paid = collect(SalesReport::byStatus($this->filters()))->firstWhere('key', SalesOrder::PAID);
        $this->assertSame([3, 1322.0], [$paid['n'], $paid['php']]);
        $report = SalesReport::report($this->filters());
        $this->assertSame(1322.0, $report['byCompany'][0]['php']);
        $this->assertSame(1322.0, round(array_sum($report['series'][0]['data']), 2));
        $this->assertSame(1322.0, (float) SalesReport::totalsByCompany($this->filters())['meetly']->php);

        // Only the refunded ones: in full and in part.
        $refunded = SalesReport::base($this->filters(['refunds' => '1']))->pluck('sourceId')->sort()->values()->all();
        $this->assertSame([$part, $all, $dollars], $refunded);
        $this->assertSame(1, SalesReport::narrowed($this->filters(['refunds' => '1'])));
        $this->assertSame(['refunds' => 1], SalesReport::query($this->filters(['refunds' => '1'])));
    }

    public function test_a_refund_in_part_shows_at_once_and_a_refund_of_the_rest_makes_it_refunded(): void
    {
        $id = $this->meetlyPayment(349, 'paid', $this->ago(1));
        SalesLedger::sync();
        $this->assertNull($this->sale('lemonjuice', $id)->refundedAmount);

        MeetlyPayment::findOrFail($id)->update(['refundedAmount' => 49.5]);   // its saved hook reads it again
        $this->assertSame([SalesOrder::PAID, '49.50'], [$this->sale('lemonjuice', $id)->status, $this->sale('lemonjuice', $id)->refundedAmount]);

        MeetlyPayment::findOrFail($id)->update(['refundedAmount' => 349, 'status' => MeetlyPayment::REFUNDED]);
        $row = $this->sale('lemonjuice', $id);
        $this->assertSame([SalesOrder::REFUNDED, null, null], [$row->status, $row->refundedAmount, $row->refundedPhp]);
        $kpis = SalesReport::kpis($this->filters());
        $this->assertSame([0.0, 1, 349.0, 0], [$kpis['sales'], $kpis['refunded'], $kpis['refundedPhp'], $kpis['partlyRefunded']]);
    }

    public function test_a_store_order_refunded_in_part_is_a_paid_sale_worth_the_rest(): void
    {
        $part = $this->storeOrder('ORD-2001', 1000, 'refunded', $this->ago(2), ['paymentVerifiedAt' => $this->ago(2, '11:00:00')]);
        $this->storeRefund($part, 300, 'partial');
        $this->storeRefund($part, 900, 'partial', 'rejected');   // never sent back
        $full = $this->storeOrder('ORD-2002', 500, 'refunded', $this->ago(2));
        $this->storeRefund($full, 500, 'full');
        $byHand = $this->storeOrder('ORD-2003', 400, 'refunded', $this->ago(2));   // marked refunded with no request
        $asked = $this->storeOrder('ORD-2004', 800, 'complete', $this->ago(2));
        $this->storeRefund($asked, 200, 'partial', 'pending');   // asked for, not sent yet
        SalesLedger::sync();

        $row = $this->sale('store', $part);
        $this->assertSame([SalesOrder::PAID, '300.00', '300.00'], [$row->status, $row->refundedAmount, $row->refundedPhp]);
        $this->assertNotNull($row->paidAt);
        $this->assertSame('refunded', $row->sourceStatus);
        $this->assertSame(SalesOrder::REFUNDED, $this->sale('store', $full)->status);
        $this->assertSame(SalesOrder::REFUNDED, $this->sale('store', $byHand)->status);
        $this->assertSame([SalesOrder::PAID, null], [$this->sale('store', $asked)->status, $this->sale('store', $asked)->refundedAmount]);

        $kpis = SalesReport::kpis($this->filters());
        $this->assertSame([700.0 + 800.0, 2], [$kpis['sales'], $kpis['orders']]);
        $this->assertSame([3, 500.0 + 400.0 + 300.0, 1, 300.0], [$kpis['refunded'], $kpis['refundedPhp'], $kpis['partlyRefunded'], $kpis['partlyRefundedPhp']]);

        // A second refund in part changes only its request (the order was refunded already): it is read again all the same.
        $this->travel(6)->minutes();
        $this->storeRefund($part, 200, 'partial', 'processed', now()->format('Y-m-d H:i:s'));
        SalesLedger::sync('store');
        $this->assertSame('500.00', $this->sale('store', $part)->refundedAmount);

        // All of it sent back in parts: refunded.
        $this->travel(6)->minutes();
        $this->storeRefund($part, 500, 'partial', 'processed', now()->format('Y-m-d H:i:s'));
        SalesLedger::sync('store');
        $this->assertSame([SalesOrder::REFUNDED, null], [$this->sale('store', $part)->status, $this->sale('store', $part)->refundedAmount]);
    }

    public function test_the_pages_and_the_export_show_what_was_refunded(): void
    {
        $part = $this->meetlyPayment(349, 'paid', $this->ago(1), ['refundedAmount' => 100]);
        $this->meetlyPayment(500, 'refunded', $this->ago(3), ['refundedAmount' => 500]);
        $this->meetlyPayment(899, 'paid', $this->ago(2));
        SalesLedger::sync();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk()
            ->assertSee('₱100.00 refunded')->assertSee('Refunded · ₱600.00 · 1 in part')
            ->assertSee('Paid sales count what was kept: the ₱100.00 sent back of the sale refunded in part is taken off.')
            ->assertSee(route('sales-orders.index', ['refunds' => 1]), false);
        $this->actingAs($admin)->get(route('sales-orders.index', ['refunds' => 1]))->assertOk()
            ->assertSee('Only the sales refunded, in full or in part.')->assertDontSee('₱899.00');
        $this->actingAs($admin)->get(route('sales-orders.report'))->assertOk()->assertSee('₱600.00 given back · 1 in part');
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $this->sale('lemonjuice', $part)->id]))->assertOk()
            ->assertSee('Refunded in part: ₱100.00 sent back, ₱249.00 kept');

        $csv = $this->actingAs($admin)->get(route('sales-orders.export'))->assertOk()->streamedContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $at = array_search('Refunded', $rows[0], true);
        $this->assertSame('Refunded (PHP)', $rows[0][$at + 1]);
        $byAmount = collect(array_slice($rows, 1))->keyBy(fn ($r) => $r[8]);
        $this->assertSame(['100.00', '100.00'], [$byAmount['349.00'][$at], $byAmount['349.00'][$at + 1]]);
        $this->assertSame(['500.00', '500.00'], [$byAmount['500.00'][$at], $byAmount['500.00'][$at + 1]]);
        $this->assertSame(['', ''], [$byAmount['899.00'][$at], $byAmount['899.00'][$at + 1]]);
    }
}
