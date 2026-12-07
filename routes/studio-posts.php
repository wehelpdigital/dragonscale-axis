<?php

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
