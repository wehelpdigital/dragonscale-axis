<?php

use App\Http\Controllers\Facebook\FbFriendsController;
use Illuminate\Support\Facades\Route;

/*
 * Facebook > Friend finder (2026-12-17). John Tugare's own profile befriends active,
 * high-follower people in the fields the companies are in, read from the Facebook groups
 * he has joined, in batches (2026-12-18): a batch is named, given its groups (picked by
 * company), who to look for and a goal, and run; one runs at a time. The "DS AXIS Facebook
 * Sharer" extension (1.8.0+) does the reading and the friend requests through
 * /api/studio-share/v1/* (FbFriends). Required from routes/web.php before the catch-all.
 * Single-segment URLs, the batch and filters after "?" (/fb-friends-batch?id=3).
 */
Route::get('/fb-friends', [FbFriendsController::class, 'index'])->name('fb-friends.index')->middleware('auth');
Route::get('/fb-friends-data', [FbFriendsController::class, 'data'])->name('fb-friends.data')->middleware('auth');
Route::post('/fb-friends-switch', [FbFriendsController::class, 'switch'])->name('fb-friends.switch')->middleware('auth');
Route::get('/fb-friends-batch', [FbFriendsController::class, 'batch'])->name('fb-friends.batch')->middleware('auth');
Route::get('/fb-friends-batch-data', [FbFriendsController::class, 'batchData'])->name('fb-friends.batch-data')->middleware('auth');
Route::post('/fb-friends-batch-save', [FbFriendsController::class, 'batchSave'])->name('fb-friends.batch-save')->middleware('auth');
Route::post('/fb-friends-batch-action', [FbFriendsController::class, 'batchAction'])->name('fb-friends.batch-action')->middleware('auth');
Route::get('/fb-friends-people', [FbFriendsController::class, 'people'])->name('fb-friends.people')->middleware('auth');
Route::get('/fb-friends-people-data', [FbFriendsController::class, 'peopleData'])->name('fb-friends.people-data')->middleware('auth');
Route::post('/fb-friends-people-action', [FbFriendsController::class, 'peopleAction'])->name('fb-friends.people-action')->middleware('auth');
Route::get('/fb-friends-reports', [FbFriendsController::class, 'reports'])->name('fb-friends.reports')->middleware('auth');
Route::get('/fb-friends-reports-data', [FbFriendsController::class, 'reportsData'])->name('fb-friends.reports-data')->middleware('auth');
Route::get('/fb-friends-settings', [FbFriendsController::class, 'settings'])->name('fb-friends.settings')->middleware('auth');
Route::post('/fb-friends-settings-save', [FbFriendsController::class, 'settingsSave'])->name('fb-friends.settings-save')->middleware('auth');
