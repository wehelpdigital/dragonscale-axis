{{--
    The emails behind a flow's "N emails sent" / "N opened" numbers, one email as it went out,
    and "Send a test" (FlowEmailsController). Include it inside @section('script'), after jQuery +
    toastr. Open with LfEmails.open({ flowId: 12, kind: 'sent' | 'opened' }); flowId 0 = every flow.
--}}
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
                        </div>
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

                {{-- one email --}}
                <div id="lfeOne" hidden>
                    <button type="button" class="btn btn-sm btn-light mb-3" id="lfeBack"><i class="bx bx-arrow-back me-1" aria-hidden="true"></i>Back to the list</button>
                    <div class="lfe-one">
                        <div class="lfe-view">
                            <dl class="lfe-meta" id="lfeMeta"></dl>
                            <iframe id="lfeFrame" class="lfe-frame" title="The email as it was sent" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer"></iframe>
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
[data-bs-theme="dark"] .lfe-row .lfe-who strong, [data-bs-theme="dark"] .lfe-row .lfe-subject, [data-bs-theme="dark"] .lfe-meta dd, [data-bs-theme="dark"] .lfe-row .lfe-when b { color: #eff2f7; }
[data-bs-theme="dark"] .lfe-row .lfe-sub, [data-bs-theme="dark"] .lfe-row .lfe-when, [data-bs-theme="dark"] .lfe-meta dt { color: #b4bbd0; }
</style>

<script>
window.LfEmails = (function () {
    var URLS = {
        list: '{{ route('outreach.aiflows.emails') }}',
        one: '{{ route('outreach.aiflows.email') }}',
        test: '{{ route('outreach.aiflows.emailTest') }}'
    };
    var TOKEN = '{{ csrf_token() }}';
    var KEEP = 'lf-test-to';
    var state = { flowId: 0, kind: 'sent', nodeId: '', q: '', page: 1, data: null, email: null, asked: 0 };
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
    }

    function titles() {
        var d = state.data;
        $('#lfeTitle').text(state.kind === 'opened' ? 'Who opened' : 'Emails sent');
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
        $.get(URLS.list, { kind: state.kind, flowId: state.flowId, nodeId: state.nodeId, q: state.q, page: state.page }).done(function (res) {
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

        var $step = $('#lfeStep');
        if (d.steps && d.steps.length > 1) {
            $step.html('<option value="">Every email step</option>' + d.steps.map(function (s) {
                return '<option value="' + esc(s.id) + '">' + esc(s.label) + '</option>';
            }).join('')).val(state.nodeId).prop('hidden', false);
        } else {
            $step.prop('hidden', true);
        }

        $('#lfeHint').text(state.kind === 'opened'
            ? 'An open is counted when the email app loads pictures. Some apps never do and Apple Mail does it by itself, so take it as a rough sign.'
            : 'The newest first. Bounced ones are in the list too: they went out, then came back.');

        if (!d.rows.length) {
            var searching = state.q || state.nodeId;
            $('#lfeRows').html('<div class="lfe-empty"><i class="bx ' + (state.kind === 'opened' ? 'bx-envelope-open' : 'bx-paper-plane') + ' text-secondary" style="font-size: 2.5rem;" aria-hidden="true"></i>' +
                '<p class="text-dark mt-2 mb-1">' + (searching ? 'Nothing matches.' : (state.kind === 'opened' ? 'Nobody has opened an email yet.' : 'No emails sent yet.')) + '</p>' +
                '<small class="text-secondary">' + (searching ? 'Try other words or every email step.' : (state.kind === 'opened' ? 'Opens show here when a lead\'s email app loads the pictures.' : 'Emails show here once the flow sends them.')) + '</small></div>');
            $('#lfePager').prop('hidden', true);
            return;
        }

        $('#lfeRows').html(d.rows.map(row).join(''));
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

    function openEmail(id) {
        show('one');
        $('#lfeMeta').html('<dt>Loading</dt><dd><span class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true"></span></dd>');
        document.getElementById('lfeFrame').srcdoc = '';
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
            document.getElementById('lfeFrame').srcdoc = '<!DOCTYPE html><html><head><meta charset="utf-8">' +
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
    $('#lfeRows').on('click', '[data-view]', function () { openEmail(Number($(this).data('view'))); });
    $('#lfeBack').on('click', function () {
        show('list');
        var b = $('#lfeRows [data-view="' + (state.email ? state.email.id : 0) + '"]');
        if (b.length) { b.trigger('focus'); }
    });
    $('#lfeTest').on('submit', sendTest);
    $('#lfeTo').on('input', function () { $(this).removeClass('is-invalid'); });
    el.addEventListener('hidden.bs.modal', function () { document.getElementById('lfeFrame').srcdoc = ''; });

    return {
        /** opts: { flowId: 0 (every flow) | id, kind: 'sent' | 'opened' } */
        open: function (opts) {
            opts = opts || {};
            state.flowId = Number(opts.flowId || 0);
            state.kind = opts.kind === 'opened' ? 'opened' : 'sent';
            state.nodeId = '';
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
})();
</script>
