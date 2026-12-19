<?php

use App\Modules\SeoManager\Http\Controllers\Api\ExtensionController;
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
