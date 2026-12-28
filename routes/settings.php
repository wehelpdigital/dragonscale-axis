<?php

use App\Http\Controllers\Settings\PaymentSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * Settings (2026-12-29): what every business shares. Payments: the GCash and bank
 * accounts buyers pay into, the AI receipt check and PayPal, for every web sale
 * (out of LemonJuice > Settings). Required from routes/web.php before the catch-all.
 */

Route::get('/settings-payments', [PaymentSettingsController::class, 'index'])->name('settings-payments.index')->middleware('auth');
Route::post('/settings-payments-save', [PaymentSettingsController::class, 'save'])->name('settings-payments.save')->middleware('auth');
Route::post('/settings-payments-account', [PaymentSettingsController::class, 'saveAccount'])->name('settings-payments.account')->middleware('auth');
Route::post('/settings-payments-account-toggle', [PaymentSettingsController::class, 'toggleAccount'])->name('settings-payments.account-toggle')->middleware('auth');
Route::post('/settings-payments-account-move', [PaymentSettingsController::class, 'moveAccount'])->name('settings-payments.account-move')->middleware('auth');
Route::post('/settings-payments-account-delete', [PaymentSettingsController::class, 'deleteAccount'])->name('settings-payments.account-delete')->middleware('auth');
