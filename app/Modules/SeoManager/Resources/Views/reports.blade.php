@extends('layouts.master')

@section('title') Reports · SEO Manager @endsection

@section('css')
@include('seo::_css', ['charts' => true])
<style>
    /* Reports > Fix impact */
    .fi-verdict { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; min-width: 112px; padding: 12px 10px; border-radius: 10px; text-align: center; font-weight: 600; font-size: 13px; }
    .fi-verdict i { font-size: 30px; line-height: 1; }
    .fi-verdict-better { background: #d9f6e3; color: #06752e; }
    .fi-verdict-worse { background: #fde2e1; color: #b42318; }
    .fi-verdict-same, .fi-verdict-little, .fi-verdict-nodata, .fi-verdict-none { background: #eef0f4; color: #3d4250; }
    .fi-verdict-early { background: #fff2cf; color: #7a4f00; }
    .fi-summary { font-size: 15px; line-height: 1.5; }
    .fi-head-text { flex: 1 1 280px; min-width: 0; }
    #fiKpis { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    @media (min-width: 1200px) { #fiKpis { grid-template-columns: repeat(6, minmax(0, 1fr)); } }
    @media (max-width: 575.98px) { #fiKpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    #fiMetric, #fiPageMetric { flex-wrap: wrap; }
    .fi-strip-title { color: #666; font-size: 12px; margin: 6px 0 -4px; }
    .fi-move { display: block; font-size: 12px; }
    .fi-move.up { color: #006c10; }
    .fi-move.down { color: #b42318; }
    .fi-move.flat { color: #666; }
    .fi-pages td { vertical-align: top; }
    .fi-arrow { color: #666; padding: 0 2px; }
    @media (max-width: 575.98px) {
        .fi-verdict { flex-direction: row; min-width: 0; width: 100%; gap: 8px; padding: 8px 12px; }
        .fi-verdict i { font-size: 22px; }
        #fiMetric button, #fiPageMetric button { flex: 1 1 33%; }
    }
</style>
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
                    <div class="axc-range" id="rpRange" role="group" aria-label="Range">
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
                <ul class="nav nav-tabs seo-tabs" id="rpTabs" role="tablist">
                    @foreach (['overview' => ['Overview', 'bx-line-chart'], 'impact' => ['Fix impact', 'bx-trending-up']] as $k => [$label, $icon])
                        <li class="nav-item" role="presentation">
                            <button type="button" class="nav-link{{ $tab === $k ? ' active' : '' }}" data-tab="{{ $k }}" role="tab" aria-selected="{{ $tab === $k ? 'true' : 'false' }}" aria-controls="rp-{{ $k }}">
                                <i class="bx {{ $icon }} me-1" aria-hidden="true"></i>{{ $label }}
                            </button>
                        </li>
                    @endforeach
                </ul>
                <div class="axc-kpis mb-0 mt-3" id="rpKpis" @if ($tab !== 'overview') hidden @endif></div>
            </div>
        </div>

        <div id="rp-overview" role="tabpanel" @if ($tab !== 'overview') hidden @endif>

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

        {{-- Fix impact: Google and visitors before and after the fixes (Services\FixImpact) --}}
        <div id="rp-impact" role="tabpanel" @if ($tab !== 'impact') hidden @endif>
            <div class="card"><div class="card-body">
                <div class="d-flex flex-wrap align-items-start gap-3">
                    <div class="fi-verdict fi-verdict-none" id="fiVerdict"><i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i><span>Reading…</span></div>
                    <div class="fi-head-text">
                        <h5 class="axc-card-title mb-1">Did the fixes help?</h5>
                        <p class="text-dark fi-summary mb-1" id="fiSummary"></p>
                        <p class="small text-secondary mb-0" id="fiWindows"></p>
                    </div>
                </div>
                <div class="axc-kpis mt-3 mb-0" id="fiKpis"></div>
                <p class="small text-secondary mt-2 mb-0" id="fiCaveat" hidden><i class="bx bx-info-circle me-1" aria-hidden="true"></i>Other things move clicks too: the season, the news, Google's own updates. Read this as a strong sign, not proof; the longer after the fix, the surer it is.</p>
            </div></div>

            <div class="card" id="fiChartCard"><div class="card-body">
                <div class="axc-card-head">
                    <div><h5 class="axc-card-title">Day by day, with the fixes</h5><span class="axc-card-sub" id="fiChartSub">grey band: the days before the first fix · blue band: the days after it · ○ a day problems were fixed</span></div>
                    <button type="button" class="axc-table-toggle" data-chart="fi">Show as table</button>
                </div>
                <div class="axc-range mb-2" id="fiMetric" role="group" aria-label="What the chart shows">
                    @foreach (['clicks' => 'Clicks', 'impressions' => 'Times seen', 'ctr' => 'Click rate', 'position' => 'Position', 'sessions' => 'Visits'] as $m => $label)
                        <button type="button" data-metric="{{ $m }}" class="{{ $m === 'clicks' ? 'active' : '' }}" aria-pressed="{{ $m === 'clicks' ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
                <div id="xc-fi"></div>
                <div id="fiStrip"><div class="fi-strip-title">Problems fixed each day</div><div id="xc-fifix"></div></div>
                <div id="xt-fi" hidden></div>
            </div></div>

            <div class="card" id="fiPagesCard"><div class="card-body">
                <div class="axc-card-head">
                    <div><h5 class="axc-card-title">Each fixed page on Google</h5><span class="axc-card-sub">Search Console: the 28 days before the page's first fix against the days after it (up to 28), per day</span></div>
                </div>
                <div id="fiPagesNote"></div>
                <div class="table-responsive"><table class="table table-sm seo-table axc-table fi-pages mb-0" id="fiPages"></table></div>
            </div></div>
        </div>
    </div>

    {{-- one fixed page, day by day --}}
    <div class="modal fade" id="fiPageModal" tabindex="-1" aria-labelledby="fiPageTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content axc">
                <div class="modal-header">
                    <h5 class="modal-title text-dark text-break" id="fiPageTitle">A fixed page on Google</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="small text-dark mb-2" id="fiPageFixes"></div>
                    <div class="axc-range mb-2" id="fiPageMetric" role="group" aria-label="What the chart shows">
                        @foreach (['clicks' => 'Clicks', 'impressions' => 'Times seen', 'position' => 'Position'] as $m => $label)
                            <button type="button" data-metric="{{ $m }}" class="{{ $m === 'clicks' ? 'active' : '' }}" aria-pressed="{{ $m === 'clicks' ? 'true' : 'false' }}">{{ $label }}</button>
                        @endforeach
                    </div>
                    <div id="xc-fipage"></div>
                    <div class="small text-secondary">Search Console, day by day. A day with no row is a day nobody saw the page on Google (0). Grey band: the 28 days before the fix; blue band: the days after.</div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('seo::_js', ['charts' => true])
<script>
(function () {
    'use strict';
    const R = { data: @json(route('seo.reports.data')), impact: @json(route('seo.reports.impact')), settings: @json(route('seo.settings')) };
    const SITES = @json(collect($sites)->pluck('name', 'id'));
    const { esc, num, pct, path } = Seo;
    const st = { siteId: $('#rpSite').val(), range: '28', from: '', to: '', tab: @json($tab) };
    const tables = {};
    let D = null;
    let I = null;
    const stale = { overview: true, impact: true };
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

    const params = () => ({ siteId: st.siteId, range: st.range, from: st.from, to: st.to });
    function loadOverview() {
        stale.overview = false;
        $('#seoReports').css('opacity', D ? .6 : 1);
        return Seo.get(R.data, params()).then((res) => { D = res.data; kpis(); charts(); tablesBelow(); }).finally(() => $('#seoReports').css('opacity', 1));
    }
    /* The filters changed: the tab on screen loads now, the other one when it is opened. */
    function refresh() {
        stale.overview = stale.impact = true;
        return st.tab === 'impact' ? loadImpact() : loadOverview();
    }

    // ------------------------------------------------------------------ Fix impact
    const VERDICT = {
        better: ['bx-trending-up', 'Better'], worse: ['bx-trending-down', 'Worse'], same: ['bx-minus', 'About the same'],
        early: ['bx-time-five', 'Too early'], little: ['bx-bar-chart', 'Too little data'], nodata: ['bx-unlink', 'No numbers yet'], none: ['bx-wrench', 'No fixes'],
    };
    const span = (a, b) => a && b ? (a === b ? dateFmt(a) : dateFmt(a).replace(/, \d{4}$/, '') + ' – ' + dateFmt(b)) : '';
    /* A change in words, arrow first (never colour alone). kind: pct | pts | places (+ = higher on Google). */
    function move(v, kind) {
        if (v === null || v === undefined) { return '<span class="fi-move flat">nothing to compare yet</span>'; }
        if (kind === 'pct' ? Math.abs(v) < 0.5 : Math.abs(v) < 0.05) { return '<span class="fi-move flat">= about the same</span>'; }
        const a = Math.abs(v);
        const n = kind === 'pct' ? num(a, a >= 10 ? 0 : 1) + '%' : (kind === 'pts' ? num(a, a >= 1 ? 1 : 2) + ' pts' : num(a, 1) + (a === 1 ? ' place' : ' places'));
        const words = kind === 'places' ? n + (v > 0 ? ' higher' : ' lower') : (v > 0 ? 'up ' : 'down ') + n;
        return '<span class="fi-move ' + (v > 0 ? 'up' : 'down') + '">' + (v > 0 ? '▲ ' : '▼ ') + words + '</span>';
    }
    function verdictBadge(v, wait) {
        const m = {
            better: ['bg-success', 'bx-trending-up', 'Better'], worse: ['bg-danger', 'bx-trending-down', 'Worse'], same: ['bg-light text-dark', 'bx-minus', 'About the same'],
            early: ['bg-warning text-dark', 'bx-time-five', 'Too early: ' + wait + ' more day' + (wait === 1 ? '' : 's')],
            little: ['bg-light text-dark', 'bx-bar-chart', 'Too little data'], nodata: ['bg-light text-dark', 'bx-unlink', 'No numbers'],
        };
        const x = m[v] || m.nodata;
        return '<span class="badge ' + x[0] + '"><i class="bx ' + x[1] + ' me-1" aria-hidden="true"></i>' + esc(x[2]) + '</span>';
    }
    const howBadge = (how) => how === 'applied' ? '<span class="badge bg-success-subtle text-success">Changed by DS AXIS</span>' : '<span class="badge bg-light text-dark">Done by hand</span>';

    function loadImpact() {
        stale.impact = false;
        $('#rp-impact').css('opacity', I ? .6 : 1);
        return Seo.get(R.impact, params()).then((res) => { I = res.data; drawImpact(); }).finally(() => $('#rp-impact').css('opacity', 1));
    }
    function drawImpact() {
        $('#rpLabel').text(dateFmt(I.range.from) + ' – ' + dateFmt(I.range.to));
        const v = I.fixes.total ? (I.site ? I.site.verdict : 'nodata') : 'none';
        const x = VERDICT[v] || VERDICT.nodata;
        $('#fiVerdict').attr('class', 'fi-verdict fi-verdict-' + v).html('<i class="bx ' + x[0] + '" aria-hidden="true"></i><span>' + esc(x[1]) + '</span>');
        let more = '';
        const yearAgo = new Date(Date.now() - 365 * 864e5).toISOString().slice(0, 10);
        if (!I.fixes.total && I.lastFixEver && I.lastFixEver >= yearAgo && st.range !== '365') {
            more = ' <button type="button" class="btn btn-sm btn-outline-primary ms-1" id="fiLonger"><i class="bx bx-calendar me-1" aria-hidden="true"></i>Show 1 year</button>';
        }
        $('#fiSummary').html(esc(I.summary) + more);
        const s = I.site;
        $('#fiWindows').text(s && s.after.days ? 'Compared: the ' + s.before.days + ' days before the first fix (' + span(s.before.from, s.before.to) + ') and the ' + s.after.days + ' days after it (' + span(s.after.from, s.after.to) + '), each as a daily average.' : '');
        $('#fiCaveat').prop('hidden', !['better', 'worse', 'same'].includes(v));
        $('#fiChartCard, #fiPagesCard').prop('hidden', !I.fixes.total);
        impactKpis();
        if (!I.fixes.total) { AxisCharts.clear('#xc-fi'); AxisCharts.clear('#xc-fifix'); return; }
        impactChart();
        impactPages();
    }
    function impactKpis() {
        const s = I.site;
        if (!s) { $('#fiKpis').html(''); return; }
        const b = s.before, a = s.after, c = s.changes;
        const tile = (label, after, before, mv) => '<div class="axc-tile"><div class="axc-tile-label">' + label + '</div><div class="axc-tile-value">' + after + '</div>' +
            '<div class="axc-tile-note">' + mv + 'before: ' + before + '</div></div>';
        $('#fiKpis').html([
            tile('Clicks from Google a day', num(a.clicks, 1), num(b.clicks, 1), move(c.clicks, 'pct')),
            tile('Times seen on Google a day', num(a.impressions, 0), num(b.impressions, 0), move(c.impressions, 'pct')),
            tile('Click rate', pct(a.ctr), pct(b.ctr), move(c.ctr, 'pts')),
            tile('Average position', num(a.position, 1), num(b.position, 1), move(c.position, 'places')),
            tile('Visits a day', num(a.sessions, 1), num(b.sessions, 1), move(c.sessions, 'pct')),
            tile('Visits where people stayed', pct(a.engagementRate, 0), pct(b.engagementRate, 0), move(c.engagementRate, 'pts')),
        ].join(''));
    }

    const METRIC = {
        clicks: { label: 'Clicks', key: 'clicks', fmt: (v) => num(v, 1) },
        impressions: { label: 'Times seen', key: 'impressions', fmt: (v) => num(v) },
        ctr: { label: 'Click rate', key: 'ctr', map: (v) => Math.round(v * 1000) / 10, fmt: (v) => AxisCharts.pct(v), tick: (v) => AxisCharts.pct(v) },
        position: { label: 'Average position', key: 'position', reversed: true, fmt: (v) => num(v, 1), tick: (v) => num(v, 0) },
        sessions: { label: 'Visits', key: 'sessions', fmt: (v) => num(v), why: 'Add the GA4 property id on Sites and run a check.' },
    };
    let fiMetric = 'clicks';
    let fiPageMetric = 'clicks';
    let fiPage = null;
    const yLabels = (m) => ({ minWidth: 44, maxWidth: 44, formatter: m.tick || ((v) => AxisCharts.fmt(v)) });
    /* The grey "before" band, the blue "after" band and the dashed line on the day of the (first) fix. */
    function bands(before, after, fixDay) {
        const P = AxisCharts.palette;
        const label = (text) => ({ text, borderWidth: 0, orientation: 'horizontal', position: 'top', textAnchor: 'start', offsetX: 4, offsetY: 2,
            style: { color: P.ink2 || '#666', background: 'transparent', fontSize: '11px', fontWeight: 600 } });
        const out = [];
        if (before && before.from && before.to) { out.push({ x: ts(before.from), x2: ts(before.to), fillColor: P.other, opacity: 0.16, borderColor: 'transparent', label: label('Before') }); }
        if (after && after.from && after.to) { out.push({ x: ts(after.from), x2: ts(after.to), fillColor: P.series[0], opacity: 0.09, borderColor: 'transparent', label: label('After') }); }
        out.push({ x: ts(fixDay), borderColor: P.ink, strokeDashArray: 4, opacity: 0.7, label: { text: '' } });
        return out;
    }
    function impactChart() {
        const m = METRIC[fiMetric];
        const days = I.daily.map((d) => d.day);
        const vals = I.daily.map((d) => d[m.key] === null ? null : (m.map ? m.map(d[m.key]) : d[m.key]));
        const x0 = ts(I.range.chartFrom), x1 = ts(I.range.to);
        const fmtX = days.length > 120 ? 'MMM yyyy' : 'MMM d';
        const s = I.site;
        const fx = {};
        I.fixes.days.forEach((d) => { fx[d.day] = d; });
        // a hollow dot on the line on each day problems were fixed (the strip below gives how many)
        const dots = I.fixes.days.length > 40 ? [] : days.map((d, i) => fx[d] && vals[i] !== null ? {
            x: ts(d), y: vals[i], marker: { size: 5, fillColor: '#ffffff', strokeColor: AxisCharts.palette.ink, strokeWidth: 2, shape: 'circle' },
            label: { text: '' },
        } : null).filter(Boolean);
        if (!vals.some((v) => v !== null)) {
            AxisCharts.clear('#xc-fi');
            $('#xc-fi').html('<div class="axc-empty"><i class="bx bx-line-chart"></i><p>No numbers yet</p><small>' + esc(m.why || 'Connect Search Console on Sites and run a check.') + '</small></div>');
        } else {
            AxisCharts.clear('#xc-fi');
            $('#xc-fi').empty();
            AxisCharts.render('#xc-fi', AxisCharts.base(m.reversed ? 'line' : 'area', {
                chart: { height: 300 },
                series: [{ name: m.label, data: days.map((d, i) => [ts(d), vals[i]]) }],
                colors: [AxisCharts.palette.series[0]],
                xaxis: { type: 'datetime', min: x0, max: x1, labels: { datetimeUTC: false, format: fmtX } },
                yaxis: m.reversed ? { reversed: true, min: 1, labels: yLabels(m) } : { labels: yLabels(m) },
                annotations: { xaxis: bands(s.before, s.after, s.pivot), points: dots },
                tooltip: { x: { format: 'ddd, MMM d, yyyy' }, y: { formatter: m.fmt } },
                legend: { show: false },
            }));
        }
        // the fixes, day by day, on the same days below: stacked one-day blocks (a stepped area, so each
        // day sits exactly under the same day of the chart above; bar charts pad their ends)
        const names = ['Changed by DS AXIS', 'Done by hand'];
        const next = new Date(x1 + 864e5);
        const tail = next.getFullYear() + '-' + String(next.getMonth() + 1).padStart(2, '0') + '-' + String(next.getDate()).padStart(2, '0');
        const stripDays = days.concat([tail]);
        const most = Math.max(1, ...I.fixes.days.map((d) => d.applied + d.done));
        AxisCharts.render('#xc-fifix', AxisCharts.base('area', {
            chart: { height: 150, stacked: true },
            series: [
                { name: names[0], data: stripDays.map((d) => [ts(d), fx[d] ? fx[d].applied : 0]) },
                { name: names[1], data: stripDays.map((d) => [ts(d), fx[d] ? fx[d].done : 0]) },
            ],
            colors: AxisCharts.colorsFor(['line', ...names], names),
            stroke: { curve: 'stepline', width: 0 },
            fill: { type: 'solid', opacity: 1 },
            xaxis: { type: 'datetime', min: x0, max: x1, labels: { datetimeUTC: false, format: fmtX } },
            yaxis: { min: 0, max: most <= 4 ? most : undefined, tickAmount: most <= 4 ? most : 2, forceNiceScale: most > 4, labels: { minWidth: 44, maxWidth: 44, formatter: (v) => Math.round(v) } },
            tooltip: { x: { format: 'ddd, MMM d, yyyy' }, y: { formatter: (v) => v + (v === 1 ? ' problem' : ' problems') } },
        }));
        tables.fi = '<table class="table table-sm axc-table"><thead><tr><th>Day</th><th class="text-end">' + esc(m.label) + '</th><th class="text-end">' + names[0] + '</th><th class="text-end">' + names[1] + '</th></tr></thead><tbody>' +
            days.map((d, i) => '<tr><td>' + d + '</td><td class="text-end">' + (vals[i] === null ? '—' : m.fmt(vals[i])) + '</td><td class="text-end">' + (fx[d] ? fx[d].applied : 0) + '</td><td class="text-end">' + (fx[d] ? fx[d].done : 0) + '</td></tr>').join('') + '</tbody></table>';
        if (!$('#xt-fi').prop('hidden')) { $('#xt-fi').html(tables.fi); }
    }
    function impactPages() {
        const P = I.pages;
        $('#fiPagesNote').html(P.note ? '<div class="alert alert-light border text-dark small d-flex gap-2 align-items-start mb-2"><i class="bx bx-info-circle fs-5" aria-hidden="true"></i><div>' + esc(P.note) +
            (P.status === 'no-google' ? ' <a href="' + esc(R.settings) + '">Open Settings</a>' : '') + '</div></div>' : '');
        if (!P.rows.length) { $('#fiPages').html(P.status === 'ok' ? '<tbody><tr><td class="text-secondary">No fixed page in these dates.</td></tr></tbody>' : ''); return; }
        const arrow = (b, a, d) => '<span class="text-nowrap">' + num(b, d) + '<span class="fi-arrow" aria-label="to">→</span>' + (a === null ? '—' : num(a, d)) + '</span>';
        /* the change in words; a page fixed only days ago shows how many days its "after" has, not a change yet */
        const mv = (r, key, kind) => r.verdict === 'early'
            ? (key === 'clicks' ? '<span class="fi-move flat">' + (r.after.days ? r.after.days + ' day' + (r.after.days === 1 ? '' : 's') + ' so far' : 'no days yet') + '</span>' : '')
            : move(r.after.days ? r.changes[key] : null, kind);
        $('#fiPages').html('<thead><tr><th>Page</th><th>Fixed</th><th class="text-end">Clicks a day</th><th class="text-end">Times seen a day</th><th class="text-end">Position</th><th>Verdict</th><th><span class="visually-hidden">Chart</span></th></tr></thead><tbody>' +
            P.rows.map((r, i) => '<tr data-i="' + i + '">' +
                '<td class="text-dark"><a class="seo-url" style="max-width:240px" href="' + esc(r.url) + '" target="_blank" rel="noopener" title="' + esc(r.url) + '">' + esc(r.path) + '</a>' + (st.siteId ? '' : '<span class="small text-secondary d-block">' + esc(r.site) + '</span>') + '</td>' +
                '<td><div class="text-dark small">' + esc(r.fixes[0].title) + '</div>' + howBadge(r.fixes[0].how) + ' <span class="small text-secondary text-nowrap">' + esc(dateFmt(r.day)) + '</span>' +
                    (r.fixes.length > 1 ? '<span class="small text-secondary d-block">+ ' + (r.fixes.length - 1) + ' more fix' + (r.fixes.length > 2 ? 'es' : '') + ' on this page</span>' : '') + '</td>' +
                '<td class="text-end">' + arrow(r.before.clicks, r.after.days ? r.after.clicks : null, 1) + mv(r, 'clicks', 'pct') + '</td>' +
                '<td class="text-end">' + arrow(r.before.impressions, r.after.days ? r.after.impressions : null, 1) + mv(r, 'impressions', 'pct') + '</td>' +
                '<td class="text-end">' + arrow(r.before.position, r.after.days ? r.after.position : null, 1) + mv(r, 'position', 'places') + '</td>' +
                '<td>' + verdictBadge(r.verdict, r.waitDays) + '</td>' +
                '<td class="text-end"><button type="button" class="btn btn-sm btn-light fi-chart" title="Day by day on Google"><i class="bx bx-line-chart" aria-hidden="true"></i><span class="visually-hidden">Day by day on Google</span></button></td></tr>').join('') + '</tbody>');
    }
    function pageChart() {
        if (!fiPage) { return; }
        const m = METRIC[fiPageMetric];
        const r = fiPage;
        AxisCharts.render('#xc-fipage', AxisCharts.base(m.reversed ? 'line' : 'area', {
            chart: { height: 300 },
            series: [{ name: m.label, data: r.series.map((d) => [ts(d.day), d[m.key]]) }],
            colors: [AxisCharts.palette.series[0]],
            xaxis: { type: 'datetime', labels: { datetimeUTC: false, format: 'MMM d' } },
            yaxis: m.reversed ? { reversed: true, min: 1, labels: yLabels(m) } : { labels: yLabels(m) },
            annotations: { xaxis: bands(r.before, r.after.days ? r.after : null, r.day) },
            markers: { size: r.series.length < 40 ? 3 : 0 },
            tooltip: { x: { format: 'ddd, MMM d, yyyy' }, y: { formatter: (v) => v === null ? 'not seen' : m.fmt(v) } },
            legend: { show: false },
        }));
    }
    $('#rp-impact').on('click', '#fiLonger', function () { $('#rpRange [data-range="365"]').trigger('click'); });
    $('#fiMetric').on('click', 'button', function () {
        $('#fiMetric button').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        fiMetric = String($(this).data('metric'));
        if (I && I.fixes.total) { impactChart(); }
    });
    $('#fiPageMetric').on('click', 'button', function () {
        $('#fiPageMetric button').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        fiPageMetric = String($(this).data('metric'));
        pageChart();
    });
    const pageModal = new bootstrap.Modal(document.getElementById('fiPageModal'));
    $('#fiPages').on('click', '.fi-chart', function () {
        fiPage = I.pages.rows[Number($(this).closest('tr').data('i'))];
        $('#fiPageTitle').text(fiPage.path + ' on Google');
        $('#fiPageFixes').html(fiPage.fixes.map((f) => howBadge(f.how) + ' <span class="text-secondary">' + esc(dateFmt(f.day)) + '</span> ' + esc(f.title)).join('<br>'));
        AxisCharts.clear('#xc-fipage');
        pageModal.show();
    });
    document.getElementById('fiPageModal').addEventListener('shown.bs.modal', pageChart);

    // ------------------------------------------------------------------ tabs and filters
    $('#rpTabs').on('click', '[data-tab]', function () {
        const t = String($(this).data('tab'));
        if (t === st.tab) { return; }
        st.tab = t;
        $('#rpTabs .nav-link').removeClass('active').attr('aria-selected', 'false');
        $(this).addClass('active').attr('aria-selected', 'true');
        $('#rp-overview, #rpKpis').prop('hidden', t !== 'overview');
        $('#rp-impact').prop('hidden', t !== 'impact');
        const u = new URL(window.location.href);
        if (t === 'impact') { u.searchParams.set('tab', 'impact'); } else { u.searchParams.delete('tab'); }
        window.history.replaceState(null, '', u.toString());
        if (stale[t]) { t === 'impact' ? loadImpact() : loadOverview(); }
        else { $('#rpLabel').text(t === 'impact' && I ? dateFmt(I.range.from) + ' – ' + dateFmt(I.range.to) : (D ? dateFmt(D.range.from) + ' – ' + dateFmt(D.range.to) : '')); }
    });
    $('#rpRange').on('click', 'button', function () {
        $('#rpRange button').removeClass('active').attr('aria-pressed', 'false');
        $(this).addClass('active').attr('aria-pressed', 'true');
        const r = String($(this).data('range'));
        $('#rpCustom').toggleClass('d-none', r !== 'custom').toggleClass('d-inline-flex', r === 'custom');
        if (r === 'custom') {
            const cur = D || I;
            if (cur) { $('#rpFrom').val(cur.range.from); $('#rpTo').val(cur.range.to); }
            return;
        }
        st.range = r; st.from = ''; st.to = ''; refresh();
    });
    $('#rpApply').on('click', function () {
        if (!$('#rpFrom').val() || !$('#rpTo').val()) { toastr.warning('Pick both dates.'); return; }
        st.range = 'custom'; st.from = $('#rpFrom').val(); st.to = $('#rpTo').val(); refresh();
    });
    $('#rpSite').on('change', function () { st.siteId = this.value; refresh(); });
    $(document).on('click', '.axc-table-toggle', function () {
        const k = $(this).data('chart'), $t = $('#xt-' + k), show = $t.prop('hidden');
        $t.prop('hidden', !show).html(show ? (tables[k] || '<p class="small text-secondary">No numbers yet.</p>') : '');
        $('#xc-' + k).prop('hidden', show);
        if (k === 'fi') { $('#fiStrip').prop('hidden', show); }
        $(this).text(show ? 'Show as chart' : 'Show as table');
    });
    refresh();
})();
</script>
@endsection
