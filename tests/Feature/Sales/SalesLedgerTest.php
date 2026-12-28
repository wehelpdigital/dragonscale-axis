<?php

namespace Tests\Feature\Sales;

use App\Models\SalesOrder;
use App\Models\SalesSource;
use App\Services\Sales\SalesLedger;
use App\Services\Sales\Sources\AneeSales;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Every business's sales read into the one ledger (sales_orders): what each source
 * maps to, only what changed read again, a source that fails said without stopping
 * the others, and a sale removed in its business marked removed here.
 */
class SalesLedgerTest extends SalesTestCase
{
    private function seedEverySource(): array
    {
        return [
            'lemonjuice' => $this->meetlyPayment(899, 'paid', $this->ago(1), ['paidAt' => $this->ago(1, '10:05:00')]),
            'anee' => $this->aneeOrder(299, 'review', $this->ago(2)),
            'touristguide' => $this->topup(500, 5000, 'pending', $this->ago(0, '08:30:00')),
            'salpakan_web' => $this->gamePayment(289, 'paid', $this->ago(3), ['reviewedAt' => $this->ago(3, '10:30:00')]),
            'salpakan_app' => $this->appOrder(499, 'USD', 'completed', $this->ago(4)),
            'store' => $this->storeOrder('ORD-1001', 1250, 'complete', $this->ago(5), ['paymentMethod' => 'manual_gcash', 'paymentVerifiedAt' => $this->ago(5, '11:00:00')]),
        ];
    }

    public function test_every_business_is_read_into_one_ledger(): void
    {
        $ids = $this->seedEverySource();
        // Not store sales: the games', LemonJuice's and the removed Streamr's own logs in /ecom-orders.
        $this->storeOrder('SAL-9001', 100, 'complete', $this->ago(1));
        $this->storeOrder('MLY-000001', 899, 'complete', $this->ago(1));
        $this->storeOrder('STR-0001', 50, 'complete', $this->ago(1));
        // anee.io's old checkout, in /ecom-orders: anee.io's.
        $this->storeOrder('ANI-0007', 199, 'complete', $this->ago(6), [], 'Course access', 'Ani-Senso');
        // Salpakan's website orders come from games_payments, never twice from games_orders.
        $this->appOrder(499, 'USD', 'completed', $this->ago(1), ['store' => 'web']);

        $result = SalesLedger::sync();
        $this->assertSame(array_keys(SalesLedger::SOURCES), array_keys($result));
        $this->assertTrue(collect($result)->every(fn ($r) => $r['ok']));
        $this->assertSame(7, SalesOrder::count());

        $row = fn (string $source, ?int $id = null) => SalesOrder::where('source', $source)->when($id, fn ($q) => $q->where('sourceId', $id))->firstOrFail();

        $lj = $row('lemonjuice');
        $this->assertSame(['meetly', 'LemonJuice.io', 'LemonJuice', 'paid', 'gcash', 'web', 'MLY-'.str_pad((string) $ids['lemonjuice'], 6, '0', STR_PAD_LEFT)],
            [$lj->businessKey, $lj->company, $lj->product, $lj->status, $lj->method, $lj->channel, $lj->orderNo]);
        $this->assertSame($this->ago(1, '10:05:00'), $lj->paidAt->format('Y-m-d H:i:s'));

        $anee = $row('anee', $ids['anee']);
        $this->assertSame(['anee', 'review', 'review', 'Mario Bautista', 'mario@example.test', 'Pro plan, 1 month'],
            [$anee->businessKey, $anee->status, $anee->sourceStatus, $anee->buyerName, $anee->buyerEmail, $anee->itemTitle]);

        // The site writes UTC: the ledger keeps Philippine time. A top-up comes with its screenshot, so it needs a person.
        $tg = $row('touristguide');
        $this->assertSame(['touristguideph', 'Gold Points', '5,000 Gold Points', 'review', 'GP-'.str_pad((string) $ids['touristguide'], 6, '0', STR_PAD_LEFT), 'Beach Resort Owner'],
            [$tg->businessKey, $tg->product, $tg->itemTitle, $tg->status, $tg->orderNo, $tg->buyerName]);
        $this->assertSame($this->ago(0, '08:30:00'), $tg->orderedAt->format('Y-m-d H:i:s'));

        $web = $row('salpakan_web');
        $this->assertSame(['dragonscalegames', 'Salpakan Generals', 'paid', '500 Gems', 'generalpo'], [$web->businessKey, $web->product, $web->status, $web->itemTitle, $web->buyerName]);

        // A Google Play sale in US dollars: its pesos at the games' rate.
        $app = $row('salpakan_app');
        $this->assertSame(['app_store', 'google_play', 'USD', 'paid'], [$app->channel, $app->method, $app->currency, $app->status]);
        $this->assertEquals(4.99, $app->amount);
        $this->assertEquals(round(4.99 * 58, 2), $app->amountPhp);

        $store = $row('store', $ids['store']);
        $this->assertSame(['store', 'Ani Shop', 'Rice seeds, 1 kg', 'gcash', 'paid', 'Rosa Reyes', 'store'],
            [$store->businessKey, $store->company, $store->itemTitle, $store->method, $store->status, $store->buyerName, $store->channel]);
        $old = SalesOrder::where('orderNo', 'ANI-0007')->firstOrFail();
        $this->assertSame(['anee', 'anee.io', 'anee.io (old checkout)'], [$old->businessKey, $old->company, $old->product]);
        $this->assertSame(0, SalesOrder::where('source', 'store')->whereIn('orderNo', ['SAL-9001', 'MLY-000001', 'STR-0001'])->count());

        // Each source says when it was read and how many rows it has.
        $states = SalesLedger::states();
        $this->assertSame(2, $states['store']['rows']);
        $this->assertNull($states['anee']['error']);
        $this->assertSame(2, SalesLedger::waitingCount());   // the anee.io receipt and the top-up
    }

