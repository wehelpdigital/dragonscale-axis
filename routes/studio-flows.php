<?php

use App\Http\Controllers\Studio\StudioFlowsController;
use App\Http\Controllers\Studio\StudioFlowsReportController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-04). The per-company animated flows (scheduler → Page → profile → groups → clicks → analysis).
 * Required from routes/web.php before the catch-all. Single-segment URLs, ids after "?".
 */
Route::get('/studio-flows', [StudioFlowsController::class, 'index'])->name('studio-flows.index')->middleware('auth');
Route::get('/studio-flows-data', [StudioFlowsController::class, 'data'])->name('studio-flows.data')->middleware('auth');
// 2026-12-15: the Reports tab's numbers (?days=7|30|90|0&brand=&platform=), one JSON answer for every chart
Route::get('/studio-flows-report', [StudioFlowsReportController::class, 'data'])->name('studio-flows.report')->middleware('auth');
