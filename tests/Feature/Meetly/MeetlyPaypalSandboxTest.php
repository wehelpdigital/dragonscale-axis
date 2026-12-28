<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlyClients;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * LemonJuice > Settings' "Test with PayPal's Sandbox" switch (2026-12-29): on, PayPal
 * checkouts go to the MEETLY_PAYPAL_*_SANDBOX app (never the live account, PayPal
 * stays off without it); a payment the Sandbox took is a test: it gives what was
 * bought, is marked Test, is never an /ecom-orders sale and is in no money total;
 * an order is always looked up and captured on the account it was made on, so
 * flipping the switch never strands one.
 */
class MeetlyPaypalSandboxTest extends MeetlyTestCase
{
    private function start(string $token): \Illuminate\Testing\TestResponse
    {
        return $this->signedJson('POST', '/api/meetly/v1/checkouts/'.$token.'/paypal', [
            'returnUrl' => 'https://meetly.test/billing/paypal/return', 'cancelUrl' => 'https://meetly.test/billing', 'ip' => '203.0.113.9',
        ]);
    }

    private function capture(string $token, string $orderId): \Illuminate\Testing\TestResponse
    {
        return $this->signedJson('POST', '/api/meetly/v1/checkouts/'.$token.'/paypal/capture', ['orderId' => $orderId]);
    }

    /** The PayPal APIs the calls about an order went to. */
    private function apisFor(string $orderId): array
    {
        return collect($this->paypalCalls)->filter(fn ($c) => str_contains($c[1], '/orders/'.$orderId))->pluck(3)->unique()->values()->all();
    }

    private function sandbox(bool $on): void
    {
        MeetlySettings::savePay(['paypalSandbox' => $on]);
    }

    public function test_the_sandbox_switch_takes_fake_money_on_the_sandbox_app(): void
    {
        $this->sandboxPair();
        $this->enablePaypal();
        $this->assertSame(['live', 'env'], [MeetlySettings::paypalAccount()['mode'], MeetlySettings::paypalAccount()['source']]);

        $this->sandbox(true);
        $this->assertSame([self::SANDBOX_CLIENT, 'sandbox', 'env-sandbox'], array_values(array_intersect_key(MeetlySettings::paypalAccount(), ['clientId' => 1, 'mode' => 1, 'source' => 1])));
        $this->assertTrue(MeetlySettings::paypalReady());
        $this->assertSame(['enabled' => true, 'mode' => 'sandbox'], $this->signedGet('/api/meetly/v1/site')->json('data.paypal'));

        $token = $this->checkoutToken();
        $this->start($token)->assertOk();
        $payment = MeetlyPayment::firstOrFail();
        $this->assertSame(['ORDER1XYZ', 'sandbox'], [$payment->paypalOrderId, $payment->paypalMode]);
        $this->assertSame(['sandbox'], collect($this->paypalCalls)->pluck(3)->unique()->values()->all());   // the live API was never asked

        $this->approveOnPaypal('ORDER1XYZ');
        $this->capture($token, 'ORDER1XYZ')->assertOk()->assertJsonPath('data.status', 'paid');
        $payment->refresh();
        $this->assertTrue($payment->isTest);
        $this->assertStringContainsString('Test: PayPal\'s Sandbox, fake money.', (string) $payment->adminNote);

        // What was bought is given (Meetly is told), but it is no sale and counts nowhere.
        $this->assertSame('paid', $this->meetlyEvents('payment.updated')[0][1]['data']['status']);
        $this->assertSame(0, DB::table('ecom_orders')->count());
        $this->assertNull($payment->ecomOrderId);
        $this->assertSame(0.0, MeetlyClients::lifetimePaid('u_123'));

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('meetly-payments.index'))->assertOk()
            ->assertSee('PayPal is in test mode')->assertSee('>Test</span>', false)->assertSee('₱0.00');
        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()
            ->assertSee('PayPal&#039;s Sandbox (test, fake money)', false);
        $this->actingAs($admin)->get(route('settings-payments.index'))->assertOk()
            ->assertSee('ready · Sandbox test')->assertSee('MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX (PayPal\'s Sandbox)', false)
            ->assertSee('real buyers cannot pay with PayPal until you switch the test off');
        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()->assertSee('PayPal: Sandbox test');

