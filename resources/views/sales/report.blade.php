@extends('layouts.master')

@php
    use App\Models\SalesOrder;
    use App\Services\Sales\SalesLedger;
    $r = $report;
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $unit = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month'][$r['group']];
    $hasSales = $kpis['orders'] > 0;
    $maxOf = fn (array $rows, string $key = 'php') => max(1, ...array_map(fn ($x) => (float) $x[$key], $rows ?: [['php' => 0, 'n' => 0]]));
    $statusN = array_sum(array_column(array_filter($r['byStatus'], fn ($s) => empty($s['ignored'])), 'n'));
@endphp

@section('title') Sales report · Sales &amp; Orders @endsection

@section('css')
@include('sales._styles')
<link href="{{ asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
<style>
    #so .axc-tile { background: var(--bs-body-bg); border-color: var(--bs-border-color); }
    #so .chart-card { border: 1px solid var(--bs-border-color); border-radius: .75rem; padding: 1rem; height: 100%; }
    #so .axc-table-wrap { display: none; }
    #so .is-table .axc-table-wrap { display: block; }
    #so .is-table .axc-chart, #so .is-table .axc-meters { display: none; }
    #so .axc-meter-fill.is-hue { background: #2370cd; }
    #so .axc-meter-name i { margin-right: .3rem; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Sales &amp; Orders @endslot
        @slot('title') Report @endslot
    @endcomponent

    <div id="so" class="axc">
        @include('sales._flash')

        <div class="card">
            <div class="card-body">
                @include('sales._head', ['tab' => 'report'])
                <p class="text-secondary small mb-3">Paid sales of every business, in pesos (less what was sent back of a sale refunded in part), for the filters below{{ $f['tests'] ? ', tests included' : ' (tests left out)' }}. By {{ strtolower($unit) }}, Philippine time, {{ $f['by'] === 'paid' ? 'by when they were paid' : 'by when they were ordered' }}. Each company keeps its colour in every chart. Every chart has a table view, and both exports take these filters.</p>

                @include('sales._filters', ['action' => route('sales-orders.report'), 'withSort' => false])

                <div class="axc-kpis">
                    <div class="axc-tile"><div class="axc-tile-label">Paid sales</div><div class="axc-tile-value">{{ $peso($kpis['sales']) }}</div><div class="axc-tile-note">{{ number_format($kpis['orders']) }} paid {{ $kpis['orders'] === 1 ? 'order' : 'orders' }}</div></div>
                    <div class="axc-tile"><div class="axc-tile-label">Average sale</div><div class="axc-tile-value">{{ $peso($kpis['average']) }}</div><div class="axc-tile-note">per paid order</div></div>
                    <div class="axc-tile"><div class="axc-tile-label">Need a person</div><div class="axc-tile-value">{{ number_format($kpis['review']) }}</div><div class="axc-tile-note">{{ $peso($kpis['reviewPhp']) }} waiting to be checked</div></div>
                    <div class="axc-tile"><div class="axc-tile-label">Waiting for payment</div><div class="axc-tile-value">{{ number_format($kpis['pending']) }}</div><div class="axc-tile-note">orders not paid yet</div></div>
                    <div class="axc-tile"><div class="axc-tile-label">Refunded</div><div class="axc-tile-value">{{ number_format($kpis['refunded']) }}</div><div class="axc-tile-note">{{ $peso($kpis['refundedPhp']) }} given back{{ $kpis['partlyRefunded'] ? ' · '.number_format($kpis['partlyRefunded']).' in part' : '' }}</div></div>
                </div>
                @if ($kpis['noPhp'])
                    <p class="sub mb-3"><i class="bx bx-info-circle me-1"></i>{{ $kpis['noPhp'] }} paid {{ $kpis['noPhp'] === 1 ? 'sale is' : 'sales are' }} in another currency with no peso value yet: counted in the orders, not in the pesos.</p>
                @endif

                <div class="row g-3">
                    {{-- Over time, by company --}}
                    <div class="col-12">
                        <div class="chart-card" id="cTime">
                            <div class="axc-card-head">
                                <div><h5 class="axc-card-title">Paid sales by {{ strtolower($unit) }}</h5><span class="axc-card-sub">Pesos, one colour per company</span></div>
                                <button type="button" class="axc-table-toggle js-table" aria-pressed="false">Show as table</button>
                            </div>
                            @if (! $hasSales)
                                <div class="axc-empty"><i class="bx bx-wallet"></i><p>No paid sales in this range</p><small>Try a longer range or fewer filters.</small></div>
                            @else
                                <div class="axc-chart" id="chTime"></div>
                                <div class="axc-table-wrap table-responsive" style="max-height: 24rem;">
                                    <table class="table table-sm axc-table mb-0">
                                        <thead><tr><th>{{ $unit }}</th>@foreach ($r['series'] as $s)<th class="text-end">{{ $s['name'] }}</th>@endforeach<th class="text-end">Total</th><th class="text-end">Paid orders</th></tr></thead>
                                        <tbody>
                                            @foreach ($r['periods'] as $i => $label)
                                                <tr><td>{{ $label }}</td>
                                                    @foreach ($r['series'] as $s)<td class="text-end">{{ $peso($s['data'][$i]) }}</td>@endforeach
                                                    <td class="text-end">{{ $peso(array_sum(array_map(fn ($s) => $s['data'][$i], $r['series']))) }}</td>
                                                    <td class="text-end">{{ number_format($r['orders'][$i]) }}</td></tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Orders over time (one measure, one hue) --}}
                    <div class="col-xl-6">
                        <div class="chart-card" id="cOrders">
                            <div class="axc-card-head">
                                <div><h5 class="axc-card-title">Paid orders by {{ strtolower($unit) }}</h5><span class="axc-card-sub">Every company together</span></div>
                                <button type="button" class="axc-table-toggle js-table" aria-pressed="false">Show as table</button>
                            </div>
                            @if (! $hasSales)
                                <div class="axc-empty"><i class="bx bx-receipt"></i><p>No paid orders in this range</p></div>
                            @else
                                <div class="axc-chart" id="chOrders"></div>
                                <div class="axc-table-wrap table-responsive" style="max-height: 20rem;">
                                    <table class="table table-sm axc-table mb-0">
                                        <thead><tr><th>{{ $unit }}</th><th class="text-end">Paid orders</th></tr></thead>
                                        <tbody>@foreach ($r['periods'] as $i => $label)<tr><td>{{ $label }}</td><td class="text-end">{{ number_format($r['orders'][$i]) }}</td></tr>@endforeach</tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- By company --}}
                    <div class="col-xl-6">
                        <div class="chart-card" id="cCompany">
                            <div class="axc-card-head">
                                <div><h5 class="axc-card-title">By company</h5><span class="axc-card-sub">Paid sales in pesos</span></div>
                                <button type="button" class="axc-table-toggle js-table" aria-pressed="false">Show as table</button>
                            </div>
                            @if (! $r['byCompany'])
                                <div class="axc-empty"><i class="bx bx-bar-chart-alt-2"></i><p>No paid sales in this range</p></div>
                            @else
                                <div class="axc-chart" id="chCompany"></div>
                                <div class="axc-table-wrap">
                                    <table class="table table-sm axc-table mb-0">
                                        <thead><tr><th>Company</th><th class="text-end">Paid sales</th><th class="text-end">Paid orders</th><th class="text-end">Share</th></tr></thead>
                                        <tbody>@foreach ($r['byCompany'] as $c)<tr><td>{{ $c['label'] }}</td><td class="text-end">{{ $peso($c['php']) }}</td><td class="text-end">{{ number_format($c['n']) }}</td><td class="text-end">{{ $kpis['sales'] > 0 ? number_format($c['php'] / $kpis['sales'] * 100, 1) : '0' }}%</td></tr>@endforeach</tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Meter lists: by item, by way of paying, through, by status --}}
                    @php
                        $meterCards = [
                            ['id' => 'cItems', 'title' => 'Best-selling items', 'sub' => 'Paid sales in pesos'.($r['productsMore'] ? ', the top 12 of '.(12 + $r['productsMore']) : ''), 'rows' => $r['byProduct'], 'name' => fn ($x) => $x['product'].' · '.($x['item'] ?: '—'), 'col' => 'Item', 'icon' => 'bx-package'],
                            ['id' => 'cMethods', 'title' => 'By way of paying', 'sub' => 'Paid sales in pesos', 'rows' => $r['byMethod'], 'name' => fn ($x) => $x['label'], 'col' => 'Paid with', 'icon' => 'bx-credit-card'],
                            ['id' => 'cChannels', 'title' => 'Sold through', 'sub' => 'Paid sales in pesos', 'rows' => $r['byChannel'], 'name' => fn ($x) => $x['label'], 'col' => 'Through', 'icon' => 'bx-store'],
                        ];
                    @endphp
                    @foreach ($meterCards as $card)
                        @php $max = $maxOf($card['rows']); @endphp
                        <div class="col-xl-6">
                            <div class="chart-card" id="{{ $card['id'] }}">
                                <div class="axc-card-head">
                                    <div><h5 class="axc-card-title">{{ $card['title'] }}</h5><span class="axc-card-sub">{{ $card['sub'] }}</span></div>
                                    <button type="button" class="axc-table-toggle js-table" aria-pressed="false">Show as table</button>
                                </div>
                                @if (! $card['rows'])
                                    <div class="axc-empty"><i class="bx {{ $card['icon'] }}"></i><p>No paid sales in this range</p></div>
                                @else
                                    <div class="axc-meters">
                                        @foreach ($card['rows'] as $x)
                                            <div class="axc-meter" title="{{ ($card['name'])($x) }}: {{ $peso($x['php']) }} · {{ number_format($x['n']) }} paid">
                                                <span class="axc-meter-name">{{ ($card['name'])($x) }}</span>
                                                <span class="axc-meter-track"><span class="axc-meter-fill is-hue" style="width: {{ max(1, round($x['php'] / $max * 100, 1)) }}%"></span></span>
                                                <span class="axc-meter-figure">{{ $peso($x['php']) }} <span class="text-secondary">· {{ number_format($x['n']) }}</span></span>
                                            </div>
                                        @endforeach
                                    </div>
                                    <div class="axc-table-wrap">
                                        <table class="table table-sm axc-table mb-0">
                                            <thead><tr><th>{{ $card['col'] }}</th>@if ($card['id'] === 'cItems')<th>Company</th>@endif<th class="text-end">Paid sales</th><th class="text-end">Paid orders</th></tr></thead>
                                            <tbody>@foreach ($card['rows'] as $x)<tr><td>{{ ($card['name'])($x) }}</td>@if ($card['id'] === 'cItems')<td>{{ $x['company'] }}</td>@endif<td class="text-end">{{ $peso($x['php']) }}</td><td class="text-end">{{ number_format($x['n']) }}</td></tr>@endforeach</tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endforeach

                    {{-- Every status (whatever the status filter) --}}
                    <div class="col-xl-6">
                        <div class="chart-card" id="cStatus">
                            <div class="axc-card-head">
                                <div><h5 class="axc-card-title">Every order by status</h5><span class="axc-card-sub">Orders, paid or not ({{ number_format($statusN) }}); the ignored ones on their own line, counted nowhere else</span></div>
                                <button type="button" class="axc-table-toggle js-table" aria-pressed="false">Show as table</button>
                            </div>
                            @if (! $statusN)
                                <div class="axc-empty"><i class="bx bx-list-check"></i><p>No orders in this range</p></div>
                            @else
                                @php $maxN = $maxOf($r['byStatus'], 'n'); @endphp
                                <div class="axc-meters">
                                    @foreach ($r['byStatus'] as $s)
                                        <a class="axc-meter text-decoration-none" href="{{ route('sales-orders.index', array_filter(array_replace($query, $s['query']), fn ($v) => $v !== null)) }}" title="Open the {{ strtolower($s['label']) }} orders">
                                            <span class="axc-meter-name"><i class="bx {{ $s['icon'] }}" aria-hidden="true"></i>{{ $s['label'] }}</span>
                                            <span class="axc-meter-track"><span class="axc-meter-fill is-hue" style="width: {{ $s['n'] ? max(1, round($s['n'] / $maxN * 100, 1)) : 0 }}%"></span></span>
                                            <span class="axc-meter-figure">{{ number_format($s['n']) }} <span class="text-secondary">· {{ $peso($s['php']) }}</span></span>
                                        </a>
                                    @endforeach
                                </div>
                                <div class="axc-table-wrap">
                                    <table class="table table-sm axc-table mb-0">
                                        <thead><tr><th>Status</th><th class="text-end">Orders</th><th class="text-end">Pesos</th></tr></thead>
                                        <tbody>@foreach ($r['byStatus'] as $s)<tr><td>{{ $s['label'] }}</td><td class="text-end">{{ number_format($s['n']) }}</td><td class="text-end">{{ $peso($s['php']) }}</td></tr>@endforeach</tbody>
                                    </table>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ asset('axis-charts/axis-charts.js') }}"></script>
