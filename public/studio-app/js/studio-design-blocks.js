/*
 * DS AXIS Studio: the Post designer's blocks: layers you edit as data (chart,
 * table, list, calendar) and decorations for celebrations (a parol, banderitas,
 * fireworks...). Each block is { measure, draw } in Studio.D.blocks; each
 * decoration a function in Studio.D.motifs (a "deco" layer of that kind). They
 * draw in the company's kit (studio-design.js): the game's navy outlines, the
 * playful ledges, anee's glass, John Tugare's faceted night cards.
 *
 * chart     { chart: bar|column|line|area|donut|pie|progress|gauge|pictogram|funnel|venn,
 *             data: [{ label, value }], prefix, suffix, max, hi (the highlighted one; -1 none),
 *             multi (a colour each), centre (venn: the middle words), card, size, h or fillTo }
 * table     { rows: [[cell, ...], ...], header, hiCol, hiRow, card, size }   ✓ / ✕ cells turn green / red
 * list      { items: ['Title — words', ...], marker: number|check|cross|star|bullet|letter|emoji|arrow|dot|none,
 *             style: plain|cards|card|timeline|chips, cols, size, align }
 * calendar  { year, month (1-12), marks: '8, 25', start (0 Sunday, 1 Monday), title, card, size }
 * deco kinds: confetti, fireworks, parol, banderitas, lights, ribbons, hearts, flowers, lanterns,
 *             crescent, candles, light, bats, stars, palay  (colors: [...] or the brand's); `sun` still
 *             draws for designs saved with it, but is no longer offered (RA 8491: no flag elements in ads)
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const D = Studio.D;
    const clamp = Studio.clamp;
    const { kitOf, family, layoutText, drawText, drawChip, chipSpec, drawPanel, sparkle, rr, mix, shade, luminance } = D._;

    // ------------------------------------------------------------------
    // Shared helpers
    // ------------------------------------------------------------------

    const num = (v) => {
        const n = Number(String(v === undefined || v === null ? '' : v).replace(/[^0-9.\-]/g, ''));
        return isFinite(n) ? n : 0;
    };
    const clean = (s) => String(s === undefined || s === null ? '' : s).replace(/\*/g, '');
    const TAU = Math.PI * 2;

    function rowsOf(L) {
        return (Array.isArray(L.data) ? L.data : []).map((d) => (Array.isArray(d)
            ? { label: clean(d[0]), value: num(d[1]) }
            : { label: clean(d && d.label), value: num(d && d.value) }));
    }
    function fmt(L, v) {
        const n = Math.abs(v) >= 1000 ? Math.round(v).toLocaleString('en-US') : String(Math.round(v * 10) / 10);
        return (L.prefix || '') + n + (L.suffix || '');
    }
    function font(doc, which, weight, px) {
        const f = family(doc, which);
        return R.weightFor(f, weight) + ' ' + Math.max(1, Math.round(px)) + 'px "' + f + '", Poppins, sans-serif';
    }
    /** Colours for words and lines: on the kit's card, or right on its page. */
    function tones(k, onCard) {
        const arcadePage = !onCard && k.look === 'arcade';
        return {
            ink: onCard ? k.panelInk : k.ink,
            muted: onCard ? k.panelMuted : k.muted,
            bar: arcadePage ? '#ffffff' : k.bar,
            track: onCard ? k.track : k.dark ? R.hexA('#ffffff', 0.14) : arcadePage ? R.hexA(k.navy, 0.3) : k.track,
            bg: onCard ? k.panel : k.page,
            hiInk: (k.look === 'glass' || k.look === 'pop' || k.look === 'pro' || k.look === 'facets') ? k.hl : onCard ? k.panelInk : k.ink,
            outline: arcadePage ? k.navy : null, // the game's words on its page wear a navy outline
        };
    }
    /** Words (font, align and baseline already set), with the game's outline where needed. */
    function say(ctx, tn, str, x, y, px, fill, maxW) {
        if (tn.outline) {
            ctx.lineJoin = 'round';
            ctx.lineWidth = px * 0.17;
            ctx.strokeStyle = tn.outline;
            if (maxW) ctx.strokeText(str, x, y, maxW);
            else ctx.strokeText(str, x, y);
        }
        ctx.fillStyle = fill;
        if (maxW) ctx.fillText(str, x, y, maxW);
        else ctx.fillText(str, x, y);
    }
    /** A font size that fits str in maxW. */
    function fitPx(ctx, doc, which, weight, px, str, maxW) {
        ctx.font = font(doc, which, weight, px);
        const w = ctx.measureText(str).width;
        if (w > maxW && w > 0) {
            px = Math.max(px * 0.5, px * maxW / w);
            ctx.font = font(doc, which, weight, px);
        }
        return px;
    }
    /** The kit's highlight paint across a span (a gradient for the playful, clean and game looks). */
    function hlPaint(ctx, k, x0, y0, x1, y1) {
        if (k.hlStops && k.hlStops.length > 1 && (x1 !== x0 || y1 !== y0)) {
            const g = ctx.createLinearGradient(x0, y0, x1, y1);
            k.hlStops.forEach((s, i) => g.addColorStop(i / (k.hlStops.length - 1), s));
            return g;
        }
        return k.hl;
    }
    /** Fills a path in the kit's way: the game's navy drop and outline, the playful ledge. */
    function solid(ctx, k, u, fill, path, o) {
        o = o || {};
        const drop = (o.drop === undefined ? 6 : o.drop) * u;
        if (k.look === 'arcade' && !o.flat) {
            ctx.save();
            ctx.translate(0, drop);
            path();
            ctx.fillStyle = k.navy;
            ctx.fill();
            ctx.restore();
            path();
            ctx.fillStyle = fill;
            ctx.fill();
            ctx.lineWidth = (o.line || 4.5) * u;
            ctx.strokeStyle = k.navy;
            ctx.lineJoin = 'round';
            ctx.stroke();
            return;
        }
        if (k.look === 'pop' && !o.flat && drop > 0) {
            ctx.save();
            ctx.translate(0, drop);
            path();
            ctx.fillStyle = typeof fill === 'string' && /^#[0-9a-f]{6}$/i.test(fill) ? shade(fill, 0.78) : shade(k.violet || '#6f4dff', 0.85);
            ctx.fill();
            ctx.restore();
        }
        ctx.save();
        if (k.look === 'glass' && o.glow) {
            ctx.shadowColor = R.hexA(k.hl, 0.4);
            ctx.shadowBlur = 22 * u;
        }
        path();
        ctx.fillStyle = fill;
        ctx.fill();
        ctx.restore();
    }
    /** Corner roundness of bars in each look. */
    function barRadius(k, thick) {
        return ({ glass: thick / 2, pop: thick / 2, pro: thick * 0.28, arcade: thick * 0.34, facets: thick * 0.3 })[k.look] || thick / 2;
    }
    function niceMax(v) {
        if (v <= 0) return 1;
        const mag = Math.pow(10, Math.floor(Math.log10(v)));
        for (const s of [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10]) if (s * mag >= v) return s * mag;
        return 10 * mag;
    }
    function hiOf(L, rows) {
        if (L.hi !== undefined && L.hi !== null && L.hi !== '') return Number(L.hi);
        let best = 0;
        rows.forEach((r, i) => { if (r.value > rows[best].value) best = i; });
        return best;
    }
    function starPath(ctx, cx, cy, R0, r0, points, rot) {
        ctx.beginPath();
        const n = points || 5;
        for (let i = 0; i < n * 2; i++) {
            const r = i % 2 ? r0 : R0;
            const a = (rot === undefined ? -Math.PI / 2 : rot) + (i * Math.PI) / n;
            if (i) ctx.lineTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r);
            else ctx.moveTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r);
        }
        ctx.closePath();
    }

    // ------------------------------------------------------------------
    // Charts
    // ------------------------------------------------------------------

    const CHARTS = {};

    /** Rows of a label and a value over a bar. Bars: the biggest (or `hi`) one highlighted; progress: all of them, out of 100. */
    function bars(ctx, e, x, y, w, h, progress) {
        const { k, L, u, tn, rows, doc } = e;
        const n = rows.length;
        const max = L.max ? num(L.max) : progress ? 100 : Math.max(...rows.map((r) => r.value), 1);
        const hi = progress ? -2 : hiOf(L, rows);
        let fs = e.fs;
        const want = n * fs * (1.3 + 0.32 + (progress ? 0.72 : 1.05)) + (n - 1) * fs * 0.85;
        if (want > h) fs *= h / want;
        const lineH = fs * 1.3, inGap = fs * 0.32, thick = fs * (progress ? 0.72 : 1.05);
        const rowGap = n > 1 ? clamp((h - n * (lineH + inGap + thick)) / (n - 1), fs * 0.7, fs * 2.2) : 0;
        const total = n * (lineH + inGap + thick) + (n - 1) * rowGap;
        let cy = y + (h - total) / 2;
        const rad = barRadius(k, thick);
        ctx.textBaseline = 'middle';
        rows.forEach((r, i) => {
            const val = fmt(L, r.value);
            ctx.font = font(doc, 'heading', 800, fs * 1.04);
            const vw = ctx.measureText(val).width;
            ctx.textAlign = 'left';
            fitPx(ctx, doc, 'body', 700, fs, r.label, w - vw - fs);
            say(ctx, tn, r.label, x, cy + lineH / 2, fs, tn.ink);
            ctx.textAlign = 'right';
            ctx.font = font(doc, 'heading', 800, fs * 1.04);
            say(ctx, tn, val, x + w, cy + lineH / 2, fs, i === hi || progress ? tn.hiInk : tn.ink);
            const by = cy + lineH + inGap;
            ctx.fillStyle = tn.track;
            rr(ctx, x, by, w, thick, rad);
            ctx.fill();
            const bw = Math.max(thick, w * clamp(r.value / max, 0, 1));
            const fill = L.multi ? k.series[i % k.series.length] : (progress || i === hi) ? hlPaint(ctx, k, x, 0, x + bw, 0) : tn.bar;
            solid(ctx, k, u, fill, () => rr(ctx, x, by, bw, thick, rad), { drop: 4, line: 4 });
            cy = by + thick + rowGap;
        });
    }
    CHARTS.bar = (ctx, e, x, y, w, h) => bars(ctx, e, x, y, w, h, false);
    CHARTS.progress = (ctx, e, x, y, w, h) => bars(ctx, e, x, y, w, h, true);

    CHARTS.column = function (ctx, e, x, y, w, h) {
        const { k, L, u, tn, rows, doc } = e;
        const n = rows.length;
        const max = L.max ? num(L.max) : Math.max(...rows.map((r) => r.value), 1);
        const hi = hiOf(L, rows);
        const fs = Math.min(e.fs, h / 7);
        const slot = w / n, cw = Math.min(slot * 0.6, fs * 4.4);
        const labelH = fs * 1.7, valH = fs * 1.7;
        const base = y + h - labelH, ch = base - y - valH;
        ctx.fillStyle = tn.track;
        ctx.fillRect(x, base - 1.5 * u, w, 3 * u);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        rows.forEach((r, i) => {
            const cx = x + slot * (i + 0.5);
            const colH = Math.max(cw * 0.2, ch * clamp(r.value / max, 0, 1));
            const top = base - colH, rad = Math.min(barRadius(k, cw), colH);
            const fill = L.multi ? k.series[i % k.series.length] : i === hi ? hlPaint(ctx, k, 0, top, 0, base) : tn.bar;
            solid(ctx, k, u, fill, () => {
                ctx.beginPath();
                ctx.moveTo(cx - cw / 2, base);
                ctx.lineTo(cx - cw / 2, top + rad);
                ctx.arcTo(cx - cw / 2, top, cx - cw / 2 + rad, top, rad);
                ctx.lineTo(cx + cw / 2 - rad, top);
                ctx.arcTo(cx + cw / 2, top, cx + cw / 2, top + rad, rad);
                ctx.lineTo(cx + cw / 2, base);
                ctx.closePath();
            }, { drop: 0, line: 4 });
            const val = fmt(L, r.value);
            const vpx = fitPx(ctx, doc, 'heading', 800, fs * 1.05, val, slot * 0.96);
            say(ctx, tn, val, cx, top - valH / 2, vpx, i === hi ? tn.hiInk : tn.ink);
            const lpx = fitPx(ctx, doc, 'body', 700, fs * 0.92, r.label, slot * 0.96);
            say(ctx, tn, r.label, cx, base + labelH / 2 + 2 * u, lpx, tn.muted);
        });
    };

    function smooth(ctx, pts) {
        ctx.moveTo(pts[0][0], pts[0][1]);
        for (let i = 0; i < pts.length - 1; i++) {
            const p0 = pts[i - 1] || pts[i], p1 = pts[i], p2 = pts[i + 1], p3 = pts[i + 2] || p2;
            ctx.bezierCurveTo(p1[0] + (p2[0] - p0[0]) / 6, p1[1] + (p2[1] - p0[1]) / 6, p2[0] - (p3[0] - p1[0]) / 6, p2[1] - (p3[1] - p1[1]) / 6, p2[0], p2[1]);
        }
    }
    function lineChart(ctx, e, x, y, w, h, area) {
        const { k, L, u, tn, rows, doc } = e;
        const n = rows.length;
        if (n < 2) return CHARTS.column(ctx, e, x, y, w, h);
        const fs = Math.min(e.fs, h / 7);
        const top = Math.max(...rows.map((r) => r.value));
        const max = L.max ? num(L.max) : niceMax(top * 1.08);
        const min = L.min !== undefined && L.min !== '' ? num(L.min) : 0;
        const hi = L.hi !== undefined && L.hi !== '' ? Number(L.hi) : n - 1;
        const padX = fs * 0.9, x0 = x + padX, x1 = x + w - padX;
        const y0 = y + fs * 2.9, y1 = y + h - fs * 1.8;
        ctx.save();
        ctx.strokeStyle = tn.track;
        ctx.lineWidth = 2 * u;
        ctx.setLineDash([8 * u, 10 * u]);
        for (let j = 0; j <= 3; j++) {
            const gy = y0 + (y1 - y0) * j / 3;
            ctx.beginPath();
            ctx.moveTo(x, gy);
            ctx.lineTo(x + w, gy);
            ctx.stroke();
        }
        ctx.restore();
        const pts = rows.map((r, i) => [x0 + (x1 - x0) * i / (n - 1), y1 - (y1 - y0) * clamp((r.value - min) / Math.max(1e-9, max - min), 0, 1)]);
        if (area) {
            const g = ctx.createLinearGradient(0, y0, 0, y1);
            g.addColorStop(0, R.hexA(k.hl, k.dark ? 0.42 : 0.32));
            g.addColorStop(1, R.hexA(k.hl, 0.02));
            ctx.beginPath();
            smooth(ctx, pts);
            ctx.lineTo(pts[n - 1][0], y1);
            ctx.lineTo(pts[0][0], y1);
            ctx.closePath();
            ctx.fillStyle = g;
            ctx.fill();
        }
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        if (k.look === 'arcade') {
            ctx.beginPath();
            smooth(ctx, pts);
            ctx.strokeStyle = k.navy;
            ctx.lineWidth = 15 * u;
            ctx.stroke();
        }
        ctx.beginPath();
        smooth(ctx, pts);
        ctx.strokeStyle = hlPaint(ctx, k, x0, 0, x1, 0);
        ctx.lineWidth = (k.look === 'pro' ? 6 : 8) * u;
        ctx.save();
        if (k.look === 'glass') {
            ctx.shadowColor = R.hexA(k.hl, 0.5);
            ctx.shadowBlur = 18 * u;
        }
        ctx.stroke();
        ctx.restore();
        pts.forEach((p, i) => {
            const big = i === hi;
            ctx.beginPath();
            ctx.arc(p[0], p[1], (big ? 13 : 8) * u, 0, TAU);
            ctx.fillStyle = big ? k.hl : tn.bg;
            ctx.fill();
            ctx.lineWidth = (big ? 5 : 4.5) * u;
            ctx.strokeStyle = k.look === 'arcade' ? k.navy : big ? tn.bg : k.hl;
            ctx.stroke();
        });
        // the highlighted point's value in a bubble
        if (hi >= 0 && hi < n) {
            const p = pts[hi], val = fmt(L, rows[hi].value);
            ctx.font = font(doc, 'heading', 800, fs * 1.02);
            const bw = ctx.measureText(val).width + fs * 1.3, bh = fs * 1.75;
            const bx = clamp(p[0] - bw / 2, x, x + w - bw), by = p[1] - 20 * u - bh;
            solid(ctx, k, u, k.btn, () => {
                rr(ctx, bx, by, bw, bh, k.look === 'pro' ? bh * 0.28 : bh / 2);
            }, { drop: 3, line: 4 });
            ctx.fillStyle = k.btn;
            ctx.beginPath();
            ctx.moveTo(p[0] - 9 * u, by + bh - 1);
            ctx.lineTo(p[0] + 9 * u, by + bh - 1);
            ctx.lineTo(p[0], by + bh + 9 * u);
            ctx.closePath();
            ctx.fill();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = k.btnInk;
            ctx.fillText(val, bx + bw / 2, by + bh / 2 + fs * 0.04);
        }
        // the labels under the points (every other one when they would touch)
        ctx.font = font(doc, 'body', 700, fs * 0.9);
        const widest = Math.max(...rows.map((r) => ctx.measureText(r.label).width));
        const every = Math.max(1, Math.ceil((widest + fs) / ((x1 - x0) / (n - 1))));
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        rows.forEach((r, i) => {
            if (i % every && i !== n - 1) return;
            say(ctx, tn, r.label, pts[i][0], y1 + fs * 1.05, fs * 0.9, tn.muted);
        });
    }
    CHARTS.line = (ctx, e, x, y, w, h) => lineChart(ctx, e, x, y, w, h, false);
    CHARTS.area = (ctx, e, x, y, w, h) => lineChart(ctx, e, x, y, w, h, true);

    function pieChart(ctx, e, x, y, w, h, donut) {
        const { k, L, u, tn, rows, doc } = e;
        const n = rows.length;
        const fs = e.fs;
        const total = rows.reduce((s, r) => s + Math.max(0, r.value), 0) || 1;
        const side = w > h * 1.15;
        const rowH = fs * 1.75;
        let d, cx, cy, lx, ly, lw, lcols;
        if (side) {
            d = Math.min(h, w * 0.5);
            cx = x + d / 2;
            cy = y + h / 2;
            lx = x + d + fs * 1.6;
            lw = x + w - lx;
            lcols = 1;
            ly = cy - (n * rowH) / 2;
        } else {
            lcols = n > 3 ? 2 : 1;
            const lrows = Math.ceil(n / lcols);
            d = Math.max(h * 0.3, Math.min(w * 0.72, h - lrows * rowH - fs * 1.1));
            cx = x + w / 2;
            cy = y + (h - (d + fs * 1.1 + lrows * rowH)) / 2 + d / 2;
            lx = x + (lcols === 1 ? w * 0.12 : 0);
            lw = lcols === 1 ? w * 0.76 : w;
            ly = cy + d / 2 + fs * 1.1;
        }
        const r = d / 2, inner = donut ? r * 0.62 : 0;
        let a = -Math.PI / 2;
        const seg = (a0, a1) => {
            ctx.beginPath();
            if (donut) {
                ctx.arc(cx, cy, r, a0, a1);
                ctx.arc(cx, cy, inner, a1, a0, true);
            } else {
                ctx.moveTo(cx, cy);
                ctx.arc(cx, cy, r, a0, a1);
            }
            ctx.closePath();
        };
        if (k.look === 'arcade') {
            ctx.beginPath();
            ctx.arc(cx, cy + 7 * u, r, 0, TAU);
            ctx.fillStyle = k.navy;
            ctx.fill();
        } else if (k.look !== 'glass') {
            ctx.save();
            ctx.shadowColor = 'rgba(20,22,41,.14)';
            ctx.shadowBlur = 30 * u;
            ctx.shadowOffsetY = 10 * u;
            ctx.beginPath();
            ctx.arc(cx, cy, r, 0, TAU);
            ctx.fillStyle = tn.bg;
            ctx.fill();
            ctx.restore();
        }
        rows.forEach((row, i) => {
            const sweep = (Math.max(0, row.value) / total) * TAU;
            seg(a, a + sweep);
            ctx.fillStyle = k.series[i % k.series.length];
            ctx.fill();
            ctx.lineWidth = (k.look === 'arcade' ? 4.5 : 5) * u;
            ctx.strokeStyle = k.look === 'arcade' ? k.navy : tn.bg;
            ctx.lineJoin = 'round';
            ctx.stroke();
            a += sweep;
        });
        if (donut) {
            const hi = hiOf(L, rows);
            const big = L.centre ? clean(L.centre) : rows[hi] ? (L.suffix === '%' || L.prefix ? fmt(L, rows[hi].value) : Math.round(rows[hi].value / total * 100) + '%') : '';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            const bpx = fitPx(ctx, doc, 'heading', 900, inner * 0.62, big, inner * 1.6);
            ctx.fillStyle = tn.ink;
            ctx.fillText(big, cx, cy - (L.centre ? 0 : inner * 0.12));
            if (!L.centre && rows[hi]) {
                const lpx = fitPx(ctx, doc, 'body', 700, Math.min(fs * 0.9, inner * 0.26), rows[hi].label, inner * 1.5);
                ctx.fillStyle = tn.muted;
                ctx.fillText(rows[hi].label, cx, cy + bpx * 0.5 + lpx * 0.2);
            }
        }
        // the legend
        const colW = lw / lcols;
        ctx.textBaseline = 'middle';
        rows.forEach((row, i) => {
            const c = i % lcols, rI = Math.floor(i / lcols);
            const rx = lx + c * colW, ry = ly + rI * rowH + rowH / 2;
            const sw = fs * 0.82;
            ctx.fillStyle = k.series[i % k.series.length];
            rr(ctx, rx, ry - sw / 2, sw, sw, sw * 0.3);
            ctx.fill();
            if (k.look === 'arcade') {
                ctx.lineWidth = 3 * u;
                ctx.strokeStyle = k.navy;
                ctx.stroke();
            }
            const val = fmt(L, row.value);
            ctx.font = font(doc, 'heading', 800, fs);
            const vw = ctx.measureText(val).width;
            ctx.textAlign = 'right';
            say(ctx, tn, val, rx + colW - (lcols > 1 ? fs * 0.8 : 0), ry, fs, tn.ink);
            ctx.textAlign = 'left';
            fitPx(ctx, doc, 'body', 600, fs * 0.95, row.label, colW - sw - fs * 1.6 - vw - (lcols > 1 ? fs * 0.8 : 0));
            say(ctx, tn, row.label, rx + sw + fs * 0.55, ry, fs, tn.muted);
        });
    }
    CHARTS.donut = (ctx, e, x, y, w, h) => pieChart(ctx, e, x, y, w, h, true);
    CHARTS.pie = (ctx, e, x, y, w, h) => pieChart(ctx, e, x, y, w, h, false);

    CHARTS.gauge = function (ctx, e, x, y, w, h) {
        const { k, L, u, tn, rows, doc } = e;
        const r0 = rows[0];
        const max = L.max ? num(L.max) : 100;
        const p = clamp(r0.value / max, 0, 1);
        const fs = e.fs;
        const labelH = r0.label ? fs * 2 : 0;
        const r = Math.min(w / 2, (h - labelH) * 0.9);
        const thick = r * 0.2;
        const cx = x + w / 2, cy = y + (h - (r + labelH + thick * 0.5)) / 2 + r;
        const ra = r - thick / 2;
        ctx.lineCap = 'round';
        ctx.beginPath();
        ctx.arc(cx, cy, ra, Math.PI, TAU);
        ctx.strokeStyle = tn.track;
        ctx.lineWidth = thick;
        ctx.stroke();
        if (p > 0) {
            if (k.look === 'arcade') {
                ctx.beginPath();
                ctx.arc(cx, cy, ra, Math.PI, Math.PI + Math.PI * p);
                ctx.strokeStyle = k.navy;
                ctx.lineWidth = thick + 10 * u;
                ctx.stroke();
            }
            ctx.beginPath();
            ctx.arc(cx, cy, ra, Math.PI, Math.PI + Math.PI * p);
            ctx.strokeStyle = hlPaint(ctx, k, cx - r, 0, cx + r, 0);
            ctx.lineWidth = thick;
            ctx.save();
            if (k.look === 'glass') {
                ctx.shadowColor = R.hexA(k.hl, 0.5);
                ctx.shadowBlur = 20 * u;
            }
            ctx.stroke();
            ctx.restore();
        }
        const val = fmt(L, r0.value);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'alphabetic';
        const vpx = fitPx(ctx, doc, 'heading', 900, r * 0.46, val, (r - thick) * 1.7);
        say(ctx, tn, val, cx, cy - r * 0.04, vpx, tn.ink);
        if (r0.label) {
            ctx.textBaseline = 'middle';
            const lpx = fitPx(ctx, doc, 'body', 700, fs, r0.label, w);
            say(ctx, tn, r0.label, cx, cy + thick * 0.5 + fs * 1.05, lpx, tn.muted);
        }
    };

    CHARTS.pictogram = function (ctx, e, x, y, w, h) {
        const { k, L, u, tn, rows, doc } = e;
        const total = Math.round(clamp(L.max ? num(L.max) : 10, 1, 100));
        const filled = Math.round(clamp(rows[0].value, 0, total));
        const cols = total <= 10 ? total : 10, lines = Math.ceil(total / cols);
        const labelH = rows[0].label ? e.fs * 2.1 : 0;
        const cell = Math.min(w / cols, (h - labelH) / (lines * 1.42));
        const sx = x + (w - cols * cell) / 2, sy = y + (h - (lines * cell * 1.42 + labelH)) / 2;
        for (let i = 0; i < total; i++) {
            const cx = sx + cell * (i % cols + 0.5), top = sy + Math.floor(i / cols) * cell * 1.42;
            const s = cell * 0.82, on = i < filled;
            const fill = on ? k.hl : tn.track;
            solid(ctx, k, u, fill, () => {
                ctx.beginPath();
                ctx.arc(cx, top + s * 0.22, s * 0.22, 0, TAU);
                ctx.moveTo(cx - s * 0.36, top + s * 1.12);
                rr(ctx, cx - s * 0.36, top + s * 0.52, s * 0.72, s * 0.66, s * 0.3);
                ctx.moveTo(cx + s * 0.22, top + s * 0.22);
                ctx.arc(cx, top + s * 0.22, s * 0.22, 0, TAU);
            }, { drop: on ? 3 : 0, line: 3, flat: !on });
        }
        if (rows[0].label) {
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            const lpx = fitPx(ctx, doc, 'body', 700, e.fs, rows[0].label, w);
            say(ctx, tn, rows[0].label, x + w / 2, y + h - (h - (lines * cell * 1.42 + labelH)) / 2 - labelH / 2 + e.fs * 0.2, lpx, tn.ink);
        }
    };

    CHARTS.funnel = function (ctx, e, x, y, w, h) {
        const { k, L, u, tn, rows, doc } = e;
        const n = rows.length;
        const gap = e.fs * 0.3;
        const sh = (h - gap * (n - 1)) / n;
        const narrow = 0.36;
        const widthAt = (yy) => w - w * (1 - narrow) * clamp((yy - y) / h, 0, 1);
        const cx = x + w / 2;
        rows.forEach((r, i) => {
            const y0 = y + i * (sh + gap), y1 = y0 + sh;
            const w0 = widthAt(y0), w1 = widthAt(y1);
            const col = mix(k.series[0], tn.bg, (i / Math.max(1, n)) * 0.6);
            solid(ctx, k, u, col, () => {
                ctx.beginPath();
                ctx.moveTo(cx - w0 / 2, y0);
                ctx.lineTo(cx + w0 / 2, y0);
                ctx.lineTo(cx + w1 / 2, y1);
                ctx.lineTo(cx - w1 / 2, y1);
                ctx.closePath();
            }, { drop: 0, line: 4 });
            const ink = luminance(col) > 0.62 ? (k.look === 'arcade' ? k.navy : k.panelInk) : '#ffffff';
            const val = fmt(L, r.value);
            ctx.textBaseline = 'middle';
            ctx.textAlign = 'center';
            const fs = Math.min(e.fs, sh * 0.36);
            ctx.font = font(doc, 'heading', 800, fs * 1.15);
            const vw = ctx.measureText(val).width;
            ctx.font = font(doc, 'body', 600, fs);
            const lw = ctx.measureText(r.label).width;
            const all = vw + fs * 0.7 + lw, room = w1 * 0.9;
            const f = all > room ? room / all : 1;
            const sx = cx - (all * f) / 2;
            ctx.textAlign = 'left';
            ctx.fillStyle = ink;
            ctx.font = font(doc, 'heading', 800, fs * 1.15 * f);
            ctx.fillText(val, sx, (y0 + y1) / 2);
            ctx.font = font(doc, 'body', 600, fs * f);
            ctx.fillText(r.label, sx + (vw + fs * 0.7) * f, (y0 + y1) / 2 + fs * 0.05);
        });
    };

    CHARTS.venn = function (ctx, e, x, y, w, h) {
        const { k, L, u, tn, rows, doc } = e;
        const n = clamp(rows.length, 2, 3);
        const r = n === 2 ? Math.min(w * 0.31, h * 0.48) : Math.min(w * 0.27, h * 0.33);
        const cx = x + w / 2, cy = y + h / 2 - (n === 3 ? r * 0.12 : 0);
        const centres = n === 2 ? [[cx - r * 0.6, cy], [cx + r * 0.6, cy]] : [[cx - r * 0.62, cy - r * 0.36], [cx + r * 0.62, cy - r * 0.36], [cx, cy + r * 0.66]];
        const pal = k.series.filter((c) => luminance(c) > 0.3); // see-through circles need light colours
        centres.forEach(([px, py], i) => {
            ctx.beginPath();
            ctx.arc(px, py, r, 0, TAU);
            ctx.fillStyle = R.hexA(pal[i % pal.length], k.dark ? 0.55 : 0.5);
            ctx.fill();
            ctx.lineWidth = (k.look === 'arcade' ? 5 : 3) * u;
            ctx.strokeStyle = k.look === 'arcade' ? k.navy : R.hexA(pal[i % pal.length], 0.9);
            ctx.stroke();
        });
        const mid = centres.reduce((a, c) => [a[0] + c[0] / n, a[1] + c[1] / n], [0, 0]);
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        centres.forEach(([px, py], i) => {
            const dx = px - mid[0], dy = py - mid[1], dl = Math.hypot(dx, dy) || 1;
            const lx = px + dx / dl * r * 0.42, ly = py + dy / dl * r * 0.42;
            const label = rows[i] ? rows[i].label : '';
            const words = label.split(' ');
            const two = words.length > 1 && label.length > 12;
            const lines = two ? [words.slice(0, Math.ceil(words.length / 2)).join(' '), words.slice(Math.ceil(words.length / 2)).join(' ')] : [label];
            const px2 = Math.min(...lines.map((l) => fitPx(ctx, doc, 'heading', 800, e.fs * 1.05, l, r * 1.05)));
            ctx.font = font(doc, 'heading', 800, px2);
            lines.forEach((l, j) => say(ctx, tn, l, lx, ly + (j - (lines.length - 1) / 2) * px2 * 1.15, px2, tn.ink));
        });
        if (L.centre) {
            const txt = clean(D._.fillIn(doc, L.centre));
            ctx.font = font(doc, 'heading', 800, e.fs * 0.85);
            const tw = ctx.measureText(txt).width, bh = e.fs * 1.7, bw = tw + e.fs * 1.2;
            solid(ctx, k, u, k.btn, () => rr(ctx, mid[0] - bw / 2, mid[1] - bh / 2, bw, bh, bh / 2), { drop: 3, line: 4 });
            ctx.fillStyle = k.btnInk;
            ctx.fillText(txt, mid[0], mid[1] + e.fs * 0.04);
        }
    };

    D.blocks.chart = {
        measure(ctx, doc, L, W, H, u, y) {
            const box = { x: L.x * W, y, w: L.w * W, h: (L.h || 0.35) * H };
            // bars need only so much room: a few rows should not stretch over a tall card
            if (L.chart === 'bar' || L.chart === 'progress' || !L.chart) {
                const n = Math.max(1, rowsOf(L).length), fs = (Number(L.size) || 30) * u;
                const row = fs * (1.3 + 0.32 + (L.chart === 'progress' ? 0.72 : 1.05));
                box.natural = n * row + (n - 1) * fs * 1.9 + (L.card !== false ? (L.pad === undefined ? 46 : Number(L.pad)) * u * 2 : 0) + fs * 0.8;
            }
            return box;
        },
        draw(ctx, doc, L, b, u) {
            const k = kitOf(doc);
            const card = L.card !== false;
            let { x, y, w, h } = b;
            if (L.rot) {
                ctx.translate(x + w / 2, y + h / 2);
                ctx.rotate(L.rot * Math.PI / 180);
                ctx.translate(-(x + w / 2), -(y + h / 2));
            }
            if (card) {
                drawPanel(ctx, doc, { tone: L.tone, radius: L.radius }, b, u);
                const p = (L.pad === undefined ? 46 : Number(L.pad)) * u;
                x += p;
                y += p;
                w -= p * 2;
                h -= p * 2;
            }
            const rows = rowsOf(L);
            if (!rows.length || w <= 4 || h <= 4) return;
            ctx.save();
            (CHARTS[L.chart] || CHARTS.bar)(ctx, { doc, k, L, u, fs: (Number(L.size) || 30) * u, tn: tones(k, card), rows }, x, y, w, h);
            ctx.restore();
        },
    };
    D.CHART_KINDS = [['bar', 'Bars'], ['column', 'Columns'], ['line', 'Line'], ['area', 'Area'], ['donut', 'Donut'], ['pie', 'Pie'], ['progress', 'Progress bars'], ['gauge', 'Gauge (one %)'], ['pictogram', 'People (x in 10)'], ['funnel', 'Funnel'], ['venn', 'Venn (2 or 3 circles)']];

    // ------------------------------------------------------------------
    // Table
    // ------------------------------------------------------------------

    const YES = /^(✓|✔|✅|yes|oo)$/i, NO = /^(✕|✗|✖|×|❌|no|hindi)$/i;

    D.blocks.table = {
        measure(ctx, doc, L, W, H, u, y) {
            const card = L.card !== false;
            const rows = (Array.isArray(L.rows) ? L.rows : []).map((r) => (Array.isArray(r) ? r : String(r).split('|')).map((c) => String(c === undefined || c === null ? '' : c).trim()));
            const cols = Math.max(1, ...rows.map((r) => r.length));
            const x = L.x * W, w = L.w * W;
            const pad = card ? (L.pad === undefined ? 26 : Number(L.pad)) * u : 0;
            let fs = (Number(L.size) || 30) * u;
            const head = L.header !== false && rows.length > 1;
            const nat = new Array(cols).fill(fs * 2);
            rows.forEach((r, ri) => r.forEach((c, ci) => {
                ctx.font = font(doc, ri === 0 && head ? 'heading' : 'body', ri === 0 && head ? 800 : ci === 0 ? 700 : 600, fs);
                nat[ci] = Math.max(nat[ci], ctx.measureText(clean(c)).width + fs * 1.6);
            }));
            const inner = w - pad * 2;
            const sum = nat.reduce((a, v) => a + v, 0);
            if (sum > inner) fs *= Math.max(0.55, inner / sum);
            const widths = nat.map((v) => (v / sum) * inner);
            // `lh` (the inspector's row height, 1.2 = as always) makes the rows taller or shorter
            const rowF = Number(L.lh) ? clamp(Number(L.lh), 0.5, 3) / 1.2 : 1;
            const rowH = fs * 2.15 * rowF, headH = head ? fs * 2.3 * rowF : 0;
            const h = pad * 2 + headH + Math.max(0, rows.length - (head ? 1 : 0)) * rowH;
            return { x, y, w, h, rows, widths, fs, rowH, headH, head, pad, cols };
        },
        draw(ctx, doc, L, b, u) {
            const k = kitOf(doc);
            const card = L.card !== false;
            const tn = tones(k, card);
            if (card) drawPanel(ctx, doc, { tone: L.tone, radius: L.radius }, b, u);
            const x0 = b.x + b.pad, w0 = b.w - b.pad * 2;
            let yy = b.y + b.pad;
            const colX = [];
            b.widths.reduce((acc, wd) => {
                colX.push(acc);
                return acc + wd;
            }, x0);
            const rad = Math.min(k.radius * u * 0.55, (b.headH || b.rowH) / 2);
            const hiCol = L.hiCol === undefined || L.hiCol === '' || L.hiCol === null ? -1 : Number(L.hiCol);
            const hiRow = L.hiRow === undefined || L.hiRow === '' || L.hiRow === null ? -1 : Number(L.hiRow);
            if (hiCol >= 0 && hiCol < b.cols) {
                ctx.fillStyle = R.hexA(k.look === 'arcade' ? k.btn : k.hl, k.dark ? 0.18 : 0.13);
                rr(ctx, colX[hiCol], yy, b.widths[hiCol], b.h - b.pad * 2, rad);
                ctx.fill();
            }
            const fs = b.fs;
            const cell = (txt, ci, cy, isHead, bold) => {
                const t = clean(txt);
                const align = (Array.isArray(L.aligns) && L.aligns[ci]) || (ci === 0 ? 'left' : 'center');
                const cx = align === 'left' ? colX[ci] + fs * 0.8 : align === 'right' ? colX[ci] + b.widths[ci] - fs * 0.8 : colX[ci] + b.widths[ci] / 2;
                ctx.textAlign = align;
                ctx.textBaseline = 'middle';
                let fill = isHead ? k.btnInk : tn.ink, weight = isHead ? 800 : ci === 0 ? 700 : 600, which = isHead ? 'heading' : 'body', px = fs;
                if (!isHead && YES.test(t)) {
                    fill = k.ok;
                    weight = 900;
                    which = 'heading';
                    px = fs * 1.12;
                } else if (!isHead && NO.test(t)) {
                    fill = k.no;
                    weight = 900;
                    which = 'heading';
                    px = fs * 1.12;
                } else if (!isHead && (/^\*.*\*$/.test(String(txt)) || ci === hiCol || bold)) {
                    weight = 800;
                    if (/^\*.*\*$/.test(String(txt)) || ci === hiCol) fill = tn.hiInk;
                }
                const maxW = b.widths[ci] - fs * 1.2;
                ctx.font = font(doc, which, weight, px);
                if (isHead && k.look === 'arcade') {
                    ctx.lineJoin = 'round';
                    ctx.lineWidth = px * 0.16;
                    ctx.strokeStyle = k.navy;
                    ctx.strokeText(t, cx, cy, maxW);
                    fill = '#ffffff';
                }
                ctx.fillStyle = fill;
                ctx.fillText(t, cx, cy, maxW);
            };
            let ri0 = 0;
            if (b.head) {
                solid(ctx, k, u, k.look === 'arcade' ? k.btn : k.btn, () => rr(ctx, x0, yy, w0, b.headH, rad), { drop: 4, line: 4 });
                b.rows[0].forEach((c, ci) => cell(c, ci, yy + b.headH / 2 + fs * 0.04, true));
                yy += b.headH;
                ri0 = 1;
            }
            for (let ri = ri0; ri < b.rows.length; ri++) {
                const n = ri - ri0;
                if (n === hiRow) {
                    ctx.fillStyle = R.hexA(k.look === 'arcade' ? k.btn : k.hl, k.dark ? 0.24 : 0.18);
                    rr(ctx, x0, yy, w0, b.rowH, rad * 0.7);
                    ctx.fill();
                } else if (n % 2 === 1) {
                    ctx.fillStyle = card ? tn.track : R.hexA(k.dark ? '#ffffff' : '#000000', 0.05);
                    rr(ctx, x0, yy, w0, b.rowH, rad * 0.7);
                    ctx.fill();
                }
                b.rows[ri].forEach((c, ci) => cell(c, ci, yy + b.rowH / 2 + fs * 0.04, false, n === hiRow));
                yy += b.rowH;
            }
        },
    };

    // ------------------------------------------------------------------
    // List (tips, steps, checklists, agendas, quizzes, tags)
    // ------------------------------------------------------------------

    const MARKS = { check: '✓', cross: '✕', star: '★', arrow: '→' };
    function itemsOf(L) {
        return (Array.isArray(L.items) ? L.items : String(L.items || '').split('\n')).map((s) => String(s).trim()).filter(Boolean);
    }

    function chipsLayout(ctx, doc, L, W, u, y, items) {
        const x = L.x * W, w = L.w * W;
        const fs = (Number(L.size) || 30) * u;
        const h1 = fs * 2.1, padX = fs * 0.95, gap = fs * 0.5;
        ctx.font = font(doc, 'body', 700, fs);
        const chips = items.map((t) => ({ t: clean(D._.fillIn(doc, t)), w: 0 }));
        chips.forEach((c) => (c.w = Math.min(w, ctx.measureText(c.t).width + padX * 2)));
        const lines = [[]];
        let lw = 0;
        chips.forEach((c) => {
            if (lines[lines.length - 1].length && lw + gap + c.w > w) {
                lines.push([]);
                lw = 0;
            }
            lw += (lines[lines.length - 1].length ? gap : 0) + c.w;
            lines[lines.length - 1].push(c);
        });
        lines.forEach((line, li) => {
            const tot = line.reduce((s, c, i) => s + c.w + (i ? gap : 0), 0);
            let cx = x + (L.align === 'center' ? (w - tot) / 2 : L.align === 'right' ? w - tot : 0);
            line.forEach((c) => {
                c.x = cx;
                c.y = y + li * (h1 + gap);
                cx += c.w + gap;
            });
        });
        return { x, y, w, h: lines.length * h1 + (lines.length - 1) * gap, chips, chipH: h1, fs, style: 'chips' };
    }

    D.blocks.list = {
        measure(ctx, doc, L, W, H, u, y) {
            const items = itemsOf(L);
            const style = L.style || 'plain';
            if (style === 'chips') return chipsLayout(ctx, doc, L, W, u, y, items);
            const x = L.x * W, w = L.w * W;
            const fs = (Number(L.size) || 38) * u;
            const onCard = style === 'cards' || style === 'card';
            const cols = clamp(Number(L.cols) || 1, 1, 3);
            const marker = L.marker || 'number';
            const pad = style === 'cards' ? (L.pad === undefined ? fs * 0.8 : Number(L.pad) * u) : 0;
            const outer = style === 'card' ? (L.pad === undefined ? fs * 1.15 : Number(L.pad) * u) : 0;
            const gapY = L.gap !== undefined ? Number(L.gap) * u : style === 'cards' ? fs * 0.48 : style === 'card' ? fs * 1.25 : fs * 0.8;
            const gapX = fs * 0.6;
            const ix0 = x + outer, iw = w - outer * 2;
            const colW = (iw - gapX * (cols - 1)) / cols;
            const badgePx = fs * (Number(L.markerScale) || 0.74);
            const small = marker === 'bullet' || marker === 'dot';
            const mSize = marker === 'none' ? 0 : small ? fs * 0.62 : badgePx * 2;
            const mGap = marker === 'none' ? 0 : small ? fs * 0.55 : fs * 0.55;
            const lineH = fs * 1.22;
            const out = [];
            let rowTop = y + outer, rowH = 0;
            items.forEach((raw, i) => {
                const col = i % cols;
                if (col === 0 && i > 0) {
                    rowTop += rowH + gapY;
                    rowH = 0;
                }
                const cx0 = ix0 + col * (colW + gapX);
                let text = raw, icon = null;
                if (marker === 'emoji') {
                    const m = /^(\S+)\s+([\s\S]*)$/.exec(raw);
                    if (m) {
                        icon = m[1];
                        text = m[2];
                    }
                }
                const parts = text.split(/\s+[—|]\s+/);
                const title = parts[0], desc = parts.slice(1).join(' — ');
                const tx = cx0 + pad + mSize + mGap, tw = Math.max(10, colW - pad * 2 - mSize - mGap);
                const centred = L.align === 'center' && marker === 'none';
                const TL = { type: 'text', text: title, x: tx / W, w: tw / W, size: fs / u, weight: desc ? (Number(L.weight) || 800) : (Number(L.weight) || 600), font: desc ? 'heading' : (L.font || 'body'), color: L.color || (onCard ? 'k.panelInk' : 'k.ink'), hl: 'k.hl', lh: Number(L.lh) || 1.22, align: centred ? 'center' : 'left' };
                const top = rowTop + pad;
                const t1 = layoutText(ctx, doc, TL, W, H, u, top + Math.max(0, (mSize - lineH) / 2));
                let DL = null, t2 = null;
                if (desc) {
                    const ds = Number(L.descScale) || 0.8;
                    // the words under a title keep a little more room than the title (1.22 → 1.3 unless set)
                    DL = { type: 'text', text: desc, x: TL.x, w: TL.w, size: (fs * ds) / u, weight: 500, font: 'body', color: onCard ? 'k.panelMuted' : 'k.muted', hl: 'k.hl', lh: Number(L.lh) ? Number(L.lh) + 0.08 : 1.3, align: TL.align };
                    t2 = layoutText(ctx, doc, DL, W, H, u, t1.y + t1.h + fs * Math.min(0.2, ds * 0.25));
                }
                const bottom = t2 ? t2.y + t2.h : t1.y + t1.h;
                const ih = Math.max(mSize, bottom - top) + pad * 2;
                out.push({ i, row: Math.floor(i / cols), icon, mx: cx0 + pad, my: top + Math.max(0, (lineH - mSize) / 2), mSize, badgePx, TL, t1, DL, t2, card: { x: cx0, y: rowTop, w: colW, h: ih } });
                rowH = Math.max(rowH, ih);
            });
            if (style === 'cards' && cols > 1) {
                const tallest = {};
                out.forEach((o) => (tallest[o.row] = Math.max(tallest[o.row] || 0, o.card.h)));
                out.forEach((o) => (o.card.h = tallest[o.row]));
            }
            const h = items.length ? rowTop + rowH - y + outer : fs;
            return { x, y, w, h, items: out, style, marker, fs, onCard, gapY, outer };
        },
        draw(ctx, doc, L, b, u) {
            const k = kitOf(doc);
            if (b.style === 'chips') {
                b.chips.forEach((c) => {
                    const r = k.look === 'pro' ? b.chipH * 0.28 : k.look === 'arcade' ? b.chipH * 0.3 : k.look === 'facets' ? b.chipH * 0.22 : b.chipH / 2;
                    const fill = k.look === 'glass' || k.look === 'facets' ? R.hexA(k.labelBg, 0.92) : k.look === 'pro' ? '#f3f4f9' : k.look === 'arcade' ? '#ffffff' : k.labelBg;
                    solid(ctx, k, u, fill, () => rr(ctx, c.x, c.y, c.w, b.chipH, r), { drop: 4, line: 4 });
                    if (k.look === 'glass' || k.look === 'pop' || k.look === 'pro' || k.look === 'facets') {
                        ctx.lineWidth = (k.look === 'pop' ? 3 : 2) * u;
                        ctx.strokeStyle = k.look === 'pro' ? k.line : k.labelLine;
                        rr(ctx, c.x + u, c.y + u, c.w - 2 * u, b.chipH - 2 * u, r);
                        ctx.stroke();
                    }
                    ctx.font = font(doc, 'body', 700, b.fs);
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    ctx.fillStyle = k.look === 'glass' || k.look === 'pop' || k.look === 'facets' ? k.labelInk : k.look === 'arcade' ? k.navy : k.panelInk;
                    ctx.fillText(c.t, c.x + c.w / 2, c.y + b.chipH / 2 + b.fs * 0.04, c.w - b.fs);
                });
                return;
            }
            const tn = tones(k, b.onCard);
            if (b.style === 'card') drawPanel(ctx, doc, { tone: L.tone, radius: L.radius }, b, u);
            if (b.style === 'timeline' && b.items.length > 1) {
                const a = b.items[0], z = b.items[b.items.length - 1];
                ctx.fillStyle = tn.track;
                ctx.fillRect(a.mx + a.mSize / 2 - 2.5 * u, a.my + a.mSize / 2, 5 * u, z.my - a.my);
            }
            b.items.forEach((it, n) => {
                if (b.style === 'cards') drawPanel(ctx, doc, { tone: Number(L.hiItem) === n && L.hiItem !== undefined && L.hiItem !== '' ? 'hl' : L.tone }, it.card, u);
                if (b.style === 'card' && n > 0 && it.card.x === b.items[0].card.x) {
                    ctx.fillStyle = k.dark ? 'rgba(255,255,255,.12)' : k.line;
                    ctx.fillRect(b.x + b.outer, it.card.y - b.gapY / 2 - u, b.w - b.outer * 2, 2 * u);
                }
                marker(ctx, doc, L, k, tn, it, u, b.marker);
                drawText(ctx, doc, it.TL, it.t1, u);
                if (it.t2) drawText(ctx, doc, it.DL, it.t2, u);
            });
        },
    };

    function marker(ctx, doc, L, k, tn, it, u, kind) {
        if (kind === 'none' || !it.mSize) return;
        const cx = it.mx + it.mSize / 2, cy = it.my + it.mSize / 2;
        if (kind === 'bullet') {
            solid(ctx, k, u, k.hl, () => {
                ctx.beginPath();
                ctx.arc(cx, cy, it.mSize * 0.3, 0, TAU);
            }, { drop: 2, line: 3 });
            return;
        }
        if (kind === 'dot') {
            ctx.beginPath();
            ctx.arc(cx, cy, it.mSize / 2, 0, TAU);
            ctx.fillStyle = tn.bg;
            ctx.fill();
            ctx.lineWidth = 5 * u;
            ctx.strokeStyle = k.look === 'arcade' ? k.navy : k.hl;
            ctx.stroke();
            ctx.beginPath();
            ctx.arc(cx, cy, it.mSize * 0.24, 0, TAU);
            ctx.fillStyle = k.hl;
            ctx.fill();
            return;
        }
        const text = kind === 'number' ? String(it.i + (Number(L.start) || 1)) : kind === 'letter' ? 'ABCDEFGHIJ'.charAt(it.i) : kind === 'emoji' ? (it.icon || '•') : MARKS[kind] || '•';
        const fake = { kind: 'badge', tone: kind === 'check' ? 'ok' : kind === 'cross' ? 'no' : L.tone, font: 'heading' };
        const sp = chipSpec(doc, fake, k, it.badgePx);
        // an emoji sits in the badge bigger than a letter would
        const glyph = kind === 'emoji' && !/^[A-Za-z0-9]{1,3}$/.test(text);
        ctx.save();
        drawChip(ctx, doc, fake, { chip: true, sp, size: it.badgePx, text: glyph ? '' : text, tw: 0, x: it.mx, y: it.my, w: sp.h, h: sp.h }, k, u);
        if (glyph) {
            ctx.font = Math.round(sp.h * 0.54) + 'px "Segoe UI Emoji", "Apple Color Emoji", "Noto Color Emoji", sans-serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = tn.ink;
            ctx.fillText(text, it.mx + sp.h / 2, it.my + sp.h / 2 + sp.h * 0.04);
        }
        ctx.restore();
    }
    D.LIST_MARKERS = [['number', '1 2 3'], ['check', '✓ Checks'], ['cross', '✕ Crosses'], ['letter', 'A B C'], ['star', '★ Stars'], ['arrow', '→ Arrows'], ['emoji', 'Emoji (first thing on each line)'], ['bullet', '• Dots'], ['dot', 'Timeline dots'], ['none', 'None']];
    D.LIST_STYLES = [['plain', 'On the page'], ['cards', 'A card each'], ['card', 'One card'], ['timeline', 'Timeline'], ['chips', 'Tags (pills)']];

    // ------------------------------------------------------------------
    // Calendar
    // ------------------------------------------------------------------

    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    D.MONTHS = MONTHS;

    D.blocks.calendar = {
        measure(ctx, doc, L, W, H, u, y) {
            const card = L.card !== false;
            const fs = (Number(L.size) || 30) * u;
            const x = L.x * W, w = L.w * W;
            const pad = card ? (L.pad === undefined ? fs * 1.15 : Number(L.pad) * u) : 0;
            const now = new Date();
            const year = Number(L.year) || now.getFullYear(), month = clamp(Number(L.month) || now.getMonth() + 1, 1, 12);
            const start = Number(L.start) === 1 ? 1 : 0;
            const lead = (new Date(year, month - 1, 1).getDay() - start + 7) % 7;
            const days = new Date(year, month, 0).getDate();
            const weeks = Math.ceil((lead + days) / 7);
            const cell = (w - pad * 2) / 7;
            const cellH = Math.min(cell, fs * 2.5);
            const titleH = L.title === false ? 0 : fs * 2.5;
            const wkH = fs * 1.8;
            return { x, y, w, h: pad * 2 + titleH + wkH + weeks * cellH, year, month, start, lead, days, weeks, cell, cellH, titleH, wkH, pad, fs, card };
        },
        draw(ctx, doc, L, b, u) {
            const k = kitOf(doc);
            const tn = tones(k, b.card);
            if (b.card) drawPanel(ctx, doc, { tone: L.tone, radius: L.radius }, b, u);
            const x0 = b.x + b.pad, fs = b.fs;
            let yy = b.y + b.pad;
            ctx.textBaseline = 'middle';
            if (b.titleH) {
                ctx.textAlign = 'left';
                ctx.font = font(doc, 'heading', 900, fs * 1.35);
                say(ctx, tn, MONTHS[b.month - 1] + ' ' + b.year, x0 + b.cell * 0.18, yy + b.titleH * 0.4, fs * 1.35, tn.ink);
                yy += b.titleH;
            }
            const names = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
            ctx.textAlign = 'center';
            for (let c = 0; c < 7; c++) {
                const d = (c + b.start) % 7;
                ctx.font = font(doc, 'body', 800, fs * 0.82);
                say(ctx, tn, names[d], x0 + b.cell * (c + 0.5), yy + b.wkH / 2, fs * 0.82, d === 0 ? k.no : tn.muted);
            }
            yy += b.wkH;
            const marks = new Set(String(L.marks || '').split(/[^0-9]+/).map(Number).filter((n) => n >= 1 && n <= b.days));
            for (let d = 1; d <= b.days; d++) {
                const idx = b.lead + d - 1, c = idx % 7, row = Math.floor(idx / 7);
                const cx = x0 + b.cell * (c + 0.5), cy = yy + b.cellH * (row + 0.5);
                const sunday = (c + b.start) % 7 === 0;
                if (marks.has(d)) {
                    const r = Math.min(b.cell, b.cellH) * 0.42;
                    solid(ctx, k, u, k.btn, () => {
                        ctx.beginPath();
                        ctx.arc(cx, cy, r, 0, TAU);
                    }, { drop: 3, line: 4 });
                    ctx.font = font(doc, 'heading', 800, fs);
                    ctx.fillStyle = k.btnInk;
                    ctx.fillText(String(d), cx, cy + fs * 0.05);
                } else {
                    ctx.font = font(doc, 'body', 600, fs * 0.95);
                    say(ctx, tn, String(d), cx, cy + fs * 0.05, fs * 0.95, sunday ? mix(k.no, tn.bg, 0.15) : tn.ink);
                }
            }
        },
    };

    // ------------------------------------------------------------------
    // Decorations for celebrations
    // ------------------------------------------------------------------

    function seeded(str) {
        let s = 2166136261;
        for (const ch of String(str)) s = Math.imul(s ^ ch.charCodeAt(0), 16777619) >>> 0;
        return () => {
            s = (s + 0x6d2b79f5) >>> 0;
            let t = s;
            t = Math.imul(t ^ (t >>> 15), t | 1);
            t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }
    function setup(doc, L) {
        const k = kitOf(doc);
        const cols = Array.isArray(L.colors) && L.colors.length && !L.brandColors ? L.colors : k.deco;
        return { k, cols, rnd: seeded(L.id || L.deco || 'deco') };
    }
    /** Fills a path; the game's look gives it a navy outline. */
    function fillOut(ctx, k, u, fill, path, lw) {
        if (k.look === 'arcade') {
            path();
            ctx.lineJoin = 'round';
            ctx.lineWidth = (lw || 4) * 2 * u;
            ctx.strokeStyle = k.navy;
            ctx.stroke();
        }
        path();
        ctx.fillStyle = fill;
        ctx.fill();
    }
    function glowAt(ctx, x, y, r, col, a) {
        const g = ctx.createRadialGradient(x, y, 0, x, y, r);
        g.addColorStop(0, R.hexA(col, a));
        g.addColorStop(1, R.hexA(col, 0));
        ctx.fillStyle = g;
        ctx.fillRect(x - r, y - r, r * 2, r * 2);
    }
    function heartPath(ctx, cx, cy, s) {
        const x = cx - s / 2, y = cy - s / 2, w = s, h = s * 0.92;
        ctx.beginPath();
        ctx.moveTo(x + w / 2, y + h * 0.28);
        ctx.bezierCurveTo(x + w * 0.5, y, x, y, x, y + h * 0.32);
        ctx.bezierCurveTo(x, y + h * 0.6, x + w * 0.3, y + h * 0.78, x + w / 2, y + h);
        ctx.bezierCurveTo(x + w * 0.7, y + h * 0.78, x + w, y + h * 0.6, x + w, y + h * 0.32);
        ctx.bezierCurveTo(x + w, y, x + w * 0.5, y, x + w / 2, y + h * 0.28);
        ctx.closePath();
    }
    /** Spots spread over a box, kept apart (fx, fy in 0..1, size in 0..1). */
    function spread(rnd, n, minGap) {
        const spots = [];
        for (let i = 0; i < n; i++) {
            let best = null, bestD = -1;
            for (let t = 0; t < 14; t++) {
                const p = [rnd(), rnd(), rnd()];
                const d = spots.reduce((m, q) => Math.min(m, Math.hypot(p[0] - q[0], p[1] - q[1])), 9);
                if (d > bestD) {
                    best = p;
                    bestD = d;
                }
                if (d > minGap) break;
            }
            spots.push(best);
        }
        return spots;
    }

    D.motifs.confetti = function (ctx, doc, L, b, u) {
        const { k, cols, rnd } = setup(doc, L);
        const n = Math.round(clamp((b.w * b.h) / (u * u) / 5200, 12, 90));
        for (let i = 0; i < n; i++) {
            const px = b.x + rnd() * b.w, py = b.y + rnd() * b.h, col = cols[i % cols.length], kind = rnd();
            ctx.save();
            ctx.translate(px, py);
            ctx.rotate(rnd() * Math.PI);
            if (kind < 0.5) {
                const w = (10 + rnd() * 8) * u, h = (22 + rnd() * 14) * u;
                fillOut(ctx, k, u, col, () => rr(ctx, -w / 2, -h / 2, w, h, 3 * u), 2);
            } else if (kind < 0.8) {
                const r = (6 + rnd() * 5) * u;
                fillOut(ctx, k, u, col, () => {
                    ctx.beginPath();
                    ctx.arc(0, 0, r, 0, TAU);
                }, 2);
            } else {
                ctx.lineCap = 'round';
                ctx.lineJoin = 'round';
                const zig = () => {
                    ctx.beginPath();
                    ctx.moveTo(-20 * u, 0);
                    for (let j = 1; j <= 4; j++) ctx.lineTo(-20 * u + j * 10 * u, j % 2 ? -7 * u : 7 * u);
                };
                if (k.look === 'arcade') {
                    zig();
                    ctx.lineWidth = 12 * u;
                    ctx.strokeStyle = k.navy;
                    ctx.stroke();
                }
                zig();
                ctx.lineWidth = 6 * u;
                ctx.strokeStyle = col;
                ctx.stroke();
            }
            ctx.restore();
        }
    };

    D.motifs.fireworks = function (ctx, doc, L, b, u) {
        const { k, cols, rnd } = setup(doc, L);
        const m = Math.min(b.w * 0.5, b.h);
        const bursts = b.w > b.h * 1.4 ? [[0.2, 0.42, 0.42], [0.55, 0.3, 0.5], [0.85, 0.55, 0.36]] : [[0.3, 0.32, 0.5], [0.72, 0.28, 0.42], [0.58, 0.74, 0.3]];
        bursts.forEach(([fx, fy, fr], bi) => {
            const cx = b.x + b.w * fx, cy = b.y + b.h * fy, r = m * fr;
            const c1 = cols[bi % cols.length], c2 = cols[(bi + 1) % cols.length];
            if (k.dark) glowAt(ctx, cx, cy, r * 1.1, c1, 0.25);
            const rays = 16, rot = rnd() * TAU;
            ctx.lineCap = 'round';
            for (let i = 0; i < rays; i++) {
                const a = rot + (i / rays) * TAU, long = i % 2 ? 0.78 : 1;
                const x0 = cx + Math.cos(a) * r * 0.32, y0 = cy + Math.sin(a) * r * 0.32;
                const x1 = cx + Math.cos(a) * r * long, y1 = cy + Math.sin(a) * r * long;
                if (k.look === 'arcade') {
                    ctx.beginPath();
                    ctx.moveTo(x0, y0);
                    ctx.lineTo(x1, y1);
                    ctx.lineWidth = 11 * u;
                    ctx.strokeStyle = k.navy;
                    ctx.stroke();
                }
                ctx.beginPath();
                ctx.moveTo(x0, y0);
                ctx.lineTo(x1, y1);
                ctx.lineWidth = 5 * u;
                ctx.strokeStyle = i % 2 ? c2 : c1;
                ctx.stroke();
                ctx.beginPath();
                ctx.arc(cx + Math.cos(a) * r * (long + 0.1), cy + Math.sin(a) * r * (long + 0.1), 5 * u, 0, TAU);
                ctx.fillStyle = i % 2 ? c1 : c2;
                ctx.fill();
            }
        });
        for (let i = 0; i < 6; i++) sparkle(ctx, k, b.x + rnd() * b.w, b.y + rnd() * b.h, (8 + rnd() * 10) * u, cols[i % cols.length], u);
    };

    function parol(ctx, k, u, cx, cy, R0, cols, dark) {
        if (dark) glowAt(ctx, cx, cy, R0 * 2.1, cols[1] || cols[0], 0.32);
        // the tails
        ctx.lineCap = 'round';
        [-1, 1].forEach((side) => {
            const sx = cx + side * R0 * 0.32, sy = cy + R0 * 0.8;
            const path = () => {
                ctx.beginPath();
                ctx.moveTo(sx, sy);
                ctx.bezierCurveTo(sx + side * R0 * 0.2, sy + R0 * 0.5, sx - side * R0 * 0.1, sy + R0 * 0.9, sx + side * R0 * 0.12, sy + R0 * 1.35);
            };
            if (k.look === 'arcade') {
                path();
                ctx.lineWidth = R0 * 0.09 + 6 * u;
                ctx.strokeStyle = k.navy;
                ctx.stroke();
            }
            path();
            ctx.lineWidth = R0 * 0.09;
            ctx.strokeStyle = cols[1] || cols[0];
            ctx.stroke();
            for (let j = 1; j <= 3; j++) {
                const t = j / 3.4;
                fillOut(ctx, k, u, cols[2] || cols[0], () => {
                    ctx.beginPath();
                    ctx.arc(sx + side * R0 * 0.06 * Math.sin(t * 6), sy + R0 * 1.35 * t, R0 * 0.07, 0, TAU);
                }, 2);
            }
        });
        // the ring and the star
        const ring = () => {
            ctx.beginPath();
            ctx.arc(cx, cy, R0, 0, TAU);
        };
        if (k.look === 'arcade') {
            ring();
            ctx.lineWidth = R0 * 0.1 + 8 * u;
            ctx.strokeStyle = k.navy;
            ctx.stroke();
        }
        ring();
        ctx.lineWidth = R0 * 0.1;
        ctx.strokeStyle = cols[2] || cols[1] || cols[0];
        ctx.stroke();
        fillOut(ctx, k, u, cols[0], () => starPath(ctx, cx, cy, R0 * 0.94, R0 * 0.42), 3);
        fillOut(ctx, k, u, cols[1] || '#ffffff', () => starPath(ctx, cx, cy, R0 * 0.5, R0 * 0.23), 2);
        ctx.beginPath();
        ctx.arc(cx, cy, R0 * 0.1, 0, TAU);
        ctx.fillStyle = '#ffffff';
        ctx.fill();
    }
    D.motifs.parol = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const R0 = Math.min(b.w * 0.36, b.h * 0.33);
        parol(ctx, k, u, b.x + b.w / 2, b.y + R0 * 1.12, R0, cols, true);
        if (b.w > b.h * 1.5) {
            const r2 = R0 * 0.48;
            parol(ctx, k, u, b.x + b.w * 0.14, b.y + r2 * 1.3, r2, [cols[1] || cols[0], cols[0], cols[2] || cols[0]], k.dark);
            parol(ctx, k, u, b.x + b.w * 0.86, b.y + r2 * 1.3, r2, [cols[2] || cols[0], cols[1] || cols[0], cols[0]], k.dark);
        }
    };

    D.motifs.banderitas = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        [0, 1].forEach((row) => {
            const y0 = b.y + b.h * (row ? 0.16 : 0.04), sag = b.h * (row ? 0.34 : 0.22);
            const count = Math.max(5, Math.round(b.w / ((row ? 64 : 76) * u)));
            const fw = (b.w / count) * 0.84, fh = Math.min(b.h * (row ? 0.4 : 0.46), fw * 1.25);
            const yAt = (t) => y0 + sag * Math.sin(Math.PI * t);
            ctx.beginPath();
            for (let i = 0; i <= 40; i++) {
                const t = i / 40;
                if (i) ctx.lineTo(b.x + b.w * t, yAt(t));
                else ctx.moveTo(b.x, yAt(0));
            }
            ctx.lineWidth = 3 * u;
            ctx.strokeStyle = k.dark ? 'rgba(255,255,255,.45)' : 'rgba(30,30,40,.45)';
            ctx.stroke();
            for (let j = 0; j < count; j++) {
                const t = (j + (row ? 0 : 0.5)) / count;
                if (t <= 0 || t >= 1) continue;
                const px = b.x + b.w * t, py = yAt(t);
                const slope = (yAt(t + 0.001) - yAt(t - 0.001)) / (b.w * 0.002);
                const col = cols[(j + row) % cols.length];
                fillOut(ctx, k, u, col, () => {
                    ctx.beginPath();
                    ctx.moveTo(px - fw / 2, py - slope * fw / 2);
                    ctx.lineTo(px + fw / 2, py + slope * fw / 2);
                    ctx.lineTo(px, py + fh);
                    ctx.closePath();
                }, 2);
            }
        });
    };

    D.motifs.lights = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const top = b.y + b.h * 0.12, sag = b.h * 0.42;
        const yAt = (t) => top + sag * Math.sin(Math.PI * ((t * 2) % 1 || (t > 0 ? 1 : 0)));
        ctx.beginPath();
        for (let i = 0; i <= 80; i++) {
            const t = i / 80;
            if (i) ctx.lineTo(b.x + b.w * t, yAt(t));
            else ctx.moveTo(b.x, yAt(0));
        }
        ctx.lineWidth = 3 * u;
        ctx.strokeStyle = k.dark ? 'rgba(255,255,255,.4)' : 'rgba(30,30,40,.55)';
        ctx.stroke();
        const count = Math.max(6, Math.round(b.w / (62 * u)));
        for (let j = 0; j < count; j++) {
            const t = (j + 0.5) / count, px = b.x + b.w * t, py = yAt(t);
            const col = cols[j % cols.length];
            ctx.save();
            ctx.translate(px, py);
            ctx.rotate((j % 2 ? 1 : -1) * 0.25);
            ctx.fillStyle = k.dark ? '#cfd3da' : '#3a3d46';
            ctx.fillRect(-6 * u, 0, 12 * u, 10 * u);
            ctx.shadowColor = R.hexA(col, 0.9);
            ctx.shadowBlur = 26 * u;
            fillOut(ctx, k, u, col, () => {
                ctx.beginPath();
                ctx.ellipse(0, 26 * u, 11 * u, 17 * u, 0, 0, TAU);
            }, 2);
            ctx.shadowBlur = 0;
            ctx.fillStyle = 'rgba(255,255,255,.55)';
            ctx.beginPath();
            ctx.ellipse(-4 * u, 20 * u, 3 * u, 6 * u, 0, 0, TAU);
            ctx.fill();
            ctx.restore();
        }
    };

    /** The sun and three stars: only for designs saved before 2026-12-01; new ones get `ribbons`. */
    D.motifs.sun = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const gold = cols[0];
        const m = Math.min(b.w, b.h);
        const cx = b.x + b.w / 2, cy = b.y + b.h / 2 + m * 0.04, R0 = m * 0.36;
        if (k.dark || k.look === 'glass') glowAt(ctx, cx, cy, R0 * 1.7, gold, 0.3);
        for (let i = 0; i < 8; i++) {
            const a = -Math.PI / 2 + (i * Math.PI) / 4;
            [[0, 0.94, 0.11], [-0.16, 0.72, 0.075], [0.16, 0.72, 0.075]].forEach(([da, len, base]) => {
                const aa = a + da;
                fillOut(ctx, k, u, gold, () => {
                    ctx.beginPath();
                    ctx.moveTo(cx + Math.cos(aa - base) * R0 * 0.36, cy + Math.sin(aa - base) * R0 * 0.36);
                    ctx.lineTo(cx + Math.cos(aa) * R0 * len, cy + Math.sin(aa) * R0 * len);
                    ctx.lineTo(cx + Math.cos(aa + base) * R0 * 0.36, cy + Math.sin(aa + base) * R0 * 0.36);
                    ctx.closePath();
                }, 2);
            });
        }
        fillOut(ctx, k, u, gold, () => {
            ctx.beginPath();
            ctx.arc(cx, cy, R0 * 0.38, 0, TAU);
        }, 3);
        [-150, -30, 90].forEach((deg) => {
            const a = (deg * Math.PI) / 180;
            fillOut(ctx, k, u, cols[1] && cols.length > 3 ? gold : gold, () => starPath(ctx, cx + Math.cos(a) * R0 * 1.12, cy + Math.sin(a) * R0 * 1.12, R0 * 0.15, R0 * 0.065), 2);
        });
        // a ribbon of the national colours under it
        if (cols.length >= 3) {
            const y0 = cy + R0 * 1.25;
            [cols[1], cols[2]].forEach((c, i) => {
                ctx.fillStyle = c;
                rr(ctx, cx - R0 * 0.9 + i * R0 * 0.92, y0, R0 * 0.88, R0 * 0.08, R0 * 0.04);
                ctx.fill();
            });
        }
    };

    /** A dove in flight with an olive sprig, facing right (s: its length). */
    function dove(ctx, k, u, x, y, s, col) {
        ctx.save();
        ctx.translate(x, y);
        const edge = k.dark ? 'rgba(0,0,0,0)' : shade(col, 0.72);
        const part = (path, lw) => {
            fillOut(ctx, k, u, col, path, lw);
            if (k.look !== 'arcade') {
                path();
                ctx.lineWidth = Math.max(1.5 * u, s * 0.022);
                ctx.lineJoin = 'round';
                ctx.strokeStyle = edge;
                ctx.stroke();
            }
        };
        // the olive sprig in its beak
        ctx.strokeStyle = '#4f7a28';
        ctx.lineWidth = Math.max(2 * u, s * 0.025);
        ctx.lineCap = 'round';
        ctx.beginPath();
        ctx.moveTo(s * 0.56, -s * 0.15);
        ctx.quadraticCurveTo(s * 0.72, -s * 0.02, s * 0.88, s * 0.02);
        ctx.stroke();
        [[0.66, -0.08, 0.9], [0.74, -0.02, -0.5], [0.81, 0.0, 1.1], [0.88, 0.02, -0.2]].forEach(([px, py, a]) => {
            ctx.beginPath();
            ctx.ellipse(s * px, s * py, s * 0.07, s * 0.025, a, 0, TAU);
            ctx.fillStyle = '#6a9a3a';
            ctx.fill();
        });
        // far wing, body and tail, head, near wing
        ctx.save();
        ctx.globalAlpha *= 0.88;
        part(() => {
            ctx.beginPath();
            ctx.moveTo(-s * 0.05, -s * 0.05);
            ctx.quadraticCurveTo(s * 0.06, -s * 0.55, s * 0.32, -s * 0.7);
            ctx.quadraticCurveTo(s * 0.2, -s * 0.25, s * 0.12, -s * 0.02);
            ctx.closePath();
        }, 2);
        ctx.restore();
        part(() => {
            ctx.beginPath();
            ctx.moveTo(s * 0.5, -s * 0.12);
            ctx.quadraticCurveTo(s * 0.35, s * 0.16, -s * 0.15, s * 0.12);
            ctx.lineTo(-s * 0.62, s * 0.26);
            ctx.lineTo(-s * 0.55, s * 0.08);
            ctx.lineTo(-s * 0.66, -s * 0.02);
            ctx.quadraticCurveTo(-s * 0.2, -s * 0.08, s * 0.25, -s * 0.2);
            ctx.quadraticCurveTo(s * 0.42, -s * 0.3, s * 0.5, -s * 0.12);
            ctx.closePath();
        }, 2.5);
        part(() => {
            ctx.beginPath();
            ctx.arc(s * 0.42, -s * 0.18, s * 0.11, 0, TAU);
        }, 2);
        ctx.fillStyle = '#f2a541';
        ctx.beginPath();
        ctx.moveTo(s * 0.52, -s * 0.2);
        ctx.lineTo(s * 0.64, -s * 0.16);
        ctx.lineTo(s * 0.52, -s * 0.13);
        ctx.fill();
        ctx.fillStyle = '#1b1f2e';
        ctx.beginPath();
        ctx.arc(s * 0.45, -s * 0.2, s * 0.022, 0, TAU);
        ctx.fill();
        part(() => {
            ctx.beginPath();
            ctx.moveTo(-s * 0.1, -s * 0.02);
            ctx.quadraticCurveTo(-s * 0.08, -s * 0.5, -s * 0.46, -s * 0.66);
            ctx.quadraticCurveTo(-s * 0.32, -s * 0.36, -s * 0.4, -s * 0.24);
            ctx.quadraticCurveTo(-s * 0.15, -s * 0.2, -s * 0.22, -s * 0.06);
            ctx.quadraticCurveTo(s * 0.05, -s * 0.12, s * 0.2, -s * 0.08);
            ctx.closePath();
        }, 2);
        ctx.restore();
    }

    /**
     * Blue, red and yellow ribbons waving across, with doves: the civic days' art. RA 8491 and the
     * NHCP keep the flag and its elements (the sun and the stars) out of advertising, so the
     * patriotic templates use the national colours this way instead.
     */
    D.motifs.ribbons = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const stripes = cols.length >= 3 ? [cols[1], cols[2], cols[0]] : [cols[0], cols[1] || shade(cols[0], 0.7), mix(cols[0], '#ffffff', 0.5)];
        const white = cols[3] || '#ffffff';
        const wide = b.w > b.h * 1.25;
        // one sash of three stripes; it sways, and its back shows (darker) where it turns over
        const th = Math.min(b.h * (wide ? 0.12 : 0.075), b.w * 0.07);
        const amp = b.h * (wide ? 0.1 : 0.1), mid = b.y + b.h * (wide ? 0.68 : 0.66);
        const tilt = wide ? 0 : -b.h * 0.18;
        const N = 120;
        const centre = (t) => mid + tilt * (t - 0.5) + amp * Math.sin(TAU * (t * (wide ? 1.15 : 0.9)) + 0.6);
        const turn = (t) => Math.cos(TAU * (t * (wide ? 1.6 : 1.2)) + 1.1);
        const thick = (t) => 0.38 + 0.62 * Math.abs(turn(t));
        const edges = [];
        stripes.forEach((col, i) => {
            const off = (i - 1) * th;
            const top = [], bot = [];
            if (i === 0) edges.push(top);
            if (i === stripes.length - 1) edges.push(bot);
            for (let j = 0; j <= N; j++) {
                const t = j / N, x = b.x + b.w * t, c = centre(t), h = thick(t);
                top.push([x, c + (off - th / 2) * h]);
                bot.push([x, c + (off + th / 2) * h]);
            }
            const path = (a, z) => {
                ctx.beginPath();
                ctx.moveTo(top[a][0], top[a][1]);
                for (let j = a + 1; j <= z; j++) ctx.lineTo(top[j][0], top[j][1]);
                for (let j = z; j >= a; j--) ctx.lineTo(bot[j][0], bot[j][1]);
                ctx.closePath();
            };
            fillOut(ctx, k, u, col, () => path(0, N), 2);
            // the back of the ribbon where it has turned over
            ctx.fillStyle = shade(col, 0.74);
            let a = -1;
            for (let j = 0; j <= N; j++) {
                const back = turn(j / N) < 0;
                if (back && a < 0) a = j;
                if ((!back || j === N) && a >= 0) {
                    path(a, j);
                    ctx.fill();
                    a = -1;
                }
            }
        });
        // a white trim along both edges, so the sash reads on any page (a navy blue one too)
        if (k.look !== 'arcade') {
            ctx.save();
            ctx.globalAlpha = 0.9;
            ctx.strokeStyle = white;
            ctx.lineWidth = Math.max(2 * u, th * 0.14);
            ctx.lineJoin = 'round';
            edges.forEach((pts) => {
                ctx.beginPath();
                pts.forEach(([x, y], j) => (j ? ctx.lineTo(x, y) : ctx.moveTo(x, y)));
                ctx.stroke();
            });
            ctx.restore();
        }
        // doves flying above it, kept inside the box
        const m = Math.min(b.w, b.h);
        const doves = wide ? [[0.26, 0.46], [0.7, 0.34]] : [[0.5, 0.42]];
        doves.forEach(([fx, fs], i) => {
            const s = Math.min(m * fs, b.w * 0.26);
            const x = b.x + b.w * fx, y = b.y + s * 0.74 + (wide ? i * s * 0.12 : 0);
            if (k.dark) glowAt(ctx, x, y - s * 0.2, s * 0.9, white, 0.22);
            dove(ctx, k, u, x, y, s, white);
        });
    };

    D.motifs.hearts = function (ctx, doc, L, b, u) {
        const { k, cols, rnd } = setup(doc, L);
        const n = Math.round(clamp((b.w * b.h) / (u * u) / 15000, 5, 16));
        spread(rnd, n, 0.22).forEach(([fx, fy, fs], i) => {
            const s = (34 + fs * 66) * u * Math.min(1.6, Math.max(0.7, Math.min(b.w, b.h) / (300 * u)));
            const cx = b.x + s / 2 + fx * (b.w - s), cy = b.y + s / 2 + fy * (b.h - s);
            ctx.save();
            ctx.translate(cx, cy);
            ctx.rotate((rnd() - 0.5) * 0.6);
            if (i % 4 === 3) {
                heartPath(ctx, 0, 0, s);
                ctx.lineWidth = 5 * u;
                ctx.strokeStyle = cols[i % cols.length];
                ctx.stroke();
            } else fillOut(ctx, k, u, cols[i % cols.length], () => heartPath(ctx, 0, 0, s), 2.5);
            ctx.restore();
        });
    };

    function flower(ctx, k, u, cx, cy, r, col, centre, leaf, rot) {
        [rot + 0.9, rot + 2.6].forEach((a) => fillOut(ctx, k, u, leaf, () => {
            ctx.beginPath();
            ctx.ellipse(cx + Math.cos(a) * r * 0.95, cy + Math.sin(a) * r * 0.95, r * 0.6, r * 0.22, a, 0, TAU);
        }, 2));
        for (let i = 0; i < 5; i++) {
            const a = rot + (i * TAU) / 5;
            fillOut(ctx, k, u, col, () => {
                ctx.beginPath();
                ctx.ellipse(cx + Math.cos(a) * r * 0.5, cy + Math.sin(a) * r * 0.5, r * 0.5, r * 0.32, a, 0, TAU);
            }, 2);
        }
        fillOut(ctx, k, u, centre, () => {
            ctx.beginPath();
            ctx.arc(cx, cy, r * 0.26, 0, TAU);
        }, 2);
    }
    D.motifs.flowers = function (ctx, doc, L, b, u) {
        const { k, cols, rnd } = setup(doc, L);
        const n = Math.round(clamp((b.w * b.h) / (u * u) / 24000, 4, 12));
        spread(rnd, n, 0.26).forEach(([fx, fy, fs], i) => {
            const r = (34 + fs * 40) * u * Math.min(1.5, Math.max(0.7, Math.min(b.w, b.h) / (320 * u)));
            const cx = b.x + r + fx * (b.w - r * 2), cy = b.y + r + fy * (b.h - r * 2);
            flower(ctx, k, u, cx, cy, r, cols[i % cols.length], '#ffd45c', '#3f9d4e', rnd() * TAU);
        });
    };

    D.motifs.lanterns = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const red = cols[0], gold = cols[1] || '#f6bd16';
        const spots = b.w > b.h * 1.4 ? [[0.14, 0.3, 0.8], [0.5, 0.5, 1], [0.86, 0.22, 0.75]] : [[0.22, 0.28, 0.82], [0.58, 0.5, 1], [0.86, 0.18, 0.7]];
        spots.forEach(([fx, drop, sc]) => {
            const lw = Math.min(b.w * 0.26, b.h * 0.46) * sc, lh = lw * 0.82;
            const cx = b.x + b.w * fx, top = b.y + b.h * drop * 0.45;
            ctx.strokeStyle = gold;
            ctx.lineWidth = 3 * u;
            ctx.beginPath();
            ctx.moveTo(cx, b.y);
            ctx.lineTo(cx, top);
            ctx.stroke();
            if (k.dark) glowAt(ctx, cx, top + lh * 0.6, lw, red, 0.35);
            fillOut(ctx, k, u, gold, () => rr(ctx, cx - lw * 0.22, top, lw * 0.44, lh * 0.13, 4 * u), 2);
            fillOut(ctx, k, u, red, () => {
                ctx.beginPath();
                ctx.ellipse(cx, top + lh * 0.6, lw / 2, lh / 2, 0, 0, TAU);
            }, 3);
            ctx.strokeStyle = shade(red, 0.72);
            ctx.lineWidth = 3 * u;
            [0.3, 0.12].forEach((f) => {
                ctx.beginPath();
                ctx.ellipse(cx, top + lh * 0.6, lw * f, lh / 2 - 2 * u, 0, 0, TAU);
                ctx.stroke();
            });
            fillOut(ctx, k, u, gold, () => rr(ctx, cx - lw * 0.22, top + lh * 1.02, lw * 0.44, lh * 0.13, 4 * u), 2);
            ctx.strokeStyle = gold;
            ctx.lineWidth = 3 * u;
            for (let i = -2; i <= 2; i++) {
                ctx.beginPath();
                ctx.moveTo(cx + i * lw * 0.04, top + lh * 1.15);
                ctx.lineTo(cx + i * lw * 0.06, top + lh * 1.55);
                ctx.stroke();
            }
        });
    };

    D.motifs.crescent = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const gold = cols[0];
        const m = Math.min(b.w, b.h);
        const cx = b.x + b.w * 0.46, cy = b.y + b.h / 2, r = m * 0.36;
        const C = [r * 0.42, -r * 0.24], r2 = r * 0.84;
        if (k.dark) glowAt(ctx, cx, cy, r * 1.8, gold, 0.28);
        // the crescent: the outer circle's far side, then the inner circle back
        const d = Math.hypot(C[0], C[1]);
        const a = (r * r - r2 * r2 + d * d) / (2 * d), hh = Math.sqrt(Math.max(0, r * r - a * a));
        const ux = C[0] / d, uy = C[1] / d;
        const P1 = [a * ux - hh * uy, a * uy + hh * ux], P2 = [a * ux + hh * uy, a * uy - hh * ux];
        const t1 = Math.atan2(P1[1], P1[0]), t2 = Math.atan2(P2[1], P2[0]);
        const i1 = Math.atan2(P1[1] - C[1], P1[0] - C[0]), i2 = Math.atan2(P2[1] - C[1], P2[0] - C[0]);
        const path = () => {
            ctx.beginPath();
            ctx.arc(cx, cy, r, t1, t2, false);
            ctx.arc(cx + C[0], cy + C[1], r2, i2, i1, true);
            ctx.closePath();
        };
        // pick the arcs that go round the far side
        ctx.save();
        const probe = new Path2D();
        probe.arc(cx, cy, r, t1, t2, false);
        probe.arc(cx + C[0], cy + C[1], r2, i2, i1, true);
        probe.closePath();
        const ok = ctx.isPointInPath(probe, cx - r * 0.85, cy + r * 0.1);
        ctx.restore();
        const draw = ok ? path : () => {
            ctx.beginPath();
            ctx.arc(cx, cy, r, t1, t2, true);
            ctx.arc(cx + C[0], cy + C[1], r2, i2, i1, false);
            ctx.closePath();
        };
        fillOut(ctx, k, u, gold, draw, 3);
        [[0.62, -0.46, 0.17], [0.98, 0.14, 0.11], [0.52, 0.5, 0.08]].forEach(([fx, fy, fr]) => fillOut(ctx, k, u, cols[1] && cols[1] !== gold ? cols[1] : gold, () => starPath(ctx, cx + r * fx, cy + r * fy, r * fr, r * fr * 0.45), 2));
    };

    D.motifs.candles = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const flame = cols[0] || '#ffb347', body = cols[1] || '#f3e9d2';
        const cw = Math.min(b.w * 0.13, b.h * 0.17);
        const base = b.y + b.h * 0.97;
        [[0.3, 0.42], [0.5, 0.6], [0.7, 0.36]].forEach(([fx, fh]) => {
            const cx = b.x + b.w * fx, ch = b.h * fh * 0.78, top = base - ch;
            glowAt(ctx, cx, top - cw * 0.5, b.h * 0.42, flame, k.dark ? 0.32 : 0.2);
            const g = ctx.createLinearGradient(cx - cw / 2, 0, cx + cw / 2, 0);
            g.addColorStop(0, shade(body, 0.86));
            g.addColorStop(0.45, mix(body, '#ffffff', 0.4));
            g.addColorStop(1, shade(body, 0.8));
            fillOut(ctx, k, u, g, () => rr(ctx, cx - cw / 2, top, cw, ch, cw * 0.12), 2.5);
            ctx.strokeStyle = '#3a2d22';
            ctx.lineWidth = 3 * u;
            ctx.beginPath();
            ctx.moveTo(cx, top);
            ctx.lineTo(cx, top - cw * 0.18);
            ctx.stroke();
            const fh2 = cw * 0.95, fw = cw * 0.36, fy = top - cw * 0.12;
            const fg = ctx.createRadialGradient(cx, fy - fh2 * 0.3, 0, cx, fy - fh2 * 0.3, fh2 * 0.8);
            fg.addColorStop(0, '#fffbe6');
            fg.addColorStop(0.45, '#ffd76a');
            fg.addColorStop(1, flame);
            ctx.beginPath();
            ctx.moveTo(cx, fy - fh2);
            ctx.quadraticCurveTo(cx + fw, fy - fh2 * 0.3, cx, fy);
            ctx.quadraticCurveTo(cx - fw, fy - fh2 * 0.3, cx, fy - fh2);
            ctx.fillStyle = fg;
            ctx.fill();
        });
    };

    D.motifs.light = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const col = cols[0] || '#f2c14e';
        const ox = b.x + b.w / 2, oy = b.y - b.h * 0.05;
        glowAt(ctx, ox, oy, Math.max(b.w, b.h) * 0.55, col, k.dark ? 0.4 : 0.28);
        for (let i = 0; i < 9; i++) {
            const a = Math.PI / 2 + (i - 4) * 0.17, len = b.h * (i % 2 ? 0.8 : 1.05), spread2 = i % 2 ? 0.028 : 0.045;
            const g = ctx.createLinearGradient(ox, oy, ox + Math.cos(a) * len, oy + Math.sin(a) * len);
            g.addColorStop(0, R.hexA(col, k.dark ? 0.4 : 0.32));
            g.addColorStop(1, R.hexA(col, 0));
            ctx.beginPath();
            ctx.moveTo(ox, oy);
            ctx.lineTo(ox + Math.cos(a - spread2) * len, oy + Math.sin(a - spread2) * len);
            ctx.lineTo(ox + Math.cos(a + spread2) * len, oy + Math.sin(a + spread2) * len);
            ctx.closePath();
            ctx.fillStyle = g;
            ctx.fill();
        }
    };

    function batPath(ctx, x, y, s) {
        ctx.beginPath();
        ctx.moveTo(x, y - s * 0.06);
        ctx.lineTo(x - s * 0.05, y - s * 0.16);
        ctx.lineTo(x - s * 0.08, y - s * 0.05);
        ctx.quadraticCurveTo(x - s * 0.28, y - s * 0.24, x - s * 0.5, y - s * 0.08);
        ctx.quadraticCurveTo(x - s * 0.43, y - s * 0.01, x - s * 0.38, y + s * 0.06);
        ctx.quadraticCurveTo(x - s * 0.3, y - s * 0.01, x - s * 0.22, y + s * 0.07);
        ctx.quadraticCurveTo(x - s * 0.14, y + s * 0.01, x - s * 0.06, y + s * 0.13);
        ctx.lineTo(x, y + s * 0.18);
        ctx.lineTo(x + s * 0.06, y + s * 0.13);
        ctx.quadraticCurveTo(x + s * 0.14, y + s * 0.01, x + s * 0.22, y + s * 0.07);
        ctx.quadraticCurveTo(x + s * 0.3, y - s * 0.01, x + s * 0.38, y + s * 0.06);
        ctx.quadraticCurveTo(x + s * 0.43, y - s * 0.01, x + s * 0.5, y - s * 0.08);
        ctx.quadraticCurveTo(x + s * 0.28, y - s * 0.24, x + s * 0.08, y - s * 0.05);
        ctx.lineTo(x + s * 0.05, y - s * 0.16);
        ctx.closePath();
    }
    D.motifs.bats = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const m = Math.min(b.w, b.h);
        const mx = b.x + b.w * 0.6, my = b.y + b.h * 0.45, mr = m * 0.3;
        glowAt(ctx, mx, my, mr * 1.8, cols[1] || '#ffe8a3', 0.35);
        fillOut(ctx, k, u, cols[1] || '#ffe8a3', () => {
            ctx.beginPath();
            ctx.arc(mx, my, mr, 0, TAU);
        }, 3);
        // dark bats on a dark page would vanish: lighten them there
        const bat = k.dark ? mix(cols[0] || '#2a1840', '#ffffff', 0.38) : cols[0] || '#2a1840';
        [[0.58, 0.42, 0.42], [0.25, 0.3, 0.26], [0.86, 0.72, 0.24], [0.3, 0.75, 0.2]].forEach(([fx, fy, fs]) => fillOut(ctx, k, u, bat, () => batPath(ctx, b.x + b.w * fx, b.y + b.h * fy, m * fs), 2));
    };

    D.motifs.stars = function (ctx, doc, L, b, u) {
        const { k, cols, rnd } = setup(doc, L);
        const n = Math.round(clamp((b.w * b.h) / (u * u) / 16000, 5, 16));
        spread(rnd, n, 0.22).forEach(([fx, fy, fs], i) => {
            const s = (16 + fs * 34) * u * Math.min(1.6, Math.max(0.7, Math.min(b.w, b.h) / (300 * u)));
            const cx = b.x + s + fx * (b.w - s * 2), cy = b.y + s + fy * (b.h - s * 2);
            if (i % 3 === 2) sparkle(ctx, k, cx, cy, s * 0.8, cols[i % cols.length], u);
            else fillOut(ctx, k, u, cols[i % cols.length], () => starPath(ctx, cx, cy, s, s * 0.45, 5, -Math.PI / 2 + (rnd() - 0.5) * 0.6), 2.5);
        });
    };

    D.motifs.palay = function (ctx, doc, L, b, u) {
        const { k, cols } = setup(doc, L);
        const gold = cols[0] || '#e2b93b', green = cols[1] || '#4f8a2b';
        const stalks = [[0.3, -0.16, 0.9], [0.42, -0.06, 1], [0.54, 0.05, 0.95], [0.66, 0.15, 0.86], [0.48, 0.24, 0.72]];
        const gs = Math.min(b.w, b.h) * 0.035;
        stalks.forEach(([fx, lean, tall]) => {
            const bx = b.x + b.w * fx, by = b.y + b.h;
            const tx = bx + b.w * lean, ty = b.y + b.h * (1 - 0.88 * tall);
            const qx = bx + b.w * lean * 0.1, qy = b.y + b.h * 0.45;
            const at = (t) => [(1 - t) * (1 - t) * bx + 2 * (1 - t) * t * qx + t * t * tx, (1 - t) * (1 - t) * by + 2 * (1 - t) * t * qy + t * t * ty];
            // a leaf
            const lp = at(0.25), side = lean < 0 ? -1 : 1;
            fillOut(ctx, k, u, mix(green, '#ffffff', 0.12), () => {
                ctx.beginPath();
                ctx.moveTo(lp[0], lp[1]);
                ctx.quadraticCurveTo(lp[0] + side * b.w * 0.12, lp[1] - b.h * 0.25, lp[0] + side * b.w * 0.2, lp[1] - b.h * 0.12);
                ctx.quadraticCurveTo(lp[0] + side * b.w * 0.08, lp[1] - b.h * 0.12, lp[0], lp[1]);
                ctx.closePath();
            }, 2);
            ctx.beginPath();
            ctx.moveTo(bx, by);
            ctx.quadraticCurveTo(qx, qy, tx, ty);
            ctx.lineWidth = Math.max(3 * u, gs * 0.4);
            ctx.strokeStyle = green;
            ctx.lineCap = 'round';
            ctx.stroke();
            // grains droop along the top of the stalk
            for (let i = 0; i < 9; i++) {
                const t = 0.58 + i * 0.05;
                const p = at(Math.min(t, 1)), q = at(Math.min(t + 0.01, 1));
                const ang = Math.atan2(q[1] - p[1], q[0] - p[0]);
                [-1, 1].forEach((sd) => fillOut(ctx, k, u, gold, () => {
                    ctx.beginPath();
                    ctx.ellipse(p[0] + Math.cos(ang + sd * 1.2) * gs * 0.9, p[1] + Math.sin(ang + sd * 1.2) * gs * 0.9, gs * 0.75, gs * 0.42, ang + sd * 0.6, 0, TAU);
                }, 1.5));
            }
        });
    };

    D.MOTIFS = [['confetti', 'Confetti'], ['fireworks', 'Fireworks'], ['parol', 'Parol (Christmas star)'], ['banderitas', 'Banderitas (fiesta flags)'], ['lights', 'Christmas lights'], ['ribbons', 'Ribbons and doves'], ['hearts', 'Hearts'], ['flowers', 'Flowers'], ['lanterns', 'Lanterns'], ['crescent', 'Crescent moon'], ['candles', 'Candles'], ['light', 'Soft light'], ['bats', 'Moon and bats'], ['stars', 'Stars'], ['palay', 'Palay (rice)']];
})();
