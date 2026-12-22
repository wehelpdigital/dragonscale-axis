<?php

use App\Modules\SeoManager\Http\Controllers\Api\DesktopController;
use App\Modules\SeoManager\Http\Controllers\Api\ExtensionController;
use App\Modules\SeoManager\Http\Middleware\SeoAppToken;
use App\Modules\SeoManager\Http\Middleware\SeoExtensionToken;
use Illuminate\Support\Facades\Route;

/*
| The "DS AXIS SEO Helper" Chrome extension (2026-12-18): it sends what the Ubersuggest web
| app loads (keyword ideas, competitors, backlinks...) while the admin looks around there.
| /next and /done are only for its first version.
| Loaded by SeoManagerServiceProvider under /api with the 'api' group.
| Authorization: Bearer seo_... (SEO Manager > Settings). Its own counter.
*/
Route::middleware([SeoExtensionToken::class, 'throttle:120,1,seo-ext'])
    ->withoutMiddleware('throttle:api')
    ->prefix('seo-ext/v1')->name('seo-ext-api.')->group(function () {
        Route::get('/ping', [ExtensionController::class, 'ping'])->name('ping');
        Route::post('/capture', [ExtensionController::class, 'capture'])->name('capture');
        Route::get('/next', [ExtensionController::class, 'next'])->name('next');
        Route::post('/done', [ExtensionController::class, 'done'])->name('done');
    });

/*
| The "DS AXIS Desktop" app (2026-12-21): fixes the batches switched "ready to be fixed" with the
| local Claude and the sites' own git folders (Services\Desktop\DesktopApp).
| Authorization: Bearer seoapp_... (in the connection code from SEO Manager > Settings).
*/
Route::middleware([SeoAppToken::class, 'throttle:240,1,seo-app'])
    ->withoutMiddleware('throttle:api')
    ->prefix('seo-app/v1')->name('seo-app-api.')->group(function () {
        Route::post('/hello', [DesktopController::class, 'hello'])->name('hello');
        Route::post('/start', [DesktopController::class, 'start'])->name('start');
        Route::post('/beat', [DesktopController::class, 'beat'])->name('beat');
        Route::post('/approve', [DesktopController::class, 'approve'])->name('approve');
        Route::post('/pages', [DesktopController::class, 'pages'])->name('pages');
        Route::post('/page', [DesktopController::class, 'page'])->name('page');
        Route::post('/result', [DesktopController::class, 'result'])->name('result');
        Route::post('/pushed', [DesktopController::class, 'pushed'])->name('pushed');
        Route::post('/finish', [DesktopController::class, 'finish'])->name('finish');
    });

/*
| Visitor behaviour (2026-12-23): public/seo-app/dsbh.js on our websites (every SEO Manager site
| but TouristGuide.ph, which records its own) posts each page view here. ?k = the site's public
| key (seo_sites.bhKey). No token, no session, no cookies; always 204. Its own counter, generous
| for many phones behind one mobile network address. CORS: Http\Middleware\BehaviorCors.
*/
Route::middleware('throttle:1200,1,seo-bh')
    ->withoutMiddleware('throttle:api')
    ->prefix('seo-bh/v1')->name('seo-bh-api.')->group(function () {
        Route::post('/c', [\App\Modules\SeoManager\Http\Controllers\Api\BehaviorCollectController::class, 'collect'])->name('collect');
        Route::options('/c', [\App\Modules\SeoManager\Http\Controllers\Api\BehaviorCollectController::class, 'options'])->name('options');
    });
