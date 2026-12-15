<?php

namespace Tests\Feature\Dashboard;

use App\Services\Dashboard\DashboardReports;
use App\Support\RgDb;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard > Reports: every business at a glance (DashboardReports + /dashboard-reports-data).
 * NOW is 2026-12-15 10:00 (Manila); 30 days = Nov 16 to Dec 15, the period before = Oct 17 to Nov 15.
 */
class DashboardReportsTest extends DashboardTestCase
{
    private function seedEverything(int $me, int $other): void
    {
        // ---- E-commerce: two paid store orders (one later refunded), one waiting for a check, noise ----
        $this->ecomOrder('ORD-1', 1000, $this->ago(2));
        $refunded = $this->ecomOrder('ORD-2', 500, $this->ago(5), ['orderStatus' => 'refunded']);
        $this->refund($refunded, 500, $this->ago(4));
        $this->ecomOrder('ORD-3', 300, $this->ago(1), ['orderStatus' => 'pending', 'paymentVerificationStatus' => 'pending']);
        $this->ecomOrder('ORD-4', 2000, $this->ago(40));                                  // the period before
        $this->ecomOrder('ORD-5', 999, $this->ago(1), ['orderStatus' => 'cancelled']);   // not paid
        $this->ecomOrder('ORD-6', 777, $this->ago(1), ['deleteStatus' => 0]);            // deleted
        // ---- the ventures' copies in e-commerce ----
        $this->ecomOrder('SAL-abc', 250, $this->ago(3));                                  // Games
        $this->ecomOrder('STR-20261210-AB12', 1500, $this->ago(5));                       // Streamr
        $this->ecomOrder('STR-20261214-CD34', 1500, $this->ago(1), ['orderStatus' => null, 'paymentVerificationStatus' => 'pending']);
        $this->ecomOrder('MLY-000001', 399, $this->ago(2));                               // Meetly: counted from meetly_payments
        $this->ecomOrder('ANI-20250101-ABCD', 199, $this->ago(10));                       // anee.io's old checkout

        // ---- anee.io ----
        $this->aneeOrder(499, $this->ago(1));
        $this->aneeOrder(299, $this->ago(3));
        $this->aneeOrder(10, $this->ago(2), ['currency' => 'USD']);                       // no peso value: left out
        $this->aneeOrder(499, null);                                                       // in review
        $this->aneeOrder(499, $this->ago(35));                                             // the period before
        $this->aneeUser($this->ago(1));
        $this->aneeUser($this->ago(9));
        $this->aneeUser($this->ago(2), ['status' => 'pending']);                           // email not confirmed
        $this->aneeUser($this->ago(2), ['email' => 'technician@anee.io']);                // anee.io's own account
        $this->aneeUser($this->ago(50));
        DB::table('anisystem_subscriptions')->insert([
            ['userId' => 1, 'planName' => 'Pro', 'price' => 499, 'status' => 'active', 'expiresAt' => $this->ago(-20), 'deleteStatus' => 1],
            ['userId' => 2, 'planName' => 'Pro', 'price' => 499, 'status' => 'active', 'expiresAt' => $this->ago(3), 'deleteStatus' => 1],   // ended
            ['userId' => 3, 'planName' => 'Free week', 'price' => 0, 'status' => 'active', 'expiresAt' => $this->ago(-5), 'deleteStatus' => 1],
        ]);

        // ---- TouristGuidePh: UTC times from the site ----
        $this->inquiry('2026-12-14 20:00:00');               // Dec 15 04:00 Manila
        $this->inquiry('2026-12-10 03:00:00', 'new');        // waiting
        $this->inquiry('2026-12-11 03:00:00', 'spam');       // left out
        $this->inquiry('2026-11-15 17:00:00');               // Nov 16 01:00 Manila: the range's first day
        $this->inquiry('2026-11-15 15:00:00');               // Nov 15 23:00 Manila: the period before
        RgDb::table('rg_owners')->insert(['name' => 'Ana', 'email' => 'ana@example.test', 'created_at' => '2026-12-12 02:00:00', 'updated_at' => '2026-12-12 02:00:00']);
        RgDb::table('rg_gp_topups')->insert([
            ['owner_id' => 1, 'php_amount' => 500, 'gp_amount' => 500, 'status' => 'approved', 'reviewed_at' => $this->ago(2), 'created_at' => $this->ago(2)],
            ['owner_id' => 1, 'php_amount' => 200, 'gp_amount' => 200, 'status' => 'pending', 'reviewed_at' => null, 'created_at' => $this->ago(1)],
        ]);

        // ---- Games ----
        $this->gamePlayer($this->ago(1));
        $this->gamePlayer($this->ago(20));
        $this->gamePlayer($this->ago(45));
        DB::table('games_payments')->insert(['gameKey' => 'salpakan', 'checkoutToken' => 'tok-1', 'status' => 'review', 'totalPhp' => 99,
            'delete_status' => 'active', 'created_at' => $this->ago(1), 'updated_at' => $this->ago(1)]);

        // ---- Streamr ----
        $this->streamrClient($this->ago(3));
        $this->streamrClient($this->ago(12), ['subscriptionState' => 'expired']);
        $this->streamrClient($this->ago(4), ['role' => 'admin']);                           // Streamr's own admin

        // ---- Meetly ----
        $this->meetlyPayment(399, $this->ago(2));
        $this->meetlyPayment(3990, $this->ago(8));
        $this->meetlyPayment(399, null);                                                     // in review
        $this->meetlyClient($this->ago(2), ['plan' => 'pro']);
        $this->meetlyClient($this->ago(6));

        // ---- LinkedIn (per admin) ----
        $flow = $this->linkedinFlow($me);
        $this->linkedinRun($me, $flow, ['invitedAt' => $this->ago(10), 'connectedAt' => $this->ago(8)]);
        $this->linkedinRun($me, $flow, ['invitedAt' => $this->ago(9), 'connectedAt' => $this->ago(3), 'replyAt' => $this->ago(2)]);
        $this->linkedinRun($me, $flow, ['invitedAt' => $this->ago(4)]);
        $theirs = $this->linkedinFlow($other);
        foreach (range(1, 5) as $i) {
            $this->linkedinRun($other, $theirs, ['invitedAt' => $this->ago($i), 'connectedAt' => $this->ago($i)]);
        }

        // ---- Studio (per admin; followers are the companies' pages) ----
        DB::table('studio_brands')->insert(['brandKey' => 'aneeio', 'name' => 'anee.io', 'delete_status' => 'active']);
        $this->studioPost($me, $this->ago(2), 2);
        $this->studioPost($other, $this->ago(2), 3);
        $link = DB::table('studio_short_links')->insertGetId(['code' => 'abc', 'usersId' => $me, 'targetUrl' => 'https://anee.io', 'delete_status' => 'active']);
        DB::table('studio_link_clicks')->insert([
            ['linkId' => $link, 'clickedAt' => $this->ago(1), 'isBot' => false],
            ['linkId' => $link, 'clickedAt' => $this->ago(2), 'isBot' => false],
            ['linkId' => $link, 'clickedAt' => $this->ago(2), 'isBot' => true],
        ]);
        DB::table('studio_accounts')->insert(['id' => 1, 'brandId' => 1, 'platform' => 'facebook', 'delete_status' => 'active']);
        DB::table('studio_account_stats')->insert([
            ['accountId' => 1, 'platform' => 'facebook', 'statDate' => '2026-11-10', 'followers' => 100, 'delete_status' => 'active'],
            ['accountId' => 1, 'platform' => 'facebook', 'statDate' => '2026-11-20', 'followers' => 110, 'delete_status' => 'active'],
            ['accountId' => 1, 'platform' => 'facebook', 'statDate' => '2026-12-14', 'followers' => 125, 'delete_status' => 'active'],
        ]);

        // ---- Lead Finder (per admin) ----
        $a = $this->lead($me, $this->ago(6), 'replied');
        $b = $this->lead($me, $this->ago(6));
        $this->lead($me, $this->ago(1));
        $this->emailSent($me, $a, $this->ago(5));
        $this->emailSent($me, $a, $this->ago(3));
        $this->emailSent($me, $b, $this->ago(3), 'bounced');
        $c = $this->lead($other, $this->ago(6), 'replied');
        $this->emailSent($other, $c, $this->ago(2));
        $this->emailSent($other, $c, $this->ago(1));
    }

