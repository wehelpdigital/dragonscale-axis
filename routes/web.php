<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// No public sign-up: an account made at /register could open every admin page,
// since `auth` is the only gate. Admins are added under Admin Users.
Auth::routes(['verify' => true, 'register' => false]);

// Uploads live on a mounted volume, and the public/storage symlink cannot
// follow a mount that only exists at boot. Files that are there are served by
// the web server without touching PHP; the misses come here.
//
// The session middleware stays. Dropping it — which is what AniSystem does on
// its own copy of this route, to keep a Set-Cookie out of a cacheable object —
// makes this app answer 500 to every request on the route: something in its
// stack reads the session on the way through, and "Session store not set on
// request" is the result. A cookie on a picture is a smaller price than a
// picture that never loads.
Route::get('/storage/{path}', App\Http\Controllers\StorageFallbackController::class)
    ->where('path', '.+')
    ->withoutMiddleware([
        Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ]);

// Fresh CSRF token endpoint for automatic 419 retry
Route::get('/csrf-token', function () {
    return response()->json(['token' => csrf_token()]);
})->middleware('web');

// Admin heartbeat for chat auto-reply detection
Route::post('/admin-heartbeat', function () {
    \DB::table('as_chat_settings')
        ->where('settingKey', 'last_admin_heartbeat')
        ->update(['settingValue' => now()->toDateTimeString()]);
    return response()->json(['ok' => true]);
})->middleware('auth');

Route::get('/', [App\Http\Controllers\DashboardController::class, 'index'])->name('root')->middleware('auth');
Route::get('/dashboard', [App\Http\Controllers\DashboardController::class, 'index'])->name('dashboard')->middleware('auth');
Route::get('/dashboard/data', [App\Http\Controllers\DashboardController::class, 'getData'])->name('dashboard.data')->middleware('auth');

// welcome route
Route::get('/welcome', [App\Http\Controllers\WelcomeController::class, 'index'])->name('welcome')->middleware('auth');

// test routes (temporary for debugging)
Route::get('/test/users', [App\Http\Controllers\TestController::class, 'testUsers']);
Route::get('/test/password/{email}', [App\Http\Controllers\TestController::class, 'testPassword']);
Route::get('/test/auth/{email}/{password}', [App\Http\Controllers\TestController::class, 'testAuth']);
Route::post('/test/login-process', [App\Http\Controllers\TestController::class, 'testLoginProcess']);

// customers route
Route::get('/customers', [App\Http\Controllers\CustomerController::class, 'index'])->name('customers.list');

// users route
Route::get('/users', [App\Http\Controllers\UsersController::class, 'index'])->name('users.index')->middleware('auth');
Route::get('/users-add', [App\Http\Controllers\UsersController::class, 'create'])->name('users.create')->middleware('auth');
Route::get('/users-edit', [App\Http\Controllers\UsersController::class, 'edit'])->name('users.edit')->middleware('auth');
Route::post('/users/check-email', [App\Http\Controllers\UsersController::class, 'checkEmail'])->name('users.checkEmail')->middleware('auth');
Route::get('/users/check-delete/{id}', [App\Http\Controllers\UsersController::class, 'checkDeleteValidation'])->name('users.checkDelete')->middleware('auth');
Route::post('/users', [App\Http\Controllers\UsersController::class, 'store'])->name('users.store')->middleware('auth');
Route::post('/users/{id}', [App\Http\Controllers\UsersController::class, 'update'])->name('users.update')->middleware('auth');
Route::delete('/users/{id}', [App\Http\Controllers\UsersController::class, 'destroy'])->name('users.destroy')->middleware('auth');

//Update User Details
Route::post('/update-profile/{id}', [App\Http\Controllers\HomeController::class, 'updateProfile'])->name('updateProfile');
Route::post('/update-password/{id}', [App\Http\Controllers\HomeController::class, 'updatePassword'])->name('updatePassword');

// crypto checker route
Route::get('/crypto-checker', [App\Http\Controllers\CryptoCheckerController::class, 'index'])->name('crypto-checker')->middleware('auth');

// crypto set route
Route::get('/crypto-set', [App\Http\Controllers\CryptoSetController::class, 'index'])->name('crypto-set')->middleware('auth');

// crypto notification history route
Route::get('/crypto-notification-history', [App\Http\Controllers\CryptoNotificationHistoryController::class, 'index'])->name('crypto-notification-history')->middleware('auth');

// crypto history route
Route::get('/crypto-history', [App\Http\Controllers\CryptoHistoryController::class, 'index'])->name('crypto-history')->middleware('auth');
Route::get('/crypto-history/data', [App\Http\Controllers\CryptoHistoryController::class, 'getData'])->name('crypto-history.data')->middleware('auth');

// crypto pricing history route
Route::get('/crypto-pricing-history', [App\Http\Controllers\CryptoPricingHistoryController::class, 'index'])->name('crypto-pricing-history')->middleware('auth');
Route::get('/crypto-pricing-history/data', [App\Http\Controllers\CryptoPricingHistoryController::class, 'getData'])->name('crypto-pricing-history.data')->middleware('auth');

// crypto income logger routes
Route::get('/crypto-income-logger', [App\Http\Controllers\CryptoIncomeLoggerController::class, 'index'])->name('crypto-income-logger')->middleware('auth');
Route::get('/crypto-income-logger-add', [App\Http\Controllers\CryptoIncomeLoggerController::class, 'create'])->name('crypto-income-logger-add')->middleware('auth');
Route::post('/crypto-income-logger-add', [App\Http\Controllers\CryptoIncomeLoggerController::class, 'store'])->name('crypto-income-logger-store')->middleware('auth');
Route::post('/crypto-income-logger-delete/{id}', [App\Http\Controllers\CryptoIncomeLoggerController::class, 'destroy'])->name('crypto-income-logger-delete')->middleware('auth');

// crypto difference analysis route
Route::get('/crypto-difference-analysis', [App\Http\Controllers\CryptoDifferenceAnalysisController::class, 'index'])->name('crypto-difference-analysis')->middleware('auth');
Route::post('/crypto-difference-analysis/generate', [App\Http\Controllers\CryptoDifferenceAnalysisController::class, 'generateAnalysis'])->name('crypto-difference-analysis.generate')->middleware('auth');

// crypto tutorials route
Route::get('/crypto-tutorials', [App\Http\Controllers\CryptoTutorialsController::class, 'index'])->name('crypto-tutorials')->middleware('auth');
Route::get('/crypto-difference-analysis/current-task', [App\Http\Controllers\CryptoDifferenceAnalysisController::class, 'getCurrentTask'])->name('crypto-difference-analysis.current-task')->middleware('auth');

// crypto difference history routes
Route::get('/crypto-difference-history-to-buy', [App\Http\Controllers\CryptoDifferenceHistoryToBuyController::class, 'index'])->name('crypto-difference-history-to-buy')->middleware('auth');
Route::get('/crypto-difference-history-to-buy/data', [App\Http\Controllers\CryptoDifferenceHistoryToBuyController::class, 'getData'])->name('crypto-difference-history-to-buy.data')->middleware('auth');
Route::get('/crypto-difference-history-to-sell', [App\Http\Controllers\CryptoDifferenceHistoryToSellController::class, 'index'])->name('crypto-difference-history-to-sell')->middleware('auth');
Route::get('/crypto-difference-history-to-sell/data', [App\Http\Controllers\CryptoDifferenceHistoryToSellController::class, 'getData'])->name('crypto-difference-history-to-sell.data')->middleware('auth');

// crypto difference calculation route
Route::post('/crypto-difference-calculation', [App\Http\Controllers\CryptoPricingHistoryController::class, 'calculateDifference'])->name('crypto-difference-calculation')->middleware('auth');

// crypto AI analysis route
Route::get('/crypto-ai-analysis', [App\Http\Controllers\CryptoAiAnalysisController::class, 'index'])->name('crypto-ai-analysis')->middleware('auth');

// crypto settings route
Route::get('/crypto-settings', [App\Http\Controllers\CryptoSettingsController::class, 'index'])->name('crypto-settings')->middleware('auth');

// crypto set change routes
Route::get('/crypto-set-change', [App\Http\Controllers\CryptoSetChangeController::class, 'index'])->name('crypto-set-change.index')->middleware('auth');
Route::post('/crypto-set-change', [App\Http\Controllers\CryptoSetChangeController::class, 'update'])->name('crypto-set-change.update')->middleware('auth');

// crypto set update routes
Route::get('/crypto-set-update', [App\Http\Controllers\CryptoSetUpdateController::class, 'index'])->name('crypto-set-update.index')->middleware('auth');
Route::post('/crypto-set-update', [App\Http\Controllers\CryptoSetUpdateController::class, 'update'])->name('crypto-set-update.update')->middleware('auth');

// Ani-Senso Course routes
Route::get('/anisenso-courses', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'index'])->name('anisenso-courses')->middleware('auth');
Route::get('/anisenso-courses-create', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'create'])->name('anisenso-courses.create')->middleware('auth');
Route::get('/anisenso-courses-add', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'create'])->name('anisenso-courses-add')->middleware('auth');
Route::get('/anisenso-courses-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'editPage'])->name('anisenso-courses-edit')->middleware('auth');
Route::post('/anisenso-courses', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'store'])->name('anisenso-courses.store')->middleware('auth');
// The page lives at /anisenso-courses-edit; this is the record behind it.
Route::get('/anisenso-courses-one', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'edit'])->name('anisenso-courses.edit')->middleware('auth');
Route::put('/anisenso-courses', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'update'])->name('anisenso-courses.update')->middleware('auth');
Route::delete('/anisenso-courses', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'destroy'])->name('anisenso-courses.destroy')->middleware('auth');
Route::put('/anisenso-courses-status', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'toggleStatus'])->name('anisenso-courses.status')->middleware('auth');

// Ani-Senso Course Contents routes
Route::get('/anisenso-courses-contents', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'contents'])->name('anisenso-courses.contents')->middleware('auth');
Route::get('/anisenso-courses-contents-add-chapter', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'addChapter'])->name('anisenso-courses.chapters.add')->middleware('auth');
Route::get('/anisenso-courses-contents-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'editChapter'])->name('anisenso-courses.chapters.edit')->middleware('auth');
Route::post('/anisenso-courses-chapters', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'storeChapter'])->name('anisenso-courses.chapters.store')->middleware('auth');
Route::put('/anisenso-courses-chapters', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'updateChapter'])->name('anisenso-courses.chapters.update')->middleware('auth');
Route::delete('/anisenso-courses-chapters', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'destroyChapter'])->name('anisenso-courses.chapters.destroy')->middleware('auth');
Route::put('/anisenso-courses-chapters-order', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'updateChapterOrder'])->name('anisenso-courses.chapters.order')->middleware('auth');

// Ani-Senso Course Topics routes
Route::get('/anisenso-courses-topics', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'courseTopics'])->name('anisenso-courses-topics')->middleware('auth');
Route::get('/anisenso-courses-all-topics', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'courseAllTopics'])->name('anisenso-courses.all-topics')->middleware('auth');
Route::get('/anisenso-courses-topics-add', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'addTopic'])->name('anisenso-courses-topics-add')->middleware('auth');
Route::get('/anisenso-courses-topics-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'editTopic'])->name('anisenso-courses-topics-edit')->middleware('auth');
Route::get('/anisenso-courses-topics-resources', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'topicResources'])->name('anisenso-courses-topics-resources')->middleware('auth');
Route::post('/anisenso-courses-topics-resources-upload', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'uploadResource'])->name('anisenso-courses-topics-resources.upload')->middleware('auth');

// Ani-Senso Course Access Tags routes
Route::get('/anisenso-courses-tags', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseTagsController::class, 'index'])->name('anisenso-courses-tags')->middleware('auth');
Route::get('/anisenso-courses-tags-add', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseTagsController::class, 'create'])->name('anisenso-courses-tags.create')->middleware('auth');
Route::post('/anisenso-courses-tags', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseTagsController::class, 'store'])->name('anisenso-courses-tags.store')->middleware('auth');
Route::get('/anisenso-courses-tags-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseTagsController::class, 'edit'])->name('anisenso-courses-tags.edit')->middleware('auth');
Route::put('/anisenso-courses-tags', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseTagsController::class, 'update'])->name('anisenso-courses-tags.update')->middleware('auth');
Route::delete('/anisenso-courses-tags', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseTagsController::class, 'destroy'])->name('anisenso-courses-tags.destroy')->middleware('auth');
Route::put('/anisenso-courses-topics-resources-order', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'updateResourceOrder'])->name('anisenso-courses-topics-resources.order')->middleware('auth');
Route::post('/anisenso-courses-topics', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'storeTopic'])->name('anisenso-courses-topics.store')->middleware('auth');
Route::put('/anisenso-courses-topics', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'updateTopic'])->name('anisenso-courses-topics.update')->middleware('auth');
Route::delete('/anisenso-courses-topics', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'destroyTopic'])->name('anisenso-courses-topics.destroy')->middleware('auth');
Route::put('/anisenso-topics-order', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'updateTopicOrder'])->name('anisenso-topics.order')->middleware('auth');

// Ani-Senso Course Students routes
Route::get('/anisenso-courses-students', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'getStudents'])->name('anisenso-courses.students')->middleware('auth');
Route::get('/anisenso-courses-students-search', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'searchAvailableStudents'])->name('anisenso-courses.students.search')->middleware('auth');
Route::post('/anisenso-courses-students-enroll', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'enrollStudent'])->name('anisenso-courses.students.enroll')->middleware('auth');
Route::get('/anisenso-courses-enrollments', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'getEnrollment'])->name('anisenso-courses.enrollments.get')->middleware('auth');
Route::put('/anisenso-courses-enrollments', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'updateEnrollment'])->name('anisenso-courses.enrollments.update')->middleware('auth');
Route::delete('/anisenso-courses-enrollments', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'removeStudent'])->name('anisenso-courses.enrollments.delete')->middleware('auth');
Route::post('/anisenso-courses-enrollments-reset-progress', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'resetProgress'])->name('anisenso-courses.enrollments.reset-progress')->middleware('auth');
Route::post('/anisenso-courses-students-send-password-reset', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseStudentsController::class, 'sendPasswordResetEmail'])->name('anisenso-courses.students.send-password-reset')->middleware('auth');

// Ani-Senso Course Audit routes
Route::get('/anisenso-courses-audit', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseAuditController::class, 'getAuditLogs'])->name('anisenso-courses.audit')->middleware('auth');
Route::get('/anisenso-courses-audit-users', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseAuditController::class, 'getUsers'])->name('anisenso-courses.audit.users')->middleware('auth');

// Ani-Senso Course Reviews routes
Route::get('/anisenso-courses-reviews', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseReviewsController::class, 'getReviews'])->name('anisenso-courses.reviews')->middleware('auth');
Route::delete('/anisenso-courses-reviews', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseReviewsController::class, 'deleteReview'])->name('anisenso-courses.reviews.delete')->middleware('auth');
Route::put('/anisenso-courses-reviews-approval', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseReviewsController::class, 'toggleApproval'])->name('anisenso-courses.reviews.approval')->middleware('auth');
Route::put('/anisenso-courses-reviews-featured', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseReviewsController::class, 'toggleFeatured'])->name('anisenso-courses.reviews.featured')->middleware('auth');
Route::post('/anisenso-courses-reviews-reply', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseReviewsController::class, 'addReply'])->name('anisenso-courses.reviews.reply')->middleware('auth');
Route::delete('/anisenso-courses-review-replies', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseReviewsController::class, 'deleteReply'])->name('anisenso-courses.reviews.reply.delete')->middleware('auth');

// Ani-Senso Course Settings routes
Route::get('/anisenso-courses-settings', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseSettingsController::class, 'getSettings'])->name('anisenso-courses.settings')->middleware('auth');
Route::put('/anisenso-courses-settings-course-flow', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseSettingsController::class, 'updateCourseFlow'])->name('anisenso-courses.settings.course-flow')->middleware('auth');

// Ani-Senso Course Certificate routes
Route::get('/anisenso-courses-certificate-designer', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'designer'])->name('anisenso-courses.certificate.designer')->middleware('auth');
Route::get('/anisenso-courses-certificate', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'getTemplate'])->name('anisenso-courses.certificate.get')->middleware('auth');
Route::put('/anisenso-courses-certificate', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'saveTemplate'])->name('anisenso-courses.certificate.save')->middleware('auth');
Route::post('/anisenso-courses-certificate-background', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'uploadBackground'])->name('anisenso-courses.certificate.background')->middleware('auth');
Route::delete('/anisenso-courses-certificate-background', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'removeBackground'])->name('anisenso-courses.certificate.background.remove')->middleware('auth');
Route::post('/anisenso-courses-certificate-assets', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'uploadAsset'])->name('anisenso-courses.certificate.assets.upload')->middleware('auth');
Route::get('/anisenso-courses-certificate-assets', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'getAssets'])->name('anisenso-courses.certificate.assets')->middleware('auth');
Route::delete('/anisenso-courses-certificate-assets', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'deleteAsset'])->name('anisenso-courses.certificate.assets.delete')->middleware('auth');
Route::put('/anisenso-courses-certificate-toggle-status', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseCertificatesController::class, 'toggleStatus'])->name('anisenso-courses.certificate.toggle-status')->middleware('auth');

// Image upload route for TinyMCE
Route::post('/upload-image', [App\Http\Controllers\aniSensoAdmin\AniSensoCourseController::class, 'uploadImage'])->name('upload-image')->middleware('auth');

// Ani-Senso Website Pages
Route::get('/anisenso-website-pages', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'index'])->name('anisenso-website-pages')->middleware('auth');
Route::get('/anisenso-website-pages-add', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'create'])->name('anisenso-website-pages.create')->middleware('auth');
Route::post('/anisenso-website-pages', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'store'])->name('anisenso-website-pages.store')->middleware('auth');
Route::get('/anisenso-website-pages-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'edit'])->name('anisenso-website-pages.edit')->middleware('auth');
Route::put('/anisenso-website-pages', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'update'])->name('anisenso-website-pages.update')->middleware('auth');
Route::delete('/anisenso-website-pages', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'destroy'])->name('anisenso-website-pages.destroy')->middleware('auth');
Route::post('/anisenso-website-pages-toggle-status', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'toggleStatus'])->name('anisenso-website-pages.toggle-status')->middleware('auth');
Route::post('/anisenso-website-pages-update-order', [App\Http\Controllers\aniSensoAdmin\AniSensoWebsitePagesController::class, 'updateOrder'])->name('anisenso-website-pages.update-order')->middleware('auth');

// Ani-Senso Homepage Settings
Route::get('/anisenso-homepage-settings', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'index'])->name('anisenso-homepage-settings')->middleware('auth');
Route::get('/anisenso-homepage-settings-section', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'getSectionData'])->name('anisenso-homepage-settings.section.data')->middleware('auth');
Route::put('/anisenso-homepage-settings-section', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'updateSection'])->name('anisenso-homepage-settings.section.update')->middleware('auth');
Route::post('/anisenso-homepage-settings-section-image', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'uploadSectionImage'])->name('anisenso-homepage-settings.section.image')->middleware('auth');
Route::post('/anisenso-homepage-settings-section-items', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'storeItem'])->name('anisenso-homepage-settings.items.store')->middleware('auth');
Route::put('/anisenso-homepage-settings-items', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'updateItem'])->name('anisenso-homepage-settings.items.update')->middleware('auth');
Route::post('/anisenso-homepage-settings-items-image', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'uploadItemImage'])->name('anisenso-homepage-settings.items.image')->middleware('auth');
Route::put('/anisenso-homepage-settings-items-extra', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'updateItemExtra'])->name('anisenso-homepage-settings.items.extra')->middleware('auth');
Route::post('/anisenso-homepage-settings-items-reorder', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'reorderItems'])->name('anisenso-homepage-settings.items.reorder')->middleware('auth');
Route::delete('/anisenso-homepage-settings-items', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'deleteItem'])->name('anisenso-homepage-settings.items.delete')->middleware('auth');
Route::post('/anisenso-homepage-settings-sections-reorder', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'reorderSections'])->name('anisenso-homepage-settings.sections.reorder')->middleware('auth');
Route::post('/anisenso-homepage-settings-toggle', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'toggleSection'])->name('anisenso-homepage-settings.toggle')->middleware('auth');
Route::post('/anisenso-homepage-settings-upload-slide', [App\Http\Controllers\aniSensoAdmin\AniSensoHomepageSettingsController::class, 'uploadSlide'])->name('anisenso-homepage-settings.upload-slide')->middleware('auth');

// Ani-Senso Blog routes
Route::get('/anisenso-blogs', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'index'])->name('anisenso-blogs')->middleware('auth');
Route::get('/anisenso-blogs-add', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'create'])->name('anisenso-blogs.create')->middleware('auth');
Route::post('/anisenso-blogs', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'store'])->name('anisenso-blogs.store')->middleware('auth');
Route::get('/anisenso-blogs-edit', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'edit'])->name('anisenso-blogs.edit')->middleware('auth');
Route::put('/anisenso-blogs', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'update'])->name('anisenso-blogs.update')->middleware('auth');
Route::delete('/anisenso-blogs', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'destroy'])->name('anisenso-blogs.destroy')->middleware('auth');
Route::post('/anisenso-blogs-toggle-featured', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'toggleFeatured'])->name('anisenso-blogs.toggle-featured')->middleware('auth');
Route::patch('/anisenso-blogs-status', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'updateStatus'])->name('anisenso-blogs.update-status')->middleware('auth');
Route::delete('/anisenso-blogs-image', [App\Http\Controllers\aniSensoAdmin\BlogsController::class, 'removeImage'])->name('anisenso-blogs.remove-image')->middleware('auth');

// Ani-Senso Chat Support
Route::get('/anisenso-website-chat-support', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'index'])->name('anisenso-website-chat-support')->middleware('auth');
Route::get('/anisenso-website-chat-support-conversations', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'getConversations'])->name('anisenso-website-chat-support.conversations')->middleware('auth');
Route::get('/anisenso-website-chat-support-messages', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'getMessages'])->name('anisenso-website-chat-support.messages')->middleware('auth');
Route::post('/anisenso-website-chat-support-send', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'sendMessage'])->name('anisenso-website-chat-support.send')->middleware('auth');
Route::post('/anisenso-website-chat-support-close', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'closeConversation'])->name('anisenso-website-chat-support.close')->middleware('auth');
Route::post('/anisenso-website-chat-support-reopen', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'reopenConversation'])->name('anisenso-website-chat-support.reopen')->middleware('auth');
Route::delete('/anisenso-website-chat-support', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'destroy'])->name('anisenso-website-chat-support.destroy')->middleware('auth');

