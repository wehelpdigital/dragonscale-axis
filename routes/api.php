<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AniSensoApiController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// The Crypto Checker's price checker (GET /check-process?token=...) was removed
// on 2026-12-15 with the rest of the crypto feature; it now answers 404.

// Tourist Guide PH frontend: "List your business" inquiries (shared key in X-RG-Inquiry-Key)
Route::post('/resort-guru/inquiries', [App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::class, 'intake'])
    ->middleware('throttle:60,1')->name('api.resort-guru.inquiries');
// ... and what happens on the site that its email flows start on: sign-ups, businesses going live (2026-12-23)
Route::post('/resort-guru/events', [App\Http\Controllers\Api\RgEventsController::class, 'store'])
    ->middleware('throttle:120,1')->name('api.resort-guru.events');

// Ani-Senso Course Management API (with web middleware for session auth)
Route::middleware('web')->prefix('anisenso')->group(function () {
    // Chapters
    Route::get('/chapters/{id}', [AniSensoApiController::class, 'getChapter']);
    Route::post('/chapters', [AniSensoApiController::class, 'storeChapter']);
    Route::put('/chapters/{id}', [AniSensoApiController::class, 'updateChapter']);
    Route::delete('/chapters/{id}', [AniSensoApiController::class, 'deleteChapter']);
    Route::put('/chapters/order', [AniSensoApiController::class, 'updateChapterOrder']);

    // Topics
    Route::get('/topics/{id}', [AniSensoApiController::class, 'getTopic']);
    Route::post('/topics', [AniSensoApiController::class, 'storeTopic']);
    Route::put('/topics/{id}', [AniSensoApiController::class, 'updateTopic']);
    Route::delete('/topics/{id}', [AniSensoApiController::class, 'deleteTopic']);
    Route::put('/topics/order', [AniSensoApiController::class, 'updateTopicOrder']);

    // Contents
    Route::get('/contents/{id}', [AniSensoApiController::class, 'getContent']);
    Route::post('/contents', [AniSensoApiController::class, 'storeContent']);
    Route::post('/contents/{id}', [AniSensoApiController::class, 'updateContent']); // POST for file uploads
    Route::delete('/contents/{id}', [AniSensoApiController::class, 'deleteContent']);
    Route::put('/contents/order', [AniSensoApiController::class, 'updateContentOrder']);

    // Questionnaires
    Route::get('/questionnaires/{id}', [AniSensoApiController::class, 'getQuestionnaire']);
    Route::post('/questionnaires', [AniSensoApiController::class, 'storeQuestionnaire']);
    Route::put('/questionnaires/{id}', [AniSensoApiController::class, 'updateQuestionnaire']);
    Route::delete('/questionnaires/{id}', [AniSensoApiController::class, 'deleteQuestionnaire']);
    Route::put('/course-items/order', [AniSensoApiController::class, 'updateCourseItemsOrder']);

    // Questions
    Route::get('/questions/{id}', [AniSensoApiController::class, 'getQuestion']);
    Route::post('/questions', [AniSensoApiController::class, 'storeQuestion']);
    Route::post('/questions/{id}', [AniSensoApiController::class, 'updateQuestion']); // POST for file uploads
    Route::delete('/questions/{id}', [AniSensoApiController::class, 'deleteQuestion']);
    Route::put('/questions/order', [AniSensoApiController::class, 'updateQuestionOrder']);

    // Comments
    Route::get('/courses/{courseId}/comments', [AniSensoApiController::class, 'getComments']);
    Route::get('/courses/{courseId}/comments/unanswered-count', [AniSensoApiController::class, 'getUnansweredCount']);
    Route::get('/courses/{courseId}/contents-list', [AniSensoApiController::class, 'getCourseContents']);
    Route::get('/contents/{contentId}/comments', [AniSensoApiController::class, 'getContentComments']);
    Route::post('/comments', [AniSensoApiController::class, 'storeComment']);
    Route::post('/comments/{id}/reply', [AniSensoApiController::class, 'replyToComment']);
    Route::put('/comments/{id}', [AniSensoApiController::class, 'updateComment']);
    Route::delete('/comments/{id}', [AniSensoApiController::class, 'deleteComment']);
    Route::post('/comments/{id}/reaction', [AniSensoApiController::class, 'addReaction']);

    // GIFs
    Route::get('/gifs/search', [AniSensoApiController::class, 'searchGifs']);
    Route::get('/gifs/trending', [AniSensoApiController::class, 'getTrendingGifs']);
});

