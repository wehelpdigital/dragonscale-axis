<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\DB;

/**
 * Meetly v2: credits (1 credit = 1 person for 1 hour in a room of more than
 * 10 people) priced here by tiers, retired Pro / Business by default, the
 * admin's add / remove credits (client.credits), the Settings section, and
 * credits on the client page and the dashboard.
 */
class MeetlyCreditsTest extends MeetlyTestCase
{
    /** config/meetly.php as shipped (the base class switches Pro and Business back on for the older tests). */
    private function shippedConfig(): array
    {
        return require config_path('meetly.php');
    }

    public function test_the_shipped_defaults_retire_pro_and_business_and_sell_credits(): void
    {
        $shipped = $this->shippedConfig();
        $this->assertFalse($shipped['plans']['pro']['active']);
        $this->assertFalse($shipped['plans']['business']['active']);
        $this->assertTrue($shipped['plans']['starter']['active']);
        // The same numbers as Meetly's config/plans.php "credits".
        $this->assertSame(['enabled' => true, 'price' => 10, 'tiers' => [['from' => 200, 'price' => 9], ['from' => 1000, 'price' => 8]],
            'min' => 20, 'max' => 10000, 'validDays' => 365], $shipped['credits']);

        config(['meetly.plans' => $shipped['plans']]);
        $site = $this->signedGet('/api/meetly/v1/site')->assertOk()->json('data');
        $this->assertFalse($site['plans']['pro']['active']);
        $this->assertFalse($site['plans']['business']['active']);
        $this->assertEquals(['enabled' => true, 'price' => 10, 'tiers' => [['from' => 200, 'price' => 9], ['from' => 1000, 'price' => 8]],
            'min' => 20, 'max' => 10000, 'validDays' => 365], $site['credits']);

        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 1])->assertStatus(422)->assertJsonPath('message', 'The Pro plan is not on sale just now.');
        $this->postCheckout(['type' => 'plan', 'plan' => 'business', 'months' => 12])->assertStatus(422);
        $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1])->assertOk();
    }

    public function test_a_credits_checkout_is_priced_here_by_tier(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();

        $data = $this->postCheckout(['type' => 'credits', 'credits' => 120], 'u_123', ['amount' => 1])->assertOk()->json('data');
        $this->assertSame(['type' => 'credits', 'credits' => 120, 'validDays' => 365], $data['item']);
        $this->assertSame('Meetly credits × 120', $data['title']);
        $this->assertEquals(1200, $data['amount']);   // what Meetly sent is ignored
        $this->assertSame('pending', $data['status']);
        $payment = MeetlyPayment::where('token', $data['token'])->firstOrFail();
        $this->assertSame(['credits', 120, 365, null], [$payment->itemType, $payment->credits, $payment->validDays, $payment->plan]);

        // The tier reached prices the whole checkout.
        foreach ([[20, 200], [199, 1990], [200, 1800], [999, 8991], [1000, 8000], [10000, 80000]] as [$credits, $amount]) {
            $this->postCheckout(['type' => 'credits', 'credits' => $credits])->assertOk()
                ->assertJsonPath('data.amount', fn ($a) => (float) $a === (float) $amount);
        }
        $this->assertSame('Meetly credits × 1,000', MeetlyPayment::where('credits', 1000)->value('title'));
    }

    public function test_credits_outside_the_limits_or_off_sale_are_refused(): void
    {
        $this->postCheckout(['type' => 'credits', 'credits' => 19])->assertStatus(422)
            ->assertJsonPath('message', 'Choose 20 to 10,000 credits.')->assertJsonStructure(['errors' => ['item.credits']]);
        $this->postCheckout(['type' => 'credits', 'credits' => 10001])->assertStatus(422)->assertJsonStructure(['errors' => ['item.credits']]);
        $this->postCheckout(['type' => 'credits', 'credits' => 0])->assertStatus(422);
        $this->postCheckout(['type' => 'credits', 'credits' => 'many'])->assertStatus(422);

        MeetlySettings::saveCredits(['enabled' => false]);
        $this->postCheckout(['type' => 'credits', 'credits' => 50])->assertStatus(422)->assertJsonPath('message', 'Credits are not on sale just now.');

        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_the_credits_follow_the_settings(): void
    {
        MeetlySettings::saveCredits(['price' => 12, 'min' => 10, 'max' => 500, 'validDays' => 180,
            'tiers' => [['from' => 300, 'price' => 10], ['from' => 100, 'price' => 11], ['from' => 0, 'price' => 5]]]);

        $credits = $this->signedGet('/api/meetly/v1/site')->json('data.credits');
        $this->assertEquals(['enabled' => true, 'price' => 12, 'tiers' => [['from' => 100, 'price' => 11], ['from' => 300, 'price' => 10]],
            'min' => 10, 'max' => 500, 'validDays' => 180], $credits);

        $this->postCheckout(['type' => 'credits', 'credits' => 10])->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 120.0)
            ->assertJsonPath('data.item.validDays', 180);
        $this->postCheckout(['type' => 'credits', 'credits' => 150])->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 1650.0);
        $this->postCheckout(['type' => 'credits', 'credits' => 501])->assertStatus(422)->assertJsonPath('message', 'Choose 10 to 500 credits.');
    }

    public function test_paid_credits_reach_meetly_and_the_sales_log(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $token = $this->checkoutToken(['type' => 'credits', 'credits' => 120]);
        $this->reading = $this->goodReading(1200.0);

        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        $this->assertSignedForMeetly($events[0][0]);
        $this->assertSame(['type' => 'credits', 'credits' => 120, 'validDays' => 365], $events[0][1]['data']['item']);
        $this->assertSame('paid', $events[0][1]['data']['status']);

        $order = DB::table('ecom_orders')->first();
        $this->assertEquals(1200, $order->grandTotal);
        $this->assertStringContainsString('Meetly credits checkout. Meetly credits × 120', $order->orderNotes);
        $item = DB::table('ecom_order_items')->first();
        $this->assertSame('Meetly credits × 120', $item->productName);
        $this->assertSame('120 credits (valid 365 days)', $item->variantName);
        $this->assertSame('meetly:credits:120', $item->variantSku);

        // The dashboard counts the credits sold this month; the payment page names the item.
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('meetly.dashboard'))->assertOk()
            ->assertSee('Credits sold this month')->assertSee('1 paid · 120 credits');
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()->assertSee('120 credits · 365 days');
    }

    public function test_admins_add_and_take_away_credits(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $admin = $this->admin();
        $page = route('meetly-clients.show', ['ref' => 'u_123']);
        $act = fn (array $data) => $this->actingAs($admin)->post(route('meetly-clients.action'), $data + ['ref' => 'u_123', 'action' => 'credits']);

        $act(['direction' => 'add', 'credits' => 50, 'validDays' => 365, 'reason' => 'Sorry for the dropped webinar.'])
            ->assertRedirect($page)->assertSessionHas('success', 'Credits added. Meetly has it.');
        $act(['direction' => 'remove', 'credits' => 20, 'reason' => 'Added twice by mistake.'])
            ->assertSessionHas('success', 'Credits taken away. Meetly has it.');

        $events = $this->meetlyEvents('client.credits');
        $this->assertCount(2, $events);
        $this->assertSignedForMeetly($events[0][0]);
        $this->assertSame(['ref' => 'u_123', 'credits' => 50, 'validDays' => 365, 'reason' => 'Sorry for the dropped webinar.'], $events[0][1]['data']);
        $this->assertSame(['ref' => 'u_123', 'credits' => -20, 'validDays' => 365, 'reason' => 'Added twice by mistake.'], $events[1][1]['data']);

        // A reason, a whole number of credits, and days when adding.
        $act(['direction' => 'add', 'credits' => 5, 'validDays' => 30])->assertSessionHas('error', 'Say why (Meetly keeps the reason).');
        $act(['direction' => 'add', 'credits' => 0, 'validDays' => 30, 'reason' => 'x'])->assertSessionHas('error', 'Add or take away at least 1 credit.');
        $act(['direction' => 'add', 'credits' => 5, 'reason' => 'x'])->assertSessionHas('error', 'Say how many days the credits are valid.');
        $act(['direction' => 'sideways', 'credits' => 5, 'reason' => 'x'])->assertSessionHas('error');
        $this->assertCount(2, $this->meetlyEvents('client.credits'));

        // The client page: the form and the events, and the live balance from Meetly.
        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('Add or remove credits')->assertSee('+50 credits for 365 days')->assertSee('−20 credits')
            ->assertSee('Credits changed')->assertDontSee('Grant large-room hours');
        $live = $this->actingAs($admin)->getJson(route('meetly-clients.live', ['ref' => 'u_123']))->assertOk()->json('data.credits');
        $this->assertSame(42.5, $live['left']);
        $this->assertSame(7.5, $live['usedThisCycle']);
        $this->assertSame(['credits' => 50, 'left' => 42.5, 'source' => 'Bought', 'note' => 'Meetly credits × 50'],
            array_intersect_key($live['lots'][0], ['credits' => 1, 'left' => 1, 'source' => 1, 'note' => 1]));
    }

    public function test_settings_save_the_credits(): void
    {
        $admin = $this->admin();
        $plans = [];
        foreach (MeetlySettings::plans() as $key => $plan) {
            $plans[$key] = array_intersect_key($plan, array_flip(['name', 'price', 'yearlyPrice', 'maxParticipants', 'maxMeetingMinutes', 'largeRoomMinutes',
                'storageMb', 'transcriptionMinutes'])) + ['active' => '1'];
        }
        $credits = ['enabled' => '1', 'price' => '11', 'min' => '30', 'max' => '5000', 'validDays' => '200',
            'tiers' => [['from' => '500', 'price' => '9.5'], ['from' => '', 'price' => ''], ['from' => '2000', 'price' => '8.5']]];

        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()
            ->assertSee('Credits on sale')->assertSee('Price tiers')->assertDontSee('Large-room hour pack');

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'credits' => $credits])
            ->assertRedirect(route('meetly-settings.index'))->assertSessionHas('success');
        $this->assertEquals(['enabled' => true, 'price' => 11, 'tiers' => [['from' => 500, 'price' => 9.5], ['from' => 2000, 'price' => 8.5]],
            'min' => 30, 'max' => 5000, 'validDays' => 200], $this->signedGet('/api/meetly/v1/site')->json('data.credits'));

        // Switched off: the hidden 0 is sent.
        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'credits' => ['enabled' => '0'] + $credits])->assertSessionHas('success');
        $this->assertFalse(MeetlySettings::credits()['enabled']);

        // Refused: the most below the least, two tiers from the same number, a tier without a price.
        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'credits' => ['max' => '10'] + $credits])
            ->assertSessionHas('error', 'The most credits per checkout must be at least the least.');
        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans,
            'credits' => ['tiers' => [['from' => '500', 'price' => '9'], ['from' => '500', 'price' => '8']]] + $credits])->assertSessionHas('error');
        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans,
            'credits' => ['tiers' => [['from' => '500', 'price' => '']]] + $credits])->assertSessionHas('error', 'A price tier needs both “from” and a price.');
        $this->assertSame(5000, MeetlySettings::credits()['max']);
    }
}
