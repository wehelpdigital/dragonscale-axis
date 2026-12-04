<?php

use App\Http\Controllers\Studio\StudioFlowsController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-04). The per-company animated flows (scheduler → Page → profile → groups → clicks → analysis).
 * Required from routes/web.php before the catch-all. Single-segment URLs, ids after "?".
 */
Route::get('/studio-flows', [StudioFlowsController::class, 'index'])->name('studio-flows.index')->middleware('auth');
Route::get('/studio-flows-data', [StudioFlowsController::class, 'data'])->name('studio-flows.data')->middleware('auth');
