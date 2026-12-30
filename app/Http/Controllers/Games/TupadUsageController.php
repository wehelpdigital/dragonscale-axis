<?php

namespace App\Http\Controllers\Games;

use App\Models\GameAdDaily;
use App\Models\GamePlayer;
use App\Models\GamePlayerActivity;
use App\Models\GameRun;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

/**
 * Games > Tupad Run > Usage & Runs: how much the game is played (players by
 * day, new players, runs, minutes, ads), where players get caught (by level and
 * by chaser), which app versions are out there, and every run, filtered and
 * exported. Days are Philippine time, as the app's reports are counted.
 */
class TupadUsageController extends TupadController
{
    public function index(Request $request)
    {
        $activity = GamePlayerActivity::forGame(self::GAME)->active();
        $today = now()->toDateString();
        $from30 = now()->subDays(29)->toDateString();

        $stats = [
            'today' => (clone $activity)->where('activityDate', $today)->distinct()->count('remotePlayerId'),
            'week' => (clone $activity)->where('activityDate', '>=', now()->subDays(6)->toDateString())->distinct()->count('remotePlayerId'),
            'month' => (clone $activity)->where('activityDate', '>=', $from30)->distinct()->count('remotePlayerId'),
            'runs30' => (int) (clone $activity)->where('activityDate', '>=', $from30)->sum('matchesPlayed'),
            'minutes30' => (int) (clone $activity)->where('activityDate', '>=', $from30)->sum('minutesPlayed'),
            'ads30' => (int) GameAdDaily::forGame(self::GAME)->where('statDate', '>=', $from30)->sum('shown'),
        ];

        return view('games.tupad.usage', [
            'gameName' => $this->gameName(),
            'stats' => $stats,
            'player' => $request->filled('player')
                ? GamePlayer::forGame(self::GAME)->where('remotePlayerId', (int) $request->input('player'))->first()
                : null,
            'maps' => $this->runValues('mapKey'),
            'chasers' => $this->runValues('caughtBy'),
            'placements' => GameAdDaily::PLACEMENTS,
        ]);
    }

