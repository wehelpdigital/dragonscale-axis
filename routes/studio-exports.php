<?php

use App\Http\Controllers\Studio\StudioExportsController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-10). Exports: every video and photo the Studio finished (the video editor,
 * the Post designer, reels, the Post library), each to download or schedule on its own.
 * Required from routes/web.php before the catch-all. Single-segment URLs, filters after "?".
 */
Route::get('/studio-exports', [StudioExportsController::class, 'index'])->name('studio-exports.index')->middleware('auth');
Route::get('/studio-exports-data', [StudioExportsController::class, 'data'])->name('studio-exports.data')->middleware('auth');
