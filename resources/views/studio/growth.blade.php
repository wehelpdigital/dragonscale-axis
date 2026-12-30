@extends('layouts.master')

@section('title') Page growth · Studio @endsection

@section('css')
@include('studio._styles')
<style>
    #studio .pg-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(26rem, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
    #studio .pg-card { margin: 0; height: 100%; }
    #studio .pg-head { display: flex; gap: .75rem; align-items: center; margin-bottom: .6rem; }
    #studio .pg-ava { position: relative; width: 2.9rem; height: 2.9rem; border-radius: 50%; background: var(--bs-tertiary-bg); flex: none; display: grid; place-items: center; color: var(--bs-secondary-color); font-size: 1.3rem; }
    #studio .pg-ava img { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; }
    #studio .pg-ava .sa-pl { position: absolute; right: -.25rem; bottom: -.25rem; width: 1.3rem; height: 1.3rem; font-size: .78rem; border-radius: .4rem; border: 2px solid var(--bs-body-bg); }
    #studio .pg-head .who { min-width: 0; flex: 1 1 auto; }
    #studio .pg-head .who b { display: block; font-size: .95rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #studio .pg-head .who small { display: block; font-size: .75rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #studio .pg-big { text-align: right; flex: none; }
    #studio .pg-big b { display: block; font-size: 1.45rem; line-height: 1.1; }
    #studio .pg-big small { font-size: .72rem; }
    #studio .pg-delta { display: inline-block; font-weight: 700; font-size: .78rem; padding: .05rem .45rem; border-radius: 999px; background: var(--bs-tertiary-bg); color: var(--bs-body-color); }
    #studio .pg-delta.up { background: rgba(52, 195, 143, .16); color: #1f8a63; }
    #studio .pg-delta.down { background: rgba(244, 106, 106, .16); color: #c03a3a; }
    #studio .pg-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .5rem; margin: .4rem 0 .2rem; }
    #studio .pg-stat { border: 1px solid var(--bs-border-color); border-radius: .6rem; padding: .35rem .55rem; min-width: 0; }
    #studio .pg-stat small { display: block; font-size: .68rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #studio .pg-stat b { display: block; font-size: .95rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #studio .pg-mini { min-height: 190px; }
    #studio .pg-note { font-size: .76rem; display: flex; gap: .35rem; align-items: flex-start; margin-top: .3rem; }
    #studio .pg-table td, #studio .pg-table th { font-size: .8rem; white-space: nowrap; }
    #studio .pg-up { color: #1f8a63; }
    #studio .pg-down { color: #c03a3a; }
    #studio .pg-filters { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: .7rem .8rem; margin-bottom: .9rem; background: var(--bs-body-bg); }
    #studio .pg-frow { display: flex; flex-wrap: wrap; gap: .5rem .9rem; align-items: center; }
    #studio .pg-frow + .pg-frow { margin-top: .55rem; padding-top: .55rem; border-top: 1px dashed var(--bs-border-color); }
    #studio .pg-flabel { font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .06em; }
    #studio .pg-dates { display: none; gap: .35rem; align-items: center; }
    #studio .pg-dates.is-on { display: inline-flex; }
    #studio .pg-dates input { width: 9.2rem; }
    #studio .pg-multi .dropdown-menu { max-height: 20rem; overflow: auto; min-width: 15rem; padding: .35rem; }
    #studio .pg-multi .dropdown-menu label { display: flex; gap: .5rem; align-items: center; padding: .3rem .45rem; border-radius: .4rem; margin: 0; cursor: pointer; font-size: .85rem; }
    #studio .pg-multi .dropdown-menu label:hover { background: var(--bs-tertiary-bg); }
    #studio .pg-multi .dropdown-menu .pg-sub { font-size: .72rem; }
    #studio .st-chip .bx { vertical-align: -2px; }
    #studio .pg-range-text { font-size: .8rem; }
    @media (max-width: 575.98px) { #studio .pg-cards { grid-template-columns: 1fr; } #studio .pg-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
@endsection

@php
    $pageData = [
        'routes' => $routes,
        'platforms' => $platforms,
        'networks' => $networks,
        'ranges' => $ranges,
        'maxDays' => $maxDays,
        'today' => $today,
        'brands' => $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->values(),
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Page growth @endslot
    @endcomponent

    <div id="studio" class="pg-page">
        @unless ($installed)
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>Page growth is not installed on this server yet (php artisan migrate).</div>
        @endunless

        <div class="pg-filters">
            <div class="pg-frow">
                <span class="pg-flabel text-secondary">Period</span>
                <div class="st-chips" id="pgRange">
                    @foreach ($ranges as $r)
                        <button type="button" class="st-chip{{ $r === 30 ? ' is-on' : '' }}" data-days="{{ $r }}">{{ $r === 365 ? 'A year' : $r . ' days' }}</button>
                    @endforeach
                    <button type="button" class="st-chip" data-days="custom"><i class="bx bx-calendar me-1"></i>From – to</button>
                </div>
                <div class="pg-dates" id="pgDates">
                    <input type="date" class="form-control form-control-sm" id="pgFrom" max="{{ $today }}" aria-label="From">
                    <span class="text-secondary">to</span>
                    <input type="date" class="form-control form-control-sm" id="pgTo" max="{{ $today }}" aria-label="To">
                    <button type="button" class="btn btn-sm btn-primary" id="pgDatesGo">Show</button>
                </div>
                <small class="text-secondary pg-range-text" id="pgRangeText"></small>
                <div class="ms-auto d-flex gap-2 align-items-center">
                    <small class="text-secondary" id="pgRead"></small>
                    <button type="button" class="btn btn-sm btn-light" id="pgRefresh"><i class="bx bx-refresh me-1"></i>Read now</button>
                </div>
            </div>
            <div class="pg-frow">
                <span class="pg-flabel text-secondary">Filter</span>
                <div class="dropdown pg-multi" id="pgBrands">
                    <button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="bx bx-buildings me-1"></i><span>All companies</span></button>
                    <div class="dropdown-menu"></div>
                </div>
                <div class="st-chips" id="pgNetworks" aria-label="Social media"></div>
                <div class="st-chips" id="pgKinds" aria-label="Kind of account">
                    <button type="button" class="st-chip" data-kind="page"><i class="bx bx-store-alt me-1"></i>Pages &amp; channels</button>
                    <button type="button" class="st-chip" data-kind="profile"><i class="bx bx-user me-1"></i>Personal profiles</button>
                </div>
                <div class="dropdown pg-multi" id="pgAccounts">
                    <button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="bx bx-id-card me-1"></i><span>All pages</span></button>
                    <div class="dropdown-menu"></div>
                </div>
                <button type="button" class="btn btn-sm btn-link text-secondary px-1" id="pgClear"><i class="bx bx-x me-1"></i>Clear filters</button>
            </div>
        </div>
        <p class="text-secondary small mb-3">Each page's numbers are read once a day after {{ \Carbon\Carbon::createFromFormat('H:i', $readAfter)->format('g A') }} and kept, so the history grows from the day this started. Followers and likes are as they were that day; views, reach and engagements are for the whole day before.
            @unless ($metaInsights) Facebook and Instagram give daily views, reach and engagements only with "Read views and reach" switched on for the Meta app in <a href="{{ route('studio-settings.index') }}">Settings</a>.@endunless</p>

        <div class="sa-kpis" id="pgKpis">
            @foreach (['Followers' => 'bx-group', 'Gained' => 'bx-trending-up', 'Views' => 'bx-show', 'Engagements' => 'bx-heart', 'Studio posts' => 'bx-send'] as $label => $icon)
                <div class="card sa-kpi mb-0"><div class="card-body"><span class="ic"><i class="bx {{ $icon }}"></i></span><div><small class="text-secondary">{{ $label }}</small><b class="text-dark">–</b><span class="sub text-secondary"></span></div></div></div>
            @endforeach
        </div>

        <div class="card">
            <div class="card-body">
                <div class="st-bar mb-1">
                    <h5 class="card-title text-dark mb-0">Followers over time</h5>
                    <div class="st-chips push" id="pgGroup" aria-label="One line per">
                        <button type="button" class="st-chip is-on" data-group="page">Per page</button>
                        <button type="button" class="st-chip" data-group="brand">Per company</button>
                        <button type="button" class="st-chip" data-group="network">Per social media</button>
                    </div>
                    <div class="st-chips" id="pgMode">
                        <button type="button" class="st-chip is-on" data-mode="followers">Followers</button>
                        <button type="button" class="st-chip" data-mode="gained">Gained since the start</button>
                    </div>
                </div>
                <p class="text-secondary small mb-2">One line per page, or the pages added up per company or per social media (a page counts with its last number read). "Gained since the start" puts small and big lines side by side. A gap is a day that could not be read.</p>
                <div id="pgChart" class="sa-chart"></div>
            </div>
        </div>

        <div class="pg-cards" id="pgCards">
            <div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">Loading…</p></div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="st-bar mb-2">
                    <h5 class="card-title text-dark mb-0">Day by day</h5>
                    <select class="form-select form-select-sm w-auto push" id="pgAccount" aria-label="Page"></select>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle pg-table mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Day</th>
                                <th class="text-end">Followers</th>
                                <th class="text-end">Change</th>
                                <th class="text-end" id="pgLikesHead">Page likes</th>
                                <th class="text-end">Posts</th>
                                <th class="text-end">Views</th>
                                <th class="text-end">Reach</th>
                                <th class="text-end">Engagements</th>
                                <th class="text-end">Studio posts</th>
                            </tr>
                        </thead>
                        <tbody id="pgRows"><tr><td colspan="9" class="text-center text-secondary py-4">Loading…</td></tr></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script>window.STUDIO_GROWTH = @json($pageData);</script>
@include('studio._scripts')
<script>
$(function () {
    const C = window.STUDIO_GROWTH;
    Studio.routes = C.routes;
    const esc = Studio.esc;
    // the filters, also kept in the address so a view can be bookmarked or shared
    const q = new URLSearchParams(location.search);
    const list = (k) => (q.get(k) || '').split(',').map((x) => x.trim()).filter(Boolean);
    const state = {
        days: C.ranges.includes(Number(q.get('days'))) ? Number(q.get('days')) : 30,
        from: q.get('from') || '', to: q.get('to') || '',
        brands: list('brands').map(Number).filter((x) => x > 0),
        networks: list('networks'), kinds: list('kinds'),
        accounts: list('accounts').map(Number).filter((x) => x > 0),
        mode: 'followers', group: ['page', 'brand', 'network'].includes(q.get('group')) ? q.get('group') : 'page', account: null,
    };
    let data = null;
    let chart = null;
    const minis = [];
    const n = (v) => v === null || v === undefined ? '–' : Number(v).toLocaleString();
    const short = (v) => {
        if (v === null || v === undefined) return '–';
        v = Number(v);
        const a = Math.abs(v);
        return a >= 1e6 ? (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : a >= 1e4 ? Math.round(v / 1e3) + 'K' : a >= 1e3 ? (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'K' : String(v);
    };
    const signed = (v) => v === null || v === undefined ? '–' : (v > 0 ? '+' : '') + Number(v).toLocaleString();
    const delta = (v, pct) => v === null || v === undefined ? '<span class="pg-delta">no change yet</span>'
        : '<span class="pg-delta ' + (v > 0 ? 'up' : v < 0 ? 'down' : '') + '">' + signed(v) + (pct !== null && pct !== undefined ? ' (' + (pct > 0 ? '+' : '') + pct + '%)' : '') + '</span>';
    const fmtDay = (d) => { const x = new Date(d + 'T00:00:00'); return x.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }); };
    const fg = () => getComputedStyle(document.body).getPropertyValue('--bs-secondary-color') || '#74788d';
    const likesLabel = (a) => a.platform === 'tiktok' ? 'Likes received' : 'Page likes';

    function params() {
        const p = {};
        if (state.from || state.to) {
            if (state.from) p.from = state.from;
            if (state.to) p.to = state.to;
        } else {
            p.days = state.days;
        }
        ['brands', 'networks', 'kinds', 'accounts'].forEach((k) => { if (state[k].length) p[k] = state[k].join(','); });
        return p;
    }

    function remember() {
        const p = params();
        if (state.group !== 'page') p.group = state.group;
        const qs = new URLSearchParams(p).toString();
        history.replaceState(null, '', location.pathname + (qs ? '?' + qs : ''));
    }

    async function load() {
        remember();
        try {
            data = (await Studio.get(C.routes.data, params())).data;
            // the server says what it used (a page no longer under the chosen company drops out, a too-long period is cut)
            state.accounts = state.accounts.filter((id) => data.filters.accounts.includes(id));
            render();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    }

    const netInfo = (k) => C.networks[k] || { label: k, icon: 'bx-globe', color: '#74788d' };
    const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);

    function renderFilters() {
        const o = data.options;
        // period
        const custom = !!(state.from || state.to);
        $('#pgRange .st-chip').each(function () {
            const d = $(this).data('days');
            $(this).toggleClass('is-on', custom ? d === 'custom' : Number(d) === state.days);
        });
        $('#pgDates').toggleClass('is-on', custom || $('#pgRange .st-chip[data-days="custom"]').hasClass('is-open'));
        $('#pgFrom').val(data.from);
        $('#pgTo').val(data.to);
        $('#pgRangeText').text(fmtDay(data.from) + ' – ' + fmtDay(data.to) + ' · ' + plural(data.days, 'day', 'days'));
        // companies
        $('#pgBrands .dropdown-menu').html(o.brands.length ? o.brands.map((b) => '<label><input type="checkbox" class="form-check-input mt-0" value="' + b.id + '"'
            + (state.brands.includes(b.id) ? ' checked' : '') + '><span class="text-dark">' + esc(b.name) + '</span></label>').join('')
            : '<div class="px-2 py-1 text-secondary small">No company has a page connected.</div>');
        $('#pgBrands > button span').text(state.brands.length ? (state.brands.length === 1 ? (o.brands.find((b) => b.id === state.brands[0]) || {}).name || '1 company' : plural(state.brands.length, 'company', 'companies')) : 'All companies');
        // social media
        $('#pgNetworks').html(o.networks.map((k) => {
            const n = netInfo(k);
            return '<button type="button" class="st-chip' + (state.networks.includes(k) ? ' is-on' : '') + '" data-network="' + esc(k) + '" title="' + esc(n.label) + '">'
                + '<i class="bx ' + esc(n.icon) + ' me-1" style="color:' + esc(n.color) + '"></i>' + esc(n.label) + '</button>';
        }).join(''));
        // kind: only when both are there to choose from
        $('#pgKinds').toggle(o.kinds.length > 1);
        $('#pgKinds .st-chip').each(function () { $(this).toggleClass('is-on', state.kinds.includes(String($(this).data('kind')))); });
        // single pages, as the levels above leave them
        $('#pgAccounts .dropdown-menu').html(o.accounts.length ? o.accounts.map((a) => {
            const n = netInfo(a.network);
            return '<label><input type="checkbox" class="form-check-input mt-0" value="' + a.id + '"' + (state.accounts.includes(a.id) ? ' checked' : '') + '>'
                + '<i class="bx ' + esc(n.icon) + '" style="color:' + esc(n.color) + '"></i><span><span class="text-dark d-block">' + esc(a.name) + '</span>'
                + '<span class="pg-sub text-secondary">' + esc((a.brand ? a.brand + ' · ' : '') + a.platformLabel) + '</span></span></label>';
        }).join('') : '<div class="px-2 py-1 text-secondary small">No page matches these filters.</div>');
        $('#pgAccounts > button span').text(state.accounts.length ? plural(state.accounts.length, 'page', 'pages') : 'All pages');
        $('#pgClear').toggle(!!(state.brands.length || state.networks.length || state.kinds.length || state.accounts.length));
        $('#pgGroup .st-chip').each(function () { $(this).toggleClass('is-on', String($(this).data('group')) === state.group); });
    }

    function render() {
        const t = data.totals;
        const k = $('#pgKpis .sa-kpi');
        const set = (i, big, sub) => { k.eq(i).find('b').text(big); k.eq(i).find('.sub').text(sub || ''); };
        renderFilters();
        set(0, short(t.followers), t.withNumbers + ' of ' + t.accounts + ' page' + (t.accounts === 1 ? '' : 's') + ' with numbers');
        set(1, signed(t.gained), 'followers in this period');
        set(2, short(t.views), t.views === null ? 'not given yet' : n(t.views) + ' in this period');
        set(3, short(t.engagements), t.engagements === null ? 'not given yet' : 'likes, comments, shares…');
        set(4, n(t.studioPosts), 'went out in this period');
        $('#pgRead').text(t.readAt ? 'Last read ' + t.readAt : '');
        renderChart();
        renderCards();
        renderSelect();
        renderRows();
    }

    // the lines: one per page, or the pages added up per company / per social media
    function lines() {
        const withF = data.accounts.filter((a) => a.days.some((d) => d.followers !== null));
        const pageName = (a) => (a.brand ? a.brand + ' · ' : '') + a.platformLabel + (a.name && a.name !== a.platformLabel && a.name !== a.brand ? ' (' + a.name + ')' : '');
        if (state.group === 'page') {
            return { colors: lineColors(withF), list: withF.map((a) => ({ name: pageName(a), values: a.days.map((d) => d.followers) })) };
        }
        const groups = new Map();
        withF.forEach((a) => {
            const key = state.group === 'brand' ? 'b' + a.brandId : a.network;
            if (!groups.has(key)) {
                const n = netInfo(a.network);
                groups.set(key, { name: state.group === 'brand' ? (a.brand || 'No company') : n.label, color: state.group === 'network' ? n.color : null, pages: [], seen: new Set() });
            }
            // one profile connected for several companies is added up once
            const g = groups.get(key);
            if (!g.seen.has(a.same)) {
                g.seen.add(a.same);
                g.pages.push(a);
            }
        });
        const out = [...groups.values()].map((g) => {
            // a page counts with its last number read, so a day it was not read is not a dip
            const last = g.pages.map(() => null);
            return {
                name: g.name + ' (' + plural(g.pages.length, 'page', 'pages') + ')', color: g.color,
                values: data.dates.map((date, i) => {
                    let sum = null;
                    g.pages.forEach((a, j) => {
                        if (a.days[i].followers !== null) last[j] = a.days[i].followers;
                        if (last[j] !== null) sum = (sum || 0) + last[j];
                    });
                    return sum;
                }),
            };
        });
        const spare = ['#556ee6', '#34c38f', '#f1b44c', '#6f42c1', '#50a5f1', '#e83e8c', '#20c997', '#fd7e14', '#343a40'];
        return { colors: out.map((g, i) => g.color || spare[i % spare.length]), list: out };
    }

    function renderChart() {
        const L = lines();
        const series = L.list.map((l) => {
            let base = null;
            return {
                name: l.name,
                data: l.values.map((v) => {
                    if (v === null) return null;
                    if (state.mode === 'followers') return v;
                    if (base === null) base = v;
                    return v - base;
                }),
            };
        });
        const opts = {
            chart: { type: 'line', height: 300, toolbar: { show: false }, fontFamily: 'inherit', foreColor: fg(), zoom: { enabled: false } },
            series,
            colors: L.colors,
            xaxis: { categories: data.dates.map(fmtDay), tickAmount: Math.min(10, data.dates.length), labels: { rotate: 0, hideOverlappingLabels: true } },
            yaxis: { labels: { formatter: (v) => state.mode === 'gained' ? signed(Math.round(v)) : short(Math.round(v)) } },
            stroke: { width: 2.5, curve: 'smooth' },
            markers: { size: data.days <= 31 ? 3 : 0 },
            dataLabels: { enabled: false },
            legend: { position: 'top', horizontalAlign: 'left' },
            grid: { borderColor: 'rgba(127,127,127,.15)' },
            tooltip: { shared: true, intersect: false, y: { formatter: (v) => v === null || v === undefined ? '–' : (state.mode === 'gained' ? signed(v) : n(v)) } },
            noData: { text: 'No numbers read yet: the first read is after ' + @json(\Carbon\Carbon::createFromFormat('H:i', $readAfter)->format('g A')) + ', or press Read now' },
        };
        if (chart) chart.destroy();
        chart = new ApexCharts(document.getElementById('pgChart'), opts);
        chart.render();
    }

    // each platform's own color, the first time it shows; another page on the same platform gets a color of its own
    function lineColors(list) {
        const spare = ['#f1b44c', '#34c38f', '#6f42c1', '#50a5f1', '#e83e8c', '#20c997', '#fd7e14', '#343a40'];
        const used = [];
        return list.map((a) => {
            let c = used.includes(a.color) ? null : a.color;
            if (!c) c = spare.find((x) => !used.includes(x)) || '#74788d';
            used.push(c);
            return c;
        });
    }

    function stat(label, v) {
        return '<div class="pg-stat"><small class="text-secondary">' + esc(label) + '</small><b class="text-dark">' + short(v) + '</b></div>';
    }

    function renderCards() {
        while (minis.length) minis.pop().destroy();
        if (!data.accounts.length) {
            const filtered = state.brands.length || state.networks.length || state.kinds.length || state.accounts.length;
            $('#pgCards').html('<div class="st-empty"><i class="bx bx-plug"></i><p class="text-dark mb-1">' + (filtered ? 'No page matches these filters.' : 'No pages connected.') + '</p><small class="text-secondary">Connect Facebook Pages, Instagram, YouTube, TikTok or X in <a href="' + esc(C.routes.settings) + '">Studio > Settings</a>.</small></div>');
            return;
        }
        $('#pgCards').html(data.accounts.map((a) => {
            const L = a.latest;
            const tiles = [];
            if (L.pageLikes !== null) tiles.push(stat(likesLabel(a), L.pageLikes));
            if (L.following !== null) tiles.push(stat('Following', L.following));
            if (L.posts !== null) tiles.push(stat(a.platform === 'youtube' || a.platform === 'tiktok' ? 'Videos' : 'Posts', L.posts));
            if (L.totalViews !== null) tiles.push(stat('Views, all time', L.totalViews));
            const daily = a.sums.views !== null || a.sums.reach !== null || a.sums.engagements !== null;
            if (a.sums.views !== null) tiles.push(stat('Views', a.sums.views));
            if (a.sums.reach !== null) tiles.push(stat('Reach', a.sums.reach));
            if (a.sums.engagements !== null) tiles.push(stat('Engagements', a.sums.engagements));
            tiles.push(stat('Studio posts', a.sums.studioPosts));
            return '<div class="card pg-card"><div class="card-body">'
                + '<div class="pg-head"><div class="pg-ava">' + (a.avatarUrl ? '<img src="' + esc(a.avatarUrl) + '" alt="" loading="lazy" onerror="this.remove()">' : '<i class="bx ' + esc(a.icon) + '"></i>')
                + '<span class="sa-pl" style="background:' + esc(a.color) + '"><i class="bx ' + esc(a.icon) + '"></i></span></div>'
                + '<div class="who"><b class="text-dark">' + esc(a.name) + (a.profileUrl ? ' <a href="' + esc(a.profileUrl) + '" target="_blank" rel="noopener" title="Open"><i class="bx bx-link-external"></i></a>' : '') + '</b>'
                + '<small class="text-secondary">' + esc((a.brand ? a.brand + ' · ' : '') + a.platformLabel) + (a.expired ? ' · <span class="text-danger">sign-in ended</span>' : '') + '</small></div>'
                + '<div class="pg-big"><b class="text-dark">' + short(L.followers) + '</b><small class="text-secondary">' + (a.platform === 'youtube' ? 'subscribers' : 'followers') + '</small><div>' + delta(a.gained, a.gainedPct) + '</div></div></div>'
                + '<div class="pg-stats">' + tiles.slice(0, 8).join('') + '</div>'
                + '<div class="pg-mini" id="pgMini' + a.id + '"></div>'
                + (a.note ? '<div class="pg-note text-secondary"><i class="bx bx-info-circle"></i><span>' + esc(a.note) + '</span></div>' : '')
                + '<small class="text-secondary d-block mt-1">' + (a.readAt ? 'Read ' + esc(a.readAt) : 'Not read yet') + (a.since ? ' · change since ' + esc(a.since) : '') + (daily ? ' · views, reach, engagements and Studio posts: the last ' + data.days + ' days' : '') + (a.likesGained !== null ? ' · ' + esc(likesLabel(a).toLowerCase()) + ' ' + signed(a.likesGained) : '') + '</small>'
                + '</div></div>';
        }).join(''));
        data.accounts.forEach((a) => {
            const hasDaily = a.days.some((d) => d.views !== null || d.engagements !== null);
            const series = [{ name: a.platform === 'youtube' ? 'Subscribers' : 'Followers', type: 'area', data: a.days.map((d) => d.followers) }];
            if (hasDaily) {
                series.push({ name: 'Views', type: 'column', data: a.days.map((d) => d.views) });
                series.push({ name: 'Engagements', type: 'column', data: a.days.map((d) => d.engagements) });
            } else {
                series.push({ name: 'Studio posts', type: 'column', data: a.days.map((d) => d.studioPosts || null) });
            }
            const el = document.getElementById('pgMini' + a.id);
            if (!el) return;
            const mini = new ApexCharts(el, {
                chart: { type: 'line', height: 190, toolbar: { show: false }, fontFamily: 'inherit', foreColor: fg(), zoom: { enabled: false }, sparkline: { enabled: false } },
                series,
                colors: hasDaily ? [a.color, '#556ee6', '#34c38f'] : [a.color, '#f1b44c'],
                xaxis: { categories: data.dates.map(fmtDay), tickAmount: 4, labels: { rotate: 0, hideOverlappingLabels: true, style: { fontSize: '10px' } } },
                yaxis: series.length > 1
                    ? [{ labels: { formatter: (v) => short(Math.round(v)), style: { fontSize: '10px' } } }, { opposite: true, labels: { formatter: (v) => short(Math.round(v)), style: { fontSize: '10px' } } }].concat(hasDaily ? [{ show: false, seriesName: 'Views' }] : [])
                    : [{ labels: { formatter: (v) => short(Math.round(v)) } }],
                stroke: { width: [2, 0, 0], curve: 'smooth' },
                fill: { type: ['gradient', 'solid', 'solid'], gradient: { opacityFrom: 0.3, opacityTo: 0.03 } },
                dataLabels: { enabled: false },
                legend: { show: series.length > 1, position: 'top', horizontalAlign: 'left', fontSize: '11px' },
                grid: { borderColor: 'rgba(127,127,127,.12)', padding: { left: 4, right: 4 } },
                tooltip: { shared: true, intersect: false, y: { formatter: (v) => v === null || v === undefined ? '–' : n(v) } },
                noData: { text: 'Nothing read yet' },
            });
            mini.render();
            minis.push(mini);
        });
    }

    function renderSelect() {
        const ids = data.accounts.map((a) => a.id);
        if (!ids.includes(state.account)) state.account = ids.length ? ids[0] : null;
        $('#pgAccount').html(data.accounts.map((a) => '<option value="' + a.id + '"' + (a.id === state.account ? ' selected' : '') + '>' + esc((a.brand ? a.brand + ' · ' : '') + a.platformLabel + ' · ' + a.name) + '</option>').join(''));
    }

    function renderRows() {
        const a = data.accounts.find((x) => x.id === state.account);
        if (!a) return $('#pgRows').html('<tr><td colspan="9" class="text-center text-secondary py-4">No page to show.</td></tr>');
        $('#pgLikesHead').text(likesLabel(a));
        const days = a.days.slice();
        let prev = null;
        const rows = days.map((d) => {
            const change = d.followers !== null && prev !== null ? d.followers - prev : null;
            if (d.followers !== null) prev = d.followers;
            return Object.assign({ change }, d);
        }).reverse().filter((d) => d.followers !== null || d.pageLikes !== null || d.views !== null || d.engagements !== null || d.studioPosts > 0 || d.posts !== null);
        if (!rows.length) return $('#pgRows').html('<tr><td colspan="9" class="text-center text-secondary py-4">Nothing read for this page in this period yet.</td></tr>');
        $('#pgRows').html(rows.map((d) => '<tr><td class="text-dark">' + esc(fmtDay(d.date)) + '</td>'
            + '<td class="text-end text-dark">' + n(d.followers) + '</td>'
            + '<td class="text-end ' + (d.change > 0 ? 'pg-up' : d.change < 0 ? 'pg-down' : 'text-secondary') + '">' + (d.change === null ? '–' : signed(d.change)) + '</td>'
            + ['pageLikes', 'posts', 'views', 'reach', 'engagements'].map((k) => '<td class="text-end text-dark">' + n(d[k]) + '</td>').join('')
            + '<td class="text-end text-dark">' + (d.studioPosts || '–') + '</td></tr>').join(''));
    }

    $('#pgRange').on('click', '.st-chip', function () {
        if ($(this).data('days') === 'custom') {
            // pick the dates, then Show
            $('#pgRange .st-chip').removeClass('is-on');
            $(this).addClass('is-on is-open');
            $('#pgDates').addClass('is-on');
            $('#pgFrom').trigger('focus');
            return;
        }
        $('#pgRange .st-chip[data-days="custom"]').removeClass('is-open');
        state.days = Number($(this).data('days'));
        state.from = state.to = '';
        load();
    });
    $('#pgDatesGo').on('click', function () {
        const from = $('#pgFrom').val(), to = $('#pgTo').val();
        if (!from || !to) return toastr.warning('Pick both days: from and to.');
        if (from > to) return toastr.warning('The "from" day is after the "to" day.');
        if ((new Date(to) - new Date(from)) / 864e5 + 1 > C.maxDays) toastr.info('At most two years at a time: the start was moved up.');
        state.from = from;
        state.to = to;
        load();
    });
    $('#pgBrands').on('change', 'input', function () {
        state.brands = $('#pgBrands input:checked').map(function () { return Number(this.value); }).get();
        load();
    });
    $('#pgNetworks').on('click', '.st-chip', function () {
        const k = String($(this).data('network'));
        state.networks = state.networks.includes(k) ? state.networks.filter((x) => x !== k) : state.networks.concat(k);
        load();
    });
    $('#pgKinds').on('click', '.st-chip', function () {
        const k = String($(this).data('kind'));
        state.kinds = state.kinds.includes(k) ? state.kinds.filter((x) => x !== k) : state.kinds.concat(k);
        load();
    });
    $('#pgAccounts').on('change', 'input', function () {
        state.accounts = $('#pgAccounts input:checked').map(function () { return Number(this.value); }).get();
        load();
    });
    $('#pgClear').on('click', function () {
        state.brands = [];
        state.networks = [];
        state.kinds = [];
        state.accounts = [];
        load();
    });
    $('#pgGroup').on('click', '.st-chip', function () {
        state.group = String($(this).data('group'));
        $('#pgGroup .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        remember();
        if (data) renderChart();
    });
    $('#pgMode').on('click', '.st-chip', function () {
        $('#pgMode .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        state.mode = String($(this).data('mode'));
        if (data) renderChart();
    });
    $('#pgAccount').on('change', function () { state.account = Number($(this).val()); renderRows(); });

    $('#pgRefresh').on('click', async function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Reading…');
        try {
            const res = await Studio.api('POST', C.routes.refresh, { brands: state.brands });
            toastr.success(res.message);
            await load();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        } finally {
            $b.prop('disabled', false).html('<i class="bx bx-refresh me-1"></i>Read now');
        }
    });

    load();
});
</script>
@endsection
