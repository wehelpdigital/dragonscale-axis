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
 * The plans and the hour pack below are the defaults; Meetly > Settings saves
 * overrides in meetly_settings, and GET /site always answers the merged values.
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

    // Plan defaults (Meetly's config/plans.php). Prices in pesos; storage in MB; minutes are attendee-minutes.
    'plans' => [
        'free' => [
            'name' => 'Free', 'price' => 0, 'yearlyPrice' => 0, 'maxParticipants' => 3, 'maxMeetingMinutes' => 45,
            'largeRoomMinutes' => 0, 'storageMb' => 1024, 'transcriptionMinutes' => 30, 'aiClips' => false, 'watermark' => true, 'active' => true,
        ],
        'starter' => [
            'name' => 'Starter', 'price' => 200, 'yearlyPrice' => 2000, 'maxParticipants' => 10, 'maxMeetingMinutes' => 240,
            'largeRoomMinutes' => 0, 'storageMb' => 10240, 'transcriptionMinutes' => 120, 'aiClips' => true, 'watermark' => false, 'active' => true,
        ],
        'pro' => [
            'name' => 'Pro', 'price' => 899, 'yearlyPrice' => 8990, 'maxParticipants' => 50, 'maxMeetingMinutes' => 480,
            'largeRoomMinutes' => 6000, 'storageMb' => 51200, 'transcriptionMinutes' => 600, 'aiClips' => true, 'watermark' => false, 'active' => true,
        ],
        'business' => [
            'name' => 'Business', 'price' => 2499, 'yearlyPrice' => 24990, 'maxParticipants' => 100, 'maxMeetingMinutes' => 720,
            'largeRoomMinutes' => 18000, 'storageMb' => 204800, 'transcriptionMinutes' => 1500, 'aiClips' => true, 'watermark' => false, 'active' => true,
        ],
    ],

    // The large-room hour pack add-on: +50 attendee-hours for ₱399, valid 90 days, for these plans only.
    'hour_pack' => [
        'hours' => 50,
        'price' => 399,
        'validDays' => 90,
        'maxPacks' => 10,
        'plans' => ['pro', 'business'],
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

    // PayPal: the company account. Leave these empty to use the account saved in Games > Website > Payments.
    'paypal' => [
        'client_id' => env('MEETLY_PAYPAL_CLIENT_ID'),
        'secret' => env('MEETLY_PAYPAL_SECRET'),
        'mode' => env('MEETLY_PAYPAL_MODE'),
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
