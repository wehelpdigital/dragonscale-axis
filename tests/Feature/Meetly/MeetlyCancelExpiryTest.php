<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use Illuminate\Support\Facades\Artisan;

/**
 * POST /checkouts/{token}/cancel (pending only), the 72-hour expiry (on read
 * and by meetly:run), and GET /clients/{ref}/payments (newest first, at most 50).
 */
class MeetlyCancelExpiryTest extends MeetlyTestCase
{
    private function cancel(string $token): \Illuminate\Testing\TestResponse
    {
        return $this->signedJson('POST', '/api/meetly/v1/checkouts/'.$token.'/cancel', []);
    }

    public function test_a_pending_checkout_can_be_cancelled_once(): void
    {
        $token = $this->checkoutToken();

        $this->cancel($token)->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.token', $token);
        // Again: the same answer.
        $this->cancel($token)->assertOk()->assertJsonPath('data.status', 'cancelled');
        // A cancelled checkout takes no payment.
        $this->payGcash($token)->assertStatus(409)->assertJsonPath('message', 'This checkout was cancelled. Start a new one in LemonJuice.');
        $this->cancel(str_repeat('C', 40))->assertStatus(404);
        // Nothing is sent to Meetly for a cancellation (it asked for it).
        $this->assertSame([], $this->meetlyEvents());
    }

    public function test_only_pending_checkouts_can_be_cancelled(): void
    {
        $token = $this->checkoutToken();
        $this->reading = $this->goodReading(1.0);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'review');

        $this->cancel($token)->assertStatus(409)->assertJsonStructure(['message']);
        $this->assertSame('review', MeetlyPayment::firstOrFail()->status);
    }

    public function test_a_checkout_expires_after_72_hours(): void
    {
        $this->freezeTime();
        $token = $this->checkoutToken();

        $this->travel(71)->hours();
        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertOk()->assertJsonPath('data.status', 'pending');

        $this->travel(2)->hours();
        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertOk()->assertJsonPath('data.status', 'expired');
        $this->payGcash($token)->assertStatus(409)->assertJsonPath('message', 'This checkout has run out. Start a new one in LemonJuice.');
        $this->cancel($token)->assertStatus(409);
        $this->assertSame([], $this->meetlyEvents());
    }

    public function test_meetly_run_expires_what_nobody_paid(): void
    {
        $this->freezeTime();
        $old = $this->checkoutToken();
        $this->travel(48)->hours();
        $fresh = $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 12]);
        $this->travel(25)->hours();

        $this->assertSame(0, Artisan::call('meetly:run'));

        $this->assertSame('expired', MeetlyPayment::where('token', $old)->value('status'));
        $this->assertSame('pending', MeetlyPayment::where('token', $fresh)->value('status'));
    }

    public function test_a_clients_payments_are_listed_newest_first(): void
    {
        $this->freezeTime();
        $first = $this->checkoutToken();
        $this->travel(1)->minutes();
        $second = $this->checkoutToken(['type' => 'plan', 'plan' => 'business', 'months' => 12]);
        $this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1], 'u_other');
        $this->cancel($first)->assertOk();

        $data = $this->signedGet('/api/meetly/v1/clients/u_123/payments')->assertOk()->json('data');
        $this->assertSame([$second, $first], array_column($data, 'token'));
        $this->assertSame(['pending', 'cancelled'], array_column($data, 'status'));
        $this->assertSame(['token', 'ref', 'status', 'item', 'title', 'amount', 'currency', 'refundedAmount', 'method', 'reference', 'note',
            'gcash', 'accounts', 'bankEnabled', 'payAccount', 'paypalEnabled', 'gcashOnly', 'createdAt', 'paidAt', 'reviewedAt', 'expiresAt'], array_keys($data[0]));

        // Unknown ref: an empty list. Past 72 h: shown as expired.
        $this->signedGet('/api/meetly/v1/clients/u_nobody/payments')->assertOk()->assertExactJson(['data' => []]);
        $this->travel(73)->hours();
        $this->signedGet('/api/meetly/v1/clients/u_123/payments')->assertOk()->assertJsonPath('data.0.status', 'expired');
    }

    public function test_the_list_stops_at_50(): void
    {
        $this->checkoutToken();
        $payment = MeetlyPayment::firstOrFail();
        for ($i = 0; $i < 54; $i++) {
            $copy = $payment->replicate();
            $copy->token = str_pad((string) $i, 40, 'x', STR_PAD_LEFT);
            $copy->save();
        }

        $data = $this->signedGet('/api/meetly/v1/clients/u_123/payments')->assertOk()->json('data');
        $this->assertCount(50, $data);
        $this->assertSame(str_pad('53', 40, 'x', STR_PAD_LEFT), $data[0]['token']);
    }
}
