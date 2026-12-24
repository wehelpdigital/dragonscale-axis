/*
 * DS AXIS Studio: shared client code (window.Studio).
 *
 *   Studio.api(method, url, body)       JSON request with the CSRF token (retried once on 419)
 *   Studio.upload(blob, info, progress) chunked upload into the Studio library
 *   Studio.probe(blob)                  kind, size, duration and a thumbnail of a file
 *   Studio.fetchBlob(url, progress)     a file as a Blob, with download progress
 *   Studio.sfx(name, sampleRate)        a built-in sound effect as samples
 *   Studio.mediabunny()                 the video encoder/decoder library, loaded once
 *   Studio.confirm(message, opts)       a yes / no question in a modal → Promise<boolean>
 *   Studio.ask(message, opts)           a question with a text box in a modal → Promise<string|null>
 *
 * Classic script (no build step): every Studio page loads it first.
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    Studio.esc = function (value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    };

    Studio.clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    Studio.uid = function (prefix) {
        return (prefix || 'i') + Math.random().toString(36).slice(2, 9) + Date.now().toString(36).slice(-4);
    };

    /** 75.4 → "1:15.4" (tenths when asked), 3725 → "1:02:05". */
    Studio.time = function (seconds, tenths) {
        seconds = Math.max(0, Number(seconds) || 0);
        const h = Math.floor(seconds / 3600);
        const m = Math.floor((seconds % 3600) / 60);
        const s = Math.floor(seconds % 60);
        let out = (h ? h + ':' + String(m).padStart(2, '0') : String(m)) + ':' + String(s).padStart(2, '0');
        if (tenths) {
            out += '.' + Math.floor((seconds * 10) % 10);
        }
        return out;
    };

    Studio.bytes = function (n) {
        n = Number(n) || 0;
        const units = ['B', 'KB', 'MB', 'GB'];
        let i = 0;
        while (n >= 1024 && i < units.length - 1) {
            n /= 1024;
            i++;
        }
        return (i === 0 ? n : n.toFixed(n < 10 ? 1 : 0)) + ' ' + units[i];
    };

    Studio.sleep = (ms) => new Promise((r) => setTimeout(r, ms));

    Studio.toast = function (type, message, title) {
        if (window.toastr) {
            window.toastr[type](message, title || '');
        } else {
            console[type === 'error' ? 'error' : 'log'](message);
        }
    };

    // ------------------------------------------------------------------
    // Questions in a modal (2026-12-09, the user: "there should be no alert
    // boxes, all modal only"): never the browser's confirm / prompt / alert.
    // ------------------------------------------------------------------

    /**
     * opts: title, ok (the button's words), cancel, danger (a red button),
     * icon (boxicons classes), and for Studio.ask: value, placeholder,
     * maxlength. Enter answers, Esc / Cancel / a click outside does not.
     * Opens over a modal that is already open (the scheduler's post, a
     * company in Settings) and gives it back its keyboard after.
     */
    function dialog(message, o, withInput) {
        o = o || {};
        const esc = Studio.esc;
        return new Promise((resolve) => {
            const el = document.createElement('div');
            el.className = 'modal fade studio-dialog';
            el.tabIndex = -1;
            el.setAttribute('aria-hidden', 'true');
            const icon = o.icon || (o.danger ? 'bx-error-circle text-danger' : withInput ? 'bx-edit text-primary' : 'bx-help-circle text-primary');
            el.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content">'
                + '<div class="modal-header"><h5 class="modal-title text-dark"><i class="bx ' + esc(icon) + ' me-2"></i>' + esc(o.title || (withInput ? 'Type it in' : 'Are you sure?')) + '</h5>'
                + '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
                + '<div class="modal-body">' + (message ? '<p class="text-dark mb-' + (withInput ? '2' : '0') + '" style="white-space:pre-line">' + esc(message) + '</p>' : '')
                + (withInput ? '<input type="text" class="form-control" data-answer>' : '') + '</div>'
                + '<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">' + esc(o.cancel || 'Cancel') + '</button>'
                + '<button type="button" class="btn ' + (o.danger ? 'btn-danger' : 'btn-primary') + '" data-ok>' + esc(o.ok || 'OK') + '</button></div>'
                + '</div></div>';
            document.body.appendChild(el);
            const field = el.querySelector('[data-answer]');
            if (field) {
                field.value = o.value === undefined || o.value === null ? '' : String(o.value);
                if (o.placeholder) field.placeholder = o.placeholder;
                if (o.maxlength) field.maxLength = o.maxlength;
            }
            // a modal already open: its focus trap rests while the question is asked
            const under = Array.from(document.querySelectorAll('.modal.show')).map((m) => window.bootstrap.Modal.getInstance(m)).filter(Boolean);
            under.forEach((m) => { try { m._focustrap.deactivate(); } catch (e) { /* older Bootstrap */ } });
            const modal = new window.bootstrap.Modal(el);
            let answer = withInput ? null : false;
            const ok = () => {
                answer = withInput ? field.value : true;
                modal.hide();
            };
            el.querySelector('[data-ok]').addEventListener('click', ok);
            if (field) field.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    ok();
                }
            });
            el.addEventListener('shown.bs.modal', () => {
                (field || el.querySelector('[data-ok]')).focus();
                if (field) field.select();
            });
            // Esc says no from the moment it shows (and never reaches a modal under it)
            const onKey = (e) => {
                if (e.key !== 'Escape') return;
                e.preventDefault();
                e.stopPropagation();
                modal.hide();
            };
            document.addEventListener('keydown', onKey, true);
            el.addEventListener('hidden.bs.modal', () => {
                document.removeEventListener('keydown', onKey, true);
                modal.dispose();
                el.remove();
                if (document.querySelector('.modal.show')) document.body.classList.add('modal-open');
                under.forEach((m) => { try { if (m._isShown) m._focustrap.activate(); } catch (e) { /* older Bootstrap */ } });
                resolve(answer);
            });
            modal.show();
            if (under.length) {
                // above the open modal and its backdrop
                el.style.zIndex = '1070';
                const backdrops = document.querySelectorAll('.modal-backdrop');
                if (backdrops.length) backdrops[backdrops.length - 1].style.zIndex = '1065';
            }
        });
    }
    Studio.confirm = (message, opts) => dialog(message, opts, false);
    Studio.ask = (message, opts) => dialog(message, opts, true);

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    function csrf() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    async function refreshCsrf() {
        try {
            const res = await fetch('/csrf-token', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await res.json();
            if (data && data.token) {
                document.querySelector('meta[name="csrf-token"]').setAttribute('content', data.token);
                return true;
            }
        } catch (e) { /* the retry below fails on its own */ }
        return false;
    }

    /** A JSON request; resolves with the JSON, rejects with an Error whose message is fit for the screen. */
    Studio.api = async function (method, url, body, options) {
        options = options || {};
        const send = () => {
            const headers = { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' };
            let payload;
            if (body instanceof Blob || body instanceof ArrayBuffer) {
                headers['Content-Type'] = 'application/octet-stream';
                payload = body;
            } else if (body !== undefined && body !== null && method !== 'GET') {
                headers['Content-Type'] = 'application/json';
                payload = JSON.stringify(body);
            }
            return fetch(url, { method, headers, body: payload, credentials: 'same-origin', signal: options.signal });
        };
        let res = await send();
        if (res.status === 419 && await refreshCsrf()) {
            res = await send();
        }
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }
        if (!res.ok || (data && data.success === false)) {
            let message = (data && (data.message || (data.errors && Object.values(data.errors)[0]))) || ('The server answered ' + res.status + '.');
            if (Array.isArray(message)) {
                message = message[0];
            }
            const err = new Error(message);
            err.status = res.status;
            err.data = data;
            throw err;
        }
        return data;
    };

    Studio.get = (url, params) => {
        const q = params ? '?' + new URLSearchParams(params).toString() : '';
        return Studio.api('GET', url + q);
    };

    // ------------------------------------------------------------------
    // A post that failed on one platform (2026-12-18, the user: "i can't do it anymore"): its
    // Retry beside the error wherever that is shown (Flows, Logs), not only in the Scheduler.
    // ------------------------------------------------------------------

    /**
     * Its buttons: Retry; "It went out" (ext: the Sharer extension posts it, so it may be there
     * already); the post in the Scheduler, to change it. f = { postId, targetId, ext }.
     */
    Studio.failedActs = (f, scheduler) => {
        if (!f) return '';
        const b = (act, label, cls, icon, title) => '<button type="button" class="btn btn-sm ' + cls + '" data-failed="' + act + '" data-post="' + Number(f.postId) + '" data-target="' + Number(f.targetId) + '" title="' + title + '"><i class="bx ' + icon + ' me-1"></i>' + label + '</button>';
        return b('retry', 'Retry', 'btn-warning', 'bx-revision', f.ext ? 'Posts it again. If the last try may have posted it, the extension looks for it first.' : 'Posts it again now')
            + (f.ext ? b('markPosted', 'It went out', 'btn-light', 'bx-check', 'It is there already: mark it as posted') : '')
            // 2026-12-24: or not on this platform at all (the post's other platforms are not changed)
            + b('cancelTarget', 'Cancel', 'btn-light', 'bx-x-circle', 'Do not post it on this platform. The other platforms of the post are not changed.')
            + (scheduler ? '<a class="btn btn-sm btn-light" href="' + Studio.esc(scheduler) + '?post=' + Number(f.postId) + '"><i class="bx bx-edit me-1"></i>Open in the Scheduler</a>' : '');
    };

    /** Their clicks inside root: url = the Scheduler's action, done() once it went through. */
    Studio.onFailedActs = (root, url, done) => {
        root.addEventListener('click', async (e) => {
            const btn = e.target.closest('[data-failed]');
            if (!btn || !root.contains(btn)) return;
            const body = { id: Number(btn.dataset.post), targetId: Number(btn.dataset.target), action: btn.dataset.failed };
            if (body.action === 'markPosted') {
                const at = await Studio.ask('The address of the post, to link it (optional).', { title: 'Mark it as posted', placeholder: 'https://', ok: 'Mark as posted', icon: 'bx-check-circle text-success' });
                if (at === null) return;
                body.url = at.trim();
            }
            if (body.action === 'cancelTarget' && !(await Studio.confirm('It will not be posted on this platform. The other platforms of the post are not changed.', { title: 'Cancel it on this platform?', ok: 'Cancel it there', cancel: 'Keep', danger: true }))) return;
            const mine = Array.from(root.querySelectorAll('[data-failed][data-target="' + body.targetId + '"]'));
            mine.forEach((b) => { b.disabled = true; });
            try {
                const res = await Studio.api('POST', url, body);
                Studio.toast('success', res.message);
                await done();
            } catch (err) {
                Studio.toast('error', err.message, 'Error!');
                mine.forEach((b) => { b.disabled = false; });
            }
        });
    };

    // ------------------------------------------------------------------
    // Media: probing, thumbnails, downloads
    // ------------------------------------------------------------------

    Studio.kindOf = function (mime, name) {
        mime = String(mime || '');
        if (mime.startsWith('video/')) return 'video';
        if (mime.startsWith('image/')) return 'image';
        if (mime.startsWith('audio/')) return 'audio';
        const ext = String(name || '').split('.').pop().toLowerCase();
        if (['mp4', 'mov', 'webm', 'mkv', 'm4v'].includes(ext)) return 'video';
        if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext)) return 'image';
        if (['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'opus'].includes(ext)) return 'audio';
        return null;
    };

    function once(target, event, timeout) {
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                target.removeEventListener(event, ok);
                reject(new Error('Timed out waiting for ' + event));
            }, timeout || 15000);
            function ok(e) {
                clearTimeout(timer);
                target.removeEventListener(event, ok);
                resolve(e);
            }
            target.addEventListener(event, ok);
        });
    }
    Studio.once = once;

    /** A frame of a video/image as a small JPEG data URL. */
    Studio.snapshot = function (source, sw, sh, maxSide) {
        maxSide = maxSide || 480;
        const scale = Math.min(1, maxSide / Math.max(sw, sh));
        const c = document.createElement('canvas');
        c.width = Math.max(2, Math.round(sw * scale));
        c.height = Math.max(2, Math.round(sh * scale));
        c.getContext('2d').drawImage(source, 0, 0, c.width, c.height);
        try {
            return c.toDataURL('image/jpeg', 0.72);
        } catch (e) {
            return null;
        }
    };

    /**
     * What a file is: {kind, width, height, duration, thumb}. A MediaRecorder
     * WebM says its duration is Infinity until the end is sought once.
     */
    Studio.probe = async function (blob, name) {
        const kind = Studio.kindOf(blob.type, name || blob.name);
        const url = URL.createObjectURL(blob);
        try {
            if (kind === 'image') {
                const img = new Image();
                img.src = url;
                await img.decode();
                return { kind, width: img.naturalWidth, height: img.naturalHeight, duration: null, thumb: Studio.snapshot(img, img.naturalWidth, img.naturalHeight) };
            }
            if (kind === 'audio') {
                const a = document.createElement('audio');
                a.preload = 'metadata';
                a.src = url;
                await once(a, 'loadedmetadata');
                return { kind, width: null, height: null, duration: isFinite(a.duration) ? a.duration : null, thumb: null };
            }
            if (kind === 'video') {
                const v = document.createElement('video');
                v.preload = 'auto';
                v.muted = true;
                v.playsInline = true;
                v.src = url;
                await once(v, 'loadedmetadata');
                let duration = v.duration;
                if (!isFinite(duration)) {
                    v.currentTime = 1e7;
                    await once(v, 'durationchange', 8000).catch(() => null);
                    duration = isFinite(v.duration) ? v.duration : null;
                }
                const at = duration ? Math.min(0.8, duration / 3) : 0;
                v.currentTime = at;
                await once(v, 'seeked', 8000).catch(() => null);
                const thumb = v.videoWidth ? Studio.snapshot(v, v.videoWidth, v.videoHeight) : null;
                return { kind, width: v.videoWidth || null, height: v.videoHeight || null, duration, thumb };
            }
            return { kind: null };
        } finally {
            URL.revokeObjectURL(url);
        }
    };

    /** Bytes per piece when downloading a file (Studio.fetchBlob). */
    Studio.fetchPiece = 8 * 1024 * 1024;

    /**
     * Downloads a file into a Blob, reporting 0..1. In pieces (HTTP Range
     * requests): on the production bucket every byte passes through PHP, and
     * one long request for a whole video can be cut off half-way (Chrome then
     * says only "network error"). Each piece is a short request, retried when
     * the connection drops. A server that ignores Range (200) is read whole.
     */
    Studio.fetchBlob = async function (url, onProgress, signal) {
        const piece = Studio.fetchPiece;
        const get = async (from, to) => {
            for (let tries = 0; ; tries++) {
                try {
                    const res = await fetch(url, { credentials: 'same-origin', signal, headers: { Range: 'bytes=' + from + '-' + to } });
                    if (res.status !== 206 && res.status !== 200) {
                        const err = new Error('the server answered ' + res.status);
                        err.status = res.status;
                        throw err;
                    }
                    return { res, buf: await res.arrayBuffer() };
                } catch (e) {
                    const fatal = (signal && signal.aborted) || (e.status && e.status < 500 && e.status !== 429);
                    if (fatal || tries >= 3) {
                        throw new Error(e.status ? 'Could not load the file (' + e.message + ').' : 'The connection dropped while loading the file. Check the internet connection and try again.');
                    }
                    await Studio.sleep(800 * (tries + 1));
                }
            }
        };
        const first = await get(0, piece - 1);
        const type = first.res.headers.get('Content-Type') || '';
        if (first.res.status === 200) {
            onProgress && onProgress(1);
            return new Blob([first.buf], { type });
        }
        const total = Number(String(first.res.headers.get('Content-Range') || '').split('/')[1]) || first.buf.byteLength;
        const parts = [first.buf];
        let got = first.buf.byteLength;
        onProgress && onProgress(Math.min(1, got / total));
        while (got < total) {
            const next = await get(got, Math.min(total, got + piece) - 1);
            if (!next.buf.byteLength) throw new Error('Could not load the file (an empty piece came back).');
            parts.push(next.buf);
            got += next.buf.byteLength;
            onProgress && onProgress(Math.min(1, got / total));
        }
        return new Blob(parts, { type });
    };

    // ------------------------------------------------------------------
    // Chunked upload into the library
    // ------------------------------------------------------------------

    /**
     * info: {kind?, name, source, projectId?, meta?, width?, height?, duration?, thumb?}
     * Resolves with the media row ({id, url, ...}).
     */
    Studio.upload = async function (blob, info, onProgress) {
        info = info || {};
        const routes = Studio.routes || {};
        let probe = {};
        if (info.width === undefined || info.duration === undefined || info.thumb === undefined) {
            try {
                probe = await Studio.probe(blob, info.name);
            } catch (e) {
                probe = {};
            }
        }
        const kind = info.kind || probe.kind || Studio.kindOf(blob.type, info.name);
        if (!kind) {
            throw new Error('This kind of file cannot be used here: ' + (info.name || blob.type));
        }
        const start = await Studio.api('POST', routes.uploadStart, {
            kind,
            name: info.name || ('studio-' + kind),
            mime: blob.type || 'application/octet-stream',
            size: blob.size,
            source: info.source || 'upload',
            projectId: info.projectId || null,
            meta: info.meta || null,
        });
        const key = start.data.uploadKey;
        const size = start.data.chunkSize;
        const parts = Math.max(1, Math.ceil(blob.size / size));
        try {
            for (let i = 0; i < parts; i++) {
                const piece = blob.slice(i * size, Math.min(blob.size, (i + 1) * size));
                let tries = 0;
                for (;;) {
                    try {
                        await Studio.api('POST', routes.uploadChunk + '?key=' + encodeURIComponent(key) + '&index=' + i, piece);
                        break;
                    } catch (e) {
                        tries++;
                        if (tries >= 4 || (e.status && e.status < 500 && e.status !== 429 && e.status !== 419)) {
                            throw e;
                        }
                        await Studio.sleep(800 * tries);
                    }
                }
                onProgress && onProgress((i + 1) / parts);
            }
            const done = await Studio.api('POST', routes.uploadFinish, {
                key,
                width: info.width !== undefined ? info.width : (probe.width || null),
                height: info.height !== undefined ? info.height : (probe.height || null),
                duration: info.duration !== undefined ? info.duration : (probe.duration || null),
                thumb: info.thumb !== undefined ? info.thumb : (probe.thumb || null),
            });
            return done.data;
        } catch (e) {
            Studio.api('POST', routes.uploadAbort, { key }).catch(() => null);
            throw e;
        }
    };

    Studio.download = function (blob, name) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        setTimeout(() => {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 4000);
    };

    // ------------------------------------------------------------------
    // Built-in sound effects (synthesised: no file, no licence)
    // ------------------------------------------------------------------

    Studio.SFX = {
        pop: { label: 'Pop', seconds: 0.18 },
        bubble: { label: 'Bubble pop', seconds: 0.16 },
        swell: { label: 'Soft swell', seconds: 0.75 },
        ding: { label: 'Ding', seconds: 1.3 },
        chime: { label: 'Chime', seconds: 1.4 },
        whoosh: { label: 'Whoosh', seconds: 0.7 },
        click: { label: 'Click', seconds: 0.05 },
        boom: { label: 'Boom', seconds: 1.0 },
        tick: { label: 'Tick', seconds: 0.08 },
    };

    const sfxCache = new Map();

    /** A sound effect as one Float32Array of mono samples at `rate`. */
    Studio.sfx = function (name, rate) {
        const key = name + '@' + rate;
        if (sfxCache.has(key)) return sfxCache.get(key);
        const def = Studio.SFX[name];
        if (!def) return null;
        const n = Math.ceil(def.seconds * rate);
        const out = new Float32Array(n);
        const tau = Math.PI * 2;
        let seed = 12345;
        const noise = () => {
            seed = (seed * 1103515245 + 12345) & 0x7fffffff;
            return (seed / 0x3fffffff) - 1;
        };
        if (name === 'pop') {
            let phase = 0;
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                const f = 220 + 900 * Math.exp(-t * 40);
                phase += tau * f / rate;
                out[i] = Math.sin(phase) * Math.exp(-t * 28) * 0.9;
            }
        } else if (name === 'ding' || name === 'chime') {
            const notes = name === 'ding' ? [[1318.5, 0]] : [[987.8, 0], [1318.5, 0.16]];
            for (const [f, at] of notes) {
                for (let i = Math.floor(at * rate); i < n; i++) {
                    const t = i / rate - at;
                    const env = Math.exp(-t * 3.2) * Math.min(1, t * 400);
                    out[i] += (Math.sin(tau * f * t) * 0.55 + Math.sin(tau * f * 2.01 * t) * 0.2 + Math.sin(tau * f * 3.02 * t) * 0.08) * env * 0.7;
                }
            }
        } else if (name === 'whoosh') {
            // band-passed noise sweeping up then fading (state-variable filter)
            let low = 0, band = 0;
            for (let i = 0; i < n; i++) {
                const t = i / n;
                const fc = 300 + 3200 * Math.sin(Math.PI * t * 0.9);
                const f = 2 * Math.sin(Math.PI * fc / rate);
                const high = noise() - low - 0.7 * band;
                band += f * high;
                low += f * band;
                out[i] = band * Math.sin(Math.PI * t) * 0.6;
            }
        } else if (name === 'bubble') {
            // A bubble popping: a round tone whose pitch jumps up as it
            // bursts (about 420 Hz to 1.5 kHz in a few hundredths of a
            // second), a tiny click at the burst, gone in a blink.
            let phase = 0;
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                const f = 420 * (1 + 2.6 * (1 - Math.exp(-t * 30)));
                phase += tau * f / rate;
                const env = Math.min(1, t * 330) * Math.exp(-t * 28);
                const tone = Math.sin(phase) * 0.8 + Math.sin(phase * 2) * 0.12 * Math.exp(-t * 60);
                const tail = Math.min(1, (n - i) / (rate * 0.012)); // no click where it ends
                out[i] = (tone * env + noise() * 0.22 * Math.exp(-t * 900)) * tail;
            }
        } else if (name === 'swell') {
            // a soft airy lift (wide band of noise rising) that lands on a faint, high bell
            let low = 0, band = 0;
            const at = 0.42, bell = 1568;
            for (let i = 0; i < n; i++) {
                const t = i / n;
                const fc = 450 + 2300 * t;
                const f = 2 * Math.sin(Math.PI * fc / rate);
                const high = noise() - low - 0.95 * band;
                band += f * high;
                low += f * band;
                const s = i / rate;
                const air = band * Math.pow(Math.sin(Math.PI * Math.min(1, s / (at + 0.12))), 2) * 0.3;
                const ring = s >= at ? (Math.sin(tau * bell * (s - at)) * 0.7 + Math.sin(tau * bell * 2 * (s - at)) * 0.15) * Math.exp(-(s - at) * 9) * Math.min(1, (s - at) * 300) * 0.16 : 0;
                out[i] = air + ring;
            }
        } else if (name === 'click' || name === 'tick') {
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                out[i] = (name === 'tick' ? Math.sin(tau * 2400 * t) : noise()) * Math.exp(-t * (name === 'tick' ? 90 : 160)) * 0.7;
            }
        } else if (name === 'boom') {
            let phase = 0, low = 0;
            for (let i = 0; i < n; i++) {
                const t = i / rate;
                const f = 40 + 110 * Math.exp(-t * 9);
                phase += tau * f / rate;
                low += 0.05 * (noise() - low);
                out[i] = (Math.sin(phase) * 0.9 + low * 1.6) * Math.exp(-t * 4.2) * 0.85;
            }
        }
        sfxCache.set(key, out);
        return out;
    };

    /** The effect as an AudioBuffer of `ctx` (an AudioContext or OfflineAudioContext). */
    Studio.sfxBuffer = function (ctx, name) {
        const samples = Studio.sfx(name, ctx.sampleRate);
        if (!samples) return null;
        const buf = ctx.createBuffer(1, samples.length, ctx.sampleRate);
        buf.copyToChannel(samples, 0);
        return buf;
    };

    // ------------------------------------------------------------------
    // Mediabunny (MP4 encode/decode in the browser, WebCodecs)
    // ------------------------------------------------------------------

    let bunny = null;
    Studio.mediabunny = function () {
        if (!bunny) {
            bunny = import(Studio.mediabunnyUrl || '/studio-app/vendor/mediabunny.min.js');
        }
        return bunny;
    };

    Studio.canExport = function () {
        return typeof window.VideoEncoder === 'function' && typeof window.AudioEncoder === 'function' && typeof window.OfflineAudioContext === 'function';
    };
})();
