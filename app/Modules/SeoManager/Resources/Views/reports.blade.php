@extends('layouts.master')

@section('title') Reports · SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Reports @endslot
    @endcomponent

    <div class="seo-page axc" id="seoReports">
        @include('seo::_nav', ['active' => 'seo.reports'])

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                    <div>
                        <h4 class="card-title mb-1 text-dark">SEO reports</h4>
                        <p class="text-secondary small mb-0">By day, in Philippine time, from what each check saved (Search Console is about 3 days behind). Every chart can show its numbers as a table.</p>
                    </div>
                </div>
                <div class="axc-filters mt-3 mb-3" role="group" aria-label="What the report shows">
                    <label class="visually-hidden" for="rpSite">Site</label>
                    <select class="form-select form-select-sm" id="rpSite">
                        <option value="">All sites</option>
                        @foreach ($sites as $s)
                            <option value="{{ $s['id'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }}</option>
                        @endforeach
                    </select>
                    <div class="axc-range" role="group" aria-label="Range">
                        @foreach ([7 => '7 days', 28 => '28 days', 90 => '90 days', 180 => '6 months', 365 => '1 year', 'custom' => 'Custom'] as $r => $label)
                            <button type="button" data-range="{{ $r }}" class="{{ $r === 28 ? 'active' : '' }}" aria-pressed="{{ $r === 28 ? 'true' : 'false' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    <span class="d-none align-items-center gap-1" id="rpCustom">
                        <label class="visually-hidden" for="rpFrom">From</label><input type="date" class="form-control form-control-sm" id="rpFrom">
                        <span class="text-secondary">to</span>
                        <label class="visually-hidden" for="rpTo">To</label><input type="date" class="form-control form-control-sm" id="rpTo">
                        <button type="button" class="btn btn-sm btn-primary" id="rpApply">Show</button>
                    </span>
                    <span class="small text-secondary" id="rpLabel"></span>
                </div>
                <div class="axc-kpis mb-0" id="rpKpis"></div>
            </div>
        </div>

        @php
            $cards = [
                ['clicks', 'Clicks from Google', 'Search Console', 6],
                ['impressions', 'Times seen on Google', 'Search Console', 6],
                ['ctr', 'Click rate', 'clicks ÷ times seen', 6],
                ['position', 'Average position', 'lower is better (1 = top of Google)', 6],
                ['sessions', 'Visits', 'Google Analytics 4', 6],
                ['engagement', 'Visits where people stayed', 'engagement rate, GA4', 6],
                ['keywords', 'Tracked keywords: position', 'the 8 with the most searches; lower is better', 12],
                ['issues', 'Problems found vs fixed', 'week by week', 7],
                ['channels', 'Where visits come from', 'the newest check of each site', 5],
            ];
        @endphp
        <div class="row">
            @foreach ($cards as [$k, $title, $sub, $w])
                <div class="col-xl-{{ $w }}">
                    <div class="card"><div class="card-body">
                        <div class="axc-card-head">
                            <div><h5 class="axc-card-title">{{ $title }}</h5><span class="axc-card-sub">{{ $sub }}</span></div>
                            <button type="button" class="axc-table-toggle" data-chart="{{ $k }}">Show as table</button>
                        </div>
                        <div id="xc-{{ $k }}"></div>
                        <div id="xt-{{ $k }}" hidden></div>
                    </div></div>
                </div>
            @endforeach
        </div>

        <div class="card"><div class="card-body">
            <div class="axc-card-head">
                <div><h5 class="axc-card-title">Searches → what visitors do</h5><span class="axc-card-sub">Search Console's searches, the page each lands on, GA4's engagement there (the newest check of each site)</span></div>
            </div>
            <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="rpBehaviour"></table></div>
        </div></div>

        <div class="row">
            <div class="col-xl-6"><div class="card"><div class="card-body">
                <div class="axc-card-head"><h5 class="axc-card-title">Top searches</h5></div>
                <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="rpQueries"></table></div>
            </div></div></div>
            <div class="col-xl-6"><div class="card"><div class="card-body">
                <div class="axc-card-head"><h5 class="axc-card-title">Top landing pages</h5></div>
                <div class="table-responsive"><table class="table table-sm seo-table axc-table mb-0" id="rpLanding"></table></div>
            </div></div></div>
        </div>
    </div>
@endsection

