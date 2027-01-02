<?php

namespace Tests\Feature\VetDentistry;

use App\Models\StudioSetting;
use App\Models\User;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for Veterinary Dentistry's tests (and the sub accounts' module access).
 *
 * .env points at the PRODUCTION database. These tests make sure they cannot reach it: the
 * database settings are replaced with an in-memory SQLite one before anything connects, every
 * MySQL-type connection is aimed at an address that does not exist, the TouristGuide.ph
 * connection's host is emptied, and setUp refuses to go on unless the connection really is
 * SQLite in memory. No request leaves a test (Http::preventStrayRequests): fake Keap, the
 * WordPress sites, ClassMarker, Google and the AI in the test itself.
 *
 * The tables: users (with the sub accounts' columns), studio_settings (the AI's key, shared with
 * Studio > Settings > AI: withAi()), and every migration of app/Modules/VetDentistry/Database/Migrations.
 *
 * Run with: vendor/bin/phpunit -c phpunit.vetdentistry.xml
 */
abstract class VetDentistryTestCase extends TestCase
{
    public const NOW = '2027-01-05 10:00:00';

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
        $config->set('database.connections.resortguru.host', null);
        $config->set('database.connections.resortguru.database', null);
        $config->set('database.connections.resortguru.username', 'nobody');
        $config->set('database.connections.resortguru.password', 'none');
        $config->set('services.resort_guru.gsc_credentials', null);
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
            throw new RuntimeException('Veterinary Dentistry tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }
        if (RgDb::name() !== config('database.default') || RgDb::conn()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Veterinary Dentistry tests refuse to run while the TouristGuide.ph tables point at another database (' . RgDb::name() . ').');
        }

        StudioSetting::forget();              // its static memo would carry one test's AI key into the next
        \App\Support\ModuleAccess::forget();   // and the accounts' module lists
        Http::preventStrayRequests();
        Sleep::fake();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $this->createTables();
    }

    protected function createTables(): void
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
        (require base_path('database/migrations/2027_01_02_100000_users_account_type_and_modules.php'))->up();

        Schema::create('studio_settings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('settingKey', 80)->unique();
            $table->longText('settingValue')->nullable();
            $table->boolean('isSecret')->default(false);
            $table->unsignedBigInteger('usersId')->nullable();
            $table->timestamps();
        });

        $files = glob(base_path('app/Modules/VetDentistry/Database/Migrations/*.php')) ?: [];
        sort($files, SORT_NATURAL);
        foreach ($files as $file) {
            (require $file)->up();
        }
    }

    /** A full admin (every module, the Users page). */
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
            'accountType' => 'admin',
        ])->save();

        return $user;
    }

    /** A sub account that may open only $modules (config/modules.php keys). */
    protected function subAccount(array $modules, string $email = 'helper@example.test'): User
    {
        $user = new User();
        $user->forceFill([
            'name' => 'Test Helper',
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'delete_status' => 'active',
            'allow_multiple_logins' => true,
            'accountType' => 'sub',
            'modules' => json_encode(array_values($modules)),
        ])->save();

        return $user;
    }

    /** The AI (Claude, through Studio > Settings > AI, StudioText) has a key; fake its answers with fakeAi(). */
    protected function withAi(string $key = 'sk-ant-api03-test-key-0123456789abcdefghij'): void
    {
        StudioSetting::put('ai.text.provider', 'claude');
        StudioSetting::put('ai.claude.key', $key, true);
    }

    /** Claude's answer as the Messages API gives it (StudioText::complete reads content[].text). */
    protected function aiAnswer(array|string $answer): array
    {
        $text = is_string($answer) ? $answer : json_encode($answer);

        return ['id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 10]];
    }
}
