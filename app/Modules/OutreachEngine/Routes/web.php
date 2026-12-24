<?php

use App\Modules\OutreachEngine\Http\Controllers\AiFlowsController;
use App\Modules\OutreachEngine\Http\Controllers\BatchesController;
use App\Modules\OutreachEngine\Http\Controllers\CompaniesController;
use App\Modules\OutreachEngine\Http\Controllers\DashboardController;
use App\Modules\OutreachEngine\Http\Controllers\FlowController;
use App\Modules\OutreachEngine\Http\Controllers\FlowEmailsController;
use App\Modules\OutreachEngine\Http\Controllers\InboxController;
use App\Modules\OutreachEngine\Http\Controllers\InboxMailController;
use App\Modules\OutreachEngine\Http\Controllers\LeadsController;
use App\Modules\OutreachEngine\Http\Controllers\MailboxSettingsController;
use App\Modules\OutreachEngine\Http\Controllers\OpenController;
use App\Modules\OutreachEngine\Http\Controllers\ScraperController;
use App\Modules\OutreachEngine\Http\Controllers\SenderDnsController;
use App\Modules\OutreachEngine\Http\Controllers\SenderHealthController;
use App\Modules\OutreachEngine\Http\Controllers\SettingsController;
use App\Modules\OutreachEngine\Http\Controllers\TemplatesController;
use App\Modules\OutreachEngine\Http\Controllers\UnsubscribeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| OutreachEngine ("Lead Finder") Routes
|--------------------------------------------------------------------------
|
| Loaded by OutreachEngineServiceProvider, which already wraps this file in the
| 'web' middleware group - do not re-apply it here or the session middleware
| runs twice. Every route carries 'auth' on its own, except the inbound webhook
| which no admin session can reach and which guards itself with a shared secret.
|
| Every URI here is ONE segment, hyphen-separated, matching the rest of this
| app (/ecom-orders, /resort-guru-reviews-edit).
| There is not a nested path anywhere else in this codebase and there is not
| one here either: record ids travel as a query string on GET and in the body
| on POST, the way resortGuruAdmin does it.
|
| Writes are POST rather than PUT/DELETE for the same reason - the house forms
| and $.ajax calls post, and method spoofing buys nothing but another way for a
| proxy to reject the request.
|
*/

// Dashboard
Route::get('/outreach', [DashboardController::class, 'index'])->name('outreach.dashboard')->middleware('auth');
Route::get('/outreach-dashboard-data', [DashboardController::class, 'data'])->name('outreach.dashboard.data')->middleware('auth');
// Live spend in pesos against the monthly limits, polled by the Lead Finder pages.
Route::get('/outreach-spend', [DashboardController::class, 'spend'])->name('outreach.spend')->middleware('auth');

// Flows page, around the list of flows: the sending card (automatic sending switch), the
// pipeline with the Reoon check, the spam check, the latest activity. The old Email Flow
// page (/outreach-flow) became the flow "Email Flow" and now opens Flows.
Route::get('/outreach-flow', [FlowController::class, 'index'])->name('outreach.flow')->middleware('auth');
Route::get('/outreach-flow-data', [FlowController::class, 'data'])->name('outreach.flow.data')->middleware('auth');
Route::post('/outreach-flow-sending', [FlowController::class, 'sending'])->name('outreach.flow.sending')->middleware('auth');
Route::post('/outreach-flow-seeds-save', [FlowController::class, 'seedsSave'])->name('outreach.flow.seedsSave')->middleware('auth');
Route::post('/outreach-flow-spamcheck-start', [FlowController::class, 'seedTestStart'])->name('outreach.flow.spamcheckStart')->middleware('auth');
Route::get('/outreach-flow-spamcheck-status', [FlowController::class, 'seedTestStatus'])->name('outreach.flow.spamcheckStatus')->middleware('auth');

