/*
 * Facebook > Friend finder > one batch (2026-12-18): its own picture. The batch (where
 * it is, its companies, who it looks for, its goal ring), numbers that count up, the
 * moving flow (AiFlowBuilder, comets while it runs), from found to friends, each day,
 * its groups (or, for friends of friends, the friends whose lists were read), who is next
 * in line for a request, why people were left out, its AI scores, its biggest new friends
 * and its log; run / pause / edit / end / delete. Reloads itself every 30 seconds while
 * the tab is shown.
 * Needs fbf-common.js, ai-flow-builder.js, axis-charts.js (ApexCharts).
 */
(function (w, $) {
    'use strict';

    const F = w.FBF;
    const AX = w.AxisCharts;
    const PAGE = w.FBF_PAGE || {};
    const U = PAGE.routes || {};
    const ID = PAGE.batchId;
    const st = { d: null, req: null, builder: null, heroSig: null, daysSig: null, scoresSig: null };
    const esc = F.esc;
    const num = F.num;

    F.routes(U);

    // ==================== the flow (read-only; the numbers come from the server) ====================
    const grey = '#74788d';
    const KINDS = {
        find: { label: 'Find people in groups', icon: 'bx bx-group', color: '#1877F2', addable: false,
            title: function () { return 'Find active people in the groups'; },
            summary: function (d) { return 'Recent posts and the people commenting on them, in the batch\'s ' + d.groups + ' group' + (d.groups === 1 ? '' : 's') + '\nUp to ' + d.scans + ' group(s) a day; read again after 5 days while new people turn up'; } },
        lists: { label: 'Read friends\' lists', icon: 'bx bx-share-alt', color: '#1877F2', addable: false,
            title: function () { return 'Read the friends lists of your friends'; },
            summary: function (d) { return 'Who your friends know, the ones closest to the topics first; hidden lists are skipped\nUp to ' + d.lists + ' list(s) a day, slowly, like a person scrolling'; } },
        look: { label: 'Read their profile', icon: 'bx bx-id-card', color: '#556ee6', addable: false,
            title: function () { return 'Read their profile'; },
            summary: function (d) { return 'Professional or personal, followers, friends, work, bio, and when they posted over the last ' + d.weeks + ' weeks'; } },
        rules: { label: 'Check the rules', icon: 'bx bx-filter-alt', color: '#0f8a8a', addable: false,
            title: function () { return 'Check who fits'; },
            summary: function (d) { return d.rules.join('\n') + (d.rules.length ? '\n' : '') + 'Friends already, open requests and "Follow" only are left out'; },
            branches: function () { return [{ key: 'pass', label: 'Fits' }, { key: 'out', label: 'Left out' }]; } },
        score: { label: 'AI score', icon: 'bx bx-brain', color: '#6a4ce2', addable: false,
            title: function (d) { return d.topics && d.topics.length ? 'AI score: how close to the topics' : 'AI score: influence and fit'; },
            summary: function (d) { return d.topics && d.topics.length
                ? 'Claude rates 0–100 how much their work, interests and posts are about ' + d.topics.join(', ') + ', and their circle, with a one-line reason'
                : 'Claude rates each person 0–100 for reach and for fit with who this batch looks for, with a one-line reason'; },
            branches: function (d) { return [{ key: 'high', label: 'Score ' + d.min + '+' }, { key: 'low', label: 'Below ' + d.min }]; } },
        request: { label: 'Send a friend request', icon: 'bx bx-user-plus', color: '#34c38f', addable: false,
            title: function () { return 'Send a friend request'; },
            summary: function (d) { return 'Highest score first, ' + d.dailyMin + '–' + d.dailyMax + ' a day for both divisions together, ' + d.gapMin + '–' + d.gapMax + ' minutes apart\n' + d.hours + ', with rest days and a warm-up; no note'; } },
        wait: { label: 'Wait for an answer', icon: 'bx bx-time-five', color: '#f1b44c', addable: false,
            title: function () { return 'Wait for an answer'; },
            summary: function (d) { return 'Their profile is checked every few days\nNo answer in ' + d.days + ' days: the request is cancelled'; },
            branches: function (d) { return [{ key: 'accepted', label: 'Accepted' }, { key: 'cancelled', label: 'No answer in ' + d.days + ' days' }, { key: 'declined', label: 'Declined or removed' }]; } },
        friend: { label: 'New friend', icon: 'bx bx-happy-alt', color: '#34c38f', addable: false, terminal: true,
            title: function () { return 'New friend'; },
            summary: function (d) { return d.goal || 'Their posts reach your feed and yours reach theirs'; } },
        cancel: { label: 'Request cancelled', icon: 'bx bx-x-circle', color: grey, addable: false, terminal: true,
            title: function () { return 'Request cancelled'; }, summary: function () { return 'Cancelled so open requests stay few'; } },
        gone: { label: 'Ended', icon: 'bx bx-minus-circle', color: grey, addable: false, terminal: true,
            title: function () { return 'Ended'; }, summary: function () { return 'They declined, or the request is gone'; } },
        out: { label: 'Left out', icon: 'bx bx-block', color: grey, addable: false, terminal: true,
            title: function () { return 'Left out'; }, summary: function (d) { return d.why || 'No friend request goes to them'; } }
    };

    function goalLine(b) {
        const g = b.goal;
        return g.target ? 'Goal: ' + (g.kind === 'reach' ? F.big(g.target) : num(g.target)) + ' ' + g.unit : 'No goal number: it runs until its ' + (b.source === 'friends' ? 'friends\' lists' : 'groups') + ' are read through';
    }

    function graph(d) {
        const c = d.status;
        const b = d.batch;
        const pace = { dailyMin: c.paceMin, dailyMax: c.paceMax, gapMin: c.gapMin, gapMax: c.gapMax, hours: c.hours };
        const min = b.needs.scoreMin;
        const friends = b.source === 'friends';
        return { version: 1, steps: [
            friends ? { id: 'find', kind: 'lists', data: { lists: c.listsPerDay } } : { id: 'find', kind: 'find', data: { scans: c.scansPerDay, groups: b.groups } },
            { id: 'look', kind: 'look', data: { weeks: b.needs.weeks } },
            // (the last rule, the AI score, is the next step's)
            { id: 'rules', kind: 'rules', data: { rules: b.rules.slice(0, -1) }, branches: [
                { key: 'pass', label: 'Fits', steps: [
                    { id: 'score', kind: 'score', data: { min: min, topics: friends ? b.topics : [] }, branches: [
                        { key: 'high', label: 'Score ' + min + '+', steps: [
                            { id: 'request', kind: 'request', data: pace },
                            { id: 'wait', kind: 'wait', data: { days: c.cancelAfterDays }, branches: [
                                { key: 'accepted', label: 'Accepted', steps: [{ id: 'friend', kind: 'friend', data: { goal: goalLine(b) } }] },
                                { key: 'cancelled', label: 'No answer', steps: [{ id: 'cancel', kind: 'cancel', data: {} }] },
                                { key: 'declined', label: 'Declined or removed', steps: [{ id: 'gone', kind: 'gone', data: {} }] }
                            ] }
                        ] },
                        { key: 'low', label: 'Below ' + min, steps: [{ id: 'out', kind: 'out', data: {} }] }
                    ] }
                ] },
                { key: 'out', label: 'Left out', steps: [{ id: 'unfit', kind: 'out', data: { why: 'No request goes to them. When the numbers change they are looked at again' } }] }
            ] }
        ] };
    }

    function stats(f, b) {
        const parts = (list) => list.filter(Boolean).join(' · ');
        const g = b.goal;
        return { nodes: {
            find: { text: parts(b.source === 'friends' ? [num(f.listsRead) + ' lists read', f.listsHidden ? num(f.listsHidden) + ' hidden' : null, num(f.found) + ' found'] : [num(f.groupsRead) + ' groups read', num(f.found) + ' found']) },
            look: { text: parts([num(f.read) + ' read', f.toRead ? num(f.toRead) + ' here' : null]) },
            rules: { text: num(f.passed) + ' fit', branches: { pass: f.passed, out: f.skippedBeforeAi } },
            unfit: { text: num(f.skippedBeforeAi) + ' left out' },
            score: { text: parts([num(f.scored) + ' scored', f.toScore ? num(f.toScore) + ' here' : null]), branches: { high: f.queued + f.sent, low: f.aiLow } },
            request: { text: parts([num(f.sent) + ' sent', f.queued ? num(f.queued) + ' here' : null]) },
            wait: { text: num(f.waiting) + ' here', branches: { accepted: f.accepted, cancelled: f.cancelled, declined: f.declined } },
            friend: { text: num(f.accepted) + ' new friends' + (g.target && g.kind === 'friends' ? ' of ' + num(g.target) : '') },
            cancel: { text: num(f.cancelled) + ' cancelled' },
            gone: { text: num(f.declined) + ' ended' },
            out: { text: num(f.aiLow) + ' below the score' }
        } };
    }

    /* The whole picture in view: fit its width (the builder's own "Fit to screen"), then make the canvas as tall as the steps. */
    function sizeFlow() {
        const root = document.getElementById('fbfFlow');
        const fit = root.querySelector('button[title="Fit to screen"]');
        if (fit) { fit.click(); }
        requestAnimationFrame(function () {
            const canvas = root.querySelector('.afb-canvas');
            const tree = root.querySelector('.afb-stage');
            if (!canvas || !tree) { return; }
            const h = Math.ceil(tree.getBoundingClientRect().height);
            if (h > 0) { canvas.style.height = Math.max(420, Math.min(2400, h + 48)) + 'px'; }
        });
    }
    let resizing = null;
    w.addEventListener('resize', function () { clearTimeout(resizing); resizing = setTimeout(function () { if (st.builder) { sizeFlow(); } }, 250); });

    function flow(d) {
        const live = d.batch.status === 'running' && !d.status.paused;
        if (!st.builder) {
            $('#fbfFlow').empty();
            st.builder = w.AiFlowBuilder.create(document.getElementById('fbfFlow'), {
                kinds: KINDS, flow: graph(d), stats: stats(d.flow, d.batch), statsLive: /^\s*[\d,]+\s+here\b/i,
                live: live, readOnly: true, height: '620px',
                texts: { readOnly: live ? 'Live picture' : 'Picture' }
            });
            sizeFlow();
            return;
        }
        const g = graph(d);
        if (JSON.stringify(g) !== JSON.stringify(st.builder.getFlow())) { st.builder.setFlow(g); }
        st.builder.setStats(stats(d.flow, d.batch));
        st.builder.setLive(live);
        $('#fbfFlow .afb-readonly-badge').text(live ? 'Live picture' : 'Picture');
    }

    // ==================== the batch ====================
    function hero(d) {
        const b = d.batch;
        const g = b.goal;
        const sig = JSON.stringify([b.status, b.name, b.lookFor, b.groups, b.note, g.kind, g.target, b.companies.map((c) => c.id), b.topics, b.rules]);
        if (st.heroSig !== sig) {
            st.heroSig = sig;
            const run = b.status === 'running'
                ? '<button type="button" class="btn btn-light" data-act="pause"><i class="bx bx-pause me-1"></i>Pause</button>'
                : '<button type="button" class="btn btn-primary" data-act="run"><i class="bx bx-play me-1"></i>' + (b.status === 'draft' ? 'Run' : b.status === 'done' ? 'Run again' : 'Resume') + '</button>';
            const goalText = g.target
                ? '<div class="fbf-goal-big"><span data-goal>0</span> <span class="text-secondary fs-6">of ' + (g.kind === 'reach' ? F.big(g.target) : num(g.target)) + '</span></div>'
                    + '<div class="fbf-goal-text">' + esc(g.unit) + '<span data-eta></span></div>'
                : '<div class="fbf-goal-big"><span data-goal>0</span></div><div class="fbf-goal-text">new friends · no goal number<span data-eta></span></div>';
            $('#fbfHero').html('<div class="fbf-hero">'
                + '<div>' + F.pill(b.status, b.statusLabel) + ' <span class="fbf-pill"><i class="bx ' + esc(b.sourceIcon) + '" aria-hidden="true"></i>' + esc(b.sourceLabel) + '</span>'
                + '<h3>' + esc(b.name) + '</h3>'
                + '<div class="fbf-hero-co">' + b.companies.map((c) => '<span>' + F.logo(c) + esc(c.name) + '</span>').join('')
                + (b.source === 'friends' ? '' : '<span><i class="bx bx-group"></i>' + num(b.groups) + ' group' + (b.groups === 1 ? '' : 's') + '</span>')
                + (b.startedAt ? '<span><i class="bx bx-calendar"></i>Started ' + esc(b.startedAt) + (b.status !== 'draft' ? ' · day ' + num(b.days) : '') + '</span>' : '<span><i class="bx bx-calendar"></i>Made ' + esc(b.createdAt) + ', not run yet</span>')
                + '</div>'
                + (b.source === 'friends' ? '<div class="fbf-topics">' + b.topics.map((t) => '<span>' + esc(t) + '</span>').join('') + '</div>' : '')
                + '<div class="fbf-rules"><strong class="text-dark">Who gets a request:</strong>' + b.rules.map((r) => '<span><i class="bx bx-check" aria-hidden="true"></i>' + esc(r) + '</span>').join('') + '</div>'
                + (b.lookFor ? '<div class="fbf-lookfor" id="fbfLookForText"><strong class="text-dark">Looks for:</strong> ' + esc(b.lookFor) + '</div>'
                    + '<button type="button" class="btn btn-link btn-sm p-0" id="fbfLookForMore" aria-controls="fbfLookForText" aria-expanded="false">More</button>' : '')
                + (b.note && b.status !== 'running' ? '<div class="fbf-bcard-note mt-2"><i class="bx bx-info-circle me-1"></i>' + esc(b.note) + '</div>' : '')
                + '</div>'
                + '<div class="fbf-hero-goal">' + F.ring(120, 11, g.target ? '<span><span data-pct>0</span>%<small>of the goal</small></span>' : '<span><span data-pct>0</span>%<small>accepted</small></span>')
                + '<div>' + goalText + '</div></div>'
                + '<div class="fbf-hero-acts">' + run
                + '<button type="button" class="btn btn-light" data-act="edit"><i class="bx bx-edit me-1"></i>Edit</button>'
                + '<div class="dropdown"><button type="button" class="btn btn-light" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More"><i class="bx bx-dots-horizontal-rounded"></i></button>'
                + '<ul class="dropdown-menu dropdown-menu-end">'
                + '<li><a class="dropdown-item" href="' + esc(U.people + '?batch=' + b.id) + '"><i class="bx bx-group me-2"></i>Its people</a></li>'
                + '<li><a class="dropdown-item" href="' + esc(U.reports + '?batch=' + b.id) + '"><i class="bx bx-bar-chart-alt-2 me-2"></i>In Reports</a></li>'
                + (b.status !== 'done' ? '<li><button type="button" class="dropdown-item" data-act="end"><i class="bx bx-flag me-2"></i>End the batch</button></li>' : '')
                + (b.status !== 'running' ? '<li><hr class="dropdown-divider"></li><li><button type="button" class="dropdown-item text-danger" data-act="delete"><i class="bx bx-trash me-2"></i>Delete</button></li>' : '')
                + '</ul></div></div></div>');
            const lf = document.getElementById('fbfLookForText');
            if (lf && lf.scrollHeight <= lf.clientHeight + 2) { $('#fbfLookForMore').addClass('d-none'); }
        }
        const pct = g.target ? (g.pct || 0) : (b.numbers.rate || 0);
        F.count($('#fbfHero [data-goal]')[0], g.value, g.kind === 'reach' ? F.big : num);
        F.count($('#fbfHero [data-pct]')[0], Math.floor(pct));
        F.ringSet($('#fbfHero .fbf-ringbox')[0], pct, g.reached);
        $('#fbfHero [data-eta]').html(g.reached ? ' · <strong class="text-success">goal reached</strong>' : g.eta ? ' · about ' + num(g.eta) + ' day' + (g.eta === 1 ? '' : 's') + ' to go at this pace' : '');
        document.title = b.name + ' · Friend finder';
    }

    const TILES = [
        ['found', 'Found', 'bx-search', null],
        ['read', 'Profiles read', 'bx-id-card', null],
        ['toSend', 'To send', 'bx-send', 'Scored high enough'],
        ['sent', 'Requests sent', 'bx-user-plus', null],
        ['waiting', 'Waiting', 'bx-time-five', 'For an answer'],
        ['accepted', 'New friends', 'bx-happy-alt', null],
        ['rate', 'Accepted', 'bx-like', 'Of the requests sent'],
        ['reach', 'Followers reached', 'bx-broadcast', 'The new friends\' followers']
    ];
    function tiles(n) {
        if (!$('#fbfTiles').children().length) {
            $('#fbfTiles').html(TILES.map((t, i) => '<div class="fbf-tile" style="--i:' + i + '"><div class="fbf-tile-label"><i class="bx ' + t[2] + '" aria-hidden="true"></i>' + esc(t[1]) + '</div>'
                + '<div class="fbf-tile-value" data-tile="' + t[0] + '">0</div>' + (t[3] ? '<div class="fbf-tile-note">' + esc(t[3]) + '</div>' : '') + '</div>').join(''));
        }
        TILES.forEach(function (t) {
            const el = $('#fbfTiles [data-tile="' + t[0] + '"]')[0];
            if (t[0] === 'rate') { el.textContent = n.rate === null ? '-' : AX.pct(n.rate); return; }
            F.count(el, n[t[0]] || 0, t[0] === 'reach' ? F.big : num);
        });
    }

    function funnel(f) {
        const rows = [
            ['Found', 'bx-search', f.found], ['Profiles read', 'bx-id-card', f.read], ['Fit the rules', 'bx-filter-alt', f.passed], ['Scored high enough', 'bx-brain', f.high],
            ['Requests sent', 'bx-user-plus', f.sent], ['New friends', 'bx-happy-alt', f.accepted]
        ];
        const top = Math.max(1, f.found);
        const shades = AX.ramp(rows.length);
        if (!$('#fbfFunnel').children().length) {
            $('#fbfFunnel').html(rows.map((r, i) => '<div class="fbf-frow"><span class="fbf-frow-name"><i class="bx ' + r[1] + '" aria-hidden="true"></i>' + esc(r[0]) + '</span>'
                + '<span class="fbf-frow-track"><span class="fbf-frow-fill" style="background:' + shades[i] + '"></span></span>'
                + '<span class="fbf-frow-fig"><b data-f></b> <small data-share></small></span></div>').join(''));
        }
        $('#fbfFunnel .fbf-frow').each(function (i) {
            const v = rows[i][2];
            const prev = i ? rows[i - 1][2] : null;
            const fill = this.querySelector('.fbf-frow-fill');
            requestAnimationFrame(() => requestAnimationFrame(() => { fill.style.width = (100 * v / top).toFixed(1) + '%'; }));
            F.count(this.querySelector('[data-f]'), v);
            this.querySelector('[data-share]').textContent = i && prev ? AX.pct(100 * v / prev, 0) : '';
            this.querySelector('.fbf-frow-track').setAttribute('aria-label', rows[i][0] + ': ' + num(v));
            this.querySelector('.fbf-frow-track').setAttribute('role', 'img');
        });
    }

    // ==================== charts ====================
    const KEYS = ['sent', 'accepted', 'cancelled', 'declined'];
    const SHOWN = ['sent', 'accepted', 'cancelled'];
    const NAMES = { sent: 'Requests sent', accepted: 'Accepted', cancelled: 'Cancelled (no answer)' };
    const label = (d) => { const p = d.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }); };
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
    function fresh(id) { AX.clear('#chart-' + id); $('#chart-' + id).removeClass('d-none').empty(); $('#table-' + id).addClass('d-none'); $('[data-card="' + id + '"]').removeClass('d-none').attr('aria-pressed', 'false').text('Show as table'); }

    /* Over a month: summed by week, so the bars stay readable. */
    function buckets(d) {
        if (d.dates.length <= 31) { return { labels: d.dates.map(label), series: d.series, unit: 'Day' }; }
        const labels = [];
        const series = {};
        SHOWN.forEach((k) => { series[k] = []; });
        for (let i = 0; i < d.dates.length; i += 7) {
            labels.push(label(d.dates[i]));
            SHOWN.forEach((k) => { series[k].push(d.series[k].slice(i, i + 7).reduce((a, b) => a + b, 0)); });
        }
        return { labels: labels, series: series, unit: 'Week of' };
    }

    function days(d) {
        const sig = JSON.stringify([d.dates, SHOWN.map((k) => d.series[k])]);
        if (sig === st.daysSig) { return; }
        st.daysSig = sig;
        const total = SHOWN.reduce((n, k) => n + d.series[k].reduce((a, b) => a + b, 0), 0);
        if (!total) { blank('days', 'bx-user-plus', 'No friend requests from this batch yet.', d.batch.status === 'running' ? 'The ' + (d.batch.source === 'friends' ? 'friends\' lists' : 'groups') + ' are read and profiles scored first; requests follow, a few a day.' : 'Run the batch and they show here, day by day.'); return; }
        const b = buckets(d);
        $('#sub-days').text(b.unit === 'Day' ? 'Friend requests sent, accepted and cancelled each day' : 'Friend requests sent, accepted and cancelled each week');
        fresh('days');
        AX.render('#chart-days', AX.base('bar', {
            chart: { height: 290 },
            colors: AX.colorsFor(KEYS, SHOWN),
            stroke: { width: 0 },
            series: SHOWN.map((k) => ({ name: NAMES[k], data: b.series[k] })),
            xaxis: { categories: b.labels, labels: { rotate: -45, rotateAlways: b.labels.length > 16 } },
            plotOptions: { bar: { columnWidth: '82%' } }
        }));
        table('days', [b.unit].concat(SHOWN.map((k) => NAMES[k])), b.labels.map((l, i) => [l].concat(SHOWN.map((k) => AX.fmt(b.series[k][i])))).filter((r) => r.slice(1).some((v) => v !== '0')));
    }

    function scores(s) {
        const sig = JSON.stringify(s.counts);
        if (sig === st.scoresSig) { return; }
        st.scoresSig = sig;
        const total = s.counts.reduce((a, b) => a + b, 0);
        if (!total) { blank('scores', 'bx-brain', 'Nobody scored yet.', 'Claude scores people after their profile is read.'); return; }
        fresh('scores');
        AX.render('#chart-scores', AX.base('bar', {
            chart: { height: 260 },
            colors: [AX.palette.seq[500]], legend: { show: false },
            series: [{ name: 'People', data: s.counts }],
            xaxis: { categories: s.labels, labels: { rotate: -45, rotateAlways: true } }, dataLabels: { enabled: true, style: { colors: [AX.palette.ink] }, offsetY: -18, formatter: (v) => v ? AX.fmt(v) : '' },
            plotOptions: { bar: { dataLabels: { position: 'top' } } }
        }));
        table('scores', ['Score', 'People'], s.labels.map((l, i) => [l, AX.fmt(s.counts[i])]));
    }

    /* Friends of friends: the friends whose lists were read. */
    function lists(l) {
        $('#fbfListsSub').text(l.known
            ? num(l.known) + ' friends known' + (l.mineReadAt ? ' (your list was read ' + l.mineReadAt + ')' : '') + '; ' + num(l.left) + ' list' + (l.left === 1 ? '' : 's') + ' still to read' + (l.hidden ? ', ' + num(l.hidden) + ' hidden' : '') + '.'
            : 'Your own friends list is read first, then the lists of your friends.');
        const state = { hidden: 'Hidden', reading: 'Reading now' };
        $('#fbfLists').html(l.rows.length ? l.rows.map((r) => '<tr>'
            + '<td><a class="text-dark" href="' + esc(r.url) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a>' + (r.made ? ' <span class="badge bg-success">Made here</span>' : '')
            + (r.about ? '<small class="d-block text-secondary">' + esc(r.about) + '</small>' : '') + '</td>'
            + '<td class="text-dark text-nowrap">' + esc(r.at || '') + '</td>'
            + '<td class="text-end text-dark">' + (r.state === 'open' ? num(r.people) : '<span class="text-secondary">' + esc(state[r.state] || '') + '</span>') + '</td>'
            + '<td class="text-end text-dark">' + num(r.found) + '</td>'
            + '<td class="text-end text-dark">' + num(r.sent) + '</td>'
            + '<td class="text-dark text-nowrap">' + (r.sent ? '<span class="fbf-mini" role="img" aria-label="' + esc(AX.pct(r.rate)) + ' accepted"><span style="width:' + Math.min(100, r.rate || 0) + '%"></span></span>' + num(r.accepted) + ' <small class="text-secondary">' + AX.pct(r.rate) + '</small>' : '<span class="text-secondary">-</span>') + '</td>'
            + '</tr>').join('') : '<tr><td colspan="6" class="text-secondary">No friends list read yet for this batch.</td></tr>');
    }

    /* Recommended: who gets a request next, best score first, each with the AI's reason. */
    function next(n, b) {
        const sig = JSON.stringify(n);
        if (sig === st.nextSig) { return; }
        st.nextSig = sig;
        $('#fbfNextMore').toggleClass('d-none', n.total <= n.rows.length).attr('href', U.people + '?batch=' + b.id + '&status=toSend').text('All ' + num(n.total));
        if (!n.rows.length) {
            $('#fbfNext').html('<li class="text-secondary small">Nobody in line right now. People who fit the rules and score high enough show here, with why, before their request goes out.</li>');
            return;
        }
        const fact = (v, words) => (v === null || v === undefined ? '' : '<span><b>' + v + '</b> ' + words + '</span>');
        $('#fbfNext').html(n.rows.map((p) => '<li class="fbf-rec" data-person="' + p.id + '">'
            + '<span class="fbf-score" style="--v:' + Number(p.score || 0) + '" title="AI score"><span>' + Number(p.score || 0) + '</span></span>'
            + '<div><a class="text-dark fw-semibold" href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(p.name) + ' <i class="bx bx-link-external small text-secondary" aria-hidden="true"></i></a>'
            + (p.pro ? ' <span class="badge bg-info text-white">Professional</span>' : '') + (p.now ? ' <span class="badge bg-success">Sending now</span>' : '')
            + (p.work ? '<small class="d-block text-secondary">' + esc(p.work) + '</small>' : '')
            + '<div class="fbf-rec-facts">' + fact(p.followers === null ? null : F.big(p.followers), 'followers') + fact(p.friends === null ? null : F.big(p.friends), 'friends')
            + fact(p.postsWeek === null ? null : Number(p.postsWeek), 'posts a week') + fact(p.mutual || null, 'mutual') + (p.friendOf ? '<span>Friend of <b>' + esc(p.friendOf) + '</b></span>' : '') + '</div>'
            + (p.topics.length ? '<div class="fbf-topics">' + p.topics.map((t) => '<span>' + esc(t) + '</span>').join('') + '</div>' : '')
            + (p.reason ? '<p>' + esc(p.reason) + '</p>' : '') + '</div>'
            + (p.now ? '' : '<button type="button" class="btn btn-sm btn-light" data-leave="' + p.id + '" aria-label="Leave out ' + esc(p.name) + '"><i class="bx bx-x me-1"></i>Leave out</button>')
            + '</li>').join(''));
    }

    function why(f, b) {
        if (!f.why.length) {
            $('#fbfWhy').html('<li class="text-secondary">Nobody left out yet.</li>');
            return;
        }
        const top = Math.max(1, f.why[0].n);
        $('#fbfWhy').html(f.why.map((r) => '<li><b>' + num(r.n) + '</b><a class="text-dark" href="' + esc(U.people + '?batch=' + b.id + '&why=' + r.code) + '">' + esc(r.label) + '</a>'
            + '<span class="fbf-frow-track" aria-hidden="true"><span class="fbf-frow-fill" style="width:' + (100 * r.n / top).toFixed(1) + '%;background:' + AX.palette.seq[500] + '"></span></span></li>').join(''));
    }

    function groups(list) {
        if (!list.length) {
            $('#fbfGroups').html('<tr><td colspan="6" class="text-secondary">No groups picked. Edit the batch to pick some.</td></tr>');
            return;
        }
        $('#fbfGroups').html(list.map((g) => '<tr>'
            + '<td><div class="d-flex align-items-center gap-2">' + F.logo(g.company) + '<div><a class="text-dark" href="' + esc(g.url) + '" target="_blank" rel="noopener">' + esc(g.name) + '</a>'
            + (g.joined ? '' : ' <span class="badge bg-warning text-dark">Not joined</span>') + '<small class="d-block text-secondary">' + esc(g.company.name) + '</small></div></div></td>'
            + '<td class="text-end text-dark">' + F.big(g.members) + '</td>'
            + '<td class="text-end text-dark">' + (g.reads ? num(g.reads) + '<small class="d-block text-secondary">' + esc(g.lastRead || '') + '</small>' : '<span class="text-secondary">Not yet</span>') + '</td>'
            + '<td class="text-end text-dark">' + num(g.found) + '</td>'
            + '<td class="text-end text-dark">' + num(g.sent) + '</td>'
            + '<td class="text-dark text-nowrap">' + (g.sent ? '<span class="fbf-mini" role="img" aria-label="' + esc(AX.pct(g.rate)) + ' accepted"><span style="width:' + Math.min(100, g.rate || 0) + '%"></span></span>' + num(g.accepted) + ' <small class="text-secondary">' + AX.pct(g.rate) + '</small>' : '<span class="text-secondary">-</span>') + '</td>'
            + '</tr>').join(''));
    }

    function top(list) {
        $('#fbfTop').html(list.length ? list.map((p, i) => '<li><span class="fbf-avatar" aria-hidden="true">' + (i + 1) + '</span><div class="flex-grow-1"><a class="text-dark" href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(p.name) + '</a>'
            + '<small class="d-block text-secondary">' + (p.followers !== null ? F.big(p.followers) + ' followers' : 'Followers not shown') + (p.score !== null ? ' · AI score ' + p.score : '') + '</small></div></li>').join('')
            : '<li><i class="bx bx-happy-alt text-secondary"></i><span class="text-secondary">No new friends from this batch yet. They show here as they accept.</span></li>');
    }

    // ==================== load ====================
    function load() {
        if (st.req) { st.req.abort(); }
        st.req = $.get(U.batchData, { id: ID }).done(function (res) {
            if (!res.success) { w.toastr.error(res.message); return; }
            const d = res.data;
            st.d = d;
            hero(d);
            tiles(d.batch.numbers);
            flow(d);
            funnel(d.flow);
            days(d);
            $('#fbfGroupsCard').toggleClass('d-none', !!d.lists);
            $('#fbfListsCard').toggleClass('d-none', !d.lists);
            if (d.lists) { lists(d.lists); } else { groups(d.groups); }
            next(d.next, d.batch);
            why(d.flow, d.batch);
            scores(d.scores);
            top(d.top);
            F.log($('#fbfLog'), d.log, 'Nothing yet for this batch.');
            F.status(d.status);
            $('#fbfUpdated').text('Updated ' + d.at);
        }).fail(function (xhr) {
            if (xhr.status === 404) { w.location.assign(U.index); return; }
            if (xhr.statusText !== 'abort') { F.fail(xhr, 'Could not load the batch.'); }
        }).always(function () { st.req = null; });
    }

    function act(action, $btn, ok) {
        F.busy($btn, true);
        return F.post(U.batchAction, { id: ID, action: action }).done(function (res) {
            if (res.success) { w.toastr.success(res.message); if (ok) { ok(res); } } else { w.toastr.error(res.message); }
            if (action !== 'delete') { load(); }
        }).fail(function (xhr) { F.fail(xhr, 'Could not change the batch.'); }).always(function () { F.busy($btn, false); });
    }

    $('#fbfHero').on('click', '[data-act]', function () {
        const a = this.dataset.act;
        const $b = $(this);
        const b = st.d && st.d.batch;
        if (!b) { return; }
        if (a === 'run') {
            F.busy($b, true, 'Starting');
            F.run(ID, b.name).then((res) => { F.busy($b, false); if (res) { load(); } });
        } else if (a === 'pause') {
            act('pause', $b);
        } else if (a === 'edit') {
            F.form.open(b);
        } else if (a === 'end') {
            F.confirm({ title: 'End ' + b.name + '?', icon: 'bx-flag', okText: 'End the batch',
                text: 'Nothing new is read or sent for it. Its friend requests already sent are still checked, and cancelled when no answer comes in time.',
                note: 'You can run it again later.' }).then((yes) => { if (yes) { act('end', $b); } });
        } else if (a === 'delete') {
            F.confirm({ title: 'Delete ' + b.name + '?', icon: 'bx-trash', okText: 'Delete', danger: true,
                text: 'The batch goes away from the list and its reports. The people it found are kept (People), and their requests are still followed.' })
                .then((yes) => { if (yes) { act('delete', $b, () => w.location.assign(U.index)); } });
        }
    });
    $('#fbfNext').on('click', '[data-leave]', function () {
        const $b = $(this);
        F.busy($b, true, 'Leaving out');
        F.post(U.peopleAction, { action: 'skip', ids: [parseInt(this.dataset.leave, 10)] }).done(function (res) {
            if (res.success) { w.toastr.success(res.message); } else { w.toastr.error(res.message); }
            load();
        }).fail(function (xhr) { F.fail(xhr, 'Could not leave them out.'); }).always(function () { F.busy($b, false); });
    });
    $('#fbfHero').on('click', '#fbfLookForMore', function () {
        const open = $('#fbfLookForText').toggleClass('is-open').hasClass('is-open');
        $(this).text(open ? 'Less' : 'More').attr('aria-expanded', open ? 'true' : 'false');
    });
    $(document).on('click', '.axc-table-toggle', function () {
        const id = $(this).data('card');
        const toTable = $('#table-' + id).hasClass('d-none');
        $('#table-' + id).toggleClass('d-none', !toTable);
        $('#chart-' + id).toggleClass('d-none', toTable);
        $(this).attr('aria-pressed', toTable ? 'true' : 'false').text(toTable ? 'Show as chart' : 'Show as table');
    });

    F.form.init(PAGE.form, U, { onSaved: function () { st.heroSig = null; load(); } });
    F.statusInit(load);

    load();
    setInterval(function () { if (!document.hidden) { load(); } }, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { load(); } });
})(window, jQuery);
