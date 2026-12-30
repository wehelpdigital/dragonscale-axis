<?php

namespace App\Http\Controllers\Games;

use App\Models\GamePlayer;
use App\Models\GameRun;
use App\Services\Games\TupadGame;
use Illuminate\Http\Request;

/**
 * Games > Tupad Run > Rankings: the in-game leaderboard as players see it
 * (TupadGame::leaderboard: best score all time, this week or today; or the
 * furthest level), with each player's page a click away, and the runs kept
 * off it because their score was too big for their time.
 */
class TupadRankingsController extends TupadController
{
    public const BOARDS = [
        'all' => 'Best score: all time',
        'week' => 'Best score: this week',
        'today' => 'Best score: today',
        'level' => 'Furthest level',
    ];

    public function index(Request $request, TupadGame $game)
    {
        $board = array_key_exists((string) $request->query('board'), self::BOARDS) ? (string) $request->query('board') : 'all';
        $rows = $board === 'level' ? $game->leaderboard('level', 'all', 100) : $game->leaderboard('score', $board, 100);

        $players = GamePlayer::forGame(self::GAME)->active()
            ->whereIn('remotePlayerId', array_column($rows, 'playerId'))
            ->get()->keyBy('remotePlayerId');

        $flagged = GameRun::forGame(self::GAME)->active()->where('isFlagged', true);

        return view('games.tupad.rankings', [
            'gameName' => $this->gameName(),
            'board' => $board,
            'boards' => self::BOARDS,
            'rows' => $rows,
            'players' => $players,
            'flaggedCount' => (clone $flagged)->count(),
            'flaggedRecent' => (clone $flagged)->where('endedAt', '>=', now()->subDays(30))->count(),
            'banned' => GamePlayer::forGame(self::GAME)->active()->where('isBanned', true)->count(),
            'leaderboardSize' => (int) config('games.tupad.leaderboard_size', 50),
        ]);
    }
}
