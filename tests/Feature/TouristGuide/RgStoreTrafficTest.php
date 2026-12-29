<?php

namespace Tests\Feature\TouristGuide;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** TouristGuidePh > Store traffic: the store owners' business pages, read from the site's /bh/api/stores and /bh/api/store. */
class RgStoreTrafficTest extends TouristGuideTestCase
{
    private function row(array $over = []): array
    {
        return $over + [
            'id' => 11, 'name' => 'Kusina ni Nena', 'slug' => 'kusina-ni-nena', 'path' => '/business/kusina-ni-nena', 'url' => self::SITE . '/business/kusina-ni-nena',
            'type' => 'Restaurant', 'place' => 'Alaminos City, Pangasinan', 'status' => 'published', 'published_at' => '2026-12-20T03:00:00+00:00', 'created_at' => '2026-12-19T03:00:00+00:00',
            'owner' => ['id' => 7, 'name' => 'Nena Store', 'email' => 'nena@example.com'],
            'views' => 120, 'visitors' => 80, 'avg_s' => 42, 'avg_scroll' => 61.5,
            'impressions' => 900, 'clicks' => 45, 'page_views' => 100, 'contact_call' => 6, 'contact_website' => 0, 'contact_facebook' => 3, 'contact_directions' => 4, 'contact_email' => 1, 'trip_adds' => 2,
            'contacts' => 14, 'ctr' => 5.0,
        ];
    }

    private function list(array $rows, array $over = []): array
    {
        return $over + [
            'ok' => true, 'meta' => ['from' => '2026-12-03', 'to' => '2026-12-30', 'tz' => 'Asia/Manila'],
            'rows' => $rows, 'total' => count($rows), 'page' => 1, 'per' => 50, 'sort' => 'views', 'dir' => 'desc',
            'totals' => ['stores' => count($rows), 'published' => count($rows), 'owners' => 1, 'views' => 120, 'visitors' => 80, 'page_views' => 100, 'contacts' => 14, 'impressions' => 900, 'clicks' => 45, 'trip_adds' => 2],
            'owner' => null, 'ready' => true, 'capped' => false,
        ];
    }

    private function counts(array $over = []): array
    {
        return $over + ['impressions' => 0, 'clicks' => 0, 'page_views' => 0, 'contact_call' => 0, 'contact_website' => 0, 'contact_facebook' => 0, 'contact_directions' => 0, 'contact_email' => 0, 'trip_adds' => 0, 'contacts' => 0, 'ctr' => 0.0];
    }