        $overview = $this->signedGet('/api/meetly/v1/admin/overview')->assertOk()->json('data');
        $this->assertEquals(['count' => 0, 'amount' => 0], $overview['paidThisMonth']);
        $item = $this->signedGet('/api/meetly/v1/admin/payments')->assertOk()->json('data.items.0');
        $this->assertTrue($item['test']);
    }

    public function test_the_switch_without_a_sandbox_app_keeps_paypal_off(): void
    {
        $this->enablePaypal();
        $this->sandbox(true);

        $this->assertFalse(MeetlySettings::paypalReady());
        $this->assertSame(['', 'sandbox', 'none'], array_values(array_intersect_key(MeetlySettings::paypalAccount(), ['clientId' => 1, 'mode' => 1, 'source' => 1])));
        $token = $this->checkoutToken();
        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertJsonPath('data.paypalEnabled', false);
        $this->start($token)->assertStatus(503);
        $this->assertSame([], $this->paypalCalls);   // never the live account instead

        $this->actingAs($this->admin())->get(route('settings-payments.index'))->assertOk()
            ->assertSee('No Sandbox account:')->assertSee('The test never uses the live account.');
    }

    public function test_settings_save_the_switch_and_say_what_it_does(): void
    {
        $this->sandboxPair();
        $admin = $this->admin();
        $form = ['aiCheck' => '1', 'reviewHours' => 12, 'paypalEnabled' => '1'];

        $this->actingAs($admin)->post(route('settings-payments.save'), $form + ['paypalSandbox' => '1'])
            ->assertRedirect(route('settings-payments.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'fake money from PayPal\'s Sandbox only'));
        $this->assertTrue(MeetlySettings::pay()['paypalSandbox']);

        $this->actingAs($admin)->post(route('settings-payments.save'), $form)->assertSessionHas('success', 'Payment settings saved.');
        $this->assertFalse(MeetlySettings::pay()['paypalSandbox']);
        $this->assertSame('live', MeetlySettings::paypalAccount()['mode']);

        config(['meetly.paypal.sandbox_client_id' => null]);
        $this->actingAs($admin)->post(route('settings-payments.save'), $form + ['paypalSandbox' => '1'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'the Sandbox test is on, but MEETLY_PAYPAL_CLIENT_ID_SANDBOX'));
    }

    public function test_an_order_is_finished_on_the_account_it_was_made_on(): void
    {
        $this->sandboxPair();
        $this->enablePaypal();

        // Made in the Sandbox, the switch then turned off: still captured in the Sandbox, still a test.
        $this->sandbox(true);
        $test = $this->checkoutToken();
        $this->start($test)->assertOk();
        $this->sandbox(false);
        $this->approveOnPaypal('ORDER1XYZ');
        $this->capture($test, 'ORDER1XYZ')->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(['sandbox'], $this->apisFor('ORDER1XYZ'));
        $this->assertTrue(MeetlyPayment::where('token', $test)->value('isTest'));

        // Made live, the switch then turned on: meetly:run follows it up live, a real sale.
        $real = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->start($real)->assertOk();
        $this->assertSame('live', MeetlyPayment::where('token', $real)->value('paypalMode'));
        $this->sandbox(true);
        $this->approveOnPaypal('ORDER2XYZ');
        Artisan::call('meetly:run');
        $paid = MeetlyPayment::where('token', $real)->firstOrFail();
        $this->assertSame(['paid', false], [$paid->status, $paid->isTest]);
        $this->assertSame(['live'], $this->apisFor('ORDER2XYZ'));
        $this->assertSame(1, DB::table('ecom_orders')->count());
        $this->assertEqualsWithDelta((float) $paid->amount, MeetlyClients::lifetimePaid('u_123'), 0.001);
    }

    public function test_a_payment_made_before_the_switch_existed_uses_the_account_in_use_now(): void
    {
        $this->enablePaypal();
        $token = $this->checkoutToken();
        $this->start($token)->assertOk();
        MeetlyPayment::where('token', $token)->update(['paypalMode' => null]);

        $this->approveOnPaypal('ORDER1XYZ');
        $this->capture($token, 'ORDER1XYZ')->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(['live'], $this->apisFor('ORDER1XYZ'));
        $this->assertFalse(MeetlyPayment::where('token', $token)->value('isTest'));
    }
}
