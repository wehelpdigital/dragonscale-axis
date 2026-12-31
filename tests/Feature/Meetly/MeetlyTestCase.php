<?php

namespace Tests\Feature\Meetly;

use App\Models\User;
use App\Services\Meetly\MeetlySettings;
use App\Services\Meetly\MeetlySignature;
use App\Support\AiKeyCipher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/**
 * Base for the Meetly module's tests (a copy of StreamrTestCase's harness,
 * not a subclass).
 *
 * .env points at the PRODUCTION database. These tests make sure they can never
 * reach it, whichever runner started them: the app's database settings are
 * replaced with an in-memory SQLite database before anything can connect, the
 * MySQL connection is aimed at an address that does not exist, and setUp
 * refuses to go on unless the connection really is SQLite in memory. Only the
 * tables these tests need are made: this module's own migration, plus the
 * users, e-commerce and AI-settings tables built here to mirror production.
 *
 * Meetly (meetly.test), PayPal (its live and Sandbox APIs, each with its own
 * account and its own orders) and the AI (api.anthropic.com) are faked with one
 * Http::fake whose answers the tests steer through properties; any other
 * request fails the test. The MEETLY_PAYPAL_* account is a live one here.
 *
 * Run with: vendor/bin/phpunit -c phpunit.meetly.xml
 */
abstract class MeetlyTestCase extends TestCase
{
    public const SECRET = 'test-meetly-secret';

    public const MEETLY = 'https://meetly.test';

    public const GCASH_NUMBER = '09569044144';

    public const GCASH_NAME = 'ME****O JO*N I* T.';

    public const REF_NO = '1023 796 539709';

    public const PAYPAL_CLIENT = 'test-paypal-client';

    public const PAYPAL_SECRET = 'test-paypal-secret';

    /** MEETLY_PAYPAL_CLIENT_ID_SANDBOX / _SECRET_SANDBOX, when a test sets them (sandboxPair()). */
    public const SANDBOX_CLIENT = 'test-sandbox-client';

    public const SANDBOX_SECRET = 'test-sandbox-secret';

    /** What Meetly's /api/axis/v1/events answers. */
    protected int $meetlyStatus = 200;

    /** What Meetly's account actions (POST /api/axis/v1/clients/{ref}/{action}) answer. */
    protected int $accountStatus = 200;

    /** What the faked AI says it read on the next receipt. */
    protected array $reading = [];

    /** PayPal as the tests see it: each order keeps the API (live / sandbox) it was made on. */
    protected array $paypalOrders = [];

    protected array $paypalCalls = [];

    /** Overrides for the next capture PayPal makes (amount, status…). */
    protected array $paypalCapture = [];

