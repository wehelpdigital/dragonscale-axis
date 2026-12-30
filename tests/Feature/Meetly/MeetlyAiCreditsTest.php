<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\DB;

/**
 * AI credits (the "ai" item, 2026-12-30): packs of credits for Meetly's AI
 * features, priced here, sent to Meetly once paid, logged into the store's
 * orders, and set in Meetly > Settings.
 */
class MeetlyAiCreditsTest extends MeetlyTestCase
{
    public function test_ai_credits_are_priced_here(): void
    {
        $data = $this->postCheckout(['type' => 'ai', 'packs' => 2], 'u_123', ['amount' => 1])->assertOk()->json('data');

        $this->assertSame(['type' => 'ai', 'packs' => 2, 'credits' => 200, 'validDays' => 365], $data['item']);
        $this->assertSame('LemonJuice AI credits — 200 AI credits', $data['title']);
        $this->assertEquals(198, $data['amount']);   // what Meetly sent is ignored
    }

    public function test_ai_credits_in_us_dollars_go_by_paypal(): void
    {
        $this->enablePaypal();

        $this->postCheckout(['type' => 'ai', 'packs' => 3, 'currency' => 'USD'])->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.amount', fn ($a) => abs((float) $a - 5.97) < 0.001);

        MeetlySettings::saveAiPack(['priceUsd' => 0]);
        $this->postCheckout(['type' => 'ai', 'packs' => 1, 'currency' => 'USD'])->assertStatus(422)
            ->assertJsonPath('message', 'AI credits are not sold in US dollars just now.');
    }

    public function test_ai_credits_outside_the_limits_or_off_sale_are_refused(): void
    {
        $this->postCheckout(['type' => 'ai', 'packs' => 21])->assertStatus(422)->assertJsonStructure(['errors' => ['item.packs']]);
        $this->postCheckout(['type' => 'ai', 'packs' => 0])->assertStatus(422);
        $this->postCheckout(['type' => 'ai'])->assertStatus(422)->assertJsonValidationErrors('item.packs');

        MeetlySettings::saveAiPack(['enabled' => false]);
        $this->postCheckout(['type' => 'ai', 'packs' => 1])->assertStatus(422)->assertJsonPath('message', 'AI credits are not on sale just now.');

        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_paid_ai_credits_reach_meetly_the_sales_log_and_the_pages(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $token = $this->checkoutToken(['type' => 'ai', 'packs' => 1]);
        $this->reading = $this->goodReading(99.0);

        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        $this->assertSame(['type' => 'ai', 'packs' => 1, 'credits' => 100, 'validDays' => 365], $events[0][1]['data']['item']);

        $item = DB::table('ecom_order_items')->first();
        $this->assertSame(['100 AI credits (valid 365 days)', 'meetly:ai:100'], [$item->variantName, $item->variantSku]);

        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $this->actingAs($this->admin())->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()->assertSee('100 AI credits · 365 days');
    }

    public function test_the_site_sends_the_ai_pack(): void
    {
        $this->assertEquals(['enabled' => true, 'credits' => 100, 'price' => 99, 'priceUsd' => 1.99, 'validDays' => 365, 'maxPacks' => 20],
            $this->signedGet('/api/meetly/v1/site')->assertOk()->json('data.aiPack'));
    }

    public function test_settings_show_and_save_the_ai_pack(): void
    {
        $admin = $this->admin();
        $plans = [];
        foreach (MeetlySettings::plans() as $key => $plan) {
            $plans[$key] = array_intersect_key($plan, array_flip(['name', 'price', 'yearlyPrice', ...MeetlySettings::PLAN_INTS])) + ['active' => '1'];
        }

        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()->assertSee('AI credits on sale')->assertSee('AI credits per pack');

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans,
            'aiPack' => ['enabled' => '1', 'credits' => '250', 'price' => '199', 'priceUsd' => '3.99', 'validDays' => '180']])->assertSessionHas('success');
        $this->assertSame(['enabled' => true, 'credits' => 250, 'price' => 199.0, 'priceUsd' => 3.99, 'validDays' => 180, 'maxPacks' => 20], MeetlySettings::aiPack());

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans,
            'aiPack' => ['enabled' => '1', 'credits' => '0', 'price' => '199', 'validDays' => '180']])->assertSessionHas('error');
        $this->assertSame(250, MeetlySettings::aiPack()['credits']);
    }
}