// Flows - every email Lead Finder sends: flows built from steps (send, wait, wait for a
// reply, AI decision, AI reply, notify / mark, end), the leads in each flow with their
// timelines, and Review (AI emails waiting for an OK, leads that need a decision, notices).
Route::get('/outreach-ai-flows', [AiFlowsController::class, 'index'])->name('outreach.aiflows')->middleware('auth');
Route::get('/outreach-ai-flows-data', [AiFlowsController::class, 'listData'])->name('outreach.aiflows.data')->middleware('auth');
// The Reports tab (/outreach-ai-flows?tab=reports): every number behind its charts, for a
// period (?range=7|30|90|all) and all flows or one (?flowId=).
Route::get('/outreach-ai-flows-report', [AiFlowsController::class, 'reportData'])->name('outreach.aiflows.report')->middleware('auth');
// The Sender health tab (/outreach-ai-flows?tab=health, 2026-12-24): each mailbox's score out of
// 100 day by day, what makes it up and what the flows do about it (slow down, pause).
Route::get('/outreach-sender-health-data', [SenderHealthController::class, 'data'])->name('outreach.health.data')->middleware('auth');
Route::post('/outreach-sender-health-check', [SenderHealthController::class, 'check'])->name('outreach.health.check')->middleware(['auth', 'throttle:10,1']);
Route::post('/outreach-sender-health-settings', [SenderHealthController::class, 'settings'])->name('outreach.health.settings')->middleware('auth');
Route::post('/outreach-sender-health-resume', [SenderHealthController::class, 'resume'])->name('outreach.health.resume')->middleware('auth');
Route::post('/outreach-sender-health-test', [SenderHealthController::class, 'test'])->name('outreach.health.test')->middleware(['auth', 'throttle:6,1']);
Route::post('/outreach-ai-flows-create', [AiFlowsController::class, 'create'])->name('outreach.aiflows.create')->middleware('auth');
Route::get('/outreach-ai-flow-edit', [AiFlowsController::class, 'edit'])->name('outreach.aiflows.edit')->middleware('auth');
Route::get('/outreach-ai-flow-get', [AiFlowsController::class, 'get'])->name('outreach.aiflows.get')->middleware('auth');
Route::post('/outreach-ai-flow-save', [AiFlowsController::class, 'save'])->name('outreach.aiflows.save')->middleware('auth');
Route::post('/outreach-ai-flow-check', [AiFlowsController::class, 'check'])->name('outreach.aiflows.check')->middleware('auth');
Route::post('/outreach-ai-flow-switch', [AiFlowsController::class, 'switchFlow'])->name('outreach.aiflows.switch')->middleware('auth');
Route::post('/outreach-ai-flow-delete', [AiFlowsController::class, 'destroy'])->name('outreach.aiflows.destroy')->middleware('auth');
Route::post('/outreach-ai-flow-try', [AiFlowsController::class, 'tryStep'])->name('outreach.aiflows.try')->middleware(['auth', 'throttle:20,1']);
// A saved template, opened and saved from a Send step in the builder.
Route::get('/outreach-ai-flow-template', [AiFlowsController::class, 'templateGet'])->name('outreach.aiflows.template')->middleware('auth');
Route::post('/outreach-ai-flow-template-save', [AiFlowsController::class, 'templateSave'])->name('outreach.aiflows.templateSave')->middleware('auth');
Route::get('/outreach-ai-flow-runs', [AiFlowsController::class, 'runs'])->name('outreach.aiflows.runs')->middleware('auth');
Route::get('/outreach-ai-flow-timeline', [AiFlowsController::class, 'timeline'])->name('outreach.aiflows.timeline')->middleware('auth');
// The emails behind the "N emails sent" / "N opened" numbers, one email as it went out, and a test copy to
// an address the admin types (counts nothing, changes nothing; FlowEmailsController).
Route::get('/outreach-ai-flow-emails', [FlowEmailsController::class, 'index'])->name('outreach.aiflows.emails')->middleware('auth');
Route::get('/outreach-ai-flow-email', [FlowEmailsController::class, 'show'])->name('outreach.aiflows.email')->middleware('auth');
// One reply a lead wrote into a flow (the replies list is /outreach-ai-flow-emails?kind=replied); reading it changes nothing.
Route::get('/outreach-ai-flow-reply', [FlowEmailsController::class, 'reply'])->name('outreach.aiflows.reply')->middleware('auth');
Route::post('/outreach-ai-flow-email-test', [FlowEmailsController::class, 'test'])->name('outreach.aiflows.emailTest')->middleware(['auth', 'throttle:10,1,lf-test-send']);
Route::post('/outreach-ai-flow-run-action', [AiFlowsController::class, 'runAction'])->name('outreach.aiflows.runAction')->middleware('auth');
Route::get('/outreach-ai-flow-review', [AiFlowsController::class, 'review'])->name('outreach.aiflows.review')->middleware('auth');
Route::get('/outreach-ai-flow-review-data', [AiFlowsController::class, 'reviewData'])->name('outreach.aiflows.reviewData')->middleware('auth');
Route::post('/outreach-ai-flow-draft-action', [AiFlowsController::class, 'draftAction'])->name('outreach.aiflows.draftAction')->middleware('auth');
Route::post('/outreach-ai-flow-notices-seen', [AiFlowsController::class, 'noticesSeen'])->name('outreach.aiflows.noticesSeen')->middleware('auth');

