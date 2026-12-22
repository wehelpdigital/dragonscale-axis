<?php

namespace App\Modules\SeoManager\Services\Plans;

/**
 * The task groups of a batch (2026-12-20, the user: "one analyze is 1 batch then just divide into
 * task groups something like that. not divided immediately into several batches"): the same kind
 * of work together, so it can be done in one go. Claude says the group of what it writes; of()
 * is the rule for everything else.
 */
final class TaskGroups
{
    /** In the order they are worked through: [name, what is in it, icon]. */
    const ALL = [
        'setup' => ['Connect your data', 'Small things to set up once, so the next analysis knows more', 'bx-plug'],
        'technical' => ['Technical fixes and speed', 'So Google can find, open and read the pages, fast on phones', 'bx-wrench'],
        'titles' => ['Titles, descriptions and headings', 'What people see on Google, and the words they click', 'bx-heading'],
        'pages' => ['Better text on your pages', 'Pages that are there already and can do more', 'bx-edit-alt'],
        'new' => ['New pages to write', 'Searches people make that no page answers yet', 'bx-file-blank'],
        'goals' => ['More sign-ups and sales', 'Keeping visitors, and getting them to the next step', 'bx-target-lock'],
        'links' => ['Links', 'Between your own pages, and from other websites', 'bx-link'],
        'looks' => ['How it looks on Google and when shared', 'Structured data, share pictures and the site icon', 'bx-share-alt'],
    ];

    const CODE = [
        'http_error' => 'technical', 'noindex' => 'technical', 'soft_404' => 'technical', 'https_missing' => 'technical', 'host_duplicate' => 'technical', 'lang_missing' => 'technical',
        'viewport_missing' => 'technical', 'mixed_content' => 'technical', 'html_heavy' => 'technical', 'render_blocking' => 'technical', 'images_size' => 'technical', 'slow_page' => 'technical',
        'core_web_vitals' => 'technical', 'url_format' => 'technical', 'hreflang_invalid' => 'technical', 'not_indexed' => 'technical',
        'broken_images' => 'technical', 'broken_files' => 'technical',
        'low_ctr' => 'titles', 'keyword_not_in_title' => 'titles', 'keyword_not_in_h1' => 'titles', 'headings_order' => 'titles',
        'thin_content' => 'pages', 'images_alt' => 'pages', 'striking_distance' => 'pages', 'losing_clicks' => 'pages', 'keyword_dropped' => 'pages', 'keyword_wrong_page' => 'pages',
        'keyword_not_ranking' => 'pages', 'ub_quick_win' => 'pages', 'ub_keyword_gap' => 'pages', 'ub_content_idea' => 'pages',
        'broken_links' => 'links', 'internal_nofollow' => 'links', 'generic_anchors' => 'links', 'no_internal_links' => 'links', 'orphan_pages' => 'links', 'link_opportunities' => 'links', 'ub_link_target' => 'links',
        'og_missing' => 'looks', 'favicon_missing' => 'looks',
        'high_leave' => 'goals', 'keyword_leave' => 'goals', 'goal_idea' => 'goals',
    ];

    const PREFIX = ['title_' => 'titles', 'desc_' => 'titles', 'h1_' => 'titles', 'schema_' => 'looks', 'robots_' => 'technical', 'sitemap_' => 'technical', 'http_' => 'technical', 'canonical_' => 'technical', 'redirect' => 'technical'];

    const CHECK = [
        'new_page' => 'new', 'link_from' => 'links', 'gsc_connected' => 'setup', 'ga_connected' => 'setup', 'ub_connected' => 'setup', 'has_keywords' => 'setup', 'psi_key' => 'setup',
        'bh_recording' => 'technical',   // one line in the site's layout: the desktop app does it
        'answers' => 'pages',            // answers to what people ask added to a page (content growth)
    ];

    const AREA = ['technical' => 'technical', 'content' => 'pages', 'links' => 'links', 'schema' => 'looks', 'social' => 'looks', 'search' => 'titles', 'visitors' => 'goals', 'keywords' => 'pages', 'goals' => 'goals'];

    /**
     * The group of a thing to do: by how it is checked (a new page, a connection to make), by the
     * problems it covers (most of them decide, the first when they are even), by its kind.
     *
     * @param array $codes codes of the problems (SeoIssue::code) it covers
     */
    public static function of(array $codes, ?string $area, ?string $check): string
    {
        if (isset(self::CHECK[$check])) {
            return self::CHECK[$check];
        }
        $n = [];
        foreach ($codes as $c) {
            if ($g = self::ofCode((string) $c)) {
                $n[$g] = ($n[$g] ?? 0) + 1;
            }
        }
        if ($n) {
            return (string) array_search(max($n), $n, true);
        }
        if (in_array($check, ['title_has', 'h1_has'], true)) {
            return 'titles';
        }

        return $check === 'text_has' ? 'pages' : (self::AREA[$area] ?? 'pages');
    }

    /** The group of a problem's code, or null when it is a new one nobody put in a group. */
    public static function ofCode(string $code): ?string
    {
        if (isset(self::CODE[$code])) {
            return self::CODE[$code];
        }
        foreach (self::PREFIX as $p => $g) {
            if (str_starts_with($code, $p)) {
                return $g;
            }
        }

        return null;
    }

    public static function valid(?string $key): bool
    {
        return $key !== null && isset(self::ALL[$key]);
    }

    public static function name(?string $key): string
    {
        return self::ALL[$key][0] ?? self::ALL['pages'][0];
    }

    /** key => its place. */
    public static function order(): array
    {
        return array_flip(array_keys(self::ALL));
    }

    /** For the page: [{key, name, hint, icon}], in order. */
    public static function brief(): array
    {
        return array_map(fn ($k, $g) => ['key' => $k, 'name' => $g[0], 'hint' => $g[1], 'icon' => $g[2]], array_keys(self::ALL), self::ALL);
    }
}
