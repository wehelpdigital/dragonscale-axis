<?php

use App\Http\Controllers\Facebook\FbMarketplaceController;
use Illuminate\Support\Facades\Route;

/*
 * Facebook > Marketplace manager (2026-12-23). John Tugare's Facebook Marketplace through the
 * "DS AXIS Facebook Sharer" extension (1.12.0+): listings made here and put on Marketplace by
 * the extension, the Marketplace inbox read, and reply flows (the shared flow builder: AI
 * replies, AI decisions, follow-ups, hand-overs) that answer the buyers. The extension's side
 * is App\Services\FbMarketplace\FbMarketplace (through /api/studio-share/v1/*), the flows'
 * engine FbmEngine (fb:marketplace, every minute). Required from routes/web.php before the
 * catch-all. Single-part addresses, ids after "?" (/fb-marketplace-flow?id=3).
 */
Route::middleware('auth')->group(function () {
    $c = FbMarketplaceController::class;
    Route::get('/fb-marketplace', [$c, 'index'])->name('fb-marketplace.index');
    Route::get('/fb-marketplace-data', [$c, 'data'])->name('fb-marketplace.data');
    Route::post('/fb-marketplace-switch', [$c, 'switch'])->name('fb-marketplace.switch');
    // what is on Facebook already, read again (FbmImport)
    Route::post('/fb-marketplace-import', [$c, 'import'])->name('fb-marketplace.import');

    Route::get('/fb-marketplace-listings', [$c, 'listings'])->name('fb-marketplace.listings');
    Route::get('/fb-marketplace-listings-data', [$c, 'listingsData'])->name('fb-marketplace.listings-data');
    Route::post('/fb-marketplace-listing-save', [$c, 'listingSave'])->name('fb-marketplace.listing-save');
    Route::post('/fb-marketplace-listing-action', [$c, 'listingAction'])->name('fb-marketplace.listing-action');
    Route::post('/fb-marketplace-listing-write', [$c, 'listingWrite'])->middleware('throttle:30,1')->name('fb-marketplace.listing-write');

    Route::get('/fb-marketplace-inbox', [$c, 'inbox'])->name('fb-marketplace.inbox');
    Route::get('/fb-marketplace-inbox-data', [$c, 'inboxData'])->name('fb-marketplace.inbox-data');
    // (2026-12-25) "Check the inbox now": read at the extension's next step
    Route::post('/fb-marketplace-inbox-check', [$c, 'inboxCheck'])->middleware('throttle:20,1')->name('fb-marketplace.inbox-check');
    // (2026-12-25) the chats waiting for your answer: the top bar's icon asks every minute, on every page (FbmWaiting)
    Route::get('/fb-marketplace-waiting', [$c, 'waiting'])->middleware('throttle:120,1,fbm-waiting')->name('fb-marketplace.waiting');
    Route::get('/fb-marketplace-thread', [$c, 'thread'])->name('fb-marketplace.thread');
    Route::post('/fb-marketplace-thread-action', [$c, 'threadAction'])->name('fb-marketplace.thread-action');
    Route::post('/fb-marketplace-threads-start', [$c, 'threadsStart'])->name('fb-marketplace.threads-start');
    // (2026-12-25) many chats archived (not followed any more) or brought back at once
    Route::post('/fb-marketplace-threads-archive', [$c, 'threadsArchive'])->name('fb-marketplace.threads-archive');

    Route::get('/fb-marketplace-flows', [$c, 'flows'])->name('fb-marketplace.flows');
    Route::get('/fb-marketplace-flows-data', [$c, 'flowsData'])->name('fb-marketplace.flows-data');
    Route::post('/fb-marketplace-flow-create', [$c, 'flowCreate'])->name('fb-marketplace.flow-create');
    Route::get('/fb-marketplace-flow', [$c, 'flow'])->name('fb-marketplace.flow');
    Route::get('/fb-marketplace-flow-get', [$c, 'flowGet'])->name('fb-marketplace.flow-get');
    Route::post('/fb-marketplace-flow-check', [$c, 'flowCheck'])->name('fb-marketplace.flow-check');
    Route::post('/fb-marketplace-flow-save', [$c, 'flowSave'])->name('fb-marketplace.flow-save');
    Route::post('/fb-marketplace-flow-switch', [$c, 'flowSwitch'])->name('fb-marketplace.flow-switch');
    // (2026-12-24) a flow is one listing's own: copied to other listings, or a flow on no listing given one
    Route::post('/fb-marketplace-flow-copy', [$c, 'flowCopy'])->name('fb-marketplace.flow-copy');
    Route::post('/fb-marketplace-flow-attach', [$c, 'flowAttach'])->name('fb-marketplace.flow-attach');
    Route::post('/fb-marketplace-flow-delete', [$c, 'flowDelete'])->name('fb-marketplace.flow-delete');
    Route::post('/fb-marketplace-flow-try', [$c, 'flowTry'])->middleware('throttle:30,1')->name('fb-marketplace.flow-try');
    // (2026-12-24) a photo added to a flow's "Send a message" or "AI reply" step
    Route::post('/fb-marketplace-flow-photo', [$c, 'flowPhoto'])->middleware('throttle:60,1')->name('fb-marketplace.flow-photo');

    Route::get('/fb-marketplace-settings', [$c, 'settings'])->name('fb-marketplace.settings');
    Route::post('/fb-marketplace-settings-save', [$c, 'settingsSave'])->name('fb-marketplace.settings-save');
    // (2026-12-24) Settings > Automatic upkeep: check Facebook's pages now, look for Renew now, forget a learned word
    Route::post('/fb-marketplace-upkeep', [$c, 'upkeep'])->middleware('throttle:30,1')->name('fb-marketplace.upkeep');
});

// A listing's photo, a reply's or a flow step's (2026-12-24), for the extension (it downloads them with no Facebook or DS AXIS cookies) and the pages: signed, some hours.
Route::get('/fb-marketplace-photo', [FbMarketplaceController::class, 'photo'])->middleware(['signed', 'throttle:240,1'])->name('fb-marketplace.photo');
