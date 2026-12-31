<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\DB;

/**
 * Team accounts (the "team" item, 2026-12-31): an upgrade bought for 1 or 12
 * months at a monthly price set here (PHP 349 or US$6), sent to Meetly once
 * paid with how many members an account may have, logged into the store's
 * orders, and set in Meetly > Settings.
 */
class MeetlyTeamAccountsTest extends MeetlyTestCase
{
    public function test_team_accounts_are_priced_here(): void
    {
        $data = $this->postCheckout(['type' => 'team', 'months' => 1], 'u_123', ['amount' => 1])->assertOk()->json('data');

        $this->assertSame(['type' => 'team', 'months' => 1, 'seats' => 10], $data['item']);
        $this->assertSame('LemonJuice team accounts — 1 month', $data['title']);
        $this->assertEquals(349, $data['amount']);   // what Meetly sent is ignored

        $this->assertEquals(4188, $this->postCheckout(['type' => 'team', 'months' => 12])->assertOk()->json('data.amount'));
    }

    public function test_team_accounts_in_us_dollars_go_by_paypal(): void
    {
        $this->enablePaypal();

        $this->postCheckout(['type' => 'team', 'months' => 1, 'currency' => 'USD'])->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.amount', fn ($a) => abs((float) $a - 6) < 0.001);

        MeetlySettings::saveTeamPack(['priceUsd' => 0]);
        $this->postCheckout(['type' => 'team', 'months' => 1, 'currency' => 'USD'])->assertStatus(422)
            ->assertJsonPath('message', 'Team accounts are not sold in US dollars just now.');
    }

    public function test_other_lengths_or_off_sale_are_refused(): void
    {
        $this->postCheckout(['type' => 'team', 'months' => 3])->assertStatus(422)->assertJsonValidationErrors('item.months');
        $this->postCheckout(['type' => 'team'])->assertStatus(422)->assertJsonValidationErrors('item.months');

        MeetlySettings::saveTeamPack(['enabled' => false]);
        $this->postCheckout(['type' => 'team', 'months' => 1])->assertStatus(422)->assertJsonPath('message', 'Team accounts are not on sale just now.');

        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_paid_team_accounts_reach_meetly_the_sales_log_and_the_pages(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $token = $this->checkoutToken(['type' => 'team', 'months' => 1]);
        $this->reading = $this->goodReading(349.0);

        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        $this->assertSame(['type' => 'team', 'months' => 1, 'seats' => 10], $events[0][1]['data']['item']);

        $item = DB::table('ecom_order_items')->first();
        $this->assertSame(['Team accounts · 1 month', 'meetly:team:1'], [$item->variantName, $item->variantSku]);

        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $this->actingAs($this->admin())->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()->assertSee('Team accounts · 1 month');
    }

    public function test_the_site_sends_the_team_pack(): void
    {
        $this->assertEquals(['enabled' => true, 'price' => 349, 'priceUsd' => 6, 'seats' => 10],
            $this->signedGet('/api/meetly/v1/site')->assertOk()->json('data.teamPack'));
    }

    public function test_settings_show_and_save_the_team_pack(): void
    {
        $admin = $this->admin();
        $plans = [];
        foreach (MeetlySettings::plans() as $key => $plan) {
            $plans[$key] = array_intersect_key($plan, array_flip(['name', 'price', 'yearlyPrice', ...MeetlySettings::PLAN_INTS])) + ['active' => '1'];
        }

        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()->assertSee('Team accounts on sale')->assertSee('Members per account');

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans,
            'teamPack' => ['enabled' => '1', 'price' => '399', 'priceUsd' => '7.5', 'seats' => '25']])->assertSessionHas('success');
        $this->assertSame(['enabled' => true, 'price' => 399.0, 'priceUsd' => 7.5, 'seats' => 25], MeetlySettings::teamPack());

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans,
            'teamPack' => ['enabled' => '1', 'price' => '399', 'seats' => '0']])->assertSessionHas('error');
        $this->assertSame(25, MeetlySettings::teamPack()['seats']);
    }
}
