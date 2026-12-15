<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for the main dashboard's tests (the Reports tab).
 *
 * .env points at the PRODUCTION database, and RG_DB_HOST at the live Resort Guru one. These
 * tests make sure they can reach neither: the database settings are replaced with an in-memory
 * SQLite one before anything connects, every MySQL-type connection is aimed at an address that
 * does not exist, the Resort Guru connection's host is emptied (so App\Support\RgDb falls back to
 * the same in-memory database), and setUp refuses to go on unless both really are SQLite in memory.
 * Only the tables the report reads are made: the Games, Streamr and Meetly ones from their real
 * migrations, the rest as minimal copies with the real column names.
 *
 * Run with: vendor/bin/phpunit -c phpunit.dashboard.xml
 */
abstract class DashboardTestCase extends TestCase
{
    public const NOW = '2026-12-15 10:00:00';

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
        // An empty host makes RgDb use the default (in-memory) connection; nothing else is left to reach.
        $config->set('database.connections.resortguru.host', null);
        $config->set('database.connections.resortguru.database', null);
        $config->set('database.connections.resortguru.username', 'nobody');
        $config->set('database.connections.resortguru.password', 'none');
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
            throw new RuntimeException('Dashboard tests only run on an in-memory SQLite database. Refusing to touch '
                . $connection->getDriverName() . ':' . $connection->getDatabaseName() . '.');
        }
        if (RgDb::name() !== config('database.default') || RgDb::conn()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Dashboard tests refuse to run while the Resort Guru tables point at another database (' . RgDb::name() . ').');
        }

        Http::preventStrayRequests();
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

    /** "N days ago at HH:MM" in Philippine time, as stored by this app. */
    protected function ago(int $days, string $time = '10:00:00'): string
    {
        return Carbon::parse(self::NOW, 'Asia/Manila')->subDays($days)->format('Y-m-d') . ' ' . $time;
    }

    // ---------- rows ----------

    protected function ecomOrder(string $number, float $total, string $at, array $over = []): int
    {
        return (int) DB::table('ecom_orders')->insertGetId(array_merge([
            'usersId' => 0, 'orderNumber' => $number, 'orderStatus' => 'complete', 'paymentVerificationStatus' => 'not_required',
            'grandTotal' => $total, 'deleteStatus' => 1, 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function refund(int $orderId, float $amount, string $at, array $over = []): void
    {
        DB::table('ecom_refund_requests')->insert(array_merge([
            'orderId' => $orderId, 'refundNumber' => 'REF-' . uniqid(), 'requestedAt' => $at, 'status' => 'processed',
            'approvedAmount' => $amount, 'processedAt' => $at, 'deleteStatus' => 1, 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function aneeOrder(float $total, ?string $approvedAt, array $over = []): void
    {
        static $n = 0;
        $n++;
        DB::table('as_orders')->insert(array_merge([
            'orderNumber' => 'AN-261215-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'userId' => 1, 'kind' => 'plan', 'itemKey' => 'pro',
            'itemName' => 'Pro', 'currency' => 'PHP', 'price' => $total, 'fee' => 0, 'total' => $total, 'method' => 'gcash',
            'status' => $approvedAt ? 'approved' : 'review', 'approvedAt' => $approvedAt,
            'created_at' => $approvedAt ?? $this->ago(0), 'updated_at' => $approvedAt ?? $this->ago(0),
        ], $over));
    }

    protected function aneeUser(string $at, array $over = []): void
    {
        DB::table('anisystem_users')->insert(array_merge([
            'firstName' => 'Juan', 'lastName' => 'Dela Cruz', 'email' => uniqid('m') . '@example.test', 'password' => 'x',
            'status' => 'active', 'deleteStatus' => 1, 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function gamePlayer(string $at, array $over = []): void
    {
        static $id = 1000;
        $id++;
        DB::table('games_players')->insert(array_merge([
            'gameKey' => 'salpakan', 'remotePlayerId' => $id, 'username' => 'p' . $id, 'registeredAt' => $at,
            'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function streamrClient(string $at, array $over = []): void
    {
        static $id = 500;
        $id++;
        DB::table('streamr_clients')->insert(array_merge([
            'streamrUserId' => $id, 'email' => 's' . $id . '@example.test', 'role' => 'client', 'subscriptionState' => 'active',
            'expiresAt' => $this->ago(-30), 'registeredAt' => $at, 'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function meetlyPayment(float $amount, ?string $paidAt, array $over = []): void
    {
        DB::table('meetly_payments')->insert(array_merge([
            'token' => bin2hex(random_bytes(20)), 'ref' => 'client-1', 'itemType' => 'plan', 'plan' => 'pro', 'title' => 'Pro, 1 month',
            'amount' => $amount, 'currency' => 'PHP', 'status' => $paidAt ? 'paid' : 'review', 'paidAt' => $paidAt,
            'delete_status' => 'active', 'created_at' => $paidAt ?? $this->ago(0), 'updated_at' => $paidAt ?? $this->ago(0),
        ], $over));
    }

    protected function meetlyClient(string $at, array $over = []): void
    {
        DB::table('meetly_clients')->insert(array_merge([
            'ref' => uniqid('c'), 'name' => 'Client', 'plan' => 'free', 'status' => 'active', 'registeredAt' => $at,
            'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    /** A Resort Guru row: the site writes UTC times. */
    protected function inquiry(string $utcAt, string $status = 'contacted'): void
    {
        RgDb::table('rg_business_inquiries')->insert([
            'uuid' => uniqid('i', true), 'business_name' => 'Resort', 'business_type' => 'resort', 'contact_name' => 'Ana',
            'email' => 'ana@example.test', 'status' => $status, 'created_at' => $utcAt, 'updated_at' => $utcAt,
        ]);
    }

    protected function linkedinFlow(int $userId): int
    {
        return (int) DB::table('linkedin_flows')->insertGetId([
            'usersId' => $userId, 'name' => 'Founders', 'status' => 'on', 'kind' => 'people', 'delete_status' => 'active',
            'created_at' => $this->ago(60), 'updated_at' => $this->ago(60),
        ]);
    }

    protected function linkedinRun(int $userId, int $flowId, array $over = []): void
    {
        DB::table('linkedin_flow_runs')->insert(array_merge([
            'usersId' => $userId, 'flowId' => $flowId, 'profileId' => uniqid('p'), 'status' => 'active',
            'delete_status' => 'active', 'created_at' => $this->ago(40), 'updated_at' => $this->ago(40),
        ], $over));
    }

    protected function studioPost(int $userId, string $publishedAt, int $platforms = 1, int $brandId = 1): void
    {
        $postId = (int) DB::table('studio_posts')->insertGetId([
            'usersId' => $userId, 'brandId' => $brandId, 'caption' => 'Hello', 'status' => 'published', 'publishedAt' => $publishedAt,
            'delete_status' => 'active', 'created_at' => $publishedAt, 'updated_at' => $publishedAt,
        ]);
        foreach (array_slice(['facebook', 'instagram', 'tiktok'], 0, $platforms) as $platform) {
            DB::table('studio_post_targets')->insert([
                'postId' => $postId, 'accountId' => 1, 'platform' => $platform, 'status' => 'published', 'publishedAt' => $publishedAt,
                'delete_status' => 'active', 'created_at' => $publishedAt, 'updated_at' => $publishedAt,
            ]);
        }
    }

    protected function emailSent(int $userId, int $leadId, string $sentAt, string $status = 'sent'): void
    {
        DB::table('outreach_email_logs')->insert([
            'usersId' => $userId, 'leadId' => $leadId, 'subjectUsed' => 'Hi', 'bodyUsed' => 'Hello', 'status' => $status,
            'sentAt' => $sentAt, 'delete_status' => 'active', 'created_at' => $sentAt, 'updated_at' => $sentAt,
        ]);
    }

    protected function lead(int $userId, string $at, string $status = 'contacted'): int
    {
        return (int) DB::table('outreach_leads')->insertGetId([
            'usersId' => $userId, 'placeId' => uniqid('place', true), 'businessName' => 'Shop', 'outreachStatus' => $status,
            'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    // ------------------------------------------------------------------

    private function createTables(): void
    {
        (require base_path('database/migrations/2026_10_27_100000_create_games_tables.php'))->up();
        (require base_path('database/migrations/2026_10_28_120000_create_games_site_tables.php'))->up();
        (require base_path('database/migrations/2026_12_01_120000_add_paypal_and_sender_to_games_payments.php'))->up();
        (require base_path('database/migrations/2026_11_20_100000_create_streamr_module_tables.php'))->up();
        (require base_path('database/migrations/2026_12_07_200000_create_meetly_tables.php'))->up();
        (require base_path('database/migrations/2026_12_08_120000_add_credits_to_meetly_payments_table.php'))->up();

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

        // E-commerce (the production columns the report and the page read)
        Schema::create('ecom_product_stores', function (Blueprint $table) {
            $table->id();
            $table->text('storeName');
            $table->text('storeDescription')->nullable();
            $table->text('storeLogo')->nullable();
            $table->integer('isActive')->default(1);
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });
        Schema::create('ecom_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId')->default(0);
            $table->string('orderNumber', 50)->unique();
            $table->string('orderStatus')->nullable()->default('pending');
            $table->string('shippingStatus')->nullable()->default('pending');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('grandTotal', 15, 2)->default(0);
            $table->decimal('netRevenue', 15, 2)->default(0);
            $table->string('paymentMethod')->nullable();
            $table->string('paymentVerificationStatus')->default('not_required');
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });
        Schema::create('ecom_refund_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('orderId');
            $table->string('refundNumber')->unique();
            $table->dateTime('requestedAt');
            $table->string('status')->default('pending');
            $table->decimal('approvedAmount', 15, 2)->default(0);
            $table->dateTime('processedAt')->nullable();
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });

        // anee.io (made by the anee.io app; copies of its columns)
        Schema::create('as_orders', function (Blueprint $table) {
            $table->id();
            $table->string('orderNumber', 24)->unique();
            $table->unsignedBigInteger('userId')->index();
            $table->string('kind', 12);
            $table->string('itemKey', 48);
            $table->string('itemName', 120);
            $table->char('currency', 3)->default('PHP');
            $table->decimal('price', 10, 2);
            $table->decimal('fee', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            $table->string('method', 12);
            $table->string('status', 12)->index();
            $table->dateTime('submittedAt')->nullable();
            $table->dateTime('approvedAt')->nullable();
            $table->timestamps();
        });
        Schema::create('anisystem_users', function (Blueprint $table) {
            $table->id();
            $table->string('firstName', 100);
            $table->string('lastName', 100);
            $table->string('email');
            $table->string('password');
            $table->string('status', 20)->default('active');
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });
        Schema::create('anisystem_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('userId');
            $table->string('planKey', 50)->nullable();
            $table->string('planName', 100);
            $table->decimal('price', 10, 2)->default(0);
            $table->string('status', 20)->default('pending');
            $table->dateTime('startsAt')->nullable();
            $table->dateTime('expiresAt')->nullable();
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });

        // TouristGuidePh (made by the Resort Guru site; on RgDb, which falls back to this database)
        RgDb::schema()->create('rg_business_inquiries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('business_name', 160);
            $table->string('business_type', 40);
            $table->string('contact_name', 120);
            $table->string('email', 160);
            $table->string('status', 20)->default('new');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
        });
        RgDb::schema()->create('rg_owners', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('account_type', 20)->default('business');
            $table->string('status')->default('pending');
            $table->timestamps();
        });
        RgDb::schema()->create('rg_trips', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('title', 160);
            $table->string('share_token', 40)->unique();
            $table->timestamps();
        });
        RgDb::schema()->create('rg_gp_topups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedInteger('php_amount');
            $table->unsignedInteger('gp_amount');
            $table->string('status')->default('pending');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        // LinkedIn
        Schema::create('linkedin_flows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId');
            $table->string('name', 190);
            $table->string('status', 10)->default('off');
            $table->string('kind', 10)->default('people');
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('linkedin_flow_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId');
            $table->unsignedBigInteger('flowId');
            $table->string('profileId', 64);
            $table->string('status', 12)->default('active');
            $table->dateTime('invitedAt')->nullable();
            $table->dateTime('connectedAt')->nullable();
            $table->dateTime('replyAt')->nullable();
            $table->dateTime('startedAt')->nullable();
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });

        // Studio
        Schema::create('studio_brands', function (Blueprint $table) {
            $table->id();
            $table->string('brandKey', 40);
            $table->string('name', 120);
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('studio_posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId');
            $table->unsignedBigInteger('brandId');
            $table->text('caption')->nullable();
            $table->string('status', 15)->default('draft');
            $table->dateTime('publishedAt')->nullable();
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('studio_post_targets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('postId');
            $table->unsignedBigInteger('accountId');
            $table->string('platform', 20);
            $table->string('status', 15)->default('scheduled');
            $table->dateTime('publishedAt')->nullable();
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('studio_short_links', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->unsignedBigInteger('usersId')->nullable();
            $table->unsignedBigInteger('brandId')->nullable();
            $table->unsignedBigInteger('postId')->nullable();
            $table->string('channel', 20)->nullable();
            $table->text('targetUrl');
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('studio_link_clicks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('linkId');
            $table->dateTime('clickedAt');
            $table->boolean('isBot')->default(false);
            $table->boolean('isUnique')->default(false);
        });
        Schema::create('studio_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId')->nullable();
            $table->unsignedBigInteger('brandId');
            $table->string('platform', 20);
            $table->string('name')->nullable();
            $table->string('status', 20)->default('connected');
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('studio_account_stats', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId')->nullable();
            $table->unsignedBigInteger('accountId');
            $table->unsignedBigInteger('brandId')->nullable();
            $table->string('platform', 20);
            $table->date('statDate');
            $table->unsignedBigInteger('followers')->nullable();
            $table->string('delete_status')->default('active');
            $table->timestamps();
            $table->unique(['accountId', 'statDate']);
        });

        // Lead Finder
        Schema::create('outreach_leads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId');
            $table->string('placeId')->unique();
            $table->string('businessName');
            $table->string('outreachStatus')->default('uncontacted');
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
        Schema::create('outreach_email_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId');
            $table->unsignedBigInteger('leadId');
            $table->string('subjectUsed', 500);
            $table->longText('bodyUsed');
            $table->string('status')->default('queued');
            $table->dateTime('sentAt')->nullable();
            $table->string('delete_status')->default('active');
            $table->timestamps();
        });
    }
}