// Grid scraper
Route::get('/outreach-scraper', [ScraperController::class, 'index'])->name('outreach.scraper')->middleware('auth');
Route::post('/outreach-scraper-start', [ScraperController::class, 'start'])->name('outreach.scraper.start')->middleware('auth');
Route::get('/outreach-scraper-progress', [ScraperController::class, 'progress'])->name('outreach.scraper.progress')->middleware('auth');
Route::post('/outreach-scraper-run-batch', [ScraperController::class, 'runBatch'])->name('outreach.scraper.run')->middleware('auth');
Route::post('/outreach-scraper-cancel', [ScraperController::class, 'cancel'])->name('outreach.scraper.cancel')->middleware('auth');
Route::get('/outreach-scraper-regions', [ScraperController::class, 'regions'])->name('outreach.scraper.regions')->middleware('auth');

// Leads
Route::get('/outreach-leads', [LeadsController::class, 'index'])->name('outreach.leads')->middleware('auth');
Route::get('/outreach-leads-data', [LeadsController::class, 'getData'])->name('outreach.leads.data')->middleware('auth');
Route::get('/outreach-leads-export', [LeadsController::class, 'exportCsv'])->name('outreach.leads.export')->middleware('auth');
Route::get('/outreach-leads-show', [LeadsController::class, 'show'])->name('outreach.leads.show')->middleware('auth');
Route::post('/outreach-leads-update', [LeadsController::class, 'update'])->name('outreach.leads.update')->middleware('auth');
Route::post('/outreach-leads-delete', [LeadsController::class, 'destroy'])->name('outreach.leads.destroy')->middleware('auth');
Route::post('/outreach-leads-enrich', [LeadsController::class, 'enrichNow'])->name('outreach.leads.enrich')->middleware('auth');
Route::post('/outreach-leads-enrich-batch', [LeadsController::class, 'enrichBatch'])->name('outreach.leads.enrichBatch')->middleware('auth');
Route::get('/outreach-leads-ai-progress', [LeadsController::class, 'aiProgress'])->name('outreach.leads.aiProgress')->middleware('auth');
Route::post('/outreach-ai-research-switch', [LeadsController::class, 'aiResearchSwitch'])->name('outreach.aiResearch.switch')->middleware('auth');
Route::post('/outreach-leads-ai-stop', [LeadsController::class, 'aiStop'])->name('outreach.leads.aiStop')->middleware('auth');

