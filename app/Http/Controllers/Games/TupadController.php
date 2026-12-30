<?php

namespace App\Http\Controllers\Games;

use App\Http\Controllers\Controller;
use App\Models\GamePlayer;
use App\Models\GameRun;
use App\Services\Games\TupadGame;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * What the Games > Tupad Run pages share: the game key, the Players and Runs
 * filters, dates and CSV output.
 *
 * Tupad Run's app reports to DS AXIS itself (/api/tupad/v1, TupadGame), so
 * these pages read games_players, games_player_activity, games_runs and
 * games_ad_daily as the app last wrote them: nothing to sync. Shared by all
 * admins like the other venture modules, behind 'auth'. Days are Philippine time.
 */
abstract class TupadController extends Controller
{
    protected const GAME = TupadGame::GAME;

    /** How a Tupad Run player plays: on this phone only, or with their Google account. */
    public const SIGN_INS = ['device' => 'This phone only', 'google' => 'Google'];

    public const CHARACTERS = ['boy' => 'Boy', 'girl' => 'Girl'];

    protected function gameName(): string
    {
        return TupadGame::gameName();
    }

    /**
     * Players, with the Players page's filters applied.
     *
     *   searchFilter   name, email or player id
     *   signIn         device | google
     *   character      boy | girl
     *   country        ISO code
     *   minLevel       has reached at least this level
     *   inactiveDays   has not played for at least this many days
     *   registeredFrom/registeredTo, activeFrom/activeTo   Y-m-d
     */
    protected function filteredPlayers(Request $request)
    {
        $query = GamePlayer::forGame(self::GAME)->active();

        if ($request->filled('searchFilter')) {
            $search = trim((string) $request->input('searchFilter'));
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%');
                if (ctype_digit($search)) {
                    $q->orWhere('remotePlayerId', (int) $search);
                }
            });
        }
        if ($request->input('signIn') === 'google') {
            $query->whereNotNull('googleSub');
        } elseif ($request->input('signIn') === 'device') {
            $query->whereNull('googleSub');
        }
        if (array_key_exists((string) $request->input('character'), self::CHARACTERS)) {
            $query->where('characterKey', $request->input('character'));
        }
        if ($request->filled('country')) {
            $query->where('countryCode', strtoupper((string) $request->input('country')));
        }
        if ((int) $request->input('minLevel') > 0) {
            $query->where('levelReached', '>=', (int) $request->input('minLevel'));
        }
        if ((int) $request->input('inactiveDays') > 0) {
            $query->inactiveFor((int) $request->input('inactiveDays'));
        }
        $this->whereDay($query, 'registeredAt', $request->input('registeredFrom'), $request->input('registeredTo'));
        $this->whereDay($query, 'lastActiveAt', $request->input('activeFrom'), $request->input('activeTo'));

        return $query;
    }

    /**
     * Runs, with the Runs table's filters applied.
     *
     *   searchFilter   player name or email
     *   player         the game's player id
     *   level, map, result (cleared|died|quit), caughtBy
     *   flagged        exclude (default) | include | only
     *   dateFrom/dateTo   Y-m-d
     */
    protected function filteredRuns(Request $request)
    {
        $query = GameRun::query()
            ->leftJoin('games_players as p', function ($join) {
                $join->on('p.gameKey', '=', 'games_runs.gameKey')
                    ->on('p.remotePlayerId', '=', 'games_runs.remotePlayerId');
            })
            ->where('games_runs.gameKey', self::GAME)
            ->where('games_runs.delete_status', 'active')
            ->select('games_runs.*', 'p.id as playerRowId', 'p.username as playerName', 'p.email as playerEmail');

        if ($request->filled('searchFilter')) {
            $search = trim((string) $request->input('searchFilter'));
            $query->where(function ($q) use ($search) {
                $q->where('p.username', 'like', '%' . $search . '%')->orWhere('p.email', 'like', '%' . $search . '%');
                if (ctype_digit($search)) {
                    $q->orWhere('games_runs.remotePlayerId', (int) $search);
                }
            });
        }
        if ($request->filled('player')) {
            $query->where('games_runs.remotePlayerId', (int) $request->input('player'));
        }
        if ((int) $request->input('level') > 0) {
            $query->where('games_runs.level', (int) $request->input('level'));
        }
        foreach (['map' => 'mapKey', 'caughtBy' => 'caughtBy'] as $param => $column) {
            if ($request->filled($param)) {
                $query->where('games_runs.' . $column, (string) $request->input($param));
            }
        }
        if (array_key_exists((string) $request->input('result'), GameRun::RESULTS)) {
            $query->where('games_runs.result', $request->input('result'));
        }
        $flagged = $request->input('flagged', 'exclude');
        if ($flagged === 'only') {
            $query->where('games_runs.isFlagged', true);
        } elseif ($flagged !== 'include') {
            $query->where('games_runs.isFlagged', false);
        }
        $this->whereDay($query, 'games_runs.endedAt', $request->input('dateFrom'), $request->input('dateTo'));

        return $query;
    }

    protected function whereDay($query, string $column, $from, $to): void
    {
        if ($day = $this->day($from)) {
            $query->where($column, '>=', $day . ' 00:00:00');
        }
        if ($day = $this->day($to)) {
            $query->where($column, '<=', $day . ' 23:59:59');
        }
    }

    /** A Y-m-d date from the request, or null. */
    protected function day($value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The report period: from/to (Y-m-d), defaulting to the last $days days,
     * never longer than two years.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function period(Request $request, int $days = 30): array
    {
        $to = $this->day($request->input('dateTo')) ? Carbon::parse($request->input('dateTo')) : now();
        $from = $this->day($request->input('dateFrom')) ? Carbon::parse($request->input('dateFrom')) : $to->copy()->subDays($days - 1);
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to, true) > 731) {
            $from = $to->copy()->subDays(731);
        }

        return [$from->startOfDay(), $to->endOfDay()];
    }

    protected function formatTime($value, string $format = 'M j, Y g:i A'): ?string
    {
        return $value ? Carbon::parse($value)->format($format) : null;
    }

    /** "1h 05m", "12m", "45s". */
    public static function duration(int $seconds): string
    {
        if ($seconds >= 3600) {
            return intdiv($seconds, 3600) . 'h ' . str_pad((string) intdiv($seconds % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
        }

        return $seconds >= 60 ? intdiv($seconds, 60) . 'm' : $seconds . 's';
    }

    /** "palengke_hall" -> "Palengke Hall". */
    public static function mapLabel(?string $map): ?string
    {
        return $map ? ucwords(str_replace('_', ' ', $map)) : null;
    }

    /** Stream rows as a CSV file Excel opens as UTF-8. */
    protected function csv(string $filename, array $headers, $query, callable $row, string $orderColumn)
    {
        return response()->streamDownload(function () use ($headers, $query, $row, $orderColumn) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers);
            try {
                $query->orderBy($orderColumn)->chunk(500, function ($records) use ($handle, $row) {
                    foreach ($records as $record) {
                        fputcsv($handle, $row($record));
                    }
                });
            } catch (\Throwable $e) {
                // The headers are already sent; the file ends where it ends.
                Log::error('[Games] Tupad Run CSV export failed: ' . $e->getMessage());
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /** Countries players are in, for filter lists: code => name. */
    protected function countries(): array
    {
        return GamePlayer::forGame(self::GAME)->active()
            ->whereNotNull('countryCode')
            ->selectRaw('countryCode, MAX(country) as countryName, COUNT(*) as players')
            ->groupBy('countryCode')
            ->orderByDesc('players')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->countryCode => ($row->countryName ?: $row->countryCode)])
            ->all();
    }

    /** Maps and chasers runs were played on, for filter lists. */
    protected function runValues(string $column): array
    {
        return GameRun::forGame(self::GAME)->active()->whereNotNull($column)
            ->distinct()->orderBy($column)->pluck($column)->all();
    }
}
