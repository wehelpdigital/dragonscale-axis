@extends('layouts.master')

@section('title') Email Flow @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />

<style>
/* ==================== Flow board ==================== */
.flow-board { position: relative; }

.flow-stage {
    border: 1px solid #eef0f4;
    border-radius: 12px;
    background: #fafbfd;
    padding: 14px 14px 16px;
}

.flow-stage-label {
    font-size: 12px;
    font-weight: 600;
    letter-spacing: .4px;
    text-transform: uppercase;
    color: #495057;
    margin-bottom: 12px;
}

.flow-stage-label small {
    text-transform: none;
    letter-spacing: 0;
    font-weight: 400;
    color: #6c757d;
    margin-left: 6px;
}

.flow-row {
    display: flex;
    align-items: stretch;
}

.flow-node {
    --c: #556ee6;
    position: relative;
    flex: 1 1 0;
    min-width: 0;
    background: #fff;
    border: 1px solid #e9ebf0;
    border-top: 3px solid var(--c);
    border-radius: 10px;
    padding: 12px 12px 10px;
    box-shadow: 0 1px 2px rgba(18, 38, 63, .04);
    transition: transform .2s ease, box-shadow .2s ease;
}

.flow-node:hover {
    box-shadow: 0 6px 18px rgba(18, 38, 63, .08);
}

.flow-node-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 6px;
}

.flow-node-icon {
    width: 28px;
    height: 28px;
    flex: 0 0 28px;
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: var(--c);
    background: color-mix(in srgb, var(--c) 12%, transparent);
    font-size: 16px;
}

.flow-node-title {
    font-size: 13px;
    font-weight: 600;
    color: #343a40;
    line-height: 1.2;
}

.flow-node-count {
    font-size: 26px;
    font-weight: 700;
    color: #212529;
    line-height: 1.1;
    font-variant-numeric: tabular-nums;
}

.flow-node-sub {
    font-size: 12px;
    color: #6c757d;
    margin-top: 2px;
}

.flow-node-meta {
    font-size: 12px;
    color: #495057;
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px dashed #e9ebf0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.flow-node-meta.is-wrap {
    white-space: normal;
    overflow: visible;
}

