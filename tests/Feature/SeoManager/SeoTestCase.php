<?php

namespace Tests\Feature\SeoManager;

use App\Models\User;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Growth\Promote;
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
 * Base for the SEO Manager module's tests.
 *
 * .env points at the PRODUCTION database, and RG_DB_HOST at the live TouristGuide.ph one. These
 * tests make sure they can reach neither: the database settings are replaced with an in-memory
 * SQLite one before anything connects, every MySQL-type connection is aimed at an address that
 * does not exist, the Resort Guru connection's host is emptied (so App\Support\RgDb falls back to
 * the same in-memory database), and setUp refuses to go on unless both really are SQLite in
 * memory. Google, Claude, the crawled sites and Ubersuggest are faked with Http::fake; any other
 * request fails the test (Http::preventStrayRequests).
 *
 * The module's tables come from its real migration; the other modules' tables it reads or writes
 * (TouristGuide.ph's rg_*, anee.io's as_site_pages / as_seo_keywords) are minimal copies with the
 * real column names.
 *
 * Run with: vendor/bin/phpunit -c phpunit.seo.xml
 */
abstract class SeoTestCase extends TestCase
{
    public const NOW = '2026-12-18 10:00:00';

    private static ?string $pem = null;

    /** anee.io's rule and tools, as its /mother-api/pitch gives them. */
    public const PITCH = [
        'rules' => "--- anee.io is the answer (test) ---\nNever a ready amount for the farmer's own farm: what it depends on, and the anee.io tool that works it out.\nThe anee.io tools:\n- NPK Plus Calculator",
        'tools' => [
            ['key' => 'npk', 'name' => 'NPK Plus Calculator', 'benefit' => 'Counts every bag each lot needs to reach the target yield.', 'path' => '/features/npk-plus-calculator'],
            ['key' => 'chat', 'name' => 'Chat with Anee', 'benefit' => 'Send a photo and Anee names the pest.', 'path' => '/features'],
        ],
        'names' => ['npk plus calculator', 'npk plus', 'chat with anee'],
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
        // An empty host makes RgDb use the default (in-memory) connection.
        $config->set('database.connections.resortguru.host', null);
        $config->set('database.connections.resortguru.database', null);
        $config->set('database.connections.resortguru.username', 'nobody');
        $config->set('database.connections.resortguru.password', 'none');
        // No real Google key, ever (the TouristGuidePh fallback).
        $config->set('services.resort_guru.gsc_credentials', null);
        $config->set('seo.run_after_response', false);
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
            throw new RuntimeException('SEO Manager tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }
        if (RgDb::name() !== config('database.default') || RgDb::conn()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('SEO Manager tests refuse to run while the TouristGuide.ph tables point at another database (' . RgDb::name() . ').');
        }

        Http::preventStrayRequests();
        Sleep::fake();
        // anee.io's rule and tools (GET /mother-api/pitch), without asking anee.io
        Promote::$fake = self::PITCH;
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

    protected function site(string $business, string $url, array $over = []): SeoSite
    {
        $host = SeoSite::hostOf($url);

        return SeoSite::create(array_merge([
            'usersId' => $this->admin()->id,
            'businessKey' => $business,
            'name' => $host,
            'url' => SeoSite::normalUrl($url),
            'host' => $host,
            'delete_status' => 'active',
        ], $over));
    }

    /** A real (throwaway) RSA key, so the service-account JWT is really signed. */
    protected static function pem(): string
    {
        if (self::$pem) {
            return self::$pem;
        }
        $opts = ['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $key = @openssl_pkey_new($opts);
        if (!$key) {
            // Windows PHP without OPENSSL_CONF: point it at a config file
            foreach (['C:/xampp/php/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $cnf) {
                if (is_file($cnf) && ($key = @openssl_pkey_new($opts + ['config' => $cnf]))) {
                    break;
                }
            }
        }
        if (!$key) {
            $cnf = tempnam(sys_get_temp_dir(), 'cnf');
            file_put_contents($cnf, "[ req ]\ndistinguished_name = dn\n[ dn ]\n");
            $key = openssl_pkey_new($opts + ['config' => $cnf]);
        }
        openssl_pkey_export($key, $out, null, isset($cnf) ? ['config' => $cnf] : []);

        return self::$pem = $out;
    }

    protected function serviceAccount(): array
    {
        return [
            'type' => 'service_account',
            'project_id' => 'axis-seo-test',
            'private_key_id' => 'abc123',
            'private_key' => self::pem(),
            'client_email' => 'seo-reader@axis-seo-test.iam.gserviceaccount.com',
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }

    /** Saves the service account on the admin's settings. */
    protected function withGoogle(): SeoSetting
    {
        $s = SeoSetting::for($this->admin()->id);
        $s->setGoogle($this->serviceAccount());
        $s->save();

        return $s;
    }

    protected function withClaude(string $key = 'sk-ant-api03-test-key-0123456789abcdefghij'): SeoSetting
    {
        $s = SeoSetting::for($this->admin()->id);
        $s->setAiKey($key);
        $s->save();

        return $s;
    }

    /** A Messages API answer whose text is $json (structured output). */
    protected static function claudeAnswer(array $json): array
    {
        return [
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($json)]],
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        ];
    }

    /** One page of HTML the crawler reads. */
    protected static function html(?string $title, ?string $description, string $h1 = 'Heading', int $words = 400, array $links = []): string
    {
        $body = implode(' ', array_fill(0, $words, 'word'));
        $a = implode('', array_map(fn ($l) => '<a href="' . $l . '">link</a>', $links));

        return '<!doctype html><html lang="en"><head>'
            . ($title !== null ? '<title>' . $title . '</title>' : '')
            . ($description !== null ? '<meta name="description" content="' . $description . '">' : '')
            . '</head><body><h1>' . $h1 . '</h1><p>' . $body . '</p>' . $a . '</body></html>';
    }

    protected static function sitemap(array $urls): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . implode('', array_map(fn ($u) => '<url><loc>' . $u . '</loc></url>', $urls)) . '</urlset>';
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

        // anee.io (shared tables, main connection)
        Schema::create('as_site_pages', function (Blueprint $table) {
            $table->id();
            $table->string('section', 40);
            $table->string('slug', 190);
            $table->string('title')->nullable();
            $table->string('metaTitle', 120)->nullable();
            $table->string('metaDescription', 320)->nullable();
            $table->string('lang', 5)->default('en');
            $table->string('category', 60)->nullable();
            $table->string('focusKeyword', 120)->nullable();
            $table->text('keywords')->nullable();
            $table->text('excerpt')->nullable();
            $table->text('heroImage')->nullable();
            $table->longText('blocks')->nullable();
            $table->string('status', 20)->default('published');
            $table->integer('sortOrder')->default(0);
            $table->dateTime('publishedAt')->nullable();
            $table->string('showIn', 10)->nullable();
            $table->dateTime('editedAt')->nullable();
            $table->string('editedBy', 80)->nullable();
            $table->tinyInteger('deleteStatus')->default(1);
            $table->timestamps();
        });
        Schema::create('as_seo_keywords', function (Blueprint $table) {
            $table->id();
            $table->string('keyword');
            $table->integer('volume')->nullable();
            $table->integer('seoDifficulty')->nullable();
            $table->decimal('cpc', 8, 2)->nullable();
            $table->tinyInteger('deleteStatus')->default(1);
            $table->timestamps();
        });

        // TouristGuide.ph (RgDb; the same in-memory database here)
        foreach (['rg_blog_posts', 'rg_static_pages'] as $t) {
            RgDb::schema()->create($t, function (Blueprint $table) {
                $table->id();
                $table->string('slug');
                $table->string('title')->nullable();
                $table->string('meta_title')->nullable();
                $table->string('meta_description', 500)->nullable();
                $table->timestamps();
            });
        }
        RgDb::schema()->create('rg_keywords', function (Blueprint $table) {
            $table->id();
            $table->string('phrase');
            $table->integer('search_volume_monthly')->nullable();
            $table->integer('keyword_difficulty')->nullable();
            $table->timestamps();
        });
        RgDb::schema()->create('rg_seo_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug');
            $table->unsignedBigInteger('keyword_id')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->string('meta_title')->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->timestamps();
        });

        foreach (glob(base_path('app/Modules/SeoManager/Database/Migrations/*.php')) as $file) {
            (require $file)->up();
        }
    }
}
