@extends('layouts.master')

@section('title') Visitor behavior: {{ $path }} · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $I = \App\Modules\SeoManager\Services\Behavior\SiteBehavior::class;
    $d = $res['data'] ?? null;
    $score = fn ($s) => $s >= 70 ? '#34c38f' : ($s >= 45 ? '#f1b44c' : '#f46a6a');
@endphp

@if($d)
    @php $k = $d['kpis']; @endphp
    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="min-w-0">
                <a href="{{ route('seo.behavior.pages', $keep) }}" class="bh-muted"><i class="bx bx-arrow-back"></i> All pages</a>
                <h4 class="mb-1 mt-1">{{ $d['title'] ?: $path }}</h4>
                <div class="d-flex gap-2 align-items-center flex-wrap"><span class="bh-path">{{ $path }}</span>@if($d['type'])<span class="bh-chip">{{ $I::typeLabel($d['type'], $isTg) }}</span>@endif</div>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="{{ route('seo.behavior.heatmap', $keep + ['path' => $path]) }}" class="btn btn-primary"><i class="bx bx-target-lock me-1"></i>Heatmaps</a>
                <a href="{{ route('seo.behavior.visits', $keep + ['path' => $path]) }}" class="btn btn-light"><i class="bx bx-walk me-1"></i>Visits that saw it</a>
                <a href="{{ $siteUrl . $path }}" target="_blank" rel="noopener" class="btn btn-light"><i class="bx bx-link-external me-1"></i>Open the page</a>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        @foreach([
            ['Views', number_format($k['views']), number_format($k['visitors']) . ' visitors', null],
            ['Time on the page', $I::dur($k['avg_s']), 'engaged time, on average', 'Engaged time: the tab was in front and the visitor was active in the last 30 seconds.'],
            ['Scroll depth', round($k['avg_scroll']) . '%', $k['read_rate'] . '% read it', 'Read = 30+ seconds and half the page or more.'],
            ['First page of a visit', number_format($k['entries']), $k['bounce_rate'] . '% of those left at once', 'Bounce: the visit was this page only, under 10 seconds.'],
            ['Exit rate', $k['exit_rate'] . '%', 'of views ended the visit here', null],
            ['Clicks a view', $k['clicks_per_view'], $k['avg_load_ms'] ? 'loads in ' . number_format($k['avg_load_ms'] / 1000, 1) . ' s' : '', null],
            ['Interest', $k['interest'] . ' / 100', '<span class="bh-score" style="background:' . $score($k['interest']) . '">' . ($k['interest'] >= 70 ? 'High' : ($k['interest'] >= 45 ? 'Fair' : 'Low')) . '</span>', 'Engaged time (45%, full marks at 60 s), scroll depth (35%) and read rate (20%).'],
        ] as [$label, $value, $sub, $help])
            <div class="col-6 col-md-4 col-xl">@include('seo::behavior._kpi', compact('label', 'value', 'sub', 'help'))</div>
        @endforeach
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-7">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">Views and time per day</h5>
                <div id="bhPageDaily" style="min-height:280px"></div>
            </div></div>
        </div>
        <div class="col-xl-5">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">How far down people got</h5>
                <p class="bh-help mb-2">The share of views that saw each point of the page. The steeper the drop, the more people stopped there.</p>
                <div id="bhReach" style="min-height:260px"></div>
            </div></div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-6">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">What they read</h5>
                <p class="bh-help mb-2">Each section by its heading: seconds spent on it on average (while it was in the middle of the screen) and the share of views that got to it. {{ number_format($d['sections']['views']) }} views measured.</p>
                @php $maxS = max(1, max(array_column($d['sections']['rows'] ?: [['avg_s' => 1]], 'avg_s'))); @endphp
                <div class="table-responsive">
                    <table class="table table-sm bh-table mb-0">
                        <thead class="table-light"><tr><th>Section</th><th style="width:34%">Time on it</th><th class="text-end">Reached</th></tr></thead>
                        <tbody>
                        @forelse($d['sections']['rows'] as $s)
                            <tr>
                                <td style="max-width:260px" class="text-truncate" title="{{ $s['label'] }}">{{ $s['label'] }}</td>
                                <td><div class="d-flex align-items-center gap-2"><div class="bh-bar bh-bar--warm flex-grow-1"><span style="width:{{ round($s['avg_s'] / $maxS * 100) }}%"></span></div><span class="bh-muted" style="width:42px;text-align:right">{{ $s['avg_s'] }}s</span></div></td>
                                <td class="text-end">{{ round($s['reach']) }}%</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-secondary">No reading data for this page yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div></div>
        </div>
        <div class="col-xl-6">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-1">What they clicked</h5>
                <p class="bh-help mb-2">{{ number_format($d['elements']['total']) }} clicks. Rage = three or more fast clicks in one spot, a sign something did not respond.</p>
                <div class="table-responsive">
                    <table class="table table-sm bh-table mb-0">
                        <thead class="table-light"><tr><th>Element</th><th class="text-end">Clicks</th><th class="text-end">Share</th><th class="text-end">Rage</th></tr></thead>
                        <tbody>
                        @forelse($d['elements']['rows'] as $c)
                            <tr>
                                <td style="max-width:300px">
                                    <div class="text-truncate">@if($c['tag'])<span class="bh-chip">{{ $c['tag'] }}</span>@endif{{ $c['text'] ?: '(no text)' }}</div>
                                    @if($c['href'])<div class="bh-path text-truncate">→ {{ $c['href'] }}</div>@endif
                                </td>
                                <td class="text-end">{{ number_format($c['n']) }}</td>
                                <td class="text-end">{{ $c['share'] }}%</td>
                                <td class="text-end">@if($c['rage'])<span class="badge bg-danger">{{ $c['rage'] }}</span>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-secondary">No clicks yet.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </div></div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">Came from</h5>
                <div class="bh-kpi__label mb-1">Page before</div>
                <ul class="list-unstyled mb-3">
                    @forelse($d['prev'] as $p)
                        <li class="d-flex justify-content-between gap-2 py-1 border-bottom">
                            @if($p['path'])<a class="bh-path text-truncate" href="{{ route('seo.behavior.page', $keep + ['path' => $p['path']]) }}">{{ $p['path'] }}</a>@else<span class="text-secondary">Started the visit here</span>@endif
                            <span>{{ number_format($p['n']) }}</span>
                        </li>
                    @empty
                        <li class="text-secondary">No data yet.</li>
                    @endforelse
                </ul>
                <div class="bh-kpi__label mb-1">Visits that started here, by source</div>
                <ul class="list-unstyled mb-0">
                    @forelse($d['sources'] as $s)
                        <li class="d-flex justify-content-between py-1 border-bottom"><span>{{ $s['source_name'] ? ucfirst($s['source_name']) : ($I::SOURCE_LABELS[$s['source']] ?? $s['source']) }} <span class="bh-muted">{{ $I::SOURCE_LABELS[$s['source']] ?? '' }}</span></span><span>{{ number_format($s['n']) }}</span></li>
                    @empty
                        <li class="text-secondary">No visits started here yet.</li>
                    @endforelse
                </ul>
            </div></div>
        </div>
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">Went next</h5>
                <ul class="list-unstyled mb-0">
                    @forelse($d['next'] as $n)
                        <li class="d-flex justify-content-between gap-2 py-1 border-bottom"><a class="bh-path text-truncate" href="{{ route('seo.behavior.page', $keep + ['path' => $n['path']]) }}">{{ $n['path'] }}</a><span>{{ number_format($n['n']) }}</span></li>
                    @empty
                        <li class="text-secondary">Nobody went on from here yet.</li>
                    @endforelse
                </ul>
                <p class="bh-help mt-2 mb-0">{{ $k['exit_rate'] }}% of views ended the visit on this page.</p>
            </div></div>
        </div>
        <div class="col-xl-4">
            <div class="card h-100 mb-0"><div class="card-body">
                <h5 class="card-title mb-2">Devices</h5>
                <table class="table table-sm bh-table">
                    <thead class="table-light"><tr><th>Device</th><th class="text-end">Views</th><th class="text-end">Time</th><th class="text-end">Scroll</th></tr></thead>
                    <tbody>
                    @foreach($d['devices'] as $dv)
                        <tr><td>{{ ucfirst($dv['k']) }}</td><td class="text-end">{{ number_format($dv['n']) }}</td><td class="text-end">{{ $I::dur($dv['avg_s']) }}</td><td class="text-end">{{ round($dv['avg_scroll']) }}%</td></tr>
                    @endforeach
                    </tbody>
                </table>
                <h5 class="card-title mb-2 mt-3">Actions on this page</h5>
                <ul class="list-unstyled mb-0">
                    @forelse($d['events'] as $e)
                        <li class="d-flex justify-content-between gap-2 py-1 border-bottom"><span class="text-truncate">{{ $I::eventLabel($e['name']) }}@if($e['label'])<span class="bh-muted">: {{ $e['label'] }}</span>@endif</span><span>{{ number_format($e['n']) }}</span></li>
                    @empty
                        <li class="text-secondary">No actions yet.</li>
                    @endforelse
                </ul>
            </div></div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h5 class="card-title mb-1"><i class="bx bxl-google me-1"></i>Google searches that led here</h5>
            @if(!$gsc)
                <p class="bh-help mb-0">Connect Search Console to see the searches that show this page on Google: add the Google service account in <a href="{{ route('seo.settings') }}">SEO Manager > Settings</a>.</p>
            @elseif(!empty($gsc['error']))
                <div class="alert alert-warning mb-0">{{ $gsc['error'] }}</div>
            @else
                <p class="bh-help mb-2">From Search Console for {{ $gsc['url'] }}, the last days excluded (Google is still counting them).</p>
                <table class="table table-sm bh-table mb-0">
                    <thead class="table-light"><tr><th>Search</th><th class="text-end">Clicks</th><th class="text-end">Shown</th><th class="text-end">Click rate</th><th class="text-end">Position</th></tr></thead>
                    <tbody>
                    @forelse($gsc['rows'] as $g)
                        <tr><td>{{ $g['keys'][0] }}</td><td class="text-end">{{ number_format($g['clicks']) }}</td><td class="text-end">{{ number_format($g['impressions']) }}</td><td class="text-end">{{ round($g['ctr'] * 100, 1) }}%</td><td class="text-end">{{ round($g['position'], 1) }}</td></tr>
                    @empty
                        <tr><td colspan="5" class="text-secondary">Google has not shown this page for any search in these dates.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@if($d ?? null)
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script>
(function () {
    var days = @json($d['days']), reach = @json($d['scroll']);
    new ApexCharts(document.getElementById('bhPageDaily'), {
        chart: { type: 'line', height: 280, toolbar: { show: false }, fontFamily: 'inherit' },
        series: [{ name: 'Views', type: 'column', data: days.map(function (r) { return r.views; }) }, { name: 'Seconds on the page', type: 'line', data: days.map(function (r) { return Math.round(r.avg_s); }) }],
        colors: ['#556ee6', '#f1b44c'], stroke: { width: [0, 3], curve: 'smooth' },
        plotOptions: { bar: { columnWidth: '55%', borderRadius: 2 } },
        xaxis: { categories: days.map(function (r) { return r.d.slice(5); }), labels: { rotate: 0, hideOverlappingLabels: true } },
        yaxis: [{ title: { text: 'Views' }, min: 0, forceNiceScale: true }, { opposite: true, title: { text: 'Seconds' }, min: 0 }],
        legend: { position: 'top' }, dataLabels: { enabled: false }
    }).render();
    new ApexCharts(document.getElementById('bhReach'), {
        chart: { type: 'area', height: 260, toolbar: { show: false }, fontFamily: 'inherit' },
        series: [{ name: 'Views that saw it', data: reach.map(function (v, i) { return [i, v]; }) }],
        colors: ['#556ee6'], stroke: { width: 2, curve: 'stepline' },
        fill: { type: 'gradient', gradient: { opacityFrom: .45, opacityTo: .05 } },
        xaxis: { type: 'numeric', min: 0, max: 100, tickAmount: 10, title: { text: 'Down the page (%)' }, labels: { formatter: function (v) { return Math.round(v) + '%'; } } },
        yaxis: { min: 0, max: 100, tickAmount: 4, labels: { formatter: function (v) { return Math.round(v) + '%'; } } },
        tooltip: { x: { formatter: function (v) { return v + '% down the page'; } } },
        dataLabels: { enabled: false }
    }).render();
})();
</script>
@endif
@endsection
