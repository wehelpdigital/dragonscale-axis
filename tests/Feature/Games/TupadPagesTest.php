<?php

namespace Tests\Feature\Games;

use App\Models\GamePlayer;
use App\Models\GameRun;
use App\Services\Games\TupadGame;

/** Games > Tupad Run: Players, Rankings, Usage & Runs, Settings. */
class TupadPagesTest extends GamesTestCase
{
    private const PAGES = ['games-tupad-players.index', 'games-tupad-players.data', 'games-tupad-players.export', 'games-tupad-rankings.index',
        'games-tupad-usage.index', 'games-tupad-usage.charts', 'games-tupad-runs.data', 'games-tupad-runs.export', 'games-tupad-settings.index'];

    /** Three players who played through the app's API. */
    private function seedGame(): void
    {
        config(['games.tupad.api_key' => null]);
        $players = [
            ['phone-ana-0123456789abcdef', 'Ana Walis', 'girl', [[1, 'purok', 'cleared', null, 4200, 95], [2, 'palengke', 'died', 'dogs', 2100, 50]]],
            ['phone-ben-0123456789abcdef', 'Ben Dustpan', 'boy', [[1, 'purok', 'died', 'dogs', 1800, 40], [1, 'purok', 'quit', null, 300, 12]]],
            ['phone-cora-0123456789abcdef', 'Cora', 'girl', [[1, 'purok', 'cleared', null, 999999, 5]]],
        ];
        foreach ($players as [$device, $name, $character, $runs]) {
            $this->flushHeaders();
            $token = $this->withHeader('CF-IPCountry', 'PH')->postJson('/api/tupad/v1/hello', ['device_id' => $device, 'name' => $name, 'character' => $character, 'app_version' => '0.9.0'])
                ->assertOk()->json('token');
            foreach ($runs as [$level, $map, $result, $by, $score, $seconds]) {
                $this->flushHeaders();
                $this->withToken($token)->postJson('/api/tupad/v1/run', ['level' => $level, 'map' => $map, 'result' => $result, 'caught_by' => $by,
                    'score' => $score, 'trash' => 40, 'money' => 25, 'seconds' => $seconds])->assertOk();
            }
            $this->flushHeaders();
            $this->withToken($token)->postJson('/api/tupad/v1/ad', ['placement' => 'death', 'event' => 'shown'])->assertOk();
        }
        $this->flushHeaders();
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach (self::PAGES as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
        $this->post(route('games-tupad-settings.ads'))->assertRedirect(route('login'));
        $this->post(route('games-tupad-players.flags'))->assertRedirect(route('login'));
    }

    public function test_every_page_opens_with_no_players_yet(): void
    {
        $admin = $this->admin();
        foreach (self::PAGES as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk();
        }
        $this->actingAs($admin)->get(route('games-tupad-rankings.index', ['board' => 'level']))->assertOk()->assertSee('No one on this board yet.');
    }

    public function test_the_players_page_lists_and_filters_who_plays(): void
    {
        $this->seedGame();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('games-tupad-players.index'))->assertOk()->assertSee('Players')->assertSee('signed in with Google');

        $rows = $this->actingAs($admin)->getJson(route('games-tupad-players.data', ['draw' => 1, 'start' => 0, 'length' => 25]))->assertOk()->json('data');
        $this->assertCount(3, $rows);
        $this->assertArrayNotHasKey('apiTokenHash', $rows[0]);
        $this->assertArrayNotHasKey('saveJson', $rows[0]);

        $girls = $this->actingAs($admin)->getJson(route('games-tupad-players.data', ['draw' => 1, 'start' => 0, 'length' => 25, 'character' => 'girl']))->json('data');
        $this->assertEqualsCanonicalizing(['Ana Walis', 'Cora'], array_column($girls, 'username'));
        $level2 = $this->actingAs($admin)->getJson(route('games-tupad-players.data', ['draw' => 1, 'start' => 0, 'length' => 25, 'minLevel' => 2]))->json('data');
        $this->assertSame(['Ana Walis'], array_column($level2, 'username'));

        $csv = $this->actingAs($admin)->get(route('games-tupad-players.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Ana Walis', $csv);
        $this->assertStringContainsString('Level reached', $csv);
    }

    public function test_a_players_page_shows_their_record_and_can_ban_or_free_them_from_ads(): void
    {
        $this->seedGame();
        $admin = $this->admin();
        $ana = GamePlayer::forGame('tupad')->where('username', 'Ana Walis')->sole();

        $this->actingAs($admin)->get(route('games-tupad-players.show', ['id' => $ana->id]))->assertOk()
            ->assertSee('Ana Walis')->assertSee('Palengke')->assertSee('by Dogs')->assertSee('This phone only');
        $this->actingAs($admin)->get(route('games-tupad-players.show', ['id' => 999999]))->assertRedirect(route('games-tupad-players.index'));

        $this->actingAs($admin)->postJson(route('games-tupad-players.flags'), ['id' => $ana->id, 'flag' => 'adFree', 'on' => 1])->assertOk()->assertJsonPath('on', true);
        $this->assertTrue($ana->fresh()->adFree);
        $this->actingAs($admin)->postJson(route('games-tupad-players.flags'), ['id' => $ana->id, 'flag' => 'isBanned', 'on' => 1])->assertOk();
        $this->assertTrue($ana->fresh()->isBanned);
        $this->actingAs($admin)->postJson(route('games-tupad-players.flags'), ['id' => $ana->id, 'flag' => 'credits', 'on' => 1])->assertStatus(422);

        // Banned: off the rankings.
        $this->flushHeaders();
        $this->getJson('/api/tupad/v1/top')->assertOk()->assertJsonMissing(['name' => 'Ana Walis']);
    }

    public function test_rankings_leave_out_impossible_scores(): void
    {
        $this->seedGame();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('games-tupad-rankings.index'))->assertOk()
            ->assertSeeInOrder(['Ana Walis', '4,200', 'Ben Dustpan', '1,800'])->assertDontSee('999,999')->assertSee('See flagged runs');
        $this->actingAs($admin)->get(route('games-tupad-rankings.index', ['board' => 'level']))->assertOk()->assertSeeInOrder(['Ana Walis', 'Ben Dustpan']);
        $this->actingAs($admin)->get(route('games-tupad-rankings.index', ['board' => 'today']))->assertOk()->assertSee('Ana Walis');
    }

