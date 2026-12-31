<?php

namespace Tests\Feature\Sales;

use App\Models\User;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for Sales & Orders' and Settings > Payments' tests.
 *
 * .env points at the PRODUCTION database, and RG_DB_HOST at the live TouristGuide.ph one.
 * These tests reach neither: the database settings are replaced with an in-memory SQLite
 * one before anything connects, every MySQL-type connection is aimed at an address that
 * does not exist, the Resort Guru connection's host is emptied (so App\Support\RgDb falls
 * back to the same in-memory database), and setUp refuses to go on unless both really are
 * SQLite in memory. The Meetly, Games, Settings > Payments and Sales & Orders tables come
 * from their real migrations; anee.io's, TouristGuide.ph's and the stores' (made by other
 * apps) are minimal copies with the real column names.
 *
 * anee.io (anee.test) and the game server (salpakan.test) are faked, and so is Resend for
 * the sales email flows (fakeResend()); any other request fails the test.
 *
 * Run with: vendor/bin/phpunit -c phpunit.sales.xml
 */
abstract class SalesTestCase extends TestCase
{
    public const NOW = '2026-12-29 10:00:00';

    /** What anee.io's /mother-api/orders/{id}/{action} was asked: [id, action, body]. */
    protected array $aneeCalls = [];

    /** What the game server's /checkouts/{token}/fulfill was asked. */
    protected array $gameCalls = [];

