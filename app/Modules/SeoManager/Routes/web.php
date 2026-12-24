<?php

use App\Modules\SeoManager\Http\Controllers\DashboardController;
use App\Modules\SeoManager\Http\Controllers\DesktopAppController;
use App\Modules\SeoManager\Http\Controllers\IssuesController;
use App\Modules\SeoManager\Http\Controllers\KeywordsController;
use App\Modules\SeoManager\Http\Controllers\PlansController;
use App\Modules\SeoManager\Http\Controllers\ReportsController;
use App\Modules\SeoManager\Http\Controllers\ResearchController;
use App\Modules\SeoManager\Http\Controllers\SettingsController;
use App\Modules\SeoManager\Http\Controllers\SitesController;
use Illuminate\Support\Facades\Route;

/*
| SEO Manager. Loaded by SeoManagerServiceProvider inside the 'web' group (do not add it
| again). One-segment URLs starting /seo-, ids in the query string on GET and in the body on
| POST, like the rest of the app. Every route needs a signed-in admin.
*/

Route::middleware('auth')->group(function () {
    // dashboard
    Route::get('/seo-manager', [DashboardController::class, 'index'])->name('seo.dashboard');
    Route::get('/seo-pipeline-data', [DashboardController::class, 'pipeline'])->name('seo.pipeline');

    // sites
    Route::get('/seo-sites', [SitesController::class, 'index'])->name('seo.sites');
    Route::get('/seo-sites-data', [SitesController::class, 'data'])->name('seo.sites.data');
    Route::post('/seo-sites-save', [SitesController::class, 'save'])->name('seo.sites.save');
    Route::post('/seo-sites-delete', [SitesController::class, 'destroy'])->name('seo.sites.delete');
    Route::post('/seo-sites-test', [SitesController::class, 'test'])->name('seo.sites.test');
    Route::post('/seo-sites-analyze', [SitesController::class, 'analyze'])->name('seo.sites.analyze');
    Route::get('/seo-site', [SitesController::class, 'show'])->name('seo.site');
    Route::get('/seo-site-data', [SitesController::class, 'siteData'])->name('seo.site.data');
    Route::get('/seo-run-status', [SitesController::class, 'runStatus'])->name('seo.run.status');

    // the problems behind the action plan's things to do, and the changes made (the Problems page itself sends to the plan)
    Route::get('/seo-issues', [IssuesController::class, 'index'])->name('seo.issues');   // old links
    Route::get('/seo-issues-data', [IssuesController::class, 'data'])->name('seo.issues.data');
    Route::get('/seo-issues-export', [IssuesController::class, 'export'])->name('seo.issues.export');
    Route::post('/seo-issues-approve', [IssuesController::class, 'approve'])->name('seo.issues.approve');
    Route::post('/seo-issues-done', [IssuesController::class, 'done'])->name('seo.issues.done');
    Route::post('/seo-issues-dismiss', [IssuesController::class, 'dismiss'])->name('seo.issues.dismiss');
    Route::post('/seo-issues-reopen', [IssuesController::class, 'reopen'])->name('seo.issues.reopen');
    Route::post('/seo-issues-suggest', [IssuesController::class, 'suggest'])->name('seo.issues.suggest');
    Route::get('/seo-fixes-data', [IssuesController::class, 'fixes'])->name('seo.fixes.data');
    Route::post('/seo-fixes-undo', [IssuesController::class, 'undo'])->name('seo.fixes.undo');

    // action plan: everything there is to do per company, one batch per analysis, and whether it was really done
    Route::get('/seo-plans', [PlansController::class, 'index'])->name('seo.plans');
    Route::get('/seo-plans-data', [PlansController::class, 'data'])->name('seo.plans.data');
    Route::post('/seo-plans-start', [PlansController::class, 'start'])->name('seo.plans.start');
    Route::post('/seo-plans-finish', [PlansController::class, 'finish'])->name('seo.plans.finish');
    Route::post('/seo-plans-item', [PlansController::class, 'item'])->name('seo.plans.item');
    Route::post('/seo-plans-own', [PlansController::class, 'own'])->name('seo.plans.own');
    Route::post('/seo-plans-check', [PlansController::class, 'check'])->name('seo.plans.check');
    Route::post('/seo-plans-batch', [PlansController::class, 'batch'])->name('seo.plans.batch');
    Route::match(['get', 'post'], '/seo-plans-page', [PlansController::class, 'page'])->name('seo.plans.page');
    Route::post('/seo-plans-account', [PlansController::class, 'account'])->name('seo.plans.account');
    Route::get('/seo-plans-export', [PlansController::class, 'export'])->name('seo.plans.export');
    Route::get('/seo-plans-zip', [PlansController::class, 'zip'])->name('seo.plans.zip');

    // tracked keywords
    Route::get('/seo-keywords', [KeywordsController::class, 'index'])->name('seo.keywords');
    Route::get('/seo-keywords-data', [KeywordsController::class, 'data'])->name('seo.keywords.data');
    Route::get('/seo-keywords-export', [KeywordsController::class, 'export'])->name('seo.keywords.export');
    Route::post('/seo-keywords-import', [KeywordsController::class, 'import'])->name('seo.keywords.import');
    Route::post('/seo-keywords-import-source', [KeywordsController::class, 'importSource'])->name('seo.keywords.import-source');
    Route::post('/seo-keywords-save', [KeywordsController::class, 'save'])->name('seo.keywords.save');
    Route::post('/seo-keywords-delete', [KeywordsController::class, 'destroy'])->name('seo.keywords.delete');
    Route::get('/seo-keywords-history', [KeywordsController::class, 'history'])->name('seo.keywords.history');

    // Ubersuggest research (through Ubersuggest's official connection: Settings > Ubersuggest)
    Route::get('/seo-research', [ResearchController::class, 'index'])->name('seo.research');
    Route::get('/seo-research-data', [ResearchController::class, 'data'])->name('seo.research.data');
    Route::post('/seo-research-queue', [ResearchController::class, 'queue'])->name('seo.research.queue');
    Route::post('/seo-research-cancel', [ResearchController::class, 'cancel'])->name('seo.research.cancel');
    Route::post('/seo-research-track', [ResearchController::class, 'track'])->name('seo.research.track');
    Route::get('/seo-research-auto', [ResearchController::class, 'auto'])->name('seo.research.auto');
    Route::get('/seo-research-report', [ResearchController::class, 'report'])->name('seo.research.report');
    Route::post('/seo-research-start', [ResearchController::class, 'start'])->name('seo.research.start');
    Route::post('/seo-research-finish', [ResearchController::class, 'finish'])->name('seo.research.finish');

    // goals: how visitors reach sign-ups, leads, sales, and what to change to get more
    Route::get('/seo-goals', [\App\Modules\SeoManager\Http\Controllers\GoalsController::class, 'index'])->name('seo.goals');
    Route::get('/seo-goals-data', [\App\Modules\SeoManager\Http\Controllers\GoalsController::class, 'data'])->name('seo.goals.data');
    Route::post('/seo-goals-ai', [\App\Modules\SeoManager\Http\Controllers\GoalsController::class, 'ai'])->name('seo.goals.ai');
    Route::post('/seo-goals-add', [\App\Modules\SeoManager\Http\Controllers\GoalsController::class, 'add'])->name('seo.goals.add');

    // reports
    Route::get('/seo-reports', [ReportsController::class, 'index'])->name('seo.reports');
    Route::get('/seo-reports-data', [ReportsController::class, 'data'])->name('seo.reports.data');
    Route::get('/seo-reports-impact', [ReportsController::class, 'impact'])->name('seo.reports.impact');
    Route::get('/seo-reports-batches', [ReportsController::class, 'batches'])->name('seo.reports.batches');
    Route::get('/seo-reports-batch', [ReportsController::class, 'batch'])->name('seo.reports.batch');
    Route::get('/seo-reports-batch-pages', [ReportsController::class, 'batchPages'])->name('seo.reports.batch-pages');

    // settings
    Route::get('/seo-settings', [SettingsController::class, 'index'])->name('seo.settings');
    Route::post('/seo-settings-google', [SettingsController::class, 'saveGoogle'])->name('seo.settings.google');
    Route::post('/seo-settings-google-remove', [SettingsController::class, 'removeGoogle'])->name('seo.settings.google-remove');
    Route::post('/seo-settings-google-test', [SettingsController::class, 'testGoogle'])->name('seo.settings.google-test');
    Route::post('/seo-settings-ai', [SettingsController::class, 'saveAi'])->name('seo.settings.ai');
    Route::post('/seo-settings-ai-test', [SettingsController::class, 'testAi'])->name('seo.settings.ai-test');
    Route::post('/seo-settings-options', [SettingsController::class, 'saveOptions'])->name('seo.settings.options');
    Route::post('/seo-settings-psi', [SettingsController::class, 'savePsi'])->name('seo.settings.psi');
    Route::get('/seo-settings-tags', [SettingsController::class, 'tags'])->name('seo.settings.tags');
    Route::post('/seo-settings-tags-save', [SettingsController::class, 'saveTags'])->name('seo.settings.tags-save');
    Route::post('/seo-settings-tags-check', [SettingsController::class, 'checkTags'])->name('seo.settings.tags-check');
    Route::get('/seo-ubersuggest-connect', [SettingsController::class, 'ubConnect'])->name('seo.ubersuggest.connect');
    Route::get('/seo-ubersuggest-callback', [SettingsController::class, 'ubCallback'])->name('seo.ubersuggest.callback');
    Route::post('/seo-ubersuggest-disconnect', [SettingsController::class, 'ubDisconnect'])->name('seo.ubersuggest.disconnect');
    Route::post('/seo-ubersuggest-test', [SettingsController::class, 'ubTest'])->name('seo.ubersuggest.test');
    Route::post('/seo-settings-ext-key', [SettingsController::class, 'extKey'])->name('seo.settings.ext-key');
    Route::get('/seo-settings-ext-status', [SettingsController::class, 'extStatus'])->name('seo.settings.ext-status');
    Route::get('/seo-settings-ext-download', [SettingsController::class, 'extDownload'])->name('seo.settings.ext-download');

    // the desktop app (Settings > Desktop app; Services\Desktop)
    Route::get('/seo-app-status', [DesktopAppController::class, 'status'])->name('seo.app.status');
    Route::post('/seo-app-key', [DesktopAppController::class, 'key'])->name('seo.app.key');
    Route::post('/seo-app-save', [DesktopAppController::class, 'save'])->name('seo.app.save');
    Route::post('/seo-app-now', [DesktopAppController::class, 'now'])->name('seo.app.now');
    Route::get('/seo-app-run', [DesktopAppController::class, 'run'])->name('seo.app.run');
    Route::post('/seo-app-sitemap', [DesktopAppController::class, 'sitemap'])->name('seo.app.sitemap');
    Route::get('/seo-app-download', [DesktopAppController::class, 'download'])->name('seo.app.download');
});
