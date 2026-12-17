<?php

use App\Http\Controllers\Studio\StudioMakeController;
use App\Http\Controllers\Studio\StudioPostsController;
use Illuminate\Support\Facades\Route;

/*
 * Studio (2026-12-07). The Post library: posts by company and pillar, each with a file per platform.
 * Required from routes/web.php before the catch-all. Single-segment URLs, ids after "?".
 */
Route::get('/studio-posts', [StudioPostsController::class, 'index'])->name('studio-posts.index')->middleware('auth');
Route::get('/studio-posts-data', [StudioPostsController::class, 'data'])->name('studio-posts.data')->middleware('auth');
Route::get('/studio-posts-item', [StudioPostsController::class, 'item'])->name('studio-posts.item')->middleware('auth');
Route::post('/studio-posts-save', [StudioPostsController::class, 'save'])->name('studio-posts.save')->middleware('auth');
Route::post('/studio-posts-create', [StudioPostsController::class, 'create'])->name('studio-posts.create')->middleware('auth');
Route::post('/studio-posts-action', [StudioPostsController::class, 'action'])->name('studio-posts.action')->middleware('auth');
Route::post('/studio-posts-starter', [StudioPostsController::class, 'starter'])->name('studio-posts.starter')->middleware('auth');
Route::post('/studio-posts-photos', [StudioPostsController::class, 'photos'])->name('studio-posts.photos')->middleware('auth');
Route::post('/studio-posts-pillar', [StudioPostsController::class, 'pillar'])->name('studio-posts.pillar')->middleware('auth');

/*
 * 2026-12-09: the AI post maker (a photo, a company, a brief -> designs and captions per platform -> a Post library post with a reel).
 * The AI calls are limited per minute (they cost money on the admin's own key).
 */
Route::get('/studio-make', [StudioMakeController::class, 'index'])->name('studio-make.index')->middleware('auth');
Route::post('/studio-make-ideas', [StudioMakeController::class, 'ideas'])->name('studio-make.ideas')->middleware(['auth', 'throttle:20,1']);
Route::post('/studio-make-captions', [StudioMakeController::class, 'captions'])->name('studio-make.captions')->middleware(['auth', 'throttle:60,1']);
Route::post('/studio-make-save', [StudioMakeController::class, 'save'])->name('studio-make.save')->middleware('auth');

/*
 * 2026-12-18: link posts (the Scheduler composer reads a link's preview card) and Studio > My writing: the AI
 * writer's library of the admin's own posts (tagged Custom in the Scheduler or the Post library, or pasted here).
 */
Route::post('/studio-scheduler-link', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'linkPreview'])->name('studio-scheduler.link')->middleware(['auth', 'throttle:60,1']);
Route::get('/studio-writing', [App\Http\Controllers\Studio\StudioWritingController::class, 'index'])->name('studio-writing.index')->middleware('auth');
Route::get('/studio-writing-data', [App\Http\Controllers\Studio\StudioWritingController::class, 'data'])->name('studio-writing.data')->middleware('auth');
Route::post('/studio-writing-save', [App\Http\Controllers\Studio\StudioWritingController::class, 'save'])->name('studio-writing.save')->middleware('auth');
Route::post('/studio-writing-action', [App\Http\Controllers\Studio\StudioWritingController::class, 'action'])->name('studio-writing.action')->middleware(['auth', 'throttle:30,1']);
/*
 * 2026-12-18: Studio > Drafts: the posts kept with the composer's "Save to drafts", finished or not,
 * to open again in the Scheduler (/studio-scheduler?draft=) or delete.
 */
Route::get('/studio-drafts', [App\Http\Controllers\Studio\StudioDraftsController::class, 'page'])->name('studio-drafts.index')->middleware('auth');
Route::get('/studio-drafts-data', [App\Http\Controllers\Studio\StudioDraftsController::class, 'list'])->name('studio-drafts.data')->middleware('auth');
Route::post('/studio-drafts-action', [App\Http\Controllers\Studio\StudioDraftsController::class, 'remove'])->name('studio-drafts.action')->middleware('auth');
