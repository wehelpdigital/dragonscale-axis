<?php

use App\Http\Controllers\Studio\StudioSwipesController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-16). Swipe file: posts saved from social sites with the "DS AXIS
 * Swipe File" Chrome extension (a Save button on each post), by category. The
 * extension's side is /api/studio-swipe/v1/* (StudioSwipeAgentController).
 * Required from routes/web.php before the catch-all. Single-segment URLs, filters after "?".
 */
Route::get('/studio-swipes', [StudioSwipesController::class, 'index'])->name('studio-swipes.index')->middleware('auth');
Route::get('/studio-swipes-data', [StudioSwipesController::class, 'data'])->name('studio-swipes.data')->middleware('auth');
Route::post('/studio-swipes-save', [StudioSwipesController::class, 'save'])->name('studio-swipes.save')->middleware('auth');
Route::post('/studio-swipes-action', [StudioSwipesController::class, 'action'])->name('studio-swipes.action')->middleware('auth');
Route::post('/studio-swipes-category', [StudioSwipesController::class, 'category'])->name('studio-swipes.category')->middleware('auth');
Route::post('/studio-swipes-token', [StudioSwipesController::class, 'token'])->name('studio-swipes.token')->middleware('auth');
Route::get('/studio-swipes-status', [StudioSwipesController::class, 'status'])->name('studio-swipes.status')->middleware('auth');
Route::get('/studio-swipes-download', [StudioSwipesController::class, 'download'])->name('studio-swipes.download')->middleware('auth');
