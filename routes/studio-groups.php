<?php

use App\Http\Controllers\Studio\StudioGroupsController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-04). Facebook Groups: the groups page, its data and actions.
 * Required from routes/web.php before the catch-all. Single-segment URLs, ids after "?".
 * The extension's side is /api/studio-share/v1/* (StudioShareAgentController).
 */
Route::get('/studio-groups', [StudioGroupsController::class, 'index'])->name('studio-groups.index')->middleware('auth');
Route::get('/studio-groups-data', [StudioGroupsController::class, 'data'])->name('studio-groups.data')->middleware('auth');
Route::post('/studio-groups-save', [StudioGroupsController::class, 'save'])->name('studio-groups.save')->middleware('auth');
Route::post('/studio-groups-action', [StudioGroupsController::class, 'action'])->name('studio-groups.action')->middleware('auth');
Route::post('/studio-groups-settings', [StudioGroupsController::class, 'settingsSave'])->name('studio-groups.settings')->middleware('auth');
Route::post('/studio-groups-share', [StudioGroupsController::class, 'share'])->name('studio-groups.share')->middleware('auth');
