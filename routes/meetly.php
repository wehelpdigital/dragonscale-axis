<?php

use App\Http\Controllers\Meetly\MeetlyAccountController;
use App\Http\Controllers\Meetly\MeetlyClientsController;
use App\Http\Controllers\Meetly\MeetlyDashboardController;
use App\Http\Controllers\Meetly\MeetlyPaymentsController;
use App\Http\Controllers\Meetly\MeetlyReportsController;
use App\Http\Controllers\Meetly\MeetlySettingsController;
use App\Http\Controllers\Meetly\MeetlySubscriptionsController;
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
Route::post('/saas-meetly-payment-refund', [MeetlyPaymentsController::class, 'refund'])->name('meetly-payments.refund')->middleware('auth');
Route::post('/saas-meetly-payment-recheck', [MeetlyPaymentsController::class, 'recheck'])->name('meetly-payments.recheck')->middleware('auth');
Route::post('/saas-meetly-payment-resend', [MeetlyPaymentsController::class, 'resend'])->name('meetly-payments.resend')->middleware('auth');
Route::post('/saas-meetly-event-retry', [MeetlyPaymentsController::class, 'retryEvent'])->name('meetly-events.retry')->middleware('auth');

// Settings (+ the connection test, also used by the dashboard)
Route::get('/saas-meetly-settings', [MeetlySettingsController::class, 'index'])->name('meetly-settings.index')->middleware('auth');
Route::post('/saas-meetly-settings-plans', [MeetlySettingsController::class, 'savePlans'])->name('meetly-settings.plans')->middleware('auth');
Route::post('/saas-meetly-settings-pay', [MeetlySettingsController::class, 'savePay'])->name('meetly-settings.pay')->middleware('auth');
Route::post('/saas-meetly-settings-ai', [MeetlySettingsController::class, 'saveAi'])->name('meetly-settings.ai')->middleware('auth');
Route::post('/saas-meetly-settings-test', [MeetlySettingsController::class, 'test'])->name('meetly-settings.test')->middleware('auth');
// The e-mails before a client's plan ends (2026-12-22): their settings, and a test send to one address.
Route::post('/saas-meetly-settings-reminders', [MeetlySettingsController::class, 'saveReminders'])->name('meetly-settings.reminders')->middleware('auth');
Route::post('/saas-meetly-settings-reminders-test', [MeetlySettingsController::class, 'testReminder'])->name('meetly-settings.reminders-test')->middleware(['auth', 'throttle:10,1']);

// Support
Route::get('/saas-meetly-support', [MeetlySupportController::class, 'index'])->name('meetly-support.index')->middleware('auth');
Route::get('/saas-meetly-ticket', [MeetlySupportController::class, 'show'])->name('meetly-support.show')->middleware('auth');
Route::post('/saas-meetly-ticket-save', [MeetlySupportController::class, 'save'])->name('meetly-support.save')->middleware('auth');
Route::post('/saas-meetly-ticket-reply', [MeetlySupportController::class, 'reply'])->name('meetly-support.reply')->middleware('auth');
Route::post('/saas-meetly-tickets-close', [MeetlySupportController::class, 'close'])->name('meetly-support.close')->middleware('auth');

// Account actions on a Meetly user (2026-12-08): a signed call to Meetly, never stored.
Route::post('/saas-meetly-client-account', [MeetlyAccountController::class, 'action'])->name('meetly-clients.account')->middleware(['auth', 'throttle:30,1']);

// Subscriptions and the sales report (2026-12-08)
Route::get('/saas-meetly-subscriptions', [MeetlySubscriptionsController::class, 'index'])->name('meetly-subscriptions.index')->middleware('auth');
Route::get('/saas-meetly-sales', [MeetlyReportsController::class, 'sales'])->name('meetly-reports.sales')->middleware('auth');
Route::get('/saas-meetly-sales-export', [MeetlyReportsController::class, 'export'])->name('meetly-reports.sales-export')->middleware('auth');
