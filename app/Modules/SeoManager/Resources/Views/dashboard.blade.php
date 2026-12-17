@extends('layouts.master')

@section('title') SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true, 'flow' => true])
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

            {{-- the pipeline: where the data comes from, what the AI makes of it, what gets fixed --}}
            <div class="card seo-flow-card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                        <div>
                            <h4 class="card-title mb-1 text-dark">How SEO Manager works for you</h4>
                            <p class="text-secondary small mb-0">The data comes in on the left of each check, the AI reads it, the problems it finds wait for your Approve.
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
                            <h4 class="card-title text-dark mb-1"><i class="bx bx-bot me-1 text-warning"></i>What to do first</h4>
                            <p class="text-secondary small">From the AI's last check of each site, best first.</p>
                            <ol class="seo-actions-list" id="seoActions"></ol>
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
        issues: @json(route('seo.issues')),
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
            ['Open problems', num(p.open), num(p.openAuto) + ' DS AXIS can change itself'],
            ['To do by hand', num(p.todo), 'approved, waiting for you'],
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
        ubersuggest: { label: 'Ubersuggest', icon: 'bx bx-bulb', color: COL.src, title: () => 'Ubersuggest (SEO Helper)', summary: say },
        crawl: { label: 'Read the pages', icon: 'bx bx-spreadsheet', color: COL.src, title: () => 'Read the pages', summary: say },
        ai: { label: 'AI analysis', icon: 'bx bx-bot', color: COL.ai, title: () => 'AI analysis (Claude)', summary: say },
        issues: { label: 'Problems found', icon: 'bx bx-error-circle', color: COL.iss, title: () => 'Problems found', summary: say,
            branches: [{ key: 'auto', label: 'DS AXIS can change it' }, { key: 'manual', label: 'Done by hand' }] },
        applied: { label: 'Approved & changed', icon: 'bx bx-check-shield', color: COL.fix, title: () => 'You approve → the page changes', summary: say },
        todo: { label: 'To do by hand', icon: 'bx bx-list-check', color: COL.hand, title: () => 'You approve → a to-do with the exact change', summary: say },
        done: { label: 'Done', icon: 'bx bx-check-double', color: COL.fix, title: () => 'Marked done, checked again', summary: say },
    };
    const flow = { version: 1, steps: [
        { id: 'ga', kind: 'ga', data: { text: 'Visits, how long people stay, which pages they land on.' } },
        { id: 'gsc', kind: 'gsc', data: { text: 'Searches, clicks, click rate and position on Google.' } },
        { id: 'kw', kind: 'keywords', data: { text: 'The keywords you track, with their position each day.' } },
        { id: 'ub', kind: 'ubersuggest', data: { text: 'Keyword ideas, competitors, link-building chances.' } },
        { id: 'crawl', kind: 'crawl', data: { text: 'Titles, descriptions, headings, broken links, speed.' } },
        { id: 'ai', kind: 'ai', data: { text: 'Finds the problems, links searches to what visitors do, ranks what to do.' } },
        { id: 'issues', kind: 'issues', data: { text: 'Each with the evidence and a fix written for you.' }, branches: [
            { key: 'auto', label: 'DS AXIS can change it', steps: [{ id: 'applied', kind: 'applied', data: { text: 'anee.io and TouristGuide.ph titles and descriptions. Every change can be undone.' } }] },
            { key: 'manual', label: 'Done by hand', steps: [
                { id: 'todo', kind: 'todo', data: { text: 'Copy the change, do it on the site.' } },
                { id: 'done', kind: 'done', data: { text: 'The next check makes sure.' } },
            ] },
        ] },
    ] };

    let builder = null;
    function stats() {
        const p = state.pipeline;
        const ext = p.extension || {};
        return { nodes: {
            ga: { text: p.ga.connected + ' of ' + p.sites + ' connected' },
            gsc: { text: p.gsc.connected + ' of ' + p.sites + ' connected' },
            kw: { text: num(p.keywords) + ' tracked · ' + num(p.keywordsRanked) + ' on Google' },
            ub: { text: num(p.ubersuggest) + ' rows' + (p.ubJobsWaiting ? ' · ' + p.ubJobsWaiting + ' waiting' : '') + (ext.paired ? (ext.online ? ' · helper on' : ' · helper off') : ' · helper not set up') },
            crawl: { text: num(p.pages) + ' pages read' },
            ai: { text: num(p.runs) + ' checks in 30 days' + (p.running ? ' · ' + p.running + ' running' : '') + (p.ai.ready ? '' : ' · no AI key') },
            issues: { text: num(p.open) + ' open', branches: { auto: p.openAuto, manual: p.openManual } },
            applied: { text: num(p.applied) + ' changed' },
            todo: { text: num(p.todo) + ' to do' },
            done: { text: num(p.done) + ' done · ' + num(p.gone) + ' gone' },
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
            $('#seoActions').replaceWith('<div class="seo-empty" id="seoActions"><i class="bx bx-bot"></i><p>No findings yet.</p><small class="text-secondary">Press Analyze on a website. ' +
                (state.pipeline.ai.ready ? '' : 'Add a Claude key in <a href="' + R.settings + '">Settings</a> for the AI\'s list.') + '</small></div>');
            return;
        }
        const imp = { high: 'bg-danger', medium: 'bg-warning text-dark', low: 'bg-light text-dark' };
        $('#seoActions').html(list.map((a) => '<li><div class="d-flex flex-wrap gap-2 align-items-center mb-1">' +
            '<strong class="text-dark">' + esc(a.title) + '</strong></div>' +
            '<div class="small text-dark">' + esc(a.why) + '</div>' +
            '<div class="d-flex flex-wrap gap-2 mt-1 align-items-center">' +
            '<span class="badge ' + (imp[a.impact] || 'bg-light text-dark') + '">' + esc(a.impact) + ' impact</span>' +
            '<span class="badge bg-light text-dark">' + esc(a.effort) + ' effort</span>' +
            '<a class="small" href="' + R.site + '?id=' + a.siteId + '">' + esc(a.site) + '</a>' +
            (a.openIssueIds && a.openIssueIds.length ? '<a class="small" href="' + R.issues + '?siteId=' + a.siteId + '">' + a.openIssueIds.length + ' problem(s) to approve →</a>' : '') +
            '</div></li>').join(''));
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
            tiles(); drawFlow(); cards();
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