    private function store(array $over = []): array
    {
        $hours = array_fill(0, 7, array_fill(0, 24, 0));
        $hours[6][1] = 5;
        return $over + [
            'ok' => true,
            'meta' => ['from' => '2026-12-03', 'to' => '2026-12-30', 'tz' => 'Asia/Manila', 'path' => '/business/kusina-ni-nena'],
            'store' => [
                'id' => 11, 'name' => 'Kusina ni Nena', 'slug' => 'kusina-ni-nena', 'path' => '/business/kusina-ni-nena', 'url' => self::SITE . '/business/kusina-ni-nena',
                'type' => 'Restaurant', 'place' => 'Alaminos City, Pangasinan', 'status' => 'published', 'hidden_reason' => null,
                'published_at' => '2026-12-20T03:00:00+00:00', 'created_at' => '2026-12-19T03:00:00+00:00', 'updated_at' => '2026-12-20T03:00:00+00:00',
                'cover' => null, 'products' => 4, 'photos' => 6, 'videos' => 0,
                'owner' => ['id' => 7, 'name' => 'Nena Store', 'email' => 'nena@example.com'],
            ],
            'stats' => [
                'totals' => $this->counts(['impressions' => 900, 'clicks' => 45, 'page_views' => 100, 'contact_call' => 6, 'contact_facebook' => 3, 'contact_directions' => 4, 'contact_email' => 1, 'trip_adds' => 2, 'contacts' => 14, 'ctr' => 5.0]),
                'days' => [['d' => '2026-12-29'] + $this->counts(['contacts' => 3, 'clicks' => 4]), ['d' => '2026-12-30'] + $this->counts()],
                'surfaces' => [],
            ],
            'previous' => ['from' => '2026-11-05', 'to' => '2026-12-02', 'views' => 60, 'visitors' => 40, 'avg_s' => 30] + $this->counts(['contacts' => 7, 'impressions' => 400]),
            'shown_on' => [
                'guides' => [
                    ['page_id' => 5, 'title' => 'Where to Eat in Alaminos', 'path' => '/where-to-eat-in-alaminos', 'url' => self::SITE . '/where-to-eat-in-alaminos', 'live' => true, 'placed' => true, 'score' => 90, 'source' => 'ai', 'reason' => 'A carinderia in town', 'impressions' => 800, 'clicks' => 40, 'ctr' => 5.0],
                    ['page_id' => 6, 'title' => 'Old guide', 'path' => '/old-guide', 'url' => self::SITE . '/old-guide', 'live' => true, 'placed' => false, 'score' => 0, 'source' => '', 'reason' => null, 'impressions' => 100, 'clicks' => 5, 'ctr' => 5.0],
                ],
                'trips' => [['province' => 'Pangasinan', 'places' => ['Trip builder: Alaminos City'], 'placed' => true, 'impressions' => 50, 'clicks' => 3, 'trip_adds' => 2]],
            ],
            'paths' => ['/business/kusina-ni-nena', '/where-to-eat-in-alaminos', '/old-guide'],
            'title' => 'Kusina ni Nena',
            'kpis' => ['views' => 120, 'visitors' => 80, 'sessions' => 95, 'new_visitors' => 60, 'returning_visitors' => 20, 'member_sessions' => 9, 'avg_s' => 42, 'avg_scroll' => 61.5,
                'read_rate' => 38.5, 'entries' => 70, 'bounce_rate' => 30.0, 'clicks' => 150, 'clicks_per_view' => 1.25, 'interest' => 55],
            'capped' => false,
            'days' => [['d' => '2026-12-29', 'views' => 10, 'visitors' => 8], ['d' => '2026-12-30', 'views' => 5, 'visitors' => 4]],
            'hours' => $hours,
            'who' => [
                'countries' => [['k' => 'PH', 'n' => 80, 'share' => 84.2], ['k' => 'US', 'n' => 10, 'share' => 10.5], ['k' => null, 'n' => 5, 'share' => 5.3]],
                'devices' => [['k' => 'mobile', 'n' => 85, 'share' => 89.5], ['k' => 'desktop', 'n' => 10, 'share' => 10.5]],
                'browsers' => [['k' => 'Chrome', 'n' => 70, 'share' => 73.7]],
                'os' => [['k' => 'Android', 'n' => 70, 'share' => 73.7]],
                'new' => ['new' => 70, 'returning' => 25],
                'members' => ['members' => 9, 'guests' => 86],
            ],
            'sources' => [['source' => 'search', 'name' => 'Google', 'n' => 50, 'share' => 52.6], ['source' => 'social', 'name' => 'Facebook', 'n' => 30, 'share' => 31.6]],
            'referrers' => [['k' => 'm.facebook.com', 'n' => 30, 'share' => 31.6]],
            'campaigns' => [],
            'came_from' => ['straight' => 70, 'rows' => [['path' => '/where-to-eat-in-alaminos', 'title' => 'Where to Eat in Alaminos', 'n' => 40]]],
            'went_next' => ['left' => 90, 'rows' => [['path' => '/', 'title' => 'TouristGuide.ph', 'n' => 20]]],
            'reach' => [['pct' => 25, 'share' => 90.0], ['pct' => 50, 'share' => 70.0], ['pct' => 75, 'share' => 40.0], ['pct' => 90, 'share' => 25.0], ['pct' => 100, 'share' => 10.0]],
            'events' => [['name' => 'contact_click', 'label' => 'Call', 'n' => 6, 'sessions' => 6]],
            'elements' => ['total' => 150, 'rows' => [['sel' => 'a.call', 'text' => 'Call now', 'href' => 'tel:0917', 'tag' => 'a', 'n' => 30, 'rage' => 0, 'share' => 20.0]]],
        ];
    }

    private function sent(string $path): array
    {
        return collect(Http::recorded())
            ->filter(fn ($p) => parse_url($p[0]->url(), PHP_URL_PATH) === $path)
            ->map(fn ($p) => $p[0])
            ->values()
            ->all();
    }