// Testimonials
Route::get('/anisenso-website-testimonials', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'index'])->name('anisenso-website-testimonials')->middleware('auth');
Route::get('/anisenso-website-testimonials-list-for-picker', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'listForPicker'])->name('anisenso-website-testimonials.picker')->middleware('auth');
Route::post('/anisenso-website-testimonials-add-to-homepage', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'addToHomepage'])->name('anisenso-website-testimonials.add-to-homepage')->middleware('auth');
Route::post('/anisenso-website-testimonials', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'store'])->name('anisenso-website-testimonials.store')->middleware('auth');
Route::put('/anisenso-website-testimonials', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'update'])->name('anisenso-website-testimonials.update')->middleware('auth');
Route::delete('/anisenso-website-testimonials', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'destroy'])->name('anisenso-website-testimonials.destroy')->middleware('auth');
Route::post('/anisenso-website-testimonials-toggle', [App\Http\Controllers\aniSensoAdmin\TestimonialsController::class, 'toggleActive'])->name('anisenso-website-testimonials.toggle')->middleware('auth');
Route::post('/anisenso-website-chat-support-settings', [App\Http\Controllers\aniSensoAdmin\AniSensoChatSupportController::class, 'saveSettings'])->name('anisenso-website-chat-support.settings')->middleware('auth');

/*
|--------------------------------------------------------------------------
| Ani-Senso :: Schedule Manager
| IDs are passed via query string (?id=X or ?scheduleId=X&id=Y) — no
| path parameters anywhere.
|--------------------------------------------------------------------------
*/

// Cropping Schedules (main CRUD)
Route::get('/anisenso-schedule-manager',          [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CroppingScheduleController::class, 'index'])->name('anisenso-schedule-manager.index')->middleware('auth');
Route::get('/anisenso-schedule-manager-create',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CroppingScheduleController::class, 'create'])->name('anisenso-schedule-manager.create')->middleware('auth');
Route::post('/anisenso-schedule-manager-store',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CroppingScheduleController::class, 'store'])->name('anisenso-schedule-manager.store')->middleware('auth');
Route::get('/anisenso-schedule-manager-setup',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CroppingScheduleController::class, 'setup'])->name('anisenso-schedule-manager.setup')->middleware('auth');
Route::put('/anisenso-schedule-manager-update',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CroppingScheduleController::class, 'update'])->name('anisenso-schedule-manager.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-delete',[App\Http\Controllers\aniSensoAdmin\ScheduleManager\CroppingScheduleController::class, 'destroy'])->name('anisenso-schedule-manager.destroy')->middleware('auth');

// Live sync — polled by open setup pages to detect other users' changes + presence
Route::get('/anisenso-schedule-manager-sync-status', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\SyncController::class, 'status'])->name('anisenso-schedule-manager.sync-status')->middleware('auth');


// Notes — the client's Notes module, over its three shelves
Route::get('/anisenso-schedule-manager-notes-data',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\NoteController::class, 'data'])->name('anisenso-schedule-manager.notes.data')->middleware('auth');
Route::get('/anisenso-schedule-manager-notes-one',       [App\Http\Controllers\aniSensoAdmin\ScheduleManager\NoteController::class, 'show'])->name('anisenso-schedule-manager.notes.show')->middleware('auth');
Route::post('/anisenso-schedule-manager-notes-store',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\NoteController::class, 'store'])->name('anisenso-schedule-manager.notes.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-notes-update',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\NoteController::class, 'update'])->name('anisenso-schedule-manager.notes.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-notes-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\NoteController::class, 'destroy'])->name('anisenso-schedule-manager.notes.delete')->middleware('auth');

// Gallery — the client's pictures and the albums they sorted them into
Route::get('/anisenso-schedule-manager-gallery-data',           [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GalleryController::class, 'data'])->name('anisenso-schedule-manager.gallery.data')->middleware('auth');
Route::post('/anisenso-schedule-manager-gallery-album-save',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GalleryController::class, 'albumSave'])->name('anisenso-schedule-manager.gallery.album.save')->middleware('auth');
Route::delete('/anisenso-schedule-manager-gallery-album-delete',[App\Http\Controllers\aniSensoAdmin\ScheduleManager\GalleryController::class, 'albumDestroy'])->name('anisenso-schedule-manager.gallery.album.delete')->middleware('auth');
Route::post('/anisenso-schedule-manager-gallery-image-store',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GalleryController::class, 'imageStore'])->name('anisenso-schedule-manager.gallery.image.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-gallery-image-update',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GalleryController::class, 'imageUpdate'])->name('anisenso-schedule-manager.gallery.image.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-gallery-image-delete',[App\Http\Controllers\aniSensoAdmin\ScheduleManager\GalleryController::class, 'imageDestroy'])->name('anisenso-schedule-manager.gallery.image.delete')->middleware('auth');

// Inventory — what the farm holds; on hand is the sum of the movements
Route::get('/anisenso-schedule-manager-inventory-data',           [App\Http\Controllers\aniSensoAdmin\ScheduleManager\InventoryController::class, 'data'])->name('anisenso-schedule-manager.inventory.data')->middleware('auth');
Route::post('/anisenso-schedule-manager-inventory-item-save',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\InventoryController::class, 'itemSave'])->name('anisenso-schedule-manager.inventory.item.save')->middleware('auth');
Route::delete('/anisenso-schedule-manager-inventory-item-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\InventoryController::class, 'itemDestroy'])->name('anisenso-schedule-manager.inventory.item.delete')->middleware('auth');
Route::post('/anisenso-schedule-manager-inventory-move',          [App\Http\Controllers\aniSensoAdmin\ScheduleManager\InventoryController::class, 'move'])->name('anisenso-schedule-manager.inventory.move')->middleware('auth');
Route::delete('/anisenso-schedule-manager-inventory-move-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\InventoryController::class, 'moveDestroy'])->name('anisenso-schedule-manager.inventory.move.delete')->middleware('auth');

// The season's own records: the maps drawn on it, the drawings made on it,
// and the threads asked about it

/* The season's map: the live canvas the client draws on, and the named
   saves made from it. Same rows the farmer app writes. */
Route::get('/anisenso-schedule-manager-map', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'objects'])->name('anisenso-schedule-manager.map.objects')->middleware('auth');
Route::post('/anisenso-schedule-manager-map-push', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'push'])->name('anisenso-schedule-manager.map.push')->middleware('auth');
Route::post('/anisenso-schedule-manager-map-update', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'update'])->name('anisenso-schedule-manager.map.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-map-remove', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'remove'])->name('anisenso-schedule-manager.map.remove')->middleware('auth');
Route::post('/anisenso-schedule-manager-map-clear', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'clear'])->name('anisenso-schedule-manager.map.clear')->middleware('auth');
Route::get('/anisenso-schedule-manager-map-saves', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'saves'])->name('anisenso-schedule-manager.map.saves')->middleware('auth');
Route::post('/anisenso-schedule-manager-map-save', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'saveMap'])->name('anisenso-schedule-manager.map.save')->middleware('auth');
Route::post('/anisenso-schedule-manager-map-load', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'loadSave'])->name('anisenso-schedule-manager.map.load')->middleware('auth');
Route::get('/anisenso-schedule-manager-map-basemap', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'basemap'])->name('anisenso-schedule-manager.map.basemap')->middleware('auth');
Route::get('/anisenso-schedule-manager-map-places', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MapController::class, 'places'])->name('anisenso-schedule-manager.map.places')->middleware(['auth', 'throttle:30,1']);

Route::get('/anisenso-schedule-manager-records-maps',              [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'maps'])->name('anisenso-schedule-manager.records.maps')->middleware('auth');
Route::get('/anisenso-schedule-manager-records-map-one',           [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'mapShow'])->name('anisenso-schedule-manager.records.map.show')->middleware('auth');
Route::put('/anisenso-schedule-manager-records-map-save',          [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'mapSave'])->name('anisenso-schedule-manager.records.map.save')->middleware('auth');
Route::put('/anisenso-schedule-manager-records-map-rename',        [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'mapRename'])->name('anisenso-schedule-manager.records.map.rename')->middleware('auth');
Route::delete('/anisenso-schedule-manager-records-map-delete',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'mapDestroy'])->name('anisenso-schedule-manager.records.map.delete')->middleware('auth');
Route::get('/anisenso-schedule-manager-records-drawings',          [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'drawings'])->name('anisenso-schedule-manager.records.drawings')->middleware('auth');

/* Opening a client's drawing in the pad, and putting the changed one back. */
Route::get('/anisenso-schedule-manager-records-drawing-one',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DrawController::class, 'one'])->name('anisenso-schedule-manager.records.drawing.show')->middleware('auth');
Route::get('/anisenso-schedule-manager-records-drawing-image',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DrawController::class, 'picture'])->name('anisenso-schedule-manager.records.drawing.image')->middleware('auth');
Route::post('/anisenso-schedule-manager-records-drawing-save',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DrawController::class, 'save'])->name('anisenso-schedule-manager.records.drawing.save')->middleware('auth');

Route::delete('/anisenso-schedule-manager-records-drawing-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'drawingDestroy'])->name('anisenso-schedule-manager.records.drawing.delete')->middleware('auth');
Route::get('/anisenso-schedule-manager-records-ai',                [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'ai'])->name('anisenso-schedule-manager.records.ai')->middleware('auth');
Route::get('/anisenso-schedule-manager-records-ai-one',            [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'aiShow'])->name('anisenso-schedule-manager.records.ai.show')->middleware('auth');
Route::put('/anisenso-schedule-manager-records-ai-rename',         [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'aiRename'])->name('anisenso-schedule-manager.records.ai.rename')->middleware('auth');
Route::delete('/anisenso-schedule-manager-records-ai-delete',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'aiDestroy'])->name('anisenso-schedule-manager.records.ai.delete')->middleware('auth');
Route::post('/anisenso-schedule-manager-records-ai-reply',        [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ClientRecordController::class, 'aiReply'])->name('anisenso-schedule-manager.records.ai.reply')->middleware('auth');

// The post-harvest reports the client saved, as against the costings this
// app computes next door
Route::get('/anisenso-schedule-manager-saved-reports-data',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\SavedReportController::class, 'data'])->name('anisenso-schedule-manager.saved-reports.data')->middleware('auth');
Route::delete('/anisenso-schedule-manager-saved-reports-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\SavedReportController::class, 'destroy'])->name('anisenso-schedule-manager.saved-reports.delete')->middleware('auth');

// Documentation entries — the typed, tagged documents the client's
// Documentation module actually holds
Route::get('/anisenso-schedule-manager-doc-entries-data',       [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DocEntryController::class, 'data'])->name('anisenso-schedule-manager.doc-entries.data')->middleware('auth');
Route::post('/anisenso-schedule-manager-doc-entries-save',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DocEntryController::class, 'save'])->name('anisenso-schedule-manager.doc-entries.save')->middleware('auth');
Route::delete('/anisenso-schedule-manager-doc-entries-delete',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DocEntryController::class, 'destroy'])->name('anisenso-schedule-manager.doc-entries.delete')->middleware('auth');
Route::post('/anisenso-schedule-manager-doc-entries-tag-save',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DocEntryController::class, 'tagSave'])->name('anisenso-schedule-manager.doc-entries.tag.save')->middleware('auth');
Route::delete('/anisenso-schedule-manager-doc-entries-tag-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\DocEntryController::class, 'tagDestroy'])->name('anisenso-schedule-manager.doc-entries.tag.delete')->middleware('auth');

// Lots
Route::post('/anisenso-schedule-manager-lots-store',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\LotController::class, 'store'])->name('anisenso-schedule-manager.lots.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-lots-update',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\LotController::class, 'update'])->name('anisenso-schedule-manager.lots.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-lots-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\LotController::class, 'destroy'])->name('anisenso-schedule-manager.lots.destroy')->middleware('auth');

// Workers
Route::post('/anisenso-schedule-manager-workers-store',       [App\Http\Controllers\aniSensoAdmin\ScheduleManager\WorkerController::class, 'store'])->name('anisenso-schedule-manager.workers.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-workers-update',       [App\Http\Controllers\aniSensoAdmin\ScheduleManager\WorkerController::class, 'update'])->name('anisenso-schedule-manager.workers.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-workers-delete',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\WorkerController::class, 'destroy'])->name('anisenso-schedule-manager.workers.destroy')->middleware('auth');
Route::get('/anisenso-schedule-manager-workers-rules',        [App\Http\Controllers\aniSensoAdmin\ScheduleManager\WorkerController::class, 'rules'])->name('anisenso-schedule-manager.workers.rules')->middleware('auth');
Route::post('/anisenso-schedule-manager-workers-rules-save',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\WorkerController::class, 'saveRules'])->name('anisenso-schedule-manager.workers.rules.save')->middleware('auth');

// Protocol
Route::post('/anisenso-schedule-manager-protocol-save',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ProtocolController::class, 'save'])->name('anisenso-schedule-manager.protocol.save')->middleware('auth');
Route::get('/anisenso-schedule-manager-protocol-download',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ProtocolController::class, 'download'])->name('anisenso-schedule-manager.protocol.download')->middleware('auth');

// Attachments (schedule-level reference images / PDFs)
Route::post('/anisenso-schedule-manager-attachments-store',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\AttachmentController::class, 'store'])->name('anisenso-schedule-manager.attachments.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-attachments-update',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\AttachmentController::class, 'update'])->name('anisenso-schedule-manager.attachments.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-attachments-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\AttachmentController::class, 'destroy'])->name('anisenso-schedule-manager.attachments.destroy')->middleware('auth');

// Critical Rules (schedule-level reminder list)
Route::post('/anisenso-schedule-manager-critical-rules-store',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CriticalRuleController::class, 'store'])->name('anisenso-schedule-manager.critical-rules.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-critical-rules-update',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CriticalRuleController::class, 'update'])->name('anisenso-schedule-manager.critical-rules.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-critical-rules-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CriticalRuleController::class, 'destroy'])->name('anisenso-schedule-manager.critical-rules.destroy')->middleware('auth');
Route::post('/anisenso-schedule-manager-critical-rules-reorder',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CriticalRuleController::class, 'reorder'])->name('anisenso-schedule-manager.critical-rules.reorder')->middleware('auth');

// Activities
Route::post('/anisenso-schedule-manager-activities-store',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'store'])->name('anisenso-schedule-manager.activities.store')->middleware('auth');
Route::get('/anisenso-schedule-manager-activities-show',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'show'])->name('anisenso-schedule-manager.activities.show')->middleware('auth');
Route::put('/anisenso-schedule-manager-activities-update',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'update'])->name('anisenso-schedule-manager.activities.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-activities-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'destroy'])->name('anisenso-schedule-manager.activities.destroy')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-image-upload', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'uploadImage'])->name('anisenso-schedule-manager.activities.image-upload')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-toggle-hidden', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'toggleHidden'])->name('anisenso-schedule-manager.activities.toggle-hidden')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-toggle-done', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'toggleDone'])->name('anisenso-schedule-manager.activities.toggle-done')->middleware('auth');
// Progress markers — "where I left off" bookmarks in the activities timeline
// --- Reading the season: what is missing, what the crop is doing, what the sky will do
Route::get('/anisenso-schedule-manager-notice',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'notice'])->name('anisenso-schedule-manager.notice')->middleware('auth');
Route::get('/anisenso-schedule-manager-growth',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'growth'])->name('anisenso-schedule-manager.growth')->middleware('auth');
Route::get('/anisenso-schedule-manager-weather', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'weather'])->name('anisenso-schedule-manager.weather')->middleware('auth');

Route::get('/anisenso-schedule-manager-harvest', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'harvest'])->name('anisenso-schedule-manager.harvest')->middleware('auth');
Route::get('/anisenso-schedule-manager-harvest-one',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\PostHarvestController::class, 'show'])->name('anisenso-schedule-manager.harvest.show')->middleware('auth');
Route::post('/anisenso-schedule-manager-harvest-save', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\PostHarvestController::class, 'save'])->name('anisenso-schedule-manager.harvest.save')->middleware('auth');
Route::delete('/anisenso-schedule-manager-harvest-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'harvestDestroy'])->name('anisenso-schedule-manager.harvest.delete')->middleware('auth');
Route::get('/anisenso-schedule-manager-share',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'share'])->name('anisenso-schedule-manager.share')->middleware('auth');
Route::post('/anisenso-schedule-manager-share-create', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ScheduleInsightController::class, 'shareCreate'])->name('anisenso-schedule-manager.share.create')->middleware('auth');

Route::post('/anisenso-schedule-manager-markers-save',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MarkerController::class, 'save'])->name('anisenso-schedule-manager.markers.save')->middleware('auth');
Route::post('/anisenso-schedule-manager-markers-move',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MarkerController::class, 'move'])->name('anisenso-schedule-manager.markers.move')->middleware('auth');
Route::delete('/anisenso-schedule-manager-markers-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\MarkerController::class, 'destroy'])->name('anisenso-schedule-manager.markers.destroy')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-duplicate',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'duplicate'])->name('anisenso-schedule-manager.activities.duplicate')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-set-date',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'setDate'])->name('anisenso-schedule-manager.activities.set-date')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-reorder',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'reorder'])->name('anisenso-schedule-manager.activities.reorder')->middleware('auth');
Route::get('/anisenso-schedule-manager-activities-export',    [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'export'])->name('anisenso-schedule-manager.activities.export')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-restore',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'restore'])->name('anisenso-schedule-manager.activities.restore')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-to-draft',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'toDraft'])->name('anisenso-schedule-manager.activities.to-draft')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-from-draft', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'fromDraft'])->name('anisenso-schedule-manager.activities.from-draft')->middleware('auth');
Route::get('/anisenso-schedule-manager-activities-drafts',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'listDrafts'])->name('anisenso-schedule-manager.activities.drafts')->middleware('auth');
Route::get('/anisenso-schedule-manager-activities-labor',      [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'laborSummary'])->name('anisenso-schedule-manager.activities.labor')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-date-note-save',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'saveDateNote'])->name('anisenso-schedule-manager.activities.date-note.save')->middleware('auth');
Route::delete('/anisenso-schedule-manager-activities-date-note-delete', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'deleteDateNote'])->name('anisenso-schedule-manager.activities.date-note.delete')->middleware('auth');
Route::post('/anisenso-schedule-manager-activities-date-note-move', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'moveDateNote'])->name('anisenso-schedule-manager.activities.date-note.move')->middleware('auth');
Route::get('/anisenso-schedule-manager-worker-presentation',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'workerPresentation'])->name('anisenso-schedule-manager.worker-presentation')->middleware('auth');
Route::get('/anisenso-schedule-manager-worker-presentation-pdf', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'workerPresentationPdf'])->name('anisenso-schedule-manager.worker-presentation.pdf')->middleware('auth');
Route::get('/anisenso-schedule-manager-card-viewer',              [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityController::class, 'cardViewer'])->name('anisenso-schedule-manager.card-viewer')->middleware('auth');

// Activity Versions (sub-tabs inside the Activities panel — branches of the schedule)
Route::get('/anisenso-schedule-manager-activity-versions',            [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityVersionController::class, 'index'])->name('anisenso-schedule-manager.activity-versions.index')->middleware('auth');
Route::post('/anisenso-schedule-manager-activity-versions-store',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityVersionController::class, 'store'])->name('anisenso-schedule-manager.activity-versions.store')->middleware('auth');
Route::put('/anisenso-schedule-manager-activity-versions-update',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityVersionController::class, 'update'])->name('anisenso-schedule-manager.activity-versions.update')->middleware('auth');
Route::delete('/anisenso-schedule-manager-activity-versions-delete',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityVersionController::class, 'destroy'])->name('anisenso-schedule-manager.activity-versions.destroy')->middleware('auth');
Route::post('/anisenso-schedule-manager-activity-versions-set-active',[App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityVersionController::class, 'setActive'])->name('anisenso-schedule-manager.activity-versions.set-active')->middleware('auth');
Route::post('/anisenso-schedule-manager-activity-versions-global-note',[App\Http\Controllers\aniSensoAdmin\ScheduleManager\ActivityVersionController::class, 'setGlobalNote'])->name('anisenso-schedule-manager.activity-versions.global-note')->middleware('auth');

// Calendar Generation
Route::get('/anisenso-schedule-manager-generate',       [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GenerationController::class, 'form'])->name('anisenso-schedule-manager.generate.form')->middleware('auth');
Route::post('/anisenso-schedule-manager-generate-run', [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GenerationController::class, 'generate'])->name('anisenso-schedule-manager.generate.run')->middleware('auth');
Route::post('/anisenso-schedule-manager-regenerate',   [App\Http\Controllers\aniSensoAdmin\ScheduleManager\GenerationController::class, 'regenerate'])->name('anisenso-schedule-manager.generate.regenerate')->middleware('auth');

// Calendar (generated events)
Route::get('/anisenso-schedule-manager-calendar',                  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CalendarController::class, 'index'])->name('anisenso-schedule-manager.calendar')->middleware('auth');
Route::get('/anisenso-schedule-manager-calendar-events',           [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CalendarController::class, 'events'])->name('anisenso-schedule-manager.calendar.events')->middleware('auth');
Route::put('/anisenso-schedule-manager-calendar-event-update',     [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CalendarController::class, 'updateEvent'])->name('anisenso-schedule-manager.calendar.event.update')->middleware('auth');
Route::post('/anisenso-schedule-manager-calendar-event-complete',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\CalendarController::class, 'completeEvent'])->name('anisenso-schedule-manager.calendar.event.complete')->middleware('auth');
Route::post('/anisenso-schedule-manager-calendar-event-uncomplete',[App\Http\Controllers\aniSensoAdmin\ScheduleManager\CalendarController::class, 'uncompleteEvent'])->name('anisenso-schedule-manager.calendar.event.uncomplete')->middleware('auth');

// Reports
Route::get('/anisenso-schedule-manager-reports',       [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ReportController::class, 'index'])->name('anisenso-schedule-manager.reports')->middleware('auth');
Route::get('/anisenso-schedule-manager-reports-data',  [App\Http\Controllers\aniSensoAdmin\ScheduleManager\ReportController::class, 'data'])->name('anisenso-schedule-manager.reports.data')->middleware('auth');