// Batch Search - every sweep this account has run
Route::get('/outreach-batches', [BatchesController::class, 'index'])->name('outreach.batches')->middleware('auth');
Route::get('/outreach-batches-data', [BatchesController::class, 'data'])->name('outreach.batches.data')->middleware('auth');
Route::get('/outreach-batches-show', [BatchesController::class, 'show'])->name('outreach.batches.show')->middleware('auth');
Route::post('/outreach-batches-rename', [BatchesController::class, 'rename'])->name('outreach.batches.rename')->middleware('auth');
Route::post('/outreach-batches-delete', [BatchesController::class, 'destroy'])->name('outreach.batches.destroy')->middleware('auth');
Route::post('/outreach-batches-resume', [BatchesController::class, 'resume'])->name('outreach.batches.resume')->middleware('auth');
// The companies a search is for (several allowed), set by hand.
Route::post('/outreach-batches-companies', [BatchesController::class, 'companies'])->name('outreach.batches.companies')->middleware('auth');

// Settings (Lead Finder's own: Google, the verifier, limits, spending, cron). The mailboxes
// (SMTP, IMAP, companies, DNS & DMARC) are in Mailbox > Settings since 2026-12-23: the old
// ?tab=smtp|imap|companies links send a 302 there (SettingsController@index).
Route::get('/outreach-settings', [SettingsController::class, 'index'])->name('outreach.settings')->middleware('auth');
Route::post('/outreach-settings-save', [SettingsController::class, 'save'])->name('outreach.settings.save')->middleware('auth');
Route::post('/outreach-settings-test-places', [SettingsController::class, 'testPlaces'])->name('outreach.settings.testPlaces')->middleware('auth');
Route::post('/outreach-settings-test-llm', [SettingsController::class, 'testLlm'])->name('outreach.settings.testLlm')->middleware('auth');
Route::post('/outreach-settings-test-verifier', [SettingsController::class, 'testVerifier'])->name('outreach.settings.testVerifier')->middleware('auth');

// Mailbox > Settings > Company mailboxes: the businesses we email for, each with its own
// mailbox (or the main one), its slow start and the rule that tags new Lead Finder searches.
Route::get('/outreach-companies-data', [CompaniesController::class, 'data'])->name('outreach.companies.data')->middleware('auth');
Route::post('/outreach-companies-save', [CompaniesController::class, 'save'])->name('outreach.companies.save')->middleware('auth');
Route::post('/outreach-companies-delete', [CompaniesController::class, 'destroy'])->name('outreach.companies.destroy')->middleware('auth');
Route::post('/outreach-companies-apply-tags', [CompaniesController::class, 'applyTags'])->name('outreach.companies.applyTags')->middleware('auth');
Route::post('/outreach-companies-test-smtp', [CompaniesController::class, 'testSmtp'])->name('outreach.companies.testSmtp')->middleware(['auth', 'throttle:10,1']);
Route::post('/outreach-companies-test-imap', [CompaniesController::class, 'testImap'])->name('outreach.companies.testImap')->middleware(['auth', 'throttle:10,1']);

// Email templates
Route::get('/outreach-templates', [TemplatesController::class, 'index'])->name('outreach.templates')->middleware('auth');
Route::post('/outreach-templates-store', [TemplatesController::class, 'store'])->name('outreach.templates.store')->middleware('auth');
Route::post('/outreach-templates-update', [TemplatesController::class, 'update'])->name('outreach.templates.update')->middleware('auth');
Route::post('/outreach-templates-delete', [TemplatesController::class, 'destroy'])->name('outreach.templates.destroy')->middleware('auth');
Route::post('/outreach-templates-toggle', [TemplatesController::class, 'toggle'])->name('outreach.templates.toggle')->middleware('auth');
Route::post('/outreach-templates-preview', [TemplatesController::class, 'preview'])->name('outreach.templates.preview')->middleware('auth');

