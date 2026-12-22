@extends('layouts.master')

@section('title') SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true, 'flow' => true])
<style>
    .seo-auto-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 10px; }
    .seo-auto-job { display: flex; gap: 10px; align-items: flex-start; border: 1px solid #e9ebf0; border-radius: 8px; padding: 10px 12px; background: #fff; }
    .seo-auto-job > i { font-size: 20px; color: #556ee6; margin-top: 2px; flex: none; }
    .seo-auto-job.is-needs { border-color: #f1b44c; background: #fffaf0; }
    .seo-auto-job.is-needs > i { color: #b7791f; }
    .seo-auto-job.is-off > i { color: #74788d; }
    .seo-auto-main { flex: 1; min-width: 0; }
    .seo-auto-main .badge { font-size: 11px; vertical-align: 1px; }
    .seo-auto-when { font-size: 12px; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') SEO Manager @endslot
        @slot('title') Dashboard @endslot
    @endcomponent

    <div class="seo-page axc" id="seoDash">
        @include('seo::_nav', ['active' => 'seo.dashboard'])

        @if (empty($sites))
            <div class="card"><div class="card-body">
                <div class="seo-empty">
                    <img src="{{ asset('images/ventures/seo-manager.svg') }}" alt="" width="56" height="56">
                    <p class="mt-3 mb-1">No websites yet.</p>
                    <small class="text-secondary d-block mb-3">Add a website of one of our businesses (anee.io, TouristGuide.ph…). A business can have several.</small>
                    <div class="seo-empty-acts">
                        <a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary"><i class="bx bx-plus"></i>Add a website</a>
                        <a href="{{ route('seo.settings') }}" class="btn btn-light"><i class="bx bx-cog"></i>Settings</a>
                    </div>
                </div>
            </div></div>
        @else
            {{-- the numbers --}}
            <div class="axc-kpis" id="seoKpis" aria-live="polite"></div>

            {{-- the autopilot: every job that runs by itself, when, and what stops it --}}
            @if (!empty($autopilot['jobs']))
                <div class="card" id="seoAutopilot">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
                            <div>
                                <h4 class="card-title mb-1 text-dark"><i class="bx bx-rocket me-1 text-primary" aria-hidden="true"></i>What DS AXIS does by itself</h4>
                                <p class="text-secondary small mb-0">These run on their own, day and night, so the websites get better week after week. What each one finds or changes is in the <a href="{{ route('seo.plans') }}">Action plan</a>, with Undo.</p>
                            </div>
                            @if ($autopilot['needs'])
                                <span class="badge bg-warning text-dark fs-6"><i class="bx bx-error me-1" aria-hidden="true"></i>{{ $autopilot['needs'] }} {{ $autopilot['needs'] === 1 ? 'needs' : 'need' }} you</span>
                            @else
                                <span class="badge bg-success fs-6"><i class="bx bx-check me-1" aria-hidden="true"></i>All running</span>
                            @endif
                        </div>
                        <ul class="seo-auto-list list-unstyled mb-0">
                            @foreach ($autopilot['jobs'] as $j)
                                <li class="seo-auto-job is-{{ $j['state'] }}">
                                    <i class="bx {{ $j['icon'] }}" aria-hidden="true"></i>
                                    <div class="seo-auto-main">
                                        <strong class="text-dark">{{ $j['name'] }}</strong>
                                        @if ($j['state'] === 'on')
                                            <span class="badge bg-success">On</span>
                                        @elseif ($j['state'] === 'needs')
                                            <span class="badge bg-warning text-dark">Needs you</span>
                                        @else
                                            <span class="badge bg-light text-dark">Off</span>
                                        @endif
                                        <small class="text-secondary d-block">{{ $j['what'] }}</small>
                                        @if ($j['last'] || $j['next'])
                                            <div class="seo-auto-when text-dark">
                                                @if ($j['last'])<span>Last: {{ $j['last'] }}</span>@endif
                                                @if ($j['last'] && $j['next']) · @endif
                                                @if ($j['next'])<span>Next: {{ $j['next'] }}</span>@endif
                                            </div>
                                        @endif
                                        @if ($j['note'])
                                            <small class="d-block {{ $j['state'] === 'needs' ? 'text-danger' : 'text-secondary' }}">{{ $j['note'] }}</small>
                                        @endif
                                        @if ($j['fix'])
                                            <a href="{{ $j['fix']['url'] }}" class="btn btn-sm btn-light mt-1">{{ $j['fix']['label'] }}</a>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            {{-- the pipeline: where the data comes from, what the AI makes of it, what gets fixed --}}
            <div class="card seo-flow-card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                        <div>
                            <h4 class="card-title mb-1 text-dark">How SEO Manager works for you</h4>
                            <p class="text-secondary small mb-0">The data comes in on the left of each check, the AI reads it, and what it finds goes into the action plan by itself.
                                The numbers are live.</p>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <label for="seoFlowSite" class="visually-hidden">Site</label>
                            <select class="form-select form-select-sm" id="seoFlowSite" style="min-width: 180px;">
                                <option value="">All sites</option>
                                @foreach ($sites as $s)
                                    <option value="{{ $s['id'] }}">{{ $s['name'] }}</option>
                                @endforeach
                            </select>
                            <small class="text-secondary" id="seoFlowUpdated"></small>
                        </div>
                    </div>
                    <div id="seoFlow"></div>
                </div>
            </div>

            <div class="row">
                <div class="col-xl-5">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                                <h4 class="card-title text-dark mb-0"><i class="bx bx-task me-1 text-primary" aria-hidden="true"></i>What to do first</h4>
                                <a href="{{ route('seo.plans') }}" class="btn btn-sm btn-light"><i class="bx bx-task me-1" aria-hidden="true"></i>Action plan</a>
                            </div>
                            <p class="text-secondary small">From the action plan: the biggest impact first, then the least work.</p>
                            <div id="seoActions"></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-7">
                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex align-items-center justify-content-between mb-3">
                                <h4 class="card-title text-dark mb-0">Websites</h4>
                                <a href="{{ route('seo.sites') }}" class="btn btn-sm btn-light"><i class="bx bx-globe me-1"></i>All sites</a>
                            </div>
                            <div class="seo-sites" id="seoSiteCards"></div>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@include('seo::_js', ['charts' => true, 'flow' => true])
@if (!empty($sites))
<script>
(function () {
    'use strict';
    const R = {
        pipeline: @json(route('seo.pipeline')),
        analyze: @json(route('seo.sites.analyze')),
        site: @json(route('seo.site')),
        plans: @json(route('seo.plans')),
        settings: @json(route('seo.settings')),
        research: @json(route('seo.research')),
        keywords: @json(route('seo.keywords')),
    };
    const state = { pipeline: @json($pipeline), sites: @json($sites), actions: @json($actions), runs: [], siteId: '' };
    const { esc, num } = Seo;

    // ---------- tiles ----------
    function tiles() {
        const p = state.pipeline;
        const t = [
            ['Websites', num(p.sites), (p.gsc.connected) + ' on Search Console · ' + p.ga.connected + ' on GA4'],
            ['Things to do', num(p.planTodo), num(p.open) + ' open problems, ' + num(p.openAuto) + ' DS AXIS can change'],
            ['Not on the website', num(p.planNotSeen), 'marked done, but not seen there'],
            ['Changed on the pages', num(p.applied), num(p.done) + ' done by hand · ' + num(p.gone) + ' gone'],
            ['Checks (30 days)', num(p.runs), p.running ? p.running + ' running now' : (p.ai.ready ? 'AI: ' + esc(p.ai.model) : 'AI not set up')],
        ];
        $('#seoKpis').html(t.map((x) => '<div class="axc-tile"><div class="axc-tile-label">' + x[0] + '</div><div class="axc-tile-value">' + x[1] + '</div><div class="axc-tile-note">' + x[2] + '</div></div>').join(''));
    }

    // ---------- the pipeline ----------
    const COL = { src: '#257de0', ai: '#6a4ce2', iss: '#f2a600', fix: '#00b894', hand: '#556ee6' };
    const say = (d) => d.text || '';
    const kinds = {
        ga: { label: 'Google Analytics 4', icon: 'bx bx-line-chart', color: COL.src, title: () => 'Google Analytics 4', summary: say },
        gsc: { label: 'Search Console', icon: 'bx bxl-google', color: COL.src, title: () => 'Google Search Console', summary: say },
        keywords: { label: 'Tracked keywords', icon: 'bx bx-key', color: COL.src, title: () => 'Tracked keywords', summary: say },
        ubersuggest: { label: 'Ubersuggest', icon: 'bx bx-bulb', color: COL.src, title: () => 'Ubersuggest', summary: say },
        crawl: { label: 'Read the pages', icon: 'bx bx-spreadsheet', color: COL.src, title: () => 'Read the pages', summary: say },
        ai: { label: 'AI analysis', icon: 'bx bx-bot', color: COL.ai, title: () => 'AI analysis (Claude)', summary: say },
        issues: { label: 'Action plan', icon: 'bx bx-task', color: COL.iss, title: () => 'Into the action plan', summary: say,
            branches: [{ key: 'auto', label: 'DS AXIS can change it' }, { key: 'manual', label: 'Done by hand' }] },
        applied: { label: 'Approved & changed', icon: 'bx bx-check-shield', color: COL.fix, title: () => 'You approve → the page changes', summary: say },
        todo: { label: 'To do by hand', icon: 'bx bx-list-check', color: COL.hand, title: () => 'You do it on the website', summary: say },
        done: { label: 'Done', icon: 'bx bx-check-double', color: COL.fix, title: () => 'Marked done, looked at again', summary: say },
    };
    const flow = { version: 1, steps: [
        { id: 'ga', kind: 'ga', data: { text: 'Visits, how long people stay, which pages they land on.' } },
        { id: 'gsc', kind: 'gsc', data: { text: 'Searches, clicks, click rate and position on Google.' } },
        { id: 'kw', kind: 'keywords', data: { text: 'The keywords you track, with their position each day.' } },
        { id: 'ub', kind: 'ubersuggest', data: { text: 'Keyword ideas, competitors, link-building chances.' } },
        { id: 'crawl', kind: 'crawl', data: { text: 'Titles, descriptions, headings, broken links, speed.' } },
        { id: 'ai', kind: 'ai', data: { text: 'Finds the problems, links searches to what visitors do, writes the fixes.' } },
        { id: 'issues', kind: 'issues', data: { text: 'One list per company, the biggest impact first, each with why and how.' }, branches: [
            { key: 'auto', label: 'DS AXIS can change it', steps: [{ id: 'applied', kind: 'applied', data: { text: 'anee.io and TouristGuide.ph titles and descriptions. Every change can be undone.' } }] },
            { key: 'manual', label: 'Done by hand', steps: [
                { id: 'todo', kind: 'todo', data: { text: 'Each has the exact change to copy.' } },
                { id: 'done', kind: 'done', data: { text: 'DS AXIS looks at the website again and again.' } },
            ] },
        ] },
    ] };

    let builder = null;
    function stats() {
        const p = state.pipeline;
        return { nodes: {
            ga: { text: p.ga.connected + ' of ' + p.sites + ' connected' },
            gsc: { text: p.gsc.connected + ' of ' + p.sites + ' connected' },
            kw: { text: num(p.keywords) + ' tracked · ' + num(p.keywordsRanked) + ' on Google' },
            ub: { text: num(p.ubersuggest) + ' rows' + (p.ubJobsWaiting ? ' · ' + p.ubJobsWaiting + ' waiting' : '') + (p.ubConnected ? ' · connected' : ' · not connected') },
            crawl: { text: num(p.pages) + ' pages read' },
            ai: { text: num(p.runs) + ' checks in 30 days' + (p.running ? ' · ' + p.running + ' running' : '') + (p.ai.ready ? '' : ' · no AI key') },
            issues: { text: num(p.planTodo) + ' to do · ' + num(p.open) + ' open problems', branches: { auto: p.openAuto, manual: p.openManual } },
            applied: { text: num(p.applied) + ' changed' },
            todo: { text: num(p.openManual) + ' open problems' },
            done: { text: num(p.done) + ' done · ' + num(p.gone) + ' gone' + (p.planNotSeen ? ' · ' + num(p.planNotSeen) + ' not seen' : '') },
        } };
    }
    function drawFlow() {
        if (!window.AiFlowBuilder) { $('#seoFlow').html('<p class="text-secondary small mb-0">The picture could not load.</p>'); return; }
        const live = state.pipeline.running > 0;
        if (!builder) {
            builder = AiFlowBuilder.create(document.getElementById('seoFlow'), {
                kinds, flow, stats: stats(), readOnly: true, live, height: '640px',
                statsLive: /^\s*[\d,]+\s+(running|waiting)\b/i,
            });
        } else {
            builder.setStats(stats());
            builder.setLive(live);
        }
        $('#seoFlowUpdated').text('Updated ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }));
    }

    // ---------- what to do ----------
    function actions() {
        const list = state.actions || [];
        if (!list.length) {
            $('#seoActions').html('<div class="seo-empty"><i class="bx bx-check-circle"></i><p>Nothing to do right now.</p><small class="text-secondary">Press Analyze on a website, or Analyze everything in the action plan. ' +
                (state.pipeline.ai.ready ? '' : 'Add a Claude key in <a href="' + R.settings + '">Settings</a> for the AI to read it all.') + '</small></div>');
            return;
        }
        const imp = { high: 'bg-primary', medium: 'bg-info text-white', low: 'bg-light text-dark' };
        $('#seoActions').html('<ol class="seo-actions-list">' + list.map((a) => '<li><div class="d-flex flex-wrap gap-2 align-items-center mb-1">' +
            '<strong class="text-dark">' + esc(a.title) + '</strong></div>' +
            '<div class="small text-dark">' + esc(a.why) + '</div>' +
            '<div class="d-flex flex-wrap gap-2 mt-1 align-items-center">' +
            '<span class="badge ' + (imp[a.impact] || 'bg-light text-dark') + '">' + esc(a.impact) + ' impact</span>' +
            '<span class="badge bg-light text-dark">' + esc(a.effort) + ' effort</span>' +
            '<a class="small" href="' + R.site + '?id=' + a.siteId + '">' + esc(a.site) + '</a>' +
            '<a class="small" href="' + esc(R.plans + '?business=' + encodeURIComponent(a.business) + '&batch=' + a.batchId + '&item=' + a.itemId) + '">Do it<span class="visually-hidden">: ' + esc(a.title) + '</span> →</a>' +
            '</div></li>').join('') + '</ol>');
    }

    // ---------- site cards ----------
    function cards() {
        const running = {};
        (state.runs || []).forEach((r) => { running[r.siteId] = r; });
        $('#seoSiteCards').html(state.sites.map((s) => {
            const r = running[s.id];
            return '<div class="seo-site-card" style="--biz:' + esc(s.color) + '">' +
                '<div class="d-flex align-items-start gap-3">' + Seo.scoreRing(s.score) +
                '<div class="min-w-0"><h5><a class="text-dark" href="' + R.site + '?id=' + s.id + '">' + esc(s.name) + '</a></h5>' +
                '<div class="seo-site-host">' + esc(s.business) + ' · ' + esc(s.host) + '</div></div></div>' +
                '<div class="d-flex flex-wrap gap-1">' + Seo.connBadge(s.gscStatus, 'Search Console', s.gscError) + Seo.connBadge(s.gaStatus, 'GA4', s.gaError) + '</div>' +
                '<div class="small text-secondary">' + (r ? '<i class="bx bx-loader-alt bx-spin me-1"></i>Check ' + esc(r.status === 'queued' ? 'waiting to start' : 'running') : (s.lastAnalyzedAt ? 'Last check ' + esc(s.lastAnalyzedAt) : 'Not checked yet')) + '</div>' +
                '<div class="seo-site-foot"><a class="btn btn-sm btn-light" href="' + R.site + '?id=' + s.id + '"><i class="bx bx-show me-1"></i>Open</a>' +
                '<button type="button" class="btn btn-sm btn-primary seo-analyze" data-id="' + s.id + '"' + (r ? ' disabled' : '') + '><i class="bx bx-play me-1"></i>Analyze</button></div>' +
                '</div>';
        }).join(''));
    }

    $('#seoSiteCards').on('click', '.seo-analyze', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.analyze, { id: $b.data('id') }).then((res) => { toastr.success(res.message); refresh(); }, () => $b.prop('disabled', false));
    });

    function refresh() {
        return Seo.get(R.pipeline, state.siteId ? { siteId: state.siteId } : {}, { quiet: true }).then((res) => {
            state.pipeline = res.data.pipeline;
            state.sites = res.data.sites;
            state.runs = res.data.runs;
            const was = JSON.stringify(state.actions);
            state.actions = res.data.actions;
            tiles(); drawFlow(); cards();
            if (JSON.stringify(state.actions) !== was) { actions(); }
        }, () => {});
    }
    $('#seoFlowSite').on('change', function () { state.siteId = this.value; refresh(); });

    tiles(); drawFlow(); actions(); cards();
    refresh();
    setInterval(() => { if (!document.hidden) { refresh(); } }, 20000);
})();
</script>
@endif
@endsection