// The CRM's Leads API (/api/leads/*) and Forms API (/api/forms/*) were removed with the CRM on 2026-12-17.

// Trigger Flow Cron API (Public - authenticated via secret key)
Route::get('/trigger-cron', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'cronEndpoint']);

/*
 * AniSystem's media store. That app's container loses its filesystem on every
 * deploy, so its uploads live here instead. Authenticated by a shared secret —
 * the caller is a server, and has no session here.
 */
Route::post('/anisystem/media', [App\Http\Controllers\Api\AnisystemMediaController::class, 'store']);
Route::delete('/anisystem/media', [App\Http\Controllers\Api\AnisystemMediaController::class, 'destroy']);

/*
 * The studio website (wehelpdigital/game-website): the games it features and the
 * web checkout's payments (Games > Website). Authenticated by its bearer token
 * (GAMES_SITE_TOKEN) -- the caller is the website's server, never a browser.
 */
Route::middleware([App\Http\Middleware\GamesSiteToken::class, 'throttle:240,1'])->prefix('games-site/v1')->group(function () {
    Route::get('/site', [App\Http\Controllers\Api\GamesSiteApiController::class, 'site']);
    Route::post('/checkouts/{token}', [App\Http\Controllers\Api\GamesSiteApiController::class, 'open']);
    Route::get('/checkouts/{token}', [App\Http\Controllers\Api\GamesSiteApiController::class, 'show']);
    Route::post('/checkouts/{token}/gcash', [App\Http\Controllers\Api\GamesSiteApiController::class, 'gcash']);
    Route::post('/checkouts/{token}/paypal', [App\Http\Controllers\Api\GamesSiteApiController::class, 'paypal']);
    Route::post('/checkouts/{token}/paypal/capture', [App\Http\Controllers\Api\GamesSiteApiController::class, 'paypalCapture']);
});

/*
 * Tupad Run's app (Games > Tupad Run, 2026-12-30): the game has no server of its
 * own, so its players, runs, ads, Google sign-ins and cloud saves come here.
 * Called by phones: hello gives each player a token (TupadPlayerToken checks it
 * on the rest). Its own counter ("tupad" prefix), generous because many phones
 * share one carrier address.
 */
Route::middleware(['throttle:600,1,tupad'])
    ->withoutMiddleware('throttle:api')
    ->prefix('tupad/v1')->group(function () {
        Route::get('/config', [App\Http\Controllers\Api\TupadApiController::class, 'config']);
        Route::get('/top', [App\Http\Controllers\Api\TupadApiController::class, 'top']);
        Route::post('/hello', [App\Http\Controllers\Api\TupadApiController::class, 'hello']);
        Route::middleware(App\Http\Middleware\TupadPlayerToken::class)->group(function () {
            Route::post('/run', [App\Http\Controllers\Api\TupadApiController::class, 'run']);
            Route::post('/ad', [App\Http\Controllers\Api\TupadApiController::class, 'ad']);
            Route::post('/google', [App\Http\Controllers\Api\TupadApiController::class, 'google']);
            Route::post('/profile', [App\Http\Controllers\Api\TupadApiController::class, 'profile']);
            Route::get('/save', [App\Http\Controllers\Api\TupadApiController::class, 'loadSave']);
            Route::post('/save', [App\Http\Controllers\Api\TupadApiController::class, 'save']);
        });
    });

/*
 * Meetly (wehelpdigital/meetly) — the video-meeting SaaS. Called by Meetly
 * only: Authorization: Bearer MEETLY_API_TOKEN + X-Meetly-Timestamp +
 * X-Meetly-Signature (MeetlyApiToken). 503 until the token is set.
 * Its own 240/min counter ("meetly" prefix), never shared with another venture's.
 */
