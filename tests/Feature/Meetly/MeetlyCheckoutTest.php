<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;

/**
 * POST /checkouts and GET /checkouts/{token}: the amount is computed here from
 * Meetly > Settings (monthly price, yearly price for 12 months, packs × pack
 * price), hour packs only for Pro / Business clients (legacy), and the Payment
 * object has the contract's shape. Credits checkouts: MeetlyCreditsTest.
 */
class MeetlyCheckoutTest extends MeetlyTestCase
{
    private const PAYMENT_KEYS = ['token', 'ref', 'status', 'item', 'title', 'amount', 'currency', 'method', 'reference', 'note',
        'gcash', 'paypalEnabled', 'createdAt', 'paidAt', 'reviewedAt', 'expiresAt'];

    public function test_a_monthly_plan_checkout_is_priced_here(): void
    {
        $this->freezeTime();
        $data = $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 1], 'u_123', ['amount' => 1])->assertOk()->json('data');

        $this->assertSame(self::PAYMENT_KEYS, array_keys($data));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $data['token']);
        $this->assertSame('u_123', $data['ref']);
        $this->assertSame('pending', $data['status']);
        $this->assertSame(['type' => 'plan', 'plan' => 'pro', 'months' => 1], $data['item']);
        $this->assertSame('Meetly Pro — 1 month', $data['title']);
        $this->assertEquals(899, $data['amount']);   // the amount Meetly sent is ignored
        $this->assertSame('PHP', $data['currency']);
        $this->assertNull($data['method']);
        $this->assertNull($data['reference']);
        $this->assertNull($data['note']);
        $this->assertSame(['accountName' => self::GCASH_NAME, 'accountNumber' => self::GCASH_NUMBER, 'qrUrl' => null, 'note' => null], $data['gcash']);
        $this->assertFalse($data['paypalEnabled']);
        $this->assertSame(now('Asia/Manila')->toIso8601String(), $data['createdAt']);
        $this->assertStringEndsWith('+08:00', $data['createdAt']);
        $this->assertSame(now('Asia/Manila')->addHours(72)->toIso8601String(), $data['expiresAt']);
        $this->assertNull($data['paidAt']);
        $this->assertNull($data['reviewedAt']);

        // The client row is made from the checkout when Meetly had not sent it.
        $client = MeetlyClient::where('ref', 'u_123')->firstOrFail();
        $this->assertSame(['Lia Santos', 'lia@example.ph', 'free'], [$client->name, $client->email, $client->plan]);
        $this->assertSame('203.0.113.9', MeetlyPayment::first()->ip);

        foreach ([['starter', 200, 'Meetly Starter — 1 month'], ['business', 2499, 'Meetly Business — 1 month']] as [$plan, $amount, $title]) {
            $this->postCheckout(['type' => 'plan', 'plan' => $plan, 'months' => 1])->assertOk()
                ->assertJsonPath('data.amount', fn ($a) => (float) $a === (float) $amount)->assertJsonPath('data.title', $title);
        }
    }

    public function test_twelve_months_is_the_yearly_price(): void
    {
        foreach ([['starter', 2000], ['pro', 8990], ['business', 24990]] as [$plan, $amount]) {
            $this->postCheckout(['type' => 'plan', 'plan' => $plan, 'months' => 12])->assertOk()
                ->assertJsonPath('data.amount', fn ($a) => (float) $a === (float) $amount)
                ->assertJsonPath('data.item', ['type' => 'plan', 'plan' => $plan, 'months' => 12])
                ->assertJsonPath('data.title', 'Meetly '.ucfirst($plan).' — 1 year');
        }

        // Prices changed in Settings apply to the next checkout; no yearly price: 12 × monthly.
        MeetlySettings::savePlans(['pro' => ['price' => 950, 'yearlyPrice' => 0]]);
        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 1])->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 950.0);
        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 12])->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 11400.0);
    }

    public function test_hour_packs_are_for_pro_and_business_clients(): void
    {
        // Unknown client (Free), Free, Starter: refused.
        $this->postCheckout(['type' => 'hours', 'packs' => 1], 'u_new')->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['item.type']]);
        $this->upsertClient('u_free', 'free')->assertOk();
        $this->postCheckout(['type' => 'hours', 'packs' => 1], 'u_free')->assertStatus(422)
            ->assertJsonPath('message', 'Large-room hour packs are for Pro and Business plans.');
        $this->upsertClient('u_starter', 'starter')->assertOk();
        $this->postCheckout(['type' => 'hours', 'packs' => 1], 'u_starter')->assertStatus(422);
        // A Pro plan that has ended counts as Free.
        $this->upsertClient('u_lapsed', 'pro', ['planEndsAt' => now('Asia/Manila')->subDay()->toIso8601String()])->assertOk();
        $this->postCheckout(['type' => 'hours', 'packs' => 1], 'u_lapsed')->assertStatus(422);
        $this->assertSame(0, MeetlyPayment::count());

        // Pro and Business: packs × ₱399, 50 h each, valid 90 days.
        $this->upsertClient('u_pro', 'pro')->assertOk();
        $data = $this->postCheckout(['type' => 'hours', 'packs' => 2], 'u_pro')->assertOk()->json('data');
        $this->assertEquals(798, $data['amount']);
        $this->assertSame(['type' => 'hours', 'packs' => 2, 'hours' => 100], $data['item']);
        $this->assertSame('Meetly large-room hours — 100 h (2 packs)', $data['title']);
        $this->assertSame(90, (int) MeetlyPayment::where('token', $data['token'])->value('validDays'));

        $this->upsertClient('u_biz', 'business')->assertOk();
        $this->postCheckout(['type' => 'hours', 'packs' => 10], 'u_biz')->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 3990.0);
        $this->postCheckout(['type' => 'hours', 'packs' => 11], 'u_biz')->assertStatus(422)->assertJsonStructure(['errors' => ['item.packs']]);
        $this->postCheckout(['type' => 'hours', 'packs' => 0], 'u_biz')->assertStatus(422);
    }

    public function test_what_cannot_be_bought_is_refused(): void
    {
        $this->postCheckout(['type' => 'plan', 'plan' => 'free', 'months' => 1])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['item.plan']]);
        $this->postCheckout(['type' => 'plan', 'plan' => 'platinum', 'months' => 1])->assertStatus(422);
        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 3])->assertStatus(422)->assertJsonStructure(['errors' => ['item.months']]);
        $gift = $this->postCheckout(['type' => 'gift'])->assertStatus(422)->assertJsonStructure(['errors' => ['item.type']]);
        $this->assertSame('Choose a plan or credits.', $gift->json('errors')['item.type'][0]);
        $this->postCheckout(['type' => 'credits'])->assertStatus(422)->assertJsonStructure(['errors' => ['item.credits']]);
        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 1], 'not a ref')->assertStatus(422)->assertJsonStructure(['errors' => ['ref']]);

        MeetlySettings::savePlans(['business' => ['active' => false], 'starter' => ['price' => 0]]);
        $this->postCheckout(['type' => 'plan', 'plan' => 'business', 'months' => 1])->assertStatus(422)->assertJsonPath('message', 'The Business plan is not on sale just now.');
        $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1])->assertStatus(422)->assertJsonPath('message', 'The Starter plan has no price set.');

        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_a_suspended_client_cannot_check_out(): void
    {
        $this->upsertClient('u_123', 'pro')->assertOk();
        MeetlyClient::where('ref', 'u_123')->update(['status' => 'suspended', 'statusReason' => 'Abuse.']);

        $this->postCheckout()->assertStatus(403)->assertJsonPath('message', 'This account is suspended. Please contact Meetly support.');
        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_a_checkout_is_read_by_its_token(): void
    {
        $token = $this->checkoutToken();

        $this->signedGet('/api/meetly/v1/checkouts/'.$token)->assertOk()
            ->assertJsonPath('data.token', $token)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.title', 'Meetly Pro — 1 month');
        $this->signedGet('/api/meetly/v1/checkouts/'.str_repeat('A', 40))->assertStatus(404)->assertExactJson(['message' => 'That checkout was not found.']);
    }
}
