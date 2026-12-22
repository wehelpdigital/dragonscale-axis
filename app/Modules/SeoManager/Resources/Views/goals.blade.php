@extends('layouts.master')

@section('title') Goals · SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true])
<style>
    /* SEO Manager > Goals */
    .gl-ideas { display: flex; flex-direction: column; gap: 12px; }
    .gl-idea { border: 1px solid rgba(11, 11, 11, .08); border-left: 4px solid #ced4da; border-radius: 8px; padding: 14px 16px; background: #fff; }
    .gl-idea[data-impact="high"] { border-left-color: #257de0; }
    .gl-idea[data-impact="medium"] { border-left-color: #84b9f3; }
    .gl-idea-title { color: #191919; font-size: 15px; font-weight: 600; margin: 0 0 6px; }
    .gl-idea-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 8px; font-size: 12px; }
    .gl-idea-meta .badge { font-weight: 500; font-size: 12px; }
    .gl-idea-page { color: #2a3042; font-size: 12px; word-break: break-all; }
    .gl-idea-change { color: #191919; margin: 0 0 6px; white-space: pre-line; }
    .gl-idea-why { color: #555b6d; font-size: 13px; margin: 0; white-space: pre-line; }
    .gl-idea-acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
    .gl-num { font-variant-numeric: tabular-nums; }
    .gl-up { color: #006c10; }
    .gl-down { color: #b42318; }
    .gl-flat { color: #666; }
    .gl-summary { color: #191919; font-size: 14px; line-height: 1.55; background: #f6f8fb; border-radius: 8px; padding: 12px 14px; margin-bottom: 12px; }
    .gl-source { color: #555b6d; font-size: 12px; }
    .gl-loading { color: #555b6d; padding: 28px 0; text-align: center; }
    .gl-sub { color: #555b6d; font-size: 12px; margin: -4px 0 10px; }
    .gl-list { list-style: none; padding: 0; margin: 0; }
    .gl-list li { display: flex; justify-content: space-between; gap: 10px; padding: 6px 0; border-bottom: 1px solid #eef0f4; font-size: 13px; color: #191919; }
    .gl-list li:last-child { border-bottom: 0; }
    .gl-list .gl-path { color: #2a3042; word-break: break-all; }
    .gl-table td, .gl-table th { white-space: nowrap; }
    .gl-table td.gl-page { white-space: normal; word-break: break-all; min-width: 180px; }
    #glDailyTable { max-height: 320px; overflow: auto; }
    @media (max-width: 575.98px) {
        #glKpis, #glBehaviour .axc-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
        #glKpis .axc-tile, #glBehaviour .axc-tile { padding: 10px 12px; }
        #glKpis .axc-tile-value, #glBehaviour .axc-tile-value { font-size: 22px; }
        .gl-idea { padding: 12px; }
        .gl-idea-acts .btn { flex: 1 1 auto; }
        .axc-filters .form-select { min-width: 0; width: 100%; }
    }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Goals @endslot
    @endcomponent

    <div class="seo-page axc" id="seoGoals">
        @include('seo::_nav', ['active' => 'seo.goals'])

        @if (empty($sites))
            <div class="card"><div class="card-body"><div class="seo-empty"><i class="bx bx-target-lock"></i><p>Add a website first.</p>
                <small class="text-secondary">Then connect its Google Analytics to see how visitors reach your goals.</small>
                <div class="seo-empty-acts mt-3"><a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary btn-sm"><i class="bx bx-plus"></i>Add a website</a></div></div></div></div>
        @else
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Goals</h4>
                        <p class="text-secondary small mb-0">How visitors reach your goals (sign-ups, inquiries, leads, sales: the key events in Google Analytics) and what to change to get more of them.</p>
                    </div>
                </div>
                <div class="axc-filters mt-3 mb-2" role="group" aria-label="Which site">
                    <label class="visually-hidden" for="glSite">Site</label>
                    <select class="form-select form-select-sm" id="glSite">
                        @foreach ($sites as $s)
                            <option value="{{ $s['id'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }} · {{ $s['business'] }}</option>
                        @endforeach
                    </select>
                    <button type="button" class="btn btn-sm btn-light" id="glRefresh"><i class="bx bx-refresh me-1" aria-hidden="true"></i>Refresh data</button>
                    <span class="small text-secondary" id="glLabel"></span>
                </div>
                <div id="glNotice"></div>
                <div class="axc-kpis mb-0" id="glKpis"><div class="gl-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the numbers…</div></div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                    <div>
                        <h5 class="axc-card-title mb-1"><i class="bx bx-bulb me-1" aria-hidden="true"></i>What to change to get more</h5>
                        <div class="gl-source" id="glSource"></div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm btn-light d-none" id="glSwap"></button>
                        <button type="button" class="btn btn-sm btn-primary" id="glAi" @disabled(!$aiReady) @if (!$aiReady) title="Add your Claude API key in SEO Manager > Settings first" @endif>
                            <i class="bx bx-magic-wand me-1" aria-hidden="true"></i><span>Write it with AI</span>
                        </button>
                    </div>
                </div>
                @if (!$aiReady)
                    <p class="small text-secondary mb-2">Claude can write a better list from the same numbers: <a href="{{ route('seo.settings') }}" class="text-primary">add your Claude API key in Settings</a>.</p>
                @endif
                <div id="glSummary"></div>
                <div class="gl-ideas" id="glIdeas"><div class="gl-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Working it out…</div></div>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-xl-8">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <div class="axc-card-head">
                            <h5 class="axc-card-title" id="glDailyTitle">Key events per day</h5>
                            <button type="button" class="axc-table-toggle" id="glDailyToggle" aria-expanded="false" aria-controls="glDailyTable">Show as table</button>
                        </div>
                        <p class="gl-sub" id="glDailySub"></p>
                        <div id="glDaily" role="img" aria-label="Key events per day, the last 28 days and the 28 days before"></div>
                        <div id="glDailyTable" hidden></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-4">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <h5 class="axc-card-title mb-1">Who reaches a goal</h5>
                        <p class="gl-sub" id="glSegSub">Key events per 100 visits, the last 28 days.</p>
                        <div class="small text-secondary fw-semibold mb-2">By device</div>
                        <div class="axc-meters mb-3" id="glDevices"></div>
                        <div class="small text-secondary fw-semibold mb-2">By where they came from</div>
                        <div class="axc-meters" id="glChannels"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="axc-card-title mb-1">Your goals</h5>
                <p class="gl-sub">The events marked as key events in Google Analytics, and events that look like goals but are not marked yet.</p>
                <div class="table-responsive" id="glGoals"></div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="axc-card-title mb-1">Where visitors start</h5>
                <p class="gl-sub" id="glLandingSub">The pages visits started on, the biggest chance first.</p>
                <div class="table-responsive" id="glLanding"></div>
            </div>
        </div>

        <div class="card d-none" id="glBehaviourCard">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                    <div>
                        <h5 class="axc-card-title mb-1">What visitors do on the site</h5>
                        <p class="gl-sub mb-0">From the site's own visitor behaviour reports (TouristGuidePh > Visitor Behavior), the last 28 days.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2" id="glBhLinks"></div>
                </div>
                <div id="glBehaviour"></div>
            </div>
        </div>
        @endif
    </div>
@endsection

@section('script')
@include('seo::_js', ['charts' => true])
@if (!empty($sites))
<script>
(function () {
    'use strict';
    const R = {
        data: @json(route('seo.goals.data')), ai: @json(route('seo.goals.ai')), add: @json(route('seo.goals.add')),
        plans: @json(route('seo.plans')), settings: @json(route('seo.settings')), sites: @json(route('seo.sites')),
    };
    const AI_READY = @json($aiReady);
    const { esc, num } = Seo;
    const P = AxisCharts.palette;
    const SHOW = 6;   // ideas shown before "Show more"
    const st = { siteId: String($('#glSite').val()), data: null, view: 'ai', busy: false, showAll: false };

    const pct = (v, d) => (v === null || v === undefined || isNaN(v)) ? '—' : (Number(v) * 100).toFixed(d === undefined ? 1 : d).replace(/\.0$/, '') + '%';
    const secs = (s) => {
        if (s === null || s === undefined || isNaN(s)) { return '—'; }
        s = Math.round(Number(s));
        return s < 60 ? s + 's' : Math.floor(s / 60) + 'm ' + String(s % 60).padStart(2, '0') + 's';
    };
    const dayLabel = (d) => { const t = new Date(d + 'T00:00:00'); return t.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' }); };
    const empty = (icon, text, sub) => '<div class="axc-empty"><i class="bx ' + icon + '" aria-hidden="true"></i><p>' + esc(text) + '</p>' + (sub ? '<small>' + sub + '</small>' : '') + '</div>';

    /* "▲ 12% more than the 28 days before" — words beside the arrow, never colour alone */
    function change(now, before, opts) {
        opts = opts || {};
        if (now === null || now === undefined || before === null || before === undefined) { return ''; }
        now = Number(now); before = Number(before);
        if (opts.points) {   // a rate: the difference in percentage points
            const diff = (now - before) * 100;
            if (Math.abs(diff) < 0.05) { return '<span class="gl-flat">● about the same as the 28 days before</span>'; }
            return '<span class="' + (diff > 0 ? 'gl-up' : 'gl-down') + '">' + (diff > 0 ? '▲ ' : '▼ ') + Math.abs(diff).toFixed(1).replace(/\.0$/, '') + ' points ' + (diff > 0 ? 'higher' : 'lower') + '</span> than the 28 days before (' + pct(before) + ')';
        }
        if (before <= 0) { return now > 0 ? '<span class="gl-up">▲ new</span>: none in the 28 days before' : '<span class="gl-flat">● none in either period</span>'; }
        const p = (now - before) / before * 100;
        if (Math.abs(p) < 0.5) { return '<span class="gl-flat">● about the same as the 28 days before</span>'; }
        return '<span class="' + (p > 0 ? 'gl-up' : 'gl-down') + '">' + (p > 0 ? '▲ ' : '▼ ') + Math.abs(p).toFixed(Math.abs(p) < 10 ? 1 : 0).replace(/\.0$/, '') + '% ' + (p > 0 ? 'more' : 'fewer') + '</span> than the 28 days before (' + num(before) + ')';
    }

    function tile(label, value, note, help) {
        return '<div class="axc-tile"' + (help ? ' title="' + esc(help) + '"' : '') + '><div class="axc-tile-label">' + esc(label) + '</div>' +
            '<div class="axc-tile-value gl-num">' + value + '</div><div class="axc-tile-note">' + (note || '') + '</div></div>';
    }

    /* ---------------------------------------------------------------- load */
    function load(fresh) {
        $('#glKpis').html('<div class="gl-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the numbers…</div>');
        $('#glIdeas').html('<div class="gl-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Working it out…</div>');
        $('#glRefresh').prop('disabled', true);
        const siteId = st.siteId;
        return Seo.get(R.data, { siteId: siteId, fresh: fresh ? 1 : 0 }).then((res) => {
            if (siteId !== st.siteId) { return; }
            st.data = res.data;
            st.view = res.data.ai ? 'ai' : 'rules';
            st.showAll = false;
            render();
            if (fresh) { toastr.success('Read the numbers again.'); }
        }).catch(() => {
            $('#glKpis').html(empty('bx-error-circle', 'Could not read the numbers.', 'Try Refresh data.'));
            $('#glIdeas').html('');
        }).finally(() => $('#glRefresh').prop('disabled', false));
    }

    function render() {
        const d = st.data;
        const ga = d.ga, r = d.range;
        $('#glLabel').text(dayLabel(r.from) + ' – ' + dayLabel(r.to) + ' against ' + dayLabel(r.prevFrom) + ' – ' + dayLabel(r.prevTo) + ' · read ' + d.builtAt);
        renderNotice(d);
        renderKpis(ga);
        renderIdeas();
        renderDaily(ga, r);
        renderSegments(ga);
        renderGoals(ga);
        renderLanding(ga);
        renderBehaviour(d.behaviour);
    }

    function renderNotice(d) {
        const ga = d.ga;
        let html = '';
        if (ga.status !== 'ok') {
            const link = ga.status === 'no_property' ? '<a class="text-primary" href="' + esc(R.sites) + '">Open Sites</a>' : '<a class="text-primary" href="' + esc(R.settings) + '">Open Settings</a>';
            html += '<div class="alert alert-warning text-dark py-2 small mb-2" role="status"><i class="bx bx-info-circle me-1" aria-hidden="true"></i>' + esc(ga.message) + ' ' + link + '.' +
                (ga.source === 'saved' ? ' <br>Until then this page shows the totals your checks saved day by day.' : '') + '</div>';
        }
        if (ga.status === 'ok' && ga.source !== 'saved' && (ga.leftOut || []).length) {
            html += '<div class="alert alert-light border text-dark py-2 small mb-2" role="status"><i class="bx bx-bot me-1" aria-hidden="true"></i>Robot visits DS AXIS leaves out of these numbers: ' + ga.leftOut.map(esc).join('; ') + '. <span class="text-secondary">(Undo it on the Action plan thing that found them.)</span></div>';
        }
        const bh = d.behaviour || {};
        if (bh.applies && !bh.available) {
            const errs = Object.values(bh.errors || {});
            html += '<div class="alert alert-light border text-dark py-2 small mb-2" role="status"><i class="bx bx-info-circle me-1" aria-hidden="true"></i>The site\'s own visitor behaviour reports are not available right now' + (errs.length ? ': ' + esc(errs[0]) : '.') + ' The list below is made without them.</div>';
        }
        $('#glNotice').html(html);
    }

    function renderKpis(ga) {
        const t = ga.totals, p = ga.previous;
        if (!t) {
            $('#glKpis').html(tile('Key events', '—', 'Connect Google Analytics to count them.') + tile('Visits', '—', '') + tile('Reach a goal', '—', ''));
            return;
        }
        const known = ga.keyEventsKnown;
        $('#glKpis').html(
            tile('Key events (28 days)', known ? num(t.keyEvents) : '—', known ? change(t.keyEvents, p && p.keyEvents) : 'Not measured yet: mark your goals as key events in GA4.', 'Sign-ups, inquiries, leads, sales: what is marked as a key event in Google Analytics.') +
            tile('Visits that reach a goal', known ? pct(t.rate, 2) : '—', known ? change(t.rate, p && p.rate, { points: true }) : '', 'Key events for every 100 visits.') +
            tile('Visits', num(t.sessions), change(t.sessions, p && p.sessions)) +
            tile('Visits that stayed', pct(t.engagementRate), change(t.engagementRate, p && p.engagementRate, { points: true }), 'Visits that lasted 10 seconds or more, saw 2 pages or reached a key event.') +
            tile('Time per visit', secs(t.avgSeconds), p && p.avgSeconds !== null ? 'The 28 days before: ' + secs(p.avgSeconds) : '')
        );
    }

    /* -------------------------------------------------------------- ideas */
    function ideaCard(i, idx) {
        const impact = { high: 'High impact', medium: 'Medium impact', low: 'Low impact' }[i.impact] || i.impact;
        const effort = { small: 'Small job', medium: 'Medium job', large: 'Big job' }[i.effort] || i.effort;
        const impBadge = i.impact === 'high' ? 'bg-primary' : (i.impact === 'medium' ? 'bg-info text-white' : 'bg-light text-dark');
        const page = i.url ? '<a class="gl-idea-page text-primary" href="' + esc(i.url) + '" target="_blank" rel="noopener">' + esc(Seo.path(i.url) || i.url) + ' <i class="bx bx-link-external" aria-hidden="true"></i></a>'
            : '<span class="gl-idea-page">Whole site</span>';
        const btn = i.added
            ? '<button type="button" class="btn btn-sm btn-light" disabled><i class="bx bx-check me-1" aria-hidden="true"></i>In the action plan</button> <a class="btn btn-sm btn-link text-primary" href="' + esc(R.plans + '?siteId=' + st.siteId) + '">Open it</a>'
            : '<button type="button" class="btn btn-sm btn-outline-primary gl-add" data-i="' + idx + '"><i class="bx bx-list-plus me-1" aria-hidden="true"></i>Add to the action plan</button>';
        return '<article class="gl-idea" data-impact="' + esc(i.impact) + '">' +
            '<h6 class="gl-idea-title">' + (idx + 1) + '. ' + esc(i.title) + '</h6>' +
            '<div class="gl-idea-meta"><span class="badge ' + impBadge + '">' + esc(impact) + '</span><span class="badge bg-light text-dark">' + esc(effort) + '</span>' +
            '<span class="badge bg-light text-dark"><i class="bx bx-target-lock me-1" aria-hidden="true"></i>' + esc(i.goal) + '</span>' + page + '</div>' +
            '<p class="gl-idea-change"><strong>Change:</strong> ' + esc(i.change) + '</p>' +
            (i.why ? '<p class="gl-idea-why"><strong>Why:</strong> ' + esc(i.why) + '</p>' : '') +
            '<div class="gl-idea-acts">' + btn + '<button type="button" class="btn btn-sm btn-light gl-copy" data-i="' + idx + '"><i class="bx bx-copy me-1" aria-hidden="true"></i>Copy</button></div>' +
            '</article>';
    }

    function currentItems() {
        const d = st.data;
        return st.view === 'ai' && d.ai ? d.ai.items : d.rules;
    }

    function renderIdeas() {
        const d = st.data;
        const ai = d.ai;
        const showAi = st.view === 'ai' && ai;
        const items = currentItems();
        $('#glAi span').text(ai ? 'Write it again' : 'Write it with AI');
        $('#glAi').prop('disabled', !AI_READY || st.busy);
        $('#glSource').html(showAi
            ? 'Written by Claude (' + esc(ai.by) + ') at ' + esc(ai.at) + ', from the numbers on this page. Kept 12 hours.'
            : 'Worked out from the numbers on this page by simple rules.' + (AI_READY ? ' Press <strong>Write it with AI</strong> for Claude\'s list.' : ''));
        $('#glSwap').toggleClass('d-none', !ai).text(showAi ? 'Show the simple list' : 'Show Claude\'s list');
        $('#glSummary').html(showAi && ai.summary ? '<div class="gl-summary">' + esc(ai.summary) + '</div>' : '');
        const shown = st.showAll ? items : items.slice(0, SHOW);
        $('#glIdeas').html(items.length ? shown.map(ideaCard).join('') + (shown.length < items.length
            ? '<button type="button" class="btn btn-sm btn-light align-self-start" id="glMore"><i class="bx bx-chevron-down me-1" aria-hidden="true"></i>Show ' + (items.length - shown.length) + ' more</button>' : '')
            : '<div class="seo-empty"><i class="bx bx-check-circle"></i><p>Nothing stands out in these numbers.</p><small class="text-secondary">Come back when there are more visits, or press Write it with AI for a closer look.</small></div>');
    }

    $('#glSwap').on('click', function () { st.view = st.view === 'ai' ? 'rules' : 'ai'; st.showAll = false; renderIdeas(); });
    $('#glIdeas').on('click', '#glMore', function () { st.showAll = true; renderIdeas(); });

    $('#glAi').on('click', function () {
        if (st.busy) { return; }
        st.busy = true;
        const $b = $(this).prop('disabled', true);
        const label = $b.find('span').text();
        $b.find('span').text('Claude is writing… (up to a minute)');
        $b.find('i').attr('class', 'bx bx-loader-alt bx-spin me-1');
        const siteId = st.siteId;
        Seo.post(R.ai, { siteId: siteId }).then((res) => {
            if (siteId !== st.siteId) { return; }
            st.data.ai = res.data;
            st.view = 'ai';
            st.showAll = false;
            toastr.success('Claude wrote the list.');
        }).catch(() => {}).finally(() => {
            st.busy = false;
            $b.find('i').attr('class', 'bx bx-magic-wand me-1');
            $b.find('span').text(label);
            if (st.data) { renderIdeas(); } else { $b.prop('disabled', !AI_READY); }
        });
    });

    $('#glIdeas').on('click', '.gl-add', function () {
        const i = currentItems()[+$(this).data('i')];
        if (!i) { return; }
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Adding…');
        Seo.post(R.add, { siteId: st.siteId, title: i.title, goal: i.goal, page: i.url || i.page, change: i.change, why: i.why, impact: i.impact }).then((res) => {
            [st.data.rules, (st.data.ai || {}).items || []].forEach((list) => list.forEach((x) => { if (x.fp === res.data.fp) { x.added = true; } }));
            i.added = true;
            toastr.success(res.message);
            renderIdeas();
        }).catch(() => $b.prop('disabled', false).html('<i class="bx bx-list-plus me-1"></i>Add to the action plan'));
    });

    $('#glIdeas').on('click', '.gl-copy', function () {
        const i = currentItems()[+$(this).data('i')];
        if (!i) { return; }
        Seo.copy(i.title + '\nGoal: ' + i.goal + '\nPage: ' + (i.url || 'whole site') + '\nChange: ' + i.change + (i.why ? '\nWhy: ' + i.why : ''));
    });

    /* -------------------------------------------------------------- chart */
    function renderDaily(ga, r) {
        const rows = ga.daily || [];
        const known = ga.keyEventsKnown && rows.some((x) => (x.keyEvents || 0) > 0 || (x.prevKeyEvents || 0) > 0);
        const key = known ? 'keyEvents' : 'sessions', prevKey = known ? 'prevKeyEvents' : 'prevSessions';
        const what = known ? 'Key events' : 'Visits';
        $('#glDailyTitle').text(what + ' per day');
        $('#glDaily').attr('aria-label', what + ' per day, the last 28 days and the 28 days before');
        $('#glDailySub').text(known ? 'The last 28 days (blue) against the same days of the 28 days before (gray).'
            : (rows.length ? 'No key events counted yet, so this shows visits: the last 28 days (blue) against the 28 days before (gray).' : ''));
        if (!rows.length || !rows.some((x) => x[key] > 0 || x[prevKey] > 0)) {
            AxisCharts.clear('#glDaily');
            $('#glDaily').html(empty('bx-line-chart', 'No numbers from Google Analytics yet.', ga.status === 'ok' ? 'GA4 sent back no visits for these days.' : 'Connect Google Analytics to see them.'));
            $('#glDailyToggle').prop('hidden', true);
            $('#glDailyTable').prop('hidden', true).empty();
            return;
        }
        $('#glDaily').empty();
        $('#glDailyToggle').prop('hidden', false);
        const opts = AxisCharts.base('line', {
            chart: { height: 280 },
            series: [
                { name: 'Last 28 days', data: rows.map((x) => x[key]) },
                { name: 'The 28 days before', data: rows.map((x) => x[prevKey]) },
            ],
            colors: [P.series[0], P.other],
            stroke: { width: [2, 2], dashArray: [0, 5] },
            xaxis: { type: 'category', categories: rows.map((x) => dayLabel(x.day)), tickAmount: window.innerWidth < 576 ? 3 : 7, labels: { rotate: 0, hideOverlappingLabels: true } },
            yaxis: { decimalsInFloat: 0 },
            legend: { show: true },
            tooltip: {
                shared: true, intersect: false,
                x: { formatter: (v, o) => { const x = rows[o && o.dataPointIndex !== undefined ? o.dataPointIndex : 0]; return x ? dayLabel(x.day) + ' (before: ' + dayLabel(x.prevDay) + ')' : v; } },
                y: { formatter: (v) => num(v) },
            },
        });
        AxisCharts.render('#glDaily', opts);
        $('#glDailyTable').html('<table class="table table-sm axc-table mb-0"><thead><tr><th>Day</th><th class="text-end">' + esc(what) + '</th><th>Day before</th><th class="text-end">' + esc(what) + '</th></tr></thead><tbody>' +
            rows.map((x) => '<tr><td>' + esc(dayLabel(x.day)) + '</td><td class="text-end">' + num(x[key]) + '</td><td>' + esc(dayLabel(x.prevDay)) + '</td><td class="text-end">' + num(x[prevKey]) + '</td></tr>').join('') + '</tbody></table>');
    }

    $('#glDailyToggle').on('click', function () {
        const $t = $('#glDailyTable');
        const show = $t.prop('hidden');
        $t.prop('hidden', !show);
        $(this).attr('aria-expanded', show ? 'true' : 'false').text(show ? 'Hide the table' : 'Show as table');
    });

    /* ----------------------------------------------- device / channel meters */
    function meters(rows, known) {
        rows = (rows || []).filter((x) => x.sessions > 0);
        if (!rows.length) { return '<p class="small text-secondary mb-0">No numbers yet.</p>'; }
        const val = (x) => known ? (x.rate || 0) : (x.engagementRate || 0);
        const max = Math.max.apply(null, rows.map(val)) || 1;
        return rows.slice(0, 7).map((x) => '<div class="axc-meter"><span class="axc-meter-name" title="' + esc(x.name) + '">' + esc(x.name) + '</span>' +
            '<span class="axc-meter-track" aria-hidden="true"><span class="axc-meter-fill d-block" style="width:' + Math.max(2, Math.round(val(x) / max * 100)) + '%"></span></span>' +
            '<span class="axc-meter-figure">' + (known ? pct(x.rate, 2) : pct(x.engagementRate)) + ' <span class="text-secondary">· ' + num(x.sessions) + '</span></span></div>').join('');
    }

    function renderSegments(ga) {
        const known = ga.keyEventsKnown && ga.totals && ga.totals.keyEvents > 0;
        $('#glSegSub').text(known ? 'Key events per 100 visits, the last 28 days (and the number of visits).' : 'No key events yet: visits that stayed, the last 28 days (and the number of visits).');
        $('#glDevices').html(meters(ga.devices, known));
        $('#glChannels').html(meters(ga.channels, known));
    }

    /* -------------------------------------------------------------- tables */
    function renderGoals(ga) {
        const goals = ga.goals || [], likely = ga.likelyGoals || [];
        if (!goals.length && !likely.length) {
            $('#glGoals').html(empty('bx-target-lock', ga.status === 'ok' ? 'No goals marked yet.' : 'Connect Google Analytics to see your goals.',
                ga.status === 'ok' ? 'In GA4 open Admin > Events and switch on "Mark as key event" for the events that mean a sign-up, an inquiry or a sale.' : ''));
            return;
        }
        $('#glGoals').html('<table class="table table-sm axc-table gl-table mb-0"><thead><tr><th>Goal</th><th>Event in GA4</th><th class="text-end">Last 28 days</th><th class="text-end">28 days before</th><th>Change</th></tr></thead><tbody>' +
            goals.map((g) => '<tr><td class="text-dark">' + esc(g.label) + '</td><td><code>' + esc(g.name) + '</code></td><td class="text-end">' + num(g.keyEvents) + '</td><td class="text-end">' + num(g.prevKeyEvents) + '</td><td class="small">' + change(g.keyEvents, g.prevKeyEvents).replace(/ than the 28 days before \([^)]*\)/, '') + '</td></tr>').join('') +
            likely.map((g) => '<tr><td class="text-dark">' + esc(g.label) + ' <span class="badge bg-warning text-dark ms-1">Not marked</span></td><td><code>' + esc(g.name) + '</code></td><td class="text-end">' + num(g.count) + ' <span class="text-secondary small">times</span></td><td class="text-end">—</td><td class="small text-secondary">Mark it as a key event in GA4 to count it</td></tr>').join('') +
            '</tbody></table>');
    }

    function renderLanding(ga) {
        const rows = ga.landing || [];
        const byKe = ga.chance === 'keyEvents' && !!(ga.totals && ga.totals.rate > 0);
        $('#glLandingSub').text(byKe
            ? 'The pages visits started on, the biggest chance first: "missed" is about how many more key events the page would bring at the whole site\'s rate (' + pct(ga.totals && ga.totals.rate, 2) + ').'
            : 'The pages visits started on, the biggest chance first: the visits that left without doing anything.');
        if (!rows.length) {
            $('#glLandingSub').text('The pages visits started on.');
            $('#glLanding').html(empty('bx-file', ga.status === 'ok' ? 'No landing pages in these days.' : 'Connect Google Analytics to see where visitors start.'));
            return;
        }
        $('#glLanding').html('<table class="table table-sm axc-table gl-table mb-0"><thead><tr><th>Page</th><th class="text-end">Visits</th><th class="text-end">Stayed</th><th class="text-end">Time</th><th class="text-end">Key events</th><th class="text-end">Per visit</th><th class="text-end">' + (byKe ? 'Missed' : 'Left') + '</th></tr></thead><tbody>' +
            rows.slice(0, 20).map((x) => '<tr><td class="gl-page">' + (x.url ? '<a class="text-primary" href="' + esc(x.url) + '" target="_blank" rel="noopener">' + esc(x.page) + '</a>' : esc(x.page)) + '</td>' +
                '<td class="text-end">' + num(x.sessions) + '</td><td class="text-end">' + pct(x.engagementRate, 0) + '</td><td class="text-end">' + secs(x.avgSeconds) + '</td>' +
                '<td class="text-end">' + (x.keyEvents === null ? '—' : num(x.keyEvents)) + '</td><td class="text-end">' + (x.rate === null ? '—' : pct(x.rate, 2)) + '</td>' +
                '<td class="text-end fw-semibold">' + (x.chance > 0 ? (byKe ? '≈ ' : '') + num(x.chance) : '—') + '</td></tr>').join('') +
            '</tbody></table>');
    }

    /* ------------------------------------------- TouristGuide.ph behaviour */
    function renderBehaviour(bh) {
        const $card = $('#glBehaviourCard');
        if (!bh || !bh.applies || !bh.available) { $card.addClass('d-none'); return; }
        $card.removeClass('d-none');
        const L = bh.links || {};
        $('#glBhLinks').html([['overview', 'Visitor Behavior', 'bx-bar-chart-alt-2'], ['actions', 'Actions', 'bx-pointer'], ['pages', 'Pages', 'bx-file']]
            .filter((l) => L[l[0]]).map((l) => '<a class="btn btn-sm btn-light" href="' + esc(L[l[0]]) + '"><i class="bx ' + l[2] + ' me-1" aria-hidden="true"></i>' + esc(l[1]) + '</a>').join(''));

        let html = '';
        const k = bh.kpis, p = bh.previous || {};
        if (k) {
            const pt = (v) => (v === null || v === undefined) ? '—' : Math.round(v) + '%';
            html += '<div class="axc-kpis">' +
                tile('Visitors', num(k.visitors), change(k.visitors, p.visitors)) +
                tile('Left after one page', pt(k.bounce_rate), p.bounce_rate !== undefined ? 'The 28 days before: ' + pt(p.bounce_rate) : '') +
                tile('Scroll depth', pt(k.avg_scroll), p.avg_scroll !== undefined ? 'The 28 days before: ' + pt(p.avg_scroll) : '') +
                tile('Views that were read', pt(k.read_rate), p.read_rate !== undefined ? 'The 28 days before: ' + pt(p.read_rate) : '') +
                '</div>';
        }
        html += '<div class="row g-3">';
        // the trip planner, step by step
        const f = bh.funnel || [];
        if (f.length) {
            const f0 = Math.max(1, f[0].n);
            html += '<div class="col-lg-6"><h6 class="text-dark mb-2">Trip planner, step by step</h6><div class="axc-meters">' + f.map((s, i) => {
                const drop = i > 0 && f[i - 1].n > 0 ? Math.round(100 - s.n / f[i - 1].n * 100) : null;
                return '<div class="axc-meter"><span class="axc-meter-name" title="' + esc(s.step) + '">' + (i + 1) + '. ' + esc(s.step) + '</span>' +
                    '<span class="axc-meter-track" aria-hidden="true"><span class="axc-meter-fill d-block" style="width:' + Math.max(2, Math.round(s.n / f0 * 100)) + '%"></span></span>' +
                    '<span class="axc-meter-figure">' + num(s.n) + (drop > 0 ? ' <span class="gl-down small">▼ ' + drop + '% gave up</span>' : '') + '</span></div>';
            }).join('') + '</div></div>';
        }
        // started -> finished
        const ev = {};
        (bh.events || []).forEach((e) => { ev[e.name] = e; });
        const pairs = [['sign_up_click', 'sign_up_submit', 'Sign-up'], ['list_business_click', 'inquiry_submit', 'List a business'], ['plan_trip_click', 'trip_created', 'Plan a trip']]
            .filter((x) => ev[x[0]] || ev[x[1]]);
        if (pairs.length) {
            html += '<div class="col-lg-6"><h6 class="text-dark mb-2">Started and finished</h6><ul class="gl-list">' + pairs.map((x) => {
                const a = (ev[x[0]] || {}).n || 0, b = (ev[x[1]] || {}).n || 0;
                return '<li><span>' + esc(x[2]) + ': ' + num(a) + ' clicked, ' + num(b) + ' finished</span><span class="fw-semibold">' + (a > 0 ? pct(b / a, 0) : '—') + '</span></li>';
            }).join('') + '</ul></div>';
        }
        const rage = (bh.rage || []).slice(0, 6);
        html += '<div class="col-lg-6"><h6 class="text-dark mb-2">Rage clicks <span class="small text-secondary fw-normal">3+ fast clicks on one spot</span></h6>' + (rage.length ? '<ul class="gl-list">' + rage.map((x) =>
            '<li><span><span class="gl-path">' + esc(x.path) + '</span><br><span class="text-secondary small">' + esc(x.text || '(no text)') + '</span></span><span class="text-nowrap">' + num(x.n) +
            (x.heatmap ? ' <a class="btn btn-sm btn-light ms-1" href="' + esc(x.heatmap) + '" title="Open the heatmap of this page" aria-label="Open the heatmap of ' + esc(x.path) + '"><i class="bx bx-target-lock"></i></a>' : '') + '</span></li>').join('') + '</ul>'
            : '<p class="small text-secondary mb-0">No rage clicks. Good.</p>') + '</div>';
        const nr = (bh.noResults || []).slice(0, 8);
        html += '<div class="col-lg-6"><h6 class="text-dark mb-2">Searches with no results</h6>' + (nr.length ? '<ul class="gl-list">' + nr.map((x) =>
            '<li><span>' + esc(x.label || '(empty)') + '</span><span class="gl-num">' + num(x.n) + '</span></li>').join('') + '</ul>'
            : '<p class="small text-secondary mb-0">Every search found something.</p>') + '</div>';
        html += '</div>';
        $('#glBehaviour').html(html);
    }

    /* -------------------------------------------------------------- start */
    $('#glSite').on('change', function () {
        st.siteId = String(this.value);
        st.data = null;
        const u = new URL(window.location.href);
        u.searchParams.set('siteId', st.siteId);
        window.history.replaceState(null, '', u.toString());
        load(false);
    });
    $('#glRefresh').on('click', () => load(true));
    load(false);
})();
</script>
@endif
@endsection
