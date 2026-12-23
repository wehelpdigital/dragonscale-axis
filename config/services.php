<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resort_guru' => [
        'frontend_url' => env('RG_FRONTEND_URL', 'http://localhost:8001'),
        // Where the admin saves the photos and videos it uploads (App\Support\RgFiles): the site's own
        // Laravel Cloud bucket when it is set here, else the site's storage/app/public folder.
        // bucket_config takes the site environment's LARAVEL_CLOUD_DISK_CONFIG as it is; the RG_BUCKET_*
        // keys fill in or override it.
        'frontend_storage_path' => env('RG_FRONTEND_STORAGE_PATH'),
        'bucket_config' => env('RG_BUCKET_CONFIG'),
        'bucket' => [
            'name' => env('RG_BUCKET_NAME'),
            'key' => env('RG_BUCKET_KEY'),
            'secret' => env('RG_BUCKET_SECRET'),
            'endpoint' => env('RG_BUCKET_ENDPOINT'),
            'url' => env('RG_BUCKET_URL'),
        ],
        // shared with the Tourist Guide PH frontend (its RG_MOTHER_INQUIRY_KEY): the key it sends with
        // each "List your business" inquiry. Empty keeps the intake endpoint closed.
        'inquiry_key' => env('RG_INQUIRY_KEY'),
        // Visitor Behavior (App\Support\RgInsights): the public site whose /bh/api reports the admin
        // reads (empty = the frontend URL; a .test or localhost URL in production falls back to
        // insights_live_url), and the key it sends (the site's RG_INSIGHTS_KEY; empty = inquiry_key).
        'insights_url' => env('RG_INSIGHTS_URL'),
        'insights_live_url' => env('RG_INSIGHTS_LIVE_URL', 'https://touristguide.ph'),
        'insights_key' => env('RG_INSIGHTS_KEY'),
        // Google Search Console data (App\Support\GoogleSearchConsole): a service account's JSON key
        // (the JSON itself, base64 of it, or a file path) and the property, e.g. sc-domain:touristguide.ph
        // (empty = the property of the site's host the service account can read).
        'gsc_credentials' => env('RG_GSC_CREDENTIALS'),
        'gsc_property' => env('RG_GSC_PROPERTY'),
    ],


    /*
     * The secret AniSystem presents when it stores a file here. Set the same
     * value in that app's ANISYSTEM_MEDIA_TOKEN; empty means the endpoint is
     * closed rather than open.
     */
    /*
     * The map the schedule manager draws on.
     *
     * The same Google project the farmer app uses — one product, one key —
     * but read from this app's own environment, so an admin does not lose the
     * map because the other app's environment changed.
     */
    'google_maps' => [
        'key' => env('GOOGLE_MAPS_KEY'),
    ],

    'anisystem_media' => [
        'token' => env('ANISYSTEM_MEDIA_TOKEN', ''),
    ],

    /*
     * Acumbamail (email marketing). The key is the account's auth token from
     * acumbamail.com/apidoc; empty means nobody is added to any list and the
     * Games settings page says so. Lists are chosen per use (config/games.php).
     *
     *   double_optin  1 = Acumbamail emails each new subscriber to confirm first
     *   per_run       most subscribers one sync adds, so a backlog drains in steps
     *   pause_ms      wait between two calls, to stay under the API's rate limit
     *   max_attempts  a subscriber the API keeps refusing is left alone after this
     */
    'acumbamail' => [
        'key' => env('ACUMBAMAIL_API_KEY'),
        'url' => rtrim((string) env('ACUMBAMAIL_API_URL', 'https://acumbamail.com/api/1'), '/'),
        'double_optin' => (int) env('ACUMBAMAIL_DOUBLE_OPTIN', 0),
        'per_run' => (int) env('ACUMBAMAIL_PER_RUN', 100),
        'pause_ms' => (int) env('ACUMBAMAIL_PAUSE_MS', 250),
        'max_attempts' => 5,
        'timeout' => 15,
    ],

    /*
     * Resend (https://resend.com), the email sending service: Email flows (TouristGuide.ph,
     * Salpakan Generals) send through it when no company mailbox is set. Read from here, not
     * with env() in the code, because production caches the config.
     */
    'resend' => [
        'key' => env('RESEND_KEY') ?: env('RESEND_API_KEY'),
    ],

];
