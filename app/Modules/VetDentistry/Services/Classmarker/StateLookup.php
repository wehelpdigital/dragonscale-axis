<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmState;
use App\Services\Studio\StudioText;
use Illuminate\Support\Facades\Log;

/**
 * What a person typed as their state (ClassMarker's extra_info) -> the 2-letter code of the report's
 * "STATE = XX".
 *
 * In this order: the admin's own answer for that spelling (vd_cm_states, source admin); the old tool's
 * fixed list (MAP, with a careful look inside the text: "Austin, TX", "Ontario, Canada", "New York (NY)");
 * the AI's earlier answer for that spelling (source ai); then the AI, once for every new spelling of a
 * report (the shared key, Studio > Settings > AI), its answers kept so it is never asked twice. When
 * nothing knows, the state stays empty and the row is flagged: never a guess from the first two letters
 * (what the old tool did last).
 */
final class StateLookup
{
    /** The old tool's list (get_state_abbreviation), as it was. */
    public const MAP = [
        // US States
        'ALABAMA' => 'AL', 'ALASKA' => 'AK', 'ARIZONA' => 'AZ', 'ARKANSAS' => 'AR',
        'CALIFORNIA' => 'CA', 'COLORADO' => 'CO', 'CONNECTICUT' => 'CT', 'DELAWARE' => 'DE',
        'FLORIDA' => 'FL', 'GEORGIA' => 'GA', 'HAWAII' => 'HI', 'IDAHO' => 'ID',
        'ILLINOIS' => 'IL', 'INDIANA' => 'IN', 'IOWA' => 'IA', 'KANSAS' => 'KS',
        'KENTUCKY' => 'KY', 'LOUISIANA' => 'LA', 'MAINE' => 'ME', 'MARYLAND' => 'MD',
        'MASSACHUSETTS' => 'MA', 'MICHIGAN' => 'MI', 'MINNESOTA' => 'MN', 'MISSISSIPPI' => 'MS',
        'MISSOURI' => 'MO', 'MONTANA' => 'MT', 'NEBRASKA' => 'NE', 'NEVADA' => 'NV',
        'NEW HAMPSHIRE' => 'NH', 'NEW JERSEY' => 'NJ', 'NEW MEXICO' => 'NM', 'NEW YORK' => 'NY',
        'NORTH CAROLINA' => 'NC', 'NORTH DAKOTA' => 'ND', 'OHIO' => 'OH', 'OKLAHOMA' => 'OK',
        'OREGON' => 'OR', 'PENNSYLVANIA' => 'PA', 'RHODE ISLAND' => 'RI', 'SOUTH CAROLINA' => 'SC',
        'SOUTH DAKOTA' => 'SD', 'TENNESSEE' => 'TN', 'TEXAS' => 'TX', 'UTAH' => 'UT',
        'VERMONT' => 'VT', 'VIRGINIA' => 'VA', 'WASHINGTON' => 'WA', 'WEST VIRGINIA' => 'WV',
        'WISCONSIN' => 'WI', 'WYOMING' => 'WY', 'DISTRICT OF COLUMBIA' => 'DC',

        // Canadian Provinces
        'ALBERTA' => 'AB', 'BRITISH COLUMBIA' => 'BC', 'MANITOBA' => 'MB',
        'NEW BRUNSWICK' => 'NB', 'NEWFOUNDLAND' => 'NL', 'NEWFOUNDLAND AND LABRADOR' => 'NL',
        'NORTHWEST TERRITORIES' => 'NT', 'NOVA SCOTIA' => 'NS', 'NUNAVUT' => 'NU',
        'ONTARIO' => 'ON', 'PRINCE EDWARD ISLAND' => 'PE', 'QUEBEC' => 'QC',
        'SASKATCHEWAN' => 'SK', 'YUKON' => 'YT', 'YUKON TERRITORY' => 'YT',

        // Common international locations
        'UNITED KINGDOM' => 'UK', 'ENGLAND' => 'UK', 'GREAT BRITAIN' => 'UK',
        'AUSTRALIA' => 'AU', 'NEW ZEALAND' => 'NZ', 'MEXICO' => 'MX',
        'GERMANY' => 'DE', 'FRANCE' => 'FR', 'ITALY' => 'IT', 'SPAIN' => 'ES',
        'JAPAN' => 'JP', 'CHINA' => 'CN', 'INDIA' => 'IN',

        // Common variations and abbreviations
        'WASH' => 'WA', 'MASS' => 'MA', 'PENN' => 'PA', 'MICH' => 'MI',
        'TENN' => 'TN', 'MINN' => 'MN', 'FLA' => 'FL', 'MISS' => 'MS',
        'COLO' => 'CO', 'OKLA' => 'OK', 'NEBR' => 'NE', 'KANS' => 'KS',
        'ARIZ' => 'AZ', 'MONT' => 'MT', 'ORE' => 'OR', 'NEV' => 'NV',
        'ILL' => 'IL', 'IND' => 'IN', 'CONN' => 'CT',
        'N.Y.' => 'NY', 'N.J.' => 'NJ', 'N.C.' => 'NC', 'S.C.' => 'SC',
        'N.D.' => 'ND', 'S.D.' => 'SD', 'W.VA.' => 'WV',
        'NYC' => 'NY', 'D.C.' => 'DC', 'WASH D.C.' => 'DC',
        'WASH.' => 'WA', 'VA.' => 'VA', 'PA.' => 'PA',
        'ONT' => 'ON', 'ONT.' => 'ON', 'QUE' => 'QC', 'QUE.' => 'QC',
        'B.C.' => 'BC', 'BC CANADA' => 'BC', 'ONTARIO CANADA' => 'ON',
        'CALIFORNIA, CA' => 'CA', 'TX, TEXAS' => 'TX',
    ];

