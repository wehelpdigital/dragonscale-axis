<?php

namespace App\Modules\SeoManager\Services\Checks;

/**
 * A site's robots.txt, read the way Google reads it (RFC 9309): the group for Googlebot if
 * there is one, else the group for *; the longest matching rule wins, Allow wins a tie;
 * "*" matches anything and "$" ends the address.
 */
final class Robots
{
    /** @var array<int, array{0: string, 1: string}> [allow|disallow, pattern] */
    private array $rules = [];
    private array $sitemaps = [];

    public function __construct(string $text)
    {
        $groups = [];
        $agents = [];
        $inRules = false;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line));
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = strtolower($key);
            if ($key === 'sitemap') {
                if ($value !== '') {
                    $this->sitemaps[] = $value;
                }
                continue;
            }
            if ($key === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($value);
                foreach ($agents as $a) {
                    $groups[$a] = $groups[$a] ?? [];
                }
                continue;
            }
            if ($key === 'allow' || $key === 'disallow') {
                $inRules = true;
                if ($value === '' && $key === 'disallow') {
                    continue;   // "Disallow:" with nothing allows everything
                }
                foreach ($agents as $a) {
                    $groups[$a][] = [$key, $value];
                }
            }
        }
        $this->rules = $groups['googlebot'] ?? $groups['*'] ?? [];
    }

    public function sitemaps(): array
    {
        return $this->sitemaps;
    }

    /** May Google read this address (its path and query)? */
    public function allows(string $url): bool
    {
        $p = parse_url($url);
        $path = ($p['path'] ?? '/') ?: '/';
        if (isset($p['query'])) {
            $path .= '?' . $p['query'];
        }
        $best = null;
        $bestLen = -1;
        foreach ($this->rules as [$kind, $pattern]) {
            if (!self::matches($pattern, $path)) {
                continue;
            }
            $len = strlen($pattern);
            if ($len > $bestLen || ($len === $bestLen && $kind === 'allow')) {
                $best = $kind;
                $bestLen = $len;
            }
        }

        return $best !== 'disallow';
    }

    /** Does it shut Google out of the whole site? */
    public function blocksAll(): bool
    {
        return !$this->allows('/') && !$this->allows('/index.html');
    }

    private static function matches(string $pattern, string $path): bool
    {
        $end = str_ends_with($pattern, '$');
        if ($end) {
            $pattern = substr($pattern, 0, -1);
        }
        $re = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . ($end ? '$' : '') . '#';

        return (bool) preg_match($re, $path);
    }
}