    /** When set, anee.io refuses every decision with these words and changes nothing. */
    protected ?string $aneeRefuse = null;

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
            if ($config->has('database.connections.'.$connection)) {
                $config->set('database.connections.'.$connection.'.url', null);
                $config->set('database.connections.'.$connection.'.host', 'no-database.invalid');
                $config->set('database.connections.'.$connection.'.port', '1');
                $config->set('database.connections.'.$connection.'.username', 'nobody');
                $config->set('database.connections.'.$connection.'.password', 'none');
            }
        }
        $config->set('database.connections.resortguru.host', null);
        $config->set('database.connections.resortguru.database', null);
        $config->set('database.connections.resortguru.username', 'nobody');
        $config->set('database.connections.resortguru.password', 'none');
        $config->set('session.driver', 'array');
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');
        $config->set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/public'),
            'url' => 'http://localhost/storage',
            'visibility' => 'public',
            'throw' => false,
        ]);

        // anee.io and the game server, as the fakes below answer them. No PayPal account anywhere.
        $config->set('anisystem.url', 'https://anee.test');
        $config->set('services.anisystem_media.token', 'test-anee-token');
        $config->set('games.salpakan.api_url', 'https://salpakan.test');
        $config->set('games.salpakan.sync_token', 'test-game-token');
        $config->set('games.salpakan.usd_to_php_rate', 58.0);
        $config->set('meetly.paypal', ['client_id' => null, 'secret' => null, 'mode' => 'live', 'sandbox_client_id' => null, 'sandbox_secret' => null]);
        $config->set('meetly.app_url', '');
        $config->set('meetly.api_token', '');

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Sales tests only run on an in-memory SQLite database. Refusing to touch '
                .$connection->getDriverName().':'.$connection->getDatabaseName().'.');
        }
        if (RgDb::name() !== config('database.default') || RgDb::conn()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Sales tests refuse to run while the TouristGuide.ph tables point at another database ('.RgDb::name().').');
        }

        Http::preventStrayRequests();
        Storage::fake('public');
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));
        $this->createTables();

        Http::fake([
            'anee.test/*' => function ($request) {
                preg_match('#/mother-api/orders/(\d+)/([a-z]+)$#', (string) parse_url($request->url(), PHP_URL_PATH), $m);
                $this->aneeCalls[] = [(int) ($m[1] ?? 0), $m[2] ?? '', $request->data()];
                if ($this->aneeRefuse !== null) {
                    return Http::response(['success' => false, 'message' => $this->aneeRefuse]);
                }
                // anee.io's OrderService decides, in its own (here: the same) database.
                $status = ['approve' => 'approved', 'reject' => 'rejected', 'revoke' => 'revoked'][$m[2] ?? ''] ?? null;
                if ($status) {
                    DB::table('as_orders')->where('id', (int) $m[1])->update(['status' => $status, 'updated_at' => now()->format('Y-m-d H:i:s')]
                        + ($status === 'approved' ? ['approvedAt' => now()->format('Y-m-d H:i:s')] : []));
                }

                return Http::response(['success' => true]);
            },
            'salpakan.test/*' => function ($request) {
                $this->gameCalls[] = [(string) parse_url($request->url(), PHP_URL_PATH), $request->data()];

                return Http::response(['data' => ['ok' => true]]);
            },
        ]);
    }

    /** What Resend was asked to send (fakeResend()): the JSON bodies. */
    protected array $resendCalls = [];

    /** Resend answers every email with an id, and the sales flows of $audience send through it. */
    protected function fakeResend(string ...$audiences): void
    {
        config()->set('services.resend.key', 'test-resend-key');
        Http::fake(['api.resend.com/*' => function ($request) {
            $this->resendCalls[] = json_decode((string) $request->body(), true);

            return Http::response(['id' => 'resend-'.count($this->resendCalls)]);
        }]);
        foreach ($audiences as $audience) {
            \App\Services\MailFlows\MailFlows::saveSettings($audience, ['sender' => 'resend', 'resendFrom' => 'hello@example.test', 'fromName' => 'Test Sender']);
        }
    }

    protected function admin(string $email = 'admin@example.test'): User
    {
        $existing = User::where('email', $email)->first();
        if ($existing) {
            return $existing;
        }
        $user = new User;
        $user->forceFill([
            'name' => 'Test Admin',
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'delete_status' => 'active',
            'allow_multiple_logins' => true,
        ])->save();

        return $user;
    }

    /** "N days ago at HH:MM" in Philippine time, as this app stores it. */
    protected function ago(int $days, string $time = '10:00:00'): string
    {
        return Carbon::parse(self::NOW, 'Asia/Manila')->subDays($days)->format('Y-m-d').' '.$time;
    }

    /** The same moment in UTC, as the TouristGuide.ph site stores it. */
    protected function utc(string $manila): string
    {
        return Carbon::parse($manila, 'Asia/Manila')->timezone('UTC')->format('Y-m-d H:i:s');
    }

    // ---------- rows in each business ----------

    protected function meetlyPayment(float $amount, string $status, string $at, array $over = []): int
    {
        return (int) DB::table('meetly_payments')->insertGetId(array_merge([
            'token' => bin2hex(random_bytes(20)), 'ref' => 'client-1', 'name' => 'Lia Santos', 'email' => 'lia@example.test',
            'itemType' => 'plan', 'plan' => 'pro', 'months' => 1, 'title' => 'LemonJuice Pro — 1 month',
            'amount' => $amount, 'currency' => 'PHP', 'status' => $status, 'method' => 'gcash', 'paidAt' => $status === 'paid' ? $at : null,
            'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function aneeOrder(float $total, string $status, string $at, array $over = []): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('as_orders')->insertGetId(array_merge([
            'orderNumber' => 'AN-261229-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'userId' => 1, 'kind' => 'plan', 'itemKey' => 'pro',
            'itemName' => 'Pro plan, 1 month', 'currency' => 'PHP', 'price' => $total, 'fee' => 0, 'total' => $total, 'method' => 'gcash',
            'status' => $status, 'refNumber' => '50'.str_pad((string) $n, 11, '0', STR_PAD_LEFT), 'approvedAt' => $status === 'approved' ? $at : null,
            'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function topup(int $php, int $gp, string $status, string $manilaAt, array $over = []): int
    {
        return (int) RgDb::table('rg_gp_topups')->insertGetId(array_merge([
            'owner_id' => 1, 'php_amount' => $php, 'gp_amount' => $gp, 'status' => $status, 'gcash_ref_number' => '9012 345 678901',
            'gcash_phone' => '09170000000', 'screenshot_path' => 'gp/receipt.jpg',
            'reviewed_at' => $status === 'pending' ? null : $this->utc($manilaAt),
            'created_at' => $this->utc($manilaAt), 'updated_at' => $this->utc($manilaAt),
        ], $over));
    }

    protected function gamePayment(float $total, string $status, string $at, array $over = []): int
    {
        return (int) DB::table('games_payments')->insertGetId(array_merge([
            'gameKey' => 'salpakan', 'checkoutToken' => bin2hex(random_bytes(16)), 'orderId' => (string) random_int(1000, 9999),
            'playerId' => 77, 'username' => 'generalpo', 'email' => 'general@example.test', 'itemName' => '500 Gems', 'itemCategory' => 'gems',
            'priceUsdCents' => 499, 'pricePhp' => $total, 'feePhp' => 0, 'totalPhp' => $total, 'method' => 'gcash', 'status' => $status,
            'refNumber' => '7012 345 678901', 'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function appOrder(int $cents, string $currency, string $status, string $at, array $over = []): int
    {
        static $n = 500;
        $n++;

        return (int) DB::table('games_orders')->insertGetId(array_merge([
            'gameKey' => 'salpakan', 'remoteOrderId' => $n, 'remotePlayerId' => 77, 'store' => 'google_play', 'storeOrderId' => 'GPA.'.$n,
            'productId' => 'gems_500', 'orderKind' => 'item', 'itemName' => '500 Gems', 'itemCategory' => 'gems',
            'priceCents' => $cents, 'currency' => $currency, 'orderStatus' => $status, 'isTestPurchase' => false,
            'orderedAt' => $at, 'completedAt' => $status === 'completed' ? $at : null,
            'delete_status' => 'active', 'created_at' => $at, 'updated_at' => $at,
        ], $over));
    }

    protected function storeOrder(string $number, float $total, string $status, string $at, array $over = [], ?string $item = 'Rice seeds, 1 kg', string $store = 'Ani Shop'): int
    {
        $id = (int) DB::table('ecom_orders')->insertGetId(array_merge([
            'usersId' => 0, 'orderNumber' => $number, 'orderStatus' => $status, 'paymentVerificationStatus' => 'not_required',
            'paymentMethod' => 'cod', 'grandTotal' => $total, 'clientFirstName' => 'Rosa', 'clientLastName' => 'Reyes', 'clientEmail' => 'rosa@example.test',
            'deleteStatus' => 1, 'created_at' => $at, 'updated_at' => $at,
        ], $over));
        if ($item !== null) {
            DB::table('ecom_order_items')->insert(['orderId' => $id, 'productName' => $item, 'productStore' => $store, 'deleteStatus' => 1, 'created_at' => $at, 'updated_at' => $at]);
        }

        return $id;
    }

    // ------------------------------------------------------------------

    private function createTables(): void
    {
        (require base_path('database/migrations/2026_10_27_100000_create_games_tables.php'))->up();
        (require base_path('database/migrations/2026_10_28_120000_create_games_site_tables.php'))->up();
        (require base_path('database/migrations/2026_12_01_120000_add_paypal_and_sender_to_games_payments.php'))->up();
        (require base_path('database/migrations/2026_12_07_200000_create_meetly_tables.php'))->up();
        (require base_path('database/migrations/2026_12_08_120000_add_credits_to_meetly_payments_table.php'))->up();
        (require base_path('database/migrations/2026_12_22_100000_meetly_webinar_time_and_storage.php'))->up();
        (require base_path('database/migrations/2026_12_29_100000_meetly_paypal_sandbox.php'))->up();
        (require base_path('database/migrations/2026_12_30_100000_meetly_usd_payments.php'))->up();
        (require base_path('database/migrations/2026_12_31_200000_meetly_partial_refunds.php'))->up();
        (require base_path('database/migrations/2026_12_29_200000_create_pay_settings.php'))->up();
        (require base_path('database/migrations/2026_12_29_300000_create_sales_orders.php'))->up();
        (require base_path('database/migrations/2026_12_29_400000_sales_orders_ignore.php'))->up();
        (require base_path('database/migrations/2026_12_31_300000_sales_orders_refunded_part.php'))->up();
        // Sales & Orders' email flows run on the Email flows' tables
        (require base_path('database/migrations/2026_12_23_800000_create_mailflow_tables.php'))->up();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->text('avatar')->nullable();
            $table->text('delete_status')->nullable();
            $table->string('session_id')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip')->nullable();
            $table->boolean('allow_multiple_logins')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });

        // E-commerce (the production columns the store source reads)
        Schema::create('ecom_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId')->default(0);
            $table->string('orderNumber', 50)->unique();
            $table->string('orderStatus')->nullable()->default('pending');
            $table->string('shippingStatus')->nullable()->default('pending');
            $table->decimal('grandTotal', 15, 2)->default(0);
            $table->string('paymentMethod')->nullable();
            $table->string('paymentVerificationStatus')->default('not_required');
            $table->text('paymentScreenshot')->nullable();
            $table->string('paymentReferenceNumber')->nullable();
            $table->string('paymentBankName')->nullable();
            $table->string('paymentBankAccountNumber')->nullable();
            $table->dateTime('paymentVerifiedAt')->nullable();
            $table->unsignedBigInteger('clientId')->nullable();
            $table->string('clientFirstName')->nullable();
            $table->string('clientLastName')->nullable();
            $table->string('clientEmail')->nullable();
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });
        Schema::create('ecom_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('orderId');
            $table->string('productName');
            $table->string('productStore')->nullable();
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });
        Schema::create('ecom_refund_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('orderId');
            $table->string('refundNumber')->unique();
            $table->string('status')->default('pending');      // pending | approved | rejected | processed
            $table->string('refundType')->nullable();          // full | partial
            $table->decimal('orderSubtotal', 15, 2)->default(0);
            $table->decimal('approvedAmount', 15, 2)->default(0);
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
            $table->string('refNumber', 64)->nullable();
            $table->string('aiStatus', 12)->nullable();
            $table->dateTime('approvedAt')->nullable();
            $table->timestamps();
        });
        Schema::create('anisystem_users', function (Blueprint $table) {
            $table->id();
            $table->string('firstName', 100);
            $table->string('lastName', 100);
            $table->string('email');
            $table->timestamps();
        });
        DB::table('anisystem_users')->insert(['id' => 1, 'firstName' => 'Mario', 'lastName' => 'Bautista', 'email' => 'mario@example.test',
            'created_at' => $this->ago(30), 'updated_at' => $this->ago(30)]);
        Schema::create('as_site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->longText('value')->nullable();
            $table->timestamps();
        });

        // TouristGuide.ph (made by its site; on RgDb, which falls back to this database; UTC times)
        RgDb::schema()->create('rg_owners', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });
        RgDb::table('rg_owners')->insert(['id' => 1, 'name' => 'Beach Resort Owner', 'email' => 'owner@example.test']);
        RgDb::schema()->create('rg_gp_topups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedInteger('php_amount');
            $table->unsignedInteger('gp_amount');
            $table->string('status')->default('pending');
            $table->string('gcash_ref_number')->nullable();
            $table->string('gcash_phone')->nullable();
            $table->string('screenshot_path')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
        RgDb::schema()->create('rg_gp_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->integer('amount');
            $table->string('reason');
            $table->string('ref_type')->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('status')->default('posted');
            $table->text('meta_json')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        RgDb::schema()->create('rg_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->string('type')->default('string');
            $table->string('label')->nullable();
            $table->string('group')->nullable();
            $table->text('help_text')->nullable();
            $table->timestamps();
        });
    }
}