// AniSystem Clients (paying subscribers of the AniSystem SaaS)
Route::get('/anisenso-clients', [App\Http\Controllers\aniSensoAdmin\AnisystemClientsController::class, 'index'])->name('anisenso-clients.index')->middleware('auth');
Route::get('/anisenso-clients-data', [App\Http\Controllers\aniSensoAdmin\AnisystemClientsController::class, 'data'])->name('anisenso-clients.data')->middleware('auth');
Route::put('/anisenso-clients-suspend', [App\Http\Controllers\aniSensoAdmin\AnisystemClientsController::class, 'suspend'])->name('anisenso-clients.suspend')->middleware('auth');
Route::put('/anisenso-clients-unsuspend', [App\Http\Controllers\aniSensoAdmin\AnisystemClientsController::class, 'unsuspend'])->name('anisenso-clients.unsuspend')->middleware('auth');
Route::put('/anisenso-clients-cancel', [App\Http\Controllers\aniSensoAdmin\AnisystemClientsController::class, 'cancel'])->name('anisenso-clients.cancel')->middleware('auth');

Route::post('/anisenso-clients-ai-credits', [App\Http\Controllers\aniSensoAdmin\AnisystemClientsController::class, 'adjustCredits'])->name('anisenso-clients.ai-credits')->middleware('auth');

// AniSystem Workers (logins a client granted to the people working their farm)

// AniSystem AI (provider, prompt, avatar, credit pricing and packs)
Route::get('/anisenso-ai-settings', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'index'])->name('anisenso-ai-settings.index')->middleware('auth');
Route::post('/anisenso-ai-settings', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'save'])->name('anisenso-ai-settings.save')->middleware('auth');
Route::post('/anisenso-ai-settings-avatar', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'uploadAvatar'])->name('anisenso-ai-settings.avatar')->middleware('auth');
Route::post('/anisenso-ai-settings-packs', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'savePacks'])->name('anisenso-ai-settings.packs')->middleware('auth');
Route::post('/anisenso-ai-settings-prices', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'savePrices'])->name('anisenso-ai-settings.prices')->middleware('auth');
Route::post('/anisenso-ai-settings-usd', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'saveUsd'])->name('anisenso-ai-settings.usd')->middleware('auth');
Route::post('/anisenso-ai-settings-addons', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'saveAddons'])->name('anisenso-ai-settings.addons')->middleware('auth');
Route::post('/anisenso-ai-settings-pricing', [App\Http\Controllers\aniSensoAdmin\AnisystemAiSettingsController::class, 'savePricing'])->name('anisenso-ai-settings.pricing')->middleware('auth');

// AniSystem ads: what the free plan's slots carry, and whether they carry anything.
Route::get('/anisenso-ads', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'index'])->name('anisenso-ads.index')->middleware('auth');
Route::post('/anisenso-ads-settings', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'saveSettings'])->name('anisenso-ads.settings')->middleware('auth');
Route::get('/anisenso-ads-create', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'create'])->name('anisenso-ads.create')->middleware('auth');
Route::post('/anisenso-ads', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'store'])->name('anisenso-ads.store')->middleware('auth');
Route::get('/anisenso-ads-edit', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'edit'])->name('anisenso-ads.edit')->middleware('auth');
Route::put('/anisenso-ads', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'update'])->name('anisenso-ads.update')->middleware('auth');
Route::delete('/anisenso-ads', [App\Http\Controllers\aniSensoAdmin\AnisystemAdsController::class, 'destroy'])->name('anisenso-ads.destroy')->middleware('auth');
// AniSystem > Search indexing: whether search engines may index anee.io's public site.
// What Anee looked up online and anee.io kept (2026-10-18, learn once): the varieties and the products, to see, correct, review and retire.
Route::get('/anisenso-learned', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'index'])->name('anisenso-learned.index')->middleware('auth');
Route::get('/anisenso-learned-variety', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'variety'])->name('anisenso-learned.variety')->middleware('auth');
Route::post('/anisenso-learned-variety', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'saveVariety'])->name('anisenso-learned.variety.save')->middleware('auth');
Route::post('/anisenso-learned-variety-act', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'actVariety'])->name('anisenso-learned.variety.act')->middleware('auth');
Route::get('/anisenso-learned-product', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'product'])->name('anisenso-learned.product')->middleware('auth');
Route::post('/anisenso-learned-product', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'saveProduct'])->name('anisenso-learned.product.save')->middleware('auth');
Route::post('/anisenso-learned-product-act', [App\Http\Controllers\aniSensoAdmin\AnisystemLearnedController::class, 'actProduct'])->name('anisenso-learned.product.act')->middleware('auth');

Route::get('/anisenso-seo', [App\Http\Controllers\aniSensoAdmin\AnisystemSeoController::class, 'index'])->name('anisenso-seo.index')->middleware('auth');
Route::post('/anisenso-seo', [App\Http\Controllers\aniSensoAdmin\AnisystemSeoController::class, 'save'])->name('anisenso-seo.save')->middleware('auth');
// anee.io's ads landing page (/start): every word and picture, edited here.
Route::get('/anisenso-landing', [App\Http\Controllers\aniSensoAdmin\AnisystemLandingController::class, 'index'])->name('anisenso-landing.index')->middleware('auth');
Route::post('/anisenso-landing', [App\Http\Controllers\aniSensoAdmin\AnisystemLandingController::class, 'save'])->name('anisenso-landing.save')->middleware('auth');
Route::post('/anisenso-landing-reset', [App\Http\Controllers\aniSensoAdmin\AnisystemLandingController::class, 'reset'])->name('anisenso-landing.reset')->middleware('auth');
// AniSystem > Orders: anee.io purchases paid by hand (GCash, bank, PayPal). Read
// here from the shared database; decided by anee.io through /mother-api/orders.
Route::get('/anisenso-orders', [App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController::class, 'index'])->name('anisenso-orders.index')->middleware('auth');
Route::get('/anisenso-orders-data', [App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController::class, 'data'])->name('anisenso-orders.data')->middleware('auth');
Route::get('/anisenso-orders-one', [App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController::class, 'one'])->name('anisenso-orders.one')->middleware('auth');
Route::get('/anisenso-orders-file', [App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController::class, 'file'])->name('anisenso-orders.file')->middleware('auth');
Route::post('/anisenso-orders-act', [App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController::class, 'act'])->name('anisenso-orders.act')->middleware('auth');
Route::post('/anisenso-orders-settings', [App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController::class, 'saveSettings'])->name('anisenso-orders.settings')->middleware('auth');
// AniSystem > Website pages: anee.io's guides, crop problems, blog and feature
// pages (the shared as_site_pages table), edited in a block builder whose
// preview is anee.io itself.
Route::get('/anisenso-site-pages', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'index'])->name('anisenso-site-pages.index')->middleware('auth');
Route::post('/anisenso-site-pages', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'store'])->name('anisenso-site-pages.store')->middleware('auth');
Route::get('/anisenso-site-pages-build', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'build'])->name('anisenso-site-pages.build')->middleware('auth');
Route::get('/anisenso-site-pages-data', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'data'])->name('anisenso-site-pages.data')->middleware('auth');
Route::get('/anisenso-site-pages-token', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'previewToken'])->name('anisenso-site-pages.token')->middleware('auth');
Route::post('/anisenso-site-pages-save', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'save'])->name('anisenso-site-pages.save')->middleware('auth');
Route::post('/anisenso-site-pages-upload', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'upload'])->name('anisenso-site-pages.upload')->middleware('auth');
Route::post('/anisenso-site-pages-write', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'write'])->name('anisenso-site-pages.write')->middleware('auth');
Route::get('/anisenso-site-pages-write-state', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'writeState'])->name('anisenso-site-pages.write-state')->middleware('auth');
Route::get('/anisenso-site-pages-keywords', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'keywords'])->name('anisenso-site-pages.keywords')->middleware('auth');
// Latest in Agriculture: the RSS feeds anee.io's farm news roundups read, and their log.
// AniSystem > Newsletter (2026-10-17): anee.io's newsletter kit, its questions passed to anee.io with the shared token.
Route::get('/anisenso-newsletter', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsletterController::class, 'index'])->name('anisenso-newsletter.index')->middleware('auth');
Route::get('/anisenso-newsletter-kit/{file}', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsletterController::class, 'kit'])->where('file', 'nl\.js|nl\.css')->name('anisenso-newsletter.kit')->middleware('auth');
Route::match(['get', 'post'], '/anisenso-newsletter-api/{path}', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsletterController::class, 'api'])->where('path', '.*')->name('anisenso-newsletter.api')->middleware('auth');
Route::get('/anisenso-news-feeds', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsFeedsController::class, 'index'])->name('anisenso-news-feeds.index')->middleware('auth');
Route::post('/anisenso-news-feeds', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsFeedsController::class, 'store'])->name('anisenso-news-feeds.store')->middleware('auth');
Route::post('/anisenso-news-feeds-update', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsFeedsController::class, 'update'])->name('anisenso-news-feeds.update')->middleware('auth');
Route::post('/anisenso-news-feeds-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsFeedsController::class, 'destroy'])->name('anisenso-news-feeds.destroy')->middleware('auth');
Route::post('/anisenso-news-feeds-settings', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsFeedsController::class, 'settings'])->name('anisenso-news-feeds.settings')->middleware('auth');
Route::post('/anisenso-news-feeds-run', [App\Http\Controllers\aniSensoAdmin\AnisystemNewsFeedsController::class, 'run'])->name('anisenso-news-feeds.run')->middleware('auth');
// SEO keywords (as_seo_keywords): the list anee.io writes toward, grown here.
Route::get('/anisenso-seo-keywords', [App\Http\Controllers\aniSensoAdmin\AnisystemSeoKeywordsController::class, 'index'])->name('anisenso-seo-keywords.index')->middleware('auth');
Route::post('/anisenso-seo-keywords', [App\Http\Controllers\aniSensoAdmin\AnisystemSeoKeywordsController::class, 'store'])->name('anisenso-seo-keywords.store')->middleware('auth');
Route::post('/anisenso-seo-keywords-import', [App\Http\Controllers\aniSensoAdmin\AnisystemSeoKeywordsController::class, 'import'])->name('anisenso-seo-keywords.import')->middleware('auth');
Route::post('/anisenso-seo-keywords-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemSeoKeywordsController::class, 'destroy'])->name('anisenso-seo-keywords.destroy')->middleware('auth');
Route::post('/anisenso-site-pages-toggle', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'toggle'])->name('anisenso-site-pages.toggle')->middleware('auth');
Route::post('/anisenso-site-pages-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'destroy'])->name('anisenso-site-pages.destroy')->middleware('auth');
Route::post('/anisenso-site-pages-reset', [App\Http\Controllers\aniSensoAdmin\AnisystemSitePagesController::class, 'reset'])->name('anisenso-site-pages.reset')->middleware('auth');
// What the technician has actually been answering: every client thread, the
// personal ones and the Collab Room's team sessions, read-only.
Route::get('/anisenso-ai-conversations-data', [App\Http\Controllers\aniSensoAdmin\AnisystemAiConversationsController::class, 'data'])->name('anisenso-ai-conversations.data')->middleware('auth');
Route::get('/anisenso-ai-conversations', [App\Http\Controllers\aniSensoAdmin\AnisystemAiConversationsController::class, 'show'])->whereNumber('id')->name('anisenso-ai-conversations.show')->middleware('auth');

// Ani-Senso Mail Settings (SMTP groups + email templates)
Route::get('/anisenso-mail-settings', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'index'])->name('anisenso-mail-settings.index')->middleware('auth');
Route::post('/anisenso-mail-settings-smtp', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'saveSmtp'])->name('anisenso-mail-settings.smtp.save')->middleware('auth');
Route::post('/anisenso-mail-settings-smtp-test', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'testSmtp'])->name('anisenso-mail-settings.smtp.test')->middleware('auth');
Route::post('/anisenso-mail-settings-smtp-toggle', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'toggleSmtp'])->name('anisenso-mail-settings.smtp.toggle')->middleware('auth');
Route::get('/anisenso-mail-settings-templates', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'templates'])->name('anisenso-mail-settings.templates')->middleware('auth');
Route::put('/anisenso-mail-settings-templates', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'updateTemplate'])->name('anisenso-mail-settings.templates.update')->middleware('auth');
Route::post('/anisenso-mail-settings-templates-toggle', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'toggleTemplate'])->name('anisenso-mail-settings.templates.toggle')->middleware('auth');
Route::post('/anisenso-mail-settings-templates-test', [App\Http\Controllers\aniSensoAdmin\MailSettingsController::class, 'testTemplate'])->name('anisenso-mail-settings.templates.test')->middleware('auth');

// AniSenso — Community moderation
Route::get('/anisenso-community-plans', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'plans'])->name('anisenso-community.plans')->middleware('auth');
Route::post('/anisenso-community-plans-unpublish', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'unpublishPlan'])->whereNumber('id')->name('anisenso-community.plans.unpublish')->middleware('auth');
Route::delete('/anisenso-community-comments', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deleteComment'])->whereNumber('id')->name('anisenso-community.comments.delete')->middleware('auth');
// What members have reported in the community. The app takes reports and
// changes nothing; the deciding happens here.
Route::get('/anisenso-community-reports', [App\Http\Controllers\aniSensoAdmin\AniSensoReportsController::class, 'index'])->name('anisenso-community.reports')->middleware('auth');
Route::post('/anisenso-community-reports-review', [App\Http\Controllers\aniSensoAdmin\AniSensoReportsController::class, 'review'])->whereNumber('id')->name('anisenso-community.reports.review')->middleware('auth');
Route::post('/anisenso-community-reports-dismiss', [App\Http\Controllers\aniSensoAdmin\AniSensoReportsController::class, 'dismiss'])->whereNumber('id')->name('anisenso-community.reports.dismiss')->middleware('auth');
Route::post('/anisenso-community-reports-remove', [App\Http\Controllers\aniSensoAdmin\AniSensoReportsController::class, 'remove'])->whereNumber('id')->name('anisenso-community.reports.remove')->middleware('auth');
Route::get('/anisenso-community-groups', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'groups'])->name('anisenso-community.groups')->middleware('auth');
Route::delete('/anisenso-community-groups', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deleteGroup'])->whereNumber('id')->name('anisenso-community.groups.delete')->middleware('auth');
Route::delete('/anisenso-community-posts', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deletePost'])->whereNumber('id')->name('anisenso-community.posts.delete')->middleware('auth');
Route::delete('/anisenso-community-replies', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deleteReply'])->whereNumber('id')->name('anisenso-community.replies.delete')->middleware('auth');
// Co-farmers — the handshakes, and the one-sided follows beside them
Route::get('/anisenso-community-cofarmers',       [App\Http\Controllers\aniSensoAdmin\AniSensoCoFarmerController::class, 'index'])->name('anisenso-community.cofarmers')->middleware('auth');
Route::delete('/anisenso-community-cofarmers',    [App\Http\Controllers\aniSensoAdmin\AniSensoCoFarmerController::class, 'destroy'])->name('anisenso-community.cofarmers.delete')->middleware('auth');
Route::delete('/anisenso-community-follows',      [App\Http\Controllers\aniSensoAdmin\AniSensoCoFarmerController::class, 'unfollow'])->name('anisenso-community.follows.delete')->middleware('auth');

// A discussion room's door, its roster, and the queue at the door
Route::post('/anisenso-community-groups-door',        [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'saveGroupDoor'])->name('anisenso-community.groups.door')->middleware('auth');
Route::post('/anisenso-community-groups-request',     [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'decideJoinRequest'])->name('anisenso-community.groups.request')->middleware('auth');
Route::delete('/anisenso-community-groups-member',    [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'removeGroupMember'])->name('anisenso-community.groups.member.delete')->middleware('auth');
Route::delete('/anisenso-community-groups-message',   [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deleteGroupMessage'])->name('anisenso-community.groups.message.delete')->middleware('auth');

Route::get('/anisenso-community-members', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'members'])->name('anisenso-community.members')->middleware('auth');
Route::delete('/anisenso-community-wall-posts', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deleteWallPost'])->whereNumber('id')->name('anisenso-community.wall-posts.delete')->middleware('auth');
Route::delete('/anisenso-community-wall-comments', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'deleteWallComment'])->whereNumber('id')->name('anisenso-community.wall-comments.delete')->middleware('auth');
Route::post('/anisenso-community-restrict', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'toggleRestrict'])->whereNumber('id')->where('type', 'wall-post|wall-comment|post|reply')->name('anisenso-community.restrict')->middleware('auth');
// The article builder: pieces on the left, anee.io on the right
Route::get('/anisenso-blog-build',           [App\Http\Controllers\aniSensoAdmin\AniSensoBlogBuilderController::class, 'page'])->name('anisenso-blog.build')->middleware('auth');
Route::get('/anisenso-blog-builder-blocks',  [App\Http\Controllers\aniSensoAdmin\AniSensoBlogBuilderController::class, 'blocks'])->name('anisenso-blog.builder.blocks')->middleware('auth');
Route::post('/anisenso-blog-builder-save',   [App\Http\Controllers\aniSensoAdmin\AniSensoBlogBuilderController::class, 'save'])->name('anisenso-blog.builder.save')->middleware('auth');
Route::post('/anisenso-blog-builder-upload', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogBuilderController::class, 'upload'])->name('anisenso-blog.builder.upload')->middleware('auth');

Route::get('/anisenso-blog', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'index'])->name('anisenso-blog.index')->middleware('auth');
Route::get('/anisenso-blog-create', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'create'])->name('anisenso-blog.create')->middleware('auth');
Route::post('/anisenso-blog', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'store'])->name('anisenso-blog.store')->middleware('auth');
Route::get('/anisenso-blog-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'edit'])->whereNumber('id')->name('anisenso-blog.edit')->middleware('auth');
Route::put('/anisenso-blog', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'update'])->whereNumber('id')->name('anisenso-blog.update')->middleware('auth');
Route::delete('/anisenso-blog', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'destroy'])->whereNumber('id')->name('anisenso-blog.destroy')->middleware('auth');
// The conversation under an article — the one community surface that could be
// written to from here and not moderated from here.
Route::get('/anisenso-blog-comments', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'comments'])->whereNumber('id')->name('anisenso-blog.comments')->middleware('auth');
Route::delete('/anisenso-blog-comments', [App\Http\Controllers\aniSensoAdmin\AniSensoBlogController::class, 'deleteComment'])->whereNumber('id')->name('anisenso-blog.comments.delete')->middleware('auth');
Route::get('/anisenso-tutorials', [App\Http\Controllers\aniSensoAdmin\AniSensoTutorialController::class, 'index'])->name('anisenso-tutorials.index')->middleware('auth');
Route::get('/anisenso-tutorials-create', [App\Http\Controllers\aniSensoAdmin\AniSensoTutorialController::class, 'create'])->name('anisenso-tutorials.create')->middleware('auth');
Route::post('/anisenso-tutorials', [App\Http\Controllers\aniSensoAdmin\AniSensoTutorialController::class, 'store'])->name('anisenso-tutorials.store')->middleware('auth');
Route::get('/anisenso-tutorials-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoTutorialController::class, 'edit'])->whereNumber('id')->name('anisenso-tutorials.edit')->middleware('auth');
Route::put('/anisenso-tutorials', [App\Http\Controllers\aniSensoAdmin\AniSensoTutorialController::class, 'update'])->whereNumber('id')->name('anisenso-tutorials.update')->middleware('auth');
Route::delete('/anisenso-tutorials', [App\Http\Controllers\aniSensoAdmin\AniSensoTutorialController::class, 'destroy'])->whereNumber('id')->name('anisenso-tutorials.destroy')->middleware('auth');
// AniSystem's in-app "How to use" guides — one per module per device. The
// Tutorials routes above are the YouTube library, which is a different thing.
// Drag-and-drop editor for the same email templates Mail Settings edits by hand.
/* The mail book: every email AniSystem has meant to send, and the button that
   does now what the cron does at ten past. One path segment, parameters in the
   query string, as every route in this admin is. */
Route::get('/anisenso-mail-log', [App\Http\Controllers\aniSensoAdmin\AnisystemMailLogController::class, 'index'])->name('anisenso-mail-log.index')->middleware('auth');
Route::post('/anisenso-mail-log-run', [App\Http\Controllers\aniSensoAdmin\AnisystemMailLogController::class, 'run'])->name('anisenso-mail-log.run')->middleware('auth');
Route::post('/anisenso-mail-log-retry', [App\Http\Controllers\aniSensoAdmin\AnisystemMailLogController::class, 'retry'])->name('anisenso-mail-log.retry')->middleware('auth');
Route::get('/anisenso-email-builder', [App\Http\Controllers\aniSensoAdmin\AniSensoEmailBuilderController::class, 'index'])->name('anisenso-email-builder.index')->middleware('auth');
Route::put('/anisenso-email-builder', [App\Http\Controllers\aniSensoAdmin\AniSensoEmailBuilderController::class, 'update'])->whereNumber('id')->name('anisenso-email-builder.update')->middleware('auth');
Route::get('/anisenso-help-guides', [App\Http\Controllers\aniSensoAdmin\AniSensoHelpGuideController::class, 'index'])->name('anisenso-help-guides.index')->middleware('auth');
Route::put('/anisenso-help-guides', [App\Http\Controllers\aniSensoAdmin\AniSensoHelpGuideController::class, 'update'])->name('anisenso-help-guides.update')->middleware('auth');
Route::post('/anisenso-help-guides-copy', [App\Http\Controllers\aniSensoAdmin\AniSensoHelpGuideController::class, 'copyFrom'])->name('anisenso-help-guides.copy')->middleware('auth');
Route::delete('/anisenso-help-guides', [App\Http\Controllers\aniSensoAdmin\AniSensoHelpGuideController::class, 'destroy'])->name('anisenso-help-guides.destroy')->middleware('auth');
Route::get('/anisenso-legal', [App\Http\Controllers\aniSensoAdmin\AniSensoLegalController::class, 'index'])->name('anisenso-legal.index')->middleware('auth');
Route::post('/anisenso-legal', [App\Http\Controllers\aniSensoAdmin\AniSensoLegalController::class, 'store'])->name('anisenso-legal.store')->middleware('auth');
Route::get('/anisenso-legal-edit', [App\Http\Controllers\aniSensoAdmin\AniSensoLegalController::class, 'edit'])->whereNumber('id')->name('anisenso-legal.edit')->middleware('auth');
Route::put('/anisenso-legal', [App\Http\Controllers\aniSensoAdmin\AniSensoLegalController::class, 'update'])->whereNumber('id')->name('anisenso-legal.update')->middleware('auth');
Route::get('/anisenso-community-announcements', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'announcements'])->name('anisenso-community.announcements')->middleware('auth');
Route::post('/anisenso-community-announcements', [App\Http\Controllers\aniSensoAdmin\AniSensoCommunityController::class, 'broadcast'])->name('anisenso-community.announcements.send')->middleware('auth');
// AniSenso — AI answers for community questions
Route::get('/anisenso-community-ai-answers', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'index'])->name('anisenso-community.ai-answers')->middleware('auth');
Route::post('/anisenso-community-ai-answers-generate', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'generate'])->name('anisenso-community.ai-answers.generate')->middleware('auth');
Route::get('/anisenso-community-ai-answers-posted', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'posted'])->name('anisenso-community.ai-answers.posted')->middleware('auth');
Route::put('/anisenso-community-ai-answers-posted-update', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'updatePosted'])->name('anisenso-community.ai-answers.posted.update')->middleware('auth');
Route::delete('/anisenso-community-ai-answers-unpost', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'unpost'])->name('anisenso-community.ai-answers.unpost')->middleware('auth');
Route::post('/anisenso-community-ai-answers-tidy', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'tidy'])->name('anisenso-community.ai-answers.tidy')->middleware('auth');
Route::post('/anisenso-community-ai-answers-regenerate', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'regenerate'])->name('anisenso-community.ai-answers.regenerate')->middleware('auth');
Route::post('/anisenso-community-ai-answers-post-all', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'postAll'])->name('anisenso-community.ai-answers.post-all')->middleware('auth');
Route::put('/anisenso-community-ai-answers', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'update'])->whereNumber('id')->name('anisenso-community.ai-answers.update')->middleware('auth');
Route::post('/anisenso-community-ai-answers-post', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'post'])->whereNumber('id')->name('anisenso-community.ai-answers.post')->middleware('auth');
Route::delete('/anisenso-community-ai-answers', [App\Http\Controllers\aniSensoAdmin\CommunityAiAnswersController::class, 'dismiss'])->whereNumber('id')->name('anisenso-community.ai-answers.dismiss')->middleware('auth');

