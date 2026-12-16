@extends('layouts.master')

@section('title') Lead Finder Inbox @endsection

@section('css')
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .ibx-boxes { display: flex; flex-wrap: wrap; gap: 8px; }
    .ibx-box {
        display: inline-flex; align-items: center; gap: 8px; border: 1px solid var(--bs-border-color); border-radius: 999px;
        background: var(--bs-body-bg); padding: 6px 12px; cursor: pointer; font-size: 13px; color: var(--bs-body-color);
        transition: background-color .15s ease, border-color .15s ease;
    }
    .ibx-box:hover { border-color: #556ee6; }
    .ibx-box.is-on { background: #556ee6; border-color: #556ee6; color: #fff; }
    .ibx-box.is-on .text-secondary { color: rgba(255, 255, 255, .8) !important; }
    .ibx-dot { width: 10px; height: 10px; border-radius: 50%; flex: 0 0 auto; }
    .ibx-box .badge { font-size: 11px; }

    .ibx-tabs .nav-link { padding: 6px 10px; font-size: 13px; }
    .thread-list { max-height: 640px; overflow-y: auto; }
    .thread-item {
        display: block; width: 100%; text-align: left; border: 0; border-bottom: 1px solid var(--bs-border-color);
        background: var(--bs-body-bg); padding: 11px 14px; cursor: pointer; border-left: 3px solid transparent;
    }
    .thread-item:hover { background: var(--bs-tertiary-bg); }
    .thread-item.is-active { background: rgba(85, 110, 230, .09); border-left-color: #556ee6; }
    .thread-item.is-unread .thread-name { font-weight: 700; }
    .thread-name { font-size: 13.5px; font-weight: 600; color: var(--bs-emphasis-color); }
    .thread-snippet { font-size: 12px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .thread-time { font-size: 11px; white-space: nowrap; }
    .unread-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #556ee6; flex: 0 0 auto; }
    .co-chip { font-size: 10.5px; font-weight: 500; color: #fff; }
    .src-chip { font-size: 10.5px; }

    .conversation { max-height: 560px; overflow-y: auto; padding: 8px 6px; background: var(--bs-tertiary-bg); border-radius: 6px; }
    .msg-row { display: flex; margin-bottom: 14px; }
    .msg-row.is-out { justify-content: flex-end; }
    .msg-bubble { max-width: 80%; border-radius: 10px; padding: 10px 14px; border: 1px solid var(--bs-border-color); word-break: break-word; background: var(--bs-body-bg); }
    .msg-row.is-in .msg-bubble { border-top-left-radius: 2px; }
    .msg-row.is-out .msg-bubble { background: rgba(85, 110, 230, .1); border-color: rgba(85, 110, 230, .3); border-top-right-radius: 2px; }
    .msg-row.is-bounce .msg-bubble { background: rgba(244, 106, 106, .08); border-color: rgba(244, 106, 106, .4); }
    .msg-meta { font-size: 11px; margin-bottom: 4px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .msg-subject { font-size: 12.5px; font-weight: 600; color: var(--bs-emphasis-color); margin-bottom: 4px; }
    .msg-body { font-size: 13px; color: var(--bs-body-color); white-space: pre-wrap; }
    .msg-quoted { font-size: 12px; white-space: pre-wrap; border-left: 3px solid var(--bs-border-color); padding-left: 10px; margin-top: 8px; }

    .flow-fold { border: 1px dashed var(--bs-border-color); border-radius: 8px; background: var(--bs-body-bg); margin: 0 0 14px; }
    .flow-fold > button { width: 100%; text-align: left; background: none; border: 0; padding: 8px 12px; font-size: 12.5px; color: var(--bs-body-color); }
    .flow-fold-item { border-top: 1px solid var(--bs-border-color); padding: 8px 12px; font-size: 12.5px; }
    .flow-fold-item .msg-body { font-size: 12.5px; margin-top: 6px; }
    .marker { text-align: center; margin: 4px 0 14px; }
    .marker span { display: inline-block; font-size: 11.5px; padding: 3px 10px; border-radius: 999px; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); }

    .empty-state { padding: 48px 20px; text-align: center; }
    .empty-state i { font-size: 52px; color: #c3cbe4; }

    .composer-wrap { border-top: 1px solid var(--bs-border-color); padding-top: 14px; margin-top: 14px; }
    #replyBody { min-height: 170px; font-size: 13.5px; }
    .from-line { font-size: 12.5px; }

    .spam-card { border: 1px solid var(--bs-border-color); border-radius: 8px; padding: 12px 14px; background: var(--bs-body-bg); }
    .spam-head { display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap; }
    .spam-score { font-size: 26px; font-weight: 700; line-height: 1; color: var(--bs-emphasis-color); font-variant-numeric: tabular-nums; }
    .spam-gauge { position: relative; height: 10px; border-radius: 5px; margin: 10px 0 4px; overflow: hidden; display: flex; gap: 2px; }
    .spam-gauge span { display: block; height: 100%; }
    .spam-gauge .g-good { background: #34c38f; flex: 0 0 25%; border-radius: 5px 0 0 5px; }
    .spam-gauge .g-warn { background: #f1b44c; flex: 0 0 25%; }
    .spam-gauge .g-bad { background: #f46a6a; flex: 1 1 auto; border-radius: 0 5px 5px 0; }
    .spam-pin { position: absolute; top: -3px; width: 4px; height: 16px; background: var(--bs-emphasis-color); border-radius: 2px; box-shadow: 0 0 0 2px var(--bs-body-bg); transition: left .25s ease; }
    .spam-scale { display: flex; justify-content: space-between; font-size: 10.5px; }
    .spam-list { list-style: none; padding: 0; margin: 8px 0 0; font-size: 12.5px; }
    .spam-list li { display: flex; gap: 8px; padding: 4px 0; border-top: 1px dashed var(--bs-border-color); }
    .spam-list li:first-child { border-top: 0; }
    .spam-list .pts { flex: 0 0 42px; text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }
    .spam-sub { font-size: 11.5px; text-transform: uppercase; letter-spacing: .3px; margin-top: 10px; }

    .move-flow { border: 1px solid var(--bs-border-color); border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; cursor: pointer; display: flex; gap: 10px; align-items: flex-start; }
    .move-flow:hover { border-color: #556ee6; }
    .move-flow.is-off { opacity: .55; cursor: not-allowed; }
    .move-flow input { margin-top: 3px; }

    @media (max-width: 991.98px) {
        .thread-list { max-height: 340px; }
        .conversation { max-height: 440px; }
        .msg-bubble { max-width: 94%; }
    }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Lead Finder @endslot
        @slot('title') Inbox @endslot
    @endcomponent

    @if(!$ready)
        <div class="alert alert-warning text-dark">The Inbox tables are not there yet. Run the migrations (a deploy does this).</div>
    @endif

    @if(!$anyImap)
        <div class="alert alert-warning d-flex align-items-start" role="alert">
            <i class="bx bx-error-circle me-2 mt-1"></i>
            <div class="text-dark">
                No mailbox can read replies yet (IMAP), so answers cannot come in.
                <a href="{{ route('outreach.settings') }}?tab=imap" class="alert-link">Add the main mailbox's IMAP</a>, or each company's in
                <a href="{{ route('outreach.settings') }}?tab=companies" class="alert-link">Settings &gt; Companies</a>.
            </div>
        </div>
    @endif

    <!-- ==================== MAILBOXES ==================== -->
    <div class="card mb-3">
        <div class="card-body py-3">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="ibx-boxes" id="mailboxPills"></div>
                <div class="d-flex align-items-center gap-2">
                    <a href="{{ route('outreach.settings') }}?tab=companies" class="btn btn-sm btn-light" title="Mailboxes and companies"><i class="bx bx-cog"></i></a>
                    <button type="button" class="btn btn-sm btn-primary" id="btnFetchNow" {{ $anyImap ? '' : 'disabled' }}>
                        <i class="bx bx-refresh me-1"></i>Check for replies
                    </button>
                </div>
            </div>
            <small class="text-body-secondary d-block mt-2">
                Conversations you carry on yourself: a flow's <strong class="text-dark">Hand over to me</strong> step, or a reply no flow takes.
                The flow's own emails show folded in each conversation.
            </small>
        </div>
    </div>

    <div class="row">
        <!-- ==================== CONVERSATIONS ==================== -->
        <div class="col-lg-4">
            <div class="card">
                <div class="card-body pb-0">
                    <ul class="nav nav-pills ibx-tabs mb-2" id="statusTabs">
                        <li class="nav-item"><a class="nav-link active" href="#" data-status="open">Open <span class="badge bg-light text-dark ms-1" data-count="open">0</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-status="done">Done <span class="badge bg-light text-dark ms-1" data-count="done">0</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-status="moved">Moved <span class="badge bg-light text-dark ms-1" data-count="moved">0</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-status="all">All</a></li>
                    </ul>
                    <div class="input-group input-group-sm mb-2">
                        <span class="input-group-text"><i class="bx bx-search"></i></span>
                        <input type="text" class="form-control" id="threadSearch" placeholder="Search business, email or town" maxlength="120">
                    </div>
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="unreadOnly">
                            <label class="form-check-label text-dark" for="unreadOnly" style="font-size: 12.5px;">Unread only</label>
                        </div>
                        <small class="text-body-secondary" id="threadCount"></small>
                    </div>
                </div>

                <div class="thread-list border-top" id="threadList">
                    <div class="empty-state"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mt-2 mb-0">Loading conversations...</p></div>
                </div>

                <div class="card-body pt-2">
                    <small class="text-body-secondary d-block" id="unmatchedNote"></small>
                    <small class="text-body-secondary d-block">The list refreshes on its own every minute. Replies are read every 5 minutes.</small>
                </div>
            </div>
        </div>

        <!-- ==================== ONE CONVERSATION ==================== -->
        <div class="col-lg-8">
            <div class="card">
                <div class="card-body">
                    <div id="threadHeader" class="d-none">
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                            <div>
                                <h5 class="mb-1 text-dark" id="threadName">&mdash;</h5>
                                <div class="text-secondary" style="font-size: 12.5px;" id="threadContact"></div>
                                <div class="d-flex flex-wrap gap-1 mt-2" id="threadChips"></div>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <button type="button" class="btn btn-sm btn-outline-primary" id="btnMove"><i class="bx bx-transfer-alt me-1"></i>Move to another flow</button>
                                <button type="button" class="btn btn-sm btn-success" id="btnDone"><i class="bx bx-check me-1"></i>Mark done</button>
                                <button type="button" class="btn btn-sm btn-light d-none" id="btnReopen"><i class="bx bx-undo me-1"></i>Reopen</button>
                                <a href="#" class="btn btn-sm btn-light d-none" id="threadWebsite" target="_blank" rel="noopener noreferrer" title="Website"><i class="bx bx-link-external"></i></a>
                            </div>
                        </div>
                        <div id="threadNotice"></div>
                    </div>

                    <div class="conversation" id="threadMessages">
                        <div class="empty-state">
                            <i class="bx bx-conversation"></i>
                            <p class="text-dark mt-2 mb-1">No conversation selected.</p>
                            <small class="text-secondary">Pick one on the left.</small>
                        </div>
                    </div>

                    <!-- Reply -->
                    <div class="composer-wrap d-none" id="composer">
                        <div class="row g-3">
                            <div class="col-xl-7">
                                <div class="from-line text-secondary mb-2" id="fromLine"></div>
                                <div id="liveFlowNote"></div>
                                <div class="mb-2">
                                    <label for="replySubject" class="form-label text-dark mb-1" style="font-size: 12.5px;">Subject</label>
                                    <input type="text" class="form-control form-control-sm" id="replySubject" maxlength="500">
                                </div>
                                <div class="mb-2">
                                    <label for="replyBody" class="form-label text-dark mb-1" style="font-size: 12.5px;">Message <small class="text-body-secondary">(plain text; a blank line starts a new paragraph)</small></label>
                                    <textarea id="replyBody" class="form-control" maxlength="50000"></textarea>
                                </div>
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                                    <small class="text-body-secondary">Ctrl+Enter sends. Your replies do not use up the flows' daily limit.</small>
                                    <button type="button" class="btn btn-primary" id="btnSendReply"><i class="bx bx-send me-1"></i>Send</button>
                                </div>
                            </div>
                            <div class="col-xl-5">
                                <div class="spam-card" id="spamCard">
                                    <div class="d-flex justify-content-between align-items-start gap-2">
                                        <div class="text-dark fw-semibold" style="font-size: 13px;"><i class="bx bx-shield-quarter me-1 text-primary"></i>Spam score</div>
                                        <span class="badge bg-light text-dark" id="spamSource">Quick check</span>
                                    </div>
                                    <div class="spam-head mt-2">
                                        <span class="spam-score" id="spamScore">0.0</span>
                                        <span id="spamVerdict"></span>
                                    </div>
                                    <div class="spam-gauge" aria-hidden="true"><span class="g-good"></span><span class="g-warn"></span><span class="g-bad"></span><i class="spam-pin" id="spamPin" style="left:0;"></i></div>
                                    <div class="spam-scale text-secondary"><span>0</span><span>2.5</span><span>5 = spam</span><span>10</span></div>
                                    <ul class="spam-list" id="spamList"></ul>
                                    <div class="spam-sub text-secondary">Sending address</div>
                                    <ul class="spam-list" id="senderList"><li class="text-secondary">Checked when you start typing.</li></ul>
                                    <div class="form-check form-switch mt-2 mb-0">
                                        <input class="form-check-input" type="checkbox" role="switch" id="spamAssassinOn">
                                        <label class="form-check-label text-dark" for="spamAssassinOn" style="font-size: 12px;">Also ask SpamAssassin</label>
                                    </div>
                                    <small class="text-body-secondary d-block" style="font-size: 11px;">
                                        The quick check reads your words as you type. SpamAssassin (the filter many mail servers use) scores the
                                        email a moment after you stop: the subject and message are sent to Postmark's free checker, never the lead's address.
                                    </small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="alert alert-light border text-dark mt-3 mb-0 d-none" id="cannotReply"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- ==================== MOVE TO ANOTHER FLOW ==================== -->
    <div class="modal fade" id="moveModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-transfer-alt me-2"></i>Move <span id="moveName"></span> into another flow</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-secondary" style="font-size: 13px;">
                        They start at that flow's Start, and its emails go out from that flow's company mailbox at that mailbox's own slow
                        pace, like any new lead. This conversation goes to <strong class="text-dark">Moved</strong>. For example: a resort
                        that said no to John Tugare goes into TouristGuide.ph's flow.
                    </p>
                    <div id="moveBody"><div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flows&hellip;</div></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="moveGo" disabled><i class="bx bx-transfer-alt me-1"></i>Move</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var URLS = {
        threads: '{{ route('outreach.inbox.threads') }}',
        thread: '{{ route('outreach.inbox.thread') }}',
        read: '{{ route('outreach.inbox.read') }}',
        reply: '{{ route('outreach.inbox.reply') }}',
        fetch: '{{ route('outreach.inbox.fetch') }}',
        status: '{{ route('outreach.inbox.status') }}',
        open: '{{ route('outreach.inbox.open') }}',
        moveOptions: '{{ route('outreach.inbox.moveOptions') }}',
        move: '{{ route('outreach.inbox.move') }}',
        spam: '{{ route('outreach.inbox.spamcheck') }}',
        leads: '{{ route('outreach.leads') }}'
    };
    var MAILBOXES = @json($mailboxes);
    var POLL_MS = 60000;
    var SPAM_AT = 5, CHECK_AT = 2.5;

    var view = { mailbox: @json($startMailbox), status: 'open', search: '', unreadOnly: false };
    var current = null;          // the open conversation's data
    var currentId = {{ $openConversationId ? (int) $openConversationId : 'null' }};
    var openLeadId = {{ $openLeadId ? (int) $openLeadId : 'null' }};
    var counts = { statuses: {}, mailboxes: {} };
    var searchTimer = null, spamTimer = null, spamXhr = null, lastSpamKey = '', assassin = null, sender = null;

    if (view.mailbox !== 'all' && !MAILBOXES.some(function (m) { return m.key === view.mailbox; })) {
        view.mailbox = 'all';
    }

    // Every text that reaches the page goes through this: replies are written by strangers.
    function esc(value) {
        if (value === null || typeof value === 'undefined') return '';
        return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function busy($btn, label) {
        $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(label));
    }

    function restore($btn) {
        $btn.prop('disabled', false);
        if ($btn.data('html')) $btn.html($btn.data('html'));
    }

    function fail(xhr, fallback) {
        toastr.error((xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback);
    }

    // ==================== MAILBOX PILLS ====================

    function renderPills() {
        var all = { open: 0, unread: 0 };
        $.each(counts.mailboxes || {}, function (k, c) { all.open += c.open || 0; all.unread += c.unread || 0; });

        var pill = function (key, name, color, address, c) {
            c = c || { open: 0, unread: 0 };
            return '<button type="button" class="ibx-box' + (view.mailbox === key ? ' is-on' : '') + '" data-mailbox="' + esc(key) + '"' +
                (address ? ' title="' + esc(address) + '"' : '') + '>' +
                (color ? '<span class="ibx-dot" style="background:' + esc(color) + ';"></span>' : '<i class="bx bx-layer"></i>') +
                '<span>' + esc(name) + '</span>' +
                '<span class="text-secondary" style="font-size:11.5px;">' + (c.open || 0) + ' open</span>' +
                (c.unread ? '<span class="badge bg-danger">' + c.unread + ' new</span>' : '') +
                '</button>';
        };

        var html = pill('all', 'All mailboxes', null, '', all);
        MAILBOXES.forEach(function (m) {
            html += pill(m.key, m.name, m.color, m.address || 'not set up', (counts.mailboxes || {})[m.key]);
        });
        $('#mailboxPills').html(html);
    }

    $('#mailboxPills').on('click', '.ibx-box', function () {
        view.mailbox = String($(this).data('mailbox'));
        renderPills();
        loadThreads();
    });

    // ==================== CONVERSATION LIST ====================

    function loadThreads(quiet) {
        return $.get(URLS.threads, { mailbox: view.mailbox, status: view.status, search: view.search, unreadOnly: view.unreadOnly ? 1 : 0 })
            .done(function (res) {
                if (!res || !res.success) { if (!quiet) toastr.error((res && res.message) || 'Could not load the conversations.'); return; }
                counts = res.data.counts || counts;
                renderPills();
                $.each(['open', 'done', 'moved'], function (i, s) { $('[data-count="' + s + '"]').text((counts.statuses || {})[s] || 0); });
                renderThreads(res.data.threads || []);
                $('#unmatchedNote').text(res.data.unmatchedCount
                    ? res.data.unmatchedCount + ' email(s) came from addresses that match no lead: they are kept, not shown here.' : '');
            })
            .fail(function (xhr) { if (!quiet) fail(xhr, 'Could not load the conversations.'); });
    }

    var SOURCE_ICON = { handoff: 'bx-user-check', reply: 'bx-reply', skip: 'bx-hand', manual: 'bx-edit-alt' };

    function renderThreads(threads) {
        $('#threadCount').text(threads.length + (threads.length === 1 ? ' conversation' : ' conversations'));

        if (!threads.length) {
            var words = { open: 'Nothing to answer.', done: 'Nothing marked done.', moved: 'Nobody moved to another flow yet.', all: 'No conversations yet.' };
            $('#threadList').html('<div class="empty-state"><i class="bx bx-envelope-open"></i><p class="text-dark mt-2 mb-1">' +
                esc(words[view.status] || words.all) + '</p><small class="text-secondary">A flow\'s "Hand over to me" step, or a reply no flow takes, opens a conversation here.</small></div>');
            return;
        }

        $('#threadList').html(threads.map(function (t) {
            var unread = t.unreadCount > 0;
            return '<button type="button" class="thread-item' + (unread ? ' is-unread' : '') + (t.id === currentId ? ' is-active' : '') + '" data-id="' + t.id + '">' +
                '<div class="d-flex align-items-center justify-content-between gap-2">' +
                  '<div class="d-flex align-items-center gap-2" style="min-width:0;">' + (unread ? '<span class="unread-dot"></span>' : '') +
                    '<span class="thread-name text-truncate">' + esc(t.businessName) + '</span></div>' +
                  '<span class="thread-time text-secondary">' + esc(t.lastAtLabel) + '</span>' +
                '</div>' +
                '<div class="d-flex flex-wrap gap-1 my-1">' +
                  '<span class="badge co-chip" style="background:' + esc(t.color) + ';">' + esc(t.companyName || 'Main mailbox') + '</span>' +
                  '<span class="badge bg-light text-dark src-chip"><i class="bx ' + (SOURCE_ICON[t.source] || 'bx-chat') + ' me-1"></i>' + esc(t.sourceLabel) + '</span>' +
                  (t.status === 'moved' && t.movedToFlowName ? '<span class="badge bg-info text-white src-chip">To ' + esc(t.movedToFlowName) + '</span>' : '') +
                  (t.status === 'done' ? '<span class="badge bg-success src-chip">Done</span>' : '') +
                  (unread ? '<span class="badge bg-danger src-chip">' + t.unreadCount + ' new</span>' : '') +
                '</div>' +
                '<div class="thread-snippet text-secondary">' +
                  (t.lastDirection === 'outbound' ? '<span class="text-dark">You: </span>' : '') + esc(t.snippet || t.subject) +
                '</div>' +
            '</button>';
        }).join(''));
    }

    $('#statusTabs').on('click', '.nav-link', function (e) {
        e.preventDefault();
        $('#statusTabs .nav-link').removeClass('active');
        $(this).addClass('active');
        view.status = $(this).data('status');
        loadThreads();
    });

    $('#threadSearch').on('input', function () {
        clearTimeout(searchTimer);
        var value = $(this).val();
        searchTimer = setTimeout(function () { view.search = value; loadThreads(); }, 350);
    });

    $('#unreadOnly').on('change', function () { view.unreadOnly = this.checked; loadThreads(); });

    $('#threadList').on('click', '.thread-item', function () {
        openConversation(parseInt($(this).data('id'), 10));
        // On a phone the conversation sits under the list: bring it into view.
        if (window.innerWidth < 992) {
            var card = document.getElementById('threadHeader').closest('.card');
            if (card) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });

    // ==================== ONE CONVERSATION ====================

    function draftKey(id) { return 'lf-inbox-draft-' + id; }

    function saveDraft() {
        if (!currentId) return;
        try {
            var body = $('#replyBody').val(), subject = $('#replySubject').val();
            if (body.trim() === '' || (current && body === initialBody(current))) {
                localStorage.removeItem(draftKey(currentId));
            } else {
                localStorage.setItem(draftKey(currentId), JSON.stringify({ subject: subject, body: body }));
            }
        } catch (e) { /* private browsing */ }
    }

    function initialBody(d) {
        return d.compose.signature ? '\n\n' + d.compose.signature : '';
    }

    function openConversation(id, keepDraft) {
        if (!id) return;
        if (!keepDraft) saveDraft();
        currentId = id;
        $('.thread-item').removeClass('is-active');
        $('.thread-item[data-id="' + id + '"]').addClass('is-active');
        try { history.replaceState(null, '', '?c=' + id); } catch (e) { /* ignore */ }

        $('#threadMessages').html('<div class="empty-state"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mt-2 mb-0">Loading...</p></div>');

        return $.get(URLS.thread, { conversationId: id }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not load the conversation.'); return; }
            if (id !== currentId) return;   // another was opened meanwhile
            current = res.data;
            renderConversation(current, keepDraft);
            if (current.unreadCount > 0) {
                $.post(URLS.read, { conversationId: id }).done(function () { loadThreads(true); });
            }
        }).fail(function (xhr) {
            $('#threadMessages').html('<div class="empty-state"><i class="bx bx-error-circle"></i><p class="text-dark mt-2 mb-0">' +
                esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the conversation.') + '</p></div>');
        });
    }

    function renderConversation(d, keepDraft) {
        var c = d.conversation, lead = d.lead, compose = d.compose;

        $('#threadHeader').removeClass('d-none');
        $('#threadName').text(lead.businessName);
        $('#threadContact').html([esc(lead.email), esc(lead.location), esc(lead.phone)].filter(Boolean).join(' &middot; '));

        var chips = '<span class="badge co-chip" style="background:' + esc(c.color) + ';" title="' + esc(c.mailboxName) + '">' + esc(c.companyName || 'Main mailbox') + '</span>' +
            '<span class="badge bg-light text-dark src-chip"><i class="bx ' + (SOURCE_ICON[c.source] || 'bx-chat') + ' me-1"></i>' + esc(c.sourceLabel) +
            (c.flowName ? ' by ' + esc(c.flowName) : '') + '</span>' + (lead.statusBadge || '');
        if (c.status === 'moved') {
            chips += '<span class="badge bg-info text-white src-chip"><i class="bx bx-transfer-alt me-1"></i>Moved to ' + esc(c.movedToFlowName || 'another flow') + '</span>';
        } else if (c.status === 'done') {
            chips += '<span class="badge bg-secondary text-white src-chip"><i class="bx bx-check me-1"></i>Done</span>';
        }
        if (lead.companies && lead.companies.length) {
            chips += '<span class="badge bg-light text-dark src-chip" title="The companies its search is for">Search for: ' +
                lead.companies.map(function (co) { return esc(co.name); }).join(', ') + '</span>';
        }
        $('#threadChips').html(chips);

        if (lead.website) {
            var url = /^https?:\/\//i.test(lead.website) ? lead.website : 'https://' + lead.website;
            $('#threadWebsite').removeClass('d-none').attr('href', url);
        } else {
            $('#threadWebsite').addClass('d-none');
        }

        $('#btnDone').toggleClass('d-none', c.status !== 'open');
        $('#btnReopen').toggleClass('d-none', c.status === 'open');

        var notice = '';
        if (c.note) {
            notice += '<div class="alert alert-light border py-2 mb-2 text-dark" style="font-size:12.5px;"><i class="bx bx-note me-1"></i>' + esc(c.note) + '</div>';
        }
        if (c.status === 'moved') {
            notice += '<div class="alert alert-info py-2 mb-2 text-dark" style="font-size:12.5px;"><i class="bx bx-transfer-alt me-1"></i>Moved into the flow "' +
                esc(c.movedToFlowName || 'another flow') + '". It comes back to Open if they write to this mailbox again.</div>';
        }
        $('#threadNotice').html(notice);

        renderEntries(d.entries || []);

        if (compose.canReply) {
            $('#cannotReply').addClass('d-none');
            $('#composer').removeClass('d-none');
            $('#fromLine').html('<i class="bx bx-envelope me-1"></i>From <strong class="text-dark">' + esc(compose.fromLabel) + '</strong> to <strong class="text-dark">' + esc(lead.email) + '</strong>');
            $('#liveFlowNote').html(compose.liveFlow
                ? '<div class="alert alert-warning py-2 mb-2 text-dark" style="font-size:12.5px;"><i class="bx bx-error me-1"></i>They are in the flow "' + esc(compose.liveFlow.name) + '" right now' +
                  (compose.liveFlow.sameMailbox ? ', from this mailbox: it may email them too.' : ' (another mailbox).') + '</div>'
                : '');

            var draft = null;
            try { draft = JSON.parse(localStorage.getItem(draftKey(c.id)) || 'null'); } catch (e) { draft = null; }
            if (!keepDraft) {
                $('#replySubject').val(draft && draft.subject ? draft.subject : compose.subject);
                $('#replyBody').val(draft && draft.body ? draft.body : initialBody(d));
            }
            sender = null;
            assassin = null;
            lastSpamKey = '';
            $('#senderList').html('<li class="text-secondary">Checked when you start typing.</li>');
            scoreNow();
            scheduleServerCheck();
        } else {
            $('#composer').addClass('d-none');
            $('#cannotReply').removeClass('d-none').html('<i class="bx bx-block me-1"></i>' + esc(compose.reason || 'You cannot reply from here.'));
        }
    }

    function renderEntries(entries) {
        if (!entries.length) {
            $('#threadMessages').html('<div class="empty-state"><i class="bx bx-conversation"></i><p class="text-dark mt-2 mb-0">No emails in this mailbox yet.</p></div>');
            return;
        }

        var html = '', fold = [];

        var flush = function () {
            if (!fold.length) return;
            var first = fold[0], last = fold[fold.length - 1];
            var opened = fold.filter(function (e) { return e.opens > 0; }).length;
            html += '<div class="flow-fold"><button type="button" class="flow-fold-toggle"><i class="bx bx-chevron-right me-1"></i>' +
                '<i class="bx bx-git-branch me-1 text-primary"></i><span class="text-dark">' + fold.length + ' email' + (fold.length === 1 ? '' : 's') +
                ' from the flow "' + esc(first.flowName) + '"</span> <span class="text-secondary">&middot; ' + esc(first.atLabel) +
                (fold.length > 1 ? ' to ' + esc(last.atLabel) : '') + '</span>' +
                (opened ? ' <span class="text-success">&middot; <i class="bx bx-envelope-open"></i> ' + (fold.length === 1 ? 'opened' : opened + ' opened') + '</span>' : '') +
                '</button><div class="flow-fold-items d-none">' +
                fold.map(function (e) {
                    return '<div class="flow-fold-item"><div class="d-flex flex-wrap justify-content-between gap-2"><span class="text-dark fw-semibold">' + esc(e.subject || '(no subject)') + '</span>' +
                        '<span class="text-secondary">' + esc(e.atLabel) + (e.status && e.status !== 'sent' ? ' &middot; ' + esc(e.status) : '') +
                        (e.opens ? ' &middot; <span class="text-success" title="' + esc('Last opened ' + e.openedLabel) + '"><i class="bx bx-envelope-open"></i> Opened' + (e.opens > 1 ? ' ' + e.opens + '&times;' : '') + '</span>' : '') + '</span></div>' +
                        (e.errorMessage ? '<div class="text-danger" style="font-size:12px;">' + esc(e.errorMessage) + '</div>' : '') +
                        '<div class="msg-body text-dark">' + esc(e.body) + '</div></div>';
                }).join('') + '</div></div>';
            fold = [];
        };

        entries.forEach(function (e) {
            if (e.type === 'flow') {
                if (fold.length && fold[0].flowName !== e.flowName) flush();
                fold.push(e);
                return;
            }
            flush();

            if (e.type === 'marker') {
                html += '<div class="marker"><span class="text-secondary"><i class="bx ' + (e.kind === 'moved' ? 'bx-transfer-alt' : 'bx-user-check') + ' me-1"></i>' +
                    esc(e.text) + ' &middot; ' + esc(e.atLabel) + '</span></div>';
                return;
            }

            var out = e.type === 'reply';
            var body = out ? e.body : (e.newPart || e.body);
            var quoted = !out && e.newPart && e.body && e.body.length > e.newPart.length + 20;

            html += '<div class="msg-row ' + (out ? 'is-out' : 'is-in') + (e.isBounce ? ' is-bounce' : '') + '"><div class="msg-bubble">' +
                '<div class="msg-meta text-secondary"><strong class="text-dark">' + esc(out ? 'You' : (e.fromName || e.from)) + '</strong>' +
                (out ? '' : '<span>' + esc(e.from) + '</span>') + '<span>' + esc(e.atLabel) + '</span>' +
                (e.isBounce ? '<span class="badge bg-warning text-dark">Bounce</span>' : '') +
                (e.unread ? '<span class="badge bg-danger">New</span>' : '') + '</div>' +
                (e.subject ? '<div class="msg-subject">' + esc(e.subject) + '</div>' : '') +
                '<div class="msg-body">' + esc(body) + '</div>' +
                (quoted ? '<a href="#" class="small show-quoted">Show the quoted email</a><div class="msg-quoted text-secondary d-none">' + esc(e.body) + '</div>' : '') +
                '</div></div>';
        });
        flush();

        var $box = $('#threadMessages').html(html);
        $box.scrollTop($box[0].scrollHeight);
    }

    $('#threadMessages').on('click', '.flow-fold-toggle', function () {
        var $items = $(this).next('.flow-fold-items').toggleClass('d-none');
        $(this).find('.bx-chevron-right, .bx-chevron-down').toggleClass('bx-chevron-right', $items.hasClass('d-none')).toggleClass('bx-chevron-down', !$items.hasClass('d-none'));
    });

    $('#threadMessages').on('click', '.show-quoted', function (e) {
        e.preventDefault();
        $(this).next('.msg-quoted').toggleClass('d-none');
    });

    // ==================== SEND ====================

    function send() {
        if (!current || !current.compose.canReply) return;
        var subject = $.trim($('#replySubject').val()), body = $('#replyBody').val();

        if (!subject) { toastr.warning('Add a subject.'); return; }
        if (!$.trim(body.replace(current.compose.signature || '', ''))) { toastr.warning('Write your reply first.'); return; }

        var $btn = $('#btnSendReply');
        busy($btn, 'Sending...');
        $.post(URLS.reply, { conversationId: currentId, subject: subject, body: body }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'The reply was not sent.'); return; }
            toastr.success(res.message, 'Sent');
            try { localStorage.removeItem(draftKey(currentId)); } catch (e) { /* ignore */ }
            $('#replyBody').val('');
            openConversation(currentId, true).done(function () {
                $('#replyBody').val(initialBody(current));
                scoreNow();
            });
            loadThreads(true);
        }).fail(function (xhr) { fail(xhr, 'The reply was not sent.'); }).always(function () { restore($btn); });
    }

    $('#btnSendReply').on('click', send);
    $('#replyBody, #replySubject').on('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); send(); }
    });

    // ==================== STATUS ====================

    function setStatus(status, $btn) {
        if (!currentId) return;
        busy($btn, status === 'done' ? 'Saving...' : 'Opening...');
        $.post(URLS.status, { conversationId: currentId, status: status }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not update it.'); return; }
            toastr.success(res.message);
            current.conversation.status = status;
            $('#btnDone').toggleClass('d-none', status !== 'open');
            $('#btnReopen').toggleClass('d-none', status === 'open');
            loadThreads(true);
        }).fail(function (xhr) { fail(xhr, 'Could not update it.'); }).always(function () { restore($btn); });
    }

    $('#btnDone').on('click', function () { setStatus('done', $(this)); });
    $('#btnReopen').on('click', function () { setStatus('open', $(this)); });

    // ==================== MOVE TO ANOTHER FLOW ====================

    $('#btnMove').on('click', function () {
        if (!current) return;
        $('#moveName').text(current.lead.businessName);
        $('#moveGo').prop('disabled', true);
        $('#moveBody').html('<div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flows&hellip;</div>');
        $('#moveModal').modal('show');

        $.get(URLS.moveOptions, { conversationId: currentId }).done(function (res) {
            if (!res || !res.success) { $('#moveBody').html('<p class="text-danger">' + esc((res && res.message) || 'Could not load the flows.') + '</p>'); return; }
            var d = res.data;
            if (d.blocked) {
                $('#moveBody').html('<div class="alert alert-warning text-dark mb-0"><i class="bx bx-block me-1"></i>' + esc(d.blocked) + '</div>');
                return;
            }
            if (!d.flows.length) {
                $('#moveBody').html('<p class="text-dark mb-0">There are no flows yet. Make one on the Flows page.</p>');
                return;
            }

            var group = function (title, flows) {
                if (!flows.length) return '';
                return '<div class="text-secondary fw-semibold mb-2 mt-2" style="font-size:12px;text-transform:uppercase;letter-spacing:.3px;">' + esc(title) + '</div>' +
                    flows.map(function (f) {
                        var off = f.alreadyRan || !f.ready;
                        var why = f.alreadyRan ? 'Already been through it' : (!f.ready ? 'Its mailbox is not set up' : '');
                        return '<label class="move-flow' + (off ? ' is-off' : '') + '">' +
                            '<input type="radio" class="form-check-input" name="moveFlow" value="' + f.id + '"' + (off ? ' disabled' : '') + '>' +
                            '<div class="flex-grow-1"><div class="d-flex flex-wrap align-items-center gap-2"><strong class="text-dark">' + esc(f.name) + '</strong>' +
                            '<span class="badge co-chip" style="background:' + esc(f.color) + ';">' + esc(f.companyName) + '</span>' +
                            (f.on ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-light text-dark">Off</span>') +
                            (why ? '<span class="badge bg-warning text-dark">' + esc(why) + '</span>' : '') + '</div>' +
                            '<div class="text-secondary" style="font-size:12px;">Sends from ' + esc(f.mailboxLabel) + (f.ready ? ' &middot; today up to ' + f.capToday + ' emails from it' : '') + '</div></div>' +
                            '</label>';
                    }).join('');
            };

            var suggested = d.flows.filter(function (f) { return f.suggested; });
            var rest = d.flows.filter(function (f) { return !f.suggested; });
            $('#moveBody').html(group(suggested.length ? 'Its search is also for these companies' : '', suggested) + group(suggested.length ? 'Other flows' : 'Flows', rest));
        }).fail(function (xhr) {
            $('#moveBody').html('<p class="text-danger">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the flows.') + '</p>');
        });
    });

    $('#moveBody').on('change', 'input[name="moveFlow"]', function () { $('#moveGo').prop('disabled', false); });

    $('#moveGo').on('click', function () {
        var flowId = $('input[name="moveFlow"]:checked').val();
        if (!flowId || !currentId) return;
        var $btn = $(this);
        busy($btn, 'Moving...');
        $.post(URLS.move, { conversationId: currentId, flowId: flowId }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not move them.'); return; }
            $('#moveModal').modal('hide');
            toastr.success(res.message, 'Moved', { timeOut: 8000 });
            openConversation(currentId);
            loadThreads(true);
        }).fail(function (xhr) { fail(xhr, 'Could not move them.'); }).always(function () { restore($btn); $btn.prop('disabled', !$('input[name="moveFlow"]:checked').length); });
    });

    // ==================== CHECK FOR REPLIES ====================

    $('#btnFetchNow').on('click', function () {
        var $btn = $(this);
        busy($btn, 'Checking...');
        $.post(URLS.fetch, { mailbox: view.mailbox }).done(function (res) {
            toastr[res && res.success ? 'success' : 'warning']((res && res.message) || 'Checked.');
            loadThreads(true);
            if (currentId) openConversation(currentId, true);
        }).fail(function (xhr) { fail(xhr, 'Could not check the mailboxes.'); }).always(function () { restore($btn); });
    });

    // ==================== SPAM SCORE ====================
    // The quick check runs on every key press, in the page. SpamAssassin's verdict comes
    // from the server a moment after typing stops, for the same words. The headline is the
    // stricter of the two: SpamAssassin forgives sales words that Gmail and Outlook do not.

    var SPAM_WORDS = [
        'free', 'guarantee', 'guaranteed', '100%', 'risk-free', 'risk free', 'act now', 'limited time', 'urgent', 'winner', 'congratulations',
        'cash', 'earn money', 'make money', 'extra income', 'click here', 'click below', 'buy now', 'order now', 'no obligation', 'no cost',
        'special promotion', 'best price', 'lowest price', 'cheap', 'discount', 'offer expires', 'once in a lifetime', 'double your', 'million',
        'investment', 'credit card', 'dear friend', 'this is not spam', 'not spam', 'apply now', 'call now', 'instant', 'miracle', 'unbelievable',
        'amazing deal', 'exclusive deal', 'promo', 'bonus', 'prize', 'only today', 'last chance', 'don\'t miss', 'dont miss',
        'libre', 'sulit', 'panalo'
    ];
    var SHORTENERS = /\b(bit\.ly|tinyurl\.com|goo\.gl|t\.co|ow\.ly|is\.gd|buff\.ly|rebrand\.ly|cutt\.ly|shorturl\.at|rb\.gy)\b/i;

    function localFindings(subject, text) {
        var out = [];
        var add = function (points, plain, fix) { out.push({ points: points, plain: plain, fix: fix }); };
        var body = text.replace(current && current.compose.signature ? current.compose.signature : '\u0000', ' ');
        var words = body.trim() ? body.trim().split(/\s+/) : [];
        var all = (subject + ' ' + body).toLowerCase();

        if (!subject.trim()) add(1.0, 'There is no subject.', 'Add one, like "Re: your resort listing".');
        var letters = subject.replace(/[^A-Za-z]/g, '');
        if (letters.length >= 4 && letters.replace(/[^A-Z]/g, '').length / letters.length > 0.7) add(1.5, 'The subject is in capital letters.', 'Write it in normal case.');
        if (/[!?]{2,}/.test(subject) || (subject.match(/!/g) || []).length > 1) add(0.8, 'The subject has more than one ! or ?.', 'One mark at most.');
        if ((body.match(/!/g) || []).length > 3) add(0.5, 'Many exclamation marks.', 'Keep it calm: one or two.');

        var caps = words.filter(function (w) { var l = w.replace(/[^A-Za-z]/g, ''); return l.length >= 3 && l === l.toUpperCase(); }).length;
        if (words.length >= 8 && caps / words.length > 0.25) add(1.0, 'Many words in capitals.', 'Use capitals only where they belong.');

        var found = SPAM_WORDS.filter(function (w) {
            return new RegExp('(^|[^a-z0-9])' + w.replace(/[.*+?^${}()|[\]\\%]/g, '\\$&') + '($|[^a-z0-9])', 'i').test(all);
        });
        if (found.length) add(Math.min(2.5, found.length * 0.4), 'Words filters watch for: ' + found.slice(0, 6).join(', ') + (found.length > 6 ? ', ...' : '') + '.', 'Say the same thing plainly.');

        var links = all.match(/https?:\/\/[^\s]+|www\.[^\s]+/g) || [];
        if (links.length > 2) add(Math.min(1.5, (links.length - 2) * 0.6), links.length + ' links.', 'One or two links is plenty in a reply.');
        if (SHORTENERS.test(all)) add(1.0, 'A shortened link (bit.ly and the like).', 'Link to the page itself.');
        if (/https?:\/\/\d{1,3}(\.\d{1,3}){3}/.test(all)) add(1.5, 'A link to a bare IP address.', 'Link to a domain name.');
        if (((subject + ' ' + body).match(/[$₱]|\bphp\s?\d/gi) || []).length > 2) add(0.4, 'A lot of money talk.', 'Fine for a price; keep it to what they asked.');
        if (/\?{3,}|!{3,}/.test(body)) add(0.3, 'Runs of ??? or !!!.', 'One mark is enough.');
        var emoji = (body.match(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/gu) || []).length;
        if (emoji > 3) add(0.3, emoji + ' emoji.', 'One or two at most in a business email.');
        if (words.length > 0 && words.length < 4) add(0.6, 'A very short message.', 'A sentence or two reads more like a person.');
        if (words.length > 350) add(0.4, 'A long message (' + words.length + ' words).', 'Shorter replies get read and answered.');

        return out;
    }

    function verdict(score) {
        if (score >= SPAM_AT) return ['bad', '<span class="badge bg-danger"><i class="bx bx-error-circle me-1"></i>Likely spam</span>'];
        if (score >= CHECK_AT) return ['warn', '<span class="badge bg-warning text-dark"><i class="bx bx-error me-1"></i>Worth a look</span>'];
        return ['good', '<span class="badge bg-success"><i class="bx bx-check-circle me-1"></i>Looks fine</span>'];
    }

    function scoreNow() {
        if (!current) return;
        var subject = $('#replySubject').val() || '', text = $('#replyBody').val() || '';
        var local = localFindings(subject, text);
        var localScore = local.reduce(function (sum, f) { return sum + f.points; }, 0);
        var key = subject + '\u0001' + text;
        var useServer = assassin && assassin.available && assassin.key === key;
        var localLeads = !useServer || localScore > assassin.score;
        var score = useServer ? Math.max(assassin.score, localScore) : localScore;
        var v = verdict(score);

        $('#spamScore').text(score.toFixed(1));
        $('#spamVerdict').html(v[1]);
        $('#spamSource').text(!useServer ? (spamXhr ? 'Quick check · asking SpamAssassin...' : 'Quick check')
            : (localLeads ? 'Quick check · SpamAssassin says ' + assassin.score.toFixed(1) : 'SpamAssassin'))
            .attr('title', useServer ? 'The higher of the two scores is shown.' : '');
        $('#spamPin').css('left', 'calc(' + Math.min(100, Math.max(0, score * 10)) + '% - 2px)');

        var items = [];
        if (useServer) {
            assassin.rules.forEach(function (r) {
                items.push('<li><span class="pts ' + (r.points > 0 ? 'text-danger' : 'text-success') + '">' + (r.points > 0 ? '+' : '') + r.points.toFixed(1) + '</span>' +
                    '<span class="text-dark">' + esc(r.plain || r.says) + (r.fix ? ' <span class="text-secondary">' + esc(r.fix) + '</span>' : '') +
                    ' <span class="text-secondary" style="font-size:11px;">(' + esc(r.name) + ')</span></span></li>');
            });
        }
        local.forEach(function (f) {
            items.push('<li><span class="pts text-warning">' + (localLeads ? '+' + f.points.toFixed(1) : 'tip') + '</span><span class="text-dark">' + esc(f.plain) +
                ' <span class="text-secondary">' + esc(f.fix) + '</span></span></li>');
        });
        if (assassin && !assassin.available && assassin.error) {
            items.push('<li><span class="pts text-secondary"><i class="bx bx-info-circle"></i></span><span class="text-secondary">' + esc(assassin.error) + '</span></li>');
        }
        if (!items.length) {
            items.push('<li><span class="pts text-success"><i class="bx bx-check"></i></span><span class="text-dark">' +
                (text.trim() ? 'Nothing a spam filter would mind.' : 'Start typing: it is scored as you write.') + '</span></li>');
        }
        $('#spamList').html(items.join(''));

        if (sender) {
            $('#senderList').html(sender.length ? sender.map(function (row) {
                var icon = row.status === 'pass' ? 'bx-check-circle text-success' : (row.status === 'warn' ? 'bx-error text-warning' : 'bx-x-circle text-danger');
                return '<li><span class="pts"><i class="bx ' + icon + '"></i></span><span class="text-dark"><strong>' + esc(row.label) + ':</strong> ' + esc(row.message) + '</span></li>';
            }).join('') : '<li class="text-secondary">No sending address to check.</li>');
        }
    }

    function scheduleServerCheck() {
        clearTimeout(spamTimer);
        spamTimer = setTimeout(serverCheck, 1200);
    }

    function serverCheck() {
        if (!current || !current.compose.canReply) return;
        var subject = $('#replySubject').val() || '', text = $('#replyBody').val() || '';
        var key = subject + '\u0001' + text;
        var askAssassin = $('#spamAssassinOn').is(':checked');
        var meaningful = text.replace(current.compose.signature || '', '').trim().length >= 15;

        if ((!meaningful && sender) || key + askAssassin === lastSpamKey) return;
        lastSpamKey = key + askAssassin;
        if (spamXhr) spamXhr.abort();

        spamXhr = $.post(URLS.spam, { conversationId: currentId, subject: subject, body: meaningful ? text : '.', skipAssassin: askAssassin && meaningful ? 0 : 1 })
            .done(function (res) {
                if (!res || !res.success) return;
                sender = res.data.sender || [];
                if (res.data.assassin) assassin = $.extend({ key: key }, res.data.assassin);
            })
            .always(function () { spamXhr = null; scoreNow(); });
        scoreNow();
    }

    try { $('#spamAssassinOn').prop('checked', localStorage.getItem('lf-inbox-assassin') !== 'off'); } catch (e) { $('#spamAssassinOn').prop('checked', true); }
    $('#spamAssassinOn').on('change', function () {
        try { localStorage.setItem('lf-inbox-assassin', this.checked ? 'on' : 'off'); } catch (e) { /* ignore */ }
        if (!this.checked) assassin = null;
        scoreNow();
        scheduleServerCheck();
    });

    $('#replyBody, #replySubject').on('input', function () {
        scoreNow();
        scheduleServerCheck();
        clearTimeout($(this).data('draftTimer'));
        $(this).data('draftTimer', setTimeout(saveDraft, 600));
    });

    $(window).on('beforeunload', saveDraft);

    // ==================== START ====================

    renderPills();

    var first = loadThreads();

    if (currentId) {
        openConversation(currentId, false);
    } else if (openLeadId) {
        $.post(URLS.open, { leadId: openLeadId }).done(function (res) {
            if (res && res.success) {
                if (res.data.status && res.data.status !== 'open') {
                    $('#statusTabs .nav-link[data-status="all"]').trigger('click');
                }
                openConversation(res.data.conversationId);
                first.always(function () { loadThreads(true); });
            } else {
                toastr.error((res && res.message) || 'That lead has no conversation.');
            }
        }).fail(function (xhr) { fail(xhr, 'That lead has no conversation.'); });
    }

    setInterval(function () {
        if (document.hidden) return;
        loadThreads(true);
    }, POLL_MS);
});
</script>
@endsection
