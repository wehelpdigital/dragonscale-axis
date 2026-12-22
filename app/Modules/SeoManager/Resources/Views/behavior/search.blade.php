@extends('layouts.master')

@section('title') Visitor behavior: Search Console · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head')

@php
    $I = \App\Modules\SeoManager\Services\Behavior\SiteBehavior::class;
    $q = fn ($extra = []) => $keep + $extra;
    $pathOf = function ($url) {
        $p = (string) (parse_url((string) $url, PHP_URL_PATH) ?: '/');
        return $p === '' ? '/' : $p;
    };
    $ctr = fn ($v) => round((float) $v * 100, 1) . '%';
    $pos = fn ($v) => number_format((float) $v, 1);
    $hasData = !empty($totals ?? null);
@endphp

@if(!$configured)
    <div class="card">
        <div class="card-body">
            <h5 class="card-title"><i class="bx bxl-google text-primary"></i> Search Console is not connected yet</h5>
            <p class="mb-2">Search Console shows what people typed on Google before they came to the site, how often the site showed up, and its position. This tab reads it for you once it is connected.</p>
            <ol class="mb-3">
                <li>Verify the site in Google Search Console and send it the sitemap.</li>
                <li>Make a Google Cloud service account, turn on the Search Console API and download its JSON key.</li>
                <li>Add the service account's email as a user of the property (Restricted is enough).</li>
                <li>Save the key in SEO Manager > Settings (the same key reads every website).</li>
            </ol>
            <a href="{{ route('seo.settings') }}" class="btn btn-primary btn-sm">Open SEO Manager settings</a>
            <a href="https://search.google.com/search-console" target="_blank" rel="noopener" class="btn btn-light btn-sm">Open Search Console</a>
        </div>
    </div>
@elseif(!empty($error))
    <div class="alert alert-danger"><strong>Search Console answered with an error.</strong> {{ $error }}</div>
    <p class="bh-help">Service account: <code>{{ $email }}</code>. It needs to be a user of the property in Search Console (Settings > Users and permissions).</p>
@elseif(empty($property))
    <div class="card">
        <div class="card-body">
            <h5 class="card-title">No Search Console property for {{ parse_url($siteUrl, PHP_URL_HOST) }}</h5>
            <p class="text-dark">The service account <code>{{ $email }}</code> works, but it cannot read a property for this site. In Search Console open the property, go to Settings > Users and permissions and add that email (Restricted is enough). Or type the property's name on the website in <a href="{{ route('seo.sites') }}">SEO Manager > Sites</a>.</p>
            @if(!empty($gscSites))
                <p class="mb-1 text-dark">It can read these properties now:</p>
                <ul class="mb-0">@foreach($gscSites as $gscProp => $gscLevel)<li><code>{{ $gscProp }}</code> <span class="bh-muted">{{ \App\Modules\SeoManager\Services\Google::LEVELS[$gscLevel] ?? $gscLevel }}</span></li>@endforeach</ul>
            @else
                <p class="text-secondary mb-0">It cannot read any property yet.</p>
            @endif
        </div>
    </div>
