<?php

/*
|--------------------------------------------------------------------------
| SEO Manager (2026-12-18)
|--------------------------------------------------------------------------
|
| Ubersuggest: the look-ups go through its official connection (its MCP server, "mcp" below;
| the admin signs in once in SEO Manager > Settings). "base" and "pages" are where the same
| reports are on its site, for the links on our pages; {q} is the keyword or domain
| (URL-encoded), {loc} the location, {lang} the language. If Ubersuggest moves one, change it
| here (SEO_UB_* in .env) - nothing else needs to change. It last did in 2026, from
| app.neilpatel.com to ubersuggest.com.
|
*/

return [

    'ubersuggest' => [
        'base' => env('SEO_UB_BASE', 'https://ubersuggest.com'),
        'mcp' => env('SEO_UB_MCP', 'https://ubersuggest-mcp.neilpatelapi.com/mcp'),
        // Google's location id: 2608 = the Philippines.
        'location' => env('SEO_UB_LOCATION', '2608'),
        'language' => env('SEO_UB_LANGUAGE', 'en'),
        'pages' => [
            'keyword_ideas' => env('SEO_UB_KEYWORD_IDEAS', '/en/research-topics/keyword-ideas?keyword={q}&lang={lang}&locId={loc}'),
            'keyword_overview' => env('SEO_UB_KEYWORD_OVERVIEW', '/en/research-topics/ai-keyword-overview?keyword={q}&lang={lang}&locId={loc}'),
            'domain_overview' => env('SEO_UB_DOMAIN_OVERVIEW', '/en/competitive-research/traffic-overview?domain={q}&lang={lang}&locId={loc}'),
            'domain_keywords' => env('SEO_UB_DOMAIN_KEYWORDS', '/en/competitive-research/keyword-coverage?domain={q}&lang={lang}&locId={loc}'),
            // it has no competitors page any more: the traffic overview is the closest
            'competitors' => env('SEO_UB_COMPETITORS', '/en/competitive-research/traffic-overview?domain={q}&lang={lang}&locId={loc}'),
            'top_pages' => env('SEO_UB_TOP_PAGES', '/en/competitive-research/top-pages?domain={q}&lang={lang}&locId={loc}'),
            'backlinks' => env('SEO_UB_BACKLINKS', '/en/backlinks/overview?domain={q}&lang={lang}&locId={loc}'),
            'backlink_opportunities' => env('SEO_UB_BACKLINK_OPPORTUNITIES', '/en/backlinks/opportunity?domain={q}&lang={lang}&locId={loc}'),
        ],
        // A look-up being asked for this long was left by a worker that died: it is asked again.
        'job_timeout_minutes' => 10,
        // The largest raw capture kept (bytes); bigger ones are read and then cut.
        'max_payload' => 2 * 1024 * 1024,
    ],

    // Reading pages: seconds per page, links checked per check, slow page, thin page (words),
    // pictures and files (style files, scripts, fonts, share pictures) asked for per check.
    'crawl' => [
        'timeout' => 15,
        'max_links_checked' => 60,
        'max_files_checked' => (int) env('SEO_MAX_FILES_CHECKED', 300),
        'slow_ms' => 3000,
        'thin_words' => 300,
        // HTML bigger than this (bytes) is "very heavy".
        'heavy_bytes' => 1000000,
        'user_agent' => 'Mozilla/5.0 (compatible; DSAxisSEO/1.0)',
    ],

    // PageSpeed Insights (with the key in Settings): pages tested on a phone per check (the
    // home page, the busiest ones, then the next ones read), at the same time; seconds to wait.
    'speed' => [
        'pages' => (int) env('SEO_SPEED_PAGES', 5),
        'timeout' => 90,
    ],

    // "Analyze" starts the check right after the page gets its answer (the every-minute
    // seo:work picks it up otherwise). Tests turn this off.
    'run_after_response' => (bool) env('SEO_RUN_AFTER_RESPONSE', true),

];
