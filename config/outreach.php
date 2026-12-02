<?php

/*
 * Lead Finder (app/Modules/OutreachEngine) settings that come from the
 * environment rather than from Lead Finder > Settings.
 *
 * Read env() only here: production caches the config, after which env() in
 * application code returns null.
 */
return [

    'reoon' => [
        // Reoon Email Verifier API key, set in Laravel Cloud's environment as REOON_API
        // (2026-12-03). A key saved in Lead Finder > Settings, if any, is used first.
        'api_key' => env('REOON_API', env('REOON_API_KEY')),

        // Reoon asks for no more than 5 verifications at once on the single-email endpoint;
        // 3 leaves room (its gateway answered 5xx on the first live run, 2026-12-03).
        'concurrency' => (int) env('REOON_CONCURRENCY', 3),

        // Power mode "can take a few seconds to more than a minute" (Reoon's API docs).
        'timeout_seconds' => (int) env('REOON_TIMEOUT', 90),
    ],

];
