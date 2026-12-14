@extends('layouts.master')

@section('title') {{ $flow->name }} - AI Flow @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<!-- Shared flow builder -->
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.0.0" rel="stylesheet" type="text/css" />

<style>
.aif-name { font-size: 17px; font-weight: 600; }
.aif-totals { display: flex; flex-wrap: wrap; gap: 10px; }
.aif-total { min-width: 120px; padding: 8px 14px; border: 1px solid #e9ebf3; border-radius: 8px; background: #fff; }
.aif-total small { display: block; font-size: 12px; }
.aif-total strong { font-size: 18px; }
.aif-builder-card .card-body { padding: 12px; }
.aif-runs-table td { vertical-align: middle; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') AI Flow @endslot
@endcomponent

<!-- Name, on/off, settings -->
<div class="card">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-lg-5">
                <label for="flowName" class="form-label text-dark fw-semibold">Flow name</label>
                <input type="text" class="form-control aif-name" id="flowName" maxlength="190" value="{{ $flow->name }}">
            </div>
            <div class="col-lg-4">
                <div class="form-check form-switch form-switch-lg mb-1">
                    <input class="form-check-input" type="checkbox" role="switch" id="flowSwitch" @checked($flow->isOn())>
                    <label class="form-check-label fw-semibold text-dark" for="flowSwitch" id="flowSwitchLabel">{{ $flow->isOn() ? 'On: new leads go in' : 'Off' }}</label>
                </div>
                <small class="text-body-secondary">Sending also needs the automatic sending switch in <a href="{{ route('outreach.flow') }}">Email Flow</a>.</small>
            </div>
            <div class="col-lg-3 text-lg-end">
                <a href="{{ route('outreach.aiflows.review') }}" class="btn btn-light mb-1">
                    <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                </a>
                <a href="{{ route('outreach.aiflows') }}" class="btn btn-light mb-1"><i class="bx bx-list-ul me-1"></i>All flows</a>
            </div>
        </div>

        <div class="mt-3">
            <a class="fw-semibold" data-bs-toggle="collapse" href="#flowSettings" role="button" aria-expanded="false" aria-controls="flowSettings">
                <i class="bx bx-cog me-1"></i>Flow settings: your offer, and replies at other steps
            </a>
            <div class="collapse mt-3" id="flowSettings">
                <div class="row g-3">
                    <div class="col-lg-7">
                        <label for="aboutOffer" class="form-label text-dark fw-semibold">About your offer</label>
                        <textarea class="form-control" id="aboutOffer" rows="5" maxlength="6000" placeholder="What you sell, for whom, prices, trial, links, how to book a call. The AI uses only this and each step's facts; it does not make things up.">{{ $flow->aboutOffer }}</textarea>
                        <div class="form-text text-body-secondary">Every AI step in this flow reads this.</div>
                    </div>
                    <div class="col-lg-5">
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
                        <th class="text-dark text-center">Emails</th>
                        <th class="text-dark">Changed</th>
                        <th class="text-dark text-end"></th>
                    </tr>
                </thead>
                <tbody id="runRows">
                    <tr><td colspan="6" class="text-center text-secondary py-4">Loading&hellip;</td></tr>
                </tbody>
            </table>
        </div>
        <small class="text-secondary d-block mt-2">The newest 200 are shown.</small>
    </div>
</div>
@endsection

@section('script')
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<!-- Shared flow builder -->
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.0.0"></script>

@include('outreach::partials._ai-flow-timeline')

<script>
$(document).ready(function() {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var FLOW_ID = {{ (int) $flow->id }};
    var URLS = {
        get: '{{ route('outreach.aiflows.get') }}',
        save: '{{ route('outreach.aiflows.save') }}',
        check: '{{ route('outreach.aiflows.check') }}',
        toggle: '{{ route('outreach.aiflows.switch') }}',
        tryStep: '{{ route('outreach.aiflows.try') }}',
        runs: '{{ route('outreach.aiflows.runs') }}'
    };
    var CTX = {
        templates: @json($options['templates']),
        categories: @json($options['categories']),
        batches: @json($options['batches'])
    };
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
            defaults: { onlyVerified: true, categories: [], batchIds: [], perDay: 0 },
            title: function() { return 'Leads go in'; },
            summary: function(d) {
                var parts = [d.onlyVerified ? 'Checked emails only' : 'Any email'];
                if (d.categories && d.categories.length) {
                    parts.push(d.categories.length + ' kind(s) of business');
                }
                if (d.batchIds && d.batchIds.length) {
                    parts.push(d.batchIds.length + ' search(es)');
                }
                parts.push(d.perDay > 0 ? 'up to ' + d.perDay + ' new a day' : 'as many as your daily limit allows');
                return parts.join(' · ');
            },
            editorNote: 'Leads with an email that were never emailed go in, a few at a time, within your sending hours and daily limit. A lead is only ever in one flow.',
            fields: [
                { key: 'onlyVerified', type: 'checkbox', label: 'Only leads whose email passed the check', help: 'If Settings say every email must be checked, that rule applies anyway.' },
                { key: 'categories', type: 'multiselect', label: 'Only these kinds of business', help: 'Pick none for all.', emptyText: 'No categories yet.', options: function(d, ctx) { return ctx.categories; } },
                { key: 'batchIds', type: 'multiselect', label: 'Only leads from these searches', help: 'Pick none for all.', emptyText: 'No searches yet.', options: function(d, ctx) { return ctx.batches; } },
                { key: 'perDay', type: 'number', label: 'New leads a day', min: 0, max: 500, col: 6, help: '0 = as many as your daily limit allows.' }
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
                      help: ctx.templates.length ? 'Its subject is used when this starts a thread.' : 'You have no saved templates yet.' },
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

    // ==================== load, save, switch ====================

    function settingsPayload() {
        return {
            name: $('#flowName').val(),
            aboutOffer: $('#aboutOffer').val(),
            replyRule: $('input[name=replyRule]:checked').val() || 'stop',
            replyTarget: $('#replyTarget').val() || ''
        };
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

    function renderTotals(t) {
        if (!t) {
            return;
        }
        var items = [
            ['In the flow', t.inFlow, 'text-dark'],
            ['Waiting for your OK', t.approval, t.approval ? 'text-danger' : 'text-dark'],
            ['Needs you', t.needsYou, t.needsYou ? 'text-danger' : 'text-dark'],
            ['Finished', t.finished, 'text-dark'],
            ['Went in (all time)', t.entered, 'text-dark'],
            ['Emails sent', t.sent, 'text-dark'],
            ['Replied', t.replied, 'text-dark']
        ];
        $('#totals').html(items.map(function(i) {
            return '<div class="aif-total"><small class="text-secondary">' + i[0] + '</small><strong class="' + i[2] + '">' + (i[1] || 0) + '</strong></div>';
        }).join(''));
    }

    function renderReview(counts) {
        if (!counts) {
            return;
        }
        var waiting = counts.approvals + counts.needsYou + counts.notices;
        $('#reviewBadge').text(waiting).toggleClass('d-none', waiting === 0);
    }

    function setSwitch(on) {
        $('#flowSwitch').prop('checked', on);
        $('#flowSwitchLabel').text(on ? 'On: new leads go in' : 'Off');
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
                document.title = res.data.flow.name + ' - AI Flow';
                if (res.data.errors.length) {
                    toastr.warning(res.message);
                } else {
                    toastr.success(res.message);
                }
                resolve(true);
            }).fail(function(xhr) {
                var r = xhr.responseJSON || {};
                if (xhr.status === 409 && r.data && r.data.needsConfirm) {
                    builder.confirm({ title: 'Some leads are at steps you removed', text: r.message, okText: 'Save anyway', danger: true }).then(function(ok) {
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
                context: CTX,
                height: 'calc(100vh - 230px)',
                validate: validate,
                onSave: save,
                onChange: function() { fillReplyTargets(); }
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

    function loadRuns() {
        $.get(URLS.runs, { id: FLOW_ID, show: showRuns }).done(function(res) {
            if (!res.success) {
                toastr.error(res.message);
                return;
            }
            var runs = res.data.runs;
            if (!runs.length) {
                $('#runRows').html('<tr><td colspan="6" class="text-center py-4"><p class="text-dark mb-1">No leads here.</p><small class="text-secondary">Leads go in when the flow is on and automatic sending is on.</small></td></tr>');
                return;
            }
            $('#runRows').html(runs.map(function(r) {
                return '<tr>' +
                    '<td><span class="fw-semibold text-dark">' + esc(r.lead) + '</span><br><small class="text-secondary">' + esc(r.email) + '</small>' +
                        (r.stage ? ' <span class="badge bg-light text-dark">' + esc(r.stage) + '</span>' : '') + '</td>' +
                    '<td><span class="text-dark small">' + esc(r.step || '-') + '</span>' + (r.note ? '<br><small class="text-secondary">' + esc(r.note) + '</small>' : '') + '</td>' +
                    '<td><span class="badge ' + (STATUS_BADGE[r.status] || 'bg-light text-dark') + '">' + esc(r.statusLabel) + '</span></td>' +
                    '<td class="text-center text-dark">' + r.sent + '</td>' +
                    '<td class="text-secondary small">' + esc(r.when) + '</td>' +
                    '<td class="text-end"><button type="button" class="btn btn-sm btn-light open-timeline" data-run="' + r.id + '"><i class="bx bx-history me-1"></i>Timeline</button></td>' +
                    '</tr>';
            }).join(''));
        }).fail(function(xhr) {
            toastr.error(xhr.responseJSON?.message || 'Could not load the leads.');
        });
    }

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
        AiFlowTimeline.open($(this).data('run'));
    });

    AiFlowTimeline.onChange = function() {
        loadRuns();
        refreshNumbers();
    };

    start();
    loadRuns();
});
</script>
@endsection