Route::middleware([App\Http\Middleware\MeetlyApiToken::class, 'throttle:240,1,meetly'])
    ->withoutMiddleware('throttle:api')
    ->prefix('meetly/v1')->name('meetly-api.')->group(function () {
        Route::get('/site', [App\Http\Controllers\Api\MeetlyApiController::class, 'site'])->name('site');
        Route::post('/clients', [App\Http\Controllers\Api\MeetlyApiController::class, 'upsertClient'])->name('clients.upsert');
        Route::get('/clients/{ref}/payments', [App\Http\Controllers\Api\MeetlyApiController::class, 'clientPayments'])->name('clients.payments')
            ->where('ref', '[A-Za-z0-9_.:\-]{1,64}');
        Route::post('/checkouts', [App\Http\Controllers\Api\MeetlyApiController::class, 'createCheckout'])->name('checkouts.store');
        Route::get('/checkouts/{token}', [App\Http\Controllers\Api\MeetlyApiController::class, 'showCheckout'])->name('checkouts.show')
            ->where('token', '[A-Za-z0-9]{40}');
        Route::post('/checkouts/{token}/gcash', [App\Http\Controllers\Api\MeetlyApiController::class, 'gcash'])->name('checkouts.gcash')
            ->where('token', '[A-Za-z0-9]{40}');
        Route::post('/checkouts/{token}/paypal', [App\Http\Controllers\Api\MeetlyApiController::class, 'paypal'])->name('checkouts.paypal')
            ->where('token', '[A-Za-z0-9]{40}');
        Route::post('/checkouts/{token}/paypal/capture', [App\Http\Controllers\Api\MeetlyApiController::class, 'paypalCapture'])->name('checkouts.paypal-capture')
            ->where('token', '[A-Za-z0-9]{40}');
        Route::post('/checkouts/{token}/cancel', [App\Http\Controllers\Api\MeetlyApiController::class, 'cancel'])->name('checkouts.cancel')
            ->where('token', '[A-Za-z0-9]{40}');
        Route::post('/support', [App\Http\Controllers\Api\MeetlyApiController::class, 'support'])->name('support');
        // AI clips in the video editor (2026-12-26): what Meetly spent on Claude and Gemini this credit cycle.
        Route::post('/ai-usage', [App\Http\Controllers\Api\MeetlyApiController::class, 'aiUsage'])->name('ai-usage');

        // Support threads (2026-12-08): the customer answers on their ticket from Meetly.
        Route::post('/support/{number}/messages', [App\Http\Controllers\Api\MeetlySupportApiController::class, 'message'])->name('support.messages')
            ->where('number', '[A-Z]{2,5}-[0-9]{1,12}');

        // Meetly's own /admin (2026-12-08): payments, tickets, sales and suspensions, read and done here.
        Route::prefix('admin')->name('admin.')->controller(App\Http\Controllers\Api\MeetlyAdminApiController::class)->group(function () {
            Route::get('/overview', 'overview')->name('overview');
            Route::get('/payments', 'payments')->name('payments');
            Route::get('/payments/{token}', 'payment')->name('payments.show')->where('token', '[A-Za-z0-9]{40}');
            Route::get('/payments/{token}/proof', 'proof')->name('payments.proof')->where('token', '[A-Za-z0-9]{40}');
            Route::post('/payments/{token}/approve', 'approve')->name('payments.approve')->where('token', '[A-Za-z0-9]{40}');
            Route::post('/payments/{token}/reject', 'reject')->name('payments.reject')->where('token', '[A-Za-z0-9]{40}');
            Route::post('/payments/{token}/recheck', 'recheck')->name('payments.recheck')->where('token', '[A-Za-z0-9]{40}');
            Route::get('/tickets', 'tickets')->name('tickets');
            Route::get('/tickets/{id}', 'ticket')->name('tickets.show')->whereNumber('id');
            Route::post('/tickets/{id}/reply', 'reply')->name('tickets.reply')->whereNumber('id');
            Route::post('/tickets/{id}/status', 'status')->name('tickets.status')->whereNumber('id');
            Route::get('/sales', 'sales')->name('sales');
            Route::post('/clients/{ref}/status', 'clientStatus')->name('clients.status')->where('ref', '[A-Za-z0-9_.:\-]{1,64}');
        });

        // LemonJuice's video editor, for its admins (2026-12-30): a finished video into Studio, scheduled with the Scheduler's own save.
        Route::prefix('admin/studio')->name('admin.studio.')->controller(App\Http\Controllers\Api\MeetlyStudioApiController::class)->group(function () {
            Route::get('/', 'overview')->name('overview');
            Route::post('/uploads', 'start')->name('uploads.start');
            Route::post('/uploads/chunk', 'chunk')->name('uploads.chunk');
            Route::post('/uploads/finish', 'finish')->name('uploads.finish');
            Route::post('/uploads/abort', 'abort')->name('uploads.abort');
            Route::post('/posts', 'schedule')->name('posts');
        });
    });