    /** The charts for the chosen period (dateFrom/dateTo, the last 30 days by default), as JSON. */
    public function charts(Request $request)
    {
        try {
            [$from, $to] = $this->period($request);
            $fromDay = $from->toDateString();
            $toDay = $to->toDateString();

            $days = [];
            for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
                $days[$d->toDateString()] = ['date' => $d->toDateString(), 'players' => 0, 'newPlayers' => 0, 'runs' => 0, 'cleared' => 0, 'minutes' => 0, 'ads' => 0];
            }

            $byDay = GamePlayerActivity::forGame(self::GAME)->active()->whereBetween('activityDate', [$fromDay, $toDay])
                ->selectRaw('activityDate, COUNT(DISTINCT remotePlayerId) as players, SUM(matchesPlayed) as runs, SUM(matchesWon) as cleared, SUM(minutesPlayed) as minutes, SUM(adsShown) as ads')
                ->groupBy('activityDate')->get();
            foreach ($byDay as $row) {
                $key = Carbon::parse($row->activityDate)->toDateString();
                if (isset($days[$key])) {
                    $days[$key] = ['date' => $key, 'newPlayers' => 0] + array_map('intval', [
                        'players' => $row->players, 'runs' => $row->runs, 'cleared' => $row->cleared, 'minutes' => $row->minutes, 'ads' => $row->ads,
                    ]);
                }
            }
            $new = GamePlayer::forGame(self::GAME)->active()->whereBetween('registeredAt', [$from, $to])
                ->selectRaw('DATE(registeredAt) as day, COUNT(*) as players')->groupBy('day')->pluck('players', 'day');
            foreach ($new as $day => $count) {
                if (isset($days[$day])) {
                    $days[$day]['newPlayers'] = (int) $count;
                }
            }

            // Ads: by placement, shown and failed.
            $adRows = GameAdDaily::forGame(self::GAME)->whereBetween('statDate', [$fromDay, $toDay])
                ->selectRaw('statDate, placement, SUM(shown) as shown, SUM(failed) as failed')
                ->groupBy('statDate', 'placement')->get();
            $adsByDay = [];
            $adTotals = [];
            foreach (GameAdDaily::PLACEMENTS as $placement => $label) {
                $adsByDay[$placement] = array_fill_keys(array_keys($days), 0);
                $adTotals[$placement] = ['label' => $label, 'shown' => 0, 'failed' => 0];
            }
            foreach ($adRows as $row) {
                $key = Carbon::parse($row->statDate)->toDateString();
                if (isset($adsByDay[$row->placement]) && array_key_exists($key, $adsByDay[$row->placement])) {
                    $adsByDay[$row->placement][$key] = (int) $row->shown;
                    $adTotals[$row->placement]['shown'] += (int) $row->shown;
                    $adTotals[$row->placement]['failed'] += (int) $row->failed;
                }
            }

            // Runs in the period: by level (how they ended), and who caught them.
            $runs = GameRun::forGame(self::GAME)->active()->counted()->whereBetween('endedAt', [$from, $to]);
            $levels = (clone $runs)
                ->selectRaw("level, MAX(mapKey) as mapKey, COUNT(*) as runs, SUM(CASE WHEN result = 'cleared' THEN 1 ELSE 0 END) as cleared, SUM(CASE WHEN result = 'died' THEN 1 ELSE 0 END) as caught, SUM(CASE WHEN result = 'quit' THEN 1 ELSE 0 END) as quit, AVG(score) as avgScore, AVG(seconds) as avgSeconds")
                ->groupBy('level')->orderBy('level')->get()
                ->map(fn ($r) => [
                    'level' => (int) $r->level, 'map' => self::mapLabel($r->mapKey), 'runs' => (int) $r->runs, 'cleared' => (int) $r->cleared,
                    'caught' => (int) $r->caught, 'quit' => (int) $r->quit, 'avgScore' => (int) round((float) $r->avgScore),
                    'avgTime' => self::duration((int) round((float) $r->avgSeconds)),
                    'clearRate' => $r->runs > 0 ? round($r->cleared / $r->runs * 100, 1) : 0,
                ])->values();
            $caughtBy = (clone $runs)->where('result', 'died')
                ->selectRaw("COALESCE(caughtBy, '') as chaser, COUNT(*) as runs")->groupBy('chaser')->orderByDesc('runs')->limit(12)->get()
                ->map(fn ($r) => ['label' => $r->chaser !== '' ? self::mapLabel($r->chaser) : 'Not said', 'runs' => (int) $r->runs])->values();

            // Everyone's furthest level, and the app versions of those who played in the period.
            $furthest = GamePlayer::forGame(self::GAME)->active()->where('levelReached', '>', 0)
                ->selectRaw('levelReached, COUNT(*) as players')->groupBy('levelReached')->orderBy('levelReached')->get()
                ->map(fn ($r) => ['level' => (int) $r->levelReached, 'players' => (int) $r->players])->values();
            $versions = GamePlayer::forGame(self::GAME)->active()->whereBetween('lastActiveAt', [$from, $to])
                ->selectRaw("COALESCE(appVersion, '') as version, COUNT(*) as players")->groupBy('version')->orderByDesc('players')->limit(10)->get()
                ->map(fn ($r) => ['label' => $r->version !== '' ? 'v' . $r->version : 'Unknown', 'players' => (int) $r->players])->values();

            return response()->json([
                'success' => true,
                'from' => $fromDay,
                'to' => $toDay,
                'days' => array_values($days),
                'adsByDay' => array_map('array_values', $adsByDay),
                'adTotals' => $adTotals,
                'levels' => $levels,
                'caughtBy' => $caughtBy,
                'furthest' => $furthest,
                'versions' => $versions,
            ]);
        } catch (\Throwable $e) {
            Log::error('[Games] Tupad Run usage charts failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The charts could not be loaded.'], 500);
        }
    }

    /** DataTables rows: one per run. */
    public function runsData(Request $request)
    {
        return DataTables::of($this->filteredRuns($request))
            ->addColumn('endedFormatted', fn ($r) => $this->formatTime($r->endedAt))
            ->addColumn('mapLabel', fn ($r) => self::mapLabel($r->mapKey))
            ->addColumn('resultLabel', fn ($r) => $r->resultLabel())
            ->addColumn('caughtByLabel', fn ($r) => self::mapLabel($r->caughtBy))
            ->addColumn('timeLabel', fn ($r) => self::duration((int) $r->seconds))
            ->addColumn('characterLabel', fn ($r) => self::CHARACTERS[$r->characterKey] ?? null)
            ->addColumn('showUrl', fn ($r) => $r->playerRowId ? route('games-tupad-players.show', ['id' => $r->playerRowId]) : null)
            ->escapeColumns([])
            ->make(true);
    }

    /** The filtered runs as CSV. */
    public function runsExport(Request $request)
    {
        return $this->csv(
            'tupad-run-runs-' . now()->format('Ymd-His') . '.csv',
            ['Ended', 'Player ID', 'Player', 'Level', 'Map', 'Result', 'Caught by', 'Score', 'Trash', 'Money', 'Seconds', 'Character', 'Platform', 'App version', 'Flagged'],
            $this->filteredRuns($request),
            fn ($r) => [
                $this->formatTime($r->endedAt, 'Y-m-d H:i:s'), $r->remotePlayerId, $r->playerName, $r->level, $r->mapKey, $r->result, $r->caughtBy,
                $r->score, $r->trash, $r->money, $r->seconds, $r->characterKey, $r->platform, $r->appVersion, $r->isFlagged ? 'yes' : 'no',
            ],
            'games_runs.id'
        );
    }
}