    public function test_guests_cannot_open_the_pages(): void
    {
        Http::fake();
        $this->get(route('resort-guru-store-traffic.index'))->assertRedirect(route('login'));
        $this->get(route('resort-guru-store-traffic.show', ['id' => 11]))->assertRedirect(route('login'));
        $this->get(route('resort-guru-store-traffic.heatmap', ['id' => 11, 'path' => '/business/x']))->assertRedirect(route('login'));
        $this->get(route('resort-guru-store-traffic.visit', ['id' => 11, 'visit' => 3]))->assertRedirect(route('login'));
        Http::assertNothingSent();
    }

    public function test_the_list_shows_every_store_with_its_numbers(): void
    {
        Http::fake([self::SITE . '/bh/api/stores*' => Http::response($this->list([$this->row(), $this->row(['id' => 12, 'name' => 'Bahay Kubo Inn', 'status' => 'draft', 'views' => 0])]))]);

        $this->actingAs($this->admin())->get(route('resort-guru-store-traffic.index', ['q' => 'kusina', 'status' => 'nope', 'sort' => 'contacts', 'range' => '7']))
            ->assertOk()
            ->assertSee('Store traffic')
            ->assertSee('Kusina ni Nena')
            ->assertSee('Bahay Kubo Inn')
            ->assertSee('/business/kusina-ni-nena')
            ->assertSee('Nena Store')
            ->assertSee('Draft')
            ->assertSee('Contact taps')
            ->assertSee(route('resort-guru-store-traffic.show', ['id' => 11, 'range' => '7']));

        $req = $this->sent('/bh/api/stores')[0];
        $this->assertSame('test-insights-key', $req->header('X-RG-Insights-Key')[0]);
        $this->assertSame('kusina', $req['q']);
        $this->assertSame('contacts', $req['sort']);
        $this->assertArrayNotHasKey('status', $req->data(), 'an unknown status is not sent');
        $this->assertSame(now('Asia/Manila')->subDays(6)->toDateString(), $req['from']);
    }

    public function test_one_owners_stores(): void
    {
        Http::fake([self::SITE . '/bh/api/stores*' => Http::response($this->list([$this->row()], ['owner' => ['id' => 7, 'name' => 'Nena Store', 'email' => 'nena@example.com']]))]);

        $this->actingAs($this->admin())->get(route('resort-guru-store-traffic.index', ['owner' => 7]))
            ->assertOk()
            ->assertSee('The stores of')
            ->assertSee('Open the client')
            ->assertSee(route('resort-guru-owners.show', ['id' => 7]), false);
        $this->assertSame('7', (string) $this->sent('/bh/api/stores')[0]['owner']);
    }

    public function test_the_list_says_why_the_site_could_not_be_read(): void
    {
        Http::fake([self::SITE . '/*' => Http::response(['ok' => false, 'message' => 'Unauthorized'], 401)]);
        $this->actingAs($this->admin())->get(route('resort-guru-store-traffic.index'))
            ->assertOk()->assertSee('No numbers from')->assertSee('refused the key');
    }

    public function test_a_store_shows_who_visits_where_they_came_from_and_where_it_is_shown(): void
    {
        Http::fake([
            self::SITE . '/bh/api/store?*' => Http::response($this->store()),
            self::SITE . '/bh/api/stores*' => Http::response($this->list([$this->row(), $this->row(['id' => 12, 'name' => 'Nena Pasalubong'])])),
        ]);

        $this->actingAs($this->admin())->get(route('resort-guru-store-traffic.show', ['id' => 11]))
            ->assertOk()
            ->assertSee('Kusina ni Nena')
            ->assertSee('Nena Store')
            ->assertSee(route('resort-guru-owners.show', ['id' => 7]), false)
            ->assertSee('Nena Pasalubong', false)                    // the owner's other store in the picker
            ->assertSee('Who visits')
            ->assertSee('Philippines')
            ->assertSee('United States')
            ->assertSee('Unknown')
            ->assertSee('Phone')
            ->assertSee('Signed in to the site')
            ->assertSee('Google')
            ->assertSee('m.facebook.com')
            ->assertSee('Came straight to this page')
            ->assertSee('Where to Eat in Alaminos')
            ->assertSee('Left the site')
            ->assertSee('Busiest: Saturdays at 1 am')
            ->assertSee('Call now')
            ->assertSee('Not there now')
            ->assertSee('Pangasinan')
            ->assertSee('Facebook or Messenger')
            ->assertSee('+100%')                                     // visitors against the days before
            ->assertSee('stDaily', false);
        $this->assertSame('11', (string) $this->sent('/bh/api/store')[0]['id']);
        $this->assertSame('7', (string) $this->sent('/bh/api/stores')[0]['owner']);
    }

