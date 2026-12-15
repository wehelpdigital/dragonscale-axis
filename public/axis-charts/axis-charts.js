/*
 * DS AXIS charts: one look for every "Reports" tab (LinkedIn > Flows, Lead Finder > Flows,
 * Studio > Flows). Built on ApexCharts 3.54 (build/libs/apexcharts/apexcharts.min.js, load it first).
 *
 * Colour rules (checked with a palette validator, light surface #ffffff):
 *  - categorical slots are used in this FIXED order and follow the entity, never its rank:
 *    give each chart the same ordered key list (AxisCharts.colorsFor) so "Facebook" or
 *    "Replied" is the same colour everywhere, whatever survives a filter;
 *  - more than 8 series never gets a new colour: fold the rest into "Other" (gray);
 *  - one measure over time or by stage = ONE hue (seq), not a rainbow;
 *  - status colours are reserved for state (good / warning / serious / critical) and always
 *    sit beside an icon + words, never alone;
 *  - text never wears a series colour (labels, values and legends stay in ink / ink2);
 *  - slots 2-5 are under 3:1 on white, so every chart has direct labels or a table view.
 * One y-axis per chart, always: two measures of different scale go in two charts.
 */
(function (w) {
    'use strict';

    var P = {
        series: ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'],
        seq: { 250: '#84b9f3', 300: '#6aabf1', 350: '#519ced', 400: '#338ced', 450: '#257de0', 500: '#2370cd', 550: '#1b64be', 600: '#1757ac', 650: '#0f4a96', 700: '#0e3d7e' },
        status: { good: '#0aac23', warning: '#fbb315', serious: '#f18a59', critical: '#dc3c3d' },
        other: '#b5b5b5',      // "Other" and de-emphasised context series
        ink: '#191919',        // primary text
        ink2: '#666666',       // axis ticks, legend, subtitles
        grid: '#e7e7e7',       // hairline gridlines
        axis: '#c2c2c2',       // baseline
        surface: '#ffffff'
    };

    function isObj(v) { return v && typeof v === 'object' && !Array.isArray(v); }
    function merge(a, b) {
        var out = {}, k;
        for (k in a) { out[k] = a[k]; }
        for (k in b) { out[k] = isObj(a[k]) && isObj(b[k]) ? merge(a[k], b[k]) : b[k]; }
        return out;
    }

    /** Stable colours: keys in the module's fixed order -> slot colours; past 8 -> "Other" gray. */
    function colorsFor(orderedKeys, wanted) {
        var map = {};
        orderedKeys.forEach(function (key, i) { map[key] = i < P.series.length ? P.series[i] : P.other; });
        return (wanted || orderedKeys).map(function (key) { return map[key] || P.other; });
    }

    /** n steps of the one-hue ramp, light -> dark (ordinal stages: never lighter than 250). */
    function ramp(n) {
        var steps = [250, 300, 350, 400, 450, 500, 550, 600, 650, 700];
        if (n <= 1) { return [P.seq[450]]; }
        var out = [];
        for (var i = 0; i < n; i++) { out.push(P.seq[steps[Math.round(i * (steps.length - 1) / (n - 1))]]); }
        return out;
    }

    function fmt(v, digits) {
        if (v === null || v === undefined || isNaN(v)) { return '-'; }
        var n = Number(v);
        if (Math.abs(n) >= 10000) { return (n / 1000).toFixed(n >= 100000 ? 0 : 1).replace(/\.0$/, '') + 'k'; }
        return n.toLocaleString(undefined, { maximumFractionDigits: digits === undefined ? (Number.isInteger(n) ? 0 : 1) : digits });
    }
    function pct(v, digits) { return (v === null || v === undefined || isNaN(v)) ? '-' : Number(v).toFixed(digits === undefined ? 1 : digits).replace(/\.0$/, '') + '%'; }

    /** ApexCharts options with the DS AXIS defaults; `extra` is deep-merged on top. */
    function base(type, extra) {
        var line = type === 'line' || type === 'area';
        var opts = {
            chart: {
                type: type, height: 280, fontFamily: 'inherit', parentHeightOffset: 0,
                toolbar: { show: false }, zoom: { enabled: false }, animations: { enabled: true, speed: 300 }
            },
            colors: P.series,
            dataLabels: { enabled: false },
            stroke: line ? { width: 2, curve: 'straight', lineCap: 'round' } : { width: 2, colors: [P.surface] },
            fill: type === 'area' ? { type: 'gradient', gradient: { shadeIntensity: 0, opacityFrom: 0.22, opacityTo: 0.02, stops: [0, 100] } } : { opacity: 1 },
            grid: {
                borderColor: P.grid, strokeDashArray: 0, padding: { left: 8, right: 12, top: 0 },
                xaxis: { lines: { show: false } }, yaxis: { lines: { show: true } }
            },
            xaxis: {
                axisBorder: { show: true, color: P.axis }, axisTicks: { show: false },
                labels: { style: { colors: P.ink2, fontSize: '12px' }, hideOverlappingLabels: true },
                tooltip: { enabled: false }
            },
            yaxis: {
                min: 0, forceNiceScale: true, decimalsInFloat: 0,
                labels: { style: { colors: P.ink2, fontSize: '12px' }, formatter: function (v) { return fmt(v); } }
            },
            legend: {
                show: true, position: 'top', horizontalAlign: 'left', fontSize: '13px',
                labels: { colors: P.ink2 }, markers: { size: 6, shape: 'circle', strokeWidth: 0 },
                itemMargin: { horizontal: 10, vertical: 4 }
            },
            markers: { size: 0, strokeColors: P.surface, strokeWidth: 2, hover: { size: 6 } },
            plotOptions: { bar: { borderRadius: 4, borderRadiusApplication: 'end', columnWidth: '55%', barHeight: '62%' } },
            tooltip: { theme: 'light', shared: line, intersect: !line, followCursor: false, y: { formatter: function (v) { return fmt(v); } } },
            states: { hover: { filter: { type: 'darken', value: 0.9 } }, active: { filter: { type: 'none' } } },
            noData: { text: 'No results yet', style: { color: P.ink2, fontSize: '14px' } }
        };
        return extra ? merge(opts, extra) : opts;
    }

    var charts = new WeakMap();
    /**
     * Remove the chart drawn into el by render(), if any (e.g. before el's HTML is replaced or it
     * shows an empty state instead). ApexCharts queues a redraw 150 ms after a window resize;
     * destroying the chart with that redraw still queued logs "NaN" errors, so it is cancelled first.
     */
    function clear(el) {
        if (typeof el === 'string') { el = document.querySelector(el); }
        if (!el) { return; }
        var old = charts.get(el);
        if (!old) { return; }
        try { clearTimeout(old.w && old.w.globals && old.w.globals.resizeTimer); } catch (e) { /* ignore */ }
        try { old.destroy(); } catch (e) { /* already gone */ }
        charts.delete(el);
    }

    /** Draw (or redraw) a chart into el; an earlier chart in the same element is removed first. */
    function render(el, opts) {
        if (typeof el === 'string') { el = document.querySelector(el); }
        if (!el || typeof w.ApexCharts === 'undefined') { return null; }
        clear(el);
        var chart = new w.ApexCharts(el, opts);
        chart.render();
        charts.set(el, chart);
        return chart;
    }

    w.AxisCharts = { palette: P, base: base, render: render, clear: clear, colorsFor: colorsFor, ramp: ramp, fmt: fmt, pct: pct, merge: merge };
})(window);
