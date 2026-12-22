<?php

namespace Tests\Feature\TouristGuide;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** TouristGuidePh > Clients: the site's member accounts, read and changed through its /axis/api/accounts. */
class RgClientsTest extends TouristGuideTestCase
{
    private function account(array $over = []): array
    {
        return $over + [
            'id' => 7, 'name' => 'Nena Santos', 'email' => 'nena@example.com', 'phone' => '0917', 'status' => 'active',
            'role' => 'traveler', 'signupMethod' => 'google', 'google' => true, 'businessEnabledAt' => null,
            'lastLoginAt' => '2026-12-22T10:00:00+00:00', 'createdAt' => '2026-12-20T03:00:00+00:00',
            'trips' => 2, 'businessList' => [], 'admin' => null,
            'adminUrl' => self::SITE . '/admin', 'loginUrl' => self::SITE . '/login',
        ];
    }

    private function sent(string $method, string $path): array
    {
        return collect(Http::recorded())
            ->filter(fn ($p) => $p[0]->method() === $method && parse_url($p[0]->url(), PHP_URL_PATH) === $path)
            ->map(fn ($p) => $p[0])
            ->values()
            ->all();
    }

    public function test_guests_cannot_open_the_pages(): void
    {
        Http::fake();
        $this->get(route('resort-guru-owners.index'))->assertRedirect(route('login'));
        $this->get(route('resort-guru-owners.show', ['id' => 7]))->assertRedirect(route('login'));
        $this->post(route('resort-guru-owners.role'), ['id' => 7, 'role' => 'admin'])->assertRedirect(route('login'));
        Http::assertNothingSent();
    }

    public function test_the_list_comes_from_the_site_with_the_account_types(): void
    {
        Http::fake([
            self::SITE . '/axis/api/accounts*' => Http::response([
                'ok' => true,
                'accounts' => [
                    $this->account(['businesses' => 0, 'published' => 0]),
                    $this->account(['id' => 8, 'name' => 'Kusina Store', 'email' => 'store@example.com', 'role' => 'business', 'businesses' => 2, 'published' => 1]),
                    $this->account(['id' => 9, 'name' => 'The Boss', 'email' => 'boss@example.com', 'role' => 'admin', 'businesses' => 0, 'published' => 0]),
                ],
                'counts' => ['all' => 3, 'traveler' => 1, 'business' => 1, 'admin' => 1],
                'total' => 3, 'page' => 1, 'per' => 25, 'pages' => 1,
            ]),
        ]);

        $this->actingAs($this->admin())->get(route('resort-guru-owners.index', ['q' => 'a', 'role' => 'business', 'status' => 'nope']))
            ->assertOk()
            ->assertSee('Nena Santos')
            ->assertSee('Kusina Store')
            ->assertSeeInOrder(['Regular client', 'Store owner', 'Admin'])
            ->assertSee('Regular clients')
            ->assertSee('Store owners')
            ->assertSee('Admins')
            ->assertSee('1 live');

        $req = $this->sent('GET', '/axis/api/accounts')[0];
        $this->assertSame('test-insights-key', $req->header('X-RG-Insights-Key')[0]);
        parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
        $this->assertSame(['q' => 'a', 'role' => 'business', 'page' => '1', 'per' => '25'], $q);
    }

    public function test_a_blank_or_bare_site_address_still_reaches_the_live_site(): void
    {
        // production had no frontend address at all (RG_FRONTEND_URL and the Frontend URL setting empty):
        // the request went to "/axis/api/accounts" with no host
        config(['services.resort_guru.insights_url' => null]);
        \App\Support\RgFrontend::flushCache();
        $this->assertSame('', \App\Support\RgFrontend::url());
        Http::fake([self::SITE . '/axis/api/accounts*' => Http::response([
            'ok' => true, 'accounts' => [$this->account(['businesses' => 0, 'published' => 0])],
            'counts' => ['all' => 1, 'traveler' => 1, 'business' => 0, 'admin' => 0], 'total' => 1, 'page' => 1, 'per' => 25, 'pages' => 1,
        ])]);
        $this->actingAs($this->admin())->get(route('resort-guru-owners.index'))
            ->assertOk()->assertSee('Nena Santos')->assertDontSee('could not be read');
        $this->assertSame(self::SITE, \App\Support\RgInsights::url());

        // a host without https:// gets it, a slash at the end goes
        config(['services.resort_guru.insights_url' => 'touristguide.example.test/']);
        $this->assertSame(self::SITE, \App\Support\RgInsights::url());
        // no live address either: the real site
        config(['services.resort_guru.insights_url' => '', 'services.resort_guru.insights_live_url' => '']);
        $this->assertSame('https://touristguide.ph', \App\Support\RgInsights::url());
        \App\Support\RgFrontend::flushCache();
    }

