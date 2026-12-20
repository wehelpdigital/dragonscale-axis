@extends('layouts.master')

@section('title') Reports · Friend finder @endsection

@section('css')
<link href="{{ asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
@include('facebook-friends._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Friend finder · Reports @endslot
    @endcomponent

    <div class="fbf axc">
        @include('facebook-friends._top')

        @if ($installed)
            <div class="axc-filters">
                <div class="axc-range" id="repRange" role="group" aria-label="Time range">
                    @foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => 'A year'] as $d => $label)
                        <button type="button" data-days="{{ $d }}" class="{{ $d === 30 ? 'active' : '' }}" aria-pressed="{{ $d === 30 ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
                <select class="form-select form-select-sm" id="repSource" aria-label="Division">
                    <option value="">Both divisions</option>
                    @foreach ($pageData['sources'] as $key => $d)
                        <option value="{{ $key }}" @selected($pageData['source'] === $key)>{{ $d['label'] }}</option>
                    @endforeach
                </select>
                <select class="form-select form-select-sm" id="repBatch" aria-label="Batch">
                    <option value="">All batches</option>
                    @foreach ($pageData['batches'] as $b)
                        <option value="{{ $b['id'] }}" @selected($pageData['batch'] === $b['id'])>{{ $b['name'] }}</option>
                    @endforeach
                </select>
            </div>

            <div id="repBox">
                <div class="axc-kpis" id="repKpis"><p class="text-secondary"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</p></div>
                <div class="row g-3 mb-3">
                    @foreach ([
                        ['requests', 'Friend requests', 'Sent, accepted and cancelled each day', 'col-12'],
                        ['goals', 'Goals', 'Each batch with a number to reach, by what it aims for (all its life)', 'col-12'],
                        ['division', 'Acceptance by division', 'Influencers in groups against friends of friends, requests sent in this time', 'col-xl-6'],
                        ['batch', 'Acceptance by batch', 'Of the requests sent in this time', 'col-xl-6'],
                        ['group', 'Acceptance by group', 'The groups the most requests came from', 'col-xl-6'],
                        ['friend', 'Acceptance by friend', 'Whose friends lists the most requests came from', 'col-xl-6'],
                        ['why', 'Why people were left out', 'Of the profiles read in this time', 'col-xl-6'],
                        ['scores', 'AI scores', 'How the people read in this time were scored', 'col-xl-6'],
                        ['self', 'My followers', 'Your Facebook profile, read once a day by the extension', 'col-xl-6'],
                    ] as [$id, $title, $sub, $cls])
                        <div class="{{ $cls }}">
                            <div class="card h-100 mb-0"><div class="card-body">
                                <div class="axc-card-head">
                                    <div><h5 class="axc-card-title">{{ $title }}</h5><div class="axc-card-sub" id="sub-{{ $id }}">{{ $sub }}</div></div>
                                    <button type="button" class="axc-table-toggle text-nowrap" data-card="{{ $id }}" aria-pressed="false" aria-controls="table-{{ $id }}">Show as table</button>
                                </div>
                                <div id="chart-{{ $id }}"></div>
                                <div class="d-none" id="table-{{ $id }}"></div>
                            </div></div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ asset('axis-charts/axis-charts.js') }}"></script>
