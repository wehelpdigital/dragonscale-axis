<?php

/*
 * Meet module (2026-12-02): video meetings by link, mesh WebRTC in the
 * browser, signaling by HTTP polling (/api/meet/v1), recorded in the host's
 * browser. The TURN server and transcription choices are saved on the
 * Meetings page (StudioSetting keys meet.*); these are the fixed parts.
 */
return [

    // Always offered to the browsers (free, no account). A TURN server for strict
    // firewalls is added from Meet > Meetings > Settings (Cloudflare or your own).
    'stun' => [
        'stun:stun.cloudflare.com:3478',
        'stun:stun.l.google.com:19302',
    ],

    // Cloudflare Realtime TURN (checked 2026-12-02, developers.cloudflare.com/realtime/turn/generate-credentials/):
    // POST {url} with "Authorization: Bearer <API token>" and {"ttl": seconds} answers 201 {"iceServers": [...]}.
    'cloudflare' => [
        'url' => 'https://rtc.live.cloudflare.com/v1/turn/keys/%s/credentials/generate-ice-servers',
        'ttl' => 86400,          // how long the credentials work (seconds)
        'cache' => 6 * 3600,     // reused this long, so most joins never call Cloudflare
    ],

    // How long a signed-in admin's room-page ticket lets them in as host/co-host.
    'ticket_hours' => 12,

    // Nobody seen in this many seconds: the next person in starts a new stage clock.
    'epoch_after' => 60,

    // The background blur / replacement model (MediaPipe selfie segmenter) the room page loads.
    'segmenter' => [
        'wasm' => env('MEET_SEGMENTER_WASM', 'https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@0.10.14/wasm'),
        'model' => env('MEET_SEGMENTER_MODEL', 'https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/latest/selfie_segmenter.tflite'),
    ],

    // Languages the live captions can use (the browser's speech recognition).
    'caption_langs' => [
        'en-US' => 'English (US)',
        'en-PH' => 'English (Philippines)',
        'fil-PH' => 'Filipino',
    ],
];
