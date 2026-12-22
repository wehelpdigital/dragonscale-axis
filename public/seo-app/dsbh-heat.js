/*
 * DS AXIS heatmap view of a page (?_dsbh_hm=1), loaded by dsbh.js when SEO Manager > Visitor behavior >
 * Heatmaps opens the page in a frame. Ported from TouristGuide.ph's rg-bh-heat.js (2026-12-23).
 * DS AXIS posts the data ({dsbh: 'data', mode, device, points, scroll, fold, sections}) once this frame
 * says it is ready; only messages from the parent window AND from DS AXIS's own origin (where this script
 * came from) are read, and "ready" is posted to that origin only. The overlay is drawn in the page's own
 * layout, so a click lands on the element it was made on at any screen width. Modes: clicks (heat of
 * clicks), scroll (share of visitors who saw each depth), attention (seconds read per section). Links
 * and forms do nothing here. Needs window.DSBH_LIB from dsbh.js.
 */
(function () {
    'use strict';
    var W = window, D = document, L = W.DSBH_LIB;
    if (!L || W.__dsbhHeat || W.parent === W) return;
    W.__dsbhHeat = 1;
    var AXIS = '';
    try { AXIS = D.currentScript ? new URL(D.currentScript.src, location.href).origin : (L.axis || ''); } catch (e) { AXIS = L.axis || ''; }
    if (!AXIS || AXIS === 'null') return;

    var data = null, mode = 'clicks', groups = [], loose = [], selCounts = {}, totalClicks = 0, norm = 1, raf = 0, secCache = null, secAt = 0;

    // nothing in the heatmap view leaves the page
    D.addEventListener('click', function (e) {
        var a = e.target && e.target.closest && e.target.closest('a[href], button[type="submit"], input[type="submit"]');
        if (a) { e.preventDefault(); e.stopPropagation(); }
    }, true);
    D.addEventListener('submit', function (e) { e.preventDefault(); }, true);

    var css = D.createElement('style');
    css.textContent = '.dsbh-cv{position:fixed;left:0;top:0;width:100vw;height:100vh;pointer-events:none;z-index:2147483600}'
        + '.dsbh-tip{position:fixed;z-index:2147483602;pointer-events:none;background:#0f172a;color:#fff;font:600 12px/1.4 system-ui,-apple-system,Segoe UI,sans-serif;padding:7px 10px;border-radius:8px;box-shadow:0 8px 24px rgba(0,0,0,.35);display:none;max-width:300px}'
        + '.dsbh-tip small{display:block;font-weight:500;opacity:.75}'
        + '.dsbh-box{position:fixed;z-index:2147483601;pointer-events:none;border:2px solid #f97316;border-radius:6px;display:none;box-shadow:0 0 0 9999px rgba(15,23,42,.08)}'
        + 'html{scroll-behavior:auto!important}';
    D.head.appendChild(css);
    var cv = D.createElement('canvas'); cv.className = 'dsbh-cv'; cv.setAttribute('aria-hidden', 'true');
    var tip = D.createElement('div'); tip.className = 'dsbh-tip';
    var box = D.createElement('div'); box.className = 'dsbh-box';
    D.body.appendChild(cv); D.body.appendChild(box); D.body.appendChild(tip);
    var ctx = cv.getContext('2d');
    var off = D.createElement('canvas'), octx = off.getContext('2d', { willReadFrequently: true });

    // colour scale: blue (cold) to red (hot)
    var pal = (function () {
        var c = D.createElement('canvas'); c.width = 256; c.height = 1;
        var g = c.getContext('2d'), gr = g.createLinearGradient(0, 0, 256, 0);
        gr.addColorStop(0, 'rgb(40,60,255)'); gr.addColorStop(0.25, 'rgb(0,170,255)'); gr.addColorStop(0.45, 'rgb(0,225,140)');
        gr.addColorStop(0.65, 'rgb(200,240,0)'); gr.addColorStop(0.82, 'rgb(255,180,0)'); gr.addColorStop(1, 'rgb(235,30,20)');
        g.fillStyle = gr; g.fillRect(0, 0, 256, 1);
        return g.getImageData(0, 0, 256, 1).data;
    })();
    function color(t, a) {
        var i = Math.max(0, Math.min(255, Math.round(t * 255))) * 4;
        return 'rgba(' + pal[i] + ',' + pal[i + 1] + ',' + pal[i + 2] + ',' + a + ')';
    }

    var R = 24, brush = D.createElement('canvas');
    brush.width = brush.height = R * 2;
    (function () {
        var b = brush.getContext('2d'), g = b.createRadialGradient(R, R, 0, R, R, R);
        g.addColorStop(0, 'rgba(0,0,0,1)'); g.addColorStop(1, 'rgba(0,0,0,0)');
        b.fillStyle = g; b.fillRect(0, 0, R * 2, R * 2);
    })();

    // ------------------------------------------------------------ data in place

    function place() {
        if (!data) return;
        var vw = W.innerWidth, dh = L.docH(), byEl = new Map(), bins = {}, sy = W.scrollY, sx = W.scrollX;
        groups = []; loose = []; selCounts = {}; totalClicks = 0;
        (data.points || []).forEach(function (p) {
            totalClicks++;
            var sel = p[0], el = sel ? L.resolve(sel) : null, docX, docY;
            if (sel) selCounts[sel] = (selCounts[sel] || 0) + 1;
            if (el) {
                var g = byEl.get(el);
                if (!g) { g = { el: el, pts: [] }; byEl.set(el, g); groups.push(g); }
                g.pts.push([p[1] == null ? 500 : p[1], p[2] == null ? 500 : p[2], p[7]]);
                var r = el.getBoundingClientRect();
                docX = r.left + sx + (p[1] / 1000) * r.width; docY = r.top + sy + (p[2] / 1000) * r.height;
            } else {
                var pvw = p[5] || vw;
                docX = data.device === 'desktop' ? vw / 2 + (p[3] - pvw / 2) : p[3] * vw / pvw;
                docY = p[6] ? p[4] * dh / p[6] : p[4];
                loose.push([docX, docY, p[7]]);
            }
            var k = Math.round(docX / 30) + ',' + Math.round(docY / 30);
            bins[k] = (bins[k] || 0) + 1;
        });
        var maxBin = 1;
        for (var k in bins) if (bins[k] > maxBin) maxBin = bins[k];
        norm = Math.max(0.05, Math.min(0.9, 2.2 / maxBin));
        secCache = null;
        draw();
    }

    function sectionsNow() {
        if (!secCache || Date.now() - secAt > 800) { secCache = L.sections(); secAt = Date.now(); }
        return secCache;
    }

    // ------------------------------------------------------------ drawing

    function draw() { if (!raf) raf = requestAnimationFrame(function () { raf = 0; paint(); }); }

    function paint() {
        var w = W.innerWidth, h = W.innerHeight;
        if (cv.width !== w || cv.height !== h) { cv.width = w; cv.height = h; }
        ctx.clearRect(0, 0, w, h);
        if (!data) return;
        if (mode === 'scroll') paintScroll(w, h);
        else if (mode === 'attention') paintAttention(w, h);
        else paintClicks(w, h);
    }

    function paintClicks(w, h) {
        if (off.width !== w || off.height !== h) { off.width = w; off.height = h; }
        octx.clearRect(0, 0, w, h);
        octx.globalAlpha = norm;
        var rage = [];
        groups.forEach(function (g) {
            var r = g.el.getBoundingClientRect();
            if ((!r.width && !r.height) || r.bottom < -R || r.top > h + R || r.right < -R || r.left > w + R) return;
            g.pts.forEach(function (p) {
                var x = r.left + p[0] / 1000 * r.width, y = r.top + p[1] / 1000 * r.height;
                octx.drawImage(brush, x - R, y - R);
                if (p[2]) rage.push([x, y]);
            });
        });
        var sx = W.scrollX, sy = W.scrollY;
        loose.forEach(function (p) {
            var x = p[0] - sx, y = p[1] - sy;
            if (y < -R || y > h + R) return;
            octx.drawImage(brush, x - R, y - R);
            if (p[2]) rage.push([x, y]);
        });
        octx.globalAlpha = 1;
        var img = octx.getImageData(0, 0, w, h), d = img.data;
        for (var i = 3; i < d.length; i += 4) {
            var a = d[i];
            if (!a) continue;
            var j = a * 4;
            d[i - 3] = pal[j]; d[i - 2] = pal[j + 1]; d[i - 1] = pal[j + 2];
            d[i] = Math.min(235, 70 + a * 1.3);
        }
        octx.putImageData(img, 0, 0);
        ctx.fillStyle = 'rgba(15,23,42,0.30)';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(off, 0, 0);
        ctx.strokeStyle = 'rgba(255,255,255,.95)'; ctx.lineWidth = 2;
        rage.forEach(function (p) { ctx.beginPath(); ctx.arc(p[0], p[1], 9, 0, Math.PI * 2); ctx.stroke(); });
    }

    function pill(text, x, y, bg) {
        ctx.font = '600 12px system-ui,-apple-system,Segoe UI,sans-serif';
        var tw = ctx.measureText(text).width, ph = 24;
        ctx.fillStyle = bg || 'rgba(15,23,42,.92)';
        var rx = Math.max(6, Math.min(x, W.innerWidth - tw - 26));
        if (ctx.roundRect) { ctx.beginPath(); ctx.roundRect(rx, y, tw + 20, ph, 12); ctx.fill(); } else ctx.fillRect(rx, y, tw + 20, ph);
        ctx.fillStyle = '#fff';
        ctx.fillText(text, rx + 10, y + 16);
    }

    /** Document y (px) down to which at least share% of visitors scrolled. */
    function depthFor(share) {
        var reach = data.scroll || [], dh = L.docH(), p = 0;
        for (var i = 0; i <= 100; i++) { if ((reach[i] || 0) >= share) p = i; else break; }
        return p / 100 * dh;
    }

    function paintScroll(w, h) {
        var reach = data.scroll || [], dh = L.docH(), sy = W.scrollY;
        for (var y = 0; y < h; y += 3) {
            var pct = Math.min(100, Math.max(0, Math.ceil((sy + y) / dh * 100)));
            var share = reach[pct] || 0;
            ctx.fillStyle = color(share / 100, 0.42);
            ctx.fillRect(0, y, w, 3);
        }
        ctx.setLineDash([6, 5]); ctx.lineWidth = 2;
        [[75, '75% of visitors saw down to here'], [50, 'Half of visitors saw down to here'], [25, '25% of visitors saw down to here']].forEach(function (m) {
            var y = depthFor(m[0]) - sy;
            if (y < -30 || y > h + 30) return;
            ctx.strokeStyle = 'rgba(15,23,42,.85)';
            ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(w, y); ctx.stroke();
            pill(m[1], 16, y - 30);
        });
        if (data.fold) {
            var fy = data.fold - sy;
            if (fy > -30 && fy < h + 30) {
                ctx.strokeStyle = 'rgba(255,255,255,.95)';
                ctx.beginPath(); ctx.moveTo(0, fy); ctx.lineTo(w, fy); ctx.stroke();
                pill('Average fold: seen without scrolling', w - 330, fy + 6, 'rgba(234,88,12,.95)');
            }
        }
        ctx.setLineDash([]);
    }

    function paintAttention(w, h) {
        var secs = sectionsNow(), rows = (data.sections && data.sections.rows) || [], stats = {}, max = 1, dh = L.docH(), sy = W.scrollY;
        rows.forEach(function (r) { stats[r.label] = r; if (r.avg_s > max) max = r.avg_s; });
        ctx.fillStyle = 'rgba(15,23,42,.30)';
        ctx.fillRect(0, 0, w, h);
        secs.forEach(function (s, i) {
            var top = s.top - sy, bottom = (i + 1 < secs.length ? secs[i + 1].top : dh) - sy;
            if (bottom < 0 || top > h) return;
            var st = stats[s.label];
            ctx.clearRect(0, Math.max(0, top), w, Math.min(h, bottom) - Math.max(0, top));
            ctx.fillStyle = st ? color(st.avg_s / max, 0.40) : 'rgba(148,163,184,.40)';
            ctx.fillRect(0, Math.max(0, top), w, Math.min(h, bottom) - Math.max(0, top));
            ctx.fillStyle = 'rgba(15,23,42,.75)';
            ctx.fillRect(0, top, w, 2);
            var label = s.label + (st ? ' · ' + st.avg_s + ' s on average · ' + st.reach + '% reached · ' + st.share + '% of reading time' : ' · no reading data yet');
            pill(label, 16, Math.max(8, Math.min(top + 10, bottom - 34)));
        });
    }

    // ------------------------------------------------------------ hover details

    D.addEventListener('mousemove', function (e) {
        if (!data) return;
        var text = '', sub = '', rect = null;
        if (mode === 'clicks') {
            var t = e.target, el = t && t.closest ? (t.closest('a,button,[role="button"],input,select,textarea,label,summary,[data-dsbh-track]') || t) : null;
            var sel = el ? L.pathOf(el) : '', n = sel ? selCounts[sel] || 0 : 0;
            if (n) {
                text = n + (n === 1 ? ' click' : ' clicks') + ' · ' + (totalClicks ? Math.round(n / totalClicks * 1000) / 10 : 0) + '% of the clicks on this page';
                sub = (el.innerText || el.getAttribute('aria-label') || el.getAttribute('alt') || '').replace(/\s+/g, ' ').trim().slice(0, 80);
                rect = el.getBoundingClientRect();
            }
        } else if (mode === 'scroll') {
            var pct = Math.min(100, Math.max(0, Math.ceil((W.scrollY + e.clientY) / L.docH() * 100)));
            text = ((data.scroll || [])[pct] || 0) + '% of visitors saw this part';
            sub = pct + '% down the page';
        } else {
            var secs = sectionsNow(), y = W.scrollY + e.clientY, cur = null, rows = (data.sections && data.sections.rows) || [];
            secs.forEach(function (s) { if (s.top <= y) cur = s; });
            if (cur) {
                var st = null;
                rows.forEach(function (r) { if (r.label === cur.label) st = r; });
                text = cur.label;
                sub = st ? st.avg_s + ' s on average · ' + st.reach + '% of visitors reached it' : 'No reading data yet';
            }
        }
        if (!text) { tip.style.display = 'none'; box.style.display = 'none'; return; }
        tip.innerHTML = '';
        tip.appendChild(D.createTextNode(text));
        if (sub) { var s = D.createElement('small'); s.textContent = sub; tip.appendChild(s); }
        tip.style.display = 'block';
        var tx = Math.min(e.clientX + 14, W.innerWidth - tip.offsetWidth - 8), ty = e.clientY + 18;
        if (ty + tip.offsetHeight > W.innerHeight - 8) ty = e.clientY - tip.offsetHeight - 12;
        tip.style.left = tx + 'px'; tip.style.top = ty + 'px';
        if (rect) {
            box.style.display = 'block';
            box.style.left = (rect.left - 3) + 'px'; box.style.top = (rect.top - 3) + 'px';
            box.style.width = (rect.width + 6) + 'px'; box.style.height = (rect.height + 6) + 'px';
        } else box.style.display = 'none';
    }, { passive: true });
    D.addEventListener('mouseleave', function () { tip.style.display = 'none'; box.style.display = 'none'; });

    // ------------------------------------------------------------ talking to the admin

    function ready() {
        try { W.parent.postMessage({ dsbh: 'ready', h: L.docH(), w: W.innerWidth, title: D.title }, AXIS); } catch (e) {}
    }
    var MODES = { clicks: 1, scroll: 1, attention: 1 };
    W.addEventListener('message', function (e) {
        if (e.source !== W.parent || e.origin !== AXIS) return;
        var m = e.data;
        if (!m || typeof m !== 'object') return;
        if (m.dsbh === 'data') {
            data = { device: String(m.device || 'desktop'), points: Array.isArray(m.points) ? m.points : [], scroll: Array.isArray(m.scroll) ? m.scroll : [],
                fold: +m.fold || 0, sections: m.sections && typeof m.sections === 'object' ? m.sections : { rows: [] } };
            mode = MODES[m.mode] ? m.mode : mode; place();
        }
        else if (m.dsbh === 'mode') { if (MODES[m.mode]) { mode = m.mode; secCache = null; draw(); } }
        else if (m.dsbh === 'scrollTo') { W.scrollTo(0, +m.y || 0); }
        tip.style.display = 'none'; box.style.display = 'none';
    });
    W.addEventListener('scroll', draw, { passive: true });
    var relayout = null;
    function later() { clearTimeout(relayout); relayout = setTimeout(function () { place(); ready(); }, 300); }
    W.addEventListener('resize', later);
    if (W.ResizeObserver) new ResizeObserver(later).observe(D.body);
    if (D.readyState === 'complete') ready(); else W.addEventListener('load', ready);
    ready();
})();
