@extends('layouts.master')

@php
    use App\Http\Controllers\Games\TupadController;
    $flagged = in_array(request('flagged'), ['include', 'only'], true) ? request('flagged') : 'exclude';
@endphp

@section('title') {{ $gameName }} Usage &amp; Runs @endsection

@section('css')
@include('games.salpakan._styles', ['tables' => true])
<style>
    #gs .chart-sm { min-height: 280px; }
    #gs .chart-empty { min-height: 200px; display: flex; align-items: center; justify-content: center; color: var(--bs-secondary-color); font-size: .85rem; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Games @endslot
        @slot('li_2') {{ $gameName }} @endslot
        @slot('title') Usage &amp; Runs @endslot
    @endcomponent

    <div id="gs">
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl-2"><div class="stat"><i class="bx bx-run"></i><div><b>{{ number_format($stats['today']) }}</b><span>played today</span></div></div></div>
            <div class="col-sm-6 col-xl-2"><div class="stat"><i class="bx bx-calendar-week"></i><div><b>{{ number_format($stats['week']) }}</b><span>played in 7 days</span></div></div></div>
            <div class="col-sm-6 col-xl-2"><div class="stat"><i class="bx bx-group"></i><div><b>{{ number_format($stats['month']) }}</b><span>played in 30 days</span></div></div></div>
            <div class="col-sm-6 col-xl-2"><div class="stat"><i class="bx bx-flag"></i><div><b>{{ number_format($stats['runs30']) }}</b><span>runs in 30 days</span></div></div></div>
            <div class="col-sm-6 col-xl-2"><div class="stat"><i class="bx bx-time-five"></i><div><b>{{ number_format($stats['minutes30'] / 60, 1) }}</b><span>hours played in 30 days</span></div></div></div>
            <div class="col-sm-6 col-xl-2"><div class="stat"><i class="bx bx-tv"></i><div><b>{{ number_format($stats['ads30']) }}</b><span>ads shown in 30 days</span></div></div></div>
        </div>

        {{-- Charts --}}
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Usage</h4>
                        <p class="text-secondary mb-0 small">Players, runs and ads by day (Philippine time). The app reports as it is played, so today keeps growing until midnight.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2 align-items-end" id="gsPeriod">
                        <div><label class="form-label small text-secondary mb-1" for="cFrom">From</label><input type="date" class="form-control form-control-sm" id="cFrom" value="{{ now()->subDays(29)->toDateString() }}"></div>
                        <div><label class="form-label small text-secondary mb-1" for="cTo">To</label><input type="date" class="form-control form-control-sm" id="cTo" value="{{ now()->toDateString() }}"></div>
                        <div class="btn-group btn-group-sm" role="group">
                            @foreach ([7 => '7d', 30 => '30d', 90 => '90d'] as $days => $label)
                                <button type="button" class="btn btn-outline-secondary" data-days="{{ $days }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                </div>
                <div id="gsDaily" class="chart-box"></div>
            </div>
        </div>

        <div class="row">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">Ads by moment</h5>
                        <p class="sub mb-2">Ads shown each day, by when they showed. "Could not show" means AdMob had no ad ready (or the phone was offline).</p>
                        <div id="gsAds" class="chart-sm"></div>
                        <div class="table-responsive mt-2">
                            <table class="table table-sm mb-0" id="gsAdTotals">
                                <thead class="table-light"><tr><th>Moment</th><th class="text-end">Shown</th><th class="text-end">Could not show</th><th class="text-end">Shown rate</th></tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">Who catches them</h5>
                        <p class="sub mb-2">Runs that ended caught, by the chaser or hazard that got them.</p>
                        <div id="gsCaught" class="chart-sm"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-dark mb-1">Levels</h5>
                <p class="sub mb-2">How runs on each level ended in the period. A low "cleared" share is where players get stuck.</p>
                <div id="gsLevels" class="chart-sm"></div>
                <div class="table-responsive mt-2" style="max-height: 24rem;">
                    <table class="table table-sm table-hover mb-0" id="gsLevelTable">
                        <thead class="table-light"><tr><th>Level</th><th>Map</th><th class="text-end">Runs</th><th class="text-end">Cleared</th><th class="text-end">Caught</th><th class="text-end">Quit</th><th class="text-end">Cleared %</th><th class="text-end">Avg score</th><th class="text-end">Avg time</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">How far everyone has got</h5>
                        <p class="sub mb-2">Players by the furthest level they have reached (all time).</p>
                        <div id="gsFurthest" class="chart-sm"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1">App versions</h5>
                        <p class="sub mb-2">The version each player who played in the period last opened.</p>
                        <div id="gsVersions" class="chart-sm"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Every run --}}
        <div class="card" id="gsRunsCard">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Runs</h4>
                        <p class="text-secondary mb-0 small">Every run, as the app reported it when it ended.</p>
                    </div>
                    <a href="{{ route('games-tupad-runs.export') }}" class="btn btn-outline-success" id="gsExport"><i class="bx bx-download me-1"></i>Export CSV</a>
                </div>

                <div class="filters row g-2 mb-3" id="gsFilters">
                    @if ($player)
                        <input type="hidden" data-filter="player" value="{{ $player->remotePlayerId }}">
                        <div class="col-12">
                            <span class="chip">Only {{ $player->username ?: 'Player #' . $player->remotePlayerId }}
                                <a href="{{ route('games-tupad-usage.index') }}" class="ms-1 text-secondary" title="Show everyone"><i class="bx bx-x"></i></a></span>
                        </div>
                    @endif
                    <div class="col-md-4 col-xl-3">
                        <label class="form-label" for="fSearch">Player</label>
                        <input type="text" class="form-control" id="fSearch" data-filter="searchFilter" placeholder="Name, email or player ID">
                    </div>
                    <div class="col-6 col-md-4 col-xl-1">
                        <label class="form-label" for="fLevel">Level</label>
                        <input type="number" min="1" class="form-control" id="fLevel" data-filter="level" placeholder="Any">
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fMap">Map</label>
                        <select class="form-select" id="fMap" data-filter="map">
                            <option value="">Any</option>
                            @foreach ($maps as $map)
                                <option value="{{ $map }}">{{ TupadController::mapLabel($map) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fResult">Result</label>
                        <select class="form-select" id="fResult" data-filter="result">
                            <option value="">Any</option>
                            @foreach (\App\Models\GameRun::RESULTS as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fCaught">Caught by</label>
                        <select class="form-select" id="fCaught" data-filter="caughtBy">
                            <option value="">Any</option>
                            @foreach ($chasers as $chaser)
                                <option value="{{ $chaser }}">{{ TupadController::mapLabel($chaser) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-4 col-xl-2">
                        <label class="form-label" for="fFlagged">Impossible scores</label>
                        <select class="form-select" id="fFlagged" data-filter="flagged">
                            <option value="exclude" @selected($flagged === 'exclude')>Leave out</option>
                            <option value="include" @selected($flagged === 'include')>Include</option>
                            <option value="only" @selected($flagged === 'only')>Only those</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fFrom">From</label>
                        <input type="date" class="form-control" id="fFrom" data-filter="dateFrom">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fTo">To</label>
                        <input type="date" class="form-control" id="fTo" data-filter="dateTo">
                    </div>
                    <div class="col-md-3 col-xl-2 d-flex align-items-end">
                        <button type="button" class="btn btn-outline-secondary w-100" id="gsClear"><i class="bx bx-x me-1"></i>Clear</button>
                    </div>
                </div>

                <div class="table-responsive">
                    <table id="gsRuns" class="table table-hover align-middle nowrap w-100">
                        <thead class="table-light">
                            <tr>
                                <th>Ended</th>
                                <th>Player</th>
                                <th>Level</th>
                                <th>Result</th>
                                <th>Score</th>
                                <th>Trash</th>
                                <th>Money</th>
                                <th>Time</th>
                                <th>App</th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/datatables.net/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-bs4/js/dataTables.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-responsive/js/dataTables.responsive.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-responsive-bs4/js/responsive.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('games.salpakan._script-helpers')

    // ---------------------------------------------------------------- charts
    const COLORS = { orange: '#ff7a1a', blue: '#556ee6', green: '#34c38f', yellow: '#f1b44c', red: '#f46a6a', grey: '#74788d', teal: '#50a5f1' };
    const PLACEMENT_COLORS = { app_open: COLORS.blue, run_start: COLORS.green, death: COLORS.red, next_level: COLORS.yellow };
    const charts = {};
    const draw = (id, options) => {
        if (charts[id]) { charts[id].destroy(); }
        const el = document.getElementById(id);
        el.innerHTML = '';
        el.classList.remove('chart-empty');
        charts[id] = new ApexCharts(el, options);
        charts[id].render();
    };
    const empty = (id, text) => {
        if (charts[id]) { charts[id].destroy(); delete charts[id]; }
        const el = document.getElementById(id);
        el.classList.add('chart-empty');
        el.textContent = text;
    };

    const loadCharts = () => {
        $.getJSON(@json(route('games-tupad-usage.charts')), { dateFrom: $('#cFrom').val(), dateTo: $('#cTo').val() })
            .done((r) => {
                const labels = r.days.map((d) => d.date);
                draw('gsDaily', {
                    chart: { height: 340, type: 'line', toolbar: { show: false }, zoom: { enabled: false } },
                    series: [
                        { name: 'Players', type: 'column', data: r.days.map((d) => d.players) },
                        { name: 'New players', type: 'column', data: r.days.map((d) => d.newPlayers) },
                        { name: 'Runs', type: 'line', data: r.days.map((d) => d.runs) },
                        { name: 'Minutes played', type: 'line', data: r.days.map((d) => d.minutes) }
                    ],
                    labels: labels,
                    xaxis: { type: 'category', tickAmount: Math.min(15, labels.length), labels: { rotate: -45 } },
                    stroke: { width: [0, 0, 3, 2], curve: 'smooth', dashArray: [0, 0, 0, 4] },
                    plotOptions: { bar: { columnWidth: '65%', borderRadius: 2 } },
                    yaxis: [
                        { seriesName: 'Players', title: { text: 'Players' }, min: 0, forceNiceScale: true },
                        { seriesName: 'Players', show: false },
                        { seriesName: 'Runs', opposite: true, title: { text: 'Runs' }, min: 0 },
                        { seriesName: 'Minutes played', show: false, min: 0 }
                    ],
                    tooltip: { shared: true, intersect: false },
                    colors: [COLORS.orange, COLORS.green, COLORS.blue, COLORS.grey],
                    legend: { position: 'top' }
                });

                const adSeries = Object.keys(r.adsByDay).map((p) => ({ name: r.adTotals[p].label, data: r.adsByDay[p] }));
                const anyAds = adSeries.some((s) => s.data.some((v) => v > 0));
                if (anyAds) {
                    draw('gsAds', {
                        chart: { height: 280, type: 'bar', stacked: true, toolbar: { show: false } },
                        series: adSeries, labels: labels,
                        xaxis: { type: 'category', tickAmount: Math.min(15, labels.length), labels: { rotate: -45 } },
                        plotOptions: { bar: { columnWidth: '65%', borderRadius: 2 } },
                        dataLabels: { enabled: false },
                        colors: Object.keys(r.adsByDay).map((p) => PLACEMENT_COLORS[p] || COLORS.grey),
                        legend: { position: 'top' }
                    });
                } else {
                    empty('gsAds', 'No ads shown in this period.');
                }
                $('#gsAdTotals tbody').html(Object.values(r.adTotals).map((a) => {
                    const tries = a.shown + a.failed;
                    return '<tr><td class="text-dark">' + esc(a.label) + '</td><td class="text-end text-dark">' + num(a.shown) + '</td><td class="text-end text-dark">' + num(a.failed) + '</td><td class="text-end text-dark">'
                        + (tries ? Math.round(a.shown / tries * 100) + '%' : '—') + '</td></tr>';
                }).join(''));

                if (r.caughtBy.length) {
                    draw('gsCaught', {
                        chart: { height: 300, type: 'donut' },
                        series: r.caughtBy.map((c) => c.runs), labels: r.caughtBy.map((c) => c.label),
                        legend: { position: 'bottom' },
                        colors: [COLORS.red, COLORS.orange, COLORS.yellow, COLORS.blue, COLORS.teal, COLORS.green, COLORS.grey, '#9b59b6', '#16a085', '#e84393', '#2d3436', '#fdcb6e']
                    });
                } else {
                    empty('gsCaught', 'No one caught in this period.');
                }

                if (r.levels.length) {
                    draw('gsLevels', {
                        chart: { height: 300, type: 'bar', stacked: true, toolbar: { show: false } },
                        series: [
                            { name: 'Cleared', data: r.levels.map((l) => l.cleared) },
                            { name: 'Caught', data: r.levels.map((l) => l.caught) },
                            { name: 'Quit', data: r.levels.map((l) => l.quit) }
                        ],
                        xaxis: { categories: r.levels.map((l) => 'Level ' + l.level), labels: { rotate: -45 } },
                        plotOptions: { bar: { columnWidth: '60%', borderRadius: 2 } },
                        dataLabels: { enabled: false },
                        colors: [COLORS.green, COLORS.red, COLORS.grey],
                        legend: { position: 'top' }
                    });
                } else {
                    empty('gsLevels', 'No runs in this period.');
                }
                $('#gsLevelTable tbody').html(r.levels.length ? r.levels.map((l) => '<tr><td class="text-dark fw-semibold">' + l.level + '</td><td class="text-dark">' + esc(l.map || '—')
                    + '</td><td class="text-end text-dark">' + num(l.runs) + '</td><td class="text-end ok">' + num(l.cleared) + '</td><td class="text-end bad">' + num(l.caught)
                    + '</td><td class="text-end text-dark">' + num(l.quit) + '</td><td class="text-end text-dark fw-semibold">' + l.clearRate + '%</td><td class="text-end text-dark">' + num(l.avgScore)
                    + '</td><td class="text-end text-dark">' + esc(l.avgTime) + '</td></tr>').join('')
                    : '<tr><td colspan="9" class="text-center text-secondary py-3">No runs in this period.</td></tr>');

                if (r.furthest.length) {
                    draw('gsFurthest', {
                        chart: { height: 280, type: 'bar', toolbar: { show: false } },
                        series: [{ name: 'Players', data: r.furthest.map((f) => f.players) }],
                        xaxis: { categories: r.furthest.map((f) => f.level), title: { text: 'Furthest level' } },
                        plotOptions: { bar: { columnWidth: '60%', borderRadius: 3 } },
                        dataLabels: { enabled: false },
                        colors: [COLORS.orange]
                    });
                } else {
                    empty('gsFurthest', 'No one has finished a run yet.');
                }

                if (r.versions.length) {
                    draw('gsVersions', {
                        chart: { height: 280, type: 'donut' },
                        series: r.versions.map((v) => v.players), labels: r.versions.map((v) => v.label),
                        legend: { position: 'bottom' },
                        colors: [COLORS.blue, COLORS.green, COLORS.orange, COLORS.yellow, COLORS.teal, COLORS.grey, COLORS.red]
                    });
                } else {
                    empty('gsVersions', 'No one played in this period.');
                }
            })
            .fail((xhr) => fail(xhr, 'The charts could not be loaded.'));
    };
    $('#cFrom, #cTo').on('change', loadCharts);
    $('#gsPeriod [data-days]').on('click', function () {
        const days = Number($(this).data('days'));
        const to = new Date();
        const from = new Date(to.getTime() - (days - 1) * 86400000);
        const ymd = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        $('#cFrom').val(ymd(from));
        $('#cTo').val(ymd(to));
        loadCharts();
    });
    loadCharts();

    // ---------------------------------------------------------------- runs
    const $filters = $('#gsFilters');
    const exportBase = @json(route('games-tupad-runs.export'));
    const RESULT_BADGES = { cleared: 'bg-success', died: 'bg-danger', quit: 'bg-secondary' };

    const table = $('#gsRuns').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        searching: false,
        order: [[0, 'desc']],
        pageLength: 25,
        ajax: {
            url: @json(route('games-tupad-runs.data')),
            data: (d) => Object.assign(d, filterValues($filters)),
            error: () => toastr.error('The runs could not be loaded.', 'Error!')
        },
        columns: [
            { data: 'endedFormatted', name: 'games_runs.endedAt', render: (d) => d ? '<span class="text-dark">' + esc(d) + '</span>' : dash },
            { data: 'playerName', name: 'p.username', render: (d, t, row) => {
                const label = esc(d || 'Player #' + row.remotePlayerId);
                return (row.showUrl ? '<a href="' + esc(row.showUrl) + '" class="fw-semibold text-dark">' + label + '</a>' : '<span class="text-dark">' + label + '</span>')
                    + '<div class="sub">#' + esc(row.remotePlayerId) + (row.characterLabel ? ' · ' + esc(row.characterLabel) : '') + '</div>';
            } },
            { data: 'level', name: 'games_runs.level', render: (d, t, row) => '<span class="text-dark fw-semibold">' + num(d) + '</span>' + (row.mapLabel ? '<div class="sub">' + esc(row.mapLabel) + '</div>' : '') },
            { data: 'result', name: 'games_runs.result', render: (d, t, row) => '<span class="badge ' + (RESULT_BADGES[d] || 'bg-secondary') + '">' + esc(row.resultLabel) + '</span>'
                + (d === 'died' && row.caughtByLabel ? '<div class="sub">by ' + esc(row.caughtByLabel) + '</div>' : '')
                + (row.isFlagged ? ' <span class="badge bg-warning text-dark" title="Too big for the time the run lasted">Flagged</span>' : '') },
            { data: 'score', name: 'games_runs.score', render: (d) => '<span class="text-dark fw-semibold">' + num(d) + '</span>' },
            { data: 'trash', name: 'games_runs.trash', render: (d) => '<span class="text-dark">' + num(d) + '</span>' },
            { data: 'money', name: 'games_runs.money', render: (d) => '<span class="text-dark">₱' + num(d) + '</span>' },
            { data: 'timeLabel', name: 'games_runs.seconds', render: (d) => '<span class="text-dark">' + esc(d) + '</span>' },
            { data: 'appVersion', name: 'games_runs.appVersion', render: (d, t, row) => (d ? '<span class="text-dark">v' + esc(d) + '</span>' : dash) + (row.platform ? '<div class="sub">' + esc(row.platform) + '</div>' : '') }
        ]
    });

    const reload = () => {
        table.ajax.reload();
        $('#gsExport').attr('href', exportBase + '?' + $.param(filterValues($filters)));
    };
    $('#gsExport').attr('href', exportBase + '?' + $.param(filterValues($filters)));
    let timer = null;
    $('#fSearch, #fLevel').on('keyup', () => { clearTimeout(timer); timer = setTimeout(reload, 400); });
    $filters.find('select, input[type=date], input[type=number]').on('change', reload);
    $('#gsClear').on('click', () => { $filters.find('input:not([type=hidden]), select').val(''); $('#fFlagged').val('exclude'); reload(); });
});
</script>
@endsection
