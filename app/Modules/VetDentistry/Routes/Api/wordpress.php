<?php

use App\Modules\VetDentistry\Http\Controllers\Api\VdWpHelloController;
use Illuminate\Support\Facades\Route;

/*
| Veterinary Dentistry: the DS AXIS WordPress plugins say hello (resources/wordpress/CONTRACT.md section 4).
| Signed with the site's secret; at most 30 a minute from one address.
*/
Route::post('/vd-wp/v1/hello', [VdWpHelloController::class, 'hello'])->name('vd-wp.hello')->middleware('throttle:30,1');
