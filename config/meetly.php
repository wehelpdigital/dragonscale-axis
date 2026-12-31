<?php

/*
 * Meetly (wehelpdigital/meetly): the video-meeting SaaS whose clients, plans,
 * payments and support desk are managed in the Meetly module of DS AXIS.
 *
 * Meetly calls this app at /api/meetly/v1 (App\Http\Middleware\MeetlyApiToken);
 * this app calls Meetly at {app_url}/api/axis/v1 (App\Services\Meetly\MeetlyCallbacks,
 * MeetlyApp). Both directions sign with the one shared secret below (Meetly's
 * MOTHER_API_TOKEN). Secrets live only in the environment; nothing here is
 * ever shown on a page.
 *
 * The plans, the webinar time and the storage packs below are the defaults;
 * Meetly > Settings saves overrides in meetly_settings, and GET /site always
 * answers the merged values.
 *
 * On sale since 22 Dec 2026: Free (1-on-1), Starter (meetings of up to 10
 * people), webinar time (the "hours" item: an audience of up to 200 watching
 * inside Meetly) and extra storage. Pro and Business are retired (active false:
 * never shown or sold; the keys stay so old clients still read), and so are
 * credits (paid checkouts made before are still applied by Meetly).
 */
return [

    // The Meetly app: signed events and the admin's live reads. A bare host gets https://.
    'app_url' => (static function (): string {
        $url = rtrim(trim((string) env('MEETLY_APP_URL', '')), '/');

        return $url === '' || preg_match('#^https?://#i', $url) ? $url : 'https://'.$url;
    })(),

    // The shared secret (Meetly's MOTHER_API_TOKEN). Empty: the API answers 503 and nothing is sent to Meetly.
    'api_token' => env('MEETLY_API_TOKEN'),

    // Seconds a signed request stays valid either way (X-Meetly-Timestamp).
    'signature_window' => 300,

    'currency' => 'PHP',

    // Buyers outside the Philippines pay in US dollars (2026-12-30), with PayPal only: the priceUsd / yearlyPriceUsd
    // below (0 = not sold in dollars). Each payment also keeps its worth in pesos (amountPhp) at the day's rate
    // (AI settings' USD rate), or this one when that can't be read.
    'usd_php_rate' => 58.0,

    // Plans no longer sold (an audience of more than 10 people uses webinar time). Always off, whatever Settings
    // say; hidden from Settings and the client page; clients who still hold one keep it until it ends.
    'retired_plans' => ['pro', 'business'],

    // Plan defaults (Meetly's config/plans.php). Prices in pesos (priceUsd / yearlyPriceUsd: in US dollars); storage in MB.
    //   maxMeetingMinutes  the longest one meeting may run; 1440 (a whole day) is shown as "no time limit"
    //   monthlyMinutes     minutes of meeting a month while two or more people are in; 0 = no limit
    'plans' => [
        'free' => [
            'name' => 'Free', 'price' => 0, 'yearlyPrice' => 0, 'priceUsd' => 0, 'yearlyPriceUsd' => 0, 'maxParticipants' => 2, 'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 600, 'storageMb' => 500, 'transcriptionMinutes' => 30, 'aiClips' => false, 'watermark' => true, 'active' => true,
        ],
        'starter' => [
            'name' => 'Starter', 'price' => 199, 'yearlyPrice' => 1990, 'priceUsd' => 6.99, 'yearlyPriceUsd' => 69.99, 'maxParticipants' => 10, 'maxMeetingMinutes' => 1440,
            'monthlyMinutes' => 0, 'storageMb' => 1024, 'transcriptionMinutes' => 120, 'aiClips' => true, 'watermark' => false, 'active' => true,
        ],
        // Retired.
        'pro' => [
            'name' => 'Pro', 'price' => 899, 'yearlyPrice' => 8990, 'priceUsd' => 0, 'yearlyPriceUsd' => 0, 'maxParticipants' => 50, 'maxMeetingMinutes' => 480,
            'monthlyMinutes' => 0, 'storageMb' => 51200, 'transcriptionMinutes' => 600, 'aiClips' => true, 'watermark' => false, 'active' => false,
        ],
        // Retired.
        'business' => [
            'name' => 'Business', 'price' => 2499, 'yearlyPrice' => 24990, 'priceUsd' => 0, 'yearlyPriceUsd' => 0, 'maxParticipants' => 100, 'maxMeetingMinutes' => 720,
            'monthlyMinutes' => 0, 'storageMb' => 204800, 'transcriptionMinutes' => 1500, 'aiClips' => true, 'watermark' => false, 'active' => false,
        ],
    ],

    // Webinar time (the "hours" item; Meetly's config/plans.php, same numbers): while an audience watches a webinar inside
    // Meetly, its length comes off the buyer's balance, whatever the number of viewers. Anyone may buy it, on Free too.
    'hour_pack' => [
        'enabled' => true,
        'hours' => 2,
        'price' => 150,
        'priceUsd' => 4.99,
        'validDays' => 365,
        'maxPacks' => 50,
    ],

    // AI credits (the "ai" item, 2026-12-30): what Meetly's AI features use (AI clips: 1 credit for each minute of video
    // the AI reads; captions: 1 credit for every 5 clips) once a paid plan's monthly AI credits are used. Paid plans only;
    // what is left over stays until it expires. About PHP 1 a credit: Claude reading a minute of video costs about PHP 0.65.
    'ai_pack' => [
        'enabled' => true,
        'credits' => 100,
        'price' => 99,
        'priceUsd' => 1.99,
        'validDays' => 365,
        'maxPacks' => 20,
    ],

    // Team accounts (the "team" item, 2026-12-31): an upgrade that lets the account's owner add people who work in the
    // account (meetings, webinars, bookings... as the owner allows each one), bought for 1 or 12 months. Members use
    // the owner's plan; seats is how many members one account may have.
    'team_pack' => [
        'enabled' => true,
        'price' => 349,
        'priceUsd' => 6,
        'seats' => 10,
    ],

    // Extra storage for Meetly's library (the "storage" item), each pack for validDays days. Priced about 10%
    // over what the storage costs Meetly (about $0.02 per GB a month, PHP 1.17, so PHP 1.29 per GB).
    // gcashOnly: PayPal's fee (about PHP 17 a payment) is more than these packs cost, so they are paid with GCash only
    // (and never sold in US dollars). priceUsd: scaled like Starter (PHP 199 → US$6.99), rounded to .49 / .99.
    'storage_packs' => [
        'validDays' => 30,
        'packs' => [
            '5gb' => ['label' => '5 GB', 'mb' => 5120, 'price' => 7, 'priceUsd' => 0, 'gcashOnly' => true],
            '20gb' => ['label' => '20 GB', 'mb' => 20480, 'price' => 26, 'priceUsd' => 0, 'gcashOnly' => true],
            '50gb' => ['label' => '50 GB', 'mb' => 51200, 'price' => 65, 'priceUsd' => 2.49],
            '100gb' => ['label' => '100 GB', 'mb' => 102400, 'price' => 129, 'priceUsd' => 4.49],
            '250gb' => ['label' => '250 GB', 'mb' => 256000, 'price' => 322, 'priceUsd' => 10.99],
        ],
    ],

    // A pending checkout nobody paid is marked expired after this many hours.
    'pending_expiry_hours' => 72,

    // Failed event deliveries to Meetly are tried again after these many minutes (1 min, 5 min, 30 min, 2 h, 12 h).
    'callback_retry_minutes' => [1, 5, 30, 120, 720],

    // Seconds: events to Meetly, and the admin's live reads (health, a client's usage).
    'callback_timeout' => 8,
    'app_timeout' => 8,

    // GCash receipts: at most 8 MB, JPG / PNG / WebP.
    'proof_max_kb' => 8192,

    // How paid payments are logged into /ecom-orders: the store (a permanent match key, never rename) and order numbers MLY-000123.
    'store_name' => env('MEETLY_STORE_NAME', 'Meetly'),
    'order_prefix' => 'MLY',

    // Resend, for the e-mails before a client's plan ends (Meetly > Settings > Reminder e-mails). The sender is set there.
    'resend' => [
        'key' => env('MEETLY_RESEND_KEY') ?: env('RESEND_KEY') ?: env('RESEND_API_KEY'),
    ],

    // PayPal: the company account. Leave these empty to use the account saved in Games > Website > Payments.
    // The _SANDBOX pair is a PayPal Sandbox app's, used while LemonJuice > Settings has "Test with
    // PayPal's Sandbox" on (fake money; 2026-12-29).
    'paypal' => [
        'client_id' => env('MEETLY_PAYPAL_CLIENT_ID'),
        'secret' => env('MEETLY_PAYPAL_SECRET'),
        'mode' => env('MEETLY_PAYPAL_MODE'),
        'sandbox_client_id' => env('MEETLY_PAYPAL_CLIENT_ID_SANDBOX'),
        'sandbox_secret' => env('MEETLY_PAYPAL_SECRET_SANDBOX'),
    ],

    'support_categories' => [
        'billing' => 'Billing',
        'technical' => 'Technical',
        'account' => 'Account',
        'sales' => 'Sales',
        'other' => 'Other',
    ],

    'module_version' => '1.0.0',
];