    /** The approve link PayPal hands back (a non-paypal.com one must be refused). */
    protected string $paypalApproveBase = 'https://www.sandbox.paypal.com/checkoutnow?token=';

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
        $config->set('session.driver', 'array');
        $config->set('cache.default', 'array');
        $config->set('queue.default', 'sync');
        $config->set('mail.default', 'array');
        // Never a bucket: the public disk is a local folder (and faked in setUp).
        $config->set('filesystems.disks.public', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/disks/public'),
            'url' => 'http://localhost/storage',
            'visibility' => 'public',
            'throw' => false,
        ]);

        // Meetly and PayPal, as the fakes below answer them.
        $config->set('meetly.app_url', self::MEETLY);
        $config->set('meetly.api_token', self::SECRET);
        $config->set('meetly.store_name', 'Meetly');
        $config->set('meetly.paypal', ['client_id' => self::PAYPAL_CLIENT, 'secret' => self::PAYPAL_SECRET, 'mode' => 'live',
            'sandbox_client_id' => null, 'sandbox_secret' => null]);
        $config->set('anisystem.ai_key_secret', 'test-ai-secret');
        // Most tests here sell Pro and Business as two more paid plans; config/meetly.php retires them for good
        // (MeetlyWebinarTimeTest and MeetlyRetiredPlansTest check the real defaults).
        $config->set('meetly.retired_plans', []);
        $config->set('meetly.plans.pro.active', true);
        $config->set('meetly.plans.business.active', true);

        $app['db']->purge();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Meetly tests only run on an in-memory SQLite database. Refusing to touch '
                .$connection->getDriverName().':'.$connection->getDatabaseName().'.');
        }

        Http::preventStrayRequests();
        Storage::fake('public');
        $this->createTables();

        DB::table('anisystem_ai_settings')->insert(['provider' => 'claude', 'apiKey' => AiKeyCipher::encrypt('sk-test'), 'isEnabled' => 1]);
        MeetlySettings::savePay(['gcashNumber' => self::GCASH_NUMBER, 'gcashName' => self::GCASH_NAME, 'supportEmail' => 'help@meetly.test']);
        $this->reading = $this->goodReading(899.0);

        Http::fake([
            'meetly.test/*' => fn ($request) => $this->meetlyAnswer($request),
            'api.anthropic.com/*' => fn () => Http::response([
                'content' => [['type' => 'text', 'text' => json_encode($this->reading)]],
                'usage' => ['input_tokens' => 1500, 'output_tokens' => 200],
            ]),
            'api-m.sandbox.paypal.com/*' => fn ($request) => $this->paypalAnswer($request, 'sandbox'),
            'api-m.paypal.com/*' => fn ($request) => $this->paypalAnswer($request, 'live'),
        ]);
    }

    protected function admin(string $name = 'Test Admin', string $email = 'admin@example.test'): User
    {
        $existing = User::where('email', $email)->first();
        if ($existing) {
            return $existing;
        }

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'delete_status' => 'active',
            'allow_multiple_logins' => true,
        ])->save();

        return $user;
    }

    // ------------------------------------------------------------------
    // Signed calls into /api/meetly/v1 (as Meetly makes them)
    // ------------------------------------------------------------------

    protected function signedHeaders(string $method, string $path, string $body = '', array $query = [], ?int $timestamp = null, string $secret = self::SECRET): array
    {
        $timestamp ??= time();
        $method = strtoupper($method);
        $canonical = in_array($method, ['GET', 'DELETE'], true) ? MeetlySignature::requestLine($method, $path, $query) : $body;

        return [
            'Authorization' => 'Bearer '.$secret,
            'X-Meetly-Timestamp' => (string) $timestamp,
            'X-Meetly-Signature' => MeetlySignature::sign($secret, $timestamp, $canonical),
            'X-Meetly-Request-Id' => 'b7d1c1a4-5a1e-4f0e-9a51-7a3f2f0b1c2d',
            'Accept' => 'application/json',
        ];
    }

    protected function signedJson(string $method, string $uri, array $body, array $headers = [], ?string $raw = null): TestResponse
    {
        $json = $raw ?? (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $server = $this->transformHeadersToServerVars(array_merge($this->signedHeaders($method, $uri, $json), [
            'Content-Type' => 'application/json',
        ], $headers));

        return $this->call(strtoupper($method), $uri, [], [], [], $server, $json);
    }

    protected function signedGet(string $path, array $query = [], array $headers = [], ?int $timestamp = null): TestResponse
    {
        $uri = $path.($query === [] ? '' : '?'.MeetlySignature::query($query));
        $server = $this->transformHeadersToServerVars(array_merge($this->signedHeaders('GET', $path, '', $query, $timestamp), $headers));

        return $this->call('GET', $uri, [], [], [], $server);
    }

    protected function signedMultipart(string $uri, array $payload, ?UploadedFile $file = null, array $headers = []): TestResponse
    {
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $server = $this->transformHeadersToServerVars(array_merge($this->signedHeaders('POST', $uri, $json), [
            'Content-Type' => 'multipart/form-data; boundary=----meetlytest',
        ], $headers));

        return $this->call('POST', $uri, ['payload' => $json], [], $file ? ['proof' => $file] : [], $server);
    }

    // ------------------------------------------------------------------
    // Meetly's own calls, as steps
    // ------------------------------------------------------------------

    /** POST /clients for a client on $plan (ending in a month unless free). */
    protected function upsertClient(string $ref = 'u_123', string $plan = 'free', array $over = []): TestResponse
    {
        return $this->signedJson('POST', '/api/meetly/v1/clients', array_replace([
            'ref' => $ref,
            'name' => 'Lia Santos',
            'email' => 'lia@example.ph',
            'phone' => '09171234567',
            'plan' => $plan,
            'planEndsAt' => $plan === 'free' ? null : now('Asia/Manila')->addMonth()->toIso8601String(),
            'registeredAt' => now('Asia/Manila')->subMonths(2)->toIso8601String(),
            'lastSeenAt' => now('Asia/Manila')->subHour()->toIso8601String(),
            'stats' => ['meetings' => 12, 'meetingMinutes' => 640, 'webinarMinutes' => 300, 'recordings' => 4, 'storageBytes' => 5368709120],
        ], $over));
    }

    /** POST /checkouts; the response. */
    protected function postCheckout(array $item = ['type' => 'plan', 'plan' => 'pro', 'months' => 1], string $ref = 'u_123', array $over = []): TestResponse
    {
        return $this->signedJson('POST', '/api/meetly/v1/checkouts', array_replace([
            'ref' => $ref, 'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'item' => $item, 'ip' => '203.0.113.9',
        ], $over));
    }

    /** A new checkout's token (asserting it was made). */
    protected function checkoutToken(array $item = ['type' => 'plan', 'plan' => 'pro', 'months' => 1], string $ref = 'u_123'): string
    {
        return (string) $this->postCheckout($item, $ref)->assertOk()->json('data.token');
    }

    /** POST /checkouts/{token}/gcash with a receipt. */
    protected function payGcash(string $token, array $over = [], ?string $bytes = null, bool $withFile = true): TestResponse
    {
        $bytes ??= $this->receiptBytes('Receipt '.$token);
        $payload = array_replace(['reference' => self::REF_NO, 'senderNumber' => '0917 123 4567', 'senderName' => 'Lia S.', 'ip' => '203.0.113.9'], $over);

        return $this->signedMultipart('/api/meetly/v1/checkouts/'.$token.'/gcash', $payload, $withFile ? $this->upload($bytes) : null);
    }

    protected function enablePaypal(): void
    {
        MeetlySettings::savePay(['paypalEnabled' => true]);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /** A real JPEG (so finfo says image/jpeg); a different $text gives different bytes. */
    protected function receiptBytes(string $text = 'GCash receipt', int $width = 120, int $height = 200): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 0, 90, 230));
        imagestring($image, 3, 6, 20, mb_substr($text, 0, 16), imagecolorallocate($image, 255, 255, 255));
        imagestring($image, 2, 6, 40, mb_substr(md5($text), 0, 16), imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagejpeg($image, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    protected function upload(string $bytes, string $name = 'receipt.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    /** What the AI reads on a genuine receipt of $amount to our GCash account. */
    protected function goodReading(float $amount, array $over = []): array
    {
        return array_merge([
            'isReceipt' => true, 'app' => 'gcash', 'kind' => 'express_send', 'status' => 'success',
            'amountToRecipient' => $amount, 'amount' => $amount, 'currency' => 'PHP',
            'recipientName' => 'ME•••O JO•N I• T.', 'recipientNumber' => '+63 956 904 4144', 'recipientBank' => 'GCash',
            'senderName' => 'LIA S.', 'senderNumber' => null, 'referenceNumber' => self::REF_NO,
            'dateTime' => now('Asia/Manila')->format('Y-m-d H:i'), 'editingSigns' => [], 'authenticity' => 95, 'notes' => 'A GCash Express Send receipt.',
        ], $over);
    }

    // ------------------------------------------------------------------
    // The faked Meetly
    // ------------------------------------------------------------------

    private function meetlyAnswer($request)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($path === '/api/axis/v1/events') {
            return $this->meetlyStatus < 300
                ? Http::response(['ok' => true], $this->meetlyStatus)
                : Http::response(['message' => 'Down for maintenance.'], $this->meetlyStatus);
        }
        if ($path === '/api/axis/v1/health') {
            return Http::response(['data' => ['app' => 'meetly', 'version' => '1.0.0', 'time' => now('Asia/Manila')->toIso8601String(),
                'users' => 120, 'payingUsers' => 17, 'mother' => true]]);
        }
        if ($request->method() === 'POST' && preg_match('#^/api/axis/v1/clients/([^/]+)/([a-z-]+)$#', $path, $m)) {
            return $this->accountStatus < 300
                ? Http::response(['data' => ['ref' => rawurldecode($m[1]), 'action' => $m[2], 'message' => 'Done in Meetly ('.$m[2].').',
                    'account' => ['isAdmin' => false, 'emailVerified' => true, 'deleted' => $m[2] === 'delete']]], $this->accountStatus)
                : Http::response(['message' => 'Meetly said no.'], $this->accountStatus);
        }
        if (str_starts_with($path, '/api/axis/v1/clients/')) {
            $ref = rawurldecode(substr($path, strlen('/api/axis/v1/clients/')));
            if ($ref === 'u_missing') {
                return Http::response(['message' => 'Not found.'], 404);
            }

            return Http::response(['data' => [
                'ref' => $ref, 'name' => 'Lia Santos', 'email' => 'lia@example.ph', 'plan' => 'pro',
                'planEndsAt' => now('Asia/Manila')->addMonth()->toIso8601String(), 'status' => 'active',
                'createdAt' => now('Asia/Manila')->subMonths(2)->toIso8601String(), 'lastSeenAt' => now('Asia/Manila')->subHour()->toIso8601String(),
                'usage' => ['periodStart' => now('Asia/Manila')->startOfMonth()->toIso8601String(), 'periodEnd' => now('Asia/Manila')->endOfMonth()->toIso8601String(),
                    'meetingMinutes' => 240, 'meetingCapMinutes' => 600,
                    'storageBytes' => 5368709120, 'storageCapBytes' => 53687091200, 'transcriptionMinutes' => 90, 'transcriptionCapMinutes' => 600],
                'webinarTime' => ['minutesLeft' => 85, 'minutesUsedThisCycle' => 35, 'lots' => [['minutes' => 120, 'left' => 85,
                    'expiresAt' => now('Asia/Manila')->addYear()->toIso8601String(), 'source' => 'payment', 'note' => 'Meetly webinar time — 2 hours']]],
                'meetings' => [['title' => 'Weekly sync', 'startedAt' => now('Asia/Manila')->subDay()->toIso8601String(), 'minutes' => 47, 'peak' => 14, 'engine' => 'p2p']],
                'recordings' => 4,
            ]]);
        }

        return Http::response(['message' => 'Not found.'], 404);
    }

    /** The events Meetly received: [request, decoded body], oldest first. */
    protected function meetlyEvents(?string $type = null): array
    {
        return collect(Http::recorded())
            ->filter(fn ($pair) => $pair[0]->url() === self::MEETLY.'/api/axis/v1/events')
            ->map(fn ($pair) => [$pair[0], json_decode($pair[0]->body(), true)])
            ->filter(fn ($e) => $type === null || ($e[1]['type'] ?? null) === $type)
            ->values()
            ->all();
    }

    /** Assert a request to Meetly carries a valid signature for its body/path. */
    protected function assertSignedForMeetly($request): void
    {
        $method = strtoupper($request->method());
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $canonical = in_array($method, ['GET', 'DELETE'], true) ? MeetlySignature::requestLine($method, $path) : $request->body();
        $timestamp = (int) $request->header('X-Meetly-Timestamp')[0];

        $this->assertSame('Bearer '.self::SECRET, $request->header('Authorization')[0]);
        $this->assertLessThanOrEqual(300, abs(time() - $timestamp));
        $this->assertSame(MeetlySignature::sign(self::SECRET, $timestamp, $canonical), $request->header('X-Meetly-Signature')[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $request->header('X-Meetly-Signature')[0]);
        $this->assertSame(MeetlySignature::USER_AGENT, $request->header('User-Agent')[0]);
    }

    // ------------------------------------------------------------------
    // The faked PayPal sandbox
    // ------------------------------------------------------------------

    /** Live takes the MEETLY_PAYPAL_* pair; the Sandbox takes the _SANDBOX pair (or that one, as a sandbox account). */
    private function paypalAnswer($request, string $api)
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $this->paypalCalls[] = [$request->method(), $path, $request->data(), $api];
        if ($path === '/v1/oauth2/token') {
            $pairs = $api === 'live' ? [[self::PAYPAL_CLIENT, self::PAYPAL_SECRET]] : [[self::SANDBOX_CLIENT, self::SANDBOX_SECRET], [self::PAYPAL_CLIENT, self::PAYPAL_SECRET]];
            foreach ($pairs as [$id, $secret]) {
                if ($request->hasHeader('Authorization', 'Basic '.base64_encode($id.':'.$secret))) {
                    return Http::response(['access_token' => 'A21-'.$api, 'expires_in' => 32400]);
                }
            }

            return Http::response(['error' => 'invalid_client'], 401);
        }
        if (! $request->hasHeader('Authorization', 'Bearer A21-'.$api)) {
            return Http::response(['error' => 'invalid_token'], 401);
        }
        if ($request->method() === 'POST' && $path === '/v2/checkout/orders') {
            $id = 'ORDER'.(count($this->paypalOrders) + 1).'XYZ';
            $unit = $request->data()['purchase_units'][0];
            $this->paypalOrders[$id] = ['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED', 'api' => $api,
                'purchase_units' => [['custom_id' => $unit['custom_id'], 'invoice_id' => $unit['invoice_id'], 'amount' => $unit['amount']]]];

            return Http::response(array_diff_key($this->paypalOrders[$id], ['api' => 1]) + ['links' => [['rel' => 'payer-action', 'href' => $this->paypalApproveBase.$id]]], 200);
        }
        if (preg_match('#^/v2/checkout/orders/([A-Z0-9]+)(/capture)?$#', $path, $m)) {
            $order = $this->paypalOrders[$m[1]] ?? null;
            if (! $order || $order['api'] !== $api) {
                return Http::response(['name' => 'RESOURCE_NOT_FOUND', 'details' => [['issue' => 'INVALID_RESOURCE_ID']]], 404);
            }
            if (! empty($m[2])) {
                if ($order['status'] !== 'APPROVED') {
                    return Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => $order['status'] === 'COMPLETED' ? 'ORDER_ALREADY_CAPTURED' : 'ORDER_NOT_APPROVED']]], 422);
                }
                $money = $order['purchase_units'][0]['amount'];
                $order['status'] = 'COMPLETED';
                $order['payer'] = ['email_address' => 'buyer@example.com', 'name' => ['given_name' => 'Lia', 'surname' => 'Santos']];
                $order['purchase_units'][0]['payments']['captures'] = [array_replace_recursive(['id' => 'CAP'.$m[1], 'status' => 'COMPLETED',
                    'amount' => ['currency_code' => $money['currency_code'], 'value' => $money['value']]], $this->paypalCapture)];
                $this->paypalOrders[$m[1]] = $order;
            }

            return Http::response(array_diff_key($order, ['api' => 1]), ! empty($m[2]) ? 201 : 200);
        }

        return Http::response(['name' => 'NOT_FOUND'], 404);
    }

    /** MEETLY_PAYPAL_CLIENT_ID_SANDBOX / _SECRET_SANDBOX set, as on production. */
    protected function sandboxPair(): void
    {
        config(['meetly.paypal.sandbox_client_id' => self::SANDBOX_CLIENT, 'meetly.paypal.sandbox_secret' => self::SANDBOX_SECRET]);
    }

    protected function approveOnPaypal(string $orderId): void
    {
        $this->paypalOrders[$orderId]['status'] = 'APPROVED';
    }

    // ------------------------------------------------------------------

    private function createTables(): void
    {
        // This module's own tables, exactly as they will be made in production.
        $migration = require base_path('database/migrations/2026_12_07_200000_create_meetly_tables.php');
        $migration->up();
        (require base_path('database/migrations/2026_12_08_110500_create_meetly_support_messages_table.php'))->up();
        (require base_path('database/migrations/2026_12_08_120000_add_credits_to_meetly_payments_table.php'))->up();
        (require base_path('database/migrations/2026_12_22_100000_meetly_webinar_time_and_storage.php'))->up();
        (require base_path('database/migrations/2026_12_22_230000_create_meetly_plan_reminders_table.php'))->up();
        (require base_path('database/migrations/2026_12_29_100000_meetly_paypal_sandbox.php'))->up();
        (require base_path('database/migrations/2026_12_30_100000_meetly_usd_payments.php'))->up();
        (require base_path('database/migrations/2026_12_31_200000_meetly_partial_refunds.php'))->up();
        // Settings > Payments (the accounts and switches every business shares) and Sales & Orders' ledger.
        (require base_path('database/migrations/2026_12_29_200000_create_pay_settings.php'))->up();
        (require base_path('database/migrations/2026_12_29_300000_create_sales_orders.php'))->up();
        (require base_path('database/migrations/2026_12_29_400000_sales_orders_ignore.php'))->up();
        (require base_path('database/migrations/2026_12_31_300000_sales_orders_refunded_part.php'))->up();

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

        // AniSystem's AI settings (the receipt check's AI).
        Schema::create('anisystem_ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider')->default('claude');
            $table->text('apiKey')->nullable();
            $table->string('model')->nullable();
            $table->text('systemPrompt')->nullable();
            $table->integer('maxOutputTokens')->default(2000);
            $table->decimal('temperature', 4, 2)->default(0.7);
            $table->boolean('isEnabled')->default(true);
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });

        // The e-commerce tables a paid Meetly payment is logged into, as production
        // has them (enums included, so a wrong status fails).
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
            $table->unsignedBigInteger('usersId');
            $table->string('orderNumber', 50)->unique();
            $table->enum('orderStatus', ['pending', 'paid', 'complete', 'cancelled', 'refunded'])->nullable()->default('pending');
            $table->enum('shippingStatus', ['pending', 'shipped', 'not_applicable'])->nullable()->default('pending');
            $table->string('trackingNumber', 100)->nullable();
            $table->unsignedBigInteger('clientId')->nullable();
            $table->string('clientFirstName', 100)->nullable();
            $table->string('clientMiddleName', 100)->nullable();
            $table->string('clientLastName', 100)->nullable();
            $table->string('clientPhone', 20)->nullable();
            $table->string('clientEmail', 255)->nullable();
            $table->enum('shippingType', ['Regular', 'Cash on Delivery', 'Cash on Pickup'])->nullable();
            $table->string('shippingName', 255)->nullable();
            foreach (['shippingFirstName', 'shippingMiddleName', 'shippingLastName', 'shippingHouseNumber', 'shippingZone', 'shippingMunicipality', 'shippingProvince'] as $column) {
                $table->string($column, 100)->nullable();
            }
            $table->string('shippingPhone', 20)->nullable();
            $table->string('shippingEmail', 255)->nullable();
            $table->string('shippingStreet', 255)->nullable();
            $table->string('shippingZipCode', 20)->nullable();
            foreach (['subtotal', 'shippingTotal', 'discountTotal', 'grandTotal', 'affiliateCommissionTotal', 'netRevenue'] as $column) {
                $table->decimal($column, 15, 2)->default(0);
            }
            $table->text('orderNotes')->nullable();
            $table->enum('paymentMethod', ['manual_gcash', 'manual_bank', 'manual_maya', 'manual_instapay', 'manual_other', 'online_payment', 'cod', 'cop'])->nullable();
            $table->enum('paymentVerificationStatus', ['not_required', 'pending', 'verified', 'rejected'])->default('not_required');
            $table->string('paymentPayerName', 255)->nullable();
            $table->decimal('paymentAmountSent', 15, 2)->nullable();
            $table->string('paymentReferenceNumber', 100)->nullable();
            $table->string('paymentPhoneNumber', 20)->nullable();
            $table->string('paymentBankName', 100)->nullable();
            $table->string('paymentBankAccountName', 255)->nullable();
            $table->string('paymentBankAccountNumber', 50)->nullable();
            $table->string('paymentScreenshot', 500)->nullable();
            $table->timestamp('paymentVerifiedAt')->nullable();
            $table->unsignedBigInteger('paymentVerifiedBy')->nullable();
            $table->text('paymentNotes')->nullable();
            $table->string('recoveryToken', 64)->nullable()->index();
            $table->timestamp('recoveryTokenExpiresAt')->nullable();
            $table->timestamp('recoveryEmailSentAt')->nullable();
            $table->integer('recoveryEmailCount')->default(0);
            $table->boolean('isPackage')->default(false);
            $table->unsignedBigInteger('packageId')->nullable();
            $table->string('packageName', 255)->nullable();
            $table->text('packageDescription')->nullable();
            $table->decimal('packageCalculatedPrice', 15, 2)->nullable();
            $table->decimal('packagePrice', 15, 2)->nullable();
            $table->decimal('packageSavings', 15, 2)->nullable();
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
        });

        Schema::create('ecom_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('orderId');
            $table->unsignedBigInteger('productId')->nullable();
            $table->string('productName', 255);
            $table->string('productStore', 255)->nullable();
            $table->enum('productType', ['ship', 'access'])->default('ship');
            $table->unsignedBigInteger('variantId')->nullable();
            $table->string('variantName', 255)->nullable();
            $table->string('variantSku', 100)->nullable();
            $table->string('variantImage', 500)->nullable();
            $table->decimal('unitPrice', 15, 2)->default(0);
            $table->integer('quantity')->default(1);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->unsignedBigInteger('shippingMethodId')->nullable();
            $table->string('shippingMethodName', 255)->nullable();
            $table->decimal('shippingCost', 15, 2)->default(0);
            $table->unsignedBigInteger('accessClientId')->nullable();
            $table->string('accessClientName', 255)->nullable();
            $table->string('accessClientPhone', 20)->nullable();
            $table->string('accessClientEmail', 255)->nullable();
            $table->integer('deleteStatus')->default(1);
            $table->timestamps();
            $table->foreign('orderId')->references('id')->on('ecom_orders')->onDelete('cascade');
        });

        Schema::create('ecom_order_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('orderId');
            $table->string('orderNumber', 50);
            $table->unsignedBigInteger('userId')->nullable();
            $table->string('userName', 255)->nullable();
            $table->string('actionType', 50);
            $table->string('fieldChanged', 100)->nullable();
            $table->string('previousValue', 255)->nullable();
            $table->string('newValue', 255)->nullable();
            $table->text('description')->nullable();
            $table->string('ipAddress', 45)->nullable();
            $table->text('userAgent')->nullable();
            $table->tinyInteger('deleteStatus')->default(1);
            $table->timestamps();
        });

        // anee.io's own orders, only what the reference check reads.
        Schema::create('as_orders', function (Blueprint $table) {
            $table->id();
            $table->string('orderNumber', 24)->unique();
            $table->string('status', 20)->default('pending');
            $table->string('refNumber', 64)->nullable()->index();
            $table->timestamp('created_at')->nullable();
        });
    }
}
