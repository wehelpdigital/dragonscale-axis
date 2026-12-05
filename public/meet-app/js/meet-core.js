/*
 * DS AXIS Meet: shared client code for the meeting page (window.Meet).
 *
 *   Meet.C                 the page config (window.MEET, MeetRoomController@show)
 *   Meet.on/off/emit       a tiny event bus between the parts of the page
 *   Meet.api(name, body)   a call to /api/meet/v1/* as this participant
 *   Meet.now()             the server's clock in ms (corrected by every poll)
 *   Meet.stageT()          seconds on the room's stage clock (same for everyone)
 *   Meet.signal(to, kind, data)   WebRTC offers/answers/candidates, batched
 *   Meet.startPolling()    presence, signals, chat, scene and people, about once a second
 *
 * Classic script, no build step. Order on the page: Studio's compositor
 * (studio-core/-render/-fx/-stickers/-decor/-calendar/-occasions), then
 * meet-core, meet-sfx, meet-backgrounds, meet-media, meet-rtc, meet-stage,
 * meet-recorder, meet-ui.
 */
(function () {
    'use strict';

    const Meet = window.Meet = window.Meet || {};
    const C = Meet.C = window.MEET || {};

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    Meet.esc = function (v) {
        return String(v === undefined || v === null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    };
    Meet.clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    Meet.sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    Meet.uid = function (prefix) {
        const a = new Uint8Array(9);
        crypto.getRandomValues(a);
        return (prefix || '') + Array.from(a, (b) => b.toString(36).padStart(2, '0')).join('').slice(0, 14);
    };
    Meet.fmt = function (sec) {
        sec = Math.max(0, Math.floor(sec || 0));
        const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
    };
    Meet.initials = function (name) {
        const w = String(name || '?').trim().split(/\s+/).filter(Boolean);
        return ((w[0] || '?').charAt(0) + (w.length > 1 ? w[w.length - 1].charAt(0) : '')).toUpperCase();
    };
    /** A stable colour per person (their avatar and tile). */
    Meet.colorFor = function (id) {
        let h = 0;
        for (const ch of String(id || '')) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
        return 'hsl(' + (h % 360) + ', 55%, 42%)';
    };
    // ------------------------------------------------------------------
    // Phones (2026-12-06: a guest on a phone had no camera, no mic and saw
    // nobody's camera)
    // ------------------------------------------------------------------

    const UA = navigator.userAgent || '';
    Meet.ios = /iPad|iPhone|iPod/.test(UA) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    Meet.android = /Android/i.test(UA);
    Meet.mobile = Meet.ios || Meet.android || /Mobi/i.test(UA);
    /**
     * An app's built-in browser (Messenger, Facebook, Instagram, LINE, Viber,
     * TikTok, an Android WebView...): they usually refuse the camera and the
     * microphone, so the page asks to open the link in Chrome or Safari.
     */
    Meet.inApp = /FBAN|FBAV|FB_IAB|FBIOS|FB4A|Messenger|Instagram|Line\/|MicroMessenger|Viber|TikTok|musical_ly|Snapchat|Twitter for|; wv\)/i.test(UA);

    /**
     * iPhone Safari does not draw (or even play) a video that is not in the
     * page, so every <video>/<audio> the meeting uses lives in a hidden
     * corner of the page instead of off-page.
     */
    let pool = null;
    Meet.pool = function (el, keepSound) {
        if (!pool) {
            pool = document.createElement('div');
            pool.id = 'mtMediaPool';
            pool.setAttribute('aria-hidden', 'true');
            pool.style.cssText = 'position:fixed;left:0;top:0;width:2px;height:2px;overflow:hidden;opacity:0.01;pointer-events:none;z-index:-1;';
            (document.body || document.documentElement).appendChild(pool);
        }
        if (el.tagName === 'VIDEO') {
            if (!keepSound) {
                el.muted = true;
                el.setAttribute('muted', '');
            }
            el.playsInline = true;
            el.setAttribute('playsinline', '');
            el.setAttribute('webkit-playsinline', '');
            el.autoplay = true;
            el.style.cssText = 'width:2px;height:2px;';
        } else {
            el.setAttribute('playsinline', '');
            el.autoplay = true;
        }
        if (el.parentNode !== pool) pool.appendChild(el);
        return el;
    };
    /** Drops a pooled element (its stream let go). */
    Meet.unpool = function (el) {
        if (!el) return;
        try {
            el.srcObject = null;
        } catch (e) { /* not a stream */ }
        if (el.parentNode) el.parentNode.removeChild(el);
    };

    Meet.toast = function (type, message, title) {
        if (window.toastr) {
            (toastr[type] || toastr.info)(message, title || '');
            return;
        }
        console.log('[' + type + ']', message);
    };

    // ------------------------------------------------------------------
    // Events
    // ------------------------------------------------------------------

    const handlers = new Map();
    Meet.on = function (name, fn) {
        if (!handlers.has(name)) handlers.set(name, new Set());
        handlers.get(name).add(fn);
        return () => Meet.off(name, fn);
    };
    Meet.off = (name, fn) => handlers.has(name) && handlers.get(name).delete(fn);
    Meet.emit = function (name, ...args) {
        const set = handlers.get(name);
        if (!set) return;
        for (const fn of Array.from(set)) {
            try {
                fn(...args);
            } catch (e) {
                console.error('Meet: a "' + name + '" handler failed', e);
            }
        }
    };

    // ------------------------------------------------------------------
    // Session (who I am in this room) and the API
    // ------------------------------------------------------------------

    /** This page load: a peer that reloads gets the same peerId but a new instance, so the others start fresh with it. */
    Meet.instance = Meet.uid('i');
    Meet.me = { peerId: null, secret: null, role: 'guest', status: 'new', name: '', headline: '' };
    const storeKey = 'meet:' + C.code;

    Meet.saved = function () {
        try {
            return JSON.parse(sessionStorage.getItem(storeKey) || 'null');
        } catch (e) {
            return null;
        }
    };
    Meet.save = function () {
        try {
            sessionStorage.setItem(storeKey, JSON.stringify({ peerId: Meet.me.peerId, secret: Meet.me.secret, name: Meet.me.name, headline: Meet.me.headline }));
        } catch (e) { /* private mode: a reload joins as someone new */ }
    };
    Meet.forget = function () {
        try {
            sessionStorage.removeItem(storeKey);
        } catch (e) { /* nothing kept */ }
    };

    Meet.isHost = () => Meet.me.role === 'host' || Meet.me.role === 'cohost';

    Meet.api = async function (name, body, method) {
        const url = (C.api || {})[name];
        if (!url) throw new Error('Unknown call: ' + name);
        const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
        if (Meet.me.peerId) {
            headers['X-Meet-Peer'] = Meet.me.peerId;
            headers['X-Meet-Secret'] = Meet.me.secret;
        }
        const t0 = Date.now();
        const res = await fetch(url, { method: method || 'POST', headers, body: method === 'GET' ? undefined : JSON.stringify(body || {}), credentials: 'same-origin', cache: 'no-store' });
        const t1 = Date.now();
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }
        if (!res.ok || !data || data.success === false) {
            const err = new Error((data && data.message) || ('The server answered ' + res.status + '.'));
            err.status = res.status;
            err.data = data;
            throw err;
        }
        if (data.data && typeof data.data.now === 'number') clockSample(data.data.now, t0, t1);
        return data.data || {};
    };

    // ------------------------------------------------------------------
    // Clock: the server's time, so every browser agrees on the stage clock
    // ------------------------------------------------------------------

    let offset = 0, bestRtt = Infinity, samples = 0;
    function clockSample(serverMs, t0, t1) {
        const rtt = t1 - t0;
        // keep the sample with the shortest round trip; let it age so a drift is followed
        bestRtt = Math.min(bestRtt * 1.02 + 2, 1e9);
        if (rtt <= bestRtt || samples < 3) {
            bestRtt = Math.min(bestRtt, rtt);
            const est = serverMs + rtt / 2 - t1;
            offset = samples ? offset * 0.6 + est * 0.4 : est;
            samples++;
        }
    }
    Meet.now = () => Date.now() + offset;
    Meet.epochMs = 0;
    Meet.stageT = () => (Meet.epochMs ? Math.max(0, (Meet.now() - Meet.epochMs) / 1000) : performance.now() / 1000);

    // ------------------------------------------------------------------
    // Signals (batched, so a burst of ICE candidates is one request)
    // ------------------------------------------------------------------

    let outbox = [], flushTimer = null;
    Meet.fastUntil = 0;
    Meet.signal = function (to, kind, data) {
        outbox.push({ to: to || null, kind, data: Object.assign({ n: Meet.instance }, data) });
        Meet.fastUntil = Date.now() + 6000;
        if (!flushTimer) flushTimer = setTimeout(flush, 40);
    };
    async function flush() {
        flushTimer = null;
        if (!outbox.length) return;
        const batch = outbox.splice(0, 50);
        try {
            await Meet.api('signal', { signals: batch });
        } catch (e) {
            if (!e.status || e.status >= 500 || e.status === 429) {
                outbox = batch.concat(outbox); // try again shortly
                await Meet.sleep(800);
            } else {
                console.warn('Meet: signals refused', e.message);
            }
        }
        if (outbox.length) flushTimer = setTimeout(flush, 30);
    }

    // ------------------------------------------------------------------
    // Polling
    // ------------------------------------------------------------------

    const cursor = { sig: 0, chat: 0, sv: 0 };
    let meta = {}, metaDirty = false, polling = false, fails = 0, pollNow = null;
    Meet.meta = () => meta;
    Meet.setMeta = function (patch) {
        meta = Object.assign({}, meta, patch, { inst: Meet.instance });
        metaDirty = true;
        Meet.emit('meta', meta);
    };
    Meet.people = new Map(); // peerId -> participant (from the last poll)
    Meet.waiting = [];
    Meet.room = { title: C.title, settings: C.settings || {}, locked: false, status: 'live' };
    Meet.recordingOn = false;

    Meet.pollSoon = function () {
        if (pollNow) pollNow();
    };

    Meet.startPolling = function () {
        if (polling) return;
        polling = true;
        (async function loop() {
            while (polling) {
                const started = Date.now();
                try {
                    const body = { sig: cursor.sig, chat: cursor.chat, sv: cursor.sv };
                    if (metaDirty) {
                        body.meta = meta;
                        metaDirty = false;
                    }
                    const d = await Meet.api('poll', body);
                    if (fails >= 3) Meet.emit('online');
                    fails = 0;
                    handlePoll(d);
                } catch (e) {
                    fails++;
                    metaDirty = true;
                    if (e.status === 401 || e.status === 404 || e.status === 410) {
                        Meet.emit('status', 'gone', e.message);
                        polling = false;
                        break;
                    }
                    if (fails === 3) Meet.emit('offline', e.message);
                }
                if (!polling) break;
                const waiting = Meet.me.status === 'waiting';
                let gap = waiting ? 2000 : Date.now() < Meet.fastUntil ? 350 : document.hidden ? 1600 : 1000;
                if (fails) gap = Math.min(10000, 1000 * Math.pow(1.6, fails));
                const wait = Math.max(60, gap - (Date.now() - started));
                await new Promise((resolve) => {
                    const t = setTimeout(resolve, wait);
                    pollNow = () => {
                        clearTimeout(t);
                        pollNow = null;
                        resolve();
                    };
                });
                pollNow = null;
            }
        })();
    };
    Meet.stopPolling = () => (polling = false);

    function handlePoll(d) {
        const before = Meet.me.status;
        if (d.status && d.status !== before) {
            Meet.me.status = d.status;
            if (d.role) Meet.me.role = d.role;
            Meet.emit('status', d.status, before);
        }
        if (d.status !== 'in') return;
        if (d.role && d.role !== Meet.me.role) {
            Meet.me.role = d.role;
            Meet.emit('role', d.role);
        }
        if (d.epochMs && d.epochMs !== Meet.epochMs) {
            Meet.epochMs = d.epochMs;
            Meet.emit('epoch', d.epochMs);
        }
        if (d.room) {
            const was = Meet.room;
            Meet.room = Object.assign({}, was, d.room);
            Meet.emit('room', Meet.room, was);
        }
        if (typeof d.recording === 'boolean' && d.recording !== Meet.recordingOn) {
            Meet.recordingOn = d.recording;
            Meet.emit('recording', d.recording);
        }
        if (Array.isArray(d.participants)) {
            const next = new Map();
            for (const p of d.participants) next.set(p.peerId, p);
            // renamed (by me on another page load, or by a host): my own name follows the server
            const mine = next.get(Meet.me.peerId);
            if (mine && (mine.name !== Meet.me.name || (mine.headline || '') !== (Meet.me.headline || ''))) {
                Meet.me.name = mine.name;
                Meet.me.headline = mine.headline || '';
                Meet.save();
                Meet.emit('me-renamed', Meet.me);
            }
            const prev = Meet.people;
            Meet.people = next;
            Meet.emit('people', next, prev);
        }
        if (Array.isArray(d.waiting)) {
            const changed = JSON.stringify(d.waiting.map((w) => w.peerId)) !== JSON.stringify(Meet.waiting.map((w) => w.peerId));
            Meet.waiting = d.waiting;
            if (changed) Meet.emit('waiting', d.waiting);
        }
        if (Array.isArray(d.signals)) {
            for (const s of d.signals) {
                cursor.sig = Math.max(cursor.sig, s.id);
                Meet.emit('signal', s);
            }
            if (d.signals.length) Meet.fastUntil = Date.now() + 5000;
        }
        if (Array.isArray(d.chat)) {
            for (const m of d.chat) {
                cursor.chat = Math.max(cursor.chat, m.id);
                Meet.emit('chat', m, 'server');
            }
        }
        if (typeof d.sceneVersion === 'number') {
            if (d.scene && d.sceneVersion > cursor.sv) {
                cursor.sv = d.sceneVersion;
                Meet.emit('scene', d.scene, d.sceneVersion, 'server');
            } else {
                cursor.sv = Math.max(cursor.sv, d.sceneVersion);
            }
        }
    }
    /** The scene version this page has applied (data channels can bring a newer one before the server does). */
    Meet.sceneVersion = () => cursor.sv;
    Meet.bumpSceneVersion = (v) => (cursor.sv = Math.max(cursor.sv, v || 0));
    Meet.seed = function (d) {
        if (d.epochMs) Meet.epochMs = d.epochMs;
        if (d.sceneVersion) cursor.sv = d.sceneVersion;
    };

    // ------------------------------------------------------------------
    // A timer that keeps running in a background tab (a Worker's timers are
    // not slowed down like the page's): the stage keeps drawing, so a
    // recording does not freeze while the host is in another window.
    // ------------------------------------------------------------------

    Meet.ticker = function (fps, fn) {
        let worker = null;
        try {
            const src = 'let t=null;onmessage=(e)=>{clearInterval(t);if(e.data>0)t=setInterval(()=>postMessage(0),e.data);};';
            worker = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            worker.onmessage = () => fn();
            worker.postMessage(Math.round(1000 / fps));
        } catch (e) {
            const t = setInterval(fn, Math.round(1000 / fps));
            return { stop: () => clearInterval(t) };
        }
        return { stop: () => { worker.postMessage(0); worker.terminate(); } };
    };
})();