// ==================== Mailbox (2026-12-23) ====================
// Its own sidebar entry, outside Lead Finder: one Inbox that every module hands its
// conversations to (Services/Inbox/MailboxInbox::handOver; Lead Finder's flows do it with
// their "Hand over to me" step and the replies no flow takes), and Mailbox > Settings where
// the main mailbox and each company's mailbox are set up and checked. The tables stay
// outreach_* (outreach_conversations, outreach_inbound_messages, outreach_companies, ...).
//
// Inbox: the conversations carried on by hand, per mailbox, with moving a lead into another
// company's flow and the spam scorer behind the reply box.
Route::get('/mailbox', [InboxController::class, 'index'])->name('mailbox.index')->middleware('auth');
Route::get('/mailbox-threads', [InboxController::class, 'threads'])->name('mailbox.threads')->middleware('auth');
Route::get('/mailbox-thread', [InboxController::class, 'thread'])->name('mailbox.thread')->middleware('auth');
// The top bar's envelope: how many conversations wait for an answer, and the newest few
Route::get('/mailbox-waiting', [InboxController::class, 'waiting'])->name('mailbox.waiting')->middleware(['auth', 'throttle:120,1,lf-waiting']);
Route::post('/mailbox-reply', [InboxController::class, 'reply'])->name('mailbox.reply')->middleware(['auth', 'throttle:20,1']);
Route::post('/mailbox-fetch', [InboxController::class, 'fetchNow'])->name('mailbox.fetch')->middleware(['auth', 'throttle:10,1,lf-fetch']);
Route::post('/mailbox-read', [InboxController::class, 'markRead'])->name('mailbox.read')->middleware('auth');
Route::post('/mailbox-status', [InboxController::class, 'status'])->name('mailbox.status')->middleware('auth');
Route::post('/mailbox-open', [InboxController::class, 'open'])->name('mailbox.open')->middleware('auth');
Route::get('/mailbox-move-options', [InboxController::class, 'moveOptions'])->name('mailbox.moveOptions')->middleware('auth');
Route::post('/mailbox-move', [InboxController::class, 'move'])->name('mailbox.move')->middleware('auth');
// SpamAssassin (Postmark's free checker) + the sender's DNS, asked a moment after typing stops.
// A throttle without a name (the third value) shares one count per user with every other
// unnamed throttle, so the ones asked while typing have their own: typing must never use up
// the count that Send, Reply or "Missing an answer?" needs.
Route::post('/mailbox-spamcheck', [InboxController::class, 'spamCheck'])->name('mailbox.spamcheck')->middleware(['auth', 'throttle:30,1,lf-spamcheck']);
// The Inbox as a mailbox (2026-12-17): new emails, forwards, folders, bulk actions, Other mail.
Route::get('/mailbox-contacts', [InboxMailController::class, 'contacts'])->name('mailbox.contacts')->middleware(['auth', 'throttle:120,1,lf-contacts']);
Route::post('/mailbox-compose', [InboxMailController::class, 'compose'])->name('mailbox.compose')->middleware(['auth', 'throttle:20,1']);
Route::post('/mailbox-forward', [InboxMailController::class, 'forward'])->name('mailbox.forward')->middleware(['auth', 'throttle:20,1']);
Route::post('/mailbox-folder-save', [InboxMailController::class, 'folderSave'])->name('mailbox.folderSave')->middleware('auth');
Route::post('/mailbox-folder-delete', [InboxMailController::class, 'folderDelete'])->name('mailbox.folderDelete')->middleware('auth');
Route::post('/mailbox-organize', [InboxMailController::class, 'organize'])->name('mailbox.organize')->middleware('auth');
Route::get('/mailbox-other', [InboxMailController::class, 'other'])->name('mailbox.other')->middleware('auth');
Route::get('/mailbox-other-thread', [InboxMailController::class, 'otherThread'])->name('mailbox.otherThread')->middleware('auth');
Route::post('/mailbox-other-claim', [InboxMailController::class, 'otherClaim'])->name('mailbox.otherClaim')->middleware('auth');
Route::post('/mailbox-other-delete', [InboxMailController::class, 'otherDelete'])->name('mailbox.otherDelete')->middleware('auth');
// "Missing an answer?": every email from one address in each mailbox (read folder, Spam, All
// Mail), read-only, and what became of it; "Bring it in" takes one in.
Route::post('/mailbox-look', [InboxMailController::class, 'lookFor'])->name('mailbox.look')->middleware(['auth', 'throttle:6,1,lf-look']);
Route::post('/mailbox-bring', [InboxMailController::class, 'bringIn'])->name('mailbox.bring')->middleware(['auth', 'throttle:10,1,lf-bring']);

