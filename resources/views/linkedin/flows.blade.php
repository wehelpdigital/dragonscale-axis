@extends('layouts.master')

@section('title') LinkedIn Flows @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
<style>
    /* Flow cards: a status pill (a slow pulsing dot while on), numbers that count up, a progress bar.
       Entrances play on the first load only, then only for a flow that is new. */
    #li { --lif-muted: #5b626b; --lif-on: #1a7a4c; --lif-on-bg: #e3f4ec; --lif-on-stripe: #34c38f; --lif-off: #5b626b; --lif-off-bg: #eef0f4;
        --lif-hot: #a12a2a; --lif-hot-bg: #fdecec; --lif-tile: #f6f7fb; --lif-card: #fff; --lif-track: #e8ebf3; --lif-bar: #556ee6;
        --lif-shadow: 0 1px 2px rgb(30 40 80 / .05), 0 2px 8px rgb(30 40 80 / .05); --lif-shadow-hover: 0 6px 14px rgb(30 40 80 / .08), 0 14px 28px rgb(30 40 80 / .1);
        --lif-ease: cubic-bezier(.2, .7, .3, 1); }
    [data-bs-theme="dark"] #li { --lif-muted: #b4bbd0; --lif-on: #6ee0ad; --lif-on-bg: rgb(52 195 143 / .16); --lif-on-stripe: #34c38f; --lif-off: #a9b1c7; --lif-off-bg: #32394e;
        --lif-hot: #ffb3b3; --lif-hot-bg: rgb(244 106 106 / .16); --lif-tile: #262c3c; --lif-card: #2a3042; --lif-track: #343b52; --lif-bar: #7d8ff0;
        --lif-shadow: 0 1px 2px rgb(0 0 0 / .3), 0 2px 8px rgb(0 0 0 / .2); --lif-shadow-hover: 0 8px 18px rgb(0 0 0 / .35), 0 14px 30px rgb(0 0 0 / .25); }
    #li .item.lif-card { position: relative; overflow: hidden; background: var(--lif-card); box-shadow: var(--lif-shadow); padding: 1rem 1.1rem 1rem 1.35rem;
        transition: box-shadow .2s ease, border-color .2s ease, translate .2s var(--lif-ease); }
    #li .item.lif-card::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: var(--bs-border-color); transition: background .3s ease; }
    #li .item.lif-card.is-on::before { background: var(--lif-on-stripe); }
    #li .item.lif-card:hover { translate: 0 -2px; box-shadow: var(--lif-shadow-hover); }
    #li .item.lif-card:focus-within { border-color: rgba(var(--bs-primary-rgb), .55); }
    #li .lif-top { display: flex; flex-wrap: wrap; align-items: flex-start; gap: .75rem 1rem; }
    #li .lif-icon { flex: none; width: 2.5rem; height: 2.5rem; border-radius: .7rem; display: grid; place-items: center; font-size: 1.3rem;
        background: rgba(var(--bs-primary-rgb), .12); color: var(--bs-primary); transition: filter .3s ease, opacity .3s ease; }
    #li .lif-icon.is-posts { background: rgba(var(--bs-info-rgb), .14); color: var(--bs-info); }
    #li .lif-card.is-off .lif-icon { filter: grayscale(1); opacity: .65; }
    #li .lif-main { flex: 1 1 14rem; min-width: 0; }
    #li .lif-main h6 a { word-break: break-word; }
    #li .lif-main h6 a:hover { color: var(--bs-primary) !important; }
    #li .lif-tags { display: flex; flex-wrap: wrap; align-items: center; gap: .35rem .5rem; margin-top: .35rem; }
    #li .lif-status { display: inline-flex; align-items: center; gap: .4rem; padding: .16rem .6rem .16rem .5rem; border-radius: 999px; font-size: .74rem; font-weight: 600; line-height: 1.35; }
    #li .lif-status.is-on { background: var(--lif-on-bg); color: var(--lif-on); }
    #li .lif-status.is-off { background: var(--lif-off-bg); color: var(--lif-off); }
    #li .lif-dot { position: relative; width: .5rem; height: .5rem; border-radius: 50%; background: currentColor; flex: none; }
    #li .lif-status.is-off .lif-dot { background: transparent; box-shadow: inset 0 0 0 1.5px currentColor; }
    #li .lif-status.is-on .lif-dot::after { content: ""; position: absolute; inset: 0; border-radius: 50%; background: currentColor; animation: lifPing 1.8s ease-out infinite; }
    #li .lif-status.lif-flip { animation: lifPop .36s var(--lif-ease); }
    #li .lif-tags .meta { margin-left: .15rem; color: var(--lif-muted); }
    #li .lif-card .actions { margin-left: auto; }
    #li .lif-stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(7.5rem, 10.5rem)); gap: .5rem; margin-top: .85rem; }
    #li .lif-stats, #li .lif-foot { margin-left: 3.5rem; }
    #li .lif-stat { background: var(--lif-tile); border-radius: .6rem; padding: .45rem .7rem; min-width: 0; }
    #li .lif-stat b { display: block; font-size: 1.15rem; line-height: 1.25; font-weight: 600; color: var(--bs-emphasis-color); font-variant-numeric: tabular-nums; }
    #li .lif-stat span { display: block; font-size: .76rem; color: var(--lif-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #li .lif-stat.is-hot { background: var(--lif-hot-bg); }
    #li .lif-stat.is-hot b, #li .lif-stat.is-hot span { color: var(--lif-hot); }
    #li .lif-foot { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem 1rem; margin-top: .7rem; font-size: .8rem; color: var(--lif-muted); }
    #li .lif-foot i { vertical-align: -2px; margin-right: .2rem; }
    #li .lif-prog { display: flex; align-items: center; gap: .6rem; flex: 1 1 12rem; min-width: 10rem; }
    #li .lif-track { flex: 1 1 auto; height: .4rem; border-radius: 999px; background: var(--lif-track); overflow: hidden; }
    #li .lif-track i { display: block; height: 100%; border-radius: 999px; background: var(--lif-bar); transform-origin: left center;
        transition: transform .8s var(--lif-ease); transition-delay: var(--lif-delay, 0ms); }
    #li .lif-card.is-off .lif-track i { background: var(--lif-muted); opacity: .55; }
    #li .lif-prog b { color: var(--bs-emphasis-color); font-variant-numeric: tabular-nums; }
    #li .lif-enter { animation: lifIn .34s var(--lif-ease) backwards; animation-delay: var(--lif-delay, 0ms); }
    @keyframes lifIn { from { opacity: 0; translate: 0 10px; } to { opacity: 1; translate: 0 0; } }
    @keyframes lifPing { 0% { transform: scale(1); opacity: .6; } 75%, 100% { transform: scale(2.8); opacity: 0; } }
    @keyframes lifPop { 0% { transform: scale(.85); } 60% { transform: scale(1.06); } 100% { transform: scale(1); } }
    @media (max-width: 575.98px) {
        #li .lif-card .actions { margin-left: 0; width: 100%; }
        #li .lif-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        #li .lif-stats, #li .lif-foot { margin-left: 0; }
        #li .lif-icon { width: 2.1rem; height: 2.1rem; font-size: 1.1rem; border-radius: .6rem; }
        #li .lif-main { flex-basis: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
        #li .item.lif-card, #li .lif-icon, #li .lif-track i, #li .item.lif-card::before { transition: none; }
        #li .item.lif-card:hover { translate: none; }
        #li .lif-enter, #li .lif-status.lif-flip, #li .lif-status.is-on .lif-dot::after { animation: none; }
    }
    .li-modal .starter { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: .9rem 1rem; height: 100%; cursor: pointer; background: var(--bs-body-bg);
        transition: border-color .2s ease, box-shadow .2s ease; display: flex; gap: .8rem; text-align: left; width: 100%; }
    .li-modal .starter:hover, .li-modal .starter:focus-visible { border-color: var(--bs-primary); box-shadow: 0 0 0 .2rem rgba(var(--bs-primary-rgb), .15); outline: 0; }
    .li-modal .starter i { font-size: 1.7rem; color: var(--bs-primary); flex: none; }
    .li-modal .starter h6 { margin: 0 0 .25rem; color: var(--bs-emphasis-color); }
    .li-modal .starter p { margin: 0; font-size: .84rem; color: var(--lif-muted); }
    @media (prefers-reduced-motion: reduce) { .li-modal .starter { transition: none; } }
    /* Reports tab (public/axis-charts carries the tiles, meters, filters and table view) */
    #liReports.rep-loading #repKpis, #liReports.rep-loading #repSections { opacity: .5; pointer-events: none; transition: opacity .15s ease; }
    #liReports .rep-rate { font-size: 15px; font-weight: 500; color: var(--axc-ink2); margin-left: .4rem; }
    #liReports .rep-h { font-size: 15px; font-weight: 600; }
    #liReports .rep-chart { min-height: 120px; }
    #liReports .axc-kpis .skel { min-height: 96px; margin: 0; }
    @media (min-width: 1200px) { #liReports .axc-kpis.rep-k8 { grid-template-columns: repeat(4, minmax(0, 1fr)); } }   /* eight tiles: two even rows of four */
    @media (prefers-reduced-motion: reduce) { #liReports.rep-loading #repKpis, #liReports.rep-loading #repSections { transition: none; } }
</style>
<link href="{{ URL::asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Flows @endslot
    @endcomponent

    <div id="li">
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @include('linkedin._status', ['status' => $status])

        <div id="liSetup"></div>

        <ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist" id="liFlowTabs">
            <li class="nav-item" role="presentation">
                <button type="button" class="nav-link {{ $tab === 'reports' ? '' : 'active' }}" id="tabFlowsBtn" data-bs-toggle="tab" data-bs-target="#tabFlows"
                        role="tab" aria-controls="tabFlows" aria-selected="{{ $tab === 'reports' ? 'false' : 'true' }}"><i class="bx bx-git-branch me-1"></i>Flows</button>
            </li>
            <li class="nav-item" role="presentation">
                <button type="button" class="nav-link {{ $tab === 'reports' ? 'active' : '' }}" id="tabReportsBtn" data-bs-toggle="tab" data-bs-target="#tabReports"
                        role="tab" aria-controls="tabReports" aria-selected="{{ $tab === 'reports' ? 'true' : 'false' }}"><i class="bx bx-bar-chart-alt-2 me-1"></i>Reports</button>
            </li>
        </ul>

        <div class="tab-content">
        <div class="tab-pane {{ $tab === 'reports' ? '' : 'active' }}" id="tabFlows" role="tabpanel" aria-labelledby="tabFlowsBtn">
        <div class="card">
            <div class="card-body">
                <div class="bar">
                    <div>
                        <h4 class="card-title mb-1">Flows</h4>
                        <p class="text-secondary mb-0 small">
                            A flow is a path each person follows, one step at a time: find them with a LinkedIn search, view, follow, like, connect, wait,
                            message, and let the AI read their reply and pick what happens next. Each person is only ever in one flow. The comment flow
                            comments on people's posts at random times through the day and answers the replies under its comments.
                            Everything goes through your Chrome extension, within your daily limits.
                        </p>
                    </div>
                    <div class="push d-flex gap-2 flex-wrap">
                        @include('linkedin._check-accepted')
                        <a href="{{ route('linkedin-flows.review') }}" class="btn btn-light">
                            <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                        </a>
                        <button type="button" class="btn btn-primary" id="newFlow"><i class="bx bx-plus me-1"></i>New flow</button>
                    </div>
                </div>

                <div class="small text-secondary mb-2" id="liAcceptedNote"></div>

                <div id="flowList">
                    <div class="skel"></div><div class="skel"></div>
                </div>
            </div>
        </div>
        </div>

        <div class="tab-pane {{ $tab === 'reports' ? 'active' : '' }}" id="tabReports" role="tabpanel" aria-labelledby="tabReportsBtn">
            @include('linkedin._flow-reports')
        </div>
        </div>
    </div>

    {{-- Pick a ready-made flow --}}
    <div class="modal fade li-modal" id="starterModal" tabindex="-1" aria-labelledby="starterTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="starterTitle"><i class="bx bx-git-branch text-primary me-2"></i>New flow</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-3">Start from a ready-made flow and change any step, or start blank. A new flow is off until you switch it on.
                        @if ($hasPosts)<span class="text-secondary">You already have the comment flow; open it from the list to change it.</span>@endif</p>
                    <div class="row g-3">
                        @foreach ($starters as $key => $s)
                            <div class="col-md-6">
                                <button type="button" class="starter" data-starter="{{ $key }}" @if ($key === \App\Services\Linkedin\Flows\LinkedinFlowStarters::COMMENTS && $hasPosts) disabled aria-disabled="true" style="opacity:.55" @endif>
                                    <i class="bx {{ $s['icon'] }}"></i>
                                    <span>
                                        <h6>{{ $s['name'] }}</h6>
                                        <p>{{ $s['about'] }}</p>
                                    </span>
                                </button>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Delete a flow --}}
    <div class="modal fade li-modal" id="deleteModal" tabindex="-1" aria-labelledby="deleteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="deleteTitle"><i class="bx bx-trash text-danger me-2"></i>Delete this flow?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-2">Delete <strong id="deleteName"></strong>?</p>
                    <p class="text-secondary small mb-0" id="deleteNote">The flow stops for everyone in it. Nothing already sent is taken back, and they do not go into another flow.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const U = {
        data: @json(route('linkedin-flows.data')),
        create: @json(route('linkedin-flows.create')),
        searchNow: @json(route('linkedin-flows.search-now')),
        toggle: @json(route('linkedin-flows.switch')),
        remove: @json(route('linkedin-flows.delete')),
        settings: @json(route('linkedin-settings.index'))
    };
    let flows = [];
    let toDelete = null;

    /* What the flows need, in plain words (the extension, its version, AI, the Messages switch). */
    function renderSetup(s, anyOn) {
        const notes = [];
        const box = (tone, icon, html) => '<div class="alert alert-' + tone + ' d-flex align-items-start gap-2" role="alert"><i class="bx ' + icon + ' fs-4"></i><div class="text-dark">' + html + '</div></div>';
        if (!s.extension) {
            notes.push(box('warning', 'bx-plug', '<strong>The Chrome extension is not connected.</strong> Flows act through it. Connect it in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>.'));
        } else if (!s.newSteps) {
            notes.push(box('info', 'bx-download', '<strong>View, Follow and Like steps need the extension ' + esc(s.needVersion) + '</strong> (yours: ' + esc(s.version || 'unknown') + '). '
                + 'Download it in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>, copy it over the old folder and press reload on it in chrome://extensions. '
                + 'The other steps work with the one you have.'));
        }
        if (!s.messages) {
            notes.push(box('warning', 'bx-message-square-x', '<strong>Messages are switched off</strong> (Settings &gt; What runs). Flow messages and AI replies wait at their step until you switch Messages on. '
                + 'Connect requests, views, follows, likes and comments still go out.'));
        }
        if (!s.ai) {
            notes.push(box('info', 'bx-bot', '<strong>No AI is set up.</strong> Flows with AI steps (AI messages, AI decision, AI reply, AI comments) cannot be switched on until you add an AI provider in <a href="' + esc(U.settings) + '" class="fw-semibold">Settings</a>.'));
        }
        if (anyOn && !s.comments) {
            notes.push(box('info', 'bx-comment-dots', '<strong>Comments is switched off.</strong> Steps that look at comments on your posts only see new comments while Comments is on (Settings &gt; What runs).'));
        }
        $('#liSetup').html(notes.join(''));
    }

    function renderReview(r) {
        const n = (r.approvals || 0) + (r.needsYou || 0) + (r.notices || 0) + (r.comments || 0);
        $('#reviewBadge').text(n).toggleClass('d-none', n === 0);
    }

    /* Motion: entrances on the first load (staggered) and later only for a flow that is new; numbers count
       from what was shown before; nothing replays when the list is drawn again (a switch, a delete). */
    const calm = () => !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    const seen = {};
    const shown = {};
    const wasOn = {};
    let firstPaint = true;

    const counted = (key, value) => {
        const to = Number(value || 0);
        const from = calm() ? to : (shown[key] === undefined ? 0 : shown[key]);
        shown[key] = to;
        return '<b data-from="' + from + '" data-to="' + to + '">' + num(from) + '</b>';
    };

    const tile = (key, value, label, hot) => '<div class="lif-stat' + (hot ? ' is-hot' : '') + '">' + counted(key, value) + '<span>' + esc(label) + '</span></div>';

    function runCounts($root) {
        const items = [];
        $root.find('[data-to]').each(function () {
            const from = Number(this.getAttribute('data-from'));
            const to = Number(this.getAttribute('data-to'));
            const card = this.closest('.lif-card');
            const delay = card ? parseInt(card.style.getPropertyValue('--lif-delay') || '0', 10) || 0 : 0;
            if (from !== to && !calm()) {
                items.push({ el: this, from: from, to: to, delay: delay });
            } else {
                this.textContent = num(to);
            }
        });
        if (!items.length || !window.requestAnimationFrame) {
            items.forEach((c) => { c.el.textContent = num(c.to); });
            return;
        }
        const t0 = performance.now();
        const frame = (now) => {
            let more = false;
            items.forEach((c) => {
                if (!c.el.isConnected) { return; }
                const t = Math.min(1, Math.max(0, (now - t0 - c.delay - 120) / 700));
                c.el.textContent = num(Math.round(c.from + (c.to - c.from) * (1 - Math.pow(1 - t, 3))));
                if (t < 1) { more = true; }
            });
            if (more) { requestAnimationFrame(frame); }
        };
        requestAnimationFrame(frame);
    }

    function runBars($root) {
        const bars = $root.find('.lif-track i[data-to]').get();
        if (!bars.length) { return; }
        void $root[0].offsetWidth;
        bars.forEach((b) => { b.style.transform = 'scaleX(' + b.getAttribute('data-to') + ')'; });
    }

    function render() {
        if (!flows.length) {
            $('#flowList').html(emptyBox('bx-git-branch', 'No flows yet.', 'Press "New flow" and start from a ready-made one.'));
            return;
        }
        let order = 0;
        $('#flowList').html(flows.map(function (f) {
            const posts = f.kind === 'posts';
            const k = (name) => f.id + ':' + name;
            const isNew = !seen[f.id] && !calm();
            const delay = isNew && firstPaint ? Math.min(order++, 6) * 60 : 0;
            const flipped = wasOn[f.id] !== undefined && wasOn[f.id] !== !!f.on && !calm();
            seen[f.id] = true;
            wasOn[f.id] = !!f.on;

            const stats = posts ? [
                tile(k('sent'), f.sent, 'comments posted'),
                f.needsYou ? tile(k('needs'), f.needsYou, 'waiting for you', true) : '',
                f.inFlow ? tile(k('in'), f.inFlow, 'ready to post') : ''
            ] : [
                tile(k('in'), f.inFlow, 'in the flow'),
                f.needsYou ? tile(k('needs'), f.needsYou, 'waiting for you', true) : '',
                tile(k('done'), f.finished, 'finished'),
                tile(k('sent'), f.sent, 'messages sent')
            ];

            const foot = [];
            if (!posts) {
                const total = Number(f.inFlow || 0) + Number(f.finished || 0);
                const share = total ? Math.max(0, Math.min(1, Number(f.finished || 0) / total)) : 0;
                const before = calm() ? share : (shown[k('bar')] === undefined ? 0 : shown[k('bar')]);
                shown[k('bar')] = share;
                foot.push('<div class="lif-prog" title="' + esc(num(f.finished) + ' of ' + num(total) + ' finished') + '">'
                    + '<div class="lif-track" role="progressbar" aria-label="Finished" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + Math.round(share * 100) + '">'
                    + '<i style="transform: scaleX(' + before + ')" data-to="' + share + '"></i></div>'
                    + '<span>' + (total ? '<b>' + Math.round(share * 100) + '%</b> finished' : 'No one in it yet') + '</span></div>');
                if (f.search) { foot.push('<span><i class="bx bx-search-alt"></i>' + esc(f.search) + '</span>'); }
                foot.push('<span><i class="bx bx-git-commit"></i>' + num(f.steps) + ' steps' + (f.usesAi ? ' · uses AI' : '') + '</span>');
            } else {
                foot.push('<span><i class="bx bx-comment-dots"></i>Comments on people\'s posts · uses AI</span>');
            }

            return '<div class="item lif-card ' + (f.on ? 'is-on' : 'is-off') + (isNew ? ' lif-enter' : '') + '" data-id="' + f.id + '" style="--lif-delay: ' + delay + 'ms">'
                + '<div class="lif-top">'
                + '<div class="lif-icon' + (posts ? ' is-posts' : '') + '" aria-hidden="true"><i class="bx ' + (posts ? 'bx-comment-dots' : 'bx-git-branch') + '"></i></div>'
                + '<div class="lif-main">'
                + '<h6><a href="' + esc(f.editUrl) + '" class="text-dark">' + esc(f.name) + '</a></h6>'
                + '<div class="lif-tags">'
                + '<span class="lif-status ' + (f.on ? 'is-on' : 'is-off') + (flipped ? ' lif-flip' : '') + '"><span class="lif-dot" aria-hidden="true"></span>' + (f.on ? 'On' : 'Off') + '</span>'
                + (posts ? badge('bg-info text-white', 'Comment flow') : (f.search ? badge('bg-primary', 'LinkedIn search') : ''))
                + '<span class="meta">Changed ' + esc(f.updated) + '</span>'
                + '</div></div>'
                + '<div class="actions align-items-center">'
                + '<div class="form-check form-switch mb-0 me-2"><input class="form-check-input flow-switch" type="checkbox" role="switch" id="sw' + f.id + '" data-id="' + f.id + '"' + (f.on ? ' checked' : '') + '>'
                + '<label class="form-check-label text-dark small" for="sw' + f.id + '">' + (f.on ? 'On' : 'Off') + '</label></div>'
                + (f.search && f.on ? '<button type="button" class="btn btn-sm btn-light flow-search" data-id="' + f.id + '" title="Read one page of this flow\'s LinkedIn search now"><i class="bx bx-search-alt me-1"></i>Search now</button>' : '')
                + '<a href="' + esc(f.editUrl) + '" class="btn btn-sm btn-primary"><i class="bx bx-edit-alt me-1"></i>Open</a>'
                + '<button type="button" class="btn btn-sm btn-light flow-delete" data-id="' + f.id + '" title="Delete" aria-label="Delete ' + esc(f.name) + '"><i class="bx bx-trash text-danger"></i></button>'
                + '</div></div>'
                + '<div class="lif-stats">' + stats.join('') + '</div>'
                + '<div class="lif-foot">' + foot.join('') + '</div>'
                + '</div>';
        }).join(''));
        firstPaint = false;
        runCounts($('#flowList'));
        runBars($('#flowList'));
    }

    function load() {
        $.get(U.data).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            flows = res.data.flows;
            renderSetup(res.data.setup, res.data.anyOn);
            renderReview(res.data.review);
            render();
        }).fail(function (xhr) {
            $('#flowList').html('<p class="text-danger text-center py-4 mb-0">Could not load the flows.</p>');
            fail(xhr, 'Could not load the flows.');
        });
    }

    $('#newFlow').on('click', function () { $('#starterModal').modal('show'); });

    $('#starterModal').on('click', '.starter', function () {
        const $b = $(this);
        $('#starterModal .starter').prop('disabled', true);
        post(U.create, { starter: $b.data('starter') }).done(function (res) {
            if (res.success) {
                window.location.href = res.data.editUrl;
            } else {
                toastr.error(res.message);
                $('#starterModal .starter').prop('disabled', false);
            }
        }).fail(function (xhr) {
            fail(xhr, 'Could not make the flow.');
            $('#starterModal .starter').prop('disabled', false);
        });
    });

    $('#flowList').on('change', '.flow-switch', function () {
        const $sw = $(this).prop('disabled', true);
        const on = this.checked;
        post(U.toggle, { id: $sw.data('id'), on: on ? 1 : 0 }).done(function (res) {
            if (res.success) {
                toastr.success(res.message, '', { timeOut: 9000 });
            } else {
                toastr.error(res.message, '', { timeOut: 9000 });
            }
            load();
        }).fail(function (xhr) {
            fail(xhr, 'Could not switch the flow.');
            load();
        });
    });

    $('#flowList').on('click', '.flow-search', function () {
        const $b = $(this);
        busy($b, true, 'Asking');
        post(U.searchNow, { id: $b.data('id') }).done(function (res) {
            res.success ? toastr.success(res.message, '', { timeOut: 9000 }) : toastr.error(res.message, '', { timeOut: 9000 });
        }).fail(function (xhr) {
            fail(xhr, 'Could not ask for the search.');
        }).always(function () { busy($b, false); });
    });

    $(document).on('li:accepted', load);

    $('#flowList').on('click', '.flow-delete', function () {
        const id = $(this).data('id');
        toDelete = flows.find((f) => f.id === id) || null;
        if (!toDelete) { return; }
        $('#deleteName').text(toDelete.name);
        $('#deleteNote').text(toDelete.kind === 'posts'
            ? 'No more comments on people\'s posts and no more answers to the replies under them. Comments already posted stay on LinkedIn. You can make the comment flow again from "New flow".'
            : 'The flow stops for everyone in it. Nothing already sent is taken back, and they do not go into another flow.'
                + (toDelete.search ? ' People its search found who were not contacted yet are removed from Prospects.' : ''));
        $('#deleteModal').modal('show');
    });

    $('#confirmDelete').on('click', function () {
        if (!toDelete) { return; }
        const $btn = $(this);
        busy($btn, true, 'Deleting');
        post(U.remove, { id: toDelete.id }).done(function (res) {
            if (res.success) {
                $('#deleteModal').modal('hide');
                toastr.success(res.message);
                load();
            } else {
                toastr.error(res.message);
            }
        }).fail(function (xhr) {
            fail(xhr, 'Could not delete the flow.');
        }).always(function () {
            busy($btn, false);
            toDelete = null;
        });
    });

@include('linkedin._check-accepted-script')

@include('linkedin._flow-reports-script')

    load();
});
</script>
@endsection
