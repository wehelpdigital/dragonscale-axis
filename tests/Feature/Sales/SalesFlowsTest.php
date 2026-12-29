<?php

namespace Tests\Feature\Sales;

use App\Models\MailFlow;
use App\Models\MailFlowRun;
use App\Models\MeetlyPayment;
use App\Models\SalesOrder;
use App\Services\MailFlows\MailFlowEngine;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\Sales\SalesFlows;
use App\Services\Sales\SalesLedger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales & Orders > Email flows (2026-12-29): each company's ready-made flows are made once,
 * switched off; an unpaid checkout gets its reminders and they stop when it is paid; ignored
 * and test sales never get them; the other triggers take the receipts, the rejections (with
 * the reason) and the paid sales.
 */
class SalesFlowsTest extends SalesTestCase
{
    private function lemon(string $status, string $at, array $over = []): SalesOrder
    {
        $id = $this->meetlyPayment(499, $status, $at, $over);
        SalesLedger::sync(null, true);

        return SalesOrder::where('source', 'lemonjuice')->where('sourceId', $id)->firstOrFail();
    }

    /** The company's ready-made flow for a trigger, switched on now. */
    private function switchOn(string $audience, string $trigger): MailFlow
    {
        SalesFlows::prefill($audience);
        $flow = MailFlow::where('audience', $audience)->where('trigger', $trigger)->firstOrFail();
        $flow->update(['isOn' => true, 'startedAt' => now()]);

        return $flow;
    }

    public function test_every_company_gets_its_ready_made_flows_once_switched_off_and_valid(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('sales-flows'))->assertRedirect(route('sales-email-lemonjuice-flows'));

        foreach (array_keys(SalesFlows::COMPANIES) as $audience) {
            $flows = MailFlow::where('audience', $audience)->get();
            $triggers = $flows->pluck('trigger')->sort()->values()->all();
            $this->assertSame($audience === 'sales_touristguide' ? ['paid', 'rejected', 'review'] : ['abandoned', 'paid', 'rejected', 'review'], $triggers, $audience);
            $this->assertFalse($flows->contains('isOn', true), $audience.' flows must start switched off');
            foreach ($flows as $flow) {
                $g = MailFlowGraph::from($flow->graph)->validate(['audience' => $audience]);
                $this->assertSame([], $g->errors(), $audience.' / '.$flow->name);
            }
            $this->assertTrue(MailFlows::settings($audience)['prefilled']);
        }

        // never made twice, and a deleted one does not come back
        MailFlow::where('audience', 'sales_anee')->where('trigger', 'paid')->update(['delete_status' => 'deleted']);
        $this->actingAs($admin)->get(route('sales-flows', ['company' => 'anee']))->assertRedirect(route('sales-email-anee-flows'));
        $this->assertSame(19, MailFlow::where('audience', 'like', 'sales_%')->count());
        $this->assertSame(3, MailFlow::active()->where('audience', 'sales_anee')->count());

