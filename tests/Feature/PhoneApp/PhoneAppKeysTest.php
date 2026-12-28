<?php

namespace Tests\Feature\PhoneApp;

use App\Models\AsSiteSetting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Dashboard\DashboardTestCase;

/**
 * anee.io > Phone app keys. Runs in memory only (see DashboardTestCase), never on the live database.
 *
 * Run with: vendor/bin/phpunit -c phpunit.dashboard.xml tests/Feature/PhoneApp
 */
class PhoneAppKeysTest extends DashboardTestCase
{
    private string $good;

    protected function setUp(): void
    {
        parent::setUp();
        $this->good = 'AIza' . str_repeat('t', 35);
        if (! Schema::hasTable('as_site_settings')) {
            Schema::create('as_site_settings', function (Blueprint $t) {
                $t->id();
                $t->string('key')->unique();
                $t->text('value')->nullable();
                $t->timestamps();
            });
        }
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->app['auth']->forgetGuards();
        $this->get('/anisenso-phone-app')->assertRedirect();
        $this->post('/anisenso-phone-app', ['mapsAndroid' => $this->good])->assertRedirect();
        $this->assertNull(AsSiteSetting::get('app.keys'));
    }

    public function test_the_page_opens_and_a_key_is_kept_and_removed(): void
    {
        $user = $this->admin();
        $this->actingAs($user)->get('/anisenso-phone-app')->assertOk()
            ->assertSee('No key yet')->assertSee('io.anee.app')->assertSee('E5:00:F0');

        AsSiteSetting::put('app.keys', json_encode(['later' => 'stays']));
        $this->actingAs($user)->post('/anisenso-phone-app', ['mapsAndroid' => ' ' . $this->good . ' '])
            ->assertRedirect('/anisenso-phone-app')->assertSessionHas('success');
        $this->assertSame(['later' => 'stays', 'mapsAndroid' => $this->good], json_decode(AsSiteSetting::get('app.keys'), true));

        $page = $this->actingAs($user)->get('/anisenso-phone-app')->assertOk()->assertSee('Key saved')->assertSee($this->good);
        if ($to = getenv('PHONE_APP_PAGE')) {
            file_put_contents($to, $page->getContent());
        }

        $this->actingAs($user)->post('/anisenso-phone-app', ['mapsAndroid' => ''])->assertSessionHas('success');
        $this->assertSame(['later' => 'stays', 'mapsAndroid' => ''], json_decode(AsSiteSetting::get('app.keys'), true));
    }

    public function test_something_that_is_not_a_key_is_refused(): void
    {
        $this->actingAs($this->admin())->post('/anisenso-phone-app', ['mapsAndroid' => "AIza short\nanee.server=x"])
            ->assertSessionHasErrors('mapsAndroid');
        $this->assertNull(AsSiteSetting::get('app.keys'));
    }
}
