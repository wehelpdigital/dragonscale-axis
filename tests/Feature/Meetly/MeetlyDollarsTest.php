<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Models\SalesOrder;
use App\Services\Meetly\MeetlyClients;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\DB;

/**
 * Buyers outside the Philippines (item.currency USD): the plans, webinar time and storage packs at
 * their US dollar prices from Meetly > Settings, paid with PayPal only (no GCash, no bank). Every
 * money total stays in pesos: a dollar payment counts at its worth in pesos (amountPhp; the test
 * database has no exchange-rate row, so config meetly.usd_php_rate, 58).
 */
class MeetlyDollarsTest extends MeetlyTestCase
{
    private function payWithPaypal(string $token): void
    {
        $this->signedJson('POST', '/api/meetly/v1/checkouts/'.$token.'/paypal', [
            'returnUrl' => 'https://meetly.test/billing/paypal/return', 'cancelUrl' => 'https://meetly.test/billing', 'ip' => '203.0.113.9',
        ])->assertOk();
        $orderId = (string) MeetlyPayment::where('token', $token)->value('paypalOrderId');
        $this->approveOnPaypal($orderId);
        $this->signedJson('POST', '/api/meetly/v1/checkouts/'.$token.'/paypal/capture', ['orderId' => $orderId])
            ->assertOk()->assertJsonPath('data.status', 'paid');
    }

