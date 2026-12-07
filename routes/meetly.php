<?php

use App\Http\Controllers\Meetly\MeetlyClientsController;
use App\Http\Controllers\Meetly\MeetlyDashboardController;
use App\Http\Controllers\Meetly\MeetlyPaymentsController;
use App\Http\Controllers\Meetly\MeetlySettingsController;
use App\Http\Controllers\Meetly\MeetlySupportController;
use Illuminate\Support\Facades\Route;

/*
 * Meetly module (2026-12-07): the video-meeting SaaS's clients, plans,
 * payments and support, managed here. Required from routes/web.php before
 * the catch-all. Single-segment URLs, ids after "?". Meetly's own calls are
 * /api/meetly/v1 in routes/api.php.
 *
 * The URLs start with /saas-meetly, never /meetly: the Meet module's sidebar
 * entry is active on every path matching "meet*".
 */

Route::get('/saas-meetly', [MeetlyDashboardController::class, 'index'])->name('meetly.dashboard')->middleware('auth');

// Clients
Route::get('/saas-meetly-clients', [MeetlyClientsController::class, 'index'])->name('meetly-clients.index')->middleware('auth');
Route::get('/saas-meetly-clients-data', [MeetlyClientsController::class, 'data'])->name('meetly-clients.data')->middleware('auth');
Route::get('/saas-meetly-client', [MeetlyClientsController::class, 'show'])->name('meetly-clients.show')->middleware('auth');
Route::get('/saas-meetly-client-live', [MeetlyClientsController::class, 'live'])->name('meetly-clients.live')->middleware('auth');
Route::post('/saas-meetly-client-action', [MeetlyClientsController::class, 'action'])->name('meetly-clients.action')->middleware('auth');

// Payments
Route::get('/saas-meetly-payments', [MeetlyPaymentsController::class, 'index'])->name('meetly-payments.index')->middleware('auth');
Route::get('/saas-meetly-payment', [MeetlyPaymentsController::class, 'show'])->name('meetly-payments.show')->middleware('auth');
Route::get('/saas-meetly-payment-proof', [MeetlyPaymentsController::class, 'proof'])->name('meetly-payments.proof')->middleware('auth');
Route::post('/saas-meetly-payment-approve', [MeetlyPaymentsController::class, 'approve'])->name('meetly-payments.approve')->middleware('auth');
Route::post('/saas-meetly-payment-reject', [MeetlyPaymentsController::class, 'reject'])->name('meetly-payments.reject')->middleware('auth');
Route::post('/saas-meetly-payment-recheck', [MeetlyPaymentsController::class, 'recheck'])->name('meetly-payments.recheck')->middleware('auth');
Route::post('/saas-meetly-payment-resend', [MeetlyPaymentsController::class, 'resend'])->name('meetly-payments.resend')->middleware('auth');
Route::post('/saas-meetly-event-retry', [MeetlyPaymentsController::class, 'retryEvent'])->name('meetly-events.retry')->middleware('auth');

// Settings (+ the connection test, also used by the dashboard)
Route::get('/saas-meetly-settings', [MeetlySettingsController::class, 'index'])->name('meetly-settings.index')->middleware('auth');
Route::post('/saas-meetly-settings-plans', [MeetlySettingsController::class, 'savePlans'])->name('meetly-settings.plans')->middleware('auth');
Route::post('/saas-meetly-settings-pay', [MeetlySettingsController::class, 'savePay'])->name('meetly-settings.pay')->middleware('auth');
Route::post('/saas-meetly-settings-test', [MeetlySettingsController::class, 'test'])->name('meetly-settings.test')->middleware('auth');

// Support
Route::get('/saas-meetly-support', [MeetlySupportController::class, 'index'])->name('meetly-support.index')->middleware('auth');
Route::get('/saas-meetly-ticket', [MeetlySupportController::class, 'show'])->name('meetly-support.show')->middleware('auth');
Route::post('/saas-meetly-ticket-save', [MeetlySupportController::class, 'save'])->name('meetly-support.save')->middleware('auth');