@section('script')
@include('seo::_js', ['charts' => true])
<script>
(function () {
    'use strict';
    const R = { data: @json(route('seo.reports.data')) };
    const SITES = @json(collect($sites)->pluck('name', 'id'));
    const { esc, num, pct, path } = Seo;
    const st = { siteId: $('#rpSite').val(), range: '28', from: '', to: '' };
    const tables = {};
    let D = null;
    const ts = (d) => new Date(d + 'T00:00:00').getTime();
    const dateFmt = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });

    /* The change against the period before: in % (unit empty) or in the unit itself (' pts', ' places'). */
    function delta(now, before, lowerIsBetter, unit) {
        if (now === null || before === null || before === undefined || (!unit && !before)) { return 'no earlier numbers'; }
        const d = unit ? now - before : (now - before) / before * 100;
        if (Math.abs(d) < 0.05) { return 'same as before'; }
        const good = lowerIsBetter ? d < 0 : d > 0;
        return '<span class="' + (good ? 'up' : 'down') + '">' + (d > 0 ? '▲ ' : '▼ ') + (unit ? Math.abs(d).toFixed(1).replace(/\.0$/, '') + unit : Math.abs(d).toFixed(0) + '%') + '</span> vs the ' + D.range.days + ' days before';
    }
    function kpis() {
        const n = D.kpis.now, b = D.kpis.before;
        const t = [
            ['Clicks from Google', num(n.clicks), delta(n.clicks, b.clicks)],
            ['Times seen on Google', num(n.impressions), delta(n.impressions, b.impressions)],
            ['Click rate', n.ctr !== null ? pct(n.ctr) : '—', delta(n.ctr !== null ? n.ctr * 100 : null, b.ctr !== null ? b.ctr * 100 : null, false, ' pts')],
            ['Average position', n.position !== null ? num(n.position, 1) : '—', delta(n.position, b.position, true, ' places')],
            ['Visits', num(n.sessions), delta(n.sessions, b.sessions)],
            ['Stayed', n.engagementRate !== null ? pct(n.engagementRate, 0) : '—', n.avgSeconds !== null ? num(n.avgSeconds) + ' s engaged on average' : 'GA4 not connected'],
        ];
        $('#rpKpis').html(t.map((x) => '<div class="axc-tile"><div class="axc-tile-label">' + x[0] + '</div><div class="axc-tile-value">' + x[1] + '</div><div class="axc-tile-note">' + x[2] + '</div></div>').join(''));
        $('#rpLabel').text(dateFmt(D.range.from) + ' – ' + dateFmt(D.range.to));
    }

    const empty = (k, why) => { AxisCharts.clear('#xc-' + k); $('#xc-' + k).html('<div class="axc-empty"><i class="bx bx-line-chart"></i><p>No numbers yet</p><small>' + esc(why) + '</small></div>'); tables[k] = null; };
    function table(k, head, rows) {
        tables[k] = '<table class="table table-sm axc-table"><thead><tr>' + head.map((h, i) => '<th' + (i ? ' class="text-end"' : '') + '>' + esc(h) + '</th>').join('') + '</tr></thead><tbody>' +
            rows.map((r) => '<tr>' + r.map((c, i) => '<td' + (i ? ' class="text-end"' : '') + '>' + c + '</td>').join('') + '</tr>').join('') + '</tbody></table>';
        if (!$('#xt-' + k).prop('hidden')) { $('#xt-' + k).html(tables[k]); }
    }
    function line(k, label, key, opts) {
        opts = opts || {};
        const days = D.daily.map((d) => d.day);
        const vals = D.daily.map((d) => d[key] === null ? null : (opts.map ? opts.map(d[key]) : d[key]));
        if (!vals.some((v) => v !== null)) { empty(k, opts.why || 'Connect it on Sites and run a check.'); return; }
        $('#xc-' + k).empty();
        // a reversed axis (position) is a plain line: an area would fill from the wrong side
        AxisCharts.render('#xc-' + k, AxisCharts.base(opts.reversed ? 'line' : 'area', {
            series: [{ name: label, data: days.map((d, i) => [ts(d), vals[i]]) }],
            colors: [AxisCharts.palette.series[0]],
            xaxis: { type: 'datetime', labels: { datetimeUTC: false, format: days.length > 120 ? 'MMM yyyy' : 'MMM d' } },
            yaxis: opts.yaxis || {},
            tooltip: { x: { format: 'ddd, MMM d, yyyy' }, y: { formatter: opts.fmt || ((v) => AxisCharts.fmt(v)) } },
            legend: { show: false },
        }));
        table(k, ['Day', label], days.map((d, i) => [d, vals[i] === null ? '—' : (opts.fmt ? opts.fmt(vals[i]) : num(vals[i], 1))]));
    }
    function charts() {
        line('clicks', 'Clicks', 'clicks', { why: 'Connect Search Console on Sites and run a check.' });
        line('impressions', 'Times seen', 'impressions', { why: 'Connect Search Console on Sites and run a check.' });
        line('ctr', 'Click rate', 'ctr', { map: (v) => Math.round(v * 1000) / 10, fmt: (v) => AxisCharts.pct(v), yaxis: { labels: { formatter: (v) => AxisCharts.pct(v) } }, why: 'Connect Search Console on Sites and run a check.' });
        line('position', 'Average position', 'position', { reversed: true, fmt: (v) => num(v, 1), yaxis: { reversed: true, min: 1, labels: { formatter: (v) => num(v, 0) } }, why: 'Connect Search Console on Sites and run a check.' });
        line('sessions', 'Visits', 'sessions', { why: 'Add the GA4 property id on Sites and run a check.' });
        line('engagement', 'Engagement rate', 'engagementRate', { map: (v) => Math.round(v * 1000) / 10, fmt: (v) => AxisCharts.pct(v), yaxis: { max: 100, labels: { formatter: (v) => Math.round(v) + '%' } }, why: 'Add the GA4 property id on Sites and run a check.' });

        // tracked keywords: one line each, fixed colours by their order (8 at most)
        const kw = D.keywords;
        if (!kw.series.length) { empty('keywords', 'Import keywords on the Keywords page and run a check.'); }
        else {
            const names = kw.series.map((s) => s.keyword);
            $('#xc-keywords').empty();
            AxisCharts.render('#xc-keywords', AxisCharts.base('line', {
                chart: { height: 340 },
                series: kw.series.map((s) => ({ name: s.keyword, data: kw.days.map((d, i) => [ts(d), s.data[i]]) })),
                colors: AxisCharts.colorsFor(names),
                stroke: { width: 2 },
                markers: { size: kw.days.length < 15 ? 3 : 0 },
                xaxis: { type: 'datetime', labels: { datetimeUTC: false, format: 'MMM d' } },
                yaxis: { reversed: true, min: 1, labels: { formatter: (v) => Math.round(v) } },
                tooltip: { x: { format: 'MMM d, yyyy' }, y: { formatter: (v) => v === null ? '—' : 'position ' + v } },
            }));
            table('keywords', ['Keyword', 'Position now', 'Searches / month'], kw.series.map((s) => [esc(s.keyword), num(s.position, 1), num(s.volume)]));
        }

        // problems found vs fixed (two measures of the same unit: one chart, grouped bars)
        const wk = D.issues.weeks;
        if (!wk.some((w) => w.found || w.applied || w.byHand || w.gone)) { empty('issues', 'Run a check on a site.'); }
        else {
            $('#xc-issues').empty();
            const order = ['Found', 'Changed by DS AXIS', 'Done by hand', 'Gone by itself'];
            AxisCharts.render('#xc-issues', AxisCharts.base('bar', {
                series: [
                    { name: order[0], data: wk.map((w) => w.found) }, { name: order[1], data: wk.map((w) => w.applied) },
                    { name: order[2], data: wk.map((w) => w.byHand) }, { name: order[3], data: wk.map((w) => w.gone) },
                ],
                colors: AxisCharts.colorsFor(order),
                xaxis: { categories: wk.map((w) => 'Week of ' + dateFmt(w.week).replace(/, \d{4}$/, '')) },
                tooltip: { shared: true, intersect: false },
            }));
            table('issues', ['Week of', ...order], wk.map((w) => [w.week, num(w.found), num(w.applied), num(w.byHand), num(w.gone)]));
        }

        // channels
        const ch = D.channels;
        if (!ch.length) { empty('channels', 'Add the GA4 property id on Sites and run a check.'); }
        else {
            $('#xc-channels').empty();
            AxisCharts.render('#xc-channels', AxisCharts.base('bar', {
                series: [{ name: 'Visits (28 days)', data: ch.map((c) => c.sessions) }],
                colors: [AxisCharts.palette.series[0]],
                plotOptions: { bar: { horizontal: true } },
                xaxis: { categories: ch.map((c) => c.channel) },
                legend: { show: false },
                dataLabels: { enabled: true, style: { colors: ['#191919'] }, offsetX: 24, formatter: (v) => AxisCharts.fmt(v) },
            }));
            table('channels', ['Where from', 'Visits', 'Stayed'], ch.map((c) => [esc(c.channel), num(c.sessions), pct(c.engagementRate, 0)]));
        }
    }
    function tablesBelow() {
        const verdict = (v) => {
            const m = { stay: ['bx-like', 'Stay'], leave: ['bx-exit', 'Leave'], mixed: ['bx-transfer-alt', 'Mixed'], few: ['bx-question-mark', 'Too few visits'] };
            const x = m[v] || m.few;
            return '<span class="seo-verdict seo-verdict-' + (m[v] ? v : 'few') + '"><i class="bx ' + x[0] + '"></i>' + x[1] + '</span>';
        };
        const site = (id) => st.siteId ? '' : '<span class="small text-secondary d-block">' + esc(SITES[id] || '') + '</span>';
        $('#rpBehaviour').html(D.behaviour.length ? '<thead><tr><th>Search</th><th>Lands on</th><th class="text-end">Clicks</th><th class="text-end">Visits</th><th class="text-end">Stayed</th><th>Verdict</th><th>Why / what to change</th></tr></thead><tbody>' +
            D.behaviour.map((r) => '<tr><td class="text-dark">' + esc(r.query) + site(r.siteId) + '</td><td><a class="seo-url" style="max-width:220px" href="' + esc(r.page) + '" target="_blank" rel="noopener">' + esc(path(r.page)) + '</a></td>' +
                '<td class="text-end">' + num(r.clicks) + '</td><td class="text-end">' + num(r.sessions) + '</td><td class="text-end">' + (r.engagementRate !== null ? pct(r.engagementRate, 0) : '—') + '</td>' +
                '<td>' + verdict(r.verdict) + '</td><td class="small text-dark">' + esc(r.note || '') + '</td></tr>').join('') + '</tbody>'
            : '<tbody><tr><td class="text-secondary">Needs Search Console and GA4 on a site, and a check.</td></tr></tbody>');
        $('#rpQueries').html(D.queries.length ? '<thead><tr><th>Search</th><th class="text-end">Clicks</th><th class="text-end">Seen</th><th class="text-end">Position</th></tr></thead><tbody>' +
            D.queries.map((q) => '<tr><td class="text-dark">' + esc(q.query) + site(q.siteId) + '</td><td class="text-end">' + num(q.clicks) + '</td><td class="text-end">' + num(q.impressions) + '</td><td class="text-end">' + num(q.position, 1) + '</td></tr>').join('') + '</tbody>'
            : '<tbody><tr><td class="text-secondary">No Search Console data yet.</td></tr></tbody>');
        $('#rpLanding').html(D.landing.length ? '<thead><tr><th>Page</th><th class="text-end">Visits</th><th class="text-end">Stayed</th><th class="text-end">Avg time</th></tr></thead><tbody>' +
            D.landing.map((r) => '<tr><td class="text-dark"><span class="seo-url" title="' + esc(r.page) + '">' + esc(r.page) + '</span>' + site(r.siteId) + '</td><td class="text-end">' + num(r.sessions) + '</td><td class="text-end">' + pct(r.engagementRate, 0) + '</td><td class="text-end">' + num(r.avgSeconds) + ' s</td></tr>').join('') + '</tbody>'
            : '<tbody><tr><td class="text-secondary">No GA4 data yet.</td></tr></tbody>');
    }

    function load() {
        $('#seoReports').css('opacity', D ? .6 : 1);
        return Seo.get(R.data, st).then((res) => { D = res.data; kpis(); charts(); tablesBelow(); }).finally(() => $('#seoReports').css('opacity', 1));
    }
    $('.axc-range').on('click', 'button', function () {
        $('.axc-range button').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        const r = String($(this).data('range'));
        $('#rpCustom').toggleClass('d-none', r !== 'custom').toggleClass('d-inline-flex', r === 'custom');
        if (r === 'custom') {
            if (D) { $('#rpFrom').val(D.range.from); $('#rpTo').val(D.range.to); }
            return;
        }
        st.range = r; st.from = ''; st.to = ''; load();
    });
    $('#rpApply').on('click', function () {
        if (!$('#rpFrom').val() || !$('#rpTo').val()) { toastr.warning('Pick both dates.'); return; }
        st.range = 'custom'; st.from = $('#rpFrom').val(); st.to = $('#rpTo').val(); load();
    });
    $('#rpSite').on('change', function () { st.siteId = this.value; load(); });
    $(document).on('click', '.axc-table-toggle', function () {
        const k = $(this).data('chart'), $t = $('#xt-' + k), show = $t.prop('hidden');
        $t.prop('hidden', !show).html(show ? (tables[k] || '<p class="small text-secondary">No numbers yet.</p>') : '');
        $('#xc-' + k).prop('hidden', show);
        $(this).text(show ? 'Show as chart' : 'Show as table');
    });
    load();
})();
</script>
@endsection