    public function test_a_buyer_abroad_checks_out_in_dollars_with_paypal_only(): void
    {
        $this->enablePaypal();
        $data = $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1, 'currency' => 'USD'])->assertOk()->json('data');

        $this->assertEquals(6.99, $data['amount']);
        $this->assertSame('USD', $data['currency']);
        $this->assertSame('LemonJuice Starter — 1 month', $data['title']);
        $this->assertNull($data['gcash']);
        $this->assertSame(['gcash' => [], 'bank' => []], $data['accounts']);
        $this->assertFalse($data['bankEnabled']);
        $this->assertTrue($data['paypalEnabled']);
        $this->assertEquals(round(6.99 * 58, 2), MeetlyPayment::where('token', $data['token'])->value('amountPhp'));

        foreach ([
            [['type' => 'plan', 'plan' => 'starter', 'months' => 12], 69.99],
            [['type' => 'hours', 'packs' => 2], 9.98],
            [['type' => 'storage', 'pack' => '50gb'], 2.49],
        ] as [$item, $amount]) {
            $this->postCheckout($item + ['currency' => 'USD'])->assertOk()
                ->assertJsonPath('data.currency', 'USD')
                ->assertJsonPath('data.amount', fn ($a) => abs((float) $a - $amount) < 0.001);
        }

        // In pesos nothing changes, and no peso payment has a separate worth in pesos.
        $peso = $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1])->assertOk()->json('data');
        $this->assertEquals([199, 'PHP'], [$peso['amount'], $peso['currency']]);
        $this->assertNotNull($peso['gcash']);
        $this->assertNull(MeetlyPayment::where('token', $peso['token'])->value('amountPhp'));
    }

    public function test_what_is_not_sold_in_dollars_is_refused(): void
    {
        $this->enablePaypal();
        foreach ([
            [['type' => 'plan', 'plan' => 'pro', 'months' => 1], 'item.plan'],
            [['type' => 'storage', 'pack' => '5gb'], 'item.pack'],
            [['type' => 'storage', 'pack' => '20gb'], 'item.pack'],
        ] as [$item, $field]) {
            $this->postCheckout($item + ['currency' => 'USD'])->assertStatus(422)
                ->assertJsonPath('errors', fn ($errors) => str_contains($errors[$field][0] ?? '', 'not sold in US dollars'));
        }
        MeetlySettings::saveHourPack(['priceUsd' => 0]);
        $this->postCheckout(['type' => 'hours', 'packs' => 1, 'currency' => 'USD'])->assertStatus(422);
        $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1, 'currency' => 'EUR'])->assertStatus(422)
            ->assertJsonValidationErrors('item.currency');

        // Dollars are paid with PayPal: while it is off, no dollar checkout is made.
        MeetlySettings::savePay(['paypalEnabled' => false]);
        $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1, 'currency' => 'USD'])->assertStatus(503);
        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_a_dollar_payment_is_charged_in_dollars_and_counted_in_pesos(): void
    {
        $this->enablePaypal();
        $token = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1, 'currency' => 'USD']);

        // No receipt for a dollar payment: PayPal only.
        $this->payGcash($token)->assertStatus(422)->assertJsonPath('message', 'This payment is in US dollars: pay it with PayPal.');

        $this->payWithPaypal($token);
        $create = collect($this->paypalCalls)->first(fn ($c) => $c[0] === 'POST' && $c[1] === '/v2/checkout/orders');
        $this->assertSame(['currency_code' => 'USD', 'value' => '6.99'],
            array_intersect_key($create[2]['purchase_units'][0]['amount'], ['currency_code' => 1, 'value' => 1]));
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $this->assertSame(MeetlyPayment::PAID, $payment->status);

        // A peso payment next to it: every total is in pesos.
        $this->payWithPaypal($this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]));
        $pesos = 199 + round(6.99 * 58, 2);
        $this->assertEqualsWithDelta($pesos, MeetlyClients::lifetimePaid('u_123'), 0.001);
        $this->assertEqualsWithDelta(round(6.99 * 58, 2), (float) DB::table('ecom_orders')->orderBy('id')->value('grandTotal'), 0.001);
        $order = SalesOrder::where('source', 'lemonjuice')->where('sourceId', $payment->id)->firstOrFail();
        $this->assertSame('USD', $order->currency);
        $this->assertEqualsWithDelta(round(6.99 * 58, 2), (float) $order->amountPhp, 0.001);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('meetly-payments.index'))->assertOk()
            ->assertSee('US$6.99')->assertSee('₱199.00')->assertSee('₱'.number_format($pesos, 2));
        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()
            ->assertSee('US$6.99')->assertSee('about ₱'.number_format(round(6.99 * 58, 2), 2));
        $this->actingAs($admin)->get(route('meetly-clients.show', ['ref' => 'u_123']))->assertOk()
            ->assertSee('US$6.99')->assertSee('₱'.number_format($pesos, 2));
    }

    public function test_settings_set_the_dollar_prices(): void
    {
        $site = $this->signedGet('/api/meetly/v1/site')->assertOk()->json('data');
        $this->assertSame(['PHP', 'USD'], $site['currencies']);
        $this->assertEquals([0, 0, 2.49, 4.49, 10.99], array_column($site['storagePacks'], 'priceUsd'));

        $plans = [];
        foreach (MeetlySettings::plans() as $key => $plan) {
            $plans[$key] = array_intersect_key($plan, array_flip(['name', 'price', 'yearlyPrice', 'maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes',
                'storageMb', 'transcriptionMinutes', 'priceUsd', 'yearlyPriceUsd'])) + ['active' => '1'];
        }
        $plans['starter']['priceUsd'] = 7.49;
        $plans['starter']['yearlyPriceUsd'] = 74.99;
        $plans['pro']['priceUsd'] = 17.99;
        $this->actingAs($this->admin())->post(route('meetly-settings.plans'), [
            'plans' => $plans,
            'hourPack' => ['enabled' => '1', 'hours' => 2, 'price' => 150, 'priceUsd' => 5.49, 'validDays' => 365],
            'storage' => ['5gb' => 7, '20gb' => 26, '50gb' => 65, '100gb' => 129, '250gb' => 322],
            'storageUsd' => ['5gb' => 3, '50gb' => 2.99, '250gb' => 11.49],
        ])->assertRedirect(route('meetly-settings.index'))->assertSessionHas('success');

        $site = $this->signedGet('/api/meetly/v1/site')->json('data');
        $this->assertEquals([7.49, 74.99], [$site['plans']['starter']['priceUsd'], $site['plans']['starter']['yearlyPriceUsd']]);
        $this->assertEquals(17.99, $site['plans']['pro']['priceUsd']);
        $this->assertEquals(5.49, $site['hourPack']['priceUsd']);
        // The 5 GB pack is paid with GCash only, so never in dollars.
        $this->assertEquals([0, 0, 2.99, 4.49, 11.49], array_column($site['storagePacks'], 'priceUsd'));

        $this->enablePaypal();
        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 12, 'currency' => 'USD'])->assertOk()
            ->assertJsonPath('data.amount', fn ($a) => abs((float) $a - 17.99 * 12) < 0.001);
    }
}
