@extends('layouts.master')

@section('title') {{ $flow->name }} · Reply flow @endsection

@section('css')
@include('facebook.marketplace._styles')
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.4.0" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager · Reply flow @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')
        <div id="fbmSetup"></div>

        <div class="card">
            <div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-lg-5">
                        <label for="flowName" class="form-label text-dark fw-semibold">Flow name</label>
                        <input type="text" class="form-control fw-semibold" id="flowName" maxlength="160" value="{{ $flow->name }}">
                    </div>
                    <div class="col-lg-4">
                        <div class="form-check form-switch form-switch-lg mb-1">
                            <input class="form-check-input" type="checkbox" role="switch" id="flowSwitch" @checked($flow->isOn)>
                            <label class="form-check-label fw-semibold text-dark" for="flowSwitch" id="flowSwitchLabel">{{ $flow->isOn ? 'On: it answers buyers' : 'Off' }}</label>
                        </div>
                        <small class="text-body-secondary" id="flowDefaultNote">{{ $flow->isDefault ? 'The default flow: chats whose listing has no flow of its own come here.' : '' }}</small>
                    </div>
                    <div class="col-lg-3 text-lg-end">
                        <a href="{{ route('fb-marketplace.inbox') }}?show=in_flow" class="btn btn-light mb-1"><i class="bx bx-chat me-1"></i>Inbox</a>
                        <a href="{{ route('fb-marketplace.flows') }}" class="btn btn-light mb-1"><i class="bx bx-list-ul me-1"></i>All flows</a>
                    </div>
                </div>
            </div>
        </div>

        <div class="card fbm-builder">
            <div class="card-body">
                <div id="flowBuilder">
                    <div class="text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flow&hellip;</div>
                </div>
                <div class="small text-body-secondary mt-2">
                    Click a step to change it. Click <strong>+</strong> to add a step there. Ctrl+S saves, Ctrl+Z undoes.
                    In a written message, words in curly brackets are filled in for each chat: <code>{buyer_first_name|po}</code> (or "po" when the name is not known), <code>{title}</code>, <code>{price}</code>.
                    The AI answers from the listing (its words and your notes for the AI) and Settings &gt; About you; it never makes up a price, a place or a time.
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.4.0"></script>
<script>
$(document).ready(function () {
@include('facebook.marketplace._helpers')
    const FLOW_ID = {{ (int) $flow->id }};
    const UNITS = [{ value: 'minutes', label: 'Minutes' }, { value: 'hours', label: 'Hours' }, { value: 'days', label: 'Days' }];
    let builder = null;
    let CTX = {};

    const clip = (t, max) => { t = String(t || '').replace(/\s+/g, ' ').trim(); return t.length > max ? t.slice(0, max - 1).trim() + '…' : t; };
    const dur = (amount, unit) => { amount = parseInt(amount, 10) || 0; const w = unit === 'minutes' ? 'minute' : unit === 'hours' ? 'hour' : 'day'; return amount + ' ' + w + (amount === 1 ? '' : 's'); };

    /* An AI step tried on a sample buyer message (the reply it writes, or the path it picks). */
    function tryStep(kind) {
        return {
            label: 'Try it', icon: 'bx bx-play',
            help: 'On your newest listing (or the one it answers), as if a buyer wrote this.',
            input: { label: 'A buyer writes', placeholder: 'e.g. Available pa po? Last price?', rows: 2 },
            run: function (node, text) {
                return new Promise(function (resolve, reject) {
                    post(U.flowTry, { kind: kind, step: JSON.stringify(node.data), text: text || '' }).done(function (res) {
                        resolve(res.message);
                    }).fail(function (xhr) { reject((xhr.responseJSON && xhr.responseJSON.message) || 'Could not try it.'); });
                });
            }
        };
    }

    const KINDS = {
        start: {
            label: 'Start', icon: 'bx bx-play-circle', color: '#34c38f', addable: false, fixed: true, single: true,
            defaults: { scope: 'all', listingIds: [], others: true },
            title: function (d) { return d.scope === 'listings' ? 'A buyer writes about ' + (d.listingIds || []).length + ' listing(s)' : 'A buyer writes about any of my listings'; },
            summary: function (d) { return d.others ? 'Also chats about items listed on Facebook itself' : 'Only chats about my listings here'; },
            editorNote: 'A chat goes into this flow when the buyer writes and no other flow comes first (the listing\'s own flow, then the default one). Chats that were there before the manager was switched on are left alone until the buyer writes again.',
            fields: function (d, n, ctx) {
                return [
                    { key: 'scope', type: 'radio', label: 'Which chats', options: [
                        { value: 'all', label: 'About any of my listings' },
                        { value: 'listings', label: 'Only about some listings' }
                    ] },
                    { key: 'listingIds', type: 'multiselect', label: 'The listings', options: ctx.listings || [], emptyText: 'No listings yet (Listings).', showIf: (d) => d.scope === 'listings' },
                    { key: 'others', type: 'checkbox', label: 'Also chats about something that is not one of my listings here', help: 'e.g. items you listed on Facebook before, or chats DS AXIS could not match to a listing.' }
                ];
            }
        },
        reply: {
            label: 'AI reply', icon: 'bx bx-bot', color: '#e83e8c', group: 'Answer', hint: 'The AI answers the buyer\'s newest messages.',
            defaults: { instruction: 'Answer their message from the listing and my notes. Keep it short and friendly.', approval: 'auto', handoffUnsure: true },
            title: function (d) { return d.approval === 'approve' ? 'The AI answers (I approve first)' : 'The AI answers'; },
            summary: function (d) { return clip(d.instruction, 100) + (d.handoffUnsure ? '\nNot sure: a holding reply, and the chat goes to me' : ''); },
            fields: [
                { key: 'instruction', type: 'textarea', rows: 4, label: 'How should the AI answer?', max: 2000,
                  placeholder: 'e.g. If they ask whether it is available, say yes and ask when they can meet up.' },
                { key: 'approval', type: 'radio', label: 'Before it goes', options: [
                    { value: 'auto', label: 'Send on its own', help: 'A few minutes after they wrote (Settings), like a person.' },
                    { value: 'approve', label: 'Let me approve it first', help: 'It waits in the Inbox (To approve), where you can edit it.' }
                ] },
                { key: 'handoffUnsure', type: 'checkbox', label: 'When the AI cannot answer from what it knows, hand the chat to me',
                  help: 'It writes a short holding reply ("I\'ll check and get back to you") for you to approve, and the chat goes to Needs you. Off: it answers as best it can.' }
            ],
            actions: [tryStep('reply')]
        },
        send: {
            label: 'Send a message', icon: 'bx bx-message-rounded-dots', color: '#556ee6', group: 'Answer', hint: 'A message you write.',
            defaults: { text: '' },
            title: function (d) { return d.text ? '"' + clip(d.text, 60) + '"' : 'Send a message (write it)'; },
            fields: function (d, n, ctx) {
                return [{ key: 'text', type: 'textarea', rows: 4, label: 'The message', max: 1000, insertTokens: (ctx.tokens || []).map((t) => ({ label: t.label, value: t.token })),
                    placeholder: 'e.g. Hi {buyer_first_name|po}! Available pa po ang {title|item}.' }];
            }
        },
        decide: {
            label: 'AI decision', icon: 'bx bx-git-branch', color: '#7c5cdb', group: 'Decide', hint: 'The AI reads the chat and picks a path.',
            defaults: function () {
                return { instruction: '', branches: [
                    { key: 'ready', label: 'Ready to buy', description: 'They name a time or place to meet, ask how to pay, or say they will take it.' },
                    { key: 'haggle', label: 'Haggling', description: 'They offer a lower price or ask for the last price.' },
                    { key: 'question', label: 'Asks a question', description: 'They ask about the item, its condition, delivery or the meet-up.' },
                    { key: 'no', label: 'Not interested', description: 'They say no, found another, or stop.' }
                ] };
            },
            branches: function (d) {
                return (d.branches || []).filter((b) => b.key !== 'other').map((b) => ({ key: b.key, label: b.label || 'Choice' })).concat([{ key: 'other', label: 'Anything else' }]);
            },
            continueBranch: 'other',
            title: function () { return 'What does the buyer want?'; },
            summary: function (d) { return (d.branches || []).map((b) => b.label).filter(Boolean).concat(['Anything else']).join(' / '); },
            editorNote: 'The AI reads the buyer\'s newest messages and the chat before them, then picks one path. "Anything else" is always there for a chat that fits no choice.',
            fields: [
                { key: 'instruction', type: 'textarea', rows: 3, label: 'Anything the AI should know? (optional)', max: 1500,
                  placeholder: 'e.g. Asking for the exact meet-up place means they are ready to buy.' },
                { key: 'branches', type: 'list', label: 'Choices', itemLabel: 'Choice', addLabel: 'Add a choice', min: 1, max: 10, keyField: 'key',
                  help: 'Give each one a short name and say when to pick it.',
                  newItem: function () { return { label: '', description: '' }; },
                  fields: [
                      { key: 'label', type: 'text', label: 'Name', max: 60, placeholder: 'e.g. Wants delivery' },
                      { key: 'description', type: 'textarea', rows: 2, label: 'When to pick it', max: 300, placeholder: 'e.g. They ask if it can be delivered or shipped.' }
                  ] }
            ],
            actions: [tryStep('decide')]
        },
        wait_reply: {
            label: 'Wait for a reply', icon: 'bx bx-hourglass', color: '#50a5f1', group: 'Timing', hint: 'Splits into "Replied" and "No reply after ...".',
            defaults: { amount: 3, unit: 'hours' },
            branches: function (d) { return [{ key: 'replied', label: 'Replied' }, { key: 'no_reply', label: 'No reply after ' + dur(d.amount, d.unit) }]; },
            continueBranch: 'no_reply',
            title: function (d) { return 'Wait up to ' + dur(d.amount, d.unit) + ' for them to answer'; },
            editorNote: 'When they answer in time, the chat goes down "Replied" at once (when the extension reads it). If not, down "No reply": a good place for one friendly follow-up.',
            fields: [
                { key: 'amount', type: 'number', label: 'Wait up to', min: 1, max: 525600, col: 6 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 }
            ]
        },
        wait: {
            label: 'Wait', icon: 'bx bx-time-five', color: '#f1b44c', group: 'Timing', hint: 'Wait a while before the next step.',
            defaults: { amount: 30, unit: 'minutes' },
            title: function (d) { return 'Wait ' + dur(d.amount, d.unit); },
            fields: [
                { key: 'amount', type: 'number', label: 'Wait', min: 1, max: 525600, col: 6 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 },
                { type: 'note', text: 'What the buyer writes meanwhile is answered after the wait. To react to an answer, use "Wait for a reply".' }
            ]
        },
        mark: {
            label: 'Label the chat', icon: 'bx bx-purchase-tag', color: '#fd7e14', group: 'Other', hint: 'Put a label on the chat (Inbox).',
            defaults: { label: '' },
            title: function (d) { return d.label ? 'Label: ' + d.label : 'Label the chat (type it)'; },
            fields: [{ key: 'label', type: 'text', label: 'Label', max: 60, placeholder: 'e.g. Ready to buy' }]
        },
        handoff: {
            label: 'Hand over to me', icon: 'bx bx-user-voice', color: '#f46a6a', group: 'Other', terminal: true, hint: 'The chat goes to Inbox > Needs you and the flow stops.',
            defaults: { reason: '' },
            title: function (d) { return d.reason ? 'To me: ' + clip(d.reason, 50) : 'Hand over to me'; },
            fields: [{ key: 'reason', type: 'text', label: 'Why (shown in the Inbox)', max: 200, placeholder: 'e.g. Ready to buy: confirm the meet-up.' }]
        },
        end: {
            label: 'End', icon: 'bx bx-stop-circle', color: '#74788d', group: 'Other', terminal: true, hint: 'The flow ends for this chat.',
            defaults: { outcome: '' },
            title: function (d) { return d.outcome || 'End'; },
            fields: [{ key: 'outcome', type: 'text', label: 'What happened (optional)', max: 120, placeholder: 'e.g. Not interested' }]
        },
        goto: {
            label: 'Go to step', icon: 'bx bx-redo', color: '#343a40', group: 'Other', terminal: true, hint: 'Jump to another step.',
            defaults: { target: '' },
            title: function (d, n, ctx, b) { return d.target ? 'Go to ' + (b.nodeLabel(d.target) || 'a step that was removed') : 'Go to... (pick a step)'; },
            fields: [
                { key: 'target', type: 'node', label: 'Go to which step?', filter: function (n) { return n.kind !== 'start'; } },
                { type: 'note', text: 'A loop needs a "Wait for a reply" or a "Wait" in it, so nobody gets messages back to back.' }
            ]
        }
    };

    function renderSetup(s) {
        const notes = [];
        const box = (tone, icon, html) => '<div class="alert alert-' + tone + ' d-flex align-items-start gap-2" role="alert"><i class="bx ' + icon + ' fs-4"></i><div class="text-dark">' + html + '</div></div>';
        if (!s.ai) { notes.push(box('warning', 'bx-bot', '<strong>No AI key is set.</strong> AI replies and AI decisions need one (<a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a>).')); }
        if (!s.enabled) { notes.push(box('info', 'bx-power-off', '<strong>The Marketplace manager is off</strong>, so no inbox is read and no flow answers. Switch it on in <a href="' + esc(U.index) + '">Overview</a>.')); }
        $('#fbmSetup').html(notes.join(''));
    }

    function setSwitch(on) {
        $('#flowSwitch').prop('checked', on);
        $('#flowSwitchLabel').text(on ? 'On: it answers buyers' : 'Off');
        if (builder) { builder.setLive(on); }
    }

    function save(flow, confirmed) {
        return new Promise(function (resolve) {
            post(U.flowSave, { id: FLOW_ID, name: $('#flowName').val(), graph: JSON.stringify(flow), confirm: confirmed ? 1 : 0 }).done(function (res) {
                builder.setFlow(res.data.graph, { keepHistory: true, validate: false });
                builder.setProblems({ errors: res.data.errors, warnings: res.data.warnings });
                builder.setStats(res.data.stats);
                setSwitch(res.data.flow.on);
                document.title = res.data.flow.name + ' · Reply flow';
                res.data.errors.length ? toastr.warning(res.message) : toastr.success(res.message);
                resolve(true);
            }).fail(function (xhr) {
                const r = xhr.responseJSON || {};
                if (xhr.status === 409 && r.data && r.data.needsConfirm) {
                    builder.confirm({ title: 'Some chats are at steps you took out', text: r.message, okText: 'Save anyway', danger: true }).then(function (ok) {
                        ok ? save(flow, true).then(resolve) : resolve(false);
                    });
                    return;
                }
                fail(xhr, 'Could not save the flow.');
                resolve(false);
            });
        });
    }

    function validate(flow) {
        return new Promise(function (resolve) {
            post(U.flowCheck, { graph: JSON.stringify(flow) }).done((res) => resolve(res.data)).fail(() => resolve(null));
        });
    }

    function start() {
        $.get(U.flowGet, { id: FLOW_ID }).done(function (res) {
            const d = res.data;
            CTX = d.context;
            builder = AiFlowBuilder.create(document.getElementById('flowBuilder'), {
                kinds: KINDS, flow: d.graph, stats: d.stats, live: !!d.flow.on, context: CTX,
                height: 'calc(100vh - 260px)', validate: validate, onSave: save
            });
            builder.setProblems({ errors: d.errors, warnings: d.warnings });
            renderSetup(d.setup);
            setSwitch(d.flow.on);
            builder.markSaved();
        }).fail(function (xhr) {
            $('#flowBuilder').html('<p class="text-danger text-center py-5 mb-0">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the flow.') + '</p>');
        });
    }

    $('#flowName').on('input', function () { if (builder) { builder.setDirty(true); } });

    $('#flowSwitch').on('change', function () {
        const on = this.checked;
        const $sw = $(this).prop('disabled', true);
        const send = function () {
            post(U.flowSwitch, { id: FLOW_ID, on: on ? 1 : 0 }).done(function (res) {
                setSwitch(res.data.on);
                toastr.success(res.message, '', { timeOut: 8000 });
            }).fail(function (xhr) {
                setSwitch(!on);
                fail(xhr, 'Could not switch the flow.');
            }).always(function () { $sw.prop('disabled', false); });
        };
        if (on && builder && builder.isDirty()) {
            builder.save().then(function (ok) { ok ? send() : (setSwitch(false), $sw.prop('disabled', false)); });
        } else {
            send();
        }
    });

    setInterval(function () {
        if (!builder || document.hidden) { return; }
        $.get(U.flowGet, { id: FLOW_ID }).done(function (res) { builder.setStats(res.data.stats); });
    }, 60000);

    start();
});
</script>
@endsection
