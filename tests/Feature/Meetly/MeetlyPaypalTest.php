<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * POST /checkouts/{token}/paypal and …/paypal/capture against a faked PayPal
 * (the live account; the Sandbox test: MeetlyPaypalSandboxTest): the order is
 * the payment's amount in pesos, the approve link is
 * only ever paypal.com, a completed capture of the right amount is "paid",
 * PayPal holding the money or a wrong amount is "review".
 */
class MeetlyPaypalTest extends MeetlyTestCase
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

    public function test_paypal_starts_captures_and_pays(): void
    {
        $this->enablePaypal();
        $token = $this->checkoutToken();
        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertJsonPath('data.paypalEnabled', true);

        $start = $this->start($token)->assertOk()
            ->assertJsonPath('approveUrl', 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER1XYZ')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.token', $token);
        $this->assertSame(['data', 'approveUrl'], array_keys($start->json()));

        // What PayPal was asked for: this payment's pesos, the payment as custom_id, one invoice per payment.
        $payment = MeetlyPayment::firstOrFail();
        $create = collect($this->paypalCalls)->first(fn ($c) => $c[0] === 'POST' && $c[1] === '/v2/checkout/orders');
        $unit = $create[2]['purchase_units'][0];
        $this->assertSame(['currency_code' => 'PHP', 'value' => '899.00'], array_intersect_key($unit['amount'], ['currency_code' => 1, 'value' => 1]));
        $this->assertSame('meetly_payments:'.$payment->id, $unit['custom_id']);
        $this->assertSame('MEETLY-'.$token, $unit['invoice_id']);
        $this->assertSame('DIGITAL_GOODS', $unit['items'][0]['category']);
        $this->assertSame('https://meetly.test/billing/paypal/return', $create[2]['payment_source']['paypal']['experience_context']['return_url']);
        $this->assertSame('ORDER1XYZ', $payment->paypalOrderId);

        // Back before approving: nothing is taken.
        $this->capture($token, 'ORDER1XYZ')->assertStatus(409)->assertJsonStructure(['message']);
        $this->assertSame('pending', $payment->fresh()->status);

        $this->approveOnPaypal('ORDER1XYZ');
        $data = $this->capture($token, 'ORDER1XYZ')->assertOk()->json('data');
        $this->assertSame(['paid', 'paypal', 'CAPORDER1XYZ'], [$data['status'], $data['method'], $data['reference']]);
        $payment->refresh();
        $this->assertSame(['CAPORDER1XYZ', 'buyer@example.com (Lia Santos)'], [$payment->paypalCaptureId, $payment->paypalPayer]);

        // Logged as an online payment; Meetly told once, signed.
        $this->assertSame('online_payment', DB::table('ecom_orders')->value('paymentMethod'));
        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        $this->assertSignedForMeetly($events[0][0]);
        $this->assertSame('paid', $events[0][1]['data']['status']);

        // Asked again: the same answer, nothing captured twice.
        $captures = collect($this->paypalCalls)->filter(fn ($c) => str_ends_with($c[1], '/capture'))->count();
        $this->capture($token, 'ORDER1XYZ')->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame($captures, collect($this->paypalCalls)->filter(fn ($c) => str_ends_with($c[1], '/capture'))->count());
        $this->assertCount(1, $this->meetlyEvents('payment.updated'));
        $this->assertSame(1, DB::table('ecom_orders')->count());
    }

    public function test_paypal_off_or_unsafe_is_refused(): void
    {
        $token = $this->checkoutToken();
        $this->start($token)->assertStatus(503)->assertJsonStructure(['message']);

        // An approve link that is not paypal.com is never handed to the buyer.
        $this->enablePaypal();
        $this->paypalApproveBase = 'https://paypal.com.evil.test/checkoutnow?token=';
        $this->start($token)->assertStatus(502)->assertJsonStructure(['message']);
        $this->assertNull(MeetlyPayment::firstOrFail()->paypalOrderId);

        $this->start($token)->assertJsonMissingPath('approveUrl');
        $this->signedJson('POST', '/api/meetly/v1/checkouts/'.$token.'/paypal', ['returnUrl' => 'not a url', 'cancelUrl' => 'https://meetly.test'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['returnUrl']]);
    }

    public function test_the_5_and_20_gb_storage_packs_are_paid_with_gcash_only(): void
    {
        $this->enablePaypal();
        foreach (['5gb', '20gb'] as $pack) {
            $token = $this->checkoutToken(['type' => 'storage', 'pack' => $pack]);
            $data = $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertOk()->json('data');
            $this->assertSame([false, true], [$data['paypalEnabled'], $data['gcashOnly']]);
            $this->start($token)->assertStatus(422)
                ->assertJsonPath('message', 'This storage pack is paid with GCash only: PayPal\'s fee is more than the pack costs.');
        }
        $this->assertSame([], $this->paypalCalls);
        $this->assertSame([null, null], MeetlyPayment::pluck('paypalOrderId')->all());

        // A bigger pack can still be paid with PayPal.
        $token = $this->checkoutToken(['type' => 'storage', 'pack' => '50gb']);
        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertJsonPath('data.paypalEnabled', true)->assertJsonPath('data.gcashOnly', false);
        $this->start($token)->assertOk()->assertJsonPath('approveUrl', 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER1XYZ');
    }

    public function test_an_order_of_another_checkout_is_not_this_ones(): void
    {
        $this->enablePaypal();
        $first = $this->checkoutToken();
        $second = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1]);
        $this->start($first)->assertOk();
        $this->approveOnPaypal('ORDER1XYZ');

        $this->capture($second, 'ORDER1XYZ')->assertStatus(404);
        $this->capture($second, 'NOSUCHORDER')->assertStatus(404);
        $this->capture($second, 'bad id!')->assertStatus(404);
        $this->assertSame(['pending', 'pending'], MeetlyPayment::orderBy('id')->pluck('status')->all());
    }

    public function test_a_wrong_amount_or_a_held_payment_waits_for_a_person(): void
    {
        $this->enablePaypal();

        $token = $this->checkoutToken();
        $this->start($token)->assertOk();
        $this->approveOnPaypal('ORDER1XYZ');
        $this->paypalCapture = ['amount' => ['value' => '100.00']];
        $this->capture($token, 'ORDER1XYZ')->assertOk()->assertJsonPath('data.status', 'review')
            ->assertJsonPath('data.note', 'Thank you! A person is checking your payment.');
        $this->assertStringContainsString('PayPal took PHP 100.00, the checkout asked PHP 899.00', MeetlyPayment::where('token', $token)->value('adminNote'));

        $held = $this->checkoutToken(['type' => 'plan', 'plan' => 'business', 'months' => 12]);
        $this->start($held)->assertOk();
        $this->approveOnPaypal('ORDER2XYZ');
        $this->paypalCapture = ['status' => 'PENDING', 'status_details' => ['reason' => 'PENDING_REVIEW']];
        $this->capture($held, 'ORDER2XYZ')->assertOk()->assertJsonPath('data.status', 'review');
        $this->assertSame('paypal_hold', MeetlyPayment::where('token', $held)->value('aiStatus'));

        $this->assertSame(0, DB::table('ecom_orders')->count());
        $this->assertSame(['review', 'review'], collect($this->meetlyEvents('payment.updated'))->map(fn ($e) => $e[1]['data']['status'])->all());
    }

    public function test_meetly_run_follows_up_an_approved_order_nobody_came_back_from(): void
    {
        $this->enablePaypal();
        $token = $this->checkoutToken();
        $this->start($token)->assertOk();
        $this->approveOnPaypal('ORDER1XYZ');

        Artisan::call('meetly:run');

        $this->assertSame('paid', MeetlyPayment::where('token', $token)->value('status'));
        $this->assertSame('paid', $this->meetlyEvents('payment.updated')[0][1]['data']['status']);
    }
}
