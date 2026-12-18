<?php

/*
|--------------------------------------------------------------------------
| SEO Manager (2026-12-18)
|--------------------------------------------------------------------------
|
| Ubersuggest has no public API. The "DS AXIS SEO Helper" Chrome extension reads what the
| Ubersuggest web app loads while the admin is signed in there, and opens the look-ups SEO
| Manager queues. These are the pages it opens; {q} is the keyword or domain (URL-encoded),
| {loc} the location, {lang} the language. If Ubersuggest moves a page, change it here
| (SEO_UB_* in .env) - nothing else needs to change.
|
*/

return [

    'ubersuggest' => [
        'base' => env('SEO_UB_BASE', 'https://app.neilpatel.com'),
        // Google's location id: 2608 = the Philippines.
        'location' => env('SEO_UB_LOCATION', '2608'),
        'language' => env('SEO_UB_LANGUAGE', 'en'),
        'pages' => [
            'keyword_ideas' => env('SEO_UB_KEYWORD_IDEAS', '/en/ubersuggest/keyword_ideas?keyword={q}&lang={lang}&locId={loc}'),
            'keyword_overview' => env('SEO_UB_KEYWORD_OVERVIEW', '/en/ubersuggest/overview?keyword={q}&lang={lang}&locId={loc}'),
            'domain_overview' => env('SEO_UB_DOMAIN_OVERVIEW', '/en/traffic_analyzer/overview?domain={q}&lang={lang}&locId={loc}'),
            'competitors' => env('SEO_UB_COMPETITORS', '/en/traffic_analyzer/competitors?domain={q}&lang={lang}&locId={loc}'),
            'top_pages' => env('SEO_UB_TOP_PAGES', '/en/traffic_analyzer/top_pages?domain={q}&lang={lang}&locId={loc}'),
            'backlinks' => env('SEO_UB_BACKLINKS', '/en/traffic_analyzer/backlinks?domain={q}&lang={lang}&locId={loc}'),
            'backlink_opportunities' => env('SEO_UB_BACKLINK_OPPORTUNITIES', '/en/traffic_analyzer/backlink_opportunity?domain={q}&lang={lang}&locId={loc}'),
        ],
        // The extension opens at most one look-up at a time, and waits this long between them.
        'job_gap_seconds' => (int) env('SEO_UB_JOB_GAP', 75),
        // A look-up the extension took but never answered is given up after this long.
        'job_timeout_minutes' => 10,
        // The largest raw capture kept (bytes); bigger ones are read and then cut.
        'max_payload' => 2 * 1024 * 1024,
    ],

    // Reading pages: seconds per page, links checked per check, slow page, thin page (words).
    'crawl' => [
        'timeout' => 15,
        'max_links_checked' => 60,
        'slow_ms' => 3000,
        'thin_words' => 300,
        // HTML bigger than this (bytes) is "very heavy".
        'heavy_bytes' => 1000000,
        'user_agent' => 'Mozilla/5.0 (compatible; DSAxisSEO/1.0)',
    ],

    // PageSpeed Insights (with the key in Settings): pages tested on a phone per check (the
    // home page and the busiest ones), seconds to wait for each.
    'speed' => [
        'pages' => (int) env('SEO_SPEED_PAGES', 3),
        'timeout' => 90,
    ],

    // "Analyze" starts the check right after the page gets its answer (the every-minute
    // seo:work picks it up otherwise). Tests turn this off.
    'run_after_response' => (bool) env('SEO_RUN_AFTER_RESPONSE', true),

];
