@extends('layouts.master')

@section('title') {{ $site['name'] }} · SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') {{ $site['name'] }} @endslot
    @endcomponent

    <div class="seo-page axc" id="seoSite">
        @include('seo::_nav', ['active' => 'seo.sites'])

        <div class="card" style="border-top: 4px solid {{ $site['color'] }};">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div id="ssScore"></div>
                    <div class="flex-grow-1 min-w-0">
                        <h4 class="mb-1 text-dark">{{ $site['name'] }}</h4>
                        <div class="small text-secondary">
                            {{ $site['business'] }} ·
                            <a href="{{ $site['url'] }}" target="_blank" rel="noopener">{{ $site['host'] }} <i class="bx bx-link-external"></i></a>
                            @if ($canFix) · <span class="text-success"><i class="bx bx-check-shield"></i> DS AXIS can change its page titles and descriptions</span>@endif
                        </div>
                        <div class="d-flex flex-wrap gap-1 mt-2" id="ssConn"></div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="{{ route('seo.sites') }}" class="btn btn-light"><i class="bx bx-edit me-1"></i>Edit / Test</a>
                        <button type="button" class="btn btn-primary" id="ssAnalyze"><i class="bx bx-play me-1"></i>Analyze now</button>
                    </div>
                </div>
                <div class="mt-3" id="ssRun" hidden>
                    <div class="small text-secondary mb-2" id="ssRunHead"></div>
                    <div class="seo-steps" id="ssSteps"></div>
                </div>
            </div>
        </div>

        <ul class="nav nav-tabs seo-tabs mb-3" role="tablist" id="ssTabs">
            @foreach (['overview' => ['Overview', 'bx-bot'], 'issues' => ['Problems', 'bx-error-circle'], 'search' => ['Google search', 'bxl-google'], 'visitors' => ['Visitors', 'bx-user'], 'behaviour' => ['Searches → behaviour', 'bx-transfer'], 'ubersuggest' => ['Ubersuggest', 'bx-bulb'], 'pages' => ['Pages', 'bx-spreadsheet']] as $k => [$label, $icon])
                <li class="nav-item" role="presentation">
                    <button type="button" class="nav-link{{ $k === 'overview' ? ' active' : '' }}" data-bs-toggle="tab" data-bs-target="#ss-{{ $k }}" role="tab" aria-controls="ss-{{ $k }}" aria-selected="{{ $k === 'overview' ? 'true' : 'false' }}" data-tab="{{ $k }}">
                        <i class="bx {{ $icon }} me-1" aria-hidden="true"></i>{{ $label }} <span class="badge bg-light text-dark ms-1" data-count="{{ $k }}"></span>
                    </button>
                </li>
            @endforeach
        </ul>

        <div class="tab-content">
            {{-- Overview: the AI's findings --}}
            <div class="tab-pane fade show active" id="ss-overview" role="tabpanel">
                <div class="axc-kpis" id="ssKpis"></div>
                <div class="row">
                    <div class="col-xl-7">
                        <div class="card"><div class="card-body">
                            <div class="axc-card-head"><h5 class="axc-card-title"><i class="bx bx-bot text-warning me-1"></i>What the last check found</h5><span class="axc-card-sub" id="ssAiSource"></span></div>
                            <div class="seo-summary" id="ssSummary"></div>
                        </div></div>
                    </div>
                    <div class="col-xl-5">
                        <div class="card"><div class="card-body">
                            <div class="axc-card-head"><h5 class="axc-card-title">What to do, best first</h5></div>
                            <ol class="seo-actions-list" id="ssActions"></ol>
                        </div></div>
                    </div>
                </div>
            </div>

            {{-- Problems --}}
            <div class="tab-pane fade" id="ss-issues" role="tabpanel">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <div class="btn-group btn-group-sm" role="group" aria-label="Which problems">
                        <button type="button" class="btn btn-light active" data-view="open">Open</button>
                        <button type="button" class="btn btn-light" data-view="todo">To do by hand</button>
                        <button type="button" class="btn btn-light" data-view="fixed">Fixed</button>
                    </div>
                    <a class="small ms-auto" href="{{ route('seo.issues') }}?siteId={{ $site['id'] }}">All filters on the Problems page →</a>
                </div>
                <div id="ssIssues"></div>
            </div>

            {{-- Google search --}}
            <div class="tab-pane fade" id="ss-search" role="tabpanel">
                <div class="row">
                    <div class="col-xl-6"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Clicks from Google</h5><button type="button" class="axc-table-toggle" data-chart="clicks">Show as table</button></div>
                        <div id="xc-clicks"></div><div id="xt-clicks" hidden></div>
                    </div></div></div>
                    <div class="col-xl-6"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Times seen on Google</h5><button type="button" class="axc-table-toggle" data-chart="impressions">Show as table</button></div>
                        <div id="xc-impressions"></div><div id="xt-impressions" hidden></div>
                    </div></div></div>
                </div>
                <div class="row">
                    <div class="col-xl-6"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Top searches (28 days)</h5><span class="axc-card-sub">from the last check</span></div>
                        <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="ssQueries"></table></div>
                    </div></div></div>
                    <div class="col-xl-6"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Top pages on Google (28 days)</h5></div>
                        <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="ssGscPages"></table></div>
                    </div></div></div>
                </div>
            </div>

            {{-- Visitors --}}
            <div class="tab-pane fade" id="ss-visitors" role="tabpanel">
                <div class="row">
                    <div class="col-xl-6"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Visits</h5><button type="button" class="axc-table-toggle" data-chart="sessions">Show as table</button></div>
                        <div id="xc-sessions"></div><div id="xt-sessions" hidden></div>
                    </div></div></div>
                    <div class="col-xl-6"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Visits where people stayed (engagement rate)</h5><button type="button" class="axc-table-toggle" data-chart="engagement">Show as table</button></div>
                        <div id="xc-engagement"></div><div id="xt-engagement" hidden></div>
                    </div></div></div>
                </div>
                <div class="row">
                    <div class="col-xl-7"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Pages people land on (28 days)</h5></div>
                        <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="ssLanding"></table></div>
                    </div></div></div>
                    <div class="col-xl-5"><div class="card"><div class="card-body">
                        <div class="axc-card-head"><h5 class="axc-card-title">Where visits come from</h5></div>
                        <div class="axc-meters" id="ssChannels"></div>
                    </div></div></div>
                </div>
            </div>

            {{-- Searches -> behaviour --}}
            <div class="tab-pane fade" id="ss-behaviour" role="tabpanel">
                <div class="card"><div class="card-body">
                    <div class="axc-card-head"><h5 class="axc-card-title">What people who search each phrase do on the page</h5><span class="axc-card-sub">Search Console's search → the page it lands on → GA4's engagement there</span></div>
                    <p class="small text-secondary">Stay = most visits engaged (scrolled, clicked or stayed 10 s+). Leave = most left at once: the page does not answer that search.</p>
                    <div class="d-flex flex-wrap gap-2 mb-2" id="ssVerdicts"></div>
                    <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="ssRelations"></table></div>
                </div></div>
            </div>

            {{-- Ubersuggest --}}
            <div class="tab-pane fade" id="ss-ubersuggest" role="tabpanel">
                <div class="card"><div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <span class="small text-secondary me-2">Look up in Ubersuggest (through the SEO Helper extension):</span>
                        <button type="button" class="btn btn-sm btn-light seo-ub-queue" data-kind="competitors"><i class="bx bx-group me-1"></i>Competitors</button>
                        <button type="button" class="btn btn-sm btn-light seo-ub-queue" data-kind="backlink_opportunities"><i class="bx bx-link me-1"></i>Link-building opportunities</button>
                        <button type="button" class="btn btn-sm btn-light seo-ub-queue" data-kind="backlinks"><i class="bx bx-link-alt me-1"></i>Backlinks</button>
                        <button type="button" class="btn btn-sm btn-light seo-ub-queue" data-kind="top_pages"><i class="bx bx-trending-up me-1"></i>Top pages</button>
                        <a class="small ms-auto" href="{{ route('seo.research') }}?siteId={{ $site['id'] }}">Keyword ideas and more on the Ubersuggest page →</a>
                    </div>
                    <div id="ssUb"></div>
                </div></div>
            </div>

            {{-- Pages --}}
            <div class="tab-pane fade" id="ss-pages" role="tabpanel">
                <div class="card"><div class="card-body">
                    <div class="axc-card-head"><h5 class="axc-card-title">Pages read by the last check</h5><span class="axc-card-sub">Problem pages first</span></div>
                    <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="ssPages"></table></div>
                </div></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('seo::_js', ['charts' => true])
<script>
(function () {
    'use strict';
    const SITE = @json($site);
    const R = {
        data: @json(route('seo.site.data')), analyze: @json(route('seo.sites.analyze')), run: @json(route('seo.run.status')),
        reports: @json(route('seo.reports.data')), issues: @json(route('seo.issues.data')), queue: @json(route('seo.research.queue')),
        approve: @json(route('seo.issues.approve')), done: @json(route('seo.issues.done')), dismiss: @json(route('seo.issues.dismiss')),
        reopen: @json(route('seo.issues.reopen')), suggest: @json(route('seo.issues.suggest')), undo: @json(route('seo.fixes.undo')),
    };
    const { esc, num, pct, path } = Seo;
    let D = null, REP = null, issueView = 'open', poll = null;
    const tables = {};

    const verdict = (v) => {
        const m = { stay: ['bx-like', 'Stay'], leave: ['bx-exit', 'Leave'], mixed: ['bx-transfer-alt', 'Mixed'], few: ['bx-question-mark', 'Too few visits'] };
        const x = m[v] || m.few;
        return '<span class="seo-verdict seo-verdict-' + (m[v] ? v : 'few') + '"><i class="bx ' + x[0] + '"></i>' + x[1] + '</span>';
    };
    const delta = (now, before, lowerIsBetter) => {
        if (now === null || before === null || before === undefined || !before) { return ''; }
        const d = (now - before) / before * 100;
        const good = lowerIsBetter ? d < 0 : d > 0;
        return ' <span class="' + (good ? 'up' : 'down') + '">' + (d > 0 ? '▲ ' : '▼ ') + Math.abs(d).toFixed(0) + '%</span> vs the 28 days before';
    };

    // ---------- the run ----------
    function showRun(run) {
        if (!run || run.status === 'done') { $('#ssRun').prop('hidden', true); return; }
        const icons = { done: 'bx-check-circle', running: 'bx-loader-alt bx-spin', failed: 'bx-error-circle', skipped: 'bx-minus-circle', waiting: 'bx-time' };
        $('#ssRun').prop('hidden', false);
        $('#ssRunHead').html(run.status === 'failed' ? '<span class="text-danger"><i class="bx bx-error me-1"></i>' + esc(run.error || 'The check failed.') + '</span>'
            : (run.status === 'queued' ? 'The check is waiting to start (queued ' + esc(run.queuedAt) + ')…' : 'Checking now, step by step:'));
        $('#ssSteps').html(run.steps.map((s) => '<span class="seo-step is-' + s.state + '" title="' + esc(s.note || '') + '"><i class="bx ' + (icons[s.state] || 'bx-time') + '"></i>' + esc(s.label) +
            (s.note && s.state !== 'waiting' ? ' <span class="seo-step-note">· ' + esc(s.note.length > 70 ? s.note.slice(0, 70) + '…' : s.note) + '</span>' : '') + '</span>').join(''));
        $('#ssAnalyze').prop('disabled', run.status === 'queued' || run.status === 'running');
        if ((run.status === 'queued' || run.status === 'running') && !poll) {
            poll = setInterval(() => {
                Seo.get(R.run, { id: run.id }, { quiet: true }).then((res) => {
                    showRun(res.data);
                    if (res.data.status === 'done' || res.data.status === 'failed') {
                        clearInterval(poll); poll = null;
                        if (res.data.status === 'done') { toastr.success('The check is done.'); load(); loadReport(); loadIssues(); }
                        $('#ssAnalyze').prop('disabled', false);
                    }
                }, () => {});
            }, 4000);
        }
    }
    $('#ssAnalyze').on('click', function () {
        $(this).prop('disabled', true);
        Seo.post(R.analyze, { id: SITE.id }).then((res) => { toastr.success(res.message); showRun(res.data); }, () => $(this).prop('disabled', false));
    });

    // ---------- overview ----------
    function overview() {
        const last = D.last;
        $('#ssScore').html(Seo.scoreRing(D.site.score).replace('seo-ring ', 'seo-ring seo-ring-lg '));
        $('#ssConn').html(Seo.connBadge(D.site.gscStatus, 'Search Console', D.site.gscError) + Seo.connBadge(D.site.gaStatus, 'GA4', D.site.gaError) +
            '<span class="small text-secondary ms-2">' + (D.site.lastAnalyzedAt ? 'Last check ' + esc(D.site.lastAnalyzedAt) : 'Not checked yet') + '</span>');
        $('[data-count="issues"]').text(D.issues.open || '');
        if (!last) {
            $('#ssSummary').html('<div class="seo-empty"><i class="bx bx-search-alt"></i><p>No check yet.</p><small class="text-secondary">Press Analyze now. It reads the pages, Search Console, GA4 and your keywords, then the AI writes what to do.</small></div>');
            $('#ssActions').html('');
        } else {
            $('#ssSummary').html(esc(last.summary || '').replace(/\n/g, '<br>'));
            $('#ssAiSource').text(last.aiSource ? 'AI: ' + last.aiSource : 'From the rules (no AI key)');
            const acts = last.actions || [];
            const imp = { high: 'bg-danger', medium: 'bg-warning text-dark', low: 'bg-light text-dark' };
            $('#ssActions').html(acts.length ? acts.map((a) => '<li><strong class="text-dark">' + esc(a.title) + '</strong><div class="small text-dark">' + esc(a.why) + '</div>' +
                '<div class="mt-1"><span class="badge ' + (imp[a.impact] || 'bg-light text-dark') + '">' + esc(a.impact) + ' impact</span> <span class="badge bg-light text-dark">' + esc(a.effort) + ' effort</span>' +
                (a.issueIds && a.issueIds.length ? ' <a href="#" class="small seo-to-issues">' + a.issueIds.length + ' problem(s) →</a>' : '') + '</div></li>').join('')
                : '<li class="text-secondary">Nothing to do right now.</li>');
        }
        const st = (last && last.stats) || {};
        const g = st.gsc, a = st.ga;
        const t = [
            ['Open problems', num(D.issues.open), num(D.issues.auto) + ' DS AXIS can change itself'],
            ['Clicks from Google (28 days)', g ? num(g.clicks) : '—', g ? delta(g.clicks, g.clicksBefore) : 'Search Console not connected'],
            ['Seen on Google (28 days)', g ? num(g.impressions) : '—', g ? delta(g.impressions, g.impressionsBefore) : ''],
            ['Visits (28 days)', a ? num(a.sessions) : '—', a ? 'GA4' : 'GA4 not connected'],
            ['Pages read', num(st.pages), D.keywords + ' tracked keywords'],
        ];
        $('#ssKpis').html(t.map((x) => '<div class="axc-tile"><div class="axc-tile-label">' + x[0] + '</div><div class="axc-tile-value">' + x[1] + '</div><div class="axc-tile-note">' + x[2] + '</div></div>').join(''));
        searchTables(g); visitorTables(a); behaviour(); pages(); ub();
    }
    $('#ssActions').on('click', '.seo-to-issues', function (e) { e.preventDefault(); bootstrap.Tab.getOrCreateInstance(document.querySelector('[data-tab="issues"]')).show(); });

    function searchTables(g) {
        if (!g) {
            const empty = '<tbody><tr><td class="text-secondary">Connect Search Console and run a check.</td></tr></tbody>';
            $('#ssQueries, #ssGscPages').html(empty); return;
        }
        $('#ssQueries').html('<thead><tr><th>Search</th><th class="text-end">Clicks</th><th class="text-end">Seen</th><th class="text-end">Click rate</th><th class="text-end">Position</th></tr></thead><tbody>' +
            (g.topQueries || []).slice(0, 25).map((q) => '<tr><td class="text-dark">' + esc(q.query) + '</td><td class="text-end">' + num(q.clicks) + '</td><td class="text-end">' + num(q.impressions) + '</td><td class="text-end">' + pct(q.ctr) + '</td><td class="text-end">' + num(q.position, 1) + '</td></tr>').join('') + '</tbody>');
        $('#ssGscPages').html('<thead><tr><th>Page</th><th class="text-end">Clicks</th><th class="text-end">Seen</th><th class="text-end">Click rate</th><th class="text-end">Position</th></tr></thead><tbody>' +
            (g.topPages || []).slice(0, 25).map((q) => '<tr><td><a class="seo-url" href="' + esc(q.page) + '" target="_blank" rel="noopener" title="' + esc(q.page) + '">' + esc(path(q.page)) + '</a></td><td class="text-end">' + num(q.clicks) + '</td><td class="text-end">' + num(q.impressions) + '</td><td class="text-end">' + pct(q.ctr) + '</td><td class="text-end">' + num(q.position, 1) + '</td></tr>').join('') + '</tbody>');
    }
    function visitorTables(a) {
        if (!a) {
            $('#ssLanding').html('<tbody><tr><td class="text-secondary">Connect GA4 (the site\'s property id) and run a check.</td></tr></tbody>');
            $('#ssChannels').html('<p class="text-secondary small mb-0">No GA4 data yet.</p>'); return;
        }
        $('#ssLanding').html('<thead><tr><th>Page</th><th class="text-end">Visits</th><th class="text-end">Stayed</th><th class="text-end">Avg time</th>' + (a.landing.some((r) => r.keyEvents !== null) ? '<th class="text-end">Key events</th>' : '') + '</tr></thead><tbody>' +
            a.landing.slice(0, 25).map((r) => '<tr><td class="text-dark"><span class="seo-url" title="' + esc(r.page) + '">' + esc(r.page) + '</span></td><td class="text-end">' + num(r.sessions) + '</td><td class="text-end">' + pct(r.engagementRate, 0) + '</td><td class="text-end">' + num(r.avgSeconds) + ' s</td>' +
                (r.keyEvents !== null && r.keyEvents !== undefined ? '<td class="text-end">' + num(r.keyEvents) + '</td>' : '') + '</tr>').join('') + '</tbody>');
        const max = Math.max(1, ...a.channels.map((c) => c.sessions));
        $('#ssChannels').html(a.channels.map((c) => '<div class="axc-meter"><span class="axc-meter-name" title="' + esc(c.channel) + '">' + esc(c.channel) + '</span><span class="axc-meter-track"><span class="axc-meter-fill" style="width:' + (c.sessions / max * 100) + '%"></span></span><span class="axc-meter-figure">' + num(c.sessions) + ' · ' + pct(c.engagementRate, 0) + ' stay</span></div>').join(''));
    }
    function behaviour() {
        const rows = D.behaviour || [];
        $('[data-count="behaviour"]').text(rows.length || '');
        if (!rows.length) {
            $('#ssRelations').html('<tbody><tr><td class="text-secondary">Needs Search Console and GA4 connected, and a check.</td></tr></tbody>'); $('#ssVerdicts').html(''); return;
        }
        const c = { stay: 0, leave: 0, mixed: 0, few: 0 };
        rows.forEach((r) => { c[r.verdict] = (c[r.verdict] || 0) + 1; });
        $('#ssVerdicts').html(['stay', 'mixed', 'leave', 'few'].map((v) => verdict(v) + ' <span class="small text-dark me-3">' + c[v] + ' search(es)</span>').join(''));
        $('#ssRelations').html('<thead><tr><th>Search</th><th>Lands on</th><th class="text-end">Clicks</th><th class="text-end">Position</th><th class="text-end">Visits</th><th class="text-end">Stayed</th><th class="text-end">Avg time</th><th>Verdict</th><th>Why / what to change</th></tr></thead><tbody>' +
            rows.map((r) => '<tr><td class="text-dark">' + esc(r.query) + '</td><td><a class="seo-url" style="max-width:220px" href="' + esc(r.page) + '" target="_blank" rel="noopener" title="' + esc(r.page) + '">' + esc(path(r.page)) + '</a></td>' +
                '<td class="text-end">' + num(r.clicks) + '</td><td class="text-end">' + num(r.position, 1) + '</td><td class="text-end">' + num(r.sessions) + '</td><td class="text-end">' + (r.engagementRate !== null ? pct(r.engagementRate, 0) : '—') + '</td>' +
                '<td class="text-end">' + (r.avgSeconds !== null ? num(r.avgSeconds) + ' s' : '—') + '</td><td>' + verdict(r.verdict) + '</td><td class="small text-dark">' + esc(r.note || '') + '</td></tr>').join('') + '</tbody>');
    }
    function pages() {
        const rows = D.pages || [];
        $('[data-count="pages"]').text(rows.length || '');
        if (!rows.length) { $('#ssPages').html('<tbody><tr><td class="text-secondary">No pages read yet.</td></tr></tbody>'); return; }
        $('#ssPages').html('<thead><tr><th>Page</th><th>Status</th><th>Title</th><th class="text-end">Words</th><th class="text-end">Load</th><th>Problems</th></tr></thead><tbody>' +
            rows.map((p) => '<tr><td><a class="seo-url" style="max-width:240px" href="' + esc(p.url) + '" target="_blank" rel="noopener" title="' + esc(p.url) + '">' + esc(path(p.url)) + '</a></td>' +
                '<td>' + (p.status && p.status < 400 ? '<span class="badge bg-light text-dark">' + p.status + '</span>' : '<span class="badge bg-danger">' + (p.status || 'no answer') + '</span>') + (p.noindex ? ' <span class="badge bg-warning text-dark">noindex</span>' : '') + '</td>' +
                '<td class="small text-dark"><span class="seo-url" style="max-width:280px" title="' + esc(p.title || '') + '">' + esc(p.title || '—') + '</span></td>' +
                '<td class="text-end">' + num(p.words) + '</td><td class="text-end">' + (p.loadMs ? (p.loadMs / 1000).toFixed(1) + ' s' : '—') + '</td>' +
                '<td class="small">' + (p.codes && p.codes.length ? p.codes.map((c) => '<span class="badge bg-light text-dark me-1">' + esc(c.replace(/_/g, ' ')) + '</span>').join('') : '<span class="text-success"><i class="bx bx-check"></i> none</span>') + '</td></tr>').join('') + '</tbody>');
    }
    function ub() {
        const u = D.ubersuggest || {};
        const section = (title, rows, cols) => '<h6 class="text-dark mt-3">' + title + ' <span class="badge bg-light text-dark">' + rows.length + '</span></h6>' + (rows.length
            ? '<div class="table-responsive"><table class="table table-sm seo-table axc-table"><thead><tr>' + cols.map((c) => '<th' + (c[2] ? ' class="text-end"' : '') + '>' + c[0] + '</th>').join('') + '</tr></thead><tbody>' +
              rows.slice(0, 30).map((r) => '<tr>' + cols.map((c) => '<td' + (c[2] ? ' class="text-end"' : ' class="text-dark"') + '>' + c[1](r) + '</td>').join('') + '</tr>').join('') + '</tbody></table></div>'
            : '<p class="small text-secondary">Nothing yet: press the button above, or open it in Ubersuggest with the SEO Helper on.</p>');
        const link = (r) => r.url ? '<a class="seo-url" href="' + esc(r.url) + '" target="_blank" rel="noopener" title="' + esc(r.url) + '">' + esc(r.url) + '</a>' : '';
        const total = (u.keywords || []).length + (u.competitors || []).length + (u.opportunities || []).length + (u.backlinks || []).length + (u.topPages || []).length;
        $('[data-count="ubersuggest"]').text(total || '');
        $('#ssUb').html(
            section('Competitors', u.competitors || [], [['Domain', (r) => esc(r.domain)], ['Traffic', (r) => num(r.traffic), 1], ['Authority', (r) => num(r.authority), 1]]) +
            section('Link-building opportunities', u.opportunities || [], [['Site', (r) => esc(r.domain)], ['Page', link], ['Authority', (r) => num(r.authority), 1]]) +
            section('Keyword ideas', u.keywords || [], [['Keyword', (r) => esc(r.keyword)], ['Searches / month', (r) => num(r.volume), 1], ['Difficulty', (r) => num(r.difficulty), 1], ['CPC', (r) => r.cpc !== null ? '$' + num(r.cpc, 2) : '—', 1]]) +
            section('Backlinks', u.backlinks || [], [['From', (r) => esc(r.domain)], ['Page', link], ['Authority', (r) => num(r.authority), 1]]) +
            section('Top pages', u.topPages || [], [['Page', link], ['Traffic', (r) => num(r.traffic), 1]])
        );
    }
    $('.seo-ub-queue').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.queue, { kind: $b.data('kind'), siteId: SITE.id, query: SITE.host }).then((res) => toastr.success(res.message), () => {}).finally(() => $b.prop('disabled', false));
    });

    // ---------- charts (90 days) ----------
    function chartLine(key, label, values, days, opts) {
        opts = opts || {};
        const has = values.some((v) => v !== null);
        if (!has) { AxisCharts.clear('#xc-' + key); $('#xc-' + key).html('<div class="axc-empty"><i class="bx bx-line-chart"></i><p>No numbers yet</p><small>' + esc(opts.empty || 'Connect it and run a check.') + '</small></div>'); return; }
        $('#xc-' + key).empty();
        AxisCharts.render('#xc-' + key, AxisCharts.base('area', {
            series: [{ name: label, data: days.map((d, i) => [new Date(d + 'T00:00:00').getTime(), values[i]]) }],
            colors: [AxisCharts.palette.series[0]],
            xaxis: { type: 'datetime', labels: { datetimeUTC: false, format: 'MMM d' } },
            yaxis: opts.yaxis || {},
            tooltip: { x: { format: 'ddd, MMM d, yyyy' }, y: { formatter: opts.fmt || ((v) => AxisCharts.fmt(v)) } },
            legend: { show: false },
        }));
        tables[key] = '<table class="table table-sm axc-table"><thead><tr><th>Day</th><th class="text-end">' + esc(label) + '</th></tr></thead><tbody>' +
            days.map((d, i) => '<tr><td>' + d + '</td><td class="text-end">' + (values[i] === null ? '—' : (opts.fmt ? opts.fmt(values[i]) : num(values[i], 1))) + '</td></tr>').join('') + '</tbody></table>';
        if (!$('#xt-' + key).prop('hidden')) { $('#xt-' + key).html(tables[key]); }
    }
    function charts() {
        if (!REP || !window.AxisCharts) { return; }
        const days = REP.daily.map((d) => d.day);
        const col = (k) => REP.daily.map((d) => d[k]);
        chartLine('clicks', 'Clicks', col('clicks'), days, { empty: 'Connect Search Console and run a check.' });
        chartLine('impressions', 'Times seen', col('impressions'), days, { empty: 'Connect Search Console and run a check.' });
        chartLine('sessions', 'Visits', col('sessions'), days, { empty: 'Add the GA4 property id and run a check.' });
        chartLine('engagement', 'Engagement rate', col('engagementRate').map((v) => v === null ? null : Math.round(v * 1000) / 10), days,
            { empty: 'Add the GA4 property id and run a check.', fmt: (v) => AxisCharts.pct(v), yaxis: { max: 100, labels: { formatter: (v) => Math.round(v) + '%' } } });
    }
    $(document).on('click', '.axc-table-toggle', function () {
        const k = $(this).data('chart'), $t = $('#xt-' + k), show = $t.prop('hidden');
        $t.prop('hidden', !show).html(show ? (tables[k] || '<p class="small text-secondary">No numbers yet.</p>') : '');
        $('#xc-' + k).prop('hidden', show);
        $(this).text(show ? 'Show as chart' : 'Show as table');
    });
    function loadReport() {
        return Seo.get(R.reports, { siteId: SITE.id, range: 90 }, { quiet: true }).then((res) => { REP = res.data; charts(); }, () => {});
    }
    document.querySelectorAll('#ssTabs [data-bs-toggle="tab"]').forEach((b) => b.addEventListener('shown.bs.tab', () => { if (['search', 'visitors'].includes(b.dataset.tab)) { charts(); } }));

    // ---------- problems ----------
    function loadIssues() {
        return Seo.get(R.issues, { siteId: SITE.id, view: issueView }, { quiet: true }).then((res) => {
            const rows = res.data.rows;
            $('#ssIssues').html(rows.length ? rows.map((i) => Seo.issueCard(i)).join('') + (res.data.total > rows.length ? '<p class="small text-secondary">' + (res.data.total - rows.length) + ' more on the Problems page.</p>' : '')
                : '<div class="seo-empty"><i class="bx bx-check-circle"></i><p>Nothing here.</p></div>');
        }, () => {});
    }
    $('#ss-issues [data-view]').on('click', function () { $('#ss-issues [data-view]').removeClass('active'); $(this).addClass('active'); issueView = $(this).data('view'); loadIssues(); });
    Seo.bindIssues($('#ssIssues'), R, () => { loadIssues(); load(); });

    function load() {
        return Seo.get(R.data, { id: SITE.id }).then((res) => {
            D = res.data;
            overview();
            showRun(D.current);
        });
    }
    load(); loadReport(); loadIssues();
})();
</script>
@endsection
