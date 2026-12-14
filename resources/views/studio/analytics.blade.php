@extends('layouts.master')

@section('title') Results · Studio @endsection

@section('css')
@include('studio._styles')
@endsection

@php
    $pageData = [
        'routes' => $routes,
        'platforms' => $platforms,
        'textAi' => $textAi,
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Results @endslot
    @endcomponent

    <div id="studio" class="sa-page">
        @unless ($installed)
            <div class="alert alert-warning text-dark"><i class="bx bx-info-circle me-1"></i>Post results are not installed on this server yet (php artisan migrate).</div>
        @endunless

        <div class="st-bar">
            <div class="st-chips" id="saRange">
                <button type="button" class="st-chip" data-days="7">Last 7 days</button>
                <button type="button" class="st-chip is-on" data-days="30">30 days</button>
                <button type="button" class="st-chip" data-days="90">90 days</button>
            </div>
            <select class="form-select form-select-sm w-auto" id="saBrand" aria-label="Company">
                <option value="">All companies</option>
                @foreach ($brands as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach
            </select>
            <select class="form-select form-select-sm w-auto" id="saPlatform" aria-label="Platform">
                <option value="">All platforms</option>
                @foreach ($platforms as $key => $p)<option value="{{ $key }}">{{ $p['label'] }}</option>@endforeach
            </select>
            <div class="push d-flex gap-2">
                <button type="button" class="btn btn-sm btn-light" id="saRefresh"><i class="bx bx-refresh me-1"></i>Refresh numbers</button>
                @if ($textAi)<button type="button" class="btn btn-sm btn-primary" id="saAsk"><i class="bx bx-bot me-1"></i>Ask AI what's working</button>@endif
            </div>
        </div>

        <div class="sa-kpis" id="saKpis">
            @foreach (['Posts' => 'bx-send', 'Views' => 'bx-show', 'Engagements' => 'bx-heart', 'Engagement rate' => 'bx-trending-up', 'Most views' => 'bx-trophy'] as $label => $icon)
                <div class="card sa-kpi mb-0"><div class="card-body"><span class="ic"><i class="bx {{ $icon }}"></i></span><div><small class="text-secondary">{{ $label }}</small><b class="text-dark">–</b><span class="sub text-secondary"></span></div></div></div>
            @endforeach
        </div>

        <div class="card d-none" id="saAiCard">
            <div class="card-body">
                <h5 class="card-title text-dark mb-2"><i class="bx bx-bot me-1"></i>What the AI sees in your numbers</h5>
                <div id="saAiText" class="sa-ai text-dark"></div>
            </div>
        </div>

        <div class="row">
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">Views and engagements</h5>
                        <p class="text-secondary small mb-2">By the day each post went out: how many views and likes, comments, shares and saves those posts have now.</p>
                        <div id="saChart" class="sa-chart"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">By platform</h5>
                        <p class="text-secondary small mb-2">Average per post. Views differ a lot between platforms, so each post is judged against its own platform below.</p>
                        <div id="saPlatforms"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1"><i class="bx bx-trending-up text-success me-1"></i>What works</h5>
                        <p class="text-secondary small mb-2">The posts that did best for their platform.</p>
                        <div id="saBest" class="sa-list"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1"><i class="bx bx-trending-down text-danger me-1"></i>What does not</h5>
                        <p class="text-secondary small mb-2">The posts that did least for their platform (only posts out for a day or more).</p>
                        <div id="saWorst" class="sa-list"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-dark mb-1"><i class="bx bx-bulb me-1"></i>Patterns</h5>
                <p class="text-secondary small mb-2">What tends to do better in these posts. Each needs at least two posts on each side, so more posts make it surer.</p>
                <div id="saPatterns" class="sa-patterns"></div>
            </div>
        </div>

        {{-- Best times (2026-12-14): what the best-time engine (StudioBestTime) has learned per account --}}
        @if(!empty($bestTimes))
            <div class="card" id="saBestTimes">
                <div class="card-body">
                    <h5 class="card-title text-dark mb-1"><i class="bx bx-time-five me-1"></i>Best times</h5>
                    <p class="text-secondary small mb-2">When each account's posts do best, learned from their numbers (Philippine time). "Best time (AI picks)" in the Scheduler uses this, and once a day it moves waiting posts when a clearly better time turns up.</p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-dark">Account</th>
                                    <th class="text-dark">Best hours so far</th>
                                    <th class="text-dark">Next best time</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($bestTimes as $b)
                                    <tr>
                                        <td>
                                            <i class="bx {{ $b['icon'] }} me-1 text-secondary"></i><span class="text-dark">{{ $b['name'] }}</span><br>
                                            <small class="text-secondary">{{ $b['platform'] }}@if($b['brand']) · {{ $b['brand'] }}@endif</small>
                                        </td>
                                        <td>
                                            @if($b['slots'])
                                                @foreach($b['slots'] as $s)
                                                    <div class="small"><b class="text-dark">{{ $s['when'] }}</b> <span class="text-secondary">{{ $s['lift'] }} ({{ $s['posts'] }} {{ $s['posts'] === 1 ? 'post' : 'posts' }})</span></div>
                                                @endforeach
                                                @if($b['from'] === 'platform')
                                                    <small class="text-body-secondary">From your other {{ $b['platform'] }} accounts, until this one has {{ $bestTimeMin }} posts with numbers.</small>
                                                @endif
                                            @elseif($b['noNumbers'])
                                                <small class="text-secondary">Posts here go through the Sharer extension, which reads no numbers back, so it keeps the usual good hours.</small>
                                            @elseif($b['from'] === 'guess')
                                                <small class="text-secondary">Still learning: {{ $b['results'] }} of {{ $bestTimeMin }} posts with numbers. Until then it uses the usual good hours for {{ $b['platform'] }}.</small>
                                            @else
                                                <small class="text-secondary">Not enough posts at any one time yet ({{ $b['results'] }} with numbers).</small>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="text-dark small">{{ $b['next'] }}</span><br>
                                            <small class="text-secondary">{{ $b['reason'] }}</small>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        {{-- Link clicks: the short links in posts and shares (2026-12-04) --}}
        @include('studio._links-analytics')

        <div class="card">
            <div class="card-body">
                <div class="st-bar mb-2">
                    <h5 class="card-title text-dark mb-0">Every post</h5>
                    <small class="text-secondary push">Click a column to sort. Click a post for its details.</small>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle sa-table mb-0">
                        <thead class="table-light">
                            <tr>
                                <th data-sort="excerpt">Post</th>
                                <th data-sort="platformLabel">Platform</th>
                                <th data-sort="date">Went out</th>
                                <th data-sort="views" class="text-end">Views</th>
                                <th data-sort="likes" class="text-end">Likes</th>
                                <th data-sort="comments" class="text-end">Comments</th>
                                <th data-sort="shares" class="text-end">Shares</th>
                                <th data-sort="saves" class="text-end">Saves</th>
                                <th data-sort="rate" class="text-end">Rate</th>
                                <th data-sort="score" class="text-end">vs. usual</th>
                            </tr>
                        </thead>
                        <tbody id="saRows"><tr><td colspan="10" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</td></tr></tbody>
                    </table>
                </div>
                <div id="saNotes" class="mt-3"></div>
            </div>
        </div>
    </div>

    {{-- A post's details (the scheduler's) --}}
    <div class="modal fade st-modal" id="saShow" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-detail me-2"></i>Post</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="saShowBody"></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script>window.STUDIO_RESULTS = @json($pageData);</script>
@include('studio._scripts', ['files' => ['studio-links']])
<script>
$(function () {
    const C = window.STUDIO_RESULTS;
    Studio.routes = C.routes;
    const esc = Studio.esc;
    const P = C.platforms;
    const state = { days: 30, brand: '', platform: '', sort: 'date', dir: -1 };
    let data = null;
    let chart = null;
    const n = (v) => v === null || v === undefined ? '–' : Number(v).toLocaleString();
    const short = (v) => {
        if (v === null || v === undefined) return '–';
        v = Number(v);
        return v >= 1e6 ? (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : v >= 1e4 ? Math.round(v / 1e3) + 'K' : v >= 1e3 ? (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'K' : String(v);
    };
    const plIcon = (k) => '<span class="sa-pl" style="background:' + esc((P[k] || {}).color || '#74788d') + '"><i class="bx ' + esc((P[k] || {}).icon || 'bx-globe') + '"></i></span>';
    const scoreTag = (s) => s === null || s === undefined ? '<span class="text-secondary">–</span>'
        : '<span class="sa-score ' + (s >= 1.2 ? 'up' : s <= 0.8 ? 'down' : '') + '">' + (s >= 1 ? '+' : '') + Math.round((s - 1) * 100) + '%</span>';

    async function load() {
        try {
            data = (await Studio.get(C.routes.data, { days: state.days, brand: state.brand, platform: state.platform })).data;
            render();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    }

    function render() {
        const t = data.totals;
        const k = $('#saKpis .sa-kpi');
        const set = (i, big, sub) => { k.eq(i).find('b').text(big); k.eq(i).find('.sub').text(sub || ''); };
        set(0, n(t.posts), t.live + ' on platforms · ' + t.measured + ' with numbers');
        set(1, short(t.views), t.views ? n(t.views) + ' in all' : 'none read yet');
        set(2, short(t.engagements), 'likes, comments, shares, saves');
        set(3, t.rate === null ? '–' : t.rate + '%', 'engagements per view');
        set(4, t.bestPlatform || '–', 'average views per post');

        renderChart();
        renderPlatforms();
        $('#saBest').html(list(data.best, 'No posts with numbers yet. They are read a few minutes after a post goes out.'));
        $('#saWorst').html(list(data.worst, 'Nothing to show yet: posts are judged after a day.'));
        $('#saPatterns').html(data.patterns.length ? data.patterns.map((p) => '<div class="sa-pattern"><small class="text-secondary">' + esc(p.title) + '</small><b class="text-dark">' + esc(p.best) + '</b><span class="text-dark">' + esc(p.text) + '</span></div>').join('')
            : '<div class="st-empty"><i class="bx bx-bulb"></i><p class="text-dark mb-1">No clear pattern yet.</p><small class="text-secondary">Patterns show once a few more posts have numbers.</small></div>');
        renderRows();
        const notes = data.platforms.filter((p) => p.note);
        $('#saNotes').html(notes.length ? '<div class="sa-notes">' + notes.map((p) => '<div>' + plIcon(p.key) + '<span class="text-dark"><b>' + esc(p.label) + ':</b> ' + esc(p.note) + '</span></div>').join('') + '</div>' : '');
    }

    function list(rows, empty) {
        if (!rows.length) return '<div class="st-empty"><i class="bx bx-bar-chart-alt-2"></i><p class="text-dark mb-0">' + esc(empty) + '</p></div>';
        return rows.map((r) => '<div class="sa-item" data-post="' + r.postId + '" role="button">'
            + '<div class="pic">' + (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (r.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>') + plIcon(r.platform) + '</div>'
            + '<div class="txt"><b>' + esc(r.excerpt) + '</b><small class="text-secondary">' + esc((r.brand ? r.brand + ' · ' : '') + r.platformLabel + ' · ' + r.publishedAt) + '</small>'
            + '<div class="nums"><span><i class="bx bx-show"></i>' + short(r.views) + '</span><span><i class="bx bx-heart"></i>' + short(r.likes) + '</span><span><i class="bx bx-comment"></i>' + short(r.comments) + '</span><span><i class="bx bx-share"></i>' + short(r.shares) + '</span></div></div>'
            + '<div class="sc">' + scoreTag(r.score) + '<small class="text-secondary">vs. usual</small></div></div>').join('');
    }

    function renderChart() {
        const s = data.series;
        const opts = {
            chart: { type: 'area', height: 280, toolbar: { show: false }, fontFamily: 'inherit', foreColor: getComputedStyle(document.body).getPropertyValue('--bs-secondary-color') || '#74788d' },
            series: [{ name: 'Views', type: 'area', data: s.map((d) => d.views) }, { name: 'Engagements', type: 'column', data: s.map((d) => d.engagements) }],
            xaxis: { categories: s.map((d) => d.date), tickAmount: Math.min(10, s.length), labels: { rotate: 0, hideOverlappingLabels: true } },
            yaxis: [{ title: { text: 'Views' }, labels: { formatter: (v) => short(Math.round(v)) } }, { opposite: true, title: { text: 'Engagements' }, labels: { formatter: (v) => short(Math.round(v)) } }],
            colors: ['#556ee6', '#34c38f'],
            stroke: { width: [2, 0], curve: 'smooth' },
            fill: { type: ['gradient', 'solid'], gradient: { opacityFrom: 0.35, opacityTo: 0.05 } },
            dataLabels: { enabled: false },
            legend: { position: 'top', horizontalAlign: 'left' },
            grid: { borderColor: 'rgba(127,127,127,.15)' },
            tooltip: { shared: true, intersect: false, y: { formatter: (v) => n(v) } },
            noData: { text: 'No posts in this period' },
        };
        if (chart) chart.destroy();
        chart = new ApexCharts(document.getElementById('saChart'), opts);
        chart.render();
    }

    function renderPlatforms() {
        const rows = data.platforms.slice().sort((a, b) => (b.avgViews || 0) - (a.avgViews || 0));
        if (!rows.length) return $('#saPlatforms').html('<div class="st-empty"><i class="bx bx-share-alt"></i><p class="text-dark mb-0">Nothing went out in this period.</p></div>');
        const max = Math.max(1, ...rows.map((r) => r.avgViews || 0));
        $('#saPlatforms').html(rows.map((r) => '<div class="sa-prow">' + plIcon(r.key)
            + '<div class="flex-fill" style="min-width:0"><div class="d-flex justify-content-between"><b class="text-dark">' + esc(r.label) + '</b><span class="text-dark">' + (r.avgViews !== null ? short(r.avgViews) + ' views' : '<span class="text-secondary">no views</span>') + '</span></div>'
            + '<div class="sa-bar"><span style="width:' + Math.round((r.avgViews || 0) / max * 100) + '%;background:' + esc(r.color) + '"></span></div>'
            + '<small class="text-secondary">' + r.posts + ' post' + (r.posts === 1 ? '' : 's') + ' · ' + r.avgEng + ' engagements each' + (r.rate !== null ? ' · ' + r.rate + '% rate' : '') + '</small></div></div>').join(''));
    }

    function renderRows() {
        const rows = data.rows.slice();
        const key = state.sort;
        rows.sort((a, b) => {
            const x = a[key], y = b[key];
            if (x === y) return 0;
            if (x === null || x === undefined) return 1;
            if (y === null || y === undefined) return -1;
            return (x > y ? 1 : -1) * state.dir;
        });
        $('.sa-table th').removeClass('is-sort up');
        $('.sa-table th[data-sort="' + key + '"]').addClass('is-sort' + (state.dir > 0 ? ' up' : ''));
        if (!rows.length) return $('#saRows').html('<tr><td colspan="10" class="text-center text-secondary py-4">Nothing went out in this period.</td></tr>');
        $('#saRows').html(rows.map((r) => '<tr data-post="' + r.postId + '" role="button">'
            + '<td><div class="sa-cell"><div class="pic">' + (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (r.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>') + '</div><div style="min-width:0"><b class="text-dark">' + esc(r.excerpt) + '</b><small class="text-secondary d-block">' + esc(r.brand || '') + (r.readAt ? ' · read ' + esc(r.readAt) : '') + '</small>'
            + (r.note && !r.has ? '<small class="text-secondary d-block" title="' + esc(r.note) + '"><i class="bx bx-info-circle"></i> ' + esc(r.note.slice(0, 80)) + (r.note.length > 80 ? '…' : '') + '</small>' : '') + '</div></div></td>'
            + '<td class="text-nowrap">' + plIcon(r.platform) + ' <span class="text-dark">' + esc(r.platformLabel) + '</span>' + (r.url ? ' <a href="' + esc(r.url) + '" target="_blank" rel="noopener" title="Open the post" onclick="event.stopPropagation()"><i class="bx bx-link-external"></i></a>' : '') + '</td>'
            + '<td class="text-nowrap text-dark">' + esc(r.publishedAt) + '</td>'
            + ['views', 'likes', 'comments', 'shares', 'saves'].map((k) => '<td class="text-end text-dark">' + n(r[k]) + '</td>').join('')
            + '<td class="text-end text-dark">' + (r.rate === null ? '–' : r.rate + '%') + '</td>'
            + '<td class="text-end">' + scoreTag(r.score) + '</td></tr>').join(''));
    }

    $('#saRange').on('click', '.st-chip', function () {
        $('#saRange .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        state.days = Number($(this).data('days'));
        load();
    });
    $('#saBrand').on('change', function () { state.brand = $(this).val(); load(); });
    $('#saPlatform').on('change', function () { state.platform = $(this).val(); load(); });
    $('.sa-table').on('click', 'th[data-sort]', function () {
        const key = $(this).data('sort');
        state.dir = state.sort === key ? -state.dir : (['excerpt', 'platformLabel'].includes(key) ? 1 : -1);
        state.sort = key;
        renderRows();
    });

    $('#saRefresh').on('click', async function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Reading…');
        try {
            const res = await Studio.api('POST', C.routes.refresh, { days: state.days });
            toastr.success(res.message);
            await load();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        } finally {
            $b.prop('disabled', false).html('<i class="bx bx-refresh me-1"></i>Refresh numbers');
        }
    });

    $('#saAsk').on('click', async function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Thinking…');
        try {
            const res = await Studio.api('POST', C.routes.ai, { days: state.days, brand: state.brand, platform: state.platform });
            const lines = String(res.data.text || '').split(/\n+/).map((l) => l.replace(/^[-•*]\s*/, '').trim()).filter(Boolean);
            $('#saAiText').html('<ul class="mb-0">' + lines.map((l) => '<li>' + esc(l) + '</li>').join('') + '</ul>');
            $('#saAiCard').removeClass('d-none')[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
        } catch (e) {
            toastr.error(e.message, 'Error!');
        } finally {
            $b.prop('disabled', false).html('<i class="bx bx-bot me-1"></i>Ask AI what\'s working');
        }
    });

    // a post's details: the media, each platform's link and numbers
    $(document).on('click', '#studio [data-post]', async function () {
        const id = Number($(this).data('post'));
        try {
            const p = (await Studio.get(C.routes.show, { id })).data;
            const m = p.media;
            const mine = data.rows.filter((r) => r.postId === id);
            let html = '<div class="row g-3"><div class="col-md-5"><div class="st-prev">' + (m ? (m.kind === 'video' ? '<video src="' + esc(m.url) + '" controls playsinline preload="metadata"></video>' : '<img src="' + esc(m.url) + '" alt="">') : '<span class="text-white-50 p-4">File removed</span>') + '</div></div>'
                + '<div class="col-md-7"><div class="text-dark small mb-3" style="white-space:pre-wrap">' + esc(p.caption || '(no caption)') + '</div>';
            html += mine.map((r) => '<div class="sa-detail">' + plIcon(r.platform) + '<div class="flex-fill" style="min-width:0"><b class="text-dark">' + esc(r.platformLabel) + '</b> <span class="text-secondary small">' + esc(r.account) + ' · ' + esc(r.publishedAt) + '</span>'
                + '<div class="nums"><span><i class="bx bx-show"></i>' + n(r.views) + ' views</span>' + (r.reach !== null ? '<span>' + n(r.reach) + ' reached</span>' : '') + '<span><i class="bx bx-heart"></i>' + n(r.likes) + '</span><span><i class="bx bx-comment"></i>' + n(r.comments) + '</span><span><i class="bx bx-share"></i>' + n(r.shares) + '</span>' + (r.saves !== null ? '<span><i class="bx bx-bookmark"></i>' + n(r.saves) + '</span>' : '') + '</div>'
                + (r.note ? '<small class="text-secondary d-block">' + esc(r.note) + '</small>' : '') + (r.url ? '<a class="small" href="' + esc(r.url) + '" target="_blank" rel="noopener">Open the post <i class="bx bx-link-external"></i></a>' : '') + '</div>' + scoreTag(r.score) + '</div>').join('');
            html += '</div></div>';
            $('#saShowBody').html(html);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('saShow')).show();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    });

    load();
});
</script>
@endsection
