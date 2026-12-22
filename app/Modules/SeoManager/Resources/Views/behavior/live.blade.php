@extends('layouts.master')

@section('title') Visitor behavior: live · SEO Manager @endsection

@section('css')
@include('seo::_css')
@endsection

@section('content')
<div class="seo-page" id="seoBehavior">
@include('seo::behavior._head', ['noRange' => true])

@php $d = $res['data'] ?? null; @endphp

@if($d)
    <div class="row g-3 mb-3">
        <div class="col-md-4 col-xl-3">
            <div class="card h-100 mb-0">
                <div class="card-body d-flex flex-column justify-content-center text-center">
                    <div class="bh-kpi__label"><span class="d-inline-block rounded-circle bg-success me-1" style="width:9px;height:9px;animation:bhPulse 1.6s infinite"></span> On the site now</div>
                    <div class="display-5 fw-bold mt-1" id="bhLiveCount">{{ count($d['active']) }}</div>
                    <div class="bh-muted">active in the last 5 minutes</div>
                    <div class="bh-muted mt-2">Updated <span id="bhLiveAt">{{ \Carbon\Carbon::parse($d['now'])->format('g:i:s A') }}</span>, every 15 seconds</div>
                </div>
            </div>
        </div>
        <div class="col-md-8 col-xl-9">
            <div class="card h-100 mb-0">
                <div class="card-body">
                    <h5 class="card-title mb-0">Pages opened, minute by minute</h5>
                    <div id="bhLiveChart" style="min-height:200px"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <h5 class="card-title mb-3">Who is here</h5>
            <div class="table-responsive">
                <table class="table table-sm table-hover bh-table mb-0">
                    <thead class="table-light"><tr><th>Reading now</th><th>Came from</th><th>Device</th><th class="text-end">Pages</th><th class="text-end">Time</th><th class="text-end">Last seen</th><th></th></tr></thead>
                    <tbody id="bhLiveRows"></tbody>
                </table>
            </div>
        </div>
    </div>
    <style>@keyframes bhPulse { 0% { box-shadow: 0 0 0 0 rgba(52,195,143,.6); } 70% { box-shadow: 0 0 0 8px rgba(52,195,143,0); } 100% { box-shadow: 0 0 0 0 rgba(52,195,143,0); } }</style>
@endif
</div>
@endsection

@section('script')
@include('seo::_js')
@if($d ?? null)
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script>
(function () {
    var dataUrl = @json(route('seo.behavior.live-data', $keep));
    var visitUrl = @json(route('seo.behavior.visit', $keep));
    var pageUrl = @json(route('seo.behavior.page', $keep));
    function withQ(u, k, v) { return u + (u.indexOf('?') > -1 ? '&' : '?') + k + '=' + encodeURIComponent(v); }
    var srcLabels = @json(\App\Modules\SeoManager\Services\Behavior\SiteBehavior::SOURCE_LABELS);
    var icons = { mobile: 'bx-mobile', tablet: 'bx-tab', desktop: 'bx-desktop' };
    var first = @json($d);

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function dur(s) { s = Math.round(+s || 0); if (s < 60) return s + 's'; if (s < 3600) return Math.floor(s / 60) + 'm ' + String(s % 60).padStart(2, '0') + 's'; return Math.floor(s / 3600) + 'h ' + String(Math.floor(s % 3600 / 60)).padStart(2, '0') + 'm'; }
    function ago(t) {
        var ms = Date.now() - new Date(String(t).replace(' ', 'T') + 'Z').getTime();
        var s = Math.max(0, Math.round(ms / 1000));
        return s < 60 ? s + 's ago' : Math.floor(s / 60) + ' min ago';
    }

    var chart = new ApexCharts(document.getElementById('bhLiveChart'), {
        chart: { type: 'bar', height: 200, toolbar: { show: false }, fontFamily: 'inherit', animations: { enabled: false } },
        series: [{ name: 'Pages opened', data: first.minutes.map(function (r) { return r.n; }) }],
        xaxis: { categories: first.minutes.map(function (r) { return r.m; }), labels: { rotate: 0, hideOverlappingLabels: true } },
        yaxis: { min: 0, forceNiceScale: true, labels: { formatter: function (v) { return Math.round(v); } } },
        colors: ['#556ee6'], plotOptions: { bar: { columnWidth: '70%', borderRadius: 2 } },
        dataLabels: { enabled: false }, grid: { strokeDashArray: 3 }
    });
    chart.render();

    function render(d) {
        document.getElementById('bhLiveCount').textContent = d.active.length;
        var now = new Date(String(d.now).replace(' ', 'T'));
        document.getElementById('bhLiveAt').textContent = isNaN(now) ? d.now : now.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', second: '2-digit' });
        chart.updateOptions({ xaxis: { categories: d.minutes.map(function (r) { return r.m; }) } }, false, false);
        chart.updateSeries([{ name: 'Pages opened', data: d.minutes.map(function (r) { return r.n; }) }], false);
        var rows = d.active.map(function (s) {
            var from = s.source_name ? s.source_name.charAt(0).toUpperCase() + s.source_name.slice(1) : (srcLabels[s.source] || s.source);
            return '<tr>'
                + '<td><a href="' + esc(withQ(pageUrl, 'path', s.path)) + '" class="bh-title">' + esc(s.title || s.path) + '</a><div class="bh-path">' + esc(s.path) + '</div></td>'
                + '<td>' + esc(from) + '<div class="bh-muted">' + (s.is_new ? 'first visit' : 'returning') + (s.country ? ' · ' + esc(s.country) : '') + '</div></td>'
                + '<td><i class="bx ' + (icons[s.device] || 'bx-devices') + '"></i> ' + esc(s.device) + '</td>'
                + '<td class="text-end">' + (+s.views || 0) + '</td>'
                + '<td class="text-end">' + dur(s.engaged_s) + '</td>'
                + '<td class="text-end text-nowrap">' + ago(s.last_at) + '</td>'
                + '<td class="text-end"><a href="' + esc(withQ(visitUrl, 'id', +s.id)) + '" class="btn btn-sm btn-light">Replay</a></td>'
                + '</tr>';
        });
        document.getElementById('bhLiveRows').innerHTML = rows.join('') || '<tr><td colspan="7" class="text-secondary">Nobody right now.</td></tr>';
    }
    render(first);

    var busy = false;
    setInterval(function () {
        if (busy || document.hidden) return;
        busy = true;
        fetch(dataUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) { if (j && j.ok && j.data) render(j.data); })
            .catch(function () {})
            .then(function () { busy = false; });
    }, 15000);
})();
</script>
@endif
@endsection