    private function report(int $userId, string $range = '30'): array
    {
        return (new DashboardReports($userId))->build($range);
    }

    private function section(array $r, string $key): array
    {
        foreach ($r['sections'] as $s) {
            if ($s['key'] === $key) {
                return $s;
            }
        }
        $this->fail('No section ' . $key);
    }

    private function tile(array $tiles, string $key): array
    {
        foreach ($tiles as $t) {
            if ($t['key'] === $key) {
                return $t;
            }
        }
        $this->fail('No tile ' . $key);
    }

    public function test_a_mixed_data_set_gives_the_right_numbers_per_business(): void
    {
        $me = $this->admin()->id;
        $other = $this->admin('other@example.test')->id;
        $this->seedEverything($me, $other);

        $r = $this->report($me);

        $this->assertSame('day', $r['range']['unit']);
        $this->assertSame('2026-11-16', $r['range']['from']);
        $this->assertSame('2026-12-15', $r['range']['to']);
        $this->assertCount(30, $r['labels']);
        $this->assertSame(DashboardReports::ORDER, array_column($r['sections'], 'key'));
        foreach ($r['sections'] as $s) {
            $this->assertTrue($s['ok'], $s['name'] . ' should load');
        }

        // E-commerce: venture orders left out; net = sales minus refunds
        $store = $this->section($r, 'store');
        $this->assertEqualsWithDelta(1000, $this->tile($store['tiles'], 'net')['value'], 0.001);
        $this->assertSame(2, $this->tile($store['tiles'], 'orders')['value']);
        $this->assertEqualsWithDelta(750, $this->tile($store['tiles'], 'average')['value'], 0.001);
        $this->assertEqualsWithDelta(500, $this->tile($store['tiles'], 'refunds')['value'], 0.001);
        $this->assertSame('warning', $this->tile($store['tiles'], 'orders')['status']);   // ORD-3 waits for a check
        $this->assertEqualsWithDelta(1500, array_sum($store['chart']['data']), 0.001);

        // anee.io: pesos only (the USD order is named, not added), plus the old ANI- order
        $anee = $this->section($r, 'anee');
        $this->assertEqualsWithDelta(997, $this->tile($anee['tiles'], 'money')['value'], 0.001);
        $this->assertSame(2, $this->tile($anee['tiles'], 'members')['value']);
        $this->assertSame(1, $this->tile($anee['tiles'], 'paying')['value']);
        $this->assertSame(1, $this->tile($anee['tiles'], 'review')['value']);
        $this->assertStringContainsString('USD', $anee['note']);
        $this->assertSame(2, array_sum($anee['chart']['data']));

        // TouristGuidePh: UTC moved to Philippine days (the Nov 15 23:00 one is in the period before)
        $tg = $this->section($r, 'tgph');
        $this->assertSame(3, $this->tile($tg['tiles'], 'inquiries')['value']);
        $this->assertSame(1, $r['sections'][1]['chart']['data'][0]);   // Nov 16 01:00 Manila
        $this->assertSame(1, end($tg['chart']['data']));               // Dec 15 04:00 Manila
        $this->assertSame(2, $this->tile($tg['tiles'], 'fresh')['value']);   // one new inquiry + one top-up
        $this->assertEqualsWithDelta(500, $this->tile($tg['tiles'], 'money')['value'], 0.001);

        // Games, Streamr, Meetly
        $games = $this->section($r, 'games');
        $this->assertEqualsWithDelta(250, $this->tile($games['tiles'], 'money')['value'], 0.001);
        $this->assertSame(2, $this->tile($games['tiles'], 'players')['value']);
        $this->assertSame(1, $this->tile($games['tiles'], 'review')['value']);
        $streamr = $this->section($r, 'streamr');
        $this->assertEqualsWithDelta(1500, $this->tile($streamr['tiles'], 'money')['value'], 0.001);
        $this->assertSame(1, $this->tile($streamr['tiles'], 'active')['value']);
        $this->assertSame(2, $this->tile($streamr['tiles'], 'clients')['value']);
        $this->assertSame(1, $this->tile($streamr['tiles'], 'review')['value']);
        $meetly = $this->section($r, 'meetly');
        $this->assertEqualsWithDelta(4389, $this->tile($meetly['tiles'], 'money')['value'], 0.001);
        $this->assertSame(1, $this->tile($meetly['tiles'], 'paying')['value']);
        $this->assertSame(2, $this->tile($meetly['tiles'], 'clients')['value']);
        $this->assertSame(1, $this->tile($meetly['tiles'], 'review')['value']);

        // LinkedIn, Studio, Lead Finder: this admin's own
        $li = $this->section($r, 'linkedin');
        $this->assertSame(3, $this->tile($li['tiles'], 'invites')['value']);
        $this->assertSame(2, $this->tile($li['tiles'], 'accepted')['value']);
        $this->assertEqualsWithDelta(66.7, $this->tile($li['tiles'], 'accepted')['rate'], 0.01);
        $this->assertSame(1, $this->tile($li['tiles'], 'replies')['value']);
        $studio = $this->section($r, 'studio');
        $this->assertSame(2, $this->tile($studio['tiles'], 'published')['value']);
        $this->assertSame(2, $this->tile($studio['tiles'], 'clicks')['value']);
        $this->assertSame(25, $this->tile($studio['tiles'], 'followers')['value']);
        $lf = $this->section($r, 'leadfinder');
        $this->assertSame(3, $this->tile($lf['tiles'], 'sent')['value']);
        $this->assertSame(1, $this->tile($lf['tiles'], 'replied')['value']);
        $this->assertEqualsWithDelta(50, $this->tile($lf['tiles'], 'replied')['rate'], 0.01);
        $this->assertSame(3, $this->tile($lf['tiles'], 'found')['value']);
    }

