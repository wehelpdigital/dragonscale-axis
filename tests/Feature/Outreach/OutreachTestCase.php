<?php

namespace Tests\Feature\Outreach;

use App\Models\User;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for the Lead Finder (OutreachEngine) module's tests.
 *
 * .env points at the PRODUCTION database. These tests make sure they can never
 * reach it: the database settings are replaced with an in-memory SQLite one
 * before anything connects, the MySQL connection is aimed at an address that
 * does not exist, and setUp refuses to go on unless the connection really is
 * SQLite in memory. Google and every scraped website are faked with Http::fake,
 * and the scraper's pauses with Sleep::fake.
 *
 * Run with: vendor/bin/phpunit -c phpunit.outreach.xml
 */
abstract class OutreachTestCase extends TestCase
{
    public const NOW = '2026-12-01 10:00:00';

    /**
     * The tests written before reading times (2026-12-17) send at fixed clock times (10:00) to
     * test other rules, so a flow they make sends any time in the sending hours unless it says
     * otherwise. A test of the real default sets this to false.
     */
    protected bool $flowsSendInHours = true;

    /** The module's migrations that only change MySQL column defaults (raw ALTER). */
    private const MYSQL_ONLY_MIGRATIONS = [
        '2026_08_21_000020_widen_default_grid_radius.php',
        '2026_08_21_000030_set_default_grid_radius_to_ten_km.php',
        '2026_08_22_000010_widen_sweep_to_thirty_km.php',
    ];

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
        $config->set('session.driver', 'array');
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Outreach tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }

        Http::preventStrayRequests();
        Sleep::fake();
        // Sender health keeps each mailbox's limit for the run: never from one test into the next
        \App\Modules\OutreachEngine\Services\Health\SenderHealth::forget();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $this->createTables();

        if ($this->flowsSendInHours) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->string('sendTimes', 10)->default('hours')->change();
            });
        }
    }

    protected function admin(string $email = 'admin@example.test'): User
    {
        $existing = User::where('email', $email)->first();
        if ($existing) {
            return $existing;
        }

        $user = new User();
        $user->forceFill([
            'name' => 'Test Admin',
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'delete_status' => 'active',
            'allow_multiple_logins' => true,
        ])->save();

        return $user;
    }

    /** A saved settings row with a Places key, the way a working account has it. */
    protected function settings(array $over = []): OutreachSetting
    {
        $settings = new OutreachSetting();
        $settings->forceFill(array_merge([
            'usersId' => $this->admin()->id,
            'googlePlacesApiKey' => 'test-places-key',
            'defaultGridRadiusKm' => 30,
            'minGridRadiusKm' => 0.25,
            'maxSubdivisionDepth' => 7,
            'delete_status' => 'active',
        ], $over))->save();

        return $settings->fresh();
    }

    /**
     * One place exactly as Places API (New) Text Search returns it.
     */
    protected function place(int $n, array $over = []): array
    {
        return array_replace_recursive([
            'id' => 'ChIJplace' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'displayName' => ['text' => 'Sunset Resort ' . $n, 'languageCode' => 'en'],
            'formattedAddress' => 'National Highway, Bauang, 2501 La Union, Philippines',
            'addressComponents' => [
                ['longText' => 'Bauang', 'shortText' => 'Bauang', 'types' => ['locality', 'political']],
                ['longText' => 'La Union', 'shortText' => 'La Union', 'types' => ['administrative_area_level_2', 'political']],
                ['longText' => 'Ilocos Region', 'shortText' => 'Ilocos Region', 'types' => ['administrative_area_level_1', 'political']],
            ],
            'location' => ['latitude' => 16.53 + $n / 10000, 'longitude' => 120.33],
            'types' => ['resort_hotel', 'lodging', 'point_of_interest', 'establishment'],
            'primaryType' => 'resort_hotel',
            'businessStatus' => 'OPERATIONAL',
            'googleMapsUri' => 'https://maps.google.com/?cid=' . $n,
            'rating' => 4.4,
            'userRatingCount' => 120 + $n,
            'nationalPhoneNumber' => '0917 555 ' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'websiteUri' => 'https://sunset' . $n . '.example.ph/',
        ], $over);
    }

    /** One Text Search page of places $from..$to, with an optional next-page token. */
    protected function page(int $from, int $to, ?string $next = null): array
    {
        $places = [];
        for ($n = $from; $n <= $to; $n++) {
            $places[] = $this->place($n);
        }

        return array_filter(['places' => $places, 'nextPageToken' => $next], function ($value) {
            return $value !== null;
        });
    }

    /** Google's error body for a refused key, as places.googleapis.com sends it. */
    protected function googleError(int $code, string $status, string $reason, string $message): array
    {
        return ['error' => [
            'code' => $code,
            'message' => $message,
            'status' => $status,
            'details' => [[
                '@type' => 'type.googleapis.com/google.rpc.ErrorInfo',
                'reason' => $reason,
                'domain' => 'googleapis.com',
                'metadata' => ['service' => 'places.googleapis.com'],
            ]],
        ]];
    }

    private function createTables(): void
    {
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

        // Three migrations ask MySQL's information_schema whether an index already
        // exists before adding it. An empty stand-in answers "no", so they run as
        // written and create their indexes.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('DATABASE', function () {
            return 'main';
        }, 0);
        DB::statement("ATTACH DATABASE ':memory:' AS information_schema");
        DB::statement('CREATE TABLE information_schema.STATISTICS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, INDEX_NAME TEXT)');

        $files = glob(base_path('app/Modules/OutreachEngine/Database/Migrations/*.php'));
        sort($files);

        foreach ($files as $file) {
            if (in_array(basename($file), self::MYSQL_ONLY_MIGRATIONS, true)) {
                continue;
            }

            (require $file)->up();
        }
    }
}
