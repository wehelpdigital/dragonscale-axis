<?php

use App\Http\Controllers\Meet\MeetController;
use App\Http\Controllers\Meet\MeetPublicController;
use App\Http\Controllers\Meet\MeetRecordController;
use App\Http\Controllers\Meet\MeetRecordingController;
use App\Http\Controllers\Meet\MeetRoomController;
use Illuminate\Support\Facades\Route;

/*
 * Meet module (2026-12-02): video meetings by link, recorded in the host's
 * browser, transcribed and cut into reels. Required from routes/web.php
 * before the catch-all. Single-segment URLs, ids after "?". The meeting's
 * live calls (join, poll, signal, chat...) are /api/meet/v1 in routes/api.php.
 * Assets live in public/meet-app/ (never public/meet/: a folder named like
 * a route makes the web server answer the route itself).
 */

// No login: the meeting page itself, and the public episode pages.
Route::get('/meet-join', [MeetRoomController::class, 'show'])->name('meet.join');
Route::get('/talk-episode', [MeetPublicController::class, 'episode'])->name('meet-public.episode');
Route::get('/talk-series', [MeetPublicController::class, 'series'])->name('meet-public.series');
Route::get('/talk-media', [MeetPublicController::class, 'media'])->name('meet-public.media');

// Admin
Route::redirect('/meet', '/meet-rooms'); // 302
Route::get('/meet-rooms', [MeetController::class, 'index'])->name('meet.index')->middleware('auth');
Route::get('/meet-rooms-data', [MeetController::class, 'data'])->name('meet.data')->middleware('auth');
Route::post('/meet-room-save', [MeetController::class, 'save'])->name('meet-room.save')->middleware('auth');
Route::post('/meet-room-action', [MeetController::class, 'action'])->name('meet-room.action')->middleware('auth');
Route::post('/meet-settings-save', [MeetController::class, 'settings'])->name('meet-settings.save')->middleware('auth');
Route::get('/meet-media-link', [MeetController::class, 'mediaLink'])->name('meet-media.link')->middleware('auth');

// Recording (the host's browser records, then saves into the Studio library)
Route::post('/meet-rec-begin', [MeetRecordController::class, 'begin'])->name('meet-rec.begin')->middleware('auth');
Route::post('/meet-rec-update', [MeetRecordController::class, 'update'])->name('meet-rec.update')->middleware('auth');
Route::post('/meet-rec-attach', [MeetRecordController::class, 'attach'])->name('meet-rec.attach')->middleware('auth');

// Recordings, transcripts, AI clips and notes
Route::get('/meet-recordings', [MeetRecordingController::class, 'index'])->name('meet-recordings.index')->middleware('auth');
Route::get('/meet-recordings-data', [MeetRecordingController::class, 'list'])->name('meet-recordings.data')->middleware('auth');
Route::get('/meet-recording', [MeetRecordingController::class, 'show'])->name('meet-recording.show')->middleware('auth');
Route::get('/meet-recording-data', [MeetRecordingController::class, 'data'])->name('meet-recording.data')->middleware('auth');
Route::post('/meet-recording-action', [MeetRecordingController::class, 'action'])->name('meet-recording.action')->middleware('auth');
Route::post('/meet-clip-save', [MeetRecordingController::class, 'clipSave'])->name('meet-clip.save')->middleware('auth');
Route::post('/meet-clip-action', [MeetRecordingController::class, 'clipAction'])->name('meet-clip.action')->middleware('auth');

// "Edit a copy" (2026-12-05): cut, mute and blur a copy of a recording in the browser; the draft autosaves here
Route::get('/meet-recording-edit', [MeetRecordingController::class, 'editor'])->name('meet-recording-edit.index')->middleware('auth');
Route::post('/meet-recording-edit-save', [MeetRecordingController::class, 'editSave'])->name('meet-recording-edit.save')->middleware('auth');
