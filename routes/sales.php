<?php

use App\Http\Controllers\Sales\SalesOrdersController;
use Illuminate\Support\Facades\Route;

/*
 * Sales & Orders (2026-12-29): every business's sales in one list, its report and
 * exports, and approve / reject for the sales a person decides. Required from
 * routes/web.php before the catch-all. Single-segment URLs, ids after "?".
 */

Route::get('/sales-orders', [SalesOrdersController::class, 'index'])->name('sales-orders.index')->middleware('auth');
Route::get('/sales-order', [SalesOrdersController::class, 'show'])->name('sales-orders.show')->middleware('auth');
Route::get('/sales-report', [SalesOrdersController::class, 'report'])->name('sales-orders.report')->middleware('auth');
Route::get('/sales-orders-export', [SalesOrdersController::class, 'export'])->name('sales-orders.export')->middleware('auth');
Route::post('/sales-orders-sync', [SalesOrdersController::class, 'sync'])->name('sales-orders.sync')->middleware('auth');
Route::post('/sales-order-approve', [SalesOrdersController::class, 'approve'])->name('sales-orders.approve')->middleware('auth');
Route::post('/sales-order-reject', [SalesOrdersController::class, 'reject'])->name('sales-orders.reject')->middleware('auth');
Route::post('/sales-order-ignore', [SalesOrdersController::class, 'ignore'])->name('sales-orders.ignore')->middleware('auth');
Route::post('/sales-order-unignore', [SalesOrdersController::class, 'unignore'])->name('sales-orders.unignore')->middleware('auth');
// Email flows per company (unfinished checkout reminders...): the pages are the Email flows' (routes/mail-flows.php, /sales-email-{company}-*)
Route::get('/sales-flows', [SalesOrdersController::class, 'flows'])->name('sales-flows')->middleware('auth');
