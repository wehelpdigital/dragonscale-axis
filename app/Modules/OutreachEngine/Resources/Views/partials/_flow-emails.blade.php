{{--
    The emails behind a flow's "N emails sent" / "N opened" numbers, one email as it went out,
    and "Send a test"; the replies behind "N replied" and what a lead wrote (FlowEmailsController).
    Include it inside @section('script'), after jQuery + toastr. Open with
    LfEmails.open({ flowId: 12, kind: 'sent' | 'opened' | 'replied', nodeId: 's3', branch: 'interested' });
    flowId 0 = every flow; nodeId (optional) = one step; branch (with nodeId, replies) = one path of it.
    (2026-12-25) A reply's lead can be moved to another step of its flow (partials/_flow-move); set LfEmails.onChange
    to reload the page's numbers after a move.
--}}
@include('outreach::partials._flow-move')
<div class="modal fade" id="lfeModal" tabindex="-1" aria-labelledby="lfeTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl modal-fullscreen-md-down">
        <div class="modal-content">
            <div class="modal-header">
                <div class="min-w-0">
                    <h5 class="modal-title text-dark" id="lfeTitle">Emails sent</h5>
                    <div class="small text-secondary text-truncate" id="lfeSub"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- the list --}}
                <div id="lfeList">
                    <div class="lfe-tools">
                        <div class="btn-group" role="group" aria-label="Show">
                            <button type="button" class="btn btn-sm btn-outline-primary" data-kind="sent" aria-pressed="true"><i class="bx bx-paper-plane me-1" aria-hidden="true"></i>Sent <span class="lfe-n" data-count="sent"></span></button>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-kind="opened" aria-pressed="false"><i class="bx bx-envelope-open me-1" aria-hidden="true"></i>Opened <span class="lfe-n" data-count="opened"></span></button>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-kind="replied" aria-pressed="false"><i class="bx bx-conversation me-1" aria-hidden="true"></i>Replied <span class="lfe-n" data-count="replied"></span></button>
                        </div>
                        <span class="lfe-path" id="lfePath" hidden>
                            <span class="text-secondary">Only</span> <b class="text-dark" id="lfePathLabel"></b>
                            <button type="button" class="btn-close" id="lfePathClear" aria-label="Show every reply"></button>
                        </span>
                        <select class="form-select form-select-sm" id="lfeStep" aria-label="Email step" hidden></select>
                        <div class="lfe-search">
                            <i class="bx bx-search" aria-hidden="true"></i>
                            <input type="search" class="form-control form-control-sm" id="lfeSearch" placeholder="Search a business, address or subject" aria-label="Search the emails" maxlength="100" autocomplete="off">
                        </div>
                    </div>
                    <p class="small text-secondary mb-2" id="lfeHint"></p>
                    <div id="lfeRows" aria-live="polite"></div>
                    <div class="lfe-pager" id="lfePager" hidden>
                        <span class="small text-secondary" id="lfePagerText"></span>
                        <div class="btn-group">
                            <button type="button" class="btn btn-sm btn-light" id="lfePrev"><i class="bx bx-chevron-left" aria-hidden="true"></i>Newer</button>
                            <button type="button" class="btn btn-sm btn-light" id="lfeNext">Older<i class="bx bx-chevron-right" aria-hidden="true"></i></button>
                        </div>
                    </div>
                </div>

                {{-- one reply: what the lead wrote --}}
                <div id="lfeReply" hidden>
                    <button type="button" class="btn btn-sm btn-light mb-3" id="lfeReplyBack"><i class="bx bx-arrow-back me-1" aria-hidden="true"></i>Back to the list</button>
                    <dl class="lfe-meta" id="lfeReplyMeta"></dl>
                    <h6 class="text-dark mb-1">What they wrote</h6>
                    <div class="lfe-said" id="lfeReplyText"></div>
                    <div class="lfe-reply-tools">
                        <button type="button" class="btn btn-sm btn-light" id="lfeReplyFull" aria-expanded="false" aria-controls="lfeReplyWhole" hidden><i class="bx bx-expand-vertical me-1" aria-hidden="true"></i><span>Show the whole email</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="lfeReplyAnswered" hidden><i class="bx bx-envelope me-1" aria-hidden="true"></i>See the email they answered</button>
                        <a class="btn btn-sm btn-primary" id="lfeReplyInbox" href="#" target="_blank" rel="noopener"><i class="bx bx-reply me-1" aria-hidden="true"></i>Answer in the Inbox</a>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="lfeReplyMove" hidden><i class="bx bx-transfer-alt me-1" aria-hidden="true"></i>Move to another step</button>
                    </div>
                    <div class="lfe-said lfe-whole" id="lfeReplyWhole" hidden></div>
                    <p class="small text-secondary mt-2 mb-0">Reading it here changes nothing: the Inbox still shows it as it was, read or not.</p>
                </div>

                {{-- (2026-12-25) a reply's lead moved to another step of its flow --}}
                <div id="lfeMove" hidden></div>

                {{-- one email --}}
                <div id="lfeOne" hidden>
                    <button type="button" class="btn btn-sm btn-light mb-3" id="lfeBack"><i class="bx bx-arrow-back me-1" aria-hidden="true"></i>Back to the list</button>
                    <div class="lfe-one">
                        <div class="lfe-view">
                            <dl class="lfe-meta" id="lfeMeta"></dl>
                            <div class="alert alert-danger py-2 px-3 small mb-2" id="lfeNoWords" role="alert" hidden>
                                <i class="bx bx-error-circle me-1" aria-hidden="true"></i><strong>This email went out with no words of its own</strong>, only the unsubscribe line.
                                Open the step that sent it and write the email (or pick a template that has words).
                            </div>
                            {{-- same origin (scripts stay off: no allow-scripts, and the copy's own CSP) so the page can tell whether the copy drew --}}
                            <iframe id="lfeFrame" class="lfe-frame" title="The email as it was sent" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer"></iframe>
                            <div id="lfeWordsBox" hidden>
                                <p class="small text-dark mt-2 mb-1"><i class="bx bx-info-circle text-primary me-1" aria-hidden="true"></i>The kept copy did not show in this browser, so here are its words, as the lead got them:</p>
                                <div class="lfe-said lfe-whole mt-0" id="lfeWords"></div>
                            </div>
                            <p class="small text-secondary mt-2 mb-0">This is the copy kept when it went out: the same subject, words, links and unsubscribe footer.
                                The open tracker picture is left out, so looking at it here never counts as an open, and the unsubscribe link here does nothing.</p>
                        </div>
                        <form class="lfe-test" id="lfeTest" novalidate>
                            <h6 class="text-dark mb-1"><i class="bx bx-send me-1" aria-hidden="true"></i>Send a test</h6>
                            <p class="small text-secondary mb-2">The same email, once, to an address you type, to see how it looks in an inbox.</p>
                            <label class="form-label small text-dark mb-1" for="lfeTo">Send it to</label>
                            <input type="email" class="form-control" id="lfeTo" maxlength="190" autocomplete="email" placeholder="you@example.com" required>
                            <div class="invalid-feedback" id="lfeToError"></div>
                            <button type="submit" class="btn btn-primary w-100 mt-2" id="lfeSend"><i class="bx bx-send me-1" aria-hidden="true"></i>Send test</button>
                            <ul class="small text-secondary lfe-test-notes">
                                <li>It goes from <strong class="text-dark" id="lfeTestFrom"></strong>, with "[Test]" before the subject.</li>
                                <li>It is not counted as a send and changes nothing: not the lead, the flow, today's limit or the opens.</li>
                                <li>Its unsubscribe link and open tracker do nothing.</li>
                            </ul>
                        </form>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<style>
#lfeModal .min-w-0 { min-width: 0; }
.lfe-tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
.lfe-tools .btn-group .btn[aria-pressed="true"] { background: #556ee6; border-color: #556ee6; color: #fff; }
.lfe-tools .lfe-n { font-variant-numeric: tabular-nums; font-weight: 600; }
#lfeStep { width: auto; max-width: 280px; min-width: 0; text-overflow: ellipsis; }
.lfe-search { position: relative; flex: 1 1 220px; min-width: 0; }
.lfe-search > i { position: absolute; left: 9px; top: 50%; transform: translateY(-50%); color: #74788d; }
.lfe-search input { padding-left: 28px; }
.lfe-row { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1.7fr) minmax(0, 1fr) auto; gap: 6px 16px; align-items: center;
    padding: 10px 12px; border: 1px solid #e9ebf3; border-radius: 10px; margin-bottom: 8px; background: #fff; }
.lfe-row:hover { border-color: #c5cdf5; }
.lfe-row .lfe-who strong { display: block; color: #191d24; overflow-wrap: anywhere; }
.lfe-row .lfe-sub { font-size: 12.5px; color: #555b6d; overflow-wrap: anywhere; }
.lfe-row .lfe-subject { color: #191d24; overflow-wrap: anywhere; }
.lfe-row .lfe-badges { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 3px; }
.lfe-row .lfe-when { font-size: 12.5px; color: #555b6d; }
.lfe-row .lfe-when b { color: #191d24; font-weight: 600; }
.lfe-pager { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-top: 4px; }
.lfe-empty { text-align: center; padding: 28px 12px; }
.lfe-one { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 16px; align-items: start; }
.lfe-meta { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 4px 12px; margin: 0 0 10px; font-size: 13px; }
.lfe-meta dt { color: #555b6d; font-weight: 500; }
.lfe-meta dd { margin: 0; color: #191d24; overflow-wrap: anywhere; }
.lfe-frame { width: 100%; height: 56vh; min-height: 320px; border: 1px solid #e3e6f0; border-radius: 8px; background: #fff; display: block; }
.lfe-test { border: 1px solid #e9ebf3; border-radius: 10px; padding: 14px; background: #f8f9fc; }
.lfe-path { display: inline-flex; align-items: center; gap: 6px; max-width: 100%; padding: 3px 6px 3px 10px; border: 1px solid #c5cdf5; border-radius: 16px; background: #eef1fc; font-size: 12.5px; }
.lfe-path b { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.lfe-path .btn-close { width: .6em; height: .6em; padding: 4px; flex: 0 0 auto; }
.lfe-row .lfe-quote { margin-top: 4px; padding: 6px 10px; border-left: 3px solid #c5cdf5; background: #f8f9fc; border-radius: 0 6px 6px 0; color: #191d24; font-size: 13px;
    white-space: pre-line; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden; }
.lfe-row .lfe-outcome { margin-top: 4px; font-size: 12.5px; color: #555b6d; overflow-wrap: anywhere; }
.lfe-row .lfe-outcome i { color: #556ee6; vertical-align: -2px; }
.lfe-said { padding: 12px 14px; border: 1px solid #e3e6f0; border-left: 4px solid #556ee6; border-radius: 8px; background: #fff; color: #191d24;
    white-space: pre-wrap; overflow-wrap: anywhere; font-size: 14px; line-height: 1.55; max-height: 46vh; overflow-y: auto; }
.lfe-said.lfe-whole { margin-top: 10px; border-left-color: #c3cbe4; font-size: 13px; color: #343a40; }
.lfe-reply-tools { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.lfe-test-notes { margin: 10px 0 0; padding-left: 18px; }
.lfe-test-notes li { margin-bottom: 3px; }
@media (max-width: 991.98px) {
    .lfe-row { grid-template-columns: minmax(0, 1fr) auto; }
    .lfe-row .lfe-what { grid-column: 1 / -1; grid-row: 2; }
    .lfe-row .lfe-when { grid-column: 1 / 2; grid-row: 3; }
    .lfe-row .lfe-go { grid-column: 2; grid-row: 1; }
    .lfe-one { grid-template-columns: minmax(0, 1fr); }
    .lfe-frame { height: 60vh; }
}
@media (max-width: 575.98px) {
    #lfeStep { max-width: none; flex: 1 1 100%; }
}
[data-bs-theme="dark"] .lfe-row, [data-bs-theme="dark"] .lfe-test { background: #2a3042; border-color: #3a4260; }
[data-bs-theme="dark"] .lfe-said { background: #2a3042; border-color: #3a4260; color: #eff2f7; }
[data-bs-theme="dark"] .lfe-said:not(.lfe-whole) { border-left-color: #8fa0f0; }
[data-bs-theme="dark"] .lfe-row .lfe-quote { background: #262c3c; color: #eff2f7; border-left-color: #6e79a6; }
[data-bs-theme="dark"] .lfe-row .lfe-outcome { color: #b4bbd0; }
[data-bs-theme="dark"] .lfe-path { background: #2f3651; border-color: #4a5376; }
[data-bs-theme="dark"] .lfe-row .lfe-who strong, [data-bs-theme="dark"] .lfe-row .lfe-subject, [data-bs-theme="dark"] .lfe-meta dd, [data-bs-theme="dark"] .lfe-row .lfe-when b { color: #eff2f7; }
[data-bs-theme="dark"] .lfe-row .lfe-sub, [data-bs-theme="dark"] .lfe-row .lfe-when, [data-bs-theme="dark"] .lfe-meta dt { color: #b4bbd0; }
</style>

<script>
window.LfEmails = (function () {
    var URLS = {
        list: '{{ route('outreach.aiflows.emails') }}',
        one: '{{ route('outreach.aiflows.email') }}',
        test: '{{ route('outreach.aiflows.emailTest') }}',
        reply: '{{ route('outreach.aiflows.reply') }}'
    };
    var TOKEN = '{{ csrf_token() }}';
    var KEEP = 'lf-test-to';
    var state = { flowId: 0, kind: 'sent', nodeId: '', branch: '', q: '', page: 1, data: null, email: null, reply: null, back: 'list', asked: 0, frameTimer: null };
    var TITLES = { sent: 'Emails sent', opened: 'Who opened', replied: 'Replies' };
    var el = document.getElementById('lfeModal');
    var modal = null;
    var typing = null;

    function esc(v) {
        return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function fmt(n) { return Number(n || 0).toLocaleString(); }
    function plural(n, one, many) { return fmt(n) + ' ' + (Number(n) === 1 ? one : (many || one + 's')); }
    function remembered() { try { return localStorage.getItem(KEEP) || ''; } catch (e) { return ''; } }
    function remember(v) { try { localStorage.setItem(KEEP, v); } catch (e) {} }

    function show(view) {
        $('#lfeList').prop('hidden', view !== 'list');
        $('#lfeOne').prop('hidden', view !== 'one');
        $('#lfeReply').prop('hidden', view !== 'reply');
        $('#lfeMove').prop('hidden', view !== 'move');
        if (view !== 'move') { $('#lfeMove').html(''); }
    }

    /** "Move to another step": the picker in the modal's body; Back returns to where it was opened from. */
    function openMove(runId, from) {
        show('move');
        LfMove.render($('#lfeMove'), runId, {
            onBack: function () {
                show(from);
                var b = $(from === 'reply' ? '#lfeReplyMove' : '#lfeRows [data-move="' + runId + '"]');
                if (b.length) { b.first().trigger('focus'); }
            },
            onDone: function () {
                show('list');
                load();
                if (typeof api.onChange === 'function') { api.onChange(); }
            }
        });
    }

    function titles() {
        var d = state.data;
        $('#lfeTitle').text(TITLES[state.kind] || 'Emails sent');
        $('#lfeSub').text(d && d.flow ? d.flow.name : 'Every flow');
        $('#lfeModal [data-kind]').each(function () {
            var on = $(this).data('kind') === state.kind;
            $(this).attr('aria-pressed', on ? 'true' : 'false');
        });
    }

    function load() {
        var ask = ++state.asked;
        $('#lfeRows').html('<div class="lfe-empty"><span class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></span> <span class="text-secondary">Loading the emails…</span></div>');
        $('#lfePager').prop('hidden', true);
        $.get(URLS.list, { kind: state.kind, flowId: state.flowId, nodeId: state.nodeId, branch: state.kind === 'replied' ? state.branch : '', q: state.q, page: state.page }).done(function (res) {
            if (ask !== state.asked) { return; }
            state.data = res.data;
            state.page = res.data.page;
            draw();
        }).fail(function (xhr) {
            if (ask !== state.asked) { return; }
            var msg = (xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the emails.';
            $('#lfeRows').html('<div class="lfe-empty"><i class="bx bx-error-circle text-danger" style="font-size: 2rem;" aria-hidden="true"></i><p class="text-dark mt-2 mb-0">' + esc(msg) + '</p></div>');
        });
    }

    function draw() {
        var d = state.data;
        titles();
        $('#lfeModal [data-count="sent"]').text(fmt(d.counts.sent));
        $('#lfeModal [data-count="opened"]').text(fmt(d.counts.opened));
        $('#lfeModal [data-count="replied"]').text(fmt(d.counts.replied));

        // a reply's path (from a path label on the flow): instead of the step list
        var path = state.kind === 'replied' && d.branch;
        $('#lfePath').prop('hidden', !path);
        $('#lfePathLabel').text(path ? d.branch.label : '');

        var replies = state.kind === 'replied';
        var steps = replies ? (d.replySteps || []) : (d.steps || []);
        var $step = $('#lfeStep');
        if (!path && (steps.length > 1 || (state.nodeId && steps.length))) {
            $step.attr('aria-label', replies ? 'Step the reply came in at' : 'Email step')
                .html('<option value="">' + (replies ? 'Every step' : 'Every email step') + '</option>' + steps.map(function (s) {
                    return '<option value="' + esc(s.id) + '">' + esc(s.label) + '</option>';
                }).join('')).val(state.nodeId).prop('hidden', false);
        } else {
            $step.prop('hidden', true);
        }

        $('#lfeHint').text(path
            ? 'The leads that went this way, the newest first, with the reply that sent them there.'
            : replies
                ? 'Every reply, the newest first: ' + plural(d.counts.replied, 'reply', 'replies') + ' from ' + plural(d.leads || 0, 'lead') + '. What they wrote comes first; Read shows the whole email.'
                : state.kind === 'opened'
                    ? 'An open is counted when the email app loads pictures. Some apps never do and Apple Mail does it by itself, so take it as a rough sign.'
                    : 'The newest first. Bounced ones are in the list too: they went out, then came back.');

        if (!d.rows.length) {
            var searching = state.q || state.nodeId;
            var icon = replies ? 'bx-conversation' : (state.kind === 'opened' ? 'bx-envelope-open' : 'bx-paper-plane');
            var none = path ? 'Nobody went this way yet.' : replies ? 'Nobody has replied yet.' : (state.kind === 'opened' ? 'Nobody has opened an email yet.' : 'No emails sent yet.');
            var why = path ? 'Leads show here once a reply sends them down this path.'
                : replies ? 'Replies show here when a lead answers an email of the flow.'
                    : (state.kind === 'opened' ? 'Opens show here when a lead\'s email app loads the pictures.' : 'Emails show here once the flow sends them.');
            $('#lfeRows').html('<div class="lfe-empty"><i class="bx ' + icon + ' text-secondary" style="font-size: 2.5rem;" aria-hidden="true"></i>' +
                '<p class="text-dark mt-2 mb-1">' + (searching && !path ? 'Nothing matches.' : none) + '</p>' +
                '<small class="text-secondary">' + (searching && !path ? 'Try other words or every step.' : why) + '</small></div>');
            $('#lfePager').prop('hidden', true);
            return;
        }

        $('#lfeRows').html(d.rows.map(replies ? replyRow : row).join(''));
        var from = (d.page - 1) * d.perPage + 1, to = from + d.rows.length - 1;
        $('#lfePagerText').text(fmt(from) + '–' + fmt(to) + ' of ' + fmt(d.total));
        $('#lfePrev').prop('disabled', d.page <= 1);
        $('#lfeNext').prop('disabled', d.page >= d.pages);
        $('#lfePager').prop('hidden', d.pages <= 1);
    }

    function badges(r) {
        var out = [];
        if (r.status === 'bounced') { out.push('<span class="badge bg-danger">Bounced</span>'); }
        if (r.opened) { out.push('<span class="badge bg-success-subtle text-success"><i class="bx bx-envelope-open me-1" aria-hidden="true"></i>Opened ' + fmt(r.opened.count) + '×</span>'); }
        if (r.followUp) { out.push('<span class="badge bg-light text-dark">Follow-up</span>'); }
        if (r.ai) { out.push('<span class="badge bg-info text-white"><i class="bx bx-bot" aria-hidden="true"></i> AI</span>'); }
        return out.join('');
    }

    function row(r) {
        var who = r.lead ? r.lead.name : 'A deleted lead';
        var flow = state.data.flow ? '' : (r.flow ? r.flow.name : 'Before Flows');
        var when = state.kind === 'opened' && r.opened
            ? '<div>First opened <b>' + esc(r.opened.first) + '</b></div>' + (r.opened.count > 1 ? '<div>Last <b>' + esc(r.opened.last) + '</b></div>' : '') + '<div>Sent ' + esc(r.sentAt) + '</div>'
            : '<div>Sent <b>' + esc(r.sentAt) + '</b></div><div class="text-truncate" title="' + esc(r.from) + '">From ' + esc(r.from) + '</div>';
        return '<div class="lfe-row" data-id="' + r.id + '">' +
            '<div class="lfe-who"><strong>' + esc(who) + (r.lead && r.lead.deleted ? ' <span class="badge bg-light text-dark">Deleted</span>' : '') + '</strong>' +
                '<div class="lfe-sub">' + esc(r.to || 'No address') + '</div>' + (r.lead && r.lead.place ? '<div class="lfe-sub">' + esc(r.lead.place) + '</div>' : '') + '</div>' +
            '<div class="lfe-what"><div class="lfe-subject">' + esc(r.subject || '(no subject)') + '</div>' +
                '<div class="lfe-sub">' + esc([flow, r.step].filter(Boolean).join(' · ')) + '</div>' +
                '<div class="lfe-badges">' + badges(r) + '</div></div>' +
            '<div class="lfe-when">' + when + '</div>' +
            '<div class="lfe-go"><button type="button" class="btn btn-sm btn-primary" data-view="' + r.id + '"><i class="bx bx-show me-1" aria-hidden="true"></i>View<span class="visually-hidden"> the email to ' + esc(who) + '</span></button></div>' +
        '</div>';
    }

    function replyRow(r) {
        var who = r.lead ? r.lead.name : 'A deleted lead';
        var flow = state.data.flow ? '' : (r.flow ? r.flow.name : '');
        var where = [flow, r.step ? 'came in at ' + r.step : ''].filter(Boolean).join(' · ');
        return '<div class="lfe-row" data-id="' + r.id + '">' +
            '<div class="lfe-who"><strong>' + esc(who) + (r.lead && r.lead.deleted ? ' <span class="badge bg-light text-dark">Deleted</span>' : '') + '</strong>' +
                '<div class="lfe-sub">' + esc(r.from || 'No address') + '</div>' + (r.lead && r.lead.place ? '<div class="lfe-sub">' + esc(r.lead.place) + '</div>' : '') + '</div>' +
            '<div class="lfe-what">' + (r.subject ? '<div class="lfe-subject">' + esc(r.subject) + '</div>' : '') +
                (r.replyId ? '<div class="lfe-quote">' + esc(r.text || '(no words, maybe only a picture or a file)') + '</div>' : '<div class="lfe-sub">No reply was kept for this one.</div>') +
                (r.outcome ? '<div class="lfe-outcome"><i class="bx bx-subdirectory-right" aria-hidden="true"></i> ' + esc(r.outcome) + '</div>' : '') +
                (r.now && r.now !== r.outcome ? '<div class="lfe-outcome"><i class="bx bx-map-pin" aria-hidden="true"></i> ' + esc(r.now) + '</div>' : '') +
                (where ? '<div class="lfe-sub mt-1">' + esc(where) + '</div>' : '') + '</div>' +
            '<div class="lfe-when"><div>Replied <b>' + esc(r.at) + '</b></div></div>' +
            '<div class="lfe-go d-flex flex-wrap gap-1 justify-content-end">' + (r.replyId ? '<button type="button" class="btn btn-sm btn-primary" data-reply="' + r.replyId + '"><i class="bx bx-show me-1" aria-hidden="true"></i>Read<span class="visually-hidden"> the reply of ' + esc(who) + '</span></button>' : '') +
                (r.runId ? '<button type="button" class="btn btn-sm btn-outline-primary" data-move="' + r.runId + '" title="Put them at another step of the flow, to go on from there"><i class="bx bx-transfer-alt me-1" aria-hidden="true"></i>Move<span class="visually-hidden"> ' + esc(who) + ' to another step</span></button>' : '') + '</div>' +
        '</div>';
    }

    function openReply(id) {
        show('reply');
        state.reply = null;
        $('#lfeReplyMeta').html('<dt>Loading</dt><dd><span class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></span></dd>');
        $('#lfeReplyText').text('');
        $('#lfeReplyWhole').prop('hidden', true).text('');
        $('#lfeReplyFull').prop('hidden', true).attr('aria-expanded', 'false').find('span').text('Show the whole email');
        $('#lfeReplyAnswered').prop('hidden', true);
        $.get(URLS.reply, { id: id }).done(function (res) {
            var r = res.data.reply;
            state.reply = r;
            var meta = [
                ['Lead', r.lead ? r.lead.name + (r.lead.place ? ', ' + r.lead.place : '') + (r.lead.deleted ? ' (deleted)' : '') : 'A deleted lead'],
                ['From', r.from],
                ['To', r.to],
                ['Replied', r.at],
                ['Subject', r.subject || '(no subject)'],
                ['Flow', [r.flow ? r.flow.name : '', r.step ? 'came in at ' + r.step : ''].filter(Boolean).join(' · ') || 'Not in a flow'],
                ['Then', r.outcome || 'Nothing yet.'],
                ['Now', r.now || '']
            ].filter(function (m) { return m[1] !== ''; });
            $('#lfeReplyMeta').html(meta.map(function (m) { return '<dt>' + esc(m[0]) + '</dt><dd>' + esc(m[1]) + '</dd>'; }).join(''));
            $('#lfeReplyText').text(r.text || '(no words, maybe only a picture or a file)');
            $('#lfeReplyWhole').text(r.full);
            $('#lfeReplyFull').prop('hidden', !r.more);
            $('#lfeReplyAnswered').prop('hidden', !r.answered).attr('title', r.answered ? (r.answered.subject || '(no subject)') + ', sent ' + r.answered.sentAt : '');
            $('#lfeReplyInbox').attr('href', r.inbox);
            $('#lfeReplyMove').prop('hidden', !r.runId).data('run', r.runId || 0);
        }).fail(function (xhr) {
            $('#lfeReplyMeta').html('<dt>Error</dt><dd>' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the reply.') + '</dd>');
        });
    }

    /**
     * Did the copy draw? Its words, as plain text, under the box when the box stays empty (the
     * email's own HTML hid them, or the browser would not draw it).
     */
    function drawn(e) {
        var frame = document.getElementById('lfeFrame');
        var doc = null;
        try { doc = frame.contentDocument; } catch (x) { doc = null; }
        var ours = !!(doc && doc.documentElement && doc.documentElement.getAttribute('data-lfe') === String(e.id));
        var seen = ours && doc.body && String(doc.body.innerText || '').trim() !== '';
        return { ours: ours, seen: seen };
    }
    function watchFrame(e) {
        var frame = document.getElementById('lfeFrame');
        var settle = function (final) {
            if (!state.email || state.email.id !== e.id) { return; }
            var d = drawn(e);
            if (!d.ours && !final) { return; }   // an older page of the box: wait for this one
            // decided once (a hidden box would read differently)
            clearTimeout(state.frameTimer);
            frame.onload = null;
            var empty = !d.seen && e.kept && String(e.text || '').trim() !== '';
            $('#lfeWords').text(empty ? e.text : '');
            $('#lfeWordsBox').prop('hidden', !empty);
            $('#lfeFrame').prop('hidden', empty);   // the words take the empty box's place
        };
        frame.onload = function () { settle(false); };
        clearTimeout(state.frameTimer);
        state.frameTimer = setTimeout(function () { settle(true); }, 2500);
    }

    function openEmail(id) {
        show('one');
        $('#lfeMeta').html('<dt>Loading</dt><dd><span class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></span></dd>');
        clearTimeout(state.frameTimer);
        document.getElementById('lfeFrame').onload = null;
        document.getElementById('lfeFrame').srcdoc = '';
        $('#lfeWordsBox, #lfeNoWords').prop('hidden', true);
        $('#lfeFrame').prop('hidden', false);
        $('#lfeWords').text('');
        $('#lfeTo').removeClass('is-invalid');
        $.get(URLS.one, { id: id }).done(function (res) {
            var e = res.data.email;
            state.email = e;
            var who = e.lead ? e.lead.name : 'A deleted lead';
            var meta = [
                ['From', e.from],
                ['To', who + (e.to ? ' <' + e.to + '>' : '')],
                ['Sent', e.sentAt + (e.status === 'bounced' ? ' (it bounced)' : '')],
                ['Subject', e.subject || '(no subject)'],
                ['Flow', [e.flow ? e.flow.name : 'Before Flows', e.step].filter(Boolean).join(' · ')],
                ['Opened', e.opened ? plural(e.opened.count, 'time') + ', first ' + e.opened.first + (e.opened.count > 1 ? ', last ' + e.opened.last : '') : (e.tracked ? 'Not yet' : 'Not tracked (the open tracker was off)')]
            ];
            $('#lfeMeta').html(meta.map(function (m) { return '<dt>' + esc(m[0]) + '</dt><dd>' + esc(m[1]) + '</dd>'; }).join(''));
            $('#lfeNoWords').prop('hidden', !(e.kept && e.words === false));
            watchFrame(e);
            document.getElementById('lfeFrame').srcdoc = '<!DOCTYPE html><html data-lfe="' + Number(e.id) + '"><head><meta charset="utf-8">' +
                '<meta http-equiv="Content-Security-Policy" content="script-src \'none\'; object-src \'none\'; form-action \'none\'">' +
                '<base target="_blank"><style>body{margin:0;padding:16px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222;background:#fff;overflow-wrap:anywhere}img{max-width:100%;height:auto}</style></head><body>' +
                (e.kept ? e.html : '<p style="color:#555">No copy of this email was kept.</p>') + '</body></html>';
            $('#lfeTestFrom').text(e.from);
            $('#lfeTo').val(remembered() || res.data.you || '');
            $('#lfeSend').prop('disabled', !e.kept);
        }).fail(function (xhr) {
            $('#lfeMeta').html('<dt>Error</dt><dd>' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the email.') + '</dd>');
        });
    }

    function sendTest(ev) {
        ev.preventDefault();
        var to = $.trim($('#lfeTo').val());
        var $to = $('#lfeTo');
        if (!to || !document.getElementById('lfeTo').checkValidity()) {
            $('#lfeToError').text(to ? 'That is not an email address.' : 'Type the address to send the test to.');
            $to.addClass('is-invalid').trigger('focus');
            return;
        }
        $to.removeClass('is-invalid');
        var $b = $('#lfeSend').prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Sending…');
        $.post(URLS.test, { _token: TOKEN, id: state.email.id, to: to }).done(function (res) {
            remember(to);
            toastr.success(res.message, 'Test sent');
        }).fail(function (xhr) {
            var msg = (xhr.responseJSON && xhr.responseJSON.message) || (xhr.status === 429 ? 'Too many tests in a minute. Wait a moment, then send again.' : 'Could not send the test.');
            if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors && xhr.responseJSON.errors.to) {
                $('#lfeToError').text(msg);
                $to.addClass('is-invalid');
            }
            toastr.error(msg);
        }).always(function () {
            $b.prop('disabled', false).html('<i class="bx bx-send me-1" aria-hidden="true"></i>Send test');
        });
    }

    $(el).on('click', '[data-kind]', function () {
        var k = $(this).data('kind');
        if (k === state.kind) { return; }
        // a step of the replies is not an email step (and back), and a path is only for replies
        if ((k === 'replied') !== (state.kind === 'replied')) {
            state.nodeId = '';
        }
        state.branch = '';
        state.kind = k;
        state.page = 1;
        titles();
        load();
    });
    $('#lfeStep').on('change', function () { state.nodeId = $(this).val() || ''; state.page = 1; load(); });
    $('#lfeSearch').on('input', function () {
        clearTimeout(typing);
        var v = $.trim($(this).val());
        typing = setTimeout(function () {
            if (v === state.q) { return; }
            state.q = v;
            state.page = 1;
            load();
        }, 300);
    });
    $('#lfePrev').on('click', function () { if (state.page > 1) { state.page--; load(); } });
    $('#lfeNext').on('click', function () { state.page++; load(); });
    $('#lfeRows').on('click', '[data-view]', function () { state.back = 'list'; openEmail(Number($(this).data('view'))); });
    $('#lfeRows').on('click', '[data-reply]', function () { openReply(Number($(this).data('reply'))); });
    $('#lfeRows').on('click', '[data-move]', function () { openMove(Number($(this).data('move')), 'list'); });
    $('#lfeReplyMove').on('click', function () { if ($(this).data('run')) { openMove(Number($(this).data('run')), 'reply'); } });
    $('#lfeBack').on('click', function () {
        if (state.back === 'reply' && state.reply) {
            state.back = 'list';
            show('reply');
            $('#lfeReplyAnswered').trigger('focus');
            return;
        }
        show('list');
        var b = $('#lfeRows [data-view="' + (state.email ? state.email.id : 0) + '"]');
        if (b.length) { b.trigger('focus'); }
    });
    $('#lfeReplyBack').on('click', function () {
        show('list');
        var b = $('#lfeRows [data-reply="' + (state.reply ? state.reply.id : 0) + '"]');
        if (b.length) { b.first().trigger('focus'); }
    });
    $('#lfeReplyFull').on('click', function () {
        var open = $(this).attr('aria-expanded') !== 'true';
        $(this).attr('aria-expanded', open ? 'true' : 'false').find('span').text(open ? 'Hide the whole email' : 'Show the whole email');
        $('#lfeReplyWhole').prop('hidden', !open);
    });
    $('#lfeReplyAnswered').on('click', function () {
        if (!state.reply || !state.reply.answered) { return; }
        state.back = 'reply';
        openEmail(state.reply.answered.id);
    });
    $('#lfePathClear').on('click', function () {
        state.branch = '';
        state.nodeId = '';
        state.page = 1;
        load();
    });
    $('#lfeTest').on('submit', sendTest);
    $('#lfeTo').on('input', function () { $(this).removeClass('is-invalid'); });
    el.addEventListener('hidden.bs.modal', function () {
        clearTimeout(state.frameTimer);
        document.getElementById('lfeFrame').onload = null;
        document.getElementById('lfeFrame').srcdoc = '';
    });

    var api = {
        onChange: null,
        /** opts: { flowId: 0 (every flow) | id, kind: 'sent' | 'opened' | 'replied', nodeId: one step, branch: one path of it (replies) } */
        open: function (opts) {
            opts = opts || {};
            state.flowId = Number(opts.flowId || 0);
            state.kind = opts.kind === 'opened' || opts.kind === 'replied' ? opts.kind : 'sent';
            state.nodeId = opts.nodeId ? String(opts.nodeId) : '';
            state.branch = state.kind === 'replied' && opts.branch ? String(opts.branch) : '';
            state.back = 'list';
            state.q = '';
            state.page = 1;
            state.data = null;
            $('#lfeSearch').val('');
            $('#lfeStep').prop('hidden', true).html('');
            $('#lfeModal [data-count]').text('');
            show('list');
            titles();
            modal = modal || new bootstrap.Modal(el);
            modal.show();
            load();
        }
    };

    return api;
})();
</script>
