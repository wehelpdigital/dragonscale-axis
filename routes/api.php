<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\CheckProcessController;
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

// Check Process API endpoint
Route::get('/check-process', [CheckProcessController::class, 'checkProcess']);

// Tourist Guide PH frontend: "List your business" inquiries (shared key in X-RG-Inquiry-Key)
Route::post('/resort-guru/inquiries', [App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::class, 'intake'])
    ->middleware('throttle:60,1')->name('api.resort-guru.inquiries');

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

// Leads API (Public - authenticated via API key in query parameter)
Route::prefix('leads')->group(function () {
    Route::get('/add', [App\Http\Controllers\Api\LeadsApiController::class, 'addLead']);
    Route::get('/stores', [App\Http\Controllers\Api\LeadsApiController::class, 'getStores']);
});

// Forms API (Public - authenticated via form-specific API key)
Route::prefix('forms')->group(function () {
    Route::get('/{slug}/submit', [App\Http\Controllers\Api\FormApiController::class, 'submit']);
    Route::get('/{slug}/docs', [App\Http\Controllers\Api\FormApiController::class, 'documentation']);
});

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
 * Streamr (wehelpdigital/streamr) — the livestream-selling SaaS. Called by
 * Streamr only: Authorization: Bearer STREAMR_API_TOKEN + X-Streamr-Timestamp
 * + X-Streamr-Signature (StreamrApiToken). 503 until the token is set.
 * Its own 120/min counter ("streamr" prefix), never shared with games-site's.
 */
Route::middleware([App\Http\Middleware\StreamrApiToken::class, 'throttle:120,1,streamr'])
    ->withoutMiddleware('throttle:api')
    ->prefix('streamr/v1')->name('streamr-api.')->group(function () {
        Route::get('/ping', [App\Http\Controllers\Api\StreamrApiController::class, 'ping'])->name('ping');
        Route::get('/config', [App\Http\Controllers\Api\StreamrApiController::class, 'config'])->name('config');
        Route::post('/orders', [App\Http\Controllers\Api\StreamrApiController::class, 'createOrder'])->name('orders.store');
        Route::get('/orders', [App\Http\Controllers\Api\StreamrApiController::class, 'orders'])->name('orders.index');
        Route::get('/orders/{number}', [App\Http\Controllers\Api\StreamrApiController::class, 'order'])->name('orders.show')
            ->where('number', 'STR-[0-9]{8}-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{4,6}');
        Route::post('/orders/{number}/proofs', [App\Http\Controllers\Api\StreamrApiController::class, 'addProof'])->name('orders.proofs')
            ->where('number', 'STR-[0-9]{8}-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{4,6}');
        Route::post('/orders/{number}/ai-check', [App\Http\Controllers\Api\StreamrApiController::class, 'aiCheck'])->name('orders.ai-check')
            ->where('number', 'STR-[0-9]{8}-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{4,6}');
        Route::get('/references/check', [App\Http\Controllers\Api\StreamrApiController::class, 'references'])->name('references');
        Route::put('/clients/{streamrUserId}', [App\Http\Controllers\Api\StreamrApiController::class, 'upsertClient'])->name('clients.upsert')
            ->where('streamrUserId', '[0-9]+');
        Route::post('/support/tickets', [App\Http\Controllers\Api\StreamrApiController::class, 'supportTicket'])->name('support.tickets');
        Route::post('/support/tickets/{uuid}/messages', [App\Http\Controllers\Api\StreamrApiController::class, 'supportMessage'])->name('support.messages')
            ->where('uuid', '[0-9a-fA-F-]{36}');
        Route::put('/support/tickets/{uuid}/status', [App\Http\Controllers\Api\StreamrApiController::class, 'supportStatus'])->name('support.status')
            ->where('uuid', '[0-9a-fA-F-]{36}');
        Route::get('/support/updates', [App\Http\Controllers\Api\StreamrApiController::class, 'supportUpdates'])->name('support.updates');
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
 * Meet — the meeting page's live calls (guests have no login). After join the
 * browser sends X-Meet-Peer + X-Meet-Secret. Polled about once a second per
 * person, so it has its own generous counter ("meet", see MeetApiController).
 */
Route::middleware(['throttle:meet'])
    ->withoutMiddleware('throttle:api')
    ->prefix('meet/v1')->name('meet-api.')->group(function () {
        Route::post('/join', [App\Http\Controllers\Meet\MeetApiController::class, 'join'])->name('join');
        Route::post('/poll', [App\Http\Controllers\Meet\MeetApiController::class, 'poll'])->name('poll');
        Route::post('/signal', [App\Http\Controllers\Meet\MeetApiController::class, 'signal'])->name('signal');
        Route::post('/chat', [App\Http\Controllers\Meet\MeetApiController::class, 'chat'])->name('chat');
        Route::post('/scene', [App\Http\Controllers\Meet\MeetApiController::class, 'scene'])->name('scene');
        Route::post('/host', [App\Http\Controllers\Meet\MeetApiController::class, 'host'])->name('host');
        Route::post('/caption', [App\Http\Controllers\Meet\MeetApiController::class, 'caption'])->name('caption');
        Route::post('/profile', [App\Http\Controllers\Meet\MeetApiController::class, 'profile'])->name('profile');
        Route::post('/leave', [App\Http\Controllers\Meet\MeetApiController::class, 'leave'])->name('leave');
        Route::get('/ice', [App\Http\Controllers\Meet\MeetApiController::class, 'ice'])->name('ice');
    });