    public function test_money_adds_up_per_business_and_in_total(): void
    {
        $me = $this->admin()->id;
        $this->seedEverything($me, $this->admin('other@example.test')->id);

        $r = $this->report($me);
        $totals = array_column($r['money']['totals'], 'amount', 'key');
        $this->assertEqualsWithDelta(997, $totals['anee'], 0.001);
        $this->assertEqualsWithDelta(500, $totals['tgph'], 0.001);
        $this->assertEqualsWithDelta(250, $totals['games'], 0.001);
        $this->assertEqualsWithDelta(1500, $totals['streamr'], 0.001);
        $this->assertEqualsWithDelta(4389, $totals['meetly'], 0.001);
        $this->assertEqualsWithDelta(1500, $totals['store'], 0.001);
        $this->assertSame(['meetly', 'streamr', 'store', 'anee', 'tgph', 'games'], array_column($r['money']['totals'], 'key'));   // largest first

        // every business's day series adds up to its total, and the tile is the sum of all
        foreach ($r['money']['series'] as $key => $series) {
            $this->assertEqualsWithDelta($totals[$key], array_sum($series), 0.001, $key);
        }
        $money = $this->tile($r['kpis'], 'money');
        $this->assertEqualsWithDelta(9136, $money['value'], 0.001);
        $this->assertEqualsWithDelta(9136, array_sum($money['spark']), 0.001);
        $this->assertSame('up', $money['change']['dir']);   // 2,499 in the 30 days before
        $this->assertEqualsWithDelta(265.6, $money['change']['pct'], 0.05);
        $this->assertSame(10, $this->tile($r['kpis'], 'paid')['value']);
        $this->assertSame(9, $this->tile($r['kpis'], 'signups')['value']);
        $this->assertSame(7, $this->tile($r['kpis'], 'waiting')['value']);
        $this->assertEqualsWithDelta(500, $r['money']['refunds'], 0.001);
        $this->assertSame(DashboardReports::MONEY, $r['colorOrder']);
    }

