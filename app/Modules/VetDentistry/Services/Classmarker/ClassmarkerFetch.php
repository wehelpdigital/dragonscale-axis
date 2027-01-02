<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmResult;
use App\Modules\VetDentistry\Models\VdCmSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * ClassMarker's results into vd_cm_results, every link at once (one call gives every course's results,
 * which matters at 30 calls an hour), page by page: a page says more_results_exist and where the next
 * one starts (next_finished_after_timestamp).
 *
 * What is covered is kept in settings (unix seconds):
 *   fetch.from     results finished from here on are all here ...
 *   fetch.upTo     ... up to here (ClassMarker's clock when the last complete fetch ended)
 *   fetch.cursor   where the next page starts
 *   fetch.runFrom  a fetch that stopped halfway (a page limit, an error): what fetch.from becomes when it ends
 *   fetch.at       last page read; fetch.doneAt last complete fetch; fetch.error / fetch.errorAt the last problem
 *   fetch.saved / fetch.new  results saved / new by the last fetch
 *
 * ClassMarker gives at most 3 months back, so what was fetched before then stays only here.
 */
final class ClassmarkerFetch
{
    /** How many pages one fetch reads before it stops (and goes on at the next one). */
    public const PAGES = 10;

    /** A page load or download fetches by itself at most this often. */
    private const ENSURE_EVERY = 600;

    /** The oldest time ClassMarker still gives (3 months ago, with an hour to spare). */
    public static function earliest(): int
    {
        return Carbon::now()->subMonthsNoOverflow(3)->addHour()->timestamp;
    }

    /** @return array<string, int|string|null> */
    public static function state(): array
    {
        $out = [];
        foreach (['from', 'upTo', 'cursor', 'runFrom', 'at', 'doneAt', 'errorAt', 'saved', 'new'] as $k) {
            $out[$k] = VdCmSetting::int('fetch.' . $k);
        }
        $out['error'] = VdCmSetting::get('fetch.error');

        return $out;
    }

    /**
     * Reads pages until ClassMarker has no more (or $maxPages). $from: fetch from at least here (a
     * month's start); without it, go on from where the last fetch ended (the first one starts at the
     * start of the previous month).
     *
     * @return array{pages: int, saved: int, new: int, more: bool, message: string}
     * @throws ClassmarkerError
     */
    public static function run(?int $from = null, int $maxPages = self::PAGES): array
    {
        $api = ClassmarkerApi::make();
        $st = self::state();
        $earliest = self::earliest();

        $have = array_filter([$st['from'], $st['runFrom']], fn ($v) => $v !== null);
        $start = $runFrom = null;
        if ($from !== null) {
            $want = max($from, $earliest);
            if (! $have || $want < min($have)) {
                // further back than what is here (or nothing is): start again from there, to now
                $start = $runFrom = $want;
            }
        }
        if ($start === null && $have && $st['cursor'] !== null) {
            // go on from where the last fetch ended
            $start = max($st['cursor'], $earliest);
            $runFrom = $st['runFrom'] ?? $st['from'];
            if ($st['cursor'] < $earliest) {
                $runFrom = max((int) $runFrom, $earliest); // what lay between is no longer given
            }
        }
        if ($start === null) {
            [$monthStart] = CmRules::window(CmRules::previousMonth());
            $start = $runFrom = max($monthStart->timestamp, $earliest);
        }

        VdCmSetting::putMany(['fetch.runFrom' => (string) $runFrom, 'fetch.cursor' => (string) $start]);
        $pages = $saved = $new = 0;
        $more = true;
        $cursor = $start;
        try {
            while ($more && $pages < max(1, $maxPages)) {
                $page = $api->linkResults($cursor);
                $pages++;
                $latest = null;
                foreach ($page['results'] as $r) {
                    $made = self::save($r);
                    if ($made !== null) {
                        $saved++;
                        $new += $made ? 1 : 0;
                    }
                    if (isset($r['time_finished']) && is_numeric($r['time_finished'])) {
                        $latest = max((int) $latest, (int) $r['time_finished']);
                    }
                }
                $more = $page['more'] && $page['results'] !== [];
                $next = $page['next'] ?? $latest ?? $cursor;
                if ($more && $next <= $cursor) {
                    // ClassMarker's next page would be this one again: go on one second later
                    $next = $cursor + 1;
                }
                $cursor = max($cursor, (int) $next);
                VdCmSetting::putMany(['fetch.cursor' => (string) $cursor, 'fetch.at' => (string) Carbon::now()->timestamp]);
                if (! $more) {
                    VdCmSetting::putMany([
                        'fetch.from' => (string) $runFrom,
                        'fetch.upTo' => (string) ($page['serverTime'] ?? Carbon::now()->timestamp),
                        'fetch.runFrom' => null,
                        'fetch.doneAt' => (string) Carbon::now()->timestamp,
                        'fetch.error' => null,
                        'fetch.errorAt' => null,
                    ]);
                }
            }
        } catch (ClassmarkerError $e) {
            VdCmSetting::putMany(['fetch.error' => $e->getMessage(), 'fetch.errorAt' => (string) Carbon::now()->timestamp,
                'fetch.saved' => (string) $saved, 'fetch.new' => (string) $new]);
            Log::info('Veterinary Dentistry > ClassMarker: a fetch stopped', ['reason' => $e->reason, 'pages' => $pages, 'saved' => $saved]);
            throw $e;
        }
        VdCmSetting::putMany(['fetch.saved' => (string) $saved, 'fetch.new' => (string) $new]);

        $message = $saved === 0 ? 'No new results in ClassMarker.' : $saved . ' result' . ($saved === 1 ? '' : 's') . ' read from ClassMarker (' . $new . ' new).';
        if ($more) {
            $message .= ' There are more; they are read next.';
        }

        return ['pages' => $pages, 'saved' => $saved, 'new' => $new, 'more' => $more, 'message' => $message];
    }

    /**
     * Keeps one result of ClassMarker's. True = new, false = changed or the same, null = not a result.
     */
    public static function save(array $r): ?bool
    {
        $id = $r['link_result_id'] ?? null;
        if (! is_numeric($id) || ! isset($r['test_id'], $r['link_id'])) {
            return null;
        }
        $num = fn ($v) => is_numeric($v) ? $v : null;
        $int = fn ($v) => is_numeric($v) ? (int) $v : null;
        $text = fn ($v, int $max = 255) => ($v === null || is_array($v)) ? null : mb_substr((string) $v, 0, $max);
        $values = [
            'testId' => (int) $r['test_id'],
            'linkId' => (int) $r['link_id'],
            'cmUserId' => $int($r['cm_user_id'] ?? null),
            'firstName' => $text($r['first'] ?? null, 191),
            'lastName' => $text($r['last'] ?? null, 191),
            'email' => $text($r['email'] ?? null, 191),
            'percentage' => $num($r['percentage'] ?? null),
            'pointsScored' => $num($r['points_scored'] ?? null),
            'pointsAvailable' => $num($r['points_available'] ?? null),
            'percentagePassmark' => $num($r['percentage_passmark'] ?? null),
            'passed' => isset($r['passed']) ? filter_var($r['passed'], FILTER_VALIDATE_BOOLEAN) : null,
            'status' => $text($r['status'] ?? null, 30),
            'duration' => $text($r['duration'] ?? null, 30),
            'timeStarted' => $int($r['time_started'] ?? null),
            'timeFinished' => $int($r['time_finished'] ?? null),
            'extraInfo' => $text($r['extra_info'] ?? null),
            'extraInfo2' => $text($r['extra_info2'] ?? null),
            // null stays null (the old tool's isset() said no profession), "" stays "" (it gave VT)
            'extraInfo3' => $text($r['extra_info3'] ?? null),
            'extraInfo4' => $text($r['extra_info4'] ?? null),
            'extraInfo5' => $text($r['extra_info5'] ?? null),
            'accessCode' => $text($r['access_code'] ?? null, 191),
            'certificateSerial' => $text($r['certificate_serial'] ?? null, 191),
            'fetchedAt' => Carbon::now(),
            'delete_status' => 'active',
        ];
        $row = VdCmResult::where('linkResultId', (int) $id)->first();
        if ($row) {
            $row->fill($values)->save();

            return false;
        }
        VdCmResult::create(['linkResultId' => (int) $id] + $values);

        return true;
    }

    /**
     * Is every result of $month here? full: yes; partly: ClassMarker no longer gives all of it (3 months)
     * and what was fetched back then is what there is.
     *
     * @return array{full: bool, note: ?string}
     */
    public static function coverage(string $month): array
    {
        [$start, $end] = CmRules::window($month);
        $st = self::state();
        if ($st['from'] === null || $st['upTo'] === null) {
            return ['full' => false, 'note' => 'Results have not been read from ClassMarker yet.'];
        }
        if ($st['upTo'] < $end->timestamp) {
            return ['full' => false, 'note' => $end->timestamp > Carbon::now()->timestamp
                ? 'This month is not over yet.'
                : 'Results were last read at ' . Carbon::createFromTimestamp($st['upTo'], 'Asia/Manila')->format('M j, Y g:i A') . ' (Manila), before the month ended.'];
        }
        if ($st['from'] > $start->timestamp) {
            if ($start->timestamp < self::earliest() && $st['from'] <= self::earliest() + 86400) {
                return ['full' => false, 'note' => 'ClassMarker only gives the last 3 months: the start of this month may be missing.'];
            }

            return ['full' => false, 'note' => 'The start of this month has not been read from ClassMarker yet.'];
        }

        return ['full' => true, 'note' => null];
    }

    /**
     * Before a report or a download: reads what is missing for $month, if it can (keys set, not read in
     * the last 10 minutes, not waiting for ClassMarker's hour). Null = all there; else what to tell.
     */
    public static function ensure(string $month, int $maxPages = self::PAGES): ?string
    {
        $cover = self::coverage($month);
        if ($cover['full']) {
            return null;
        }
        if (! ClassmarkerApi::ready()) {
            return 'Add the ClassMarker API key and secret in Settings to read the results.';
        }
        [$start] = CmRules::window($month);
        $st = self::state();
        $since = Carbon::now()->timestamp - self::ENSURE_EVERY;
        if ($st['errorAt'] !== null && $st['errorAt'] > $since) {
            return $st['error'] ?: $cover['note']; // a problem a moment ago: not again on every page
        }
        if ($st['at'] !== null && $st['at'] > $since && $st['runFrom'] === null) {
            return $cover['note'];
        }
        try {
            $r = self::run($start->timestamp, $maxPages);

            return $r['more'] ? $r['message'] : self::coverage($month)['note'];
        } catch (ClassmarkerError $e) {
            return $e->getMessage();
        }
    }
}
