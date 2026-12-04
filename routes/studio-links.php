<?php

use App\Http\Controllers\Studio\StudioLinkController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-04). Tracked short links: /go?c={code} (public) and the link settings/analytics.
 * Required from routes/web.php before the catch-all. Single-segment URLs, ids after "?".
 */

// No login, no session, no cookies: a person (or a link preview) on the way to the link's address.
// The session-reading parts of the web group are left out (the CSRF middleware alone would need a
// session for its XSRF cookie), so a click costs no session row and sets no cookie.
Route::get('/go', [StudioLinkController::class, 'go'])->name('studio-link.go')->withoutMiddleware([
    App\Http\Middleware\EncryptCookies::class,
    Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    Illuminate\Session\Middleware\StartSession::class,
    Illuminate\View\Middleware\ShareErrorsFromSession::class,
    App\Http\Middleware\VerifyCsrfToken::class,
    App\Http\Middleware\Localization::class,
    App\Http\Middleware\SingleSession::class,
    App\Http\Middleware\TouchScheduleSync::class,
])->middleware('throttle:120,1'); // a person never clicks 120 times a minute; this keeps a flood out of the clicks table

// Studio > Settings > Links, and Studio > Results > Link clicks
Route::post('/studio-links-settings', [StudioLinkController::class, 'settings'])->name('studio-links.settings')->middleware('auth');
Route::get('/studio-links-data', [StudioLinkController::class, 'data'])->name('studio-links.data')->middleware('auth');
