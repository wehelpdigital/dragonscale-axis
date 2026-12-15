/*
 * DS AXIS Studio: Flows (2026-12-04).
 *
 * One moving picture per company of where its posts go and what comes back:
 *
 *   Scheduled → Facebook Page → My profile → Groups → Clicks → Analysis
 *             ↘ Instagram, YouTube, TikTok, LinkedIn, Pinterest, Reddit… ↗
 *
 * (2026-12-09: every platform the company posts to that is connected or has
 * posts in the period, each as its own box; the Page, profile and groups only
 * for a company that posts to its Facebook Page.)
 *
 * Each box is a button: its items open in the panel below (with links out to
 * the Facebook post / group post and into DS AXIS), Clicks and Analysis with
 * small charts. Arrows are an SVG drawn from the boxes' positions: thicker
 * with more items, moving dashes and dots where something is on its way.
 * Data: window.STUDIO_FLOWS.routes.data (?brand=&days=), every 30 seconds.
 *
 * Classic script, loaded after studio-core.js (Studio.get, Studio.esc).
 */
$(function () {
    'use strict';

    const C = window.STUDIO_FLOWS;
    const page = document.getElementById('studio');
    if (!C || !document.getElementById('flCols')) {
        return;
    }
    Studio.routes = C.routes;
    const esc = Studio.esc;
    const P = C.platforms || {};
    const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const S = { brand: C.brandId, days: C.days, data: null, sel: null, picked: false, gtab: 'shares', metric: 'reactions', seq: 0, sig: '', edges: [], charts: [], loadedAt: 0, openLink: null };

    // ---------------- small helpers ----------------
    const num = (v) => (v === null || v === undefined ? '–' : Number(v).toLocaleString());
    const short = (v) => {
        if (v === null || v === undefined) return '–';
        v = Number(v);
        return v >= 1e6 ? (v / 1e6).toFixed(1).replace(/\.0$/, '') + 'M' : v >= 1e4 ? Math.round(v / 1e3) + 'K' : v >= 1e3 ? (v / 1e3).toFixed(1).replace(/\.0$/, '') + 'K' : String(v);
    };
    const plural = (k, one, many) => short(k) + ' ' + (Number(k) === 1 ? one : (many || one + 's'));
    const badge = (cls, label) => '<span class="badge ' + esc(cls) + '">' + esc(label) + '</span>';
    const ext = (url, label, icon) => (url ? '<a class="btn btn-sm btn-light" href="' + esc(url) + '" target="_blank" rel="noopener"><i class="bx ' + esc(icon || 'bx-link-external') + '"></i> ' + esc(label) + '</a>' : '');
    const inApp = (url, label, icon, cls) => (url ? '<a class="btn btn-sm ' + (cls || 'btn-light') + '" href="' + esc(url) + '"><i class="bx ' + esc(icon) + ' me-1"></i>' + esc(label) + '</a>' : '');
    const thumb = (r) => (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (r.kind === 'video' ? 'bx-video' : r.kind ? 'bx-image' : 'bx-news') + '"></i>');
    const empty = (icon, title, text, action) => '<div class="st-empty"><i class="bx ' + esc(icon) + '"></i><p class="text-dark mb-1">' + esc(title) + '</p>'
        + (text ? '<small class="text-secondary d-block">' + esc(text) + '</small>' : '') + (action ? '<div class="mt-2 d-flex flex-wrap gap-2 justify-content-center">' + action + '</div>' : '') + '</div>';
    const nums = (m, clicks) => {
        const out = [];
        if (m) {
            if (m.reactions !== null && m.reactions !== undefined) out.push('<span title="Reactions"><i class="bx bx-heart"></i>' + short(m.reactions) + '</span>');
            if (m.comments !== null && m.comments !== undefined) out.push('<span title="Comments"><i class="bx bx-comment"></i>' + short(m.comments) + '</span>');
            if (m.shares !== null && m.shares !== undefined) out.push('<span title="Shares"><i class="bx bx-share"></i>' + short(m.shares) + '</span>');
            if (m.views !== null && m.views !== undefined) out.push('<span title="Views"><i class="bx bx-show"></i>' + short(m.views) + '</span>');
        }
        if (clicks) out.push('<span title="Clicks on its tracked link"><i class="bx bx-pointer"></i>' + short(clicks) + '</span>');
        return out.length ? '<div class="fl-nums">' + out.join('') + '</div>' : '';
    };
    const cut = (s, max) => (String(s || '').length > max ? String(s).slice(0, max - 1) + '…' : String(s || ''));

    // ---------------- colours ----------------
    function hexRgb(h) {
        const m = /^#?([0-9a-f]{6})$/i.exec(String(h || '').trim());
        if (!m) return [85, 110, 230];
        const v = parseInt(m[1], 16);
        return [(v >> 16) & 255, (v >> 8) & 255, v & 255];
    }
    function cssRgb(s) {
        const m = String(s || '').match(/\d+(\.\d+)?/g);
        return m && m.length >= 3 ? m.slice(0, 3).map(Number) : [255, 255, 255];
    }
    const toHex = (rgb) => '#' + rgb.map((c) => Math.round(Math.max(0, Math.min(255, c))).toString(16).padStart(2, '0')).join('');
    const mix = (a, b, f) => toHex(a.map((c, i) => c + (b[i] - c) * f));
    function palette() {
        const line = getComputedStyle(page).getPropertyValue('--fl-line').trim() || '#556ee6';
        const card = document.getElementById('flCard');
        const surface = cssRgb(card ? getComputedStyle(card).backgroundColor : 'rgb(255,255,255)');
        const rgb = hexRgb(line);
        return { line: toHex(rgb), surface: toHex(surface), tint: (f) => mix(rgb, surface, f) };
    }

    // ---------------- loading ----------------
    async function load(quiet) {
        if (!S.brand) return;
        const seq = ++S.seq;
        $('#flCard').toggleClass('is-loading', !quiet);
        try {
            const res = await Studio.get(C.routes.data, { brand: S.brand, days: S.days });
            if (seq !== S.seq) return;
            S.data = res.data;
            S.loadedAt = Date.now();
            render(quiet);
            $('#flUpdated').text('Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
        } catch (e) {
            if (seq === S.seq && !quiet) toastr.error(e.message, 'Error!');
        } finally {
            if (seq === S.seq) $('#flCard').removeClass('is-loading');
        }
    }

    function remember() {
        try {
            history.replaceState(null, '', C.routes.flows + '?brand=' + encodeURIComponent(S.brand) + '&days=' + S.days + (S.picked && S.sel ? '#' + S.sel : ''));
        } catch (e) { /* not important */ }
    }

    // ---------------- the picture ----------------
    function render(refresh) {
        const d = S.data;
        if (!d || !d.brand) {
            $('#flCols').html(empty('bx-buildings', 'No companies yet.', 'Add a company in Studio > Settings first.'));
            return;
        }
        const b = d.brand;
        ['color', 'ink', 'deep', 'bright', 'accent'].forEach((k) => page.style.setProperty('--fl-' + (k === 'color' ? 'c' : k), b[k]));
        (d.tabs || []).forEach((t) => {
            const $b = $('#flTabs .fl-tab[data-brand="' + t.id + '"] .fl-tab-badge');
            $b.prop('hidden', !t.review).text(t.review || '').attr('title', t.review ? t.review + ' waiting for your OK' : '');
        });
        head(d);
        banner(d);
        if (!S.picked || !hasNode(d, S.sel)) S.sel = pickDefault(d);
        nodes(d);
        requestAnimationFrame(drawLines);
        detail(refresh);
    }

    function head(d) {
        const b = d.brand;
        const logo = b.icon
            ? '<div class="st-logo has-img" title="' + esc(b.name) + '"><img src="' + esc(b.icon) + '" alt="' + esc(b.name) + ' logo"></div>'
            : '<div class="st-logo" style="background:' + esc(b.color) + ';color:' + esc(b.ink) + '">' + esc(b.initials) + '</div>';
        const site = b.website ? ' · <a href="' + esc(b.website) + '" target="_blank" rel="noopener">' + esc(String(b.website).replace(/^https?:\/\//, '').replace(/\/$/, '')) + '</a>' : '';
        const bits = [plural(d.scheduled.n, 'scheduled', 'scheduled')];
        if (d.fbChain) bits.push(short(d.page.live) + ' on the Page', short(d.profile.shared) + ' on my profile', short(d.groups.published) + ' in groups');
        (d.platforms || []).forEach((x) => bits.push(short(x.live) + ' on ' + x.label));
        bits.push(plural(d.clicks.n, 'click'));
        $('#flHead').html('<span class="st-brand">' + logo + '</span><div class="fl-head-tx"><b class="text-dark">' + esc(b.name) + '</b>'
            + '<small class="text-secondary d-block">' + esc(bits.join(' · ')) + ' — since ' + esc(d.since) + site + '</small></div>');
        $('#flHead img').on('error', function () {
            const box = this.parentNode;
            box.className = 'st-logo';
            box.style.background = b.color;
            box.style.color = b.ink;
            box.textContent = b.initials;
        });
    }

    function banner(d) {
        const pr = d.profile.review;
        const gr = d.groups.review;
        if (!pr && !gr) {
            $('#flBanner').addClass('d-none').empty();
            return;
        }
        const parts = [];
        if (pr) parts.push(plural(pr, 'share') + ' to your Facebook profile');
        if (gr) parts.push(plural(gr, 'share') + ' into groups');
        $('#flBanner').removeClass('d-none').html('<i class="bx bx-check-shield fs-5"></i><span class="flex-fill text-dark">' + esc(parts.join(' and ')) + ' ' + (pr + gr === 1 ? 'waits' : 'wait') + ' for your OK.</span>'
            + (pr ? '<button type="button" class="btn btn-sm btn-dark" data-node="profile">Profile shares</button>' : '')
            + (gr ? '<button type="button" class="btn btn-sm btn-dark" data-node="groups">Group shares</button>' : ''));
    }

    function pickDefault(d) {
        if (d.fbChain && d.groups.review) return 'groups';
        if (d.fbChain && d.profile.review) return 'profile';
        if (d.fbChain && d.groups.groups.total) return 'groups';
        if (d.scheduled.n) return 'scheduled';
        if (d.fbChain) return 'page';
        return (d.platforms || []).length ? 'pl-' + d.platforms[0].key : 'scheduled';
    }

    /** Is this box on the picture now (a platform may have gone from the company)? */
    function hasNode(d, id) {
        if (['page', 'profile', 'groups'].includes(id)) return !!d.fbChain;
        if (id.indexOf('pl-') === 0) return (d.platforms || []).some((x) => 'pl-' + x.key === id);
        return ['scheduled', 'clicks', 'analysis'].includes(id);
    }

    function node(id, o) {
        const on = S.sel === id;
        const at = o.at || {};
        const place = ['c3', 'r3', 'c6', 'r6'].filter((k) => at[k]).map((k) => '--' + k + ':' + at[k]).join(';');
        return '<button type="button" class="fl-node' + (on ? ' is-sel' : '') + (o.quiet ? ' is-quiet' : '') + (o.busy ? ' is-busy' : '') + (o.color ? ' is-platform' : '') + '" data-node="' + id + '" aria-pressed="' + on + '" aria-controls="flDetail"'
            + (place ? ' style="' + esc(place) + '"' : '') + '>'
            + (o.badge ? '<span class="badge-dot" title="' + esc(o.badgeTitle || '') + '">' + esc(String(o.badge)) + '</span>' : '')
            + '<span class="top"><span class="ic"' + (o.color ? ' style="background:' + esc(o.color) + ';color:#fff"' : '') + '><i class="bx ' + esc(o.icon) + '"></i></span><span class="n" title="' + esc(o.nTitle || '') + '">' + esc(short(o.n)) + '</span></span>'
            + '<span class="t">' + esc(o.title) + '</span>'
            + '<span class="s">' + esc(o.sub || '') + '</span>'
            + (o.chips ? '<span class="fl-chips">' + o.chips + '</span>' : '')
            + '</button>';
    }
    const chip = (k, cls, label, icon) => (k ? '<span class="' + cls + '" title="' + esc(short(k) + ' ' + label) + '">' + (icon ? '<i class="bx ' + icon + '"></i>' : '') + esc(short(k) + ' ' + label) + '</span>' : '');

    function nodes(d) {
        const s = d.scheduled;
        const pg = d.page;
        const pr = d.profile;
        const g = d.groups;
        const ck = d.clicks;
        const a = d.analysis;
        const setup = pr.setup;
        const html = [];
        const fb = !!d.fbChain;
        const pls = d.platforms || [];
        // where each box sits: one column on a phone (in this order); on a tablet Scheduled, then the
        // platforms stacked, then the rest stacked; on a wide screen the rest in one row after the Page
        const channels = (fb ? 1 : 0) + pls.length;
        const after = fb ? ['profile', 'groups', 'clicks', 'analysis'] : ['clicks', 'analysis'];
        const span = Math.max(1, channels);
        const at = {
            scheduled: { c3: 1, r3: '1 / span ' + Math.max(span, after.length), c6: 1, r6: '1 / span ' + span },
        };
        let row = 1;
        if (fb) at.page = { c3: 2, r3: row, c6: 2, r6: row++ };
        pls.forEach((x) => { at['pl-' + x.key] = { c3: 2, r3: row, c6: 2, r6: row++ }; });
        after.forEach((id, i) => { at[id] = { c3: 3, r3: i + 1, c6: 3 + i, r6: 1 }; });
        page.style.setProperty('--fl-cols6', String(2 + after.length));
        $('#flCols').toggleClass('is-fan', channels > 1 || !fb);

        html.push(node('scheduled', {
            at: at.scheduled,
            icon: 'bx-calendar', title: 'Scheduled', n: s.n, nTitle: 'posts scheduled or going out',
            sub: s.next ? 'next: ' + s.next : s.drafts ? 'only drafts waiting' : 'nothing waiting',
            chips: chip(s.scheduled, 'wait', 'waiting') + chip(s.going, 'go', 'going out') + chip(s.drafts, '', s.drafts === 1 ? 'draft' : 'drafts') + chip(s.failed, 'bad', 'failed'),
            busy: s.going > 0, quiet: !s.n && !s.drafts && !s.failed,
        }));
        if (fb) html.push(node('page', {
            at: at.page,
            icon: 'bxl-facebook-circle', title: 'Facebook Page', n: pg.live, nTitle: 'posts on the Page in this period',
            sub: !pg.connected ? 'not connected' : pg.live ? short(pg.reactions) + ' reactions · ' + short(pg.comments) + ' comments' : 'nothing posted in this period',
            chips: chip(pg.waiting, 'wait', 'waiting') + chip(pg.going, 'go', 'going out') + chip(pg.live, 'ok', 'live') + chip(pg.failed, 'bad', 'failed'),
            busy: pg.going > 0, quiet: !pg.connected || !(pg.live + pg.waiting + pg.going + pg.failed),
        }));
        pls.forEach((x) => html.push(node('pl-' + x.key, {
            at: at['pl-' + x.key], icon: x.icon, color: x.color, title: x.label, n: x.live, nTitle: 'posts on ' + x.label + ' in this period',
            sub: !x.connected ? 'not connected' : !x.accountOk ? 'needs reconnecting'
                : x.live && (x.reactions || x.comments || x.views) ? [x.views ? short(x.views) + ' views' : '', short(x.reactions) + ' likes', short(x.comments) + ' comments'].filter(Boolean).join(' · ')
                    : x.accounts.join(', ') || 'nothing posted in this period',
            chips: chip(x.waiting, 'wait', 'waiting') + chip(x.going, 'go', 'going out') + chip(x.live, 'ok', 'live') + chip(x.failed, 'bad', 'failed'),
            busy: x.going > 0, quiet: !x.connected || !(x.live + x.waiting + x.going + x.failed),
        })));
        if (fb) html.push(node('profile', {
            at: at.profile,
            icon: 'bx-user-circle', title: 'My profile', n: pr.shared, nTitle: 'shared to your Facebook profile in this period',
            sub: !setup.installed ? 'not installed yet' : !setup.paired ? 'not set up yet' : !setup.on ? 'sharing is off' : !setup.brand ? 'this company is not shared' : setup.online ? 'extension running' : 'extension not seen lately',
            chips: chip(pr.review, 'wait', 'to OK') + chip(pr.waiting, 'go', 'waiting') + chip(pr.shared, 'ok', 'shared') + chip(pr.problem, 'bad', 'to check'),
            badge: pr.review, badgeTitle: 'waiting for your OK', busy: pr.sharing > 0, quiet: !setup.paired && !pr.total,
        }));
        if (fb) html.push(node('groups', {
            at: at.groups,
            icon: 'bx-group', title: 'Groups', n: g.published, nTitle: 'shares that are in their group',
            sub: g.groups.total ? plural(g.groups.total, 'group') + ', ' + short(g.groups.joined) + ' joined' : 'no groups yet',
            chips: chip(g.planned, '', 'planned') + chip(g.sharing, 'go', 'sharing now') + chip(g.pending, 'wait', 'waiting for admins') + chip(g.published, 'ok', 'in groups') + chip(g.declined, 'bad', 'declined') + chip(g.failed, 'bad', 'failed'),
            badge: g.review, badgeTitle: 'waiting for your OK', busy: g.sharing > 0, quiet: !g.groups.total && !g.total,
        }));
        const topCh = (ck.byChannel || []).filter((c) => c.clicks > 0).slice(0, 2);
        html.push(node('clicks', {
            at: at.clicks,
            icon: 'bx-pointer', title: 'Clicks', n: ck.n, nTitle: 'clicks on tracked links (bots not counted)',
            sub: ck.links ? short(ck.unique) + ' unique · ' + plural(ck.links, 'link') : 'no tracked links yet',
            chips: topCh.map((c) => chip(c.clicks, c.key === 'group' ? 'ok' : '', c.label)).join(''),
            busy: ck.recent > 0, quiet: !ck.links,
        }));
        const best = (a.bestGroups || [])[0];
        html.push(node('analysis', {
            at: at.analysis,
            icon: 'bx-line-chart', title: 'Analysis', n: a.n, nTitle: 'reactions and comments collected in this period',
            sub: best ? 'best group: ' + best.name : a.day3.shares ? 'after 3 days: ' + a.day3.avgReactions + ' reactions a share' : a.n ? 'reactions & comments' : 'numbers come 1, 3 and 7 days in',
            chips: (a.day3.shares ? chip(a.day3.avgReactions, '', 'reactions at 3 days', 'bx-heart') : '') + (a.clicksPerShare ? chip(a.clicksPerShare, '', 'clicks a share', 'bx-pointer') : ''),
            busy: false, quiet: !a.n && !a.measured,
        }));
        $('#flCols').html(html.join(''));

        const moving = (g.planned - g.review) + g.sharing + g.pending;
        S.edges = fb ? [
            ['scheduled', 'page', pg.waiting + pg.going + pg.live, pg.waiting + pg.going > 0],
            ['page', 'profile', pr.total, pr.waiting > 0],
            ['profile', 'groups', g.total - g.skipped, moving > 0],
            ['groups', 'clicks', ck.n, ck.recent > 0],
        ] : [];
        pls.forEach((x) => {
            S.edges.push(['scheduled', 'pl-' + x.key, x.waiting + x.going + x.live, x.waiting + x.going > 0]);
            // a platform's tracked links that were clicked lead on to Clicks; without any, to Analysis when it has numbers
            if (x.clicks) S.edges.push(['pl-' + x.key, 'clicks', x.clicks, false]);
            else if (!fb && x.live) S.edges.push(['pl-' + x.key, 'clicks', 0, false]);
        });
        S.edges.push(['clicks', 'analysis', a.measured + (a.n ? 1 : 0), a.waitingNumbers > 0]);
    }

    function drawLines() {
        const wrap = document.getElementById('flWrap');
        const svg = document.getElementById('flLines');
        if (!wrap || !svg) return;
        const W = wrap.getBoundingClientRect();
        if (!W.width) return;
        svg.setAttribute('viewBox', '0 0 ' + Math.round(W.width) + ' ' + Math.round(W.height));
        const marker = (id, cls) => '<marker id="' + id + '" viewBox="0 0 10 10" refX="8" refY="5" markerUnits="userSpaceOnUse" markerWidth="10" markerHeight="10" orient="auto-start-reverse"><path d="M0,1 L9,5 L0,9 z" class="' + cls + '"></path></marker>';
        let html = '<defs>' + marker('fl-ar-on', 'fl-ar-on') + marker('fl-ar-off', 'fl-ar-off') + '</defs>';
        S.edges.forEach(([a, b, w, moving]) => {
            const A = wrap.querySelector('.fl-node[data-node="' + a + '"]');
            const B = wrap.querySelector('.fl-node[data-node="' + b + '"]');
            if (!A || !B) return;
            const ra = A.getBoundingClientRect();
            const rb = B.getBoundingClientRect();
            let d;
            if (rb.left >= ra.right - 4) { // to the right
                const x1 = ra.right - W.left, y1 = ra.top + ra.height / 2 - W.top, x2 = rb.left - W.left - 3, y2 = rb.top + rb.height / 2 - W.top;
                const dx = Math.max(14, (x2 - x1) / 2);
                d = 'M' + x1 + ',' + y1 + ' C' + (x1 + dx) + ',' + y1 + ' ' + (x2 - dx) + ',' + y2 + ' ' + x2 + ',' + y2;
            } else if (rb.right <= ra.left + 4) { // to the left (the second row runs back)
                const x1 = ra.left - W.left, y1 = ra.top + ra.height / 2 - W.top, x2 = rb.right - W.left + 3, y2 = rb.top + rb.height / 2 - W.top;
                const dx = Math.max(14, (x1 - x2) / 2);
                d = 'M' + x1 + ',' + y1 + ' C' + (x1 - dx) + ',' + y1 + ' ' + (x2 + dx) + ',' + y2 + ' ' + x2 + ',' + y2;
            } else { // below
                const x1 = ra.left + ra.width / 2 - W.left, y1 = ra.bottom - W.top, x2 = rb.left + rb.width / 2 - W.left, y2 = rb.top - W.top - 3;
                const dy = Math.max(10, (y2 - y1) / 2);
                d = 'M' + x1 + ',' + y1 + ' C' + x1 + ',' + (y1 + dy) + ' ' + x2 + ',' + (y2 - dy) + ' ' + x2 + ',' + y2;
            }
            const on = w > 0;
            const width = on ? Math.min(6, 1.8 + Math.log2(1 + w) * 1.2) : 1.4;
            const move = moving && on && !reduced;
            html += '<path d="' + d + '" class="' + (on ? 'is-on' : 'is-off') + (move ? ' is-flow' : '') + '" stroke-width="' + width.toFixed(1) + '" marker-end="url(#fl-ar-' + (on ? 'on' : 'off') + ')"></path>';
            if (move) {
                // more dots when more is on its way; negative begins so every dot is already on the line
                const dots = Math.min(3, 1 + Math.floor(Math.log2(1 + w) / 1.5));
                for (let i = 0; i < dots; i++) {
                    html += '<circle r="3.6" class="fl-dot"><animateMotion dur="2.6s" begin="-' + (i * 2.6 / dots).toFixed(2) + 's" repeatCount="indefinite" path="' + d + '"></animateMotion></circle>';
                }
            }
        });
        svg.innerHTML = html;
    }

    // ---------------- the panel under the picture ----------------
    function detail(refresh) {
        const d = S.data;
        const sig = JSON.stringify([S.sel, S.gtab, S.metric, S.openLink, d.brand.id, d.days, d[S.sel], d.links, d.parts]);
        if (refresh && sig === S.sig) return; // nothing changed: keep the charts as they are
        if (refresh && editing()) return; // words are being changed: keep them
        S.sig = sig;
        S.charts.forEach((c) => { try { c.destroy(); } catch (e) { /* gone */ } });
        S.charts = [];
        if (!hasNode(d, S.sel)) S.sel = pickDefault(d);
        const v = S.sel.indexOf('pl-') === 0 ? vPlatform(d, S.sel.slice(3))
            : ({ scheduled: vScheduled, page: vPage, profile: vProfile, groups: vGroups, clicks: vClicks, analysis: vAnalysis }[S.sel] || vScheduled)(d);
        $('#flDetail').html('<div class="fl-detail-h"><span class="ic"><i class="bx ' + esc(v.icon) + '"></i></span><b class="text-dark">' + esc(v.title) + '</b>'
            + (v.count ? '<span class="text-secondary small">' + esc(v.count) + '</span>' : '') + '<span class="acts">' + (v.links || '') + '</span></div>' + v.body);
        (v.after || []).forEach((fn) => fn());
    }

    const rows = (list) => '<div class="sf-rows">' + list.join('') + '</div>';
    const row = (pic, title, meta, rest) => '<div class="sf-row"><div class="pic">' + pic + '</div><div class="txt"><b>' + title + '</b>' + (meta ? '<small>' + meta + '</small>' : '') + (rest || '') + '</div></div>';
    const acts = (html) => (html ? '<div class="acts">' + html + '</div>' : '');
    const err = (e) => (e ? '<div class="err">' + esc(e) + '</div>' : '');
    const words = (t) => (t ? '<div class="mt text-dark">“' + esc(t) + '”</div>' : '');
    // a share still waiting can be changed here: its words in a box, and the buttons
    const editWords = (s, placeholder) => '<textarea class="form-control mt-1" rows="3" maxlength="2000" data-text placeholder="' + esc(placeholder) + '">' + esc(s.full || s.text || '') + '</textarea>';
    const sbtn = (act, label, cls, icon) => '<button type="button" class="btn btn-sm ' + cls + '" data-act="' + act + '"><i class="bx ' + icon + '"></i> ' + esc(label) + '</button>';
    /** kind: profile | group. The same buttons as on the Groups page and the old Scheduler flow. */
    /** A due share that has not gone yet: what the extension was told at its last check. */
    const held = (s) => (s.overdue && s.held ? '<div class="fl-line small text-dark"><i class="bx bx-time-five me-1 text-warning"></i>Not gone yet: ' + esc(s.held) + '</div>' : '');

    function shareButtons(kind, status) {
        if (status === 'review') return sbtn('approve', 'Approve', 'btn-primary', 'bx-check') + sbtn('now', 'Share now', 'btn-light', 'bx-send') + sbtn('rewrite', 'Write again', 'btn-light', 'bx-bot') + sbtn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        if (status === 'ready') return sbtn(kind === 'group' ? 'save' : 'approve', 'Save words', 'btn-light', 'bx-save') + sbtn('now', 'Share now', 'btn-light', 'bx-send') + (kind === 'group' ? sbtn('rewrite', 'Write again', 'btn-light', 'bx-bot') : '') + sbtn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        if (status === 'failed' || status === 'unsure') return sbtn(kind === 'group' ? 'approve' : 'now', 'Share again', 'btn-primary', 'bx-revision') + sbtn('done', kind === 'group' ? 'It is in the group' : 'It was shared', 'btn-light', 'bx-check') + sbtn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        if (status === 'skipped') return sbtn('approve', 'Share after all', 'btn-light', 'bx-undo');
        return '';
    }
    const shareRow = (kind, id, html) => html.replace('<div class="sf-row">', '<div class="sf-row" data-share="' + kind + ':' + id + '">');

    function vScheduled(d) {
        const s = d.scheduled;
        const L = d.links;
        const list = s.items.map((p) => row(thumb(p), esc(p.excerpt),
            esc(p.at || 'no time yet') + ' · ' + badge(p.statusClass, p.statusLabel),
            '<div class="fl-pls">' + p.platforms.map((k) => '<i class="bx ' + esc((P[k] || {}).icon || 'bx-globe') + '" title="' + esc((P[k] || {}).label || k) + '"></i>').join('') + '</div>'));
        let body = list.length ? rows(list) : empty('bx-calendar', 'Nothing is scheduled for ' + d.brand.name + '.', 'Make a post in the Scheduler; once it is on the Facebook Page it flows on to your profile and the groups.', inApp(L.scheduler, 'Open the Scheduler', 'bx-calendar-plus', 'btn-primary'));
        if (s.failed) body = '<div class="alert alert-danger text-dark py-2 mb-2"><i class="bx bx-error-circle me-1"></i>' + esc(plural(s.failed, 'post') + ' failed in this period.') + ' <a href="' + esc(L.scheduler) + '">See why and retry in the Scheduler</a>.</div>' + body;
        return { icon: 'bx-calendar', title: 'Scheduled', count: list.length ? plural(list.length, 'post') : '', links: inApp(L.scheduler, 'Scheduler', 'bx-calendar'), body };
    }

    function vPage(d) {
        const pg = d.page;
        const L = d.links;
        if (!pg.connected) {
            return { icon: 'bxl-facebook-circle', title: 'Facebook Page', links: '', body: empty('bxl-facebook-circle', d.brand.name + '’s Facebook Page is not connected yet.', 'Connect it in Studio > Settings, then schedule posts to it. Everything after the Page (your profile, the groups, the clicks) starts from its posts.', inApp(L.settings, 'Connect it in Settings', 'bx-link', 'btn-primary')) };
        }
        const list = pg.items.map((t) => {
            const gr = t.groups.total ? 'Groups: ' + plural(t.groups.total, 'share') + (t.groups.published ? ' · ' + t.groups.published + ' in the group' : '') + (t.groups.pending ? ' · ' + t.groups.pending + ' waiting' : '') : '';
            const extra = (t.profile ? '<span class="me-2">My profile: ' + badge(t.profile.class, t.profile.label) + '</span>' : '') + (gr ? '<span class="text-dark">' + esc(gr) + '</span>' : '');
            return row(thumb(t), esc(t.excerpt), esc(t.at || '') + ' · ' + badge(t.statusClass, t.statusLabel),
                nums(t.metrics, t.clicks) + (extra ? '<div class="fl-line small">' + extra + '</div>' : '') + err(t.error) + acts(ext(t.url, 'Open on Facebook', 'bxl-facebook-circle')));
        });
        const sums = pg.live ? '<div class="fl-kpis mb-3">' + kpi(short(pg.reactions), 'reactions') + kpi(short(pg.comments), 'comments') + kpi(short(pg.shares), 'shares') + kpi(pg.views ? short(pg.views) : '–', 'views', pg.views ? '' : 'needs “Read views and reach” in Settings > Meta') + '</div>' : '';
        return {
            icon: 'bxl-facebook-circle', title: 'Facebook Page' + (pg.account ? ' · ' + pg.account : ''), count: list.length ? plural(list.length, 'post') : '',
            links: inApp(L.scheduler, 'Scheduler', 'bx-calendar'),
            body: (pg.accountOk ? '' : '<div class="alert alert-warning text-dark py-2 mb-2"><i class="bx bx-error me-1"></i>The Facebook Page needs to be connected again. <a href="' + esc(L.settings) + '">Reconnect it in Settings</a>.</div>')
                + sums + (list.length ? rows(list) : empty('bxl-facebook-circle', 'Nothing went out on the Page in the last ' + d.days + ' days.', 'Schedule a post to the Facebook Page in the Scheduler.', inApp(L.scheduler, 'Open the Scheduler', 'bx-calendar-plus', 'btn-primary'))),
        };
    }

    /** One of the company's other platforms: its posts in the period, their numbers and links. */
    function vPlatform(d, key) {
        const x = (d.platforms || []).find((p) => p.key === key);
        const L = d.links;
        if (!x) return vScheduled(d);
        const list = x.items.map((t) => row(thumb(t), esc(t.excerpt), esc(t.at || '') + ' · ' + badge(t.statusClass, t.statusLabel) + (t.account && x.accounts.length > 1 ? ' · ' + esc(t.account) : ''),
            nums(t.metrics, t.clicks) + (t.metricsNote ? '<div class="fl-line small text-secondary">' + esc(t.metricsNote) + '</div>' : '') + err(t.error)
            + acts(ext(t.url, 'Open on ' + x.label, x.icon))));
        const sums = x.live && (x.reactions || x.comments || x.shares || x.views)
            ? '<div class="fl-kpis mb-3">' + kpi(x.views ? short(x.views) : '–', 'views') + kpi(short(x.reactions), 'likes') + kpi(short(x.comments), 'comments') + kpi(short(x.shares), 'shares') + (x.clicks ? kpi(short(x.clicks), 'clicks') : '') + '</div>' : '';
        let note = '';
        if (!x.connected) note = '<div class="alert alert-info text-dark py-2 mb-2"><i class="bx bx-info-circle me-1"></i>' + esc(x.label) + ' is not connected to ' + esc(d.brand.name) + ' any more. <a href="' + esc(L.settings) + '">Connect it in Settings</a>.</div>';
        else if (!x.accountOk) note = '<div class="alert alert-warning text-dark py-2 mb-2"><i class="bx bx-error me-1"></i>' + esc(x.label) + ' needs to be connected again. <a href="' + esc(L.settings) + '">Reconnect it in Settings</a>.</div>';
        else if (x.viaExtension) note = '<div class="fl-line small text-secondary mb-2"><i class="bx bx-extension me-1"></i>Posted by the DS AXIS Facebook Sharer extension in your Chrome; this platform gives Studio no numbers.</div>';
        return {
            icon: x.icon, title: x.label + (x.accounts.length ? ' · ' + x.accounts.join(', ') : ''), count: list.length ? plural(list.length, 'post') : '',
            links: inApp(L.scheduler, 'Scheduler', 'bx-calendar') + inApp(L.analytics, 'All results', 'bx-bar-chart-alt-2'),
            body: note + sums + (list.length ? rows(list) : empty(x.icon, 'Nothing went out on ' + x.label + ' in the last ' + d.days + ' days.', 'Schedule a post to ' + x.label + ' in the Scheduler.', inApp(L.scheduler, 'Open the Scheduler', 'bx-calendar-plus', 'btn-primary'))),
        };
    }

    function editing() {
        return $('#flDetail [data-text]').toArray().some((el) => el === document.activeElement || $(el).data('dirty'));
    }

    function kpi(big, label, sub) {
        return '<div class="fl-kpi"><b>' + esc(big) + '</b><small>' + esc(label) + '</small>' + (sub ? '<small class="d-block">' + esc(sub) + '</small>' : '') + '</div>';
    }

    function vProfile(d) {
        const pr = d.profile;
        const L = d.links;
        const st = pr.setup;
        const links = inApp(L.share, 'Sharing settings', 'bx-cog');
        if (!st.installed) {
            return { icon: 'bx-user-circle', title: 'My Facebook profile', links: '', body: empty('bx-user-circle', 'Sharing to your profile is not installed on this server yet.', 'It arrives with the next update (php artisan migrate).') };
        }
        if (!st.paired && !pr.total) {
            return { icon: 'bx-user-circle', title: 'My Facebook profile', links, body: empty('bx-user-circle', 'Sharing to your Facebook profile is not set up yet.', 'A small Chrome extension shares each company Page post to your own profile, with words the AI writes in your voice.', inApp(L.share, 'Set it up', 'bx-cog', 'btn-primary')) };
        }
        let note = '';
        if (!st.brand) note = '<div class="alert alert-info text-dark py-2 mb-2"><i class="bx bx-info-circle me-1"></i>' + esc(d.brand.name) + '’s posts are not on your list of companies to share. <a href="' + esc(L.share) + '">Change it in the sharing settings</a>.</div>';
        else if (st.paired && !st.on) note = '<div class="alert alert-info text-dark py-2 mb-2"><i class="bx bx-info-circle me-1"></i>Sharing to your profile is switched off. <a href="' + esc(L.share) + '">Turn it on in the sharing settings</a>.</div>';
        else if (st.on && !st.online) note = '<div class="alert alert-warning text-dark py-2 mb-2"><i class="bx bx-error me-1"></i>The Chrome extension has not checked in for a few minutes: is Chrome open and signed in to Facebook?</div>';
        const list = pr.items.map((s) => {
            const when = s.status === 'shared' ? (s.sharedAt ? 'shared ' + s.sharedAt : '') : (['ready', 'review'].includes(s.status) && s.dueAt ? (s.overdue ? 'due since ' : 'around ') + s.dueAt : '');
            const edit = s.editable && C.routes.shareAction;
            return shareRow('profile', s.id, row(thumb(s), esc(s.excerpt), badge(s.statusClass, s.statusLabel) + (when ? ' · ' + esc(when) : ''),
                held(s) + (edit ? editWords(s, 'What you say when sharing it to your profile') : words(s.text)) + nums(s.metrics, s.clicks) + err(s.error)
                + acts((edit ? shareButtons('profile', s.status) : '') + ext(s.permalink, 'My post', 'bx-user') + ext(s.postUrl, 'Page post'))));
        });
        return {
            icon: 'bx-user-circle', title: 'My Facebook profile', count: list.length ? plural(list.length, 'share') : '', links,
            body: note + (list.length ? rows(list) : empty('bx-user-circle', 'No shares to your profile in the last ' + d.days + ' days.', 'Each new Facebook Page post of ' + d.brand.name + ' is shared to your profile a while after it goes out.')),
        };
    }

    function vGroups(d) {
        const g = d.groups;
        const L = d.links;
        const name = d.brand.name;
        const manage = inApp(L.groups, 'Manage groups', 'bx-group');
        if (!d.parts.groups) {
            return { icon: 'bx-group', title: 'Facebook Groups', links: '', body: empty('bx-group', 'Facebook Groups are not installed on this server yet.', 'They arrive with the next update (php artisan migrate).') };
        }
        if (!g.groups.total && !g.total) {
            return {
                icon: 'bx-group', title: 'Facebook Groups', links: '',
                body: empty('bx-group', 'No groups for ' + name + ' yet' + (L.groups ? ' — add them.' : '.'),
                    'Add the Facebook Groups ' + name + ' shares into, one by one. Your own Facebook account must be a member of each; the Chrome extension then shares the Page’s newest posts into them, one group at a time through the day.',
                    L.groups ? inApp(L.groups, 'Add groups for ' + name, 'bx-plus', 'btn-primary') : '<small class="text-secondary">The Groups page is not on this server yet.</small>'),
            };
        }
        let note = '';
        if (g.enabled === false) note = '<div class="alert alert-info text-dark py-2 mb-2"><i class="bx bx-info-circle me-1"></i>Sharing into groups is switched off.' + (L.groups ? ' <a href="' + esc(L.groups) + '">Turn it on on the Groups page</a>.' : '') + '</div>';
        else if (!g.paired) note = '<div class="alert alert-info text-dark py-2 mb-2"><i class="bx bx-info-circle me-1"></i>The Chrome extension does the sharing into groups. <a href="' + esc(L.share) + '">Set it up in Studio > Settings</a>.</div>';
        if (g.groups.notJoined) note += '<div class="alert alert-warning text-dark py-2 mb-2"><i class="bx bx-error me-1"></i>' + esc(plural(g.groups.notJoined, 'group') + ' ' + (g.groups.notJoined === 1 ? 'has' : 'have') + ' not been joined by your Facebook account, so nothing is shared there. Join ' + (g.groups.notJoined === 1 ? 'it' : 'them') + ' on Facebook first.') + '</div>';

        // 2026-12-09: "a pending tab ... together with shares and groups": the shares waiting for the group admins
        const waiting = g.items.filter((s) => s.status === 'pending');
        const tabs = '<div class="st-chips mb-2" role="tablist">'
            + '<button type="button" class="st-chip' + (S.gtab === 'shares' ? ' is-on' : '') + '" data-gtab="shares">Shares (' + g.items.length + ')</button>'
            + '<button type="button" class="st-chip' + (S.gtab === 'pending' ? ' is-on' : '') + '" data-gtab="pending">Pending (' + waiting.length + ')</button>'
            + '<button type="button" class="st-chip' + (S.gtab === 'list' ? ' is-on' : '') + '" data-gtab="list">Groups (' + g.list.length + ')</button></div>';
        const shareRows = (items) => items.map((s) => {
            const when = s.status === 'published' ? (s.publishedAt ? 'in the group since ' + s.publishedAt : 'in the group')
                : s.status === 'pending' ? (s.sharedAt ? 'shared ' + s.sharedAt + ', ' : '') + 'waiting for the group admins'
                    : ['ready', 'review', 'writing'].includes(s.status) && s.dueAt ? (s.overdue ? 'due since ' : 'around ') + s.dueAt
                        : s.sharedAt ? 'shared ' + s.sharedAt : '';
            const edit = s.editable && C.routes.groupShare;
            return shareRow('group', s.id, row(thumb(s), esc(s.group), badge(s.statusClass, s.statusLabel) + (when ? ' · ' + esc(when) : ''),
                '<div class="fl-line small text-secondary">' + esc(s.excerpt) + '</div>' + held(s) + (edit ? editWords(s, 'What you say in the group when sharing it') : words(s.text)) + nums(s.metrics, s.clicks) + err(s.error)
                + acts((edit ? shareButtons('group', s.status) : '') + ext(s.permalink, 'Group post') + ext(s.groupUrl, 'Group', 'bxl-facebook-circle') + ext(s.postUrl, 'Page post'))));
        });
        const summary = '<div class="fl-line small mb-2 text-dark">' + esc([
            g.planned ? g.planned + ' planned' + (g.review ? ' (' + g.review + ' waiting for your OK)' : '') : '',
            g.pending ? g.pending + ' waiting for the group admins' : '',
            g.published ? g.published + ' in groups' : '',
            g.declined ? g.declined + ' declined' : '',
            g.failed ? g.failed + ' failed' : '',
        ].filter(Boolean).join(' · ') || 'Nothing shared into groups in this period yet.') + '<span class="text-secondary"> — ' + esc(plural(g.groups.total, 'group') + ', ' + g.groups.joined + ' joined'
            + (g.groups.requested ? ', ' + g.groups.requested + ' join requested' : '') + (g.groups.unknown ? ', ' + g.groups.unknown + ' not checked yet' : '') + (g.groups.paused ? ', ' + g.groups.paused + ' paused' : '')) + '</span></div>';

        let body;
        if (S.gtab === 'list') {
            const memCls = { member: 'bg-success', not_member: 'bg-danger', requested: 'bg-warning text-dark', unknown: 'bg-light text-dark' };
            const list = g.list.map((x) => {
                const tags = badge(memCls[x.membership] || 'bg-light text-dark', x.membershipLabel) + (x.paused ? ' ' + badge('bg-secondary', 'Paused') : '')
                    + (x.needsApproval ? ' ' + badge('bg-info text-white', 'Admins approve posts') : '') + (x.privacy ? ' ' + badge('bg-light text-dark', x.privacy === 'private' ? 'Private' : 'Public') : '');
                const stats = [plural(x.shares, 'share'), x.published + ' in the group', x.pending ? x.pending + ' waiting' : '', x.declined ? x.declined + ' declined' : '', x.members ? short(x.members) + ' members' : '', x.lastShared ? 'last shared ' + x.lastShared : ''].filter(Boolean).join(' · ');
                const avg = (x.avgReactions !== null || x.avgComments !== null || x.clicks) ? '<div class="fl-nums">'
                    + (x.avgReactions !== null ? '<span title="Average reactions a share"><i class="bx bx-heart"></i>' + x.avgReactions + ' avg</span>' : '')
                    + (x.avgComments !== null ? '<span title="Average comments a share"><i class="bx bx-comment"></i>' + x.avgComments + ' avg</span>' : '')
                    + (x.clicks ? '<span title="Clicks"><i class="bx bx-pointer"></i>' + short(x.clicks) + '</span>' : '') + '</div>' : '';
                return row('<i class="bx bx-group"></i>', esc(x.name), tags, '<div class="fl-line small text-dark">' + esc(stats) + '</div>' + avg + err(x.checkError)
                    + acts(ext(x.url, 'Open on Facebook', 'bxl-facebook-circle') + inApp(L.groups, 'Edit in DS AXIS', 'bx-edit')));
            });
            body = list.length ? rows(list) : empty('bx-group', 'No groups for ' + name + ' yet' + (L.groups ? ' — add them.' : '.'), '', inApp(L.groups, 'Add groups for ' + name, 'bx-plus', 'btn-primary'));
        } else if (S.gtab === 'pending') {
            const list = shareRows(waiting);
            body = list.length ? rows(list) : empty('bx-time-five', 'Nothing is waiting for the group admins.',
                'A share into a group whose admins approve posts waits here until they let it in (it then moves to “In the group”) or decline it.', manage);
        } else {
            const list = shareRows(g.items);
            body = list.length ? rows(list) : empty('bx-share-alt', 'No shares into ' + name + '’s groups in the last ' + d.days + ' days.', 'The extension shares the Page’s newest posts into your joined groups, a few a day, each with its own words.', manage);
        }
        return { icon: 'bx-group', title: 'Facebook Groups', count: '', links: manage, body: note + summary + tabs + body };
    }

    function vClicks(d) {
        const c = d.clicks;
        const L = d.links;
        const links = inApp(L.analytics, 'All results', 'bx-bar-chart-alt-2');
        if (!d.parts.links) {
            return { icon: 'bx-pointer', title: 'Clicks', links, body: empty('bx-pointer', 'Link tracking is not installed on this server yet.', 'It arrives with the next update (php artisan migrate).') };
        }
        if (!c.links) {
            return { icon: 'bx-pointer', title: 'Clicks', links, body: empty('bx-pointer', 'No tracked links for ' + d.brand.name + ' yet.', 'Links in posts and in the words shared to your profile and the groups are shortened and counted (with UTM codes for the website’s Google Analytics) once link tracking is on in Studio > Settings.', inApp(L.linksSettings || L.settings, 'Link settings', 'bx-cog')) };
        }
        const kpis = '<div class="fl-kpis mb-3">' + kpi(short(c.n), 'clicks') + kpi(short(c.unique), 'unique people') + kpi(short(c.links), 'tracked links') + kpi(short(c.bots), 'bot visits', 'not counted (link previews)') + '</div>';
        const charts = c.n ? '<div class="row g-3 mb-2"><div class="col-lg-7"><div class="fl-chart-box"><small class="text-secondary">Clicks by day</small><div id="flChDay" class="fl-chart"></div></div></div>'
            + '<div class="col-lg-5"><div class="fl-chart-box"><small class="text-secondary">By channel</small><div id="flChChannel" class="fl-chart"></div></div></div></div>' : '';
        // each link opens in place: where it was posted, where it goes, its clicks by day and where they came from
        const top = c.top.map((l) => {
            const open = S.openLink === l.id;
            const html = row('<i class="bx bx-link"></i>', esc(l.where) + '<i class="bx ' + (open ? 'bx-chevron-up' : 'bx-chevron-down') + ' fl-caret"></i>', badge('bg-light text-dark', l.channelLabel) + (l.post ? ' · ' + esc(l.post) : ''),
                '<div class="fl-line small text-break text-secondary">' + esc(cut(String(l.url).replace(/^https?:\/\//, ''), 70)) + '</div>'
                + '<div class="fl-nums"><span title="Clicks"><i class="bx bx-pointer"></i>' + short(l.clicks) + '</span><span title="Unique people"><i class="bx bx-user"></i>' + short(l.unique) + '</span>'
                + (l.lastClick ? '<span title="Last click"><i class="bx bx-time-five"></i>' + esc(l.lastClick) + '</span>' : '') + '</div>'
                + (open ? linkMore(l) : ''));
            return html.replace('<div class="sf-row">', '<div class="sf-row is-link' + (open ? ' is-open' : '') + '" data-link="' + l.id + '" role="button" tabindex="0" aria-expanded="' + open + '">');
        });
        const after = [];
        if (c.n) {
            after.push(() => {
                const pal = palette();
                apex('flChDay', {
                    chart: { type: 'area', height: 220 },
                    series: [{ name: 'Clicks', data: c.byDay.map((x) => x.clicks) }, { name: 'Unique', data: c.byDay.map((x) => x.unique) }],
                    xaxis: { categories: c.byDay.map((x) => x.label), tickAmount: Math.min(7, Math.max(1, c.byDay.length - 1)), labels: { rotate: 0, hideOverlappingLabels: true } },
                    yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (v) => short(Math.round(v)) } },
                    colors: [pal.line, pal.tint(0.5)],
                    stroke: { width: 2, curve: 'monotoneCubic' },
                    fill: { type: 'gradient', gradient: { opacityFrom: 0.3, opacityTo: 0.02 } },
                    tooltip: { shared: true, intersect: false, y: { formatter: (v) => num(v) } },
                });
                const ch = c.byChannel.filter((x) => x.links > 0);
                apex('flChChannel', {
                    chart: { type: 'bar', height: Math.max(150, 40 * ch.length + 50) },
                    series: [{ name: 'Clicks', data: ch.map((x) => x.clicks) }],
                    xaxis: { categories: ch.map((x) => x.label), labels: { formatter: (v) => short(Math.round(v)) } },
                    plotOptions: { bar: { horizontal: true, borderRadius: 4, borderRadiusApplication: 'end', barHeight: '58%' } },
                    colors: [pal.line],
                    legend: { show: false },
                    tooltip: { y: { formatter: (v, o) => num(v) + ' clicks · ' + num((ch[o.dataPointIndex] || {}).unique) + ' unique' } },
                });
            });
        }
        return {
            icon: 'bx-pointer', title: 'Clicks', count: 'last ' + d.days + ' days', links,
            body: kpis + charts + (top.length ? '<div class="fl-sub text-dark">Most clicked links</div>' + rows(top) : empty('bx-pointer', 'No clicks in the last ' + d.days + ' days yet.', 'Clicks show here a moment after someone opens one of the tracked links.')),
            after,
        };
    }

    /** An opened link: buttons out, the short link to copy, clicks by day (small bars) and where they came from. */
    function linkMore(l) {
        const max = Math.max(1, ...(l.days || []).map((x) => x.n));
        const bars = (l.days || []).map((x) => '<span class="fl-bar' + (x.n ? '' : ' is-zero') + '" style="height:' + (x.n ? Math.max(8, Math.round((x.n / max) * 100)) : 4) + '%" title="' + esc(x.label + ': ' + num(x.n) + ' click' + (x.n === 1 ? '' : 's')) + '"></span>').join('');
        const list = (title, items) => (items && items.length ? '<div class="fl-split"><small class="text-secondary">' + esc(title) + '</small>' + items.map((x) => '<span class="text-dark">' + esc(x.label) + ' <b>' + num(x.n) + '</b></span>').join('') + '</div>' : '');
        return '<div class="fl-more" data-more>'
            + '<div class="acts mb-2">' + ext(l.placeUrl, l.placeLabel || 'Open where it was posted', 'bxl-facebook-circle') + ext(l.url, 'Open the page it goes to', 'bx-link-external') + '</div>'
            + '<div class="st-copy mb-2"><code>' + esc(l.shortUrl) + '</code><button type="button" class="btn btn-sm btn-light" data-copy-text="' + esc(l.shortUrl) + '" title="Copy the short link"><i class="bx bx-copy"></i></button></div>'
            + (bars ? '<small class="text-secondary">Clicks by day, last ' + (l.days || []).length + ' days</small><div class="fl-bars">' + bars + '</div>' : '')
            + '<div class="fl-splits">' + list('Device', l.devices) + list('Came from', l.from) + list('Country', l.countries) + '</div>'
            + '</div>';
    }

    function vAnalysis(d) {
        const a = d.analysis;
        const L = d.links;
        const links = inApp(L.groups, 'Groups', 'bx-group') + inApp(L.analytics, 'All results', 'bx-bar-chart-alt-2');
        const kpis = '<div class="fl-kpis mb-3">'
            + kpi(a.day3.shares ? String(a.day3.avgReactions) : '–', 'reactions a group share after 3 days', a.day3.shares ? 'from ' + plural(a.day3.shares, 'share') : 'read 3 days after a share')
            + kpi(a.day3.shares ? String(a.day3.avgComments) : '–', 'comments a group share after 3 days')
            + kpi(a.clicksPerShare !== null ? String(a.clicksPerShare) : '–', 'clicks a group share')
            + kpi(short(a.n), 'reactions & comments', [d.fbChain ? 'Page ' + short(a.page) + ' · profile ' + short(a.profileEng) + ' · groups ' + short(a.groupEng) : '', a.otherEng ? 'other platforms ' + short(a.otherEng) : ''].filter(Boolean).join(' · '))
            + (a.waitingNumbers ? kpi(short(a.waitingNumbers), 'still being measured', 'numbers are read 1, 3 and 7 days in') : '')
            + '</div>';
        const per = a.perShare || [];
        const chart = per.length ? '<div class="fl-chart-box mb-3"><div class="d-flex flex-wrap align-items-center gap-2"><small class="text-secondary flex-fill">Each group share after 1, 3 and 7 days</small>'
            + '<div class="st-chips"><button type="button" class="st-chip' + (S.metric === 'reactions' ? ' is-on' : '') + '" data-metric="reactions">Reactions</button><button type="button" class="st-chip' + (S.metric === 'comments' ? ' is-on' : '') + '" data-metric="comments">Comments</button></div></div>'
            + '<div id="flChDays" class="fl-chart"></div></div>' : '';
        const groups = (a.bestGroups || []).map((g, i) => row('<span class="fl-rank">' + (i + 1) + '</span>', esc(g.name), esc(plural(g.published, 'share') + ' in the group'),
            '<div class="fl-nums"><span title="Average reactions a share"><i class="bx bx-heart"></i>' + (g.avgReactions ?? '–') + ' avg</span><span title="Average comments a share"><i class="bx bx-comment"></i>' + (g.avgComments ?? '–') + ' avg</span><span title="Clicks a share"><i class="bx bx-pointer"></i>' + g.clicksPerShare + ' a share</span></div>'
            + acts(ext(g.url, 'Open on Facebook', 'bxl-facebook-circle'))));
        const posts = (a.bestPosts || []).map((p) => row(thumb(p), esc(p.excerpt), esc(p.at || ''),
            '<div class="fl-line small text-dark">' + esc([p.page ? 'Page ' + short(p.page) : '', p.groups ? plural(p.groups, 'group') + ' ' + short(p.groupEng) : '', p.profileEng ? 'profile ' + short(p.profileEng) : '',
                p.other ? (p.otherOn || []).join(', ') + ' ' + short(p.other) : '', p.clicks ? plural(p.clicks, 'click') : ''].filter(Boolean).join(' · ')) + '</div>'
            + acts(ext(p.url, p.page ? 'Page post' : 'Open the post', p.page ? 'bxl-facebook-circle' : 'bx-link-external'))));
        const lists = '<div class="row g-3"><div class="col-lg-6"><div class="fl-sub text-dark">Best groups</div>' + (groups.length ? '<div class="fl-stack">' + groups.join('') + '</div>' : empty('bx-group', 'No group has numbers yet.', 'Groups are ranked by reactions, comments and clicks a share.'))
            + '</div><div class="col-lg-6"><div class="fl-sub text-dark">Best posts</div>' + (posts.length ? '<div class="fl-stack">' + posts.join('') + '</div>' : empty('bx-news', 'No post has numbers yet.', 'A post’s Page numbers, its group and profile shares and its clicks add up here.')) + '</div></div>';
        const after = [];
        if (per.length) {
            after.push(() => {
                const pal = palette();
                apex('flChDays', {
                    chart: { type: 'bar', height: 240 },
                    series: [1, 3, 7].map((k) => ({ name: 'Day ' + k, data: per.map((r) => (r['d' + k] ? r['d' + k][S.metric] : null)) })),
                    xaxis: { categories: per.map((r) => [cut(r.group, 18), r.date || '']), labels: { rotate: 0, trim: true, hideOverlappingLabels: false } },
                    yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (v) => short(Math.round(v)) } },
                    colors: [pal.tint(0.55), pal.tint(0.28), pal.line],
                    plotOptions: { bar: { columnWidth: '62%', borderRadius: 3, borderRadiusApplication: 'end' } },
                    stroke: { show: true, width: 2, colors: [pal.surface] },
                    tooltip: { shared: true, intersect: false, y: { formatter: (v) => (v === null || v === undefined ? 'not read' : num(v)) } },
                });
            });
        }
        const nothing = !a.n && !a.measured && !(a.bestPosts || []).length;
        return {
            icon: 'bx-line-chart', title: 'Analysis', count: 'last ' + d.days + ' days', links,
            body: nothing ? empty('bx-line-chart', 'Nothing measured for ' + d.brand.name + ' in the last ' + d.days + ' days yet.', 'Each platform’s numbers are read a while after a post goes out; a share’s numbers in a group are read 1, 3 and 7 days after it is in.', links) : kpis + chart + lists,
            after,
        };
    }

    function merge(a, b) {
        const out = Object.assign({}, a);
        Object.keys(b).forEach((k) => {
            out[k] = b[k] && typeof b[k] === 'object' && !Array.isArray(b[k]) && a[k] && typeof a[k] === 'object' && !Array.isArray(a[k]) ? merge(a[k], b[k]) : b[k];
        });
        return out;
    }

    function apex(id, opts) {
        const el = document.getElementById(id);
        if (!el || !window.ApexCharts) return;
        const dark = document.documentElement.getAttribute('data-bs-theme') === 'dark';
        const fore = getComputedStyle(document.body).getPropertyValue('--bs-secondary-color').trim() || '#74788d';
        const base = {
            chart: { toolbar: { show: false }, zoom: { enabled: false }, fontFamily: 'inherit', foreColor: fore, background: 'transparent', animations: { enabled: !reduced } },
            theme: { mode: dark ? 'dark' : 'light' },
            grid: { borderColor: 'rgba(127,127,127,.18)', strokeDashArray: 3 },
            dataLabels: { enabled: false },
            legend: { position: 'top', horizontalAlign: 'left', fontSize: '12px' },
            tooltip: { theme: dark ? 'dark' : 'light' },
        };
        const chart = new ApexCharts(el, merge(base, opts));
        chart.render();
        S.charts.push(chart);
    }

    // ---------------- events ----------------
    $('#flTabs').on('click', '.fl-tab', function () {
        const id = Number($(this).data('brand'));
        if (id === S.brand) return;
        S.brand = id;
        S.picked = false;
        S.gtab = 'shares';
        S.sig = '';
        $('#flTabs .fl-tab').removeClass('is-on').attr('aria-selected', 'false');
        $(this).addClass('is-on').attr('aria-selected', 'true');
        remember();
        load();
    });
    $('#flRange').on('click', '.st-chip', function () {
        $('#flRange .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        S.days = Number($(this).data('days'));
        S.sig = '';
        remember();
        load();
    });
    $('#flCard').on('click', '[data-node]', function () {
        S.sel = String($(this).data('node'));
        S.picked = true;
        const fromBanner = !!this.closest('#flBanner');
        render(false);
        remember();
        if (fromBanner) document.getElementById('flDetail').scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'start' });
    });
    $('#flDetail').on('input', '[data-text]', function () { $(this).data('dirty', true); });
    // a link in Clicks opens and closes in place; its own buttons and links work as they are
    $('#flDetail').on('click', '[data-link]', function (e) {
        if ($(e.target).closest('a, button, [data-more] code').length) return;
        const id = Number($(this).data('link'));
        S.openLink = S.openLink === id ? null : id;
        detail(false);
    });
    $('#flDetail').on('keydown', '[data-link]', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target === this) {
            e.preventDefault();
            $(this).trigger('click');
        }
    });
    $('#flDetail').on('click', '[data-copy-text]', async function () {
        try {
            await navigator.clipboard.writeText(String($(this).data('copy-text')));
            toastr.success('Short link copied.');
        } catch (e) {
            toastr.error('Could not copy. Select the link and copy it.');
        }
    });
    $('#flDetail').on('click', '[data-act]', async function () {
        const $row = $(this).closest('[data-share]');
        const [kind, id] = String($row.data('share')).split(':');
        const act = String($(this).data('act'));
        const body = { id: Number(id), action: act };
        const $text = $row.find('[data-text]');
        if ($text.length) body[kind === 'group' ? 'text' : 'caption'] = $text.val();
        if (act === 'skip' && !(await Studio.confirm(kind === 'group' ? 'It will not be shared.' : 'It will not go to your profile.', { title: kind === 'group' ? 'Skip this group share?' : 'Skip this share?', ok: 'Skip it', danger: true }))) return;
        const $b = $row.find('button').prop('disabled', true);
        const html = $(this).html();
        if (act === 'rewrite') $(this).html('<i class="bx bx-loader-alt bx-spin"></i> Writing…');
        try {
            const res = await Studio.api('POST', kind === 'group' ? C.routes.groupShare : C.routes.shareAction, body);
            toastr.success(res.message);
            $text.data('dirty', false);
            S.sig = '';
            await load(true);
        } catch (e) {
            toastr.error(e.message, 'Error!');
            $b.prop('disabled', false);
            $(this).html(html);
        }
    });
    $('#flDetail').on('click', '[data-gtab]', function () {
        S.gtab = String($(this).data('gtab'));
        detail(false);
    });
    $('#flDetail').on('click', '[data-metric]', function () {
        S.metric = String($(this).data('metric'));
        detail(false);
    });

    let resizeT = null;
    $(window).on('resize', () => { clearTimeout(resizeT); resizeT = setTimeout(drawLines, 120); });
    if (window.ResizeObserver) {
        new ResizeObserver(() => { clearTimeout(resizeT); resizeT = setTimeout(drawLines, 60); }).observe(document.getElementById('flWrap'));
    }

    // 2026-12-15: the Flow tab can be hidden behind Reports (studio-flows-report.js): no loading or
    // drawing then (hidden boxes have no size for the arrows); back on Flow, its address and a fresh picture
    const flowPane = document.getElementById('flViewFlow');
    const flowHidden = () => !!(flowPane && flowPane.hidden);
    document.addEventListener('studio:flows-view', (e) => {
        if (e.detail !== 'flow') return;
        remember();
        if (!S.data || Date.now() - S.loadedAt > 30000) load(!!S.data);
        else requestAnimationFrame(drawLines);
    });

    // every 30 seconds while the page is in view; at once when it comes back after a while
    setInterval(() => { if (!document.hidden && !flowHidden()) load(true); }, 30000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && !flowHidden() && Date.now() - S.loadedAt > 30000) load(true);
    });

    // a box can be opened from the address: /studio-flows?brand=1#groups
    const asked = location.hash.slice(1);
    if (['scheduled', 'page', 'profile', 'groups', 'clicks', 'analysis'].includes(asked) || /^pl-[a-z_]+$/.test(asked)) {
        S.sel = asked;
        S.picked = true;
    }
    if (!flowHidden()) load();
});