// AniSenso — Support desk (answer client tickets; replies ping their bell)
// What growers think of the AniSystem app: ratings and written reviews.
Route::get('/anisenso-reviews', [App\Http\Controllers\aniSensoAdmin\AniSensoReviewController::class, 'index'])->name('anisenso-reviews.index')->middleware('auth');
Route::get('/anisenso-support', [App\Http\Controllers\aniSensoAdmin\AniSensoSupportController::class, 'index'])->name('anisenso-support.index')->middleware('auth');
Route::post('/anisenso-support-reply', [App\Http\Controllers\aniSensoAdmin\AniSensoSupportController::class, 'reply'])->whereNumber('id')->name('anisenso-support.reply')->middleware('auth');
Route::post('/anisenso-support-close', [App\Http\Controllers\aniSensoAdmin\AniSensoSupportController::class, 'close'])->whereNumber('id')->name('anisenso-support.close')->middleware('auth');
Route::post('/anisenso-support-reopen', [App\Http\Controllers\aniSensoAdmin\AniSensoSupportController::class, 'reopen'])->whereNumber('id')->name('anisenso-support.reopen')->middleware('auth');

//Language Translation
Route::get('index/{locale}', [App\Http\Controllers\HomeController::class, 'lang']);

// E-commerce routes
// Stores
Route::get('/ecom-stores', [App\Http\Controllers\Ecommerce\StoresController::class, 'index'])->name('ecom-stores')->middleware('auth');
Route::get('/ecom-stores-add', [App\Http\Controllers\Ecommerce\StoresController::class, 'create'])->name('ecom-stores.create')->middleware('auth');
Route::post('/ecom-stores-add', [App\Http\Controllers\Ecommerce\StoresController::class, 'store'])->name('ecom-stores.store')->middleware('auth');
Route::get('/ecom-stores-edit', [App\Http\Controllers\Ecommerce\StoresController::class, 'edit'])->name('ecom-stores.edit')->middleware('auth');
Route::put('/ecom-stores/{id}', [App\Http\Controllers\Ecommerce\StoresController::class, 'update'])->name('ecom-stores.update')->middleware('auth');
Route::delete('/ecom-stores/{id}', [App\Http\Controllers\Ecommerce\StoresController::class, 'destroy'])->name('ecom-stores.destroy')->middleware('auth');
Route::patch('/ecom-stores/{id}/status', [App\Http\Controllers\Ecommerce\StoresController::class, 'updateStatus'])->name('ecom-stores.update-status')->middleware('auth');
Route::post('/ecom-stores/{id}/remove-logo', [App\Http\Controllers\Ecommerce\StoresController::class, 'removeLogo'])->name('ecom-stores.remove-logo')->middleware('auth');

// Store Settings
Route::get('/ecom-store-settings', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'index'])->name('ecom-store-settings')->middleware('auth');
Route::post('/ecom-store-settings/smtp', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'saveSmtp'])->name('ecom-store-settings.smtp.save')->middleware('auth');
Route::post('/ecom-store-settings/smtp/test', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'testSmtp'])->name('ecom-store-settings.smtp.test')->middleware('auth');
Route::post('/ecom-store-settings/smtp/toggle', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'toggleSmtpStatus'])->name('ecom-store-settings.smtp.toggle')->middleware('auth');

// Payment Settings
Route::post('/ecom-store-settings/payment', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'savePayment'])->name('ecom-store-settings.payment.save')->middleware('auth');
Route::post('/ecom-store-settings/payment/upload', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'uploadPaymentImage'])->name('ecom-store-settings.payment.upload')->middleware('auth');
Route::post('/ecom-store-settings/payment/remove-image', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'removePaymentImage'])->name('ecom-store-settings.payment.remove-image')->middleware('auth');
Route::post('/ecom-store-settings/payment/toggle', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'togglePaymentMethod'])->name('ecom-store-settings.payment.toggle')->middleware('auth');

// Invoice Settings
Route::post('/ecom-store-settings/invoice', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'saveInvoice'])->name('ecom-store-settings.invoice.save')->middleware('auth');
Route::post('/ecom-store-settings/invoice/upload-logo', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'uploadInvoiceLogo'])->name('ecom-store-settings.invoice.upload-logo')->middleware('auth');
Route::post('/ecom-store-settings/invoice/remove-logo', [App\Http\Controllers\Ecommerce\StoreSettingsController::class, 'removeInvoiceLogo'])->name('ecom-store-settings.invoice.remove-logo')->middleware('auth');

// Public Invoice View (no auth required)
Route::get('/invoice/{token}', [App\Http\Controllers\Ecommerce\OrdersController::class, 'viewInvoice'])->name('invoice.view');

// Store Logins
Route::get('/ecom-store-logins', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'index'])->name('ecom-store-logins')->middleware('auth');
Route::post('/ecom-store-logins/store', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'store'])->name('ecom-store-logins.store')->middleware('auth');
Route::get('/ecom-store-logins/show', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'show'])->name('ecom-store-logins.show')->middleware('auth');
Route::post('/ecom-store-logins/update', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'update'])->name('ecom-store-logins.update')->middleware('auth');
Route::delete('/ecom-store-logins/delete', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'destroy'])->name('ecom-store-logins.delete')->middleware('auth');
Route::post('/ecom-store-logins/toggle', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'toggleStatus'])->name('ecom-store-logins.toggle')->middleware('auth');
Route::get('/ecom-store-logins/check-phone', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'checkPhone'])->name('ecom-store-logins.check-phone')->middleware('auth');
Route::get('/ecom-store-logins/check-email', [App\Http\Controllers\Ecommerce\StoreLoginsController::class, 'checkEmail'])->name('ecom-store-logins.check-email')->middleware('auth');

// Store Special Tags
Route::get('/ecom-store-special-tags', [App\Http\Controllers\Ecommerce\StoreSpecialTagsController::class, 'index'])->name('ecom-store-special-tags')->middleware('auth');
Route::post('/ecom-store-special-tags', [App\Http\Controllers\Ecommerce\StoreSpecialTagsController::class, 'store'])->name('ecom-store-special-tags.store')->middleware('auth');
Route::get('/ecom-store-special-tags/{id}', [App\Http\Controllers\Ecommerce\StoreSpecialTagsController::class, 'show'])->name('ecom-store-special-tags.show')->middleware('auth');
Route::put('/ecom-store-special-tags/{id}', [App\Http\Controllers\Ecommerce\StoreSpecialTagsController::class, 'update'])->name('ecom-store-special-tags.update')->middleware('auth');
Route::patch('/ecom-store-special-tags/{id}/toggle-status', [App\Http\Controllers\Ecommerce\StoreSpecialTagsController::class, 'toggleStatus'])->name('ecom-store-special-tags.toggle-status')->middleware('auth');
Route::delete('/ecom-store-special-tags/{id}', [App\Http\Controllers\Ecommerce\StoreSpecialTagsController::class, 'destroy'])->name('ecom-store-special-tags.destroy')->middleware('auth');

// All Clients
Route::get('/ecom-clients', [App\Http\Controllers\Ecommerce\ClientsController::class, 'index'])->name('ecom-clients')->middleware('auth');
Route::get('/ecom-clients/data', [App\Http\Controllers\Ecommerce\ClientsController::class, 'getData'])->name('ecom-clients.data')->middleware('auth');
Route::post('/ecom-clients/store', [App\Http\Controllers\Ecommerce\ClientsController::class, 'store'])->name('ecom-clients.store')->middleware('auth');
Route::get('/ecom-clients/show', [App\Http\Controllers\Ecommerce\ClientsController::class, 'show'])->name('ecom-clients.show')->middleware('auth');
Route::post('/ecom-clients/update', [App\Http\Controllers\Ecommerce\ClientsController::class, 'update'])->name('ecom-clients.update')->middleware('auth');
Route::delete('/ecom-clients/delete', [App\Http\Controllers\Ecommerce\ClientsController::class, 'destroy'])->name('ecom-clients.delete')->middleware('auth');
Route::get('/ecom-clients/check-phone', [App\Http\Controllers\Ecommerce\ClientsController::class, 'checkPhone'])->name('ecom-clients.check-phone')->middleware('auth');
Route::get('/ecom-clients/check-email', [App\Http\Controllers\Ecommerce\ClientsController::class, 'checkEmail'])->name('ecom-clients.check-email')->middleware('auth');

// Client Subscriptions (subscriptions & products per client)
Route::get('/ecom-client-subscriptions', [App\Http\Controllers\Ecommerce\ClientsController::class, 'subscriptions'])->name('ecom-client-subscriptions')->middleware('auth');
Route::get('/ecom-client-subscriptions/data', [App\Http\Controllers\Ecommerce\ClientsController::class, 'subscriptionsData'])->name('ecom-client-subscriptions.data')->middleware('auth');

// Client Shippings
Route::get('/ecom-client-shippings', [App\Http\Controllers\Ecommerce\ClientShippingsController::class, 'index'])->name('ecom-client-shippings')->middleware('auth');
Route::get('/ecom-client-shippings/data', [App\Http\Controllers\Ecommerce\ClientShippingsController::class, 'getData'])->name('ecom-client-shippings.data')->middleware('auth');
Route::post('/ecom-client-shippings/store', [App\Http\Controllers\Ecommerce\ClientShippingsController::class, 'store'])->name('ecom-client-shippings.store')->middleware('auth');

// Products
Route::get('/ecom-products', [App\Http\Controllers\Ecommerce\ProductsController::class, 'index'])->name('ecom-products')->middleware('auth');
Route::get('/ecom-products-add', [App\Http\Controllers\Ecommerce\ProductsController::class, 'create'])->name('ecom-products.create')->middleware('auth');
Route::post('/ecom-products-add', [App\Http\Controllers\Ecommerce\ProductsController::class, 'store'])->name('ecom-products.store')->middleware('auth');
Route::delete('/ecom-products/{id}', [App\Http\Controllers\Ecommerce\ProductsController::class, 'destroy'])->name('ecom-products.destroy')->middleware('auth');
Route::patch('/ecom-products/{id}/status', [App\Http\Controllers\Ecommerce\ProductsController::class, 'updateStatus'])->name('ecom-products.update-status')->middleware('auth');
Route::get('/ecom-products-variants', [App\Http\Controllers\Ecommerce\ProductsController::class, 'variants'])->name('ecom-products.variants')->middleware('auth');
Route::get('/ecom-products-variants-add', [App\Http\Controllers\Ecommerce\ProductsController::class, 'createVariant'])->name('ecom-products.variants.create')->middleware('auth');
Route::post('/ecom-products-variants-add', [App\Http\Controllers\Ecommerce\ProductsController::class, 'storeVariant'])->name('ecom-products.variants.store')->middleware('auth');
Route::get('/ecom-products-variants-edit', [App\Http\Controllers\Ecommerce\ProductsController::class, 'editVariant'])->name('ecom-products.variants.edit')->middleware('auth');
Route::put('/ecom-products-variants-edit', [App\Http\Controllers\Ecommerce\ProductsController::class, 'updateVariant'])->name('ecom-products.variants.update')->middleware('auth');
Route::get('/ecom-products-variants-photos', [App\Http\Controllers\Ecommerce\ProductsController::class, 'variantPhotos'])->name('ecom-products.variants.photos')->middleware('auth');
Route::get('/ecom-products-variants-videos', [App\Http\Controllers\Ecommerce\ProductsController::class, 'variantVideos'])->name('ecom-products.variants.videos')->middleware('auth');
Route::post('/ecom-products-variants-videos/upload', [App\Http\Controllers\Ecommerce\ProductsController::class, 'uploadVariantVideo'])->name('ecom-products.variants.videos.upload')->middleware('auth');
Route::delete('/ecom-products-variants-videos/{id}', [App\Http\Controllers\Ecommerce\ProductsController::class, 'deleteVariantVideo'])->name('ecom-products.variants.videos.delete')->middleware('auth');
Route::post('/ecom-products-variants-photos/upload', [App\Http\Controllers\Ecommerce\ProductsController::class, 'uploadVariantImage'])->name('ecom-products.variants.photos.upload')->middleware('auth');
Route::patch('/ecom-products-variants-photos/reorder', [App\Http\Controllers\Ecommerce\ProductsController::class, 'reorderVariantImages'])->name('ecom-products.variants.photos.reorder')->middleware('auth');
Route::delete('/ecom-products-variants-photos/{id}', [App\Http\Controllers\Ecommerce\ProductsController::class, 'deleteVariantImage'])->name('ecom-products.variants.photos.delete')->middleware('auth');
Route::patch('/ecom-products-variants/{id}/status', [App\Http\Controllers\Ecommerce\ProductsController::class, 'updateVariantStatus'])->name('ecom-products.variants.update-status')->middleware('auth');
Route::patch('/ecom-products-variants/{id}/stocks', [App\Http\Controllers\Ecommerce\ProductsController::class, 'updateVariantStocks'])->name('ecom-products.variants.update-stocks')->middleware('auth');
Route::delete('/ecom-products-variants/{id}', [App\Http\Controllers\Ecommerce\ProductsController::class, 'deleteVariant'])->name('ecom-products.variants.delete')->middleware('auth');

// NOTE: Variant shipping assignment is now managed through /ecom-shipping-restrictions
// These routes are deprecated and redirected to the shipping restrictions page
Route::get('/ecom-products-variants-shipping', function() {
    return redirect()->route('ecom-shipping')->with('info', 'Shipping assignment is now managed through Shipping Restrictions. Click "Restrictions" on a shipping method to assign products/variants.');
})->name('ecom-products.variants.shipping')->middleware('auth');

// E-commerce product variant triggers route
Route::get('/ecom-products-variants-triggers', [App\Http\Controllers\Ecommerce\ProductsController::class, 'variantTriggers'])->name('ecom-products.variants.triggers')->middleware('auth');
Route::get('/ecom-products-variants-triggers/available-tags', [App\Http\Controllers\Ecommerce\ProductsController::class, 'getAvailableVariantTags'])->name('ecom-products.variants.triggers.available-tags')->middleware('auth');
Route::post('/ecom-products-variants-triggers/save-tags', [App\Http\Controllers\Ecommerce\ProductsController::class, 'saveVariantTags'])->name('ecom-products.variants.triggers.save-tags')->middleware('auth');
Route::post('/ecom-products-variants-triggers/create-tag', [App\Http\Controllers\Ecommerce\ProductsController::class, 'createTriggerTag'])->name('ecom-products.variants.triggers.create-tag')->middleware('auth');
Route::delete('/ecom-products-variants-triggers/delete-tag/{id}', [App\Http\Controllers\Ecommerce\ProductsController::class, 'deleteVariantTag'])->name('ecom-products.variants.triggers.delete-tag')->middleware('auth');

// E-commerce misc settings routes
Route::get('/ecom-misc-settings', [App\Http\Controllers\Ecommerce\MiscSettingsController::class, 'index'])->name('ecom-misc-settings')->middleware('auth');
Route::post('/ecom-misc-settings/thank-you-page', [App\Http\Controllers\Ecommerce\MiscSettingsController::class, 'updateThankYouPage'])->name('ecom-misc-settings.thank-you-page.update')->middleware('auth');
Route::post('/ecom-misc-settings/thank-you-page/reset', [App\Http\Controllers\Ecommerce\MiscSettingsController::class, 'resetThankYouPage'])->name('ecom-misc-settings.thank-you-page.reset')->middleware('auth');

// E-commerce product edit route
Route::get('/ecom-products-edit', [App\Http\Controllers\Ecommerce\ProductsController::class, 'edit'])->name('ecom-products.edit')->middleware('auth');
Route::put('/ecom-products/{id}', [App\Http\Controllers\Ecommerce\ProductsController::class, 'update'])->name('ecom-products.update')->middleware('auth');

// E-commerce packages routes
Route::get('/ecom-packages', [App\Http\Controllers\Ecommerce\PackagesController::class, 'index'])->name('ecom-packages')->middleware('auth');
Route::get('/ecom-packages/data', [App\Http\Controllers\Ecommerce\PackagesController::class, 'getData'])->name('ecom-packages.data')->middleware('auth');
Route::get('/ecom-packages/products', [App\Http\Controllers\Ecommerce\PackagesController::class, 'getProducts'])->name('ecom-packages.products')->middleware('auth');
Route::get('/ecom-packages-add', [App\Http\Controllers\Ecommerce\PackagesController::class, 'create'])->name('ecom-packages.create')->middleware('auth');
Route::post('/ecom-packages-add', [App\Http\Controllers\Ecommerce\PackagesController::class, 'store'])->name('ecom-packages.store')->middleware('auth');
Route::get('/ecom-packages-edit', [App\Http\Controllers\Ecommerce\PackagesController::class, 'edit'])->name('ecom-packages.edit')->middleware('auth');
Route::put('/ecom-packages/{id}', [App\Http\Controllers\Ecommerce\PackagesController::class, 'update'])->name('ecom-packages.update')->middleware('auth');
Route::get('/ecom-packages/{id}/details', [App\Http\Controllers\Ecommerce\PackagesController::class, 'getPackageDetails'])->name('ecom-packages.details')->middleware('auth');
Route::patch('/ecom-packages/{id}/toggle-status', [App\Http\Controllers\Ecommerce\PackagesController::class, 'toggleStatus'])->name('ecom-packages.toggle-status')->middleware('auth');
Route::delete('/ecom-packages/{id}', [App\Http\Controllers\Ecommerce\PackagesController::class, 'destroy'])->name('ecom-packages.destroy')->middleware('auth');

// E-commerce orders routes
Route::get('/ecom-orders', [App\Http\Controllers\Ecommerce\OrdersController::class, 'index'])->name('ecom-orders')->middleware('auth');
Route::get('/ecom-orders/data', [App\Http\Controllers\Ecommerce\OrdersController::class, 'getData'])->name('ecom-orders.data')->middleware('auth');
Route::get('/ecom-orders/{id}/details', [App\Http\Controllers\Ecommerce\OrdersController::class, 'getOrderDetails'])->name('ecom-orders.details')->middleware('auth');
Route::put('/ecom-orders/{id}/status', [App\Http\Controllers\Ecommerce\OrdersController::class, 'updateStatus'])->name('ecom-orders.update-status')->middleware('auth');
Route::put('/ecom-orders/{id}/shipping', [App\Http\Controllers\Ecommerce\OrdersController::class, 'updateShipping'])->name('ecom-orders.update-shipping')->middleware('auth');
Route::put('/ecom-orders/{id}/cancel', [App\Http\Controllers\Ecommerce\OrdersController::class, 'cancelOrder'])->name('ecom-orders.cancel')->middleware('auth');
Route::get('/ecom-orders/{id}/audit-logs', [App\Http\Controllers\Ecommerce\OrdersController::class, 'getAuditLogs'])->name('ecom-orders.audit-logs')->middleware('auth');
Route::post('/ecom-orders/{id}/payment-verification', [App\Http\Controllers\Ecommerce\OrdersController::class, 'savePaymentVerification'])->name('ecom-orders.save-payment')->middleware('auth');
Route::put('/ecom-orders/{id}/verify-payment', [App\Http\Controllers\Ecommerce\OrdersController::class, 'verifyPayment'])->name('ecom-orders.verify-payment')->middleware('auth');

// Order Payments (multiple payments per order)
Route::get('/ecom-orders/{id}/payments', [App\Http\Controllers\Ecommerce\OrdersController::class, 'getPayments'])->name('ecom-orders.payments')->middleware('auth');
Route::post('/ecom-orders/{id}/payments', [App\Http\Controllers\Ecommerce\OrdersController::class, 'addPayment'])->name('ecom-orders.add-payment')->middleware('auth');
Route::put('/ecom-order-payments/{paymentId}/verify', [App\Http\Controllers\Ecommerce\OrdersController::class, 'verifyOrderPayment'])->name('ecom-order-payments.verify')->middleware('auth');
Route::put('/ecom-order-payments/{paymentId}/revert', [App\Http\Controllers\Ecommerce\OrdersController::class, 'revertPaymentVerification'])->name('ecom-order-payments.revert')->middleware('auth');
Route::delete('/ecom-order-payments/{paymentId}', [App\Http\Controllers\Ecommerce\OrdersController::class, 'deletePayment'])->name('ecom-order-payments.delete')->middleware('auth');

