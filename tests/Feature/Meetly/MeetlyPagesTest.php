<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Models\MeetlyPayment;
use App\Models\MeetlySupportTicket;
use App\Services\Meetly\MeetlySettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * The admin pages: every web route is behind 'auth' on one path segment, the
 * API behind MeetlyApiToken; every page renders for a signed-in admin with
 * fixtures and escapes what clients typed; Settings saves plans and payment
 * details and tests the connection; the client page reads live usage.
 */
class MeetlyPagesTest extends MeetlyTestCase
{
    private const XSS = '<script>alert("x")</script>';

    public function test_every_web_route_sends_guests_to_the_login_page(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'meetly')
            && ! str_starts_with((string) $r->getName(), 'meetly-api.'));

        $this->assertCount(31, $routes, 'with the two reminder e-mail routes, AI clips, closing tickets and refunds');
        foreach ($routes as $route) {
            $this->assertContains('auth', $route->gatherMiddleware(), $route->getName());
            $this->assertStringStartsWith('saas-meetly', $route->uri(), $route->getName());
            $this->assertStringNotContainsString('/', $route->uri(), $route->getName().' keeps to one path segment');
            $method = in_array('GET', $route->methods(), true) ? 'GET' : 'POST';
            $this->call($method, '/'.$route->uri())->assertRedirect(route('login'));
        }
        $this->assertSame([], $this->meetlyEvents());

        // Before the catch-all.
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->uri())->values()->all();
        if (in_array('{any}', $uris, true)) {
            $this->assertLessThan(array_search('{any}', $uris, true), array_search('saas-meetly-ticket-save', $uris, true));
        }
    }

    public function test_the_api_routes_are_guarded_by_the_meetly_token(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'meetly-api.'));

        $this->assertCount(31, $routes, 'with POST /ai-usage and the six Studio calls of the video editor');
        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains(\App\Http\Middleware\MeetlyApiToken::class, $middleware, $route->getName());
            $this->assertContains('throttle:240,1,meetly', $middleware, $route->getName());
            $this->assertStringStartsWith('api/meetly/v1/', $route->uri());
        }
    }

    private function seedFixtures(): array
    {
        $this->upsertClient('u_123', 'pro', ['name' => 'Lia '.self::XSS])->assertOk();
        $paid = $this->checkoutToken();
        $this->payGcash($paid)->assertOk()->assertJsonPath('data.status', 'paid');

        $review = $this->checkoutToken(['type' => 'hours', 'packs' => 1]);
        $this->reading = $this->goodReading(399.0, ['referenceNumber' => '2023 796 539709', 'authenticity' => 50]);
        $this->payGcash($review, ['reference' => '2023 796 539709', 'senderName' => 'Sender '.self::XSS], $this->receiptBytes('review'))
            ->assertOk()->assertJsonPath('data.status', 'review');
        $this->checkoutToken(['type' => 'plan', 'plan' => 'business', 'months' => 12]);

        $id = $this->signedJson('POST', '/api/meetly/v1/support', ['ref' => 'u_123', 'name' => 'Lia', 'email' => 'lia@example.ph',
            'subject' => 'Help '.self::XSS, 'message' => 'Body '.self::XSS, 'category' => 'technical'])->assertOk()->json('data.id');

        return ['paid' => MeetlyPayment::where('token', $paid)->firstOrFail(), 'review' => MeetlyPayment::where('token', $review)->firstOrFail(),
            'ticket' => MeetlySupportTicket::findOrFail($id), 'client' => MeetlyClient::where('ref', 'u_123')->firstOrFail()];
    }

    public function test_every_page_renders_and_escapes(): void
    {
        $f = $this->seedFixtures();
        $admin = $this->admin();

        $pages = [
            route('meetly.dashboard') => ['LemonJuice.io Dashboard', 'Paying clients by plan', 'Link status', 'Recent payments'],
            route('meetly-clients.index') => ['LemonJuice.io Clients', 'Clients'],
            route('meetly-clients.show', ['ref' => 'u_123']) => ['u_123', 'lia@example.ph', 'LemonJuice Pro — 1 month'],
            route('meetly-payments.index') => ['LemonJuice.io Payments', 'LemonJuice Pro — 1 month', 'LemonJuice webinar time — 2 hours'],
            route('meetly-payments.index', ['status' => 'review']) => ['LemonJuice webinar time — 2 hours'],
            route('meetly-payments.index', ['q' => '0917']) => ['LemonJuice Pro — 1 month'],
            route('meetly-payments.show', ['id' => $f['paid']->id]) => ['Payment #'.$f['paid']->id, self::REF_NO, 'Delivered'],
            route('meetly-payments.show', ['id' => $f['review']->id]) => ['Payment #'.$f['review']->id, '2023 796 539709'],
            route('meetly-settings.index') => ['LemonJuice.io Settings', 'Plans', 'Connection', 'meetly.test', 'MEETLY_API_TOKEN'],
            route('meetly-support.index') => ['Support tickets', $f['ticket']->number],
            route('meetly-support.show', ['id' => $f['ticket']->id]) => [$f['ticket']->number, 'lia@example.ph'],
        ];
        foreach ($pages as $url => $texts) {
            $response = $this->actingAs($admin)->get($url);
            $response->assertOk();
            foreach ($texts as $text) {
                $response->assertSee($text);
            }
            $response->assertDontSee(self::XSS, false);
            $response->assertDontSee(self::SECRET);
            $response->assertDontSee(self::PAYPAL_SECRET);
            $response->assertSee('saas-meetly-clients', false);   // the sidebar entry
        }

        // Unknown ids go back to the list.
        $this->actingAs($admin)->get(route('meetly-payments.show', ['id' => 999]))->assertRedirect(route('meetly-payments.index'));
        $this->actingAs($admin)->get(route('meetly-clients.show', ['ref' => 'u_nobody']))->assertRedirect(route('meetly-clients.index'));
        $this->actingAs($admin)->get(route('meetly-support.show', ['id' => 999]))->assertRedirect(route('meetly-support.index'));

        // The receipt, for admins only.
        $this->actingAs($admin)->get(route('meetly-payments.proof', ['id' => $f['paid']->id]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($admin)->get(route('meetly-payments.proof', ['id' => $f['paid']->id + 100]))->assertNotFound();
    }

    public function test_the_clients_table_and_live_usage(): void
    {
        $this->seedFixtures();
        $this->upsertClient('u_456', 'free', ['name' => 'Ben Cruz', 'email' => 'ben@example.ph'])->assertOk();
        $admin = $this->admin();

        $json = $this->actingAs($admin)->getJson(route('meetly-clients.data', ['draw' => 1, 'start' => 0, 'length' => 25]))->assertOk()->json();
        $this->assertSame(2, $json['recordsTotal']);
        $lia = collect($json['data'])->firstWhere('ref', 'u_123');
        $this->assertSame('₱899.00', $lia['paidFormatted']);
        // Data, not HTML: the table's render functions escape every value (esc()).
        $this->assertSame('Lia '.self::XSS, $lia['name']);

        $filtered = $this->actingAs($admin)->getJson(route('meetly-clients.data', ['draw' => 2, 'start' => 0, 'length' => 25, 'plan' => 'free']))->assertOk()->json();
        $this->assertSame(['u_456'], array_column($filtered['data'], 'ref'));

        $live = $this->actingAs($admin)->getJson(route('meetly-clients.live', ['ref' => 'u_123']))->assertOk()->json('data');
        $this->assertSame(['used' => 240, 'cap' => 600], $live['meetingMinutes']);
        $this->assertSame(10, $live['storage']['pct']);
        $this->assertSame('Weekly sync', $live['meetings'][0]['title']);
        $request = collect(Http::recorded())->first(fn ($pair) => str_contains($pair[0]->url(), '/api/axis/v1/clients/u_123'))[0];
        $this->assertSignedForMeetly($request);
        $this->assertSame('GET', $request->method());

        $this->actingAs($admin)->getJson(route('meetly-clients.live', ['ref' => 'u_nobody']))->assertNotFound();
    }

    public function test_settings_save_plans_and_payments_and_test_the_connection(): void
    {
        $admin = $this->admin();
        $plans = [];
        foreach (MeetlySettings::plans() as $key => $plan) {
            $plans[$key] = array_intersect_key($plan, array_flip(['name', 'price', 'yearlyPrice', 'maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes',
                'storageMb', 'transcriptionMinutes'])) + array_filter(['aiClips' => $plan['aiClips'] ? '1' : null, 'watermark' => $plan['watermark'] ? '1' : null, 'active' => '1']);
        }
        $plans['pro']['price'] = 949;
        $plans['pro']['yearlyPrice'] = 9490;
        unset($plans['starter']['active']);

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => $plans, 'hourPack' => ['enabled' => '1', 'hours' => 3, 'price' => 200, 'validDays' => 120],
            'storage' => ['5gb' => 35, '20gb' => 100, '50gb' => 0]])
            ->assertRedirect(route('meetly-settings.index'))->assertSessionHas('success');
        $site = $this->signedGet('/api/meetly/v1/site')->json('data');
        $this->assertEquals([949, 9490], [$site['plans']['pro']['price'], $site['plans']['pro']['yearlyPrice']]);
        $this->assertFalse($site['plans']['starter']['active']);
        $this->assertEquals(['enabled' => true, 'hours' => 3, 'price' => 200, 'validDays' => 120, 'maxPacks' => 50, 'priceUsd' => 4.99], $site['hourPack']);
        $this->assertEquals([35, 100, 0, 129, 322], array_column($site['storagePacks'], 'price'));
        $this->postCheckout(['type' => 'plan', 'plan' => 'starter', 'months' => 1])->assertStatus(422);
        $this->postCheckout()->assertOk()->assertJsonPath('data.amount', fn ($a) => (float) $a === 949.0);

        $this->actingAs($admin)->post(route('meetly-settings.plans'), ['plans' => ['pro' => ['price' => 'lots']]])->assertSessionHas('error');

        // How buyers pay is in Settings > Payments now (shared by every business); LemonJuice keeps its support email.
        $this->actingAs($admin)->get(route('meetly-settings.index'))->assertOk()->assertSee(route('settings-payments.index'), false)->assertDontSee('name="gcashNumber"', false);
        $gcash = \App\Services\Payments\PaySettings::main('gcash');
        $this->actingAs($admin)->post(route('settings-payments.account'), [
            'id' => $gcash->id, 'accountName' => 'Dragon Scale', 'accountNumber' => '0917-555-1234', 'nameOnReceipt' => 'DR****N S.',
            'note' => 'Send the exact amount.', 'isEnabled' => '1', 'qrFile' => \Illuminate\Http\UploadedFile::fake()->image('qr.png', 300, 300),
        ])->assertRedirect(route('settings-payments.index'))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('settings-payments.save'), ['aiCheck' => '1', 'reviewHours' => 12, 'paypalEnabled' => '1'])
            ->assertRedirect(route('settings-payments.index'))->assertSessionHas('success');
        $this->actingAs($admin)->post(route('meetly-settings.pay'), ['supportEmail' => 'billing@meetly.test'])
            ->assertRedirect(route('meetly-settings.index'))->assertSessionHas('success');
        $pay = MeetlySettings::pay();
        $this->assertSame(['Dragon Scale', '09175551234', false, 12, true], [$pay['gcashName'], $pay['gcashNumber'], $pay['aiAutoApprove'], $pay['reviewHours'], $pay['paypalEnabled']]);
        $this->assertStringStartsWith('payments/qr/', $pay['gcashQr']);
        $site = $this->signedGet('/api/meetly/v1/site')->json('data');
        $this->assertSame('09175551234', $site['gcash']['accountNumber']);
        $this->assertNotNull($site['gcash']['qrUrl']);
        $this->assertSame('Send the exact amount.', $site['gcash']['note']);
        $this->assertTrue($site['paypal']['enabled']);
        $this->assertSame('billing@meetly.test', $site['supportEmail']);

        $this->actingAs($admin)->post(route('settings-payments.account'), ['id' => $gcash->id, 'accountName' => 'X', 'accountNumber' => '12345'])
            ->assertSessionHas('error', 'A GCash number looks like 09XXXXXXXXX.');

        // Test connection: Meetly's /health, signed.
        $this->actingAs($admin)->postJson(route('meetly-settings.test'))->assertOk()
            ->assertJsonPath('data.app', 'meetly')->assertJsonPath('data.payingUsers', 17);
        $health = collect(Http::recorded())->first(fn ($pair) => str_ends_with($pair[0]->url(), '/api/axis/v1/health'))[0];
        $this->assertSignedForMeetly($health);

        config(['meetly.api_token' => '']);
        $this->actingAs($admin)->postJson(route('meetly-settings.test'))->assertStatus(422);
    }

    public function test_before_the_migration_the_pages_say_so_and_meetly_run_waits(): void
    {
        (require base_path('database/migrations/2026_12_07_200000_create_meetly_tables.php'))->down();
        $admin = $this->admin();

        foreach (['meetly.dashboard', 'meetly-clients.index', 'meetly-payments.index', 'meetly-settings.index', 'meetly-support.index'] as $name) {
            $this->actingAs($admin)->get(route($name))->assertOk()->assertSee('The Meetly tables are not installed yet');
        }
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('meetly:run'));
    }
}