    public function test_the_list_says_why_the_site_could_not_be_read(): void
    {
        Http::fake([self::SITE . '/*' => Http::response(['ok' => false, 'message' => 'Unauthorized'], 401)]);
        $this->actingAs($this->admin())->get(route('resort-guru-owners.index'))
            ->assertOk()->assertSee('could not be read')->assertSee('refused the key');

        // an older site without the connection answers its HTML 404 page
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([self::SITE . '/*' => Http::response('<html>Not found</html>', 404)]);
        $this->actingAs($this->admin())->get(route('resort-guru-owners.index'))
            ->assertOk()->assertSee('deploy the latest TouristGuidePh code');
    }

    public function test_a_client_page_shows_the_account_type_choices(): void
    {
        Http::fake([
            self::SITE . '/axis/api/accounts/7' => Http::response(['ok' => true, 'account' => $this->account([
                'role' => 'business',
                'businessList' => [
                    ['id' => 1, 'name' => 'Kusina ni Aling Nena', 'type' => 'Restaurant', 'place' => 'Alaminos City, Pangasinan', 'status' => 'published', 'hiddenReason' => null, 'hiddenByRole' => false, 'url' => self::SITE . '/business/kusina', 'updatedAt' => null],
                    ['id' => 2, 'name' => 'Nena Pasalubong', 'type' => 'Shop', 'place' => '', 'status' => 'hidden', 'hiddenReason' => 'Fake photos', 'hiddenByRole' => false, 'url' => self::SITE . '/business/pasalubong', 'updatedAt' => null],
                ],
            ])]),
            self::SITE . '/axis/api/accounts/404' => Http::response(['ok' => false, 'message' => 'No account has this id on the site.'], 404),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('resort-guru-owners.show', ['id' => 7]))
            ->assertOk()
            ->assertSee('Nena Santos')
            ->assertSee('Account type')
            ->assertSee('Regular client')
            ->assertSee('(default)')
            ->assertSee('Store owner')
            ->assertSee('Admin')
            ->assertSee('Change account type')
            ->assertSee('Kusina ni Aling Nena')
            ->assertSee('Hidden: Fake photos')
            ->assertSee('Hide their 1 business from the site too');

        $this->actingAs($admin)->get(route('resort-guru-owners.show', ['id' => 404]))
            ->assertOk()->assertSee('could not be opened')->assertSee('No account has this id on the site.');
    }

    public function test_the_account_type_is_changed_on_the_site(): void
    {
        Http::fake([
            self::SITE . '/axis/api/accounts/7/role' => Http::response(['ok' => true,
                'result' => ['from' => 'business', 'to' => 'traveler', 'changed' => true, 'hidden' => 2, 'shown' => 0, 'admin' => null],
                'account' => $this->account(),
            ]),
            self::SITE . '/axis/api/accounts/8/role' => Http::response(['ok' => false, 'message' => 'This is the site\'s only admin. Make another account an admin first.'], 422),
            self::SITE . '/axis/api/accounts/9/role' => Http::response(['ok' => true,
                'result' => ['from' => 'admin', 'to' => 'admin', 'changed' => false, 'hidden' => 0, 'shown' => 0, 'admin' => null],
                'account' => $this->account(['id' => 9, 'role' => 'admin']),
            ]),
        ]);
        $admin = $this->admin();

        $res = $this->actingAs($admin)->postJson(route('resort-guru-owners.role'), ['id' => 7, 'role' => 'traveler', 'hide_businesses' => 1])->assertOk()->json();
        $this->assertTrue($res['success']);
        $this->assertSame('Now Regular client. 2 businesses were hidden from the site.', $res['message']);
        $body = json_decode((string) $this->sent('POST', '/axis/api/accounts/7/role')[0]->body(), true);
        $this->assertSame(['role' => 'traveler', 'hide_businesses' => true, 'by' => 'Test Admin'], $body);

        // the site's refusal comes back as it is
        $res = $this->actingAs($admin)->postJson(route('resort-guru-owners.role'), ['id' => 8, 'role' => 'business'])->assertStatus(422)->json();
        $this->assertFalse($res['success']);
        $this->assertStringContainsString('only admin', $res['message']);

        $res = $this->actingAs($admin)->postJson(route('resort-guru-owners.role'), ['id' => 9, 'role' => 'admin'])->assertOk()->json();
        $this->assertSame('Already Admin. Nothing changed.', $res['message']);

        // only the three types; nothing is sent for anything else
        $this->actingAs($admin)->postJson(route('resort-guru-owners.role'), ['id' => 7, 'role' => 'owner'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('resort-guru-owners.role'), ['role' => 'admin'])->assertStatus(422);
        $this->assertCount(3, collect(Http::recorded())->all());
    }

    public function test_a_new_client_is_made_on_the_site_as_a_regular_client_by_default(): void
    {
        Http::fake([
            self::SITE . '/axis/api/accounts' => function (Request $r) {
                $data = $r->data();
                if (($data['email'] ?? '') === 'taken@example.com') {
                    return Http::response(['ok' => false, 'message' => 'An account with this email is already on the site.', 'errors' => ['email' => ['An account with this email is already on the site.']]], 422);
                }
                return Http::response(['ok' => true, 'account' => $this->account(['id' => 21, 'name' => $data['name'], 'role' => $data['role']]), 'password' => 'Made-Up-Pass1'], 201);
            },
            self::SITE . '/axis/api/accounts/21' => Http::response(['ok' => true, 'account' => $this->account(['id' => 21, 'name' => 'Ana Cruz'])]),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('resort-guru-owners.create'))->assertOk()->assertSee('Regular client (default)');

        $this->actingAs($admin)->post(route('resort-guru-owners.store'), ['name' => 'Ana Cruz', 'email' => 'ana@example.com', 'role' => 'traveler'])
            ->assertRedirect(route('resort-guru-owners.show', ['id' => 21]))
            ->assertSessionHas('new_password', 'Made-Up-Pass1')
            ->assertSessionHas('success', 'Client created as Regular client.');
        $body = json_decode((string) $this->sent('POST', '/axis/api/accounts')[0]->body(), true);
        $this->assertSame('traveler', $body['role']);
        $this->assertSame('ana@example.com', $body['email']);

        $this->actingAs($admin)->from(route('resort-guru-owners.create'))
            ->post(route('resort-guru-owners.store'), ['name' => 'Ana', 'email' => 'taken@example.com', 'role' => 'traveler'])
            ->assertRedirect(route('resort-guru-owners.create'))
            ->assertSessionHasErrors('email');
        $this->actingAs($admin)->post(route('resort-guru-owners.store'), ['name' => 'Ana', 'email' => 'not-an-email', 'role' => 'traveler'])
            ->assertSessionHasErrors('email');
    }

    public function test_details_and_password_go_to_the_site(): void
    {
        Http::fake([
            self::SITE . '/axis/api/accounts/7' => Http::response(['ok' => true, 'account' => $this->account(['status' => 'suspended'])]),
            self::SITE . '/axis/api/accounts/7/password' => Http::response(['ok' => true, 'password' => 'Fresh-Pass-22']),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('resort-guru-owners.update'), ['id' => 7, 'name' => 'Nena S.', 'phone' => '0918', 'status' => 'suspended'])
            ->assertRedirect(route('resort-guru-owners.show', ['id' => 7]))
            ->assertSessionHas('success');
        $body = json_decode((string) $this->sent('POST', '/axis/api/accounts/7')[0]->body(), true);
        $this->assertSame(['name' => 'Nena S.', 'phone' => '0918', 'status' => 'suspended', 'by' => 'Test Admin'], $body);

        $res = $this->actingAs($admin)->postJson(route('resort-guru-owners.reset-password'), ['id' => 7])->assertOk()->json();
        $this->assertSame('Fresh-Pass-22', $res['temporary_password']);
        $this->actingAs($admin)->postJson(route('resort-guru-owners.reset-password'), ['id' => 7, 'password' => 'short'])->assertStatus(422);
    }
}