Route::get('/ecom-orders-custom-add', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'index'])->name('ecom-orders-custom-add')->middleware('auth');
Route::post('/ecom-orders-custom-add', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'store'])->name('ecom-orders-custom-add.store')->middleware('auth');
Route::post('/ecom-orders-custom-add/validate-step', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'validateStep'])->name('ecom-orders-custom-add.validate-step')->middleware('auth');
Route::get('/ecom-orders-custom-add/products', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getProducts'])->name('ecom-orders-custom-add.products')->middleware('auth');
Route::get('/ecom-orders-custom-add/packages', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getAvailablePackages'])->name('ecom-orders-custom-add.packages')->middleware('auth');
Route::get('/ecom-orders-custom-add/variants', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getProductVariants'])->name('ecom-orders-custom-add.variants')->middleware('auth');
Route::get('/ecom-orders-custom-add/variant-details', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getVariantDetails'])->name('ecom-orders-custom-add.variant-details')->middleware('auth');
Route::get('/ecom-orders-custom-add/stores', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getStores'])->name('ecom-orders-custom-add.stores')->middleware('auth');
Route::get('/ecom-orders-custom-add/clients', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getClients'])->name('ecom-orders-custom-add.clients')->middleware('auth');
Route::get('/ecom-orders-custom-add/access-clients', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getAccessClients'])->name('ecom-orders-custom-add.access-clients')->middleware('auth');
Route::get('/ecom-orders-custom-add/check-phone', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'checkAccessPhone'])->name('ecom-orders-custom-add.check-phone')->middleware('auth');
Route::post('/ecom-orders-custom-add/save-access', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'saveAccess'])->name('ecom-orders-custom-add.save-access')->middleware('auth');
Route::get('/ecom-orders-custom-add/check-client-phone', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'checkClientPhone'])->name('ecom-orders-custom-add.check-client-phone')->middleware('auth');
Route::get('/ecom-orders-custom-add/check-client-email', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'checkClientEmail'])->name('ecom-orders-custom-add.check-client-email')->middleware('auth');
Route::get('/ecom-orders-custom-add/check-access-email', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'checkAccessEmail'])->name('ecom-orders-custom-add.check-access-email')->middleware('auth');
Route::post('/ecom-orders-custom-add/save-client', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'saveClient'])->name('ecom-orders-custom-add.save-client')->middleware('auth');
Route::get('/ecom-orders-custom-add/philippine-provinces', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getPhilippineProvinces'])->name('ecom-orders-custom-add.philippine-provinces')->middleware('auth');
Route::get('/ecom-orders-custom-add/philippine-municipalities', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getPhilippineMunicipalities'])->name('ecom-orders-custom-add.philippine-municipalities')->middleware('auth');
Route::post('/ecom-orders-custom-add/get-shipping-options', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getShippingOptions'])->name('ecom-orders-custom-add.get-shipping-options')->middleware('auth');
Route::post('/ecom-orders-custom-add/calculate-shipping', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'calculateShipping'])->name('ecom-orders-custom-add.calculate-shipping')->middleware('auth');
Route::get('/ecom-orders-custom-add/auto-apply-discounts', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getAutoApplyDiscounts'])->name('ecom-orders-custom-add.auto-apply-discounts')->middleware('auth');
Route::get('/ecom-orders-custom-add/validate-discount-code', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'validateDiscountCode'])->name('ecom-orders-custom-add.validate-discount-code')->middleware('auth');
Route::post('/ecom-orders-custom-add/calculate-with-discounts', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'calculateWithDiscounts'])->name('ecom-orders-custom-add.calculate-with-discounts')->middleware('auth');
Route::post('/ecom-orders-custom-add/validate-product-prices', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'validateProductPrices'])->name('ecom-orders-custom-add.validate-product-prices')->middleware('auth');
Route::post('/ecom-orders-custom-add/validate-shipping-rates', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'validateShippingRates'])->name('ecom-orders-custom-add.validate-shipping-rates')->middleware('auth');
Route::post('/ecom-orders-custom-add/validate-applied-discounts', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'validateAppliedDiscounts'])->name('ecom-orders-custom-add.validate-applied-discounts')->middleware('auth');
Route::post('/ecom-orders-custom-add/affiliate-commissions', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'getAffiliateCommissions'])->name('ecom-orders-custom-add.affiliate-commissions')->middleware('auth');
Route::post('/ecom-orders-custom-add/store-order', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'storeOrder'])->name('ecom-orders-custom-add.store-order')->middleware('auth');
Route::get('/ecom-orders-custom-add/search-shipping-address', [App\Http\Controllers\Ecommerce\OrdersCustomAddController::class, 'searchShippingAddress'])->name('ecom-orders-custom-add.search-shipping-address')->middleware('auth');


// E-commerce shipping routes
Route::get('/ecom-shipping', [App\Http\Controllers\Ecommerce\ShippingController::class, 'index'])->name('ecom-shipping')->middleware('auth');
Route::get('/ecom-shipping/data', [App\Http\Controllers\Ecommerce\ShippingController::class, 'getData'])->name('ecom-shipping.data')->middleware('auth');
Route::post('/ecom-shipping', [App\Http\Controllers\Ecommerce\ShippingController::class, 'store'])->name('ecom-shipping.store')->middleware('auth');
Route::delete('/ecom-shipping/{id}', [App\Http\Controllers\Ecommerce\ShippingController::class, 'destroy'])->name('ecom-shipping.destroy')->middleware('auth');
Route::get('/ecom-shipping/{id}/edit', [App\Http\Controllers\Ecommerce\ShippingController::class, 'edit'])->name('ecom-shipping.edit')->middleware('auth');
Route::put('/ecom-shipping/{id}', [App\Http\Controllers\Ecommerce\ShippingController::class, 'update'])->name('ecom-shipping.update')->middleware('auth');
Route::get('/ecom-shipping-settings', [App\Http\Controllers\Ecommerce\ShippingController::class, 'settings'])->name('ecom-shipping.settings')->middleware('auth');
Route::get('/ecom-shipping-options/data', [App\Http\Controllers\Ecommerce\ShippingController::class, 'getShippingOptionsData'])->name('ecom-shipping-options.data')->middleware('auth');

// E-commerce shipping restrictions routes
Route::get('/ecom-shipping-restrictions', [App\Http\Controllers\Ecommerce\ShippingController::class, 'restrictions'])->name('ecom-shipping.restrictions')->middleware('auth');
Route::get('/ecom-shipping/{id}/restrictions', [App\Http\Controllers\Ecommerce\ShippingController::class, 'getRestrictions'])->name('ecom-shipping.get-restrictions')->middleware('auth');
Route::post('/ecom-shipping/{id}/restrictions', [App\Http\Controllers\Ecommerce\ShippingController::class, 'saveRestrictions'])->name('ecom-shipping.save-restrictions')->middleware('auth');
Route::get('/ecom-shipping/search-stores', [App\Http\Controllers\Ecommerce\ShippingController::class, 'searchStores'])->name('ecom-shipping.search-stores')->middleware('auth');
Route::get('/ecom-shipping/search-products', [App\Http\Controllers\Ecommerce\ShippingController::class, 'searchProducts'])->name('ecom-shipping.search-products')->middleware('auth');
Route::get('/ecom-shipping/product-variants/{productId}', [App\Http\Controllers\Ecommerce\ShippingController::class, 'getProductVariants'])->name('ecom-shipping.product-variants')->middleware('auth');

// E-commerce discounts routes
Route::get('/ecom-discounts', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'index'])->name('ecom-discounts')->middleware('auth');
Route::get('/ecom-discounts/data', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'getData'])->name('ecom-discounts.data')->middleware('auth');
Route::get('/ecom-discounts/search-products', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'searchProducts'])->name('ecom-discounts.search-products')->middleware('auth');
Route::get('/ecom-discounts/search-stores', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'searchStores'])->name('ecom-discounts.search-stores')->middleware('auth');
Route::get('/ecom-discounts/product-variants/{productId}', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'getProductVariants'])->name('ecom-discounts.product-variants')->middleware('auth');
Route::get('/ecom-discounts-add', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'create'])->name('ecom-discounts.create')->middleware('auth');
Route::post('/ecom-discounts-add', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'store'])->name('ecom-discounts.store')->middleware('auth');
Route::get('/ecom-discounts-edit', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'edit'])->name('ecom-discounts.edit')->middleware('auth');
Route::put('/ecom-discounts-edit', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'update'])->name('ecom-discounts.update')->middleware('auth');
Route::get('/ecom-discounts/{id}', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'show'])->name('ecom-discounts.show')->middleware('auth');
Route::patch('/ecom-discounts/{id}/status', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'updateStatus'])->name('ecom-discounts.update-status')->middleware('auth');
Route::delete('/ecom-discounts/{id}', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'destroy'])->name('ecom-discounts.destroy')->middleware('auth');

// E-commerce discount restrictions routes
Route::get('/ecom-discounts-restrictions', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'restrictions'])->name('ecom-discounts.restrictions')->middleware('auth');
Route::get('/ecom-discounts/{id}/restrictions', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'getRestrictions'])->name('ecom-discounts.get-restrictions')->middleware('auth');
Route::post('/ecom-discounts/{id}/restrictions', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'saveRestrictions'])->name('ecom-discounts.save-restrictions')->middleware('auth');
Route::delete('/ecom-discounts-restrictions/{id}', [App\Http\Controllers\Ecommerce\DiscountsController::class, 'removeRestriction'])->name('ecom-discounts.remove-restriction')->middleware('auth');

// E-commerce affiliates routes
Route::get('/ecom-affiliates', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'index'])->name('ecom-affiliates')->middleware('auth');
Route::get('/ecom-affiliates-add', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'create'])->name('ecom-affiliates.create')->middleware('auth');
Route::post('/ecom-affiliates-add', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'store'])->name('ecom-affiliates.store')->middleware('auth');
Route::get('/ecom-affiliates-edit', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'edit'])->name('ecom-affiliates.edit')->middleware('auth');
Route::put('/ecom-affiliates/{id}', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'update'])->name('ecom-affiliates.update')->middleware('auth');
Route::delete('/ecom-affiliates/{id}', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'destroy'])->name('ecom-affiliates.destroy')->middleware('auth');
Route::patch('/ecom-affiliates/{id}/status', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'updateStatus'])->name('ecom-affiliates.update-status')->middleware('auth');
Route::delete('/ecom-affiliates/{id}/remove-photo', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'removePhoto'])->name('ecom-affiliates.remove-photo')->middleware('auth');
Route::get('/ecom-affiliates/client-details/{id}', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'getClientDetails'])->name('ecom-affiliates.client-details')->middleware('auth');
Route::post('/ecom-affiliates/{id}/documents', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'uploadDocuments'])->name('ecom-affiliates.upload-documents')->middleware('auth');
Route::get('/ecom-affiliates/{id}/documents', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'getDocuments'])->name('ecom-affiliates.get-documents')->middleware('auth');
Route::delete('/ecom-affiliates-documents/{id}', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'deleteDocument'])->name('ecom-affiliates.delete-document')->middleware('auth');
Route::get('/ecom-affiliates/{id}/details', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'show'])->name('ecom-affiliates.show')->middleware('auth');
Route::get('/ecom-affiliates/{id}/earnings', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'getEarnings'])->name('ecom-affiliates.earnings')->middleware('auth');
// Affiliate referrals routes
Route::get('/ecom-affiliates-referrals', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'referralsPage'])->name('ecom-affiliates.referrals-page')->middleware('auth');
Route::get('/ecom-affiliates/{id}/referrals', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'getReferrals'])->name('ecom-affiliates.referrals')->middleware('auth');
Route::get('/ecom-affiliates/{id}/referrals/available-clients/{storeId}', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'getAvailableClients'])->name('ecom-affiliates.available-clients')->middleware('auth');
Route::get('/ecom-affiliate-referrals/check-availability', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'checkClientAvailability'])->name('ecom-affiliates.check-availability')->middleware('auth');
Route::post('/ecom-affiliates/{id}/referrals', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'storeReferral'])->name('ecom-affiliates.store-referral')->middleware('auth');
Route::post('/ecom-affiliates/{id}/referrals/new-client', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'storeNewClientReferral'])->name('ecom-affiliates.store-new-client-referral')->middleware('auth');
Route::delete('/ecom-affiliate-referrals/{id}', [App\Http\Controllers\Ecommerce\AffiliatesController::class, 'removeReferral'])->name('ecom-affiliates.remove-referral')->middleware('auth');

// E-commerce triggers routes
Route::get('/ecom-triggers', [App\Http\Controllers\Ecommerce\TriggersController::class, 'index'])->name('ecom-triggers')->middleware('auth');
Route::get('/ecom-triggers-create', [App\Http\Controllers\Ecommerce\TriggersController::class, 'create'])->name('ecom-triggers.create')->middleware('auth');
Route::get('/ecom-triggers-edit', [App\Http\Controllers\Ecommerce\TriggersController::class, 'edit'])->name('ecom-triggers.edit')->middleware('auth');
Route::get('/ecom-triggers-data', [App\Http\Controllers\Ecommerce\TriggersController::class, 'getFlowData'])->name('ecom-triggers.data')->middleware('auth');
Route::post('/ecom-triggers-store', [App\Http\Controllers\Ecommerce\TriggersController::class, 'store'])->name('ecom-triggers.store')->middleware('auth');
Route::put('/ecom-triggers-update', [App\Http\Controllers\Ecommerce\TriggersController::class, 'update'])->name('ecom-triggers.update')->middleware('auth');
Route::put('/ecom-triggers-toggle-status', [App\Http\Controllers\Ecommerce\TriggersController::class, 'toggleStatus'])->name('ecom-triggers.toggle-status')->middleware('auth');
Route::post('/ecom-triggers-duplicate', [App\Http\Controllers\Ecommerce\TriggersController::class, 'duplicate'])->name('ecom-triggers.duplicate')->middleware('auth');
Route::delete('/ecom-triggers-delete', [App\Http\Controllers\Ecommerce\TriggersController::class, 'destroy'])->name('ecom-triggers.destroy')->middleware('auth');

// E-commerce Trigger Tasks routes
Route::get('/ecom-trigger-tasks', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'index'])->name('ecom-trigger-tasks')->middleware('auth');
Route::post('/ecom-trigger-tasks/tasks/{id}/cancel', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'cancelTask'])->name('ecom-trigger-tasks.cancel-task')->middleware('auth');
Route::post('/ecom-trigger-tasks/tasks/{id}/retry', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'retryTask'])->name('ecom-trigger-tasks.retry-task')->middleware('auth');
Route::post('/ecom-trigger-tasks/tasks/bulk-cancel', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'bulkCancelTasks'])->name('ecom-trigger-tasks.bulk-cancel-tasks')->middleware('auth');
Route::delete('/ecom-trigger-tasks/tasks/{id}', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'deleteTask'])->name('ecom-trigger-tasks.delete-task')->middleware('auth');
Route::post('/ecom-trigger-tasks/tasks/bulk-delete', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'bulkDeleteTasks'])->name('ecom-trigger-tasks.bulk-delete-tasks')->middleware('auth');
Route::delete('/ecom-trigger-tasks/flow/{flowId}/delete-tasks', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'deleteFlowTasks'])->name('ecom-trigger-tasks.delete-flow-tasks')->middleware('auth');
Route::delete('/ecom-trigger-tasks/enrollment/{enrollmentId}/delete', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'deleteEnrollment'])->name('ecom-trigger-tasks.delete-enrollment')->middleware('auth');
Route::post('/ecom-trigger-tasks/enrollments/delete-completed', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'deleteCompletedEnrollments'])->name('ecom-trigger-tasks.delete-completed-enrollments')->middleware('auth');
Route::post('/ecom-trigger-tasks/cron/settings', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'updateCronSettings'])->name('ecom-trigger-tasks.cron-settings')->middleware('auth');
Route::post('/ecom-trigger-tasks/cron/regenerate-secret', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'regenerateCronSecret'])->name('ecom-trigger-tasks.regenerate-secret')->middleware('auth');
Route::post('/ecom-trigger-tasks/cron/run', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'manualCronRun'])->name('ecom-trigger-tasks.manual-cron')->middleware('auth');
// Public cron endpoint (no auth, uses secret key)
Route::get('/api/cron/trigger-tasks', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'cronEndpoint'])->name('ecom-trigger-tasks.cron-endpoint');
Route::post('/api/cron/trigger-tasks', [App\Http\Controllers\Ecommerce\TriggerTasksController::class, 'cronEndpoint'])->name('ecom-trigger-tasks.cron-endpoint-post');

