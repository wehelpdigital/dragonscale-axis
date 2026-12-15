/*
 * DS AXIS Studio: Flows > Reports (2026-12-15, the user: "for the flows have another tab to have
 * better reporting with graphics to make it easier for the results so far to see").
 *
 * The Reports tab beside Flow: a filter row (7 / 30 / 90 days / All, a company, a platform), a row
 * of KPI tiles, then chart cards — what went out each day by place, link clicks each day,
 * followers gained, clicks by hour, went out / failed and clicks by place and by company, the
 * most-clicked posts and groups, clicks by kind of post. Every card can show its numbers as a
 * table. Drawn with the shared DS AXIS chart look (public/axis-charts: AxisCharts.base / render /
 * colorsFor); places and companies keep one colour each in a FIXED order (C.reportPlaces,
 * C.companies), the ninth place on is folded into "Other".
 *
 * Data: window.STUDIO_FLOWS.routes.report (?days=&brand=&platform=), loaded the first time the tab
 * opens and on every filter change (no page reload). ?tab=reports opens the tab; the filters ride
 * along in the address as range / company / platform.
 *
 * Classic script, loaded after apexcharts, axis-charts.js, studio-core.js and studio-flows.js.
 */
$(function () {
    'use strict';

    const C = window.STUDIO_FLOWS;
    const pane = document.getElementById('flViewReports');
    if (!C || !pane) {
        return;
    }
    const flowPane = document.getElementById('flViewFlow');
    const A = window.AxisCharts;
    const esc = Studio.esc;

    // ---------------- the fixed orders (colour follows the entity, never its rank) ----------------
    const PLACES = (C.reportPlaces || []).map((p) => p.key);
    const PLACE = {};
    (C.reportPlaces || []).forEach((p) => { PLACE[p.key] = p; });
    const COMPANY_KEYS = (C.companies || []).map((c) => 'b' + c.id);
    const SLOTS = A ? A.palette.series.length : 8;
    const ONE = A ? A.palette.seq[500] : '#2370cd';           // one measure = one hue
    const BAD = A ? A.palette.status.critical : '#dc3c3d';    // state only, always with ✕ and words
    const GREY = A ? A.palette.other : '#b5b5b5';

    // ---------------- state (the filters can come from the address) ----------------
    const q = new URLSearchParams(location.search);
    const has = (sel, v) => !!document.querySelector(sel + ' option[value="' + CSS.escape(String(v)) + '"]');
    const S = {
        days: q.has('range') && [7, 30, 90, 0].includes(Number(q.get('range'))) ? Number(q.get('range')) : 30,
        brand: q.get('company') && has('#frBrand', q.get('company')) ? String(q.get('company')) : '',
        platform: q.get('platform') && has('#frPlatform', q.get('platform')) ? String(q.get('platform')) : '',
        data: null,
        loaded: false,
        seq: 0,
        asTable: {},   // card => showing its table
        cards: {},     // card => what it shows (for the table switch)
        apex: {},      // card => its ApexCharts instance
        sparks: [],    // the KPI tiles' sparklines
    };

    // ---------------- small helpers ----------------
    const fmt = (v) => (A ? A.fmt(v) : String(v));
    const full = (v) => (v === null || v === undefined ? '–' : Number(v).toLocaleString());
    const plural = (n, one, many) => full(n) + ' ' + (Number(n) === 1 ? one : (many || one + 's'));
    const sum = (list) => (list || []).reduce((t, v) => t + (Number(v) || 0), 0);
    const signed = (v) => (v === null || v === undefined ? '–' : (v > 0 ? '+' : '') + full(v));
    const cut = (s, max) => (String(s || '').length > max ? String(s).slice(0, max - 1) + '…' : String(s || ''));
    const placeLabel = (k) => (PLACE[k] ? PLACE[k].label : (k === 'other' ? 'Other links' : String(k)));
    const isDark = () => document.documentElement.getAttribute('data-bs-theme') === 'dark' || document.body.getAttribute('data-bs-theme') === 'dark';
    const emptyHtml = (icon, hint) => '<div class="axc-empty"><i class="bx ' + esc(icon || 'bx-bar-chart-alt-2') + '"></i><p>No results yet</p><small>' + esc(hint) + '</small></div>';
    const hourName = (h) => (h === 0 ? '12 AM' : h < 12 ? h + ' AM' : h === 12 ? '12 PM' : (h - 12) + ' PM');

    /** Small counts get whole-number ticks only (no "0.5 clicks"). */
    function wholeTicks(max) {
        max = Math.max(0, Math.ceil(Number(max) || 0));
        if (max === 0) return { max: 1, tickAmount: 1 };
        return max <= 5 ? { max: max, tickAmount: max } : {};
    }
    const whole = (v) => (Math.abs(v - Math.round(v)) < 1e-9 ? fmt(Math.round(v)) : '');

    /** The chart's own dark answer (axis-charts.js has none yet): inks, grid, tooltip and the gap between bars. */
    function themed(opts) {
        if (!isDark()) return opts;
        const ink2 = '#a6b0cf';
        const grid = '#32394e';
        const card = pane.querySelector('.card');
        const surface = card ? getComputedStyle(card).backgroundColor : '#2a3042';
        return A.merge(opts, {
            chart: { foreColor: ink2 },
            grid: { borderColor: grid },
            xaxis: { axisBorder: { color: grid }, labels: { style: { colors: ink2 } } },
            yaxis: { labels: { style: { colors: ink2 } } },
            legend: { labels: { colors: ink2 } },
            tooltip: { theme: 'dark' },
            stroke: opts.chart && opts.chart.type === 'bar' ? { colors: [surface] } : {},
            // the markers' ring (and ApexCharts' zero-size "null point" markers) in the card's colour, not white:
            // white rings drew a dotted line across the days before a first follower read
            markers: { strokeColors: surface },
        });
    }

    // ---------------- time axis ----------------
    const ts = (b) => {
        const [y, m, d] = String(b.date).split('-').map(Number);
        return Date.UTC(y, m - 1, d);
    };
    const timeAxis = () => ({
        type: 'datetime',
        labels: { datetimeUTC: true, hideOverlappingLabels: true, datetimeFormatter: { year: 'yyyy', month: 'MMM d', day: 'MMM d', hour: 'MMM d' } },
        tooltip: { enabled: false },
    });
    const onTime = (B, list) => list.map((v, i) => ({ x: ts(B[i]), y: v }));
    const bucketTitle = (B) => (v, o) => (o && B[o.dataPointIndex] ? B[o.dataPointIndex].title : '');
    const firstCol = (d) => (d.range.bucket === 'week' ? 'Week' : 'Day');

    // ---------------- a card: its chart (or HTML), its table, or its empty state ----------------
    const cardEl = (key) => pane.querySelector('[data-card="' + key + '"]');
    const wrapEl = (key) => pane.querySelector('[data-card-wrap="' + key + '"]');

    function table(head, rows) {
        return '<table class="table table-sm axc-table mb-0"><thead><tr>'
            + head.map((h, i) => '<th scope="col"' + (i ? ' class="text-end"' : '') + '>' + esc(h) + '</th>').join('')
            + '</tr></thead><tbody>'
            + rows.map((r) => '<tr>' + r.map((c, i) => (i ? '<td class="text-end">' + esc(c) + '</td>' : '<th scope="row" class="fw-normal text-dark">' + esc(c) + '</th>')).join('') + '</tr>').join('')
            + '</tbody></table>';
    }

    /**
     * A chart whose box is hidden or replaced is destroyed: ApexCharts redraws on every resize, and
     * a box with no width draws NaN. Hidden cards, the hidden tab and replaced sparklines all go.
     */
    function kill(c) {
        if (!c) return;
        // ApexCharts queues a redraw 150 ms after a window resize; destroying the chart with that
        // redraw still queued draws the gone chart with no width ("NaN"), so cancel it first
        // (as AxisCharts.render does for a chart it replaces).
        try { clearTimeout(c.w && c.w.globals && c.w.globals.resizeTimer); } catch (e) { /* ignore */ }
        try { c.destroy(); } catch (e) { /* already gone */ }
    }
    function dropSparks() {
        S.sparks.forEach(kill);
        S.sparks = [];
    }
    function dropAll() {
        Object.keys(S.apex).forEach(forget);
        dropSparks();
    }

    function forget(key) {
        if (S.apex[key]) {
            kill(S.apex[key]);
            S.apex[key] = null;
        }
    }

    /** spec: { empty: 'hint' } or { opts | html, table }; `sub` replaces the card's subtitle. */
    function put(key, spec) {
        const el = cardEl(key);
        if (!el) return;
        S.cards[key] = spec;
        const chart = el.querySelector('[data-chart]');
        const tbl = el.querySelector('[data-table]');
        const toggle = el.querySelector('[data-table-toggle]');
        if (spec.sub) el.querySelector('[data-sub]').textContent = spec.sub;
        forget(key);
        if (spec.empty) {
            chart.innerHTML = emptyHtml(el.dataset.emptyIcon, spec.empty);
            chart.hidden = false;
            tbl.hidden = true;
            tbl.innerHTML = '';
            toggle.hidden = true;
            return;
        }
        const asTable = !!S.asTable[key];
        toggle.hidden = false;
        toggle.setAttribute('aria-pressed', asTable ? 'true' : 'false');
        toggle.innerHTML = asTable ? '<i class="bx bx-bar-chart-alt-2 me-1"></i>Show as chart' : '<i class="bx bx-table me-1"></i>Show as table';
        tbl.innerHTML = spec.table;
        tbl.hidden = !asTable;
        chart.hidden = asTable;
        if (asTable) {
            chart.innerHTML = '';
        } else if (spec.html) {
            chart.innerHTML = spec.html;
        } else {
            chart.innerHTML = '<div class="fr-apex"></div>' + (spec.after || '');
            S.apex[key] = A.render(chart.firstChild, themed(spec.opts));
        }
    }

    // ---------------- KPI tiles ----------------
    function tiles(d) {
        const k = d.kpis;
        const B = d.buckets;
        const activity = k.published.n + k.groups.n + k.profile.n + k.clicks.n + k.failed.n > 0;
        const f = k.followers;
        const list = [
            {
                icon: 'bx-send', label: 'Posts published', n: k.published.n, spark: k.published.spark,
                note: k.published.n ? 'from ' + plural(k.published.posts, 'Studio post') : '',
                hint: 'A post counts once it is live on a platform. Schedule one in Studio > Scheduler.',
            },
            {
                icon: 'bx-group', label: 'Shared in Facebook groups', n: k.groups.n, spark: k.groups.spark,
                note: [k.groups.waiting ? full(k.groups.waiting) + ' waiting for the group admins' : '', k.groups.declined ? full(k.groups.declined) + ' declined' : ''].filter(Boolean).join(' · '),
                hint: 'A group share counts once the group shows it (Studio > FB Groups).',
            },
            {
                icon: 'bx-user-circle', label: 'Shared to my profile', n: k.profile.n, spark: k.profile.spark, note: '',
                hint: 'A share counts once it is on your Facebook profile.',
            },
            {
                icon: 'bx-pointer', label: 'Link clicks', n: k.clicks.n, spark: k.clicks.spark,
                note: k.clicks.n ? plural(k.clicks.unique, 'person', 'people') + ' (first click of the day)' : '',
                hint: 'A click counts when someone opens a tracked link in a post (Studio > Settings > Links).',
            },
            {
                icon: 'bx-error-circle', label: 'Failed', n: k.failed.n, spark: k.failed.spark, bad: true, keepZero: activity,
                note: k.failed.n
                    ? '<span class="fr-bad"><i class="bx bx-x-circle"></i> did not go out:</span> ' + esc([k.failed.posts ? plural(k.failed.posts, 'post') : '', k.failed.shares ? plural(k.failed.shares, 'share') : ''].filter(Boolean).join(', '))
                    : '<span class="fr-good"><i class="bx bx-check-circle"></i> Nothing failed</span>',
                html: true,
                hint: 'Posts and shares that could not go out show here, with the reason in Studio > Logs.',
            },
            {
                icon: 'bx-user-plus', label: 'Followers gained', n: f ? f.gained : null, value: f ? signed(f.gained) : null, keepZero: !!f,
                note: f ? full(f.now) + ' followers now on ' + plural(f.pages, 'page') : '',
                hint: 'Studio reads each connected page\'s followers once a day after 6 AM (Studio > Page growth).',
            },
            {
                icon: 'bx-show', label: 'Views', n: k.views ? k.views.n : null, spark: k.views ? k.views.spark : null, keepZero: !!(k.views && k.views.n !== null),
                note: 'Daily numbers from Facebook and Instagram',
                hint: 'Facebook Pages and Instagram give daily views once their insights are switched on.',
            },
            {
                icon: 'bx-like', label: 'Engagements', n: k.engagements ? k.engagements.n : null, spark: k.engagements ? k.engagements.spark : null, keepZero: !!(k.engagements && k.engagements.n !== null),
                note: 'Reactions, comments and shares the pages report',
                hint: 'Facebook Pages and Instagram give daily engagements once their insights are switched on.',
            },
        ];
        dropSparks();
        $('#frKpis').html(list.map((t, i) => {
            const label = '<div class="axc-tile-label"><i class="bx ' + t.icon + (t.bad ? ' fr-bad' : '') + '"></i>' + esc(t.label) + '</div>';
            const empty = t.n === null || t.n === undefined || (Number(t.n) === 0 && !t.keepZero);
            if (empty) {
                return '<div class="axc-tile is-empty">' + label + '<div class="axc-empty fr-tile-empty"><p><i class="bx bx-info-circle"></i>No results yet</p><small>' + esc(t.hint) + '</small></div></div>';
            }
            const spark = t.spark && B.length > 1 && sum(t.spark) > 0;
            return '<div class="axc-tile">' + label
                + '<div class="axc-tile-value">' + esc(t.value !== undefined && t.value !== null ? t.value : full(t.n)) + '</div>'
                + (t.note ? '<div class="axc-tile-note">' + (t.html ? t.note : esc(t.note)) + '</div>' : '')
                + (spark ? '<div class="axc-tile-spark" data-spark="' + i + '"></div>' : '')
                + '</div>';
        }).join(''));
        if (!A) return;
        $('#frKpis [data-spark]').each(function () {
            const t = list[Number(this.dataset.spark)];
            S.sparks.push(A.render(this, themed(A.base('area', {
                chart: { type: 'area', height: 34, sparkline: { enabled: true }, animations: { enabled: false } },
                series: [{ name: t.label, data: t.spark.map((v) => (v === null ? null : Number(v))) }],
                colors: [t.bad ? BAD : ONE],
                stroke: { width: 2 },
                yaxis: { min: 0 },
                xaxis: { categories: B.map((b) => b.title) },
                tooltip: { fixed: { enabled: false }, x: { show: true }, y: { title: { formatter: () => '' }, formatter: (v) => full(v) }, marker: { show: false } },
            }))));
        });
    }

    // ---------------- over time ----------------
    function drawOut(d) {
        const B = d.buckets;
        const rows = (d.out || []).filter((s) => sum(s.data) > 0);
        if (!rows.length) {
            put('out', { empty: 'Nothing went out in this range. A post counts once it is live on a platform; a share once it is up in the group or on your profile.' });
            return;
        }
        // the first eight places keep their slot colour; any later place is added into "Other"
        const series = [];
        let other = null;
        const otherNames = [];
        rows.forEach((s) => {
            const i = PLACES.indexOf(s.key);
            if (i >= 0 && i < SLOTS) {
                series.push({ key: s.key, name: placeLabel(s.key), data: s.data.slice() });
            } else {
                other = other ? other.map((v, j) => v + s.data[j]) : s.data.slice();
                otherNames.push(placeLabel(s.key));
            }
        });
        if (other) series.push({ key: 'other', name: 'Other (' + otherNames.join(', ') + ')', data: other });
        const totals = B.map((_, i) => rows.reduce((t, s) => t + s.data[i], 0));
        put('out', {
            opts: A.base('bar', {
                chart: { type: 'bar', stacked: true, height: 300 },
                colors: A.colorsFor(PLACES, series.map((s) => s.key)),
                series: series.map((s) => ({ name: s.name, data: onTime(B, s.data) })),
                stroke: { width: B.length > 40 ? 1 : 2 }, // the gap between stacked parts, thinner when columns are thin
                xaxis: timeAxis(),
                yaxis: Object.assign({ labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, totals))),
                plotOptions: { bar: { columnWidth: B.length > 40 ? '78%' : '58%', borderRadiusWhenStacked: 'last' } },
                legend: { show: series.length >= 2 },
                tooltip: { shared: true, intersect: false, x: { formatter: bucketTitle(B) }, y: { formatter: (v) => full(v) } },
                // a phone: the legend wraps to several rows, so more height for the plot, and
                // columns a few pixels wide get no gap ring (it would eat them)
                responsive: [{ breakpoint: 576, options: { chart: { height: 400 }, stroke: { width: B.length > 14 ? 0 : 1 }, plotOptions: { bar: { columnWidth: '80%' } } } }],
            }),
            table: table([firstCol(d)].concat(rows.map((s) => placeLabel(s.key)), ['Total']),
                B.map((b, i) => [b.title].concat(rows.map((s) => full(s.data[i])), [full(totals[i])]))),
        });
    }

    function drawClicks(d) {
        const B = d.buckets;
        const n = d.clicks.n;
        const u = d.clicks.unique;
        if (!sum(n)) {
            put('clicks', { empty: 'No clicks in this range. A click counts when someone opens a tracked link in a post or share.' });
            return;
        }
        put('clicks', {
            opts: A.base('bar', {
                chart: { type: 'bar', height: 300 },
                colors: [ONE],
                series: [{ name: 'Clicks', data: onTime(B, n) }],
                stroke: { width: 0 }, // one series with gaps between columns: no 2px ring eating thin columns
                xaxis: timeAxis(),
                yaxis: Object.assign({ labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, n))),
                plotOptions: { bar: { columnWidth: B.length > 40 ? '82%' : '70%' } },
                legend: { show: false },
                tooltip: { shared: true, intersect: false, x: { formatter: bucketTitle(B) }, y: { formatter: (v, o) => plural(v, 'click') + ' · ' + plural(u[o.dataPointIndex], 'person', 'people') } },
            }),
            table: table([firstCol(d), 'Clicks', 'People'], B.map((b, i) => [b.title, full(n[i]), full(u[i])])),
        });
    }

    function drawFollowers(d) {
        const B = d.buckets;
        const F = d.followers || { by: 'company', list: [] };
        const list = (F.list || []).filter((s) => s.gained.some((v) => v !== null));
        const sub = F.by === 'page' ? 'Change since the start of the range, per page (the line under each name)' : 'Change since the start of the range, per company (all its pages added up)';
        if (!list.length) {
            put('followers', { sub, empty: 'No follower numbers in this range. Studio reads each connected page once a day after 6 AM (Studio > Page growth).' });
            return;
        }
        const keys = F.by === 'page' ? PLACES : COMPANY_KEYS;
        const seen = {};
        const dash = list.map((s) => { const again = !!seen[s.colorKey]; seen[s.colorKey] = true; return again ? 5 : 0; });
        const values = [].concat.apply([], list.map((s) => s.gained.filter((v) => v !== null)));
        const lo = Math.min.apply(null, values.concat([0]));
        const hi = Math.max.apply(null, values.concat([0]));
        const ticks = hi - lo <= 5 ? { min: lo, max: hi === lo ? lo + 1 : hi, tickAmount: Math.max(1, hi - lo) } : { min: lo < 0 ? undefined : 0 };
        put('followers', {
            sub,
            opts: A.base('line', {
                chart: { type: 'line', height: 300 },
                colors: A.colorsFor(keys, list.map((s) => s.colorKey)),
                series: list.map((s) => ({ name: s.label, data: onTime(B, s.gained) })),
                stroke: { width: 2, dashArray: dash },
                markers: { size: list.map((s) => (s.gained.filter((v) => v !== null).length <= 3 ? 5 : 0)) },
                xaxis: timeAxis(),
                yaxis: Object.assign({ forceNiceScale: hi - lo > 5, labels: { formatter: (v) => (whole(v) === '' ? '' : signed(Math.round(v))) } }, ticks),
                legend: { show: list.length >= 2 },
                tooltip: { x: { formatter: bucketTitle(B) }, y: { formatter: (v, o) => (v === null || v === undefined ? 'not read yet' : signed(v) + ' (' + plural(list[o.seriesIndex].total[o.dataPointIndex], 'follower') + ')') } },
            }),
            table: table([firstCol(d)].concat([].concat.apply([], list.map((s) => [s.label + ': gained', s.label + ': followers']))),
                B.map((b, i) => [b.title].concat([].concat.apply([], list.map((s) => [signed(s.gained[i]), full(s.total[i])]))))),
        });
    }

    function drawHours(d) {
        const H = d.hours || [];
        if (!sum(H)) {
            put('hours', { empty: 'No clicks in this range yet. Once people open your links, the busiest hours show here.' });
            return;
        }
        put('hours', {
            opts: A.base('bar', {
                chart: { type: 'bar', height: 300 },
                colors: [ONE],
                series: [{ name: 'Clicks', data: H }],
                stroke: { width: 0 },
                xaxis: { type: 'category', categories: H.map((_, h) => String(h)), labels: { rotate: 0, hideOverlappingLabels: false, formatter: (v) => (Number(v) % 6 === 0 ? hourName(Number(v)) : '') }, tickPlacement: 'on' },
                yaxis: Object.assign({ labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, H))),
                plotOptions: { bar: { columnWidth: '72%' } },
                legend: { show: false },
                tooltip: { shared: true, intersect: false, x: { formatter: (v, o) => hourName(o.dataPointIndex) + ' – ' + hourName((o.dataPointIndex + 1) % 24) }, y: { formatter: (v) => plural(v, 'click') } },
            }),
            table: table(['Hour (Manila)', 'Clicks'], H.map((v, h) => [hourName(h) + ' – ' + hourName((h + 1) % 24), full(v)])),
        });
    }

    // ---------------- per place / company (largest first) ----------------
    /** Horizontal bars: rows [{label, title?}], series [{name, data}], one colour per series (or per bar). */
    function hbar(rows, series, colors, opts) {
        opts = opts || {};
        const totals = rows.map((_, i) => series.reduce((t, s) => t + (Number(s.data[i]) || 0), 0));
        return A.base('bar', {
            chart: { type: 'bar', stacked: series.length > 1, height: Math.max(150, 62 + rows.length * 36) },
            colors,
            series,
            plotOptions: { bar: { horizontal: true, barHeight: '64%', distributed: !!opts.distributed, borderRadiusWhenStacked: 'last' } },
            grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
            // min 0 here: base()'s yaxis.min does not reach the value axis of a horizontal bar (a −10 tick)
            xaxis: Object.assign({ min: 0, categories: rows.map((r) => cut(r.label, 30)), labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, totals.concat([0])))),
            yaxis: { min: undefined, forceNiceScale: false, labels: { formatter: (v) => v, maxWidth: 190 } },
            legend: { show: series.length >= 2 && !opts.distributed },
            tooltip: { shared: false, intersect: true, x: { formatter: (v, o) => (rows[o.dataPointIndex] ? rows[o.dataPointIndex].title || rows[o.dataPointIndex].label : v) }, y: { formatter: (v) => full(v) } },
        });
    }

    function wentOut(key, rows, nameHead, hint) {
        rows = rows.filter((r) => r.published + r.failed > 0).sort((a, b) => (b.published + b.failed) - (a.published + a.failed) || b.published - a.published);
        if (!rows.length) {
            put(key, { empty: hint });
            return;
        }
        put(key, {
            opts: hbar(rows, [{ name: 'Went out', data: rows.map((r) => r.published) }, { name: '✕ Failed', data: rows.map((r) => r.failed) }], [ONE, BAD]),
            table: table([nameHead, 'Went out', 'Failed', 'Went out of all tries'], rows.map((r) => [r.label, full(r.published), full(r.failed), Math.round(r.published / (r.published + r.failed) * 100) + '%'])),
        });
    }

    /** Ranked bars of clicks: the top 10, the rest added up as one gray "Other" bar. */
    function ranked(key, rows, other, nameHead, hint) {
        rows = rows.filter((r) => r.clicks > 0).sort((a, b) => b.clicks - a.clicks);
        let rest = other ? Number(other.clicks) || 0 : 0;
        let restCount = other ? Number(other.count) || 0 : 0;
        if (rows.length > 10) {
            rest += sum(rows.slice(10).map((r) => r.clicks));
            restCount += rows.length - 10;
            rows = rows.slice(0, 10);
        }
        if (!rows.length && !rest) {
            put(key, { empty: hint });
            return;
        }
        const otherRow = rest > 0 ? { label: 'Other' + (restCount ? ' (' + full(restCount) + ' more)' : ''), title: 'Everything else, added up', clicks: rest, other: true } : null;
        // an "Other" larger than the top bar would squash the top 10 into slivers: it stays in the table and a note
        const top = rows.length ? rows[0].clicks : 0;
        const drawOther = otherRow && (!rows.length || otherRow.clicks <= top);
        const bars = drawOther ? rows.concat([otherRow]) : rows.slice();
        const note = otherRow && !drawOther
            ? '<small class="text-secondary d-block mt-1"><i class="bx bx-info-circle me-1"></i>' + esc(otherRow.label + ': ' + plural(otherRow.clicks, 'click') + ' added up, more than the top one, so it is left out of the bars (it is in the table).') + '</small>'
            : '';
        const all = otherRow ? rows.concat([otherRow]) : rows;
        put(key, {
            opts: hbar(bars, [{ name: 'Clicks', data: bars.map((r) => r.clicks) }], bars.map((r) => (r.other ? GREY : ONE)), { distributed: true }),
            after: note,
            table: table([nameHead, 'Clicks'], all.map((r) => [r.title && !r.other ? r.title : r.label, full(r.clicks)])),
        });
    }

    function drawTypes(d) {
        const rows = (d.types || []).slice().sort((a, b) => b.clicks - a.clicks || b.posts - a.posts);
        if (!sum(rows.map((r) => r.clicks))) {
            put('types', { empty: 'No clicks in this range yet. Once posts get clicks, this shows which kind of post people click most.' });
            return;
        }
        const max = Math.max.apply(null, rows.map((r) => r.clicks).concat([1]));
        const per = (r) => (r.posts ? (r.clicks / r.posts).toFixed(1).replace(/\.0$/, '') + ' a post' : 'no posts in the range');
        put('types', {
            html: '<div class="axc-meters fr-meters">' + rows.map((r) => '<div class="axc-meter" tabindex="0" title="' + esc(r.label + ': ' + plural(r.clicks, 'click') + ', ' + plural(r.posts, 'post') + ' (' + per(r) + ')') + '">'
                + '<div class="axc-meter-name">' + esc(r.label) + ' <small class="text-secondary">· ' + esc(plural(r.posts, 'post')) + '</small></div>'
                + '<div class="axc-meter-track"><div class="axc-meter-fill" style="width:' + Math.max(r.clicks ? 2 : 0, Math.round(r.clicks / max * 100)) + '%;background:' + ONE + '"></div></div>'
                + '<div class="axc-meter-figure">' + esc(plural(r.clicks, 'click')) + '</div></div>').join('') + '</div>'
                + '<small class="text-secondary d-block mt-3">Posts that went out in the range, and the clicks in the range on posts of each kind.</small>',
            table: table(['Kind of post', 'Posts', 'Clicks', 'Clicks a post'], rows.map((r) => [r.label, full(r.posts), full(r.clicks), r.posts ? (r.clicks / r.posts).toFixed(1) : '–'])),
        });
    }

    // ---------------- all of it ----------------
    function render() {
        const d = S.data;
        if (!d) return;
        const note = [d.range.label, d.range.bucket === 'week' ? 'by week' : 'by day', 'Manila time'];
        if (d.range.capped) note.push('"All" goes back one year at most');
        $('#frRangeNote').text(note.join(' · '));
        $('#frUpdated').text('Updated ' + d.updated);
        tiles(d);
        if (!A || typeof window.ApexCharts === 'undefined') {
            pane.querySelectorAll('[data-chart]').forEach((el) => { el.innerHTML = emptyHtml('bx-error', 'The charts could not load. Reload the page.'); });
            return;
        }
        drawOut(d);
        drawClicks(d);
        drawFollowers(d);
        drawHours(d);

        // a picked platform / company has nothing to compare with: its cards step aside
        const onePlace = !!S.platform;
        const oneCompany = !!S.brand;
        const hide = (k, yes) => {
            wrapEl(k).hidden = yes;
            if (yes) forget(k);
        };
        ['place', 'placeClicks'].forEach((k) => hide(k, onePlace));
        ['company', 'companyClicks'].forEach((k) => hide(k, oneCompany));
        hide('topGroups', onePlace && S.platform !== 'group');
        const places = (d.byPlace || []).map((r) => Object.assign({}, r, { label: placeLabel(r.key) }));
        const companies = (d.byCompany || []).map((r) => Object.assign({}, r, { label: r.name }));
        if (!onePlace) {
            wentOut('place', places.filter((r) => r.key !== 'other'), 'Platform', 'Nothing went out or failed in this range.');
            ranked('placeClicks', places, null, 'Platform', 'No clicks in this range. A click counts when someone opens a tracked link.');
        }
        if (!oneCompany) {
            wentOut('company', companies, 'Company', 'Nothing went out or failed in this range.');
            ranked('companyClicks', companies, null, 'Company', 'No clicks in this range. A click counts when someone opens a tracked link.');
        }
        ranked('topPosts', (d.topPosts.list || []).map((r) => ({ label: r.label, title: r.label + (r.company ? ' · ' + r.company : '') + (r.at ? ' · ' + r.at : ''), clicks: r.clicks })),
            d.topPosts.other, 'Post', 'No clicks on any post in this range yet.');
        if (!wrapEl('topGroups').hidden) {
            ranked('topGroups', (d.topGroups.list || []).map((r) => ({ label: r.label, clicks: r.clicks })), d.topGroups.other, 'Facebook group',
                'No clicks from Facebook groups in this range. Group shares count clicks when "Add a tracked link" is on (Studio > FB Groups).');
        }
        drawTypes(d);
    }

    async function load() {
        const seq = ++S.seq;
        S.loaded = true;
        pane.classList.add('is-loading');
        try {
            const res = await Studio.get(C.routes.report, { days: S.days, brand: S.brand, platform: S.platform });
            if (seq !== S.seq) return;
            S.data = res.data;
            render();
        } catch (e) {
            if (seq !== S.seq) return;
            toastr.error(e.message, 'Error!');
            if (!S.data) {
                $('#frKpis').html('<div class="axc-tile"><div class="axc-empty fr-tile-empty"><p><i class="bx bx-error"></i>The report could not load</p><small>' + esc(e.message) + '</small>'
                    + '<button type="button" class="btn btn-sm btn-light mt-2" data-fr-retry><i class="bx bx-refresh me-1"></i>Try again</button></div></div>');
                pane.querySelectorAll('[data-chart]').forEach((el) => { el.innerHTML = ''; });
            }
        } finally {
            if (seq === S.seq) pane.classList.remove('is-loading');
        }
    }

    function remember() {
        const p = new URLSearchParams({ tab: 'reports' });
        if (S.days !== 30) p.set('range', String(S.days));
        if (S.brand) p.set('company', S.brand);
        if (S.platform) p.set('platform', S.platform);
        try {
            history.replaceState(null, '', C.routes.flows + '?' + p.toString());
        } catch (e) { /* not important */ }
    }

    // ---------------- the Flow / Reports tabs ----------------
    const tabs = Array.from(document.querySelectorAll('.fr-views [data-view]'));
    function show(view) {
        tabs.forEach((t) => {
            const on = t.dataset.view === view;
            t.classList.toggle('active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
        });
        if (flowPane) flowPane.hidden = view !== 'flow';
        pane.hidden = view !== 'reports';
        if (view === 'reports') {
            remember();
            if (!S.loaded) load();
            else render(); // drawn again from what was read (the charts were dropped while hidden)
        } else {
            dropAll();
        }
        document.dispatchEvent(new CustomEvent('studio:flows-view', { detail: view }));
    }
    tabs.forEach((t) => {
        t.tabIndex = t.classList.contains('active') ? 0 : -1;
        t.addEventListener('click', () => { if (!t.classList.contains('active')) show(t.dataset.view); });
        t.addEventListener('keydown', (e) => {
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            e.preventDefault();
            const next = tabs[(tabs.indexOf(t) + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            next.focus();
            show(next.dataset.view);
        });
    });

    // ---------------- filters: one row, every change reloads the numbers ----------------
    function markRange() {
        $('#frRange button').each(function () {
            const on = Number(this.dataset.days) === S.days;
            this.classList.toggle('active', on);
            this.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    $('#frRange').on('click', 'button', function () {
        const days = Number(this.dataset.days);
        if (days === S.days) return;
        S.days = days;
        markRange();
        remember();
        load();
    });
    $('#frBrand').on('change', function () {
        S.brand = this.value;
        remember();
        load();
    });
    $('#frPlatform').on('change', function () {
        S.platform = this.value;
        remember();
        load();
    });
    $(pane).on('click', '[data-table-toggle]', function () {
        const key = this.closest('[data-card]').dataset.card;
        S.asTable[key] = !S.asTable[key];
        if (S.cards[key]) put(key, S.cards[key]);
    });
    $(pane).on('click', '[data-fr-retry]', () => load());

    markRange();
    $('#frBrand').val(S.brand);
    $('#frPlatform').val(S.platform);
    if (!pane.hidden) {
        remember();
        load();
    }
});