    public function test_the_range_filter_and_all_by_week(): void
    {
        $me = $this->admin()->id;
        $this->seedEverything($me, $this->admin('other@example.test')->id);

        $week = $this->report($me, '7');
        $this->assertCount(7, $week['labels']);
        $this->assertSame('2026-12-09', $week['range']['from']);
        $totals = array_column($week['money']['totals'], 'amount', 'key');
        $this->assertEqualsWithDelta(1500, $totals['store'], 0.001);   // ORD-1 (2 days) + ORD-2 (5 days)
        $this->assertEqualsWithDelta(798, $totals['anee'], 0.001);     // the ANI- order (10 days) is out
        $this->assertEqualsWithDelta(399, $totals['meetly'], 0.001);   // the 8-day one is out

        $quarter = $this->report($me, '90');
        $this->assertCount(90, $quarter['labels']);
        $this->assertSame('day', $quarter['range']['unit']);
        $this->assertEqualsWithDelta(3500, array_column($quarter['money']['totals'], 'amount', 'key')['store'], 0.001);

        // "All" starts at the first record; past 90 days it is counted by week (Monday first)
        $this->ecomOrder('ORD-OLD', 800, $this->ago(200));
        $all = $this->report($me, 'all');
        $this->assertSame('week', $all['range']['unit']);
        $this->assertSame('2026-05-29', $all['range']['from']);
        $this->assertNull($all['range']['before']);
        $this->assertNull($this->tile($all['kpis'], 'money')['change']);
        $this->assertSame('2026-05-25', $all['keys'][0]);              // the Monday of that week
        $this->assertSame('2026-12-14', end($all['keys']));
        $this->assertCount(30, $all['labels']);
        $this->assertEqualsWithDelta(4300, array_sum($all['money']['series']['store']), 0.001);
        $this->assertEqualsWithDelta(800, $all['money']['series']['store'][0], 0.001);

        // and it is capped
        $this->ecomOrder('ORD-ANCIENT', 100, $this->ago(1000));
        $capped = $this->report($me, 'all');
        $this->assertSame(DashboardReports::MAX_DAYS, $capped['range']['days']);
    }

