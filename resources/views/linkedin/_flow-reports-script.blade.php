{{--
    LinkedIn > Flows > Reports (included inside the Flows page's script, after _script-helpers).
    ApexCharts and public/axis-charts load the first time the tab opens, so the list stays fast.
    One JSON endpoint (linkedin-flows.reports-data) per range / flow; every chart card has a
    "Show as table" switch and a plain empty state.
--}}
    const REP = {
        data: @json(route('linkedin-flows.reports-data')),
        apex: @json(URL::asset('build/libs/apexcharts/apexcharts.min.js')),
        axc: @json(URL::asset('axis-charts/axis-charts.js'))
    };
    /* Fixed key order: each measure keeps its colour in every chart and tile. */
    const REP_KEYS = ['invites', 'accepted', 'messages', 'replies', 'comments', 'answered', 'followers'];
    const REP_NAMES = {
        invites: 'Connect requests sent', accepted: 'Accepted', messages: 'Messages sent', replies: 'People who replied',
        comments: 'Comments on people\'s posts', answered: 'Replies to my comments answered', followers: 'Followers'
    };
    const rep = { range: '30', flow: 'all', data: null, started: false, req: null, charts: [] };
    let repLibs = null;

    const repScript = (src) => new Promise(function (ok, no) {
        const s = document.createElement('script');
        s.src = src;
        s.onload = ok;
        s.onerror = function () { no(new Error('script')); };
        document.head.appendChild(s);
    });
    const repCharts = () => repLibs || (repLibs = (window.ApexCharts ? Promise.resolve() : repScript(REP.apex))
        .then(function () { return window.AxisCharts ? null : repScript(REP.axc); })
        .catch(function (e) { repLibs = null; throw e; }));

    function repLoad() {
        const $box = $('#liReports');
        if (rep.data) { $box.addClass('rep-loading'); }   // the last numbers stay, dimmed, until the new ones come
        if (rep.req) { rep.req.abort(); }
        const req = $.ajax({ url: REP.data, data: { range: rep.range, flow: rep.flow }, dataType: 'json' });
        rep.req = req;
        Promise.all([repCharts(), Promise.resolve(req)]).then(function (out) {
            if (req !== rep.req) { return; }
            rep.req = null;
            $box.removeClass('rep-loading');
            const res = out[1];
            if (!res || !res.success) { toastr.error((res && res.message) || 'Could not load the reports.'); return; }
            rep.data = res.data;
            repRender(res.data);
        }).catch(function (err) {
            if (req !== rep.req || (err && err.statusText === 'abort')) { return; }
            rep.req = null;
            $box.removeClass('rep-loading');
            if (!rep.data) {
                $('#repKpis').html('<p class="text-danger mb-0">Could not load the reports. Reload the page to try again.</p>');
            }
            if (err && typeof err === 'object' && 'status' in err) {
                fail(err, 'Could not load the reports.');
            } else {
                toastr.error('Could not load the charts. Reload the page to try again.');
            }
        });
    }

    // ---------- pieces ----------

    const repEmpty = (icon, title, hint) => '<div class="axc-empty"><i class="bx ' + esc(icon) + '" aria-hidden="true"></i><p>' + esc(title) + '</p>'
        + (hint ? '<small>' + esc(hint) + '</small>' : '') + '</div>';

    function repCard(id, title, sub, cls) {
        return '<div class="' + (cls || 'col-xl-6') + '"><div class="card h-100 mb-0"><div class="card-body">'
            + '<div class="axc-card-head"><div><h5 class="axc-card-title">' + esc(title) + '</h5>' + '<div class="axc-card-sub" id="sub-' + id + '">' + esc(sub || '') + '</div>' + '</div>'
            + '<button type="button" class="axc-table-toggle text-nowrap" data-card="' + id + '" aria-pressed="false" aria-controls="table-' + id + '">Show as table</button></div>'
            + '<div class="rep-chart" id="chart-' + id + '"></div>'
            + '<div class="rep-table d-none" id="table-' + id + '"></div>'
            + '</div></div></div>';
    }
    const repRow = (cards) => '<div class="row g-3 mb-3">' + cards.join('') + '</div>';
    const repHeading = (text, sub) => '<h5 class="rep-h text-dark mt-4 mb-2">' + esc(text) + (sub ? ' <small class="text-secondary fw-normal">' + esc(sub) + '</small>' : '') + '</h5>';

    function repEmptyInto(id, icon, title, hint) {
        $('#chart-' + id).html(repEmpty(icon, title, hint)).removeClass('d-none');
        $('#table-' + id).addClass('d-none');
        $('[data-card="' + id + '"]').addClass('d-none');
    }

    function repTable(id, head, rows) {
        $('#table-' + id).html('<div class="table-responsive"><table class="table table-sm axc-table mb-0"><thead><tr>'
            + head.map((h, i) => '<th scope="col"' + (i ? ' class="text-end"' : '') + '>' + esc(h) + '</th>').join('') + '</tr></thead><tbody>'
            + (rows.length ? rows.map((r) => '<tr>' + r.map((c, i) => (i ? '<td class="text-end">' : '<td class="text-dark">') + esc(c) + '</td>').join('') + '</tr>').join('')
                : '<tr><td colspan="' + head.length + '" class="text-secondary">No results yet.</td></tr>')
            + '</tbody></table></div>');
    }

    function repDraw(id, opts) {
        const chart = AxisCharts.render('#chart-' + id, opts);
        if (chart) { rep.charts.push(chart); }
    }

    const repMeter = (name, share, figure, strong, title) => '<div class="axc-meter" title="' + esc(title || (name + ': ' + figure)) + '">'
        + '<div class="axc-meter-name">' + (strong ? '<strong>' + esc(name) + '</strong>' : esc(name)) + '</div>'
        + '<div class="axc-meter-track" aria-hidden="true"><div class="axc-meter-fill" style="width:' + Math.max(0, Math.min(100, share)).toFixed(1) + '%"></div></div>'
        + '<div class="axc-meter-figure">' + esc(figure) + '</div></div>';

    const repDay = (ymd) => new Date(ymd + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    const repPeriod = (d) => d.range.unit === 'week' ? 'Week of' : 'Day';
    /* Category labels: a few evenly spaced ones on long ranges, every one on short ranges. */
    const repTicks = (n) => (n > 10 ? 6 : undefined);
    /* On a phone the card is narrow: four date labels instead of seven. */
    const repNarrow = (n) => (n > 4 ? [{ breakpoint: 576, options: { xaxis: { tickAmount: 3 } } }] : []);
    /* A bar chart's value axis: ends on a round number, with room past the longest bar for its label. */
    const repAxis = (max, room) => {
        const top = Math.max(1, max) * room;
        if (top <= 4) { return { max: Math.ceil(top), tickAmount: Math.ceil(top) }; }
        const raw = top / 4;
        const mag = Math.pow(10, Math.floor(Math.log10(raw)));
        const step = [1, 2, 2.5, 3, 4, 5, 6, 8, 10].map((m) => m * mag).find((x) => x >= raw && Number.isInteger(x)) || Math.ceil(raw);
        return { max: step * 4, tickAmount: 4 };
    };
    /* Labels at the bars' tips. ApexCharts pulls a left-anchored label back over a short bar, so each label
       is centred instead and padded (figure spaces) to the widest one's width: every label then starts 6px past its tip. */
    function repTips(texts) {
        const c = document.createElement('canvas').getContext('2d');
        c.font = '500 12px ' + getComputedStyle(document.getElementById('liReports') || document.body).fontFamily;
        const w = (t) => c.measureText(t).width;
        const max = Math.max(0, ...texts.map(w));
        return {
            offsetX: Math.round(max / 2) + 6,
            texts: texts.map((t) => { let x = t; while (w(x + '\u2007') <= max + 0.5 && x.length < t.length + 20) { x += '\u2007'; } return x; })
        };
    }

    // ---------- render ----------

    /* ApexCharts' destroy() leaves a redraw queued by a resize in the last 150 ms; it would then draw
       the gone chart with no width (console "NaN" errors). Clear it first. */
    const repKill = (c) => {
        try { clearTimeout(c.w.globals.resizeTimer); } catch (e) { /* no timer */ }
        try { c.destroy(); } catch (e) { /* already gone */ }
    };

    function repRender(d) {
        rep.charts.forEach(repKill);
        rep.charts = [];

        $('#repFlow').html(['<option value="all">All flows</option>'].concat(d.flows.map((f) => '<option value="' + f.id + '">'
            + esc(f.name) + (f.kind === 'posts' ? ' (comment flow)' : '') + (f.on ? '' : ' (off)') + '</option>')).join('')).val(String(d.scope.flow));
        rep.flow = String(d.scope.flow);   // a flow that is gone reads as all flows
        $('#repRangeLabel').text(d.range.label + (d.range.unit === 'week' ? ' · by week' : ' · by day'));

        repTiles(d);
        repSections(d);
    }

    function repTiles(d) {
        const P = AxisCharts.palette;
        $('#repKpis').html(d.kpis.map(function (k) {
            const value = k.value === null || k.value === undefined ? '—' : esc(num(k.value));
            const rate = k.rate !== null && k.rate !== undefined ? '<span class="rep-rate">' + esc(AxisCharts.pct(k.rate)) + '</span>' : '';
            let note = esc(k.note || '');
            if (k.warn) {
                note = '<i class="bx bx-pause-circle me-1" style="color:' + P.status.serious + '" aria-hidden="true"></i>' + note;
            }
            if (k.key === 'followers' && k.change) {
                note = '<span class="' + (k.change > 0 ? 'up' : 'down') + '"><i class="bx ' + (k.change > 0 ? 'bx-up-arrow-alt' : 'bx-down-arrow-alt') + '" aria-hidden="true"></i>'
                    + (k.change > 0 ? '+' : '−') + esc(num(Math.abs(k.change))) + '</span> in this range';
            }
            return '<div class="axc-tile"><div class="axc-tile-label">' + esc(k.label) + '</div><div class="axc-tile-value">' + value + rate + '</div>'
                + '<div class="axc-tile-note">' + note + '</div><div class="axc-tile-spark" id="spark-' + esc(k.key) + '"></div></div>';
        }).join('')).toggleClass('rep-k8', d.kpis.length === 8);
        d.kpis.forEach(function (k) { repSpark(k, d); });
    }

    /* A tile's small line: the same numbers as its chart, without axes. */
    function repSpark(k, d) {
        let data = d.trend[k.key] || null;
        let labels = d.labels;
        if (k.key === 'followers' && d.followers) {
            data = d.followers.points.map((p) => p[1]);
            labels = d.followers.points.map((p) => repDay(p[0]));
        }
        if (!data || data.length < 2 || !data.some((v) => v > 0)) {
            $('#spark-' + k.key).remove();
            return;
        }
        const chart = AxisCharts.render('#spark-' + k.key, AxisCharts.base('area', {
            chart: { height: 34, sparkline: { enabled: true }, animations: { enabled: false } },
            series: [{ name: k.label, data: data }],
            colors: AxisCharts.colorsFor(REP_KEYS, [k.key]),
            stroke: { width: 1.5 },
            xaxis: { categories: labels },
            yaxis: { min: k.key === 'followers' ? undefined : 0 },
            legend: { show: false },
            tooltip: { x: { show: true, formatter: (v, o) => labels[o.dataPointIndex] }, marker: { show: false } }
        }));
        if (chart) { rep.charts.push(chart); }
    }

    function repSections(d) {
        const s = d.scope.kind;
        const per = d.range.unit === 'week' ? 'By week' : 'By day';
        let html = '';
        if (s !== 'posts') {
            html += repHeading('Over time');
            html += repRow([repCard('invites', 'Connect requests and accepts', per), repCard('messages', 'Messages and replies', per)]);
        }
        if (s === 'all') {
            html += repRow([repCard('comments', 'Comments and answered replies', per), repCard('followers', 'Followers', 'Your LinkedIn followers, read once a day')]);
        } else if (s === 'posts') {
            html += repHeading('Over time');
            html += repRow([repCard('comments', 'Comments and answered replies', per, 'col-12')]);
        }
        if (s === 'people') {
            html += repHeading('Inside this flow', d.scope.name);
            html += repRow([repCard('steps', 'How far people got', 'People who went in during this range, and how many reached each step', 'col-xl-7'),
                repCard('choices', 'What the AI decided', 'How often each AI decision step picked each path', 'col-xl-5')]);
        } else if (s === 'all') {
            html += repHeading('Inside one flow');
            html += repRow(['<div class="col-12"><div class="card mb-0"><div class="card-body">'
                + repEmpty('bx-git-branch', 'Pick a flow', 'Choose a flow in "Flow" above to see how many people reached each of its steps and what the AI decided.')
                + '</div></div></div>']);
        }
        if (s !== 'posts') {
            html += repHeading('Flows side by side');
            html += repRow([repCard('accept', 'Acceptance rate by flow', 'Of the connect requests sent in this range, how many were accepted so far'),
                repCard('reply', 'Reply rate by flow', 'Of the people messaged in this range, how many replied')]);
        }
        if (s !== 'people') {
            html += repHeading('Comment flow');
            html += repRow([repCard('plan', 'Comments a day against your plan', ''), repCard('found', 'Replies under your comments', '')]);
        }
        if (s !== 'posts') {
            html += repHeading('When people answer');
            html += repRow([repCard('hours', 'When people accept and reply', 'By hour of the day, Philippine time', 'col-12')]);
        }
        $('#repSections').html(html);

        if (s !== 'posts') {
            repLines('invites', ['invites', 'accepted'], d, 'bx-user-plus', 'Numbers appear once a flow with a "Send a connect request" step is on and the Chrome extension sends requests.');
            repLines('messages', ['messages', 'replies'], d, 'bx-message-square-dots', d.messagesOn
                ? 'Numbers appear once a flow\'s message step sends, and people answer.'
                : 'Messages are switched off in Settings, so message steps wait. Switch Messages on to send them.');
            repCompare('accept', 'accept', d);
            repCompare('reply', 'reply', d);
            repHours(d);
        }
        if (s !== 'people') {
            repLines('comments', ['comments', 'answered'], d, 'bx-conversation', 'Numbers appear once the comment flow is on and its comments go out.');
            repPlan(d);
            repFound(d);
        }
        if (s === 'all') { repFollowers(d); }
        if (s === 'people') { repSteps(d); repChoices(d); }
    }

    // ---------- charts ----------

    function repLines(id, keys, d, icon, hint) {
        const data = keys.map((k) => d.trend[k] || []);
        repTable(id, [repPeriod(d)].concat(keys.map((k) => REP_NAMES[k])), d.labels.map((l, i) => [l].concat(data.map((a) => num(a[i])))));
        if (!data.some((a) => a.some((v) => v > 0))) {
            repEmptyInto(id, icon, 'No results yet', hint);
            return;
        }
        repDraw(id, AxisCharts.base('line', {
            series: keys.map((k, i) => ({ name: REP_NAMES[k], data: data[i] })),
            colors: AxisCharts.colorsFor(REP_KEYS, keys),
            xaxis: { categories: d.labels, tickAmount: repTicks(d.labels.length), labels: { rotate: 0 } },
            markers: { size: d.labels.length <= 2 ? 5 : 0 },
            responsive: repNarrow(d.labels.length),
            tooltip: { x: { show: true, formatter: (v, o) => (d.range.unit === 'week' ? 'Week of ' : '') + d.labels[o.dataPointIndex] } }
        }));
    }

    function repFollowers(d) {
        const pts = d.followers ? d.followers.points : [];
        repTable('followers', [repPeriod(d), 'Followers'], pts.map((p) => [repDay(p[0]), num(p[1])]));
        if (!pts.length) {
            repEmptyInto('followers', 'bx-user-voice', 'No results yet', 'The Chrome extension (version 1.8.0 or newer) reads your follower count once a day while LinkedIn runs.');
            return;
        }
        repDraw('followers', AxisCharts.base('line', {
            series: [{ name: 'Followers', data: pts.map((p) => ({ x: new Date(p[0] + 'T00:00:00').getTime(), y: p[1] })) }],
            colors: AxisCharts.colorsFor(REP_KEYS, ['followers']),
            xaxis: { type: 'datetime', labels: { datetimeUTC: false, format: 'MMM d' } },
            yaxis: { min: undefined },
            markers: { size: pts.length <= 2 ? 5 : 0 },
            legend: { show: false },
            tooltip: { x: { formatter: (v) => (d.range.unit === 'week' ? 'Week of ' : '') + new Date(v).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }) } }
        }));
    }

    function repSteps(d) {
        const st = d.steps;
        const nodes = st ? st.nodes : [];
        $('#sub-steps').text(st && st.people ? num(st.people) + ' ' + (st.people === 1 ? 'person' : 'people') + ' went in during this range. How many reached each step, in step order.'
            : 'People who went in during this range, and how many reached each step');
        repTable('steps', ['Step', 'On the path', 'People', 'Of the first step'], nodes.map((n) => ['#' + n.number + ' ' + n.label, n.branch || '', num(n.reached), n.pct === null ? '—' : AxisCharts.pct(n.pct)]));
        if (!st || !st.people || !nodes.some((n) => n.reached > 0)) {
            repEmptyInto('steps', 'bx-git-branch', 'No results yet', 'Numbers appear when people go into this flow. Switch it on, or pick a longer range.');
            return;
        }
        const P = AxisCharts.palette;
        const twoLine = nodes.some((n) => n.branch);
        const max = Math.max(1, ...nodes.map((n) => n.reached));
        const ax = repAxis(max, 1.25);
        const axNarrow = repAxis(max, 1.35);
        const tips = repTips(nodes.map((n) => AxisCharts.fmt(n.reached) + (n.pct !== null ? ' · ' + AxisCharts.pct(n.pct, 0) : '')));
        const tipsNarrow = repTips(nodes.map((n) => AxisCharts.fmt(n.reached)));
        repDraw('steps', AxisCharts.base('bar', {
            chart: { height: Math.max(180, nodes.length * (twoLine ? 44 : 34) + 50) },
            series: [{ name: 'People', data: nodes.map((n) => n.reached) }],
            colors: [P.seq[450]],
            plotOptions: { bar: { horizontal: true, barHeight: '64%', borderRadius: 3, dataLabels: { position: 'top' } } },
            dataLabels: {
                enabled: true, textAnchor: 'middle', offsetX: tips.offsetX,
                style: { colors: [P.ink], fontSize: '12px', fontWeight: 500 },
                formatter: (v, o) => tips.texts[o.dataPointIndex]
            },
            xaxis: { categories: nodes.map((n) => n.branch ? ['#' + n.number + ' ' + n.label, 'on "' + n.branch + '"'] : '#' + n.number + ' ' + n.label),
                min: 0, max: ax.max, tickAmount: ax.tickAmount, labels: { formatter: (v) => AxisCharts.fmt(Math.round(v)) } },
            yaxis: { labels: { maxWidth: 260, formatter: (v) => v } },
            grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
            legend: { show: false },
            /* On a phone: shorter step names and only the count at each bar (the % is in the tooltip and the table). */
            responsive: [{ breakpoint: 576, options: {
                xaxis: { max: axNarrow.max, tickAmount: axNarrow.tickAmount },
                yaxis: { labels: { maxWidth: 140, formatter: (v) => v } },
                dataLabels: { offsetX: tipsNarrow.offsetX, formatter: (v, o) => tipsNarrow.texts[o.dataPointIndex] }
            } }],
            tooltip: { shared: false, intersect: false, y: { formatter: (v, o) => num(v) + (v === 1 ? ' person' : ' people')
                + (nodes[o.dataPointIndex].pct !== null ? ' (' + AxisCharts.pct(nodes[o.dataPointIndex].pct) + ' of the first step)' : '') } }
        }));
    }

    function repChoices(d) {
        const decs = d.steps ? d.steps.decisions : [];
        const rows = [];
        decs.forEach((x) => x.choices.forEach((c) => rows.push(['Step ' + x.number, c.label, num(c.n), x.total ? AxisCharts.pct(c.n / x.total * 100, 0) : '—'])));
        repTable('choices', ['AI decision', 'Path', 'Times', 'Share'], rows);
        if (!decs.length) {
            repEmptyInto('choices', 'bx-bot', 'No AI decision step', 'Add an "AI decision" step to this flow to let the AI pick a path from what people write.');
            return;
        }
        if (!decs.some((x) => x.total > 0)) {
            repEmptyInto('choices', 'bx-bot', 'No results yet', 'Numbers appear once the AI decides for someone in this flow during this range.');
            return;
        }
        $('#chart-choices').html(decs.map((x) => '<div class="mb-3"><div class="small text-dark fw-semibold mb-2">Step ' + esc(x.number) + ' · AI decision '
            + '<span class="text-secondary fw-normal">(' + esc(num(x.total)) + ' ' + (x.total === 1 ? 'choice' : 'choices') + ')</span></div><div class="axc-meters">'
            + x.choices.map((c) => {
                const share = x.total ? c.n / x.total * 100 : 0;
                return repMeter(c.label, share, num(c.n) + ' · ' + AxisCharts.pct(share, 0), false, c.label + ': ' + num(c.n) + ' of ' + num(x.total) + ' (' + AxisCharts.pct(share) + ')');
            }).join('') + '</div></div>').join(''));
    }

    function repCompare(id, part, d) {
        const c = (d.compare && d.compare[part]) || { rows: [], none: 0 };
        const what = part === 'accept' ? 'sent' : 'messaged';
        repTable(id, ['Flow', part === 'accept' ? 'Acceptance rate' : 'Reply rate', part === 'accept' ? 'Accepted' : 'Replied', part === 'accept' ? 'Requests sent' : 'People messaged'],
            c.rows.map((r) => [r.name + (r.on ? '' : ' (off)'), AxisCharts.pct(r.rate), num(r.n), num(r.of)]));
        if (!c.rows.length) {
            repEmptyInto(id, part === 'accept' ? 'bx-user-check' : 'bx-message-rounded-check', 'No results yet',
                part === 'accept' ? 'No flow sent a connect request in this range.' : 'No flow messaged anyone in this range.');
            return;
        }
        $('#chart-' + id).html('<div class="axc-meters">' + c.rows.map((r) => repMeter(r.name + (r.on ? '' : ' (off)'), r.rate,
            AxisCharts.pct(r.rate, 0) + ' · ' + num(r.n) + ' of ' + num(r.of), String(r.id) === String(d.scope.flow),
            r.name + ': ' + num(r.n) + ' of ' + num(r.of) + ' ' + what + ' (' + AxisCharts.pct(r.rate) + ')')).join('') + '</div>'
            + (c.none ? '<p class="small text-secondary mt-3 mb-0">' + esc(num(c.none)) + ' other ' + (c.none === 1 ? 'flow' : 'flows') + ' had nobody ' + what + ' in this range.</p>' : ''));
    }

    function repPlan(d) {
        const data = d.trend.comments || [];
        const plan = d.comments.plan;
        const daily = d.range.unit === 'day';
        $('#sub-plan').text(daily ? 'The shaded band is your plan: ' + plan.min + '-' + plan.max + ' comments a day on active days' : 'By week (the daily plan shows for 90 days or less)');
        repTable('plan', [repPeriod(d), 'Comments', daily ? 'Plan' : ''].filter(Boolean), d.labels.map((l, i) => [l, num(data[i])].concat(daily ? [plan.min + '-' + plan.max] : [])));
        if (!data.some((v) => v > 0)) {
            repEmptyInto('plan', 'bx-conversation', 'No results yet', 'Numbers appear once the comment flow is on and its comments go out.');
            return;
        }
        repDraw('plan', AxisCharts.base('line', {
            series: [{ name: REP_NAMES.comments, data: data }],
            colors: AxisCharts.colorsFor(REP_KEYS, ['comments']),
            xaxis: { categories: d.labels, tickAmount: repTicks(d.labels.length), labels: { rotate: 0 } },
            yaxis: { max: (v) => Math.max(v, daily ? plan.max + 2 : v) },
            markers: { size: d.labels.length <= 2 ? 5 : 0 },
            responsive: repNarrow(d.labels.length),
            legend: { show: false },
            annotations: daily && plan.max > 0 ? { yaxis: [{
                y: plan.min, y2: plan.max, fillColor: '#dbe7f7', opacity: 0.55, borderColor: 'transparent', label: { text: '' }
            }] } : {},
            tooltip: { x: { show: true, formatter: (v, o) => (d.range.unit === 'week' ? 'Week of ' : '') + d.labels[o.dataPointIndex] } }
        }));
    }

    function repFound(d) {
        const r = d.comments.replies || {};
        const parts = [
            ['answered', 'Answered'], ['liked', 'Liked (emoji replies)'], ['byHand', 'You answered on LinkedIn'],
            ['held', 'Waiting for your OK'], ['queued', 'Going out soon'], ['skipped', 'Skipped (spam or too old)'], ['failed', 'Could not be answered']
        ].filter((p) => p[0] === 'answered' || (r[p[0]] || 0) > 0);
        $('#sub-found').text((r.found || 0) > 0 ? num(r.found) + ' found under your comments in this range, and what became of them' : 'Found under your comments in this range');
        repTable('found', ['What became of them', 'Replies'], parts.map((p) => [p[1], num(r[p[0]] || 0)]));
        if (!(r.found > 0)) {
            repEmptyInto('found', 'bx-message-rounded-dots', 'No results yet', 'The comment flow watches the replies under each of its comments for 10 days.');
            return;
        }
        const P = AxisCharts.palette;
        const ax = repAxis(Math.max(1, ...parts.map((p) => r[p[0]] || 0)), 1.2);
        const tips = repTips(parts.map((p) => AxisCharts.fmt(r[p[0]] || 0)));
        repDraw('found', AxisCharts.base('bar', {
            chart: { height: Math.max(150, parts.length * 34 + 50) },
            series: [{ name: 'Replies', data: parts.map((p) => r[p[0]] || 0) }],
            colors: [P.series[0]],
            plotOptions: { bar: { horizontal: true, barHeight: '62%', borderRadius: 3, dataLabels: { position: 'top' } } },
            dataLabels: { enabled: true, textAnchor: 'middle', offsetX: tips.offsetX, style: { colors: [P.ink], fontSize: '12px', fontWeight: 500 }, formatter: (v, o) => tips.texts[o.dataPointIndex] },
            xaxis: { categories: parts.map((p) => p[1]), min: 0, max: ax.max, tickAmount: ax.tickAmount, labels: { formatter: (v) => AxisCharts.fmt(Math.round(v)) } },
            yaxis: { labels: { maxWidth: 240, formatter: (v) => v } },
            grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
            legend: { show: false },
            tooltip: { shared: false, intersect: false, y: { formatter: (v) => num(v) + (v === 1 ? ' reply' : ' replies') } }
        }));
    }

    function repHours(d) {
        const h = d.hours || { accepted: [], replies: [] };
        const labels = Array.from({ length: 24 }, (x, i) => (i % 12 === 0 ? 12 : i % 12) + (i < 12 ? ' AM' : ' PM'));
        repTable('hours', ['Hour', 'Accepted', 'Replied'], labels.map((l, i) => [l, num(h.accepted[i] || 0), num(h.replies[i] || 0)]));
        if (!h.accepted.some((v) => v > 0) && !h.replies.some((v) => v > 0)) {
            repEmptyInto('hours', 'bx-time-five', 'No results yet', 'Shows once people accept your requests or reply to your messages.');
            return;
        }
        repDraw('hours', AxisCharts.base('bar', {
            chart: { height: 260 },
            series: [{ name: 'Accepted', data: h.accepted }, { name: 'Replied', data: h.replies }],
            colors: AxisCharts.colorsFor(REP_KEYS, ['accepted', 'replies']),
            plotOptions: { bar: { columnWidth: '72%' } },
            xaxis: { categories: labels, labels: { rotate: 0 } },
            tooltip: { shared: true, intersect: false }
        }));
    }

    // ---------- filters, table switch, the tab ----------

    $('#liReports').on('click', '.axc-range button', function () {
        rep.range = String($(this).data('range'));
        $('#liReports .axc-range button').each(function () {
            const on = String($(this).data('range')) === rep.range;
            $(this).toggleClass('active', on).attr('aria-pressed', on ? 'true' : 'false');
        });
        repLoad();
    });
    $('#repFlow').on('change', function () {
        rep.flow = String($(this).val());
        repLoad();
    });
    $('#liReports').on('click', '.axc-table-toggle', function () {
        const id = $(this).data('card');
        const table = $(this).attr('aria-pressed') !== 'true';
        $(this).attr('aria-pressed', table ? 'true' : 'false').text(table ? 'Show as chart' : 'Show as table');
        $('#chart-' + id).toggleClass('d-none', table);
        $('#table-' + id).toggleClass('d-none', !table);
    });

    const repSetTab = (tab) => {
        const u = new URL(window.location.href);
        if (tab === 'reports') { u.searchParams.set('tab', 'reports'); } else { u.searchParams.delete('tab'); }
        window.history.replaceState(null, '', u.toString());
    };
    const repOpen = () => {
        if (!rep.started) { rep.started = true; repLoad(); return; }
        window.dispatchEvent(new Event('resize'));   // charts drawn while the tab was hidden take their width again
    };
    $('#tabReportsBtn').on('shown.bs.tab', function () { repSetTab('reports'); repOpen(); });
    $('#tabFlowsBtn').on('shown.bs.tab', function () { repSetTab('flows'); });
    if (@json($tab ?? 'flows') === 'reports') { repOpen(); }
