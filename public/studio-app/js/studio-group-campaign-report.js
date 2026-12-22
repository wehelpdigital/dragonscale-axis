/*
 * DS AXIS Studio: Group campaign > Results (2026-12-23). The user: "in the group campaign, it says
 * 2 interactions, results are not shown in a report graph manner, and details are not shown like it
 * says 2 comments but no way to see those comments (of course we need to see those as well) and so on".
 *
 * window.StudioGcReport, used by studio-group-campaign.js:
 *  tiles(d)        the result tiles: reactions, comments, reshares, views, link clicks; each opens
 *                  what is behind it
 *  card(d, agent)  the Results card: notes (the extension that reads the comments, shares whose
 *                  comments were not read yet, "Read again"), then chart cards: the interactions
 *                  read so far, by group, the shares into groups each day, by post, the kinds of
 *                  reactions, link clicks each day. Every chart can show its numbers as a table;
 *                  a group's or post's bar opens its details.
 *  draw(d) / drop()  draws / removes the charts (ApexCharts through public/axis-charts)
 *  open(what, filter)  the "Who" modal: each share that went into a group with its numbers, the
 *                  comments (who wrote what, when, a link to the comment) and the people who
 *                  reacted or shared, as the Sharer extension (1.11.0) read them; "Read again".
 * Reactions, comments and reshares keep one colour each, in that fixed order, everywhere.
 * Data: the campaign's `report` (StudioGroupCampaigns::report) and GET routes.details.
 * Classic script, loaded after apexcharts, axis-charts.js and studio-core.js, before studio-group-campaign.js.
 */