@else
    <p class="bh-help mb-3">Google data for <code>{{ $property }}</code>, {{ \Carbon\Carbon::parse($gscRange['from'])->format('M j') }} to {{ \Carbon\Carbon::parse($gscRange['to'])->format('M j, Y') }}. Google needs about two days to finish a day, so the range ends two days ago.</p>

    <div class="row g-3 mb-3">
        <div class="col-6 col-xl-3">
            @include('seo::behavior._kpi', ['label' => 'Clicks from Google', 'value' => number_format($totals['clicks'] ?? 0),
                'delta' => $prevTotals ? $I::delta($totals['clicks'] ?? 0, $prevTotals['clicks'] ?? 0) : null])
        </div>
        <div class="col-6 col-xl-3">
            @include('seo::behavior._kpi', ['label' => 'Times shown on Google', 'value' => number_format($totals['impressions'] ?? 0),
                'delta' => $prevTotals ? $I::delta($totals['impressions'] ?? 0, $prevTotals['impressions'] ?? 0) : null, 'help' => 'Impressions: how often a link to the site appeared in results people saw.'])
        </div>
        <div class="col-6 col-xl-3">
            @include('seo::behavior._kpi', ['label' => 'Click rate', 'value' => $hasData ? $ctr($totals['ctr'] ?? 0) : '0%',
                'delta' => $prevTotals ? $I::delta(($totals['ctr'] ?? 0) * 100, ($prevTotals['ctr'] ?? 0) * 100) : null, 'help' => 'Clicks divided by impressions.'])
        </div>
        <div class="col-6 col-xl-3">
            @include('seo::behavior._kpi', ['label' => 'Average position', 'value' => $hasData ? $pos($totals['position'] ?? 0) : 'none',
                'delta' => $prevTotals ? $I::delta($totals['position'] ?? 0, $prevTotals['position'] ?? 0, true) : null, 'help' => 'Where the site appears in the results, on average. 1 is the top; page one ends around 10. Lower is better.'])
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <h5 class="card-title mb-0">Clicks and impressions by day</h5>
            <div id="bhGscDaily" style="min-height:300px"></div>
        </div>
    </div>

    @php
        $near = collect($queries)->filter(fn ($r) => $r['position'] >= 8 && $r['position'] <= 20)->sortByDesc('impressions')->take(25);
    @endphp
    <div class="row g-3 mb-3">
        <div class="col-xl-7">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                        <h5 class="card-title mb-0">What people searched</h5>
                        <input type="search" class="form-control form-control-sm" style="max-width:220px" placeholder="Filter" oninput="var v=this.value.toLowerCase();document.querySelectorAll('#bhGscQ tbody tr').forEach(function(r){r.style.display=r.textContent.toLowerCase().indexOf(v)>-1?'':'none'})">
                    </div>
                    <div class="table-responsive" style="max-height:520px">
                        <table class="table table-sm table-hover bh-table mb-0" id="bhGscQ">
                            <thead class="table-light" style="position:sticky;top:0"><tr><th>Search</th><th class="text-end">Clicks</th><th class="text-end">Shown</th><th class="text-end">Click rate</th><th class="text-end">Position</th></tr></thead>
                            <tbody>
                            @forelse($queries as $r)
                                <tr><td>{{ $r['keys'][0] }}</td><td class="text-end">{{ number_format($r['clicks']) }}</td><td class="text-end">{{ number_format($r['impressions']) }}</td><td class="text-end">{{ $ctr($r['ctr']) }}</td><td class="text-end">{{ $pos($r['position']) }}</td></tr>
                            @empty
                                <tr><td colspan="5" class="text-secondary">No searches in these dates yet. A new property fills in over a few days.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-5">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-1">Close to page one</h5>
                    <p class="bh-help mb-2">Searches where the site sits in positions 8 to 20, most seen first. A better title, a clearer answer near the top or a few links from other pages can move these onto page one.</p>
                    <div class="table-responsive" style="max-height:460px">
                        <table class="table table-sm bh-table mb-0">
                            <thead class="table-light"><tr><th>Search</th><th class="text-end">Shown</th><th class="text-end">Position</th></tr></thead>
                            <tbody>
                            @forelse($near as $r)
                                <tr><td>{{ $r['keys'][0] }}</td><td class="text-end">{{ number_format($r['impressions']) }}</td><td class="text-end"><span class="badge bg-warning text-dark" style="font-size:.75rem">{{ $pos($r['position']) }}</span></td></tr>
                            @empty
                                <tr><td colspan="3" class="text-secondary">None in these dates.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-xl-8">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-1">Pages Google sends people to</h5>
                    <p class="bh-help mb-2">Open a page to see what visitors did there after they arrived.</p>
                    <div class="table-responsive" style="max-height:520px">
                        <table class="table table-sm table-hover bh-table mb-0">
                            <thead class="table-light"><tr><th>Page</th><th class="text-end">Clicks</th><th class="text-end">Shown</th><th class="text-end">Click rate</th><th class="text-end">Position</th></tr></thead>
                            <tbody>
                            @forelse($pagesRows as $r)
                                @php $p = $pathOf($r['keys'][0]); @endphp
                                <tr>
                                    <td><a href="{{ route('seo.behavior.page', $q(['path' => $p])) }}" class="bh-path">{{ $p }}</a></td>
                                    <td class="text-end">{{ number_format($r['clicks']) }}</td><td class="text-end">{{ number_format($r['impressions']) }}</td><td class="text-end">{{ $ctr($r['ctr']) }}</td><td class="text-end">{{ $pos($r['position']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-secondary">No pages yet.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="card mb-3">
                <div class="card-body">
                    <h5 class="card-title mb-2">Devices</h5>
                    <table class="table table-sm bh-table mb-0">
                        @forelse($devices as $r)
                            <tr><td>{{ ucfirst(strtolower($r['keys'][0])) }}</td><td class="text-end">{{ number_format($r['clicks']) }} clicks</td><td class="text-end bh-muted">{{ $pos($r['position']) }}</td></tr>
                        @empty
                            <tr><td class="text-secondary">None yet.</td></tr>
                        @endforelse
                    </table>
                </div>
            </div>
            <div class="card mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-2">Countries</h5>
                    <table class="table table-sm bh-table mb-0">
                        @forelse($countries as $r)
                            <tr><td>{{ strtoupper($r['keys'][0]) }}</td><td class="text-end">{{ number_format($r['clicks']) }} clicks</td><td class="text-end bh-muted">{{ number_format($r['impressions']) }} shown</td></tr>
                        @empty
                            <tr><td class="text-secondary">None yet.</td></tr>
                        @endforelse
                    </table>
                </div>
            </div>
        </div>
    </div>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@if($configured && empty($error) && !empty($property))
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script>
(function () {
    var days = @json(collect($days ?? [])->map(fn ($r) => ['d' => $r['keys'][0], 'c' => $r['clicks'], 'i' => $r['impressions']])->values());
    new ApexCharts(document.getElementById('bhGscDaily'), {
        chart: { type: 'line', height: 300, toolbar: { show: false }, fontFamily: 'inherit' },
        series: [
            { name: 'Clicks', type: 'column', data: days.map(function (r) { return r.c; }) },
            { name: 'Times shown', type: 'line', data: days.map(function (r) { return r.i; }) }
        ],
        colors: ['#556ee6', '#f1b44c'],
        stroke: { width: [0, 3], curve: 'smooth' },
        plotOptions: { bar: { columnWidth: '55%', borderRadius: 2 } },
        xaxis: { categories: days.map(function (r) { return r.d.slice(5); }), labels: { rotate: 0, hideOverlappingLabels: true } },
        yaxis: [{ title: { text: 'Clicks' }, min: 0, forceNiceScale: true }, { opposite: true, title: { text: 'Times shown' }, min: 0, forceNiceScale: true }],
        legend: { position: 'top' }, dataLabels: { enabled: false }, tooltip: { shared: true },
        noData: { text: 'No data yet' }
    }).render();
})();
</script>
@endif
@endsection