    public function test_only_what_changed_is_read_again(): void
    {
        $id = $this->aneeOrder(299, 'review', $this->ago(2));
        SalesLedger::sync();

        // Changed without a newer updated_at: not read again (the next read only looks at what changed).
        DB::table('as_orders')->where('id', $id)->update(['itemName' => 'Quietly renamed']);
        $this->travel(6)->minutes();
        SalesLedger::sync();
        $this->assertSame('Pro plan, 1 month', SalesOrder::firstOrFail()->itemTitle);

        // Changed with its time: read again, and so is anything else changed since the last read.
        DB::table('as_orders')->where('id', $id)->update(['status' => 'approved', 'approvedAt' => now()->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s')]);
        $this->travel(6)->minutes();
        $this->assertSame(1, SalesLedger::sync('anee')['anee']['rows']);
        $order = SalesOrder::firstOrFail();
        $this->assertSame(['paid', 'Quietly renamed'], [$order->status, $order->itemTitle]);

        // --full reads every sale again.
        DB::table('as_orders')->where('id', $id)->update(['itemName' => 'Renamed again']);
        $this->artisan('sales:sync', ['--full' => true, '--source' => 'anee'])->assertSuccessful();
        $this->assertSame('Renamed again', SalesOrder::firstOrFail()->itemTitle);
        $this->artisan('sales:sync', ['--source' => 'nothing'])->assertFailed();
    }

    public function test_the_page_reads_again_only_when_the_last_read_is_old(): void
    {
        $this->aneeOrder(299, 'review', $this->ago(2));
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk()->assertSee('AN-261229-');
        $this->assertSame(1, SalesOrder::count());

        $this->aneeOrder(150, 'review', $this->ago(0));
        $this->travel(2)->minutes();
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk();
        $this->assertSame(1, SalesOrder::count());   // read 2 minutes ago: not yet

        $this->travel(4)->minutes();
        $this->actingAs($admin)->get(route('sales-orders.index'))->assertOk();
        $this->assertSame(2, SalesOrder::count());

        // Read again: at once.
        $this->aneeOrder(75, 'review', $this->ago(0));
        $this->actingAs($admin)->post(route('sales-orders.sync'), ['back' => route('sales-orders.index', ['range' => '7'])])
            ->assertRedirect(route('sales-orders.index', ['range' => '7']))->assertSessionHas('success');
        $this->assertSame(3, SalesOrder::count());
        // Never back to another site.
        $this->actingAs($admin)->post(route('sales-orders.sync'), ['back' => 'https://evil.example/sales-orders'])->assertRedirect(route('sales-orders.index'));
    }

    public function test_a_source_that_fails_is_said_and_the_others_are_still_read(): void
    {
        $this->seedEverySource();
        $this->app->bind(AneeSales::class, fn () => new class extends AneeSales {
            public function changed(?Carbon $since): iterable
            {
                throw new \RuntimeException('anee.io\'s table is locked');
            }
        });

        $result = SalesLedger::sync();
        $this->assertFalse($result['anee']['ok']);
        $this->assertSame(5, SalesOrder::count());
        $this->assertSame('anee.io\'s table is locked', SalesSource::where('sourceKey', 'anee')->value('lastError'));

        $this->actingAs($this->admin())->get(route('sales-orders.index'))->assertOk()
            ->assertSee('Could not be read just now')->assertSee('anee.io (anee.io&#039;s table is locked)', false);
    }

    public function test_a_sale_removed_in_its_business_is_marked_removed(): void
    {
        $id = $this->topup(500, 5000, 'pending', $this->ago(0));
        SalesLedger::sync();
        RgDb::table('rg_gp_topups')->where('id', $id)->delete();

        $this->assertNull(SalesLedger::touch('touristguide', $id));
        $this->assertSame('deleted', SalesOrder::firstOrFail()->delete_status);
        $this->assertSame(0, SalesLedger::waitingCount());
        $this->actingAs($this->admin())->get(route('sales-orders.index'))->assertOk()->assertSee('No sales match.');
    }
}