.flow-node-actions {
    margin-top: 8px;
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.flow-node-actions .btn {
    padding: 2px 8px;
    font-size: 12px;
}

.flow-node.is-off {
    opacity: .55;
}

.flow-node.is-goal {
    flex-grow: 1.6;
    background: linear-gradient(180deg, color-mix(in srgb, var(--c) 7%, #fff), #fff);
}

/* Ring + "+N" when a number goes up between polls */
.flow-node::after {
    content: '';
    position: absolute;
    inset: -1px;
    border-radius: 10px;
    pointer-events: none;
    opacity: 0;
}

.flow-node.flow-bump::after {
    animation: flow-ring 1s ease-out;
}

@keyframes flow-ring {
    0%   { opacity: .55; box-shadow: 0 0 0 0 var(--c); }
    100% { opacity: 0;   box-shadow: 0 0 0 12px var(--c); }
}

.flow-plus {
    position: absolute;
    top: -11px;
    right: 10px;
    background: var(--c);
    color: #fff;
    border-radius: 10px;
    font-size: 11px;
    font-weight: 600;
    padding: 1px 7px;
    pointer-events: none;
    animation: flow-rise 1.8s ease forwards;
}

@keyframes flow-rise {
    0%   { opacity: 0; transform: translateY(6px); }
    15%  { opacity: 1; transform: translateY(0); }
    80%  { opacity: 1; }
    100% { opacity: 0; transform: translateY(-10px); }
}

/* ==================== Connectors with moving dots ==================== */
.flow-link {
    --c: #556ee6;
    position: relative;
    flex: 0 0 52px;
    align-self: center;
    height: 2px;
    background: repeating-linear-gradient(90deg, #ced4da 0 6px, transparent 6px 12px);
}

.flow-link.has-label {
    flex-basis: 92px;
}

.flow-link-label {
    position: absolute;
    left: 50%;
    bottom: 8px;
    transform: translateX(-50%);
    width: 88px;
    text-align: center;
    font-size: 11px;
    line-height: 1.25;
    color: #6c757d;
}

.flow-link-label strong {
    color: #495057;
}

.flow-dot {
    position: absolute;
    top: 50%;
    left: 0;
    width: 8px;
    height: 8px;
    margin-top: -4px;
    border-radius: 50%;
    background: var(--c);
    box-shadow: 0 0 6px var(--c);
    animation: flow-x 2.4s linear infinite;
}

.flow-dot:nth-of-type(2) { animation-delay: .8s; }
.flow-dot:nth-of-type(3) { animation-delay: 1.6s; }

@keyframes flow-x {
    0%   { left: 0; opacity: 0; }
    15%  { opacity: 1; }
    85%  { opacity: 1; }
    100% { left: calc(100% - 8px); opacity: 0; }
}

.flow-link.is-idle .flow-dot,
.flow-down.is-idle .flow-dot {
    display: none;
}

/* Between stages */
.flow-down {
    --c: #556ee6;
    position: relative;
    width: 2px;
    height: 34px;
    margin: 0 auto;
    background: repeating-linear-gradient(180deg, #ced4da 0 6px, transparent 6px 12px);
}

.flow-down .flow-dot {
    left: 50%;
    top: 0;
    margin-left: -4px;
    margin-top: 0;
    animation-name: flow-y;
    animation-duration: 1.8s;
}

.flow-down .flow-dot:nth-of-type(2) { animation-delay: .9s; }

@keyframes flow-y {
    0%   { top: 0; opacity: 0; }
    20%  { opacity: 1; }
    80%  { opacity: 1; }
    100% { top: calc(100% - 8px); opacity: 0; }
}

/* Exits under the last stage */
.flow-exits {
    display: flex;
    flex-direction: column;
    gap: 8px;
    flex: 1 1 0;
    min-width: 0;
    justify-content: center;
}

.flow-exit {
    --c: #f1b44c;
    display: flex;
    align-items: center;
    gap: 10px;
    background: #fff;
    border: 1px solid #e9ebf0;
    border-left: 3px solid var(--c);
    border-radius: 8px;
    padding: 8px 12px;
    position: relative;
}

.flow-exit i {
    color: var(--c);
    font-size: 18px;
}

.flow-exit-count {
    margin-left: auto;
    font-weight: 700;
    color: #212529;
    font-variant-numeric: tabular-nums;
}

/* Phones and narrow tablets: everything stacks, connectors run downwards */
@media (max-width: 991.98px) {
    .flow-row { flex-direction: column; }

    .flow-link,
    .flow-link.has-label {
        flex: 0 0 40px;
        width: 2px;
        height: auto;
        background: repeating-linear-gradient(180deg, #ced4da 0 6px, transparent 6px 12px);
    }

    .flow-link-label {
        left: 14px;
        bottom: auto;
        top: 50%;
        transform: translateY(-50%);
        width: auto;
        white-space: nowrap;
        text-align: left;
    }

    .flow-dot {
        left: 50%;
        top: 0;
        margin-left: -4px;
        margin-top: 0;
        animation-name: flow-y;
    }

    .flow-exits { margin-top: 12px; }
}

@media (prefers-reduced-motion: reduce) {
    .flow-dot { animation: none; opacity: .8; left: calc(50% - 4px); }
    .flow-node.flow-bump::after, .flow-plus { animation: none; }
}

/* ==================== Sequence editor ==================== */
.step-item {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    border: 1px solid #e9ebf0;
    border-radius: 10px;
    padding: 12px;
    background: #fff;
}

.step-item.is-off { opacity: .6; }

.step-badge {
    width: 30px;
    height: 30px;
    flex: 0 0 30px;
    border-radius: 50%;
    background: #556ee6;
    color: #fff;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 13px;
}

.step-item.is-off .step-badge { background: #adb5bd; }

.step-body { min-width: 0; flex: 1 1 auto; }

.step-preview {
    font-size: 12px;
    color: #6c757d;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.step-wait {
    margin: 6px 0 6px 14px;
    padding: 6px 0 6px 22px;
    border-left: 2px dashed #ced4da;
    font-size: 12px;
    color: #495057;
}

.placeholder-btn {
    border-radius: 20px !important;
    padding: 3px 10px !important;
    font-size: 11px !important;
    line-height: 1.4 !important;
}

/* ==================== Activity + spam check ==================== */
.activity-item {
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 7px 0;
    border-bottom: 1px solid #f1f3f6;
    font-size: 13px;
}

.activity-item:last-child { border-bottom: 0; }

.activity-icon {
    width: 26px;
    height: 26px;
    flex: 0 0 26px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
}

.seed-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 10px;
    border: 1px solid #e9ebf0;
    border-radius: 8px;
    margin-bottom: 6px;
    font-size: 13px;
}

.seed-row .seed-email {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    flex: 1 1 auto;
}

.tox-tinymce-aux,
.tox-silver-sink {
    z-index: 1090 !important;
}
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') Email Flow @endslot
@endcomponent

<!-- AI Flows: when one is on, new leads go there instead of this sequence -->
<div class="alert alert-info d-flex align-items-center gap-2 d-none" id="aiFlowOnNote" role="alert">
    <i class="bx bx-git-branch fs-4"></i>
    <div class="text-dark">
        An <a href="{{ route('outreach.aiflows') }}" class="fw-semibold">AI flow</a> is on, so new leads go into it.
        People already in these emails still get their follow-ups. The sending switch, hours and daily limit below work for both.
    </div>
</div>

<!-- ==================== Status strip ==================== -->
<div class="card">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap align-items-center gap-4">
            <div class="form-check form-switch form-switch-lg mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="sendingSwitch">
                <label class="form-check-label fw-semibold text-dark" for="sendingSwitch" id="sendingLabel">Automatic sending is off</label>
            </div>
            <div>
                <small class="text-secondary d-block">Sent today</small>
                <span class="fw-semibold text-dark" id="todayText">&mdash;</span>
            </div>
            <div>
                <small class="text-secondary d-block">Slow start</small>
                <span class="fw-semibold text-dark" id="slowText">&mdash;</span>
            </div>
            <div>
                <small class="text-secondary d-block">Next email</small>
                <span class="fw-semibold text-dark" id="nextText">&mdash;</span>
            </div>
            <div class="ms-lg-auto">
                <span class="badge bg-light text-dark fs-6 fw-normal" id="reasonBadge">Loading&hellip;</span>
            </div>
        </div>
    </div>
</div>

<!-- What is still missing before sending can start -->
<div class="alert alert-warning d-none" id="setupAlert" role="alert">
    <div class="fw-semibold text-dark mb-1"><i class="bx bx-list-check me-1"></i>Before you switch sending on</div>
    <ul class="mb-0 ps-3 text-dark" id="setupList"></ul>
</div>

<!-- ==================== The flow chart ==================== -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
            <div>
                <h4 class="card-title text-dark mb-1">From a map pin to a conversation</h4>
                <p class="text-secondary mb-0 small">Everything up to the reply runs by itself. When a business replies, the emails stop and you take over in the inbox.</p>
            </div>
            <small class="text-body-secondary" id="updatedText">Updating&hellip;</small>
        </div>

        <div class="flow-board" id="flowBoard">
            <div class="flow-stage">
                <div class="flow-stage-label">1 &middot; Find &amp; check <small>runs in the background</small></div>
                <div class="flow-row" id="rowFind"></div>
            </div>
            <div class="flow-down" id="downOne"><span class="flow-dot"></span><span class="flow-dot"></span></div>
            <div class="flow-stage">
                <div class="flow-stage-label">2 &middot; Automatic emails <small>a reply, bounce or unsubscribe stops them</small></div>
                <div class="flow-row" id="rowEmails"></div>
            </div>
            <div class="flow-down" id="downTwo"><span class="flow-dot"></span><span class="flow-dot"></span></div>
            <div class="flow-stage">
                <div class="flow-stage-label">3 &middot; You take over</div>
                <div class="flow-row" id="rowEnd"></div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- ==================== Sequence editor ==================== -->
    <div class="col-xl-7">
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h4 class="card-title text-dark mb-1">Your emails</h4>
                        <p class="text-secondary small mb-0">Email 1 goes to each new lead. Each follow-up waits, then goes as a reply in the same thread, only to people who haven't answered.</p>
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" id="btnAddStep">
                        <i class="bx bx-plus me-1"></i><span id="btnAddStepText">Write Email 1</span>
                    </button>
                </div>
                <div id="stepList">
                    <div class="text-center py-4 text-secondary">Loading&hellip;</div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-5">
        <!-- ==================== Spam check ==================== -->
        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">Spam check</h4>
                <p class="text-secondary small mb-3">Sends Email 1 to your own test inboxes and looks whether it landed in Inbox or Spam. It only looks: it never opens, moves or replies to anything.</p>

                <div id="seedList"></div>

                <div class="d-flex flex-wrap gap-2 mt-2">
                    <button type="button" class="btn btn-light btn-sm" id="btnAddSeed">
                        <i class="bx bx-plus me-1"></i>Add test inbox
                    </button>
                    <button type="button" class="btn btn-success btn-sm" id="btnSpamCheck">
                        <i class="bx bx-check-shield me-1"></i>Run spam check
                    </button>
                </div>

                <div class="mt-3" id="spamResults"></div>
            </div>
        </div>

        <!-- ==================== Activity ==================== -->
        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-2">Latest activity</h4>
                <div id="activityList">
                    <div class="text-secondary small py-2">Nothing has happened yet.</div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ==================== Edit one email ==================== -->
<!-- Why addresses were held back by the Reoon check -->
<div class="modal fade" id="heldBackModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-badge-check me-1"></i>The Reoon check</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="heldBackBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="stepModal" tabindex="-1" aria-labelledby="stepModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="stepModalLabel"><i class="bx bx-envelope me-2"></i>Email 1</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="stepId">

                <div class="row g-3">
                    <div class="col-md-5">
                        <label for="stepName" class="form-label text-dark">Name <small class="text-secondary">(only you see this)</small></label>
                        <input type="text" class="form-control" id="stepName" maxlength="190" placeholder="Email 1">
                    </div>
                    <div class="col-md-4" id="stepWaitWrap">
                        <label for="stepWait" class="form-label text-dark">Wait before sending</label>
                        <div class="input-group">
                            <input type="number" class="form-control" id="stepWait" min="1" max="60" value="3">
                            <span class="input-group-text">days after the last email</span>
                        </div>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="stepActive" checked>
                            <label class="form-check-label text-dark" for="stepActive">Switched on</label>
                        </div>
                    </div>

                    <div class="col-12" id="stepSubjectWrap">
                        <label for="stepSubject" class="form-label text-dark">Subject <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="stepSubject" maxlength="500" placeholder="Quick question about {business_name}">
                    </div>
                    <div class="col-12 d-none" id="stepReplyNote">
                        <div class="alert alert-light border mb-0 text-dark small">
                            <i class="bx bx-reply me-1"></i>Follow-ups go out as a reply in the same thread, so the subject will be <strong id="stepReplySubject">Re: your Email 1 subject</strong>.
                        </div>
                    </div>

                    <div class="col-12">
                        <label class="form-label text-dark mb-1">Insert</label>
                        <div class="d-flex flex-wrap gap-1" id="placeholderButtons">
                            @foreach($placeholders as $token => $label)
                                <button type="button" class="btn btn-outline-primary placeholder-btn" data-token="{{ $token }}">{{ $label }}</button>
                            @endforeach
                            <button type="button" class="btn btn-outline-secondary placeholder-btn" data-token="{unsubscribe_link}">Unsubscribe link</button>
                        </div>
                        <small class="text-body-secondary d-block mt-1">Leave the unsubscribe link out and a small "unsubscribe here" line is added at the bottom for you. Short, plain emails land in the inbox more often than designed ones.</small>
                    </div>

                    <div class="col-12">
                        <label for="stepBody" class="form-label text-dark">Email <span class="text-danger">*</span></label>
                        <textarea id="stepBody" class="form-control"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="btnSaveStep"><i class="bx bx-save me-1"></i>Save</button>
            </div>
        </div>
    </div>
</div>

<!-- ==================== Add a test inbox ==================== -->
<div class="modal fade" id="seedModal" tabindex="-1" aria-labelledby="seedModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="seedModalLabel"><i class="bx bx-envelope-open me-2"></i>Add a test inbox</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary small">Use an inbox you own that is <strong>not</strong> your sending address, for example your personal Gmail. The spam check signs in to it only to look for the test email.</p>
                <div class="mb-3">
                    <label for="seedEmail" class="form-label text-dark">Email address <span class="text-danger">*</span></label>
                    <input type="email" class="form-control" id="seedEmail" maxlength="255" placeholder="you@gmail.com">
                </div>
                <div class="mb-3">
                    <label for="seedPassword" class="form-label text-dark">App password <span class="text-danger">*</span></label>
                    <input type="password" class="form-control" id="seedPassword" maxlength="255" autocomplete="new-password" placeholder="16 letters from Google">
                    <small class="text-body-secondary d-block mt-1">Gmail: turn on 2-Step Verification, then create one at myaccount.google.com/apppasswords. Your normal password will not work.</small>
                </div>
                <div class="row g-2">
                    <div class="col-8">
                        <label for="seedHost" class="form-label text-dark">IMAP server</label>
                        <input type="text" class="form-control" id="seedHost" value="imap.gmail.com" maxlength="255">
                    </div>
                    <div class="col-4">
                        <label for="seedPort" class="form-label text-dark">Port</label>
                        <input type="number" class="form-control" id="seedPort" value="993" min="1" max="65535">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="btnSaveSeed"><i class="bx bx-save me-1"></i>Save</button>
            </div>
        </div>
    </div>
</div>

@endsection

@section('script')
<!-- TinyMCE -->
<script src="{{ URL::asset('build/libs/tinymce/tinymce.min.js') }}"></script>
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>

<script>
$(document).ready(function() {
    toastr.options = {
        closeButton: true,
        progressBar: true,
        positionClass: "toast-top-right",
        timeOut: 3000
    };

    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var URLS = {
        data: '{{ route('outreach.flow.data') }}',
        sending: '{{ route('outreach.flow.sending') }}',
        stepSave: '{{ route('outreach.flow.stepSave') }}',
        stepDelete: '{{ route('outreach.templates.destroy') }}',
        seedsSave: '{{ route('outreach.flow.seedsSave') }}',
        spamStart: '{{ route('outreach.flow.spamcheckStart') }}',
        spamStatus: '{{ route('outreach.flow.spamcheckStatus') }}',
        inbox: '{{ route('outreach.inbox') }}',
        scraper: '{{ route('outreach.scraper') }}',
        leads: '{{ route('outreach.leads') }}',
        settings: '{{ route('outreach.settings') }}'
    };

    var POLL_MS = 15000;
    var COLORS = {
        find: '#556ee6',
        email: '#50a5f1',
        check: '#34c38f',
        ready: '#6f42c1',
        send: '#556ee6',
        goal: '#34c38f',
        noReply: '#74788d',
        bounced: '#f46a6a',
        unsub: '#f1b44c'
    };

    var state = null;          // last data payload
    var structureKey = null;   // rebuild the chart only when the steps change
    var shownCounts = {};      // what each node currently displays
    var spamTimer = null;
    var editorReady = false;
    var pendingBody = '';
    var lastFocused = 'body';

    // ==================== helpers ====================

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function fmt(n) {
        return Number(n || 0).toLocaleString();
    }

    function plain(html) {
        return $('<div>').html(html || '').text().replace(/\s+/g, ' ').trim();
    }

    function errorText(xhr, fallback) {
        return (xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback;
    }

    function nodeHtml(o) {
        return '<div class="flow-node' + (o.goal ? ' is-goal' : '') + (o.off ? ' is-off' : '') + '" data-key="' + o.key + '" style="--c:' + o.color + '">' +
            '<div class="flow-node-head">' +
                '<span class="flow-node-icon"><i class="bx ' + o.icon + '"></i></span>' +
                '<span class="flow-node-title">' + esc(o.title) + '</span>' +
            '</div>' +
            '<div class="flow-node-count" data-count-for="' + o.key + '">0</div>' +
            '<div class="flow-node-sub" data-sub-for="' + o.key + '">' + esc(o.sub || '') + '</div>' +
            (o.meta ? '<div class="flow-node-meta" title="' + esc(o.meta) + '">' + esc(o.meta) + '</div>' : '') +
            (o.actions ? '<div class="flow-node-actions">' + o.actions + '</div>' : '') +
        '</div>';
    }

    function linkHtml(key, color, label) {
        return '<div class="flow-link' + (label !== null ? ' has-label' : '') + '" data-link="' + key + '" style="--c:' + color + '">' +
            '<span class="flow-dot"></span><span class="flow-dot"></span><span class="flow-dot"></span>' +
            (label !== null ? '<span class="flow-link-label" data-label-for="' + key + '">' + label + '</span>' : '') +
        '</div>';
    }

    function exitHtml(key, color, icon, label) {
        return '<div class="flow-exit" data-key="' + key + '" style="--c:' + color + '">' +
            '<i class="bx ' + icon + '"></i><span class="text-dark small">' + esc(label) + '</span>' +
            '<span class="flow-exit-count" data-count-for="' + key + '">0</span>' +
        '</div>';
    }

    function enabledSteps() {
        return (state.steps || []).filter(function(step) { return step.step !== null; })
            .sort(function(a, b) { return a.step - b.step; });
    }

    function stepTitle(stepNumber) {
        return stepNumber === 1 ? 'Email 1' : 'Follow-up ' + (stepNumber - 1);
    }

    // ==================== chart: build once, then update in place ====================

    function buildChart() {
        var c = state.counts;
        var steps = enabledSteps();

        // Row 1 - find & check
        var find = '';
        find += nodeHtml({ key: 'leads', color: COLORS.find, icon: 'bx-map-pin', title: 'Find businesses', sub: 'found on Google Maps',
            actions: '<a class="btn btn-light" href="' + URLS.scraper + '">Find more</a>' });
        find += linkHtml('l1', COLORS.find, null);
        find += nodeHtml({ key: 'withEmail', color: COLORS.email, icon: 'bx-search-alt', title: 'Find their email', sub: 'have an email address',
            actions: '<a class="btn btn-light" href="' + URLS.leads + '">See leads</a>' });
        find += linkHtml('l2', COLORS.email, null);
        find += nodeHtml({ key: 'checked', color: COLORS.check, icon: 'bx-badge-check', title: 'Check the email', sub: c.requireVerified ? 'passed the Reoon check' : 'passed (not required)',
            meta: ' ', actions: '<button type="button" class="btn btn-light" id="btnHeldBack">Details</button>' });
        find += linkHtml('l3', COLORS.check, null);
        find += nodeHtml({ key: 'ready', color: COLORS.ready, icon: 'bx-time', title: 'Ready to email', sub: 'waiting for Email 1' });
        $('#rowFind').html(find);

        // Row 2 - the sequence
        var emails = '';
        if (steps.length === 0) {
            emails = '<div class="flex-grow-1 text-center py-4">' +
                '<i class="bx bx-envelope text-secondary" style="font-size:2.2rem"></i>' +
                '<p class="text-dark mt-2 mb-1">No emails written yet.</p>' +
                '<button type="button" class="btn btn-primary btn-sm js-add-step"><i class="bx bx-plus me-1"></i>Write Email 1</button>' +
            '</div>';
        } else {
            steps.forEach(function(step, i) {
                if (i > 0) {
                    emails += linkHtml('w' + step.step, COLORS.send, '');
                }
                emails += nodeHtml({
                    key: 'step' + step.step,
                    color: COLORS.send,
                    icon: i === 0 ? 'bx-paper-plane' : 'bx-reply',
                    title: stepTitle(step.step),
                    sub: 'sent',
                    meta: step.name,
                    actions: '<button type="button" class="btn btn-light js-edit-step" data-id="' + step.id + '"><i class="bx bx-edit-alt me-1"></i>Edit</button>'
                });
            });
        }
        $('#rowEmails').html(emails);

        // Row 3 - the reply, and the ways out
        var end = '';
        end += nodeHtml({ key: 'replied', color: COLORS.goal, icon: 'bx-conversation', title: 'Replied: your turn', sub: 'businesses replied', goal: true,
            actions: '<a class="btn btn-success" href="' + URLS.inbox + '"><i class="bx bx-envelope-open me-1"></i>Open inbox <span class="badge bg-light text-dark ms-1 d-none" data-unread></span></a>' });
        end += linkHtml('lx', COLORS.noReply, null);
        end += '<div class="flow-exits">' +
            exitHtml('noReply', COLORS.noReply, 'bx-moon', 'No reply after the last email') +
            exitHtml('bounced', COLORS.bounced, 'bx-error-circle', 'Bounced (bad address)') +
            exitHtml('unsubscribed', COLORS.unsub, 'bx-block', 'Unsubscribed') +
        '</div>';
        $('#rowEnd').html(end);

        shownCounts = {};
    }

    function setCount(key, value, isFirstPaint) {
        var $el = $('[data-count-for="' + key + '"]');
        if (!$el.length) { return; }

        var from = shownCounts[key];
        shownCounts[key] = value;

        if (from === undefined || isFirstPaint) {
            $el.text(fmt(value));
            return;
        }

        if (value === from) { return; }

        // Count up/down smoothly
        var start = null;
        var duration = 700;
        function frame(ts) {
            if (start === null) { start = ts; }
            var t = Math.min(1, (ts - start) / duration);
            $el.text(fmt(Math.round(from + (value - from) * t)));
            if (t < 1) { window.requestAnimationFrame(frame); }
        }
        window.requestAnimationFrame(frame);
        // Browsers pause animation frames in background tabs; always land on the number.
        setTimeout(function() {
            if (shownCounts[key] === value) { $el.text(fmt(value)); }
        }, duration + 100);

        if (value > from) {
            var $node = $el.closest('.flow-node, .flow-exit');
            $node.removeClass('flow-bump');
            void $node[0].offsetWidth; // restart the ring animation
            $node.addClass('flow-bump');
            $node.find('.flow-plus').remove();
            $node.append('<span class="flow-plus">+' + fmt(value - from) + '</span>');
            setTimeout(function() { $node.removeClass('flow-bump').find('.flow-plus').remove(); }, 1900);
        }
    }

    function updateChart(isFirstPaint) {
        var c = state.counts;
        var s = state.status;
        var steps = enabledSteps();

        setCount('leads', c.leads, isFirstPaint);
        setCount('withEmail', c.withEmail, isFirstPaint);
        setCount('checked', c.checked, isFirstPaint);
        renderVerify();
        setCount('ready', c.ready, isFirstPaint);

        steps.forEach(function(step, i) {
            setCount('step' + step.step, c.reached[i] || 0, isFirstPaint);
            if (i > 0) {
                var waiting = c.waitingAfter[i - 1] || 0;
                $('[data-label-for="w' + step.step + '"]').html(
                    'waits <strong>' + step.waitDays + ' day' + (step.waitDays === 1 ? '' : 's') + '</strong>' +
                    (waiting > 0 ? '<br>' + fmt(waiting) + ' waiting' : '')
                );
            }
        });

        setCount('replied', c.replied, isFirstPaint);
        $('[data-sub-for="replied"]').text(c.interested > 0 ? 'replied, ' + fmt(c.interested) + ' interested' : 'businesses replied');
        var $unread = $('[data-unread]');
        if (c.unread > 0) { $unread.text(fmt(c.unread) + ' new').removeClass('d-none'); } else { $unread.addClass('d-none'); }

        setCount('noReply', c.noReply, isFirstPaint);
        setCount('bounced', c.bounced, isFirstPaint);
        setCount('unsubscribed', c.unsubscribed, isFirstPaint);

        // Dots move in row 1 always (finding runs on its own schedule); the email
        // rows only move while automatic sending is on.
        $('#rowFind .flow-link').toggleClass('is-idle', c.leads === 0);
        $('#downOne').toggleClass('is-idle', !s.enabled || c.ready === 0);
        $('#rowEmails .flow-link').toggleClass('is-idle', !s.enabled);
        $('#downTwo').toggleClass('is-idle', !s.enabled || c.sentTotal === 0);
        $('#rowEnd .flow-link').toggleClass('is-idle', !s.enabled || c.sentTotal === 0);
    }

    // ==================== status strip, setup list ====================

    // ==================== the Reoon check ====================

    var VERDICT_WORDS = {
        invalid: 'Not a real mailbox', catch_all: 'Catch-all (server accepts anything, mailbox unproven)', role_account: 'Role address (info@, sales@...)',
        disposable: 'Throwaway domain', disabled: 'Mailbox switched off', inbox_full: 'Inbox full', spamtrap: 'Spam trap (never send)', unknown: 'The server would not say'
    };

    function renderVerify() {
        var v = state.verify || {};
        var $meta = $('.flow-node[data-key="checked"] .flow-node-meta');
        var text, cls = '';
        if (!v.enabled) {
            text = 'Checking is switched off in Settings';
            cls = 'text-warning';
        } else if (!v.configured) {
            text = 'No Reoon key found (REOON_API)';
            cls = 'text-danger';
        } else if (v.paused) {
            text = 'Paused until ' + v.pausedUntil + ': ' + v.paused;
            cls = 'text-danger is-wrap';
        } else {
            var parts = [];
            parts.push(Number(v.waiting || 0).toLocaleString() + (v.waiting ? ' being checked' : ' waiting'));
            if (v.heldTotal) parts.push(Number(v.heldTotal).toLocaleString() + ' held back');
            if (v.credits !== null && v.credits !== undefined) parts.push(Number(v.credits).toLocaleString() + ' credits left');
            text = parts.join(' · ');
            if (v.credits !== null && v.credits !== undefined && v.credits < Math.max(50, v.waiting || 0)) cls = 'text-warning';
        }
        var title = text + (v.creditsError ? ' (credits: ' + v.creditsError + ')' : '') + (v.lastCheckedAt ? ' · last check ' + v.lastCheckedAt : '')
            + (v.keySource === 'environment' ? ' · key from REOON_API' : v.keySource === 'settings' ? ' · key from Settings' : '');
        $meta.attr('class', 'flow-node-meta ' + cls).attr('title', title).text(text);
    }

    $(document).on('click', '#btnHeldBack', function() {
        var v = (state && state.verify) || {};
        var held = v.held || {};
        var keys = Object.keys(held);
        var rows = keys.length ? keys.map(function(k) {
            return '<tr><td class="text-dark">' + esc(VERDICT_WORDS[k] || k) + '</td><td class="text-end text-dark">' + Number(held[k]).toLocaleString() + '</td></tr>';
        }).join('') : '<tr><td class="text-secondary" colspan="2">Nothing held back yet.</td></tr>';
        var html = '<p class="text-dark small mb-2">Only addresses Reoon calls <strong>safe</strong> get emails. These were checked and held back, so they never cost you a bounce:</p>' +
            '<table class="table table-sm mb-2">' + rows + '</table>' +
            (v.failed ? '<p class="small text-secondary mb-1">' + Number(v.failed).toLocaleString() + ' could not be checked after 3 tries (their mail server kept timing out).</p>' : '') +
            (v.paused ? '<div class="alert alert-warning py-2 small text-dark mb-2"><strong>Paused until ' + esc(v.pausedUntil) + ':</strong> ' + esc(v.paused) + '<br>It starts again by itself.</div>' : '') +
            ((v.problems || []).length ? '<p class="text-dark small fw-semibold mb-1">Recent problems (these addresses are tried again)</p><ul class="small text-dark ps-3 mb-2">' +
                v.problems.map(function(p) { return '<li>' + esc(p.error) + ' <span class="text-secondary">(' + Number(p.n).toLocaleString() + ')</span></li>'; }).join('') + '</ul>' : '') +
            '<p class="small text-secondary mb-0">Mode: ' + esc(v.mode || 'power') + '. New addresses are checked every minute, a few at a time.</p>';
        $('#heldBackBody').html(html);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('heldBackModal')).show();
    });

    function renderStatus() {
        var s = state.status;
        var setup = state.setup;

        $('#sendingSwitch').prop('checked', s.enabled);
        $('#sendingLabel').text(s.enabled ? 'Automatic sending is on' : 'Automatic sending is off');
        $('#todayText').text(fmt(s.sentToday) + ' of ' + fmt(s.cap) + (s.cap < s.fullCap ? ' (slow start)' : ''));

        if (!s.slowStart) {
            $('#slowText').text('Off');
        } else if (!s.slowStartBegun) {
            $('#slowText').text('Starts with your first email (' + fmt(s.cap) + ' a day)');
        } else if (s.slowStartDay >= s.slowStartFullDay) {
            $('#slowText').text('Done: up to ' + fmt(s.fullCap) + ' a day');
        } else {
            $('#slowText').text('Day ' + s.slowStartDay + ' of ' + s.slowStartFullDay + ' (full ' + fmt(s.fullCap) + ' a day)');
        }

        $('#nextText').text(s.enabled ? (s.allowed ? 'Within a few minutes' : (s.nextAt || '—')) : '—');

        var badge = $('#reasonBadge').removeClass('bg-success bg-warning bg-light bg-secondary text-dark text-white');
        if (!s.enabled) {
            badge.addClass('bg-light text-dark').text('Sending is off');
        } else if (s.allowed) {
            badge.addClass('bg-success text-white').text('Sending now');
        } else {
            badge.addClass('bg-warning text-dark').text(s.reason);
        }

        var missing = [];
        if (!setup.saved || !setup.smtp) {
            missing.push('Add your sending email (SMTP) in <a href="' + URLS.settings + '">Settings</a>.');
        }
        if (!setup.imap) {
            missing.push('Add your inbox (IMAP) in <a href="' + URLS.settings + '">Settings</a>, so replies are seen and stop the follow-ups.');
        }
        if (!setup.hasEmail1 && !setup.aiFlowOn) {
            missing.push('Write Email 1 below.');
        }
        $('#aiFlowOnNote').toggleClass('d-none', !setup.aiFlowOn);
        if (state.verify && state.verify.enabled && !state.verify.configured) {
            missing.push('Add the Reoon key: set <code>REOON_API</code> in the Laravel Cloud environment (or save a key in <a href="' + URLS.settings + '">Settings</a>), so every email is checked before it is sent.');
        }
        if (setup.seeds.length === 0) {
            missing.push('Optional but smart: add a test inbox and run a spam check first.');
        }

        if (missing.length && !s.enabled) {
            $('#setupList').html(missing.map(function(m) { return '<li>' + m + '</li>'; }).join(''));
            $('#setupAlert').removeClass('d-none');
        } else {
            $('#setupAlert').addClass('d-none');
        }
    }

    // ==================== sequence editor list ====================

    function renderSteps() {
        var steps = state.steps || [];
        var on = enabledSteps();
        var off = steps.filter(function(step) { return step.step === null; });

        $('#btnAddStepText').text(on.length === 0 ? 'Write Email 1' : 'Add follow-up');

        if (steps.length === 0) {
            $('#stepList').html(
                '<div class="text-center py-4">' +
                    '<i class="bx bx-envelope text-secondary" style="font-size:2.5rem"></i>' +
                    '<p class="text-dark mt-2 mb-1">No emails yet.</p>' +
                    '<small class="text-secondary">Write Email 1, then add one or two short follow-ups.</small>' +
                '</div>'
            );
            return;
        }

        var html = '';
        on.forEach(function(step, i) {
            if (i > 0) {
                html += '<div class="step-wait"><i class="bx bx-time-five me-1"></i>Waits <strong>' + step.waitDays + ' day' + (step.waitDays === 1 ? '' : 's') + '</strong>, then sends only if they haven\'t replied.</div>';
            }
            html += stepItemHtml(step, String(step.step), stepTitle(step.step));
        });

        if (off.length) {
            html += '<div class="text-secondary small fw-semibold mt-3 mb-2">Switched off (not sent)</div>';
            off.forEach(function(step) {
                html += '<div class="mb-2">' + stepItemHtml(step, '&ndash;', step.name, true) + '</div>';
            });
        }

        $('#stepList').html(html);
    }

    function stepItemHtml(step, badge, title, isOff) {
        var subject = step.step === 1 ? step.subjectTemplate : 'Re: ' + firstSubject();
        return '<div class="step-item' + (isOff ? ' is-off' : '') + '">' +
            '<span class="step-badge">' + badge + '</span>' +
            '<div class="step-body">' +
                '<div class="d-flex flex-wrap justify-content-between gap-1">' +
                    '<strong class="text-dark">' + esc(title) + '</strong>' +
                    '<small class="text-secondary">' + esc(step.name) + ' &middot; sent ' + fmt(step.timesUsed) + '&times;</small>' +
                '</div>' +
                '<div class="small text-dark text-truncate">' + esc(subject) + '</div>' +
                '<div class="step-preview">' + esc(plain(step.bodyTemplate).slice(0, 160)) + '</div>' +
            '</div>' +
            '<div class="d-flex flex-column gap-1">' +
                '<button type="button" class="btn btn-light btn-sm js-edit-step" data-id="' + step.id + '"><i class="bx bx-edit-alt"></i><span class="d-none d-sm-inline ms-1">Edit</span></button>' +
                '<button type="button" class="btn btn-light btn-sm text-danger js-delete-step" data-id="' + step.id + '" data-name="' + esc(step.name) + '"><i class="bx bx-trash"></i></button>' +
            '</div>' +
        '</div>';
    }

    function firstSubject() {
        var first = enabledSteps()[0];
        return first ? first.subjectTemplate : 'your Email 1 subject';
    }

    // ==================== activity ====================

    function renderActivity() {
        var items = state.activity || [];
        if (!items.length) {
            $('#activityList').html('<div class="text-secondary small py-2">Nothing has happened yet.</div>');
            return;
        }

        var looks = {
            email1: { icon: 'bx-paper-plane', bg: 'bg-primary', text: 'Email 1 sent to ' },
            followup: { icon: 'bx-reply', bg: 'bg-info', text: 'Follow-up sent to ' },
            reply: { icon: 'bx-conversation', bg: 'bg-success', text: '' }
        };

        $('#activityList').html(items.map(function(item) {
            var look = looks[item.type] || looks.email1;
            var line = item.type === 'reply'
                ? '<strong class="text-dark">' + esc(item.name) + '</strong> <span class="text-dark">replied</span>'
                : '<span class="text-dark">' + look.text + '</span><strong class="text-dark">' + esc(item.name) + '</strong>';
            return '<div class="activity-item">' +
                '<span class="activity-icon ' + look.bg + ' text-white"><i class="bx ' + look.icon + '"></i></span>' +
                '<div class="flex-grow-1 text-truncate">' + line + '</div>' +
                '<small class="text-secondary text-nowrap">' + esc(item.when) + '</small>' +
            '</div>';
        }).join(''));
    }

    // ==================== spam check ====================

    function renderSeeds() {
        var seeds = state.setup.seeds || [];
        if (!seeds.length) {
            $('#seedList').html('<div class="text-secondary small mb-2">No test inbox yet. Add your personal Gmail (not your sending address).</div>');
            return;
        }

        $('#seedList').html(seeds.map(function(seed) {
            return '<div class="seed-row">' +
                '<i class="bx bx-envelope text-primary"></i>' +
                '<span class="seed-email text-dark" title="' + esc(seed.email) + '">' + esc(seed.email) + '</span>' +
                '<small class="text-secondary d-none d-sm-inline">' + esc(seed.host) + '</small>' +
                '<button type="button" class="btn btn-link btn-sm text-danger p-0 js-remove-seed" data-email="' + esc(seed.email) + '">Remove</button>' +
            '</div>';
        }).join(''));
    }

    function renderSpamResult(test) {
        if (!test) {
            $('#spamResults').html('');
            return;
        }

        var looks = {
            waiting: '<span class="badge bg-light text-dark"><i class="bx bx-loader-alt bx-spin me-1"></i>Looking&hellip;</span>',
            inbox: '<span class="badge bg-success">Inbox</span>',
            spam: '<span class="badge bg-danger">Spam</span>',
            missing: '<span class="badge bg-warning text-dark">Didn\'t arrive</span>',
            error: '<span class="badge bg-secondary">Couldn\'t check</span>'
        };

        var summary = test.status === 'checking'
            ? 'Checking where it landed&hellip;'
            : (test.total > 0 && test.inbox === test.total
                ? '<span class="text-success fw-semibold">All in the inbox.</span>'
                : '<span class="text-dark fw-semibold">' + test.inbox + ' of ' + test.total + ' in the inbox.</span>');

        var rows = (test.results || []).map(function(row) {
            return '<div class="d-flex align-items-center gap-2 py-1">' +
                '<span class="text-dark small text-truncate flex-grow-1">' + esc(row.email) + '</span>' +
                (looks[row.result] || looks.error) +
            '</div>' +
            (row.detail ? '<div class="small text-secondary mb-1">' + esc(row.detail) + '</div>' : '');
        }).join('');

        $('#spamResults').html(
            '<div class="border rounded p-2">' +
                '<div class="small mb-1">' + summary + ' <span class="text-secondary">(' + esc(test.sentAt || '') + ')</span></div>' +
                rows +
                (test.status !== 'checking' && test.inbox < test.total
                    ? '<div class="small text-secondary mt-1">Spam? Check that the subject and links look normal, cut images and long signatures, and try again.</div>'
                    : '') +
            '</div>'
        );

        clearTimeout(spamTimer);
        if (test.status === 'checking') {
            spamTimer = setTimeout(function() { pollSpam(test.id); }, 8000);
        }
    }

    function pollSpam(id) {
        $.get(URLS.spamStatus, { id: id }).done(function(res) {
            if (res.success) { renderSpamResult(res.data); }
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not check the test inboxes.'));
        });
    }

    function saveSeeds(list, done) {
        $.ajax({ url: URLS.seedsSave, type: 'POST', data: { seeds: list } })
            .done(function(res) {
                toastr.success(res.message || 'Saved.');
                if (done) { done(); }
                loadData();
            })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not save the test inboxes.')); });
    }

    // ==================== editor ====================

    function bootEditor() {
        if (editorReady) {
            var editor = tinymce.get('stepBody');
            if (editor) { editor.setContent(pendingBody || ''); }
            return;
        }

        editorReady = true;
        tinymce.init({
            selector: '#stepBody',
            height: 340,
            menubar: false,
            plugins: ['autolink', 'lists', 'link', 'code', 'wordcount'],
            toolbar: 'undo redo | bold italic | bullist numlist | link | removeformat code',
            content_style: 'body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; font-size: 14px; color: #212529; }',
            branding: false,
            promotion: false,
            relative_urls: false,
            remove_script_host: false,
            convert_urls: false,
            setup: function(editor) {
                editor.on('focus', function() { lastFocused = 'body'; });
            },
            init_instance_callback: function(editor) {
                editor.setContent(pendingBody || '');
            }
        });
    }

    function editorContent() {
        var editor = tinymce.get('stepBody');
        return editor ? editor.getContent() : $('#stepBody').val();
    }

    $(document).on('focusin', function(e) {
        if ($(e.target).closest('.tox-tinymce-aux, .tox-dialog, .tox-silver-sink').length) {
            e.stopImmediatePropagation();
        }
    });

    $('#stepSubject').on('focus', function() { lastFocused = 'subject'; });

    $('#placeholderButtons').on('click', '.placeholder-btn', function() {
        var token = $(this).data('token');
        if (lastFocused === 'subject' && !$('#stepSubjectWrap').hasClass('d-none') && token !== '{unsubscribe_link}') {
            var input = document.getElementById('stepSubject');
            var pos = input.selectionStart || input.value.length;
            input.value = input.value.slice(0, pos) + token + input.value.slice(pos);
            input.focus();
            return;
        }
        var editor = tinymce.get('stepBody');
        if (editor) {
            editor.insertContent(token === '{unsubscribe_link}' ? '<a href="{unsubscribe_link}">unsubscribe</a>' : token);
            editor.focus();
        }
    });

    function openStep(step) {
        var on = enabledSteps();
        var isFirst = step ? (on.length === 0 || (on[0] && on[0].id === step.id)) : on.length === 0;
        var position = step && step.step ? step.step : (isFirst ? 1 : on.length + 1);

        $('#stepId').val(step ? step.id : '');
        $('#stepName').val(step ? step.name : '').attr('placeholder', stepTitle(position));
        $('#stepWait').val(step ? step.waitDays : 3);
        $('#stepActive').prop('checked', step ? step.isActive : true);
        $('#stepSubject').val(step && isFirst ? step.subjectTemplate : '');
        $('#stepModalLabel').html('<i class="bx bx-envelope me-2"></i>' + esc(step ? stepTitle(position) + ': ' + step.name : stepTitle(position)));

        $('#stepSubjectWrap').toggleClass('d-none', !isFirst);
        $('#stepReplyNote').toggleClass('d-none', isFirst);
        $('#stepWaitWrap').toggleClass('invisible', isFirst);
        $('#stepReplySubject').text('Re: ' + firstSubject());

        pendingBody = step ? step.bodyTemplate : '';
        lastFocused = 'body';
        $('#stepModal').modal('show');
    }

    $('#stepModal').on('shown.bs.modal', bootEditor);

    $(document).on('click', '#btnAddStep, .js-add-step', function() { openStep(null); });

    $(document).on('click', '.js-edit-step', function() {
        var id = Number($(this).data('id'));
        var step = (state.steps || []).find(function(s) { return s.id === id; });
        if (step) { openStep(step); }
    });

    $('#btnSaveStep').on('click', function() {
        var $btn = $(this);
        var payload = {
            id: $('#stepId').val() || null,
            name: $('#stepName').val(),
            subjectTemplate: $('#stepSubjectWrap').hasClass('d-none') ? '' : $('#stepSubject').val(),
            bodyTemplate: editorContent(),
            waitDays: $('#stepWait').val(),
            isActive: $('#stepActive').is(':checked') ? 1 : 0
        };

        if (!plain(payload.bodyTemplate)) {
            toastr.error('Write the email first.');
            return;
        }

        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Saving');
        $.ajax({ url: URLS.stepSave, type: 'POST', data: payload })
            .done(function(res) {
                toastr.success(res.message || 'Saved.');
                $('#stepModal').modal('hide');
                loadData();
            })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not save the email.')); })
            .always(function() { $btn.prop('disabled', false).html('<i class="bx bx-save me-1"></i>Save'); });
    });

    $(document).on('click', '.js-delete-step', function() {
        var id = $(this).data('id');
        var name = $(this).data('name');
        if (!window.confirm('Delete "' + name + '"? Emails already sent stay in the inbox history.')) { return; }

        $.ajax({ url: URLS.stepDelete, type: 'POST', data: { id: id } })
            .done(function(res) { toastr.success(res.message || 'Deleted.'); loadData(); })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not delete the email.')); });
    });

    // ==================== sending switch ====================

    $('#sendingSwitch').on('change', function() {
        var $sw = $(this);
        var enable = $sw.is(':checked');

        if (enable) {
            var cap = state ? state.status.cap : 0;
            var ready = state ? state.counts.ready : 0;
            if (!window.confirm('Turn on automatic sending?\n\nEmail 1 starts going to your ' + fmt(ready) + ' ready leads, at most ' + fmt(cap) + ' today, spaced out during sending hours. Follow-ups go out by themselves.')) {
                $sw.prop('checked', false);
                return;
            }
        }

        $sw.prop('disabled', true);
        $.ajax({ url: URLS.sending, type: 'POST', data: { enabled: enable ? 1 : 0 } })
            .done(function(res) { toastr.success(res.message); loadData(); })
            .fail(function(xhr) {
                $sw.prop('checked', !enable);
                toastr.error(errorText(xhr, 'Could not change automatic sending.'));
            })
            .always(function() { $sw.prop('disabled', false); });
    });

    // ==================== test inboxes ====================

    $('#btnAddSeed').on('click', function() {
        if (state && state.setup.seeds.length >= 3) {
            toastr.info('Up to 3 test inboxes.');
            return;
        }
        $('#seedEmail').val('');
        $('#seedPassword').val('');
        $('#seedHost').val('imap.gmail.com');
        $('#seedPort').val('993');
        $('#seedModal').modal('show');
    });

    $('#btnSaveSeed').on('click', function() {
        var email = $.trim($('#seedEmail').val()).toLowerCase();
        if (!email || !$.trim($('#seedPassword').val())) {
            toastr.error('Add the email address and its app password.');
            return;
        }
        if (state && state.setup.fromEmail && email === state.setup.fromEmail.toLowerCase()) {
            toastr.error('Use a different inbox than your sending address.');
            return;
        }

        var list = (state.setup.seeds || []).filter(function(seed) { return seed.email !== email; })
            .map(function(seed) { return { email: seed.email, host: seed.host, port: seed.port }; });
        list.push({ email: email, password: $('#seedPassword').val(), host: $('#seedHost').val(), port: $('#seedPort').val() });

        saveSeeds(list, function() { $('#seedModal').modal('hide'); });
    });

    $(document).on('click', '.js-remove-seed', function() {
        var email = $(this).data('email');
        if (!window.confirm('Remove ' + email + ' as a test inbox?')) { return; }
        var list = (state.setup.seeds || []).filter(function(seed) { return seed.email !== email; })
            .map(function(seed) { return { email: seed.email, host: seed.host, port: seed.port }; });
        saveSeeds(list);
    });

    $('#btnSpamCheck').on('click', function() {
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Sending');
        $.ajax({ url: URLS.spamStart, type: 'POST' })
            .done(function(res) {
                toastr.success(res.message);
                renderSpamResult(res.data);
            })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not run the spam check.')); })
            .always(function() { $btn.prop('disabled', false).html('<i class="bx bx-check-shield me-1"></i>Run spam check'); });
    });

    // ==================== polling ====================

    function loadData() {
        $.get(URLS.data).done(function(res) {
            if (!res.success) { return; }

            var firstPaint = state === null;
            state = res.data;

            var key = JSON.stringify(enabledSteps().map(function(s) { return [s.id, s.step, s.name, s.waitDays]; }))
                + '|' + state.counts.requireVerified;

            if (key !== structureKey) {
                structureKey = key;
                buildChart();
                firstPaint = true;
            }

            updateChart(firstPaint);
            renderStatus();
            renderSteps();
            renderActivity();
            renderSeeds();

            if (state.lastTest && !spamTimer) {
                renderSpamResult(state.lastTest);
            }

            $('#updatedText').text('Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
        }).fail(function(xhr) {
            $('#updatedText').text(errorText(xhr, 'Could not update. Retrying...'));
        });
    }

    loadData();
    setInterval(function() {
        if (!document.hidden) { loadData(); }
    }, POLL_MS);
});
</script>
@endsection
