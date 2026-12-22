<?php

namespace App\Modules\SeoManager\Services\Accounts;

use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Support\Facades\Schema;

/**
 * Robot visits DS AXIS leaves out of its own numbers (2026-12-22; the user, about robot visits from China and
 * Singapore found by DS AXIS's looking, with only Google's screens left to filter them: "can't ai do this").
 *
 * Google keeps its data filters to its own screens (the Admin API has no data filters or internal traffic
 * rules), so DS AXIS cannot drop these visits inside Google Analytics. It leaves them out of every report it
 * reads itself (the check, whose daily numbers the charts and Fix impact use, and Goals) and writes the owner
 * the steps for Google's "Custom condition traffic" data filter with the same conditions.
 *
 * A group is 1 to 3 exact conditions on dimensions that both the Data API and Google's filter know, kept on
 * seo_sites.gaLeaveOut as [{conditions: [{dim, value}], why, at}]. Never too wide: never the Philippines,
 * never one condition on a browser, system, device or medium alone, never one "(not set)" / "(direct)" / google.
 */
final class LeaveOut
{
    /** Data API name => its name in Google Analytics' Custom condition traffic filter. */
    const DIMS = [
        'country' => 'Country', 'region' => 'Region', 'city' => 'City', 'browser' => 'Browser', 'operatingSystem' => 'Operating system',
        'deviceCategory' => 'Device category', 'screenResolution' => 'Screen resolution', 'sessionSource' => 'Source', 'sessionMedium' => 'Medium',
    ];
    /** Alone, these would leave out real people. */
    const NOT_ALONE = ['browser', 'operatingSystem', 'deviceCategory', 'sessionMedium'];
    const NEVER_ALONE_VALUES = ['(not set)', '(direct)', 'google', '(none)', 'organic'];
    /** Our companies' visitors: never left out. */
    const HOME = ['philippines'];
    const MAX = 8;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('seo_sites', 'gaLeaveOut');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    /** The site's groups, sound ones only. */
    public static function groups(SeoSite $site): array
    {
        return self::ready() ? self::clean((array) ($site->gaLeaveOut ?? [])) : [];
    }

    /** Sound groups only, one of each, at most MAX: known dimensions, exact values, 1 to 3 conditions, never too wide. */
    public static function clean(array $groups): array
    {
        $out = [];
        foreach ($groups as $g) {
            $g = (array) $g;
            $conds = [];
            foreach ((array) ($g['conditions'] ?? []) as $c) {
                $c = (array) $c;
                $dim = (string) ($c['dim'] ?? '');
                $value = trim((string) ($c['value'] ?? ''));
                if (!isset(self::DIMS[$dim]) || $value === '' || mb_strlen($value) > 100 || in_array(mb_strtolower($value), self::HOME, true)) {
                    continue 2;   // one unsound condition: not this group (without it the group would be wider than meant)
                }
                $conds[$dim] = $value;
            }
            if (!$conds || count($conds) > 3 || self::tooWide($conds)) {
                continue;
            }
            $conds = array_merge(array_intersect_key(self::DIMS, $conds), $conds);   // in the order of DIMS: country first
            $key = self::key($conds);
            if (!isset($out[$key])) {
                $out[$key] = ['conditions' => array_map(fn ($d, $v) => ['dim' => $d, 'value' => $v], array_keys($conds), array_values($conds)),
                    'why' => mb_substr(trim((string) ($g['why'] ?? '')), 0, 300), 'at' => mb_substr((string) ($g['at'] ?? ''), 0, 30)];
            }
            if (count($out) >= self::MAX) {
                break;
            }
        }

        return array_values($out);
    }

    private static function tooWide(array $conds): bool
    {
        if (count($conds) > 1) {
            return false;
        }
        $dim = array_key_first($conds);

        return in_array($dim, self::NOT_ALONE, true) || in_array(mb_strtolower($conds[$dim]), self::NEVER_ALONE_VALUES, true);
    }

    private static function key(array $conds): string
    {
        ksort($conds);

        return mb_strtolower(json_encode($conds, JSON_UNESCAPED_UNICODE));
    }

