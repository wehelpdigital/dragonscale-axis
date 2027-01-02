<?php

use App\Modules\VetDentistry\Http\Controllers\Classmarker\ClassmarkerController;
use App\Modules\VetDentistry\Http\Controllers\Classmarker\ClassmarkerReportController;
use App\Modules\VetDentistry\Http\Controllers\Classmarker\ClassmarkerSettingsController;
use Illuminate\Support\Facades\Route;

/*
| Veterinary Dentistry > ClassMarker (the monthly continuing-education attendance report). Loaded by
| VetDentistryServiceProvider inside the 'web' group. One-part addresses; ids and the month in the
| query on GET (?course=ID&month=2026-12) and in the body on POST.
*/

Route::middleware('auth')->group(function () {
    // the courses and the month
    Route::get('/vd-classmarker', [ClassmarkerController::class, 'index'])->name('vd-classmarker.index');
    Route::post('/vd-classmarker-course-save', [ClassmarkerController::class, 'saveCourse'])->name('vd-classmarker.course-save');
    Route::post('/vd-classmarker-course-delete', [ClassmarkerController::class, 'deleteCourse'])->name('vd-classmarker.course-delete');
    Route::post('/vd-classmarker-course-toggle', [ClassmarkerController::class, 'toggleCourse'])->name('vd-classmarker.course-toggle');
    Route::post('/vd-classmarker-fetch', [ClassmarkerController::class, 'fetch'])->name('vd-classmarker.fetch');

    // one course's month: review, changes, files, the Google Sheet
    Route::get('/vd-classmarker-report', [ClassmarkerReportController::class, 'report'])->name('vd-classmarker.report');
    Route::post('/vd-classmarker-row-save', [ClassmarkerReportController::class, 'saveRow'])->name('vd-classmarker.row-save');
    Route::post('/vd-classmarker-row-exclude', [ClassmarkerReportController::class, 'excludeRow'])->name('vd-classmarker.row-exclude');
    Route::post('/vd-classmarker-row-reset', [ClassmarkerReportController::class, 'resetRow'])->name('vd-classmarker.row-reset');
    Route::get('/vd-classmarker-download', [ClassmarkerReportController::class, 'download'])->name('vd-classmarker.download');
    Route::get('/vd-classmarker-download-all', [ClassmarkerReportController::class, 'downloadAll'])->name('vd-classmarker.download-all');
    Route::post('/vd-classmarker-sheet', [ClassmarkerReportController::class, 'sheet'])->name('vd-classmarker.sheet');

    // settings
    Route::get('/vd-classmarker-settings', [ClassmarkerSettingsController::class, 'index'])->name('vd-classmarker.settings');
    Route::post('/vd-classmarker-settings-save', [ClassmarkerSettingsController::class, 'save'])->name('vd-classmarker.settings-save');
    Route::post('/vd-classmarker-settings-forget', [ClassmarkerSettingsController::class, 'forgetKeys'])->name('vd-classmarker.settings-forget');
    Route::post('/vd-classmarker-settings-test', [ClassmarkerSettingsController::class, 'test'])->name('vd-classmarker.settings-test');
    Route::post('/vd-classmarker-google-save', [ClassmarkerSettingsController::class, 'googleSave'])->name('vd-classmarker.google-save');
    Route::post('/vd-classmarker-google-remove', [ClassmarkerSettingsController::class, 'googleRemove'])->name('vd-classmarker.google-remove');
    Route::post('/vd-classmarker-state-save', [ClassmarkerSettingsController::class, 'stateSave'])->name('vd-classmarker.state-save');
    Route::post('/vd-classmarker-state-delete', [ClassmarkerSettingsController::class, 'stateDelete'])->name('vd-classmarker.state-delete');
});