<script>
(function () {
    'use strict';
@include('facebook-friends._script-helpers')
    const PAGE = @json($pageData);
    const U = PAGE.routes;
    const AX = window.AxisCharts;
    const st = { days: 30, batch: PAGE.batch ? String(PAGE.batch) : '', source: PAGE.source || '', req: null };
    /* Fixed key order: each measure keeps its colour in every chart. */
    const KEYS = ['sent', 'accepted', 'cancelled', 'declined'];
    const NAMES = { sent: 'Requests sent', accepted: 'Accepted', cancelled: 'Cancelled (no answer)', declined: 'Declined or gone' };

    const empty = (icon, title, hint) => '<div class="axc-empty"><i class="bx ' + icon + '" aria-hidden="true"></i><p>' + esc(title) + '</p>' + (hint ? '<small>' + esc(hint) + '</small>' : '') + '</div>';
    function table(id, head, rows) {
        $('#table-' + id).html('<div class="table-responsive"><table class="table table-sm axc-table mb-0"><thead><tr>'
            + head.map((h, i) => '<th scope="col"' + (i ? ' class="text-end"' : '') + '>' + esc(h) + '</th>').join('') + '</tr></thead><tbody>'
            + (rows.length ? rows.map((r) => '<tr>' + r.map((c, i) => (i ? '<td class="text-end">' : '<td class="text-dark">') + esc(c) + '</td>').join('') + '</tr>').join('')
                : '<tr><td colspan="' + head.length + '" class="text-secondary">No results yet.</td></tr>') + '</tbody></table></div>');
    }
    function blank(id, icon, title, hint) {
        AX.clear('#chart-' + id);
        $('#chart-' + id).html(empty(icon, title, hint)).removeClass('d-none');
        $('#table-' + id).addClass('d-none').empty();
        $('[data-card="' + id + '"]').addClass('d-none');
    }
    /* A new drawing starts as the chart (a chart drawn while hidden comes out with no width). */
    function fresh(id) { AX.clear('#chart-' + id); $('#chart-' + id).removeClass('d-none').empty(); $('#table-' + id).addClass('d-none'); }
    function shown(id) { $('[data-card="' + id + '"]').removeClass('d-none').attr('aria-pressed', 'false').text('Show as table'); }
    const label = (d) => { const p = d.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }); };

    function kpis(k, self) {
        const tile = (labelText, value, note) => '<div class="axc-tile"><div class="axc-tile-label">' + esc(labelText) + '</div><div class="axc-tile-value">' + value + '</div>' + (note ? '<div class="axc-tile-note">' + note + '</div>' : '') + '</div>';
        $('#repKpis').html([
            tile('Requests sent', AX.fmt(k.sent), 'In this time'),
            tile('Accepted', AX.fmt(k.accepted), 'Friends made in this time'),
            tile('Acceptance rate', k.rate === null ? '-' : AX.pct(k.rate), 'Of the requests sent in this time'),
            tile('Waiting for an answer', AX.fmt(k.waiting), 'Sent in this time, not answered yet'),
            tile('Cancelled', AX.fmt(k.cancelled), 'No answer in time'),
            tile('Followers of new friends', AX.fmt(k.followersReachedRange), AX.fmt(k.followersReached) + ' for all ' + AX.fmt(k.friendsMade) + ' friends made'),
            tile('My followers', self.latest && self.latest.followers !== null ? AX.fmt(self.latest.followers) : '-', self.latest && self.latest.friends !== null ? AX.fmt(self.latest.friends) + ' friends' : 'Read by the extension once a day')
        ].join(''));
    }

    /* Over a month: summed by week (the week's first day as its label), so the bars stay readable. */
    function buckets(d) {
        if (d.dates.length <= 31) { return { labels: d.dates.map(label), series: d.series, unit: 'Day' }; }
        const labels = [];
        const series = {};
        KEYS.forEach((k) => { series[k] = []; });
        for (let i = 0; i < d.dates.length; i += 7) {
            labels.push(label(d.dates[i]));
            KEYS.forEach((k) => { series[k].push(d.series[k].slice(i, i + 7).reduce((a, b) => a + b, 0)); });
        }
        return { labels: labels, series: series, unit: 'Week of' };
    }

    function requests(d) {
        const total = KEYS.reduce((n, k) => n + d.series[k].reduce((a, b) => a + b, 0), 0);
        if (!total) { blank('requests', 'bx-user-plus', 'No friend requests in this time yet.', 'They show here once the finder is on and sending.'); return; }
        const b = buckets(d);
        $('#sub-requests').text(b.unit === 'Day' ? 'Sent, accepted and cancelled each day' : 'Sent, accepted and cancelled each week');
        fresh('requests');
        AX.render('#chart-requests', AX.base('bar', {
            chart: { height: 300 },
            colors: AX.colorsFor(KEYS),
            stroke: { width: 0 },
            series: KEYS.map((k) => ({ name: NAMES[k], data: b.series[k] })),
            xaxis: { categories: b.labels, labels: { rotate: -45, rotateAlways: b.labels.length > 16 } },
            plotOptions: { bar: { columnWidth: '82%' } }
        }));
        table('requests', [b.unit].concat(KEYS.map((k) => NAMES[k])), b.labels.map((l, i) => [l].concat(KEYS.map((k) => AX.fmt(b.series[k][i])))).filter((r) => r.slice(1).some((v) => v !== '0')));
        shown('requests');
    }

    function meters(id, rows, icon, none) {
        if (!rows.length) { blank(id, icon, none, 'Rates show once requests have been sent.'); return; }
        AX.clear('#chart-' + id);
        fresh(id);
        $('#chart-' + id).html('<div class="axc-meters">' + rows.map((r) => '<div class="axc-meter"><span class="axc-meter-name" title="' + esc(r.name) + '">' + esc(r.name) + '</span>'
            + '<span class="axc-meter-track" role="img" aria-label="' + esc(r.name + ': ' + AX.pct(r.rate)) + '"><span class="axc-meter-fill" style="width:' + Math.max(0, Math.min(100, r.rate || 0)) + '%"></span></span>'
            + '<span class="axc-meter-figure">' + AX.pct(r.rate) + ' <small class="text-secondary">of ' + AX.fmt(r.sent) + '</small></span></div>').join('') + '</div>');
        table(id, ['Name', 'Sent', 'Accepted', 'Rate'], rows.map((r) => [r.name, AX.fmt(r.sent), AX.fmt(r.accepted), AX.pct(r.rate)]));
        shown(id);
    }

    /* Why people got no request: how many for each reason. */
    function why(rows, read) {
        if (!rows.length) { blank('why', 'bx-filter-alt', 'Nobody left out in this time.', 'The reasons show once profiles are read.'); return; }
        fresh('why');
        $('#sub-why').text('Of the ' + AX.fmt(read) + ' profile' + (read === 1 ? '' : 's') + ' read in this time');
        const top = Math.max(1, rows[0].n);
        $('#chart-why').html('<div class="axc-meters">' + rows.map((r) => '<div class="axc-meter"><span class="axc-meter-name" title="' + esc(r.name) + '">' + esc(r.name) + '</span>'
            + '<span class="axc-meter-track" role="img" aria-label="' + esc(r.name + ': ' + AX.fmt(r.n)) + '"><span class="axc-meter-fill" style="width:' + (100 * r.n / top).toFixed(1) + '%"></span></span>'
            + '<span class="axc-meter-figure">' + AX.fmt(r.n) + '</span></div>').join('') + '</div>');
        table('why', ['Reason', 'People'], rows.map((r) => [r.name, AX.fmt(r.n)]));
        shown('why');
    }

    /* The goals: a progress bar per batch, grouped by what they aim for (no colour but the one hue; words say reached). */
    function goals(list) {
        if (!list.length) { blank('goals', 'bx-target-lock', 'No batch with a goal number yet.', 'Give a batch a goal (new friends, friend requests or followers reached) and its progress shows here.'); return; }
        AX.clear('#chart-goals');
        fresh('goals');
        const fig = (kind, v) => kind === 'reach' ? AX.fmt(v) : Number(v).toLocaleString();
        $('#chart-goals').html('<div class="row g-4">' + list.map((g) => '<div class="col-lg-4"><div class="fbf-goalgroup">'
            + '<h6><i class="bx ' + esc(g.icon) + '" aria-hidden="true"></i>' + esc(g.label) + '</h6>'
            + '<p class="text-secondary small mb-2">' + fig(g.kind, g.value) + ' of ' + fig(g.kind, g.target) + ' ' + esc(g.unit) + ' · ' + g.reached + ' of ' + g.batches.length + ' reached</p>'
            + '<div class="axc-meters">' + g.batches.map((b) => '<div class="axc-meter"><span class="axc-meter-name" title="' + esc(b.name) + '">' + esc(b.name) + '</span>'
                + '<span class="axc-meter-track" role="img" aria-label="' + esc(b.name + ': ' + AX.pct(b.pct)) + '"><span class="axc-meter-fill" style="width:' + Math.max(0, Math.min(100, b.pct || 0)) + '%"></span></span>'
                + '<span class="axc-meter-figure">' + (b.reached ? '<i class="bx bx-check-circle text-success" aria-hidden="true"></i> ' : '') + fig(g.kind, b.value) + ' <small class="text-secondary">of ' + fig(g.kind, b.target) + '</small></span></div>').join('')
            + '</div></div></div>').join('') + '</div>');
        table('goals', ['Batch', 'Aims for', 'Now', 'Goal', 'Reached'], list.flatMap((g) => g.batches.map((b) => [b.name, g.label, fig(g.kind, b.value), fig(g.kind, b.target), b.reached ? 'Yes' : AX.pct(b.pct)])));
        shown('goals');
    }

    function scores(s) {
        const total = s.counts.reduce((a, b) => a + b, 0);
        if (!total) { blank('scores', 'bx-brain', 'Nobody scored in this time yet.', 'Claude scores people after their profile is read.'); return; }
        fresh('scores');
        AX.render('#chart-scores', AX.base('bar', {
            colors: [AX.palette.seq[500]], legend: { show: false },
            series: [{ name: 'People', data: s.counts }],
            xaxis: { categories: s.labels }, dataLabels: { enabled: true, style: { colors: [AX.palette.ink] }, offsetY: -18, formatter: (v) => v ? AX.fmt(v) : '' },
            plotOptions: { bar: { dataLabels: { position: 'top' } } }
        }));
        table('scores', ['Score', 'People'], s.labels.map((l, i) => [l, AX.fmt(s.counts[i])]));
        shown('scores');
    }

    function self(d) {
        const have = d.self.followers.some((v) => v !== null);
        if (!have) { blank('self', 'bx-line-chart', 'No readings of your profile yet.', 'The extension reads your follower count once a day while the finder is on.'); return; }
        fresh('self');
        AX.render('#chart-self', AX.base('line', {
            colors: [AX.palette.series[0]], legend: { show: false },
            series: [{ name: 'Followers', data: d.self.followers }],
            xaxis: { categories: d.dates.map(label), tickAmount: Math.min(10, d.dates.length) },
            yaxis: { min: undefined }, stroke: { connectNulls: true }, markers: { size: d.dates.length > 40 ? 0 : 3 }
        }));
        table('self', ['Day', 'Followers', 'Friends'], d.dates.map((day, i) => [label(day), d.self.followers[i], d.self.friends[i]]).filter((r) => r[1] !== null || r[2] !== null)
            .map((r) => [r[0], r[1] === null ? '-' : AX.fmt(r[1]), r[2] === null ? '-' : AX.fmt(r[2])]));
        shown('self');
    }

    function load() {
        if (st.req) { st.req.abort(); }
        $('#repBox').addClass('fbf-loading');
        st.req = $.get(U.reportsData, { days: st.days, batch: st.batch, source: st.source }).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            const d = res.data;
            kpis(d.kpis, d.self);
            requests(d);
            goals(d.byGoal);
            meters('batch', d.byBatch, 'bx-layer', 'No requests sent in this time yet.');
            meters('division', d.byDivision, 'bx-git-branch', 'No requests sent in this time yet.');
            meters('group', d.byGroup, 'bx-group', 'No requests to people from groups in this time.');
            meters('friend', d.byFriend, 'bx-share-alt', 'No requests to friends of friends in this time.');
            why(d.why, d.read);
            scores(d.scores);
            self(d);
        }).fail(function (xhr) {
            if (xhr.statusText !== 'abort') { fail(xhr, 'Could not load the reports.'); }
        }).always(function () { st.req = null; $('#repBox').removeClass('fbf-loading'); });
    }

    $('#repRange').on('click', 'button', function () {
        st.days = parseInt($(this).data('days'), 10);
        $('#repRange button').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        load();
    });
    $('#repBatch').on('change', function () { st.batch = $(this).val(); if (st.batch) { st.source = ''; $('#repSource').val(''); } load(); });
    $('#repSource').on('change', function () { st.source = $(this).val(); if (st.source) { st.batch = ''; $('#repBatch').val(''); } load(); });
    $(document).on('click', '.axc-table-toggle', function () {
        const id = $(this).data('card');
        const toTable = $('#table-' + id).hasClass('d-none');
        $('#table-' + id).toggleClass('d-none', !toTable);
        $('#chart-' + id).toggleClass('d-none', toTable);
        $(this).attr('aria-pressed', toTable ? 'true' : 'false').text(toTable ? 'Show as chart' : 'Show as table');
    });

    load();
})();
</script>
@endif
@endsection
