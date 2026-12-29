<?php

use App\Http\Controllers\Facebook\FbCommentsController;
use Illuminate\Support\Facades\Route;

/*
 * Facebook > Comments manager and Invite people (2026-12-29). The comments on John Tugare's posts
 * read from Facebook's professional dashboard by the "DS AXIS Facebook Sharer" extension (1.19.0),
 * a Taglish reply written by the AI in his own way of answering for each, approved (or edited)
 * here and written under the comment by the extension at the day's pace; and the professional
 * dashboard's Invite people page worked through a few people at a time. The extension's side is
 * App\Services\FbComments\FbComments (through /api/studio-share/v1/*), the AI's FbcAi and FbcPace
 * (fb:comments, every minute). Required from routes/web.php before the catch-all. Single-part
 * addresses, ids after "?" (/fb-comments?id=3).
 */
Route::middleware('auth')->group(function () {
    $c = FbCommentsController::class;
    Route::get('/fb-comments', [$c, 'index'])->name('fb-comments.index');
    Route::get('/fb-comments-data', [$c, 'data'])->name('fb-comments.data');
    Route::post('/fb-comments-action', [$c, 'action'])->middleware('throttle:120,1')->name('fb-comments.action');
    Route::get('/fb-invites', [$c, 'invites'])->name('fb-comments.invites');
    Route::get('/fb-invites-data', [$c, 'invitesData'])->name('fb-comments.invites-data');
    Route::get('/fb-comments-settings', [$c, 'settings'])->name('fb-comments.settings');
    Route::post('/fb-comments-settings-save', [$c, 'settingsSave'])->name('fb-comments.settings-save');
});
