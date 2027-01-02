@extends('layouts.master')

@section('title') {{ $flow->name }} - Email flow @endsection

@section('css')
@include('mailflows._styles')
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.4.0" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') {{ $a['crumb'] }} @endslot
        @slot('title') Email flow @endslot
    @endcomponent

    <div id="mf">
        <div id="mfSetup"></div>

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
                            <label class="form-check-label fw-semibold text-dark" for="flowSwitch" id="flowSwitchLabel">{{ $flow->isOn ? 'On: people go in, emails go out' : 'Off' }}</label>
                        </div>
                        <small class="text-body-secondary" id="reachNote">Off: nobody new goes in, and the people in it wait where they are.</small>
                    </div>
                    <div class="col-lg-3 text-lg-end">
                        <a href="{{ $urls['people'] }}?flow={{ $flow->id }}" class="btn btn-light mb-1"><i class="bx bx-group me-1"></i>People</a>
                        <a href="{{ $urls['flows'] }}" class="btn btn-light mb-1"><i class="bx bx-list-ul me-1"></i>All flows</a>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mf-builder">
            <div class="card-body">
                <div id="flowBuilder">
                    <div class="text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flow&hellip;</div>
                </div>
                <div class="small text-body-secondary mt-2">
                    Click a step to change it. Click <strong>+</strong> to add a step there. Ctrl+S saves, Ctrl+Z undoes.
                    In an email, words in curly brackets are filled in for each person: <code>{first_name}</code>, or <code>{first_name|there}</code> to say "there" when the name is not known.
                    A blank line starts a new paragraph, lines starting with "- " make a list, <code>**words**</code> are bold, and links work as they are.
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade mf-modal" id="previewModal" tabindex="-1" aria-labelledby="previewTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="previewTitle"><i class="bx bx-envelope-open text-primary me-2"></i>Preview</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="previewBody"></div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.4.0"></script>
<script>
$(document).ready(function () {
@include('mailflows._helpers')
    const FLOW_ID = {{ (int) $flow->id }};
    const U = @json($urls);
    const ME = @json((string) (Auth::user()->email ?? ''));
    const UNITS = [{ value: 'minutes', label: 'Minutes' }, { value: 'hours', label: 'Hours' }, { value: 'days', label: 'Days' }];
    let builder = null;
    let CTX = {};

    const clip = (t, max) => { t = String(t || '').replace(/\s+/g, ' ').trim(); return t.length > max ? t.slice(0, max - 1).trim() + '…' : t; };
    const dur = (amount, unit) => { amount = parseInt(amount, 10) || 0; const w = unit === 'minutes' ? 'minute' : unit === 'hours' ? 'hour' : 'day'; return amount + ' ' + w + (amount === 1 ? '' : 's'); };
    const pick = (list, v) => { const hit = (list || []).find((o) => String(o.value) === String(v)); return hit ? hit.label : null; };
    const isEvent = (d) => (CTX.eventTriggers || []).includes(d.trigger);
    const isSale = () => !!CTX.sales;
    const isCrm = () => !!CTX.crm;
    const needsTag = (d) => isCrm() && (d.trigger === 'tagged' || (d.trigger === 'newsletter' && d.segment === 'tag'));

    function stepPreview(node) {
        return new Promise(function (resolve, reject) {
            post(U.flow_preview, { step: JSON.stringify(node.data) }).done(function (res) {
                $('#previewTitle').html('<i class="bx bx-envelope-open text-primary me-2"></i>' + esc(res.data.subject));
                $('#previewBody').empty().append('<p class="small text-secondary">As ' + esc(CTX.name) + '\'s sample person would get it (the links are not counted here).</p>').append(mailFrame(res.data.html));
                $('#previewModal').modal('show');
                resolve('The preview is open.');
            }).fail(function (xhr) { reject((xhr.responseJSON && xhr.responseJSON.message) || 'Could not make the preview.'); });
        });
    }

    function stepTest(node, to) {
        return new Promise(function (resolve, reject) {
            post(U.flow_test, { step: JSON.stringify(node.data), to: (to || '').trim() || ME }).done(function (res) {
                resolve(res.message);
            }).fail(function (xhr) { reject((xhr.responseJSON && xhr.responseJSON.message) || 'Could not send the test.'); });
        });
    }

    const KINDS = {
        start: {
            label: 'Start', icon: 'bx bx-play-circle', color: '#34c38f', addable: false, fixed: true, single: true,
            defaults: { trigger: '', days: 14, minGames: 1, segment: '', ongoing: false, backfillDays: 0, perDay: 200, hours: 2, itemType: '', alsoCancelled: false, keepGoingWhenPaid: false, tagId: 0, source: '' },
            title: function (d, n, ctx) { return pick(ctx.triggers, d.trigger) || 'Who goes in? (pick it)'; },
            summary: function (d, n, ctx) {
                const bits = [];
                if (d.trigger === 'inactive') { bits.push('No match for ' + dur(d.days, 'days') + (d.minGames > 0 ? ' · played ' + d.minGames + '+ matches before' : '')); }
                if (needsTag(d)) { bits.push('Tag: ' + (pick(ctx.tags, d.tagId) || 'pick the tag')); }
                if (isCrm() && d.trigger === 'new_contact' && d.source) { bits.push(pick(ctx.sources, d.source) || d.source); }
                if (d.trigger === 'newsletter') {
                    bits.push('To: ' + (pick(ctx.segments, d.segment) || 'pick a group') + (['active', 'inactive'].includes(d.segment) ? ' (' + dur(d.days, 'days') + ')' : ''));
                    bits.push(d.ongoing ? 'People who join the group later go in too' : 'Once, to the people there are when it is switched on');
                }
                if (isSale() && d.trigger === 'abandoned') {
                    bits.push('First email ' + dur(d.hours, 'hours') + ' after an unpaid checkout' + (d.alsoCancelled ? ' (cancelled ones too)' : ''));
                    bits.push(d.keepGoingWhenPaid ? 'Keeps going after they pay' : 'Stops when they pay, send a receipt or pay another order');
                }
                if (isSale() && d.itemType) { bits.push('Only: ' + (pick(ctx.itemTypes, d.itemType) || d.itemType)); }
                if ((isEvent(d) || d.trigger === 'new_player' || isSale() || (isCrm() && ['new_contact', 'tagged'].includes(d.trigger))) && d.backfillDays > 0) { bits.push('Also ' + (isSale() ? 'sales' : 'people') + ' from the ' + dur(d.backfillDays, 'days') + ' before it was switched on'); }
                bits.push('Up to ' + (parseInt(d.perDay, 10) || 0) + ' new people a day');
                return bits.join('\n');
            },
            get editorNote() {
                if (isCrm()) {
                    return 'A contact goes into a flow once (for "Someone gets a tag": each time the tag is put on again). Contacts marked Do not email, with a bounced address, unsubscribed or on Lead Finder\'s do-not-email list never go in, and marking one Do not email ends its emails.';
                }
                return isSale()
                    ? 'Each sale goes into a flow once, from the time the flow is first switched on. Test payments, ignored sales and buyers who unsubscribed never go in, and ignoring a sale ends its emails.'
                    : 'A person goes into a flow once (a player who stops playing again later goes in again). Unsubscribed people, and players who opted out of emails in the game, never go in.';
            },
            fields: function (d, n, ctx) {
                return [
                    { key: 'trigger', type: 'select', label: 'Who goes in', placeholder: '- Pick one -', options: ctx.triggers },
                    { key: 'days', type: 'number', label: 'Not played for', suffix: 'days', min: 1, max: 365, col: 6, showIf: (d) => d.trigger === 'inactive' },
                    { key: 'minGames', type: 'number', label: 'Only players with at least', suffix: 'matches', min: 0, max: 100000, col: 6, showIf: (d) => d.trigger === 'inactive',
                      help: '1 = everyone who ever played. 0 counts people who signed up and never played.' },
                    { key: 'segment', type: 'select', label: 'The group', placeholder: '- Pick a group -', options: ctx.segments, showIf: (d) => d.trigger === 'newsletter' },
                    { key: 'tagId', type: 'select', label: 'The tag', placeholder: (ctx.tags || []).length ? '- Pick a tag -' : 'No tags yet (CRM > Fields & tags)', options: ctx.tags || [], showIf: (d) => needsTag(d) },
                    { key: 'source', type: 'select', label: 'New contacts', options: ctx.sources || [], showIf: (d) => isCrm() && d.trigger === 'new_contact',
                      help: 'Lead Finder puts in by itself everyone whose email is live (they replied, opened or got an email that did not bounce).' },
                    { key: 'days', type: 'number', label: 'Lately / stopped = in the last', suffix: 'days', min: 1, max: 365, col: 6,
                      showIf: (d) => d.trigger === 'newsletter' && ['active', 'inactive'].includes(d.segment) },
                    { key: 'ongoing', type: 'checkbox', label: 'People who join the group later go in too', showIf: (d) => d.trigger === 'newsletter',
                      help: 'Off: one newsletter to the people there are when you switch it on.' },
                    { key: 'hours', type: 'number', label: 'First email after', suffix: 'hours', min: 1, max: 720, col: 6, showIf: (d) => isSale() && d.trigger === 'abandoned',
                      help: 'How long after the buyer started the checkout and did not pay.' },
                    { key: 'itemType', type: 'select', label: 'Only for', options: ctx.itemTypes || [], col: 6, showIf: () => isSale() && (ctx.itemTypes || []).length > 2 },
                    { key: 'alsoCancelled', type: 'checkbox', label: 'Also checkouts the buyer cancelled', showIf: (d) => isSale() && d.trigger === 'abandoned' },
                    { key: 'keepGoingWhenPaid', type: 'checkbox', label: 'Keep going after they pay', showIf: (d) => isSale() && d.trigger === 'abandoned',
                      help: 'Off: the reminders stop the moment the order is paid, a receipt comes in, or they pay another order.' },
                    { key: 'backfillDays', type: 'number', label: isSale() ? 'When switched on, also take sales from the last' : 'When switched on, also take people from the last', suffix: 'days', min: 0, max: 365, col: 6,
                      showIf: (d) => isEvent(d) || d.trigger === 'new_player' || isSale() || (isCrm() && ['new_contact', 'tagged'].includes(d.trigger)), help: '0 = only what happens from now on.' },
                    { key: 'perDay', type: 'number', label: 'New people a day, at most', min: 1, max: 5000, col: 6 },
                    { type: 'note', text: function () { return CTX.reachText || ''; }, showIf: function () { return !!CTX.reachText; } }
                ];
            }
        },
        email: {
            label: 'Send an email', icon: 'bx bx-envelope', color: '#556ee6', group: 'Email', hint: 'An email you write, or the AI writes for each person.',
            defaults: { mode: 'write', subject: '', body: '', instruction: '', button: '', buttonUrl: '', anyHour: false },
            title: function (d) { return d.mode === 'ai' ? 'The AI writes an email' : (d.subject ? clip(d.subject, 60) : 'Send an email (write it)'); },
            summary: function (d) {
                return (d.mode === 'ai' ? clip(d.instruction, 90) : clip(d.body, 90)) + (d.button ? '\nButton: ' + d.button : '') + (d.anyHour ? '\nGoes at any hour' : '');
            },
            fields: function (d, n, ctx) {
                const tokens = (ctx.tokens || []).map((t) => ({ label: t.label, value: t.token }));
                return [
                    { key: 'mode', type: 'radio', label: 'The email', options: [
                        { value: 'write', label: 'I write it' },
                        { value: 'ai', label: 'The AI writes it for each person', help: ctx.ai ? 'From what you tell it, what is known about the person and Settings > About.' : 'No AI key is set yet (Studio > Settings).' }
                    ] },
                    { key: 'subject', type: 'text', label: 'Subject', max: 250, placeholder: 'e.g. We got your inquiry, {first_name|there}', showIf: (d) => d.mode !== 'ai' },
                    { key: 'body', type: 'textarea', rows: 10, label: 'Email', max: 20000, insertTokens: tokens, showIf: (d) => d.mode !== 'ai' },
                    { key: 'instruction', type: 'textarea', rows: 5, label: 'Tell the AI what this email is about', max: 4000, insertTokens: tokens, showIf: (d) => d.mode === 'ai',
                      placeholder: 'e.g. Thank them for their inquiry, say we reply within 2 days, and invite them to make a free business account with {signup_link}.' },
                    { key: 'button', type: 'text', label: 'Button words (optional)', max: 60, col: 6, placeholder: 'e.g. Play now' },
                    { key: 'buttonUrl', type: 'text', label: 'Button link', max: 1000, col: 6, placeholder: 'https://... or {play_link}' },
                    { key: 'anyHour', type: 'checkbox', label: 'Send at any hour (for confirmations)', help: 'Off: it waits for the sending hours in Settings.' }
                ];
            },
            actions: [
                { label: 'Preview', icon: 'bx bx-show', run: function (node) { return stepPreview(node); } },
                { label: 'Send me a test', icon: 'bx bx-send', input: { label: 'Send the test to', placeholder: ME || 'you@example.com', rows: 1 },
                  run: function (node, text) { return stepTest(node, text); } }
            ]
        },
        wait: {
            label: 'Wait', icon: 'bx bx-time-five', color: '#f1b44c', group: 'Timing', hint: 'Wait a while before the next step.',
            defaults: { amount: 2, unit: 'days' },
            title: function (d) { return 'Wait ' + dur(d.amount, d.unit); },
            fields: [
                { key: 'amount', type: 'number', label: 'Wait', min: 1, max: 525600, col: 6 },
                { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 }
            ]
        },
        check: {
            label: 'Check', icon: 'bx bx-git-branch', color: '#7c5cdb', group: 'Timing', hint: 'Did something happen? Two paths: Yes and No.',
            defaults: { condition: 'opened', within: 0, unit: 'days' },
            branches: function (d) { return [{ key: 'yes', label: 'Yes' }, { key: 'no', label: (parseInt(d.within, 10) || 0) > 0 ? 'No, after ' + dur(d.within, d.unit) : 'No' }]; },
            continueBranch: 'no',
            title: function (d, n, ctx) { return (pick(ctx.conditions, d.condition) || 'Check (pick what)') + '?'; },
            summary: function (d) { return (parseInt(d.within, 10) || 0) > 0 ? 'Waits up to ' + dur(d.within, d.unit) + ' for it' : 'Looks once, right away'; },
            fields: function (d, n, ctx) {
                return [
                    { key: 'condition', type: 'select', label: 'What to check', options: ctx.conditions },
                    { key: 'within', type: 'number', label: 'Wait for it up to', min: 0, max: 525600, col: 6, help: '0 = look once and move on.' },
                    { key: 'unit', type: 'select', label: 'In', options: UNITS, col: 6 },
                    { type: 'note', text: 'Opens are counted by a tiny picture: some mail apps block it or open everything themselves, so "opened" is a hint, not a fact. Clicks are exact.' }
                ];
            }
        },
        mark: {
            label: 'Label them', icon: 'bx bx-purchase-tag', color: '#fd7e14', group: 'Other', hint: 'Put a label on the person (People page).',
            defaults: { label: '' },
            title: function (d) { return d.label ? 'Label: ' + d.label : 'Label them (type it)'; },
            fields: [{ key: 'label', type: 'text', label: 'Label', max: 60, placeholder: 'e.g. Call them' }]
        },
        end: {
            label: 'End', icon: 'bx bx-stop-circle', color: '#74788d', group: 'Other', terminal: true, hint: 'The flow ends for this person.',
            defaults: { outcome: '' },
            title: function (d) { return d.outcome || 'End'; },
            fields: [{ key: 'outcome', type: 'text', label: 'What happened (optional)', max: 120, placeholder: 'e.g. Came back' }]
        },
        goto: {
            label: 'Go to step', icon: 'bx bx-redo', color: '#343a40', group: 'Other', terminal: true, hint: 'Jump to another step.',
            defaults: { target: '' },
            title: function (d, n, ctx, b) { return d.target ? 'Go to ' + (b.nodeLabel(d.target) || 'a step that was removed') : 'Go to... (pick a step)'; },
            fields: [
                { key: 'target', type: 'node', label: 'Go to which step?', filter: function (n) { return n.kind !== 'start'; } },
                { type: 'note', text: 'A loop needs a Wait in it, so nobody gets emails back to back.' }
            ]
        }
    };

    function renderSetup(s) {
        const notes = [];
        const box = (tone, icon, html) => '<div class="alert alert-' + tone + ' d-flex align-items-start gap-2" role="alert"><i class="bx ' + icon + ' fs-4"></i><div class="text-dark">' + html + '</div></div>';
        if (s.problem) { notes.push(box('warning', 'bx-mail-send', '<strong>Nothing can send these emails yet.</strong> ' + esc(s.problem) + ' (<a href="' + esc(U.flows) + '">Email flows &gt; Settings</a>)')); }
        if (s.paused) { notes.push(box('warning', 'bx-pause-circle', '<strong>Every email flow of ' + esc(CTX.name) + ' is paused</strong> in Settings.')); }
        $('#mfSetup').html(notes.join(''));
    }

    function setReach(reach) {
        const noun = isSale() ? (reach === 1 ? 'sale fits' : 'sales fit') : (reach === 1 ? 'person fits' : 'people fit');
        CTX.reachText = reach === null || reach === undefined ? '' : 'Right now ' + num(reach) + ' ' + noun + ' this Start step.';
    }

    function setSwitch(on) {
        $('#flowSwitch').prop('checked', on);
        $('#flowSwitchLabel').text(on ? 'On: people go in, emails go out' : 'Off');
        $('#reachNote').text(on ? 'Switching it off: nobody new goes in, and the people in it wait where they are.' : 'Off: nobody new goes in, and the people in it wait where they are.');
        if (builder) { builder.setLive(on); }
    }

    function save(flow, confirmed) {
        return new Promise(function (resolve) {
            post(U.flow_save, { id: FLOW_ID, name: $('#flowName').val(), graph: JSON.stringify(flow), confirm: confirmed ? 1 : 0, wasOn: $('#flowSwitch').is(':checked') ? 1 : 0 }).done(function (res) {
                builder.setFlow(res.data.graph, { keepHistory: true, validate: false });
                builder.setProblems({ errors: res.data.errors, warnings: res.data.warnings });
                builder.setStats(res.data.stats);
                setSwitch(res.data.flow.on);
                document.title = res.data.flow.name + ' - Email flow';
                res.data.errors.length ? toastr.warning(res.message) : toastr.success(res.message);
                resolve(true);
            }).fail(function (xhr) {
                const r = xhr.responseJSON || {};
                if (xhr.status === 409 && r.data && r.data.needsConfirm) {
                    builder.confirm({ title: 'Some people are at steps you took out', text: r.message, okText: 'Save anyway', danger: true }).then(function (ok) {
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
            post(U.flow_check, { graph: JSON.stringify(flow) }).done(function (res) {
                setReach(res.data.reach);
                resolve(res.data);
            }).fail(function () { resolve(null); });
        });
    }

    function start() {
        $.get(U.flow_get, { id: FLOW_ID }).done(function (res) {
            const d = res.data;
            CTX = d.context;
            setReach(d.reach);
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
            post(U.flow_switch, { id: FLOW_ID, on: on ? 1 : 0 }).done(function (res) {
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
        $.get(U.flow_get, { id: FLOW_ID }).done(function (res) { builder.setStats(res.data.stats); });
    }, 60000);

    start();
});
</script>
@endsection