    public function test_usage_charts_and_the_runs_table(): void
    {
        $this->seedGame();
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('games-tupad-usage.index'))->assertOk()->assertSee('Usage');

        $charts = $this->actingAs($admin)->getJson(route('games-tupad-usage.charts', ['dateFrom' => now()->subDays(6)->toDateString(), 'dateTo' => now()->toDateString()]))
            ->assertOk()->assertJsonPath('success', true)->json();
        $this->assertCount(7, $charts['days']);
        $today = collect($charts['days'])->firstWhere('date', now()->toDateString());
        $this->assertSame(3, $today['players']);
        $this->assertSame(3, $today['newPlayers']);
        $this->assertSame(5, $today['runs']);
        $this->assertSame(3, $today['ads']);
        $this->assertSame(3, $charts['adTotals']['death']['shown']);
        $levelOne = collect($charts['levels'])->firstWhere('level', 1);
        $this->assertSame(3, $levelOne['runs']); // Cora's flagged run is left out
        $this->assertSame(1, $levelOne['cleared']);
        $this->assertSame('Dogs', $charts['caughtBy'][0]['label']);
        $this->assertSame(2, $charts['caughtBy'][0]['runs']);
        $this->assertSame('v0.9.0', $charts['versions'][0]['label']);

        $runs = $this->actingAs($admin)->getJson(route('games-tupad-runs.data', ['draw' => 1, 'start' => 0, 'length' => 25]))->assertOk()->json('data');
        $this->assertCount(4, $runs);
        $flagged = $this->actingAs($admin)->getJson(route('games-tupad-runs.data', ['draw' => 1, 'start' => 0, 'length' => 25, 'flagged' => 'only']))->json('data');
        $this->assertSame(['Cora'], array_column($flagged, 'playerName'));
        $caught = $this->actingAs($admin)->getJson(route('games-tupad-runs.data', ['draw' => 1, 'start' => 0, 'length' => 25, 'result' => 'died', 'map' => 'palengke']))->json('data');
        $this->assertSame(['Ana Walis'], array_column($caught, 'playerName'));

        $csv = $this->actingAs($admin)->get(route('games-tupad-runs.export', ['flagged' => 'include']))->assertOk()->streamedContent();
        $this->assertSame(6, substr_count(trim($csv), "\n") + 1); // header + 5 runs
        $this->assertSame(5, GameRun::forGame('tupad')->count());
    }

    public function test_the_settings_page_saves_the_ads(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('games-tupad-settings.index'))->assertOk()
            ->assertSee('Test ads.')->assertSee(url('/api/tupad/v1'))->assertSee('Not set');

        $this->actingAs($admin)->postJson(route('games-tupad-settings.ads'), ['enabled' => 1, 'app_open' => 0, 'run_start' => 1, 'death' => 1, 'next_level' => 0,
            'min_gap_seconds' => 45, 'app_open_hours' => 6, 'android_interstitial' => 'not-a-unit'])
            ->assertStatus(422)->assertJsonValidationErrors('android_interstitial');

        $this->actingAs($admin)->postJson(route('games-tupad-settings.ads'), ['enabled' => 1, 'app_open' => 0, 'run_start' => 1, 'death' => 1, 'next_level' => 0,
            'min_gap_seconds' => 45, 'app_open_hours' => 6,
            'android_interstitial' => 'ca-app-pub-1234567890123456/1111111111', 'android_app_open' => 'ca-app-pub-1234567890123456/2222222222'])
            ->assertOk()->assertJsonPath('success', true);

        $ads = TupadGame::adsSettings();
        $this->assertFalse($ads['app_open']);
        $this->assertTrue($ads['run_start']);
        $this->assertFalse($ads['next_level']);
        $this->assertSame(45, $ads['min_gap_seconds']);
        $this->assertSame('ca-app-pub-1234567890123456/2222222222', $ads['android_app_open']);

        $this->actingAs($admin)->get(route('games-tupad-settings.index'))->assertOk()->assertDontSee('Test ads.');
        $this->flushHeaders();
        $this->getJson('/api/tupad/v1/config')->assertOk()->assertJsonPath('ads.placements.app_open', false)->assertJsonPath('ads.min_gap_seconds', 45);
    }
}
