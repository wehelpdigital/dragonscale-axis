<?php

namespace Tests\Feature\Games;

use App\Models\GameAdDaily;
use App\Models\GamePlayer;
use App\Models\GamePlayerActivity;
use App\Models\GameRun;
use App\Services\Games\TupadGame;
use Illuminate\Support\Facades\Http;

/** Tupad Run's app and /api/tupad/v1. */
class TupadApiTest extends GamesTestCase
{
    private const DEVICE = 'phone-one-0123456789abcdef';

    private const CLIENT = 'tupad-test.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['games.tupad.api_key' => null, 'games.tupad.google_client_ids' => []]);
    }

    /** @return array{0: string, 1: array} the token and the answer */
    private function hello(string $device = self::DEVICE, array $extra = [], ?string $token = null): array
    {
        $this->flushHeaders();
        $request = $token ? $this->withToken($token) : $this;
        $answer = $request->withHeader('CF-IPCountry', 'PH')
            ->postJson('/api/tupad/v1/hello', ['device_id' => $device, 'platform' => 'android', 'app_version' => '0.9.0', 'locale' => 'en_PH'] + $extra)
            ->assertOk()->assertJsonPath('ok', true)->json();
        $this->flushHeaders();

        return [$answer['token'], $answer];
    }

    private function endRun(string $token, array $values): \Illuminate\Testing\TestResponse
    {
        $this->flushHeaders();

        return $this->withToken($token)->postJson('/api/tupad/v1/run', $values + ['level' => 1, 'map' => 'purok', 'result' => 'died', 'score' => 1000, 'seconds' => 60]);
    }

    public function test_hello_makes_the_player_once_per_phone_and_counts_the_session(): void
    {
        [$token, $first] = $this->hello(self::DEVICE, ['name' => '  Juan   dela Cruz ', 'character' => 'girl']);
        $this->assertTrue($first['new']);
        $this->assertSame('Juan dela Cruz', $first['player']['name']);
        $this->assertTrue($first['config']['ads']['placements']['death']);
        $this->assertSame(30, $first['config']['ads']['min_gap_seconds']);
        $this->assertEqualsWithDelta(time(), $first['config']['server_unix'], 5);
        $this->assertSame('ca-app-pub-3940256099942544/1033173712', $first['config']['ads']['units']['android']['interstitial']);

        // Same phone, token or not: the same player, the same token.
        [$again, $second] = $this->hello(self::DEVICE, [], $token);
        [$noToken] = $this->hello();
        $this->assertFalse($second['new']);
        $this->assertSame($token, $again);
        $this->assertSame($token, $noToken);

        $player = GamePlayer::forGame('tupad')->sole();
        $this->assertSame('girl', $player->characterKey);
        $this->assertSame('PH', $player->countryCode);
        $this->assertSame('Philippines', $player->country);
        $this->assertSame('android', $player->lastPlatform);
        $this->assertSame('0.9.0', $player->appVersion);
        $this->assertSame('skipped', $player->acumbamailStatus);
        $this->assertNotSame($token, $player->apiTokenHash);
        $this->assertArrayNotHasKey('apiTokenHash', $player->toArray());

        $this->assertSame(3, (int) GamePlayerActivity::where('gameKey', 'tupad')->sole()->sessions);

        // Another phone: another player.
        [$other] = $this->hello('phone-two-0123456789abcdef');
        $this->assertNotSame($token, $other);
        $this->assertSame(2, GamePlayer::forGame('tupad')->count());

        $this->postJson('/api/tupad/v1/hello', ['device_id' => 'short'])->assertStatus(422)->assertJsonPath('ok', false);
    }

    public function test_the_player_routes_need_the_token(): void
    {
        $this->postJson('/api/tupad/v1/run', ['level' => 1])->assertStatus(401)->assertJsonPath('error', 'bad token');
        $this->withToken(str_repeat('x', 48))->getJson('/api/tupad/v1/save')->assertStatus(401);

        [$token] = $this->hello();
        GamePlayer::forGame('tupad')->update(['isBanned' => true]);
        $this->withToken($token)->getJson('/api/tupad/v1/save')->assertStatus(403)->assertJsonPath('error', 'banned');
    }

    public function test_runs_add_up_on_the_player_and_today(): void
    {
        [$token] = $this->hello();

        $this->endRun($token, ['level' => 1, 'result' => 'cleared', 'score' => 4200, 'trash' => 180, 'money' => 120, 'seconds' => 95, 'character' => 'boy'])
            ->assertOk()->assertJsonPath('best', 4200)->assertJsonPath('rank', 1)->assertJsonPath('levelReached', 1)->assertJsonPath('flagged', false);
        $this->endRun($token, ['level' => 2, 'map' => 'palengke', 'result' => 'died', 'caught_by' => 'Dogs', 'score' => 1500, 'trash' => 60, 'seconds' => 45])
            ->assertOk()->assertJsonPath('best', 4200)->assertJsonPath('levelReached', 2);

        $player = GamePlayer::forGame('tupad')->sole();
        $this->assertSame(2, $player->gamesPlayed);
        $this->assertSame(1, $player->wins);
        $this->assertSame(1, $player->losses);
        $this->assertSame(5700, (int) $player->totalScore);
        $this->assertSame(240, (int) $player->trashCollected);
        $this->assertSame(120, (int) $player->moneyEarned);
        $this->assertSame(140, (int) $player->secondsPlayed);
        $this->assertSame('boy', $player->characterKey);

        $run = GameRun::forGame('tupad')->latest('id')->first();
        $this->assertSame('dogs', $run->caughtBy);
        $this->assertSame('palengke', $run->mapKey);
        $this->assertSame('Caught', $run->resultLabel());

        $day = GamePlayerActivity::where('gameKey', 'tupad')->sole();
        $this->assertSame(2, (int) $day->matchesPlayed);
        $this->assertSame(1, (int) $day->matchesWon);
        $this->assertSame(2, (int) $day->minutesPlayed);

        $this->endRun($token, ['result' => 'won'])->assertStatus(422);
        $this->endRun($token, ['level' => 1000])->assertStatus(422);
    }

    public function test_an_impossible_score_is_kept_but_flagged_out_of_the_rankings(): void
    {
        [$token] = $this->hello();
        $this->endRun($token, ['score' => 999999, 'seconds' => 10])->assertOk()->assertJsonPath('flagged', true)->assertJsonPath('best', 0);

        $player = GamePlayer::forGame('tupad')->sole();
        $this->assertSame(0, (int) $player->bestScore);
        $this->assertSame(0, (int) $player->totalScore);
        $this->assertTrue(GameRun::forGame('tupad')->sole()->isFlagged);
        $this->getJson('/api/tupad/v1/top?period=today')->assertOk()->assertJsonCount(0, 'scores');
    }

    public function test_runs_are_signed_once_the_api_key_is_set(): void
    {
        config(['games.tupad.api_key' => 'test-tupad-key']);
        [$token, $hello] = $this->hello();
        $id = $hello['player']['id'];
        $ts = time();

        $this->endRun($token, ['score' => 1000])->assertStatus(403)->assertJsonPath('error', 'bad signature');
        $this->endRun($token, ['score' => 1000, 'ts' => $ts, 'sig' => hash_hmac('sha256', "$id|1|999|60|$ts", 'test-tupad-key')])->assertStatus(403);
        $this->endRun($token, ['score' => 1000, 'ts' => $ts - 3600, 'sig' => hash_hmac('sha256', "$id|1|1000|60|" . ($ts - 3600), 'test-tupad-key')])->assertStatus(403);

        $this->endRun($token, ['score' => 1000, 'ts' => $ts, 'sig' => hash_hmac('sha256', "$id|1|1000|60|$ts", 'test-tupad-key')])
            ->assertOk()->assertJsonPath('best', 1000);
        $this->assertSame(1, GameRun::forGame('tupad')->count());
    }

    public function test_ads_are_counted_by_day_and_placement(): void
    {
        [$token] = $this->hello();
        foreach ([['death', 'shown'], ['death', 'shown'], ['run_start', 'failed'], ['app_open', 'shown']] as [$placement, $event]) {
            $this->withToken($token)->postJson('/api/tupad/v1/ad', ['placement' => $placement, 'event' => $event])->assertOk();
        }
        $this->withToken($token)->postJson('/api/tupad/v1/ad', ['placement' => 'banner', 'event' => 'shown'])->assertStatus(422);

        $death = GameAdDaily::forGame('tupad')->where('placement', 'death')->sole();
        $this->assertSame(2, (int) $death->shown);
        $this->assertSame(0, (int) $death->failed);
        $this->assertSame(1, (int) GameAdDaily::forGame('tupad')->where('placement', 'run_start')->sole()->failed);
        $this->assertSame(3, (int) GamePlayer::forGame('tupad')->sole()->adsShown);
        $this->assertSame(3, (int) GamePlayerActivity::where('gameKey', 'tupad')->sole()->adsShown);
    }

    public function test_the_admin_ads_settings_reach_the_app_and_ad_free_players_get_none(): void
    {
        TupadGame::saveAdsSettings(['enabled' => '1', 'death' => '1', 'next_level' => '1', 'min_gap_seconds' => 90,
            'android_interstitial' => ' ca-app-pub-1111111111111111/2222222222 ', 'android_app_open' => '']);

        $config = $this->getJson('/api/tupad/v1/config')->assertOk()->json('ads');
        $this->assertTrue($config['enabled']);
        $this->assertFalse($config['placements']['app_open']);
        $this->assertFalse($config['placements']['run_start']);
        $this->assertTrue($config['placements']['death']);
        $this->assertSame(90, $config['min_gap_seconds']);
        $this->assertSame('ca-app-pub-1111111111111111/2222222222', $config['units']['android']['interstitial']);

        [$token] = $this->hello();
        GamePlayer::forGame('tupad')->update(['adFree' => true]);
        $this->withToken($token)->getJson('/api/tupad/v1/config')->assertOk()
            ->assertJsonPath('ads.enabled', false)->assertJsonPath('ads.placements.death', false);
    }

    public function test_the_cloud_save_round_trips_and_has_a_size_limit(): void
    {
        [$token] = $this->hello();
        $this->withToken($token)->getJson('/api/tupad/v1/save')->assertOk()->assertJsonPath('save', null);

        $save = ['money' => 350, 'level_unlocked' => 4, 'character' => 'girl', 'level_stars' => ['1' => 3, '2' => 2]];
        $this->withToken($token)->postJson('/api/tupad/v1/save', ['save' => $save])->assertOk();
        $this->withToken($token)->getJson('/api/tupad/v1/save')->assertOk()
            ->assertJsonPath('save.money', 350)->assertJsonPath('save.level_stars.2', 2);

        config(['games.tupad.save_max_kb' => 1]);
        $this->withToken($token)->postJson('/api/tupad/v1/save', ['save' => ['blob' => str_repeat('a', 2000)]])->assertStatus(413);
        $this->withToken($token)->postJson('/api/tupad/v1/save', ['save' => 'nope'])->assertStatus(422);
    }

    public function test_google_sign_in_links_the_account_and_a_second_phone_takes_it_over(): void
    {
        [$token] = $this->hello();
        $this->withToken($token)->postJson('/api/tupad/v1/google', ['id_token' => 'abc'])->assertStatus(503);

        config(['games.tupad.google_client_ids' => [self::CLIENT]]);
        Http::fake(['oauth2.googleapis.com/*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return match ($query['id_token'] ?? '') {
                'good-token' => Http::response(['sub' => '1098765', 'aud' => self::CLIENT, 'iss' => 'https://accounts.google.com',
                    'exp' => (string) (time() + 600), 'email' => 'Juan@Example.com', 'email_verified' => 'true', 'name' => 'Juan Google']),
                'second-account' => Http::response(['sub' => '2222333', 'aud' => self::CLIENT, 'iss' => 'accounts.google.com',
                    'exp' => (string) (time() + 600), 'email' => 'maria@example.com', 'email_verified' => true, 'name' => 'Maria']),
                'other-app' => Http::response(['sub' => '1098765', 'aud' => 'someone-else.apps.googleusercontent.com', 'iss' => 'accounts.google.com', 'exp' => (string) (time() + 600)]),
                default => Http::response(['error' => 'invalid_token'], 400),
            };
        }]);

        $this->withToken($token)->postJson('/api/tupad/v1/google', ['id_token' => 'expired'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/tupad/v1/google', ['id_token' => 'other-app'])->assertStatus(422);

        $this->withToken($token)->postJson('/api/tupad/v1/google', ['id_token' => 'good-token', 'save' => ['money' => 500]])->assertOk()
            ->assertJsonPath('switched', false)->assertJsonPath('token', $token)
            ->assertJsonPath('player.google', true)->assertJsonPath('player.name', 'Juan Google')
            ->assertJsonPath('save.money', 500);
        $first = GamePlayer::forGame('tupad')->sole();
        $this->assertSame('juan@example.com', $first->email);
        $this->assertSame('google', $first->signUpMethod);

        // A second phone signs in with the same account: it gets that player, token and save.
        [$phoneTwo] = $this->hello('phone-two-0123456789abcdef');
        $this->withToken($phoneTwo)->postJson('/api/tupad/v1/google', ['id_token' => 'good-token', 'save' => ['money' => 5]])->assertOk()
            ->assertJsonPath('switched', true)->assertJsonPath('token', $token)
            ->assertJsonPath('player.id', $first->remotePlayerId)
            ->assertJsonPath('save.money', 500);

        // Signed out on the first phone, then in with another account: that account gets its own player.
        $this->flushHeaders();
        $this->withToken($token)->postJson('/api/tupad/v1/google', ['id_token' => 'second-account', 'save' => ['money' => 42]])->assertOk()
            ->assertJsonPath('switched', true)->assertJsonPath('player.name', 'Maria')->assertJsonPath('save.money', 42);
        $this->assertSame('1098765', $first->fresh()->googleSub);
        $this->assertSame(1, GamePlayer::forGame('tupad')->where('googleSub', '2222333')->count());
        $this->assertSame(3, GamePlayer::forGame('tupad')->count());
    }

    public function test_the_leaderboard_by_score_period_and_level(): void
    {
        [$a] = $this->hello('phone-a-0123456789abcdef', ['name' => 'Ana']);
        [$b] = $this->hello('phone-b-0123456789abcdef', ['name' => 'Ben']);
        [$c] = $this->hello('phone-c-0123456789abcdef', ['name' => 'Cora']);

        $this->endRun($a, ['score' => 3000, 'level' => 2, 'seconds' => 120]);
        $this->endRun($b, ['score' => 5000, 'level' => 1, 'seconds' => 120]);
        $this->endRun($c, ['score' => 1000, 'level' => 5, 'seconds' => 120]);
        // Cora's best is from last week: not on this week's board.
        GameRun::forGame('tupad')->where('score', 1000)->update(['endedAt' => now()->subDays(8)]);

        $this->getJson('/api/tupad/v1/top')->assertOk()
            ->assertJsonPath('scores.0.name', 'Ben')->assertJsonPath('scores.1.name', 'Ana')->assertJsonPath('scores.2.name', 'Cora');
        $this->getJson('/api/tupad/v1/top?period=week')->assertOk()->assertJsonCount(2, 'scores');
        $this->getJson('/api/tupad/v1/top?by=level')->assertOk()
            ->assertJsonPath('scores.0.name', 'Cora')->assertJsonPath('scores.0.level', 5)->assertJsonPath('scores.1.name', 'Ana');

        $this->withToken($a)->getJson('/api/tupad/v1/top?limit=1')->assertOk()
            ->assertJsonCount(1, 'scores')->assertJsonPath('me.rank', 2)->assertJsonPath('me.best', 3000);

        $this->withToken($a)->postJson('/api/tupad/v1/profile', ['name' => 'Ana Walis', 'character' => 'girl'])->assertOk()
            ->assertJsonPath('player.name', 'Ana Walis')->assertJsonPath('player.character', 'girl');
    }
}
