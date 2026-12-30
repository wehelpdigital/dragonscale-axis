<?php

namespace Tests\Feature\Games;

use App\Console\Commands\GamesPaymentsCommand;
use App\Models\GamePayment;
use App\Models\GameSetting;
use App\Models\GameSiteGame;
use App\Services\Games\GamePayments;
use App\Services\Games\GamesSiteSettings;
use App\Support\AiKeyCipher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Games > Website: the studio website's API (/api/games-site/v1), the web
 * checkout (a game's order, the GCash receipt and the number that paid, the AI's reading and the code's
 * judgement, approval, the game granting the item), and the admin pages. The
 * game server and the AI are faked; nothing leaves the test.
 *
 * Run with: vendor/bin/phpunit -c phpunit.games.xml
 */
class GamesWebsiteTest extends GamesTestCase
{
    private const SITE = 'test-site-token';

    private const TOKEN = 'Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb7cDe0fGh3iJk6l';

    /** What the faked AI says it read on the next receipt. */
    private array $reading = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['games.site.token' => self::SITE, 'anisystem.ai_key_secret' => 'test-ai-secret']);
        Storage::fake('public');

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
        DB::table('anisystem_ai_settings')->insert(['provider' => 'claude', 'apiKey' => AiKeyCipher::encrypt('sk-test'), 'isEnabled' => 1]);

        GamesSiteSettings::savePay(['gcashNumber' => '09569044144', 'gcashName' => 'ME****O JO*N I* T.']);
        $this->reading = $this->goodReading(291.0);

        Http::fake([
            'salpakan.test/*' => fn ($request) => $this->game->handle($request),
            'api.anthropic.com/*' => fn () => Http::response([
                'content' => [['type' => 'text', 'text' => json_encode($this->reading)]],
                'usage' => ['input_tokens' => 1500, 'output_tokens' => 200],
            ]),
        ]);
        $this->game->checkouts[self::TOKEN] = FakeGameServer::checkout(self::TOKEN);
    }

    private function goodReading(float $amount, array $overrides = []): array
    {
        return array_merge([
            'isReceipt' => true, 'app' => 'gcash', 'kind' => 'express_send', 'status' => 'success',
            'amountToRecipient' => $amount, 'amount' => $amount, 'currency' => 'PHP',
            'recipientName' => 'ME•••O JO•N I• T.', 'recipientNumber' => '+63 956 904 4144', 'recipientBank' => 'GCash',
            'senderName' => 'GABRIELA S.', 'referenceNumber' => '1023 796 539709',
            'dateTime' => now('Asia/Manila')->format('Y-m-d H:i'), 'editingSigns' => [], 'authenticity' => 95, 'notes' => 'A GCash Express Send receipt.',
        ], $overrides);
    }

    private function site(string $method, string $path, array $data = [])
    {
        return $this->withToken(self::SITE)->json($method, '/api/games-site/v1' . $path, $data);
    }

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->image('GCash-receipt.png', 720, 1400);
    }

    public function test_the_website_needs_its_token(): void
    {
        $this->getJson('/api/games-site/v1/site')->assertStatus(401);
        $this->withToken('wrong')->getJson('/api/games-site/v1/site')->assertStatus(401);
        config(['games.site.token' => null]);
        $this->withToken(self::SITE)->getJson('/api/games-site/v1/site')->assertStatus(503);
    }

    public function test_the_website_reads_its_settings_and_games(): void
    {
        GamesSiteSettings::saveSite(['siteName' => 'Dragon Scale Games', 'contactEmail' => 'hello@example.com']);
        GameSiteGame::create(['gameKey' => 'hidden_one', 'slug' => 'hidden-one', 'name' => 'Not Yet', 'status' => 'hidden']);

        $this->site('GET', '/site')->assertOk()
            ->assertJsonPath('data.site.siteName', 'Dragon Scale Games')
            ->assertJsonPath('data.site.contactEmail', 'hello@example.com')
            ->assertJsonPath('data.games.0.key', 'salpakan')
            ->assertJsonPath('data.games.0.status', 'live')
            ->assertJsonPath('data.games.0.screenshots.0.url', '/images/games/salpakan/01-match.webp')
            ->assertJsonPath('data.games.1.key', 'tupad')
            ->assertJsonPath('data.games.1.status', 'coming_soon')
            ->assertJsonPath('data.games.1.slug', 'tupad-run')
            ->assertJsonCount(2, 'data.games')
            ->assertJsonPath('data.hidden', ['hidden_one'])
            ->assertJsonPath('data.payments.gcashFee', 1);
    }

    public function test_a_game_deleted_here_is_listed_as_hidden_by_its_own_key(): void
    {
        $admin = $this->admin();
        $tupad = GameSiteGame::where('gameKey', 'tupad')->firstOrFail();

        $this->actingAs($admin)->post(route('games-site.delete'), ['id' => $tupad->id])->assertOk();

        $this->site('GET', '/site')->assertOk()
            ->assertJsonCount(1, 'data.games')
            ->assertJsonPath('data.hidden', ['tupad']);
    }

    public function test_a_checkout_link_opens_one_payment_priced_by_the_game(): void
    {
        $this->site('POST', '/checkouts/not-a-real-token!')->assertStatus(404);
        $this->site('POST', '/checkouts/' . str_repeat('x', 40))->assertStatus(404);

        $this->site('POST', '/checkouts/' . self::TOKEN, ['ip' => '203.0.113.9'])->assertOk()
            ->assertJsonPath('data.status', 'awaiting_payment')
            ->assertJsonPath('data.item.name', 'Lava Pit')
            ->assertJsonPath('data.player', 'Gabriela')
            ->assertJsonPath('data.amounts.price', 290)
            ->assertJsonPath('data.amounts.fee', 1)
            ->assertJsonPath('data.amounts.total', 291)
            ->assertJsonPath('data.methods.gcash.ready', true)
            ->assertJsonPath('data.methods.gcash.number', '0956 904 4144')
            ->assertJsonPath('data.methods.gcash.total', 291)
            ->assertJsonPath('data.methods.paypal.ready', false)
            ->assertJsonPath('data.methods.paypal.amount', 5)
            ->assertJsonPath('data.methods.paypal.currency', 'USD')
            ->assertJsonPath('data.methods.paypal.label', '$5.00')
            ->assertJsonPath('data.canUpload', true);

        // Opened again: the same payment, the game asked once.
        $this->site('POST', '/checkouts/' . self::TOKEN)->assertOk();
        $this->assertSame(1, GamePayment::count());
        $this->assertCount(1, $this->game->requestsTo('checkouts/' . self::TOKEN));
        $this->assertSame('203.0.113.9', GamePayment::first()->buyerIp);

        // A link the game no longer takes payment for.
        $old = str_repeat('Q', 48);
        $this->game->checkouts[$old] = FakeGameServer::checkout($old, ['payable' => false]);
        $this->site('POST', '/checkouts/' . $old)->assertStatus(410);
    }

    public function test_a_good_receipt_is_approved_by_the_ai_and_the_game_gives_the_item(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);

        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt(), 'reference' => '1023796539709'], ['Accept' => 'application/json'])
            ->assertOk();

        // The upload's after-response step read it (the scheduler would have, too): asked again, nothing changes.
        $payment = app(GamePayments::class)->check(GamePayment::first());

        $this->assertSame(GamePayment::PAID, $payment->status, json_encode($payment->aiReport));
        $this->assertSame('pass', $payment->aiStatus);
        $this->assertNotNull($payment->fulfilledAt);
        $this->assertSame([['method' => 'gcash', 'reference' => '1023796539709']], $this->game->fulfilled[self::TOKEN]);
        Storage::disk('public')->assertExists($payment->proofPath);

        $this->site('GET', '/checkouts/' . self::TOKEN)->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.canUpload', false)
            ->assertJsonPath('data.returnUrl', 'https://salpakan.test/play/?paid=' . urlencode($payment->orderId));

        // The AI never sees what the payment expects: only the guide and the task.
        $sent = collect(Http::recorded())->first(fn ($pair) => str_contains($pair[0]->url(), 'anthropic'))[0];
        $this->assertStringNotContainsString('291', json_encode($sent->data()['messages']));
    }

    public function test_a_receipt_for_the_wrong_amount_waits_for_a_person(): void
    {
        $this->reading = $this->goodReading(290.0);
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json'])->assertOk();

        $payment = app(GamePayments::class)->check(GamePayment::first());
        $this->assertSame(GamePayment::REVIEW, $payment->status);
        $this->assertSame('fail', $payment->aiStatus);
        $this->assertArrayNotHasKey(self::TOKEN, $this->game->fulfilled);

        $view = $this->site('GET', '/checkouts/' . self::TOKEN)->assertOk()->json('data');
        $this->assertTrue($view['canUpload'], 'the wrong picture can be replaced before a person looks');
        $this->assertSame('The amount is ₱291.00', $view['check']['problems'][0]['label'] ?? null);

        // A person approves it after checking GCash: the game gives the item.
        $this->actingAs($this->admin())->post(route('games-payments.approve'), ['id' => $payment->id])->assertOk()->assertJsonPath('status', 'paid');
        $this->assertCount(1, $this->game->fulfilled[self::TOKEN]);
    }

    public function test_a_reference_used_before_is_refused_and_a_person_can_reject(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json']);
        app(GamePayments::class)->check(GamePayment::first());
        $this->assertSame(GamePayment::PAID, GamePayment::first()->status);

        // A second order paid with the same receipt (reference) again.
        $second = str_repeat('B', 48);
        $this->game->checkouts[$second] = FakeGameServer::checkout($second);
        $this->site('POST', '/checkouts/' . $second);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . $second . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json']);
        $payment = app(GamePayments::class)->check(GamePayment::where('checkoutToken', $second)->first());
        $this->assertSame(GamePayment::REVIEW, $payment->status);
        $ref = collect($payment->aiReport['checks'])->firstWhere('key', 'ref');
        $this->assertFalse($ref['ok']);

        $this->actingAs($this->admin())->post(route('games-payments.reject'), ['id' => $payment->id, 'note' => ''])->assertStatus(422);
        $this->actingAs($this->admin())->post(route('games-payments.reject'), ['id' => $payment->id, 'note' => 'This receipt was already used for another purchase.'])->assertOk();
        $this->site('GET', '/checkouts/' . $second)->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.note', 'This receipt was already used for another purchase.')
            ->assertJsonPath('data.canUpload', false);
    }

    public function test_uploads_are_pictures_and_limited(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => UploadedFile::fake()->create('receipt.pdf', 40, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->reading = $this->goodReading(1.0);
        for ($i = 0; $i < GamePayment::MAX_UPLOADS; $i++) {
            $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json'])->assertOk();
            app(GamePayments::class)->check(GamePayment::first());
        }
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json'])
            ->assertStatus(409);
    }

    public function test_the_scheduler_delivers_approvals_the_game_missed_and_expires_unpaid_links(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->game->failures['checkouts/' . self::TOKEN . '/fulfill'] = 503;
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json']);

        $payment = app(GamePayments::class)->check(GamePayment::first());
        $this->assertSame(GamePayment::APPROVED, $payment->status);
        $this->assertNotNull($payment->fulfillError);

        unset($this->game->failures['checkouts/' . self::TOKEN . '/fulfill']);
        $this->artisan(GamesPaymentsCommand::class)->assertSuccessful();
        $this->assertSame(GamePayment::PAID, GamePayment::first()->status);

        $stale = str_repeat('C', 48);
        $this->game->checkouts[$stale] = FakeGameServer::checkout($stale);
        $this->site('POST', '/checkouts/' . $stale);
        GamePayment::where('checkoutToken', $stale)->update(['expiresAt' => now()->subMinute()]);
        $this->artisan(GamesPaymentsCommand::class)->assertSuccessful();
        $this->assertSame(GamePayment::EXPIRED, GamePayment::where('checkoutToken', $stale)->first()->status);
    }

    public function test_the_admin_pages_open_and_the_rate_reaches_the_game(): void
    {
        $admin = $this->admin();
        $this->site('POST', '/checkouts/' . self::TOKEN);

        $this->actingAs($admin)->get(route('games-site.index'))->assertOk()->assertSee('Salpak Generals!');
        $this->actingAs($admin)->get(route('games-site.edit', ['id' => GameSiteGame::first()->id]))->assertOk()->assertSee('salpak-generals');
        $this->actingAs($admin)->get(route('games-payments.index'))->assertOk()->assertSee('Lava Pit');
        $this->actingAs($admin)->getJson(route('games-payments.show', ['id' => GamePayment::first()->id]))->assertOk()->assertJsonPath('payment.total', 291);

        $this->actingAs($admin)->post(route('games-payments.settings'), [
            'gcashNumber' => '0917 123 4567', 'gcashName' => 'JU*N DE* C.', 'gcashFee' => 7, 'reviewHours' => 12, 'aiCheck' => 1,
        ])->assertRedirect(route('games-payments.index'));
        $this->assertSame('09171234567', GamesSiteSettings::pay()['gcashNumber']);
        $this->assertFalse(GamesSiteSettings::pay()['aiAutoApprove']);

        $this->actingAs($admin)->post(route('games-site.save'), [
            'id' => GameSiteGame::first()->id, 'name' => 'Salpak Generals!', 'gameKey' => 'salpakan', 'slug' => 'salpak-generals',
            'status' => 'live', 'tagline' => 'A new line', 'platforms' => [['key' => 'web', 'status' => 'live', 'url' => '']],
            'features' => [['title' => 'One', 'text' => 'Two']], 'screenshots' => [['url' => '/images/games/salpakan/01-match.webp', 'caption' => 'Kept']],
        ])->assertRedirect(route('games-site.index'));
        $this->assertSame('A new line', GameSiteGame::first()->tagline);

        $this->actingAs($admin)->postJson(route('games-salpakan-settings.rate'), ['usdToPhpRate' => 59.5])->assertOk();
        $this->assertSame(['php_per_usd' => 59.5], $this->game->settingsPut);
        $this->assertSame('59.5', GameSetting::getValue('salpakan', 'usdToPhpRate'));
    }

    public function test_an_entry_still_named_salpakan_tactics_takes_the_new_name(): void
    {
        $game = GameSiteGame::first();
        DB::table('games_site_games')->where('id', $game->id)->update([
            'name' => 'Salpakan Tactics!', 'slug' => 'salpakan-tactics', 'tagline' => 'Typed in by hand.',
            'summary' => 'The Filipino battlefield classic, rebuilt as a bright 3D board game. Hide your ranks.',
            'description' => "Salpakan Tactics! keeps the game you grew up with.\n\nSalpakan is the classic.",
            'features' => json_encode([['title' => 'Why Salpakan Tactics?', 'text' => 'Because.']]),
        ]);

        (require database_path('migrations/2026_12_15_100000_salpak_generals_on_the_website.php'))->up();

        $game->refresh();
        $this->assertSame('Salpak Generals!', $game->name);
        $this->assertSame('salpak-generals', $game->slug);
        $this->assertSame('Typed in by hand.', $game->tagline);
        $this->assertSame('The classic board game of hidden ranks, rebuilt in bright 3D. Hide your ranks.', $game->summary);
        $this->assertSame("Salpak Generals! keeps the game you grew up with.\n\nSalpakan is the classic.", $game->description);
        $this->assertSame('Why Salpak Generals?', $game->features[0]['title']);
        $this->site('GET', '/site')->assertOk()
            ->assertJsonPath('data.games.0.slug', 'salpak-generals')->assertJsonPath('data.games.0.name', 'Salpak Generals!');

        // Run again, or on an entry someone already renamed: nothing changes.
        DB::table('games_site_games')->where('id', $game->id)->update(['name' => 'My own name']);
        (require database_path('migrations/2026_12_15_100000_salpak_generals_on_the_website.php'))->up();
        $this->assertSame('My own name', $game->fresh()->name);
    }

    public function test_the_android_app_turns_live_on_the_website(): void
    {
        $game = GameSiteGame::first();
        $migration = database_path('migrations/2026_12_19_100000_salpak_generals_android_is_live.php');
        $play = 'https://play.google.com/store/apps/details?id=com.dragonscalegames.salpakan';
        $seeded = [['key' => 'web', 'status' => 'live', 'url' => ''], ['key' => 'android', 'status' => 'soon', 'url' => ''], ['key' => 'steam', 'status' => 'soon', 'url' => '']];

        DB::table('games_site_games')->where('id', $game->id)->update(['platforms' => json_encode($seeded)]);
        (require $migration)->up();
        $this->assertSame(['key' => 'android', 'status' => 'live', 'url' => $play], $game->fresh()->platforms[1]);
        $this->assertSame('soon', $game->fresh()->platforms[2]['status']);
        $this->site('GET', '/site')->assertOk()->assertJsonPath('data.games.0.platforms.1.url', $play);

        // An Android entry someone already edited is kept.
        $edited = $seeded;
        $edited[1] = ['key' => 'android', 'status' => 'soon', 'url' => 'https://example.com/beta'];
        DB::table('games_site_games')->where('id', $game->id)->update(['platforms' => json_encode($edited)]);
        (require $migration)->up();
        $this->assertSame('https://example.com/beta', $game->fresh()->platforms[1]['url']);

        // No Android entry at all: one is added after the web.
        DB::table('games_site_games')->where('id', $game->id)->update(['platforms' => json_encode([$seeded[0], $seeded[2]])]);
        (require $migration)->up();
        $this->assertSame(['web', 'android', 'steam'], array_column($game->fresh()->platforms, 'key'));
    }

    // ---- The GCash fee: what the AI's reading costs ----

    public function test_the_gcash_fee_is_what_the_ai_check_costs_in_tokens(): void
    {
        // No readings yet: the estimate (5,000 in, 600 out) on Claude Sonnet at $2/$10 a million and ₱58: ₱0.93, so ₱1.
        $quote = \App\Services\Games\GamesReceiptFee::quote();
        $this->assertSame('estimate', $quote['source']);
        $this->assertSame(1, $quote['fee']);
        $this->assertSame(0.93, $quote['phpPerCheck']);

        // Measured: the 90th percentile of real readings, on the model in use (Opus, $4/$20), times the readings a payment takes.
        DB::table('anisystem_ai_settings')->update(['model' => 'claude-opus-5-5']);
        foreach ([[18000, 1500, 1], [20000, 2000, 1], [9000, 900, 1], [12000, 1000, 2], [15000, 1200, 1]] as $i => [$in, $out, $uploads]) {
            GamePayment::create(['gameKey' => 'salpakan', 'checkoutToken' => str_repeat((string) $i, 30), 'status' => GamePayment::PAID, 'proofUploads' => $uploads,
                'aiReport' => ['verdict' => 'pass', 'tokens' => ['in' => $in, 'out' => $out]]]);
        }
        \App\Services\Games\GamesReceiptFee::forget();
        $quote = \App\Services\Games\GamesReceiptFee::quote();
        $this->assertSame('measured', $quote['source']);
        $this->assertSame([20000, 2000], [$quote['tokensIn'], $quote['tokensOut']]);
        $this->assertSame(1.2, $quote['checksPerPayment']);
        // ($0.08 + $0.04) x ₱58 = ₱6.96 a reading, x 1.2 = ₱8.35: ₱9.
        $this->assertSame(6.96, $quote['phpPerCheck']);
        $this->assertSame(9, $quote['fee']);
        $this->assertSame(9.0, GamesSiteSettings::gcashFee());

        // A fixed fee instead; and none at all while the AI doesn't read receipts.
        GamesSiteSettings::savePay(['gcashFeeMode' => 'fixed', 'gcashFee' => 4]);
        $this->assertSame(4.0, GamesSiteSettings::gcashFee());
        GamesSiteSettings::savePay(['aiCheck' => false]);
        $this->assertSame(0.0, GamesSiteSettings::gcashFee());
    }

    public function test_each_reading_keeps_its_tokens_and_cost(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt(), 'reference' => '1023796539709', 'senderNumber' => '09171234567'], ['Accept' => 'application/json'])->assertOk();
        $payment = app(GamePayments::class)->check(GamePayment::first());

        $this->assertSame(['in' => 1500, 'out' => 200], $payment->aiReport['tokens']);
        // 1,500 x $2 + 200 x $10 a million = $0.005, x ₱58.
        $this->assertSame(0.29, $payment->aiReport['cost']['php']);
    }

    // ---- GCash: the number that paid ----

    public function test_gcash_takes_the_number_that_paid_and_a_person_sees_it(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $send = fn (array $fields) => $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash',
            ['proof' => $this->receipt(), 'reference' => '1023796539709'] + $fields, ['Accept' => 'application/json']);

        $send(['senderNumber' => '12345'])->assertStatus(422)->assertJsonPath('message', 'The number you paid from looks like 09XX XXX XXXX.');
        $send(['senderNumber' => '+63 917 123 4567', 'senderName' => 'Gabriela S.'])->assertOk();

        $payment = GamePayment::first();
        $this->assertSame('09171234567', $payment->senderNumber);
        $this->assertSame('Gabriela S.', $payment->senderName);

        $this->actingAs($this->admin())->getJson(route('games-payments.show', ['id' => $payment->id]))->assertOk()
            ->assertJsonPath('payment.senderNumber', '0917 123 4567')
            ->assertJsonPath('payment.senderName', 'Gabriela S.')
            ->assertJsonPath('payment.methodKey', 'gcash');
        $this->actingAs($this->admin())->get(route('games-payments.index', ['q' => '0917 123']))->assertOk()->assertSee('0917 123 4567');
    }

    public function test_a_receipt_from_another_number_waits_for_a_person(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->reading = $this->goodReading(291.0, ['senderNumber' => '+63 905 *** 7788']);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash',
            ['proof' => $this->receipt(), 'reference' => '1023796539709', 'senderNumber' => '09171234567'], ['Accept' => 'application/json'])->assertOk();

        $payment = app(GamePayments::class)->check(GamePayment::first());
        $this->assertSame(GamePayment::REVIEW, $payment->status);
        $this->assertSame('unsure', $payment->aiStatus, 'another number is for a person to look at, not a refusal');
        $this->assertNull(collect($payment->aiReport['checks'])->firstWhere('key', 'sender')['ok']);

        // The same number (masked as receipts print it): every check passes.
        $second = str_repeat('D', 48);
        $this->game->checkouts[$second] = FakeGameServer::checkout($second);
        $this->site('POST', '/checkouts/' . $second);
        $this->reading = $this->goodReading(291.0, ['senderNumber' => '+63 917 *** 4567', 'referenceNumber' => '5011 222 333444']);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . $second . '/gcash',
            ['proof' => UploadedFile::fake()->image('other.png', 700, 1300), 'reference' => '5011222333444', 'senderNumber' => '09171234567'], ['Accept' => 'application/json'])->assertOk();
        $payment = app(GamePayments::class)->check(GamePayment::where('checkoutToken', $second)->first());
        $this->assertSame(GamePayment::PAID, $payment->status, json_encode($payment->aiReport['checks']));
        $this->assertTrue(collect($payment->aiReport['checks'])->firstWhere('key', 'sender')['ok']);
    }

    // ---- PayPal ----

    /** PayPal's sandbox as the tests see it: orders made, their status, captures. */
    private array $paypalOrders = [];

    private array $paypalCalls = [];

    private function fakePaypal(array $capture = []): void
    {
        GamesSiteSettings::savePay(['paypalEnabled' => true, 'paypalMode' => 'sandbox', 'paypalClientId' => 'AbCdClient-1',
            'paypalSecret' => GamesSiteSettings::encryptSecret('sandbox-secret'), 'paypalCurrency' => 'USD']);

        // Added to setUp's fakes (every matching fake is asked, so the game and the AI aren't faked twice).
        Http::fake([
            'api-m.sandbox.paypal.com/*' => function ($request) use ($capture) {
                $path = parse_url($request->url(), PHP_URL_PATH);
                $this->paypalCalls[] = [$request->method(), $path, $request->data(), $request->header('PayPal-Request-Id')[0] ?? null];
                if ($path === '/v1/oauth2/token') {
                    return $request->hasHeader('Authorization', 'Basic ' . base64_encode('AbCdClient-1:sandbox-secret'))
                        ? Http::response(['access_token' => 'A21-token', 'expires_in' => 32400])
                        : Http::response(['error' => 'invalid_client'], 401);
                }
                if ($request->method() === 'POST' && $path === '/v2/checkout/orders') {
                    $id = 'ORDER' . (count($this->paypalOrders) + 1) . 'XYZ';
                    $unit = $request->data()['purchase_units'][0];
                    $this->paypalOrders[$id] = ['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED', 'purchase_units' => [['custom_id' => $unit['custom_id'], 'invoice_id' => $unit['invoice_id'], 'amount' => $unit['amount']]]];

                    return Http::response($this->paypalOrders[$id] + ['links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=' . $id]]], 200);
                }
                if (preg_match('#^/v2/checkout/orders/([A-Z0-9]+)(/capture)?$#', $path, $m)) {
                    $order = $this->paypalOrders[$m[1]] ?? null;
                    if (! $order) {
                        return Http::response(['name' => 'RESOURCE_NOT_FOUND', 'details' => [['issue' => 'INVALID_RESOURCE_ID']]], 404);
                    }
                    if (! empty($m[2])) {
                        if ($order['status'] !== 'APPROVED') {
                            return Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => $order['status'] === 'COMPLETED' ? 'ORDER_ALREADY_CAPTURED' : 'ORDER_NOT_APPROVED']]], 422);
                        }
                        $money = $order['purchase_units'][0]['amount'];
                        $order['status'] = 'COMPLETED';
                        $order['payer'] = ['email_address' => 'buyer@example.com', 'name' => ['given_name' => 'Gabriela', 'surname' => 'Silang']];
                        $order['purchase_units'][0]['payments']['captures'] = [array_replace(['id' => 'CAP' . $m[1], 'status' => 'COMPLETED',
                            'amount' => ['currency_code' => $money['currency_code'], 'value' => $money['value']]], $capture)];
                        $this->paypalOrders[$m[1]] = $order;
                    }

                    return Http::response($order, ! empty($m[2]) ? 201 : 200);
                }

                return Http::response(['name' => 'NOT_FOUND'], 404);
            },
        ]);
    }

    private function approveOnPaypal(string $orderId): void
    {
        $this->paypalOrders[$orderId]['status'] = 'APPROVED';
    }

    public function test_paypal_is_hidden_until_it_is_set_up(): void
    {
        $this->site('POST', '/checkouts/' . self::TOKEN)->assertJsonPath('data.methods.paypal.ready', false);
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal', ['returnUrl' => 'https://site.test/pay/r', 'cancelUrl' => 'https://site.test/pay/c'])
            ->assertStatus(503);

        // Switched on without a secret: still hidden.
        GamesSiteSettings::savePay(['paypalEnabled' => true, 'paypalClientId' => 'AbCdClient-1']);
        $this->assertFalse(GamesSiteSettings::paypalReady());
        $this->site('GET', '/site')->assertJsonPath('data.payments.paypalReady', false);
    }

    public function test_paypal_pays_with_no_fee_and_the_game_gives_the_item(): void
    {
        $this->fakePaypal();
        $this->site('POST', '/checkouts/' . self::TOKEN)->assertJsonPath('data.methods.paypal.ready', true);

        $start = $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal', ['returnUrl' => 'https://site.test/pay/' . self::TOKEN . '/paypal', 'cancelUrl' => 'https://site.test/pay/' . self::TOKEN])
            ->assertOk()->assertJsonPath('approveUrl', 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER1XYZ')->json();
        $this->assertSame('awaiting_payment', $start['data']['status']);

        // What PayPal was asked for: the game's USD price, this payment as custom_id, the game's order as invoice.
        $payment = GamePayment::first();
        $create = collect($this->paypalCalls)->first(fn ($c) => $c[0] === 'POST' && $c[1] === '/v2/checkout/orders');
        $unit = $create[2]['purchase_units'][0];
        $this->assertSame(['currency_code' => 'USD', 'value' => '5.00'], array_intersect_key($unit['amount'], ['currency_code' => 1, 'value' => 1]));
        $this->assertSame('games_payments:' . $payment->id, $unit['custom_id']);
        $this->assertSame($payment->orderId, $unit['invoice_id']);
        $this->assertSame('DIGITAL_GOODS', $unit['items'][0]['category']);
        $this->assertSame('NO_SHIPPING', $create[2]['payment_source']['paypal']['experience_context']['shipping_preference']);
        $this->assertSame('https://site.test/pay/' . self::TOKEN . '/paypal', $create[2]['payment_source']['paypal']['experience_context']['return_url']);

        // Back before approving: nothing is taken.
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertStatus(409);

        $this->approveOnPaypal('ORDER1XYZ');
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.method', 'paypal')
            ->assertJsonPath('data.paypal.capture', 'CAPORDER1XYZ');

        $payment = $payment->fresh();
        $this->assertSame([['method' => 'paypal', 'reference' => 'CAPORDER1XYZ']], $this->game->fulfilled[self::TOKEN]);
        $this->assertSame('0.00', (string) $payment->feePhp);
        $this->assertSame('290.00', (string) $payment->totalPhp);
        $this->assertSame('buyer@example.com (Gabriela Silang)', $payment->paypalPayer);
        $this->assertNull($payment->aiStatus, 'PayPal payments are never read by the AI');
        $this->assertSame('capture-ORDER1XYZ', collect($this->paypalCalls)->first(fn ($c) => str_ends_with($c[1], '/capture'))[3]);

        // Coming back again (a reload) changes nothing; a GCash receipt is no longer taken.
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertCount(1, $this->game->fulfilled[self::TOKEN]);
        $this->withToken(self::SITE)->post('/api/games-site/v1/checkouts/' . self::TOKEN . '/gcash', ['proof' => $this->receipt()], ['Accept' => 'application/json'])->assertStatus(409);

        $this->actingAs($this->admin())->getJson(route('games-payments.show', ['id' => $payment->id]))->assertOk()
            ->assertJsonPath('payment.methodKey', 'paypal')
            ->assertJsonPath('payment.paypal.captureId', 'CAPORDER1XYZ')
            ->assertJsonPath('payment.paypal.amount', 5);
        $this->actingAs($this->admin())->get(route('games-payments.index', ['method' => 'paypal']))->assertOk()->assertSee('buyer@example.com');
    }

    public function test_paypal_orders_must_be_this_payments_and_for_the_right_amount(): void
    {
        $this->fakePaypal(['amount' => ['currency_code' => 'USD', 'value' => '1.00']]);
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $other = str_repeat('E', 48);
        $this->game->checkouts[$other] = FakeGameServer::checkout($other);
        $this->site('POST', '/checkouts/' . $other);

        // An order made for the other payment can't pay this one; nor an id PayPal doesn't know, nor nonsense.
        $this->site('POST', '/checkouts/' . $other . '/paypal', ['returnUrl' => 'https://site.test/r', 'cancelUrl' => 'https://site.test/c'])->assertOk();
        $this->approveOnPaypal('ORDER1XYZ');
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertStatus(404);
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'NOSUCHORDER'])->assertStatus(404);
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'x"; drop'])->assertStatus(404);
        $this->assertSame(GamePayment::AWAITING, GamePayment::where('checkoutToken', self::TOKEN)->first()->status);

        // PayPal took less than the order asked: a person checks before the item is given.
        $this->site('POST', '/checkouts/' . $other . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertOk()->assertJsonPath('data.status', 'review');
        $this->assertArrayNotHasKey($other, $this->game->fulfilled);
        $this->assertStringContainsString('PayPal took USD 1.00, the order asked USD 5.00', GamePayment::where('checkoutToken', $other)->first()->reviewNote);
    }

    public function test_paypal_in_pesos_charges_the_peso_price(): void
    {
        $this->fakePaypal();
        GamesSiteSettings::savePay(['paypalCurrency' => 'PHP']);
        $this->site('POST', '/checkouts/' . self::TOKEN)->assertJsonPath('data.methods.paypal.label', '₱290.00');
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal', ['returnUrl' => 'https://site.test/r', 'cancelUrl' => 'https://site.test/c'])->assertOk();
        $create = collect($this->paypalCalls)->first(fn ($c) => $c[0] === 'POST' && $c[1] === '/v2/checkout/orders');
        $this->assertSame('PHP', $create[2]['purchase_units'][0]['amount']['currency_code']);
        $this->assertSame('290.00', $create[2]['purchase_units'][0]['amount']['value']);

        // Changing the setting later never changes an order already made.
        GamesSiteSettings::savePay(['paypalCurrency' => 'USD']);
        $this->approveOnPaypal('ORDER1XYZ');
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertOk()->assertJsonPath('data.status', 'paid');
    }

    public function test_the_scheduler_finishes_a_paypal_payment_the_buyer_never_came_back_from(): void
    {
        $this->fakePaypal();
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal', ['returnUrl' => 'https://site.test/r', 'cancelUrl' => 'https://site.test/c'])->assertOk();

        // Not approved yet: asked once, then left alone for two minutes.
        $this->artisan(GamesPaymentsCommand::class)->assertSuccessful();
        $this->artisan(GamesPaymentsCommand::class)->assertSuccessful();
        $this->assertCount(1, collect($this->paypalCalls)->filter(fn ($c) => $c[0] === 'GET'));
        $this->assertSame(GamePayment::AWAITING, GamePayment::first()->status);

        // Approved on PayPal, the tab closed: the scheduler takes the money and the game gives the item.
        $this->approveOnPaypal('ORDER1XYZ');
        $this->travel(3)->minutes();
        $this->artisan(GamesPaymentsCommand::class)->assertSuccessful();
        $this->assertSame(GamePayment::PAID, GamePayment::first()->status);
        $this->assertSame('paypal', $this->game->fulfilled[self::TOKEN][0]['method']);
    }

    public function test_paypal_holding_the_money_waits_and_is_asked_again(): void
    {
        $this->fakePaypal(['status' => 'PENDING', 'status_details' => ['reason' => 'PENDING_REVIEW']]);
        $this->site('POST', '/checkouts/' . self::TOKEN);
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal', ['returnUrl' => 'https://site.test/r', 'cancelUrl' => 'https://site.test/c']);
        $this->approveOnPaypal('ORDER1XYZ');
        $this->site('POST', '/checkouts/' . self::TOKEN . '/paypal/capture', ['orderId' => 'ORDER1XYZ'])->assertOk()->assertJsonPath('data.status', 'checking');

        // The AI never picks it up; PayPal releases it and the next round gives the item.
        app(GamePayments::class)->check(GamePayment::first());
        $this->assertNull(GamePayment::first()->aiStatus);
        $this->paypalOrders['ORDER1XYZ']['purchase_units'][0]['payments']['captures'][0]['status'] = 'COMPLETED';
        $this->travel(3)->minutes();
        $this->artisan(GamesPaymentsCommand::class)->assertSuccessful();
        $this->assertSame(GamePayment::PAID, GamePayment::first()->status);
    }

    public function test_the_paypal_account_is_set_in_payments_and_its_secret_kept_encrypted(): void
    {
        $admin = $this->admin();
        $this->fakePaypal();
        GamesSiteSettings::savePay(['paypalEnabled' => false, 'paypalClientId' => '', 'paypalSecret' => '']);
        $form = ['gcashNumber' => '09569044144', 'gcashName' => 'ME****O JO*N I* T.', 'gcashFeeMode' => 'ai', 'gcashFee' => 5, 'reviewHours' => 24, 'aiCheck' => 1, 'aiAutoApprove' => 1];

        $this->actingAs($admin)->post(route('games-payments.settings'), $form + ['paypalEnabled' => 1, 'paypalMode' => 'sandbox', 'paypalClientId' => 'AbCdClient-1',
            'paypalSecret' => 'sandbox-secret', 'paypalCurrency' => 'USD'])->assertRedirect(route('games-payments.index'));
        $this->assertTrue(GamesSiteSettings::paypalReady());
        $stored = json_encode(GameSetting::getJson('site', 'pay'));
        $this->assertStringNotContainsString('sandbox-secret', $stored, 'the secret is never stored as typed');
        $this->assertSame('sandbox-secret', GamesSiteSettings::paypal()['secret']);

        // Saved again with the secret left blank: it stays. The page never shows it.
        $this->actingAs($admin)->post(route('games-payments.settings'), $form + ['paypalEnabled' => 1, 'paypalMode' => 'live', 'paypalClientId' => 'AbCdClient-1', 'paypalSecret' => '', 'paypalCurrency' => 'USD']);
        $this->assertSame('sandbox-secret', GamesSiteSettings::paypal()['secret']);
        $this->assertSame('live', GamesSiteSettings::paypal()['mode']);
        $this->actingAs($admin)->get(route('games-payments.index'))->assertOk()->assertSee('Saved (encrypted)')->assertDontSee('sandbox-secret');

        GamesSiteSettings::savePay(['paypalMode' => 'sandbox']);
        $this->actingAs($admin)->postJson(route('games-payments.paypal-test'))->assertOk()->assertJsonPath('success', true);
        GamesSiteSettings::savePay(['paypalSecret' => GamesSiteSettings::encryptSecret('wrong')]);
        $this->actingAs($admin)->postJson(route('games-payments.paypal-test'))->assertStatus(422)->assertJsonPath('success', false);

        $this->actingAs($admin)->post(route('games-payments.settings'), $form + ['paypalEnabled' => 1, 'paypalClientId' => 'AbCdClient-1', 'paypalSecretReset' => 1]);
        $this->assertFalse(GamesSiteSettings::paypalReady());
    }
}
