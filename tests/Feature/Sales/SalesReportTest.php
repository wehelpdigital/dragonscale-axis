<?php

namespace Tests\Feature\Sales;

use App\Models\PayAccount;
use App\Models\SalesOrder;
use App\Services\Sales\SalesLedger;
use App\Services\Sales\SalesReport;
use Illuminate\Http\Request;

/**
 * The ledger's filters, its tiles and charts, its two exports and its pages: what
 * the admin narrows the sales to is what every number, chart and file counts.
 */
class SalesReportTest extends SalesTestCase
{
    private PayAccount $bdo;

    private function seedSales(): void
    {
        $this->bdo = PayAccount::create(['method' => 'bank', 'bankName' => 'BDO', 'accountName' => 'Dragon Scale Web Co.', 'accountNumber' => '001234567890', 'sortOrder' => 1]);

        $this->meetlyPayment(899, 'paid', $this->ago(1));
        $this->meetlyPayment(1500, 'paid', $this->ago(3), ['method' => 'bank', 'payAccountId' => $this->bdo->id,
            'payAccount' => json_encode(['method' => 'bank', 'bankName' => 'BDO', 'accountNumber' => '001234567890'])]);
        $this->meetlyPayment(100, 'paid', $this->ago(2), ['method' => 'paypal', 'isTest' => true]);   // the Sandbox's fake money
        $this->aneeOrder(299, 'review', $this->ago(2));
        $this->topup(500, 5000, 'pending', $this->ago(0, '08:30:00'));                                 // with its screenshot: review
        $this->gamePayment(289, 'paid', $this->ago(3), ['reviewedAt' => $this->ago(3, '10:30:00')]);
        $this->appOrder(499, 'USD', 'completed', $this->ago(4));
        $this->storeOrder('ORD-1001', 1250, 'complete', $this->ago(5), ['paymentMethod' => 'manual_gcash', 'clientFirstName' => '=SUM(A1)']);
        $this->storeOrder('ORD-0900', 300, 'complete', $this->ago(60));                                // outside the last 30 days
        SalesLedger::sync();
    }

    private function filters(array $query = []): array
    {
        return SalesReport::filters(Request::create('/sales-orders', 'GET', $query));
    }

    private function numbers(array $query = []): array
    {
        return SalesReport::base($this->filters($query))->orderBy('id')->pluck('orderNo')->all();
    }

    public function test_the_filters_narrow_the_sales(): void
    {
        $this->seedSales();

        // The last 30 days by default, never the Sandbox's fake money.
        $this->assertCount(7, $this->numbers());
        $this->assertNotContains('ORD-0900', $this->numbers());
        $this->assertCount(8, $this->numbers(['range' => 'all']));
        $this->assertCount(8, $this->numbers(['tests' => '1']));
        $this->assertSame('30', $this->filters(['range' => 'nonsense'])['range']);

        $this->assertSame(['ORD-1001'], $this->numbers(['business' => ['store']]));
        $this->assertCount(2, $this->numbers(['business' => ['meetly']]));
        $this->assertCount(1, $this->numbers(['method' => ['bank']]));
        $this->assertCount(1, $this->numbers(['account' => $this->bdo->id]));
        $this->assertCount(2, $this->numbers(['status' => ['review']]));
        $this->assertCount(1, $this->numbers(['channel' => 'app_store']));
        $this->assertCount(1, $this->numbers(['product' => 'Gold Points']));
        $this->assertSame(['ORD-1001'], $this->numbers(['q' => 'rosa@']));
        $this->assertCount(3, $this->numbers(['min' => 899]));
        $this->assertCount(3, $this->numbers(['min' => 500, 'max' => 1250]));
        $this->assertCount(7, $this->numbers(['business' => ['not-a-company']]));   // an unknown company is dropped, never searched for

        // By the day it was paid: only what has been paid.
        $this->assertCount(5, $this->numbers(['by' => 'paid']));

        // A custom range the wrong way round is turned around.
        $f = $this->filters(['range' => 'custom', 'from' => substr($this->ago(0), 0, 10), 'to' => substr($this->ago(4), 0, 10)]);
        $this->assertTrue($f['from']->lt($f['to']));
        $this->assertCount(6, SalesReport::base($f)->get());

        // The filters go back into the links unchanged, and are counted for "Clear filters".
        $f = $this->filters(['business' => ['meetly'], 'method' => ['bank'], 'q' => 'BDO']);
        $this->assertSame(['business' => ['meetly'], 'method' => ['bank'], 'q' => 'BDO'], SalesReport::query($f));
        $this->assertSame(3, SalesReport::narrowed($f));
    }

