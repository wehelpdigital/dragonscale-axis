<?php

namespace App\Http\Controllers\Games;

use App\Models\GamePlayer;
use App\Models\GamePlayerActivity;
use App\Models\GameRun;
use App\Services\Games\TupadGame;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

/**
 * Games > Tupad Run > Players: everyone who has opened the app (a player is
 * made on a phone's first start; "Sign in with Google" links an account), with
 * filters, a CSV export, and one player's page (profile, record, play by day,
 * runs, cloud save; ban and "no ads").
 */
class TupadPlayersController extends TupadController
{
    public function index()
    {
        $base = GamePlayer::forGame(self::GAME)->active();
        $stats = [
            'players' => (clone $base)->count(),
            'today' => (clone $base)->where('lastActiveAt', '>=', now()->startOfDay())->count(),
            'active7' => (clone $base)->where('lastActiveAt', '>=', now()->subDays(7))->count(),
            'google' => (clone $base)->whereNotNull('googleSub')->count(),
            'new7' => (clone $base)->where('registeredAt', '>=', now()->subDays(7))->count(),
        ];

        return view('games.tupad.players', [
            'gameName' => $this->gameName(),
            'stats' => $stats,
            'countries' => $this->countries(),
            'signIns' => self::SIGN_INS,
            'characters' => self::CHARACTERS,
        ]);
    }

    /** DataTables (server-side) rows for the Players table. */
    public function data(Request $request)
    {
        return DataTables::of($this->filteredPlayers($request))
            ->addColumn('signInLabel', fn (GamePlayer $p) => $p->googleSub ? 'Google' : 'This phone only')
            ->addColumn('characterLabel', fn (GamePlayer $p) => self::CHARACTERS[$p->characterKey] ?? null)
            ->addColumn('registeredFormatted', fn (GamePlayer $p) => $this->formatTime($p->registeredAt, 'M j, Y'))
            ->addColumn('lastActiveFormatted', fn (GamePlayer $p) => $this->formatTime($p->lastActiveAt))
            ->addColumn('daysInactive', fn (GamePlayer $p) => $p->daysInactive())
            ->addColumn('platformLabel', fn (GamePlayer $p) => $p->lastPlatform ? $p->platformLabel() : null)
            ->addColumn('location', fn (GamePlayer $p) => $p->location())
            ->addColumn('timePlayed', fn (GamePlayer $p) => self::duration((int) $p->secondsPlayed))
            ->addColumn('showUrl', fn (GamePlayer $p) => route('games-tupad-players.show', ['id' => $p->id]))
            ->escapeColumns([])
            ->make(true);
    }

    /** The filtered players as CSV. */
    public function export(Request $request)
    {
        return $this->csv(
            'tupad-run-players-' . now()->format('Ymd-His') . '.csv',
            ['Player ID', 'Name', 'Email', 'Signed in with', 'Character', 'Registered', 'Last active', 'Days inactive', 'Platform',
                'App version', 'Country code', 'Country', 'Level reached', 'Best score', 'Total score', 'Runs', 'Cleared', 'Caught',
                'Trash collected', 'Money earned', 'Minutes played', 'Ads seen', 'No ads', 'Banned'],
            $this->filteredPlayers($request),
            fn (GamePlayer $p) => [
                $p->remotePlayerId, $p->username, $p->email, $p->googleSub ? 'google' : 'device', $p->characterKey,
                $this->formatTime($p->registeredAt, 'Y-m-d H:i:s'), $this->formatTime($p->lastActiveAt, 'Y-m-d H:i:s'),
                $p->daysInactive(), $p->lastPlatform, $p->appVersion, $p->countryCode, $p->country,
                $p->levelReached, $p->bestScore, $p->totalScore, $p->gamesPlayed, $p->wins, $p->losses,
                $p->trashCollected, $p->moneyEarned, round($p->secondsPlayed / 60, 1), $p->adsShown,
                $p->adFree ? 'yes' : 'no', $p->isBanned ? 'yes' : 'no',
            ],
            'games_players.id'
        );
    }

