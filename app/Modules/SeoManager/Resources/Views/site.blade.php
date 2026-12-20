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
            @foreach (['overview' => ['Overview', 'bx-bot'], 'issues' => ['Found by the checks', 'bx-error-circle'], 'search' => ['Google search', 'bxl-google'], 'visitors' => ['Visitors', 'bx-user'], 'behaviour' => ['Searches → behaviour', 'bx-transfer'], 'ubersuggest' => ['Ubersuggest', 'bx-bulb'], 'pages' => ['Pages', 'bx-spreadsheet']] as $k => [$label, $icon])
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
                            <div class="axc-card-head"><h5 class="axc-card-title">What to do, best first</h5><a class="small" href="{{ route('seo.plans') }}?siteId={{ $site['id'] }}">Action plan →</a></div>
                            <ol class="seo-actions-list" id="ssActions"></ol>
                        </div></div>
                    </div>
                </div>
                <div class="card" id="ssHealthCard" hidden><div class="card-body">
                    <div class="axc-card-head"><h5 class="axc-card-title"><i class="bx bx-shield-quarter text-primary me-1"></i>Technical health</h5><span class="axc-card-sub" id="ssHealthSum"></span></div>
                    <div class="seo-health" id="ssHealth"></div>
                </div></div>
            </div>

            {{-- what the checks found; the action plan is where it is worked on --}}
            <div class="tab-pane fade" id="ss-issues" role="tabpanel">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <div class="btn-group btn-group-sm" role="group" aria-label="Which problems">
                        @foreach (['open' => 'Open', 'fixed' => 'Fixed', 'dismissed' => 'Dismissed'] as $k => $label)
                            <button type="button" class="btn btn-light{{ $k === 'open' ? ' active' : '' }}" data-view="{{ $k }}" aria-pressed="{{ $k === 'open' ? 'true' : 'false' }}">{{ $label }} <span data-views="{{ $k }}"></span></button>
                        @endforeach
                    </div>
                    <span class="small text-secondary">All of it goes into the action plan by itself. Work through it there.</span>
                    <a class="btn btn-sm btn-primary ms-auto" href="{{ route('seo.plans') }}?siteId={{ $site['id'] }}"><i class="bx bx-task me-1" aria-hidden="true"></i>Open the action plan</a>
                </div>
                <div id="ssIssues"></div>
                <div class="text-center"><button type="button" class="btn btn-sm btn-light" id="ssIssuesMore" hidden></button></div>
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
                    <div class="seo-research-strip mb-3" id="ssResearch"></div>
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
        start: @json(route('seo.research.start')), researchPage: @json(route('seo.research')), plans: @json(route('seo.plans')),
    };
    const { esc, num, pct, path } = Seo;
    let D = null, REP = null, issueView = 'open', poll = null;
    const tables = {};
    const inPlan = (x) => R.plans + '?business=' + encodeURIComponent(SITE.businessKey) + '&batch=' + x.batchId + '&item=' + x.itemId;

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
        } else {
            $('#ssSummary').html(esc(last.summary || '').replace(/\n/g, '<br>'));
            $('#ssAiSource').text(last.aiSource ? 'AI: ' + last.aiSource : 'From the rules (no AI key)');
        }
        const imp = { high: 'bg-primary', medium: 'bg-info text-white', low: 'bg-light text-dark' };
        $('#ssActions').html(D.todo.length ? D.todo.map((a) => '<li><strong class="text-dark">' + esc(a.title) + '</strong><div class="small text-dark">' + esc(a.why) + '</div>' +
            '<div class="d-flex flex-wrap gap-1 align-items-center mt-1"><span class="badge ' + (imp[a.impact] || 'bg-light text-dark') + '">' + esc(a.impact) + ' impact</span><span class="badge bg-light text-dark">' + esc(a.effort) + ' effort</span>' +
            ' <a class="small ms-1" href="' + esc(inPlan(a)) + '">Do it<span class="visually-hidden">: ' + esc(a.title) + '</span> →</a></div></li>').join('')
            : '<li class="text-secondary">Nothing to do right now.' + (last ? '' : ' What a check finds comes here.') + '</li>');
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
        health(st.health, last);
        searchTables(g); visitorTables(a); behaviour(); pages(); ub();
    }

    // the deeper checks, each pass / to look at / failing / not known: an icon and a word, never colour alone
    function health(h, last) {
        const rows = h ? Object.values(h) : [];
        if (!rows.length) { $('#ssHealthCard').prop('hidden', true); return; }
        const speedStep = ((last && last.steps) || []).find((s) => s.key === 'speed');
        if (!h.speed) {
            rows.push({ key: 'speed', label: 'Speed on phones (Core Web Vitals)', state: 'unknown',
                note: speedStep && speedStep.state === 'failed' ? (speedStep.note || 'PageSpeed Insights did not answer') : 'Not tested: add a free PageSpeed Insights key in Settings', link: speedStep && speedStep.state === 'failed' ? null : @json(route('seo.settings')) });
        }
        const S = { fail: ['bx-x-circle', 'Failing'], warn: ['bx-error', 'To look at'], pass: ['bx-check-circle', 'Fine'], unknown: ['bx-help-circle', 'Not known'] };
        const order = { fail: 0, warn: 1, unknown: 2, pass: 3 };
        rows.sort((x, y) => (order[x.state] ?? 4) - (order[y.state] ?? 4));
        const c = { fail: 0, warn: 0, pass: 0, unknown: 0 };
        rows.forEach((r) => { c[r.state] = (c[r.state] || 0) + 1; });
        $('#ssHealthSum').text([c.fail ? c.fail + ' failing' : '', c.warn ? c.warn + ' to look at' : '', c.pass + ' fine'].filter(Boolean).join(' · '));
        $('#ssHealth').html(rows.map((r) => {
            const s = S[r.state] || S.unknown;
            return '<div class="seo-health-item is-' + esc(r.state) + '"><i class="bx ' + s[0] + '" aria-hidden="true"></i><div><div class="seo-health-label">' + esc(r.label) +
                ' <span class="seo-health-state">' + s[1] + '</span></div><div class="seo-health-note">' + esc(r.note || '') +
                (r.link ? ' <a href="' + esc(r.link) + '">Settings →</a>' : '') + '</div></div></div>';
        }).join(''));
        $('#ssHealthCard').prop('hidden', false);
    }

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
        const anySpeed = rows.some((p) => p.speed !== null && p.speed !== undefined);
        const sv = { good: 'bg-success', needs_work: 'bg-warning text-dark', poor: 'bg-danger' };
        $('#ssPages').html('<thead><tr><th>Page</th><th>Status</th><th>Title</th><th class="text-end">Words</th><th class="text-end">Load</th>' + (anySpeed ? '<th class="text-end">Phone speed</th>' : '') + '<th>Structured data</th><th>Problems</th></tr></thead><tbody>' +
            rows.map((p) => '<tr><td><a class="seo-url" style="max-width:240px" href="' + esc(p.url) + '" target="_blank" rel="noopener" title="' + esc(p.url) + '">' + esc(path(p.url)) + '</a></td>' +
                '<td>' + (p.status && p.status < 400 ? '<span class="badge bg-light text-dark">' + p.status + '</span>' : '<span class="badge bg-danger">' + (p.status || 'no answer') + '</span>') + (p.noindex ? ' <span class="badge bg-warning text-dark">noindex</span>' : '') + '</td>' +
                '<td class="small text-dark"><span class="seo-url" style="max-width:280px" title="' + esc(p.title || '') + '">' + esc(p.title || '—') + '</span></td>' +
                '<td class="text-end">' + num(p.words) + '</td><td class="text-end">' + (p.loadMs ? (p.loadMs / 1000).toFixed(1) + ' s' : '—') + '</td>' +
                (anySpeed ? '<td class="text-end">' + (p.speed !== null && p.speed !== undefined ? '<span class="badge ' + (sv[p.speedVerdict] || 'bg-light text-dark') + '" title="PageSpeed score on a phone">' + num(p.speed) + '</span>' : '<span class="text-secondary">—</span>') + '</td>' : '') +
                '<td class="small">' + ((p.schema || []).length ? (p.schema || []).slice(0, 4).map((t) => '<span class="badge bg-light text-dark me-1">' + esc(t) + '</span>').join('') + (p.schema.length > 4 ? '<span class="text-secondary">+' + (p.schema.length - 4) + '</span>' : '') : '<span class="text-secondary">none</span>') +
                    (p.schemaErrors ? ' <span class="badge bg-danger" title="Structured data with errors">' + p.schemaErrors + ' error(s)</span>' : '') + '</td>' +
                '<td class="small">' + (p.codes && p.codes.length ? p.codes.map((c) => '<span class="badge bg-light text-dark me-1">' + esc(c.replace(/_/g, ' ')) + '</span>').join('') : '<span class="text-success"><i class="bx bx-check"></i> none</span>') + '</td></tr>').join('') + '</tbody>');
    }
    function ub() {
        const u = D.ubersuggest || {};
        const section = (title, rows, cols) => '<h6 class="text-dark mt-3">' + title + ' <span class="badge bg-light text-dark">' + rows.length + '</span></h6>' + (rows.length
            ? '<div class="table-responsive"><table class="table table-sm seo-table axc-table"><thead><tr>' + cols.map((c) => '<th' + (c[2] ? ' class="text-end"' : '') + '>' + c[0] + '</th>').join('') + '</tr></thead><tbody>' +
              rows.slice(0, 30).map((r) => '<tr>' + cols.map((c) => '<td' + (c[2] ? ' class="text-end"' : ' class="text-dark"') + '>' + c[1](r) + '</td>').join('') + '</tr>').join('') + '</tbody></table></div>'
            : '<p class="small text-secondary">Nothing yet: press the button above.</p>');
        const link = (r) => r.url ? '<a class="seo-url" href="' + esc(r.url) + '" target="_blank" rel="noopener" title="' + esc(r.url) + '">' + esc(r.url) + '</a>' : '';
        const total = (u.keywords || []).length + (u.competitors || []).length + (u.opportunities || []).length + (u.backlinks || []).length + (u.topPages || []).length;
        $('[data-count="ubersuggest"]').text(total || '');
        $('#ssUb').html(
            section('Competitors', u.competitors || [], [['Domain', (r) => esc(r.domain)], ['Traffic', (r) => num(r.traffic), 1], ['Authority', (r) => num(r.authority), 1]]) +
            section('Link-building opportunities', u.opportunities || [], [['Site', (r) => esc(r.domain)], ['Page', link], ['Authority', (r) => num(r.authority), 1]]) +
            section('Keywords it ranks for', u.ranking || [], [['Keyword', (r) => esc(r.keyword)], ['Position', (r) => num((r.extra || {}).position), 1], ['Searches / month', (r) => num(r.volume), 1], ['Page', link]]) +
            section('Keyword ideas', u.keywords || [], [['Keyword', (r) => esc(r.keyword)], ['Searches / month', (r) => num(r.volume), 1], ['Difficulty', (r) => num(r.difficulty), 1], ['CPC', (r) => r.cpc !== null ? '$' + num(r.cpc, 2) : '—', 1]]) +
            section('Keywords competitors rank for', u.competitorKeywords || [], [['Keyword', (r) => esc(r.keyword)], ['Competitor', (r) => esc(r.query || '')], ['Searches / month', (r) => num(r.volume), 1], ['Difficulty', (r) => num(r.difficulty), 1]]) +
            section('Backlinks', u.backlinks || [], [['From', (r) => esc(r.domain)], ['Page', link], ['Authority', (r) => num(r.authority), 1]]) +
            section('Your top pages', u.topPages || [], [['Page', link], ['Traffic', (r) => num(r.traffic), 1]]) +
            section('Competitors\' top pages', u.competitorPages || [], [['Page', link], ['Site', (r) => esc(r.query || '')], ['Traffic', (r) => num(r.traffic), 1]])
        );
        research();
    }

    // the automatic research: one button, the AI reads everything together
    function research() {
        const r = D.research;
        const report = r ? R.researchPage + '?siteId=' + SITE.id + '&report=' + r.id : R.researchPage + '?siteId=' + SITE.id;
        const busy = r && (r.status === 'collecting' || r.status === 'analyzing');
        let msg;
        if (!r) {
            msg = '<strong class="text-dark">No Ubersuggest research yet.</strong> <span class="text-secondary">One button: DS AXIS asks Ubersuggest about the site, its competitors with their best pages and keywords, backlinks, link-building chances and keyword ideas, then the AI reads it all together and writes a report (things to do in the action plan, keywords tracked).</span>';
        } else if (r.status === 'collecting') {
            const p = r.progress;
            msg = '<strong class="text-dark"><i class="bx bx-loader-alt bx-spin me-1"></i>Researching on Ubersuggest:</strong> <span class="text-dark">' + (p.done + p.failed) + ' of ' + p.total + ' look-ups in</span> <span class="text-secondary">(started ' + esc(r.startedAt) + ')</span>';
        } else if (r.status === 'analyzing') {
            msg = '<strong class="text-dark"><i class="bx bx-bot me-1"></i>The AI is reading the research…</strong>';
        } else if (r.status === 'done') {
            msg = '<strong class="text-dark">Research of ' + esc(r.analyzedAt || r.startedAt) + ':</strong> <span class="text-dark">' + esc((r.summary || '').length > 260 ? r.summary.slice(0, 260) + '…' : (r.summary || '')) + '</span>';
        } else {
            msg = '<strong class="text-danger"><i class="bx bx-error me-1"></i>The last research failed:</strong> <span class="text-dark">' + esc(r.error || '') + '</span>';
        }
        $('#ssResearch').html('<div class="flex-grow-1 small">' + msg + '</div><div class="d-flex gap-2 flex-wrap">' +
            '<button type="button" class="btn btn-sm btn-primary" id="ssResearchNow"' + (busy ? ' disabled' : '') + '><i class="bx bx-search-alt me-1"></i>Research now</button>' +
            '<a class="btn btn-sm btn-light" href="' + esc(report) + '">' + (r && r.status === 'done' ? 'Read the report' : 'Ubersuggest page') + ' →</a></div>');
        researchPoll();
    }
    let rsTimer = null;
    function researchPoll() {
        const r = D && D.research;
        if (r && (r.status === 'collecting' || r.status === 'analyzing') && !rsTimer) {
            rsTimer = setTimeout(() => { rsTimer = null; if (!document.hidden) { Seo.get(R.data, { id: SITE.id }, { quiet: true }).then((res) => { D.research = res.data.research; research(); researchPoll(); if (D.research && D.research.status === 'done') { load(); } }, () => {}); } else { researchPoll(); } }, 8000);
        }
    }
    $('#ssResearch').on('click', '#ssResearchNow', function () {
        const $b = $(this).prop('disabled', true);
        Seo.askUb(R.start, { siteId: SITE.id }).then((res) => { toastr.success(res.message); load(); }, () => $b.prop('disabled', false));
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

    // ---------- found by the checks: listed here, worked on in the action plan ----------
    let issuePage = 1, issueReq = 0;
    function loadIssues(more) {
        const mine = ++issueReq;
        issuePage = more ? issuePage + 1 : 1;
        return Seo.get(R.issues, { siteId: SITE.id, view: issueView, page: issuePage }, { quiet: true }).then((res) => {
            if (mine !== issueReq) { return; }
            const d = res.data, html = d.rows.map((i) => Seo.issueCard(i, { place: place })).join('');
            Object.keys(d.counts).forEach((k) => $('[data-views="' + k + '"]').text(d.counts[k] || ''));
            if (more) { $('#ssIssues').append(html); } else { $('#ssIssues').html(html || '<div class="seo-empty"><i class="bx bx-check-circle"></i><p>Nothing here.</p></div>'); }
            const left = d.page < d.pages ? d.total - d.page * 50 : 0;
            $('#ssIssuesMore').prop('hidden', !left).prop('disabled', false).text('Show more (' + num(left) + ' left)');
        }, () => { $('#ssIssuesMore').prop('disabled', false); });
    }
    /* Where a problem is in the action plan, or the button that puts it there. */
    function place(i) {
        const p = i.plan, open = i.status === 'open' || i.status === 'manual';
        const link = (t) => '<a class="btn btn-sm btn-light" href="' + esc(inPlan(p)) + '"><i class="bx bx-task me-1" aria-hidden="true"></i>' + esc(t) + '</a>';
        if (!open) { return p && p.status !== 'todo' ? link((p.status === 'skipped' ? 'Skipped in ' : 'Done in ') + p.batch) : ''; }
        if (i.soon) { return '<span class="small text-secondary">New: it goes into the action plan by itself in a minute.</span>'; }
        if (p && p.open && p.status === 'todo') { return link('To do in ' + p.batch); }
        if (p && p.status === 'done') { return link('Marked done in ' + p.batch + ', but it is still there'); }
        return (p ? link((p.status === 'skipped' ? 'Skipped in ' : 'Not done in ') + p.batch) : '<span class="small text-secondary">Left out of the plan.</span>') +
            '<button type="button" class="btn btn-sm btn-light seo-reopen"><i class="bx bx-list-plus me-1" aria-hidden="true"></i>Add to the action plan</button>';
    }
    $('#ss-issues [data-view]').on('click', function () {
        $('#ss-issues [data-view]').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        issueView = $(this).data('view');
        loadIssues();
    });
    $('#ssIssuesMore').on('click', function () { $(this).prop('disabled', true); loadIssues(true); });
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