    public function test_another_admins_numbers_are_not_shown(): void
    {
        $me = $this->admin()->id;
        $other = $this->admin('other@example.test')->id;
        $this->seedEverything($me, $other);

        $theirs = $this->report($other);
        $this->assertSame(5, $this->tile($this->section($theirs, 'linkedin')['tiles'], 'invites')['value']);
        $this->assertSame(3, $this->tile($this->section($theirs, 'studio')['tiles'], 'published')['value']);
        $this->assertSame(0, $this->tile($this->section($theirs, 'studio')['tiles'], 'clicks')['value']);
        $this->assertSame(2, $this->tile($this->section($theirs, 'leadfinder')['tiles'], 'sent')['value']);
        // the business-wide parts are the same for both
        $mine = $this->report($me);
        $this->assertSame($mine['money']['totals'], $theirs['money']['totals']);
        $this->assertSame(25, $this->tile($this->section($theirs, 'studio')['tiles'], 'followers')['value']);
    }

    public function test_an_empty_database_gives_empty_states_not_errors(): void
    {
        $r = $this->report($this->admin()->id);

        foreach ($r['sections'] as $s) {
            $this->assertTrue($s['ok'], $s['name']);
            $this->assertSame(0, array_sum($s['chart']['data']), $s['name']);
            $this->assertNotSame('', $s['chart']['hint']);
        }
        $this->assertSame(0.0, (float) $this->tile($r['kpis'], 'money')['value']);
        $this->assertSame('same', $this->tile($r['kpis'], 'money')['change']['dir']);
        $this->assertSame('good', $this->tile($r['kpis'], 'waiting')['status']);
        $this->assertSame([], $r['money']['notes']);

        $all = $this->report($this->admin()->id, 'all');   // nothing recorded: "All" shows the last 30 days
        $this->assertSame(30, $all['range']['days']);
    }