    /** US states, DC, US territories and Canada's provinces: the codes "Austin, TX" and "(NY)" may end with. */
    public const REGION_CODES = ['AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY',
        'LA', 'ME', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA',
        'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY', 'DC', 'PR', 'GU', 'VI', 'AS', 'MP',
        'AB', 'BC', 'MB', 'NB', 'NL', 'NT', 'NS', 'NU', 'ON', 'PE', 'QC', 'SK', 'YT'];

    /** The list's full names (not its short forms): looked for as whole words inside the text, longest first. */
    private const FULL_NAMES = ['NEWFOUNDLAND AND LABRADOR', 'DISTRICT OF COLUMBIA', 'NORTHWEST TERRITORIES', 'PRINCE EDWARD ISLAND',
        'BRITISH COLUMBIA', 'YUKON TERRITORY', 'NORTH CAROLINA', 'SOUTH CAROLINA', 'UNITED KINGDOM', 'MASSACHUSETTS', 'NEW HAMPSHIRE',
        'NEW BRUNSWICK', 'WEST VIRGINIA', 'GREAT BRITAIN', 'NEWFOUNDLAND', 'PENNSYLVANIA', 'SASKATCHEWAN', 'NORTH DAKOTA', 'SOUTH DAKOTA',
        'RHODE ISLAND', 'CONNECTICUT', 'MISSISSIPPI', 'NEW ZEALAND', 'CALIFORNIA', 'NEW JERSEY', 'NEW MEXICO', 'NOVA SCOTIA', 'LOUISIANA',
        'WASHINGTON', 'MINNESOTA', 'TENNESSEE', 'WISCONSIN', 'AUSTRALIA', 'ARKANSAS', 'COLORADO', 'DELAWARE', 'ILLINOIS', 'KENTUCKY', 'MARYLAND',
        'MICHIGAN', 'MISSOURI', 'NEBRASKA', 'NEW YORK', 'OKLAHOMA', 'MANITOBA', 'WYOMING', 'VIRGINIA', 'VERMONT', 'ALABAMA', 'ARIZONA',
        'FLORIDA', 'GEORGIA', 'INDIANA', 'MONTANA', 'NEVADA', 'OREGON', 'KANSAS', 'HAWAII', 'ALASKA', 'ONTARIO', 'QUEBEC', 'ALBERTA',
        'NUNAVUT', 'ENGLAND', 'GERMANY', 'MEXICO', 'FRANCE', 'IDAHO', 'TEXAS', 'MAINE', 'YUKON', 'ITALY', 'SPAIN', 'JAPAN', 'CHINA',
        'INDIA', 'OHIO', 'IOWA', 'UTAH'];

