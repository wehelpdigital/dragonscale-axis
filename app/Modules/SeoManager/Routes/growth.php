<?php

use App\Modules\SeoManager\Http\Controllers\GrowthController;
use Illuminate\Support\Facades\Route;

/*
| SEO Manager > Content growth. Loaded by SeoManagerServiceProvider inside the 'web' group. One-part
| addresses, ids in the query on GET and in the body on POST.
*/

Route::middleware('auth')->group(function () {
    Route::get('/seo-growth', [GrowthController::class, 'index'])->name('seo.growth');
    Route::get('/seo-growth-data', [GrowthController::class, 'data'])->name('seo.growth.data');
    Route::get('/seo-growth-content', [GrowthController::class, 'content'])->name('seo.growth.content');
    Route::post('/seo-growth-now', [GrowthController::class, 'now'])->name('seo.growth.now');
    Route::post('/seo-growth-settings', [GrowthController::class, 'settings'])->name('seo.growth.settings');
    Route::post('/seo-growth-publish', [GrowthController::class, 'publish'])->name('seo.growth.publish');
    Route::post('/seo-growth-undo', [GrowthController::class, 'undo'])->name('seo.growth.undo');
    Route::post('/seo-growth-skip', [GrowthController::class, 'skip'])->name('seo.growth.skip');
    Route::post('/seo-growth-rewrite', [GrowthController::class, 'rewrite'])->name('seo.growth.rewrite');
    Route::post('/seo-growth-write', [GrowthController::class, 'write'])->name('seo.growth.write');
    Route::post('/seo-growth-plan', [GrowthController::class, 'plan'])->name('seo.growth.plan');
});
