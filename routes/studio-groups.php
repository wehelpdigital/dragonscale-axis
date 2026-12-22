<?php

use App\Http\Controllers\Studio\StudioGroupCampaignController;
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
// 2026-12-08: finding and joining groups (search words per company, the joining settings)
Route::post('/studio-groups-terms', [StudioGroupsController::class, 'terms'])->name('studio-groups.terms')->middleware('auth');
Route::post('/studio-groups-join-settings', [StudioGroupsController::class, 'joinSettingsSave'])->name('studio-groups.join-settings')->middleware('auth');
// 2026-12-16: group campaigns: one company's Page posts shared more often into a few chosen groups (StudioGroupCampaigns)
Route::get('/studio-group-campaign', [StudioGroupCampaignController::class, 'index'])->name('studio-group-campaign.index')->middleware('auth');
Route::get('/studio-group-campaign-data', [StudioGroupCampaignController::class, 'data'])->name('studio-group-campaign.data')->middleware('auth');
Route::get('/studio-group-campaign-options', [StudioGroupCampaignController::class, 'options'])->name('studio-group-campaign.options')->middleware('auth');
Route::post('/studio-group-campaign-save', [StudioGroupCampaignController::class, 'save'])->name('studio-group-campaign.save')->middleware('auth');
Route::post('/studio-group-campaign-action', [StudioGroupCampaignController::class, 'action'])->name('studio-group-campaign.action')->middleware('auth');
// 2026-12-23: what is behind a number (the comments, who reacted, each share's numbers)
Route::get('/studio-group-campaign-details', [StudioGroupCampaignController::class, 'details'])->name('studio-group-campaign.details')->middleware('auth');
