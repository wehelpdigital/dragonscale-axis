@extends('layouts.master')

@section('title') {{ $flow->name }} - Flow @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<!-- Shared flow builder -->
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.4.0" rel="stylesheet" type="text/css" />

<style>
.aif-name { font-size: 17px; font-weight: 600; }
/* Totals: tiles whose numbers count from what was shown before (the 15-second refresh replays nothing) */
.aif-totals {
    --aif-tile: #fff; --aif-border: #e9ebf3; --aif-muted: #5b626b; --aif-hot: #a12a2a; --aif-hot-bg: #fdecec;
    --aif-icon: #556ee6; --aif-icon-bg: rgba(85, 110, 230, .12);
    --aif-shadow: 0 1px 2px rgba(30, 40, 80, .05), 0 2px 8px rgba(30, 40, 80, .05);
    display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px;
}
[data-bs-theme="dark"] .aif-totals {
    --aif-tile: #2a3042; --aif-border: #3a4260; --aif-muted: #b4bbd0; --aif-hot: #ffb3b3; --aif-hot-bg: rgba(244, 106, 106, .16);
    --aif-icon: #a9b6f6; --aif-icon-bg: rgba(125, 143, 240, .16);
    --aif-shadow: 0 1px 2px rgba(0, 0, 0, .3), 0 2px 8px rgba(0, 0, 0, .2);
}
.aif-total { display: flex; align-items: center; gap: 10px; min-width: 0; padding: 10px 12px; border: 1px solid var(--aif-border); border-radius: 10px;
    background: var(--aif-tile); box-shadow: var(--aif-shadow); transition: background-color .3s ease, border-color .3s ease; }
.aif-total-icon { flex: none; width: 34px; height: 34px; border-radius: 9px; display: grid; place-items: center; font-size: 18px;
    background: var(--aif-icon-bg); color: var(--aif-icon); transition: background-color .3s ease, color .3s ease; }
