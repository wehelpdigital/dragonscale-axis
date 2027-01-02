<?php

use App\Modules\VetDentistry\Http\Controllers\VdController;
use App\Modules\VetDentistry\Http\Controllers\VdWordPressController;
use Illuminate\Support\Facades\Route;

/*
| Veterinary Dentistry (2027-01-02): its dashboard, the Group Poster and SEO Manager pages that lead into
| Studio and SEO Manager for this company, and its WordPress sites. One-part addresses (/vd-...).
| Who may open them: App\Support\ModuleAccess (config/modules.php), checked by ModuleGate.
*/
Route::middleware('auth')->group(function () {
    Route::get('/vd-home', [VdController::class, 'home'])->name('vd.home');
    Route::get('/vd-poster', [VdController::class, 'poster'])->name('vd.poster');
    Route::get('/vd-seo', [VdController::class, 'seo'])->name('vd.seo');
    Route::post('/vd-seo-link', [VdController::class, 'seoLink'])->name('vd.seo-link');
    Route::post('/vd-seo-snippet', [VdController::class, 'seoSnippet'])->name('vd.seo-snippet');

    Route::get('/vd-wordpress', [VdWordPressController::class, 'index'])->name('vd-wordpress.index');
    Route::post('/vd-wordpress-save', [VdWordPressController::class, 'save'])->name('vd-wordpress.save');
    Route::post('/vd-wordpress-code', [VdWordPressController::class, 'code'])->name('vd-wordpress.code');
    Route::post('/vd-wordpress-check', [VdWordPressController::class, 'check'])->name('vd-wordpress.check');
    Route::post('/vd-wordpress-delete', [VdWordPressController::class, 'destroy'])->name('vd-wordpress.delete');
    Route::get('/vd-wordpress-plugin', [VdWordPressController::class, 'plugin'])->name('vd-wordpress.plugin');
});