// Mailbox > Settings: the main mailbox (sending, reading), the company mailboxes (the
// outreach-companies-* addresses above), the webhook, and each mailbox's DNS & DMARC window
// (?mailbox=main|c{companyId}: the sending domain's DMARC settings, the records to add (SPF,
// DMARC) with the steps for its DNS host and mail provider, and a check of what is there now).
Route::get('/mailbox-settings', [MailboxSettingsController::class, 'index'])->name('mailbox.settings')->middleware('auth');
Route::post('/mailbox-settings-save', [MailboxSettingsController::class, 'save'])->name('mailbox.settings.save')->middleware('auth');
Route::post('/mailbox-test-smtp', [SettingsController::class, 'testSmtp'])->name('mailbox.settings.testSmtp')->middleware('auth');
Route::post('/mailbox-test-imap', [SettingsController::class, 'testImap'])->name('mailbox.settings.testImap')->middleware('auth');
Route::post('/mailbox-test-dns', [SettingsController::class, 'testDns'])->name('mailbox.settings.testDns')->middleware('auth');
Route::get('/mailbox-dns', [SenderDnsController::class, 'show'])->name('mailbox.dns')->middleware('auth');
Route::post('/mailbox-dns-save', [SenderDnsController::class, 'save'])->name('mailbox.dns.save')->middleware('auth');
Route::post('/mailbox-dns-check', [SenderDnsController::class, 'check'])->name('mailbox.dns.check')->middleware(['auth', 'throttle:20,1']);

// The Inbox's old Lead Finder address (bookmarks, the links in older emails): a 302 to
// /mailbox with the same query (?c=, ?lead=, ?mailbox=). A controller method, not a closure,
// so the routes can still be cached.
Route::get('/outreach-inbox', [InboxController::class, 'legacy'])->name('mailbox.legacyInbox')->middleware('auth');

// Inbound webhook for mail providers that push instead of waiting to be polled.
// There is no admin session to authenticate against and no CSRF token to
// present, so the controller compares a shared-secret query parameter with
// hash_equals before it trusts a single byte of the payload. /mailbox-webhook is the
// address Mailbox > Settings shows; /outreach-inbox-webhook stays for providers set up
// before 2026-12-23. Both paths are in App\Http\Middleware\VerifyCsrfToken::$except.
Route::post('/mailbox-webhook', [InboxController::class, 'webhook'])
    ->name('mailbox.webhook')
    ->withoutMiddleware([
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ]);
Route::post('/outreach-inbox-webhook', [InboxController::class, 'webhook'])
    ->name('outreach.inbox.webhook')
    ->withoutMiddleware([
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ]);

// Public unsubscribe page every cold email links to. No login: the random per-send
// token is the key. GET only shows a button (link scanners follow GETs); POST does it,
// from that button or from Gmail/Yahoo's one-click unsubscribe (RFC 8058), which
// carries no CSRF token - the path is in App\Http\Middleware\VerifyCsrfToken::$except.
Route::get('/outreach-unsubscribe', [UnsubscribeController::class, 'show'])->name('outreach.unsubscribe');
Route::post('/outreach-unsubscribe', [UnsubscribeController::class, 'confirm'])
    ->name('outreach.unsubscribe.confirm')
    ->middleware('throttle:30,1');

// The open tracker's 1x1 picture in every flow email (?t= the send's random trackingId).
// No login, no session, no cookies (as Studio's /go): an email client loading a picture
// costs no session row and gets no cookie. Always the same tiny GIF.
Route::get('/outreach-open', [OpenController::class, 'pixel'])->name('outreach.open')->withoutMiddleware([
    App\Http\Middleware\EncryptCookies::class,
    Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    Illuminate\Session\Middleware\StartSession::class,
    Illuminate\View\Middleware\ShareErrorsFromSession::class,
    App\Http\Middleware\VerifyCsrfToken::class,
    App\Http\Middleware\Localization::class,
    App\Http\Middleware\SingleSession::class,
    App\Http\Middleware\TouchScheduleSync::class,
])->middleware('throttle:300,1');