    /** One player: /games-tupad-players-show?id={games_players.id}. */
    public function show(Request $request, TupadGame $game)
    {
        try {
            $player = GamePlayer::forGame(self::GAME)->active()->find((int) $request->query('id'));
            if (! $player) {
                return redirect()->route('games-tupad-players.index')->with('error', 'That player was not found.');
            }

            $activity = GamePlayerActivity::forGame(self::GAME)->active()
                ->where('remotePlayerId', $player->remotePlayerId)
                ->orderByDesc('activityDate')
                ->limit(365)
                ->get();

            $runs = GameRun::forGame(self::GAME)->active()
                ->where('remotePlayerId', $player->remotePlayerId)
                ->orderByDesc('endedAt')->orderByDesc('id')
                ->limit(100)
                ->get();

            $results = GameRun::forGame(self::GAME)->active()->where('remotePlayerId', $player->remotePlayerId)
                ->selectRaw('result, COUNT(*) as runs')->groupBy('result')->pluck('runs', 'result');

            // How far they got on each level: best score, tries, cleared.
            $levels = GameRun::forGame(self::GAME)->active()->counted()->where('remotePlayerId', $player->remotePlayerId)
                ->selectRaw("level, MAX(mapKey) as mapKey, COUNT(*) as tries, SUM(CASE WHEN result = 'cleared' THEN 1 ELSE 0 END) as cleared, MAX(score) as best")
                ->groupBy('level')->orderBy('level')->get();

            $totals = [
                'days' => $activity->count(),
                'sessions' => (int) $activity->sum('sessions'),
                'quit' => (int) ($results['quit'] ?? 0),
                'flagged' => GameRun::forGame(self::GAME)->active()->where('remotePlayerId', $player->remotePlayerId)->where('isFlagged', true)->count(),
            ];

            // Oldest first for the chart.
            $chart = $activity->sortBy('activityDate')->values()->map(fn (GamePlayerActivity $a) => [
                'date' => $a->activityDate->toDateString(),
                'runs' => $a->matchesPlayed,
                'cleared' => $a->matchesWon,
                'minutes' => $a->minutesPlayed,
                'ads' => (int) $a->adsShown,
            ]);

            return view('games.tupad.player', [
                'gameName' => $this->gameName(),
                'player' => $player,
                'rank' => $player->bestScore > 0 && ! $player->isBanned ? $game->rankOf($player) : null,
                'activity' => $activity,
                'runs' => $runs,
                'levels' => $levels,
                'totals' => $totals,
                'chart' => $chart,
                'save' => $game->loadProgress($player),
            ]);
        } catch (\Throwable $e) {
            Log::error('[Games] Tupad Run player page failed: ' . $e->getMessage());

            return redirect()->route('games-tupad-players.index')->with('error', 'Could not open that player.');
        }
    }

    /** Ban (off the rankings, the app can no longer report) or "no ads" (a tester, a prize). */
    public function flags(Request $request)
    {
        $player = GamePlayer::forGame(self::GAME)->active()->find((int) $request->input('id'));
        if (! $player) {
            return response()->json(['success' => false, 'message' => 'That player was not found.'], 404);
        }
        $flag = (string) $request->input('flag');
        if (! in_array($flag, ['isBanned', 'adFree'], true)) {
            return response()->json(['success' => false, 'message' => 'Unknown setting.'], 422);
        }
        $on = $request->boolean('on');
        $player->forceFill([$flag => $on])->save();

        $name = $player->username ?: 'Player #' . $player->remotePlayerId;
        $message = $flag === 'isBanned'
            ? ($on ? $name . ' is banned: off the rankings, and the app can no longer report for them.' : $name . ' can play online again.')
            : ($on ? $name . ' sees no ads from the next time the app starts.' : $name . ' sees ads again.');

        return response()->json(['success' => true, 'message' => $message, 'on' => $on]);
    }
}
