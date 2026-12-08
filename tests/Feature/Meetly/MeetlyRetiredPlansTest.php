<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Services\Meetly\MeetlySettings;

/**
 * Pro and Business are retired for good (config meetly.retired_plans): rooms of
 * more than 10 people use credits. Settings saved before the retirement (or a
 * form that still posts them) can never put them back on sale, staff can't
 * hand them out, and Settings / the client page don't list them. Clients who
 * already hold one, and checkouts made before, are left alone.
 */
class MeetlyRetiredPlansTest extends MeetlyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The base class switches the retirement off for the older tests; put the shipped value back.
        config(['meetly.retired_plans' => ['pro', 'business']]);
    }

    public function test_saved_settings_cannot_put_a_retired_plan_back_on_sale(): void
    {
        // Saved while Pro and Business were still sold.
        config(['meetly.retired_plans' => []]);
        MeetlySettings::savePlans(['pro' => ['active' => true, 'price' => 899], 'business' => ['active' => true, 'price' => 2499]]);
        config(['meetly.retired_plans' => ['pro', 'business']]);

        $this->assertSame(['free', 'starter'], MeetlySettings::livePlanKeys());
        $this->assertFalse(MeetlySettings::plans()['pro']['active']);
        $this->assertFalse(MeetlySettings::plans()['business']['active']);
        $this->assertFalse($this->signedGet('/api/meetly/v1/site')->assertOk()->json('data.plans.pro.active'));
        $this->assertFalse($this->signedGet('/api/meetly/v1/site')->json('data.plans.business.active'));

        $this->postCheckout(['type' => 'plan', 'plan' => 'pro', 'months' => 1])->assertStatus(422)->assertJsonPath('message', 'The Pro plan is not on sale just now.');
        $this->postCheckout(['type' => 'plan', 'plan' => 'business', 'months' => 12])->assertStatus(422);
        $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1])->assertOk();

        // Saving now ignores them.
        MeetlySettings::savePlans(['pro' => ['active' => true, 'price' => 950]]);
        $this->assertFalse(MeetlySettings::plans()['pro']['active']);
    }

    public function test_settings_do_not_list_the_retired_plans(): void
    {
        $this->actingAs($this->admin())->get(route('meetly-settings.index'))->assertOk()
            ->assertSee('name="plans[starter][name]"', false)
            ->assertDontSee('name="plans[pro][name]"', false)
            ->assertDontSee('name="plans[business][name]"', false)
            ->assertSee('Pro and Business are retired for good');
    }

    public function test_staff_cannot_give_a_retired_plan_but_a_client_who_holds_one_keeps_it(): void
    {
        $this->upsertClient('u_123', 'pro')->assertOk();
        $admin = $this->admin();
        $page = route('meetly-clients.show', ['ref' => 'u_123']);

        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('<option value="starter"', false)
            ->assertDontSee('<option value="pro"', false)
            ->assertDontSee('<option value="business"', false);

        $this->actingAs($admin)->from($page)->post(route('meetly-clients.action'), [
            'ref' => 'u_123', 'action' => 'plan', 'plan' => 'business', 'endsAt' => now('Asia/Manila')->addMonth()->format('Y-m-d'), 'reason' => 'Big event.',
        ])->assertRedirect($page)->assertSessionHas('error', 'Choose Free or Starter. Pro and Business are retired; rooms of more than 10 people use credits.');
        $this->assertSame([], $this->meetlyEvents('client.plan'));

        $this->actingAs($admin)->from($page)->post(route('meetly-clients.action'), [
            'ref' => 'u_123', 'action' => 'plan', 'plan' => 'starter', 'endsAt' => now('Asia/Manila')->addMonth()->format('Y-m-d'), 'reason' => 'Moved to Starter.',
        ])->assertRedirect($page)->assertSessionHas('success');
        $this->assertCount(1, $this->meetlyEvents('client.plan'));
    }

    public function test_a_retired_plan_paid_for_before_the_retirement_can_still_be_approved(): void
    {
        config(['meetly.retired_plans' => []]);
        $token = $this->checkoutToken();
        config(['meetly.retired_plans' => ['pro', 'business']]);

        $this->reading = $this->goodReading(899.0, ['authenticity' => 40]);
        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'review');
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();

        $this->actingAs($this->admin())->post(route('meetly-payments.approve'), ['id' => $payment->id])->assertSessionHas('success');
        $this->assertSame('paid', $payment->fresh()->status);
    }
}