// E-commerce Sales Reports routes
Route::get('/ecom-reports-sales', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'index'])->name('ecom-reports.sales')->middleware('auth');
Route::get('/ecom-reports-sales/overview', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getOverview'])->name('ecom-reports.sales.overview')->middleware('auth');
Route::get('/ecom-reports-sales/by-store', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getSalesByStore'])->name('ecom-reports.sales.by-store')->middleware('auth');
Route::get('/ecom-reports-sales/by-product', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getSalesByProduct'])->name('ecom-reports.sales.by-product')->middleware('auth');
Route::get('/ecom-reports-sales/trend', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getSalesTrend'])->name('ecom-reports.sales.trend')->middleware('auth');
Route::get('/ecom-reports-sales/discount', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getDiscountReport'])->name('ecom-reports.sales.discount')->middleware('auth');
Route::get('/ecom-reports-sales/commission', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getCommissionReport'])->name('ecom-reports.sales.commission')->middleware('auth');
Route::post('/ecom-reports-sales/save', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'saveReport'])->name('ecom-reports.sales.save')->middleware('auth');
Route::get('/ecom-reports-sales/saved', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getSavedReports'])->name('ecom-reports.sales.saved')->middleware('auth');
Route::get('/ecom-reports-sales/load/{id}', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'loadReport'])->name('ecom-reports.sales.load')->middleware('auth');
Route::delete('/ecom-reports-sales/{id}', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'deleteReport'])->name('ecom-reports.sales.delete')->middleware('auth');
Route::get('/ecom-reports-sales/export', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'exportReport'])->name('ecom-reports.sales.export')->middleware('auth');
Route::get('/ecom-reports-sales/profitability', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getProfitabilityData'])->name('ecom-reports.sales.profitability')->middleware('auth');
Route::get('/ecom-reports-sales/refunds', [App\Http\Controllers\Ecommerce\SalesReportsController::class, 'getRefundsReport'])->name('ecom-reports.sales.refunds')->middleware('auth');

// E-commerce Heatmap routes
Route::get('/ecom-reports-heatmap', [App\Http\Controllers\Ecommerce\HeatmapController::class, 'index'])->name('ecom-reports.heatmap')->middleware('auth');
Route::get('/ecom-reports-heatmap/data', [App\Http\Controllers\Ecommerce\HeatmapController::class, 'getData'])->name('ecom-reports.heatmap.data')->middleware('auth');
Route::get('/ecom-reports-heatmap/export', [App\Http\Controllers\Ecommerce\HeatmapController::class, 'export'])->name('ecom-reports.heatmap.export')->middleware('auth');

Route::post('/ecom-triggers-upload-image', [App\Http\Controllers\Ecommerce\TriggersController::class, 'uploadImage'])->name('ecom-triggers.upload-image')->middleware('auth');
Route::get('/ecom-shipping-options/available-provinces', [App\Http\Controllers\Ecommerce\ShippingController::class, 'getAvailableProvinces'])->name('ecom-shipping-options.available-provinces')->middleware('auth');
Route::get('/ecom-shipping-options/{id}/edit', [App\Http\Controllers\Ecommerce\ShippingController::class, 'editShippingOption'])->name('ecom-shipping-options.edit')->middleware('auth');
Route::post('/ecom-shipping-options', [App\Http\Controllers\Ecommerce\ShippingController::class, 'storeShippingOption'])->name('ecom-shipping-options.store')->middleware('auth');
Route::put('/ecom-shipping-options/{id}', [App\Http\Controllers\Ecommerce\ShippingController::class, 'updateShippingOption'])->name('ecom-shipping-options.update')->middleware('auth');
Route::put('/ecom-shipping-options/{id}/status', [App\Http\Controllers\Ecommerce\ShippingController::class, 'updateShippingOptionStatus'])->name('ecom-shipping-options.status')->middleware('auth');
Route::delete('/ecom-shipping-options/{id}', [App\Http\Controllers\Ecommerce\ShippingController::class, 'deleteShippingOption'])->name('ecom-shipping-options.delete')->middleware('auth');

// E-commerce refunds routes
Route::get('/ecom-refunds', [App\Http\Controllers\Ecommerce\RefundsController::class, 'index'])->name('ecom-refunds')->middleware('auth');
Route::get('/ecom-refunds/data', [App\Http\Controllers\Ecommerce\RefundsController::class, 'getData'])->name('ecom-refunds.data')->middleware('auth');
Route::get('/ecom-refunds/summary', [App\Http\Controllers\Ecommerce\RefundsController::class, 'getSummary'])->name('ecom-refunds.summary')->middleware('auth');
Route::get('/ecom-refunds/get-order', [App\Http\Controllers\Ecommerce\RefundsController::class, 'getOrderForRefund'])->name('ecom-refunds.get-order')->middleware('auth');
Route::get('/ecom-refunds/products', [App\Http\Controllers\Ecommerce\RefundsController::class, 'getProducts'])->name('ecom-refunds.products')->middleware('auth');
Route::post('/ecom-refunds', [App\Http\Controllers\Ecommerce\RefundsController::class, 'store'])->name('ecom-refunds.store')->middleware('auth');
Route::get('/ecom-refunds/{id}', [App\Http\Controllers\Ecommerce\RefundsController::class, 'show'])->name('ecom-refunds.show')->middleware('auth');
Route::post('/ecom-refunds/{id}/process', [App\Http\Controllers\Ecommerce\RefundsController::class, 'process'])->name('ecom-refunds.process')->middleware('auth');
Route::delete('/ecom-refunds/{id}', [App\Http\Controllers\Ecommerce\RefundsController::class, 'destroy'])->name('ecom-refunds.destroy')->middleware('auth');
Route::get('/ecom-refunds/{id}/audit-trail', [App\Http\Controllers\Ecommerce\RefundsController::class, 'getAuditTrail'])->name('ecom-refunds.audit-trail')->middleware('auth');
Route::get('/ecom-refunds-audit-logs', [App\Http\Controllers\Ecommerce\RefundsController::class, 'getAllAuditLogs'])->name('ecom-refunds.all-audit-logs')->middleware('auth');

// CRM Leads routes
Route::get('/crm-leads', [App\Http\Controllers\CRM\LeadsController::class, 'index'])->name('crm-leads')->middleware('auth');
Route::get('/crm-leads/data', [App\Http\Controllers\CRM\LeadsController::class, 'getData'])->name('crm-leads.data')->middleware('auth');
Route::get('/crm-leads-add', [App\Http\Controllers\CRM\LeadsController::class, 'create'])->name('crm-leads.create')->middleware('auth');
Route::post('/crm-leads-add', [App\Http\Controllers\CRM\LeadsController::class, 'store'])->name('crm-leads.store')->middleware('auth');
Route::get('/crm-leads-view', [App\Http\Controllers\CRM\LeadsController::class, 'show'])->name('crm-leads.show')->middleware('auth');
Route::get('/crm-leads-edit', [App\Http\Controllers\CRM\LeadsController::class, 'edit'])->name('crm-leads.edit')->middleware('auth');
Route::put('/crm-leads', [App\Http\Controllers\CRM\LeadsController::class, 'update'])->name('crm-leads.update')->middleware('auth');
Route::delete('/crm-leads', [App\Http\Controllers\CRM\LeadsController::class, 'destroy'])->name('crm-leads.destroy')->middleware('auth');
Route::post('/crm-leads/bulk-delete', [App\Http\Controllers\CRM\LeadsController::class, 'bulkDestroy'])->name('crm-leads.bulk-destroy')->middleware('auth');
Route::post('/crm-leads/update-status', [App\Http\Controllers\CRM\LeadsController::class, 'updateStatus'])->name('crm-leads.update-status')->middleware('auth');
Route::post('/crm-leads/add-activity', [App\Http\Controllers\CRM\LeadsController::class, 'addActivity'])->name('crm-leads.add-activity')->middleware('auth');
Route::get('/crm-leads/{id}/activities', [App\Http\Controllers\CRM\LeadsController::class, 'getActivities'])->name('crm-leads.activities')->middleware('auth');
Route::get('/crm-leads/sources', [App\Http\Controllers\CRM\LeadsController::class, 'getSources'])->name('crm-leads.sources')->middleware('auth');
Route::get('/crm-leads/potential-logins', [App\Http\Controllers\CRM\LeadsController::class, 'findPotentialLogins'])->name('crm-leads.potential-logins')->middleware('auth');
Route::get('/crm-leads/potential-clients', [App\Http\Controllers\CRM\LeadsController::class, 'findPotentialClients'])->name('crm-leads.potential-clients')->middleware('auth');
Route::post('/crm-leads/parse-import', [App\Http\Controllers\CRM\LeadsController::class, 'parseImportFile'])->name('crm-leads.parse-import')->middleware('auth');
Route::post('/crm-leads/process-import', [App\Http\Controllers\CRM\LeadsController::class, 'processImport'])->name('crm-leads.process-import')->middleware('auth');
Route::post('/crm-leads/custom-data', [App\Http\Controllers\CRM\LeadsController::class, 'addCustomData'])->name('crm-leads.add-custom-data')->middleware('auth');
Route::put('/crm-leads/custom-data', [App\Http\Controllers\CRM\LeadsController::class, 'updateCustomData'])->name('crm-leads.update-custom-data')->middleware('auth');
Route::delete('/crm-leads/custom-data', [App\Http\Controllers\CRM\LeadsController::class, 'deleteCustomData'])->name('crm-leads.delete-custom-data')->middleware('auth');
Route::post('/crm-leads/link-store-login', [App\Http\Controllers\CRM\LeadsController::class, 'linkStoreLogin'])->name('crm-leads.link-store-login')->middleware('auth');
Route::post('/crm-leads/unlink-store-login', [App\Http\Controllers\CRM\LeadsController::class, 'unlinkStoreLogin'])->name('crm-leads.unlink-store-login')->middleware('auth');
Route::post('/crm-leads/link-client', [App\Http\Controllers\CRM\LeadsController::class, 'linkClient'])->name('crm-leads.link-client')->middleware('auth');
Route::post('/crm-leads/unlink-client', [App\Http\Controllers\CRM\LeadsController::class, 'unlinkClient'])->name('crm-leads.unlink-client')->middleware('auth');
Route::get('/crm-leads/linked-connections', [App\Http\Controllers\CRM\LeadsController::class, 'getLinkedConnections'])->name('crm-leads.linked-connections')->middleware('auth');

// CRM Business Contacts routes
Route::get('/crm-business-contacts', [App\Http\Controllers\CRM\BusinessContactsController::class, 'index'])->name('crm-business-contacts')->middleware('auth');
Route::get('/crm-business-contacts-add', [App\Http\Controllers\CRM\BusinessContactsController::class, 'create'])->name('crm-business-contacts.create')->middleware('auth');
Route::post('/crm-business-contacts-add', [App\Http\Controllers\CRM\BusinessContactsController::class, 'store'])->name('crm-business-contacts.store')->middleware('auth');
Route::get('/crm-business-contacts-view', [App\Http\Controllers\CRM\BusinessContactsController::class, 'show'])->name('crm-business-contacts.show')->middleware('auth');
Route::get('/crm-business-contacts-edit', [App\Http\Controllers\CRM\BusinessContactsController::class, 'edit'])->name('crm-business-contacts.edit')->middleware('auth');
Route::put('/crm-business-contacts', [App\Http\Controllers\CRM\BusinessContactsController::class, 'update'])->name('crm-business-contacts.update')->middleware('auth');
Route::delete('/crm-business-contacts/{id}', [App\Http\Controllers\CRM\BusinessContactsController::class, 'destroy'])->name('crm-business-contacts.destroy')->middleware('auth');
Route::post('/crm-business-contacts/update-status', [App\Http\Controllers\CRM\BusinessContactsController::class, 'updateStatus'])->name('crm-business-contacts.update-status')->middleware('auth');
Route::post('/crm-business-contacts/update-last-contact', [App\Http\Controllers\CRM\BusinessContactsController::class, 'updateLastContact'])->name('crm-business-contacts.update-last-contact')->middleware('auth');

// CRM Forms routes
Route::get('/crm-forms', [App\Http\Controllers\CRM\CrmFormsController::class, 'index'])->name('crm-forms')->middleware('auth');
Route::get('/crm-forms-create', [App\Http\Controllers\CRM\CrmFormsController::class, 'create'])->name('crm-forms.create')->middleware('auth');
Route::post('/crm-forms-store', [App\Http\Controllers\CRM\CrmFormsController::class, 'store'])->name('crm-forms.store')->middleware('auth');
Route::get('/crm-forms-edit', [App\Http\Controllers\CRM\CrmFormsController::class, 'edit'])->name('crm-forms.edit')->middleware('auth');
Route::put('/crm-forms-update', [App\Http\Controllers\CRM\CrmFormsController::class, 'update'])->name('crm-forms.update')->middleware('auth');
Route::delete('/crm-forms-delete', [App\Http\Controllers\CRM\CrmFormsController::class, 'destroy'])->name('crm-forms.destroy')->middleware('auth');
Route::post('/crm-forms-duplicate', [App\Http\Controllers\CRM\CrmFormsController::class, 'duplicate'])->name('crm-forms.duplicate')->middleware('auth');
Route::post('/crm-forms-toggle-status', [App\Http\Controllers\CRM\CrmFormsController::class, 'toggleStatus'])->name('crm-forms.toggle-status')->middleware('auth');
Route::get('/crm-forms-preview', [App\Http\Controllers\CRM\CrmFormsController::class, 'preview'])->name('crm-forms.preview')->middleware('auth');
Route::get('/crm-forms-submissions', [App\Http\Controllers\CRM\CrmFormsController::class, 'submissions'])->name('crm-forms.submissions')->middleware('auth');
Route::get('/crm-forms-submission', [App\Http\Controllers\CRM\CrmFormsController::class, 'getSubmission'])->name('crm-forms.submission')->middleware('auth');
Route::delete('/crm-forms-submission-delete', [App\Http\Controllers\CRM\CrmFormsController::class, 'deleteSubmission'])->name('crm-forms.submission.delete')->middleware('auth');
Route::get('/crm-forms-export', [App\Http\Controllers\CRM\CrmFormsController::class, 'exportSubmissions'])->name('crm-forms.export')->middleware('auth');
Route::post('/crm-forms-upload-image', [App\Http\Controllers\CRM\CrmFormsController::class, 'uploadImage'])->name('crm-forms.upload-image')->middleware('auth');
Route::post('/crm-forms-generate-api-key', [App\Http\Controllers\CRM\CrmFormsController::class, 'generateApiKey'])->name('crm-forms.generate-api-key')->middleware('auth');
Route::post('/crm-forms-toggle-api', [App\Http\Controllers\CRM\CrmFormsController::class, 'toggleApi'])->name('crm-forms.toggle-api')->middleware('auth');
Route::get('/crm-forms-lead-fields', [App\Http\Controllers\CRM\CrmFormsController::class, 'getLeadFields'])->name('crm-forms.lead-fields')->middleware('auth');

// CRM Form Triggers routes
Route::get('/crm-forms-triggers', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'index'])->name('crm-forms-triggers')->middleware('auth');
Route::get('/crm-forms-triggers-builder', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'builder'])->name('crm-forms-triggers.builder')->middleware('auth');
Route::post('/crm-forms-triggers-store', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'store'])->name('crm-forms-triggers.store')->middleware('auth');
Route::put('/crm-forms-triggers-update', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'update'])->name('crm-forms-triggers.update')->middleware('auth');
Route::delete('/crm-forms-triggers-delete', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'destroy'])->name('crm-forms-triggers.destroy')->middleware('auth');
Route::post('/crm-forms-triggers-toggle', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'toggleStatus'])->name('crm-forms-triggers.toggle')->middleware('auth');
Route::get('/crm-forms-triggers-logs', [App\Http\Controllers\CRM\CrmFormTriggersController::class, 'logs'])->name('crm-forms-triggers.logs')->middleware('auth');

// Public Form routes (no auth required)
Route::get('/f/{slug}', [App\Http\Controllers\CRM\PublicFormController::class, 'show'])->name('public-form.show');
Route::post('/f/{slug}/submit', [App\Http\Controllers\CRM\PublicFormController::class, 'submit'])->name('public-form.submit');

// API Documentation routes
Route::get('/api-docs-leads', [App\Http\Controllers\Api\ApiDocumentationController::class, 'leads'])->name('api-docs.leads')->middleware('auth');
Route::post('/api-docs/regenerate-key', [App\Http\Controllers\Api\ApiDocumentationController::class, 'regenerateApiKey'])->name('api-docs.regenerate-key')->middleware('auth');

// AI Technician KB Docs Settings routes (legacy - kept for backwards compatibility)

// AI Technician Unified Knowledge Base routes

// AI Technician External Products routes (for Knowledge Base)
// Product image management routes

// Product document management routes

// AI Technician Reply Flow routes (single settings page)

// AI Technician Query Rules routes

// AI Technician KB Websites Settings routes
// Settings routes must come BEFORE {id} routes to avoid "settings" being treated as an ID
// Routes with {id} parameter

// AI Technician Settings routes

// AI Technician Image Search Settings routes (MUST be before {provider} wildcard)

// AI Technician Access Tags routes (MUST be before {provider} wildcard)

// AI Technician Currency Settings routes

// AI Technician Avatar Settings routes

// AI Provider Settings (wildcard routes - MUST be AFTER specific routes)

// AI Technician Clients routes

// AI Technician KB Images routes

// AI Technician - Chat Routes

// AI Technician - Chat Errors Routes

// ==================== RECOMMENDATION MODULE ====================

// Generate Recommendations - Main routes

// Recommendation Settings - Main page

// Recommendation Settings - Access Tags routes

// Recommendation Settings - API Provider routes (wildcard - MUST be after specific routes)

// ==================== ANI-SENSO MEDIA ====================
// What the members drew, photographed and mapped, and what their teams did in
// the Collab Room. Read and remove; the apps themselves are where things are
// made.
Route::get('/anisenso-media-gallery', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'gallery'])->name('anisenso-media-gallery')->middleware('auth');
Route::get('/anisenso-media-gallery-data', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'galleryData'])->name('anisenso-media-gallery.data')->middleware('auth');
Route::delete('/anisenso-media-gallery-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'galleryDestroy'])->name('anisenso-media-gallery.delete')->middleware('auth');

Route::get('/anisenso-media-drawings', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'drawings'])->name('anisenso-media-drawings')->middleware('auth');
Route::get('/anisenso-media-drawings-data', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'drawingsData'])->name('anisenso-media-drawings.data')->middleware('auth');
Route::delete('/anisenso-media-drawings-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'drawingDestroy'])->name('anisenso-media-drawings.delete')->middleware('auth');

Route::get('/anisenso-media-maps', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'maps'])->name('anisenso-media-maps')->middleware('auth');
Route::get('/anisenso-media-maps-data', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'mapsData'])->name('anisenso-media-maps.data')->middleware('auth');
Route::get('/anisenso-media-maps-one', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'mapShow'])->name('anisenso-media-maps.show')->middleware('auth');
Route::delete('/anisenso-media-maps-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'mapDestroy'])->name('anisenso-media-maps.delete')->middleware('auth');

Route::get('/anisenso-media-notes', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'notes'])->name('anisenso-media-notes')->middleware('auth');
Route::get('/anisenso-media-notes-data', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'notesData'])->name('anisenso-media-notes.data')->middleware('auth');
Route::get('/anisenso-media-notes-one', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'noteShow'])->name('anisenso-media-notes.show')->middleware('auth');
Route::delete('/anisenso-media-notes-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'noteDestroy'])->name('anisenso-media-notes.delete')->middleware('auth');

Route::get('/anisenso-media-reels', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'reels'])->name('anisenso-media-reels')->middleware('auth');
Route::get('/anisenso-media-reels-data', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'reelsData'])->name('anisenso-media-reels.data')->middleware('auth');
Route::delete('/anisenso-media-reels-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'reelDestroy'])->name('anisenso-media-reels.delete')->middleware('auth');

Route::get('/anisenso-media-rooms', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'rooms'])->name('anisenso-media-rooms')->middleware('auth');
Route::get('/anisenso-media-rooms-data', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'roomsData'])->name('anisenso-media-rooms.data')->middleware('auth');
Route::get('/anisenso-media-rooms-one', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'roomShow'])->name('anisenso-media-rooms.show')->middleware('auth');
Route::post('/anisenso-media-rooms-message-post', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'roomMessagePost'])->name('anisenso-media-rooms.message.post')
    ->middleware('auth');
Route::delete('/anisenso-media-rooms-message-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'roomMessageDestroy'])->name('anisenso-media-rooms.message.delete')->middleware('auth');
Route::delete('/anisenso-media-rooms-recording-delete', [App\Http\Controllers\aniSensoAdmin\AnisystemMediaController::class, 'roomRecordingDestroy'])->name('anisenso-media-rooms.recording.delete')->middleware('auth');

// ==================== KNOWLEDGEBASE MODULE ====================

// Crop Breeds
Route::get('/knowledgebase-crop-breeds', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'index'])->name('knowledgebase.crop-breeds')->middleware('auth');
Route::get('/knowledgebase-crop-breeds-create', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'create'])->name('knowledgebase.crop-breeds.create')->middleware('auth');
Route::post('/knowledgebase-crop-breeds-create', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'store'])->name('knowledgebase.crop-breeds.store')->middleware('auth');
Route::get('/knowledgebase-crop-breeds-view', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'show'])->name('knowledgebase.crop-breeds.show')->middleware('auth');
Route::get('/knowledgebase-crop-breeds-edit', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'edit'])->name('knowledgebase.crop-breeds.edit')->middleware('auth');
Route::put('/knowledgebase-crop-breeds-update', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'update'])->name('knowledgebase.crop-breeds.update')->middleware('auth');
Route::delete('/knowledgebase-crop-breeds-delete', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'destroy'])->name('knowledgebase.crop-breeds.destroy')->middleware('auth');
Route::post('/knowledgebase-crop-breeds-toggle-status', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'toggleStatus'])->name('knowledgebase.crop-breeds.toggle-status')->middleware('auth');
Route::get('/knowledgebase-crop-breeds-api-breeds', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'getBreedsByCriteria'])->name('knowledgebase.crop-breeds.api.breeds')->middleware('auth');
Route::get('/knowledgebase-crop-breeds-api-detail', [App\Http\Controllers\Knowledgebase\CropBreedsController::class, 'getBreedDetail'])->name('knowledgebase.crop-breeds.api.detail')->middleware('auth');

// ==================== RESORT GURU MODULE ====================
// All routes use single-level URLs; IDs pass via ?id= query string (matches the knowledgebase + crm-forms convention).
// Route names keep dot notation; only URL patterns are flat.

// Dashboard
Route::get('/resort-guru', [App\Http\Controllers\resortGuruAdmin\ResortGuruDashboardController::class, 'index'])->name('resort-guru.dashboard')->middleware('auth');

// Keywords
Route::get('/resort-guru-keywords', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'index'])->name('resort-guru-keywords.index')->middleware('auth');
Route::get('/resort-guru-keywords-create', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'create'])->name('resort-guru-keywords.create')->middleware('auth');
Route::post('/resort-guru-keywords-store', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'store'])->name('resort-guru-keywords.store')->middleware('auth');
Route::get('/resort-guru-keywords-edit', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'edit'])->name('resort-guru-keywords.edit')->middleware('auth');
Route::put('/resort-guru-keywords-update', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'update'])->name('resort-guru-keywords.update')->middleware('auth');
Route::delete('/resort-guru-keywords-delete', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'destroy'])->name('resort-guru-keywords.destroy')->middleware('auth');
Route::post('/resort-guru-keywords-import', [App\Http\Controllers\resortGuruAdmin\RgKeywordsController::class, 'import'])->name('resort-guru-keywords.import')->middleware('auth');

// SEO Pages — accessed via Keywords > Pages (no standalone index)
Route::get('/resort-guru-keywords-pages', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'keywordPages'])->name('resort-guru-keywords-pages.index')->middleware('auth');
Route::get('/resort-guru-keywords-pages-create', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'createForm'])->name('resort-guru-keywords-pages.create')->middleware('auth');
Route::post('/resort-guru-keywords-pages-store', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'store'])->name('resort-guru-keywords-pages.store')->middleware('auth');
Route::delete('/resort-guru-keywords-pages-delete', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'destroy'])->name('resort-guru-keywords-pages.delete')->middleware('auth');
Route::post('/resort-guru-keywords-pages-set-primary', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'setPrimary'])->name('resort-guru-keywords-pages.set-primary')->middleware('auth');
Route::get('/resort-guru-pages-edit', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'edit'])->name('resort-guru-pages.edit')->middleware('auth');
Route::get('/resort-guru-pages-live-edit', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'liveEdit'])->name('resort-guru-pages.live-edit')->middleware('auth');
Route::get('/resort-guru-pages-meta-edit', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'editMetaSingle'])->name('resort-guru-pages.meta-edit')->middleware('auth');
Route::post('/resort-guru-pages-meta-update', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'updateMetaSingle'])->name('resort-guru-pages.meta-update')->middleware('auth');
Route::put('/resort-guru-pages-update', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'update'])->name('resort-guru-pages.update')->middleware('auth');
Route::post('/resort-guru-pages-toggle-publish', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'togglePublish'])->name('resort-guru-pages.toggle-publish')->middleware('auth');
Route::post('/resort-guru-pages-ai-generate', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'aiGenerate'])->name('resort-guru-pages.ai-generate')->middleware('auth');
Route::get('/resort-guru-pages-seo-analyze', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'seoAnalyze'])->name('resort-guru-pages.seo-analyze')->middleware('auth');

// Clients (resort owners)
Route::get('/resort-guru-owners', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'index'])->name('resort-guru-owners.index')->middleware('auth');
Route::get('/resort-guru-owners-create', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'create'])->name('resort-guru-owners.create')->middleware('auth');
Route::post('/resort-guru-owners-store', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'store'])->name('resort-guru-owners.store')->middleware('auth');
Route::get('/resort-guru-owners-show', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'show'])->name('resort-guru-owners.show')->middleware('auth');
Route::post('/resort-guru-owners-update', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'update'])->name('resort-guru-owners.update')->middleware('auth');
Route::post('/resort-guru-owners-toggle-status', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'toggleStatus'])->name('resort-guru-owners.toggle-status')->middleware('auth');
Route::post('/resort-guru-owners-reset-password', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'resetPassword'])->name('resort-guru-owners.reset-password')->middleware('auth');
Route::post('/resort-guru-owners-credit-gp', [App\Http\Controllers\resortGuruAdmin\RgOwnersController::class, 'creditGp'])->name('resort-guru-owners.credit-gp')->middleware('auth');

// Resorts
Route::get('/resort-guru-resorts', [App\Http\Controllers\resortGuruAdmin\RgResortsController::class, 'index'])->name('resort-guru-resorts.index')->middleware('auth');
Route::get('/resort-guru-resorts-show', [App\Http\Controllers\resortGuruAdmin\RgResortsController::class, 'show'])->name('resort-guru-resorts.show')->middleware('auth');
Route::post('/resort-guru-resorts-approve', [App\Http\Controllers\resortGuruAdmin\RgResortsController::class, 'approve'])->name('resort-guru-resorts.approve')->middleware('auth');
Route::post('/resort-guru-resorts-reject', [App\Http\Controllers\resortGuruAdmin\RgResortsController::class, 'reject'])->name('resort-guru-resorts.reject')->middleware('auth');
Route::post('/resort-guru-resorts-suspend', [App\Http\Controllers\resortGuruAdmin\RgResortsController::class, 'suspend'])->name('resort-guru-resorts.suspend')->middleware('auth');

// Gold Points
Route::get('/resort-guru-gp', [App\Http\Controllers\resortGuruAdmin\RgGoldPointsController::class, 'index'])->name('resort-guru-gp.index')->middleware('auth');
Route::post('/resort-guru-gp-adjust', [App\Http\Controllers\resortGuruAdmin\RgGoldPointsController::class, 'adjust'])->name('resort-guru-gp.adjust')->middleware('auth');

// Listings & Bids
Route::get('/resort-guru-listings', [App\Http\Controllers\resortGuruAdmin\RgListingsController::class, 'index'])->name('resort-guru-listings.index')->middleware('auth');
Route::get('/resort-guru-listings-show', [App\Http\Controllers\resortGuruAdmin\RgListingsController::class, 'show'])->name('resort-guru-listings.show')->middleware('auth');

