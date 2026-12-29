@extends('layouts.master')

@section('title') {{ ($d['store']['name'] ?? null) ? $d['store']['name'] . ' · ' : '' }}Store traffic @endsection

@section('css')
@include('resortGuruAdmin.store-traffic._css')
@endsection

@section('content')
@include('resortGuruAdmin.store-traffic._head')

@if($d)
    @include('resortGuruAdmin.store-traffic._' . $tab)
@endif
@endsection

@section('script')
@if($d && $tab === 'overview')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ URL::asset('axis-charts/axis-charts.js') }}"></script>
<script>
(function () {
    var days = @json($d['days']), stat = @json($d['stats']['days']);
    var A = window.AxisCharts;
    if (!A) return;
    var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var cats = days.map(function (r) { return MON[+r.d.slice(5, 7) - 1] + ' ' + (+r.d.slice(8, 10)); });
    // about 7 dates under a chart, flat, instead of every day tilted
    var xaxis = { categories: cats, tickAmount: Math.max(1, Math.min(days.length - 1, 7)), labels: { rotate: 0 } };
    var byDay = {};
    stat.forEach(function (r) { byDay[r.d] = r; });
    // one measure (a count) per chart, one axis; the same order of colours on both
    A.render('#stDaily', A.base(days.length > 45 ? 'area' : 'line', {
        series: [
            { name: 'Visitors', data: days.map(function (r) { return r.visitors; }) },
            { name: 'Page views', data: days.map(function (r) { return r.views; }) }
        ],
        colors: [A.palette.series[0], A.palette.series[1]],
        markers: { size: days.length > 45 ? 0 : 3 },
        xaxis: xaxis,
        noData: { text: 'No visits in these dates' }
    }));
    // two bars a day get too thin past two weeks: lines then
    var tapsBars = days.length <= 14;
    A.render('#stTaps', A.base(tapsBars ? 'bar' : (days.length > 45 ? 'area' : 'line'), {
        series: [
            { name: 'Contact taps', data: days.map(function (r) { return (byDay[r.d] || {}).contacts || 0; }) },
            { name: 'Card clicks on the guides', data: days.map(function (r) { return (byDay[r.d] || {}).clicks || 0; }) }
        ],
        colors: [A.palette.series[2], A.palette.series[3]],
        xaxis: xaxis,
        markers: { size: tapsBars || days.length > 45 ? 0 : 3 },
        plotOptions: { bar: { columnWidth: '60%' } },
        noData: { text: 'No taps or clicks in these dates' }
    }));
    document.querySelectorAll('[data-st-table]').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = document.getElementById(b.getAttribute('data-st-table'));
            var open = t.classList.toggle('d-none') === false;
            document.querySelectorAll('[data-st-table]').forEach(function (x) { x.setAttribute('aria-expanded', open ? 'true' : 'false'); });
            if (open) t.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    });
})();
</script>
@endif
@if($d && $tab === 'heatmap')
@include('resortGuruAdmin.store-traffic._heatmap-js')
@endif
@endsection