(function ($) {
    'use strict';

    const C = window.STUDIO_GROUP_CAMPAIGN;
    if (!C || !window.Studio) return;
    const A = window.AxisCharts;
    const esc = Studio.esc;
    const full = (v) => (v === null || v === undefined || v === '' ? '–' : Number(v).toLocaleString());
    const plural = (n, one, many) => full(n) + ' ' + (Number(n) === 1 ? one : (many || one + 's'));
    const cut = (s, max) => (String(s || '').length > max ? String(s).slice(0, max - 1) + '…' : String(s || ''));
    const KEYS = ['reactions', 'comments', 'reshares'];
    const NAMES = { reactions: 'Reactions', comments: 'Comments', reshares: 'Reshares' };
    const KIND = { like: 'Like', love: 'Love', care: 'Care', haha: 'Haha', wow: 'Wow', sad: 'Sad', angry: 'Angry' };
    const TITLES = { interactions: 'Interactions', reactions: 'Reactions', comments: 'Comments', reshares: 'Reshares', views: 'Views', clicks: 'Link clicks' };
    const ONE = A ? A.palette.seq[500] : '#2370cd';

    const charts = {};   // card => its chart
    const asTable = {};  // card => showing its table
    let current = null;  // the campaign whose Results are shown
    let last = null;     // the details asked last (for "Read again" and a reload)

    // ---------------- small helpers ----------------
    const newer = (a, b) => {
        const x = String(a || '0').split('.').map(Number);
        const y = String(b || '0').split('.').map(Number);
        for (let i = 0; i < 3; i++) {
            if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0);
        }
        return false;
    };
    const kindsText = (k) => (k ? Object.keys(KIND).filter((x) => k[x]).map((x) => KIND[x] + ' ' + full(k[x])).join(' · ') : '');
    const whole = (v) => (Math.abs(v - Math.round(v)) < 1e-9 ? full(Math.round(v)) : '');
    function wholeTicks(max) {
        max = Math.max(0, Math.ceil(Number(max) || 0));
        if (max === 0) return { max: 1, tickAmount: 1 };
        return max <= 5 ? { max: max, tickAmount: max } : {};
    }
    const ts = (date) => {
        const [y, m, d] = String(date).split('-').map(Number);
        return Date.UTC(y, m - 1, d);
    };
    const timeAxis = () => ({
        type: 'datetime',
        labels: { datetimeUTC: true, hideOverlappingLabels: true, datetimeFormatter: { year: 'yyyy', month: 'MMM d', day: 'MMM d', hour: 'MMM d' } },
        tooltip: { enabled: false },
    });
    const isDark = () => document.documentElement.getAttribute('data-bs-theme') === 'dark' || document.body.getAttribute('data-bs-theme') === 'dark';

    /** The chart's dark answer (axis-charts.js has none yet): inks, grid, tooltip and the gap between bars. */
    function themed(opts) {
        if (!isDark()) return opts;
        const ink2 = '#a6b0cf';
        const grid = '#32394e';
        const box = document.querySelector('#gcReport .card');
        const surface = box ? getComputedStyle(box).backgroundColor : '#2a3042';
        return A.merge(opts, {
            chart: { foreColor: ink2 },
            grid: { borderColor: grid },
            xaxis: { axisBorder: { color: grid }, labels: { style: { colors: ink2 } } },
            yaxis: { labels: { style: { colors: ink2 } } },
            legend: { labels: { colors: ink2 } },
            tooltip: { theme: 'dark' },
            stroke: opts.chart && opts.chart.type === 'bar' ? { colors: [surface] } : {},
            markers: { strokeColors: surface },
        });
    }

    function table(head, rows) {
        return '<table class="table table-sm axc-table mb-0"><thead><tr>'
            + head.map((h, i) => '<th scope="col"' + (i ? ' class="text-end"' : '') + '>' + esc(h) + '</th>').join('')
            + '</tr></thead><tbody>'
            + rows.map((r) => '<tr>' + r.map((c, i) => (i ? '<td class="text-end">' + esc(c) + '</td>' : '<th scope="row" class="fw-normal text-dark">' + esc(c) + '</th>')).join('') + '</tr>').join('')
            + '</tbody></table>';
    }

    // ---------------- the tiles ----------------
    function tile(what, icon, value, label, sub, can) {
        const inner = '<div class="card-body"><div class="ic"><i class="bx ' + icon + '"></i></div><div>'
            + '<b class="text-dark">' + esc(value) + '</b><small class="text-dark">' + esc(label) + '</small>'
            + (sub ? '<span class="sub text-secondary">' + esc(sub) + '</span>' : '') + '</div></div>';
        return can
            ? '<button type="button" class="card sa-kpi mb-0 gc-kpi-btn" data-who="' + what + '" title="See what is behind it">' + inner + '<span class="gc-kpi-more" aria-hidden="true"><i class="bx bx-chevron-right"></i></span></button>'
            : '<div class="card sa-kpi mb-0">' + inner + '</div>';
    }

    function tiles(d) {
        const r = d.report;
        if (!r) return '';
        const t = r.totals;
        const m = t.measured > 0;
        const comSub = !m ? 'Read after each share'
            : t.keptComments ? 'The words of ' + plural(t.keptComments, 'comment')
                : t.comments ? (t.notRead ? 'Words not read yet' : 'See them') : '';
        return tile('reactions', 'bx-like', m ? full(t.reactions) : '–', 'Reactions', m ? (kindsText(r.kinds) || (t.keptReactors ? plural(t.keptReactors, 'person', 'people') : '')) : 'Read after each share', m)
            + tile('comments', 'bx-comment-detail', m ? full(t.comments) : '–', 'Comments', comSub, m)
            + tile('reshares', 'bx-share', m ? full(t.reshares) : '–', 'Reshares', m && t.keptSharers ? plural(t.keptSharers, 'person', 'people') : '', m)
            + tile('views', 'bx-show', t.views === null ? '–' : full(t.views), 'Views', t.views === null ? 'When Facebook shows them' : '', t.views !== null)
            + tile('clicks', 'bx-pointer', full(t.clicks), 'Link clicks', '', t.published > 0);
    }

    // ---------------- the Results card ----------------
    function chartCard(key, title, sub, icon) {
        return '<div class="col-lg-6"><div class="gc-chart" data-card="' + key + '" data-empty-icon="' + icon + '">'
            + '<div class="axc-card-head"><div><h6 class="axc-card-title">' + esc(title) + '</h6><div class="axc-card-sub" data-sub>' + esc(sub) + '</div></div>'
            + '<button type="button" class="axc-table-toggle" data-table-toggle hidden aria-pressed="false"></button></div>'
            + '<div data-chart></div><div data-table class="table-responsive" hidden></div></div></div>';
    }

    function card(d, agent) {
        const r = d.report;
        if (!r) return '';
        const t = r.totals;
        const notes = [];
        if (agent && agent.version && newer(r.agent, agent.version)) {
            notes.push(['warning', 'bx-error', 'The numbers, the comments and who reacted are read by the Sharer extension ' + r.agent + ' (your Chrome has ' + agent.version + '). Download it again in Studio > Settings, unzip it over the old folder and press its reload arrow in chrome://extensions. Your key stays.']);
        }
        if (t.rereading) {
            notes.push(['info', 'bx-revision', plural(t.rereading, 'share is', 'shares are') + ' being read again. The Sharer extension before 1.11.1 could take another post\'s numbers and comments when a post had none yet (nobody had reacted or commented), so those numbers were put aside. Up to 12 are read a day, inside your sharing hours.']);
        }
        if (t.notRead) {
            notes.push(['info', 'bx-comment-error', plural(t.notRead, 'share') + ' counted comments before their words could be read. "Read again" reads them' + (t.canRead ? '' : ' once the shares can be read') + '.']);
        }
        if (t.asked) {
            notes.push(['info', 'bx-time-five', plural(t.asked, 'share is', 'shares are') + ' waiting to be read again: up to 12 a day, inside your sharing hours, a few minutes apart.']);
        }
        const many = (rows) => (rows || []).filter((x) => x.shared > 0).length;
        const top = (n, noun) => (n > 10 ? 'The top 10 of ' + plural(n, noun) + ' (the table lists all). ' : '') + 'Press a bar for its comments and people.';
        let h = '<div id="gcReport"><div class="card axc"><div class="card-body">'
            + '<div class="st-bar mb-2"><h5 class="card-title text-dark mb-0"><i class="bx bx-bar-chart-alt-2 me-1"></i>Results</h5>'
            + '<small class="text-secondary">As the Sharer extension read them: 1, 3 and 7 days after each share' + (t.detailsRead ? ', with the comments and who reacted' : '') + '</small>'
            + '<div class="push d-flex flex-wrap gap-2">'
            + (t.published ? '<button type="button" class="btn btn-sm btn-light" data-who="interactions"><i class="bx bx-list-ul me-1"></i>Every share\'s results</button>' : '')
            + (t.canRead ? '<button type="button" class="btn btn-sm btn-light" data-cact="read" title="Its numbers, comments and who reacted, read again at the extension\'s next turns"><i class="bx bx-refresh me-1"></i>Read again</button>' : '')
            + '</div></div>'
            + notes.map((n) => '<div class="alert alert-' + n[0] + ' text-dark py-2 small mb-2"><i class="bx ' + n[1] + ' me-1"></i>' + esc(n[2]) + '</div>').join('')
            + '<div class="row g-3">'
            + chartCard('over', 'Interactions read so far', 'Reactions, comments and reshares of all its shares, as of each day', 'bx-line-chart')
            + chartCard('groups', 'By group', top(many(r.groups), 'group'), 'bx-group')
            + chartCard('shared', 'Shares into groups each day', 'Shared that day, whatever the group\'s admins did after', 'bx-share-alt')
            + chartCard('posts', 'By Page post', top(many(r.posts), 'post'), 'bxl-facebook-square');
        if (Object.keys(r.kinds || {}).length) h += chartCard('kinds', 'Reactions by kind', 'As Facebook shows them by each post', 'bx-like');
        if (t.clicks) h += chartCard('clicks', 'Link clicks each day', 'People who opened the tracked link in a share', 'bx-pointer');
        h += '</div></div></div></div>';
        return h;
    }

    // ---------------- the charts ----------------
    const cardEl = (key) => document.querySelector('#gcReport [data-card="' + key + '"]');
    const specs = {};

    function kill(c) {
        if (!c) return;
        try { clearTimeout(c.w && c.w.globals && c.w.globals.resizeTimer); } catch (e) { /* ignore */ }
        try { c.destroy(); } catch (e) { /* already gone */ }
    }
    function drop() {
        Object.keys(charts).forEach((k) => { kill(charts[k]); delete charts[k]; });
    }

    /** spec: { empty: 'hint' } or { opts, table }. */
    function put(key, spec) {
        const el = cardEl(key);
        if (!el) return;
        specs[key] = spec;
        const chart = el.querySelector('[data-chart]');
        const tbl = el.querySelector('[data-table]');
        const toggle = el.querySelector('[data-table-toggle]');
        kill(charts[key]);
        delete charts[key];
        if (spec.empty) {
            chart.innerHTML = '<div class="axc-empty"><i class="bx ' + esc(el.dataset.emptyIcon || 'bx-bar-chart-alt-2') + '"></i><p>No results yet</p><small>' + esc(spec.empty) + '</small></div>';
            chart.hidden = false;
            tbl.hidden = true;
            toggle.hidden = true;
            return;
        }
        const on = !!asTable[key];
        toggle.hidden = false;
        toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
        toggle.innerHTML = on ? '<i class="bx bx-bar-chart-alt-2 me-1"></i>Show as chart' : '<i class="bx bx-table me-1"></i>Show as table';
        tbl.innerHTML = spec.table;
        tbl.hidden = !on;
        chart.hidden = on;
        if (on) {
            chart.innerHTML = '';
        } else {
            chart.innerHTML = '<div></div>';
            charts[key] = A.render(chart.firstChild, themed(spec.opts));
        }
    }

    function drawOver(r) {
        const D = r.days || [];
        if (!r.totals.measured || !D.length) {
            put('over', { empty: 'The Sharer extension reads each share 1, 3 and 7 days after it goes into a group.' });
            return;
        }
        const max = Math.max.apply(null, D.map((b) => Math.max(b.reactions, b.comments, b.reshares)).concat([0]));
        put('over', {
            opts: A.base('line', {
                chart: { type: 'line', height: 280 },
                colors: A.colorsFor(KEYS),
                series: KEYS.map((k) => ({ name: NAMES[k], data: D.map((b) => ({ x: ts(b.date), y: b[k] })) })),
                markers: { size: D.length <= 14 ? 4 : 0 },
                xaxis: timeAxis(),
                yaxis: Object.assign({ labels: { formatter: whole } }, wholeTicks(max)),
                tooltip: { shared: true, intersect: false, x: { formatter: (v, o) => (D[o.dataPointIndex] ? D[o.dataPointIndex].title : '') }, y: { formatter: (v) => full(v) } },
            }),
            table: table(['Day', 'Reactions', 'Comments', 'Reshares'], D.map((b) => [b.title, full(b.reactions), full(b.comments), full(b.reshares)])),
        });
    }

    function bars(key, D, field, name, empty) {
        const list = D.map((b) => b[field]);
        if (!list.some((v) => v > 0)) {
            put(key, { empty });
            return;
        }
        put(key, {
            opts: A.base('bar', {
                chart: { type: 'bar', height: 260 },
                colors: [ONE],
                series: [{ name, data: D.map((b) => ({ x: ts(b.date), y: b[field] })) }],
                stroke: { width: 0 },
                xaxis: timeAxis(),
                yaxis: Object.assign({ labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, list))),
                plotOptions: { bar: { columnWidth: D.length > 40 ? '82%' : '60%' } },
                legend: { show: false },
                tooltip: { shared: true, intersect: false, x: { formatter: (v, o) => (D[o.dataPointIndex] ? D[o.dataPointIndex].title : '') }, y: { formatter: (v) => full(v) } },
            }),
            table: table(['Day', name], D.filter((b) => b[field] > 0).map((b) => [b.title, full(b[field])])),
        });
    }

    /** Horizontal stacked bars of reactions, comments and reshares; a bar opens its details. */
    function drawBy(key, rows, filterKey, nameHead, empty) {
        const list = (rows || []).filter((x) => x.shared > 0);
        const top = list.filter((x) => x.reactions + x.comments + x.reshares > 0).slice(0, 10);
        if (!top.length) {
            put(key, { empty });
            return;
        }
        const totals = top.map((x) => x.reactions + x.comments + x.reshares);
        put(key, {
            opts: A.base('bar', {
                chart: {
                    type: 'bar', stacked: true, height: Math.max(150, 62 + top.length * 36),
                    events: {
                        dataPointSelection: (e, ctx, cfg) => {
                            const row = top[cfg.dataPointIndex];
                            if (row) open('interactions', { [filterKey]: row.id });
                        },
                    },
                },
                colors: A.colorsFor(KEYS),
                series: KEYS.map((k) => ({ name: NAMES[k], data: top.map((x) => x[k]) })),
                plotOptions: { bar: { horizontal: true, barHeight: '64%', borderRadiusWhenStacked: 'last' } },
                grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
                // min 0 here: base()'s yaxis.min does not reach the value axis of a horizontal bar
                xaxis: Object.assign({ min: 0, categories: top.map((x) => cut(x.name, 30)), labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, totals))),
                yaxis: { min: undefined, forceNiceScale: false, labels: { formatter: (v) => v, maxWidth: 190 } },
                tooltip: { shared: false, intersect: true, x: { formatter: (v, o) => (top[o.dataPointIndex] ? top[o.dataPointIndex].name : v) }, y: { formatter: (v) => full(v) } },
                states: { hover: { filter: { type: 'darken', value: 0.85 } } },
            }),
            table: table([nameHead, 'Shared', 'In the group', 'Reactions', 'Comments', 'Reshares', 'Views', 'Clicks'],
                list.map((x) => [x.name, full(x.shared), full(x.published), full(x.reactions), full(x.comments), full(x.reshares), full(x.views), full(x.clicks)])),
        });
    }

    function drawKinds(r) {
        const keys = Object.keys(KIND).filter((k) => (r.kinds || {})[k]);
        if (!keys.length || !cardEl('kinds')) return;
        const vals = keys.map((k) => r.kinds[k]);
        put('kinds', {
            opts: A.base('bar', {
                chart: { type: 'bar', height: Math.max(150, 62 + keys.length * 34) },
                colors: [ONE],
                series: [{ name: 'Reactions', data: vals }],
                stroke: { width: 0 },
                plotOptions: { bar: { horizontal: true, barHeight: '60%' } },
                grid: { xaxis: { lines: { show: true } }, yaxis: { lines: { show: false } } },
                xaxis: Object.assign({ min: 0, categories: keys.map((k) => KIND[k]), labels: { formatter: whole } }, wholeTicks(Math.max.apply(null, vals))),
                yaxis: { min: undefined, forceNiceScale: false, labels: { formatter: (v) => v, maxWidth: 120 } },
                legend: { show: false },
                tooltip: { y: { formatter: (v) => full(v) } },
            }),
            table: table(['Kind', 'Reactions'], keys.map((k, i) => [KIND[k], full(vals[i])])),
        });
    }

    function draw(d) {
        drop();
        current = d;
        const r = d.report;
        if (!r || !A || !document.getElementById('gcReport')) return;
        drawOver(r);
        drawBy('groups', r.groups, 'groupId', 'Group', 'No reactions, comments or reshares read in any group yet.');
        bars('shared', r.days || [], 'shared', 'Shares', 'Nothing has been shared into a group yet.');
        drawBy('posts', r.posts, 'targetId', 'Page post', 'No reactions, comments or reshares read on any post yet.');
        drawKinds(r);
        if (cardEl('clicks')) bars('clicks', r.days || [], 'clicks', 'Clicks', 'No clicks yet.');
    }

    $(document).on('click', '#gcReport [data-table-toggle]', function () {
        const key = $(this).closest('[data-card]').data('card');
        asTable[key] = !asTable[key];
        if (specs[key]) put(key, specs[key]);
    });

    // ---------------- the Who modal ----------------
    const modalEl = () => document.getElementById('gcWho');
    const modal = () => bootstrap.Modal.getOrCreateInstance(modalEl());

    function person(p) {
        const name = p.profileUrl
            ? '<a class="text-dark fw-semibold" href="' + esc(p.profileUrl) + '" target="_blank" rel="noopener">' + esc(p.name) + '</a>'
            : '<b class="text-dark">' + esc(p.name) + '</b>';
        return '<span class="gc-person">' + name + (p.reactionLabel ? ' <span class="badge bg-light text-dark">' + esc(p.reactionLabel) + '</span>' : '') + '</span>';
    }

    function comment(c) {
        const initial = esc(String(c.name || '?').trim().charAt(0).toUpperCase() || '?');
        const meta = [c.whenText, c.isReply ? 'a reply' : '', c.likes ? plural(c.likes, 'reaction') : ''].filter(Boolean).join(' · ');
        return '<div class="gc-comment' + (c.isReply ? ' is-reply' : '') + '"><div class="gc-av" aria-hidden="true">' + initial + '</div><div class="min-w-0 flex-grow-1">'
            + '<div>' + (c.profileUrl ? '<a class="text-dark fw-semibold" href="' + esc(c.profileUrl) + '" target="_blank" rel="noopener">' + esc(c.name) + '</a>' : '<b class="text-dark">' + esc(c.name) + '</b>')
            + (meta ? ' <small class="text-secondary">' + esc(meta) + '</small>' : '') + '</div>'
            + (c.text ? '<div class="text-dark gc-comment-text">' + esc(c.text) + '</div>' : '')
            + (c.hasMedia ? '<div class="small text-secondary"><i class="bx bx-image me-1"></i>' + (c.text ? 'With a photo, sticker or GIF' : 'A photo, sticker or GIF') + '</div>' : '')
            + (c.url ? '<a class="small" href="' + esc(c.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Open the comment</a>' : '')
            + '</div></div>';
    }

    function numbersLine(s) {
        if (!s.measured) return '<div class="small text-secondary">No numbers read yet' + (s.rereading ? ' (being read again: the old numbers could be another post\'s)' : s.readAsked ? ' (waiting to be read)' : '') + '.</div>';
        const k = kindsText(s.kinds);
        return '<div class="gc-who-nums small text-dark">'
            + '<span><i class="bx bx-like"></i> ' + plural(s.reactions || 0, 'reaction') + (k ? ' <span class="text-secondary">(' + esc(k) + ')</span>' : '') + '</span>'
            + '<span><i class="bx bx-comment-detail"></i> ' + plural(s.comments || 0, 'comment') + '</span>'
            + '<span><i class="bx bx-share"></i> ' + plural(s.reshares || 0, 'reshare') + '</span>'
            + (s.views !== null && s.views !== undefined ? '<span><i class="bx bx-show"></i> ' + plural(s.views, 'view') + '</span>' : '')
            + '<span><i class="bx bx-pointer"></i> ' + plural(s.clicks || 0, 'link click') + '</span>'
            + (s.readAt ? '<span class="text-secondary">read ' + esc(s.readAt) + '</span>' : '')
            + '</div>';
    }

    /** What a share shows in the modal for `what`; '' when it has nothing of it. */
    function shareBlock(s, what) {
        const wantComments = what === 'comments' || what === 'interactions';
        const wantReactors = what === 'reactions' || what === 'interactions';
        const wantSharers = what === 'reshares' || what === 'interactions';
        const has = {
            comments: (s.comments || 0) > 0 || s.commentList.length,
            reactions: (s.reactions || 0) > 0 || s.reactors.length,
            reshares: (s.reshares || 0) > 0 || s.sharers.length,
            views: (s.views || 0) > 0,
            clicks: s.clicks > 0,
            interactions: true,
        }[what];
        if (!has) return '';
        let body = '';
        const missing = (counted, kept, one, many) => {
            if (!counted || kept >= counted) return '';
            const why = s.removed ? 'Facebook no longer shows this post.'
                : !s.detailsRead ? 'They were counted before the extension could read them.'
                    : 'Facebook may hide some (its "Most relevant" order), or they came after the last read.';
            return '<div class="small text-secondary mt-1"><i class="bx bx-info-circle me-1"></i>' + esc('Not read yet: ' + plural(counted - kept, one, many) + '. ' + why)
                + (s.canRead && !s.readAsked ? ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-who-read="' + s.id + '">Read again</button>' : '')
                + (s.readAsked ? ' <span class="badge bg-info text-white">Waiting to be read</span>' : '') + '</div>';
        };
        if (wantComments && (s.commentList.length || s.comments)) {
            body += '<div class="gc-who-sec"><div class="gc-who-h text-dark"><i class="bx bx-comment-detail me-1"></i>Comments</div>'
                + (s.commentList.length ? s.commentList.map(comment).join('') : '')
                + missing(s.comments || 0, s.commentList.length, 'comment') + '</div>';
        }
        if (wantReactors && (s.reactors.length || s.reactions)) {
            body += '<div class="gc-who-sec"><div class="gc-who-h text-dark"><i class="bx bx-like me-1"></i>Who reacted</div>'
                + (s.reactors.length ? '<div class="gc-people">' + s.reactors.map(person).join('') + '</div>' : '')
                + missing(s.reactions || 0, s.reactors.length, 'name') + '</div>';
        }
        if (wantSharers && (s.sharers.length || s.reshares)) {
            body += '<div class="gc-who-sec"><div class="gc-who-h text-dark"><i class="bx bx-share me-1"></i>Who shared it</div>'
                + (s.sharers.length ? '<div class="gc-people">' + s.sharers.map(person).join('') + '</div>' : '')
                + missing(s.reshares || 0, s.sharers.length, 'name') + '</div>';
        }
        return '<div class="gc-who-share" data-who-share="' + s.id + '">'
            + '<div class="d-flex flex-wrap align-items-start gap-2"><div class="min-w-0 flex-grow-1">'
            + '<b class="text-dark">' + esc(s.groupName) + '</b> <small class="text-secondary">' + (s.sharedAt ? 'shared ' + esc(s.sharedAt) : '') + '</small>'
            + '<div class="small text-secondary gc-who-post">' + esc(s.excerpt || 'Page post') + '</div></div>'
            + '<div class="d-flex flex-wrap gap-1">'
            + (s.permalink ? '<a class="btn btn-sm btn-light" href="' + esc(s.permalink) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>In the group</a>' : '')
            + (s.canRead && !s.readAsked ? '<button type="button" class="btn btn-sm btn-light" data-who-read="' + s.id + '"><i class="bx bx-refresh me-1"></i>Read again</button>' : '')
            + '</div></div>'
            + numbersLine(s)
            + (s.removed ? '<div class="small text-danger mt-1"><i class="bx bx-error-circle me-1"></i>Facebook no longer shows this post in the group.</div>' : '')
            + body + '</div>';
    }

    function renderWho(data) {
        const what = data.what;
        const blocks = (data.shares || []).map((s) => shareBlock(s, what)).filter(Boolean);
        const all = data.shares || [];
        const sum = (k) => all.reduce((t, s) => t + (Number(s[k]) || 0), 0);
        const kept = { comments: all.reduce((t, s) => t + s.commentList.length, 0), reactions: all.reduce((t, s) => t + s.reactors.length, 0), reshares: all.reduce((t, s) => t + s.sharers.length, 0) };
        const summary = {
            interactions: plural(sum('reactions'), 'reaction') + ' · ' + plural(sum('comments'), 'comment') + ' · ' + plural(sum('reshares'), 'reshare') + ' in ' + plural(all.length, 'share'),
            reactions: plural(sum('reactions'), 'reaction') + (kept.reactions ? ' · ' + plural(kept.reactions, 'name') + ' read' : ''),
            comments: plural(sum('comments'), 'comment') + (kept.comments ? ' · ' + plural(kept.comments, 'comment') + ' read' : ''),
            reshares: plural(sum('reshares'), 'reshare') + (kept.reshares ? ' · ' + plural(kept.reshares, 'name') + ' read' : ''),
            views: plural(sum('views'), 'view'),
            clicks: plural(sum('clicks'), 'link click'),
        }[what];
        $('#gcWhoTitle').text(TITLES[what] || 'Results');
        $('#gcWhoScope').text(data.scope + ' · ' + summary);
        let body;
        if (!blocks.length) {
            const hint = !all.length
                ? (data.waiting ? 'Its shares wait for the group admins; their numbers are read once they are in the group.' : 'Nothing is in a group yet.')
                : { comments: 'No comments read yet. The extension reads them with the numbers, 1, 3 and 7 days after each share.',
                    reactions: 'No reactions read yet.', reshares: 'No one has shared it on yet.', views: 'Facebook shows no views for these posts.',
                    clicks: 'No one opened a tracked link in these shares yet (Studio > Settings > Links).', interactions: 'No numbers read yet.' }[what];
            body = '<div class="text-center py-4"><i class="bx bx-message-square-dots text-secondary" style="font-size: 2.5rem;"></i><p class="text-dark mt-2 mb-1">Nothing to show yet.</p><small class="text-secondary">' + esc(hint) + '</small></div>';
        } else {
            body = blocks.join('');
        }
        $('#gcWhoBody').html(body);
        const canRead = all.filter((s) => s.canRead && !s.readAsked).length;
        $('#gcWhoRead').toggle(canRead > 0).data('count', canRead);
    }

    async function open(what, filter) {
        if (!current || !modalEl()) return;
        last = { what, filter: filter || {} };
        $('#gcWhoTitle').text(TITLES[what] || 'Results');
        $('#gcWhoScope').text('');
        $('#gcWhoBody').html('<div class="text-center py-4 text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</div>');
        $('#gcWhoRead').hide();
        modal().show();
        try {
            const res = await Studio.get(C.routes.details, Object.assign({ id: current.id, what }, filter || {}));
            renderWho(res.data);
        } catch (e) {
            $('#gcWhoBody').html('<div class="alert alert-danger text-dark small mb-0">' + esc(e.message) + '</div>');
        }
    }

    // a tile, a group's or post's number, a share's numbers
    $(document).on('click', '#gcDetail [data-who]', function () {
        const f = {};
        const $t = $(this);
        if ($t.data('group')) f.groupId = Number($t.data('group'));
        if ($t.data('target')) f.targetId = Number($t.data('target'));
        if ($t.data('shareWho')) f.shareId = Number($t.data('shareWho'));
        open(String($t.data('who')), f);
    });

    // "Read again": one share, or every share in the modal
    async function readAgain(ids) {
        if (!current) return;
        try {
            let msg = '';
            if (ids.length === 1) {
                msg = (await Studio.api('POST', C.routes.share, { id: ids[0], action: 'read' })).message;
            } else if (last && !Object.keys(last.filter).length) {
                msg = (await Studio.api('POST', C.routes.action, { id: current.id, action: 'read' })).message;
            } else {
                let n = 0;
                for (const id of ids) {
                    try { await Studio.api('POST', C.routes.share, { id, action: 'read' }); n++; } catch (e) { /* one that cannot be read */ }
                }
                msg = plural(n, 'share is', 'shares are') + ' read again: the numbers, the comments and who reacted (up to 12 a day, inside your sharing hours).';
            }
            toastr.success(msg);
            if (last) open(last.what, last.filter);
            $(document).trigger('gc:reload');
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    }
    $(document).on('click', '#gcWho [data-who-read]', function () {
        $(this).prop('disabled', true);
        readAgain([Number($(this).data('whoRead'))]);
    });
    $(document).on('click', '#gcWhoRead', function () {
        const ids = $('#gcWho [data-who-read]').map(function () { return Number($(this).data('whoRead')); }).get().filter((v, i, a) => a.indexOf(v) === i);
        if (!ids.length) return;
        $(this).prop('disabled', true);
        readAgain(ids).finally(() => $(this).prop('disabled', false));
    });

    window.StudioGcReport = { tiles, card, draw, drop, open, isOpen: () => !!(modalEl() && modalEl().classList.contains('show')) };
})(jQuery);