        // the pages
        $this->actingAs($admin)->get(route('sales-email-lemonjuice-flows'))->assertOk()
            ->assertSee('Email flows', false)->assertSee('TouristGuide.ph', false)->assertSee('Where buyers pay (link)', false);
        $this->actingAs($admin)->get(route('sales-email-anee-flows'))->assertOk()->assertSee('anee.io already emails the buyer', false);
        $flow = MailFlow::where('audience', 'sales_lemonjuice')->where('trigger', 'abandoned')->firstOrFail();
        $this->actingAs($admin)->get(route('sales-email-lemonjuice-flow', ['id' => $flow->id]))->assertOk();
        $this->actingAs($admin)->getJson(route('sales-email-lemonjuice-flow-get', ['id' => $flow->id]))->assertOk()
            ->assertJsonPath('data.context.sales', true)->assertJsonPath('data.errors', []);
        $this->actingAs($admin)->getJson(route('sales-email-lemonjuice-flows-data'))->assertOk()->assertJsonCount(4, 'data.flows');
    }

    public function test_an_unpaid_checkout_gets_its_reminders_and_they_stop_when_it_is_paid(): void
    {
        config()->set('meetly.app_url', 'https://app.lemonjuice.test');
        $this->fakeResend('sales_lemonjuice');
        $flow = $this->switchOn('sales_lemonjuice', 'abandoned');

        $sale = $this->lemon(MeetlyPayment::PENDING, now()->subHours(3)->format('Y-m-d H:i:s'), ['token' => str_repeat('a', 40)]);
        $this->lemon(MeetlyPayment::PENDING, now()->subHour()->format('Y-m-d H:i:s'), ['email' => 'fresh@example.test']);          // not 2 hours yet
        $this->lemon(MeetlyPayment::PENDING, now()->subHours(5)->format('Y-m-d H:i:s'), ['email' => 'tester@example.test', 'isTest' => true]);
        $ignored = $this->lemon(MeetlyPayment::PENDING, now()->subHours(5)->format('Y-m-d H:i:s'), ['email' => 'ignored@example.test']);
        SalesLedger::ignore([$ignored->id], $this->admin(), 'test');
        // a buyer with two checkouts gets reminded of the newest only; one who paid another order gets none
        $this->lemon(MeetlyPayment::PENDING, now()->subHours(6)->format('Y-m-d H:i:s'), ['email' => 'twice@example.test']);
        $newest = $this->lemon(MeetlyPayment::PENDING, now()->subHours(4)->format('Y-m-d H:i:s'), ['email' => 'twice@example.test']);
        $this->lemon(MeetlyPayment::PENDING, now()->subHours(8)->format('Y-m-d H:i:s'), ['email' => 'bought@example.test']);
        $this->lemon(MeetlyPayment::PAID, now()->subHours(7)->format('Y-m-d H:i:s'), ['email' => 'bought@example.test', 'paidAt' => now()->subHours(7)->format('Y-m-d H:i:s')]);
        // from before the flow was switched on, less its one day: never
        $this->lemon(MeetlyPayment::PENDING, now()->subDays(3)->format('Y-m-d H:i:s'), ['email' => 'old@example.test']);

        (new MailFlowEngine())->run();

        $runs = MailFlowRun::where('flowId', $flow->id)->get();
        $this->assertEqualsCanonicalizing(['sale:'.$sale->id, 'sale:'.$newest->id], $runs->pluck('cycleKey')->all());
        $this->assertCount(2, $this->resendCalls);
        $mail = collect($this->resendCalls)->firstWhere('to', ['lia@example.test']);
        $this->assertSame('Your order is waiting, Lia', $mail['subject']);
        $this->assertStringContainsString('Pro · 1 month', $mail['html']);
        $this->assertStringContainsString('₱499.00', $mail['html']);
        $this->assertStringContainsString(urlencode('https://app.lemonjuice.test/pay/'.str_repeat('a', 40)), $mail['html']);
        $this->assertStringContainsString('Finish my order', $mail['html']);

        // the next day: not paid, so the second reminder goes
        $this->travel(1)->days();
        $this->travel(5)->minutes();
        (new MailFlowEngine())->run();
        $sent = fn () => array_map(fn ($c) => $c['to'][0].' | '.$c['subject'], $this->resendCalls);
        // and the checkout that was too new yesterday gets its first one now
        $this->assertSame([
            'lia@example.test | Your order is waiting, Lia',
            'twice@example.test | Your order is waiting, Lia',
            'lia@example.test | Still want Pro · 1 month?',
            'twice@example.test | Still want Pro · 1 month?',
            'fresh@example.test | Your order is waiting, Lia',
        ], $sent());

        // it is paid: the run ends by itself and nothing more goes
        DB::table('meetly_payments')->where('id', $sale->sourceId)->update(['status' => MeetlyPayment::PAID, 'paidAt' => now()->format('Y-m-d H:i:s'), 'updated_at' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync();
        $this->travel(2)->days();
        $this->travel(5)->minutes();
        (new MailFlowEngine())->run();
        $run = MailFlowRun::where('cycleKey', 'sale:'.$sale->id)->firstOrFail();
        $this->assertSame('done', $run->status);
        $this->assertSame('Paid', $run->outcome);
        $this->assertEqualsCanonicalizing([
            'twice@example.test | Last reminder about your order '.$newest->orderNo,
            'fresh@example.test | Still want Pro · 1 month?',
        ], array_slice($sent(), 5), 'the buyer who paid gets nothing more');
    }

    public function test_ignoring_a_sale_ends_its_reminders(): void
    {
        $this->fakeResend('sales_lemonjuice');
        $this->switchOn('sales_lemonjuice', 'abandoned');
        $sale = $this->lemon(MeetlyPayment::PENDING, now()->subHours(3)->format('Y-m-d H:i:s'));
        (new MailFlowEngine())->run();
        $this->assertCount(1, $this->resendCalls);

        SalesLedger::ignore([$sale->id], $this->admin(), 'Paid by hand');
        $this->travel(1)->days();
        $this->travel(5)->minutes();
        (new MailFlowEngine())->run();
        $this->assertCount(1, $this->resendCalls);
        $run = MailFlowRun::firstOrFail();
        $this->assertSame('done', $run->status);
        $this->assertSame('The sale was ignored in Sales & Orders', $run->outcome);
    }

    public function test_receipts_rejections_and_paid_sales_get_their_emails(): void
    {
        $this->fakeResend('sales_touristguide', 'sales_lemonjuice');
        $this->switchOn('sales_touristguide', 'rejected');
        $this->switchOn('sales_touristguide', 'review');
        $this->switchOn('sales_lemonjuice', 'paid');

        $this->travel(1)->minutes();
        \App\Support\RgDb::table('rg_owners')->insert(['id' => 5, 'name' => 'Ben Ramos', 'email' => 'ben@example.test']);
        $this->topup(1000, 1000, 'rejected', now()->format('Y-m-d H:i:s'), ['owner_id' => 5, 'rejection_reason' => 'The receipt shows ₱100, not ₱1,000.']);
        $this->topup(500, 500, 'pending', now()->format('Y-m-d H:i:s'), ['owner_id' => 5]);
        $this->lemon(MeetlyPayment::PAID, now()->format('Y-m-d H:i:s'), ['paidAt' => now()->format('Y-m-d H:i:s')]);
        SalesLedger::sync(null, true);

        (new MailFlowEngine())->run();

        $subjects = array_column($this->resendCalls, 'subject');
        $this->assertContains('We got your payment receipt, Ben', $subjects);
        $this->assertContains('Thank you, Lia! Your payment is in', $subjects);
        $rejected = collect($this->resendCalls)->first(fn ($m) => str_starts_with($m['subject'], 'We could not accept your payment for GP-'));
        $this->assertNotNull($rejected);
        $this->assertStringContainsString('The receipt shows ₱100, not ₱1,000.', html_entity_decode($rejected['html']));
        $this->assertStringContainsString(urlencode('/dashboard/gold-points/topup'), $rejected['html']);
        $this->assertCount(3, $this->resendCalls);
    }
}
