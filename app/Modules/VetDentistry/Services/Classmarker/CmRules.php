<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmSetting;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * The old Course Report Generator's rules (C:\xampp\htdocs\classmarker\scraper-canine.php), in one place:
 * the month and its window, the worksheet name, the license cleaning, the profession and the row.
 *
 * The one change: months are counted in the report's time zone (Settings, default America/New_York),
 * where the old tool used its own server's clock, and the date in a row is the day in that zone.
 */
final class CmRules
{
    public const DEFAULT_TIMEZONE = 'America/New_York';

    public const DEFAULT_PASS_MARK = 70;

    public static function timezone(): string
    {
        $tz = (string) VdCmSetting::get('report.timezone', self::DEFAULT_TIMEZONE);

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : self::DEFAULT_TIMEZONE;
    }

    public static function passMark(): float
    {
        $mark = VdCmSetting::get('report.passMark');

        return is_numeric($mark) ? max(0.0, min(100.0, (float) $mark)) : (float) self::DEFAULT_PASS_MARK;
    }

    /** "2026-12" if $month looks like one, else null. */
    public static function validMonth(?string $month): ?string
    {
        $month = trim((string) $month);

        return preg_match('/^(19|20)\d\d-(0[1-9]|1[0-2])$/', $month) ? $month : null;
    }

    /** The month before today's, in the report's time zone ("2026-12" on 2027-01-05). */
    public static function previousMonth(?Carbon $now = null, ?string $tz = null): string
    {
        $now = CarbonImmutable::instance($now ?: Carbon::now())->setTimezone($tz ?: self::timezone());

        return $now->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }

    /** $month if valid, else the previous month. */
    public static function monthOr(?string $month, ?string $tz = null): string
    {
        return self::validMonth($month) ?? self::previousMonth(null, $tz);
    }

    /**
     * The month's first second and last second (both inside it, as the old tool's
     * mktime(0,0,0,m,1) .. mktime(23,59,59,m,t)), in $tz.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function window(string $month, ?string $tz = null): array
    {
        [$y, $m] = array_map('intval', explode('-', $month));
        $start = CarbonImmutable::create($y, $m, 1, 0, 0, 0, $tz ?: self::timezone());

        return [$start, $start->endOfMonth()->startOfSecond()];
    }

    /** "DECEMBER 2026": the worksheet's name, as the old tool named it. */
    public static function sheetName(string $month): string
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return strtoupper(CarbonImmutable::create($y, $m, 1, 12, 0, 0, 'UTC')->format('F Y'));
    }

    /** "December 2026", for the screen. */
    public static function monthLabel(string $month): string
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return CarbonImmutable::create($y, $m, 1, 12, 0, 0, 'UTC')->format('F Y');
    }

    /** What a month without a result says (the old NO RESULTS tab's E1:H1). */
    public static function noResultsMessage(string $month): string
    {
        return 'NO NEW RESULTS FOR ' . self::sheetName($month);
    }

    /**
     * The license number as the old tool cleaned extra_info2, or null when the result is left out:
     * the letters at the start taken off, then the zeros at the start and a "-N" at the end, the part
     * before a decimal point without its zeros ("0" when nothing is left), and "N/A", "/A" or nothing
     * means no license. Also the old tool's: "0" is no license (PHP's empty()).
     *
     * New (each shows on the review page as "License changed from ..."): spaces, "-", "#" and ":" right
     * after those letters are taken off too, so "LVT 0045" is 45 and "VM-12345" is 12345 (the old tool
     * kept " 0045", and dropped "VM-12345" altogether: its "-N at the end" rule ate the whole number);
     * and "n/a" counts like "N/A".
     */
    public static function cleanLicense(?string $raw): ?string
    {
        $value = trim((string) $raw);
        if ($value === '' || $value === '0') {
            return null;
        }
        $letters = (string) preg_replace('/^[A-Za-z]+/', '', $value);
        if ($letters !== $value) {
            $letters = (string) preg_replace('/^[\s\-#:]+/', '', $letters); // "VM-12345", "LVT 0045", "RVT#889"
        }
        $value = $letters;
        $value = trim((string) preg_replace('/^0+|\-\d+$/', '', $value));
        if (str_contains($value, '.')) {
            $parts = explode('.', $value);
            $parts[0] = ltrim($parts[0], '0');
            if ($parts[0] === '') {
                $parts[0] = '0';
            }
            $value = implode('.', $parts);
        }
        if (in_array(strtoupper($value), ['N/A', '/A'], true) || $value === '' || $value === '0') {
            return null;
        }

        return $value;
    }

    /** A license that is not only digits (and a decimal point) is worth a look. */
    public static function oddLicense(string $license): bool
    {
        return ! preg_match('/^\d+(\.\d+)?$/', $license);
    }

    /**
     * extra_info3 -> V (it says "veterinarian") or VT (anything else). Null when the result had no
     * extra_info3 at all (the old tool then wrote "PROFESSION = " with nothing after it).
     */
    public static function profession(?string $written): ?string
    {
        if ($written === null) {
            return null;
        }

        return str_contains(strtolower(trim($written)), 'veterinarian') ? 'V' : 'VT';
    }

    /** "12/5/2026": the day the test was finished, in the report's time zone (the old date('n/j/Y')). */
    public static function dateFinished(int $timestamp, ?string $tz = null): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, $tz ?: self::timezone())->format('n/j/Y');
    }

    /**
     * One row of the report: A provider number, B program number, C and D empty, E license,
     * F date finished, G "STATE = XX" ("STATE = N/A" when the state is not known, as the old tool
     * wrote it), H "PROFESSION = V" / "PROFESSION = VT".
     *
     * @return array<int, string>
     */
    public static function row(string $provider, string $program, string $license, string $date, ?string $state, ?string $profession): array
    {
        return [
            $provider,
            $program,
            '',
            '',
            $license,
            $date,
            'STATE = ' . (($state !== null && $state !== '') ? strtoupper($state) : 'N/A'),
            'PROFESSION = ' . ($profession ?? ''),
        ];
    }

    /** The one row of a month without results: A, B, and the message in E (E1:H1 merged). */
    public static function noResultsRow(string $provider, string $program, string $month): array
    {
        return [$provider, $program, '', '', self::noResultsMessage($month), '', '', ''];
    }
}
