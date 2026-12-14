<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\EmailVerifierService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-03: "all emails extracted will be processed in Reoon email verifier
 * using api which will be added to a step in the email flow. This should be
 * automated." The key is REOON_API in Laravel Cloud's environment.
 */
class LeadFinderReoonCheckTest extends OutreachTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['outreach.reoon.api_key' => 'env-reoon-key']);
        Cache::flush();
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id, 'placeId' => 'ChIJreoon' . $n, 'businessName' => 'Resort ' . $n, 'city' => 'Bauang', 'province' => 'La Union',
            'email' => 'owner' . $n . '@resort' . $n . '.test', 'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED, 'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    private function reoon(array $byEmail, ?array $balance = null): void
    {
        Http::fake([
            'emailverifier.reoon.com/api/v1/check-account-balance*' => Http::response($balance ?? ['api_status' => 'active', 'remaining_daily_credits' => 150, 'remaining_instant_credits' => 4850, 'status' => 'success']),
            'emailverifier.reoon.com/api/v1/verify*' => function (Request $r) use ($byEmail) {
                $answer = $byEmail[$r['email']] ?? ['status' => 'safe'];

                return $answer instanceof \Closure ? $answer() : Http::response($answer);
            },
        ]);
    }

    private function verifyCalls(): int
    {
        return count(Http::recorded(fn (Request $r) => str_contains($r->url(), '/verify')));
    }

    public function test_every_found_email_is_checked_automatically_with_the_environment_key(): void
    {
        $this->settings();
        $a = $this->lead(1);
        $b = $this->lead(2);
        $c = $this->lead(3, ['email' => 'info@resort3.test']);
        $this->lead(4, ['email' => null]);
        $this->reoon(['owner2@resort2.test' => ['status' => 'catch_all', 'is_catch_all' => true], 'info@resort3.test' => ['status' => 'role_account']]);

        $this->artisan('outreach:verify-emails --limit=100 --seconds=50')->assertExitCode(0);

        $this->assertSame([true, 'safe'], [$a->fresh()->isEmailValid, $a->fresh()->verificationResult]);
        $this->assertSame([false, 'catch_all', 'verified'], [$b->fresh()->isEmailValid, $b->fresh()->verificationResult, $b->fresh()->verificationStatus]);
        $this->assertSame('role_account', $c->fresh()->verificationResult);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/verify') && $r['key'] === 'env-reoon-key' && $r['mode'] === 'power');
        $this->assertSame(3, $this->verifyCalls()); // the lead without an email costs nothing
    }

    public function test_a_saved_key_wins_over_the_environment(): void
    {
        $this->settings(['reoonApiKey' => 'saved-key']);
        $this->lead(1);
        $this->reoon([]);
        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        Http::assertSent(fn (Request $r) => $r['key'] === 'saved-key');
    }

    public function test_out_of_credits_is_not_a_verdict_costs_no_attempt_and_pauses_checking(): void
    {
        $this->settings();
        $leads = collect(range(1, 8))->map(fn ($n) => $this->lead($n));
        $this->reoon(array_fill_keys($leads->pluck('email')->all(), ['status' => 'error', 'reason' => 'Not enough credits']));

        $this->artisan('outreach:verify-emails --limit=100')->assertExitCode(0);
        $this->assertSame(3, $this->verifyCalls()); // the first round (3 at once), then it stops

        foreach ($leads as $lead) {
            $fresh = $lead->fresh();
            $this->assertSame(['pending', 0, null, false], [$fresh->verificationStatus, (int) $fresh->verificationAttempts, $fresh->verificationResult, (bool) $fresh->isEmailValid]);
        }
        $this->assertStringContainsString('Not enough credits', (string) $leads[0]->fresh()->verificationError);

        $pause = (new EmailVerifierService(OutreachSetting::first()))->pauseInfo();
        $this->assertStringContainsString('Not enough credits', $pause['reason']);
        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(3, $this->verifyCalls()); // paused: no new calls
    }

    public function test_a_refused_key_is_an_account_problem_too(): void
    {
        $this->settings();
        $lead = $this->lead(1);
        $this->reoon([$lead->email => fn () => Http::response(['status' => 'error', 'reason' => 'Invalid API key'], 401)]);
        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(['pending', 0], [$lead->fresh()->verificationStatus, (int) $lead->fresh()->verificationAttempts]);
        $this->assertStringContainsString('Check the API key', (string) $lead->fresh()->verificationError);
    }

    public function test_a_slow_mail_server_uses_an_attempt_and_fails_after_three(): void
    {
        $this->settings();
        $slow = $this->lead(1);
        $ok = $this->lead(2);
        $this->reoon([$slow->email => function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 90001 milliseconds');
        }]);

        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(['pending', 1], [$slow->fresh()->verificationStatus, (int) $slow->fresh()->verificationAttempts]);
        $this->assertTrue($ok->fresh()->isEmailValid, 'one slow server does not stop the others');

        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(['failed', 3], [$slow->fresh()->verificationStatus, (int) $slow->fresh()->verificationAttempts]);
    }

    public function test_a_new_address_is_checked_again(): void
    {
        $this->settings();
        $lead = $this->lead(1, ['verificationStatus' => 'verified', 'verificationResult' => 'invalid', 'isEmailValid' => false, 'verificationAttempts' => 1]);
        $lead->update(['email' => 'manager@resort1.test']); // e.g. the AI research found a better one
        $this->assertSame(['pending', null, 0], [$lead->fresh()->verificationStatus, $lead->fresh()->verificationResult, (int) $lead->fresh()->verificationAttempts]);

        $lead->update(['businessName' => 'Renamed']); // other changes leave the verdict alone
        $lead->update(['verificationStatus' => 'verified', 'verificationResult' => 'safe', 'isEmailValid' => true]);
        $lead->update(['email' => 'MANAGER@resort1.test']); // the same address, other case
        $this->assertSame('safe', $lead->fresh()->verificationResult);
    }

    public function test_a_gateway_timeout_on_one_address_uses_its_attempt_and_the_queue_moves_on(): void
    {
        $this->settings();
        $slow = $this->lead(1);
        $a = $this->lead(2);
        $b = $this->lead(3);
        $this->reoon([$slow->email => fn () => Http::response('<html>error code: 524</html>', 524)]);

        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(['pending', 1], [$slow->fresh()->verificationStatus, (int) $slow->fresh()->verificationAttempts]);
        $this->assertStringContainsString('HTTP 524 (timeout: the mail server was too slow)', (string) $slow->fresh()->verificationError);
        $this->assertTrue($a->fresh()->isEmailValid);
        $this->assertTrue($b->fresh()->isEmailValid);
        $this->assertNull((new EmailVerifierService(OutreachSetting::first()))->pauseInfo(), 'one slow address does not pause checking');
    }

    public function test_when_reoon_fails_every_check_it_is_an_outage_no_attempt_used_short_pause(): void
    {
        $this->settings();
        $leads = collect(range(1, 4))->map(fn ($n) => $this->lead($n));
        $this->reoon(array_fill_keys($leads->pluck('email')->all(), fn () => Http::response(['message' => 'Server Error'], 500)));

        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(3, $this->verifyCalls());
        foreach ($leads as $lead) {
            $this->assertSame(['pending', 0], [$lead->fresh()->verificationStatus, (int) $lead->fresh()->verificationAttempts]);
        }
        $pause = (new EmailVerifierService(OutreachSetting::first()))->pauseInfo();
        $this->assertStringContainsString('HTTP 500', $pause['reason']);
        $this->assertTrue(now()->addMinutes(6)->greaterThan(\Carbon\Carbon::parse($pause['until'])), 'a short pause');
    }

    public function test_addresses_that_failed_before_wait_behind_fresh_ones(): void
    {
        config(['outreach.reoon.concurrency' => 1]);
        $this->settings();
        $tried = $this->lead(1, ['verificationAttempts' => 2]);
        $fresh = $this->lead(2);
        $this->reoon([]);
        $this->artisan('outreach:verify-emails --limit=1')->assertExitCode(0);
        $this->assertTrue($fresh->fresh()->isEmailValid);
        $this->assertSame('pending', $tried->fresh()->verificationStatus);
    }

    public function test_no_credits_left_pauses_before_calling(): void
    {
        $this->settings();
        $lead = $this->lead(1);
        $this->reoon([], ['api_status' => 'active', 'remaining_daily_credits' => 0, 'remaining_instant_credits' => 0, 'status' => 'success']);
        $this->artisan('outreach:verify-emails')->assertExitCode(0);
        $this->assertSame(0, $this->verifyCalls());
        $this->assertSame(['pending', 0], [$lead->fresh()->verificationStatus, (int) $lead->fresh()->verificationAttempts]);
        $this->assertStringContainsString('no credits left', (new EmailVerifierService(OutreachSetting::first()))->pauseInfo()['reason']);
    }

    public function test_the_migration_turns_checking_on_and_requeues_skipped_and_error_verdicts(): void
    {
        $this->settings(['verificationEnabled' => false, 'requireVerifiedEmail' => false]);
        $skipped = $this->lead(1, ['verificationStatus' => 'skipped']);
        $errored = $this->lead(2, ['verificationStatus' => 'verified', 'verificationResult' => 'error', 'isEmailValid' => false]);
        $good = $this->lead(3, ['verificationStatus' => 'verified', 'verificationResult' => 'safe', 'isEmailValid' => true]);

        (require base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_03_000010_check_every_email_with_reoon.php'))->up();

        $s = OutreachSetting::first();
        $this->assertSame([true, true], [(bool) $s->verificationEnabled, (bool) $s->requireVerifiedEmail]);
        $this->assertSame('pending', $skipped->fresh()->verificationStatus);
        $this->assertSame('pending', $errored->fresh()->verificationStatus);
        $this->assertSame(['verified', 'safe'], [$good->fresh()->verificationStatus, $good->fresh()->verificationResult]);
    }

    public function test_the_flows_page_shows_the_check_step(): void
    {
        $this->settings();
        $this->lead(1);
        $this->lead(2, ['verificationStatus' => 'verified', 'verificationResult' => 'catch_all', 'isEmailValid' => false]);
        $this->lead(3, ['verificationStatus' => 'verified', 'verificationResult' => 'safe', 'isEmailValid' => true, 'verifiedAt' => now()]);
        $this->reoon([]);

        $v = $this->actingAs($this->admin())->getJson(route('outreach.flow.data'))->assertOk()->json('data.verify');

        $this->assertSame([true, true, 'environment', 1, ['catch_all' => 1], 1, 5000], [$v['enabled'], $v['configured'], $v['keySource'], $v['waiting'], $v['held'], $v['heldTotal'], $v['credits']]);
        $this->actingAs($this->admin())->get(route('outreach.aiflows'))->assertOk()->assertSee('heldBackModal', false);

        OutreachLead::where('placeId', 'ChIJreoon1')->update(['verificationError' => 'Reoon answered HTTP 504 (gateway timeout: the mail server was too slow).']);
        $v = $this->actingAs($this->admin())->getJson(route('outreach.flow.data'))->json('data.verify');
        $this->assertSame([['error' => 'Reoon answered HTTP 504 (gateway timeout: the mail server was too slow).', 'n' => 1]], $v['problems']);
    }

    public function test_the_settings_test_button_uses_the_environment_key_and_shows_credits(): void
    {
        $this->settings();
        $this->reoon([]);
        $res = $this->actingAs($this->admin())->postJson(route('outreach.settings.testVerifier'))->json();
        $this->assertTrue($res['success'], json_encode($res));
        $this->assertStringContainsString('REOON_API', $res['message']);
        $this->assertStringContainsString('5,000', $res['message']);
    }
}
