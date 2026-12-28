<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyPayment;
use App\Models\MeetlySetting;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\DB;

/**
 * Webinar time (PHP 150 for 2 hours, sold to everyone), extra storage priced in
 * pesos, the admin's add / take away, what the Settings page saves, and the
 * migration that moved the saved settings to the December 2026 prices.
 */
class MeetlyWebinarTimeTest extends MeetlyTestCase
{
    public function test_the_shipped_price_list(): void
    {
        $shipped = require config_path('meetly.php');

        $this->assertSame([0, 2, 600, true], [$shipped['plans']['free']['price'], $shipped['plans']['free']['maxParticipants'],
            $shipped['plans']['free']['monthlyMinutes'], $shipped['plans']['free']['active']]);
        $this->assertSame([199, 1990, 10, 0], [$shipped['plans']['starter']['price'], $shipped['plans']['starter']['yearlyPrice'],
            $shipped['plans']['starter']['maxParticipants'], $shipped['plans']['starter']['monthlyMinutes']]);
        $this->assertFalse($shipped['plans']['pro']['active']);
        $this->assertFalse($shipped['plans']['business']['active']);
        $this->assertSame([2, 150, 365], [$shipped['hour_pack']['hours'], $shipped['hour_pack']['price'], $shipped['hour_pack']['validDays']]);
        $this->assertSame([7, 26, 65, 129, 322], array_column($shipped['storage_packs']['packs'], 'price'));
        $this->assertArrayNotHasKey('credits', $shipped);
    }

