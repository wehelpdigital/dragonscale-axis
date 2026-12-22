/*
 * DS AXIS visitor behaviour (SEO Manager > Visitor behavior), for any website:
 *   <script defer src="https://<DS AXIS>/seo-app/dsbh.js?v=1" data-k="<the website's key>"></script>
 * just before </head>. Ported from TouristGuide.ph's own rg-bh.js (2026-12-23).
 *
 * Per page view: engaged seconds (tab in front and someone active in the last 30 s), the deepest scroll,
 * the seconds spent on each section (by its h2), clicks (where on which element, for the heatmaps) and
 * actions (sign-up / sign-in / contact clicks, forms sent, searches on the site, downloads, videos, shares,
 * links that leave the site, rage clicks). Sent to DS AXIS (the script's own origin) at load, every 15 engaged
 * seconds and when the page is hidden. No cookies, no IP addresses: a random visitor id in local storage,
 * a visit ends after 30 idle minutes. ?dsbh_notrack=1 stops it for this browser (?dsbh_notrack=0: back on).
 *
 * window.dsbhTrack(name, label, value) records an action from any script; data-dsbh-track="name|label" on
 * an element records one when it is clicked. Inside a frame (the heatmap view) it measures nothing.
 * window.DSBH_LIB (sections, pathOf, resolve, docH) is shared with dsbh-heat.js.
 */
