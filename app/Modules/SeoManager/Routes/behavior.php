<?php

use App\Modules\SeoManager\Http\Controllers\BehaviorController;
use Illuminate\Support\Facades\Route;

/*
| SEO Manager > Visitor behavior (2026-12-23, moved here from TouristGuidePh > Visitor Behavior):
| how people use each website, for every site of the admin. Loaded by SeoManagerServiceProvider
| inside the 'web' group. One-part addresses only, what changes in the query
| (/seo-behavior-page?siteId=3&path=/x), never nested, never a slash at the end. Every page takes
| ?siteId= (one of the admin's own sites; default: TouristGuide.ph, else the first one).
*/

Route::middleware('auth')->group(function () {
    Route::get('/seo-behavior', [BehaviorController::class, 'overview'])->name('seo.behavior');
    Route::get('/seo-behavior-pages', [BehaviorController::class, 'pages'])->name('seo.behavior.pages');
    Route::get('/seo-behavior-page', [BehaviorController::class, 'page'])->name('seo.behavior.page');
    Route::get('/seo-behavior-heatmap', [BehaviorController::class, 'heatmap'])->name('seo.behavior.heatmap');
    Route::get('/seo-behavior-heatmap-data', [BehaviorController::class, 'heatmapData'])->name('seo.behavior.heatmap-data');
    Route::get('/seo-behavior-journeys', [BehaviorController::class, 'journeys'])->name('seo.behavior.journeys');
    Route::get('/seo-behavior-visits', [BehaviorController::class, 'visits'])->name('seo.behavior.visits');
    Route::get('/seo-behavior-visit', [BehaviorController::class, 'visit'])->name('seo.behavior.visit');
    Route::get('/seo-behavior-actions', [BehaviorController::class, 'actions'])->name('seo.behavior.actions');
    Route::get('/seo-behavior-live', [BehaviorController::class, 'live'])->name('seo.behavior.live');
    Route::get('/seo-behavior-live-data', [BehaviorController::class, 'liveData'])->name('seo.behavior.live-data');
    Route::get('/seo-behavior-search', [BehaviorController::class, 'search'])->name('seo.behavior.search');
    Route::get('/seo-behavior-setup', [BehaviorController::class, 'setup'])->name('seo.behavior.setup');
    Route::post('/seo-behavior-source', [BehaviorController::class, 'source'])->name('seo.behavior.source');
});