.aif-total > span:last-child { min-width: 0; }
.aif-total small.text-secondary { display: block; font-size: 12px; line-height: 1.25; color: var(--aif-muted) !important; }
.aif-total strong { display: block; font-size: 18px; line-height: 1.25; font-variant-numeric: tabular-nums; }
.aif-total.is-hot { background: var(--aif-hot-bg); border-color: transparent; }
.aif-total-btn { width: 100%; text-align: left; font: inherit; color: inherit; cursor: pointer; }
.aif-total-btn:hover { border-color: var(--aif-icon); }
.aif-total-btn:focus-visible { outline: 2px solid var(--aif-icon); outline-offset: 2px; }
.aif-total.is-hot .aif-total-icon { background: rgba(244, 106, 106, .18); color: var(--aif-hot); }
.aif-total.is-hot strong, .aif-total.is-hot small.text-secondary { color: var(--aif-hot) !important; }
.aif-total.aif-enter { animation: aif-in .34s cubic-bezier(.2, .7, .3, 1) backwards; animation-delay: var(--aif-delay, 0ms); }
/* eight tiles: two even rows of four on wider screens (auto-fit left one alone on a second row) */
@media (min-width: 992px) { .aif-totals { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
@keyframes aif-in { from { opacity: 0; translate: 0 8px; } to { opacity: 1; translate: 0 0; } }
@media (prefers-reduced-motion: reduce) {
    .aif-total, .aif-total-icon { transition: none; }
    .aif-total.aif-enter { animation: none; }
}
.aif-builder-card .card-body { padding: 12px; }
.aif-runs-table td { vertical-align: middle; }
.aif-next { min-width: 170px; max-width: 260px; line-height: 1.3; }
.aif-next-time { font-variant-numeric: tabular-nums; }
#hereModal .min-w-0 { min-width: 0; }
/* The template editor opens over the step editor (z-index 1056). */
#templateModal { z-index: 1065; }
.modal-backdrop.aif-over-drawer { z-index: 1060; }
.tox-tinymce-aux, .tox-silver-sink { z-index: 1090 !important; }
.placeholder-btn { border-radius: 20px !important; padding: 3px 10px !important; font-size: 11px !important; line-height: 1.4 !important; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') Flow @endslot
@endcomponent

<!-- Name, on/off, settings -->
<div class="card">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-lg-4">
                <label for="flowName" class="form-label text-dark fw-semibold">Flow name</label>
                <input type="text" class="form-control aif-name" id="flowName" maxlength="190" value="{{ $flow->name }}">
            </div>
            <div class="col-lg-3">
                <label for="flowCompany" class="form-label text-dark fw-semibold">Company (sends from)</label>
                <select class="form-select" id="flowCompany">
                    <option value="">No company: the main mailbox</option>
                    @foreach($options['companies'] as $company)
                        <option value="{{ $company['value'] }}" @selected((int) $flow->companyId === (int) $company['value'])>{{ $company['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-3">
                <div class="form-check form-switch form-switch-lg mb-1">
                    <input class="form-check-input" type="checkbox" role="switch" id="flowSwitch" @checked($flow->isOn())>
                    <label class="form-check-label fw-semibold text-dark" for="flowSwitch" id="flowSwitchLabel">{{ $flow->isOn() ? 'On' : 'Off' }}</label>
                </div>
                <small class="text-body-secondary">Sending also needs the automatic sending switch at the top of <a href="{{ route('outreach.aiflows') }}">Flows</a>.</small>
            </div>
            <div class="col-lg-2 text-lg-end">
                <a href="{{ route('outreach.aiflows.review') }}" class="btn btn-light mb-1">
                    <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                </a>
                <a href="{{ route('outreach.aiflows') }}" class="btn btn-light mb-1"><i class="bx bx-list-ul me-1"></i>All flows</a>
            </div>
        </div>

        <div class="small mt-2" id="flowMailboxHint"></div>

        <div class="mt-3">
            <a class="fw-semibold" data-bs-toggle="collapse" href="#flowSettings" role="button" aria-expanded="false" aria-controls="flowSettings">
                <i class="bx bx-cog me-1"></i>Flow settings: your offer, replies at other steps, weekends and when emails go out
            </a>
            <div class="collapse mt-3" id="flowSettings">
                <div class="row g-3">
                    <div class="col-lg-5">
                        <label for="aboutOffer" class="form-label text-dark fw-semibold">About your offer</label>
                        <textarea class="form-control" id="aboutOffer" rows="5" maxlength="6000" placeholder="What you sell, for whom, prices, trial, links, how to book a call. The AI uses only this and each step's facts; it does not make things up.">{{ $flow->aboutOffer }}</textarea>
                        <div class="form-text text-body-secondary">Every AI step in this flow reads this.</div>
                    </div>
                    <div class="col-lg-4">
                        <label class="form-label text-dark fw-semibold">When they reply while the flow is at another step</label>
                        <div class="form-text text-body-secondary mt-0 mb-2">For example during a Wait, or while an email waits to go out. ("Wait for a reply" and AI steps handle replies themselves.)</div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="replyRule" id="replyStop" value="stop" @checked($flow->replyRule !== 'goto')>
                            <label class="form-check-label text-dark" for="replyStop">Stop the flow for them and tell me (answer in the Inbox)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="replyRule" id="replyGoto" value="goto" @checked($flow->replyRule === 'goto')>
                            <label class="form-check-label text-dark" for="replyGoto">Go to a step:</label>
                        </div>
                        <select class="form-select mt-2" id="replyTarget" aria-label="Step to go to when they reply"></select>
                    </div>
                    <div class="col-lg-3">
                        <label class="form-label text-dark fw-semibold">On weekends</label>
                        <div class="form-text text-body-secondary mt-0 mb-2">Saturday and Sunday, Philippine time.</div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="weekends" id="weekendsRun" value="run" @checked($flow->weekendRule() === 'run')>
                            <label class="form-check-label text-dark" for="weekendsRun">Run as usual</label>
                            <div class="form-text text-body-secondary mt-0">Emails still go out only on your sending days ({{ $sendDaysLabel }}, in Settings &gt; Limits &amp; Safety).</div>
                        </div>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="weekends" id="weekendsNoSend" value="nosend" @checked($flow->weekendRule() === 'nosend')>
                            <label class="form-check-label text-dark" for="weekendsNoSend">Send no emails</label>
                            <div class="form-text text-body-secondary mt-0">The rest goes on (waits, the AI sorting replies, emails waiting for your OK). The emails go out from Monday.</div>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="weekends" id="weekendsPause" value="pause" @checked($flow->weekendRule() === 'pause')>
                            <label class="form-check-label text-dark" for="weekendsPause">Pause the whole flow</label>
                            <div class="form-text text-body-secondary mt-0">Nobody goes in, no step runs, no email goes out. What came due carries on from Monday. A "please stop" reply still stops it at once.</div>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="row g-3">
                            <div class="col-lg-5">
                                <label class="form-label text-dark fw-semibold">When emails go out</label>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="radio" name="sendTimes" id="sendTimesReading" value="reading" @checked($flow->usesReadingTimes())>
                                    <label class="form-check-label text-dark" for="sendTimesReading">At each lead's reading time (the system picks)</label>
                                    <div class="form-text text-body-secondary mt-0">
                                        First emails and follow-ups go only in the morning hours when that kind of business wakes up and checks email, so yours is on top of the inbox.
                                        The system picks a minute for each lead; once the open tracker has seen enough opens from a kind of business, their real reading hour decides.
                                        Replies to people who wrote back still go within your sending hours.
                                        About {{ $readingFit }} emails fit in one reading time from each mailbox (with your gap between sends); the rest go the next morning.
                                    </div>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="sendTimes" id="sendTimesHours" value="hours" @checked(!$flow->usesReadingTimes())>
                                    <label class="form-check-label text-dark" for="sendTimesHours">Any time in your sending hours</label>
                                    <div class="form-text text-body-secondary mt-0">{{ $sendWindowLabel }} on {{ $sendDaysLabel }} (Settings &gt; Limits &amp; Safety), as soon as a sending minute is free.</div>
                                </div>
                            </div>
                            <div class="col-lg-7">
                                <div class="form-label text-dark fw-semibold">Reading times (Philippine time)</div>
                                @include('outreach::partials._reading-times', ['readingTimes' => $readingTimes])
                                <div class="form-text text-body-secondary">The kind of business comes from the AI's sorting of the lead, else Google's type. Sending days and the weekend choice above still apply.</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Totals -->
<div class="aif-totals mb-3" id="totals"></div>

<!-- Builder -->
<div class="card aif-builder-card">
    <div class="card-body">
        <div id="flowBuilder">
            <div class="text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flow&hellip;</div>
        </div>
        <div class="small text-body-secondary mt-2">
            Click a step to change it. Click <strong>+</strong> to add a step there. Drag the empty space to move around. Ctrl+S saves, Ctrl+Z undoes.
        </div>
    </div>
</div>

<!-- Leads in this flow -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h5 class="card-title mb-0">Leads in this flow</h5>
            <div class="d-flex gap-2 align-items-center">
                <div class="btn-group btn-group-sm" role="group" aria-label="Which leads">
                    <button type="button" class="btn btn-outline-primary active" data-show="live">In the flow</button>
                    <button type="button" class="btn btn-outline-primary" data-show="you">Waiting for you</button>
                    <button type="button" class="btn btn-outline-primary" data-show="done">Finished</button>
                    <button type="button" class="btn btn-outline-primary" data-show="all">All</button>
                </div>
                <button type="button" class="btn btn-sm btn-light" id="refreshRuns" title="Refresh"><i class="bx bx-refresh"></i></button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover aif-runs-table mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="text-dark">Lead</th>
                        <th class="text-dark">Where</th>
                        <th class="text-dark">Status</th>
                        <th class="text-dark">Next email</th>
                        <th class="text-dark text-center">Emails</th>
                        <th class="text-dark">Changed</th>
                        <th class="text-dark text-end"></th>
                    </tr>
                </thead>
                <tbody id="runRows">
                    <tr><td colspan="7" class="text-center text-secondary py-4">Loading&hellip;</td></tr>
                </tbody>
            </table>
        </div>
        <small class="text-secondary d-block mt-2">The newest 200 are shown.</small>
    </div>
</div>

<!-- Edit a saved template (from a "Send email" step) -->
<div class="modal fade" id="templateModal" tabindex="-1" aria-labelledby="templateModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="templateModalLabel"><i class="bx bx-envelope me-2"></i>Edit the template</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="tplId">
                <div class="alert alert-light border text-dark small mb-3">
                    <i class="bx bx-info-circle me-1"></i>This is the saved template from Lead Finder &gt; Templates. Every flow that uses it sends the new words from now on.
                </div>
                <div class="row g-3">
                    <div class="col-md-8">
                        <label for="tplName" class="form-label text-dark">Name <small class="text-secondary">(only you see this)</small></label>
                        <input type="text" class="form-control" id="tplName" maxlength="190">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="tplActive">
                            <label class="form-check-label text-dark" for="tplActive">Switched on</label>
                        </div>
                    </div>
                    <div class="col-12">
                        <label for="tplSubject" class="form-label text-dark">Subject <span class="text-danger d-none" id="tplSubjectStar">*</span></label>
                        <input type="text" class="form-control" id="tplSubject" maxlength="500" placeholder="Quick question about {business_name}">
                        <small class="text-body-secondary d-block mt-1" id="tplSubjectHelp"></small>
                    </div>
                    <div class="col-12">
                        <label class="form-label text-dark mb-1">Insert</label>
                        <div class="d-flex flex-wrap gap-1" id="tplPlaceholders">
                            @foreach($placeholders as $token => $label)
                                <button type="button" class="btn btn-outline-primary placeholder-btn" data-token="{{ $token }}">{{ $label }}</button>
                            @endforeach
                            <button type="button" class="btn btn-outline-secondary placeholder-btn" data-token="{unsubscribe_link}">Unsubscribe link</button>
                        </div>
                        <small class="text-body-secondary d-block mt-1">Leave the unsubscribe link out and a small "unsubscribe here" line is added at the bottom for you. Short, plain emails land in the inbox more often than designed ones.</small>
                    </div>
                    <div class="col-12">
                        <label for="tplBody" class="form-label text-dark">Email <span class="text-danger">*</span></label>
                        <textarea id="tplBody" class="form-control"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="tplSave"><i class="bx bx-save me-1"></i>Save the template</button>
            </div>
        </div>
    </div>
</div>

<!-- (2026-12-25) Who is at one step now: a step's "N here" on the canvas opens it -->
<div class="modal fade" id="hereModal" tabindex="-1" aria-labelledby="hereTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable modal-fullscreen-md-down">
        <div class="modal-content">
            <div class="modal-header">
                <div class="min-w-0">
                    <h5 class="modal-title text-dark" id="hereTitle"><i class="bx bx-map-pin me-2" aria-hidden="true"></i>At this step now</h5>
                    <div class="small text-secondary text-truncate" id="hereSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-secondary mb-2" id="hereHint"></p>
                <div class="table-responsive">
                    <table class="table table-sm table-hover aif-runs-table mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-dark">Lead</th>
                                <th class="text-dark">Status</th>
                                <th class="text-dark">Next email</th>
                                <th class="text-dark text-center">Emails</th>
                                <th class="text-dark">Changed</th>
                                <th class="text-dark text-end"><span class="visually-hidden">Timeline</span></th>
                            </tr>
                        </thead>
                        <tbody id="hereRows" aria-live="polite"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light me-auto" id="hereRefresh"><i class="bx bx-refresh me-1" aria-hidden="true"></i>Refresh</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<!-- TinyMCE (the template editor) -->
<script src="{{ URL::asset('build/libs/tinymce/tinymce.min.js') }}"></script>
<!-- Shared flow builder -->
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.4.0"></script>

@include('outreach::partials._ai-flow-timeline')
@include('outreach::partials._flow-emails')

<script>
$(document).ready(function() {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var FLOW_ID = {{ (int) $flow->id }};
    var URLS = {
        get: '{{ route('outreach.aiflows.get') }}',
        save: '{{ route('outreach.aiflows.save') }}',
        check: '{{ route('outreach.aiflows.check') }}',
        toggle: '{{ route('outreach.aiflows.switch') }}',
        tryStep: '{{ route('outreach.aiflows.try') }}',
        runs: '{{ route('outreach.aiflows.runs') }}',
        templateGet: '{{ route('outreach.aiflows.template') }}',
        templateSave: '{{ route('outreach.aiflows.templateSave') }}'
    };
    var CTX = {
        templates: @json($options['templates']),
        categories: @json($options['categories']),
        batches: @json($options['batches'])
    };
    var COMPANIES = @json($options['companies']);
    var MAIN_MAILBOX = @json($options['mainMailbox']);
    var PLACEHOLDERS = @json($placeholders);
    var TOKENS = Object.keys(PLACEHOLDERS).map(function(token) {
        return { label: PLACEHOLDERS[token], value: token };
    });
    var UNITS = [{ value: 'minutes', label: 'Minutes' }, { value: 'hours', label: 'Hours' }, { value: 'days', label: 'Days' }];
    var INTEREST = { interested: 'Interested', not_interested: 'Not interested', unknown: 'Unknown' };

    var builder = null;
    var showRuns = 'live';

    // ==================== helpers ====================

    function esc(text) {
        return $('<div>').text(text === null || text === undefined ? '' : String(text)).html();
    }

    function clip(text, max) {
        text = String(text || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
        return text.length > max ? text.slice(0, max - 1).trim() + '…' : text;
    }

    function dur(amount, unit) {
        amount = parseInt(amount, 10) || 0;
        var word = unit === 'minutes' ? 'minute' : unit === 'hours' ? 'hour' : 'day';
        return amount + ' ' + word + (amount === 1 ? '' : 's');
    }

    function template(id) {
        for (var i = 0; i < CTX.templates.length; i++) {
            if (String(CTX.templates[i].value) === String(id)) {
                return CTX.templates[i];
            }
        }
        return null;
    }

    function tryStep(node, sample) {
        return new Promise(function(resolve, reject) {
            $.post(URLS.tryStep, {
                kind: node.kind,
                data: JSON.stringify(node.data),
                sampleReply: sample || '',
                aboutOffer: $('#aboutOffer').val()
            }).done(function(res) {
                if (res.success) {
                    resolve(res.data);
                } else {
                    reject(new Error(res.message));
                }
            }).fail(function(xhr) {
                reject(new Error(xhr.responseJSON?.message || 'Could not try it.'));
            });
        });
    }

    var TRY_REPLY = {
        label: 'Try with a sample reply',
        icon: 'bx bx-play',
        help: 'Uses the real AI (a little credit). You do not need to save first.',
        input: { label: 'Their reply', placeholder: 'e.g. Sounds good. How much is it a month?', rows: 3 },
        run: function(node, input) { return tryStep(node, input); }
    };

    // ==================== Lead Finder step kinds ====================

    var KINDS = {
        start: {
            label: 'Start',
            icon: 'bx bx-play-circle',
            color: '#34c38f',
            addable: false,
            fixed: true,
            single: true,
            defaults: { newLeads: true, onlyVerified: true, categories: [], batchIds: [], companyBatches: false, perDay: 0 },
            title: function(d) { return d.newLeads === false ? 'No new leads go in' : 'Leads go in'; },
            summary: function(d) {
                if (d.newLeads === false) {
                    return 'Only the leads already in this flow carry on';
                }
                var parts = [d.onlyVerified ? 'Checked emails only' : 'Any email'];
                if (d.categories && d.categories.length) {
                    parts.push(d.categories.length + ' kind(s) of business');
                }
                if (d.companyBatches) {
                    parts.push('its company\'s searches');
                }
                if (d.batchIds && d.batchIds.length) {
                    parts.push(d.batchIds.length + ' search(es)');
                }
                parts.push(d.perDay > 0 ? 'up to ' + d.perDay + ' new a day' : 'as many as your daily limit allows');
                return parts.join(' · ');
            },
            editorNote: 'Leads with an email that were never emailed go in, a few at a time, within your sending hours and daily limit. A lead is only ever in one flow.',
            fields: [
                { key: 'newLeads', type: 'checkbox', label: 'Let new leads in',
                  help: 'Switch it off to let only the leads already in this flow finish, for example the leads that came over from the old Email Flow.' },
                { key: 'onlyVerified', type: 'checkbox', label: 'Only leads whose email passed the check', help: 'If Settings say every email must be checked, that rule applies anyway.',
                  showIf: function(d) { return d.newLeads !== false; } },
                { key: 'categories', type: 'multiselect', label: 'Only these kinds of business', help: 'Pick none for all.', emptyText: 'No categories yet.', options: function(d, ctx) { return ctx.categories; },
                  showIf: function(d) { return d.newLeads !== false; } },
                { key: 'companyBatches', type: 'checkbox', label: 'Only leads from its company\'s searches',
                  help: 'The searches tagged with the company picked at the top ("Company (sends from)"). New searches are tagged by each company\'s rule; change tags on the Batch Search page.',
                  showIf: function(d) { return d.newLeads !== false; } },
                { key: 'batchIds', type: 'multiselect', label: 'Only leads from these searches', help: 'Pick none for all.', emptyText: 'No searches yet.', options: function(d, ctx) { return ctx.batches; },
                  showIf: function(d) { return d.newLeads !== false; } },
                { key: 'perDay', type: 'number', label: 'New leads a day', min: 0, max: 500, col: 6, help: '0 = as many as your daily limit allows.',
                  showIf: function(d) { return d.newLeads !== false; } }
            ]
        },

        send: {
            label: 'Send email',
            icon: 'bx bx-envelope',
            color: '#556ee6',
            group: 'Email',
            hint: 'An email you write here, a saved template, or one the AI writes.',
            defaults: { mode: 'write', templateId: null, subject: '', body: '', instruction: '', thread: 'reply', approval: 'auto' },
            title: function(d) {
                if (d.mode === 'template') {
                    var t = template(d.templateId);
                    return t ? t.label : 'Saved template (pick one)';
                }
                if (d.mode === 'ai') {
                    return 'The AI writes it';
                }
                return d.subject || 'Email (no subject yet)';
            },
            summary: function(d) {
                var lines = [];
                if (d.mode === 'write' && d.body) {
                    lines.push(clip(d.body, 110));
                }
                if (d.mode === 'ai' && d.instruction) {
                    lines.push(clip(d.instruction, 110));
                }
                lines.push((d.thread === 'new' ? 'New email' : 'Same thread') + (d.mode === 'ai' && d.approval === 'approve' ? ' · waits for your OK' : ''));
                return lines.join('\n');
            },
            fields: function(d, node, ctx) {
                return [
                    { key: 'mode', type: 'radio', label: 'What to send', options: [
                        { value: 'write', label: 'Write it here' },
                        { value: 'template', label: 'A saved template', help: 'From Lead Finder > Templates.' },
                        { value: 'ai', label: 'Let the AI write it', help: 'A new email for each lead, from your instruction.' }
                    ] },
                    { key: 'templateId', type: 'select', label: 'Template', placeholder: '- Pick a template -', options: function() { return ctx.templates; },
                      showIf: function(d) { return d.mode === 'template'; },
                      help: ctx.templates.length ? 'Its subject is used when this starts a thread. "Edit this template" is below.' : 'You have no saved templates yet (Lead Finder > Templates).' },
                    { key: 'subject', type: 'text', label: 'Subject', max: 500, insertTokens: TOKENS, showIf: function(d) { return d.mode === 'write'; },
                      help: 'In the same thread, a follow-up uses "Re: " and the first email\'s subject.' },
                    { key: 'body', type: 'textarea', rows: 9, label: 'Email', insertTokens: TOKENS, showIf: function(d) { return d.mode === 'write'; },
                      help: 'Plain text is fine. The unsubscribe line is added at the bottom.' },
                    { key: 'instruction', type: 'textarea', rows: 6, label: 'Tell the AI what to write', showIf: function(d) { return d.mode === 'ai'; },
                      placeholder: 'e.g. A short, friendly first email. Say one thing about their business. Ask if they want a free demo. Under 90 words.',
                      help: 'It also reads "About your offer" (flow settings) and the emails before it.' },
                    { key: 'thread', type: 'radio', label: 'Thread', options: [
                        { value: 'reply', label: 'Same thread', help: 'As a reply to the last email (Re:). The first email always starts a thread.' },
                        { value: 'new', label: 'A new email', help: 'With its own subject.' }
                    ] },
                    { key: 'approval', type: 'radio', label: 'Before it goes out', showIf: function(d) { return d.mode === 'ai'; }, options: [
                        { value: 'auto', label: 'Send on its own' },
                        { value: 'approve', label: 'Let me approve it first', help: 'It waits on the Review page.' }
                    ] }
                ];
            },
            actions: [{
                label: 'Edit this template',
                icon: 'bx bx-edit-alt',
                help: 'Change the saved template\'s words here. Every flow that uses it sends the new words.',
                showIf: function(d) { return d.mode === 'template' && !!d.templateId; },
                run: function(node) { return editTemplate(node.data.templateId); }
            }, {
                label: 'Try it',
                icon: 'bx bx-play',
                help: 'See it for a sample business. With "Let the AI write it" this uses the real AI (a little credit).',
                run: function(node) { return tryStep(node); }
            }]
        },

        wait: {
            label: 'Wait',
            icon: 'bx bx-time-five',
            color: '#f1b44c',
            group: 'Timing',
            hint: 'Pause before the next step.',
            defaults: { amount: 2, unit: 'days', weekdaysOnly: false, sendingHours: false },
            title: function(d) { return 'Wait ' + dur(d.amount, d.unit); },
            summary: function(d) {
                return [d.weekdaysOnly ? 'Weekdays only' : '', d.sendingHours ? 'then until sending hours' : ''].filter(Boolean).join(' · ');
            },
            fields: [
                { key: 'amount', type: 'number', label: 'How long', min: 1, max: 525600, col: 6 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 },
                { key: 'weekdaysOnly', type: 'checkbox', label: 'Count weekdays only (skip Saturday and Sunday)' },
                { key: 'sendingHours', type: 'checkbox', label: 'Then wait for my sending hours' }
            ]
        },

        wait_reply: {
            label: 'Wait for a reply',
            icon: 'bx bx-hourglass',
            color: '#50a5f1',
            group: 'Timing',
            hint: 'Splits into "Replied" and "No reply after ...".',
            defaults: { amount: 3, unit: 'days', weekdaysOnly: true },
            branches: function(d) {
                return [{ key: 'replied', label: 'Replied' }, { key: 'no_reply', label: 'No reply after ' + dur(d.amount, d.unit) }];
            },
            continueBranch: 'no_reply',
            title: function(d) { return 'Wait up to ' + dur(d.amount, d.unit) + ' for a reply'; },
            summary: function(d) { return d.weekdaysOnly ? 'Weekdays only' : ''; },
            editorNote: 'If they reply in time, the lead goes down "Replied" right away. If not, down "No reply".',
            fields: [
                { key: 'amount', type: 'number', label: 'Wait up to', min: 1, max: 525600, col: 6 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 },
                { key: 'weekdaysOnly', type: 'checkbox', label: 'Count weekdays only (skip Saturday and Sunday)' }
            ]
        },

        decision: {
            label: 'AI decision',
            icon: 'bx bx-git-branch',
            color: '#7c5cdb',
            group: 'AI',
            hint: 'The AI reads their reply and picks a path.',
            defaults: function() {
                return {
                    instruction: '',
                    branches: [
                        { key: 'interested', label: 'Interested', description: 'They want to know more, see a demo, talk, or try it.' },
                        { key: 'price', label: 'Asks the price', description: 'They ask how much it costs or about plans.' },
                        { key: 'later', label: 'Not now', description: 'Maybe later, busy now, or ask again in a few months.' },
                        { key: 'no', label: 'Not interested', description: 'They say no, or that they do not need it.' }
                    ]
                };
            },
            branches: function(d) {
                return (d.branches || []).filter(function(b) { return b.key !== 'other'; }).map(function(b) {
                    return { key: b.key, label: b.label || 'Choice' };
                }).concat([{ key: 'other', label: 'Anything else' }]);
            },
            continueBranch: 'other',
            title: function() { return 'If they replied...'; },
            summary: function(d) {
                return (d.branches || []).map(function(b) { return b.label; }).filter(Boolean).concat(['Anything else']).join(' / ');
            },
            editorNote: 'The AI reads their newest reply and the emails before it, then picks one path. "Anything else" is always there for replies that fit no choice. A reply that asks to stop always goes on the do-not-email list.',
            fields: [
                { key: 'instruction', type: 'textarea', rows: 3, label: 'Anything the AI should know? (optional)',
                  placeholder: 'e.g. "Interested" includes asking for a demo or a call. A question about features is "Interested".' },
                { key: 'branches', type: 'list', label: 'Choices', itemLabel: 'Choice', addLabel: 'Add a choice', min: 1, max: 12, keyField: 'key',
                  help: 'Give each one a short name and say when to pick it.',
                  newItem: function() { return { label: '', description: '' }; },
                  fields: [
                      { key: 'label', type: 'text', label: 'Name', max: 60, placeholder: 'e.g. Wants a demo' },
                      { key: 'description', type: 'textarea', rows: 2, label: 'When to pick it', max: 300, placeholder: 'e.g. They ask for a demo, a call or a video.' }
                  ] }
            ],
            actions: [TRY_REPLY]
        },

        ai_reply: {
            label: 'AI reply',
            icon: 'bx bx-bot',
            color: '#e83e8c',
            group: 'AI',
            hint: 'The AI answers their reply.',
            defaults: {
                instruction: 'Answer their reply in 2 to 4 short sentences, like a person would. Use only the facts given. If they want to talk, offer a short call and ask what time works.',
                facts: '',
                approval: 'approve',
                delayMin: 20,
                delayMax: 90
            },
            title: function(d) { return d.approval === 'auto' ? 'The AI answers (sends on its own)' : 'The AI answers (you approve)'; },
            summary: function(d) {
                return clip(d.instruction, 100) + '\nGoes out ' + (parseInt(d.delayMin, 10) || 0) + ' to ' + (parseInt(d.delayMax, 10) || 0) + ' min later';
            },
            fields: [
                { key: 'instruction', type: 'textarea', rows: 5, label: 'How should the AI answer?' },
                { key: 'facts', type: 'textarea', rows: 4, label: 'Facts it may use (optional)', max: 4000,
                  placeholder: 'e.g. 1,500 pesos a month. Free 14-day trial. Book a call: https://...',
                  help: 'Plus "About your offer" in the flow settings. The AI does not make up prices or promises.' },
                { key: 'approval', type: 'radio', label: 'Before it goes out', options: [
                    { value: 'approve', label: 'Let me approve it first', help: 'It waits on the Review page, where you can edit it.' },
                    { value: 'auto', label: 'Send on its own' }
                ] },
                { key: 'delayMin', type: 'number', label: 'Wait at least', suffix: 'min', min: 0, max: 1440, col: 6 },
                { key: 'delayMax', type: 'number', label: 'and at most', suffix: 'min', min: 0, max: 1440, col: 6 },
                { type: 'note', text: 'A random wait in that range makes it feel like a person answered. It still goes out only within your sending hours.' }
            ],
            actions: [TRY_REPLY]
        },

        mark: {
            label: 'Notify me / mark',
            icon: 'bx bx-bell',
            color: '#fd7e14',
            group: 'Other',
            hint: 'Tell you, and mark the lead (interested, stage).',
            defaults: { notify: true, message: '', emailMe: false, interest: '', stage: '' },
            title: function(d) { return d.message ? d.message : (d.notify || d.emailMe ? 'Notify me' : 'Mark the lead'); },
            summary: function(d) {
                return [
                    d.notify ? 'Shows in Review' : '',
                    d.emailMe ? 'Emails you' : '',
                    d.interest ? 'Marks: ' + (INTEREST[d.interest] || d.interest) : '',
                    d.stage ? 'Stage: ' + d.stage : ''
                ].filter(Boolean).join(' · ');
            },
            fields: [
                { key: 'notify', type: 'checkbox', label: 'Tell me on the Review page ("For you")' },
                { key: 'emailMe', type: 'checkbox', label: 'Also email me' },
                { key: 'message', type: 'text', label: 'Message', max: 500, placeholder: 'e.g. Wants a demo - call them today',
                  showIf: function(d) { return d.notify || d.emailMe; } },
                { key: 'interest', type: 'select', label: 'Mark the lead as', options: [
                    { value: '', label: 'Leave it as it is' },
                    { value: 'interested', label: 'Interested' },
                    { value: 'not_interested', label: 'Not interested' },
                    { value: 'unknown', label: 'Unknown' }
                ] },
                { key: 'stage', type: 'text', label: 'Stage (optional)', max: 60, placeholder: 'e.g. Demo booked', help: 'A short word, shown in this flow\'s lead list and timeline.' }
            ]
        },

        handoff: {
            label: 'Hand over to me',
            icon: 'bx bx-user-check',
            color: '#0f9d8a',
            group: 'Other',
            terminal: true,
            hint: 'The flow stops and you carry on with them yourself, in the Inbox.',
            defaults: { note: '', notify: true, emailMe: false, interest: '' },
            title: function(d) { return d.note ? d.note : 'Hand over to me'; },
            summary: function(d) {
                return [
                    'Opens in the Inbox',
                    d.notify ? 'Shows in Review' : '',
                    d.emailMe ? 'Emails you' : '',
                    d.interest ? 'Marks: ' + (INTEREST[d.interest] || d.interest) : ''
                ].filter(Boolean).join(' · ');
            },
            editorNote: 'Usually the last step: once the flow has made contact (they said yes, asked something only you can answer), it stops here and you take the conversation from there.',
            fields: [
                { key: 'note', type: 'text', label: 'Note for you (optional)', max: 300, placeholder: 'e.g. Wants a call - send them times' },
                { key: 'notify', type: 'checkbox', label: 'Tell me on the Review page ("For you")' },
                { key: 'emailMe', type: 'checkbox', label: 'Also email me' },
                { key: 'interest', type: 'select', label: 'Mark the lead as', options: [
                    { value: '', label: 'Leave it as it is' },
                    { value: 'interested', label: 'Interested' },
                    { value: 'not_interested', label: 'Not interested' },
                    { value: 'unknown', label: 'Unknown' }
                ] },
                { type: 'note', text: 'Their conversation opens in Mailbox &gt; Inbox, in this flow\'s mailbox, and the flow sends them nothing more. From the Inbox you reply, or move them into another flow (for example another company\'s).' }
            ]
        },

        end: {
            label: 'End',
            icon: 'bx bx-stop-circle',
            color: '#74788d',
            group: 'Other',
            terminal: true,
            hint: 'The flow ends for this lead.',
            defaults: { outcome: '' },
            title: function(d) { return d.outcome || 'End'; },
            fields: [
                { key: 'outcome', type: 'text', label: 'What happened (optional)', max: 120, placeholder: 'e.g. Not interested', help: 'Shown in the lead\'s timeline.' }
            ]
        },

        goto: {
            label: 'Go to step',
            icon: 'bx bx-redo',
            color: '#343a40',
            group: 'Other',
            terminal: true,
            hint: 'Jump to another step, e.g. back to "If they replied...".',
            defaults: { target: '' },
            title: function(d, node, ctx, b) {
                var label = d.target ? b.nodeLabel(d.target) : '';
                return d.target ? 'Go to ' + (label || 'a step that was removed') : 'Go to... (pick a step)';
            },
            fields: [
                { key: 'target', type: 'node', label: 'Go to which step?', filter: function(n) { return n.kind !== 'start'; } },
                { type: 'note', text: 'For a loop, put a Wait or a "Wait for a reply" in it, so nobody gets emails back to back.' }
            ]
        }
    };

    // ==================== edit a saved template ====================

    var tpl = { ready: false, body: '', lastFocused: 'body', resolve: null, saved: null };

    function tplEditor() {
        return window.tinymce ? tinymce.get('tplBody') : null;
    }

    function bootTemplateEditor() {
        if (tpl.ready) {
            var editor = tplEditor();
            if (editor) {
                editor.setContent(tpl.body || '');
            }
            return;
        }
        tpl.ready = true;
        tinymce.init({
            selector: '#tplBody',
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
                editor.on('focus', function() { tpl.lastFocused = 'body'; });
            },
            init_instance_callback: function(editor) {
                editor.setContent(tpl.body || '');
            }
        });
    }

    // Opens over the step editor; resolves (for the step's action box) when it closes.
    function editTemplate(id) {
        return new Promise(function(resolve, reject) {
            $.get(URLS.templateGet, { id: id }).done(function(res) {
                if (!res.success) {
                    reject(new Error(res.message));
                    return;
                }
                var t = res.data;
                $('#tplId').val(t.id);
                $('#tplName').val(t.name);
                $('#tplSubject').val(t.subjectTemplate);
                $('#tplActive').prop('checked', !!t.isActive);
                $('#tplSubjectStar').toggleClass('d-none', !t.firstEmail);
                $('#tplSubjectHelp').text(t.firstEmail
                    ? 'A flow sends this as a first email, so it needs a subject.'
                    : 'In the same thread a follow-up goes as "Re: " + the first email\'s subject, so this can stay empty.');
                $('#templateModalLabel').html('<i class="bx bx-envelope me-2"></i>Edit the template: ' + esc(t.name));
                tpl.body = t.bodyTemplate;
                tpl.lastFocused = 'body';
                tpl.saved = null;
                tpl.resolve = resolve;
                bootstrap.Modal.getOrCreateInstance(document.getElementById('templateModal')).show();
            }).fail(function(xhr) {
                reject(new Error(xhr.responseJSON?.message || 'Could not open the template.'));
            });
        });
    }

    $('#templateModal').on('show.bs.modal', function() {
        // Above the step editor: lift the backdrop Bootstrap adds next.
        setTimeout(function() { $('.modal-backdrop').last().addClass('aif-over-drawer'); }, 0);
    }).on('shown.bs.modal', function() {
        $('.modal-backdrop').last().addClass('aif-over-drawer');
        bootTemplateEditor();
    }).on('hidden.bs.modal', function() {
        if (tpl.resolve) {
            var t = tpl.saved;
            tpl.resolve(t ? { title: 'Saved: ' + t.name, subject: t.subject || '', text: 'Every flow that uses this template sends the new words.' + (t.off ? ' It is switched off, so leads skip it.' : '') } : null);
            tpl.resolve = null;
        }
    }).on('keydown', function(e) {
        // Keys here are for the modal, not for the builder behind it (Escape, Ctrl+S).
        e.stopPropagation();
    });

    $(document).on('focusin', function(e) {
        if ($(e.target).closest('.tox-tinymce-aux, .tox-dialog, .tox-silver-sink').length) {
            e.stopImmediatePropagation();
        }
    });

    $('#tplSubject').on('focus', function() { tpl.lastFocused = 'subject'; });

    $('#tplPlaceholders').on('click', '.placeholder-btn', function() {
        var token = $(this).data('token');
        if (tpl.lastFocused === 'subject' && token !== '{unsubscribe_link}') {
            var input = document.getElementById('tplSubject');
            var pos = input.selectionStart || input.value.length;
            input.value = input.value.slice(0, pos) + token + input.value.slice(pos);
            input.focus();
            return;
        }
        var editor = tplEditor();
        if (editor) {
            editor.insertContent(token === '{unsubscribe_link}' ? '<a href="{unsubscribe_link}">unsubscribe</a>' : token);
            editor.focus();
        }
    });

    $('#tplSave').on('click', function() {
        var $btn = $(this);
        var editor = tplEditor();
        var payload = {
            id: $('#tplId').val(),
            name: $('#tplName').val(),
            subjectTemplate: $('#tplSubject').val(),
            bodyTemplate: editor ? editor.getContent() : $('#tplBody').val(),
            isActive: $('#tplActive').is(':checked') ? 1 : 0
        };
        if (!$('<div>').html(payload.bodyTemplate).text().trim()) {
            toastr.error('Write the email first.');
            return;
        }

        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Saving');
        $.post(URLS.templateSave, payload).done(function(res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            var saved = res.data.template;
            CTX.templates = CTX.templates.map(function(t) { return String(t.value) === String(saved.value) ? saved : t; });
            if (builder) {
                builder.setContext({ templates: CTX.templates });
                builder.validate();
            }
            tpl.saved = saved;
            toastr.success(res.message);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('templateModal')).hide();
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not save the template.');
        }).always(function() {
            $btn.prop('disabled', false).html('<i class="bx bx-save me-1"></i>Save the template');
        });
    });

    // ==================== load, save, switch ====================

    function settingsPayload() {
        return {
            name: $('#flowName').val(),
            aboutOffer: $('#aboutOffer').val(),
            replyRule: $('input[name=replyRule]:checked').val() || 'stop',
            replyTarget: $('#replyTarget').val() || '',
            companyId: $('#flowCompany').val() || '',
            weekends: $('input[name=weekends]:checked').val() || 'run',
            sendTimes: $('input[name=sendTimes]:checked').val() || 'reading'
        };
    }

    // Which mailbox the flow sends from, and its pace today.
    function mailboxHint() {
        var id = $('#flowCompany').val();
        var box = MAIN_MAILBOX;
        for (var i = 0; i < COMPANIES.length; i++) {
            if (String(COMPANIES[i].value) === String(id)) { box = COMPANIES[i]; }
        }
        var html = '<i class="bx bx-envelope me-1 text-primary"></i><span class="text-dark">Sends from ' + esc(box.mailbox) + '</span>' +
            (box.ready ? '<span class="text-secondary"> &middot; today up to ' + esc(box.capToday) + ' emails from this mailbox, for all its flows</span>'
                : ' <span class="badge bg-warning text-dark ms-1">Not set up</span> <a href="{{ route('mailbox.settings') }}?tab=' + (id ? 'companies' : 'smtp') + '">Set it up</a>');
        if (!COMPANIES.length) {
            html += '<span class="text-secondary"> &middot; to send as anee.io, TouristGuide.ph, Meetly and our other businesses from their own addresses, set them up in <a href="{{ route('mailbox.settings', ['tab' => 'companies']) }}">Mailbox &gt; Settings &gt; Company mailboxes</a></span>';
        }
        var weekends = $('input[name=weekends]:checked').val() || 'run';
        if (weekends !== 'run') {
            html += '<br><i class="bx bx-calendar-x me-1 text-primary"></i><span class="text-dark">' + (weekends === 'pause' ? 'Paused on weekends' : 'No emails on weekends') + '</span>' +
                '<span class="text-secondary"> &middot; ' + (weekends === 'pause' ? 'nothing happens on Saturday and Sunday; it carries on from Monday' : 'its emails wait until Monday') + '</span>';
        }
        if (($('input[name=sendTimes]:checked').val() || 'reading') === 'reading') {
            html += '<br><i class="bx bx-alarm me-1 text-primary"></i><span class="text-dark">Sends at reading times</span>' +
                '<span class="text-secondary"> &middot; first emails and follow-ups go in each lead\'s morning reading time, picked by the system</span>';
        }
        $('#flowMailboxHint').html(html);
    }

    function fillReplyTargets(selected) {
        var $sel = $('#replyTarget');
        var keep = selected !== undefined ? selected : $sel.val();
        var html = '<option value="">- Pick a step -</option>';
        (builder ? builder.nodes() : []).forEach(function(n) {
            if (n.kind !== 'start') {
                html += '<option value="' + esc(n.id) + '">' + esc(n.label) + '</option>';
            }
        });
        $sel.html(html).val(keep || '');
        $sel.prop('disabled', $('input[name=replyRule]:checked').val() !== 'goto');
    }

    var TOTALS = [
        ['inFlow', 'In the flow', 'bx-git-branch'],
        ['approval', 'Waiting for your OK', 'bx-message-square-check', true],
        ['needsYou', 'Needs you', 'bx-user-voice', true],
        ['finished', 'Finished', 'bx-flag'],
        ['entered', 'Went in (all time)', 'bx-log-in-circle'],
        ['sent', 'Emails sent', 'bx-paper-plane'],
        ['opened', 'Opened', 'bx-envelope-open'],
        ['replied', 'Replied', 'bx-conversation']
    ];
    var totalsShown = null;
    $('#totals').on('click', '[data-emails]', function() {
        LfEmails.open({ flowId: FLOW_ID, kind: String($(this).data('emails')) });
    });

    function renderTotals(t) {
        if (!t) {
            return;
        }
        var still = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        var first = totalsShown === null;
        if (first) {
            totalsShown = {};
            $('#totals').html(TOTALS.map(function(d, i) {
                // "Emails sent", "Opened" and "Replied" open the list of those emails / replies (LfEmails, partials/_flow-emails)
                var list = d[0] === 'sent' || d[0] === 'opened' || d[0] === 'replied';
                var tag = list ? 'button' : 'div';
                return '<' + tag + (list ? ' type="button" data-emails="' + d[0] + '" title="' + ({ sent: 'See the emails sent', opened: 'See who opened', replied: 'See what they replied' })[d[0]] + '"' : '') +
                    ' class="aif-total' + (list ? ' aif-total-btn' : '') + (still ? '' : ' aif-enter') + '" data-total="' + d[0] + '" style="--aif-delay: ' + (i * 45) + 'ms">' +
                    '<span class="aif-total-icon" aria-hidden="true"><i class="bx ' + d[2] + '"></i></span>' +
                    '<span><small class="text-secondary">' + d[1] + (list ? ' <i class="bx bx-chevron-right" aria-hidden="true"></i>' : '') + '</small><strong class="text-dark">0</strong></span></' + tag + '>';
            }).join(''));
        }
        TOTALS.forEach(function(d, i) {
            var to = Number(t[d[0]] || 0);
            var from = first ? 0 : (totalsShown[d[0]] || 0);
            totalsShown[d[0]] = to;
            var $tile = $('#totals [data-total="' + d[0] + '"]').toggleClass('is-hot', !!d[3] && to > 0);
            var el = $tile.find('strong')[0];
            if (!el) {
                return;
            }
            if (still || from === to || !window.requestAnimationFrame) {
                el.textContent = to.toLocaleString();
                return;
            }
            var delay = first ? i * 45 + 150 : 0;
            var start = null;
            var frame = function(ts) {
                if (start === null) { start = ts + delay; }
                var p = Math.max(0, Math.min(1, (ts - start) / 700));
                el.textContent = Math.round(from + (to - from) * (1 - Math.pow(1 - p, 3))).toLocaleString();
                if (p < 1) { window.requestAnimationFrame(frame); }
            };
            window.requestAnimationFrame(frame);
            setTimeout(function() { if (totalsShown[d[0]] === to) { el.textContent = to.toLocaleString(); } }, delay + 850);
        });
    }

    // The numbers on the steps open what they count (builder 1.4.0): the emails a step sent and
    // who opened them, the replies that came in at a step, the replies down an AI decision's
    // path or a "Wait for a reply" step's Replied path, and the drafts waiting for your OK;
    // (2026-12-25) "N here": who is at the step now, with what comes next for each (openHere).
    function statOpen(info) {
        if (info.branch) {
            if (info.kind === 'decision') {
                return 'See the replies that went to "' + info.label + '"';
            }
            return info.kind === 'wait_reply' && info.branch === 'replied' ? 'See what they replied' : null;
        }
        return ({
            'sent': 'See the emails this step sent',
            'opened': 'See who opened them',
            'replied': 'See what they replied',
            'to approve': 'Open the Review page to approve them',
            'here': 'See who is at this step now and what comes next for each'
        })[info.words] || null;
    }

    function onStat(info) {
        if (info.branch) {
            LfEmails.open({ flowId: FLOW_ID, kind: 'replied', nodeId: info.nodeId, branch: info.branch });
        } else if (info.words === 'to approve') {
            window.open('{{ route('outreach.aiflows.review') }}', '_blank', 'noopener');
        } else if (info.words === 'here') {
            openHere(info.nodeId);
        } else {
            LfEmails.open({ flowId: FLOW_ID, kind: info.words, nodeId: info.nodeId });
        }
    }

    function renderReview(counts) {
        if (!counts) {
            return;
        }
        var waiting = counts.approvals + counts.needsYou + counts.notices;
        $('#reviewBadge').text(waiting).toggleClass('d-none', waiting === 0);
    }

    function letsNewLeadsIn() {
        var flow = builder ? builder.getFlow() : null;
        var start = flow && flow.steps && flow.steps[0] && flow.steps[0].kind === 'start' ? flow.steps[0] : null;
        return !start || !start.data || start.data.newLeads !== false;
    }

    function setSwitch(on) {
        $('#flowSwitch').prop('checked', on);
        $('#flowSwitchLabel').text(on ? (letsNewLeadsIn() ? 'On: new leads go in' : 'On: only the leads already in it carry on') : 'Off');
        if (builder) { builder.setLive(on); }   // the connectors flow while it is on
    }

    function save(flow, confirmed) {
        return new Promise(function(resolve) {
            var payload = $.extend({ id: FLOW_ID, graph: JSON.stringify(flow), confirm: confirmed ? 1 : 0 }, settingsPayload());

            $.post(URLS.save, payload).done(function(res) {
                if (!res.success) {
                    toastr.error(res.message);
                    resolve(false);
                    return;
                }
                builder.setFlow(res.data.graph, { keepHistory: true, validate: false });
                builder.setProblems({ errors: res.data.errors, warnings: res.data.warnings });
                builder.setStats(res.data.stats);
                renderTotals(res.data.stats.totals);
                fillReplyTargets();
                document.title = res.data.flow.name + ' - Flow';
                if (res.data.errors.length) {
                    toastr.warning(res.message);
                } else {
                    toastr.success(res.message);
                }
                resolve(true);
            }).fail(function(xhr) {
                var r = xhr.responseJSON || {};
                if (xhr.status === 409 && r.data && r.data.needsConfirm) {
                    builder.confirm({ title: r.data.title || 'Some leads are at steps you removed', text: r.message, okText: r.data.okText || 'Save anyway', danger: true }).then(function(ok) {
                        if (ok) {
                            save(flow, true).then(resolve);
                        } else {
                            resolve(false);
                        }
                    });
                    return;
                }
                if (r.data && r.data.errors) {
                    builder.setProblems(r.data);
                }
                toastr.error(r.message || 'Could not save the flow.');
                resolve(false);
            });
        });
    }

    function validate(flow) {
        return new Promise(function(resolve) {
            $.post(URLS.check, { graph: JSON.stringify(flow) }).done(function(res) {
                resolve(res.success ? res.data : null);
            }).fail(function() {
                resolve(null);
            });
        });
    }

    function start() {
        $.get(URLS.get, { id: FLOW_ID }).done(function(res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            var d = res.data;
            builder = AiFlowBuilder.create(document.getElementById('flowBuilder'), {
                kinds: KINDS,
                flow: d.graph,
                stats: d.stats,
                statOpen: statOpen,
                onStat: onStat,
                live: !!d.flow.on,
                context: CTX,
                height: 'calc(100vh - 230px)',
                validate: validate,
                onSave: save,
                onChange: function() {
                    fillReplyTargets();
                    setSwitch($('#flowSwitch').is(':checked'));
                }
            });
            builder.setProblems({ errors: d.errors, warnings: d.warnings });
            fillReplyTargets(d.flow.replyTarget);
            renderTotals(d.stats.totals);
            renderReview(d.review);
            setSwitch(d.flow.on);
            builder.markSaved();
        }).fail(function(xhr) {
            $('#flowBuilder').html('<p class="text-danger text-center py-5 mb-0">' + esc(xhr.responseJSON?.message || 'Could not load the flow.') + '</p>');
        });
    }

    $('#flowName, #aboutOffer').on('input', function() {
        if (builder) {
            builder.setDirty(true);
        }
    });

    $('#flowCompany').on('change', function() {
        mailboxHint();
        if (builder) {
            builder.setDirty(true);
        }
    });
    mailboxHint();

    $('input[name=weekends], input[name=sendTimes]').on('change', function() {
        mailboxHint();
        if (builder) {
            builder.setDirty(true);
        }
    });

    $('input[name=replyRule], #replyTarget').on('change', function() {
        $('#replyTarget').prop('disabled', $('input[name=replyRule]:checked').val() !== 'goto');
        if (builder) {
            builder.setDirty(true);
        }
    });

    $('#flowSwitch').on('change', function() {
        var on = this.checked;
        var $sw = $(this).prop('disabled', true);

        var send = function() {
            $.post(URLS.toggle, { id: FLOW_ID, on: on ? 1 : 0 }).done(function(res) {
                if (res.success) {
                    setSwitch(res.data.flow.on);
                    toastr.success(res.message, '', { timeOut: 8000 });
                } else {
                    setSwitch(!on);
                    toastr.error(res.message);
                }
            }).fail(function(xhr) {
                setSwitch(!on);
                var r = xhr.responseJSON || {};
                if (r.data && r.data.errors) {
                    builder.setProblems({ errors: r.data.errors, warnings: [] });
                }
                toastr.error(r.message || 'Could not switch the flow.', '', { timeOut: 8000 });
            }).always(function() {
                $sw.prop('disabled', false);
            });
        };

        if (on && builder && builder.isDirty()) {
            builder.save().then(function(ok) {
                if (ok) {
                    send();
                } else {
                    setSwitch(false);
                    $sw.prop('disabled', false);
                }
            });
        } else {
            send();
        }
    });

    // ==================== leads in the flow ====================

    var STATUS_BADGE = {
        active: 'bg-primary', approval: 'bg-warning text-dark', needs_you: 'bg-danger', done: 'bg-success', stopped: 'bg-secondary'
    };

    /* When the lead's next email is expected to go out (the server plays the sender's own rules forward). */
    function nextCell(n) {
        if (!n) {
            return '<span class="text-secondary">&ndash;</span>';
        }
        var html = '<small class="text-secondary">' + esc(n.what) + '</small><br>';
        if (n.text) {
            html += '<span class="text-dark fw-semibold aif-next-time"' + (n.at ? ' title="' + esc(n.at + (n.until ? ' to ' + n.until : '') + ' (Manila)') + '"' : '') + '>'
                + (n.about && !n.until ? 'about ' : '') + esc(n.text) + '</span>'
                + (n.in ? ' <small class="text-secondary text-nowrap">' + esc(n.in) + '</small>' : '');
        } else if (n.held) {
            html += '<span class="badge bg-warning text-dark">On hold</span>';
        }
        if (n.if) {
            html += '<br><small class="text-dark">' + esc(n.if) + '</small>';
        }
        if (n.why) {
            html += '<br><small class="' + (n.held ? 'text-danger' : 'text-secondary') + '">' + esc(n.why) + '</small>';
        }
        return html;
    }

    /*
     * One lead's row: in "Leads in this flow" (with the step it is at and the run's note there),
     * or at one step (atStep, the hereModal: no step column, the note under the status).
     */
    function runRow(r, atStep) {
        var note = r.note ? '<br><small class="text-secondary">' + esc(r.note) + '</small>' : '';
        return '<tr>' +
            '<td><span class="fw-semibold text-dark">' + esc(r.lead) + '</span><br><small class="text-secondary">' + esc(r.email) + '</small>' +
                (r.stage ? ' <span class="badge bg-light text-dark">' + esc(r.stage) + '</span>' : '') +
                (atStep && r.place ? '<br><small class="text-secondary">' + esc(r.place) + '</small>' : '') + '</td>' +
            (atStep ? '' : '<td><span class="text-dark small">' + esc(r.step || '-') + '</span>' + note + '</td>') +
            '<td><span class="badge ' + (STATUS_BADGE[r.status] || 'bg-light text-dark') + '">' + esc(r.statusLabel) + '</span>' + (atStep ? note : '') + '</td>' +
            '<td class="aif-next">' + nextCell(r.next) + '</td>' +
            '<td class="text-center text-dark">' + r.sent +
                (r.opened ? '<br><small class="text-success text-nowrap" title="' + esc('Last opened ' + r.openedWhen) + '"><i class="bx bx-envelope-open"></i> ' + r.opened + ' opened</small>' : '') + '</td>' +
            '<td class="text-secondary small">' + esc(r.when) + '</td>' +
            '<td class="text-end"><button type="button" class="btn btn-sm btn-light open-timeline" data-run="' + r.id + '"><i class="bx bx-history me-1"></i>Timeline<span class="visually-hidden"> of ' + esc(r.lead) + '</span></button></td>' +
            '</tr>';
    }

    function loadRuns() {
        $.get(URLS.runs, { id: FLOW_ID, show: showRuns }).done(function(res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            var runs = res.data.runs;
            if (!runs.length) {
                $('#runRows').html('<tr><td colspan="7" class="text-center py-4"><p class="text-dark mb-1">No leads here.</p><small class="text-secondary">Leads go in when the flow is on and automatic sending is on.</small></td></tr>');
                return;
            }
            $('#runRows').html(runs.map(function(r) { return runRow(r, false); }).join(''));
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not load the leads.');
        });
    }

    // ==================== who is at one step now (2026-12-25) ====================
    // A step's "N here" on the canvas: the leads at that step now (the runs list's nodeId), each
    // with its status, its note and what comes next (the Next email column). Timeline opens over
    // it; closing the timeline comes back here.

    var here = { nodeId: '', asked: 0, back: false };

    function openHere(nodeId) {
        here.nodeId = String(nodeId || '');
        var node = (builder ? builder.nodes() : []).filter(function(n) { return n.id === here.nodeId; })[0];
        $('#hereSub').text(node ? node.label : '');
        $('#hereHint').text('');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('hereModal')).show();
        loadHere();
    }

    function loadHere() {
        var ask = ++here.asked;
        $('#hereRows').html('<tr><td colspan="6" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>Loading&hellip;</td></tr>');
        $.get(URLS.runs, { id: FLOW_ID, nodeId: here.nodeId }).done(function(res) {
            if (ask !== here.asked) {
                return;
            }
            if (!res.success) {
                $('#hereRows').html('<tr><td colspan="6" class="text-center text-danger py-4">' + esc(res.message) + '</td></tr>');
                return;
            }
            var d = res.data;
            var runs = d.runs || [];
            if (d.step) {
                $('#hereSub').text(d.step.label);
            }
            if (!runs.length) {
                $('#hereHint').text('');
                $('#hereRows').html('<tr><td colspan="6" class="text-center py-4"><i class="bx bx-map-pin text-secondary" style="font-size: 2.5rem;" aria-hidden="true"></i>' +
                    '<p class="text-dark mt-2 mb-1">Nobody is at this step now.</p><small class="text-secondary">They moved on since the numbers were drawn. The numbers on the flow are drawn again when you close this.</small></td></tr>');
                return;
            }
            var total = Number(d.total || runs.length);
            $('#hereHint').text(total.toLocaleString() + (total === 1 ? ' lead is' : ' leads are') + ' at this step now, the one that changed last first. ' +
                '"Next email" says what comes next for each and when; Timeline shows how they got here and can move them to another step.' +
                (total > runs.length ? ' The newest ' + runs.length + ' are shown.' : ''));
            $('#hereRows').html(runs.map(function(r) { return runRow(r, true); }).join(''));
        }).fail(function(xhr) {
            if (ask !== here.asked) {
                return;
            }
            $('#hereRows').html('<tr><td colspan="6" class="text-center text-danger py-4">' + esc(xhr.responseJSON?.message || 'Could not load the leads.') + '</td></tr>');
        });
    }

    $('#hereRefresh').on('click', function() {
        loadHere();
        refreshNumbers();
    });

    // the numbers on the flow, drawn again when the list closes (a lead may have moved on)
    $('#hereModal').on('hidden.bs.modal', function() {
        if (!here.back) {
            refreshNumbers();
        }
    });

    // closing a timeline opened from the list comes back to the list, read again
    $('#aifTimelineModal').on('hidden.bs.modal', function() {
        if (here.back) {
            here.back = false;
            openHere(here.nodeId);
        }
    });

    function refreshNumbers() {
        $.get(URLS.get, { id: FLOW_ID }).done(function(res) {
            if (res.success && builder) {
                builder.setStats(res.data.stats);
                renderTotals(res.data.stats.totals);
                renderReview(res.data.review);
            }
        });
    }

    $('[data-show]').on('click', function() {
        $('[data-show]').removeClass('active');
        $(this).addClass('active');
        showRuns = $(this).data('show');
        loadRuns();
    });

    $('#refreshRuns').on('click', function() {
        loadRuns();
        refreshNumbers();
    });

    $(document).on('click', '.open-timeline', function() {
        var run = $(this).data('run');
        if ($(this).closest('#hereModal').length) {
            // one modal at a time: the list closes first, and comes back when the timeline closes
            here.back = true;
            $('#hereModal').one('hidden.bs.modal', function() {
                AiFlowTimeline.open(run);
            });
            bootstrap.Modal.getOrCreateInstance(document.getElementById('hereModal')).hide();
            return;
        }
        AiFlowTimeline.open(run);
    });

    AiFlowTimeline.onChange = function() {
        loadRuns();
        refreshNumbers();
    };
    // (2026-12-25) a lead moved to another step from the replies list
    LfEmails.onChange = AiFlowTimeline.onChange;

    start();
    loadRuns();
});
</script>
@endsection
