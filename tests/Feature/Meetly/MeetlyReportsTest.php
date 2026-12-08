<?php

namespace Tests\Feature\Meetly;

use App\Models\MeetlyClient;
use App\Services\Meetly\MeetlyTime;

/**
 * Meetly > Sales report (numbers and the CSV, safe to open in a spreadsheet)
 * and Meetly > Subscriptions (running, ending soon, lapsed).
 */
class MeetlyReportsTest extends MeetlyTestCase
{
    public function test_the_sales_report_page_and_its_csv(): void
    {
        $starter = ['type' => 'plan', 'plan' => 'starter', 'months' => 1];
        $this->upsertClient('u_123')->assertOk();
        $this->reading = $this->goodReading(200.0);
        $this->payGcash($this->checkoutToken($starter, 'u_123'))->assertOk()->assertJsonPath('data.status', 'paid');
        $this->upsertClient('u_456', 'free', ['name' => '=HYPERLINK("http://x.test")', 'email' => 'ben@example.ph'])->assertOk();
        $token = (string) $this->postCheckout($starter, 'u_456', ['name' => '=HYPERLINK("http://x.test")', 'email' => 'ben@example.ph'])
            ->assertOk()->json('data.token');
        $this->reading = $this->goodReading(200.0, ['referenceNumber' => '2023 796 539709']);
        $this->payGcash($token, ['reference' => '2023 796 539709'], $this->receiptBytes('ben'))->assertOk()->assertJsonPath('data.status', 'paid');
        $admin = $this->admin();
        $today = MeetlyTime::now()->format('Y-m-d');

        $this->actingAs($admin)->get(route('meetly-reports.sales'))->assertOk()
            ->assertSee('Sales report')->assertSee('₱400.00')->assertSee('2 paid orders')->assertSee('Starter plan')->assertSee('Download CSV')
            ->assertSee('saas-meetly-sales', false);
        $this->actingAs($admin)->get(route('meetly-reports.sales', ['from' => '2020-01-01', 'to' => '2020-01-31', 'group' => 'month']))->assertOk()
            ->assertSee('No sales between 2020-01-01 and 2020-01-31');

        $csv = $this->actingAs($admin)->get(route('meetly-reports.sales-export', ['from' => $today, 'to' => $today]))->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringContainsString('meetly-sales-'.$today.'-to-'.$today.'.csv', (string) $csv->headers->get('Content-Disposition'));
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim(substr($csv->streamedContent(), 3)))));
        $this->assertSame(['Date (Manila)', 'Status', 'Item type', 'Item', 'Meetly ref', 'Name', 'Email', 'Method', 'Reference', 'Amount', 'Currency'], $rows[0]);
        $this->assertCount(3, $rows);
        $names = array_column(array_slice($rows, 1), 5);
        $this->assertContains("'=HYPERLINK(\"http://x.test\")", $names);
        $this->assertSame(['paid', 'plan', 'GCash', '200', 'PHP'], [$rows[1][1], $rows[1][2], $rows[1][7], $rows[1][9], $rows[1][10]]);
    }

    public function test_subscriptions_show_running_ending_and_lapsed_plans(): void
    {
        $this->upsertClient('u_run', 'starter', ['name' => 'Running Rita', 'planEndsAt' => now('Asia/Manila')->addMonth()->toIso8601String()])->assertOk();
        $this->upsertClient('u_end', 'business', ['name' => 'Ending Ed', 'planEndsAt' => now('Asia/Manila')->addDays(3)->toIso8601String()])->assertOk();
        $this->upsertClient('u_old', 'pro', ['name' => 'Lapsed Lou', 'planEndsAt' => now('Asia/Manila')->subDays(10)->toIso8601String()])->assertOk();
        $this->upsertClient('u_free', 'free', ['name' => 'Free Fay'])->assertOk();
        $this->reading = $this->goodReading(200.0);
        $this->payGcash($this->checkoutToken(['type' => 'plan', 'plan' => 'starter', 'months' => 1], 'u_run'))->assertOk()->assertJsonPath('data.status', 'paid');
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('meetly-subscriptions.index'))->assertOk()
            ->assertSee('Running Rita')->assertSee('Ending Ed')->assertDontSee('Lapsed Lou')->assertDontSee('Free Fay')
            ->assertSee('₱200.00')->assertSee('saas-meetly-subscriptions', false);
        $this->actingAs($admin)->get(route('meetly-subscriptions.index', ['view' => 'expiring']))->assertOk()
            ->assertSee('Ending Ed')->assertDontSee('Running Rita');
        $this->actingAs($admin)->get(route('meetly-subscriptions.index', ['view' => 'lapsed']))->assertOk()
            ->assertSee('Lapsed Lou')->assertDontSee('Running Rita');
        $this->actingAs($admin)->get(route('meetly-subscriptions.index', ['plan' => 'business']))->assertOk()
            ->assertSee('Ending Ed')->assertDontSee('Running Rita');
        $this->actingAs($admin)->get(route('meetly-subscriptions.index', ['q' => 'Rita']))->assertOk()
            ->assertSee('Running Rita')->assertDontSee('Ending Ed');
        $this->assertSame(4, MeetlyClient::count());
    }
}
