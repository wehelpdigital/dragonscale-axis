<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for the Studio module's tests (the LinkedIn harness, copied).
 *
 * .env points at the PRODUCTION database. These tests make sure they can never
 * reach it: the database settings are replaced with an in-memory SQLite one
 * before anything connects, the MySQL connection is aimed at an address that
 * does not exist, and setUp refuses to go on unless the connection really is
 * SQLite in memory. Every platform and AI provider is faked with Http::fake;
 * a request to anything else fails the test. Files go to a throwaway local disk.
 *
 * Run with: vendor/bin/phpunit -c phpunit.studio.xml
 */
abstract class StudioTestCase extends TestCase
{
    public const NOW = '2026-11-25 10:00:00';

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
        $config->set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/studio-public'),
            'url' => 'http://localhost/storage',
            'visibility' => 'public',
            'throw' => false,
        ]);

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Studio tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }

        Http::preventStrayRequests();
        Storage::fake('public');
        StudioSetting::forget();
        StudioBrand::forgetOwners();
        \App\Support\ModuleAccess::forget(); // (2027-01-02) its memo of each account's modules, by id
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $this->createTables();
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

    protected function brand(string $key = 'aneeio'): StudioBrand
    {
        return StudioBrand::where('brandKey', $key)->firstOrFail();
    }

    /** A developer app's credentials saved on the Settings page. */
    protected function app(string $app, string $id = 'client-id', string $secret = 'client-secret'): void
    {
        StudioSetting::put('app.' . $app . '.id', $id);
        StudioSetting::put('app.' . $app . '.secret', $secret, true);
    }

    /**
     * X is turned off in Studio since 2026-12-09 (config studio.platforms.x.off);
     * the tests of its driver turn it back on, as one would to use it again.
     */
    protected function xOn(): void
    {
        config(['studio.platforms.x.off' => false, 'studio.apps.x.off' => false]);
    }

    /** LinkedIn Pages are turned off too since 2026-12-09 (LinkedIn posts go on the admin's own profile); their driver's tests turn them on. */
    protected function pagesOn(): void
    {
        config(['studio.platforms.linkedin_page.off' => false, 'studio.apps.linkedin_pages.off' => false]);
    }

    /**
     * A connected account. Since 2026-12-09 each company posts only to its
     * own platforms (studio_brands.platforms): the account's platform is
     * ticked for its company too, as the admin would in Settings.
     */
    protected function account(string $platform, array $over = []): StudioAccount
    {
        $brand = StudioBrand::find($over['brandId'] ?? $this->brand()->id);
        if ($brand && ! in_array($platform, $brand->platformKeys(), true)) {
            $brand->update(['platforms' => array_values(array_unique(array_merge($brand->platformKeys(), [$platform])))]);
        }

        return StudioAccount::create(array_merge([
            'usersId' => $this->admin()->id,
            'brandId' => $this->brand()->id,
            'platform' => $platform,
            'externalId' => $platform . '-123',
            'name' => ucfirst($platform) . ' Account',
            'accessToken' => $platform . '-token',
            'status' => 'connected',
            'connectedAt' => now('Asia/Manila'),
            'delete_status' => 'active',
        ], $over));
    }

    /** A ready video (or image) in the admin's library, with real bytes on the fake disk. */
    protected function media(string $kind = 'video', int $bytes = 1500, array $over = []): StudioMedia
    {
        $ext = $kind === 'video' ? 'mp4' : ($kind === 'image' ? 'jpg' : 'mp3');
        $path = 'studio/' . $this->admin()->id . '/test/' . uniqid() . '.' . $ext;
        Storage::disk('public')->put($path, str_repeat('v', $bytes));

        return StudioMedia::create(array_merge([
            'usersId' => $this->admin()->id,
            'kind' => $kind,
            'source' => 'export',
            'name' => 'clip.' . $ext,
            'path' => $path,
            'mime' => $kind === 'video' ? 'video/mp4' : ($kind === 'image' ? 'image/jpeg' : 'audio/mpeg'),
            'sizeBytes' => $bytes,
            'width' => 1080,
            'height' => 1920,
            'durationMs' => $kind === 'video' ? 12000 : null,
            'status' => 'ready',
            'delete_status' => 'active',
        ], $over));
    }

    // ------------------------------------------------------------------

    private function createTables(): void
    {
        (require base_path('database/migrations/2026_11_29_100000_create_studio_module_tables.php'))->up();
        (require base_path('database/migrations/2026_11_29_200000_add_kind_to_studio_projects.php'))->up();
        (require base_path('database/migrations/2026_11_30_100000_widen_studio_upload_id.php'))->up();
        (require base_path('database/migrations/2026_11_30_200000_anee_glass_theme.php'))->up();
        (require base_path('database/migrations/2026_11_30_300000_anee_theme_logo.php'))->up();
        (require base_path('database/migrations/2026_11_30_400000_anee_theme_mark.php'))->up();
        (require base_path('database/migrations/2026_11_30_500000_dragonscale_playful_theme.php'))->up();
        (require base_path('database/migrations/2026_11_30_600000_johntugare_clean_theme.php'))->up();
        (require base_path('database/migrations/2026_12_01_100000_salpakan_game_theme.php'))->up();
        (require base_path('database/migrations/2026_12_02_800000_create_studio_profile_shares.php'))->up();
        (require base_path('database/migrations/2026_12_02_810000_add_metrics_to_studio_post_targets.php'))->up();
        (require base_path('database/migrations/2026_12_04_100000_create_studio_groups_and_links.php'))->up();
        (require base_path('database/migrations/2026_12_07_100000_create_studio_post_library.php'))->up();
        (require base_path('database/migrations/2026_12_08_100000_add_studio_post_celebrations.php'))->up();
        (require base_path('database/migrations/2026_12_08_300000_create_studio_group_finder.php'))->up();
        (require base_path('database/migrations/2026_12_09_100000_create_studio_account_stats.php'))->up();
        (require base_path('database/migrations/2026_12_09_300000_studio_platforms_per_company.php'))->up();
        (require base_path('database/migrations/2026_12_09_400000_studio_friday_tech_tambayan.php'))->up();
        (require base_path('database/migrations/2026_12_09_500000_studio_linkedin_profile_for_all.php'))->up();
        (require base_path('database/migrations/2026_12_09_600000_add_reels_to_studio_library.php'))->up();
        (require base_path('database/migrations/2026_12_14_100000_studio_posts_text_carousel_best_time.php'))->up();
        (require base_path('database/migrations/2026_12_14_110000_studio_library_words_and_photos.php'))->up();
        (require base_path('database/migrations/2026_12_15_210000_studio_group_ranking.php'))->up();
        (require base_path('database/migrations/2026_12_16_100000_studio_posts_best_day.php'))->up();
        (require base_path('database/migrations/2026_12_16_200000_create_studio_group_campaigns.php'))->up();
        (require base_path('database/migrations/2026_12_16_300000_create_studio_swipe_file.php'))->up();
        (require base_path('database/migrations/2026_12_17_500000_studio_posts_priority.php'))->up();
        (require base_path('database/migrations/2026_12_18_100000_studio_link_posts_and_custom_writing.php'))->up();
        (require base_path('database/migrations/2026_12_23_600000_create_studio_share_engagements.php'))->up();
        (require base_path('database/migrations/2026_12_24_700000_johntugare_facets_theme.php'))->up();
        (require base_path('database/migrations/2026_12_26_200000_studio_post_series.php'))->up();
        (require base_path('database/migrations/2026_12_27_100000_studio_group_finder_batches.php'))->up();
        // (2026-12-31) each admin's own personal account; run before the users table, so no brand gets an owner here
        (require base_path('database/migrations/2026_12_31_300000_studio_personal_accounts.php'))->up();
        // (2027-01-02) the Trivia pillar, TouristGuide.ph and Veterinary Dentistry
        (require base_path('database/migrations/2027_01_02_500000_studio_touristguide_and_vetdentistry.php'))->up();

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
        // (2027-01-02) admin / sub accounts (App\Support\ModuleAccess)
        (require base_path('database/migrations/2027_01_02_100000_users_account_type_and_modules.php'))->up();
    }
}
