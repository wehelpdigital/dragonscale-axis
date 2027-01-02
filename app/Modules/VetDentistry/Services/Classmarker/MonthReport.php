<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmCourse;
use App\Modules\VetDentistry\Models\VdCmReportRow;
use App\Modules\VetDentistry\Models\VdCmResult;
use Carbon\CarbonImmutable;

/**
 * One course's month, as the old tool built it (scraper-canine.php processAndGetResults +
 * updateGoogleSpreadsheet), from the results kept here:
 *
 *   the results finished inside the month (its first to its last second, in the report's time zone),
 *   with a percentage at or above the pass mark (70),
 *   with a usable license (CmRules::cleanLicense; none = left out),
 *   each a row: provider number, program number, '', '', license, date finished (n/j/Y),
 *   "STATE = XX" (StateLookup), "PROFESSION = V|VT".
 *
 * Then the admin's changes for this course and month (vd_cm_report_rows): a license, state or
 * profession typed in, a row taken out, a result without a license put in with one. A month without a
 * row is one row: A, B and "NO NEW RESULTS FOR DECEMBER 2026" in E1:H1 (the old NO RESULTS tab).
 */
final class MonthReport
{
    /**
     * @param  bool  $askAi  false: the states only from the list and earlier answers (the courses page, counts)
     * @return array<string, mixed>
     */
    public static function build(VdCmCourse $course, string $month, bool $askAi = true): array
    {
        $tz = CmRules::timezone();
        $pass = CmRules::passMark();
        [$start, $end] = CmRules::window($month, $tz);
        $results = VdCmResult::active()->ofCourse($course)
            ->whereBetween('timeFinished', [$start->timestamp, $end->timestamp])
            ->orderBy('timeFinished')->orderBy('linkResultId')->get();
        $over = VdCmReportRow::active()->for($course->id, $month)->get()->keyBy('linkResultId');
        $passes = fn (VdCmResult $r) => $r->percentage !== null && (float) $r->percentage >= $pass;
        $states = StateLookup::resolve($results->filter($passes)->pluck('extraInfo')->filter(), $askAi);

        $counts = ['inMonth' => $results->count(), 'passing' => 0, 'belowPass' => 0, 'noLicense' => 0, 'excluded' => 0, 'added' => 0, 'inReport' => 0, 'flagged' => 0];
        $rows = [];
        $left = [];
        foreach ($results as $r) {
            $o = $over[$r->linkResultId] ?? null;
            $base = [
                'id' => $r->linkResultId,
                'name' => $r->fullName() !== '' ? $r->fullName() : '(no name)',
                'email' => (string) $r->email,
                'score' => self::percent($r->percentage),
                'finished' => CarbonImmutable::createFromTimestamp((int) $r->timeFinished, $tz)->format('M j, Y g:i A'),
            ];
            if (! $passes($r)) {
                $counts['belowPass']++;
                $left[] = $base + ['why' => 'below', 'text' => 'Scored ' . $base['score'] . ', under the pass mark of ' . self::percent($pass) . '.'];

                continue;
            }
            $counts['passing']++;

            $flags = [];
            $edited = [];
            $licenseRaw = trim((string) $r->extraInfo2);
            $cleaned = CmRules::cleanLicense($r->extraInfo2);
            $license = $cleaned;
            if ($o && $o->license !== null && $o->license !== '') {
                $license = $o->license;
                $edited[] = 'license';
            }
            $added = $cleaned === null;
            if ($added && ! ($o && $o->added && $license !== null)) {
                $counts['noLicense']++;
                $left[] = $base + ['why' => 'license', 'licenseRaw' => $licenseRaw,
                    'text' => $licenseRaw === '' ? 'No license number given.' : 'The license “' . $licenseRaw . '” has no number the report can use.'];

                continue;
            }
            if ($added) {
                $flags[] = ['info', 'Put in by hand: ClassMarker had ' . ($licenseRaw === '' ? 'no license' : 'no usable license (“' . $licenseRaw . '”)') . '.'];
            } elseif (! in_array('license', $edited, true) && $cleaned !== $licenseRaw) {
                $flags[] = ['info', 'License changed from “' . $licenseRaw . '” to “' . $cleaned . '”.'];
            }
            if (CmRules::oddLicense((string) $license)) {
                $flags[] = ['warning', 'The license has letters or signs in it. Check it.'];
            }

            $written = trim((string) $r->extraInfo);
            $st = $written === '' ? ['code' => null, 'source' => 'empty'] : ($states['codes'][StateLookup::normalize($written)] ?? ['code' => null, 'source' => 'none']);
            $state = $st['code'];
            $stateSource = $st['source'];
            if ($o && $o->state !== null && $o->state !== '') {
                $state = $o->state;
                $stateSource = 'row';
                $edited[] = 'state';
            }
            if ($stateSource === 'empty') {
                $flags[] = ['danger', 'No state given. The file says STATE = N/A.'];
            } elseif ($state === null || $state === '') {
                $flags[] = ['danger', ($stateSource === 'ai' ? 'The AI could not tell the state of “' . $written . '”.' : 'State not known: “' . $written . '”.') . ' The file says STATE = N/A.'];
            } elseif ($stateSource === 'ai') {
                $flags[] = ['info', 'State “' . $written . '” read by the AI as ' . $state . '.'];
            }

            $professionWritten = $r->extraInfo3;
            $profession = CmRules::profession($professionWritten);
            if ($o && $o->profession !== null && $o->profession !== '') {
                $profession = $o->profession;
                $edited[] = 'profession';
            } elseif ($professionWritten === null) {
                $flags[] = ['warning', 'No profession given. The file says “PROFESSION = ” with nothing after it.'];
            } elseif (trim($professionWritten) === '') {
                $flags[] = ['info', 'No profession given, so VT is used (as before).'];
            }
            if ($edited) {
                $flags[] = ['info', 'Changed by you: ' . implode(', ', $edited) . '.'];
            }

            $date = CmRules::dateFinished((int) $r->timeFinished, $tz);
            $excluded = (bool) ($o?->excluded);
            $rows[] = $base + [
                'license' => (string) $license,
                'licenseRaw' => $licenseRaw,
                'state' => $state !== null && $state !== '' ? strtoupper($state) : '',
                'stateWritten' => $written,
                'stateSource' => $stateSource,
                'profession' => (string) $profession,
                'professionWritten' => (string) $professionWritten,
                'date' => $date,
                'added' => $added,
                'excluded' => $excluded,
                'edited' => $edited,
                'flags' => $flags,
                'cells' => CmRules::row((string) $course->providerNumber, (string) $course->programNumber, (string) $license, $date, $state, $profession),
            ];
            if ($excluded) {
                $counts['excluded']++;
            } else {
                $counts['inReport']++;
                $counts['added'] += $added ? 1 : 0;
            }
        }

        // the same license twice in the month's file
        $seen = [];
        foreach ($rows as $row) {
            if (! $row['excluded']) {
                $seen[$row['license']] = ($seen[$row['license']] ?? 0) + 1;
            }
        }
        foreach ($rows as &$row) {
            if (! $row['excluded'] && ($seen[$row['license']] ?? 0) > 1) {
                $row['flags'][] = ['warning', 'This license is in the file more than once this month.'];
            }
            $row['level'] = self::level($row['flags']);
            if (! $row['excluded'] && $row['level'] === 'danger') {
                $counts['flagged']++;
            }
        }
        unset($row);

        $cells = array_values(array_map(fn ($row) => $row['cells'], array_filter($rows, fn ($row) => ! $row['excluded'])));
        $noResults = $cells === [];

        return [
            'course' => $course,
            'month' => $month,
            'label' => CmRules::monthLabel($month),
            'sheetName' => CmRules::sheetName($month),
            'tz' => $tz,
            'passMark' => $pass,
            'window' => ['from' => $start->format('M j, Y g:i A'), 'to' => $end->format('M j, Y g:i A')],
            'counts' => $counts,
            'rows' => $rows,
            'left' => $left,
            'noResults' => $noResults,
            'cells' => $noResults ? [CmRules::noResultsRow((string) $course->providerNumber, (string) $course->programNumber, $month)] : $cells,
            'merges' => $noResults ? ['E1:H1'] : [],
            'aiNote' => $states['note'],
        ];
    }

    /**
     * Every new spelling of a state in these courses' month, read in one AI call (instead of one per
     * course), so the reports built after it find them kept. What to tell when the AI could not.
     *
     * @param  iterable<VdCmCourse>  $courses
     */
    public static function readStates(iterable $courses, string $month): ?string
    {
        $tests = collect($courses)->pluck('testId')->unique()->values();
        if ($tests->isEmpty()) {
            return null;
        }
        [$start, $end] = CmRules::window($month);
        $written = VdCmResult::active()->whereIn('testId', $tests)->whereBetween('timeFinished', [$start->timestamp, $end->timestamp])
            ->where('percentage', '>=', CmRules::passMark())->pluck('extraInfo')->filter()->unique();

        return StateLookup::resolve($written)['note'];
    }

    /** 85.5 -> "85.5%", 70 -> "70%". */
    public static function percent($value): string
    {
        if ($value === null || $value === '') {
            return 'no score';
        }

        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') . '%';
    }

    private static function level(array $flags): string
    {
        $levels = array_column($flags, 0);
        foreach (['danger', 'warning', 'info'] as $level) {
            if (in_array($level, $levels, true)) {
                return $level;
            }
        }

        return 'ok';
    }
}
