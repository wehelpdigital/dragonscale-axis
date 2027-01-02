<?php

/*
 * Veterinary Dentistry (app/Modules/VetDentistry). Only what comes from the environment or
 * never changes lives here; everything an admin sets (mailbox, Keap, WordPress sites,
 * ClassMarker keys) is saved in the module's own settings table, secrets encrypted.
 *
 * Read env() only here: production caches the config, after which env() in application
 * code returns null.
 */
return [

    // The business (config/outreach.php 'businesses' and the Studio company use the same key).
    'company' => [
        'key' => 'vetdentistry',
        'name' => env('VD_COMPANY_NAME', 'Veterinary Dentistry'),
    ],

    // Support tickets are numbered PREFIX-000123 and the number rides in the subject ("[VD-000123]").
    'ticket_prefix' => env('VD_TICKET_PREFIX', 'VD'),

    // AI Event Creator: the time zone an event's time is written in when none is picked.
    'events' => [
        'timezone' => env('VD_EVENTS_TIMEZONE', 'America/New_York'),
    ],

    // The DS AXIS WordPress plugins (resources/wordpress/*): how long a signed call may be old or
    // early, in seconds, and how long DS AXIS waits for a site.
    'wordpress' => [
        'clock_skew' => 300,
        'timeout' => 30,
    ],
];