    public function test_a_store_that_is_gone(): void
    {
        Http::fake([self::SITE . '/bh/api/store?*' => Http::response(['ok' => true, 'missing' => true])]);
        $this->actingAs($this->admin())->get(route('resort-guru-store-traffic.show', ['id' => 99]))
            ->assertOk()->assertSee('not on the site any more')->assertDontSee('Who visits');
    }

    public function test_the_heatmap_is_only_for_the_store_page_and_its_guides(): void
    {
        Http::fake([
            self::SITE . '/bh/api/store?*' => Http::response($this->store()),
            self::SITE . '/bh/api/stores*' => Http::response($this->list([$this->row()])),
            self::SITE . '/bh/api/heatmap*' => Http::response(['ok' => true, 'views' => 30, 'points' => [], 'by_device' => ['mobile' => 30]]),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('resort-guru-store-traffic.show', ['id' => 11, 'tab' => 'heatmap', 'path' => '/somewhere-else']))
            ->assertOk()
            ->assertSee('The store&#039;s page', false)
            ->assertSee('Guide: Where to Eat in Alaminos')
            ->assertSee('"\/business\/kusina-ni-nena"', false)         // an address that is not the store's falls back to its page
            ->assertSee('"mobile"', false);                            // its busiest device first

        $this->actingAs($admin)->getJson(route('resort-guru-store-traffic.heatmap', ['id' => 11, 'path' => '/where-to-eat-in-alaminos', 'device' => 'mobile']))
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('data.views', 30);
        $this->assertSame('/where-to-eat-in-alaminos', $this->sent('/bh/api/heatmap')[0]['path']);

        $this->actingAs($admin)->getJson(route('resort-guru-store-traffic.heatmap', ['id' => 11, 'path' => '/admin']))
            ->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertCount(1, $this->sent('/bh/api/heatmap'), 'nothing asked of the site for another page');
    }

    public function test_the_visits_and_one_visit(): void
    {
        $session = ['id' => 3, 'vid' => 'abc123', 'is_new' => 0, 'started_at' => '2026-12-29 02:00:00', 'last_at' => '2026-12-29 02:10:00', 'landing_path' => '/where-to-eat-in-alaminos',
            'source' => 'search', 'source_name' => 'Google', 'referrer_host' => 'www.google.com', 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null,
            'device' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome', 'country' => 'PH', 'lang' => 'en', 'screen_w' => 390, 'member' => 1, 'views' => 2, 'engaged_s' => 95, 'events' => 1];
        Http::fake([
            self::SITE . '/bh/api/store?*' => Http::response($this->store()),
            self::SITE . '/bh/api/stores*' => Http::response($this->list([$this->row()])),
            self::SITE . '/bh/api/sessions*' => Http::response(['ok' => true, 'meta' => [], 'rows' => [$session + ['paths' => ['/where-to-eat-in-alaminos', '/business/kusina-ni-nena']]], 'total' => 1, 'page' => 1, 'per' => 30]),
            self::SITE . '/bh/api/session?id=3' => Http::response(['ok' => true, 'session' => $session, 'views' => [
                ['id' => 1, 'seq' => 1, 'path' => '/where-to-eat-in-alaminos', 'title' => 'Where to Eat in Alaminos', 'page_type' => 'guide', 'created_at' => '2026-12-29 02:00:00', 'updated_at' => null, 'engaged_s' => 30, 'scroll_pct' => 70, 'clicks' => 1, 'device' => 'mobile', 'vw' => 390, 'load_ms' => 900, 'sections' => []],
                ['id' => 2, 'seq' => 2, 'path' => '/business/kusina-ni-nena', 'title' => 'Kusina ni Nena', 'page_type' => 'business', 'created_at' => '2026-12-29 02:01:00', 'updated_at' => null, 'engaged_s' => 65, 'scroll_pct' => 90, 'clicks' => 2, 'device' => 'mobile', 'vw' => 390, 'load_ms' => 800, 'sections' => [['Menu', 40, 1]]],
            ], 'events' => [['view_id' => 2, 'name' => 'contact_click', 'label' => 'Call', 'value' => null, 'created_at' => '2026-12-29 02:02:00']],
                'clicks' => [['view_id' => 2, 'text' => 'Call now', 'href' => 'tel:0917', 'tag' => 'a', 'rage' => 0, 'created_at' => '2026-12-29 02:02:00']],
                'history' => [['id' => 3, 'started_at' => '2026-12-29 02:00:00', 'landing_path' => '/where-to-eat-in-alaminos', 'source' => 'search', 'source_name' => 'Google', 'views' => 2, 'engaged_s' => 95]]]),
            self::SITE . '/bh/api/session?id=4' => Http::response(['ok' => true, 'session' => ['id' => 4] + $session, 'views' => [['id' => 9, 'seq' => 1, 'path' => '/', 'title' => 'Home', 'created_at' => '2026-12-29 02:00:00', 'engaged_s' => 3, 'scroll_pct' => 5, 'clicks' => 0, 'sections' => []]], 'events' => [], 'clicks' => [], 'history' => []]),
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('resort-guru-store-traffic.show', ['id' => 11, 'tab' => 'visits', 'device' => 'mobile', 'country' => 'ph', 'source' => 'bogus']))
            ->assertOk()
            ->assertSee('Back again')
            ->assertSee('Signed in')
            ->assertSee('#abc123')
            ->assertSee('Philippines')
            ->assertSee(route('resort-guru-store-traffic.visit', ['id' => 11, 'visit' => 3]));
        $req = $this->sent('/bh/api/sessions')[0];
        $this->assertSame('/business/kusina-ni-nena', $req['path']);
        $this->assertSame('mobile', $req['device']);
        $this->assertSame('PH', $req['country']);
        $this->assertArrayNotHasKey('source', $req->data());

        $this->actingAs($admin)->get(route('resort-guru-store-traffic.visit', ['id' => 11, 'visit' => 3]))
            ->assertOk()
            ->assertSee('Visit #3')
            ->assertSee('What they did, step by step')
            ->assertSee('this store')
            ->assertSee('Phone or email link')
            ->assertSee('Call now')
            ->assertSee('Menu · 40s');

        $this->actingAs($admin)->get(route('resort-guru-store-traffic.visit', ['id' => 11, 'visit' => 4]))
            ->assertOk()
            ->assertSee('did not open this store')
            ->assertDontSee('What they did, step by step');
    }

    public function test_the_client_page_links_to_the_store_traffic(): void
    {
        Http::fake([self::SITE . '/axis/api/accounts/7' => Http::response(['ok' => true, 'account' => [
            'id' => 7, 'name' => 'Nena Store', 'email' => 'nena@example.com', 'phone' => null, 'status' => 'active', 'role' => 'business', 'signupMethod' => 'password',
            'google' => false, 'businessEnabledAt' => null, 'lastLoginAt' => null, 'createdAt' => null, 'trips' => 0, 'admin' => null,
            'adminUrl' => self::SITE . '/admin', 'loginUrl' => self::SITE . '/login',
            'businessList' => [
                ['id' => 11, 'name' => 'Kusina ni Nena', 'type' => 'Restaurant', 'place' => '', 'status' => 'published', 'hiddenReason' => null, 'hiddenByRole' => false, 'url' => self::SITE . '/business/kusina-ni-nena', 'updatedAt' => null],
                ['id' => 12, 'name' => 'Nena Pasalubong', 'type' => 'Store', 'place' => '', 'status' => 'draft', 'hiddenReason' => null, 'hiddenByRole' => false, 'url' => self::SITE . '/business/nena-pasalubong', 'updatedAt' => null],
            ],
        ]])]);

        $this->actingAs($this->admin())->get(route('resort-guru-owners.show', ['id' => 7]))
            ->assertOk()
            ->assertSee(route('resort-guru-store-traffic.index', ['owner' => 7]), false)
            ->assertSee(route('resort-guru-store-traffic.show', ['id' => 12]), false);
    }
}
