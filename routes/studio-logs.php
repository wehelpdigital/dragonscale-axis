<?php

use App\Http\Controllers\Studio\StudioLogsController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-08). Logs: one history of every post on every platform, every share to the
 * admin's profile and every share into a Facebook group, each opening to show where it is posted.
 * Required from routes/web.php before the catch-all. Single-segment URLs, filters after "?".
 */
Route::get('/studio-logs', [StudioLogsController::class, 'index'])->name('studio-logs.index')->middleware('auth');
Route::get('/studio-logs-data', [StudioLogsController::class, 'data'])->name('studio-logs.data')->middleware('auth');