/*
 * LinkedIn module — the "DS AXIS LinkedIn Assistant" Chrome extension asks for
 * its next step and reports how it went. Authorization: Bearer lia_... (the key
 * from LinkedIn > Settings; LinkedinAgentToken). Its own counter ("linkedin").
 */
Route::middleware([App\Http\Middleware\LinkedinAgentToken::class, 'throttle:60,1,linkedin'])
    ->withoutMiddleware('throttle:api')
    ->prefix('linkedin/v1')->name('linkedin-api.')->group(function () {
        Route::get('/ping', [App\Http\Controllers\Api\LinkedinAgentController::class, 'ping'])->name('ping');
        Route::post('/next', [App\Http\Controllers\Api\LinkedinAgentController::class, 'next'])->name('next');
        Route::post('/report', [App\Http\Controllers\Api\LinkedinAgentController::class, 'report'])->name('report');
        Route::post('/state', [App\Http\Controllers\Api\LinkedinAgentController::class, 'state'])->name('state');
        Route::post('/seen', [App\Http\Controllers\Api\LinkedinAgentController::class, 'seen'])->name('seen');
    });

/*
 * Studio — the "DS AXIS Facebook Sharer" Chrome extension shares company Page
 * posts to the admin's own Facebook profile: it asks for its next step and
 * reports how it went. Authorization: Bearer fbs_... (Studio > Settings).
 */
Route::middleware([App\Http\Middleware\StudioShareAgentToken::class, 'throttle:30,1,studio-share'])
    ->withoutMiddleware('throttle:api')
    ->prefix('studio-share/v1')->name('studio-share-api.')->group(function () {
        Route::get('/ping', [App\Http\Controllers\Api\StudioShareAgentController::class, 'ping'])->name('ping');
        Route::post('/next', [App\Http\Controllers\Api\StudioShareAgentController::class, 'next'])->name('next');
        Route::post('/report', [App\Http\Controllers\Api\StudioShareAgentController::class, 'report'])->name('report');
        Route::post('/state', [App\Http\Controllers\Api\StudioShareAgentController::class, 'state'])->name('state');
        Route::post('/answers', [App\Http\Controllers\Api\StudioShareAgentController::class, 'answers'])->name('answers'); // the join questions (2026-12-08)
    });

/*
 * Studio — the "DS AXIS Swipe File" Chrome extension (2026-12-16) saves posts the
 * admin sees on social sites (a Save button on each post) into Studio > Swipe file.
 * Authorization: Bearer sws_... (Studio > Swipe file > Extension). Its own counter.
 */
Route::middleware([App\Http\Middleware\StudioSwipeAgentToken::class, 'throttle:90,1,studio-swipe'])
    ->withoutMiddleware('throttle:api')
    ->prefix('studio-swipe/v1')->name('studio-swipe-api.')->group(function () {
        Route::get('/ping', [App\Http\Controllers\Api\StudioSwipeAgentController::class, 'ping'])->name('ping');
        Route::get('/categories', [App\Http\Controllers\Api\StudioSwipeAgentController::class, 'categories'])->name('categories');
        Route::post('/categories', [App\Http\Controllers\Api\StudioSwipeAgentController::class, 'addCategory'])->name('categories.add');
        Route::post('/check', [App\Http\Controllers\Api\StudioSwipeAgentController::class, 'check'])->name('check');
        Route::post('/save', [App\Http\Controllers\Api\StudioSwipeAgentController::class, 'save'])->name('save');
    });

