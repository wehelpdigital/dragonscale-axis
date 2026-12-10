<?php

use App\Http\Controllers\Studio\StudioMediaLibraryController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-10). Media library: every file with where it is used, to clear out what nothing
 * needs any more (one or many), with Recently deleted for 30 days.
 * Required from routes/web.php before the catch-all. Single-segment URLs, filters after "?".
 */
Route::get('/studio-media-library', [StudioMediaLibraryController::class, 'index'])->name('studio-media-library.index')->middleware('auth');
Route::get('/studio-media-library-data', [StudioMediaLibraryController::class, 'data'])->name('studio-media-library.data')->middleware('auth');
Route::post('/studio-media-library-action', [StudioMediaLibraryController::class, 'action'])->name('studio-media-library.action')->middleware(['auth', 'throttle:60,1']);