<script>
$(function () {
    const R = @json($r);
    const peso = (v) => '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const pesoAxis = (v) => {
        const a = Math.abs(v);
        if (a >= 1e6) { return '₱' + (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M'; }
        if (a >= 1e3) { return '₱' + (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'k'; }
        return '₱' + Math.round(v).toLocaleString('en-PH');
    };
    const narrow = [{ breakpoint: 576, options: { chart: { height: 240 }, legend: { position: 'bottom' } } }];

    $('#fRange').on('change', function () { $('.js-custom').toggleClass('d-none', this.value !== 'custom'); });
    $('#soSync').on('submit', function () { $(this).find('button').prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Reading…'); });
    $('.js-table').on('click', function () {
        const $card = $(this).closest('.chart-card').toggleClass('is-table');
        const on = $card.hasClass('is-table');
        $(this).attr('aria-pressed', on ? 'true' : 'false').text(on ? 'Show as chart' : 'Show as table');
    });

    if (typeof AxisCharts === 'undefined' || !R.series.length) { return; }
    const keys = R.series.map((s) => s.key);
    const many = R.periods.length > 40;

    AxisCharts.render('#chTime', AxisCharts.base('bar', {
        chart: { stacked: true, height: 320 },
        series: R.series.map((s) => ({ name: s.name, data: s.data })),
        colors: AxisCharts.colorsFor(R.colorOrder, keys),
        plotOptions: { bar: { columnWidth: many ? '82%' : '60%', borderRadius: 3, borderRadiusWhenStacked: 'last' } },
        xaxis: { categories: R.periods, tickAmount: Math.min(R.periods.length, 10), labels: { rotate: 0, hideOverlappingLabels: true, trim: false } },
        yaxis: { labels: { formatter: pesoAxis } },
        legend: { show: keys.length >= 2 },
        tooltip: { shared: true, intersect: false, y: { formatter: (v) => peso(v) } },
        responsive: narrow
    }));

    // Counts a day are few and whole: bars, not a line that zigzags between them.
    AxisCharts.render('#chOrders', AxisCharts.base('bar', {
        chart: { height: 260 },
        series: [{ name: 'Paid orders', data: R.orders }],
        colors: [AxisCharts.palette.seq[500]],
        plotOptions: { bar: { columnWidth: many ? '82%' : '60%', borderRadius: 3 } },
        xaxis: { categories: R.periods, tickAmount: Math.min(R.periods.length, 6), labels: { rotate: 0, hideOverlappingLabels: true, trim: false } },
        yaxis: { labels: { formatter: (v) => AxisCharts.fmt(Math.round(v)) } },
        legend: { show: false },
        tooltip: { y: { formatter: (v) => Number(v).toLocaleString() + ' paid' } },
        responsive: narrow
    }));

    const rows = R.byCompany;
    if (rows.length) {
        AxisCharts.render('#chCompany', AxisCharts.base('bar', {
            chart: { height: Math.max(170, rows.length * 44 + 50) },
            series: [{ name: 'Paid sales', data: rows.map((c) => c.php) }],
            colors: AxisCharts.colorsFor(R.colorOrder, rows.map((c) => c.key)),
            plotOptions: { bar: { horizontal: true, distributed: true, barHeight: '62%', borderRadius: 3, dataLabels: { position: 'top' } } },
            dataLabels: { enabled: true, offsetX: 34, style: { colors: [AxisCharts.palette.ink], fontSize: '12px', fontWeight: 500 }, formatter: (v) => pesoAxis(v) },
            xaxis: { categories: rows.map((c) => c.label), labels: { formatter: (v) => pesoAxis(Math.round(v)) } },
            // The companies' names (the base formatter is for numbers and would show "-").
            // Room past the longest bar for its amount.
            yaxis: { max: (m) => m * 1.2, labels: { maxWidth: 140, formatter: (v) => String(v) } },
            grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } }, padding: { right: 48 } },
            legend: { show: false },
            tooltip: { shared: false, intersect: false, y: { formatter: (v, o) => peso(v) + ' · ' + rows[o.dataPointIndex].n.toLocaleString() + ' paid' } }
        }));
    }
});
</script>
@endsection
