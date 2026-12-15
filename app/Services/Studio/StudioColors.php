<?php

namespace App\Services\Studio;

use App\Http\Controllers\Studio\StudioFlowsReportController;
use App\Models\StudioBrand;
use Illuminate\Support\Collection;

/**
 * Studio's one colour map for platforms and companies (2026-12-15, the user:
 * "change colors based on the platform and the company").
 *
 * Platforms ("places": where a post or a share goes): the hue is
 * config('studio.platforms.X.color'), the colour every Studio page already
 * draws a platform's icon tile in, plus the two places that are not
 * platforms, a Facebook Page post shared to Facebook groups and to the
 * admin's own profile (SHARE_PLACES). The order is the Flows Reports' fixed
 * StudioFlowsReportController::PLACES; that tab colours its charts by chart
 * palette slot and does not use this map.
 *
 * Companies: the hue is the company theme's main colour
 * (studio_themes.colors.primary), as on the logo tiles, the company chips and
 * in Flows; a company with no theme colour takes FALLBACK[its place in the
 * company order] (StudioBrand::ordered()).
 *
 * Each colour comes with what a page needs to stay readable (WCAG 2 contrast):
 *   fill      a background its ink reads on at 4.5:1 or more: the hue itself,
 *             or deepened in small steps where white fell short (Facebook
 *             #1877f2 → a little deeper), or with the dark ink on a light hue
 *             (John Tugare's yellow, Reddit's orange)
 *   ink       #ffffff or INK on fill
 *   line      the hue, deepened until it shows at 3:1 on white (a stripe, a dot)
 *   lineDark  the hue, brightened until it shows at 3:1 on the dark layer's
 *             card (DARK_CARD)
 */
final class StudioColors
{
    /** The dark ink (Studio's navy). */
    public const INK = '#141629';

    /** The card colour of the dark layer (data-bs-theme="dark"). */
    public const DARK_CARD = '#2a3042';

    /** The places that are not platforms: shares of a company Facebook Page post. */
    public const SHARE_PLACES = [
        'group' => ['label' => 'Facebook groups', 'icon' => 'bx-group', 'color' => '#0f766e'],
        'profile' => ['label' => 'Shared to my profile', 'icon' => 'bx-user-circle', 'color' => '#3b5998'],
    ];

    /** A post with no account ticked yet (a draft). */
    public const NONE = ['label' => 'No account yet', 'icon' => 'bx-help-circle', 'color' => '#6c757d'];

    /** Companies with no theme colour, by their place in the company order. */
    public const FALLBACK = ['#556ee6', '#d6336c', '#0c8599', '#e8590c', '#7048e8', '#2f9e44', '#c2255c', '#1971c2'];

    /** Above this luminance a colour takes the dark ink (below, white). */
    private const LIGHT = 0.22;

    /** Every place in the fixed order, keyed: label, icon, off, and the colours. */
    public static function places(): array
    {
        $out = [];
        foreach (array_merge(StudioFlowsReportController::PLACES, ['none']) as $key) {
            $out[$key] = self::place($key);
        }

        return $out;
    }

    /** One place: a platform key, 'group', 'profile' or 'none'. */
    public static function place(string $key): array
    {
        if (isset(self::SHARE_PLACES[$key])) {
            $info = self::SHARE_PLACES[$key] + ['off' => false];
        } elseif ($key === 'none') {
            $info = self::NONE + ['off' => false];
        } else {
            $cfg = (array) config('studio.platforms.' . $key);
            $info = [
                'label' => $cfg['label'] ?? $key,
                'icon' => $cfg['icon'] ?? 'bx-globe',
                'color' => self::hex($cfg['color'] ?? null) ?? self::NONE['color'],
                'off' => ! empty($cfg['off']),
            ];
        }

        return ['key' => $key, 'label' => $info['label'], 'icon' => $info['icon'], 'off' => (bool) $info['off']] + self::variants($info['color']);
    }

    /** Every company in the order given (StudioBrand::ordered()), keyed by id. */
    public static function companies(Collection $brands): array
    {
        $out = [];
        foreach ($brands->values() as $i => $b) {
            $out[$b->id] = self::company($b, $i);
        }

        return $out;
    }

    /** One company; $index is its place in the company order (for the fallback colour). */
    public static function company(StudioBrand $b, int $index = 0): array
    {
        $theme = self::hex(((array) optional($b->theme)->colors)['primary'] ?? null);

        return [
            'id' => (int) $b->id,
            'name' => (string) $b->name,
            'initials' => $b->initials(),
            'fallback' => $theme === null,
        ] + self::variants($theme ?? self::FALLBACK[$index % count(self::FALLBACK)]);
    }

    /** What a page hands its script: {places: {key: …}, order: [keys], companies: {id: …}}. */
    public static function forPage(Collection $brands): array
    {
        $places = self::places();

        return [
            'places' => $places,
            'order' => array_keys($places),
            'companies' => (object) self::companies($brands),
        ];
    }

    /** color, fill, ink, line, lineDark for a hue. */
    public static function variants(string $hex): array
    {
        $hex = self::hex($hex) ?? self::NONE['color'];
        [$fill, $ink] = self::readable($hex);

        return [
            'color' => $hex,
            'fill' => $fill,
            'ink' => $ink,
            'line' => self::toward($hex, '#000000', fn ($c) => self::contrast($c, '#ffffff') >= 3),
            'lineDark' => self::toward($hex, '#ffffff', fn ($c) => self::contrast($c, self::DARK_CARD) >= 3),
        ];
    }

    /** [fill, ink]: white on the hue deepened as little as needed, or the dark ink on a light hue. */
    public static function readable(string $hex): array
    {
        if (self::luminance($hex) > self::LIGHT) {
            return [self::toward($hex, '#ffffff', fn ($c) => self::contrast($c, self::INK) >= 4.5), self::INK];
        }

        return [self::toward($hex, '#000000', fn ($c) => self::contrast($c, '#ffffff') >= 4.5), '#ffffff'];
    }

    /** The WCAG 2 contrast ratio of two colours (1 to 21). */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** WCAG 2 relative luminance. */
    public static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function ($h) {
            $c = hexdec($h) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr(self::hex($hex) ?? '#000000', 1), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** '#rrggbb' in lower case, or null. */
    public static function hex($value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) ? strtolower($value) : null;
    }

    /** Mix $hex toward $to in 4% steps until $ok holds (at most all the way). */
    private static function toward(string $hex, string $to, callable $ok): string
    {
        $rgb = fn ($h) => array_map('hexdec', str_split(substr($h, 1), 2));
        [$r, $g, $b] = $rgb($hex);
        [$tr, $tg, $tb] = $rgb($to);
        for ($i = 0; $i <= 25; $i++) {
            $t = $i * 0.04;
            $c = sprintf('#%02x%02x%02x', (int) round($r + ($tr - $r) * $t), (int) round($g + ($tg - $g) * $t), (int) round($b + ($tb - $b) * $t));
            if ($ok($c)) {
                return $c;
            }
        }

        return $to;
    }
}