// GCash Approvals
Route::get('/resort-guru-gcash', [App\Http\Controllers\resortGuruAdmin\RgGcashApprovalsController::class, 'index'])->name('resort-guru-gcash.index')->middleware('auth');
Route::get('/resort-guru-gcash-show', [App\Http\Controllers\resortGuruAdmin\RgGcashApprovalsController::class, 'show'])->name('resort-guru-gcash.show')->middleware('auth');
Route::post('/resort-guru-gcash-approve', [App\Http\Controllers\resortGuruAdmin\RgGcashApprovalsController::class, 'approve'])->name('resort-guru-gcash.approve')->middleware('auth');
Route::post('/resort-guru-gcash-reject', [App\Http\Controllers\resortGuruAdmin\RgGcashApprovalsController::class, 'reject'])->name('resort-guru-gcash.reject')->middleware('auth');

// Business Inquiries ("List your business" form on the frontend; intake is in routes/api.php)
Route::get('/resort-guru-inquiries', [App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::class, 'index'])->name('resort-guru-inquiries.index')->middleware('auth');
Route::get('/resort-guru-inquiries-show', [App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::class, 'show'])->name('resort-guru-inquiries.show')->middleware('auth');
Route::post('/resort-guru-inquiries-update', [App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::class, 'update'])->name('resort-guru-inquiries.update')->middleware('auth');
Route::delete('/resort-guru-inquiries-delete', [App\Http\Controllers\resortGuruAdmin\RgBusinessInquiriesController::class, 'destroy'])->name('resort-guru-inquiries.destroy')->middleware('auth');

// Blog
Route::get('/resort-guru-blog', [App\Http\Controllers\resortGuruAdmin\RgBlogController::class, 'index'])->name('resort-guru-blog.index')->middleware('auth');
Route::get('/resort-guru-blog-create', [App\Http\Controllers\resortGuruAdmin\RgBlogController::class, 'create'])->name('resort-guru-blog.create')->middleware('auth');
Route::post('/resort-guru-blog-store', [App\Http\Controllers\resortGuruAdmin\RgBlogController::class, 'store'])->name('resort-guru-blog.store')->middleware('auth');
Route::get('/resort-guru-blog-edit', [App\Http\Controllers\resortGuruAdmin\RgBlogController::class, 'edit'])->name('resort-guru-blog.edit')->middleware('auth');
Route::put('/resort-guru-blog-update', [App\Http\Controllers\resortGuruAdmin\RgBlogController::class, 'update'])->name('resort-guru-blog.update')->middleware('auth');
Route::delete('/resort-guru-blog-delete', [App\Http\Controllers\resortGuruAdmin\RgBlogController::class, 'destroy'])->name('resort-guru-blog.destroy')->middleware('auth');

// Restaurants (master list — drives Food Trip listings + resort-page Restaurant Recommendations)
Route::get('/resort-guru-restaurants', [App\Http\Controllers\resortGuruAdmin\RgRestaurantsController::class, 'index'])->name('resort-guru-restaurants.index')->middleware('auth');

// Adventures (master list — surf schools, ATV, dive, paintball — for the Memorable Adventures section)
Route::get('/resort-guru-adventures', [App\Http\Controllers\resortGuruAdmin\RgAdventuresController::class, 'index'])->name('resort-guru-adventures.index')->middleware('auth');

// Fiestas (Activities > Fiestas vertical — full CRUD + content block builder)
Route::get('/resort-guru-fiestas',                    [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'index'])->name('resort-guru-fiestas.index')->middleware('auth');
Route::get('/resort-guru-fiestas/create',             [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'create'])->name('resort-guru-fiestas.create')->middleware('auth');
Route::post('/resort-guru-fiestas',                   [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'store'])->name('resort-guru-fiestas.store')->middleware('auth');
Route::get('/resort-guru-fiestas/{id}/edit',          [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'edit'])->name('resort-guru-fiestas.edit')->middleware('auth');
Route::put('/resort-guru-fiestas/{id}',               [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'update'])->name('resort-guru-fiestas.update')->middleware('auth');
Route::delete('/resort-guru-fiestas/{id}',            [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'destroy'])->name('resort-guru-fiestas.destroy')->middleware('auth');
Route::get('/resort-guru-fiestas/{id}/blocks',        [App\Http\Controllers\resortGuruAdmin\RgFiestasController::class, 'blocks'])->name('resort-guru-fiestas.blocks')->middleware('auth');

// Food Trip (separate keyword + page modules — different bid pool from resorts)
// Food keywords/pages now live inside the unified Keywords screen (Food tab / SEO Pages view); old URLs redirect there.
Route::get('/resort-guru-food-keywords', fn() => redirect()->route('resort-guru-keywords.index', ['category' => 'food']))->name('resort-guru-food-keywords.index')->middleware('auth');
Route::get('/resort-guru-food-pages', fn() => redirect()->route('resort-guru-keywords.index', ['category' => 'food', 'view' => 'pages']))->name('resort-guru-food-pages.index')->middleware('auth');

// Tourist Spots (builder for the carousel + typeahead search index)
Route::get('/resort-guru-spots', [App\Http\Controllers\resortGuruAdmin\RgSpotsController::class, 'index'])->name('resort-guru-spots.index')->middleware('auth');
Route::get('/resort-guru-tourist-spots', [App\Http\Controllers\resortGuruAdmin\RgTouristSpotsController::class, 'index'])->name('resort-guru-tourist-spots.index')->middleware('auth');
Route::get('/resort-guru-tourist-spots-create', [App\Http\Controllers\resortGuruAdmin\RgTouristSpotsController::class, 'create'])->name('resort-guru-tourist-spots.create')->middleware('auth');
Route::post('/resort-guru-tourist-spots-store', [App\Http\Controllers\resortGuruAdmin\RgTouristSpotsController::class, 'store'])->name('resort-guru-tourist-spots.store')->middleware('auth');
Route::get('/resort-guru-tourist-spots-edit', [App\Http\Controllers\resortGuruAdmin\RgTouristSpotsController::class, 'edit'])->name('resort-guru-tourist-spots.edit')->middleware('auth');
Route::post('/resort-guru-tourist-spots-update', [App\Http\Controllers\resortGuruAdmin\RgTouristSpotsController::class, 'update'])->name('resort-guru-tourist-spots.update')->middleware('auth');
Route::post('/resort-guru-tourist-spots-delete', [App\Http\Controllers\resortGuruAdmin\RgTouristSpotsController::class, 'destroy'])->name('resort-guru-tourist-spots.destroy')->middleware('auth');

// Static Pages
Route::get('/resort-guru-static', [App\Http\Controllers\resortGuruAdmin\RgStaticPagesController::class, 'index'])->name('resort-guru-static.index')->middleware('auth');
Route::get('/resort-guru-static-edit', [App\Http\Controllers\resortGuruAdmin\RgStaticPagesController::class, 'edit'])->name('resort-guru-static.edit')->middleware('auth');
Route::put('/resort-guru-static-update', [App\Http\Controllers\resortGuruAdmin\RgStaticPagesController::class, 'update'])->name('resort-guru-static.update')->middleware('auth');
Route::get('/resort-guru-static-seo-analyze', [App\Http\Controllers\resortGuruAdmin\RgStaticPagesController::class, 'seoAnalyze'])->name('resort-guru-static.seo-analyze')->middleware('auth');
Route::get('/resort-guru-static-live-edit', [App\Http\Controllers\resortGuruAdmin\RgStaticPagesController::class, 'liveEdit'])->name('resort-guru-static.live-edit')->middleware('auth');

// Media Library
Route::get('/resort-guru-media', [App\Http\Controllers\resortGuruAdmin\RgMediaController::class, 'index'])->name('resort-guru-media.index')->middleware('auth');
Route::get('/resort-guru-media-show', [App\Http\Controllers\resortGuruAdmin\RgMediaController::class, 'show'])->name('resort-guru-media.show')->middleware('auth');
Route::post('/resort-guru-media-upload', [App\Http\Controllers\resortGuruAdmin\RgMediaController::class, 'upload'])->name('resort-guru-media.upload')->middleware('auth');
Route::post('/resort-guru-media-delete', [App\Http\Controllers\resortGuruAdmin\RgMediaController::class, 'destroy'])->name('resort-guru-media.delete')->middleware('auth');
Route::post('/resort-guru-media-update-meta', [App\Http\Controllers\resortGuruAdmin\RgMediaController::class, 'updateMeta'])->name('resort-guru-media.update-meta')->middleware('auth');

// Settings
Route::get('/resort-guru-settings', [App\Http\Controllers\resortGuruAdmin\RgSettingsController::class, 'index'])->name('resort-guru-settings.index')->middleware('auth');
Route::post('/resort-guru-settings-update', [App\Http\Controllers\resortGuruAdmin\RgSettingsController::class, 'update'])->name('resort-guru-settings.update')->middleware('auth');

// Test Guides (developer/QA reference page)
Route::get('/resort-guru-test-guides', [App\Http\Controllers\resortGuruAdmin\RgSettingsController::class, 'testGuides'])->name('resort-guru-test-guides.index')->middleware('auth');

// TinyMCE image uploads scoped to resort-guru
Route::post('/resort-guru-upload-image', [App\Http\Controllers\resortGuruAdmin\RgSeoPagesController::class, 'uploadImage'])->name('resort-guru.upload-image')->middleware('auth');

// Blog comments (moderation queue)
Route::get('/resort-guru-blog-comments', [App\Http\Controllers\resortGuruAdmin\RgBlogCommentsController::class, 'index'])->name('resort-guru-blog-comments.index')->middleware('auth');
Route::post('/resort-guru-blog-comments-status', [App\Http\Controllers\resortGuruAdmin\RgBlogCommentsController::class, 'setStatus'])->name('resort-guru-blog-comments.status')->middleware('auth');
Route::post('/resort-guru-blog-comments-delete', [App\Http\Controllers\resortGuruAdmin\RgBlogCommentsController::class, 'destroy'])->name('resort-guru-blog-comments.delete')->middleware('auth');

// Schemas (read-only viewer + custom JSON-LD overrides per SEO page)
Route::get('/resort-guru-schemas', [App\Http\Controllers\resortGuruAdmin\RgSchemasController::class, 'index'])->name('resort-guru-schemas.index')->middleware('auth');
Route::get('/resort-guru-schemas-edit', [App\Http\Controllers\resortGuruAdmin\RgSchemasController::class, 'editForPage'])->name('resort-guru-schemas.edit')->middleware('auth');
Route::post('/resort-guru-schemas-update', [App\Http\Controllers\resortGuruAdmin\RgSchemasController::class, 'updateForPage'])->name('resort-guru-schemas.update')->middleware('auth');
Route::get('/resort-guru-schemas-preview', [App\Http\Controllers\resortGuruAdmin\RgSchemasController::class, 'preview'])->name('resort-guru-schemas.preview')->middleware('auth');

// Reviews (positive social proof on destination/keyword pages)
Route::get('/resort-guru-reviews', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'index'])->name('resort-guru-reviews.index')->middleware('auth');
Route::get('/resort-guru-reviews-create', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'create'])->name('resort-guru-reviews.create')->middleware('auth');
Route::post('/resort-guru-reviews-store', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'store'])->name('resort-guru-reviews.store')->middleware('auth');
Route::get('/resort-guru-reviews-edit', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'edit'])->name('resort-guru-reviews.edit')->middleware('auth');
Route::post('/resort-guru-reviews-update', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'update'])->name('resort-guru-reviews.update')->middleware('auth');
Route::post('/resort-guru-reviews-delete', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'destroy'])->name('resort-guru-reviews.delete')->middleware('auth');
Route::post('/resort-guru-reviews-generate', [App\Http\Controllers\resortGuruAdmin\RgReviewsController::class, 'generate'])->name('resort-guru-reviews.generate')->middleware('auth');

// Authors (bylines shown on keyword pages)
Route::get('/resort-guru-authors', [App\Http\Controllers\resortGuruAdmin\RgAuthorsController::class, 'index'])->name('resort-guru-authors.index')->middleware('auth');
Route::get('/resort-guru-authors-create', [App\Http\Controllers\resortGuruAdmin\RgAuthorsController::class, 'create'])->name('resort-guru-authors.create')->middleware('auth');
Route::post('/resort-guru-authors-store', [App\Http\Controllers\resortGuruAdmin\RgAuthorsController::class, 'store'])->name('resort-guru-authors.store')->middleware('auth');
Route::get('/resort-guru-authors-edit', [App\Http\Controllers\resortGuruAdmin\RgAuthorsController::class, 'edit'])->name('resort-guru-authors.edit')->middleware('auth');
Route::post('/resort-guru-authors-update', [App\Http\Controllers\resortGuruAdmin\RgAuthorsController::class, 'update'])->name('resort-guru-authors.update')->middleware('auth');
Route::post('/resort-guru-authors-delete', [App\Http\Controllers\resortGuruAdmin\RgAuthorsController::class, 'destroy'])->name('resort-guru-authors.delete')->middleware('auth');

// Content Blocks (polymorphic: seo_page, blog_post, static_page, homepage)
Route::get('/resort-guru-blocks-list', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'list'])->name('resort-guru-blocks.list')->middleware('auth');
Route::get('/resort-guru-blocks-edit-single', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'editSingle'])->name('resort-guru-blocks.edit-single')->middleware('auth');
Route::post('/resort-guru-blocks-save', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'save'])->name('resort-guru-blocks.save')->middleware('auth');
Route::post('/resort-guru-blocks-delete', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'destroy'])->name('resort-guru-blocks.delete')->middleware('auth');
Route::post('/resort-guru-blocks-reorder', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'reorder'])->name('resort-guru-blocks.reorder')->middleware('auth');
Route::post('/resort-guru-blocks-upload-media', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'uploadMedia'])->name('resort-guru-blocks.upload-media')->middleware('auth');
Route::get('/resort-guru-blocks-media-list', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'mediaList'])->name('resort-guru-blocks.media-list')->middleware('auth');
Route::post('/resort-guru-blocks-update-image', [App\Http\Controllers\resortGuruAdmin\RgBlocksController::class, 'updateImage'])->name('resort-guru-blocks.update-image')->middleware('auth');

// RSS Feeds: DS AXIS's own RSS.app (sources, combined feeds, and their public addresses)
Route::get('/rss-feeds', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'index'])->name('rss-feeds')->middleware('auth');
Route::get('/rss-feeds-sources', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'sources'])->name('rss-feeds.sources')->middleware('auth');
Route::get('/rss-feeds-preview', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'preview'])->name('rss-feeds.preview')->middleware('auth');
Route::post('/rss-feeds-source', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'storeSource'])->name('rss-feeds.source.store')->middleware('auth');
Route::post('/rss-feeds-source-test', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'testSource'])->name('rss-feeds.source.test')->middleware('auth');
Route::put('/rss-feeds-source/{id}', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'updateSource'])->whereNumber('id')->name('rss-feeds.source.update')->middleware('auth');
Route::delete('/rss-feeds-source/{id}', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'destroySource'])->whereNumber('id')->name('rss-feeds.source.destroy')->middleware('auth');
Route::post('/rss-feeds-source/{id}/toggle', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'toggleSource'])->whereNumber('id')->name('rss-feeds.source.toggle')->middleware('auth');
Route::post('/rss-feeds-source/{id}/refresh', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'refreshSource'])->whereNumber('id')->name('rss-feeds.source.refresh')->middleware('auth');
Route::post('/rss-feeds-bundle', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'storeBundle'])->name('rss-feeds.bundle.store')->middleware('auth');
Route::put('/rss-feeds-bundle/{id}', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'updateBundle'])->whereNumber('id')->name('rss-feeds.bundle.update')->middleware('auth');
Route::delete('/rss-feeds-bundle/{id}', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'destroyBundle'])->whereNumber('id')->name('rss-feeds.bundle.destroy')->middleware('auth');
Route::post('/rss-feeds-bundle/{id}/toggle', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'toggleBundle'])->whereNumber('id')->name('rss-feeds.bundle.toggle')->middleware('auth');
Route::post('/rss-feeds-bundle/{id}/refresh', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'refreshBundle'])->whereNumber('id')->name('rss-feeds.bundle.refresh')->middleware('auth');
Route::post('/rss-feeds-compilation', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'storeCompilation'])->name('rss-feeds.compilation.store')->middleware('auth');
Route::put('/rss-feeds-compilation/{id}', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'updateCompilation'])->whereNumber('id')->name('rss-feeds.compilation.update')->middleware('auth');
Route::post('/rss-feeds-item/{id}/hide', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'hideItem'])->whereNumber('id')->name('rss-feeds.item.hide')->middleware('auth');
Route::post('/rss-feeds-cron-key', [App\Http\Controllers\RssFeeds\RssFeedsController::class, 'newCronKey'])->name('rss-feeds.cron-key')->middleware('auth');
// Public: a combined feed's address (no login, like an RSS.app address)
Route::get('/rss/{token}.xml', [App\Http\Controllers\RssFeeds\RssOutputController::class, 'show'])->where('token', '[A-Za-z0-9]{8,32}')->name('rss.output');
// Public: the cron address a cron service calls when the scheduler is not running (secret key)
Route::get('/rss-cron', [App\Http\Controllers\RssFeeds\RssOutputController::class, 'cron'])->name('rss.cron');

// ==================== GAMES MODULE ====================
// The games Dragon Scale publishes. Salpakan Tactics! (game key "salpakan"):
// its players, their play, its sales and its analytics codes, kept in step
// with the game server by games:sync every 15 minutes. Single-level URLs, ids
// after the question mark, like the rest of the admin.
Route::get('/games-salpakan-players', [App\Http\Controllers\Games\SalpakanPlayersController::class, 'index'])->name('games-salpakan-players.index')->middleware('auth');
Route::get('/games-salpakan-players-data', [App\Http\Controllers\Games\SalpakanPlayersController::class, 'data'])->name('games-salpakan-players.data')->middleware('auth');
Route::get('/games-salpakan-players-export', [App\Http\Controllers\Games\SalpakanPlayersController::class, 'export'])->name('games-salpakan-players.export')->middleware('auth');
Route::get('/games-salpakan-players-show', [App\Http\Controllers\Games\SalpakanPlayersController::class, 'show'])->name('games-salpakan-players.show')->middleware('auth');
Route::get('/games-salpakan-usage', [App\Http\Controllers\Games\SalpakanUsageController::class, 'index'])->name('games-salpakan-usage.index')->middleware('auth');
Route::get('/games-salpakan-usage-data', [App\Http\Controllers\Games\SalpakanUsageController::class, 'data'])->name('games-salpakan-usage.data')->middleware('auth');
Route::get('/games-salpakan-inactive', [App\Http\Controllers\Games\SalpakanUsageController::class, 'inactive'])->name('games-salpakan-inactive.index')->middleware('auth');
Route::get('/games-salpakan-inactive-data', [App\Http\Controllers\Games\SalpakanUsageController::class, 'inactiveData'])->name('games-salpakan-inactive.data')->middleware('auth');
Route::get('/games-salpakan-inactive-export', [App\Http\Controllers\Games\SalpakanUsageController::class, 'inactiveExport'])->name('games-salpakan-inactive.export')->middleware('auth');
Route::get('/games-salpakan-sales', [App\Http\Controllers\Games\SalpakanSalesController::class, 'index'])->name('games-salpakan-sales.index')->middleware('auth');
Route::get('/games-salpakan-sales-data', [App\Http\Controllers\Games\SalpakanSalesController::class, 'data'])->name('games-salpakan-sales.data')->middleware('auth');
Route::get('/games-salpakan-sales-totals', [App\Http\Controllers\Games\SalpakanSalesController::class, 'totals'])->name('games-salpakan-sales.totals')->middleware('auth');
Route::get('/games-salpakan-sales-export', [App\Http\Controllers\Games\SalpakanSalesController::class, 'export'])->name('games-salpakan-sales.export')->middleware('auth');
Route::get('/games-salpakan-reports', [App\Http\Controllers\Games\SalpakanReportsController::class, 'index'])->name('games-salpakan-reports.index')->middleware('auth');
Route::get('/games-salpakan-reports-sales', [App\Http\Controllers\Games\SalpakanReportsController::class, 'sales'])->name('games-salpakan-reports.sales')->middleware('auth');
Route::get('/games-salpakan-reports-usage', [App\Http\Controllers\Games\SalpakanReportsController::class, 'usage'])->name('games-salpakan-reports.usage')->middleware('auth');
Route::get('/games-salpakan-reports-location', [App\Http\Controllers\Games\SalpakanReportsController::class, 'location'])->name('games-salpakan-reports.location')->middleware('auth');
// Support: players' requests, read and answered live on the game server (nothing synced).
Route::get('/games-salpakan-support', [App\Http\Controllers\Games\SalpakanSupportController::class, 'index'])->name('games-salpakan-support.index')->middleware('auth');
Route::get('/games-salpakan-support-data', [App\Http\Controllers\Games\SalpakanSupportController::class, 'data'])->name('games-salpakan-support.data')->middleware('auth');
Route::get('/games-salpakan-support-show', [App\Http\Controllers\Games\SalpakanSupportController::class, 'show'])->name('games-salpakan-support.show')->middleware('auth');
Route::post('/games-salpakan-support-reply', [App\Http\Controllers\Games\SalpakanSupportController::class, 'reply'])->name('games-salpakan-support.reply')->middleware('auth');
Route::post('/games-salpakan-support-status', [App\Http\Controllers\Games\SalpakanSupportController::class, 'status'])->name('games-salpakan-support.status')->middleware('auth');
Route::get('/games-salpakan-settings', [App\Http\Controllers\Games\SalpakanSettingsController::class, 'index'])->name('games-salpakan-settings.index')->middleware('auth');
Route::post('/games-salpakan-settings-analytics', [App\Http\Controllers\Games\SalpakanSettingsController::class, 'saveAnalytics'])->name('games-salpakan-settings.analytics')->middleware('auth');
Route::post('/games-salpakan-settings-analytics-refresh', [App\Http\Controllers\Games\SalpakanSettingsController::class, 'refreshAnalytics'])->name('games-salpakan-settings.analytics-refresh')->middleware('auth');
Route::post('/games-salpakan-settings-sync', [App\Http\Controllers\Games\SalpakanSettingsController::class, 'syncNow'])->name('games-salpakan-settings.sync')->middleware('auth');
Route::post('/games-salpakan-settings-rate', [App\Http\Controllers\Games\SalpakanSettingsController::class, 'saveRate'])->name('games-salpakan-settings.rate')->middleware('auth');
Route::post('/games-salpakan-settings-acumbamail-retry', [App\Http\Controllers\Games\SalpakanSettingsController::class, 'retryAcumbamail'])->name('games-salpakan-settings.acumbamail-retry')->middleware('auth');

