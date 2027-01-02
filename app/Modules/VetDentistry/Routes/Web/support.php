<?php

use App\Modules\VetDentistry\Http\Controllers\Support\SupportAccessController;
use App\Modules\VetDentistry\Http\Controllers\Support\SupportKeapController;
use App\Modules\VetDentistry\Http\Controllers\Support\SupportPromptsController;
use App\Modules\VetDentistry\Http\Controllers\Support\SupportSettingsController;
use App\Modules\VetDentistry\Http\Controllers\Support\SupportTemplatesController;
use App\Modules\VetDentistry\Http\Controllers\Support\SupportTicketsController;
use Illuminate\Support\Facades\Route;

/*
 * Veterinary Dentistry > Email support (2027-01-02): tickets from the support mailbox, the AI's
 * drafts and proposed changes (nothing goes out or changes until a person approves), templates,
 * teach the AI, the Keap explorer, the course access checker, settings. One-part addresses, ids in the query.
 */
Route::middleware('auth')->group(function () {
    // tickets
    Route::get('/vd-support', [SupportTicketsController::class, 'index'])->name('vd-support.index');
    Route::get('/vd-support-data', [SupportTicketsController::class, 'data'])->name('vd-support.data');
    Route::get('/vd-support-waiting', [SupportTicketsController::class, 'waiting'])->name('vd-support.waiting')->middleware('throttle:120,1,vd-support-waiting');
    Route::post('/vd-support-new', [SupportTicketsController::class, 'create'])->name('vd-support.new')->middleware('throttle:30,1');
    Route::get('/vd-support-ticket', [SupportTicketsController::class, 'show'])->name('vd-support.ticket');
    Route::get('/vd-support-ticket-data', [SupportTicketsController::class, 'showData'])->name('vd-support.ticket-data');
    Route::get('/vd-support-ticket-panels', [SupportTicketsController::class, 'panels'])->name('vd-support.ticket-panels')->middleware('throttle:60,1,vd-support-panels');
    Route::post('/vd-support-ticket-act', [SupportTicketsController::class, 'act'])->name('vd-support.ticket-act')->middleware('throttle:60,1,vd-support-act');

    // templates
    Route::get('/vd-support-templates', [SupportTemplatesController::class, 'index'])->name('vd-support.templates');
    Route::get('/vd-support-templates-data', [SupportTemplatesController::class, 'data'])->name('vd-support.templates-data');
    Route::post('/vd-support-templates-save', [SupportTemplatesController::class, 'save'])->name('vd-support.templates-save');
    Route::post('/vd-support-templates-delete', [SupportTemplatesController::class, 'destroy'])->name('vd-support.templates-delete');

    // teach the AI
    Route::get('/vd-support-prompts', [SupportPromptsController::class, 'index'])->name('vd-support.prompts');
    Route::get('/vd-support-prompts-data', [SupportPromptsController::class, 'data'])->name('vd-support.prompts-data');
    Route::post('/vd-support-prompts-save', [SupportPromptsController::class, 'save'])->name('vd-support.prompts-save');
    Route::post('/vd-support-prompts-delete', [SupportPromptsController::class, 'destroy'])->name('vd-support.prompts-delete');
    Route::post('/vd-support-prompts-order', [SupportPromptsController::class, 'order'])->name('vd-support.prompts-order');

    // Keap explorer
    Route::get('/vd-support-keap', [SupportKeapController::class, 'index'])->name('vd-support.keap');
    Route::get('/vd-support-keap-search', [SupportKeapController::class, 'search'])->name('vd-support.keap-search')->middleware('throttle:60,1,vd-keap-read');
    Route::get('/vd-support-keap-contact', [SupportKeapController::class, 'contact'])->name('vd-support.keap-contact')->middleware('throttle:60,1,vd-keap-read');
    Route::get('/vd-support-keap-lists', [SupportKeapController::class, 'lists'])->name('vd-support.keap-lists')->middleware('throttle:60,1,vd-keap-read');
    Route::post('/vd-support-keap-act', [SupportKeapController::class, 'act'])->name('vd-support.keap-act')->middleware('throttle:30,1,vd-keap-act');

    // course access checker
    Route::get('/vd-support-access', [SupportAccessController::class, 'index'])->name('vd-support.access');
    Route::get('/vd-support-access-lookup', [SupportAccessController::class, 'lookup'])->name('vd-support.access-lookup')->middleware('throttle:60,1,vd-access-read');
    Route::post('/vd-support-access-act', [SupportAccessController::class, 'act'])->name('vd-support.access-act')->middleware('throttle:30,1,vd-access-act');

    // settings
    Route::get('/vd-support-settings', [SupportSettingsController::class, 'index'])->name('vd-support.settings');
    Route::post('/vd-support-settings-save', [SupportSettingsController::class, 'save'])->name('vd-support.settings-save');
    Route::post('/vd-support-settings-test', [SupportSettingsController::class, 'test'])->name('vd-support.settings-test')->middleware('throttle:20,1,vd-support-test');
});