    public function test_one_missing_table_only_breaks_its_own_section(): void
    {
        $me = $this->admin()->id;
        $this->seedEverything($me, $this->admin('other@example.test')->id);
        Schema::drop('games_players');
        RgDb::schema()->drop('rg_business_inquiries');

        $r = $this->report($me);
        $this->assertFalse($this->section($r, 'games')['ok']);
        $this->assertFalse($this->section($r, 'tgph')['ok']);
        $this->assertArrayNotHasKey('tiles', $this->section($r, 'games'));
        foreach (['anee', 'streamr', 'meetly', 'linkedin', 'studio', 'leadfinder', 'store'] as $key) {
            $this->assertTrue($this->section($r, $key)['ok'], $key);
        }
        $this->assertStringContainsString('TouristGuidePh, Games', implode(' ', $r['money']['notes']));
        $this->assertNotContains('games', array_column($r['money']['totals'], 'key'));
        $this->assertEqualsWithDelta(9136 - 250 - 500, $this->tile($r['kpis'], 'money')['value'], 0.001);
    }

    public function test_the_endpoint_answers_caches_and_refuses_guests(): void
    {
        $this->getJson('/dashboard-reports-data?range=30')->assertStatus(401);
        $this->get('/dashboard-reports-data?range=30')->assertRedirect();

        $admin = $this->admin();
        $this->seedEverything($admin->id, $this->admin('other@example.test')->id);
        $this->actingAs($admin)->getJson('/dashboard-reports-data?range=nope')->assertStatus(422);

        $first = $this->actingAs($admin)->getJson('/dashboard-reports-data?range=30')->assertOk()->assertJsonPath('success', true);
        $this->assertFalse($first->json('data.updated.cached'));
        $this->assertSame(9, count($first->json('data.sections')));

        $this->ecomOrder('ORD-NEW', 1000, $this->ago(0));
        $again = $this->actingAs($admin)->getJson('/dashboard-reports-data?range=30')->assertOk();
        $this->assertTrue($again->json('data.updated.cached'));
        $this->assertEqualsWithDelta(9136, $again->json('data.kpis.0.value'), 0.001);   // from the cache

        $fresh = $this->actingAs($admin)->getJson('/dashboard-reports-data?range=30&refresh=1')->assertOk();
        $this->assertFalse($fresh->json('data.updated.cached'));
        $this->assertEqualsWithDelta(10136, $fresh->json('data.kpis.0.value'), 0.001);
    }

    public function test_the_query_count_stays_small(): void
    {
        $me = $this->admin()->id;
        $this->seedEverything($me, $this->admin('other@example.test')->id);

        DB::enableQueryLog();
        $this->report($me, '30');
        $n = count(DB::getQueryLog());
        DB::flushQueryLog();
        $this->report($me, 'all');
        $all = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(35, $n, 'queries for 30 days');
        $this->assertLessThanOrEqual(37, $all, 'queries for all');
    }

    public function test_the_dashboard_has_the_two_tabs(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/dashboard')->assertOk()
            ->assertSee('id="tabOverviewBtn"', false)
            ->assertSee('id="tabReportsBtn"', false)
            ->assertSee('id="dashReports"', false)
            ->assertSee(json_encode(route('dashboard.reports-data')), false)
            ->assertSee('<div class="tab-pane active" id="tabOverview"', false);

        $this->actingAs($admin)->get('/dashboard?tab=reports')->assertOk()
            ->assertSee('<div class="tab-pane active" id="tabReports"', false)
            ->assertSee('axis-charts/axis-charts.css', false);
    }
}
