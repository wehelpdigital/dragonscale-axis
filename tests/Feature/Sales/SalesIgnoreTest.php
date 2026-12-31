<?php

namespace Tests\Feature\Sales;

use App\Models\MeetlyPayment;
use App\Models\SalesOrder;
use App\Services\Sales\SalesLedger;
use App\Services\Sales\SalesReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sales & Orders > Ignored (2026-12-29): a sale put aside leaves the lists, the counts and
 * the sidebar's number, waits in the Ignored tab, and comes back when it is brought back,
 * paid, or waits for a person again after it changed.
 */
class SalesIgnoreTest extends SalesTestCase
{
    private function sale(string $status, array $over = []): SalesOrder
    {
        $id = $this->meetlyPayment(499, $status, $this->ago(1), $over);
        SalesLedger::sync(null, true);

        return SalesOrder::where('source', 'lemonjuice')->where('sourceId', $id)->firstOrFail();
    }

    private function listed(array $query = []): array
    {
        return SalesReport::base(SalesReport::filters(Request::create('/sales-orders', 'GET', $query + ['range' => 'all'])))->pluck('id')->all();
    }

    public function test_an_ignored_sale_leaves_every_list_and_count_and_waits_in_the_ignored_tab(): void
    {
        $admin = $this->admin();
        $review = $this->sale(MeetlyPayment::REVIEW);
        $pending = $this->sale(MeetlyPayment::PENDING);
        $paid = $this->sale(MeetlyPayment::PAID);
        $this->assertSame(1, SalesLedger::waitingCount());

        $this->actingAs($admin)->postJson(route('sales-orders.ignore'), ['ids' => [$review->id, $pending->id, $paid->id], 'note' => 'Test checkouts'])
            ->assertOk()->assertJsonPath('data.ignored', 2)->assertJsonPath('data.skipped', 1);

        $review->refresh();
        $this->assertTrue($review->isIgnored());
        $this->assertSame('Test checkouts', $review->ignoreNote);
        $this->assertSame($admin->id, $review->ignoredBy);
        $this->assertSame(MeetlyPayment::REVIEW, $review->ignoredStatus);
        $this->assertFalse($paid->fresh()->isIgnored(), 'a paid sale cannot be ignored');

        // out of the list, the tiles, the waiting number; in the Ignored tab, with its own count
        $this->assertSame(0, SalesLedger::waitingCount());
        $this->assertSame([$paid->id], $this->listed());
        $this->assertEqualsCanonicalizing([$review->id, $pending->id], $this->listed(['ignored' => 1]));
        $f = SalesReport::filters(Request::create('/sales-orders', 'GET', ['range' => 'all', 'ignored' => 1]));
        $this->assertSame(0, SalesReport::kpis($f)['review']);
        $counts = array_column(SalesReport::byStatus($f), 'n', 'key');
        $this->assertSame(2, $counts['ignored']);
        $this->assertSame(0, $counts['review']);
        $this->assertSame(1, $counts['paid']);

        $this->actingAs($admin)->get(route('sales-orders.index', ['ignored' => 1, 'range' => 'all']))->assertOk()
            ->assertSee('Ignored sales: left out of every other tab', false)
            ->assertSee('Test checkouts', false)
            ->assertSee('so-back', false);
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $review->id]))->assertOk()
            ->assertSee('Bring it back', false)->assertSee('Test Admin', false);

        // reading the business again never undoes it
        SalesLedger::sync(null, true);
        $this->assertTrue($review->fresh()->isIgnored());

        // the CSV of the Ignored tab says why
        $csv = $this->actingAs($admin)->get(route('sales-orders.export', ['ignored' => 1, 'range' => 'all', 'type' => 'rows']))->streamedContent();
        $this->assertStringContainsString('Why ignored', $csv);
        $this->assertStringContainsString('Test checkouts', $csv);

        // brought back by hand
        $this->actingAs($admin)->postJson(route('sales-orders.unignore'), ['id' => $review->id])->assertOk();
        $this->assertFalse($review->fresh()->isIgnored());
        $this->assertSame(1, SalesLedger::waitingCount());
        $this->actingAs($admin)->postJson(route('sales-orders.unignore'), ['id' => $review->id])->assertStatus(409);
    }

    public function test_an_ignored_sale_comes_back_by_itself_when_it_is_paid_or_a_new_receipt_comes_in(): void
    {
        $admin = $this->admin();
        $pending = $this->sale(MeetlyPayment::PENDING);
        $review = $this->sale(MeetlyPayment::REVIEW);
        SalesLedger::ignore([$pending->id, $review->id], $admin, null);

        // the receipt that was ignored stays ignored while nothing changes
        DB::table('meetly_payments')->where('id', $review->sourceId)->update(['updated_at' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync();
        $this->assertTrue($review->fresh()->isIgnored());

        // the unpaid checkout gets a receipt: it needs a person, so it is back
        DB::table('meetly_payments')->where('id', $pending->sourceId)->update(['status' => MeetlyPayment::REVIEW, 'updated_at' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync();
        $this->assertFalse($pending->fresh()->isIgnored());

        // the ignored receipt is rejected in LemonJuice, then a new one comes in: back too
        DB::table('meetly_payments')->where('id', $review->sourceId)->update(['status' => MeetlyPayment::REJECTED, 'updated_at' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync();
        $this->assertTrue($review->fresh()->isIgnored());
        $this->assertSame(SalesOrder::REJECTED, $review->fresh()->ignoredStatus);
        DB::table('meetly_payments')->where('id', $review->sourceId)->update(['status' => MeetlyPayment::REVIEW, 'updated_at' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync();
        $this->assertFalse($review->fresh()->isIgnored());

        // paid: back as well
        $other = $this->sale(MeetlyPayment::PENDING);
        SalesLedger::ignore([$other->id], $admin, 'later');
        DB::table('meetly_payments')->where('id', $other->sourceId)->update(['status' => MeetlyPayment::PAID, 'paidAt' => now()->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync();
        $this->assertFalse($other->fresh()->isIgnored());
        $this->assertNull($other->fresh()->ignoreNote);
    }

    public function test_ignoring_needs_a_sale_and_refuses_paid_ones(): void
    {
        $admin = $this->admin();
        $paid = $this->sale(MeetlyPayment::PAID);
        $this->actingAs($admin)->postJson(route('sales-orders.ignore'), [])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('sales-orders.ignore'), ['id' => $paid->id])->assertStatus(409);
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $paid->id]))->assertOk()->assertDontSee('Ignore this sale', false);
    }

    /**
     * The user (2026-12-29): "i already ignored all payments in sales and orders > orders but
     * still has 3 in the notification number". The sidebar's numbers count only what the list
     * can show: no test payments, nothing ignored (LemonJuice's own number too), and the list
     * says when some that need a person are outside its dates.
     */
    public function test_the_sidebar_numbers_match_what_was_ignored(): void
    {
        $admin = $this->admin();
        $recent = $this->sale(MeetlyPayment::REVIEW);
        $this->sale(MeetlyPayment::REVIEW, ['isTest' => true]);
        $oldId = $this->meetlyPayment(499, MeetlyPayment::REVIEW, $this->ago(45));
        SalesLedger::sync(null, true);
        $old = SalesOrder::where('source', 'lemonjuice')->where('sourceId', $oldId)->firstOrFail();

        $this->assertSame(2, SalesLedger::waitingCount(), 'a test payment is not counted');
        $this->assertSame(3, \App\Services\Meetly\MeetlyBadges::counts()['reviews']);

        // ignoring what the default list (last 30 days) shows leaves the older one, and the list says so
        $this->actingAs($admin)->postJson(route('sales-orders.ignore'), ['ids' => [$recent->id]])->assertOk();
        $this->assertSame(1, SalesLedger::waitingCount());
        $this->assertSame(2, \App\Services\Meetly\MeetlyBadges::counts()['reviews'], 'LemonJuice leaves out what was ignored');
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk()
            ->assertSee('1 more sale needs a person but is not in this view', false)
            ->assertSee('Show every sale that needs a person', false);
        $this->actingAs($admin)->get(route('sales-orders.index', ['status' => ['review'], 'range' => 'all']))->assertOk()
            ->assertSee($old->orderNo, false)->assertDontSee('not in this view', false);

        $this->actingAs($admin)->postJson(route('sales-orders.ignore'), ['ids' => [$old->id]])->assertOk();
        $this->assertSame(0, SalesLedger::waitingCount());
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk()->assertDontSee('not in this view', false);
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk()->assertDontSee('title="Sales waiting for a person to check"', false);
    }

    /**
     * The user (2026-12-31): "i ignored the sales in the orders and sales but i still see the
     * counter on the left navigation". The sidebar's red number sits on "Needs a person", which
     * opens every sale it counts, of every date (the Orders list shows the last 30 days), and
     * it is counted on each page, so an ignore takes it off on the very next one.
     */
    public function test_the_sidebar_number_opens_every_sale_it_counts_and_drops_at_once(): void
    {
        $admin = $this->admin();
        $oldId = $this->meetlyPayment(499, MeetlyPayment::REVIEW, $this->ago(200));
        SalesLedger::sync(null, true);
        $old = SalesOrder::where('source', 'lemonjuice')->where('sourceId', $oldId)->firstOrFail();
        $needs = route('sales-orders.index', ['status' => [SalesOrder::REVIEW], 'range' => 'all']);

        $page = $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk();
        $page->assertSee('key="t-sales-orders-needs">Needs a person</span>', false)->assertSee($needs)
            ->assertSee('title="Sales waiting for a person to check, of every date">1</span>', false)
            ->assertSee('id="soWaitingElsewhere"', false)->assertDontSee($old->orderNo, false);
        $this->actingAs($admin)->get($needs)->assertOk()->assertSee($old->orderNo, false)->assertDontSee('not in this view', false);

        // a number kept from before the ignore is not what the next page shows
        \Illuminate\Support\Facades\Cache::put('sales-ledger-waiting', 1, 60);
        $this->actingAs($admin)->postJson(route('sales-orders.ignore'), ['ids' => [$old->id]])->assertOk();
        \Illuminate\Support\Facades\Cache::put('sales-ledger-waiting', 1, 60);
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk()
            ->assertDontSee('title="Sales waiting for a person to check', false)
            ->assertDontSee('key="t-sales-orders-needs"', false);
        // on its own page, the item stays (no number) until another page is opened
        $this->actingAs($admin)->get($needs)->assertOk()->assertSee('key="t-sales-orders-needs">Needs a person</span>', false)
            ->assertDontSee('title="Sales waiting for a person to check', false);
    }
}