// Games > Website: the studio website (wehelpdigital/game-website) -- the games
// it features, its settings, and the web checkout's payments (GCash, read by the
// AI, approved here; the game server grants the item).
Route::get('/games-site', [App\Http\Controllers\Games\GamesSiteController::class, 'index'])->name('games-site.index')->middleware('auth');
Route::get('/games-site-edit', [App\Http\Controllers\Games\GamesSiteController::class, 'edit'])->name('games-site.edit')->middleware('auth');
Route::post('/games-site-save', [App\Http\Controllers\Games\GamesSiteController::class, 'save'])->name('games-site.save')->middleware('auth');
Route::post('/games-site-delete', [App\Http\Controllers\Games\GamesSiteController::class, 'destroy'])->name('games-site.delete')->middleware('auth');
Route::post('/games-site-settings', [App\Http\Controllers\Games\GamesSiteController::class, 'saveSite'])->name('games-site.settings')->middleware('auth');
Route::get('/games-payments', [App\Http\Controllers\Games\GamesPaymentsController::class, 'index'])->name('games-payments.index')->middleware('auth');
Route::get('/games-payments-show', [App\Http\Controllers\Games\GamesPaymentsController::class, 'show'])->name('games-payments.show')->middleware('auth');
Route::get('/games-payments-proof', [App\Http\Controllers\Games\GamesPaymentsController::class, 'proof'])->name('games-payments.proof')->middleware('auth');
Route::post('/games-payments-approve', [App\Http\Controllers\Games\GamesPaymentsController::class, 'approve'])->name('games-payments.approve')->middleware('auth');
Route::post('/games-payments-reject', [App\Http\Controllers\Games\GamesPaymentsController::class, 'reject'])->name('games-payments.reject')->middleware('auth');
Route::post('/games-payments-recheck', [App\Http\Controllers\Games\GamesPaymentsController::class, 'recheck'])->name('games-payments.recheck')->middleware('auth');
Route::post('/games-payments-deliver', [App\Http\Controllers\Games\GamesPaymentsController::class, 'deliver'])->name('games-payments.deliver')->middleware('auth');
Route::post('/games-payments-settings', [App\Http\Controllers\Games\GamesPaymentsController::class, 'saveSettings'])->name('games-payments.settings')->middleware('auth');
Route::post('/games-payments-paypal-test', [App\Http\Controllers\Games\GamesPaymentsController::class, 'testPaypal'])->name('games-payments.paypal-test')->middleware('auth');

// ==================== STREAMR MODULE ====================
// Streamr (the livestream-selling SaaS): sales from /ecom-orders, its clients
// (registry pushed by Streamr), payment reviews of Streamr orders (decided with
// the existing /ecom-orders verify endpoint), the support desk and the link
// status. Streamr is called through StreamrCallbacks (signed); it calls us at
// /api/streamr/v1 (routes/api.php). Single-level URLs, ids after the "?".
Route::get('/streamr-sales', [App\Http\Controllers\Streamr\StreamrSalesController::class, 'index'])->name('streamr-sales.index')->middleware('auth');
Route::get('/streamr-sales-data', [App\Http\Controllers\Streamr\StreamrSalesController::class, 'data'])->name('streamr-sales.data')->middleware('auth');
Route::get('/streamr-sales-export', [App\Http\Controllers\Streamr\StreamrSalesController::class, 'export'])->name('streamr-sales.export')->middleware('auth');
Route::get('/streamr-clients', [App\Http\Controllers\Streamr\StreamrClientsController::class, 'index'])->name('streamr-clients.index')->middleware('auth');
Route::get('/streamr-clients-data', [App\Http\Controllers\Streamr\StreamrClientsController::class, 'data'])->name('streamr-clients.data')->middleware('auth');
Route::get('/streamr-clients-show', [App\Http\Controllers\Streamr\StreamrClientsController::class, 'show'])->name('streamr-clients.show')->middleware('auth');
Route::get('/streamr-clients-export', [App\Http\Controllers\Streamr\StreamrClientsController::class, 'export'])->name('streamr-clients.export')->middleware('auth');
Route::post('/streamr-clients-action', [App\Http\Controllers\Streamr\StreamrClientsController::class, 'action'])->name('streamr-clients.action')->middleware('auth');
Route::post('/streamr-clients-refresh', [App\Http\Controllers\Streamr\StreamrClientsController::class, 'refresh'])->name('streamr-clients.refresh')->middleware('auth');
Route::get('/streamr-payments', [App\Http\Controllers\Streamr\StreamrPaymentsController::class, 'index'])->name('streamr-payments.index')->middleware('auth');
Route::get('/streamr-payments-data', [App\Http\Controllers\Streamr\StreamrPaymentsController::class, 'data'])->name('streamr-payments.data')->middleware('auth');
Route::get('/streamr-payments-one', [App\Http\Controllers\Streamr\StreamrPaymentsController::class, 'one'])->name('streamr-payments.one')->middleware('auth');
Route::post('/streamr-payments-settings', [App\Http\Controllers\Streamr\StreamrPaymentsController::class, 'saveSettings'])->name('streamr-payments.settings')->middleware('auth');
Route::post('/streamr-payments-qr', [App\Http\Controllers\Streamr\StreamrPaymentsController::class, 'uploadQr'])->name('streamr-payments.qr')->middleware('auth');
Route::get('/streamr-proofs', [App\Http\Controllers\Streamr\StreamrProofController::class, 'show'])->name('streamr-proofs.show')->middleware('auth');
Route::get('/streamr-support', [App\Http\Controllers\Streamr\StreamrSupportController::class, 'index'])->name('streamr-support.index')->middleware('auth');
Route::post('/streamr-support-reply', [App\Http\Controllers\Streamr\StreamrSupportController::class, 'reply'])->name('streamr-support.reply')->middleware('auth');
Route::post('/streamr-support-status', [App\Http\Controllers\Streamr\StreamrSupportController::class, 'setStatus'])->name('streamr-support.status')->middleware('auth');
Route::get('/streamr-health', [App\Http\Controllers\Streamr\StreamrHealthController::class, 'index'])->name('streamr-health.index')->middleware('auth');
Route::post('/streamr-health-ping', [App\Http\Controllers\Streamr\StreamrHealthController::class, 'ping'])->name('streamr-health.ping')->middleware('auth');
Route::post('/streamr-health-retry', [App\Http\Controllers\Streamr\StreamrHealthController::class, 'retryAction'])->name('streamr-health.retry')->middleware('auth');

// ==================== LINKEDIN MODULE ====================
// The admin's own LinkedIn marketing: outreach campaigns (search, connect,
// message once they accept), saved messages with merge fields, posts (written
// and scheduled here, published by the official API), comment auto-replies,
// reports and settings. The Chrome extension does the LinkedIn steps and
// calls /api/linkedin/v1 (routes/api.php). Single-level URLs, ids after "?".
Route::get('/linkedin', [App\Http\Controllers\Linkedin\LinkedinDashboardController::class, 'index'])->name('linkedin.index')->middleware('auth');
Route::get('/linkedin-data', [App\Http\Controllers\Linkedin\LinkedinDashboardController::class, 'data'])->name('linkedin.data')->middleware('auth');
Route::get('/linkedin-campaigns', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'index'])->name('linkedin-campaigns.index')->middleware('auth');
Route::get('/linkedin-campaigns-data', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'data'])->name('linkedin-campaigns.data')->middleware('auth');
Route::post('/linkedin-campaigns-save', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'save'])->name('linkedin-campaigns.save')->middleware('auth');
Route::post('/linkedin-campaigns-status', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'status'])->name('linkedin-campaigns.status')->middleware('auth');
Route::post('/linkedin-campaigns-delete', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'delete'])->name('linkedin-campaigns.delete')->middleware('auth');
Route::post('/linkedin-campaigns-search-now', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'searchNow'])->name('linkedin-campaigns.search-now')->middleware('auth');
Route::post('/linkedin-campaigns-ai-note', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'aiNote'])->name('linkedin-campaigns.ai-note')->middleware('auth');
Route::post('/linkedin-check-accepted', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'checkAccepted'])->name('linkedin-check-accepted')->middleware('auth');
Route::get('/linkedin-check-accepted-status', [App\Http\Controllers\Linkedin\LinkedinCampaignsController::class, 'checkAcceptedStatus'])->name('linkedin-check-accepted.status')->middleware('auth');
Route::get('/linkedin-prospects', [App\Http\Controllers\Linkedin\LinkedinProspectsController::class, 'index'])->name('linkedin-prospects.index')->middleware('auth');
Route::get('/linkedin-prospects-data', [App\Http\Controllers\Linkedin\LinkedinProspectsController::class, 'data'])->name('linkedin-prospects.data')->middleware('auth');
Route::get('/linkedin-prospects-show', [App\Http\Controllers\Linkedin\LinkedinProspectsController::class, 'show'])->name('linkedin-prospects.show')->middleware('auth');
Route::post('/linkedin-prospects-action', [App\Http\Controllers\Linkedin\LinkedinProspectsController::class, 'action'])->name('linkedin-prospects.action')->middleware('auth');
Route::get('/linkedin-prospects-export', [App\Http\Controllers\Linkedin\LinkedinProspectsController::class, 'export'])->name('linkedin-prospects.export')->middleware('auth');
Route::get('/linkedin-messages', [App\Http\Controllers\Linkedin\LinkedinTemplatesController::class, 'index'])->name('linkedin-messages.index')->middleware('auth');
Route::post('/linkedin-messages-save', [App\Http\Controllers\Linkedin\LinkedinTemplatesController::class, 'save'])->name('linkedin-messages.save')->middleware('auth');
Route::post('/linkedin-messages-delete', [App\Http\Controllers\Linkedin\LinkedinTemplatesController::class, 'delete'])->name('linkedin-messages.delete')->middleware('auth');
Route::post('/linkedin-messages-preview', [App\Http\Controllers\Linkedin\LinkedinTemplatesController::class, 'preview'])->name('linkedin-messages.preview')->middleware('auth');
Route::get('/linkedin-comments', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'index'])->name('linkedin-comments.index')->middleware('auth');
Route::get('/linkedin-comments-data', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'data'])->name('linkedin-comments.data')->middleware('auth');
Route::post('/linkedin-comments-action', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'action'])->name('linkedin-comments.action')->middleware('auth');
Route::post('/linkedin-comments-autoreply', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'autoReply'])->name('linkedin-comments.autoreply')->middleware('auth');
Route::get('/linkedin-comments-rules', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'rules'])->name('linkedin-comments.rules')->middleware('auth');
Route::post('/linkedin-comments-rule-save', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'saveRule'])->name('linkedin-comments.rule-save')->middleware('auth');
Route::post('/linkedin-comments-rule-delete', [App\Http\Controllers\Linkedin\LinkedinCommentsController::class, 'deleteRule'])->name('linkedin-comments.rule-delete')->middleware('auth');
Route::get('/linkedin-engage', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'index'])->name('linkedin-engage.index')->middleware('auth');
Route::get('/linkedin-engage-data', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'data'])->name('linkedin-engage.data')->middleware('auth');
Route::post('/linkedin-engage-action', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'action'])->name('linkedin-engage.action')->middleware('auth');
Route::post('/linkedin-engage-check-now', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'checkNow'])->name('linkedin-engage.check-now')->middleware('auth');
Route::post('/linkedin-engage-check-stop', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'checkStop'])->name('linkedin-engage.check-stop')->middleware('auth');
Route::post('/linkedin-engage-reply-action', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'replyAction'])->name('linkedin-engage.reply-action')->middleware('auth');
Route::post('/linkedin-engage-check-replies', [App\Http\Controllers\Linkedin\LinkedinEngageController::class, 'checkReplies'])->name('linkedin-engage.check-replies')->middleware('auth');
Route::get('/linkedin-settings', [App\Http\Controllers\Linkedin\LinkedinSettingsController::class, 'index'])->name('linkedin-settings.index')->middleware('auth');
Route::post('/linkedin-settings-save', [App\Http\Controllers\Linkedin\LinkedinSettingsController::class, 'save'])->name('linkedin-settings.save')->middleware('auth');
Route::post('/linkedin-settings-token', [App\Http\Controllers\Linkedin\LinkedinSettingsController::class, 'token'])->name('linkedin-settings.token')->middleware('auth');
Route::post('/linkedin-settings-resume', [App\Http\Controllers\Linkedin\LinkedinSettingsController::class, 'resume'])->name('linkedin-settings.resume')->middleware('auth');
Route::post('/linkedin-settings-test-ai', [App\Http\Controllers\Linkedin\LinkedinSettingsController::class, 'testAi'])->name('linkedin-settings.test-ai')->middleware('auth');
Route::get('/linkedin-settings-download', [App\Http\Controllers\Linkedin\LinkedinSettingsController::class, 'download'])->name('linkedin-settings.download')->middleware('auth');

// ==================== STUDIO MODULE ====================
// Record, upload or make with AI; edit (sizes per platform, cuts, layers,
// sound, trivia texts in each brand's theme); export; and schedule to every
// connected account of anee.io, John Tugare and Dragon Scale Games.
// Single-level URLs, ids after "?". The only page without a login is the
// signed media link the platforms pull a video from.
// The hub is /studio-create. /studio (and /studio/) only hand off to it with a
// 302: the first deploy answered /studio with a permanent 301 to /studio/,
// which browsers remember, so /studio must never be a page that /studio/
// redirects back to (that would loop in those browsers).
Route::redirect('/studio', '/studio-create'); // 302
Route::get('/studio-create', [App\Http\Controllers\Studio\StudioController::class, 'index'])->name('studio.index')->middleware('auth');
Route::get('/studio-library-data', [App\Http\Controllers\Studio\StudioController::class, 'library'])->name('studio.library')->middleware('auth');
Route::post('/studio-project-create', [App\Http\Controllers\Studio\StudioController::class, 'createProject'])->name('studio-project.create')->middleware('auth');
Route::post('/studio-project-action', [App\Http\Controllers\Studio\StudioController::class, 'projectAction'])->name('studio-project.action')->middleware('auth');
Route::get('/studio-record', [App\Http\Controllers\Studio\StudioController::class, 'record'])->name('studio-record.index')->middleware('auth');
Route::get('/studio-editor', [App\Http\Controllers\Studio\StudioEditorController::class, 'index'])->name('studio-editor.index')->middleware('auth');
Route::post('/studio-editor-save', [App\Http\Controllers\Studio\StudioEditorController::class, 'save'])->name('studio-editor.save')->middleware('auth');
Route::get('/studio-design', [App\Http\Controllers\Studio\StudioDesignController::class, 'index'])->name('studio-design.index')->middleware('auth');
Route::post('/studio-design-create', [App\Http\Controllers\Studio\StudioDesignController::class, 'create'])->name('studio-design.create')->middleware('auth');
Route::post('/studio-design-save', [App\Http\Controllers\Studio\StudioDesignController::class, 'save'])->name('studio-design.save')->middleware('auth');
Route::post('/studio-upload-start', [App\Http\Controllers\Studio\StudioMediaController::class, 'start'])->name('studio-upload.start')->middleware('auth');
Route::post('/studio-upload-chunk', [App\Http\Controllers\Studio\StudioMediaController::class, 'chunk'])->name('studio-upload.chunk')->middleware('auth');
Route::post('/studio-upload-finish', [App\Http\Controllers\Studio\StudioMediaController::class, 'finish'])->name('studio-upload.finish')->middleware('auth');
Route::post('/studio-upload-abort', [App\Http\Controllers\Studio\StudioMediaController::class, 'abort'])->name('studio-upload.abort')->middleware('auth');
Route::get('/studio-media-file', [App\Http\Controllers\Studio\StudioMediaController::class, 'file'])->name('studio-media.file')->middleware('auth');
Route::post('/studio-media-action', [App\Http\Controllers\Studio\StudioMediaController::class, 'action'])->name('studio-media.action')->middleware('auth');
Route::get('/studio-asset', [App\Http\Controllers\Studio\StudioMediaController::class, 'asset'])->name('studio-asset')->middleware('auth');
Route::get('/studio-public/{id}/{name}', [App\Http\Controllers\Studio\StudioMediaController::class, 'publicFile'])->name('studio-public-media')->middleware('signed')->where(['id' => '[0-9]+', 'name' => '[A-Za-z0-9._-]+']);
Route::post('/studio-ai-start', [App\Http\Controllers\Studio\StudioAiController::class, 'start'])->name('studio-ai.start')->middleware('auth');
Route::post('/studio-ai-run', [App\Http\Controllers\Studio\StudioAiController::class, 'run'])->name('studio-ai.run')->middleware('auth');
Route::get('/studio-ai-status', [App\Http\Controllers\Studio\StudioAiController::class, 'status'])->name('studio-ai.status')->middleware('auth');
Route::post('/studio-ai-text', [App\Http\Controllers\Studio\StudioAiController::class, 'text'])->name('studio-ai.text')->middleware('auth');
Route::get('/studio-music-search', [App\Http\Controllers\Studio\StudioMusicController::class, 'search'])->name('studio-music.search')->middleware('auth');
Route::post('/studio-music-import', [App\Http\Controllers\Studio\StudioMusicController::class, 'import'])->name('studio-music.import')->middleware('auth');
Route::get('/studio-scheduler', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'index'])->name('studio-scheduler.index')->middleware('auth');
Route::get('/studio-scheduler-data', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'data'])->name('studio-scheduler.data')->middleware('auth');
Route::get('/studio-scheduler-post', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'show'])->name('studio-scheduler.show')->middleware('auth');
Route::post('/studio-scheduler-save', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'save'])->name('studio-scheduler.save')->middleware('auth');
Route::post('/studio-scheduler-action', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'action'])->name('studio-scheduler.action')->middleware('auth');
Route::get('/studio-scheduler-tiktok', [App\Http\Controllers\Studio\StudioSchedulerController::class, 'tiktok'])->name('studio-scheduler.tiktok')->middleware('auth');
Route::get('/studio-settings', [App\Http\Controllers\Studio\StudioSettingsController::class, 'index'])->name('studio-settings.index')->middleware('auth');
Route::post('/studio-settings-save', [App\Http\Controllers\Studio\StudioSettingsController::class, 'save'])->name('studio-settings.save')->middleware('auth');
Route::post('/studio-settings-brand', [App\Http\Controllers\Studio\StudioSettingsController::class, 'brand'])->name('studio-settings.brand')->middleware('auth');
Route::post('/studio-settings-theme', [App\Http\Controllers\Studio\StudioSettingsController::class, 'theme'])->name('studio-settings.theme')->middleware('auth');
Route::post('/studio-settings-account', [App\Http\Controllers\Studio\StudioSettingsController::class, 'account'])->name('studio-settings.account')->middleware('auth');
Route::get('/studio-oauth-start', [App\Http\Controllers\Studio\StudioSettingsController::class, 'oauthStart'])->name('studio-oauth.start')->middleware('auth');
Route::get('/studio-oauth-callback', [App\Http\Controllers\Studio\StudioSettingsController::class, 'oauthCallback'])->name('studio-oauth.callback')->middleware('auth');
Route::post('/studio-oauth-pick', [App\Http\Controllers\Studio\StudioSettingsController::class, 'oauthPick'])->name('studio-oauth.pick')->middleware('auth');
// The scheduler's flow picture (posts → platforms → live → shared to the profile), refreshed by the page.
// Share to my Facebook profile (the "DS AXIS Facebook Sharer" extension calls /api/studio-share/v1).
Route::post('/studio-share-save', [App\Http\Controllers\Studio\StudioShareController::class, 'save'])->name('studio-share.save')->middleware('auth');
Route::post('/studio-share-token', [App\Http\Controllers\Studio\StudioShareController::class, 'token'])->name('studio-share.token')->middleware('auth');
Route::get('/studio-share-download', [App\Http\Controllers\Studio\StudioShareController::class, 'download'])->name('studio-share.download')->middleware('auth');
Route::post('/studio-share-test', [App\Http\Controllers\Studio\StudioShareController::class, 'test'])->name('studio-share.test')->middleware('auth');
Route::get('/studio-share-status', [App\Http\Controllers\Studio\StudioShareController::class, 'status'])->name('studio-share.status')->middleware('auth');
Route::post('/studio-share-action', [App\Http\Controllers\Studio\StudioShareController::class, 'action'])->name('studio-share.action')->middleware('auth');
// Post results: views, likes, comments and shares read back from each platform.
Route::get('/studio-analytics', [App\Http\Controllers\Studio\StudioAnalyticsController::class, 'index'])->name('studio-analytics.index')->middleware('auth');
Route::get('/studio-analytics-data', [App\Http\Controllers\Studio\StudioAnalyticsController::class, 'data'])->name('studio-analytics.data')->middleware('auth');
Route::post('/studio-analytics-refresh', [App\Http\Controllers\Studio\StudioAnalyticsController::class, 'refresh'])->name('studio-analytics.refresh')->middleware('auth');
Route::post('/studio-analytics-ai', [App\Http\Controllers\Studio\StudioAnalyticsController::class, 'ai'])->name('studio-analytics.ai')->middleware('auth');
// Studio > Page growth (2026-12-09): each connected account's followers, likes and daily views over time
Route::get('/studio-growth', [App\Http\Controllers\Studio\StudioGrowthController::class, 'index'])->name('studio-growth.index')->middleware('auth');
Route::get('/studio-growth-data', [App\Http\Controllers\Studio\StudioGrowthController::class, 'data'])->name('studio-growth.data')->middleware('auth');
Route::post('/studio-growth-refresh', [App\Http\Controllers\Studio\StudioGrowthController::class, 'refresh'])->name('studio-growth.refresh')->middleware('auth');

// Meet: video meetings by link, recorded as episodes, AI clips for reels (routes/meet.php).
require __DIR__ . '/meet.php';

// Studio, 2026-12-04: tracked short links (/go), Facebook Groups and the per-company flows.
require __DIR__ . '/studio-links.php';
require __DIR__ . '/studio-groups.php';
require __DIR__ . '/studio-flows.php';
require __DIR__ . '/studio-logs.php';
// Studio, 2026-12-07: the Post library (posts by company and pillar, a file per platform).
require __DIR__ . '/studio-posts.php';
// Studio, 2026-12-10: Exports (every finished video and photo, to download or schedule one by one).
require __DIR__ . '/studio-exports.php';
// Studio, 2026-12-10: Media library (every file, where it is used, clear out what nothing needs).
require __DIR__ . '/studio-media-library.php';

// Meetly, 2026-12-07: the video-meeting SaaS's clients, plans, payments and support (routes/meetly.php).
require __DIR__ . '/meetly.php';

// Catch-all route - must be last
Route::get('{any}', [App\Http\Controllers\HomeController::class, 'index'])->name('index');
