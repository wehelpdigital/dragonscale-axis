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

    /*
     * Our businesses: the only companies Lead Finder emails for (Settings > Companies).
     * A company there is one of these plus its mailbox; its name, website and colour come
     * from here and are never typed in. The key is stored (outreach_companies.businessKey):
     * never rename one. To add a business, add an entry.
     *
     *  - website_config: read the address from that config value (an app whose address is
     *    in the environment) when website is empty.
     *  - color: its badge, white text on it (4.5:1 or better).
     *  - icon: under public/.
     *  - mailbox: the default when it is set up (main = the main mailbox in the SMTP tab).
     *  - aliases: other names an older, typed-in company row may have, for the 2026-12-17
     *    migration that matched those rows to a business.
     */
    'businesses' => [
        'johntugare' => [
            'name' => 'John Tugare',
            'website' => 'https://johntugare.com',
            'color' => '#556ee6',
            'mailbox' => 'main',
            'aliases' => ['johntugare.com', 'john'],
        ],
        'anee' => [
            'name' => 'anee.io',
            'website' => 'https://anee.io',
            'color' => '#2b3a1c',
            'icon' => 'images/ventures/anee.svg',
            'aliases' => ['anee', 'ani-senso', 'anisenso'],
        ],
        'touristguideph' => [
            'name' => 'TouristGuide.ph',
            'website' => 'https://touristguide.ph',
            'color' => '#1f6fa3',
            'icon' => 'images/ventures/touristguideph.svg',
            'aliases' => ['touristguide', 'tourist guide ph', 'resort guru', 'resortguru', 'resortguruph'],
        ],
        'meetly' => [
            'name' => 'LemonJuice.io',
            'website_config' => 'meetly.app_url',
            'color' => '#2f9e44',
            'icon' => 'images/ventures/lemonjuice.svg',
            // Meetly became LemonJuice.io on 2026-12-28 (the key stays meetly).
            'aliases' => ['lemonjuice', 'lemon juice', 'meetly'],
        ],
        // Streamr was taken off on 2026-12-22 (the business stopped): a company or website
        // still keyed 'streamr' keeps its own name and works, it just cannot be picked again.
        'dragonscalegames' => [
            'name' => 'Dragon Scale Games',
            'website_config' => 'games.site.url',
            'color' => '#c2255c',
            'icon' => 'images/ventures/dragonscale-games.svg',
            'aliases' => ['dsg', 'games', 'salpakan', 'salpakan tactics'],
        ],
        'fridaytechtambayan' => [
            'name' => 'Friday Tech Tambayan',
            'color' => '#0a6e99',
            'aliases' => ['ftt'],
        ],
        // 2027-01-02: its own module too (app/Modules/VetDentistry, config/vetdentistry.php); its
        // website is set where it is used (SEO Manager, Veterinary Dentistry > WordPress sites)
        'vetdentistry' => [
            'name' => 'Veterinary Dentistry',
            'color' => '#0f766e',
            'aliases' => ['vet dentistry', 'veterinary dentistry', 'vd'],
        ],
    ],

];
