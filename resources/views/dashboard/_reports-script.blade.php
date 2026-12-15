{{--
    Dashboard > Reports (included after the page's own script). AxisCharts (public/axis-charts) loads the
    first time the tab opens (ApexCharts is already on the page for Overview), and the numbers come from
    one JSON endpoint (dashboard.reports-data) per range, cached on the server for a few minutes; Refresh
    skips the cache. Every chart card has "Show as table" and a plain empty state; a business that could
    not be loaded says so and the rest of the tab still shows.

    Colours: the businesses that take money keep one colour each, in sidebar order (d.colorOrder through
    AxisCharts.colorsFor), in the money charts, their own chart and the swatch by their name. LinkedIn,
    Studio and Lead Finder never share a chart with another business, so their one chart is a quiet navy.
--}}
<script>
(function () {
    'use strict';

    const DR = {
        data: @json(route('dashboard.reports-data')),
        apex: @json(URL::asset('build/libs/apexcharts/apexcharts.min.js')),
        axc: @json(URL::asset('axis-charts/axis-charts.js')),
        tab: @json($tab ?? 'overview')
    };
    const dr = { range: '30', data: null, started: false, req: null };
    let drLibs = null;

    // ---------- formats ----------

    const esc = (v) => String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (v) => Number(v || 0).toLocaleString('en-PH', { maximumFractionDigits: 0 });
    const peso = (v) => {
        const n = Number(v || 0);
        const dec = Math.abs(n) < 100 && !Number.isInteger(n) ? 2 : 0;
        return (n < 0 ? '−' : '') + '₱' + Math.abs(n).toLocaleString('en-PH', { minimumFractionDigits: dec, maximumFractionDigits: dec });
    };
    /* Tiles: ₱1.2M when large, else the full peso amount. */
    const pesoTile = (v) => (Math.abs(v) >= 1e6 ? '₱' + (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : peso(Math.round(v)));
    /* Axis ticks: short, the same way on every tick (₱500, ₱2k, ₱2.5k, ₱10k, ₱1.2M). */
    const pesoAxis = (v) => {
        const a = Math.abs(v);
        if (a >= 1e6) { return '₱' + (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M'; }
        if (a >= 1e3) { return '₱' + (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'k'; }
        return '₱' + Math.round(v).toLocaleString('en-PH');
    };
    const drTime = (ymd) => new Date(ymd + 'T00:00:00').getTime();
    const drDate = (ts, weekday) => new Date(ts).toLocaleDateString('en-US', weekday
        ? { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' });
    const drWhen = (d, ts) => (d.range.unit === 'week' ? 'Week of ' + drDate(ts) : drDate(ts, true));
    const drLabel = (d, ymd) => (d.range.unit === 'week' ? 'Week of ' : '') + drDate(drTime(ymd));
    const drPeriod = (d) => (d.range.unit === 'week' ? 'Week' : 'Day');

    function drValue(t) {
        if (t.value === null || t.value === undefined) { return '—'; }
        if (t.format === 'money') { return pesoTile(t.value); }
        if (t.format === 'signed') { return (t.value > 0 ? '+' : (t.value < 0 ? '−' : '')) + num(Math.abs(t.value)); }
        return num(t.value);
    }

    function drColor(d, key) {
        if (d.colorOrder.indexOf(key) >= 0) { return AxisCharts.colorsFor(d.colorOrder, [key])[0]; }
        return AxisCharts.palette.seq[600];
    }

    // ---------- loading ----------

    const drScript = (src) => new Promise(function (ok, no) {
        const s = document.createElement('script');
        s.src = src;
        s.onload = ok;
        s.onerror = function () { no(new Error('script')); };
        document.head.appendChild(s);
    });
    const drCharts = () => drLibs || (drLibs = (window.ApexCharts ? Promise.resolve() : drScript(DR.apex))
        .then(function () { return window.AxisCharts ? null : drScript(DR.axc); })
        .catch(function (e) { drLibs = null; throw e; }));

    function drLoad(fresh) {
        const $box = $('#dashReports');
        if (dr.data) { $box.addClass('dr-loading'); }   // the last numbers stay, dimmed, until the new ones come
        if (dr.req) { dr.req.abort(); }
        const req = $.ajax({ url: DR.data, data: fresh ? { range: dr.range, refresh: 1 } : { range: dr.range }, dataType: 'json' });
        dr.req = req;
        $('#drRefresh').prop('disabled', true);
        const done = function () {
            dr.req = null;
            $box.removeClass('dr-loading');
            $('#drRefresh').prop('disabled', false);
        };
        Promise.all([drCharts(), Promise.resolve(req)]).then(function (out) {
            if (req !== dr.req) { return; }
            done();
            const res = out[1];
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not load the report.'); return; }
            dr.data = res.data;
            drRender(res.data);
        }).catch(function (err) {
            if (req !== dr.req || (err && err.statusText === 'abort')) { return; }
            done();
            if (!dr.data) {
                $('#drKpis').html('<p class="text-danger mb-0"><i class="bx bx-error-circle me-1" aria-hidden="true"></i>Could not load the report. Press Refresh to try again.</p>');
            }
            const isHttp = err && typeof err === 'object' && 'status' in err;
            toastr.error(isHttp ? ((err.responseJSON && err.responseJSON.message) || 'Could not load the report.') : 'Could not load the charts. Reload the page to try again.');
        });
    }

    // ---------- pieces ----------

    const drEmpty = (icon, title, hint) => '<div class="axc-empty"><i class="bx ' + esc(icon) + '" aria-hidden="true"></i><p>' + esc(title) + '</p>'
        + (hint ? '<small>' + esc(hint) + '</small>' : '') + '</div>';

    const drHead = (id, title, sub) => '<div class="axc-card-head"><div><h5 class="axc-card-title">' + esc(title) + '</h5><div class="axc-card-sub">' + esc(sub || '') + '</div></div>'
        + '<button type="button" class="axc-table-toggle text-nowrap" data-card="' + esc(id) + '" aria-pressed="false" aria-controls="drt-' + esc(id) + '">Show as table</button></div>'
        + '<div class="dr-chart" id="drc-' + esc(id) + '"></div><div class="d-none" id="drt-' + esc(id) + '"></div>';

    const drCard = (id, title, sub, cls) => '<div class="' + cls + '"><div class="card h-100 mb-0"><div class="card-body">' + drHead(id, title, sub) + '</div></div></div>';

    function drEmptyInto(id, icon, title, hint) {
        const el = document.getElementById('drc-' + id);
        AxisCharts.clear(el);
        $(el).html(drEmpty(icon, title, hint)).removeClass('d-none');
        $('#drt-' + id).addClass('d-none');
        $('[data-card="' + id + '"]').addClass('d-none');
    }

    function drTable(id, head, rows) {
        $('#drt-' + id).html('<div class="table-responsive"><table class="table table-sm axc-table mb-0"><thead><tr>'
            + head.map((h, i) => '<th scope="col"' + (i ? ' class="text-end"' : '') + '>' + esc(h) + '</th>').join('') + '</tr></thead><tbody>'
            + (rows.length ? rows.map((r) => '<tr>' + r.map((c, i) => (i ? '<td class="text-end">' : '<td class="text-dark">') + esc(c) + '</td>').join('') + '</tr>').join('')
                : '<tr><td colspan="' + head.length + '" class="text-secondary">No results yet.</td></tr>')
            + '</tbody></table></div>');
    }

    /* Small whole counts: one tick per step (no 0.5 ticks that round to repeated labels). */
    const drCountAxis = (max) => (max <= 4 ? { min: 0, max: Math.max(1, max), tickAmount: Math.max(1, max), forceNiceScale: false } : {});

    /* A bar chart's value axis: ends on a round number, with room past the longest bar for its label. */
    const drAxis = (max, room) => {
        const top = Math.max(1, max) * room;
        if (top <= 4) { return { max: Math.ceil(top), tickAmount: Math.ceil(top) }; }
        // four or three round steps, whichever ends closer to the longest bar (four when even)
        return [4, 3].map(function (n) {
            const raw = top / n;
            const mag = Math.pow(10, Math.floor(Math.log10(raw)));
            const step = [1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10].map((m) => m * mag).find((x) => x >= raw && Number.isInteger(x)) || Math.ceil(raw);
            return { max: step * n, tickAmount: n };
        }).reduce((a, b) => (b.max < a.max ? b : a));
    };
    /* Labels at the bars' tips, centred and padded (figure spaces) to the widest one, so each starts 6px past its tip. */
    function drTips(texts) {
        const c = document.createElement('canvas').getContext('2d');
        c.font = '500 12px ' + getComputedStyle(document.getElementById('dashReports') || document.body).fontFamily;
        const w = (t) => c.measureText(t).width;
        const max = Math.max(0, ...texts.map(w));
        return {
            offsetX: Math.round(max / 2) + 6,
            texts: texts.map((t) => { let x = t; while (w(x + ' ') <= max + 0.5 && x.length < t.length + 20) { x += ' '; } return x; })
        };
    }

    /* Time axis: dates as real times (ApexCharts spaces the labels), four of them on a phone. */
    const drTimeAxis = () => ({ type: 'datetime', labels: { datetimeUTC: false, format: 'MMM d', hideOverlappingLabels: true } });
    const drNarrow = [{ breakpoint: 576, options: { xaxis: { tickAmount: 4 } } }];

    // ---------- render ----------

    function drClear() {
        document.querySelectorAll('#dashReports .dr-chart').forEach(function (el) { AxisCharts.clear(el); });
    }

    function drRender(d) {
        drClear();
        $('#drRangeLabel').text(d.range.label + (d.range.unit === 'week' ? ' · by week' : ' · by day'));
        $('#drUpdated').text('Updated ' + d.updated.label).attr('title', 'The numbers are kept for 5 minutes. Refresh reads them again now.');
        drTiles(d);
        drMoney(d);
        drSections(d);
    }

    function drChange(c) {
        if (!c) { return ''; }
        if (c.dir === 'up') {
            return '<span class="up"><i class="bx bx-up-arrow-alt" aria-hidden="true"></i>' + esc(c.pct === null ? 'Up from ' + c.text : c.text) + '</span>';
        }
        if (c.dir === 'down') {
            return '<span class="down"><i class="bx bx-down-arrow-alt" aria-hidden="true"></i>' + esc(c.text) + '</span>';
        }
        return esc(c.pct === null ? c.text.charAt(0).toUpperCase() + c.text.slice(1) : 'Same as ' + c.text.replace(/^.*?vs /, ''));
    }

    function drTile(t, spark) {
        const P = AxisCharts.palette;
        let value = esc(drValue(t));
        if (t.rate !== null && t.rate !== undefined) { value += '<span class="dr-rate">' + esc(AxisCharts.pct(t.rate)) + '</span>'; }
        let notes = '';
        if (t.status) {
            const good = t.status === 'good';
            notes += '<div class="axc-tile-note"><i class="bx ' + (good ? 'bx-check-circle' : 'bx-time-five') + ' me-1" style="color:'
                + (good ? P.status.good : P.status.warning) + '" aria-hidden="true"></i>' + esc(t.note || '') + '</div>';
        } else {
            if (t.change) { notes += '<div class="axc-tile-note">' + drChange(t.change) + '</div>'; }
            if (t.note) { notes += '<div class="axc-tile-note">' + esc(t.note) + '</div>'; }
        }
        return '<div class="axc-tile"><div class="axc-tile-label">' + esc(t.label) + '</div><div class="axc-tile-value">' + value + '</div>' + notes
            + (spark ? '<div class="axc-tile-spark dr-chart" id="' + esc(spark) + '"></div>' : '') + '</div>';
    }

    function drTiles(d) {
        $('#drKpis').html(d.kpis.map((k) => drTile(k, k.spark ? 'drSpark-' + k.key : null)).join(''));
        d.kpis.forEach(function (k) {
            const data = k.spark || [];
            if (data.length < 2 || !data.some((v) => v > 0)) { $('#drSpark-' + k.key).remove(); return; }
            AxisCharts.render('#drSpark-' + k.key, AxisCharts.base('area', {
                chart: { height: 34, sparkline: { enabled: true }, animations: { enabled: false } },
                series: [{ name: k.label, data: data }],
                colors: [AxisCharts.palette.ink2],   // every business added up: no one business's colour
                stroke: { width: 1.5 },
                xaxis: { categories: d.keys },
                yaxis: { min: 0 },
                legend: { show: false },
                tooltip: {
                    x: { show: true, formatter: (v, o) => drLabel(d, d.keys[o.dataPointIndex]) },
                    y: { formatter: (v) => (k.format === 'money' ? peso(v) : num(v)) },
                    marker: { show: false }
                }
            }));
        });
    }

    function drMoney(d) {
        const m = d.money;
        const keys = d.colorOrder.filter((k) => m.series[k] && m.series[k].some((v) => v > 0));
        const per = d.range.unit === 'week' ? 'By week' : 'By day';
        let html = '<div class="row g-3 mb-3">'
            + drCard('money-days', 'Money in by business', per + ' · in pesos' + (m.refunds > 0 ? ' · before ' + peso(m.refunds) + ' of refunds' : ''), 'col-xl-8')
            + drCard('money-rank', 'Money in, largest first', 'This range, in pesos', 'col-xl-4')
            + '</div>';
        $('#drMoney').html(html + (m.notes.length ? '<ul class="dr-notes mb-3 mt-n2">' + m.notes.map((n) => '<li>' + esc(n) + '</li>').join('') + '</ul>' : ''));

        // by day (or week), stacked: one colour per business
        const loaded = d.colorOrder.filter((k) => m.series[k]);
        drTable('money-days', [drPeriod(d)].concat(loaded.map((k) => d.names[k]), ['Total']), d.keys.map((key, i) => {
            const vals = loaded.map((k) => m.series[k][i] || 0);
            return [drLabel(d, key)].concat(vals.map(peso), [peso(vals.reduce((a, b) => a + b, 0))]);
        }));
        if (!keys.length) {
            drEmptyInto('money-days', 'bx-wallet', 'No results yet',
                'Sales and payments show here by day once anee.io, TouristGuidePh, Games, Streamr, Meetly or the stores take money in this range.');
        } else {
            AxisCharts.render('#drc-money-days', AxisCharts.base('bar', {
                chart: { stacked: true, height: 300 },
                series: keys.map((k) => ({ name: d.names[k], data: m.series[k].map((v, i) => ({ x: drTime(d.keys[i]), y: v })) })),
                colors: AxisCharts.colorsFor(d.colorOrder, keys),
                plotOptions: { bar: { columnWidth: d.keys.length > 40 ? '80%' : '62%', borderRadius: 3, borderRadiusWhenStacked: 'last' } },
                xaxis: drTimeAxis(),
                yaxis: { labels: { formatter: pesoAxis } },
                legend: { show: keys.length >= 2 },
                tooltip: { shared: true, intersect: false, x: { formatter: (v) => drWhen(d, v) }, y: { formatter: (v) => peso(v) } },
                responsive: drNarrow
            }));
        }

        // the range's totals, largest first
        const rows = m.totals.filter((t) => t.amount > 0);
        const none = m.totals.filter((t) => !(t.amount > 0)).map((t) => t.name);
        drTable('money-rank', ['Business', 'Money in', 'Paid orders'], m.totals.map((t) => [t.name, peso(t.amount), num(t.orders)]));
        if (!rows.length) {
            drEmptyInto('money-rank', 'bx-bar-chart-alt-2', 'No results yet', 'Each business that took money in this range shows here, largest first.');
            return;
        }
        const P = AxisCharts.palette;
        const ax = drAxis(Math.max(...rows.map((t) => t.amount)), 1.3);
        const tips = drTips(rows.map((t) => pesoTile(t.amount)));
        AxisCharts.render('#drc-money-rank', AxisCharts.base('bar', {
            chart: { height: Math.max(170, rows.length * 40 + 50) },
            series: [{ name: 'Money in', data: rows.map((t) => t.amount) }],
            colors: rows.map((t) => drColor(d, t.key)),
            plotOptions: { bar: { horizontal: true, distributed: true, barHeight: '62%', borderRadius: 3, dataLabels: { position: 'top' } } },
            dataLabels: {
                enabled: true, textAnchor: 'middle', offsetX: tips.offsetX,
                style: { colors: [P.ink], fontSize: '12px', fontWeight: 500 },
                formatter: (v, o) => tips.texts[o.dataPointIndex]
            },
            xaxis: { categories: rows.map((t) => t.name), min: 0, max: ax.max, tickAmount: ax.tickAmount, labels: { formatter: (v) => pesoAxis(Math.round(v)) } },
            yaxis: { labels: { maxWidth: 130, formatter: (v) => v } },
            grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
            legend: { show: false },
            tooltip: { shared: false, intersect: false, y: { formatter: (v, o) => peso(v) + ' · ' + num(rows[o.dataPointIndex].orders) + ' paid' } }
        }));
        if (none.length) {
            $('#drc-money-rank').after('<p class="small text-secondary mt-2 mb-0">Nothing in this range: ' + esc(none.join(', ')) + '.</p>');
        }
    }

    function drSections(d) {
        $('#drSections').html(d.sections.map((s) => drSection(d, s)).join(''));
        d.sections.forEach(function (s) { if (s.ok) { drChart(d, s); } });
    }

    function drSection(d, s) {
        const icon = s.img ? '<img src="' + esc(s.img) + '" alt="">' : '<i class="bx ' + esc(s.bx) + '" aria-hidden="true"></i>';
        const swatch = d.colorOrder.indexOf(s.key) >= 0
            ? '<span class="dr-key" style="background:' + drColor(d, s.key) + '" title="Its colour in the money charts" aria-hidden="true"></span>' : '';
        const head = '<div class="dr-biz-head"><span class="dr-biz-icon">' + icon + '</span><h5 class="dr-biz-name">' + esc(s.name) + '</h5>' + swatch
            + (s.mine ? '<span class="badge bg-light text-dark">Your numbers</span>' : '')
            + (s.link ? '<a class="dr-open text-primary" href="' + esc(s.link) + '">Open ' + esc(s.name) + '<i class="bx bx-right-arrow-alt ms-1" aria-hidden="true"></i></a>' : '')
            + '</div>';
        let body;
        if (!s.ok) {
            body = '<div class="axc-empty py-3"><i class="bx bx-error-circle" aria-hidden="true"></i><p>Could not load this part</p>'
                + '<small>The rest of the report is fine. Press Refresh to try again; the error is in the log.</small></div>';
        } else {
            const id = 'biz-' + s.key;
            body = (s.note ? '<p class="small text-secondary mb-2"><i class="bx bx-info-circle me-1" aria-hidden="true"></i>' + esc(s.note) + '</p>' : '')
                + '<div class="row g-3"><div class="col-xl-7"><div class="axc-kpis dr-tiles' + (s.tiles.length === 4 ? ' dr-tiles-4' : '') + '">'
                + s.tiles.map((t) => drTile(t)).join('') + '</div></div>'
                + '<div class="col-xl-5"><div class="dr-chart-box">' + drHead(id, s.chart.title, s.chart.sub + ' · ' + (d.range.unit === 'week' ? 'by week' : 'by day')) + '</div></div></div>';
        }
        return '<section class="card mb-3" id="biz-' + esc(s.key) + '" aria-label="' + esc(s.name) + '"><div class="card-body">' + head + body + '</div></section>';
    }

    function drChart(d, s) {
        const c = s.chart;
        const id = 'biz-' + s.key;
        const money = c.format === 'money';
        drTable(id, [drPeriod(d), c.title], d.keys.map((k, i) => [drLabel(d, k), money ? peso(c.data[i]) : num(c.data[i])]));
        if (!c.data.some((v) => v > 0)) {
            drEmptyInto(id, c.icon, 'No results yet', c.hint);
            return;
        }
        const max = Math.max(...c.data);
        AxisCharts.render('#drc-' + id, AxisCharts.base('bar', {
            chart: { height: 190 },
            series: [{ name: c.title, data: c.data.map((v, i) => ({ x: drTime(d.keys[i]), y: v })) }],
            colors: [drColor(d, s.key)],
            plotOptions: { bar: { columnWidth: d.keys.length > 40 ? '80%' : '62%', borderRadius: 3 } },
            xaxis: drTimeAxis(),
            yaxis: AxisCharts.merge({ labels: { formatter: money ? pesoAxis : (v) => AxisCharts.fmt(Math.round(v)) } }, money ? {} : drCountAxis(max)),
            legend: { show: false },
            tooltip: { x: { formatter: (v) => drWhen(d, v) }, y: { formatter: (v) => (money ? peso(v) : num(v)) } },
            responsive: drNarrow
        }));
    }

    // ---------- filters, table switch, the tab ----------

    $('#dashReports').on('click', '.axc-range button', function () {
        dr.range = String($(this).data('range'));
        $('#dashReports .axc-range button').each(function () {
            const on = String($(this).data('range')) === dr.range;
            $(this).toggleClass('active', on).attr('aria-pressed', on ? 'true' : 'false');
        });
        drLoad(false);
    });
    $('#drRefresh').on('click', function () { drLoad(true); });
    $('#dashReports').on('click', '.axc-table-toggle', function () {
        const id = $(this).data('card');
        const table = $(this).attr('aria-pressed') !== 'true';
        $(this).attr('aria-pressed', table ? 'true' : 'false').text(table ? 'Show as chart' : 'Show as table');
        $('#drc-' + id).toggleClass('d-none', table);
        $('#drt-' + id).toggleClass('d-none', !table);
        if (!table) { window.dispatchEvent(new Event('resize')); }   // a chart drawn while hidden takes its width again
    });

    const drSetTab = (tab) => {
        const u = new URL(window.location.href);
        if (tab === 'reports') { u.searchParams.set('tab', 'reports'); } else { u.searchParams.delete('tab'); }
        window.history.replaceState(null, '', u.toString());
    };
    const drOpen = () => {
        if (!dr.started) { dr.started = true; drLoad(false); return; }
        window.dispatchEvent(new Event('resize'));   // charts drawn while the tab was hidden take their width again
    };
    $('#tabReportsBtn').on('shown.bs.tab', function () { drSetTab('reports'); drOpen(); });
    $('#tabOverviewBtn').on('shown.bs.tab', function () { drSetTab('overview'); });
    if (DR.tab === 'reports') { drOpen(); }
})();
</script>