    private static function conds(array $group): array
    {
        $out = [];
        foreach ($group['conditions'] as $c) {
            $out[$c['dim']] = $c['value'];
        }

        return $out;
    }

    /** "Country China + Browser Android Webview" */
    public static function label(array $group): string
    {
        return implode(' + ', array_map(fn ($c) => self::DIMS[$c['dim']] . ' ' . $c['value'], $group['conditions']));
    }

    /**
     * The Data API filter expression that keeps every visit but these groups, or null.
     * NOT (any group), a group being all of its conditions.
     */
    public static function filter(array $groups): ?array
    {
        $groups = self::clean($groups);
        if (!$groups) {
            return null;
        }
        $one = fn (array $c) => ['filter' => ['fieldName' => $c['dim'], 'stringFilter' => ['matchType' => 'EXACT', 'value' => $c['value']]]];
        $any = array_map(fn ($g) => count($g['conditions']) === 1 ? $one($g['conditions'][0]) : ['andGroup' => ['expressions' => array_map($one, $g['conditions'])]], $groups);

        return ['notExpression' => count($any) === 1 ? $any[0] : ['orGroup' => ['expressions' => $any]]];
    }

    /**
     * Adds groups to the site's list.
     *
     * @return array{0: array, 1: array} [the groups added, the groups it had already]
     */
    public static function add(SeoSite $site, array $groups, string $at): array
    {
        $have = self::groups($site);
        $keys = array_flip(array_map(fn ($g) => self::key(self::conds($g)), $have));
        $added = [];
        $already = [];
        foreach (self::clean($groups) as $g) {
            $k = self::key(self::conds($g));
            if (isset($keys[$k])) {
                $already[] = $g;
                continue;
            }
            if (count($have) + count($added) >= self::MAX) {
                break;
            }
            $g['at'] = $at;
            $added[] = $g;
            $keys[$k] = true;
        }
        if ($added) {
            $site->forceFill(['gaLeaveOut' => array_merge($have, $added)])->save();
        }

        return [$added, $already];
    }

    /** Takes groups off the site's list again (Undo). */
    public static function remove(SeoSite $site, array $groups): void
    {
        $gone = array_flip(array_map(fn ($g) => self::key(self::conds($g)), self::clean($groups)));
        $left = array_values(array_filter(self::groups($site), fn ($g) => !isset($gone[self::key(self::conds($g))])));
        $site->forceFill(['gaLeaveOut' => $left ?: null])->save();
    }

    /** The steps for Google's own filter with the same conditions: only its own screens can make one. */
    public static function googleSteps(array $groups): array
    {
        $groups = self::clean($groups);
        if (!$groups) {
            return [];
        }
        $cond = fn (array $g) => implode(' AND ', array_map(fn ($c) => self::DIMS[$c['dim']] . ' exactly matches "' . $c['value'] . '"', $g['conditions']));
        $list = implode('; ', array_map(fn ($g, $n) => (count($groups) > 1 ? 'filter ' . ($n + 1) . ': ' : '') . $cond($g), $groups, array_keys($groups)));

        return [
            'DS AXIS leaves these robot visits out of its own numbers now. To leave them out of Google Analytics\' own reports too (only Google\'s screens can do that), open Google Analytics > Admin > Data filters > Create filter > Custom condition traffic.',
            (count($groups) > 1 ? 'Make one filter for each of these (a property can have 10 data filters; if you run out, put several in one filter joined with OR): ' : 'Name it "Robot visits", keep the operation on Exclude and add these conditions: ') . $list . '.'
                . (count($groups) > 1 ? ' Name them "Robot visits 1", "Robot visits 2" and so on, and keep the operation on Exclude.' : ''),
            'Leave the filter state on Testing and click Create. After 24 to 36 hours, open Explore, make a free-form report with the dimension "Test data filter name", and check that only these visits are marked.',
            'Then open the filter again, set its state to Active and click Save. Google Analytics leaves these visits out from then on; what it already collected does not change, and what a filter leaves out cannot be brought back.',
        ];
    }
}