    public function test_anyone_buys_webinar_time_priced_here(): void
    {
        $this->upsertClient('u_free', 'free')->assertOk();
        $this->upsertClient('u_starter', 'starter')->assertOk();

        $data = $this->postCheckout(['type' => 'hours', 'packs' => 2], 'u_free', ['amount' => 1])->assertOk()->json('data');
        $this->assertSame(['type' => 'hours', 'packs' => 2, 'hours' => 4, 'validDays' => 365], $data['item']);
        $this->assertSame('LemonJuice webinar time — 4 hours', $data['title']);
        $this->assertEquals(300, $data['amount']);   // what Meetly sent is ignored

        $this->postCheckout(['type' => 'hours', 'packs' => 1], 'u_starter')->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 150.0);
        $this->postCheckout(['type' => 'hours', 'packs' => 50], 'u_new')->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 7500.0);
    }

    public function test_webinar_time_outside_the_limits_or_off_sale_is_refused(): void
    {
        $this->postCheckout(['type' => 'hours', 'packs' => 51])->assertStatus(422)->assertJsonStructure(['errors' => ['item.packs']]);
        $this->postCheckout(['type' => 'hours', 'packs' => 0])->assertStatus(422);
        $this->postCheckout(['type' => 'hours', 'packs' => 'many'])->assertStatus(422);

        MeetlySettings::saveHourPack(['enabled' => false]);
        $this->postCheckout(['type' => 'hours', 'packs' => 1])->assertStatus(422)->assertJsonPath('message', 'Webinar time is not on sale just now.');

        $this->assertSame(0, MeetlyPayment::count());
    }

    public function test_extra_storage_is_priced_here(): void
    {
        $data = $this->postCheckout(['type' => 'storage', 'pack' => '20gb'])->assertOk()->json('data');
        $this->assertSame(['type' => 'storage', 'pack' => '20gb', 'mb' => 20480, 'validDays' => 30], $data['item']);
        $this->assertSame('LemonJuice extra storage — 20 GB for 30 days', $data['title']);
        $this->assertEquals(26, $data['amount']);

        $this->postCheckout(['type' => 'storage', 'pack' => '1tb'])->assertStatus(422)->assertJsonPath('message', 'That storage pack is not on sale just now.');
        MeetlySettings::saveStoragePrices(['20gb' => 0]);
        $this->postCheckout(['type' => 'storage', 'pack' => '20gb'])->assertStatus(422);
    }

    public function test_paid_webinar_time_reaches_meetly_the_sales_log_and_the_pages(): void
    {
        $this->upsertClient('u_123', 'free')->assertOk();
        $token = $this->checkoutToken(['type' => 'hours', 'packs' => 2]);
        $this->reading = $this->goodReading(300.0);

        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        $events = $this->meetlyEvents('payment.updated');
        $this->assertCount(1, $events);
        $this->assertSignedForMeetly($events[0][0]);
        $this->assertSame(['type' => 'hours', 'packs' => 2, 'hours' => 4, 'validDays' => 365], $events[0][1]['data']['item']);

        $order = DB::table('ecom_orders')->first();
        $this->assertEquals(300, $order->grandTotal);
        $this->assertStringContainsString('Meetly webinar time checkout. LemonJuice webinar time — 4 hours', $order->orderNotes);
        $item = DB::table('ecom_order_items')->first();
        $this->assertSame('4 hours of webinar time (valid 365 days)', $item->variantName);
        $this->assertSame('meetly:webinar:4h', $item->variantSku);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('meetly.dashboard'))->assertOk()
            ->assertSee('Webinar time sold this month')->assertSee('1 paid · 4 webinar hours');
        $payment = MeetlyPayment::where('token', $token)->firstOrFail();
        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => $payment->id]))->assertOk()->assertSee('4 hours of webinar time · 365 days');
    }

    public function test_paid_storage_is_logged_with_its_size(): void
    {
        $token = $this->checkoutToken(['type' => 'storage', 'pack' => '5gb']);
        $this->reading = $this->goodReading(7.0);

        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        $item = DB::table('ecom_order_items')->first();
        $this->assertSame(['5 GB extra storage (30 days)', 'meetly:storage:5gb'], [$item->variantName, $item->variantSku]);
    }

    public function test_credits_bought_before_they_were_retired_can_still_be_paid(): void
    {
        $token = $this->checkoutToken(['type' => 'hours', 'packs' => 1]);
        MeetlyPayment::where('token', $token)->update(['itemType' => 'credits', 'packs' => null, 'hours' => null, 'credits' => 20,
            'amount' => 200, 'title' => 'Meetly credits × 20']);
        $this->reading = $this->goodReading(200.0);

        $this->payGcash($token)->assertOk()->assertJsonPath('data.status', 'paid');

        $this->assertSame(['type' => 'credits', 'credits' => 20, 'validDays' => 365], $this->meetlyEvents('payment.updated')[0][1]['data']['item']);
    }

    public function test_admins_add_and_take_away_webinar_time(): void
    {
        $this->upsertClient('u_123', 'starter')->assertOk();
        $admin = $this->admin();
        $page = route('meetly-clients.show', ['ref' => 'u_123']);
        $act = fn (array $data) => $this->actingAs($admin)->post(route('meetly-clients.action'), $data + ['ref' => 'u_123', 'action' => 'hours']);

        $act(['direction' => 'add', 'hours' => 2, 'validDays' => 365, 'reason' => 'Sorry for the dropped webinar.'])
            ->assertRedirect($page)->assertSessionHas('success', 'Webinar time added. Meetly has it.');
        $act(['direction' => 'remove', 'hours' => 1.5, 'reason' => 'Added twice by mistake.'])
            ->assertSessionHas('success', 'Webinar time taken away. Meetly has it.');

        $events = $this->meetlyEvents('client.hours');
        $this->assertCount(2, $events);
        $this->assertSame(['ref' => 'u_123', 'hours' => 2, 'validDays' => 365, 'reason' => 'Sorry for the dropped webinar.'], $events[0][1]['data']);
        $this->assertSame(['ref' => 'u_123', 'hours' => -1.5, 'validDays' => 365, 'reason' => 'Added twice by mistake.'], $events[1][1]['data']);

        // A reason, whole or half hours, a direction, and days when adding.
        $act(['direction' => 'add', 'hours' => 5, 'validDays' => 30])->assertSessionHas('error', 'Say why (Meetly keeps the reason).');
        $act(['direction' => 'add', 'hours' => 0, 'validDays' => 30, 'reason' => 'x'])->assertSessionHas('error', 'Add or take away at least half an hour.');
        $act(['direction' => 'add', 'hours' => 1.2, 'validDays' => 30, 'reason' => 'x'])->assertSessionHas('error', 'Use whole or half hours, such as 2 or 1.5.');
        $act(['direction' => 'add', 'hours' => 5, 'reason' => 'x'])->assertSessionHas('error', 'Say how many days the webinar time is valid.');
        $act(['direction' => 'sideways', 'hours' => 5, 'reason' => 'x'])->assertSessionHas('error');
        $this->assertCount(2, $this->meetlyEvents('client.hours'));

        // The client page: the form, the events, and the live balance from Meetly.
        $this->actingAs($admin)->get($page)->assertOk()
            ->assertSee('Add or remove webinar time')->assertSee('+2 h of webinar time for 365 days')->assertSee('−1.5 h of webinar time');
        $live = $this->actingAs($admin)->getJson(route('meetly-clients.live', ['ref' => 'u_123']))->assertOk()->json('data.webinarTime');
        $this->assertSame([85, 35], [$live['left'], $live['usedThisCycle']]);
        $this->assertSame(['minutes' => 120, 'left' => 85, 'source' => 'Bought', 'note' => 'Meetly webinar time — 2 hours'],
            array_intersect_key($live['lots'][0], ['minutes' => 1, 'left' => 1, 'source' => 1, 'note' => 1]));
    }

    public function test_settings_show_and_refuse_prices(): void
    {
        $admin = $this->admin();
        $plans = [];
        foreach (MeetlySettings::plans() as $key => $plan) {
            $plans[$key] = array_intersect_key($plan, array_flip(['name', 'price', 'yearlyPrice', ...MeetlySettings::PLAN_INTS])) + ['active' => '1'];
        }
        $pack = ['enabled' => '0', 'hours' => '2', 'price' => '150', 'validDays' => '365'];

        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()
            ->assertSee('Webinar time on sale')->assertSee('₱ for 20 GB')->assertSee('Minutes / month')->assertDontSee('Credits');

        // Switched off: the hidden 0 is sent.
        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'hourPack' => $pack])->assertSessionHas('success');
        $this->assertFalse(MeetlySettings::hourPack()['enabled']);

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'hourPack' => ['price' => '0'] + $pack])->assertSessionHas('error');
        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'storage' => ['5gb' => '']])
            ->assertSessionHas('error', 'Every storage pack needs a price (0 takes it off sale).');
        $this->assertEquals(150, MeetlySettings::hourPack()['price']);
    }

    public function test_the_migration_moves_saved_settings_to_the_new_prices(): void
    {
        MeetlySetting::setJson('plans', [
            'free' => ['name' => 'Libre', 'maxParticipants' => 3, 'maxMeetingMinutes' => 90, 'largeRoomMinutes' => 0, 'storageMb' => 700],
            'starter' => ['name' => 'Starter', 'price' => 200, 'yearlyPrice' => 2000, 'maxParticipants' => 10, 'maxMeetingMinutes' => 240, 'active' => true],
            'pro' => ['price' => 899],
        ]);
        MeetlySetting::setJson('credits', ['enabled' => true, 'price' => 10]);
        MeetlySetting::setJson('hourPack', ['hours' => 50, 'price' => 399, 'validDays' => 90]);

        (require base_path('database/migrations/2026_12_22_100000_meetly_webinar_time_and_storage.php'))->up();

        $plans = MeetlySettings::plans();
        $this->assertSame(['Libre', 2, 1440, 600, 700], [$plans['free']['name'], $plans['free']['maxParticipants'], $plans['free']['maxMeetingMinutes'],
            $plans['free']['monthlyMinutes'], $plans['free']['storageMb']]);
        $this->assertEquals([199, 1990, 10, 0, true], [$plans['starter']['price'], $plans['starter']['yearlyPrice'], $plans['starter']['maxParticipants'],
            $plans['starter']['monthlyMinutes'], $plans['starter']['active']]);
        $this->assertEquals(899, $plans['pro']['price']);
        $this->assertEquals([2, 150], [MeetlySettings::hourPack()['hours'], MeetlySettings::hourPack()['price']]);
        $this->assertDatabaseMissing('meetly_settings', ['settingKey' => 'credits']);
    }
}
