@extends('layouts.master')

@section('title') Visitor behavior @endsection

@section('content')
@include('resortGuruAdmin.behavior._head')

@php
    $I = \App\Support\RgInsights::class;
    $d = $res['data'] ?? null;
    $score = fn ($s) => $s >= 70 ? '#34c38f' : ($s >= 45 ? '#f1b44c' : '#f46a6a');
    $q = fn ($extra = []) => array_filter(['range' => request('range'), 'from' => request('from'), 'to' => request('to')]) + $extra;
@endphp

@if($d)
    @php $k = $d['kpis']; $p = $d['previous']; @endphp
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Visitors', 'value' => number_format($k['visitors']), 'delta' => $I::delta($k['visitors'], $p['visitors']),
                'sub' => number_format($k['new_visitors']) . ' new · ' . number_format($k['returning_visitors']) . ' returning', 'help' => 'Different browsers. A visitor is a random id kept in the browser, so one person on a phone and a laptop counts twice.'])
        </div>
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Visits', 'value' => number_format($k['sessions']), 'delta' => $I::delta($k['sessions'], $p['sessions']),
                'sub' => $k['pages_per_session'] . ' pages a visit', 'help' => 'A visit ends after 30 minutes without activity.'])
        </div>
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Page views', 'value' => number_format($k['views']), 'delta' => $I::delta($k['views'], $p['views']),
                'sub' => $k['engaged_hours'] . ' hours of reading in all'])
        </div>
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Time on a page', 'value' => $I::dur($k['avg_view_s']), 'delta' => $I::delta($k['avg_view_s'], $p['avg_view_s']),
                'sub' => $I::dur($k['avg_session_s']) . ' a visit', 'help' => 'Engaged time: the tab was in front and the visitor scrolled, moved, typed or tapped in the last 30 seconds (or a video was playing).'])
        </div>
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Scroll depth', 'value' => round($k['avg_scroll']) . '%', 'delta' => $I::delta($k['avg_scroll'], $p['avg_scroll']),
                'sub' => $k['read_rate'] . '% of views were read', 'help' => 'How far down the page people got, on average. Read = 30+ seconds and half the page or more.'])
        </div>
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Bounce rate', 'value' => $k['bounce_rate'] . '%', 'delta' => $I::delta($k['bounce_rate'], $p['bounce_rate'], true),
                'sub' => 'one page, under 10 seconds', 'help' => 'Visits of one page with under 10 engaged seconds. Lower is better.'])
        </div>
        <div class="col-6 col-md-4 col-xl">
            @include('resortGuruAdmin.behavior._kpi', ['label' => 'Interest', 'value' => $k['interest'] . ' / 100', 'delta' => $I::delta($k['interest'], $p['interest']),
                'sub' => '<a href="' . route('resort-guru-behavior.live') . '"><span class="badge bg-success">' . number_format($d['live']) . ' on the site now</span></a>', 'help' => 'Interest score: engaged time (45%, full marks at 60 s), scroll depth (35%) and read rate (20%).'])
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-8">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">Visitors and page views</h5>
                <p class="bh-help mb-2">Per day, with the average engaged time on a page.</p>
                <div id="bhDaily" style="min-height:300px"></div>
            </div></div>
        </div>
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">Where visits come from</h5>
                <p class="bh-help mb-2">The first page of each visit: search, social, AI assistants, other sites or direct.</p>
                <div id="bhChannels" style="min-height:280px"></div>
            </div></div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-7">
            <div class="card h-100 mb-0"><div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h5 class="card-title mb-0">Most viewed pages</h5>
                    <a href="{{ route('resort-guru-behavior.pages', $q()) }}" class="btn btn-sm btn-light">All pages</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm bh-table mb-0">
                        <thead class="table-light"><tr><th>Page</th><th class="text-end">Views</th><th class="text-end">Time</th><th style="width:110px">Scroll</th><th class="text-center">Interest</th><th></th></tr></thead>
                        <tbody>
                        @forelse($d['top_pages'] as $r)
                            <tr>
                                <td style="max-width:340px">
                                    <a href="{{ route('resort-guru-behavior.page', $q(['path' => $r['path']])) }}" class="bh-title d-block text-truncate">{{ $r['title'] ?: $r['path'] }}</a>
                                    <div class="bh-path text-truncate">{{ $r['path'] }}</div>
                                </td>
                                <td class="text-end">{{ number_format($r['views']) }}</td>
                                <td class="text-end">{{ $I::dur($r['avg_s']) }}</td>
                                <td><div class="d-flex align-items-center gap-2"><div class="bh-bar flex-grow-1"><span style="width:{{ $r['avg_scroll'] }}%"></span></div><span class="bh-muted">{{ round($r['avg_scroll']) }}%</span></div></td>
                                <td class="text-center"><span class="bh-score" style="background:{{ $score($r['interest']) }}">{{ $r['interest'] }}</span></td>
                                <td class="text-end"><a href="{{ route('resort-guru-behavior.heatmap', $q(['path' => $r['path']])) }}" class="btn btn-sm btn-light" title="Heatmap"><i class="bx bx-target-lock"></i></a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-muted">No page views in these dates yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div></div>
        </div>
        <div class="col-xl-5">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">Sources</h5>
                <div class="table-responsive">
                    <table class="table table-sm bh-table mb-0">
                        <thead class="table-light"><tr><th>Source</th><th class="text-end">Visits</th><th class="text-end">Time</th><th class="text-end">Pages</th><th class="text-end">Bounce</th></tr></thead>
                        <tbody>
                        @forelse(array_slice($d['sources'], 0, 12) as $s)
                            <tr>
                                <td><a href="{{ route('resort-guru-behavior.visits', $q(['source' => $s['source']])) }}">{{ $s['name'] ? ucfirst($s['name']) : ($I::SOURCE_LABELS[$s['source']] ?? ucfirst($s['source'])) }}</a>
                                    <div class="bh-muted">{{ $I::SOURCE_LABELS[$s['source']] ?? $s['source'] }}</div></td>
                                <td class="text-end">{{ number_format($s['sessions']) }} <span class="bh-muted">{{ $s['share'] }}%</span></td>
                                <td class="text-end">{{ $I::dur($s['avg_s']) }}</td>
                                <td class="text-end">{{ $s['pages'] }}</td>
                                <td class="text-end">{{ $s['bounce'] }}%</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-muted">No visits yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div></div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-7">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">When they visit</h5>
                <p class="bh-help mb-2">Page views by day of the week and hour, Philippine time. Darker is busier.</p>
                @php
                    $hours = $d['hours']; $max = max(1, max(array_map('max', $hours)));
                    $dows = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
                @endphp
                <div class="table-responsive">
                    <table class="mb-0" style="border-collapse:separate;border-spacing:2px;width:100%;font-size:.7rem">
                        <tr><td></td>@for($h = 0; $h < 24; $h++)<td class="text-center bh-muted" style="font-size:.65rem">{{ $h % 3 === 0 ? ($h === 0 ? '12a' : ($h < 12 ? $h . 'a' : ($h === 12 ? '12p' : ($h - 12) . 'p'))) : '' }}</td>@endfor</tr>
                        @foreach([1, 2, 3, 4, 5, 6, 0] as $dw)
                            <tr>
                                <td class="bh-muted pe-1" style="width:32px">{{ $dows[$dw] }}</td>
                                @for($h = 0; $h < 24; $h++)
                                    @php $v = $hours[$dw][$h] ?? 0; $a = $v ? 0.12 + 0.88 * $v / $max : 0; @endphp
                                    <td title="{{ $dows[$dw] }} {{ $h }}:00 · {{ $v }} views" style="height:20px;border-radius:3px;background:{{ $v ? 'rgba(85,110,230,' . round($a, 2) . ')' : '#f3f4f8' }}"></td>
                                @endfor
                            </tr>
                        @endforeach
                    </table>
                </div>
            </div></div>
        </div>
        <div class="col-xl-5">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">Devices, browsers and countries</h5>
                <div class="row g-3">
                    @foreach([['Devices', $d['devices']], ['Browsers', $d['browsers']], ['Countries', $d['countries']], ['Systems', $d['os']]] as [$title, $rows])
                        <div class="col-sm-6">
                            <div class="bh-kpi__label mb-1">{{ $title }}</div>
                            @forelse(array_slice($rows, 0, 6) as $r)
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <span style="width:96px" class="text-truncate small">{{ $r['k'] ? ucfirst($r['k']) : 'Unknown' }}</span>
                                    <div class="bh-bar flex-grow-1"><span style="width:{{ $r['share'] }}%"></span></div>
                                    <span class="bh-muted" style="width:40px;text-align:right">{{ round($r['share']) }}%</span>
                                </div>
                            @empty
                                <div class="bh-muted">No data yet.</div>
                            @endforelse
                        </div>
                    @endforeach
                </div>
                <p class="bh-help mt-2 mb-0">Countries come from the hosting edge (Cloudflare) and show only on the live site.</p>
            </div></div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">Kinds of pages</h5>
                <table class="table table-sm bh-table mb-0">
                    <thead class="table-light"><tr><th>Pages</th><th class="text-end">Views</th><th class="text-end">Time</th><th class="text-center">Interest</th></tr></thead>
                    <tbody>
                    @forelse($d['page_types'] as $t)
                        <tr>
                            <td><a href="{{ route('resort-guru-behavior.pages', $q(['type' => $t['type']])) }}">{{ $I::TYPE_LABELS[$t['type']] ?? $t['type'] }}</a></td>
                            <td class="text-end">{{ number_format($t['views']) }}</td>
                            <td class="text-end">{{ $I::dur($t['avg_s']) }}</td>
                            <td class="text-center"><span class="bh-score" style="background:{{ $score($t['interest']) }}">{{ $t['interest'] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">No data yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div></div>
        </div>
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">First pages of a visit</h5>
                <table class="table table-sm bh-table mb-0">
                    <thead class="table-light"><tr><th>Landing page</th><th class="text-end">Visits</th><th class="text-end">Bounce</th></tr></thead>
                    <tbody>
                    @forelse($d['landing'] as $l)
                        <tr>
                            <td style="max-width:220px"><a class="bh-path d-block text-truncate" href="{{ route('resort-guru-behavior.page', $q(['path' => $l['path']])) }}">{{ $l['path'] }}</a></td>
                            <td class="text-end">{{ number_format($l['sessions']) }}</td>
                            <td class="text-end">{{ $l['bounce'] }}%</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-muted">No visits yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div></div>
        </div>
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h5 class="card-title mb-0">What they did</h5>
                    <a href="{{ route('resort-guru-behavior.actions', $q()) }}" class="btn btn-sm btn-light">All actions</a>
                </div>
                <table class="table table-sm bh-table mb-0">
                    <thead class="table-light"><tr><th>Action</th><th class="text-end">Times</th><th class="text-end">Visits</th></tr></thead>
                    <tbody>
                    @forelse($d['events'] as $e)
                        <tr>
                            <td>{{ $I::EVENT_LABELS[$e['name']] ?? $e['name'] }}</td>
                            <td class="text-end">{{ number_format($e['n']) }}</td>
                            <td class="text-end"><a href="{{ route('resort-guru-behavior.visits', $q(['event' => $e['name']])) }}">{{ number_format($e['sessions']) }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="text-muted">No actions yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div></div>
        </div>
    </div>
@endif
@endsection

@section('script')
@if($d ?? null)
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script>
(function () {
    var days = @json($d['days']);
    new ApexCharts(document.getElementById('bhDaily'), {
        chart: { type: 'line', height: 300, toolbar: { show: false }, fontFamily: 'inherit' },
        series: [
            { name: 'Visitors', type: 'column', data: days.map(function (r) { return r.visitors; }) },
            { name: 'Page views', type: 'line', data: days.map(function (r) { return r.views; }) },
            { name: 'Seconds on a page', type: 'line', data: days.map(function (r) { return Math.round(r.avg_s); }) }
        ],
        colors: ['#a5b4fc', '#556ee6', '#f1b44c'],
        stroke: { width: [0, 3, 2], curve: 'smooth', dashArray: [0, 0, 4] },
        plotOptions: { bar: { columnWidth: '55%', borderRadius: 2 } },
        xaxis: { categories: days.map(function (r) { return r.d.slice(5); }), labels: { rotate: 0, hideOverlappingLabels: true } },
        yaxis: [
            { seriesName: 'Visitors', title: { text: 'Visitors and views' }, min: 0, forceNiceScale: true },
            { seriesName: 'Visitors', show: false },
            { opposite: true, title: { text: 'Seconds' }, min: 0 }
        ],
        legend: { position: 'top' },
        dataLabels: { enabled: false },
        tooltip: { shared: true }
    }).render();

    var ch = @json($d['channels']), labels = @json(\App\Support\RgInsights::SOURCE_LABELS);
    new ApexCharts(document.getElementById('bhChannels'), {
        chart: { type: 'donut', height: 280, fontFamily: 'inherit' },
        series: ch.map(function (r) { return r.sessions; }),
        labels: ch.map(function (r) { return labels[r.source] || r.source; }),
        colors: ['#556ee6', '#34c38f', '#f1b44c', '#50a5f1', '#f46a6a', '#9b7bd6', '#74788d', '#e83e8c', '#20c997'],
        legend: { position: 'bottom' },
        dataLabels: { enabled: false },
        noData: { text: 'No visits yet' },
        plotOptions: { pie: { donut: { size: '62%', labels: { show: true, total: { show: true, label: 'Visits' } } } } }
    }).render();
})();
</script>
@endif
@endsection
