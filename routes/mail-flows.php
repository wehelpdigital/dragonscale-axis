<?php

use App\Http\Controllers\MailFlows\MailFlowsController;
use App\Http\Controllers\MailFlows\MailFlowTrackController;
use Illuminate\Support\Facades\Route;

/*
| Email flows (2026-12-23): the email flow builder, the same pages for two audiences:
|   TouristGuide.ph > Email flows             /resort-guru-email-*   (inquiries, travelers, business owners)
|   Games > Salpakan Generals > Email flows   /games-salpakan-email-* (new players, players who stopped playing, buyers)
|   Sales & Orders > Email flows              /sales-email-{company}-* (unfinished checkouts, receipts, payments; 2026-12-29)
|   CRM > Email flows                         /crm-email-{company}-* (the CRM's contacts per company of ours; 2027-01-02)
| One-part addresses, ids after the question mark. The engine: mailflows:run (every minute).
*/
$audiences = ['touristguide' => 'resort-guru-email', 'salpakan' => 'games-salpakan-email'];
foreach (\App\Services\Sales\SalesFlows::COMPANIES as $key => $company) {
    $audiences[$key] = 'sales-email-' . $company['slug'];
}
foreach (\App\Modules\Crm\Services\CrmFlows::audiences() as $audience) {
    $audiences[$audience] = \App\Modules\Crm\Services\CrmFlows::routes($audience);
}
foreach ($audiences as $audience => $p) {
    Route::middleware('auth')->group(function () use ($audience, $p) {
        $c = MailFlowsController::class;
        Route::get('/' . $p . '-flows', [$c, 'index'])->name($p . '-flows')->defaults('audience', $audience);
        Route::get('/' . $p . '-flows-data', [$c, 'data'])->name($p . '-flows-data')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-create', [$c, 'create'])->name($p . '-flow-create')->defaults('audience', $audience);
        Route::get('/' . $p . '-flow', [$c, 'edit'])->name($p . '-flow')->defaults('audience', $audience);
        Route::get('/' . $p . '-flow-get', [$c, 'get'])->name($p . '-flow-get')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-check', [$c, 'check'])->name($p . '-flow-check')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-save', [$c, 'save'])->name($p . '-flow-save')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-switch', [$c, 'toggle'])->name($p . '-flow-switch')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-copy', [$c, 'copy'])->name($p . '-flow-copy')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-delete', [$c, 'destroy'])->name($p . '-flow-delete')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-preview', [$c, 'preview'])->name($p . '-flow-preview')->defaults('audience', $audience);
        Route::post('/' . $p . '-flow-test', [$c, 'test'])->middleware('throttle:20,1')->name($p . '-flow-test')->defaults('audience', $audience);
        Route::get('/' . $p . '-people', [$c, 'people'])->name($p . '-people')->defaults('audience', $audience);
        Route::get('/' . $p . '-people-data', [$c, 'peopleData'])->name($p . '-people-data')->defaults('audience', $audience);
        Route::get('/' . $p . '-person', [$c, 'person'])->name($p . '-person')->defaults('audience', $audience);
        Route::post('/' . $p . '-person-subscribe', [$c, 'subscribe'])->name($p . '-person-subscribe')->defaults('audience', $audience);
        Route::post('/' . $p . '-run-stop', [$c, 'stopRun'])->name($p . '-run-stop')->defaults('audience', $audience);
        Route::post('/' . $p . '-settings', [$c, 'saveSettings'])->name($p . '-settings')->defaults('audience', $audience);
        Route::get('/' . $p . '-send', [$c, 'send'])->name($p . '-send')->defaults('audience', $audience);
        Route::get('/' . $p . '-events', [$c, 'events'])->name($p . '-events')->defaults('audience', $audience);
    });
}

// Public (no sign-in): the open pixel, counted links and unsubscribe of the flows' emails (a random token per email).
Route::get('/mail-open', [MailFlowTrackController::class, 'open'])->middleware('throttle:240,1')->name('mailflow.open');
Route::get('/mail-click', [MailFlowTrackController::class, 'click'])->middleware('throttle:240,1')->name('mailflow.click');
Route::match(['get', 'post'], '/mail-unsubscribe', [MailFlowTrackController::class, 'unsubscribe'])->middleware('throttle:60,1')->name('mailflow.unsubscribe');