    /** How many spellings one AI call may read. */
    private const AI_BATCH = 60;

    /** "  new   york. " -> "NEW YORK." (the key a spelling is kept under). */
    public static function normalize(string $written): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper(trim($written))));
    }

    /** The old tool's list, read carefully. Null when it does not say (or says two different things). */
    public static function fromMap(string $written): ?string
    {
        $text = self::normalize($written);
        if ($text === '') {
            return null;
        }
        foreach ([$text, rtrim($text, '.'), rtrim($text, '.') . '.'] as $try) {
            if (isset(self::MAP[$try])) {
                return self::MAP[$try];
            }
        }
        // already a code: "TX", "tx", "N.Y", "N Y"
        $letters = str_replace(['.', ' '], '', $text);
        if (preg_match('/^[A-Z]{2}$/', $letters)) {
            return $letters;
        }
        // "New York (NY)"
        if (preg_match('/\(\s*([A-Z]{2})\s*\)/', $text, $m) && in_array($m[1], self::REGION_CODES, true)) {
            return $m[1];
        }
        // Washington, D.C. / Washington DC
        if (preg_match('/(?<![A-Z])(D\.?\s?C\.?|DISTRICT OF COLUMBIA)(?![A-Z])/', $text)) {
            return 'DC';
        }
        // "Texas, USA", "Ontario Canada": the country said after it
        $bare = trim((string) preg_replace('/[\s,\-]*(U\.?\s?S\.?\s?A\.?|U\.?S\.?|UNITED STATES( OF AMERICA)?|AMERICA|CANADA)\.?$/', '', $text));
        if ($bare !== '' && $bare !== $text) {
            $found = self::fromMap($bare);
            if ($found !== null) {
                return $found;
            }
        }
        // "Austin, TX", "Toronto ON": a region's code after a comma or a space, at the end
        if (preg_match('/[,\s]\s*([A-Z]{2})\.?$/', $text, $m) && in_array($m[1], self::REGION_CODES, true)) {
            return $m[1];
        }
        // a full name inside the text, as a whole word ("Virginia Beach" is VA, "West Virginia" is WV)
        $found = [];
        $rest = ' ' . preg_replace('/[^A-Z ]+/', ' ', $text) . ' ';
        $names = self::FULL_NAMES;
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($names as $name) {
            if (str_contains($rest, ' ' . $name . ' ')) {
                $found[self::MAP[$name]] = true;
                $rest = str_replace(' ' . $name . ' ', ' # ', $rest);
            }
        }

        return count($found) === 1 ? array_key_first($found) : null;
    }

    /**
     * Each spelling's code and where it came from.
     *
     * @param  iterable<string>  $written
     * @return array{codes: array<string, array{code: ?string, source: string}>, note: ?string}
     *         source: admin | map | ai | none (nothing knows it; note says why the AI did not answer)
     */
    public static function resolve(iterable $written, bool $askAi = true): array
    {
        $keys = [];
        foreach ($written as $w) {
            $w = trim((string) $w);
            if ($w !== '') {
                $keys[self::normalize($w)] = $w;
            }
        }
        if (! $keys) {
            return ['codes' => [], 'note' => null];
        }
        $saved = VdCmState::active()->whereIn('writtenKey', array_keys($keys))->get()->keyBy('writtenKey');
        $codes = [];
        $ask = [];
        foreach ($keys as $key => $w) {
            $row = $saved[$key] ?? null;
            if ($row && $row->source === 'admin') {
                $codes[$key] = ['code' => $row->code, 'source' => 'admin'];
            } elseif (($code = self::fromMap($w)) !== null) {
                $codes[$key] = ['code' => $code, 'source' => 'map'];
            } elseif ($row) {
                $codes[$key] = ['code' => $row->code, 'source' => 'ai'];
            } else {
                $ask[$key] = $w;
                $codes[$key] = ['code' => null, 'source' => 'none'];
            }
        }
        $note = null;
        if ($ask) {
            if (! $askAi) {
                $note = null;
            } elseif (! StudioText::available()) {
                $note = 'The AI is not set up (Studio > Settings > AI), so new spellings of a state are not read.';
            } else {
                foreach (array_chunk($ask, self::AI_BATCH, true) as $chunk) {
                    try {
                        foreach (self::askAi($chunk) as $key => $code) {
                            $codes[$key] = ['code' => $code, 'source' => 'ai'];
                        }
                    } catch (\Throwable $e) {
                        $note = 'The AI could not read the states just now: ' . $e->getMessage();
                        Log::warning('Veterinary Dentistry > ClassMarker: the AI could not read the states', ['error' => $e->getMessage()]);
                        break;
                    }
                }
            }
        }

        return ['codes' => $codes, 'note' => $note];
    }

    /** The code for one spelling ("" when nothing knows it); asks the AI when needed. */
    public static function one(string $written, bool $askAi = true): ?string
    {
        $key = self::normalize($written);
        $got = self::resolve([$written], $askAi)['codes'][$key] ?? null;

        return $got['code'] ?? null;
    }

    /** The admin's own answer for a spelling, used from now on for everyone who wrote it. */
    public static function remember(string $written, ?string $code, string $source = 'admin', ?int $by = null): VdCmState
    {
        $key = self::normalize($written);
        $code = $code !== null && $code !== '' ? strtoupper($code) : null;
        $row = VdCmState::firstOrNew(['writtenKey' => mb_substr($key, 0, 191)]);
        $row->fill(['written' => mb_substr(trim($written), 0, 191), 'code' => $code, 'source' => $source, 'updatedBy' => $by, 'delete_status' => 'active'])->save();

        return $row;
    }

    /**
     * One AI call for these spellings; every answer is kept (a null code too: the AI could not tell,
     * which is not asked again; the admin can set it).
     *
     * @param  array<string, string>  $ask  key => spelling as written
     * @return array<string, ?string> key => code
     */
    private static function askAi(array $ask): array
    {
        $system = 'You turn what a person typed as their state or province on a veterinary continuing-education form into a 2-letter code. '
            . 'US states, DC and US territories: their USPS code (Texas is TX, Puerto Rico is PR). Canadian provinces and territories: their Canada Post code (Ontario is ON). '
            . 'Fix spelling mistakes and read short forms (Pensylvania is PA, Calif is CA). A city that is clearly in one state or province gives that state (Toronto is ON). '
            . 'Any other country, or a place in one: the country\'s ISO 3166-1 alpha-2 code, except the United Kingdom, which is UK. '
            . 'If it is only "USA", "Canada" or another country that has states, or if you cannot tell for sure, the code is null. '
            . 'Answer with JSON only: an array with one object per text, in the same order, {"written": the text exactly as given, "code": "XX" or null}.';
        $list = array_values($ask);
        $user = "The texts:\n" . json_encode($list, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $answer = StudioText::json(StudioText::complete($system, $user, 40 * count($list) + 200, 0.0));
        if (! is_array($answer)) {
            throw new \RuntimeException('The AI did not answer with a list.');
        }
        $byText = [];
        foreach ($answer as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            $code = strtoupper(trim((string) ($item['code'] ?? '')));
            $code = preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
            $said = self::normalize((string) ($item['written'] ?? ''));
            if ($said !== '' && isset($ask[$said])) {
                $byText[$said] = $code;
            } elseif (isset($list[$i])) {
                $byText[self::normalize($list[$i])] ??= $code;
            }
        }
        $out = [];
        foreach ($ask as $key => $w) {
            if (! array_key_exists($key, $byText)) {
                continue; // not answered: asked again next time
            }
            self::remember($w, $byText[$key], 'ai');
            $out[$key] = $byText[$key];
        }

        return $out;
    }
}
