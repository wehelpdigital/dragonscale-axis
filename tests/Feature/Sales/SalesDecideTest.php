<?php

namespace Tests\Feature\Sales;

use App\Models\GamePayment;
use App\Models\SalesOrder;
use App\Services\Sales\SalesLedger;
use App\Support\RgDb;
use Illuminate\Support\Facades\DB;

/**
 * Approve and reject from Sales & Orders: done by the sale's own business, so what
 * the sale is for is given there (anee.io's plan, TouristGuide.ph's Gold Points, the
 * game's item), then the row is read again. A sale its business decides by itself
 * (an app store, a store order) has no buttons here.
 */
class SalesDecideTest extends SalesTestCase
{
    private function order(string $source, int $sourceId): SalesOrder
    {
        SalesLedger::sync();

        return SalesOrder::where('source', $source)->where('sourceId', $sourceId)->firstOrFail();
    }

    public function test_an_anee_receipt_is_approved_by_anee(): void
    {
        $order = $this->order('anee', $this->aneeOrder(299, 'review', $this->ago(0)));
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $order->id]))->assertOk()
            ->assertSee('Approve')->assertSee('Reject')->assertSee('starts (or lines up) the plan');

        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id, 'note' => 'Checked the bank app.'])
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Approved. The purchase is applied and the buyer was told.')->assertJsonPath('data.status', 'paid');
        $this->assertSame([[$order->sourceId, 'approve', ['admin' => 'Test Admin', 'reason' => 'Checked the bank app.']]], $this->aneeCalls);
        $this->assertSame(['paid', 'approved'], [$order->fresh()->status, $order->fresh()->sourceStatus]);
        $this->assertSame(0, SalesLedger::waitingCount());

        // Paid: nothing more to decide.
        $this->actingAs($admin)->postJson(route('sales-orders.reject'), ['id' => $order->id, 'reason' => 'Changed my mind'])->assertStatus(409);
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $order->id]))->assertOk()->assertDontSee('id="confirmApprove"', false);
    }

    public function test_a_rejection_needs_words_the_buyer_reads(): void
    {
        $order = $this->order('anee', $this->aneeOrder(299, 'review', $this->ago(0)));
        $admin = $this->admin();

        $this->actingAs($admin)->postJson(route('sales-orders.reject'), ['id' => $order->id, 'reason' => ''])->assertStatus(422)
            ->assertJsonPath('message', 'Say why, in words the buyer will read.');
        $this->assertSame([], $this->aneeCalls);

        $this->actingAs($admin)->postJson(route('sales-orders.reject'), ['id' => $order->id, 'reason' => 'The amount is short by ₱50.'])->assertOk();
        $this->assertSame('reject', $this->aneeCalls[0][1]);
        $this->assertSame('rejected', $order->fresh()->status);

        // anee.io refuses: its words are said, nothing changes here.
        $other = $this->order('anee', $this->aneeOrder(150, 'review', $this->ago(0)));
        $this->aneeRefuse = 'Already decided in anee.io.';
        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $other->id])->assertStatus(422)
            ->assertJsonPath('message', 'Already decided in anee.io.');
        $this->assertSame('review', $other->fresh()->status);
    }

    public function test_a_gold_points_top_up_is_approved_once_and_the_points_are_added(): void
    {
        $id = $this->topup(500, 5000, 'pending', $this->ago(0));
        $order = $this->order('touristguide', $id);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $order->id]))->assertOk()
            ->assertSee('adds 5,000 Gold Points')->assertSee('/storage/gp/receipt.jpg', false);

        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id])->assertOk()
            ->assertJsonPath('message', '5,000 Gold Points were added to the owner\'s balance.');
        $this->assertSame('approved', RgDb::table('rg_gp_topups')->where('id', $id)->value('status'));
        $this->assertSame(1, RgDb::table('rg_gp_ledger')->where('ref_id', $id)->where('amount', 5000)->count());
        $this->assertSame('paid', $order->fresh()->status);

        // A second approve (two admins at once): refused, the points added once.
        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id])->assertStatus(409);
        $this->assertSame(1, RgDb::table('rg_gp_ledger')->count());
    }

    public function test_a_gold_points_top_up_is_rejected_with_the_reason(): void
    {
        $id = $this->topup(500, 5000, 'pending', $this->ago(0));
        $order = $this->order('touristguide', $id);

        $this->actingAs($this->admin())->postJson(route('sales-orders.reject'), ['id' => $order->id, 'reason' => 'The screenshot is of another payment.'])->assertOk();
        $row = RgDb::table('rg_gp_topups')->where('id', $id)->first();
        $this->assertSame(['rejected', 'The screenshot is of another payment.'], [$row->status, $row->rejection_reason]);
        $this->assertSame(0, RgDb::table('rg_gp_ledger')->count());
        $this->assertSame('rejected', $order->fresh()->status);
    }

    public function test_a_game_receipt_is_approved_and_the_game_gives_the_item(): void
    {
        $id = $this->gamePayment(289, GamePayment::REVIEW, $this->ago(0), ['proofPath' => 'games/receipt.jpg']);
        $order = $this->order('salpakan_web', $id);
        $this->assertSame('review', $order->status);

        $this->actingAs($this->admin())->postJson(route('sales-orders.approve'), ['id' => $order->id])->assertOk()
            ->assertJsonPath('message', 'Approved: the game gave 500 Gems to the player.');
        $this->assertCount(1, $this->gameCalls);
        $this->assertStringEndsWith('/fulfill', $this->gameCalls[0][0]);
        $this->assertSame(GamePayment::PAID, GamePayment::find($id)->status);
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_a_game_payment_changed_elsewhere_shows_here_at_once(): void
    {
        $id = $this->gamePayment(289, GamePayment::REVIEW, $this->ago(0));
        $order = $this->order('salpakan_web', $id);

        // Rejected in Games > Website > Payments: the model's saved hook reads it again.
        GamePayment::find($id)->update(['status' => GamePayment::REJECTED, 'reviewNote' => 'Wrong amount.']);
        $this->assertSame('rejected', $order->fresh()->status);
    }

    public function test_sales_their_business_decides_by_itself_have_no_buttons(): void
    {
        $app = $this->order('salpakan_app', $this->appOrder(499, 'USD', 'pending', $this->ago(0)));
        $store = $this->order('store', $this->storeOrder('ORD-2001', 500, 'pending', $this->ago(0), ['paymentMethod' => 'manual_gcash',
            'paymentVerificationStatus' => 'pending', 'paymentReferenceNumber' => '1234']));
        $this->assertSame('review', $store->status);
        $admin = $this->admin();

        foreach ([$app, $store] as $order) {
            $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => $order->id])->assertStatus(409);
            $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $order->id]))->assertOk()
                ->assertDontSee('id="confirmApprove"', false)->assertSee('itself');
        }
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => $store->id]))->assertSee(route('ecom-orders'), false);
        $this->actingAs($admin)->postJson(route('sales-orders.approve'), ['id' => 999])->assertNotFound();
        $this->actingAs($admin)->get(route('sales-orders.show', ['id' => 999]))->assertRedirect(route('sales-orders.index'));
        $this->assertSame(0, DB::table('games_orders')->where('orderStatus', 'completed')->count());
    }
}
