<?php

namespace Tests\Feature\TouristGuide;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for TouristGuidePh's tests. .env points at the PRODUCTION database: the app's database settings
 * are replaced with an in-memory SQLite database before anything can connect, the MySQL connections are
 * aimed at an address that does not exist, and setUp refuses to go on unless the connection really is
 * SQLite in memory. The site (touristguide.example.test) is faked; any other outside request fails.
 *
 * Run with: vendor/bin/phpunit -c phpunit.touristguide.xml
 */
abstract class TouristGuideTestCase extends TestCase
{
    protected const SITE = 'https://touristguide.example.test';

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
        $config->set('database.connections.resortguru.host', '');
        $config->set('session.driver', 'array');
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');
        $config->set('services.resort_guru.insights_url', self::SITE);
        $config->set('services.resort_guru.insights_live_url', self::SITE);
        $config->set('services.resort_guru.insights_key', 'test-insights-key');
        $config->set('services.resort_guru.inquiry_key', 'test-inquiry-key');
        $config->set('services.resort_guru.frontend_url', self::SITE);

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('TouristGuide tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }

        Http::preventStrayRequests();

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
        // the sidebar's inquiries badge reads this table
        \App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::ensureTable();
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
}