    public function test_the_tiles_and_charts_count_the_paid_sales_in_company_order(): void
    {
        $this->seedSales();
        $f = $this->filters();
        $app = round(4.99 * 58, 2);

        $k = SalesReport::kpis($f);
        $this->assertSame(5, $k['orders']);
        $this->assertEquals(round(899 + 1500 + 289 + $app + 1250, 2), $k['sales']);
        $this->assertSame(2, $k['review']);
        $this->assertEquals(799.0, $k['reviewPhp']);

        $r = SalesReport::report($f);
        $this->assertSame('day', $r['group']);
        $this->assertCount(30, $r['periods']);
        // The companies always in the dashboard's order, whatever they sold.
        $this->assertSame(['dragonscalegames', 'meetly', 'store'], array_column($r['series'], 'key'));
        $this->assertSame(array_keys(SalesLedger::BUSINESSES), $r['colorOrder']);
        $this->assertEquals(round(289 + $app, 2), $r['byCompany'][0]['php']);
        $this->assertSame(2, $r['byCompany'][0]['n']);
        $this->assertSame(array_sum($r['orders']), 5);
        $day = array_search(substr($this->ago(3), 0, 10), $r['periodKeys'], true);
        $this->assertEquals(1500.0, $r['series'][1]['data'][$day]);

        $this->assertSame(['gcash', 'bank', 'google_play'], array_column($r['byMethod'], 'key'));
        $this->assertSame('LemonJuice · Pro · 1 month', $r['byProduct'][0]['label']);
        $this->assertSame(['web', 'store', 'app_store'], array_column($r['byChannel'], 'key'));
        $statuses = array_column($r['byStatus'], 'n', 'key');
        $this->assertSame(['review' => 2, 'pending' => 0, 'paid' => 5], array_slice($statuses, 0, 3, true));

        // A year is drawn by weeks, everything older by months.
        $this->assertSame('week', SalesReport::report($this->filters(['range' => '365']))['group']);
        $this->assertSame('month', SalesReport::report($this->filters(['range' => 'custom', 'from' => '2025-01-01', 'to' => '2026-12-29']))['group']);

        // Only one company asked for: only its line.
        $this->assertSame(['store'], array_column(SalesReport::report($this->filters(['business' => ['store']]))['series'], 'key'));
    }

    public function test_the_exports_are_spreadsheets_of_what_is_filtered(): void
    {
        $this->seedSales();
        $admin = $this->admin();

        $csv = $this->actingAs($admin)->get(route('sales-orders.export', ['business' => ['store', 'meetly']]))->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $this->assertSame(['Order', 'Company', 'Product', 'Item'], array_slice($rows[0], 0, 4));
        $this->assertCount(1 + 3, $rows);
        $store = collect($rows)->first(fn ($r) => $r[0] === 'ORD-1001');
        $this->assertSame("'=SUM(A1) Reyes", $store[5]);   // never run as a formula
        $bank = collect($rows)->first(fn ($r) => $r[11] === 'Bank transfer');
        $this->assertSame(['1500.00', 'PHP', '1500.00', 'BDO · ···· 7890'], [$bank[8], $bank[9], $bank[10], $bank[12]]);

        $csv = $this->actingAs($admin)->get(route('sales-orders.export', ['type' => 'summary', 'range' => '7']))->assertOk()->streamedContent();
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv, 3)))));
        $names = array_map(fn ($b) => SalesLedger::BUSINESSES[$b].' (PHP)', ['dragonscalegames', 'meetly', 'store']);
        $this->assertSame(array_merge(['Day', 'Paid orders', 'Sales (PHP)'], $names), $rows[0]);
        $this->assertCount(1 + 7, $rows);
        $this->assertSame(5, array_sum(array_column(array_slice($rows, 1), 1)));

        $this->assertSame("'@cmd", SalesReport::cell('@cmd'));
        $this->assertSame("'-x", SalesReport::cell('-x'));
        $this->assertSame('-12.50', SalesReport::cell('-12.50'));   // a number stays a number
    }

    public function test_the_pages_show_the_sales_their_charts_and_one_sale(): void
    {
        $this->seedSales();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('sales-orders.index', ['status' => ['review']]))->assertOk()
            ->assertSee('AN-261229-')->assertSee('GP-')->assertDontSee('ORD-1001')
            ->assertSee(route('sales-orders.report', ['status' => ['review']]), false);
        $this->actingAs($admin)->get(route('sales-orders.index', ['q' => 'nobody at all']))->assertOk()->assertSee('No sales match.');

        // The charts and the list's dots give each company the same colour, in the dashboard's order.
        $this->actingAs($admin)->get(route('sales-orders.report'))->assertOk()->assertSee('chTime')->assertSee('chCompany')
            ->assertSee('"colorOrder":["anee","touristguideph","dragonscalegames","meetly","store"]', false);
        $this->assertSame('#f2a600', SalesLedger::color('meetly'));
        $this->actingAs($admin)->get(route('sales-orders.index', ['business' => ['meetly']]))->assertSee('background: #f2a600', false);

        // A store order is decided in the store: no buttons here, and one still open says where.
        $store = SalesOrder::where('orderNo', 'ORD-1001')->firstOrFail();
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $store->id]))->assertOk()
            ->assertSee('Rice seeds, 1 kg')->assertDontSee('data-bs-target="#approveModal"', false);
        $this->storeOrder('ORD-1002', 640, 'pending', $this->ago(0));
        SalesLedger::sync('store');
        $open = SalesOrder::where('orderNo', 'ORD-1002')->firstOrFail();
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $open->id]))->assertOk()
            ->assertSee('This sale is decided in')->assertDontSee('data-bs-target="#approveModal"', false);
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => 999999]))->assertRedirect(route('sales-orders.index'))
            ->assertSessionHas('error', 'That sale is not there.');

        // The sidebar counts what waits for a person.
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertSee('t-sales-orders', false);
        $this->assertSame(2, SalesLedger::waitingCount());

        $this->get(route('sales-orders.report'))->assertOk();   // still signed in
        auth()->logout();
        $this->get(route('sales-orders.index'))->assertRedirect();
        $this->get(route('sales-orders.export'))->assertRedirect();
    }
}
