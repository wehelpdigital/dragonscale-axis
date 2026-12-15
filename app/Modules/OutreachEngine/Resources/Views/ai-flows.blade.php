@extends('layouts.master')

@section('title') Flows @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<!-- Reports tab: the shared DS AXIS chart pieces -->
<link href="{{ URL::asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />

<style>
/* ==================== Tabs + Reports ==================== */
#paneReports .axc-kpis { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); }
/* seven tiles: one row on wide screens, four and three below that */
@media (min-width: 1400px) { #paneReports .axc-kpis { grid-template-columns: repeat(7, minmax(0, 1fr)); } }
@media (min-width: 992px) and (max-width: 1399.98px) { #paneReports .axc-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
#paneReports .axc-tile-note { min-height: 2.6em; }
#reportsRoot.rpt-loading .rpt-card, #reportsRoot.rpt-loading .axc-kpis { opacity: .55; transition: opacity .15s ease; }
#reportsRoot .rpt-rate { font-size: 15px; font-weight: 500; color: var(--axc-ink2); margin-left: .4rem; }
#reportsRoot .rpt-h { font-size: 15px; font-weight: 600; }
.rpt-card .min-w-0 { min-width: 0; }
.rpt-card .axc-card-head { align-items: flex-start; }
.rpt-part-title { color: #191919; font-size: 13px; font-weight: 600; margin: 4px 0 2px; }
.rpt-table { max-height: 320px; overflow: auto; }
.rpt-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 2px 0 6px; font-size: 13px; color: #191919; }
.rpt-key { display: inline-flex; align-items: center; gap: 5px; }
.rpt-key i { font-size: 15px; color: #495057; }
.rpt-swatch { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }

/* ==================== New flow ==================== */
.aif-starter {
    display: block;
    width: 100%;
    height: 100%;
    text-align: left;
    padding: 14px 16px;
    border: 1px solid #e3e6f0;
    border-radius: 10px;
    background: #fff;
    transition: border-color .12s ease, box-shadow .12s ease;
}
.aif-starter:hover, .aif-starter:focus-visible {
    border-color: #556ee6;
    box-shadow: 0 6px 18px rgba(30, 40, 80, .12);
    outline: none;
}
.aif-starter i { font-size: 26px; color: #556ee6; }
.aif-starter.is-busy { opacity: .6; pointer-events: none; }
.aif-flow-name { font-weight: 600; }

/* ==================== Pipeline ==================== */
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
.flow-row { display: flex; align-items: stretch; }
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
}
.flow-node-head { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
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
.flow-node-title { font-size: 13px; font-weight: 600; color: #343a40; line-height: 1.2; }
.flow-node-count { font-size: 26px; font-weight: 700; color: #212529; line-height: 1.1; font-variant-numeric: tabular-nums; }
.flow-node-sub { font-size: 12px; color: #6c757d; margin-top: 2px; }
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
.flow-node-meta.is-wrap { white-space: normal; overflow: visible; }
.flow-node-actions { margin-top: 8px; display: flex; gap: 6px; flex-wrap: wrap; }
.flow-node-actions .btn { padding: 2px 8px; font-size: 12px; }
.flow-node.is-goal { flex-grow: 1.6; background: linear-gradient(180deg, color-mix(in srgb, var(--c) 7%, #fff), #fff); }
.flow-node::after { content: ''; position: absolute; inset: -1px; border-radius: 10px; pointer-events: none; opacity: 0; }
.flow-node.flow-bump::after { animation: flow-ring 1s ease-out; }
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
.flow-link {
    --c: #556ee6;
    position: relative;
    flex: 0 0 52px;
    align-self: center;
    height: 2px;
    background: repeating-linear-gradient(90deg, #ced4da 0 6px, transparent 6px 12px);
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
.flow-link.is-idle .flow-dot, .flow-down.is-idle .flow-dot { display: none; }
.flow-down {
    --c: #556ee6;
    position: relative;
    width: 2px;
    height: 34px;
    margin: 0 auto;
    background: repeating-linear-gradient(180deg, #ced4da 0 6px, transparent 6px 12px);
}
.flow-down .flow-dot { left: 50%; top: 0; margin-left: -4px; margin-top: 0; animation-name: flow-y; animation-duration: 1.8s; }
.flow-down .flow-dot:nth-of-type(2) { animation-delay: .9s; }
@keyframes flow-y {
    0%   { top: 0; opacity: 0; }
    20%  { opacity: 1; }
    80%  { opacity: 1; }
    100% { top: calc(100% - 8px); opacity: 0; }
}
.flow-exits { display: flex; flex-direction: column; gap: 8px; flex: 1 1 0; min-width: 0; justify-content: center; }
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
.flow-exit i { color: var(--c); font-size: 18px; }
.flow-exit-count { margin-left: auto; font-weight: 700; color: #212529; font-variant-numeric: tabular-nums; }
@media (max-width: 991.98px) {
    .flow-row { flex-direction: column; }
    .flow-link { flex: 0 0 40px; width: 2px; height: auto; background: repeating-linear-gradient(180deg, #ced4da 0 6px, transparent 6px 12px); }
    .flow-dot { left: 50%; top: 0; margin-left: -4px; margin-top: 0; animation-name: flow-y; }
    .flow-exits { margin-top: 12px; }
}
@media (prefers-reduced-motion: reduce) {
    .flow-dot { animation: none; opacity: .8; left: calc(50% - 4px); }
    .flow-node.flow-bump::after, .flow-plus { animation: none; }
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
.seed-row .seed-email { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1 1 auto; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') Flows @endslot
@endcomponent

@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<!-- ==================== Tabs: the flows (default) and Reports (?tab=reports) ==================== -->
<ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist" id="flowTabs">
    <li class="nav-item" role="presentation">
        <button class="nav-link {{ $tab === 'reports' ? '' : 'active' }}" id="tabFlows" data-bs-toggle="tab" data-bs-target="#paneFlows"
                type="button" role="tab" aria-controls="paneFlows" aria-selected="{{ $tab === 'reports' ? 'false' : 'true' }}">
            <i class="bx bx-git-branch me-1"></i>Flows
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link {{ $tab === 'reports' ? 'active' : '' }}" id="tabReports" data-bs-toggle="tab" data-bs-target="#paneReports"
                type="button" role="tab" aria-controls="paneReports" aria-selected="{{ $tab === 'reports' ? 'true' : 'false' }}">
            <i class="bx bx-bar-chart-alt-2 me-1"></i>Reports
        </button>
    </li>
</ul>

<div class="tab-content">
<div id="paneFlows" class="tab-pane fade {{ $tab === 'reports' ? '' : 'show active' }}" role="tabpanel" aria-labelledby="tabFlows">

<!-- ==================== Sending ==================== -->
<div class="card" id="sendingCard">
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
                <small class="text-secondary d-block">Sending hours</small>
                <span class="fw-semibold text-dark" id="hoursText">&mdash;</span>
            </div>
            <div>
                <small class="text-secondary d-block">Next email</small>
                <span class="fw-semibold text-dark" id="nextText">&mdash;</span>
            </div>
            <div class="ms-lg-auto d-flex align-items-center gap-2">
                <span class="badge bg-light text-dark fs-6 fw-normal" id="reasonBadge">Loading&hellip;</span>
                <a href="{{ route('outreach.settings') }}" class="btn btn-light btn-sm" title="Sending hours, days, daily limit, slow start and the email check">
                    <i class="bx bx-cog me-1"></i>Sending settings
                </a>
            </div>
        </div>
        <p class="text-body-secondary small mb-0 mt-2">
            One switch for every flow. Each email still goes through your sending hours, daily limit, slow start, unsubscribe link and do-not-email list.
        </p>
    </div>
</div>

<!-- What is still missing -->
<div class="alert alert-warning d-none" id="setupAlert" role="alert">
    <div class="fw-semibold text-dark mb-1"><i class="bx bx-list-check me-1"></i><span id="setupTitle">Before you switch sending on</span></div>
    <ul class="mb-0 ps-3 text-dark" id="setupList"></ul>
</div>

<!-- ==================== Flows ==================== -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-start gap-3 mb-3">
            <div class="flex-grow-1">
                <h4 class="card-title mb-1">Your flows</h4>
                <p class="text-secondary mb-0">
                    Every email Lead Finder sends comes from a flow: send an email, wait, wait for a reply,
                    let the AI read the reply and pick a path, let the AI answer, notify you.
                    A reply, bounce or unsubscribe always stops the emails.
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('outreach.aiflows.review') }}" class="btn btn-light">
                    <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                </a>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#startersModal">
                    <i class="bx bx-plus me-1"></i>New flow
                </button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="text-dark">Flow</th>
                        <th class="text-dark text-center">Steps</th>
                        <th class="text-dark text-center">In the flow</th>
                        <th class="text-dark text-center">Needs you</th>
                        <th class="text-dark text-center">Finished</th>
                        <th class="text-dark text-center">Emails sent</th>
                        <th class="text-dark">Changed</th>
                        <th class="text-dark text-end">Actions</th>
                    </tr>
                </thead>
                <tbody id="flowRows">
                    <tr><td colspan="8" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</td></tr>
                </tbody>
            </table>
        </div>
        <p class="text-body-secondary small mb-0 mt-3">
            A lead is in one flow at a time, and only leads that were never emailed go into a flow.
            Replies that ask to stop always put the address on the do-not-email list, whatever the flow says.
        </p>
    </div>
</div>

<!-- ==================== Pipeline ==================== -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
            <div>
                <h4 class="card-title text-dark mb-1">From a map pin to a conversation</h4>
                <p class="text-secondary mb-0 small">Everything up to the reply runs by itself. When a business replies, its emails stop and you take over in the inbox.</p>
            </div>
            <small class="text-body-secondary" id="updatedText">Updating&hellip;</small>
        </div>

        <div class="flow-stage">
            <div class="flow-stage-label">1 &middot; Find &amp; check <small>runs in the background</small></div>
            <div class="flow-row" id="rowFind"></div>
        </div>
        <div class="flow-down" id="downOne"><span class="flow-dot"></span><span class="flow-dot"></span></div>
        <div class="flow-stage">
            <div class="flow-stage-label">2 &middot; Your flows <small>a reply, bounce or unsubscribe stops the emails</small></div>
            <div class="flow-row" id="rowFlows"></div>
        </div>
        <div class="flow-down" id="downTwo"><span class="flow-dot"></span><span class="flow-dot"></span></div>
        <div class="flow-stage">
            <div class="flow-stage-label">3 &middot; You take over</div>
            <div class="flow-row" id="rowEnd"></div>
        </div>
    </div>
</div>

<div class="row">
    <!-- ==================== Spam check ==================== -->
    <div class="col-xl-6">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">Spam check</h4>
                <p class="text-secondary small mb-2">Sends your first email to your own test inboxes and looks whether it landed in Inbox or Spam. It only looks: it never opens, moves or replies to anything.</p>
                <p class="text-dark small mb-3" id="spamEmailText"></p>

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
    </div>

    <!-- ==================== Activity ==================== -->
    <div class="col-xl-6">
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

</div><!-- /#paneFlows -->

<!-- ==================== Reports ==================== -->
<div id="paneReports" class="tab-pane fade {{ $tab === 'reports' ? 'show active' : '' }}" role="tabpanel" aria-labelledby="tabReports">
    @include('outreach::partials._flow-reports')
</div>
</div><!-- /.tab-content -->

<!-- ==================== Modals ==================== -->

<!-- New flow -->
<div class="modal fade" id="startersModal" tabindex="-1" aria-labelledby="startersTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="startersTitle"><i class="bx bx-git-branch me-2 text-primary"></i>Start a new flow</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary">Pick a ready-made flow and change it, or start empty. It stays off until you switch it on.</p>
                <div class="row g-3">
                    @foreach($starters as $key => $starter)
                        <div class="col-md-6">
                            <button type="button" class="aif-starter" data-starter="{{ $key }}">
                                <div class="d-flex gap-3">
                                    <i class="{{ $starter['icon'] }}"></i>
                                    <div>
                                        <div class="fw-semibold text-dark mb-1">{{ $starter['name'] }}</div>
                                        <div class="text-secondary small">{{ $starter['text'] }}</div>
                                    </div>
                                </div>
                            </button>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Delete a flow -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Delete this flow?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-1">Delete <strong id="deleteName"></strong>?</p>
                <p class="text-secondary small mb-0">Leads in it leave the flow. Nothing more is sent to them from it. Emails already sent stay in your Inbox.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
            </div>
        </div>
    </div>
</div>

<!-- Switch sending on -->
<div class="modal fade" id="sendingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-power-off text-success me-2"></i>Turn on automatic sending?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-2" id="sendingModalText"></p>
                <p class="text-secondary small mb-0">You can switch it off here at any time. Nothing more goes out while it is off.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" id="confirmSending"><i class="bx bx-power-off me-1"></i>Turn on</button>
            </div>
        </div>
    </div>
</div>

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

<!-- Add a test inbox -->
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

<!-- Remove a test inbox -->
<div class="modal fade" id="removeSeedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Remove this test inbox?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-0">Remove <strong id="removeSeedEmail"></strong> as a test inbox?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmRemoveSeed">Remove</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<!-- Reports tab: ApexCharts, then the shared DS AXIS chart helpers -->
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ URL::asset('axis-charts/axis-charts.js') }}"></script>

<script>
$(document).ready(function() {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var URLS = {
        list: '{{ route('outreach.aiflows.data') }}',
        create: '{{ route('outreach.aiflows.create') }}',
        destroy: '{{ route('outreach.aiflows.destroy') }}',
        review: '{{ route('outreach.aiflows.review') }}',
        data: '{{ route('outreach.flow.data') }}',
        sending: '{{ route('outreach.flow.sending') }}',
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
        find: '#556ee6', email: '#50a5f1', check: '#34c38f', ready: '#6f42c1',
        flow: '#556ee6', sent: '#50a5f1', review: '#f46a6a',
        goal: '#34c38f', noReply: '#74788d', bounced: '#f46a6a', unsub: '#f1b44c'
    };

    var list = null;        // the flows (outreach.aiflows.data)
    var state = null;       // sending, pipeline, spam check, activity (outreach.flow.data)
    var built = null;       // rebuild the pipeline only when the Reoon requirement changes
    var shownCounts = {};
    var spamTimer = null;
    var seedToRemove = null;

    // ==================== helpers ====================

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function fmt(n) {
        return Number(n || 0).toLocaleString();
    }

    function num(n, cls) {
        return n > 0 ? '<span class="fw-semibold ' + (cls || 'text-dark') + '">' + fmt(n) + '</span>' : '<span class="text-secondary">0</span>';
    }

    function errorText(xhr, fallback) {
        return (xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback;
    }

    function nodeHtml(o) {
        return '<div class="flow-node' + (o.goal ? ' is-goal' : '') + '" data-key="' + o.key + '" style="--c:' + o.color + '">' +
            '<div class="flow-node-head">' +
                '<span class="flow-node-icon"><i class="bx ' + o.icon + '"></i></span>' +
                '<span class="flow-node-title">' + esc(o.title) + '</span>' +
            '</div>' +
            '<div class="flow-node-count" data-count-for="' + o.key + '">0</div>' +
            '<div class="flow-node-sub" data-sub-for="' + o.key + '">' + esc(o.sub || '') + '</div>' +
            (o.meta !== undefined ? '<div class="flow-node-meta" data-meta-for="' + o.key + '">' + esc(o.meta) + '</div>' : '') +
            (o.actions ? '<div class="flow-node-actions">' + o.actions + '</div>' : '') +
        '</div>';
    }

    function linkHtml(color) {
        return '<div class="flow-link" style="--c:' + color + '"><span class="flow-dot"></span><span class="flow-dot"></span><span class="flow-dot"></span></div>';
    }

    function exitHtml(key, color, icon, label) {
        return '<div class="flow-exit" data-key="' + key + '" style="--c:' + color + '">' +
            '<i class="bx ' + icon + '"></i><span class="text-dark small">' + esc(label) + '</span>' +
            '<span class="flow-exit-count" data-count-for="' + key + '">0</span>' +
        '</div>';
    }

    // ==================== the flows ====================

    function renderList() {
        var waiting = list.review.approvals + list.review.needsYou + list.review.notices;
        $('#reviewBadge').text(waiting).toggleClass('d-none', waiting === 0);
        setCount('review', waiting, false);

        if (!list.flows.length) {
            $('#flowRows').html(
                '<tr><td colspan="8" class="text-center py-5">' +
                '<i class="bx bx-git-branch text-secondary" style="font-size: 2.5rem;"></i>' +
                '<p class="text-dark mt-2 mb-1">No flows yet.</p>' +
                '<small class="text-secondary">Click "New flow" and pick a ready-made one to start.</small>' +
                '</td></tr>'
            );
            return;
        }

        $('#flowRows').html(list.flows.map(function(f) {
            var badges = (f.on ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-light text-dark">Off</span>') +
                (f.usesAi ? ' <span class="badge bg-info text-white"><i class="bx bx-bot"></i> AI</span>' : '') +
                (f.emailFlow ? ' <span class="badge bg-light text-dark" title="Made from your old Email Flow when it moved into Flows">From Email Flow</span>' : '') +
                (!f.newLeads ? ' <span class="badge bg-warning text-dark" title="Its Start lets no new leads in: only the leads already in it carry on">No new leads</span>' : '');

            return '<tr>' +
                '<td><a href="' + esc(f.editUrl) + '" class="aif-flow-name text-dark">' + esc(f.name) + '</a><br>' + badges + '</td>' +
                '<td class="text-center text-dark">' + f.steps + '</td>' +
                '<td class="text-center">' + num(f.inFlow) + '</td>' +
                '<td class="text-center">' + num(f.needsYou, 'text-danger') + '</td>' +
                '<td class="text-center">' + num(f.finished) + '</td>' +
                '<td class="text-center">' + num(f.sent) + '</td>' +
                '<td class="text-secondary small">' + esc(f.updated) + '</td>' +
                '<td class="text-end text-nowrap">' +
                    '<a href="' + esc(f.editUrl) + '" class="btn btn-sm btn-primary"><i class="bx bx-edit-alt me-1"></i>Open</a> ' +
                    '<button type="button" class="btn btn-sm btn-outline-danger delete-btn" data-id="' + f.id + '" data-name="' + esc(f.name) + '" aria-label="Delete"><i class="bx bx-trash"></i></button>' +
                '</td></tr>';
        }).join(''));
    }

    function loadList() {
        $.get(URLS.list).done(function(res) {
            if (!res.success) {
                toastr.error(res.message || 'Could not load the flows.');
                return;
            }
            list = res.data;
            renderList();
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not load the flows.'));
        });
    }

    $('.aif-starter').on('click', function() {
        var $btn = $(this);
        $('.aif-starter').addClass('is-busy');
        $.post(URLS.create, { starter: $btn.data('starter') }).done(function(res) {
            if (res.success) {
                window.location.href = res.data.editUrl;
            } else {
                toastr.error(res.message);
                $('.aif-starter').removeClass('is-busy');
            }
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not make the flow.'));
            $('.aif-starter').removeClass('is-busy');
        });
    });

    var toDelete = null;
    $(document).on('click', '.delete-btn', function() {
        toDelete = { id: $(this).data('id') };
        $('#deleteName').text($(this).data('name'));
        $('#deleteModal').modal('show');
    });

    $('#confirmDelete').on('click', function() {
        if (!toDelete) {
            return;
        }
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Deleting...');
        $.post(URLS.destroy, { id: toDelete.id }).done(function(res) {
            if (res.success) {
                $('#deleteModal').modal('hide');
                toastr.success(res.message);
                loadAll();
            } else {
                toastr.error(res.message);
            }
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not delete the flow.'));
        }).always(function() {
            $btn.prop('disabled', false).html('Delete');
            toDelete = null;
        });
    });

    // ==================== pipeline ====================

    function buildChart() {
        var c = state.counts;

        var find = '';
        find += nodeHtml({ key: 'leads', color: COLORS.find, icon: 'bx-map-pin', title: 'Find businesses', sub: 'found on Google Maps',
            actions: '<a class="btn btn-light" href="' + URLS.scraper + '">Find more</a>' });
        find += linkHtml(COLORS.find);
        find += nodeHtml({ key: 'withEmail', color: COLORS.email, icon: 'bx-search-alt', title: 'Find their email', sub: 'have an email address',
            actions: '<a class="btn btn-light" href="' + URLS.leads + '">See leads</a>' });
        find += linkHtml(COLORS.email);
        find += nodeHtml({ key: 'checked', color: COLORS.check, icon: 'bx-badge-check', title: 'Check the email', sub: c.requireVerified ? 'passed the Reoon check' : 'passed (not required)',
            meta: ' ', actions: '<button type="button" class="btn btn-light" id="btnHeldBack">Details</button>' });
        find += linkHtml(COLORS.check);
        find += nodeHtml({ key: 'ready', color: COLORS.ready, icon: 'bx-time', title: 'Ready to email', sub: 'never emailed, not in a flow yet' });
        $('#rowFind').html(find);

        var flows = '';
        flows += nodeHtml({ key: 'inFlows', color: COLORS.flow, icon: 'bx-git-branch', title: 'In a flow', sub: 'leads in a flow now', meta: '' });
        flows += linkHtml(COLORS.flow);
        flows += nodeHtml({ key: 'sentTotal', color: COLORS.sent, icon: 'bx-paper-plane', title: 'Emails sent', sub: 'by your flows' });
        flows += linkHtml(COLORS.review);
        flows += nodeHtml({ key: 'review', color: COLORS.review, icon: 'bx-task', title: 'Waiting for you', sub: 'drafts to approve, leads that need you',
            actions: '<a class="btn btn-light" href="' + URLS.review + '">Open Review</a>' });
        $('#rowFlows').html(flows);

        var end = '';
        end += nodeHtml({ key: 'replied', color: COLORS.goal, icon: 'bx-conversation', title: 'Replied: your turn', sub: 'businesses replied', goal: true,
            actions: '<a class="btn btn-success" href="' + URLS.inbox + '"><i class="bx bx-envelope-open me-1"></i>Open inbox <span class="badge bg-light text-dark ms-1 d-none" data-unread></span></a>' });
        end += linkHtml(COLORS.noReply);
        end += '<div class="flow-exits">' +
            exitHtml('noReply', COLORS.noReply, 'bx-moon', 'No reply (finished their flow)') +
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
            void $node[0].offsetWidth;
            $node.addClass('flow-bump');
            $node.find('.flow-plus').remove();
            $node.append('<span class="flow-plus">+' + fmt(value - from) + '</span>');
            setTimeout(function() { $node.removeClass('flow-bump').find('.flow-plus').remove(); }, 1900);
        }
    }

    function updateChart(isFirstPaint) {
        var c = state.counts;
        var s = state.status;
        var on = state.setup.flowsOn > 0;

        setCount('leads', c.leads, isFirstPaint);
        setCount('withEmail', c.withEmail, isFirstPaint);
        setCount('checked', c.checked, isFirstPaint);
        renderVerify();
        setCount('ready', c.ready, isFirstPaint);

        setCount('inFlows', c.inFlows, isFirstPaint);
        $('[data-meta-for="inFlows"]').text(c.waitingFirst > 0 ? fmt(c.waitingFirst) + ' waiting for their first email' : (on ? state.setup.flowsOn + ' flow(s) on' : 'No flow is on'));
        setCount('sentTotal', c.sentTotal, isFirstPaint);
        $('[data-sub-for="sentTotal"]').text(c.emailed > 0 ? 'to ' + fmt(c.emailed) + ' business' + (c.emailed === 1 ? '' : 'es') : 'by your flows');
        if (list) {
            setCount('review', list.review.approvals + list.review.needsYou + list.review.notices, isFirstPaint);
        }

        setCount('replied', c.replied, isFirstPaint);
        $('[data-sub-for="replied"]').text(c.interested > 0 ? 'replied, ' + fmt(c.interested) + ' interested' : 'businesses replied');
        var $unread = $('[data-unread]');
        if (c.unread > 0) { $unread.text(fmt(c.unread) + ' new').removeClass('d-none'); } else { $unread.addClass('d-none'); }

        setCount('noReply', c.noReply, isFirstPaint);
        setCount('bounced', c.bounced, isFirstPaint);
        setCount('unsubscribed', c.unsubscribed, isFirstPaint);

        // Finding runs on its own schedule; the email rows move only while sending is on and a flow is on.
        var moving = s.enabled && on;
        $('#rowFind .flow-link').toggleClass('is-idle', c.leads === 0);
        $('#downOne').toggleClass('is-idle', !moving || c.ready === 0);
        $('#rowFlows .flow-link').toggleClass('is-idle', !moving);
        $('#downTwo').toggleClass('is-idle', !moving || c.sentTotal === 0);
        $('#rowEnd .flow-link').toggleClass('is-idle', !moving || c.sentTotal === 0);
    }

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
            parts.push(fmt(v.waiting) + (v.waiting ? ' being checked' : ' waiting'));
            if (v.heldTotal) parts.push(fmt(v.heldTotal) + ' held back');
            if (v.credits !== null && v.credits !== undefined) parts.push(fmt(v.credits) + ' credits left');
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
            return '<tr><td class="text-dark">' + esc(VERDICT_WORDS[k] || k) + '</td><td class="text-end text-dark">' + fmt(held[k]) + '</td></tr>';
        }).join('') : '<tr><td class="text-secondary" colspan="2">Nothing held back yet.</td></tr>';
        var html = '<p class="text-dark small mb-2">Only addresses Reoon calls <strong>safe</strong> get emails. These were checked and held back, so they never cost you a bounce:</p>' +
            '<table class="table table-sm mb-2">' + rows + '</table>' +
            (v.failed ? '<p class="small text-secondary mb-1">' + fmt(v.failed) + ' could not be checked after 3 tries (their mail server kept timing out).</p>' : '') +
            (v.paused ? '<div class="alert alert-warning py-2 small text-dark mb-2"><strong>Paused until ' + esc(v.pausedUntil) + ':</strong> ' + esc(v.paused) + '<br>It starts again by itself.</div>' : '') +
            ((v.problems || []).length ? '<p class="text-dark small fw-semibold mb-1">Recent problems (these addresses are tried again)</p><ul class="small text-dark ps-3 mb-2">' +
                v.problems.map(function(p) { return '<li>' + esc(p.error) + ' <span class="text-secondary">(' + fmt(p.n) + ')</span></li>'; }).join('') + '</ul>' : '') +
            '<p class="small text-secondary mb-0">Mode: ' + esc(v.mode || 'power') + '. New addresses are checked every minute, a few at a time.</p>';
        $('#heldBackBody').html(html);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('heldBackModal')).show();
    });

    // ==================== sending card, setup list ====================

    function renderStatus() {
        var s = state.status;
        var setup = state.setup;
        var on = setup.flowsOn > 0;

        $('#sendingSwitch').prop('checked', s.enabled);
        $('#sendingLabel').text(s.enabled ? 'Automatic sending is on' : 'Automatic sending is off');
        $('#todayText').text(fmt(s.sentToday) + ' of ' + fmt(s.cap) + (s.cap < s.fullCap ? ' (slow start)' : ''));
        $('#hoursText').text((s.hours || '—') + (s.days ? ', ' + s.days : ''));

        if (!s.slowStart) {
            $('#slowText').text('Off');
        } else if (!s.slowStartBegun) {
            $('#slowText').text('Starts with your first email (' + fmt(s.cap) + ' a day)');
        } else if (s.slowStartDay >= s.slowStartFullDay) {
            $('#slowText').text('Done: up to ' + fmt(s.fullCap) + ' a day');
        } else {
            $('#slowText').text('Day ' + s.slowStartDay + ' of ' + s.slowStartFullDay + ' (full ' + fmt(s.fullCap) + ' a day)');
        }

        $('#nextText').text(s.enabled && on ? (s.allowed ? 'As soon as a lead is due' : (s.nextAt || '—')) : '—');

        var badge = $('#reasonBadge').removeClass('bg-success bg-warning bg-light bg-secondary text-dark text-white');
        if (!s.enabled) {
            badge.addClass('bg-light text-dark').text('Sending is off');
        } else if (!on) {
            badge.addClass('bg-warning text-dark').text('No flow is on');
        } else if (s.allowed) {
            badge.addClass('bg-success text-white').text('Sending now');
        } else {
            badge.addClass('bg-warning text-dark').text(s.reason);
        }

        // What is still missing. The must-haves show even while sending is on.
        var musts = [];
        var nice = [];
        if (!setup.saved || !setup.smtp) {
            musts.push('Add your sending email (SMTP) in <a href="' + URLS.settings + '">Settings</a>.');
        }
        if (!setup.imap) {
            musts.push('Add your inbox (IMAP) in <a href="' + URLS.settings + '">Settings</a>, so replies are seen and stop the emails.');
        }
        if (setup.flows === 0) {
            musts.push('Make a flow: click <strong>New flow</strong>.');
        } else if (!on) {
            musts.push('Switch a flow on: open it and use the switch at the top.');
        }
        if (setup.aiNeeded && !setup.ai) {
            musts.push('A flow that is on uses AI steps: add an AI provider and key in <a href="' + URLS.settings + '">Settings</a>.');
        }
        if (state.verify && state.verify.enabled && !state.verify.configured) {
            musts.push('Add the Reoon key: set <code>REOON_API</code> in the Laravel Cloud environment (or save a key in <a href="' + URLS.settings + '">Settings</a>), so every email is checked before it is sent.');
        }
        if (setup.seeds.length === 0) {
            nice.push('Optional but smart: add a test inbox and run a spam check first.');
        }

        var items = s.enabled ? musts : musts.concat(nice);
        if (items.length) {
            $('#setupTitle').text(s.enabled ? 'Sending is on, but' : 'Before you switch sending on');
            $('#setupList').html(items.map(function(m) { return '<li>' + m + '</li>'; }).join(''));
            $('#setupAlert').removeClass('d-none');
        } else {
            $('#setupAlert').addClass('d-none');
        }

        $('#spamEmailText').html(setup.spamEmail
            ? 'It sends: <strong>' + esc(setup.spamEmail) + '</strong>'
            : '<span class="text-secondary">Nothing to send yet: write the first email of a flow.</span>');
    }

    function setSending(enable) {
        var $sw = $('#sendingSwitch');
        $sw.prop('disabled', true);
        $.ajax({ url: URLS.sending, type: 'POST', data: { enabled: enable ? 1 : 0 } })
            .done(function(res) { toastr.success(res.message); loadAll(); })
            .fail(function(xhr) {
                $sw.prop('checked', !enable);
                toastr.error(errorText(xhr, 'Could not change automatic sending.'));
            })
            .always(function() { $sw.prop('disabled', false); });
    }

    $('#sendingSwitch').on('change', function() {
        var enable = $(this).is(':checked');
        if (!enable) {
            setSending(false);
            return;
        }

        // Ask first, in a modal. The switch stays off until "Turn on".
        $(this).prop('checked', false);
        var cap = state ? state.status.cap : 0;
        var ready = state ? state.counts.ready : 0;
        var flowsOn = state ? state.setup.flowsOn : 0;
        var text = flowsOn > 0
            ? 'Your ' + (flowsOn === 1 ? 'switched-on flow starts' : flowsOn + ' switched-on flows start') + ' emailing: the first email to new leads (' + fmt(ready) + ' ready now), at most ' + fmt(cap) + ' today, spaced out during your sending hours. Follow-ups go out by themselves.'
            : 'No flow is on yet, so nothing goes out until you switch one on. Then it emails at most ' + fmt(cap) + ' a day, spaced out during your sending hours.';
        $('#sendingModalText').text(text);
        $('#sendingModal').modal('show');
    });

    $('#confirmSending').on('click', function() {
        $('#sendingModal').modal('hide');
        $('#sendingSwitch').prop('checked', true);
        setSending(true);
    });

    // ==================== activity ====================

    function renderActivity() {
        var items = state.activity || [];
        if (!items.length) {
            $('#activityList').html('<div class="text-secondary small py-2">Nothing has happened yet.</div>');
            return;
        }

        var looks = {
            email1: { icon: 'bx-paper-plane', bg: 'bg-primary', text: 'First email sent to ' },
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
            ? '<span class="text-dark">Checking where it landed&hellip;</span>'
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
        spamTimer = null;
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

    function saveSeeds(seeds, done) {
        $.ajax({ url: URLS.seedsSave, type: 'POST', data: { seeds: seeds } })
            .done(function(res) {
                toastr.success(res.message || 'Saved.');
                if (done) { done(); }
                loadData();
            })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not save the test inboxes.')); });
    }

    function seedsWithout(email) {
        return ((state && state.setup.seeds) || []).filter(function(seed) { return seed.email !== email; })
            .map(function(seed) { return { email: seed.email, host: seed.host, port: seed.port }; });
    }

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

        var seeds = seedsWithout(email);
        seeds.push({ email: email, password: $('#seedPassword').val(), host: $('#seedHost').val(), port: $('#seedPort').val() });
        saveSeeds(seeds, function() { $('#seedModal').modal('hide'); });
    });

    $(document).on('click', '.js-remove-seed', function() {
        seedToRemove = $(this).data('email');
        $('#removeSeedEmail').text(seedToRemove);
        $('#removeSeedModal').modal('show');
    });

    $('#confirmRemoveSeed').on('click', function() {
        if (!seedToRemove) {
            return;
        }
        var email = seedToRemove;
        seedToRemove = null;
        saveSeeds(seedsWithout(email), function() { $('#removeSeedModal').modal('hide'); });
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

            var key = String(state.counts.requireVerified);
            if (key !== built) {
                built = key;
                buildChart();
                firstPaint = true;
            }

            updateChart(firstPaint);
            renderStatus();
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

    function loadAll() {
        loadList();
        loadData();
    }

    // The flows tab polls only while it is the one showing; Reports loads its own numbers.
    function flowsShowing() {
        return $('#paneFlows').hasClass('active');
    }

    loadAll();
    setInterval(function() {
        if (!document.hidden && flowsShowing()) { loadAll(); }
    }, POLL_MS);
    $('#tabFlows').on('shown.bs.tab', loadAll);
});
</script>

@include('outreach::partials._flow-reports-js')
@endsection
