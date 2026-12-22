<?php

namespace Tests\Feature\MailFlows;

use App\Models\GamePlayer;
use App\Models\MailFlow;
use App\Models\User;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for the Email flows tests (TouristGuide.ph and Salpakan Generals).
 *
 * .env points at the PRODUCTION database. These tests make sure they can never reach it: the
 * app's database settings are replaced with an in-memory SQLite database before anything can
 * connect, the MySQL connections are aimed at an address that does not exist, and setUp refuses
 * to go on unless the connection really is SQLite in memory. Only the tables these tests need
 * are made: Email flows' own migration, the games tables (players who stopped playing, buyers)
 * and users. Resend is faked; any other outside request fails the test.
 *
 * Run with: vendor/bin/phpunit -c phpunit.mailflows.xml
 */
abstract class MailFlowsTestCase extends TestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $config = $app['config'];
        $config->set('database.default', 'sqlite');
        $config->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'url' => null,
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        foreach (['mysql', 'mariadb', 'pgsql', 'sqlsrv'] as $connection) {
            if ($config->has('database.connections.' . $connection)) {
                $config->set('database.connections.' . $connection . '.url', null);
                $config->set('database.connections.' . $connection . '.host', 'no-database.invalid');
                $config->set('database.connections.' . $connection . '.port', '1');
                $config->set('database.connections.' . $connection . '.username', 'nobody');
                $config->set('database.connections.' . $connection . '.password', 'none');
            }
        }
        // TouristGuide.ph's rg_ tables: with no RG_DB_HOST, RgDb uses the in-memory connection too
        $config->set('database.connections.resortguru.host', '');
        $config->set('session.driver', 'array');
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');
        $config->set('services.resend.key', 'test-resend-key');
        $config->set('services.resort_guru.inquiry_key', 'test-inquiry-key');
        $config->set('services.resort_guru.frontend_url', 'https://touristguide.test');

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Email flows tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }

        Http::preventStrayRequests();
        $this->createTables();
        // 10:00 in Manila on a Wednesday: inside the default sending hours (7:00 to 21:00)
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00', 'Asia/Manila'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Resend answers every email with an id (or $answer); returns nothing, see resendCalls(). */
    protected function fakeResend(?callable $answer = null): void
    {
        $n = 0;
        Http::fake([
            'api.resend.com/*' => $answer ?? function () use (&$n) {
                $n++;

                return Http::response(['id' => 'resend-' . $n], 200);
            },
        ]);
    }

    /** The emails sent to Resend so far, as their JSON bodies. */
    protected function resendCalls(): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.resend.com'))
            ->map(fn ($pair) => json_decode((string) $pair[0]->body(), true))
            ->values()
            ->all();
    }

    /** Resend as the audience's sender (no Lead Finder mailboxes in these tests). */
    protected function useResend(string $audience, array $more = []): void
    {
        MailFlows::saveSettings($audience, array_merge(['sender' => 'resend', 'resendFrom' => 'hello@example.test', 'fromName' => 'Test Sender'], $more));
    }

    protected function admin(): User
    {
        $existing = User::where('email', 'admin@example.test')->first();
        if ($existing) {
            return $existing;
        }
        $user = new User();
        $user->forceFill([
            'name' => 'Test Admin',
            'email' => 'admin@example.test',
            'password' => bcrypt('secret-password'),
            'delete_status' => 'active',
            'allow_multiple_logins' => true,
        ])->save();

        return $user;
    }

    /** A switched-on flow made from steps (Start first). */
    protected function flow(string $audience, array $steps, bool $on = true, ?Carbon $startedAt = null): MailFlow
    {
        $graph = MailFlowGraph::from(['version' => 1, 'steps' => $steps]);

        return MailFlow::create([
            'usersId' => null, 'audience' => $audience, 'name' => 'Test flow', 'trigger' => $graph->trigger(),
            'graph' => $graph->toJson(), 'isOn' => $on, 'startedAt' => $on ? ($startedAt ?? now()) : null, 'delete_status' => 'active',
        ]);
    }

    protected static function start(string $trigger, array $data = []): array
    {
        return ['id' => 's1', 'kind' => 'start', 'data' => array_merge(['trigger' => $trigger, 'days' => 14, 'minGames' => 1, 'segment' => '',
            'ongoing' => false, 'backfillDays' => 0, 'perDay' => 200], $data)];
    }

    protected static function email(string $id, string $subject, string $body, array $data = []): array
    {
        return ['id' => $id, 'kind' => 'email', 'data' => array_merge(['mode' => 'write', 'subject' => $subject, 'body' => $body,
            'instruction' => '', 'button' => '', 'buttonUrl' => '', 'anyHour' => false], $data)];
    }

    protected static function wait(string $id, int $amount, string $unit = 'days'): array
    {
        return ['id' => $id, 'kind' => 'wait', 'data' => ['amount' => $amount, 'unit' => $unit]];
    }

    protected static function check(string $id, string $condition, int $within, array $yes, array $no, string $unit = 'days'): array
    {
        return ['id' => $id, 'kind' => 'check', 'data' => ['condition' => $condition, 'within' => $within, 'unit' => $unit], 'branches' => [
            ['key' => 'yes', 'label' => 'Yes', 'steps' => $yes],
            ['key' => 'no', 'label' => 'No', 'steps' => $no],
        ]];
    }

    protected static function end(string $id, string $outcome = ''): array
    {
        return ['id' => $id, 'kind' => 'end', 'data' => ['outcome' => $outcome]];
    }

    protected function player(int $remoteId, array $attrs = []): GamePlayer
    {
        return GamePlayer::create(array_merge([
            'gameKey' => 'salpakan', 'remotePlayerId' => $remoteId, 'username' => 'Player' . $remoteId, 'email' => 'player' . $remoteId . '@example.test',
            'registeredAt' => now()->subDays(60), 'lastActiveAt' => now()->subDays(30), 'gamesPlayed' => 12, 'wins' => 5,
            'marketingOptOut' => false, 'isBanned' => false, 'delete_status' => 'active',
        ], $attrs));
    }

    private function createTables(): void
    {
        foreach (['2026_12_23_800000_create_mailflow_tables.php', '2026_10_27_100000_create_games_tables.php'] as $file) {
            $migration = require base_path('database/migrations/' . $file);
            $migration->up();
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->date('dob')->nullable();
            $table->text('avatar')->nullable();
            $table->text('delete_status')->nullable();
            $table->string('api_key')->nullable();
            $table->string('session_id')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip')->nullable();
            $table->boolean('allow_multiple_logins')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });

        // TouristGuide.ph's "List your business" inquiries, as the intake makes the table
        \App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::ensureTable();
    }
}
