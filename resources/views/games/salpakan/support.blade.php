@extends('layouts.master')

@section('title') {{ $gameName }} Support @endsection

@section('css')
@include('games.salpakan._styles', ['tables' => false])
<style>
    #gs .nav-tabs-custom .nav-link { cursor: pointer; }
    #gs .nav-tabs-custom .badge { font-size: .68rem; vertical-align: middle; }
    #gs .ticket-subject { max-width: 30rem; white-space: normal; }
    #gs .preview { max-width: 30rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #gs .chat { display: flex; flex-direction: column; gap: 1rem; }
    #gs .msg { max-width: 82%; align-self: flex-start; }
    #gs .msg.from-team { align-self: flex-end; }
    #gs .msg .meta { font-size: .74rem; color: var(--bs-secondary-color); margin: 0 .35rem .25rem; }
    #gs .msg.from-team .meta { text-align: right; }
    #gs .msg .bubble { border-radius: .9rem; padding: .65rem .9rem; background: var(--bs-tertiary-bg); color: var(--bs-emphasis-color);
        white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.5; }
    #gs .msg.from-player .bubble { border-top-left-radius: .25rem; }
    #gs .msg.from-team .bubble { background: var(--bs-primary-bg-subtle); border-top-right-radius: .25rem; }
    #gs .counter.is-near { color: var(--bs-warning-text-emphasis); }
    #gs .counter.is-full { color: var(--bs-danger-text-emphasis); font-weight: 600; }
    @media (max-width: 575.98px) { #gs .msg { max-width: 100%; } }
    #gs .gs-tick { width: 2.25rem; }
    #gs .gs-bulk { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; padding: .5rem .75rem; margin-bottom: .75rem;
        border: 1px solid var(--bs-primary-border-subtle); background: var(--bs-primary-bg-subtle); border-radius: .5rem; }
    #gs .gs-bulk.d-none { display: none !important; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Games @endslot
        @slot('li_2') {{ $gameName }} @endslot
        @slot('title') Support @endslot
    @endcomponent

    <div id="gs">
        @unless ($tokenSet)
            <div class="alert alert-danger" role="alert"><i class="bx bx-error-circle me-2"></i>AXIS can't reach the game yet: SALPAKAN_SYNC_TOKEN isn't set. Add it to this app's environment (the same secret the game server is given) and support requests show up here. See <a href="{{ route('games-salpakan-settings.index') }}">Settings</a>.</div>
        @endunless

        <div class="alert alert-warning d-none" id="gsMailNotice" role="alert"><i class="bx bx-envelope me-2"></i>Answers aren't emailed yet: the game server's mail isn't set up (MAIL_* on Laravel Cloud). Players still see answers in the game.</div>

        {{-- All requests --}}
        <div id="gsListView">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                        <div>
                            <h4 class="card-title mb-1 text-dark"><i class="bx bx-support me-1"></i>Support requests</h4>
                            <p class="text-secondary small mb-0">What players send from the game (Settings → Help &amp; support, or the login screen when they can't sign in). Your answer shows in the game, rings the player's bell and is emailed to them. Read live from the game server.</p>
                        </div>
                        <button type="button" class="btn btn-sm btn-light" id="gsRefresh"><i class="bx bx-refresh me-1"></i>Refresh</button>
                    </div>

                    <ul class="nav nav-tabs nav-tabs-custom mb-3" id="gsTabs" role="tablist">
                        <li class="nav-item"><a class="nav-link active" href="#" data-view="waiting" role="tab">Waiting for us <span class="badge rounded-pill bg-danger ms-1" data-count="waiting">…</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-view="open" role="tab">Open <span class="badge rounded-pill bg-light text-dark ms-1" data-count="open">…</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-view="answered" role="tab">Answered <span class="badge rounded-pill bg-light text-dark ms-1" data-count="answered">…</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-view="closed" role="tab">Closed <span class="badge rounded-pill bg-light text-dark ms-1" data-count="closed">…</span></a></li>
                        <li class="nav-item"><a class="nav-link" href="#" data-view="all" role="tab">All <span class="badge rounded-pill bg-light text-dark ms-1" data-count="all">…</span></a></li>
                    </ul>

                    <div class="filters row g-2 mb-3" id="gsFilters">
                        <div class="col-md-6 col-xl-4">
                            <label class="form-label" for="fSearch">Search</label>
                            <input type="search" class="form-control" id="fSearch" data-filter="search" maxlength="100" placeholder="Subject, username, email or request number">
                        </div>
                        <div class="col-8 col-md-4 col-xl-3">
                            <label class="form-label" for="fCategory">Category</label>
                            <select class="form-select" id="fCategory" data-filter="category">
                                <option value="">Any</option>
                                @foreach ($categories as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-4 col-md-2 d-flex align-items-end">
                            <button type="button" class="btn btn-outline-secondary w-100" id="gsClear"><i class="bx bx-x me-1"></i>Clear</button>
                        </div>
                    </div>

                    <div class="alert alert-danger d-none" id="gsListError" role="alert"></div>

                    {{-- Tick requests (their box on the left), then close them in one go. --}}
                    <div class="gs-bulk d-none" id="gsBulk" role="region" aria-label="The ticked requests">
                        <span class="text-dark"><b id="gsBulkN">0</b> ticked</span>
                        <button type="button" class="btn btn-sm btn-dark" id="gsBulkClose"><i class="bx bx-lock-alt me-1"></i>Close them</button>
                        <button type="button" class="btn btn-sm btn-light" id="gsBulkClear">Untick all</button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="gs-tick"><input type="checkbox" class="form-check-input" id="gsTickAll" aria-label="Tick every request shown that is not closed"></th>
                                    <th>#</th>
                                    <th>Request</th>
                                    <th>Player</th>
                                    <th>Category</th>
                                    <th>Status</th>
                                    <th>Platform</th>
                                    <th>Last message</th>
                                    <th class="text-end"><span class="visually-hidden">Close</span></th>
                                </tr>
                            </thead>
                            <tbody id="gsRows">
                                <tr><td colspan="9" class="text-center text-secondary py-4">{{ $tokenSet ? 'Loading…' : 'Nothing to show until the sync token is set.' }}</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                        <span class="sub" id="gsPageInfo"></span>
                        <div class="btn-group d-none" id="gsPager">
                            <button type="button" class="btn btn-sm btn-light" id="gsPrev"><i class="bx bx-chevron-left"></i> Newer</button>
                            <button type="button" class="btn btn-sm btn-light" id="gsNext">Older <i class="bx bx-chevron-right"></i></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="gsCloseModal" tabindex="-1" aria-labelledby="gsCloseTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="gsCloseTitle"><i class="bx bx-lock-alt text-secondary me-2"></i>Close <span id="gsCloseWhat">this request</span>?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark mb-1">The player sees it as closed in the game, and it leaves Waiting for us and Open.</p>
                        <small class="text-secondary">Sending an answer opens a closed request again, and so does Reopen on its page.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-dark" id="gsCloseGo"><i class="bx bx-lock-alt me-1"></i>Close</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- One request --}}
        <div id="gsTicketView" class="d-none">
            <div class="mb-3">
                <button type="button" class="btn btn-sm btn-light" id="gsBack"><i class="bx bx-arrow-back me-1"></i>All requests</button>
            </div>

            <div class="row">
                <div class="col-xl-8">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                <div class="min-w-0">
                                    <h4 class="card-title mb-1 text-dark" id="gsTSubject" style="overflow-wrap: anywhere;"></h4>
                                    <div class="sub" id="gsTMeta"></div>
                                    <div class="mt-1" id="gsTBadges"></div>
                                </div>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="gsClose"><i class="bx bx-lock-alt me-1"></i>Close request</button>
                                    <button type="button" class="btn btn-sm btn-outline-primary d-none" id="gsReopen"><i class="bx bx-lock-open me-1"></i>Reopen</button>
                                </div>
                            </div>
                            <div class="chat" id="gsChat"></div>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-3"><i class="bx bx-send me-1"></i>Your answer</h5>
                            <form id="gsReplyForm" autocomplete="off">
                                <div class="alert alert-warning small d-none" id="gsReplyHint"></div>
                                <div class="mb-1">
                                    <label class="form-label text-dark visually-hidden" for="gsMessage">Answer</label>
                                    <textarea class="form-control" id="gsMessage" rows="6" maxlength="{{ $messageMax }}" placeholder="Write your answer to the player…"></textarea>
                                </div>
                                <div class="d-flex justify-content-between sub mb-3">
                                    <span>Ctrl + Enter sends it.</span>
                                    <span class="counter" id="gsCount">0 / {{ number_format($messageMax) }}</span>
                                </div>
                                <div class="row g-2 align-items-end">
                                    <div class="col-sm-6 col-lg-5">
                                        <label class="form-label text-dark" for="gsTeamName">Name shown to the player</label>
                                        <input type="text" class="form-control" id="gsTeamName" maxlength="60" value="{{ $teamName }}" placeholder="Leave empty to sign as the team">
                                    </div>
                                    <div class="col-sm-6 col-lg-7 text-sm-end">
                                        <button type="submit" class="btn btn-primary" id="gsSend"><i class="bx bx-send me-1"></i>Send answer</button>
                                    </div>
                                </div>
                                <div class="alert d-none mt-3 mb-0" id="gsReplyResult" role="status"></div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-xl-4">
                    <div class="card">
                        <div class="card-body" id="gsPlayer"></div>
                    </div>
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title text-dark mb-3"><i class="bx bx-receipt me-1"></i>About this request</h5>
                            <dl class="kv mb-0" id="gsRequestInfo"></dl>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('games.salpakan._script-helpers')

    const csrf = @json(csrf_token());
    const post = (url, data) => $.ajax({ url: url, type: 'POST', data: Object.assign({ _token: csrf }, data || {}) });
    const routes = {
        page: @json(route('games-salpakan-support.index')),
        data: @json(route('games-salpakan-support.data')),
        show: @json(route('games-salpakan-support.show')),
        reply: @json(route('games-salpakan-support.reply')),
        status: @json(route('games-salpakan-support.status')),
        close: @json(route('games-salpakan-support.close'))
    };
    const tokenSet = @json($tokenSet);
    const messageMax = @json($messageMax);
    const $filters = $('#gsFilters');
    const $rows = $('#gsRows');

    const state = { view: 'waiting', page: 1, mailConfigured: null, ticket: null, draftFor: null };

    const STATUS_BADGES = { open: 'bg-primary', answered: 'bg-success', closed: 'bg-secondary' };
    const statusBadge = (status, label) => '<span class="badge ' + (STATUS_BADGES[status] || 'bg-secondary') + '">' + esc(label || status) + '</span>';
    const waitingBadge = '<span class="badge bg-warning text-dark">Waiting for us</span>';
    const plural = (n, one, many) => num(n) + ' ' + (Number(n) === 1 ? one : many);

    /* Times come from the game in UTC (ISO 8601); shown in this browser's time. */
    const when = (iso) => iso ? new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
    const ago = (iso) => {
        if (!iso) { return ''; }
        const seconds = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
        if (seconds < 60) { return 'just now'; }
        let n = seconds / 60;
        for (const [size, unit] of [[60, 'minute'], [24, 'hour'], [7, 'day'], [4.345, 'week'], [12, 'month'], [Infinity, 'year']]) {
            if (n < size) { const k = Math.floor(n); return k + ' ' + unit + (k === 1 ? '' : 's') + ' ago'; }
            n /= size;
        }
        return '';
    };
    const timeHtml = (iso) => iso ? '<span title="' + esc(when(iso)) + '">' + esc(ago(iso)) + '</span>' : dash;

    /* Who wrote the request: a player's username, or the name a guest gave. */
    const personName = (t) => t.username || (t.guest ? 'Guest' : 'Player #' + Number(t.player_id));

    // ---------------------------------------------------------------- the list

    const renderCounts = (c) => {
        if (!c) { return; }
        state.mailConfigured = !!c.mail_configured;
        $('#gsMailNotice').toggleClass('d-none', state.mailConfigured);
        const values = { waiting: c.awaiting_team, open: c.open, answered: c.answered, closed: c.closed, all: c.open + c.answered + c.closed };
        Object.keys(values).forEach((key) => $('#gsTabs [data-count="' + key + '"]').text(num(values[key])));
        if (state.ticket) { renderChat(state.ticket); renderHint(state.ticket); }
    };

    const emptyRow = (text) => '<tr><td colspan="9" class="text-center py-5"><i class="bx bx-support text-secondary" style="font-size: 2.2rem;"></i><p class="text-dark mt-2 mb-0">' + esc(text) + '</p></td></tr>';

    const rowHtml = (row) => {
        const name = personName(row);
        const by = row.last_author === 'team' ? 'Team' : name;
        const preview = row.last_preview ? '<div class="sub preview" title="' + esc(row.last_preview) + '"><b>' + esc(by) + ':</b> ' + esc(row.last_preview) + '</div>' : '';
        const open = row.status !== 'closed';
        return '<tr class="is-clickable" data-id="' + Number(row.id) + '">' +
            '<td class="gs-tick">' + (open ? '<input type="checkbox" class="form-check-input gs-tick-one" value="' + Number(row.id) + '" aria-label="Tick request #' + Number(row.id) + '">' : '') + '</td>' +
            '<td class="mono text-dark">#' + Number(row.id) + '</td>' +
            '<td class="ticket-subject"><div class="text-dark fw-semibold">' + esc(row.subject) + '</div>' + preview + '</td>' +
            '<td><span class="text-dark">' + esc(name) + '</span>' + (row.guest ? ' <span class="badge bg-light text-dark">guest</span>' : '') +
                (row.email ? '<div class="sub">' + esc(row.email) + '</div>' : '') + '</td>' +
            '<td><span class="chip">' + esc(row.categoryLabel) + '</span></td>' +
            '<td class="text-nowrap">' + statusBadge(row.status, row.statusLabel) + (row.awaiting_team ? ' ' + waitingBadge : '') + '</td>' +
            '<td class="text-dark">' + (row.platformLabel ? esc(row.platformLabel) : dash) + '</td>' +
            '<td class="text-dark text-nowrap">' + timeHtml(row.last_message_at) + '<div class="sub">' + plural(row.message_count, 'message', 'messages') + '</div></td>' +
            '<td class="text-end">' + (open ? '<button type="button" class="btn btn-sm btn-light gs-close-one" data-id="' + Number(row.id) + '" title="Close this request"><i class="bx bx-lock-alt me-1"></i>Close</button>' : '') + '</td>' +
            '</tr>';
    };

    const renderPager = (m) => {
        $('#gsPageInfo').text(m.total ? plural(m.total, 'request', 'requests') + (m.last_page > 1 ? ' · page ' + num(m.page) + ' of ' + num(m.last_page) : '') : '');
        $('#gsPager').toggleClass('d-none', m.last_page <= 1);
        $('#gsPrev').prop('disabled', m.page <= 1);
        $('#gsNext').prop('disabled', m.page >= m.last_page);
    };

    let listSeq = 0;
    const loadList = () => {
        if (!tokenSet) { return; }
        const seq = ++listSeq;
        const filters = filterValues($filters);
        if (!$rows.children('.is-clickable').length) { $rows.html('<tr><td colspan="9" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</td></tr>'); }
        $.get(routes.data, Object.assign({ view: state.view, page: state.page }, filters))
            .done((r) => {
                if (seq !== listSeq) { return; }
                $('#gsListError').addClass('d-none');
                renderCounts(r.counts);
                if (!r.data.length && state.page > 1) { state.page = 1; loadList(); return; }
                const filtered = Object.keys(filters).length > 0;
                showBulk(false);
                $rows.html(r.data.length ? r.data.map(rowHtml).join('') : emptyRow(filtered ? 'No requests match.'
                    : ({ waiting: 'Nothing is waiting for an answer.', open: 'No open requests.', answered: 'No answered requests.', closed: 'No closed requests.' }[state.view] || 'No requests yet.')));
                renderPager(r.meta);
            })
            .fail((xhr) => {
                if (seq !== listSeq) { return; }
                $('#gsListError').removeClass('d-none').text(xhr.responseJSON?.message || 'The support requests could not be loaded.');
                $rows.html(emptyRow('Nothing to show right now.'));
                $('#gsPageInfo').text('');
                $('#gsPager').addClass('d-none');
            });
    };

    $('#gsTabs').on('click', '[data-view]', function (e) {
        e.preventDefault();
        $('#gsTabs .nav-link').removeClass('active');
        $(this).addClass('active');
        state.view = $(this).data('view');
        state.page = 1;
        $rows.empty();
        loadList();
    });
    let timer = null;
    $('#fSearch').on('input', () => { clearTimeout(timer); timer = setTimeout(() => { state.page = 1; loadList(); }, 400); });
    $('#fCategory').on('change', () => { state.page = 1; loadList(); });
    $('#gsClear').on('click', () => { $filters.find('input, select').val(''); state.page = 1; loadList(); });
    $('#gsRefresh').on('click', () => loadList());
    $('#gsPrev').on('click', () => { state.page = Math.max(1, state.page - 1); loadList(); });
    $('#gsNext').on('click', () => { state.page += 1; loadList(); });
    $rows.on('click', 'tr[data-id]', function (e) {
        if ($(e.target).closest('.gs-tick, .gs-close-one').length) { return; }
        openTicket(Number($(this).data('id')), true);
    });

    // Close: one (its row's button) or the ticked ones
    const ticked = () => $rows.find('.gs-tick-one:checked').map(function () { return parseInt(this.value, 10); }).get();
    function showBulk(keep) {
        if (keep === false) { $('#gsTickAll').prop('checked', false); }
        const n = keep === false ? 0 : ticked().length;
        $('#gsBulkN').text(num(n));
        $('#gsBulk').toggleClass('d-none', n === 0);
        $('#gsBulkClose').html('<i class="bx bx-lock-alt me-1"></i>' + (n === 1 ? 'Close it' : 'Close them'));
        if (keep !== false) { $('#gsTickAll').prop('checked', n > 0 && n === $rows.find('.gs-tick-one').length); }
    }
    $rows.on('change', '.gs-tick-one', () => showBulk());
    $('#gsTickAll').on('change', function () { $rows.find('.gs-tick-one').prop('checked', this.checked); showBulk(); });
    $('#gsBulkClear').on('click', () => { $rows.find('.gs-tick-one').prop('checked', false); showBulk(); });

    let toClose = [];
    const askClose = (ids, what) => {
        toClose = ids;
        $('#gsCloseWhat').text(what);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gsCloseModal')).show();
    };
    $rows.on('click', '.gs-close-one', function () { const id = Number($(this).data('id')); askClose([id], 'request #' + id); });
    $('#gsBulkClose').on('click', () => {
        const ids = ticked();
        if (ids.length) { askClose(ids, ids.length === 1 ? 'request #' + ids[0] : num(ids.length) + ' requests'); }
    });
    $('#gsCloseGo').on('click', function () {
        if (!toClose.length) { return; }
        const $b = $(this);
        busy($b, true, 'Closing…');
        $.ajax({ url: routes.close, type: 'POST', data: { _token: csrf, ids: toClose } })
            .done((r) => {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('gsCloseModal')).hide();
                if (r.success) { toastr.success(r.message, 'Done'); } else { toastr.warning(r.message, 'Partly done'); }
                toClose = [];
                loadList();
            })
            .fail((xhr) => fail(xhr, 'The requests could not be closed.'))
            .always(() => busy($b, false));
    });

    // ------------------------------------------------------------ one request

    const mailNote = (m) => {
        if (m.emailed_at && state.mailConfigured !== false) { return '<span title="' + esc(when(m.emailed_at)) + '"><i class="bx bx-envelope"></i> emailed</span>'; }
        return '<span>not emailed</span>';
    };

    const messageHtml = (m, t) => {
        const fromTeam = m.author === 'team';
        const name = fromTeam ? (m.team_name ? m.team_name + ' (team)' : 'The team') : personName(t);
        return '<div class="msg ' + (fromTeam ? 'from-team' : 'from-player') + '">' +
            '<div class="meta"><span class="text-dark fw-semibold">' + esc(name) + '</span> · ' + esc(when(m.created_at)) + (fromTeam ? ' · ' + mailNote(m) : '') + '</div>' +
            '<div class="bubble">' + esc(m.body) + '</div>' +
            '</div>';
    };

    const renderChat = (t) => {
        $('#gsChat').html(t.messages.length ? t.messages.map((m) => messageHtml(m, t)).join('') : '<p class="text-secondary mb-0">No messages.</p>');
    };

    const renderHint = (t) => {
        const notes = [];
        if (t.guest) {
            notes.push('This person wrote without signing in, so your answer only reaches them by email' + (t.email ? ' (' + esc(t.email) + ')' : '') + '.');
            if (state.mailConfigured === false) { notes.push("Email isn't set up on the game server yet, so they won't get it."); }
        }
        if (t.status === 'closed') { notes.push('This request is closed. Sending an answer opens it again.'); }
        $('#gsReplyHint').toggleClass('d-none', !notes.length).html(notes.join(' '));
    };

    const kv = (label, valueHtml) => '<dt>' + esc(label) + '</dt><dd>' + (valueHtml || dash) + '</dd>';
    const text = (value) => value === null || value === undefined || value === '' ? '' : esc(value);

    const renderPlayer = (t) => {
        const p = t.player;
        let html = '<div class="d-flex align-items-center gap-3 mb-3">' +
            '<div class="avatar-md flex-shrink-0"><span class="avatar-title rounded-circle bg-primary-subtle text-primary fs-3"><i class="bx ' + (p ? 'bx-user' : 'bx-user-voice') + '"></i></span></div>' +
            '<div class="min-w-0"><h5 class="mb-1 text-dark text-truncate">' + esc(personName(t)) + '</h5>';
        if (p) {
            html += '<div class="sub">Player #' + Number(p.id) + '</div>' + (p.ad_free ? '<div class="mt-1"><span class="badge bg-info text-white">No ads</span></div>' : '') + '</div></div>' +
                '<dl class="kv mb-0">' +
                kv('Email', text(p.email)) +
                kv('Rank', text(p.rank_name)) +
                kv('Matches played', num(p.games_played)) +
                kv('Credits', num(p.credits)) +
                kv('Joined', p.created_at ? esc(when(p.created_at)) : '') +
                kv('Last active', p.last_active_at ? esc(when(p.last_active_at)) + ' <span class="sub">(' + esc(ago(p.last_active_at)) + ')</span>' : '') +
                kv('Platform last used', text(p.lastPlatformLabel)) +
                '</dl>' +
                (t.playerUrl ? '<a href="' + esc(t.playerUrl) + '" class="btn btn-sm btn-outline-primary mt-2"><i class="bx bx-user me-1"></i>Open in Players</a>'
                    : '<p class="sub mt-2 mb-0">Not in AXIS\'s Players list yet: it shows up after the next sync.</p>');
        } else if (t.guest) {
            html += '<div><span class="badge bg-light text-dark">Guest</span></div></div></div>' +
                '<p class="small text-secondary">Wrote from the login screen without signing in. Answers reach them by email only.</p>' +
                '<dl class="kv mb-0">' + kv('Email', text(t.email)) + '</dl>';
        } else {
            html += '</div></div><p class="small text-secondary mb-0">The player\'s account details aren\'t available.</p>';
        }
        $('#gsPlayer').html('<h5 class="card-title text-dark mb-3"><i class="bx bx-user me-1"></i>Who wrote</h5>' + html);
    };

    const renderInfo = (t) => {
        $('#gsRequestInfo').html(
            kv('Request', '#' + Number(t.id)) +
            kv('Category', text(t.categoryLabel)) +
            kv('Status', statusBadge(t.status, t.statusLabel) + (t.awaiting_team ? ' ' + waitingBadge : '')) +
            kv('Sent from', text(t.platformLabel)) +
            kv('Game build', t.client_build ? '<span class="mono">' + esc(t.client_build) + '</span>' : '') +
            kv('Opened', t.created_at ? esc(when(t.created_at)) : '') +
            kv('Last message', t.last_message_at ? esc(when(t.last_message_at)) + ' <span class="sub">(' + esc(ago(t.last_message_at)) + ')</span>' : '') +
            kv('Messages', num(t.messages.length))
        );
    };

    const renderTicket = (t) => {
        state.ticket = t;
        $('#gsTSubject').text(t.subject || '(no subject)');
        $('#gsTMeta').html('#' + Number(t.id) + ' · ' + esc(t.categoryLabel) + ' · opened ' + esc(ago(t.created_at)));
        $('#gsTBadges').html(statusBadge(t.status, t.statusLabel) + (t.awaiting_team ? ' ' + waitingBadge : ''));
        $('#gsClose').toggleClass('d-none', t.status === 'closed');
        $('#gsReopen').toggleClass('d-none', t.status !== 'closed');
        renderChat(t);
        renderHint(t);
        renderPlayer(t);
        renderInfo(t);
        $('#gsSend').prop('disabled', false);
    };

    const loadTicket = (id) => {
        $.get(routes.show, { id: id })
            .done((r) => { if (state.ticketId === id) { renderTicket(r.data); } })
            .fail((xhr) => {
                if (state.ticketId !== id) { return; }
                $('#gsChat').html('<div class="alert alert-danger mb-0">' + esc(xhr.responseJSON?.message || 'The request could not be loaded.') + '</div>');
                $('#gsPlayer, #gsRequestInfo').empty();
            });
    };

    const openTicket = (id, push) => {
        if (!id) { return; }
        if (push) { history.pushState({ id: id }, '', routes.page + '?id=' + id); }
        state.ticketId = id;
        state.ticket = null;
        if (state.draftFor !== id) { $('#gsMessage').val('').trigger('input'); state.draftFor = id; }
        $('#gsReplyResult').addClass('d-none');
        $('#gsTSubject').text('Request #' + id);
        $('#gsTMeta, #gsTBadges, #gsPlayer, #gsRequestInfo').empty();
        $('#gsReplyHint').addClass('d-none');
        $('#gsClose, #gsReopen').addClass('d-none');
        $('#gsSend').prop('disabled', true);
        $('#gsChat').html('<p class="text-secondary mb-0"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the conversation…</p>');
        $('#gsListView').addClass('d-none');
        $('#gsTicketView').removeClass('d-none');
        window.scrollTo(0, 0);
        loadTicket(id);
    };

    const showList = () => {
        state.ticketId = null;
        state.ticket = null;
        $('#gsTicketView').addClass('d-none');
        $('#gsListView').removeClass('d-none');
        loadList();
    };

    $('#gsBack').on('click', () => { history.pushState({}, '', routes.page); showList(); });
    window.addEventListener('popstate', (e) => {
        const id = e.state && e.state.id ? Number(e.state.id) : Number(new URLSearchParams(location.search).get('id'));
        if (id) { openTicket(id, false); } else { showList(); }
    });

    // ----------------------------------------------------------------- answer

    $('#gsMessage').on('input', function () {
        const length = $(this).val().length;
        $('#gsCount').text(num(length) + ' / ' + num(messageMax))
            .toggleClass('is-near', length >= messageMax * 0.9 && length < messageMax)
            .toggleClass('is-full', length >= messageMax);
    }).on('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); $('#gsReplyForm').trigger('submit'); }
    });

    const showResult = (level, message) => {
        $('#gsReplyResult').removeClass('d-none alert-success alert-warning alert-danger').addClass('alert-' + level).text(message);
    };

    $('#gsReplyForm').on('submit', function (e) {
        e.preventDefault();
        const t = state.ticket;
        const $btn = $('#gsSend');
        const message = $('#gsMessage').val();
        if (!t || $btn.prop('disabled')) { return; }
        if (!message.trim()) { toastr.warning('Write the answer first.'); $('#gsMessage').trigger('focus'); return; }
        $('#gsReplyResult').addClass('d-none');
        busy($btn, true, 'Sending');
        post(routes.reply, { id: t.id, message: message, team_name: $('#gsTeamName').val() })
            .done((r) => {
                $('#gsMessage').val('').trigger('input');
                if (typeof r.mailConfigured === 'boolean') { state.mailConfigured = r.mailConfigured; $('#gsMailNotice').toggleClass('d-none', r.mailConfigured); }
                if (state.ticketId === t.id) { renderTicket(r.data); }
                showResult(r.level === 'warning' ? 'warning' : 'success', r.message);
                loadList();
            })
            .fail((xhr) => {
                showResult('danger', xhr.responseJSON?.message || 'The answer could not be sent.');
                fail(xhr, 'The answer could not be sent.');
            })
            .always(() => busy($btn, false));
    });

    const setStatus = ($btn, status, doing) => {
        const t = state.ticket;
        if (!t) { return; }
        busy($btn, true, doing);
        post(routes.status, { id: t.id, status: status })
            .done((r) => {
                toastr.success(r.message, 'Done');
                if (state.ticketId === t.id) { renderTicket(r.data); }
                loadList();
            })
            .fail((xhr) => fail(xhr, 'The status could not be changed.'))
            .always(() => busy($btn, false));
    };
    $('#gsClose').on('click', function () { setStatus($(this), 'closed', 'Closing'); });
    $('#gsReopen').on('click', function () { setStatus($(this), 'open', 'Reopening'); });

    // ------------------------------------------------------------------ start

    if (!tokenSet) { $('#gsTabs [data-count]').text('—'); }
    loadList();
    const openId = @json($openId);
    if (tokenSet && openId) {
        history.replaceState({ id: openId }, '', routes.page + '?id=' + openId);
        openTicket(openId, false);
    }
});
</script>
@endsection
