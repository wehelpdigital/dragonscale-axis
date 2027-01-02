<?php

use App\Modules\VetDentistry\Http\Controllers\Events\EventsController;
use Illuminate\Support\Facades\Route;

/*
| Veterinary Dentistry > AI Event Creator (prepared 2027-01-02). One-part addresses: /vd-events-*.
*/
Route::middleware('auth')->group(function () {
    Route::get('/vd-events', [EventsController::class, 'index'])->name('vd-events.index');
    Route::get('/vd-events-view', [EventsController::class, 'show'])->name('vd-events.show');
    Route::post('/vd-events-save', [EventsController::class, 'save'])->name('vd-events.save');
    Route::post('/vd-events-draft', [EventsController::class, 'draft'])->name('vd-events.draft');
    Route::post('/vd-events-replay', [EventsController::class, 'replay'])->name('vd-events.replay');
    Route::post('/vd-events-status', [EventsController::class, 'status'])->name('vd-events.status');
    Route::post('/vd-events-delete', [EventsController::class, 'destroy'])->name('vd-events.delete');
});
