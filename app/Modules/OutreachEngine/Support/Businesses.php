<?php

namespace App\Modules\OutreachEngine\Support;

use App\Modules\OutreachEngine\Models\OutreachCompany;

/**
 * Our businesses (config/outreach.php 'businesses'): the only companies Lead Finder emails
 * for. A company in Settings > Companies is one of these with a mailbox, so its name,
 * website and colour come from here and are never typed in.
 */
final class Businesses
{
    /** @return array<string, array{key: string, name: string, website: ?string, color: string, icon: ?string, mailboxMode: string}> */
    public static function all(): array
    {
        $out = [];

        foreach ((array) config('outreach.businesses', []) as $key => $b) {
            $key = (string) $key;

            if (!preg_match('/^[a-z0-9]{2,30}$/', $key) || !is_array($b) || trim((string) ($b['name'] ?? '')) === '') {
                continue;
            }

            $website = trim((string) ($b['website'] ?? ''));
            if ($website === '' && !empty($b['website_config'])) {
                $website = trim((string) config($b['website_config'], ''));
            }

            $color = (string) ($b['color'] ?? '');

            $out[$key] = [
                'key' => $key,
                'name' => mb_substr(trim((string) $b['name']), 0, 120),
                'website' => $website !== '' ? mb_substr($website, 0, 190) : null,
                'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color)
                    ? strtolower($color)
                    : OutreachCompany::COLORS[count($out) % count(OutreachCompany::COLORS)],
                'icon' => !empty($b['icon']) ? asset(ltrim((string) $b['icon'], '/')) : null,
                'mailboxMode' => ($b['mailbox'] ?? '') === OutreachCompany::MAILBOX_MAIN
                    ? OutreachCompany::MAILBOX_MAIN : OutreachCompany::MAILBOX_OWN,
            ];
        }

        return $out;
    }

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    public static function get(?string $key): ?array
    {
        return $key === null || $key === '' ? null : (self::all()[$key] ?? null);
    }

    /**
     * The business a company row typed in by hand (before 2026-12-17) stands for, by its
     * name or its website; null when it is none of ours.
     */
    public static function guess(?string $name, ?string $website): ?string
    {
        $seen = array_filter([self::squash($name), self::squash(self::host($website))]);

        if (empty($seen)) {
            return null;
        }

        $all = self::all();

        foreach ((array) config('outreach.businesses', []) as $key => $b) {
            if (!isset($all[(string) $key])) {
                continue;
            }

            $names = array_merge([(string) $key, (string) ($b['name'] ?? ''), self::host($b['website'] ?? null)], (array) ($b['aliases'] ?? []));
            $known = array_filter(array_map([self::class, 'squash'], $names));

            if (array_intersect($seen, $known)) {
                return (string) $key;
            }
        }

        return null;
    }

    /** "https://www.TouristGuide.ph/x" -> "touristguide.ph" */
    private static function host(?string $url): string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return '';
        }

        $host = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) ? $url : 'https://' . $url, PHP_URL_HOST);

        return preg_replace('/^www\./i', '', (string) $host);
    }

    /** Lower case letters and digits only: "TouristGuide.ph" and "tourist guide ph" are one name. */
    private static function squash(?string $text): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower((string) $text));
    }
}
