{{-- Lead Finder > Flows > Reports: loads outreach.aiflows.report and draws the tab (see _flow-reports). --}}
<script>
(function ($) {
    'use strict';

    var AC = window.AxisCharts;
    if (!AC || !window.ApexCharts) { return; }

    var P = AC.palette;
    var URL_REPORT = @json(route('outreach.aiflows.report'));
    var RELOAD_AFTER_MS = 60000;
    // The tab redraws its charts itself on a resize (ApexCharts' own redraw would also run
    // for charts in the hidden tab or in a card switched to its table, and draw at width 0).
    var NO_AUTO_RESIZE = { chart: { redrawOnWindowResize: false, redrawOnParentResize: false } };

    // The fixed order every chart takes its colours from: a measure keeps its colour everywhere.
    var KEYS = ['Sent', 'Replies', 'Bounces', 'Unsubscribes'];
    var SEED_PARTS = [
        { key: 'inbox', name: 'In the inbox', icon: 'bx-check-circle', color: P.status.good },
        { key: 'spam', name: 'In spam', icon: 'bx-error-circle', color: P.status.critical },
        { key: 'missing', name: 'Not found', icon: 'bx-help-circle', color: P.status.warning },
        { key: 'error', name: 'Could not check', icon: 'bx-minus-circle', color: P.other }
    ];

    var state = { range: '30', flowId: 0, data: null, opened: false, loadedAt: 0, xhr: null, drawnWidth: 0 };
    var specs = {};
    var asTable = {};

    // ==================== helpers ====================

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function num(v) { return AC.fmt(v || 0); }
    function rate(v) { return v === null || v === undefined ? '-' : AC.pct(v); }
    function sum(list) { return (list || []).reduce(function (s, v) { return s + (Number(v) || 0); }, 0); }
    function color(key) { return AC.colorsFor(KEYS, [key])[0]; }
    function card(key) { return $('#reportsRoot .rpt-card[data-card="' + key + '"]'); }
    function plural(n, one, many) { return num(n) + ' ' + (Number(n) === 1 ? one : many); }

    /** A round axis end with room for the label at the bar tip; whole steps for counts. */
    /**
     * A value axis from 0 with 2 to 5 round steps (1, 2 or 5 times a power of ten) and a little room
     * above the largest value for the figure at a bar's tip. Counts never get steps below 1.
     */
    function scale(v, cap) {
        if (!(v > 0)) { return { min: 0, max: 4, tickAmount: 4 }; }
        var need = v * 1.1;
        var pow = Math.pow(10, Math.floor(Math.log10(need / 5)));
        var steps = [1, 2, 5, 10, 20, 50];
        for (var i = 0; i < steps.length; i++) {
            var step = steps[i] * pow;
            if (!cap && step < 1) { continue; }
            var ticks = Math.max(2, Math.ceil(need / step));
            if (ticks <= 5) {
                var max = ticks * step;
                if (cap && max > cap) { max = cap; ticks = Math.round(cap / step); }
                return { min: 0, max: max, tickAmount: ticks };
            }
        }
        return { min: 0, max: cap || need, tickAmount: 4 };
    }

    /** Every n-th label on a long time axis (the tooltip and table keep every day). */
    function thin(labels, most) {
        var step = Math.max(1, Math.ceil(labels.length / most));
        return labels.map(function (label, i) { return i % step === 0 ? label : ''; });
    }

    /** Columns at most 24px wide, whatever the number of days. */
    function colWidth(el, n) {
        var plot = Math.max(200, $(el).width() - 70);
        return Math.max(4, Math.min(60, Math.round(2400 / (plot / Math.max(1, n))))) + '%';
    }

    function emptyHtml(e) {
        return '<div class="axc-empty"><i class="bx ' + (e.icon || 'bx-bar-chart-alt-2') + '"></i>' +
            '<p>' + esc(e.title || 'No results yet') + '</p><small>' + esc(e.hint || '') + '</small></div>';
    }

    function tableHtml(head, rows) {
        return '<div class="table-responsive"><table class="table table-sm axc-table mb-0"><thead><tr>' +
            head.map(function (h, i) { return '<th class="' + (i ? 'text-end' : '') + '">' + esc(h) + '</th>'; }).join('') +
            '</tr></thead><tbody>' +
            rows.map(function (row) {
                return '<tr>' + row.map(function (cell, i) { return '<td class="' + (i ? 'text-end' : '') + '">' + esc(cell) + '</td>'; }).join('') + '</tr>';
            }).join('') +
            '</tbody></table></div>';
    }

    // ==================== chart options ====================

    /** Columns (and lines) by day or week, one y-axis. */
    function timeOpts(type, el, d, series, extra) {
        var labels = d.buckets.map(function (b) { return b.label; });
        var titles = d.buckets.map(function (b) { return b.title; });
        var top = 0;
        series.forEach(function (s) { s.data.forEach(function (v) { top = Math.max(top, v || 0); }); });

        return AC.base(type, AC.merge({
            chart: { height: 280 },
            series: series,
            xaxis: { categories: thin(labels, Math.min(8, Math.max(3, Math.floor((el.clientWidth || 600) / 64)))), labels: { rotate: 0, trim: false } },
            yaxis: scale(top),
            plotOptions: { bar: { columnWidth: colWidth(el, labels.length) } },
            legend: { show: series.length > 1 },
            tooltip: {
                shared: true, intersect: false,
                x: { formatter: function (v, o) { return esc(titles[o.dataPointIndex] || ''); } }
            }
        }, extra || {}));
    }

    /** Horizontal bars with the figure at each bar's tip (a one-series stack shows it as the total). */
    function barOpts(names, values, opt) {
        var top = Math.max.apply(null, values.concat([0]));
        var sc = scale(top, opt.cap);

        return AC.base('bar', {
            chart: { height: Math.max(140, names.length * 36 + 56), stacked: true },
            series: [{ name: opt.name, data: values }],
            colors: opt.colors,
            plotOptions: { bar: {
                horizontal: true, distributed: opt.colors.length > 1, barHeight: '62%',
                dataLabels: { total: {
                    enabled: true, offsetX: 6,
                    style: { color: P.ink, fontSize: '12px', fontWeight: 600 },
                    formatter: function (v, o) { return opt.tip(o && o.dataPointIndex !== undefined ? o.dataPointIndex : values.indexOf(v), v); }
                } }
            } },
            xaxis: {
                categories: names, min: 0, max: sc.max, tickAmount: sc.tickAmount,
                labels: { formatter: function (v) { return opt.axis ? opt.axis(v) : AC.fmt(v); } }
            },
            yaxis: { labels: { maxWidth: 170, formatter: function (v) { return v; } } },
            grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } }, padding: { right: 24 } },
            legend: { show: false },
            tooltip: {
                shared: false, intersect: true,
                x: { formatter: function (v) { return esc(v); } },
                y: { formatter: function (v, o) { return esc(opt.hover(o.dataPointIndex, v)); }, title: { formatter: function () { return ''; } } }
            }
        });
    }

    // ==================== painting a card ====================

    function paint(key, spec) {
        specs[key] = spec;
        var $c = card(key);

        if (spec.sub !== undefined) { $c.find('[data-sub]').text(spec.sub); }

        var $empty = $c.find('[data-empty]');
        var $toggle = $c.find('[data-toggle-table]');

        if (spec.empty) {
            $empty.html(emptyHtml(spec.empty)).removeClass('d-none');
            $c.find('[data-charts], [data-table], [data-legend]').addClass('d-none');
            $toggle.addClass('d-none');
            return;
        }

        $empty.addClass('d-none').empty();
        $toggle.removeClass('d-none');
        $c.find('[data-table]').html(tableHtml(spec.table.head, spec.table.rows));
        $c.find('[data-legend]').html(spec.legend || '').toggleClass('d-none', !spec.legend);
        show(key);
    }

    function show(key) {
        var spec = specs[key];
        var $c = card(key);
        var table = !!asTable[key];

        $c.find('[data-toggle-table]').text(table ? 'Show as chart' : 'Show as table').attr('aria-pressed', table ? 'true' : 'false');
        $c.find('[data-table]').toggleClass('d-none', !table);
        $c.find('[data-charts]').toggleClass('d-none', table);

        if (table || !spec || spec.empty) { return; }

        (spec.charts || []).forEach(function (part) {
            var chartEl = $c.find('[data-chart="' + part.slot + '"]')[0];
            var $html = $c.find('[data-html="' + part.slot + '"]');

            if (part.html !== undefined) {
                $(chartEl).addClass('d-none');
                $html.html(part.html).removeClass('d-none');
                return;
            }

            $html.addClass('d-none').empty();
            $(chartEl).removeClass('d-none');
            AC.render(chartEl, AC.merge(part.build(chartEl), NO_AUTO_RESIZE));
        });
    }

    // ==================== the tiles ====================

    function renderKpis(d) {
        var k = d.kpis;
        var s = d.series;
        var titles = d.buckets.map(function (b) { return b.title; });
        var tiles = [
            { key: 'sent', label: 'Emails sent', value: k.sent,
                note: k.sent ? 'to ' + plural(k.emailed, 'business', 'businesses') : 'None yet. Switch a flow on and turn on sending.',
                spark: s.sent, sparkName: 'Emails sent', color: color('Sent') },
            { key: 'delivered', label: 'Delivered', value: k.delivered, rate: k.sent ? k.deliveredRate : null,
                note: k.sent ? 'of ' + num(k.sent) + ' sent' : 'Emails that did not bounce.' },
            { key: 'opened', label: 'Opened', value: k.opened, rate: k.tracked ? k.openRate : null,
                note: k.tracked ? 'of ' + plural(k.tracked, 'email', 'emails') + ' with the open tracker (a rough sign)' : 'Shows once emails with the open tracker go out.' },
            { key: 'replies', label: 'Replies', value: k.replied, rate: k.emailed ? k.replyRate : null,
                note: k.emailed ? 'of ' + plural(k.emailed, 'business', 'businesses') + ' emailed' : 'They show once emails go out.',
                spark: s.replies, sparkName: 'Replies', color: color('Replies') },
            { key: 'bounces', label: 'Bounces', value: k.bounced, rate: k.sent ? k.bounceRate : null,
                note: k.sent ? 'of ' + num(k.sent) + ' sent' : 'Emails that could not be delivered.',
                spark: s.bounces, sparkName: 'Bounces', color: color('Bounces') },
            { key: 'unsubscribes', label: 'Unsubscribes', value: k.unsubscribed, rate: k.emailed ? k.unsubRate : null,
                note: k.emailed ? 'of ' + plural(k.emailed, 'business', 'businesses') + ' emailed' : 'Businesses that asked to stop.',
                spark: s.unsubscribes, sparkName: 'Unsubscribes', color: color('Unsubscribes') },
            { key: 'waiting', label: 'In flows now', value: k.waiting,
                note: k.needsYou ? num(k.needsYou) + ' need you in Review' : (k.waiting ? 'Leads a flow is still working on' : 'No lead is in a flow right now.') },
            { key: 'safe', label: 'Emails checked safe', value: k.checkedSafe, rate: k.checked ? k.safeRate : null,
                note: k.checked ? 'of ' + num(k.checked) + ' checked' : 'None checked. The email check is in Settings.' }
        ];

        $('#rptKpis').html(tiles.map(function (t) {
            var spark = t.spark && sum(t.spark) > 0 && t.spark.length > 1;
            return '<div class="axc-tile" data-tile="' + t.key + '">' +
                '<div class="axc-tile-label">' + esc(t.label) + '</div>' +
                '<div class="axc-tile-value">' + esc(num(t.value)) +
                    (t.rate !== null && t.rate !== undefined ? '<span class="rpt-rate">' + esc(rate(t.rate)) + '</span>' : '') + '</div>' +
                '<div class="axc-tile-note">' + esc(t.note) + '</div>' +
                (spark ? '<div class="axc-tile-spark" data-spark="' + t.key + '"></div>' : '') +
            '</div>';
        }).join(''));

        tiles.forEach(function (t) {
            var el = $('#rptKpis [data-spark="' + t.key + '"]')[0];
            if (!el) { return; }
            AC.render(el, AC.base('area', {
                chart: { height: 34, sparkline: { enabled: true }, animations: { enabled: false }, redrawOnWindowResize: false, redrawOnParentResize: false },
                series: [{ name: t.sparkName, data: t.spark }],
                colors: [t.color],
                stroke: { width: 1.5 },
                xaxis: { categories: titles },
                yaxis: { min: 0 },
                tooltip: { fixed: { enabled: false }, marker: { show: false }, x: { show: true, formatter: function (v, o) { return esc(titles[o.dataPointIndex] || ''); } } }
            }));
        });
    }

    // ==================== the charts ====================

    function renderAll(d) {
        state.drawnWidth = $('#reportsRoot').width();
        var s = d.series;
        var unit = d.range.unit === 'week' ? 'week' : 'day';
        var dayHead = unit === 'week' ? 'Week' : 'Day';
        var titles = d.buckets.map(function (b) { return b.title; });
        var picked = d.flow ? '"' + d.flow.name + '"' : 'all flows';

        $('#rptScope').text((d.range.key === 'all' ? 'Results ' : 'Results for ') + d.range.label + ', ' + picked + '. Days are Philippine time' + (unit === 'week' ? '; counted by week.' : '.'));
        $('#rptNoData').toggleClass('d-none', !!d.hasData);
        renderKpis(d);

        // ---- emails sent, with the limit as a reference line
        var limitName = unit === 'week' ? 'Weekly limit' : 'Daily limit';
        // The limit is for the whole account, so it only shows for all flows (one flow's few
        // emails would be squashed under it).
        var limit = d.flow ? null : s.limit;
        paint('sent', sum(s.sent) === 0 ? {
            sub: 'Each ' + unit + (d.flow ? '' : ', with your ' + limitName.toLowerCase() + ' as a dashed line'),
            empty: { hint: 'Emails show here once a flow is on and sending is turned on.' }
        } : {
            sub: 'Each ' + unit + (limit ? ', with your ' + limitName.toLowerCase() + ' as a dashed line' : ''),
            charts: [{ slot: 'main', build: function (el) {
                var series = [{ name: 'Emails sent', type: 'column', data: s.sent }];
                if (limit) { series.push({ name: limitName, type: 'line', data: limit }); }
                return timeOpts('line', el, d, series, {
                    colors: limit ? [color('Sent'), P.ink2] : [color('Sent')],
                    stroke: { width: limit ? [0, 1.5] : [0], colors: limit ? [P.surface, P.ink2] : [P.surface], dashArray: limit ? [0, 5] : [0], curve: 'straight' },
                    fill: { opacity: 1 },
                    markers: { size: 0 },
                    legend: { show: !!limit }
                });
            } }],
            table: {
                head: limit ? [dayHead, 'Emails sent', limitName] : [dayHead, 'Emails sent'],
                rows: titles.map(function (t, i) {
                    return limit ? [t, num(s.sent[i]), limit[i] === null ? 'No sending' : num(limit[i])] : [t, num(s.sent[i])];
                })
            }
        });

        // ---- replies, its own chart (a different scale from emails sent)
        paint('replies', sum(s.replies) === 0 ? {
            empty: { hint: 'Replies show here when businesses answer. Replies are read when the inbox (IMAP) is set up in Settings.' }
        } : {
            charts: [{ slot: 'main', build: function (el) {
                return timeOpts('bar', el, d, [{ name: 'Replies', data: s.replies }], { colors: [color('Replies')], stroke: { width: 0 } });
            } }],
            table: { head: [dayHead, 'Replies'], rows: titles.map(function (t, i) { return [t, num(s.replies[i])]; }) }
        });

        // ---- bounces and unsubscribes
        var lost = sum(s.bounces) + sum(s.unsubscribes);
        paint('losses', lost === 0 ? {
            empty: d.kpis.sent
                ? { icon: 'bx-check-shield', title: 'None in this period', hint: 'Bounced emails and unsubscribes show here.' }
                : { hint: 'Bounced emails and unsubscribes show here once emails go out.' }
        } : {
            charts: [{ slot: 'main', build: function (el) {
                var totals = s.bounces.map(function (v, i) { return v + s.unsubscribes[i]; });
                var o = timeOpts('bar', el, d, [
                    { name: 'Bounces', data: s.bounces },
                    { name: 'Unsubscribes', data: s.unsubscribes }
                ], { chart: { stacked: true }, colors: AC.colorsFor(KEYS, ['Bounces', 'Unsubscribes']) });
                var sc = scale(Math.max.apply(null, totals));
                o.yaxis.max = sc.max;
                o.yaxis.tickAmount = sc.tickAmount;
                return o;
            } }],
            table: { head: [dayHead, 'Bounces', 'Unsubscribes'], rows: titles.map(function (t, i) { return [t, num(s.bounces[i]), num(s.unsubscribes[i])]; }) }
        });

        // ---- stages
        var stages = d.stages.list;
        var first = d.stages.first;
        var share = function (n) { return first > 0 ? AC.pct(n * 100 / first, 0) : '-'; };
        paint('stages', first === 0 ? {
            sub: d.flow ? 'Leads that went into this flow in this period, and how far they got' : 'Businesses found in this period, and how far they got',
            empty: { hint: d.flow ? 'Leads show here once they go into this flow.' : 'Businesses show here once Find Leads finds them.' }
        } : {
            sub: d.flow ? 'Leads that went into this flow in this period, and how far they got' : 'Businesses found in this period, and how far they got',
            charts: [{ slot: 'main', build: function () {
                var values = stages.map(function (st) { return st.n; });
                return barOpts(stages.map(function (st) { return st.label; }), values, {
                    name: 'Businesses', colors: AC.ramp(stages.length),
                    tip: function (i, v) { return i <= 0 ? num(v) : num(v) + ' · ' + share(v); },
                    hover: function (i, v) { return plural(v, 'business', 'businesses') + (i > 0 ? ', ' + share(v) + ' of "' + stages[0].label + '"' : ''); }
                });
            } }],
            table: { head: ['Stage', 'Businesses', 'Of the first stage'], rows: stages.map(function (st) { return [st.label, num(st.n), share(st.n)]; }) }
        });

        // ---- each email step
        var steps = d.steps;
        paint('steps', steps.length === 0 ? {
            empty: { hint: 'Each email of your flows shows here once it is sent.' }
        } : {
            charts: [
                { slot: 'sent', build: function () {
                    var values = steps.map(function (st) { return st.sent; });
                    return barOpts(steps.map(function (st) { return st.label; }), values, {
                        name: 'Emails sent', colors: [color('Sent')],
                        tip: function (i, v) { return num(v); },
                        hover: function (i, v) { return plural(v, 'email', 'emails') + ' sent'; }
                    });
                } },
                sum(steps.map(function (st) { return st.replied + st.bounced; })) === 0 ? {
                    slot: 'answers',
                    html: emptyHtml({ icon: 'bx-envelope', title: 'No replies or bounces yet', hint: 'They show here once businesses answer these emails or one bounces.' })
                } : { slot: 'answers', build: function () {
                    var top = 0;
                    steps.forEach(function (st) { top = Math.max(top, st.replied, st.bounced); });
                    return AC.base('bar', {
                        chart: { height: Math.max(150, steps.length * 44 + 76) },
                        series: [
                            { name: 'Replies', data: steps.map(function (st) { return st.replied; }) },
                            { name: 'Bounces', data: steps.map(function (st) { return st.bounced; }) }
                        ],
                        colors: AC.colorsFor(KEYS, ['Replies', 'Bounces']),
                        plotOptions: { bar: { horizontal: true, barHeight: '70%' } },
                        stroke: { width: 2, colors: [P.surface] },
                        xaxis: { categories: steps.map(function (st) { return st.label; }), min: 0, max: scale(top).max, tickAmount: scale(top).tickAmount,
                            labels: { formatter: function (v) { return AC.fmt(v); } } },
                        yaxis: { labels: { maxWidth: 170, formatter: function (v) { return v; } } },
                        grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
                        legend: { show: true },
                        tooltip: { shared: true, intersect: false, x: { formatter: function (v) { return esc(v); } },
                            y: { formatter: function (v, o) {
                                var st = steps[o.dataPointIndex];
                                return esc(num(v) + (o.seriesIndex === 0 ? ' (' + rate(st.replyRate) + ' of sent)' : ' (' + rate(st.bounceRate) + ' of sent)'));
                            } } }
                    });
                } }
            ],
            table: {
                head: ['Step', 'Sent', 'Opened', 'Open rate', 'Replies', 'Reply rate', 'Bounces', 'Bounce rate'],
                rows: steps.map(function (st) { return [st.label, num(st.sent), num(st.opened), rate(st.openRate), num(st.replied), rate(st.replyRate), num(st.bounced), rate(st.bounceRate)]; })
            }
        });

        // ---- reply rate per flow, kind of business, place
        rateCard('flows', d.flow ? null : d.compare.flows, {
            pickedEmpty: d.flow ? { icon: 'bx-git-compare', title: 'One flow picked', hint: 'Pick "All flows" above to compare your flows.' } : null,
            hint: 'Flows show here once they send emails.',
            head: ['Flow', 'Businesses emailed', 'Replied', 'Reply rate', 'Emails sent', 'Bounces', 'Bounce rate'],
            row: function (r) { return [r.name, num(r.emailed), num(r.replied), rate(r.replyRate), num(r.sent), num(r.bounced), rate(r.bounceRate)]; },
            alone: 'Add a second flow to compare.'
        });
        rateCard('kinds', d.compare.kinds.rows, {
            sub: 'The kinds of business you emailed most' + (d.compare.kinds.more ? ' (' + num(d.compare.kinds.more) + ' more not shown)' : ''),
            hint: 'Kinds of business show here once their businesses are emailed.',
            head: ['Kind of business', 'Businesses emailed', 'Replied', 'Reply rate'],
            row: function (r) { return [r.name, num(r.emailed), num(r.replied), rate(r.replyRate)]; }
        });
        rateCard('places', d.compare.places.rows, {
            sub: 'The places you emailed most' + (d.compare.places.more ? ' (' + num(d.compare.places.more) + ' more not shown)' : ''),
            hint: 'Places show here once their businesses are emailed.',
            head: ['Place', 'Businesses emailed', 'Replied', 'Reply rate'],
            row: function (r) { return [r.name, num(r.emailed), num(r.replied), rate(r.replyRate)]; }
        });

        // ---- the email check
        var checked = sum(d.check.map(function (c) { return c.n; }));
        paint('check', checked === 0 ? {
            empty: { hint: 'Addresses the email check (Reoon) looked at show here. It is switched on in Settings.' }
        } : {
            charts: [{ slot: 'main', build: function () {
                return barOpts(d.check.map(function (c) { return c.label; }), d.check.map(function (c) { return c.n; }), {
                    name: 'Addresses', colors: [P.seq[450]],
                    tip: function (i, v) { return num(v); },
                    hover: function (i, v) { return plural(v, 'address', 'addresses') + ', ' + AC.pct(v * 100 / checked) + ' of those checked'; }
                });
            } }],
            table: { head: ['Result', 'Addresses', 'Share'], rows: d.check.map(function (c) { return [c.label, num(c.n), AC.pct(c.n * 100 / checked)]; }) }
        });

        // ---- replies by hour of the day
        var hourName = function (h) { return (h % 12 === 0 ? 12 : h % 12) + ' ' + (h < 12 ? 'AM' : 'PM'); };
        paint('hours', sum(d.hours) === 0 ? {
            empty: { hint: 'Shows the hours businesses reply. Replies are read when the inbox (IMAP) is set up in Settings.' }
        } : {
            charts: [{ slot: 'main', build: function (el) {
                // An hour label every 1, 2, 3, 4 or 6 hours: as many as fit, about 46px each.
                var perHour = Math.max(1, $(el).width() - 50) / 24;
                var every = [1, 2, 3, 4, 6].filter(function (n) { return perHour * n >= 46; })[0] || 6;
                var labels = d.hours.map(function (v, h) { return h % every === 0 ? hourName(h) : ''; });
                return AC.base('bar', {
                    chart: { height: 260 },
                    series: [{ name: 'First replies', data: d.hours }],
                    colors: [color('Replies')],
                    stroke: { width: 0 },
                    xaxis: { categories: labels, labels: { rotate: 0, trim: false } },
                    yaxis: scale(Math.max.apply(null, d.hours)),
                    plotOptions: { bar: { columnWidth: colWidth(el, 24) } },
                    legend: { show: false },
                    tooltip: { x: { formatter: function (v, o) { var h = o.dataPointIndex; return esc(hourName(h) + ' to ' + hourName((h + 1) % 24)); } } }
                });
            } }],
            table: { head: ['Hour', 'First replies'], rows: d.hours.map(function (v, h) { return [hourName(h) + ' to ' + hourName((h + 1) % 24), num(v)]; }) }
        });

        // ---- spam checks
        var seeds = d.seeds;
        paint('seeds', seeds === null ? {
            empty: { icon: 'bx-envelope', title: 'For all flows', hint: 'The spam check is for your whole account. Pick "All flows" above to see it.' }
        } : seeds.length === 0 ? {
            empty: { icon: 'bx-envelope', hint: 'Run a spam check on the Flows tab to see where your emails land.' }
        } : {
            legend: SEED_PARTS.map(function (p) {
                return '<span class="rpt-key"><span class="rpt-swatch" style="background:' + p.color + '"></span><i class="bx ' + p.icon + '"></i>' + esc(p.name) + '</span>';
            }).join(''),
            charts: [{ slot: 'main', build: function (el) {
                var top = 0;
                seeds.forEach(function (t) { top = Math.max(top, t.inbox + t.spam + t.missing + t.error); });
                return AC.base('bar', {
                    chart: { height: 240, stacked: true },
                    series: SEED_PARTS.map(function (p) { return { name: p.name, data: seeds.map(function (t) { return t[p.key]; }) }; }),
                    colors: SEED_PARTS.map(function (p) { return p.color; }),
                    xaxis: { categories: thin(seeds.map(function (t) { return t.label.split(',')[0]; }), 6), labels: { rotate: 0, trim: false } },
                    yaxis: scale(top),
                    plotOptions: { bar: { columnWidth: colWidth(el, seeds.length) } },
                    legend: { show: false },
                    tooltip: { shared: true, intersect: false, x: { formatter: function (v, o) {
                        var t = seeds[o.dataPointIndex];
                        return esc(t ? t.label + (t.subject ? ': ' + t.subject : '') : '');
                    } } }
                });
            } }],
            table: {
                head: ['Spam check', 'In the inbox', 'In spam', 'Not found', 'Could not check'],
                rows: seeds.map(function (t) { return [t.label, num(t.inbox), num(t.spam), num(t.missing), num(t.error)]; })
            }
        });
    }

    /** Reply rate per group: ranked bars, best first; one group is a sentence; none is the empty state. */
    /** One row of a meter list: the name, a 0-100% track and the figure. */
    function meter(name, share, figure, title) {
        return '<div class="axc-meter" title="' + esc(title) + '">' +
            '<div class="axc-meter-name">' + esc(name) + '</div>' +
            '<div class="axc-meter-track" aria-hidden="true"><div class="axc-meter-fill" style="width:' + Math.max(0, Math.min(100, share || 0)).toFixed(1) + '%;background:' + color('Replies') + '"></div></div>' +
            '<div class="axc-meter-figure">' + esc(figure) + '</div></div>';
    }

    /** Reply rates as a meter list, highest first (the server sorts them). */
    function rateCard(key, rows, o) {
        if (o.pickedEmpty) {
            paint(key, { empty: o.pickedEmpty });
            return;
        }
        if (!rows || rows.length === 0) {
            paint(key, { empty: { hint: o.hint } });
            return;
        }

        var html = '<div class="axc-meters">' + rows.map(function (r) {
            return meter(r.name, r.replyRate, rate(r.replyRate) + ' \u00b7 ' + num(r.replied) + ' of ' + num(r.emailed),
                r.name + ': ' + num(r.replied) + ' of ' + plural(r.emailed, 'business', 'businesses') + ' emailed replied (' + rate(r.replyRate) + ')');
        }).join('') + '</div>' + (rows.length === 1 && o.alone ? '<p class="small text-secondary mt-3 mb-0">' + esc(o.alone) + '</p>' : '');

        var spec = {
            charts: [{ slot: 'main', html: html }],
            table: { head: o.head, rows: rows.map(o.row) }
        };
        if (o.sub) {
            spec.sub = o.sub;
        }

        paint(key, spec);
    }

    // ==================== loading ====================

    function renderFlows(d) {
        var $select = $('#rptFlow');
        var current = String(state.flowId);
        $select.html('<option value="0">All flows</option>' + d.flows.map(function (f) {
            return '<option value="' + f.id + '">' + esc(f.name) + (f.on ? '' : ' (off)') + '</option>';
        }).join(''));
        $select.val($select.find('option[value="' + current + '"]').length ? current : '0');
    }

    function load() {
        if (state.xhr) { state.xhr.abort(); }
        $('#reportsRoot').addClass('rpt-loading');
        $('#rptUpdated').text('Updating…');

        state.xhr = $.get(URL_REPORT, { range: state.range, flowId: state.flowId || undefined })
            .done(function (res) {
                if (!res || !res.success) {
                    toastr.error((res && res.message) || 'Could not load the report.');
                    return;
                }
                state.data = res.data;
                state.loadedAt = Date.now();
                renderFlows(res.data);
                renderAll(res.data);
                $('#rptUpdated').text('Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
            })
            .fail(function (xhr) {
                if (xhr.statusText === 'abort') { return; }
                if (xhr.status === 404 && state.flowId) {
                    toastr.warning('That flow is gone. Showing all flows.');
                    state.flowId = 0;
                    $('#rptFlow').val('0');
                    load();
                    return;
                }
                $('#rptUpdated').text('');
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load the report.');
            })
            .always(function () {
                $('#reportsRoot').removeClass('rpt-loading');
                state.xhr = null;
            });
    }

    function open() {
        if (!state.opened || Date.now() - state.loadedAt > RELOAD_AFTER_MS) {
            state.opened = true;
            load();
        }
    }

    function setTabInUrl(tab) {
        if (!window.history || !window.history.replaceState) { return; }
        var url = new URL(window.location.href);
        if (tab) { url.searchParams.set('tab', tab); } else { url.searchParams.delete('tab'); }
        window.history.replaceState(null, '', url.toString());
    }

    $(function () {
        $('#rptRange').on('click', 'button[data-range]', function () {
            var range = String($(this).data('range'));
            if (range === state.range) { return; }
            state.range = range;
            $('#rptRange button').each(function () {
                var on = String($(this).data('range')) === range;
                $(this).toggleClass('active', on).attr('aria-pressed', on ? 'true' : 'false');
            });
            load();
        });

        $('#rptFlow').on('change', function () {
            state.flowId = parseInt(this.value, 10) || 0;
            load();
        });

        $('#reportsRoot').on('click', '[data-toggle-table]', function () {
            var key = $(this).closest('.rpt-card').data('card');
            asTable[key] = !asTable[key];
            show(key);
        });

        // Redraw when the tab's width changed since the charts were drawn: a window resize, the
        // sidebar opened or closed, or a resize while the tab was hidden.
        function fitWidth() {
            var width = $('#reportsRoot').width();
            if (state.data && width > 0 && $('#paneReports').is(':visible') && Math.abs(width - state.drawnWidth) > 1) {
                renderAll(state.data);
            }
        }
        var resizeTimer = null;
        function fitSoon() {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(fitWidth, 250);
        }
        $(window).on('resize', fitSoon);
        if (window.ResizeObserver) {
            new ResizeObserver(fitSoon).observe(document.getElementById('reportsRoot'));
        }

        $('#tabReports').on('shown.bs.tab', function () {
            setTabInUrl('reports');
            fitWidth();
            open();
        });
        $('#tabFlows').on('shown.bs.tab', function () { setTabInUrl(null); });

        if ($('#paneReports').hasClass('active')) { open(); }
    });
})(jQuery);
</script>
