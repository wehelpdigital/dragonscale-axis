<?php

namespace Tests\Feature\VetDentistry;

use App\Http\Middleware\ModuleGate;
use App\Models\User;
use App\Support\ModuleAccess;
use Illuminate\Http\Request;

/**
 * 2027-01-02, the owner: "for the ds axis users, have a sub account option or type that allows the
 * superadmin to select only the modules that can be accessed because i want some people to only have
 * the access veterinary dentistry and everything else is hidden or not shown and vice versa."
 *
 * Sub accounts (users.accountType sub, users.modules) open only the modules ticked for them
 * (config/modules.php): ModuleGate refuses every other page, deny by default; admins open everything.
 */
class ModuleAccessTest extends VetDentistryTestCase
{
    private function request(string $path): Request
    {
        return Request::create('/' . ltrim($path, '/'));
    }

    /** True when the gate lets $user through to the page at $path. */
    private function passes(User $user, string $path, string $method = 'GET'): bool
    {
        $request = Request::create('/' . ltrim($path, '/'), $method, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver(fn () => $user);
        $response = app(ModuleGate::class)->handle($request, fn () => response('passed'));

        return $response->getContent() === 'passed';
    }

    public function test_an_admin_opens_everything_and_a_sub_account_only_its_modules(): void
    {
        $admin = $this->admin();
        foreach (['vd-events', 'studio-scheduler', 'fb-marketplace', 'users', 'sales-orders'] as $p) {
            $this->assertTrue($this->passes($admin, $p), $p);
        }

        $vd = $this->subAccount(['vd.events', 'vd.support']);
        foreach (['vd-events', 'vd-events-view', 'vd-support', 'vd-support-data', 'vd-home', 'vd-wordpress', 'vd-wordpress-plugin'] as $p) {
            $this->assertTrue($this->passes($vd, $p), $p); // its modules and their parent's shared pages
        }
        foreach (['studio-scheduler', 'fb-marketplace', 'sales-orders', 'seo-dashboard', 'vd-classmarker', 'vd-poster', 'users', 'users-edit', 'update-profile/1'] as $p) {
            $this->assertFalse($this->passes($vd, $p), $p);
            $this->assertFalse($this->passes($vd, $p, 'POST'), $p);
        }
        // through the web middleware itself: refused before any page runs
        $this->actingAs($vd)->getJson('/studio-scheduler')->assertStatus(403)->assertJsonPath('success', false);
        $this->actingAs($vd)->postJson('/users')->assertStatus(403);

        // the home page sends them to their first module
        $this->actingAs($vd)->get('/')->assertRedirect(route('vd.home'));

        // "and vice versa": a sub account without Veterinary Dentistry never opens it
        $other = $this->subAccount(['sales'], 'seller@example.test');
        $this->assertTrue($this->passes($other, 'sales-orders'));
        $this->assertFalse($this->passes($other, 'vd-events'));
        $this->assertFalse($this->passes($other, 'vd-wordpress'));
        $this->actingAs($other)->getJson('/vd-events')->assertStatus(403);
        $this->assertFalse(ModuleAccess::can('vetdentistry', $other));
        $this->assertTrue(ModuleAccess::can('vetdentistry', $vd));
    }

    public function test_the_group_poster_opens_studio_but_not_the_group_manager_or_swipe_file(): void
    {
        $poster = $this->subAccount(['vd.poster']);
        $this->assertTrue(ModuleAccess::pathAllowed($this->request('studio-scheduler'), $poster));
        $this->assertTrue(ModuleAccess::pathAllowed($this->request('vd-poster'), $poster));
        $this->assertFalse(ModuleAccess::pathAllowed($this->request('studio-groups'), $poster));
        $this->assertFalse(ModuleAccess::pathAllowed($this->request('studio-swipes'), $poster));
        $this->assertFalse(ModuleAccess::pathAllowed($this->request('fb-marketplace'), $poster));
        $this->actingAs($poster)->getJson('/studio-swipes')->assertStatus(403);

        // it sees only Veterinary Dentistry's company in Studio; the whole Studio sees every company
        $this->assertSame(['vetdentistry'], ModuleAccess::studioBrandKeys($poster->id));
        $this->assertNull(ModuleAccess::studioBrandKeys($this->subAccount(['studio'], 'studio@example.test')->id));
        $this->assertNull(ModuleAccess::studioBrandKeys($this->admin()->id));
        $this->assertSame([], ModuleAccess::studioBrandKeys($this->subAccount(['sales'], 'seller@example.test')->id));
        $this->assertTrue(ModuleAccess::sharedSettingsLocked($poster->id));
        $this->assertFalse(ModuleAccess::sharedSettingsLocked($this->admin()->id));
    }

    public function test_a_sub_account_with_nothing_ticked_sees_the_no_access_page_only(): void
    {
        $none = $this->subAccount([]);
        $this->actingAs($none)->get('/')->assertRedirect(url('/no-access'));
        $this->actingAs($none)->getJson('/vd-events')->assertStatus(403);
        $this->assertNull(ModuleAccess::homeUrl($none));
        $this->assertTrue(ModuleAccess::pathAllowed($this->request('no-access'), $none));
        $this->assertTrue(ModuleAccess::pathAllowed($this->request('logout'), $none));
    }

    public function test_the_crm_is_a_module_of_its_own_with_its_email_flows(): void
    {
        $crm = $this->subAccount(['crm']);
        foreach (['crm', 'crm-contacts', 'crm-contacts-data', 'crm-contact', 'crm-fields', 'crm-settings', 'crm-email-anee-flows', 'crm-email-vetdentistry-flow'] as $p) {
            $this->assertTrue($this->passes($crm, $p), $p);
        }
        foreach (['outreach', 'mailbox', 'resort-guru-email-flows', 'sales-email-anee-flows', 'vd-home'] as $p) {
            $this->assertFalse($this->passes($crm, $p), $p);
        }
        $this->assertSame(route('crm.contacts'), ModuleAccess::homeUrl($crm));

        $other = $this->subAccount(['vd.support'], 'support@example.test');
        $this->assertFalse($this->passes($other, 'crm-contacts'));
        $this->assertFalse($this->passes($other, 'crm-email-anee-flows'));
    }

    public function test_unknown_module_keys_are_dropped(): void
    {
        $this->assertSame(['vd.events', 'sales'], ModuleAccess::clean(['sales', 'nope', 'vd.events', 'sales']));
        $this->assertSame(['vd.support'], ModuleAccess::clean('["vd.support","users"]'));
        $odd = $this->subAccount(['users', 'vd.events']);
        $this->assertSame(['vd.events'], ModuleAccess::keys($odd));
        $this->assertFalse(ModuleAccess::can('users', $odd));
    }

    public function test_admin_users_sets_the_account_type_and_modules(): void
    {
        $admin = $this->admin();
        $make = fn (array $in) => $this->actingAs($admin)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson(route('users.store'), array_merge(['name' => 'Mira Santos', 'email' => 'mira@example.test', 'password' => 'a-long-password', 'verify_password' => 'a-long-password'], $in));

        $make(['accountType' => 'boss'])->assertStatus(422)->assertJsonPath('message', 'Pick the account type: Admin or Sub account.');
        $make(['accountType' => 'sub', 'modules' => ['vd.events', 'made.up']])->assertStatus(422);
        $make(['accountType' => 'sub', 'modules' => ['vd.events', 'vd.support']])->assertStatus(201);
        $mira = User::where('email', 'mira@example.test')->firstOrFail();
        $this->assertSame(['sub', ['vd.support', 'vd.events']], [$mira->accountType, $mira->modules]); // in config/modules.php's order
        $this->assertTrue(ModuleAccess::isSub($mira));

        // a sub account never manages the accounts
        $this->actingAs($mira)->getJson(route('users.index'))->assertStatus(403);
    }

    public function test_the_profile_forms_change_only_your_own_account(): void
    {
        $admin = $this->admin();
        // another admin (not the gate: the forms themselves refuse another account's id)
        $other = $this->admin('second-admin@example.test');
        $this->actingAs($other)->postJson(route('updateProfile', ['id' => $admin->id]), ['name' => 'Taken Over', 'email' => 'x@example.test'])->assertStatus(403);
        $this->actingAs($other)->postJson(route('updatePassword', ['id' => $admin->id]), ['current_password' => 'secret-password', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertStatus(403);
        $this->assertSame('Test Admin', $admin->fresh()->name);
    }
}