(function () {
    'use strict';
    var W = window, D = document;
    if (W.__dsbh) return;
    W.__dsbh = 1;

    // ------------------------------------------------------------ where it came from: the key and DS AXIS's address

    var me = D.currentScript;
    if (!me || !/\/seo-app\/dsbh\.js/.test(me.src || '')) {
        var all = D.getElementsByTagName('script');
        for (var si = all.length - 1; si >= 0; si--) { if (/\/seo-app\/dsbh\.js/.test(all[si].src || '')) { me = all[si]; break; } }
    }
    var KEY = me ? String(me.getAttribute('data-k') || '') : '', AXIS = '';
    try { AXIS = new URL(me.src, location.href).origin; } catch (e) { AXIS = ''; }
    var ENDPOINT = AXIS && /^[A-Za-z0-9]{20,40}$/.test(KEY) ? AXIS + '/api/seo-bh/v1/c?k=' + encodeURIComponent(KEY) : '';

    // ------------------------------------------------------------ shared helpers

    /** Element path: from the nearest unique id (or body), tag.n = n-th child of that tag. */
    function pathOf(el) {
        var parts = [], n = el, depth = 0;
        for (; n && n.nodeType === 1 && depth < 30; n = n.parentElement, depth++) {
            if (n === D.body) { parts.unshift('body'); break; }
            if (n.id && /^[A-Za-z][\w-]{0,60}$/.test(n.id) && D.getElementById(n.id) === n) { parts.unshift('#' + n.id); break; }
            var tag = n.tagName.toLowerCase(), i = 1, s = n;
            if (!/^[a-z][a-z0-9-]*$/.test(tag)) return '';
            while ((s = s.previousElementSibling)) if (s.tagName === n.tagName) i++;
            parts.unshift(tag + (i > 1 ? '.' + i : ''));
        }
        if (!parts.length || (parts[0] !== 'body' && parts[0].charAt(0) !== '#')) return '';
        var p = parts.join('>');
        return p.length <= 255 ? p : '';
    }

    function resolve(p) {
        if (!p) return null;
        var parts = p.split('>'), first = parts.shift(), n;
        if (first === 'body') n = D.body;
        else if (first.charAt(0) === '#') n = D.getElementById(first.slice(1));
        for (var i = 0; n && i < parts.length; i++) {
            var m = /^([a-z][a-z0-9-]*)(?:\.(\d+))?$/.exec(parts[i]);
            if (!m) return null;
            var k = +(m[2] || 1), c = n.firstElementChild, hit = null;
            for (; c; c = c.nextElementSibling) {
                if (c.tagName.toLowerCase() === m[1] && --k === 0) { hit = c; break; }
            }
            n = hit;
        }
        return n || null;
    }

    function clean(s, len) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim().slice(0, len); }

    /** Sections of the page: "Top of page", then one per visible h2 of the main content, with document tops. */
    function sections() {
        var main = D.querySelector('main') || D.body, out = [{ label: 'Top of page', top: 0 }], seen = {};
        if (!main) return out;
        var hs = main.querySelectorAll('h2');
        for (var i = 0; i < hs.length && out.length < 40; i++) {
            var h = hs[i];
            if (h.closest('header,footer,nav,aside,dialog,[aria-hidden="true"],[hidden],[data-dsbh-no-section]')) continue;
            var r = h.getBoundingClientRect();
            if (!r.width && !r.height) continue;
            var label = clean(h.textContent, 80);
            if (!label) continue;
            if (seen[label]) { seen[label]++; label = label.slice(0, 74) + ' (' + seen[label] + ')'; } else seen[label] = 1;
            out.push({ label: label, top: Math.max(0, Math.round(r.top + W.scrollY - 8)) });
        }
        out.sort(function (a, b) { return a.top - b.top; });
        return out;
    }

    function docH() { return Math.max(D.documentElement.scrollHeight, D.body ? D.body.scrollHeight : 0); }

    /** The kind of page: the first part of the address ("home" for the homepage). */
    function pageType(p) {
        var seg = String(p || '/').split('/')[1] || '';
        if (!seg) return 'home';
        seg = seg.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 24);
        return /^[a-z]/.test(seg) ? seg : 'other';
    }

    W.DSBH_LIB = { pathOf: pathOf, resolve: resolve, sections: sections, docH: docH, axis: AXIS };

    // ------------------------------------------------------------ actions

    var evQ = [], flushSoon = null, recording = false;

    function track(name, label, value) {
        name = String(name || '');
        if (!/^[a-z][a-z0-9_]{1,39}$/.test(name)) return;
        label = clean(label, 160);
        value = value == null || value === '' || isNaN(+value) ? null : Math.round(+value);
        if (!recording) return;
        evQ.push([name, label, value]);
        if (evQ.length >= 10) flush();
        else if (!flushSoon) flushSoon = setTimeout(function () { flushSoon = null; flush(); }, 4000);
    }

    // ------------------------------------------------------------ switches

    var q;
    try { q = new URLSearchParams(location.search); } catch (e) { q = { has: function () { return false; }, get: function () { return null; } }; }
    var LS = null;
    try { LS = W.localStorage; LS.setItem('dsbh_t', '1'); LS.removeItem('dsbh_t'); } catch (e) { LS = null; }
    if (LS && q.has('dsbh_notrack')) { if (q.get('dsbh_notrack') === '0') LS.removeItem('dsbh_off'); else LS.setItem('dsbh_off', '1'); }

    var framed = false;
    try { framed = W.top !== W.self; } catch (e) { framed = true; }
    if (q.has('_dsbh_hm') || framed) {
        // the heatmap view (or any frame): measure nothing, keep dsbhTrack quiet
        W.dsbhTrack = function () {};
        // DS AXIS's heatmap tab opens the page in a frame with ?_dsbh_hm=1: draw on it (dsbh-heat.js takes data only from DS AXIS)
        if (q.has('_dsbh_hm') && framed && AXIS) {
            var hs = D.createElement('script');
            hs.src = AXIS + '/seo-app/dsbh-heat.js?v=1';
            hs.defer = true;
            (D.head || D.documentElement).appendChild(hs);
        }
        return;
    }
    recording = !!ENDPOINT && !(LS && LS.getItem('dsbh_off')) && !navigator.webdriver && /^https?:$/.test(location.protocol);

    W.dsbhTrack = track;
    var queued = W.dsbhTrackQ || [];
    W.dsbhTrackQ = [];
    if (!recording) return;

    // ------------------------------------------------------------ ids

    function rid() {
        var a = new Uint8Array(16), s = '', chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        (W.crypto || W.msCrypto).getRandomValues(a);
        for (var i = 0; i < a.length; i++) s += chars.charAt(a[i] % 36);
        return s;
    }
    function lsGet(k) { try { return LS ? LS.getItem(k) : null; } catch (e) { return null; } }
    function lsSet(k, v) { try { if (LS) LS.setItem(k, v); } catch (e) {} }

    var vid = lsGet('dsbh_v'), newVisitor = 0;
    if (!vid || !/^[a-z0-9]{16}$/.test(vid)) { vid = rid(); newVisitor = 1; lsSet('dsbh_v', vid); }
    var S = null;
    try { S = JSON.parse(lsGet('dsbh_s') || 'null'); } catch (e) { S = null; }
    var now = Date.now();
    if (!S || !S.id || now - (S.t || 0) > 30 * 60 * 1000) S = { id: rid(), n: newVisitor };
    S.t = now;
    lsSet('dsbh_s', JSON.stringify(S));
    function touchSession() { S.t = Date.now(); lsSet('dsbh_s', JSON.stringify(S)); }

    // ------------------------------------------------------------ the page view

    var pid, engaged, maxScroll, secs, reached, secList, secAt, clicksQ, sentInfo, info, lastSent;

    function utm() {
        var o = {};
        ['utm_source', 'utm_medium', 'utm_campaign'].forEach(function (k) { var v = q.get(k); if (v) o[k] = clean(v, 120); });
        return o;
    }

    function startView(referrer) {
        pid = rid(); engaged = 0; maxScroll = 0; secs = {}; reached = {}; secList = []; secAt = 0;
        clicksQ = []; sentInfo = false; lastSent = '';
        info = {
            u: location.pathname, t: clean(D.title, 200), k: pageType(location.pathname), r: referrer, l: navigator.language || '',
            sw: screen.width || 0, m: 0, q: utm(), g: q.has('gclid') ? 1 : 0, f: q.has('fbclid') ? 1 : 0, lt: 0
        };
        measureScroll();
        // a search on the site: the search page's address carries the words
        var term = clean(q.get('q') || q.get('s') || q.get('search') || '', 80).toLowerCase();
        if (term.length >= 2) track('search', term);
    }

    // ------------------------------------------------------------ engagement, scroll, sections

    var lastAct = Date.now(), playing = 0;
    function act() { lastAct = Date.now(); }
    ['scroll', 'mousemove', 'mousedown', 'keydown', 'touchstart', 'wheel', 'pointerdown'].forEach(function (t) {
        W.addEventListener(t, act, { passive: true, capture: true });
    });

    function active() {
        if (D.visibilityState !== 'visible') return false;
        if (Date.now() - lastAct <= 30000 || playing > 0) return true;
        var a = D.activeElement;
        return !!(a && a.tagName === 'IFRAME'); // an embedded video playing in the page
    }

    function refreshSections() { secList = sections(); secAt = Date.now(); }

    function measureScroll() {
        var h = docH(), y = W.scrollY + W.innerHeight;
        var p = h ? Math.min(100, Math.round(y / h * 100)) : 100;
        if (p > maxScroll) maxScroll = p;
        if (!secList.length || Date.now() - secAt > 5000) refreshSections();
        var bottom = W.scrollY + W.innerHeight;
        for (var i = 0; i < secList.length; i++) {
            if (secList[i].top < bottom - 40) reached[secList[i].label] = 1;
        }
    }
    var scrollRaf = 0;
    W.addEventListener('scroll', function () {
        if (scrollRaf) return;
        scrollRaf = requestAnimationFrame(function () { scrollRaf = 0; measureScroll(); });
    }, { passive: true });

    function tick() {
        if (!active()) return;
        engaged++;
        if (!secList.length || Date.now() - secAt > 5000) refreshSections();
        var focus = W.scrollY + W.innerHeight * 0.4, cur = null;
        for (var i = 0; i < secList.length; i++) { if (secList[i].top <= focus) cur = secList[i]; }
        if (cur) secs[cur.label] = (secs[cur.label] || 0) + 1;
        if (engaged % 15 === 0) { touchSession(); flush(); }
    }

    function sectionArray() {
        var out = [], have = {};
        secList.forEach(function (s) { have[s.label] = 1; out.push([s.label, secs[s.label] || 0, reached[s.label] ? 1 : 0]); });
        Object.keys(secs).forEach(function (k) { if (!have[k] && out.length < 40) out.push([k, secs[k], reached[k] ? 1 : 0]); });
        return out.slice(0, 40);
    }

    // ------------------------------------------------------------ clicks

    var recent = [], raged = {};
    // links by what their address says (any site): sign up, sign in, contact
    var CTA = [
        [/^\/(register|sign-?up|signup|join|create-account|get-started)(\/|$)/i, 'sign_up_click'],
        [/^\/(login|log-in|sign-?in|signin)(\/|$)/i, 'sign_in_click'],
        [/^\/(contact|contact-us|get-in-touch)(\/|$)/i, 'contact_click']
    ];
    var FILES = /\.(pdf|docx?|xlsx?|pptx?|csv|zip|rar|7z|apk|dmg|exe|msi|epub)$/i;

    function onClick(e) {
        var t = e.target;
        if (!t || t.nodeType !== 1) t = t && t.parentElement;
        if (!t) return;
        var el = t.closest('a,button,[role="button"],input,select,textarea,label,summary,[data-dsbh-track]') || t;
        var r = el.getBoundingClientRect();
        var kb = !e.clientX && !e.clientY && e.detail === 0; // keyboard activation
        var cx = kb ? r.left + r.width / 2 : e.clientX, cy = kb ? r.top + r.height / 2 : e.clientY;
        var px = Math.round(cx + W.scrollX), py = Math.round(cy + W.scrollY);
        var rx = r.width ? Math.round(Math.max(0, Math.min(1, (cx - r.left) / r.width)) * 1000) : 500;
        var ry = r.height ? Math.round(Math.max(0, Math.min(1, (cy - r.top) / r.height)) * 1000) : 500;
        var tag = el.tagName.toLowerCase();
        var a = el.closest('a[href]'), href = '', host = '', path = '';
        if (a) {
            var raw = a.getAttribute('href') || '';
            if (/^tel:/i.test(raw)) href = 'tel:';
            else if (/^mailto:/i.test(raw)) href = 'mailto:';
            else if (raw.charAt(0) === '#') href = raw.slice(0, 120);
            else {
                try {
                    var u = new URL(raw, location.href);
                    if (u.origin === location.origin) { path = u.pathname; href = (u.pathname + u.hash).slice(0, 255); }
                    else if (/^https?:$/.test(u.protocol)) { host = u.hostname.replace(/^www\./, ''); href = (host + u.pathname).slice(0, 255); }
                } catch (err) {}
            }
        }
        var text = '';
        if (/^(input|textarea|select)$/.test(tag)) {
            // never what someone typed: only a button's own words, or the field's label
            var ty = (el.getAttribute('type') || '').toLowerCase();
            text = /^(submit|button|reset)$/.test(ty) ? (el.value || el.getAttribute('aria-label') || '') : (el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.name || '');
        } else {
            text = el.getAttribute('aria-label') || el.innerText || el.getAttribute('title') || el.getAttribute('alt') || '';
            if (!clean(text, 5)) { var img = el.querySelector && el.querySelector('img[alt]'); if (img) text = img.getAttribute('alt'); }
        }
        // rage: 3 clicks within 800 ms within 30 px
        var nowT = Date.now();
        recent = recent.filter(function (c) { return nowT - c[0] < 800; });
        recent.push([nowT, px, py]);
        var near = recent.filter(function (c) { return Math.abs(c[1] - px) < 30 && Math.abs(c[2] - py) < 30; }).length;
        var rage = near >= 3 ? 1 : 0;
        var sel = pathOf(el);
        if (rage && !raged[sel]) { raged[sel] = 1; track('rage_click', clean(text, 60) || sel.slice(-60)); }

        clicksQ.push([px, py, sel, rx, ry, tag.slice(0, 12), clean(text, 80), href, rage]);
        if (clicksQ.length >= 15) flush();
        else if (!flushSoon) flushSoon = setTimeout(function () { flushSoon = null; flush(); }, 4000);

        // actions from the click
        var share = /facebook\.com\/sharer|facebook\.com\/dialog\/share|(twitter|x)\.com\/intent|pinterest\.[a-z.]+\/pin\/create|linkedin\.com\/sharing|wa\.me\/|whatsapp\.com\/send|t\.me\/share|reddit\.com\/submit|threads\.(net|com)\/intent/.exec(href);
        var file = a && FILES.test(path || href.split('#')[0]);
        if (share) track('share', share[0].replace(/\\/g, '').split(/[./]/)[0]);
        else if (file) track('download', (path || href).split('/').pop().slice(0, 160));
        else if (host) track('outbound', href);
        else if (href === 'tel:' || href === 'mailto:') track('contact_click', href === 'tel:' ? 'phone' : 'email');
        else if (path) {
            for (var i = 0; i < CTA.length; i++) if (CTA[i][0].test(path)) { track(CTA[i][1], clean(text, 80) || path); break; }
        }
        var tr = t.closest('[data-dsbh-track]');
        if (tr) { var parts = (tr.getAttribute('data-dsbh-track') || '').split('|'); track(parts[0], parts[1] || clean(text, 80)); }
    }
    D.addEventListener('click', onClick, true);

    // videos and sounds on the page (embedded players are counted as engaged time while focused)
    D.addEventListener('play', function (e) {
        var m = e.target;
        if (!m || !/^(VIDEO|AUDIO)$/.test(m.tagName)) return;
        playing++;
        if (!m.__dsbhPlayed) { m.__dsbhPlayed = 1; track('video_play', clean(m.getAttribute('title') || m.getAttribute('aria-label') || (m.currentSrc || '').split('/').pop(), 160)); }
    }, true);
    ['pause', 'ended'].forEach(function (t) {
        D.addEventListener(t, function (e) { if (e.target && /^(VIDEO|AUDIO)$/.test(e.target.tagName) && playing > 0) playing--; }, true);
    });

    // forms sent: by where they go, else by their name or id
    var FORMS = [
        [/(register|sign-?up|signup|join|create-account)/i, 'sign_up_submit'],
        [/(login|log-in|sign-?in|signin)/i, 'sign_in_submit'],
        [/(subscribe|newsletter|mailchimp|list-manage)/i, 'subscribe_submit'],
        [/(contact|inquir|enquir|quote|booking|message)/i, 'contact_submit']
    ];
    D.addEventListener('submit', function (e) {
        var f = e.target, action = '', name = '';
        if (!f || f.tagName !== 'FORM') return;
        try { action = new URL(f.getAttribute('action') || location.href, location.href).pathname; } catch (err) { return; }
        name = clean(f.getAttribute('name') || f.getAttribute('id') || f.getAttribute('aria-label') || '', 60);
        var method = (f.getAttribute('method') || 'get').toLowerCase(), probe = action + ' ' + name + ' ' + (f.className || '');
        if (method === 'get' && f.querySelector('input[type="search"],input[name="q"],input[name="s"],input[name="search"]')) {
            var box = f.querySelector('input[type="search"],input[name="q"],input[name="s"],input[name="search"]');
            var v = clean(box && box.value, 80).toLowerCase();
            if (v.length >= 2) track('search', v);
            return;
        }
        for (var i = 0; i < FORMS.length; i++) if (FORMS[i][0].test(probe)) { track(FORMS[i][1], info.u); return; }
        track('form_submit', name || action);
    }, true);

    // ------------------------------------------------------------ sending

    function flush(final) {
        if (!recording || !pid) return;
        var d = { s: S.id, v: vid, n: S.n ? 1 : 0, p: pid, e: engaged, d: maxScroll, h: docH(), w: W.innerWidth, vh: W.innerHeight };
        if (!sentInfo) {
            if (!info.lt) {
                var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
                if (nav) info.lt = Math.round(nav.loadEventEnd || nav.domContentLoadedEventEnd || 0);
            }
            d.i = info;
        }
        if (clicksQ.length) d.c = clicksQ.splice(0, 40);
        if (evQ.length) d.x = evQ.splice(0, 30);
        var a = sectionArray();
        if (a.length) d.a = a;
        var sig = JSON.stringify([d.e, d.d, d.a, !!d.c, !!d.x, !!d.i]);
        if (sig === lastSent && !final) return;
        lastSent = sig;
        var body = JSON.stringify(d), sent = false;
        if (final && navigator.sendBeacon) {
            try { sent = navigator.sendBeacon(ENDPOINT, new Blob([body], { type: 'text/plain' })); } catch (e) { sent = false; }
            if (sent) { sentInfo = true; return; }
        }
        try {
            fetch(ENDPOINT, { method: 'POST', mode: 'cors', body: body, keepalive: body.length < 60000, credentials: 'omit', headers: { 'Content-Type': 'text/plain' } })
                .then(function (r) { if (r.ok) sentInfo = true; })
                .catch(function () {});
        } catch (e) {}
    }

    D.addEventListener('visibilitychange', function () {
        if (D.visibilityState === 'hidden') { touchSession(); flush(true); }
        else act();
    });
    W.addEventListener('pagehide', function () { flush(true); });
    // back/forward cache: the page comes back as a new view
    W.addEventListener('pageshow', function (e) {
        if (e.persisted) { startView(''); setTimeout(function () { flush(); }, 600); }
    });

    function start() {
        startView(D.referrer || '');
        setInterval(tick, 1000);
        // the view itself: soon after load, once the layout has settled
        var go = function () { setTimeout(function () { measureScroll(); flush(); }, 800); };
        if (D.readyState === 'complete') go(); else W.addEventListener('load', go);
        for (var i = 0; i < queued.length; i++) track.apply(null, queued[i]);
    }
    if (D.prerendering) D.addEventListener('prerenderingchange', start, { once: true });
    else start();
})();
