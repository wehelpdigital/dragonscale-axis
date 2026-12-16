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
    .ibx-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; flex: 0 0 auto; }
    .ibx-box .badge { font-size: 11px; }

    /* ---- the folder list on the left (a row of pills under 1400px) ---- */
    .ibx-nav-list { display: flex; flex-direction: column; gap: 2px; }
    .ibx-view {
        display: flex; align-items: center; gap: 9px; width: 100%; border: 0; background: none; text-align: left;
        padding: 7px 10px; border-radius: 6px; font-size: 13px; color: var(--bs-body-color); cursor: pointer;
        transition: background-color .12s ease;
    }
    .ibx-view:hover { background: var(--bs-tertiary-bg); }
    .ibx-view.is-on { background: rgba(85, 110, 230, .12); color: #556ee6; font-weight: 600; }
    .ibx-view > i { font-size: 17px; flex: 0 0 auto; }
    .ibx-view .ibx-label { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ibx-view .ibx-n { font-size: 11.5px; font-variant-numeric: tabular-nums; }
    .ibx-view.is-drop { background: rgba(85, 110, 230, .2); outline: 2px dashed #556ee6; }
    .ibx-nav-head { display: flex; align-items: center; justify-content: space-between; font-size: 11px; text-transform: uppercase; letter-spacing: .4px; padding: 10px 10px 4px; }
    .ibx-nav-head .btn { padding: 0 6px; line-height: 1.4; }
    .ibx-folder-row { display: flex; align-items: center; }
    .ibx-folder-row .ibx-view { flex: 1 1 auto; min-width: 0; }
    .folder-edit { border: 0; background: none; color: var(--bs-secondary-color); padding: 4px 6px; border-radius: 4px; opacity: 0; transition: opacity .12s ease; }
    .ibx-folder-row:hover .folder-edit, .folder-edit:focus { opacity: 1; }
    .folder-edit:hover { background: var(--bs-tertiary-bg); color: #556ee6; }
    .ibx-sep { border-top: 1px solid var(--bs-border-color); margin: 6px 0; }

    @media (max-width: 1399.98px) {
        .ibx-nav-list { flex-direction: row; flex-wrap: wrap; gap: 6px; align-items: center; }
        .ibx-view { width: auto; border: 1px solid var(--bs-border-color); border-radius: 999px; padding: 5px 12px; }
        .ibx-nav-list .ibx-sep { display: none; }
        .ibx-nav-head { padding: 0 4px; }
        .ibx-nav-head > span { display: none; }
        #folderNav { display: contents; }
        .ibx-folder-row .folder-edit { opacity: 1; }
        #btnCompose { width: auto !important; }
    }

    /* ---- the conversation list ---- */
    .thread-list { max-height: 640px; overflow-y: auto; }
    .thread-item {
        display: flex; gap: 10px; width: 100%; text-align: left; border-bottom: 1px solid var(--bs-border-color);
        background: var(--bs-body-bg); padding: 10px 12px 10px 10px; cursor: pointer; border-left: 3px solid transparent; outline: none;
    }
    .thread-item:hover { background: var(--bs-tertiary-bg); }
    .thread-item:focus-visible { box-shadow: inset 0 0 0 2px rgba(85, 110, 230, .5); }
    .thread-item.is-active { background: rgba(85, 110, 230, .09); border-left-color: #556ee6; }
    .thread-item.is-checked { background: rgba(85, 110, 230, .05); }
    .thread-item.is-unread .thread-name { font-weight: 700; }
    .thread-side { display: flex; flex-direction: column; align-items: center; gap: 6px; padding-top: 2px; flex: 0 0 auto; }
    .thread-side .form-check-input { margin: 0; cursor: pointer; }
    .thread-main { flex: 1 1 auto; min-width: 0; }
    .thread-name { font-size: 13.5px; font-weight: 600; color: var(--bs-emphasis-color); }
    .thread-snippet { font-size: 12px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .thread-time { font-size: 11px; white-space: nowrap; }
    .unread-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #556ee6; flex: 0 0 auto; }
    .co-chip { font-size: 10.5px; font-weight: 500; color: #fff; }
    .src-chip { font-size: 10.5px; }
    .badge.folder-chip { font-size: 10.5px; font-weight: 500; background: var(--bs-body-bg); color: var(--bs-emphasis-color); border: 1px solid var(--bs-border-color); }
    .folder-chip .ibx-dot { width: 8px; height: 8px; margin-right: 4px; vertical-align: 0; }
    .star-btn { border: 0; background: none; padding: 0; line-height: 1; font-size: 17px; color: #a6b0cf; cursor: pointer; }
    .star-btn:hover { color: #f1b44c; }
    .star-btn.is-starred { color: #f1b44c; }
    .thread-group {
        position: sticky; top: 0; z-index: 2; display: flex; align-items: center; gap: 8px; padding: 6px 12px;
        background: var(--bs-tertiary-bg); border-bottom: 1px solid var(--bs-border-color);
        font-size: 11.5px; font-weight: 600; text-transform: uppercase; letter-spacing: .3px; color: var(--bs-emphasis-color);
    }
    .thread-group .form-check-input { margin: 0; }
    .bulk-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 8px 10px; margin: 0 -1.25rem; background: rgba(85, 110, 230, .07); border-top: 1px solid rgba(85, 110, 230, .2); }
    .bulk-bar .btn { padding: 3px 9px; font-size: 12px; }
    .list-tools { font-size: 12.5px; }

    /* ---- one conversation ---- */
    .conversation { max-height: 560px; overflow-y: auto; padding: 8px 6px; background: var(--bs-tertiary-bg); border-radius: 6px; }
    .msg-row { display: flex; margin-bottom: 14px; }
    .msg-row.is-out { justify-content: flex-end; }
    .msg-bubble { max-width: 80%; border-radius: 10px; padding: 10px 14px; border: 1px solid var(--bs-border-color); word-break: break-word; background: var(--bs-body-bg); }
    .msg-row.is-in .msg-bubble { border-top-left-radius: 2px; }
    .msg-row.is-out .msg-bubble { background: rgba(85, 110, 230, .1); border-color: rgba(85, 110, 230, .3); border-top-right-radius: 2px; }
    .msg-row.is-fwd .msg-bubble { background: var(--bs-body-bg); border-style: dashed; border-color: rgba(85, 110, 230, .45); }
    .msg-row.is-bounce .msg-bubble { background: rgba(244, 106, 106, .08); border-color: rgba(244, 106, 106, .4); }
    .msg-meta { font-size: 11px; margin-bottom: 4px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .msg-act { font-size: 11.5px; text-decoration: none; margin-left: auto; white-space: nowrap; }
    .msg-act:hover { text-decoration: underline; }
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
    .field-label { font-size: 12.5px; }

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
    .quick-spam { font-size: 12.5px; border: 1px solid var(--bs-border-color); border-radius: 8px; padding: 8px 12px; }
    .quick-spam ul { margin: 4px 0 0; padding-left: 18px; }

    .move-flow { border: 1px solid var(--bs-border-color); border-radius: 8px; padding: 10px 12px; margin-bottom: 8px; cursor: pointer; display: flex; gap: 10px; align-items: flex-start; }
    .move-flow:hover { border-color: #556ee6; }
    .move-flow.is-off { opacity: .55; cursor: not-allowed; }
    .move-flow input { margin-top: 3px; }

    /* ---- the "To" suggestions, the forward preview, folder colours ---- */
    .to-wrap { position: relative; }
    .to-suggest { position: absolute; left: 0; right: 0; top: 100%; z-index: 1060; max-height: 260px; overflow-y: auto; box-shadow: 0 6px 18px rgba(0, 0, 0, .12); }
    .to-suggest .list-group-item { font-size: 13px; cursor: pointer; padding: 7px 12px; }
    .to-suggest .list-group-item.is-hover { background: rgba(85, 110, 230, .1); }
    .fwd-preview { border-left: 3px solid #556ee6; background: var(--bs-tertiary-bg); border-radius: 0 6px 6px 0; padding: 8px 12px; font-size: 12.5px; }
    .fwd-preview .msg-body { font-size: 12.5px; max-height: 160px; overflow-y: auto; }
    .swatches { display: flex; flex-wrap: wrap; gap: 8px; }
    .swatch { position: relative; }
    .swatch input { position: absolute; opacity: 0; }
    .swatch span { display: block; width: 28px; height: 28px; border-radius: 50%; cursor: pointer; border: 3px solid transparent; box-shadow: 0 0 0 1px var(--bs-border-color); }
    .swatch input:checked + span { border-color: var(--bs-body-bg); box-shadow: 0 0 0 2px var(--bs-emphasis-color); }
    .swatch input:focus-visible + span { outline: 2px solid #556ee6; outline-offset: 2px; }

    @media (max-width: 991.98px) {
        .thread-list { max-height: 360px; }
        .conversation { max-height: 440px; }
        .msg-bubble { max-width: 94%; }
    }
    /* Missing an answer? */
    .look-box { border: 1px solid #e9ecef; border-radius: 6px; padding: 10px 12px; margin-bottom: 10px; }
    .look-mail { border-top: 1px dashed #e9ecef; padding-top: 8px; margin-top: 8px; font-size: 12.5px; overflow-wrap: anywhere; }
    [data-bs-theme="dark"] .look-box, [data-bs-theme="dark"] .look-mail { border-color: #32394e; }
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
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnLook" title="Look in the mailboxes for an answer that did not come in">
                        <i class="bx bx-search-alt me-1"></i>Missing an answer?
                    </button>
                    <button type="button" class="btn btn-sm btn-primary" id="btnFetchNow" {{ $anyImap ? '' : 'disabled' }}>
                        <i class="bx bx-refresh me-1"></i>Check for replies
                    </button>
                </div>
            </div>
            <small class="text-body-secondary d-block mt-2">
                Every email that comes into your mailboxes, and the conversations you carry on yourself: a flow's
                <strong class="text-dark">Hand over to me</strong> step, a reply no flow takes, or an email you write here.
                The flow's own emails show folded in each conversation.
            </small>
        </div>
    </div>

    <div class="row">
        <!-- ==================== FOLDERS ==================== -->
        <div class="col-xxl-2">
            <div class="card">
                <div class="card-body p-2">
                    <div class="ibx-nav-list" id="viewNav">
                        <button type="button" class="btn btn-primary w-100 mb-1" id="btnCompose" {{ $anySmtp ? '' : 'disabled' }}
                                title="{{ $anySmtp ? 'Write a new email to a lead or any address' : 'No mailbox can send yet: add SMTP in Settings' }}">
                            <i class="bx bx-edit me-1"></i>New email
                        </button>

                        <button type="button" class="ibx-view is-on" data-view="inbox" data-drop="open">
                            <i class="bx bx-envelope"></i><span class="ibx-label">Inbox</span>
                            <span class="badge bg-danger d-none" data-view-unread="inbox"></span>
                            <span class="ibx-n text-secondary" data-view-count="inbox"></span>
                        </button>
                        <button type="button" class="ibx-view" data-view="starred" data-drop="star">
                            <i class="bx bx-star"></i><span class="ibx-label">Starred</span><span class="ibx-n text-secondary" data-view-count="starred"></span>
                        </button>
                        <button type="button" class="ibx-view" data-view="sent">
                            <i class="bx bx-send"></i><span class="ibx-label">Sent</span><span class="ibx-n text-secondary" data-view-count="sent"></span>
                        </button>
                        <button type="button" class="ibx-view" data-view="done" data-drop="done">
                            <i class="bx bx-check-double"></i><span class="ibx-label">Done</span><span class="ibx-n text-secondary" data-view-count="done"></span>
                        </button>
                        <button type="button" class="ibx-view" data-view="moved">
                            <i class="bx bx-transfer-alt"></i><span class="ibx-label">Moved to a flow</span><span class="ibx-n text-secondary" data-view-count="moved"></span>
                        </button>
                        <button type="button" class="ibx-view" data-view="all">
                            <i class="bx bx-archive"></i><span class="ibx-label">All mail</span><span class="ibx-n text-secondary" data-view-count="all"></span>
                        </button>
                        <button type="button" class="ibx-view" data-view="trash" data-drop="trash">
                            <i class="bx bx-trash"></i><span class="ibx-label">Trash</span><span class="ibx-n text-secondary" data-view-count="trash"></span>
                        </button>

                        <div class="ibx-sep"></div>
                        <div class="ibx-nav-head text-secondary">
                            <span>Folders</span>
                            <button type="button" class="btn btn-sm btn-light" id="btnNewFolder" title="New folder"><i class="bx bx-folder-plus"></i><span class="d-xxl-none ms-1">Folder</span></button>
                        </div>
                        <div id="folderNav"></div>

                        <div class="ibx-sep"></div>
                        <button type="button" class="ibx-view" data-view="other" title="Bounces that match no lead, and older emails from people who were no lead">
                            <i class="bx bx-user-voice"></i><span class="ibx-label">Other mail</span><span class="ibx-n text-secondary" data-view-count="other"></span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== CONVERSATIONS ==================== -->
        <div class="col-xxl-4 col-lg-5">
            <div class="card">
                <div class="card-body pb-0">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                        <h5 class="mb-0 text-dark text-truncate" id="listTitle">Inbox</h5>
                        <div class="d-flex align-items-center gap-1" id="groupWrap">
                            <label for="groupBy" class="text-secondary mb-0 list-tools text-nowrap"><i class="bx bx-layer me-1"></i>Group</label>
                            <select class="form-select form-select-sm" id="groupBy" style="width: auto;">
                                <option value="none">None</option>
                                <option value="date">By date</option>
                                <option value="company">By company</option>
                                <option value="folder">By folder</option>
                                <option value="status">By lead status</option>
                                <option value="kind">By kind of business</option>
                            </select>
                        </div>
                    </div>
                    <div class="input-group input-group-sm mb-2">
                        <span class="input-group-text"><i class="bx bx-search"></i></span>
                        <input type="text" class="form-control" id="threadSearch" placeholder="Search business, email, town or words in the emails" maxlength="120">
                    </div>
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2 list-tools">
                        <div class="d-flex align-items-center gap-3">
                            <div class="form-check mb-0" id="selectAllWrap">
                                <input class="form-check-input" type="checkbox" id="selectAll">
                                <label class="form-check-label text-dark" for="selectAll">All</label>
                            </div>
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" role="switch" id="unreadOnly">
                                <label class="form-check-label text-dark" for="unreadOnly">Unread only</label>
                            </div>
                        </div>
                        <small class="text-body-secondary" id="threadCount"></small>
                    </div>

                    <!-- shown while conversations are ticked -->
                    <div class="bulk-bar d-none" id="bulkBar">
                        <strong class="text-dark me-1" id="bulkCount" style="font-size: 12.5px;"></strong>
                        <button type="button" class="btn btn-light" data-bulk="read" title="Mark as read"><i class="bx bx-envelope-open"></i> Read</button>
                        <button type="button" class="btn btn-light" data-bulk="unread" title="Mark as unread"><i class="bx bx-envelope"></i> Unread</button>
                        <button type="button" class="btn btn-light" data-bulk="star" id="bulkStar"><i class="bx bx-star"></i> <span>Star</span></button>
                        <div class="dropdown">
                            <button type="button" class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bx bx-folder"></i> Folder</button>
                            <ul class="dropdown-menu" id="bulkFolderMenu"></ul>
                        </div>
                        <button type="button" class="btn btn-light" data-bulk="done" id="bulkDone"><i class="bx bx-check"></i> <span>Done</span></button>
                        <button type="button" class="btn btn-light" data-bulk="trash" title="Move to the Trash"><i class="bx bx-trash"></i> Trash</button>
                        <button type="button" class="btn btn-light d-none" data-bulk="restore"><i class="bx bx-undo"></i> Restore</button>
                        <button type="button" class="btn btn-outline-danger d-none" data-bulk="forget"><i class="bx bx-x-circle"></i> Delete forever</button>
                        <button type="button" class="btn btn-link text-secondary ms-auto p-0" id="bulkClear" title="Untick all"><i class="bx bx-x"></i></button>
                    </div>
                </div>

                <div class="thread-list border-top" id="threadList">
                    <div class="empty-state"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mt-2 mb-0">Loading conversations...</p></div>
                </div>

                <div class="card-body pt-2">
                    <small class="text-body-secondary d-block">The list refreshes on its own every minute. Replies are read every 5 minutes. Drag a conversation onto a folder, Starred, Done or the Trash.</small>
                </div>
            </div>
        </div>

        <!-- ==================== ONE CONVERSATION ==================== -->
        <div class="col-xxl-6 col-lg-7">
            <div class="card" id="paneCard">
                <div class="card-body">
                    <div id="threadHeader" class="d-none">
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                            <div style="min-width: 0;">
                                <h5 class="mb-1 text-dark" id="threadName">&mdash;</h5>
                                <div class="text-secondary" style="font-size: 12.5px;" id="threadContact"></div>
                                <div class="d-flex flex-wrap gap-1 mt-2" id="threadChips"></div>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-1">
                                <button type="button" class="btn btn-sm btn-light" id="btnStar" title="Star"><i class="bx bx-star"></i></button>
                                <div class="dropdown">
                                    <button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="btnFolder" title="Put it in a folder">
                                        <i class="bx bx-folder me-1"></i><span id="folderLabel">Folder</span>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end" id="folderMenu"></ul>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="btnMove"><i class="bx bx-transfer-alt me-1"></i>Move to a flow</button>
                                <button type="button" class="btn btn-sm btn-success" id="btnDone"><i class="bx bx-check me-1"></i>Done</button>
                                <button type="button" class="btn btn-sm btn-light d-none" id="btnReopen"><i class="bx bx-undo me-1"></i>Reopen</button>
                                <button type="button" class="btn btn-sm btn-light" id="btnTrash" title="Move to the Trash"><i class="bx bx-trash"></i></button>
                                <button type="button" class="btn btn-sm btn-light d-none" id="btnRestore"><i class="bx bx-undo me-1"></i>Restore</button>
                                <button type="button" class="btn btn-sm btn-outline-danger d-none" id="btnForget"><i class="bx bx-x-circle me-1"></i>Delete forever</button>
                                <a href="#" class="btn btn-sm btn-light d-none" id="threadWebsite" target="_blank" rel="noopener noreferrer" title="Website"><i class="bx bx-link-external"></i></a>
                            </div>
                        </div>
                        <div id="threadNotice"></div>
                    </div>

                    <!-- a sender in "Other mail" -->
                    <div id="otherHeader" class="d-none">
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                            <div style="min-width: 0;">
                                <h5 class="mb-1 text-dark" id="otherName">&mdash;</h5>
                                <div class="text-secondary" style="font-size: 12.5px;" id="otherContact"></div>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-1">
                                <button type="button" class="btn btn-sm btn-primary" id="btnOtherClaim"><i class="bx bx-reply me-1"></i>Answer</button>
                                <button type="button" class="btn btn-sm btn-outline-danger" id="btnOtherDelete"><i class="bx bx-trash me-1"></i>Delete</button>
                            </div>
                        </div>
                        <div class="alert alert-light border py-2 mb-2 text-dark" style="font-size: 12.5px;" id="otherNote"></div>
                    </div>

                    <div class="conversation" id="threadMessages">
                        <div class="empty-state">
                            <i class="bx bx-conversation"></i>
                            <p class="text-dark mt-2 mb-1">No conversation selected.</p>
                            <small class="text-secondary">Pick one on the left, or write a new email.</small>
                        </div>
                    </div>

                    <!-- Reply -->
                    <div class="composer-wrap d-none" id="composer">
                        <div class="row g-3">
                            <div class="col-xl-7">
                                <div class="from-line text-secondary mb-2 d-flex flex-wrap align-items-center gap-2">
                                    <span id="fromLine"></span>
                                    <a href="#" class="small ms-auto" id="replyCcToggle">Cc</a>
                                </div>
                                <div id="liveFlowNote"></div>
                                <div class="mb-2 d-none" id="replyCcWrap">
                                    <label for="replyCc" class="form-label text-dark mb-1 field-label">Cc <small class="text-body-secondary">(up to 5, separated by commas)</small></label>
                                    <input type="text" class="form-control form-control-sm" id="replyCc" maxlength="1000" placeholder="colleague@example.com">
                                </div>
                                <div class="mb-2">
                                    <label for="replySubject" class="form-label text-dark mb-1 field-label">Subject</label>
                                    <input type="text" class="form-control form-control-sm" id="replySubject" maxlength="500">
                                </div>
                                <div class="mb-2">
                                    <label for="replyBody" class="form-label text-dark mb-1 field-label">Message <small class="text-body-secondary">(plain text; a blank line starts a new paragraph)</small></label>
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

    <!-- ==================== NEW EMAIL ==================== -->
    <div class="modal fade" id="composeModal" tabindex="-1" aria-labelledby="composeTitle">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="composeTitle"><i class="bx bx-edit me-2"></i>New email</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label for="cmpFrom" class="form-label text-dark mb-1 field-label">From</label>
                            <select class="form-select form-select-sm" id="cmpFrom"></select>
                        </div>
                        <div class="col-md-6">
                            <label for="cmpTo" class="form-label text-dark mb-1 field-label">To</label>
                            <div class="to-wrap">
                                <input type="text" class="form-control form-control-sm" id="cmpTo" maxlength="190" autocomplete="off"
                                       placeholder="A lead's name, or any email address" role="combobox" aria-autocomplete="list" aria-controls="cmpToList" aria-expanded="false">
                                <div class="list-group to-suggest d-none" id="cmpToList" role="listbox"></div>
                            </div>
                        </div>
                    </div>
                    <div class="small mb-2" id="cmpFromNote"></div>
                    <div class="small mb-2" id="cmpToNote"></div>
                    <div class="mb-2">
                        <label for="cmpCc" class="form-label text-dark mb-1 field-label">Cc <small class="text-body-secondary">(optional, up to 5, separated by commas)</small></label>
                        <input type="text" class="form-control form-control-sm" id="cmpCc" maxlength="1000">
                    </div>
                    <div class="mb-2">
                        <label for="cmpSubject" class="form-label text-dark mb-1 field-label">Subject</label>
                        <input type="text" class="form-control form-control-sm" id="cmpSubject" maxlength="500">
                    </div>
                    <div class="mb-2">
                        <label for="cmpBody" class="form-label text-dark mb-1 field-label">Message <small class="text-body-secondary">(plain text; web and email addresses become links)</small></label>
                        <textarea class="form-control" id="cmpBody" rows="10" maxlength="50000"></textarea>
                    </div>
                    <div class="quick-spam" id="cmpSpam"></div>
                    <small class="text-body-secondary d-block mt-2">
                        An address that is not one of your leads is added to your leads as a contact, so its replies land here.
                        No flow ever sends a first email to a contact.
                    </small>
                </div>
                <div class="modal-footer">
                    <a href="#" class="me-auto small text-secondary" id="cmpDiscard">Discard draft</a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" id="cmpSend"><i class="bx bx-send me-1"></i>Send</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ==================== MISSING AN ANSWER? ==================== -->
    <div class="modal fade" id="lookModal" tabindex="-1" aria-labelledby="lookTitle">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="lookTitle"><i class="bx bx-search-alt me-2"></i>Missing an answer?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-secondary small mb-2">Type the address the answer came from. Each mailbox is searched (the folder Lead Finder reads,
                    Spam, and All Mail) without changing anything, and you see what became of each email from them.</p>
                    <div class="row g-2 align-items-end mb-3">
                        <div class="col-md-7">
                            <label for="lookEmail" class="form-label text-dark mb-1 field-label">From</label>
                            <input type="email" class="form-control form-control-sm" id="lookEmail" maxlength="190" placeholder="them@example.com">
                        </div>
                        <div class="col-md-3">
                            <label for="lookDays" class="form-label text-dark mb-1 field-label">In the last</label>
                            <select class="form-select form-select-sm" id="lookDays">
                                <option value="3">3 days</option>
                                <option value="7" selected>7 days</option>
                                <option value="14">14 days</option>
                                <option value="30">30 days</option>
                            </select>
                        </div>
                        <div class="col-md-2 d-grid">
                            <button type="button" class="btn btn-sm btn-primary" id="lookGo"><i class="bx bx-search me-1"></i>Look</button>
                        </div>
                    </div>
                    <div id="lookResult"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ==================== FORWARD ==================== -->
    <div class="modal fade" id="forwardModal" tabindex="-1" aria-labelledby="forwardTitle">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="forwardTitle"><i class="bx bx-share me-2"></i>Forward an email</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="fwd-preview mb-3" id="fwdPreview"></div>
                    <p class="text-secondary small mb-2" id="fwdFrom"></p>
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label for="fwdTo" class="form-label text-dark mb-1 field-label">To</label>
                            <input type="email" class="form-control form-control-sm" id="fwdTo" maxlength="190" placeholder="colleague@example.com">
                        </div>
                        <div class="col-md-6">
                            <label for="fwdCc" class="form-label text-dark mb-1 field-label">Cc <small class="text-body-secondary">(optional)</small></label>
                            <input type="text" class="form-control form-control-sm" id="fwdCc" maxlength="1000">
                        </div>
                    </div>
                    <label for="fwdNote" class="form-label text-dark mb-1 field-label">Your note <small class="text-body-secondary">(optional, above the forwarded email)</small></label>
                    <textarea class="form-control" id="fwdNote" rows="4" maxlength="20000"></textarea>
                    <small class="text-body-secondary d-block mt-2">The forward is not part of the lead's thread: they do not see it, and your next reply to them threads on as before.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="fwdSend"><i class="bx bx-share me-1"></i>Forward</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ==================== FOLDER ==================== -->
    <div class="modal fade" id="folderModal" tabindex="-1" aria-labelledby="folderTitle">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="folderTitle"><i class="bx bx-folder-plus me-2"></i>New folder</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label for="folderName" class="form-label text-dark mb-1 field-label">Name</label>
                    <input type="text" class="form-control mb-3" id="folderName" maxlength="60" placeholder="Hot leads, Waiting on them, Partners...">
                    <div class="form-label text-dark mb-1 field-label">Colour</div>
                    <div class="swatches" id="folderSwatches">
                        @foreach(\App\Modules\OutreachEngine\Models\OutreachInboxFolder::COLORS as $i => $hex)
                            <label class="swatch" title="{{ $hex }}">
                                <input type="radio" name="folderColor" value="{{ $hex }}" {{ $i === 0 ? 'checked' : '' }}>
                                <span style="background: {{ $hex }};"></span>
                            </label>
                        @endforeach
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto d-none" id="folderDelete"><i class="bx bx-trash me-1"></i>Delete folder</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="folderSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ==================== CONFIRM ==================== -->
    <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmTitle">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="confirmTitle"><i class="bx bx-error-circle text-danger me-2"></i><span></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0" id="confirmText"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmGo">Delete</button>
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
                        pace, like any new lead. This conversation goes to <strong class="text-dark">Moved to a flow</strong>. For example: a resort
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
        settings: '{{ route('outreach.settings') }}',
        status: '{{ route('outreach.inbox.status') }}',
        open: '{{ route('outreach.inbox.open') }}',
        moveOptions: '{{ route('outreach.inbox.moveOptions') }}',
        move: '{{ route('outreach.inbox.move') }}',
        spam: '{{ route('outreach.inbox.spamcheck') }}',
        contacts: '{{ route('outreach.inbox.contacts') }}',
        compose: '{{ route('outreach.inbox.compose') }}',
        forward: '{{ route('outreach.inbox.forward') }}',
        folderSave: '{{ route('outreach.inbox.folderSave') }}',
        folderDelete: '{{ route('outreach.inbox.folderDelete') }}',
        organize: '{{ route('outreach.inbox.organize') }}',
        other: '{{ route('outreach.inbox.other') }}',
        otherThread: '{{ route('outreach.inbox.otherThread') }}',
        otherClaim: '{{ route('outreach.inbox.otherClaim') }}',
        otherDelete: '{{ route('outreach.inbox.otherDelete') }}',
        look: '{{ route('outreach.inbox.look') }}',
        bring: '{{ route('outreach.inbox.bring') }}'
    };
    var MAILBOXES = @json($mailboxes);
    var POLL_MS = 60000;
    var SPAM_AT = 5, CHECK_AT = 2.5;
    var FORWARD_MARK = '---------- Forwarded message ----------';

    var VIEW_NAMES = { inbox: 'Inbox', starred: 'Starred', sent: 'Sent', done: 'Done', moved: 'Moved to a flow', all: 'All mail', trash: 'Trash', other: 'Other mail' };
    var STATUS_LABELS = { replied: 'Replied', contacted: 'Contacted', uncontacted: 'Not contacted yet', queued: 'Queued', unsubscribed: 'Unsubscribed', bounced: 'Bounced', failed: 'Failed' };
    var SOURCE_ICON = { handoff: 'bx-user-check', reply: 'bx-reply', skip: 'bx-hand', manual: 'bx-edit-alt', composed: 'bx-edit' };

    var view = { mailbox: @json($startMailbox), name: 'inbox', folderId: 0, search: '', unreadOnly: false };
    var current = null;          // the open conversation's data
    var currentId = {{ $openConversationId ? (int) $openConversationId : 'null' }};
    var openLeadId = {{ $openLeadId ? (int) $openLeadId : 'null' }};
    var otherOpen = null;        // the open "Other mail" sender: { email, mailbox, ... }
    var counts = { statuses: {}, mailboxes: {}, views: {} };
    var folders = [];
    var threads = [];
    var senders = [];
    var selected = {};           // ticked conversation ids
    var groupBy = 'none';
    var searchTimer = null, spamTimer = null, spamXhr = null, lastSpamKey = '', assassin = null, sender = null;
    var listXhr = null;

    try { groupBy = localStorage.getItem('lf-inbox-group') || 'none'; } catch (e) { groupBy = 'none'; }
    if (!$('#groupBy option[value="' + groupBy + '"]').length) groupBy = 'none';
    $('#groupBy').val(groupBy);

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

    function mailbox(key) {
        return MAILBOXES.filter(function (m) { return m.key === key; })[0] || null;
    }

    // Why replies to this mailbox may not come in: no IMAP, or its last check failed ('' when fine).
    function readTrouble(m) {
        if (!m || !m.smtp) return '';
        if (!m.imap) return 'Replies to it are not read: it has no IMAP (reading) details yet';
        if (m.checkError) return 'The last reply check failed: ' + m.checkError;
        return '';
    }

    function folderById(id) {
        return folders.filter(function (f) { return f.id === id; })[0] || null;
    }

    // ==================== CONFIRM (a modal, never a browser dialog) ====================

    var confirmAction = null;

    function askConfirm(title, text, button, action) {
        confirmAction = action;
        $('#confirmTitle span').text(title);
        $('#confirmText').text(text);
        $('#confirmGo').text(button);
        $('#confirmModal').modal('show');
    }

    $('#confirmGo').on('click', function () {
        var action = confirmAction;
        confirmAction = null;
        $('#confirmModal').modal('hide');
        if (action) action();
    });

    // ==================== MAILBOX PILLS ====================

    function renderPills() {
        var all = { open: 0, unread: 0 };
        $.each(counts.mailboxes || {}, function (k, c) { all.open += c.open || 0; all.unread += c.unread || 0; });

        var pill = function (key, name, color, address, c, m) {
            c = c || { open: 0, unread: 0 };
            var trouble = m ? readTrouble(m) : '';
            var title = address + (m && m.imap && m.checkedAt ? ' · replies last checked ' + m.checkedAt : '') + (trouble ? ' · ' + trouble : '');
            return '<button type="button" class="ibx-box' + (view.mailbox === key ? ' is-on' : '') + '" data-mailbox="' + esc(key) + '"' +
                (title ? ' title="' + esc(title) + '"' : '') + '>' +
                (color ? '<span class="ibx-dot" style="background:' + esc(color) + ';"></span>' : '<i class="bx bx-layer"></i>') +
                '<span>' + esc(name) + '</span>' +
                (trouble ? '<i class="bx bx-error-circle text-danger" aria-label="' + esc(trouble) + '"></i>' : '') +
                '<span class="text-secondary" style="font-size:11.5px;">' + (c.open || 0) + ' open</span>' +
                (c.unread ? '<span class="badge bg-danger">' + c.unread + ' new</span>' : '') +
                '</button>';
        };

        var html = pill('all', 'All mailboxes', null, '', all);
        MAILBOXES.forEach(function (m) {
            html += pill(m.key, m.name, m.color, m.address || 'not set up', (counts.mailboxes || {})[m.key], m);
        });
        $('#mailboxPills').html(html);
    }

    $('#mailboxPills').on('click', '.ibx-box', function () {
        view.mailbox = String($(this).data('mailbox'));
        renderPills();
        loadList();
    });

    // ==================== FOLDERS AND VIEWS (the left column) ====================

    function renderNav(unmatched) {
        var v = counts.views || {};
        $.each(['inbox', 'starred', 'sent', 'done', 'moved', 'all', 'trash'], function (i, key) {
            $('[data-view-count="' + key + '"]').text(v[key] ? v[key] : '');
        });

        var unread = 0;
        $.each(counts.mailboxes || {}, function (k, c) { if (view.mailbox === 'all' || view.mailbox === k) unread += c.unread || 0; });
        $('[data-view-unread="inbox"]').toggleClass('d-none', !unread).text(unread ? unread + ' new' : '');
        if (typeof unmatched === 'number') $('[data-view-count="other"]').text(unmatched || '');

        $('#folderNav').html(folders.map(function (f) {
            var on = view.name === 'folder' && view.folderId === f.id;
            return '<div class="ibx-folder-row">' +
                '<button type="button" class="ibx-view' + (on ? ' is-on' : '') + '" data-folder="' + f.id + '" data-drop="folder:' + f.id + '">' +
                  '<span class="ibx-dot" style="background:' + esc(f.color) + ';"></span><span class="ibx-label">' + esc(f.name) + '</span>' +
                  (f.unread ? '<span class="badge bg-danger">' + f.unread + '</span>' : '') +
                  '<span class="ibx-n text-secondary">' + (f.count || '') + '</span>' +
                '</button>' +
                '<button type="button" class="folder-edit" data-edit-folder="' + f.id + '" title="Rename, recolour or delete" aria-label="Edit the folder ' + esc(f.name) + '"><i class="bx bx-pencil"></i></button>' +
            '</div>';
        }).join(''));

        $('#viewNav .ibx-view[data-view]').each(function () {
            $(this).toggleClass('is-on', $(this).data('view') === view.name);
        });

        renderFolderMenus();
    }

    function renderFolderMenus() {
        var items = folders.map(function (f) {
            return '<li><a class="dropdown-item" href="#" data-folder-pick="' + f.id + '"><span class="ibx-dot me-2" style="background:' + esc(f.color) + ';"></span>' +
                '<span class="text-dark">' + esc(f.name) + '</span><i class="bx bx-check ms-2 text-primary d-none" data-folder-tick="' + f.id + '"></i></a></li>';
        }).join('');
        var html = (items || '<li><span class="dropdown-item-text text-secondary small">No folders yet.</span></li>') +
            '<li><hr class="dropdown-divider"></li>' +
            '<li><a class="dropdown-item" href="#" data-folder-pick="0"><i class="bx bx-x me-2"></i><span class="text-dark">No folder</span></a></li>' +
            '<li><a class="dropdown-item" href="#" data-folder-new="1"><i class="bx bx-folder-plus me-2"></i><span class="text-dark">New folder&hellip;</span></a></li>';
        $('#folderMenu, #bulkFolderMenu').html(html);
        markCurrentFolder();
    }

    function markCurrentFolder() {
        var id = current ? current.conversation.folderId : null;
        var f = id ? folderById(id) : null;
        $('#folderMenu [data-folder-tick]').addClass('d-none');
        if (f) $('#folderMenu [data-folder-tick="' + f.id + '"]').removeClass('d-none');
        $('#folderLabel').html(f ? '<span class="ibx-dot me-1" style="background:' + esc(f.color) + ';"></span>' + esc(f.name) : 'Folder');
    }

    function setView(name, folderId) {
        view.name = name;
        view.folderId = name === 'folder' ? (folderId || 0) : 0;
        selected = {};
        var f = name === 'folder' ? folderById(view.folderId) : null;
        $('#listTitle').text(f ? f.name : (VIEW_NAMES[name] || 'Inbox'));
        var other = name === 'other';
        $('#groupWrap, #selectAllWrap').toggleClass('d-none', other);
        renderNav();
        syncSelection();
        return loadList();
    }

    $('#viewNav').on('click', '.ibx-view[data-view]', function () { setView(String($(this).data('view'))); });
    $('#viewNav').on('click', '.ibx-view[data-folder]', function () { setView('folder', parseInt($(this).data('folder'), 10)); });

    // ==================== THE LIST ====================

    function loadList(quiet) {
        return view.name === 'other' ? loadOther(quiet) : loadThreads(quiet);
    }

    function loadThreads(quiet) {
        if (listXhr) listXhr.abort();
        var asked = view.name + ':' + view.folderId;
        listXhr = $.get(URLS.threads, {
            mailbox: view.mailbox, view: view.name, folderId: view.folderId || 0, search: view.search, unreadOnly: view.unreadOnly ? 1 : 0
        }).done(function (res) {
            if (!res || !res.success) { if (!quiet) toastr.error((res && res.message) || 'Could not load the conversations.'); return; }
            if (asked !== view.name + ':' + view.folderId) return;   // the view changed meanwhile
            counts = res.data.counts || counts;
            folders = res.data.folders || [];
            if (view.name === 'folder' && !folderById(view.folderId)) { setView('inbox'); return; }
            renderPills();
            renderNav(res.data.unmatchedCount);
            threads = res.data.threads || [];
            renderThreads();
        }).fail(function (xhr) {
            if (xhr.statusText !== 'abort' && !quiet) fail(xhr, 'Could not load the conversations.');
        }).always(function () { listXhr = null; });

        return listXhr;
    }

    function dateGroup(at) {
        if (!at) return [9, 'Older'];
        var d = new Date(at.replace(' ', 'T'));
        var today = new Date(); today.setHours(0, 0, 0, 0);
        var days = Math.floor((today - new Date(d.getFullYear(), d.getMonth(), d.getDate())) / 86400000);
        if (days <= 0) return [0, 'Today'];
        if (days === 1) return [1, 'Yesterday'];
        if (days < 7) return [2, 'This week'];
        if (d.getMonth() === today.getMonth() && d.getFullYear() === today.getFullYear()) return [3, 'Earlier this month'];
        if (days < 62) return [4, 'Last month'];
        return [9, 'Older'];
    }

    // [sort, label] of a conversation's group
    function groupOf(t) {
        switch (groupBy) {
            case 'date': return dateGroup(t.lastAt);
            case 'company': return [0, t.companyName || 'Main mailbox'];
            case 'folder':
                if (!t.folderId) return [999, 'No folder'];
                var pos = folders.map(function (f) { return f.id; }).indexOf(t.folderId);
                return [pos < 0 ? 998 : pos, t.folderName || 'A folder'];
            case 'status':
                var order = Object.keys(STATUS_LABELS);
                var at = order.indexOf(t.leadStatus);
                return [at < 0 ? 99 : at, STATUS_LABELS[t.leadStatus] || (t.leadStatus || 'Unknown')];
            case 'kind': return [0, t.kind || 'Kind not known'];
        }
        return [0, ''];
    }

    var EMPTY = {
        inbox: ['Nothing to answer.', 'A flow\'s "Hand over to me" step, a reply no flow takes, or an email you write opens a conversation here.'],
        starred: ['No starred conversations.', 'Star one (the star beside it) to find it here.'],
        sent: ['Nothing sent from the Inbox yet.', 'Replies, new emails and forwards you send show here.'],
        done: ['Nothing marked done.', 'Done ones come back to the Inbox when they write again.'],
        moved: ['Nobody moved to another flow yet.', 'Use "Move to a flow" on a conversation.'],
        all: ['No conversations yet.', 'Everything but the Trash shows here.'],
        trash: ['The Trash is empty.', 'A conversation in the Trash comes back when they write again.'],
        folder: ['This folder is empty.', 'Tick conversations and pick Folder, or drag them onto the folder.']
    };

    function renderThreads() {
        var list = threads;
        $('#threadCount').text(list.length + (list.length === 1 ? ' conversation' : ' conversations'));

        if (!list.length) {
            var words = view.search ? ['Nothing matches "' + view.search + '".', 'Search looks in names, addresses, towns and the emails\' words.'] : (EMPTY[view.name] || EMPTY.all);
            $('#threadList').html('<div class="empty-state"><i class="bx bx-envelope-open"></i><p class="text-dark mt-2 mb-1">' +
                esc(words[0]) + '</p><small class="text-secondary">' + esc(words[1]) + '</small></div>');
            syncSelection();
            return;
        }

        var item = function (t) {
            var unread = t.unreadCount > 0;
            return '<div class="thread-item' + (unread ? ' is-unread' : '') + (t.id === currentId ? ' is-active' : '') + (selected[t.id] ? ' is-checked' : '') +
                '" role="button" tabindex="0" draggable="true" data-id="' + t.id + '">' +
                '<div class="thread-side">' +
                  '<input type="checkbox" class="form-check-input thread-check" data-id="' + t.id + '"' + (selected[t.id] ? ' checked' : '') + ' aria-label="Tick ' + esc(t.businessName) + '">' +
                  '<button type="button" class="star-btn' + (t.starred ? ' is-starred' : '') + '" data-star="' + t.id + '" title="' + (t.starred ? 'Starred' : 'Star it') + '" aria-label="Star"><i class="bx ' + (t.starred ? 'bxs-star' : 'bx-star') + '"></i></button>' +
                '</div>' +
                '<div class="thread-main">' +
                  '<div class="d-flex align-items-center justify-content-between gap-2">' +
                    '<div class="d-flex align-items-center gap-2" style="min-width:0;">' + (unread ? '<span class="unread-dot"></span>' : '') +
                      '<span class="thread-name text-truncate">' + esc(t.businessName) + '</span></div>' +
                    '<span class="thread-time text-secondary">' + esc(t.lastAtLabel) + '</span>' +
                  '</div>' +
                  '<div class="d-flex flex-wrap gap-1 my-1">' +
                    '<span class="badge co-chip" style="background:' + esc(t.color) + ';">' + esc(t.companyName || 'Main mailbox') + '</span>' +
                    '<span class="badge bg-light text-dark src-chip"><i class="bx ' + (SOURCE_ICON[t.source] || 'bx-chat') + ' me-1"></i>' + esc(t.sourceLabel) + '</span>' +
                    (t.folderName && !(view.name === 'folder' && t.folderId === view.folderId) ? '<span class="badge folder-chip text-dark"><span class="ibx-dot" style="background:' + esc(t.folderColor) + ';"></span>' + esc(t.folderName) + '</span>' : '') +
                    (t.status === 'moved' && t.movedToFlowName ? '<span class="badge bg-info text-white src-chip">To ' + esc(t.movedToFlowName) + '</span>' : '') +
                    (t.status === 'done' && view.name !== 'done' ? '<span class="badge bg-success src-chip">Done</span>' : '') +
                    (t.trashed && view.name !== 'trash' ? '<span class="badge bg-secondary text-white src-chip">Trash</span>' : '') +
                    (unread ? '<span class="badge bg-danger src-chip">' + t.unreadCount + ' new</span>' : '') +
                  '</div>' +
                  '<div class="thread-snippet text-secondary">' +
                    (t.lastDirection === 'outbound' ? '<span class="text-dark">You: </span>' : '') + esc(t.snippet || t.subject) +
                  '</div>' +
                '</div>' +
            '</div>';
        };

        if (groupBy === 'none') {
            $('#threadList').html(list.map(item).join(''));
        } else {
            var groups = {}, order = [];
            list.forEach(function (t) {
                var g = groupOf(t), key = g[1];
                if (!groups[key]) { groups[key] = { sort: g[0], label: g[1], at: order.length, items: [] }; order.push(key); }
                groups[key].items.push(t);
            });
            order.sort(function (a, b) { return (groups[a].sort - groups[b].sort) || (groups[a].at - groups[b].at); });
            $('#threadList').html(order.map(function (key) {
                var g = groups[key];
                var ids = g.items.map(function (t) { return t.id; }).join(',');
                return '<div class="thread-group"><input type="checkbox" class="form-check-input group-check" data-ids="' + ids + '" aria-label="Tick everything in ' + esc(g.label) + '">' +
                    '<span class="text-truncate">' + esc(g.label) + '</span><span class="text-secondary fw-normal ms-auto">' + g.items.length + '</span></div>' +
                    g.items.map(item).join('');
            }).join(''));
        }

        syncSelection();
    }

    $('#groupBy').on('change', function () {
        groupBy = $(this).val();
        try { localStorage.setItem('lf-inbox-group', groupBy); } catch (e) { /* private browsing */ }
        renderThreads();
    });

    $('#threadSearch').on('input', function () {
        clearTimeout(searchTimer);
        var value = $(this).val();
        searchTimer = setTimeout(function () { view.search = $.trim(value); loadList(); }, 350);
    });

    $('#unreadOnly').on('change', function () { view.unreadOnly = this.checked; loadList(); });

    function bringPaneIntoView() {
        // On a phone the conversation sits under the list: bring it into view.
        if (window.innerWidth < 992) {
            var card = document.getElementById('paneCard');
            if (card) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    $('#threadList').on('click', '.thread-item[data-id]', function (e) {
        if ($(e.target).closest('.thread-check, .star-btn').length) return;
        openConversation(parseInt($(this).data('id'), 10));
        bringPaneIntoView();
    });

    $('#threadList').on('keydown', '.thread-item', function (e) {
        if (e.target !== this || (e.key !== 'Enter' && e.key !== ' ')) return;
        e.preventDefault();
        $(this).trigger('click');
    });

    // ==================== TICKING AND BULK ACTIONS ====================

    function selectedIds() {
        var shown = {};
        threads.forEach(function (t) { shown[t.id] = true; });
        return Object.keys(selected).map(Number).filter(function (id) { return shown[id]; });
    }

    function syncSelection() {
        var ids = view.name === 'other' ? [] : selectedIds();
        var n = ids.length, total = view.name === 'other' ? 0 : threads.length;

        $('#bulkBar').toggleClass('d-none', n === 0);
        $('#bulkCount').text(n + ' ticked');
        $('#selectAll').prop('checked', n > 0 && n === total).prop('indeterminate', n > 0 && n < total);
        $('.group-check').each(function () {
            var g = String($(this).data('ids')).split(',').map(Number);
            var on = g.filter(function (id) { return selected[id]; }).length;
            $(this).prop('checked', on > 0 && on === g.length).prop('indeterminate', on > 0 && on < g.length);
        });

        var inTrash = view.name === 'trash';
        $('#bulkBar [data-bulk]').each(function () {
            var a = $(this).data('bulk');
            $(this).toggleClass('d-none', inTrash ? (a !== 'restore' && a !== 'forget') : (a === 'restore' || a === 'forget'));
        });
        $('#bulkBar .dropdown').toggleClass('d-none', inTrash);

        var allStarred = n > 0 && threads.filter(function (t) { return selected[t.id]; }).every(function (t) { return t.starred; });
        $('#bulkStar').data('bulk', allStarred ? 'unstar' : 'star').find('span').text(allStarred ? 'Unstar' : 'Star');
        $('#bulkDone').data('bulk', view.name === 'done' ? 'open' : 'done').find('span').text(view.name === 'done' ? 'Back to Inbox' : 'Done');
    }

    $('#threadList').on('change', '.thread-check', function () {
        var id = parseInt($(this).data('id'), 10);
        if (this.checked) selected[id] = true; else delete selected[id];
        $(this).closest('.thread-item').toggleClass('is-checked', this.checked);
        syncSelection();
    });

    $('#threadList').on('change', '.group-check', function () {
        var on = this.checked;
        String($(this).data('ids')).split(',').map(Number).forEach(function (id) {
            if (on) selected[id] = true; else delete selected[id];
            $('.thread-check[data-id="' + id + '"]').prop('checked', on).closest('.thread-item').toggleClass('is-checked', on);
        });
        syncSelection();
    });

    $('#selectAll').on('change', function () {
        var on = this.checked;
        selected = {};
        if (on) threads.forEach(function (t) { selected[t.id] = true; });
        $('.thread-check').prop('checked', on).closest('.thread-item').toggleClass('is-checked', on);
        syncSelection();
    });

    $('#bulkClear').on('click', function () {
        selected = {};
        $('.thread-check').prop('checked', false).closest('.thread-item').removeClass('is-checked');
        syncSelection();
    });

    // One action on some conversations; refreshes the list (and the open one if it is among them).
    function organize(ids, action, extra, quiet) {
        return $.post(URLS.organize, $.extend({ ids: ids, action: action }, extra || {})).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not update them.'); return; }
            if (!quiet) toastr.success(res.message);
            if (['trash', 'restore', 'forget', 'done', 'open', 'folder'].indexOf(action) >= 0) {
                ids.forEach(function (id) { delete selected[id]; });
            }
            if (action === 'forget' && currentId && ids.indexOf(currentId) >= 0) {
                clearPane();
            } else if (currentId && ids.indexOf(currentId) >= 0) {
                openConversation(currentId, true);
            }
            loadThreads(true);
        }).fail(function (xhr) { fail(xhr, 'Could not update them.'); });
    }

    $('#bulkBar').on('click', '[data-bulk]', function () {
        var ids = selectedIds(), action = $(this).data('bulk');
        if (!ids.length) return;
        if (action === 'forget') {
            askConfirm('Delete forever', 'Delete ' + ids.length + ' conversation' + (ids.length === 1 ? '' : 's') +
                ' for good? Their emails stay on record with each lead, but the conversations are gone from the Inbox.', 'Delete forever', function () { organize(ids, 'forget'); });
            return;
        }
        organize(ids, action);
    });

    // the star beside a conversation: flips at once, put back if the server says no
    $('#threadList').on('click', '.star-btn', function (e) {
        e.stopPropagation();
        var $b = $(this), id = parseInt($b.data('star'), 10);
        var t = threads.filter(function (x) { return x.id === id; })[0];
        var on = !$b.hasClass('is-starred');
        $b.toggleClass('is-starred', on).find('i').attr('class', 'bx ' + (on ? 'bxs-star' : 'bx-star'));
        if (t) t.starred = on;
        $.post(URLS.organize, { ids: [id], action: on ? 'star' : 'unstar' }).done(function () {
            if (current && currentId === id) { current.conversation.starred = on; renderStar(); }
            loadThreads(true);
        }).fail(function (xhr) {
            $b.toggleClass('is-starred', !on).find('i').attr('class', 'bx ' + (!on ? 'bxs-star' : 'bx-star'));
            if (t) t.starred = !on;
            fail(xhr, 'Could not star it.');
        });
    });

    // ---- drag conversations onto a folder, Starred, Done, the Inbox or the Trash ----

    $('#threadList').on('dragstart', '.thread-item[data-id]', function (e) {
        var id = parseInt($(this).data('id'), 10);
        var ids = selected[id] ? selectedIds() : [id];
        e.originalEvent.dataTransfer.setData('text/plain', ids.join(','));
        e.originalEvent.dataTransfer.effectAllowed = 'move';
    });

    $('#viewNav').on('dragover', '[data-drop]', function (e) {
        e.preventDefault();
        $(this).addClass('is-drop');
    }).on('dragleave drop', '[data-drop]', function () {
        $(this).removeClass('is-drop');
    }).on('drop', '[data-drop]', function (e) {
        e.preventDefault();
        var ids = String(e.originalEvent.dataTransfer.getData('text/plain') || '').split(',').map(Number).filter(Boolean);
        if (!ids.length) return;
        var target = String($(this).data('drop'));
        if (target.indexOf('folder:') === 0) {
            organize(ids, 'folder', { folderId: parseInt(target.slice(7), 10) });
        } else {
            organize(ids, target === 'open' ? (view.name === 'trash' ? 'restore' : 'open') : target);
        }
    });

    // ==================== FOLDERS ====================

    var folderEdit = { id: null, then: null };

    function openFolderModal(folder, then) {
        folderEdit = { id: folder ? folder.id : null, then: then || null };
        $('#folderTitle').html('<i class="bx ' + (folder ? 'bx-folder' : 'bx-folder-plus') + ' me-2"></i>' + (folder ? 'Edit the folder' : 'New folder'));
        $('#folderName').val(folder ? folder.name : '');
        var color = folder ? folder.color : $('#folderSwatches input').first().val();
        $('#folderSwatches input').each(function () { this.checked = this.value.toLowerCase() === String(color).toLowerCase(); });
        if (!$('#folderSwatches input:checked').length) $('#folderSwatches input').first().prop('checked', true);
        $('#folderDelete').toggleClass('d-none', !folder);
        $('#folderModal').modal('show');
    }

    $('#folderModal').on('shown.bs.modal', function () { $('#folderName').trigger('focus'); });
    $('#btnNewFolder').on('click', function () { openFolderModal(null); });
    $('#viewNav').on('click', '[data-edit-folder]', function (e) {
        e.stopPropagation();
        openFolderModal(folderById(parseInt($(this).data('edit-folder'), 10)));
    });

    function saveFolder() {
        var name = $.trim($('#folderName').val());
        if (!name) { toastr.warning('Give the folder a name.'); return; }
        var $btn = $('#folderSave');
        busy($btn, 'Saving...');
        $.post(URLS.folderSave, { id: folderEdit.id || '', name: name, color: $('#folderSwatches input:checked').val() }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'The folder was not saved.'); return; }
            $('#folderModal').modal('hide');
            toastr.success(res.message);
            var then = folderEdit.then;
            if (then) then(res.data.id); else loadThreads(true);
            if (view.name === 'folder' && view.folderId === folderEdit.id) $('#listTitle').text(name);
        }).fail(function (xhr) { fail(xhr, 'The folder was not saved.'); }).always(function () { restore($btn); });
    }

    $('#folderSave').on('click', saveFolder);
    $('#folderName').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); saveFolder(); } });

    $('#folderDelete').on('click', function () {
        var f = folderById(folderEdit.id);
        if (!f) return;
        $('#folderModal').modal('hide');
        askConfirm('Delete the folder', 'Delete the folder "' + f.name + '"? Its ' + (f.count || 0) + ' conversation' + (f.count === 1 ? '' : 's') +
            ' stay in your Inbox views, just without a folder.', 'Delete folder', function () {
            $.post(URLS.folderDelete, { id: f.id }).done(function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'The folder was not deleted.'); return; }
                toastr.success(res.message);
                if (view.name === 'folder' && view.folderId === f.id) setView('inbox'); else loadThreads(true);
                if (current && current.conversation.folderId === f.id) current.conversation.folderId = null;
            }).fail(function (xhr) { fail(xhr, 'The folder was not deleted.'); });
        });
    });

    // the Folder menus: the open conversation's, and the ticked ones'
    $(document).on('click', '#folderMenu [data-folder-pick], #bulkFolderMenu [data-folder-pick]', function (e) {
        e.preventDefault();
        var ids = $(this).closest('#bulkFolderMenu').length ? selectedIds() : (currentId ? [currentId] : []);
        if (ids.length) organize(ids, 'folder', { folderId: parseInt($(this).data('folder-pick'), 10) });
    });

    $(document).on('click', '#folderMenu [data-folder-new], #bulkFolderMenu [data-folder-new]', function (e) {
        e.preventDefault();
        var ids = $(this).closest('#bulkFolderMenu').length ? selectedIds() : (currentId ? [currentId] : []);
        openFolderModal(null, function (folderId) {
            if (ids.length) organize(ids, 'folder', { folderId: folderId }); else loadThreads(true);
        });
    });

    // ==================== ONE CONVERSATION ====================

    function draftKey(id) { return 'lf-inbox-draft-' + id; }

    function saveDraft() {
        if (!currentId || !current) return;
        try {
            var body = $('#replyBody').val(), subject = $('#replySubject').val(), cc = $('#replyCc').val();
            if ((body.trim() === '' || body === initialBody(current)) && !cc.trim()) {
                localStorage.removeItem(draftKey(currentId));
            } else {
                localStorage.setItem(draftKey(currentId), JSON.stringify({ subject: subject, body: body, cc: cc }));
            }
        } catch (e) { /* private browsing */ }
    }

    function initialBody(d) {
        return d.compose.signature ? '\n\n' + d.compose.signature : '';
    }

    function clearPane() {
        current = null;
        currentId = null;
        otherOpen = null;
        $('#threadHeader, #otherHeader, #composer, #cannotReply').addClass('d-none');
        $('#threadMessages').html('<div class="empty-state"><i class="bx bx-conversation"></i><p class="text-dark mt-2 mb-1">No conversation selected.</p>' +
            '<small class="text-secondary">Pick one on the left, or write a new email.</small></div>');
        try { history.replaceState(null, '', location.pathname); } catch (e) { /* ignore */ }
    }

    function openConversation(id, keepDraft) {
        if (!id) return $.Deferred().resolve().promise();
        if (!keepDraft) saveDraft();
        currentId = id;
        otherOpen = null;
        $('.thread-item').removeClass('is-active');
        $('.thread-item[data-id="' + id + '"]').addClass('is-active');
        try { history.replaceState(null, '', '?c=' + id); } catch (e) { /* ignore */ }

        if (!keepDraft) {
            $('#threadMessages').html('<div class="empty-state"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mt-2 mb-0">Loading...</p></div>');
        }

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

    function renderStar() {
        var on = current && current.conversation.starred;
        $('#btnStar').toggleClass('text-warning', !!on).attr('title', on ? 'Starred: click to unstar' : 'Star it')
            .find('i').attr('class', 'bx ' + (on ? 'bxs-star' : 'bx-star'));
    }

    function renderConversation(d, keepDraft) {
        var c = d.conversation, lead = d.lead, compose = d.compose;

        $('#otherHeader').addClass('d-none');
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
        if (c.trashed) {
            chips += '<span class="badge bg-secondary text-white src-chip"><i class="bx bx-trash me-1"></i>In the Trash</span>';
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

        renderStar();
        markCurrentFolder();
        $('#btnDone').toggleClass('d-none', c.status !== 'open' || c.trashed);
        $('#btnReopen').toggleClass('d-none', c.status === 'open' || c.trashed);
        $('#btnTrash').toggleClass('d-none', c.trashed);
        $('#btnRestore, #btnForget').toggleClass('d-none', !c.trashed);
        $('#btnMove').toggleClass('d-none', c.trashed);

        var notice = '';
        if (c.note) {
            notice += '<div class="alert alert-light border py-2 mb-2 text-dark" style="font-size:12.5px;"><i class="bx bx-note me-1"></i>' + esc(c.note) + '</div>';
        }
        if (c.status === 'moved') {
            notice += '<div class="alert alert-info py-2 mb-2 text-dark" style="font-size:12.5px;"><i class="bx bx-transfer-alt me-1"></i>Moved into the flow "' +
                esc(c.movedToFlowName || 'another flow') + '". It comes back to the Inbox if they write to this mailbox again.</div>';
        }
        if (c.trashed) {
            notice += '<div class="alert alert-light border py-2 mb-2 text-dark" style="font-size:12.5px;"><i class="bx bx-trash me-1"></i>In the Trash. ' +
                'Restore it, or delete it forever. It comes back by itself if they write again.</div>';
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
                $('#replyCc').val(draft && draft.cc ? draft.cc : '');
                $('#replyCcWrap').toggleClass('d-none', !(draft && draft.cc));
                sender = null;
                assassin = null;
                lastSpamKey = '';
                $('#senderList').html('<li class="text-secondary">Checked when you start typing.</li>');
            }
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
        var forwardLink = function (id) {
            return '<a href="#" class="msg-act" data-forward="' + esc(id) + '" title="Forward it to someone"><i class="bx bx-share"></i> Forward</a>';
        };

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
                        (e.opens ? ' &middot; <span class="text-success" title="' + esc('Last opened ' + e.openedLabel) + '"><i class="bx bx-envelope-open"></i> Opened' + (e.opens > 1 ? ' ' + e.opens + '&times;' : '') + '</span>' : '') +
                        ' &middot; ' + forwardLink(e.id) + '</span></div>' +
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
            var fwd = out && e.outKind === 'forward';
            var body = out ? e.body : (e.newPart || e.body);
            var quoted = !out && e.newPart && e.body && e.body.length > e.newPart.length + 20;
            var who = !out ? (e.fromName || e.from) : (fwd ? 'You forwarded it' : (e.outKind === 'new' ? 'You (new email)' : 'You'));
            var rest = '';

            if (fwd) {
                var at = (e.body || '').indexOf(FORWARD_MARK);
                if (at >= 0) { rest = e.body.slice(at); body = $.trim(e.body.slice(0, at)); }
            }

            html += '<div class="msg-row ' + (out ? 'is-out' : 'is-in') + (fwd ? ' is-fwd' : '') + (e.isBounce ? ' is-bounce' : '') + '"><div class="msg-bubble">' +
                '<div class="msg-meta text-secondary"><strong class="text-dark">' + esc(who) + '</strong>' +
                (out ? '' : '<span>' + esc(e.from) + '</span>') +
                (out && (fwd || e.outKind === 'new') && e.to ? '<span>to ' + esc(e.to) + '</span>' : '') +
                (e.cc ? '<span>Cc ' + esc(e.cc) + '</span>' : '') +
                '<span>' + esc(e.atLabel) + '</span>' +
                (e.isBounce ? '<span class="badge bg-warning text-dark">Bounce</span>' : '') +
                (e.unread ? '<span class="badge bg-danger">New</span>' : '') +
                (fwd ? '' : forwardLink(e.id)) + '</div>' +
                (e.subject ? '<div class="msg-subject">' + esc(e.subject) + '</div>' : '') +
                (body ? '<div class="msg-body">' + esc(body) + '</div>' : '') +
                (quoted ? '<a href="#" class="small show-quoted">Show the quoted email</a><div class="msg-quoted text-secondary d-none">' + esc(e.body) + '</div>' : '') +
                (rest ? '<a href="#" class="small show-quoted">Show the forwarded email</a><div class="msg-quoted text-secondary d-none">' + esc(rest) + '</div>' : '') +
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

    // ---- the header buttons ----

    $('#btnStar').on('click', function () {
        if (!current) return;
        var on = !current.conversation.starred;
        current.conversation.starred = on;
        renderStar();
        organize([currentId], on ? 'star' : 'unstar', null, true);
    });
    $('#btnTrash').on('click', function () { if (currentId) organize([currentId], 'trash'); });
    $('#btnRestore').on('click', function () { if (currentId) organize([currentId], 'restore'); });
    $('#btnForget').on('click', function () {
        if (!currentId || !current) return;
        var id = currentId;
        askConfirm('Delete forever', 'Delete the conversation with ' + current.lead.businessName + ' for good? Their emails stay on record with the lead, but the conversation is gone from the Inbox.',
            'Delete forever', function () { organize([id], 'forget'); });
    });

    // ==================== REPLY ====================

    function send() {
        if (!current || !current.compose.canReply) return;
        var subject = $.trim($('#replySubject').val()), body = $('#replyBody').val(), cc = $.trim($('#replyCc').val());

        if (!subject) { toastr.warning('Add a subject.'); return; }
        if (!$.trim(body.replace(current.compose.signature || '', ''))) { toastr.warning('Write your reply first.'); return; }

        var $btn = $('#btnSendReply');
        busy($btn, 'Sending...');
        $.post(URLS.reply, { conversationId: currentId, subject: subject, body: body, cc: cc }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'The reply was not sent.'); return; }
            toastr.success(res.message, 'Sent');
            try { localStorage.removeItem(draftKey(currentId)); } catch (e) { /* ignore */ }
            $('#replyBody').val('');
            $('#replyCc').val('');
            $('#replyCcWrap').addClass('d-none');
            openConversation(currentId, true).done(function () {
                $('#replyBody').val(initialBody(current));
                scoreNow();
            });
            loadThreads(true);
        }).fail(function (xhr) { fail(xhr, 'The reply was not sent.'); }).always(function () { restore($btn); });
    }

    $('#btnSendReply').on('click', send);
    $('#replyBody, #replySubject, #replyCc').on('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); send(); }
    });

    $('#replyCcToggle').on('click', function (e) {
        e.preventDefault();
        $('#replyCcWrap').toggleClass('d-none');
        if (!$('#replyCcWrap').hasClass('d-none')) $('#replyCc').trigger('focus');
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

    // ==================== NEW EMAIL ====================

    var COMPOSE_DRAFT = 'lf-inbox-compose';
    var picked = null;           // the lead picked in "To": { id, name, email, location, status }
    var suggestXhr = null, suggestTimer = null, suggestions = [], suggestAt = -1;

    function sendingBoxes() {
        return MAILBOXES.filter(function (m) { return m.smtp; });
    }

    function composeSignature() {
        var m = mailbox($('#cmpFrom').val());
        return m && m.signature ? m.signature : '';
    }

    function openCompose() {
        var boxes = sendingBoxes();
        $('#cmpFrom').html(boxes.map(function (m) {
            return '<option value="' + esc(m.key) + '">' + esc(m.name) + (m.address ? ' (' + esc(m.address) + ')' : '') + '</option>';
        }).join(''));

        var draft = null;
        try { draft = JSON.parse(localStorage.getItem(COMPOSE_DRAFT) || 'null'); } catch (e) { draft = null; }
        var start = draft && mailbox(draft.from) ? draft.from
            : (current && mailbox(current.conversation.mailbox) && mailbox(current.conversation.mailbox).smtp ? current.conversation.mailbox
            : (view.mailbox !== 'all' && mailbox(view.mailbox) && mailbox(view.mailbox).smtp ? view.mailbox : (boxes[0] ? boxes[0].key : '')));
        $('#cmpFrom').val(start);
        $('#cmpFrom').data('signature', composeSignature());
        fromNote();

        picked = draft && draft.picked ? draft.picked : null;
        $('#cmpTo').val(draft ? draft.to || '' : '');
        $('#cmpCc').val(draft ? draft.cc || '' : '');
        $('#cmpSubject').val(draft ? draft.subject || '' : '');
        $('#cmpBody').val(draft && draft.body ? draft.body : (composeSignature() ? '\n\n' + composeSignature() : ''));
        hideSuggestions();
        toNote();
        composeScore();
        $('#cmpSend').prop('disabled', !boxes.length);
        $('#composeModal').modal('show');
    }

    $('#btnCompose').on('click', openCompose);
    $('#composeModal').on('shown.bs.modal', function () {
        ($('#cmpTo').val() ? $('#cmpSubject').val() ? $('#cmpBody') : $('#cmpSubject') : $('#cmpTo')).trigger('focus');
    });

    function saveComposeDraft() {
        try {
            var body = $('#cmpBody').val(), sig = composeSignature();
            var empty = !$.trim($('#cmpTo').val()) && !$.trim($('#cmpSubject').val()) && !$.trim($('#cmpCc').val()) && (!$.trim(body) || $.trim(body) === $.trim(sig));
            if (empty) { localStorage.removeItem(COMPOSE_DRAFT); return; }
            localStorage.setItem(COMPOSE_DRAFT, JSON.stringify({ from: $('#cmpFrom').val(), to: $('#cmpTo').val(), picked: picked, cc: $('#cmpCc').val(), subject: $('#cmpSubject').val(), body: body }));
        } catch (e) { /* private browsing */ }
    }

    $('#cmpDiscard').on('click', function (e) {
        e.preventDefault();
        try { localStorage.removeItem(COMPOSE_DRAFT); } catch (err) { /* ignore */ }
        $('#composeModal').modal('hide');
        toastr.info('Draft discarded.');
    });

    // a new From: swap the signature if the message is still only the old one
    $('#cmpFrom').on('change', function () {
        var before = $(this).data('signature') || '', after = composeSignature();
        var body = $('#cmpBody').val();
        if (!$.trim(body) || $.trim(body) === $.trim(before)) {
            $('#cmpBody').val(after ? '\n\n' + after : '');
        } else if (before && body.indexOf(before) >= 0) {
            $('#cmpBody').val(body.replace(before, after));
        }
        $(this).data('signature', after);
        fromNote();
        composeScore();
        saveComposeDraft();
    });

    // Under "From": whether answers to this address will come into the Inbox.
    function fromNote() {
        var m = mailbox($('#cmpFrom').val());
        var trouble = readTrouble(m);
        if (!m) { $('#cmpFromNote').empty(); return; }
        if (trouble) {
            var where = m.key === 'main' ? '?tab=imap' : '?tab=companies';
            $('#cmpFromNote').html('<div class="alert alert-warning text-dark py-1 px-2 mb-0"><i class="bx bx-error-circle me-1"></i>' + esc(trouble) +
                '. Answers to ' + esc(m.address) + ' will not show here until it is fixed in <a class="alert-link" href="' + esc(URLS.settings + where) + '">Settings</a>.</div>');
            return;
        }
        $('#cmpFromNote').html('<span class="text-body-secondary"><i class="bx bx-check-circle text-success me-1"></i>Answers to ' + esc(m.address) +
            ' come into this Inbox (it is read every 5 minutes' + (m.checkedAt ? ', last at ' + esc(m.checkedAt) : '') + ').</span>');
    }

    function toNote() {
        var to = $.trim($('#cmpTo').val());
        if (picked && picked.email.toLowerCase() === to.toLowerCase()) {
            $('#cmpToNote').html('<i class="bx bx-user-check text-success me-1"></i><span class="text-dark">' + esc(picked.name) + '</span>' +
                (picked.location ? ' <span class="text-secondary">&middot; ' + esc(picked.location) + '</span>' : '') +
                ' <span class="badge bg-light text-dark">' + esc(STATUS_LABELS[picked.status] || picked.status) + '</span>');
        } else if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(to)) {
            $('#cmpToNote').html('<span class="text-secondary"><i class="bx bx-info-circle me-1"></i>If this address is not one of your leads, it becomes a contact when you send.</span>');
        } else {
            $('#cmpToNote').html('');
        }
    }

    function hideSuggestions() {
        suggestions = [];
        suggestAt = -1;
        $('#cmpToList').addClass('d-none').empty();
        $('#cmpTo').attr('aria-expanded', 'false');
    }

    function showSuggestions(list) {
        suggestions = list;
        suggestAt = -1;
        if (!list.length) { hideSuggestions(); return; }
        $('#cmpToList').removeClass('d-none').html(list.map(function (c, i) {
            return '<div class="list-group-item" role="option" data-at="' + i + '"><div class="text-dark fw-semibold">' + esc(c.name) + '</div>' +
                '<div class="text-secondary small">' + esc(c.email) + (c.location ? ' &middot; ' + esc(c.location) : '') + '</div></div>';
        }).join(''));
        $('#cmpTo').attr('aria-expanded', 'true');
    }

    function pick(i) {
        var c = suggestions[i];
        if (!c) return;
        picked = c;
        $('#cmpTo').val(c.email);
        hideSuggestions();
        toNote();
        saveComposeDraft();
        $('#cmpSubject').trigger('focus');
    }

    $('#cmpTo').on('input', function () {
        var q = $.trim($(this).val());
        if (picked && picked.email.toLowerCase() !== q.toLowerCase()) picked = null;
        toNote();
        saveComposeDraft();
        clearTimeout(suggestTimer);
        if (q.length < 2) { hideSuggestions(); return; }
        suggestTimer = setTimeout(function () {
            if (suggestXhr) suggestXhr.abort();
            suggestXhr = $.get(URLS.contacts, { q: q }).done(function (res) {
                if (res && res.success && $.trim($('#cmpTo').val()) === q) showSuggestions(res.data.contacts || []);
            }).always(function () { suggestXhr = null; });
        }, 250);
    });

    $('#cmpTo').on('keydown', function (e) {
        if (!suggestions.length) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            suggestAt = (suggestAt + (e.key === 'ArrowDown' ? 1 : -1) + suggestions.length) % suggestions.length;
            $('#cmpToList .list-group-item').removeClass('is-hover').eq(suggestAt).addClass('is-hover');
        } else if (e.key === 'Enter' && suggestAt >= 0) {
            e.preventDefault();
            pick(suggestAt);
        } else if (e.key === 'Escape') {
            e.stopPropagation();
            hideSuggestions();
        }
    });

    $('#cmpToList').on('mousedown', '.list-group-item', function (e) {
        e.preventDefault();   // keep the focus in "To" until it is picked
        pick(parseInt($(this).data('at'), 10));
    });
    $('#cmpTo').on('blur', function () { setTimeout(hideSuggestions, 150); });

    function composeScore() {
        var subject = $('#cmpSubject').val() || '', text = $('#cmpBody').val() || '';
        var found = localFindings(subject, text, composeSignature());
        var score = found.reduce(function (s, f) { return s + f.points; }, 0);
        $('#cmpSpam').html('<div class="d-flex flex-wrap align-items-center gap-2"><i class="bx bx-shield-quarter text-primary"></i>' +
            '<span class="text-dark fw-semibold">Spam score ' + score.toFixed(1) + '</span>' + verdict(score)[1] +
            '<span class="text-secondary small">(quick check: 5 or more reads as spam)</span></div>' +
            (found.length ? '<ul>' + found.slice(0, 4).map(function (f) {
                return '<li class="text-dark">' + esc(f.plain) + ' <span class="text-secondary">' + esc(f.fix) + '</span></li>';
            }).join('') + '</ul>' : ''));
    }

    $('#cmpSubject, #cmpBody, #cmpCc').on('input', function () {
        composeScore();
        clearTimeout($(this).data('draftTimer'));
        $(this).data('draftTimer', setTimeout(saveComposeDraft, 500));
    });

    function sendCompose() {
        var to = $.trim($('#cmpTo').val()), subject = $.trim($('#cmpSubject').val()), body = $('#cmpBody').val();
        if (!to) { toastr.warning('Who is it to?'); $('#cmpTo').trigger('focus'); return; }
        if (!subject) { toastr.warning('Add a subject.'); $('#cmpSubject').trigger('focus'); return; }
        if (!$.trim(body.replace(composeSignature(), ''))) { toastr.warning('Write the email first.'); $('#cmpBody').trigger('focus'); return; }

        var $btn = $('#cmpSend');
        busy($btn, 'Sending...');
        $.post(URLS.compose, {
            mailbox: $('#cmpFrom').val(), to: to, toName: picked ? picked.name : '', leadId: picked ? picked.id : '',
            cc: $.trim($('#cmpCc').val()), subject: subject, body: body
        }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'The email was not sent.'); return; }
            try { localStorage.removeItem(COMPOSE_DRAFT); } catch (e) { /* ignore */ }
            $('#composeModal').modal('hide');
            toastr.success(res.message, 'Sent', { timeOut: 7000 });
            loadList(true);
            if (res.data.conversationId) openConversation(res.data.conversationId);
        }).fail(function (xhr) { fail(xhr, 'The email was not sent.'); }).always(function () { restore($btn); });
    }

    $('#cmpSend').on('click', sendCompose);
    $('#composeModal').on('keydown', 'input, textarea', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); sendCompose(); }
    });

    // ==================== FORWARD ====================

    var forwarding = null;

    $('#threadMessages').on('click', '[data-forward]', function (e) {
        e.preventDefault();
        if (!current) return;
        var id = String($(this).data('forward'));
        var entry = (current.entries || []).filter(function (x) { return x.id === id; })[0];
        if (!entry) return;
        forwarding = { conversationId: currentId, entryId: id };

        var from = entry.type === 'received' ? (entry.fromName ? entry.fromName + ' <' + entry.from + '>' : entry.from) : 'You (' + (entry.from || current.compose.fromEmail) + ')';
        $('#fwdPreview').html('<div class="text-dark fw-semibold">' + esc(entry.subject || '(no subject)') + '</div>' +
            '<div class="text-secondary mb-1">From ' + esc(from) + ' &middot; ' + esc(entry.atLabel) + '</div>' +
            '<div class="msg-body text-dark">' + esc(entry.body) + '</div>');
        $('#fwdFrom').html('<i class="bx bx-envelope me-1"></i>It goes from <strong class="text-dark">' + esc(current.compose.fromLabel) + '</strong>.');
        $('#fwdTo, #fwdCc, #fwdNote').val('');
        $('#forwardModal').modal('show');
    });

    $('#forwardModal').on('shown.bs.modal', function () { $('#fwdTo').trigger('focus'); });

    $('#fwdSend').on('click', function () {
        if (!forwarding) return;
        var to = $.trim($('#fwdTo').val());
        if (!to) { toastr.warning('Who is it to?'); $('#fwdTo').trigger('focus'); return; }
        var $btn = $(this);
        busy($btn, 'Forwarding...');
        $.post(URLS.forward, $.extend({}, forwarding, { to: to, cc: $.trim($('#fwdCc').val()), note: $('#fwdNote').val() })).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'It was not forwarded.'); return; }
            $('#forwardModal').modal('hide');
            toastr.success(res.message, 'Forwarded');
            if (currentId === forwarding.conversationId) openConversation(currentId, true);
            loadThreads(true);
        }).fail(function (xhr) { fail(xhr, 'It was not forwarded.'); }).always(function () { restore($btn); });
    });

    // ==================== OTHER MAIL ====================

    function loadOther(quiet) {
        if (listXhr) listXhr.abort();
        listXhr = $.get(URLS.other, { mailbox: view.mailbox, search: view.search }).done(function (res) {
            if (!res || !res.success) { if (!quiet) toastr.error((res && res.message) || 'Could not load the other mail.'); return; }
            if (view.name !== 'other') return;
            senders = res.data.senders || [];
            threads = [];
            var total = senders.reduce(function (n, s) { return n + s.count; }, 0);
            if (view.mailbox === 'all' && !view.search) $('[data-view-count="other"]').text(total || '');
            renderOther();
        }).fail(function (xhr) {
            if (xhr.statusText !== 'abort' && !quiet) fail(xhr, 'Could not load the other mail.');
        }).always(function () { listXhr = null; });

        return listXhr;
    }

    function renderOther() {
        $('#threadCount').text(senders.length + (senders.length === 1 ? ' sender' : ' senders'));
        var list = view.unreadOnly ? senders.filter(function (s) { return s.unreadCount > 0; }) : senders;

        if (!list.length) {
            $('#threadList').html('<div class="empty-state"><i class="bx bx-user-voice"></i><p class="text-dark mt-2 mb-1">No other mail.</p>' +
                '<small class="text-secondary">Emails from addresses that match none of your leads show here, to answer or delete.</small></div>');
            syncSelection();
            return;
        }

        $('#threadList').html(list.map(function (s) {
            var unread = s.unreadCount > 0;
            var on = otherOpen && otherOpen.key === s.key;
            return '<div class="thread-item' + (unread ? ' is-unread' : '') + (on ? ' is-active' : '') + '" role="button" tabindex="0" data-other="' + esc(s.key) + '">' +
                '<div class="thread-main">' +
                  '<div class="d-flex align-items-center justify-content-between gap-2">' +
                    '<div class="d-flex align-items-center gap-2" style="min-width:0;">' + (unread ? '<span class="unread-dot"></span>' : '') +
                      '<span class="thread-name text-truncate">' + esc(s.name) + '</span></div>' +
                    '<span class="thread-time text-secondary">' + esc(s.lastAtLabel) + '</span>' +
                  '</div>' +
                  '<div class="text-secondary small text-truncate">' + esc(s.email) + '</div>' +
                  '<div class="d-flex flex-wrap gap-1 my-1">' +
                    '<span class="badge co-chip" style="background:' + esc(s.color) + ';">' + esc(s.companyName || 'Main mailbox') + '</span>' +
                    '<span class="badge bg-light text-dark src-chip">' + s.count + ' email' + (s.count === 1 ? '' : 's') + '</span>' +
                    (s.isBounce ? '<span class="badge bg-warning text-dark src-chip">Bounce</span>' : '') +
                    (unread ? '<span class="badge bg-danger src-chip">' + s.unreadCount + ' new</span>' : '') +
                  '</div>' +
                  '<div class="thread-snippet text-secondary">' + esc(s.snippet || s.subject) + '</div>' +
                '</div>' +
            '</div>';
        }).join(''));
        syncSelection();
    }

    $('#threadList').on('click', '.thread-item[data-other]', function () {
        var key = String($(this).data('other'));
        var s = senders.filter(function (x) { return x.key === key; })[0];
        if (s) { openOther(s); bringPaneIntoView(); }
    });

    function openOther(s) {
        saveDraft();
        current = null;
        currentId = null;
        otherOpen = s;
        $('.thread-item').removeClass('is-active');
        $('.thread-item[data-other="' + s.key + '"]').addClass('is-active').removeClass('is-unread');
        try { history.replaceState(null, '', location.pathname); } catch (e) { /* ignore */ }

        $('#threadHeader, #composer, #cannotReply').addClass('d-none');
        $('#otherHeader').removeClass('d-none');
        $('#otherName').text(s.name);
        $('#otherContact').html(esc(s.email) + ' &middot; to ' + esc(s.mailboxName));
        $('#otherNote').html('<i class="bx bx-info-circle me-1"></i>This address matches none of your leads. <strong>Answer</strong> adds them to your leads as a contact ' +
            '(no flow emails them) and moves these emails into a conversation, where you reply as usual.');
        $('#btnOtherClaim').prop('disabled', false);
        $('#threadMessages').html('<div class="empty-state"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mt-2 mb-0">Loading...</p></div>');

        $.get(URLS.otherThread, { email: s.email, mailbox: s.mailbox }).done(function (res) {
            if (!res || !res.success || otherOpen !== s) return;
            var d = res.data;
            if (d.blocked) {
                $('#otherNote').html('<i class="bx bx-block me-1"></i>This address is on the do-not-email list, so it cannot be answered from here.');
                $('#btnOtherClaim').prop('disabled', true);
            }
            renderEntries(d.entries.map(function (e) { return $.extend({ type: 'received' }, e); }));
            $('#threadMessages [data-forward]').remove();   // forwarding works inside a conversation
            s.unreadCount = 0;
        }).fail(function (xhr) {
            $('#threadMessages').html('<div class="empty-state"><i class="bx bx-error-circle"></i><p class="text-dark mt-2 mb-0">' +
                esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the emails.') + '</p></div>');
        });
    }

    $('#btnOtherClaim').on('click', function () {
        if (!otherOpen) return;
        var s = otherOpen, $btn = $(this);
        busy($btn, 'Adding...');
        $.post(URLS.otherClaim, { email: s.email, mailbox: s.mailbox }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'That could not be done.'); return; }
            toastr.success(res.message);
            otherOpen = null;
            setView('inbox');
            if (res.data.conversationId) {
                openConversation(res.data.conversationId).done(function () { $('#replyBody').trigger('focus'); });
            }
        }).fail(function (xhr) { fail(xhr, 'That could not be done.'); }).always(function () { restore($btn); });
    });

    $('#btnOtherDelete').on('click', function () {
        if (!otherOpen) return;
        var s = otherOpen;
        askConfirm('Delete their emails', 'Delete the ' + s.count + ' email' + (s.count === 1 ? '' : 's') + ' from ' + s.email + ' in "Other mail"?', 'Delete', function () {
            $.post(URLS.otherDelete, { email: s.email, mailbox: s.mailbox }).done(function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'They were not deleted.'); return; }
                toastr.success(res.message);
                clearPane();
                loadOther(true);
            }).fail(function (xhr) { fail(xhr, 'They were not deleted.'); });
        });
    });

    // ==================== CHECK FOR REPLIES ====================

    $('#btnFetchNow').on('click', function () {
        var $btn = $(this);
        busy($btn, 'Checking...');
        $.post(URLS.fetch, { mailbox: view.mailbox }).done(function (res) {
            // what each mailbox saw and where its newest emails are, one line each
            var lines = (res && res.data && res.data.lines) || [];
            toastr[res && res.success ? 'success' : 'warning']([esc((res && res.message) || 'Checked.')].concat(lines.map(esc)).join('<br>'), '',
                lines.length ? { escapeHtml: false, timeOut: 20000, extendedTimeOut: 10000 } : { escapeHtml: false });
            loadList(true);
            if (currentId) openConversation(currentId, true);
        }).fail(function (xhr) { fail(xhr, 'Could not check the mailboxes.'); }).always(function () { restore($btn); });
    });

    // ==================== MISSING AN ANSWER? ====================

    var LOOK_BADGE = {
        'in': ['bg-success', 'In the Inbox'], other: ['bg-info text-white', 'In Other mail'], flow: ['bg-primary', 'Taken by a flow'],
        lead: ['bg-warning text-dark', 'Not in a conversation'], spam: ['bg-danger', 'In Spam'], elsewhere: ['bg-warning text-dark', 'Not in the folder read'],
        old: ['bg-warning text-dark', 'Too old for the check'], clash: ['bg-danger', 'Skipped'], waiting: ['bg-warning text-dark', 'Not read in yet']
    };

    function lookMail(e) {
        var b = LOOK_BADGE[e.state] || ['bg-light text-dark', e.state];
        var actions = '';
        if (e.conversationId) actions += '<button type="button" class="btn btn-sm btn-link p-0 me-3 look-open" data-id="' + e.conversationId + '">Open the conversation</button>';
        if (!e.conversationId && e.leadId) actions += '<button type="button" class="btn btn-sm btn-link p-0 me-3 look-lead" data-lead="' + e.leadId + '">Open it in the Inbox</button>';
        if (e.canBring) actions += '<button type="button" class="btn btn-sm btn-outline-primary look-bring" data-mailbox="' + esc(e.mailbox) + '" data-folder="' + esc(e.folder) +
            '" data-uid="' + esc(e.uid) + '"><i class="bx bx-download me-1"></i>Bring it in</button>';
        return '<div class="look-mail"><div class="d-flex flex-wrap align-items-center gap-2"><span class="badge ' + b[0] + '">' + esc(b[1]) + '</span>' +
            '<strong class="text-dark">' + esc(e.subject || '(no subject)') + '</strong><span class="text-secondary">' + esc(e.at) +
            (e.folderName ? ' &middot; ' + esc(e.folderName) : '') + '</span></div>' +
            '<div class="text-dark mt-1">' + esc(e.text) + '</div>' + (actions ? '<div class="mt-1">' + actions + '</div>' : '') + '</div>';
    }

    function lookRender(d) {
        var html = '';
        (d.mailboxes || []).forEach(function (m) {
            html += '<div class="look-box"><div class="text-dark"><i class="bx bx-envelope me-1"></i><strong>' + esc(m.name) + '</strong>' +
                (m.signedInAs ? ' <span class="text-secondary small">(signs in as ' + esc(m.signedInAs) + ')</span>' : '') + '</div>' +
                (m.error ? '<div class="text-danger small mt-1"><i class="bx bx-error-circle me-1"></i>Could not look: ' + esc(m.error) + '</div>' : '') +
                (m.note ? '<div class="text-dark small mt-1">' + esc(m.note) + '</div>' : '') +
                (m.emails || []).map(lookMail).join('') + '</div>';
        });
        if (!(d.mailboxes || []).length) html += '<p class="text-dark">No mailbox is set up yet.</p>';
        if ((d.leads || []).length) {
            html += '<div class="small text-dark mt-2"><strong>Leads with this address:</strong> ' + d.leads.map(function (l) {
                return esc(l.name) + ' <span class="text-secondary">(' + esc(STATUS_LABELS[l.status] || l.status) + (l.flow ? ', in the flow "' + esc(l.flow) + '"' : '') + ')</span>';
            }).join('; ') + (d.leads.length > 1 ? '. <span class="text-secondary">An answer goes to the lead whose email it answers.</span>' : '') + '</div>';
        }
        if ((d.sent || []).length) {
            html += '<div class="small text-dark mt-2"><strong>Last emails to them:</strong><ul class="mb-0 ps-3">' + d.sent.map(function (s) {
                return '<li>' + esc(s.at) + ' &middot; from <strong>' + esc(s.from || s.mailbox) + '</strong> (' + esc(s.by) + ') &middot; ' + esc(s.subject) + '</li>';
            }).join('') + '</ul><span class="text-secondary">Their answers go to the address an email came from, and are read in that mailbox.</span></div>';
        }
        $('#lookResult').html(html);
    }

    function lookRun() {
        var email = $.trim($('#lookEmail').val());
        if (!email) { toastr.warning('Type the address the answer came from.'); return; }
        var $btn = $('#lookGo');
        busy($btn, 'Looking...');
        $('#lookResult').html('<div class="text-center py-3"><i class="bx bx-loader-alt bx-spin text-secondary" style="font-size:1.6rem;"></i>' +
            '<p class="text-secondary small mb-0 mt-1">Signing in to each mailbox and searching. This can take a little while.</p></div>');
        $.post(URLS.look, { email: email, days: $('#lookDays').val() })
            .done(function (res) { if (res && res.success) lookRender(res.data); else $('#lookResult').html('<p class="text-danger">' + esc((res && res.message) || 'Could not look.') + '</p>'); })
            .fail(function (xhr) { $('#lookResult').html('<p class="text-danger">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not look.') + '</p>'); })
            .always(function () { restore($btn); });
    }

    $('#btnLook').on('click', function () {
        if (current && current.lead && current.lead.email && !$.trim($('#lookEmail').val())) $('#lookEmail').val(current.lead.email);
        $('#lookModal').modal('show');
    });
    $('#lookGo').on('click', lookRun);
    $('#lookEmail').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); lookRun(); } });

    $('#lookResult').on('click', '.look-open', function () {
        $('#lookModal').modal('hide');
        openConversation(parseInt($(this).attr('data-id'), 10));
    });
    $('#lookResult').on('click', '.look-lead', function () {
        $.post(URLS.open, { leadId: $(this).attr('data-lead') }).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not open it.'); return; }
            $('#lookModal').modal('hide');
            loadList(true);
            openConversation(res.data.conversationId);
        }).fail(function (xhr) { fail(xhr, 'Could not open it.'); });
    });
    $('#lookResult').on('click', '.look-bring', function () {
        var $btn = $(this);
        busy($btn, 'Bringing in...');
        $.post(URLS.bring, { mailbox: $btn.attr('data-mailbox'), folder: $btn.attr('data-folder'), uid: $btn.attr('data-uid') })
            .done(function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not bring it in.'); restore($btn); return; }
                toastr.success(res.message);
                $btn.closest('.look-mail').replaceWith(lookMail(res.data));
                loadList(true);
            })
            .fail(function (xhr) { fail(xhr, 'Could not bring it in.'); restore($btn); });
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

    function localFindings(subject, text, signature) {
        var out = [];
        var add = function (points, plain, fix) { out.push({ points: points, plain: plain, fix: fix }); };
        var body = text.replace(signature ? signature : '\u0000', ' ');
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
        var local = localFindings(subject, text, current.compose.signature);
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

    $('#replyBody, #replySubject, #replyCc').on('input', function () {
        scoreNow();
        scheduleServerCheck();
        clearTimeout($(this).data('draftTimer'));
        $(this).data('draftTimer', setTimeout(saveDraft, 600));
    });

    $(window).on('beforeunload', function () { saveDraft(); saveComposeDraft(); });

    // ==================== START ====================

    renderPills();
    renderNav();
    syncSelection();

    var first = loadThreads();

    if (currentId) {
        openConversation(currentId, false);
    } else if (openLeadId) {
        $.post(URLS.open, { leadId: openLeadId }).done(function (res) {
            if (res && res.success) {
                if (res.data.status && res.data.status !== 'open') setView('all');
                openConversation(res.data.conversationId);
                if (first) first.always(function () { loadThreads(true); });
            } else {
                toastr.error((res && res.message) || 'That lead has no conversation.');
            }
        }).fail(function (xhr) { fail(xhr, 'That lead has no conversation.'); });
    }

    setInterval(function () {
        if (document.hidden) return;
        // a quiet refresh keeps the ticks; a sender's emails stay where they are
        loadList(true);
    }, POLL_MS);
});
</script>
@endsection
