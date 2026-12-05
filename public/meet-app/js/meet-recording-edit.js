/*
 * DS AXIS Meet: "Edit a copy" of a saved recording (window.MeetEdit).
 *
 * The page (resources/views/meet/recording-edit.blade.php): the original
 * streams in a <video>; a zoomable timeline over the whole length shows a
 * strip of pictures (Mediabunny CanvasSink over UrlSource, a few dozen, from
 * the nearest key frames), the sound's peaks (the recording's small Opus
 * audio copy streamed through AudioSampleSink, else the video's own sound when
 * the file is small), the cuts (hatched red), the muted parts (striped) and
 * the blurs (bars on their own lane). The transcript sits beside it: click a
 * line to go there, tick lines and "Cut these lines". The preview follows the
 * edit: playback jumps over cuts, the sound goes off inside muted parts, blur
 * boxes are drawn live over the picture (CSS backdrop-filter). The draft is
 * saved by itself (meet-recording-edit-save).
 *
 * Edit JSON (version 1, App\Services\Meet\MeetEdit), times in seconds of the
 * ORIGINAL recording, boxes as fractions of the frame:
 *   {version: 1, cuts: [{s, e}], mutes: [{s, e}],
 *    blurs: [{id, s, e, x, y, w, h, style: 'blur'|'pixelate', strength: 0..1, label?}]}
 *
 * "Make the copy", all in this browser and with constant memory however long
 * the recording is (a 1-hour meeting is ~2.5 GB):
 *   - Input(UrlSource) reads the original by HTTP ranges (never the whole file);
 *   - the kept parts (the recording minus the cuts) are decoded one by one
 *     (VideoSampleSink / AudioSampleSink over [start, end)), each frame is
 *     drawn on a canvas of the source size, every blur on at that moment is
 *     drawn again over its box (ctx.filter blur, edges stretched so the frame's
 *     border never darkens; or pixelate: down to a tiny canvas, up again with
 *     smoothing off), and the canvas is encoded as H.264 (CanvasSource, a key
 *     frame every 2 s) at its new time (the source time minus the cut time
 *     before it); the sound is copied per kept part with silence inside the
 *     muted parts (20 ms fades) and a tiny fade at each join, re-timed sample
 *     by sample and encoded as AAC (the AAC encoder extension when the browser
 *     has none); picture and sound are fed together so the file interleaves;
 *   - Mp4OutputFormat (moov at the end) writes through a StreamTarget into a
 *     file on the browser's private disk (OPFS) via a worker with a sync
 *     access handle (the meet-recorder.js pattern);
 *   - Studio.upload (chunked) puts the file in the Studio library, the action
 *     `edited` links it to the recording, the private-disk file is removed.
 *
 * The pure parts (merge, normalize, kept, gainAt, screenBlurs, silentEnds,
 * bitrateFor...) and the render itself need no page, so they can be checked
 * on their own.
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const X = window.MeetEdit = window.MeetEdit || {};
    const C = window.MEET_EDIT || null;

    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const r3 = (n) => Math.round(n * 1000) / 1000;
    const r4 = (n) => Math.round(n * 10000) / 10000;
    const num = (v) => (v === null || v === undefined || v === '' ? NaN : Number(v));

    X.MIN_BOX = 0.02;
    X.MAX_ITEMS = 500;
    X.MUTE_FADE = 0.02;
    X.JOIN_FADE = 0.008;
    X.NO_BROWSER = 'Making the copy needs Google Chrome or Microsoft Edge on a computer: it uses the browser\'s video encoder (WebCodecs) and its private disk for the file.';

    class Stop extends Error {}
    X.Stop = Stop;

    // ------------------------------------------------------------------
    // Times and edits (pure)
    // ------------------------------------------------------------------

    X.fmt = (sec) => (Studio.time ? Studio.time(sec, true) : String(r3(sec)));

    /** "1:02.5", "62.5", "1:01:02" → seconds (null when it is not a time). */
    X.parseTime = function (v) {
        v = String(v === null || v === undefined ? '' : v).trim().replace(',', '.');
        if (!v) return null;
        if (/^\d+(\.\d+)?$/.test(v)) return Number(v);
        const m = /^(?:(\d+):)?(\d{1,3}):(\d{1,2}(?:\.\d+)?)$/.exec(v);
        if (!m) return null;
        return Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + Number(m[3]);
    };

    X.uid = () => 'b' + Math.random().toString(36).slice(2, 10);

    /** [{s, e}] sorted, overlapping or touching ranges joined. */
    X.merge = function (ranges) {
        const list = (ranges || []).filter((r) => r && isFinite(r.s) && isFinite(r.e) && r.e > r.s)
            .map((r) => ({ s: Number(r.s), e: Number(r.e) }))
            .sort((a, b) => a.s - b.s || a.e - b.e);
        const out = [];
        for (const r of list) {
            const last = out[out.length - 1];
            if (last && r.s <= last.e + 0.001) last.e = Math.max(last.e, r.e);
            else out.push(r);
        }
        return out;
    };

    /** An edit tidied the way the server keeps it: times inside [0, limit], cuts and mutes merged, boxes on the picture. */
    X.normalize = function (edit, limit) {
        edit = edit || {};
        const L = limit > 0 ? limit : Infinity;
        const range = (r) => {
            if (!r) return null;
            let s = num(r.s), e = num(r.e);
            if (!isFinite(s) || !isFinite(e)) return null;
            s = r3(clamp(s, 0, L));
            e = r3(clamp(e, 0, L));
            return e - s >= 0.01 ? { s, e } : null;
        };
        const cuts = X.merge((edit.cuts || []).map(range).filter(Boolean)).slice(0, X.MAX_ITEMS);
        const mutes = X.merge((edit.mutes || []).map(range).filter(Boolean)).slice(0, X.MAX_ITEMS);
        const seen = {};
        const blurs = (edit.blurs || []).map((b) => {
            const r = range(b);
            if (!r) return null;
            const w = clamp(isFinite(num(b.w)) ? num(b.w) : 0.2, X.MIN_BOX, 1);
            const h = clamp(isFinite(num(b.h)) ? num(b.h) : 0.2, X.MIN_BOX, 1);
            const x = clamp(isFinite(num(b.x)) ? num(b.x) : 0, 0, 1 - w);
            const y = clamp(isFinite(num(b.y)) ? num(b.y) : 0, 0, 1 - h);
            const id = typeof b.id === 'string' && /^[A-Za-z0-9_-]{1,40}$/.test(b.id) && !seen[b.id] ? b.id : X.uid();
            seen[id] = true;
            const o = {
                id, s: r.s, e: r.e, x: r4(x), y: r4(y), w: r4(Math.min(w, 1 - r4(x))), h: r4(Math.min(h, 1 - r4(y))),
                style: b.style === 'pixelate' ? 'pixelate' : 'blur',
                strength: r3(clamp(isFinite(num(b.strength)) ? num(b.strength) : 0.7, 0, 1)),
            };
            const label = String(b.label || '').replace(/\s+/g, ' ').trim().slice(0, 60);
            if (label) o.label = label;
            return o;
        }).filter(Boolean).sort((a, b) => a.s - b.s || a.e - b.e).slice(0, X.MAX_ITEMS);
        return { version: 1, cuts, mutes, blurs };
    };

    /**
     * The parts the copy keeps: [{a, b, o}] (o = where it starts on the copy).
     * A cut that reaches the recording's end as the server knows it (nominal)
     * runs to the file's real end (dur), so no sliver is left after it.
     */
    X.kept = function (cuts, dur, nominal) {
        const segs = [];
        let t = 0;
        for (const c of X.merge(cuts)) {
            const s = Math.max(0, c.s);
            let e = c.e;
            if (nominal > 0 && e >= nominal - 0.05) e = Math.max(e, dur);
            if (s >= dur) break;
            if (s - t >= 0.02) segs.push({ a: t, b: Math.min(s, dur) });
            t = Math.max(t, e);
        }
        if (dur - t >= 0.02) segs.push({ a: t, b: dur });
        let o = 0;
        segs.forEach((g) => {
            g.o = r3(o);
            o += g.b - g.a;
        });
        return segs;
    };

    X.keptLength = (cuts, dur, nominal) => X.kept(cuts, dur, nominal).reduce((n, g) => n + g.b - g.a, 0);

    /** Seconds cut before t (cuts merged). */
    X.removedBefore = function (t, cuts) {
        let gone = 0;
        for (const c of cuts) {
            if (c.s >= t) break;
            gone += Math.min(t, c.e) - c.s;
        }
        return gone;
    };

    /** t of the original on the copy (inside a cut: where the cut was). */
    X.toOut = (t, cuts) => Math.max(0, t - X.removedBefore(t, cuts));

    /** The copy's time back on the original (the first original moment that lands there). */
    X.toSource = function (t, cuts) {
        let src = t;
        for (const c of cuts) {
            if (c.s <= src + 1e-6) src += c.e - c.s;
            else break;
        }
        return src;
    };

    /** Index of the range of `list` (sorted) that holds t, else -1. */
    X.find = function (t, list) {
        for (let i = 0; i < list.length; i++) {
            if (t < list[i].s) return -1;
            if (t < list[i].e) return i;
        }
        return -1;
    };

    /** Seconds of [s, e] not cut. */
    X.keptOf = function (s, e, cuts) {
        let kept = Math.max(0, e - s);
        for (const c of cuts) {
            const a = Math.max(s, c.s), b = Math.min(e, c.e);
            if (b > a) kept -= b - a;
        }
        return Math.max(0, kept);
    };

    /** The sound's gain at t: 0 inside a muted part, fading over `fade` seconds just outside it. */
    X.gainAt = function (t, mutes, fade) {
        fade = fade === undefined ? X.MUTE_FADE : fade;
        let g = 1;
        for (const m of mutes) {
            if (t >= m.s && t <= m.e) return 0;
            if (t > m.s - fade && t < m.s) g = Math.min(g, (m.s - t) / fade);
            else if (t > m.e && t < m.e + fade) g = Math.min(g, (t - m.e) / fade);
        }
        return g;
    };

    X.blursAt = (t, blurs) => blurs.filter((b) => t >= b.s && t < b.e);

    /** Blur radius (px, the CSS standard deviation) for a strength on a frame `H` tall. */
    X.blurPx = (strength, H) => Math.max(2, Math.round((4 + 36 * clamp(Number(strength) || 0, 0, 1)) * (H || 1080) / 1080));

    /** Pixel block size (px) for a strength on a frame `H` tall. */
    X.pixelPx = (strength, H) => Math.max(4, Math.round((8 + 56 * clamp(Number(strength) || 0, 0, 1)) * (H || 1080) / 1080));

    /**
     * The copy's video bitrate: ~6 Mbps at 1080p, ~3.5 Mbps at 720p (by
     * pixels in between), lowered when that would make the file bigger than
     * the library takes (maxBytes, 2 GB by default) — a long copy stays in.
     */
    X.bitrateFor = function (W, H, seconds, maxBytes, audioBps) {
        const px = W * H, p720 = 1280 * 720, p1080 = 1920 * 1080;
        let bps;
        if (px >= p1080) bps = 6000000 * Math.min(1.6, px / p1080);
        else if (px >= p720) bps = 3500000 + 2500000 * (px - p720) / (p1080 - p720);
        else bps = Math.max(1000000, 3500000 * px / p720);
        if (maxBytes > 0 && seconds > 0) {
            const room = (maxBytes * 0.94 - 4e6) * 8 / seconds - (audioBps || 160000);
            if (room < 800000) {
                throw new Error('The copy would be too long for the Studio library (it takes up to ' + Math.round(maxBytes / 1073741824 * 10) / 10 + ' GB). Cut more, or make it in parts.');
            }
            bps = Math.min(bps, room);
        }
        return Math.round(bps);
    };

    const SHARED = /^(screen|media):/;
    const tileOk = (t) => Array.isArray(t) && t.length >= 4 && t.slice(0, 4).every((n) => isFinite(Number(n))) && Number(t[2]) > 0.01 && Number(t[3]) > 0.01;
    const sameTile = (a, b) => tileOk(b) && a.every((v, i) => Math.abs(v - Number(b[i])) < 0.005);

    /**
     * "Blur every screen share": the recording's layout log ([[tMs, {key: [x, y, w, h]}]])
     * as blur items over each shared screen or video ("screen:" / "media:" keys)
     * for as long as it is on the stage (a new item when its place changes).
     */
    X.screenBlurs = function (layout, dur, strength) {
        const rows = (layout || []).filter((r) => Array.isArray(r) && r[1] && typeof r[1] === 'object' && isFinite(Number(r[0])))
            .map((r) => [Number(r[0]) / 1000, r[1]]).sort((a, b) => a[0] - b[0]);
        const open = {};
        const spans = [];
        const close = (k, t) => {
            const o = open[k];
            if (o && t - o.s >= 0.3) spans.push({ s: o.s, e: t, rect: o.rect });
            delete open[k];
        };
        for (const [t, lay] of rows) {
            const keys = Object.keys(lay).filter((k) => SHARED.test(k) && tileOk(lay[k]));
            for (const k of Object.keys(open)) if (!keys.includes(k) || !sameTile(open[k].rect, lay[k])) close(k, t);
            for (const k of keys) if (!open[k]) open[k] = { s: t, rect: lay[k].slice(0, 4).map(Number) };
        }
        for (const k of Object.keys(open)) close(k, dur);
        return spans.map((sp) => {
            const x = clamp(sp.rect[0], 0, 1 - X.MIN_BOX), y = clamp(sp.rect[1], 0, 1 - X.MIN_BOX);
            return {
                id: X.uid(), s: r3(Math.max(0, sp.s)), e: r3(dur > 0 ? Math.min(dur, sp.e) : sp.e),
                x: r4(x), y: r4(y), w: r4(clamp(sp.rect[2], X.MIN_BOX, 1 - x)), h: r4(clamp(sp.rect[3], X.MIN_BOX, 1 - y)),
                style: 'blur', strength: strength === undefined ? 0.8 : strength, label: 'Screen',
            };
        }).filter((b) => b.e - b.s >= 0.3);
    };

    /**
     * Silence at the start and the end, from the sound's peaks ({bucket, peaks}):
     * {start, end} — cut [0, start] and [end, dur] (each null when there is none worth cutting).
     */
    X.silentEnds = function (wave, dur) {
        if (!wave || !wave.peaks || !wave.peaks.length) return null;
        const p = wave.peaks, n = p.length;
        let max = 0;
        for (let i = 0; i < n; i++) if (p[i] > max) max = p[i];
        if (max <= 0) return null;
        const thr = Math.max(0.012, max * 0.06);
        let a = -1, b = -1;
        for (let i = 0; i < n; i++) if (p[i] >= thr) { a = i; break; }
        for (let i = n - 1; i >= 0; i--) if (p[i] >= thr) { b = i; break; }
        if (a < 0) return null;
        const start = Math.max(0, a * wave.bucket - 0.5);
        const end = Math.min(dur, (b + 1) * wave.bucket + 0.8);
        return { start: start >= 1 ? r3(start) : null, end: dur - end >= 1 ? r3(end) : null };
    };

    // ------------------------------------------------------------------
    // The browser's private disk (OPFS), written by a worker with sync
    // access handles: the copy goes straight to a file, nothing waits in memory
    // ------------------------------------------------------------------

    const DIR = 'meet-edits';
    let worker = null, seq = 0;
    const waiting = new Map();
    function disk(op, name, buf, at) {
        if (!worker) {
            const src = [
                'const h = {};',
                'async function dir() { const r = await navigator.storage.getDirectory(); return r.getDirectoryHandle("' + DIR + '", { create: true }); }',
                'onmessage = async (e) => {',
                '  const { op, name, buf, at, id } = e.data;',
                '  try {',
                '    let out = null;',
                '    if (op === "open") { const fh = await (await dir()).getFileHandle(name, { create: true }); h[name] = await fh.createSyncAccessHandle(); h[name].truncate(0); }',
                '    else if (op === "writeAt") { h[name].write(new Uint8Array(buf), { at }); }',
                '    else if (op === "size") { out = h[name] ? h[name].getSize() : 0; }',
                '    else if (op === "close") { if (h[name]) { h[name].flush(); h[name].close(); delete h[name]; } }',
                '    else if (op === "put") { const fh = await (await dir()).getFileHandle(name, { create: true }); const a = await fh.createSyncAccessHandle(); a.truncate(0); a.write(new Uint8Array(buf), { at: 0 }); a.flush(); a.close(); }',
                '    postMessage({ id, ok: true, out });',
                '  } catch (err) { postMessage({ id, ok: false, error: String((err && err.message) || err) }); }',
                '};',
            ].join('\n');
            worker = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
            worker.onmessage = (e) => {
                const w = waiting.get(e.data.id);
                if (!w) return;
                waiting.delete(e.data.id);
                if (e.data.ok) w.resolve(e.data.out);
                else w.reject(new Error(e.data.error));
            };
        }
        const id = ++seq;
        return new Promise((resolve, reject) => {
            waiting.set(id, { resolve, reject });
            const msg = { op, name, id, at };
            if (buf) {
                msg.buf = buf;
                worker.postMessage(msg, [buf]);
            } else {
                worker.postMessage(msg);
            }
        });
    }
    async function dirHandle() {
        const root = await navigator.storage.getDirectory();
        return root.getDirectoryHandle(DIR, { create: true });
    }
    X.opfsFile = async function (name) {
        const f = await (await (await dirHandle()).getFileHandle(name)).getFile();
        return new File([f], name, { type: 'video/mp4' }); // still read from the disk, not memory
    };
    X.opfsRemove = async function (name) {
        try {
            await (await dirHandle()).removeEntry(name);
        } catch (e) { /* already gone, or still open in another tab */ }
    };
    /** Copies left by a closed tab or a crash (older than `hours`) are removed. */
    X.opfsSweep = async function (hours) {
        try {
            const dir = await dirHandle();
            const old = Date.now() - (hours || 6) * 3600000;
            for await (const [name, h] of dir.entries()) {
                if (h.kind !== 'file') continue;
                try {
                    const f = await h.getFile();
                    if (f.lastModified < old) await dir.removeEntry(name);
                } catch (e) { /* in use */ }
            }
        } catch (e) { /* no private disk */ }
    };
    let opfsOk = null;
    X.opfsOk = async function () {
        if (opfsOk !== null) return opfsOk;
        try {
            if (!navigator.storage || !navigator.storage.getDirectory || typeof Worker !== 'function') throw new Error('no OPFS');
            await disk('put', '.probe', new TextEncoder().encode('{"ok":1}').buffer);
            await X.opfsRemove('.probe');
            opfsOk = true;
        } catch (e) {
            opfsOk = false;
        }
        return opfsOk;
    };

    /** null when this browser can make the copy; else what it lacks ('webcodecs' | 'disk'). */
    X.unsupported = async function () {
        if (typeof window.VideoEncoder !== 'function' || typeof window.VideoDecoder !== 'function'
            || typeof window.AudioEncoder !== 'function' || typeof window.AudioDecoder !== 'function') return 'webcodecs';
        if (!(await X.opfsOk())) return 'disk';
        return null;
    };

    /** Throws when the private disk has no room for `bytes`. */
    X.roomFor = async function (bytes) {
        try {
            const est = await navigator.storage.estimate();
            if (est && est.quota && est.quota - (est.usage || 0) < bytes * 1.05) {
                throw new Error('This computer does not have enough free disk space for the browser to hold the copy while it is made (about ' + Studio.bytes(bytes) + '). Free some space and try again.');
            }
        } catch (e) {
            if (/disk space/.test(e.message)) throw e;
        }
    };

    // ------------------------------------------------------------------
    // Blur boxes drawn into a frame (the render; the same maths as the preview)
    // ------------------------------------------------------------------

    function scratch(pool, key, w, h) {
        let c = pool[key];
        if (!c) c = pool[key] = document.createElement('canvas');
        if (c.width < w || c.height < h) {
            c.width = Math.max(c.width, w);
            c.height = Math.max(c.height, h);
        }
        return c;
    }

    /** Blurs [x, y, w, h] of the frame on `canvas` (already drawn) in place. */
    function blurBox(ctx, canvas, W, H, x, y, w, h, r, pool) {
        const pad = Math.ceil(r * 2.5);
        const cw = w + 2 * pad, ch = h + 2 * pad;
        const sc = scratch(pool, 'blur', cw, ch);
        const sg = sc.getContext('2d');
        const sx0 = Math.max(0, x - pad), sy0 = Math.max(0, y - pad);
        const sx1 = Math.min(W, x + w + pad), sy1 = Math.min(H, y + h + pad);
        const ox = sx0 - (x - pad), oy = sy0 - (y - pad), iw = sx1 - sx0, ih = sy1 - sy0;
        sg.clearRect(0, 0, cw, ch);
        sg.drawImage(canvas, sx0, sy0, iw, ih, ox, oy, iw, ih);
        // where the box meets the picture's edge, the edge is stretched outwards
        // (a blur would otherwise pull in nothing and darken that side)
        if (ox > 0) sg.drawImage(sc, ox, oy, 1, ih, 0, oy, ox, ih);
        if (ox + iw < cw) sg.drawImage(sc, ox + iw - 1, oy, 1, ih, ox + iw, oy, cw - ox - iw, ih);
        if (oy > 0) sg.drawImage(sc, 0, oy, cw, 1, 0, 0, cw, oy);
        if (oy + ih < ch) sg.drawImage(sc, 0, oy + ih - 1, cw, 1, 0, oy + ih, cw, ch - oy - ih);
        ctx.save();
        ctx.beginPath();
        ctx.rect(x, y, w, h);
        ctx.clip();
        ctx.filter = 'blur(' + r + 'px)';
        ctx.drawImage(sc, 0, 0, cw, ch, x - pad, y - pad, cw, ch);
        ctx.restore();
    }

    /**
     * A mosaic in place: every px x px block of the RGBA pixels (w x h) takes
     * the block's average colour (a real average, not one sampled pixel: a
     * scaled-down canvas samples, and fine patterns came out as sharp stripes).
     */
    X.mosaic = function (rgba, w, h, px) {
        px = Math.max(2, Math.round(px));
        for (let by = 0; by < h; by += px) {
            const bh = Math.min(px, h - by);
            for (let bx = 0; bx < w; bx += px) {
                const bw = Math.min(px, w - bx);
                let r = 0, g = 0, b = 0;
                for (let y = by; y < by + bh; y++) {
                    let i = (y * w + bx) * 4;
                    for (let x = 0; x < bw; x++, i += 4) {
                        r += rgba[i];
                        g += rgba[i + 1];
                        b += rgba[i + 2];
                    }
                }
                const n = bw * bh;
                r = r / n;
                g = g / n;
                b = b / n;
                for (let y = by; y < by + bh; y++) {
                    let i = (y * w + bx) * 4;
                    for (let x = 0; x < bw; x++, i += 4) {
                        rgba[i] = r;
                        rgba[i + 1] = g;
                        rgba[i + 2] = b;
                    }
                }
            }
        }
        return rgba;
    };

    /** Pixelates [x, y, w, h] of the frame on `canvas` in place. */
    function pixelBox(ctx, x, y, w, h, px) {
        const img = ctx.getImageData(x, y, w, h);
        X.mosaic(img.data, w, h, px);
        ctx.putImageData(img, x, y);
    }

    /** Every blur in `blurs` drawn over the frame on `canvas` (W x H). */
    X.drawBlurs = function (ctx, canvas, W, H, blurs, pool) {
        pool = pool || {};
        for (const b of blurs) {
            const x = clamp(Math.round(b.x * W), 0, W - 2), y = clamp(Math.round(b.y * H), 0, H - 2);
            const w = clamp(Math.round(b.w * W), 2, W - x), h = clamp(Math.round(b.h * H), 2, H - y);
            if (b.style === 'pixelate') pixelBox(ctx, x, y, w, h, X.pixelPx(b.strength, H));
            else blurBox(ctx, canvas, W, H, x, y, w, h, X.blurPx(b.strength, H), pool);
        }
    };

    // ------------------------------------------------------------------
    // Blur boxes written into a decoded frame's own planes (the render)
    //
    // The decoded picture goes to the encoder as it is (YUV in, YUV out: no
    // colour change, and faster); only the boxes are drawn on small canvases
    // and written back into the frame's Y/U/V planes with the frame's own
    // matrix and range. Drawing whole frames on a canvas instead lets the
    // browser turn RGB back into YUV its own way: in Chrome on Windows the
    // levels came out stretched (full range marked as limited), so blacks and
    // whites of the whole copy looked harsher than the original.
    // ------------------------------------------------------------------

    X.YUV_FORMATS = ['I420', 'NV12'];

    /** [kr, kb] of the frame's matrix (BT.601 when the file says nothing, as the browser assumes when it draws it). */
    function matrixOf(cs) {
        const m = cs && cs.matrix;
        if (m === 'bt709') return [0.2126, 0.0722];
        if (m === 'bt2020-ncl') return [0.2627, 0.0593];
        return [0.299, 0.114];
    }

    /** A box of the frame (even-aligned, for the half-size colour planes) as RGBA, blurred or pixelated. */
    function boxRgba(sample, W, H, b, pool) {
        const x = clamp(Math.round(b.x * W / 2) * 2, 0, W - 2), y = clamp(Math.round(b.y * H / 2) * 2, 0, H - 2);
        const w = clamp(Math.round(b.w * W / 2) * 2, 2, W - x), h = clamp(Math.round(b.h * H / 2) * 2, 2, H - y);
        let out = pool.out;
        if (!out) {
            out = pool.out = document.createElement('canvas');
            pool.outCtx = out.getContext('2d', { willReadFrequently: true });
        }
        if (out.width !== w || out.height !== h) {
            out.width = w;
            out.height = h;
        }
        const og = pool.outCtx;
        og.clearRect(0, 0, w, h);
        if (b.style === 'pixelate') {
            sample.draw(og, x, y, w, h, 0, 0, w, h);
            const img = og.getImageData(0, 0, w, h);
            return { x, y, w, h, rgba: X.mosaic(img.data, w, h, X.pixelPx(b.strength, H)) };
        } else {
            const r = X.blurPx(b.strength, H), pad = Math.ceil(r * 2.5);
            const cw = w + 2 * pad, ch = h + 2 * pad;
            const sc = scratch(pool, 'region', cw, ch);
            const sg = sc.getContext('2d');
            const sx0 = Math.max(0, x - pad), sy0 = Math.max(0, y - pad);
            const sx1 = Math.min(W, x + w + pad), sy1 = Math.min(H, y + h + pad);
            const ox = sx0 - (x - pad), oy = sy0 - (y - pad), iw = sx1 - sx0, ih = sy1 - sy0;
            sg.clearRect(0, 0, cw, ch);
            sample.draw(sg, sx0, sy0, iw, ih, ox, oy, iw, ih);
            if (ox > 0) sg.drawImage(sc, ox, oy, 1, ih, 0, oy, ox, ih);
            if (ox + iw < cw) sg.drawImage(sc, ox + iw - 1, oy, 1, ih, ox + iw, oy, cw - ox - iw, ih);
            if (oy > 0) sg.drawImage(sc, 0, oy, cw, 1, 0, 0, cw, oy);
            if (oy + ih < ch) sg.drawImage(sc, 0, oy + ih - 1, cw, 1, 0, oy + ih, cw, ch - oy - ih);
            og.filter = 'blur(' + r + 'px)';
            og.drawImage(sc, 0, 0, cw, ch, -pad, -pad, cw, ch);
            og.filter = 'none';
        }
        return { x, y, w, h, rgba: og.getImageData(0, 0, w, h).data };
    }

    /** RGBA (w x h) written into I420 / NV12 planes at (x, y), with the frame's matrix and range. */
    X.writeYuv = function (buf, layout, format, box, cs) {
        const { x, y, w, h, rgba } = box;
        const [kr, kb] = matrixOf(cs);
        const kg = 1 - kr - kb, full = !!(cs && cs.fullRange);
        const ys = (full ? 255 : 219) / 255, yo = full ? 0 : 16, cs2 = (full ? 255 : 224) / 255;
        const ub = cs2 / (2 * (1 - kb)), vr = cs2 / (2 * (1 - kr));
        const P = layout[0];
        for (let j = 0; j < h; j++) {
            let o = P.offset + (y + j) * P.stride + x, i = j * w * 4;
            for (let k = 0; k < w; k++, i += 4) {
                const v = yo + ys * (kr * rgba[i] + kg * rgba[i + 1] + kb * rgba[i + 2]) + 0.5;
                buf[o++] = v < 0 ? 0 : v > 255 ? 255 : v;
            }
        }
        const nv12 = format === 'NV12';
        const U = layout[1], V = nv12 ? layout[1] : layout[2];
        for (let j = 0; j < h; j += 2) {
            const cy = (y + j) >> 1;
            for (let k = 0; k < w; k += 2) {
                const i = (j * w + k) * 4, n = i + w * 4;
                const r = (rgba[i] + rgba[i + 4] + rgba[n] + rgba[n + 4]) / 4;
                const g = (rgba[i + 1] + rgba[i + 5] + rgba[n + 1] + rgba[n + 5]) / 4;
                const bb = (rgba[i + 2] + rgba[i + 6] + rgba[n + 2] + rgba[n + 6]) / 4;
                const l = kr * r + kg * g + kb * bb;
                const u = 128 + ub * (bb - l) + 0.5, v = 128 + vr * (r - l) + 0.5;
                const cx = (x + k) >> 1;
                if (nv12) {
                    const o = U.offset + cy * U.stride + cx * 2;
                    buf[o] = u < 0 ? 0 : u > 255 ? 255 : u;
                    buf[o + 1] = v < 0 ? 0 : v > 255 ? 255 : v;
                } else {
                    buf[U.offset + cy * U.stride + cx] = u < 0 ? 0 : u > 255 ? 255 : u;
                    buf[V.offset + cy * V.stride + cx] = v < 0 ? 0 : v > 255 ? 255 : v;
                }
            }
        }
    };

    /** The decoded frame with the blurs written in: a new VideoSample at tOut (the caller closes both). */
    async function blurredSample(MB, sample, W, H, blurs, pool, tOut, len) {
        const buf = new Uint8Array(sample.allocationSize());
        const layout = await sample.copyTo(buf);
        const c = sample.colorSpace || {};
        const cs = { primaries: c.primaries || null, transfer: c.transfer || null, matrix: c.matrix || null, fullRange: c.fullRange === true };
        for (const b of blurs) X.writeYuv(buf, layout, sample.format, boxRgba(sample, W, H, b, pool), cs);
        const frame = new VideoFrame(buf, {
            format: sample.format, codedWidth: W, codedHeight: H, layout,
            timestamp: Math.round(tOut * 1e6), duration: Math.round(len * 1e6), colorSpace: cs,
        });
        return new MB.VideoSample(frame);
    }

    // ------------------------------------------------------------------
    // Making the copy (Mediabunny, in this browser)
    // ------------------------------------------------------------------

    const read = async (obj, method, prop) => (typeof obj[method] === 'function' ? obj[method]() : obj[prop]);

    let aacReady = null;
    async function ensureAac(MB, channels, rate) {
        let ok = false;
        try {
            ok = await MB.canEncodeAudio('aac', { numberOfChannels: channels || 2, sampleRate: rate || 48000 });
        } catch (e) {
            ok = false;
        }
        if (ok) return;
        if (!aacReady) {
            aacReady = import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js').then((m) => m.registerAacEncoder());
        }
        await aacReady;
    }

    /** Multiplies the planar samples by the edit's gain (muted parts, fades at joins), only where needed. */
    function applyGain(data, ch, count, rate, t0, mutes, seg) {
        const t1 = t0 + count / rate, F = X.MUTE_FADE, J = X.JOIN_FADE;
        const local = mutes.filter((m) => m.s - F < t1 && m.e + F > t0);
        const fadeIn = seg.fadeIn && t0 < seg.a + J;
        const fadeOut = seg.fadeOut && t1 > seg.b - J;
        if (!local.length && !fadeIn && !fadeOut) return;
        for (let i = 0; i < count; i++) {
            const t = t0 + i / rate;
            let g = local.length ? X.gainAt(t, local, F) : 1;
            if (fadeIn) g *= clamp((t - seg.a) / J, 0, 1);
            if (fadeOut) g *= clamp((seg.b - t) / J, 0, 1);
            if (g !== 1) for (let c = 0; c < ch; c++) data[c * count + i] *= g;
        }
    }

    /**
     * The copy's sound, piece by piece: {sample (an AudioSample at its new
     * time), end (seconds on the copy)}. Times come from a running sample
     * count, so the sound is seamless; a gap in the source is filled with
     * silence and an overlap dropped, so it stays in step with the picture.
     */
    async function* soundPieces(MB, track, segs, mutes, dur) {
        const sink = new MB.AudioSampleSink(track);
        let rate = 0, ch = 0, outFrames = 0;
        const silence = function* (frames) {
            while (frames > 0) {
                const n = Math.min(frames, rate);
                const sample = new MB.AudioSample({ data: new Float32Array(n * ch), format: 'f32-planar', numberOfChannels: ch, sampleRate: rate, timestamp: outFrames / rate });
                outFrames += n;
                frames -= n;
                yield { sample, end: outFrames / rate };
            }
        };
        for (let k = 0; k < segs.length; k++) {
            const seg = Object.assign({}, segs[k], { fadeIn: segs[k].a > 0.001, fadeOut: segs[k].b < dur - 0.001 });
            for await (const s of sink.samples(seg.a, seg.b)) {
                try {
                    if (!rate) {
                        rate = s.sampleRate;
                        ch = s.numberOfChannels;
                    }
                    if (s.sampleRate !== rate || s.numberOfChannels !== ch) continue;
                    const n = s.numberOfFrames, ts = s.timestamp;
                    const i0 = Math.max(0, Math.ceil((seg.a - ts) * rate - 1e-6));
                    const i1 = Math.min(n, Math.ceil((seg.b - ts) * rate - 1e-6));
                    if (i1 <= i0) continue;
                    const want = Math.round((seg.o + (ts + i0 / rate - seg.a)) * rate);
                    let from = i0;
                    if (want > outFrames + 2) yield* silence(want - outFrames);
                    else if (want < outFrames - 2) from += outFrames - want;
                    if (from >= i1) continue;
                    const count = i1 - from;
                    const data = new Float32Array(count * ch);
                    for (let c = 0; c < ch; c++) {
                        s.copyTo(data.subarray(c * count, (c + 1) * count), { planeIndex: c, format: 'f32-planar', frameOffset: from, frameCount: count });
                    }
                    applyGain(data, ch, count, rate, ts + from / rate, mutes, seg);
                    const sample = new MB.AudioSample({ data, format: 'f32-planar', numberOfChannels: ch, sampleRate: rate, timestamp: outFrames / rate });
                    outFrames += count;
                    yield { sample, end: outFrames / rate };
                } finally {
                    s.close();
                }
            }
        }
    }

    /**
     * Makes the edited copy of the recording at o.url into a file on the
     * private disk. o: {url, edit, id, duration (fallback), nominal (the
     * server's length: a cut reaching it runs to the real end), maxBytes,
     * onProgress({phase, p, done, total, speed, left}), signal}.
     * Resolves {file, name, width, height, duration, thumb, frames, elapsed, speed, bitrate}.
     */
    X.render = async function (o) {
        const progress = o.onProgress || function () {};
        const signal = o.signal || { aborted: false };
        if (await X.unsupported()) throw new Error(X.NO_BROWSER);
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(o.url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        const name = 'edit-' + (o.id || 0) + '-' + Date.now() + '.mp4';
        let output = null, opened = false, finished = false;
        try {
            progress({ phase: 'prepare', p: 0 });
            const vt = await input.getPrimaryVideoTrack();
            if (!vt) throw new Error('The recording has no picture to copy.');
            if (!(await vt.canDecode())) throw new Error('This browser cannot read the recording\'s video. ' + X.NO_BROWSER);
            let at = await input.getPrimaryAudioTrack();
            if (at && !(await at.canDecode())) at = null;
            const sw = await read(vt, 'getDisplayWidth', 'displayWidth');
            const sh = await read(vt, 'getDisplayHeight', 'displayHeight');
            const W = Math.max(2, sw - (sw % 2)), H = Math.max(2, sh - (sh % 2)); // H.264 wants even sizes
            let dur = 0;
            try {
                dur = await input.computeDuration();
            } catch (e) {
                dur = 0;
            }
            if (!(dur > 0)) dur = Number(o.duration) || 0;
            const edit = X.normalize(o.edit, 0);
            const segs = X.kept(edit.cuts, dur, Number(o.nominal) || 0);
            const outDur = segs.reduce((n, g) => n + g.b - g.a, 0);
            if (!(outDur >= 0.5)) throw new Error('The cuts leave nothing of the recording to keep.');
            const channels = at ? await read(at, 'getNumberOfChannels', 'numberOfChannels') : 0;
            const rate = at ? await read(at, 'getSampleRate', 'sampleRate') : 0;
            const audioBps = at ? (channels > 1 ? 160000 : 128000) : 0;
            const bitrate = X.bitrateFor(W, H, outDur, Number(o.maxBytes) || 0, audioBps);
            await X.roomFor(Math.ceil((bitrate + audioBps) * outDur / 8 * 1.04) + 8e6);
            if (!(await MB.canEncodeVideo('avc', { width: W, height: H, bitrate }))) {
                throw new Error('This browser cannot encode H.264 video at ' + W + '×' + H + '. Update Chrome or Edge.');
            }
            if (at) await ensureAac(MB, channels, rate);

            // the picture: decoded frames straight to the encoder (blur boxes written into their planes);
            // a canvas only for an odd size or a frame the browser will not hand over as I420/NV12
            const canvas = document.createElement('canvas');
            canvas.width = W;
            canvas.height = H;
            const ctx = canvas.getContext('2d', { alpha: false });
            const direct = W === sw && H === sh;
            await disk('open', name);
            opened = true;
            const ws = new WritableStream({ write: (chunk) => disk('writeAt', name, chunk.data.slice().buffer, chunk.position) });
            output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: false }), target: new MB.StreamTarget(ws, { chunked: true, chunkSize: 8 * 1024 * 1024 }) });
            const vsrc = new MB.VideoSampleSource({ codec: 'avc', bitrate, keyFrameInterval: 2 });
            output.addVideoTrack(vsrc);
            let asrc = null;
            if (at) {
                asrc = new MB.AudioSampleSource({ codec: 'aac', bitrate: audioBps });
                output.addAudioTrack(asrc);
            }
            await output.start();

            // the sound runs at most half a second ahead of the picture, so the file interleaves and nothing piles up
            const sound = at ? soundPieces(MB, at, segs, edit.mutes, dur) : null;
            let soundAt = 0, soundDone = !sound;
            const feedSound = async (until) => {
                while (!soundDone && soundAt < until) {
                    if (signal.aborted) throw new Stop('Stopped');
                    const r = await sound.next();
                    if (r.done) {
                        soundDone = true;
                        break;
                    }
                    try {
                        await asrc.add(r.value.sample);
                    } finally {
                        r.value.sample.close();
                    }
                    soundAt = r.value.end;
                }
            };

            const vsink = new MB.VideoSampleSink(vt);
            const pool = {};
            const thumbAt = Math.min(1, outDur / 3);
            let thumb = null, last = -1, frames = 0, told = 0, viaCanvas = 0;
            const started = performance.now();
            for (const g of segs) {
                for await (const sample of vsink.samples(g.a, g.b)) {
                    let tOut = 0, len = 0, out = null;
                    try {
                        if (signal.aborted) throw new Stop('Stopped');
                        const ts = sample.timestamp;
                        if (ts >= g.b - 1e-4) continue;
                        const from = Math.max(ts, g.a);
                        tOut = g.o + (from - g.a);
                        if (tOut <= last + 1e-4) continue; // a frame that would not move the copy forward
                        len = Math.max(0.001, Math.min(g.b, ts + (sample.duration > 0 ? sample.duration : 1 / 30)) - from);
                        const on = edit.blurs.length ? X.blursAt(from, edit.blurs) : [];
                        if (direct && !on.length) {
                            sample.setTimestamp(tOut);
                            sample.setDuration(len);
                            out = sample;
                        } else if (direct && X.YUV_FORMATS.includes(sample.format) && sample.codedWidth === W && sample.codedHeight === H) {
                            out = await blurredSample(MB, sample, W, H, on, pool, tOut, len);
                        } else {
                            sample.draw(ctx, 0, 0, W, H);
                            if (on.length) X.drawBlurs(ctx, canvas, W, H, on, pool);
                            out = new MB.VideoSample(canvas, { timestamp: tOut, duration: len });
                            viaCanvas++;
                        }
                        if (!thumb && tOut >= thumbAt && Studio.snapshot) {
                            const img = out.toCanvasImageSource();
                            thumb = Studio.snapshot(img, W, H, 480);
                        }
                        await feedSound(tOut + 0.5);
                        await vsrc.add(out);
                    } finally {
                        if (out && out !== sample) out.close();
                        sample.close();
                    }
                    last = tOut;
                    frames++;
                    const now = performance.now();
                    if (now - told > 250) {
                        told = now;
                        const speed = tOut / Math.max(0.001, (now - started) / 1000);
                        progress({ phase: 'render', p: tOut / outDur, done: tOut, total: outDur, speed, left: (outDur - tOut) / Math.max(0.001, speed), frames });
                    }
                }
            }
            await feedSound(Infinity);
            if (signal.aborted) throw new Stop('Stopped');
            progress({ phase: 'finish', p: 1, done: outDur, total: outDur });
            await output.finalize();
            finished = true;
            await disk('close', name);
            opened = false;
            const elapsed = (performance.now() - started) / 1000;
            return { file: await X.opfsFile(name), name, width: W, height: H, duration: r3(outDur), thumb, frames, viaCanvas, elapsed, speed: outDur / Math.max(0.001, elapsed), bitrate };
        } catch (e) {
            if (output && !finished) {
                try {
                    await output.cancel();
                } catch (x) { /* already stopped */ }
            }
            if (opened) await disk('close', name).catch(() => null);
            await X.opfsRemove(name);
            throw e;
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (x) { /* gone */ }
        }
    };

    // ------------------------------------------------------------------
    // The timeline's pictures and sound (streamed, small)
    // ------------------------------------------------------------------

    /**
     * About `count` small pictures over the whole recording, each from the key
     * frame nearest its slot (one decode each), lazily: onThumb(i, t, canvas).
     */
    X.thumbnails = async function (url, count, size, onThumb, signal) {
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        try {
            const vt = await input.getPrimaryVideoTrack();
            if (!vt || !(await vt.canDecode())) return 0;
            const dur = await input.computeDuration();
            if (!(dur > 0)) return 0;
            const packets = new MB.EncodedPacketSink(vt);
            const slot = dur / count;
            const want = [], times = [];
            for (let i = 0; i < count; i++) {
                const t = (i + 0.5) * slot;
                let at = t;
                try {
                    const k = await packets.getKeyPacket(t, { metadataOnly: true });
                    if (k && Math.abs(k.timestamp - t) <= slot * 0.75) at = Math.max(0, k.timestamp);
                } catch (e) { /* the exact time then */ }
                want.push(t);
                times.push(at);
                if (signal && signal.aborted) return 0;
            }
            const sink = new MB.CanvasSink(vt, { width: size.w, height: size.h, fit: 'cover', poolSize: 1 });
            let i = 0;
            for await (const w of sink.canvasesAtTimestamps(times)) {
                if (signal && signal.aborted) break;
                if (w && w.canvas) {
                    const c = document.createElement('canvas');
                    c.width = size.w;
                    c.height = size.h;
                    c.getContext('2d').drawImage(w.canvas, 0, 0);
                    onThumb(i, want[i], c, times[i]);
                }
                i++;
            }
            return i;
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    /**
     * The sound's peaks: {bucket (seconds), peaks: Float32Array of 0..1}, by
     * streaming the file's audio track (AudioSampleSink) — no AudioBuffer of
     * the whole length is ever made. onProgress(fraction, partial).
     */
    X.peaks = async function (url, opts) {
        opts = opts || {};
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        try {
            const at = await input.getPrimaryAudioTrack();
            if (!at || !(await at.canDecode())) return null;
            let dur = Number(opts.duration) || 0;
            if (!(dur > 0)) {
                try {
                    dur = await input.computeDuration();
                } catch (e) {
                    dur = 0;
                }
            }
            if (!(dur > 0)) return null;
            const bucket = Math.max(0.05, dur / 12000);
            const n = Math.ceil(dur / bucket) + 1;
            const peaks = new Float32Array(n);
            const sink = new MB.AudioSampleSink(at);
            let buf = null, rested = performance.now();
            for await (const s of sink.samples()) {
                try {
                    const frames = s.numberOfFrames, rate = s.sampleRate, t0 = s.timestamp;
                    if (!buf || buf.length < frames) buf = new Float32Array(frames);
                    const v = buf.subarray(0, frames);
                    s.copyTo(v, { planeIndex: 0, format: 'f32-planar' });
                    let i = 0;
                    while (i < frames) {
                        const bi = Math.floor((t0 + i / rate) / bucket);
                        if (bi >= n) break;
                        const end = Math.min(frames, Math.max(i + 1, Math.ceil(((bi + 1) * bucket - t0) * rate)));
                        if (bi >= 0) {
                            let m = peaks[bi];
                            for (let j = i; j < end; j++) {
                                const a = v[j] < 0 ? -v[j] : v[j];
                                if (a > m) m = a;
                            }
                            peaks[bi] = m;
                        }
                        i = end;
                    }
                } finally {
                    s.close();
                }
                if (opts.signal && opts.signal.aborted) return null;
                if (performance.now() - rested > 150) {
                    if (opts.onProgress) opts.onProgress(clamp(s.timestamp / dur, 0, 1), { bucket, peaks });
                    await new Promise((r) => setTimeout(r, 0));
                    rested = performance.now();
                }
            }
            return { bucket, peaks };
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    /** A link to the same file on this page's origin (fetch and a canvas need same origin). */
    X.sameOrigin = function (url) {
        try {
            const u = new URL(url, location.href);
            return u.origin === location.origin ? u.href : u.pathname + u.search;
        } catch (e) {
            return url;
        }
    };

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    if (!C || typeof document === 'undefined' || !document.getElementById('meetEdit')) return;

    if (C.studio) {
        Studio.routes = Object.assign({}, Studio.routes || {}, C.studio.routes || {});
        Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
        Studio.aacEncoderUrl = C.studio.aacEncoderUrl;
    }
    const esc = Studio.esc;
    const $ = window.jQuery;
    const $id = (id) => document.getElementById(id);
    const els = {
        root: $id('meetEdit'), video: $id('reVideo'), stage: $id('reStage'), boxes: $id('reBoxes'), badge: $id('reBadge'), hint: $id('reHint'),
        tl: $id('reTl'), inner: $id('reTlInner'), canvas: $id('reTlCanvas'),
    };
    const video = els.video;
    const LIMIT_ITEMS = (C.limits && C.limits.items) || X.MAX_ITEMS;
    const st = {
        d: null, dur: 0, maxT: 0, nominal: 0,
        edit: { version: 1, cuts: [], mutes: [], blurs: [] },
        sel: null, markIn: null, selBlur: null, drawing: false,
        undo: [], redo: [],
        dirty: false, saving: false, savedAt: null, saveTimer: null, saveError: null,
        asEdited: true, userMuted: false,
        view: { pps: 1, start: 0, fit: true },
        thumbs: [], wave: null, waveNote: 'Loading the sound…', thumbNote: 'Loading pictures…',
        rendering: null, unsupported: null, checked: new Set(), trQuery: '',
        tlDirty: true, raf: 0, hover: null,
    };

    const toast = (type, msg, title) => Studio.toast(type, msg, title);
    const post = (url, body) => Studio.api('POST', url, body);

    // ---------------- edits: change, undo, save ----------------

    const snap = () => JSON.stringify({ cuts: st.edit.cuts, mutes: st.edit.mutes, blurs: st.edit.blurs });
    function restore(json) {
        const o = JSON.parse(json);
        st.edit = X.normalize(o, st.maxT);
        if (st.selBlur && !st.edit.blurs.some((b) => b.id === st.selBlur)) st.selBlur = null;
    }
    function tidy() {
        st.edit = X.normalize(st.edit, st.maxT);
    }
    function pushUndo() {
        st.undo.push(snap());
        if (st.undo.length > 200) st.undo.shift();
        st.redo = [];
    }
    /** Applies fn(edit) as one undoable change. */
    function change(fn) {
        if (st.rendering) return false;
        const before = snap();
        fn(st.edit);
        tidy();
        for (const k of ['cuts', 'mutes', 'blurs']) {
            if (st.edit[k].length > LIMIT_ITEMS) {
                toast('warning', 'An edit can have at most ' + LIMIT_ITEMS + ' of each kind.');
                restore(before);
                return false;
            }
        }
        if (snap() === before) return false;
        st.undo.push(before);
        if (st.undo.length > 200) st.undo.shift();
        st.redo = [];
        changed();
        return true;
    }
    function changed() {
        st.dirty = true;
        st.tlDirty = true;
        renderAll();
        scheduleSave();
    }
    function undo() {
        if (st.rendering) return;
        if (!st.undo.length) {
            toast('info', 'Nothing to undo.');
            return;
        }
        st.redo.push(snap());
        restore(st.undo.pop());
        changed();
    }
    function redo() {
        if (st.rendering) return;
        if (!st.redo.length) {
            toast('info', 'Nothing to redo.');
            return;
        }
        st.undo.push(snap());
        restore(st.redo.pop());
        changed();
    }

    const payload = () => ({ version: 1, cuts: st.edit.cuts, mutes: st.edit.mutes, blurs: st.edit.blurs });

    function scheduleSave(delay) {
        clearTimeout(st.saveTimer);
        st.saveTimer = setTimeout(() => save(), delay === undefined ? 1200 : delay);
        renderSaved();
    }
    async function save() {
        clearTimeout(st.saveTimer);
        if (!st.dirty) return true;
        if (st.saving) {
            scheduleSave(600);
            return st.saving;
        }
        const sent = snap();
        st.saving = (async () => {
            try {
                await post(C.routes.save, { id: C.id, edit: payload() });
                if (snap() === sent) st.dirty = false;
                st.savedAt = new Date();
                st.saveError = null;
                return true;
            } catch (e) {
                st.saveError = e.message || 'Not saved';
                if (!e.status || e.status >= 500 || e.status === 429) scheduleSave(5000); // a dropped connection: try again
                return false;
            } finally {
                st.saving = false;
                renderSaved();
                if (st.dirty && !st.saveError) scheduleSave();
            }
        })();
        renderSaved();
        return st.saving;
    }
    function renderSaved() {
        const el = $id('reSaved');
        if (!el) return;
        let html;
        if (st.saving) html = '<i class="bx bx-loader-alt bx-spin me-1"></i>Saving the draft…';
        else if (st.saveError) html = '<span class="text-danger"><i class="bx bx-error-circle me-1"></i>Draft not saved: ' + esc(st.saveError) + '</span>';
        else if (st.dirty) html = '<i class="bx bx-edit-alt me-1"></i>Changes not saved yet';
        else if (st.savedAt) html = '<i class="bx bx-check me-1"></i>Draft saved ' + esc(st.savedAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
        else html = '<i class="bx bx-cloud me-1"></i>The draft saves by itself';
        el.innerHTML = html;
    }
    function beacon() {
        try {
            const f = new FormData();
            const meta = document.querySelector('meta[name="csrf-token"]');
            f.append('_token', meta ? meta.getAttribute('content') : '');
            f.append('id', String(C.id));
            f.append('edit', JSON.stringify(payload()));
            navigator.sendBeacon(C.routes.save, f);
        } catch (e) { /* the next visit shows the last saved draft */ }
    }

    // ---------------- player ----------------

    function now() {
        return video.currentTime || 0;
    }
    function seek(t) {
        if (!st.d || !st.d.video) return;
        video.currentTime = clamp(Number(t) || 0, 0, Math.max(0, st.dur - 0.01));
        tick(true);
    }
    function step(d) {
        seek(now() + d);
    }
    function togglePlay() {
        if (!st.d || !st.d.video) return;
        if (video.paused) {
            const p = video.play();
            if (p && p.catch) p.catch(() => null);
        } else {
            video.pause();
        }
    }
    /** Called every frame while playing (and after a seek): jumps over cuts, mutes, moves the boxes and the playhead. */
    function tick() {
        cancelAnimationFrame(st.raf);
        let t = now();
        const playing = !video.paused && !video.ended;
        if (st.asEdited && playing) {
            const i = X.find(t + 0.02, st.edit.cuts);
            if (i >= 0) {
                const c = st.edit.cuts[i];
                if (c.e >= st.dur - 0.05 || c.e >= st.maxT - 0.05) {
                    video.pause();
                    video.currentTime = Math.max(0, c.s - 0.04);
                } else {
                    video.currentTime = c.e + 0.001;
                }
                t = video.currentTime;
            }
        }
        video.muted = st.userMuted || (st.asEdited && X.find(t, st.edit.mutes) >= 0);
        syncBoxes(t);
        drawTimeline();
        follow(t);
        renderClock(t);
        if (playing) st.raf = requestAnimationFrame(() => tick());
    }
    function renderClock(t) {
        const el = $id('reClock');
        if (el) el.textContent = X.fmt(t) + ' / ' + X.fmt(st.dur);
        const out = $id('reClockOut');
        if (out) {
            const inCut = X.find(t, st.edit.cuts) >= 0;
            out.textContent = inCut ? 'not in the copy' : 'copy ' + X.fmt(X.toOut(t, st.edit.cuts));
        }
        const badge = els.badge;
        if (badge) {
            const inCut = X.find(t, st.edit.cuts) >= 0, inMute = X.find(t, st.edit.mutes) >= 0;
            badge.className = 're-badge' + (inCut ? ' is-cut' : inMute ? ' is-mute' : ' d-none');
            badge.innerHTML = inCut ? '<i class="bx bx-cut me-1"></i>Cut: not in the copy' : inMute ? '<i class="bx bx-volume-mute me-1"></i>Muted in the copy' : '';
        }
        const play = $id('rePlay');
        if (play) {
            const want = video.paused ? 'bx-play' : 'bx-pause';
            const icon = play.querySelector('i');
            if (icon && !icon.classList.contains(want)) icon.className = 'bx ' + want;
        }
    }

    // ---------------- blur boxes over the picture ----------------

    /** Where the picture sits inside the stage (the video is letterboxed). */
    function pictureRect() {
        const W = els.stage.clientWidth, H = els.stage.clientHeight;
        const vw = video.videoWidth || (st.d && st.d.recording.width) || 16;
        const vh = video.videoHeight || (st.d && st.d.recording.height) || 9;
        const s = Math.min(W / vw, H / vh);
        const w = vw * s, h = vh * s;
        return { x: (W - w) / 2, y: (H - h) / 2, w, h, vh };
    }
    function placeBoxLayer() {
        const r = pictureRect();
        Object.assign(els.boxes.style, { left: r.x + 'px', top: r.y + 'px', width: r.w + 'px', height: r.h + 'px' });
        return r;
    }
    const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
    function boxStyle(el, b, r) {
        el.style.left = (b.x * 100) + '%';
        el.style.top = (b.y * 100) + '%';
        el.style.width = (b.w * 100) + '%';
        el.style.height = (b.h * 100) + '%';
        const scale = r.h / (r.vh || 1080);
        const px = b.style === 'pixelate' ? Math.max(2, X.pixelPx(b.strength, r.vh) * scale * 0.45) : Math.max(1, X.blurPx(b.strength, r.vh) * scale);
        el.style.setProperty('--re-blur', px.toFixed(1) + 'px');
        el.style.setProperty('--re-cell', Math.max(3, X.pixelPx(b.strength, r.vh) * scale).toFixed(1) + 'px');
    }
    function syncBoxes(t) {
        if (st.boxDrag) return; // the box being moved is drawn by the drag
        const r = placeBoxLayer();
        const on = st.edit.blurs.filter((b) => (t >= b.s && t < b.e) || b.id === st.selBlur);
        const keep = new Set(on.map((b) => b.id));
        els.boxes.querySelectorAll('.re-box').forEach((el) => {
            if (!keep.has(el.dataset.id)) el.remove();
        });
        for (const b of on) {
            let el = els.boxes.querySelector('.re-box[data-id="' + b.id + '"]');
            if (!el) {
                el = document.createElement('div');
                el.className = 're-box';
                el.dataset.id = b.id;
                el.innerHTML = '<span class="re-box-label"></span>' + HANDLES.map((h) => '<i class="re-h re-h-' + h + '" data-h="' + h + '"></i>').join('');
                els.boxes.appendChild(el);
            }
            const live = t >= b.s && t < b.e;
            el.classList.toggle('is-sel', b.id === st.selBlur);
            el.classList.toggle('is-pix', b.style === 'pixelate');
            el.classList.toggle('is-off', !live);
            el.querySelector('.re-box-label').textContent = (b.label || (b.style === 'pixelate' ? 'Pixelate' : 'Blur')) + (live ? '' : ' (not on now)');
            boxStyle(el, b, r);
        }
    }

    function startBlur() {
        if (!st.d || !st.d.video || st.rendering) return;
        st.drawing = true;
        els.boxes.classList.add('is-drawing');
        els.hint.innerHTML = '<i class="bx bx-crop me-1"></i>Drag a box over what to blur' + (st.sel ? ' (it stays on for the chosen part)' : ' (on for 10 s from here)') + '. Esc to stop.';
        els.hint.classList.remove('d-none');
        video.pause();
    }
    function stopBlur() {
        st.drawing = false;
        els.boxes.classList.remove('is-drawing');
        els.hint.classList.add('d-none');
        const tmp = els.boxes.querySelector('.re-box-new');
        if (tmp) tmp.remove();
    }
    function selectBlur(id, goThere) {
        st.selBlur = id;
        const b = st.edit.blurs.find((x) => x.id === id);
        if (b && goThere) {
            const t = now();
            if (t < b.s || t >= b.e) seek(b.s + Math.min(0.05, (b.e - b.s) / 2));
        }
        st.tlDirty = true;
        renderBlurList();
        tick(true);
    }

    // drawing a new box, moving and resizing boxes
    els.boxes.addEventListener('pointerdown', (e) => {
        if (st.rendering) return;
        const area = els.boxes.getBoundingClientRect();
        const fx = (e.clientX - area.left) / area.width, fy = (e.clientY - area.top) / area.height;
        if (st.drawing) {
            e.preventDefault();
            els.boxes.setPointerCapture(e.pointerId);
            const tmp = document.createElement('div');
            tmp.className = 're-box re-box-new';
            els.boxes.appendChild(tmp);
            st.boxDrag = { mode: 'new', x0: clamp(fx, 0, 1), y0: clamp(fy, 0, 1), el: tmp, area };
            return;
        }
        const boxEl = e.target.closest('.re-box');
        if (!boxEl || !boxEl.dataset.id) return;
        const b = st.edit.blurs.find((x) => x.id === boxEl.dataset.id);
        if (!b) return;
        e.preventDefault();
        e.stopPropagation();
        if (st.selBlur !== b.id) selectBlur(b.id, false);
        pushUndo();
        boxEl.setPointerCapture(e.pointerId);
        st.boxDrag = { mode: e.target.dataset.h || 'move', id: b.id, fx, fy, start: { x: b.x, y: b.y, w: b.w, h: b.h }, el: els.boxes.querySelector('.re-box[data-id="' + b.id + '"]'), area, before: st.undo[st.undo.length - 1] };
    });
    window.addEventListener('pointermove', (e) => {
        const d = st.boxDrag;
        if (!d) return;
        const fx = (e.clientX - d.area.left) / d.area.width, fy = (e.clientY - d.area.top) / d.area.height;
        if (d.mode === 'new') {
            const x = Math.min(d.x0, clamp(fx, 0, 1)), y = Math.min(d.y0, clamp(fy, 0, 1));
            const w = Math.abs(clamp(fx, 0, 1) - d.x0), h = Math.abs(clamp(fy, 0, 1) - d.y0);
            Object.assign(d.el.style, { left: x * 100 + '%', top: y * 100 + '%', width: w * 100 + '%', height: h * 100 + '%' });
            d.rect = { x, y, w, h };
            return;
        }
        const b = st.edit.blurs.find((x) => x.id === d.id);
        if (!b) return;
        const dx = fx - d.fx, dy = fy - d.fy, s = d.start, M = X.MIN_BOX;
        let { x, y, w, h } = s;
        if (d.mode === 'move') {
            x = clamp(s.x + dx, 0, 1 - s.w);
            y = clamp(s.y + dy, 0, 1 - s.h);
        } else {
            if (d.mode.includes('w')) {
                x = clamp(s.x + dx, 0, s.x + s.w - M);
                w = s.x + s.w - x;
            }
            if (d.mode.includes('e')) w = clamp(s.w + dx, M, 1 - s.x);
            if (d.mode.includes('n')) {
                y = clamp(s.y + dy, 0, s.y + s.h - M);
                h = s.y + s.h - y;
            }
            if (d.mode.includes('s')) h = clamp(s.h + dy, M, 1 - s.y);
        }
        Object.assign(b, { x: r4(x), y: r4(y), w: r4(w), h: r4(h) });
        if (d.el) boxStyle(d.el, b, pictureRect());
    });
    window.addEventListener('pointerup', () => {
        const d = st.boxDrag;
        if (!d) return;
        st.boxDrag = null;
        if (d.mode === 'new') {
            d.el.remove();
            const r = d.rect;
            if (!r || r.w < X.MIN_BOX || r.h < X.MIN_BOX) {
                toast('info', 'Drag a bigger box over what to blur.');
                return;
            }
            const t = now();
            const range = st.sel ? { s: st.sel.a, e: st.sel.b } : { s: t, e: Math.min(st.maxT || st.dur, t + 10) };
            if (range.e - range.s < 0.1) range.s = Math.max(0, range.e - 10);
            const id = X.uid();
            const ok = change((ed) => ed.blurs.push({ id, s: range.s, e: range.e, x: r.x, y: r.y, w: r.w, h: r.h, style: 'blur', strength: 0.7 }));
            stopBlur();
            if (ok) {
                selectBlur(id, true);
                toast('success', 'Blur added from ' + X.fmt(range.s) + ' to ' + X.fmt(range.e) + '. Drag it, pull its corners, or change its times on the right.');
            }
            return;
        }
        // a moved/resized box: one undo step, or none when it did not move
        if (snap() === st.undo[st.undo.length - 1]) st.undo.pop();
        else changed();
    });
    video.addEventListener('click', () => {
        if (!st.drawing) togglePlay();
    });

    // ---------------- the timeline ----------------

    const TL = { ruler: 22, thumbs: 56, wave: 46, gap: 4, row: 16 };
    function blurRows() {
        const rows = [], map = {};
        for (const b of st.edit.blurs) {
            let r = rows.findIndex((end) => end <= b.s + 1e-3);
            if (r < 0) {
                r = rows.length;
                rows.push(0);
            }
            rows[r] = b.e;
            map[b.id] = r;
        }
        return { count: Math.max(1, rows.length), map };
    }
    function tlLayout() {
        const rows = blurRows();
        const thumbsY = TL.ruler + 2, waveY = thumbsY + TL.thumbs + TL.gap, blurY = waveY + TL.wave + TL.gap;
        const blurH = Math.min(8, rows.count) * TL.row + 6;
        return { thumbsY, waveY, blurY, blurH, h: blurY + blurH + 2, rows: rows.map };
    }
    const MAX_PPS = 240;
    function fitPps() {
        return Math.max(0.0005, (els.tl.clientWidth || 800) / Math.max(1, st.dur));
    }
    function setZoom(pps, anchorX) {
        const w = els.tl.clientWidth || 800;
        const fit = fitPps();
        const maxPps = Math.max(fit, Math.min(MAX_PPS, 8e6 / Math.max(1, st.dur)));
        pps = clamp(pps, fit, maxPps);
        const ax = anchorX === undefined ? w / 2 : anchorX;
        const tAnchor = st.view.start + ax / st.view.pps;
        st.view.pps = pps;
        st.view.fit = Math.abs(pps - fit) < 1e-9;
        els.inner.style.width = Math.max(w, Math.round(st.dur * pps)) + 'px';
        st.view.start = clamp(tAnchor - ax / pps, 0, Math.max(0, st.dur - w / pps));
        els.tl.scrollLeft = st.view.start * pps;
        st.tlDirty = true;
        drawTimeline();
    }
    function follow(t) {
        if (video.paused || st.tlDrag) return;
        const w = els.tl.clientWidth, x = (t - st.view.start) * st.view.pps;
        if (x > w - 30 || x < 0) {
            els.tl.scrollLeft = Math.max(0, (t - (w * 0.15) / st.view.pps) * st.view.pps);
        }
    }

    let patterns = null;
    function themeColors() {
        const cs = getComputedStyle(els.root);
        const v = (n, d) => (cs.getPropertyValue(n) || '').trim() || d;
        return {
            lane: v('--re-lane', '#f1f3f9'), tick: v('--re-tick', '#a3a9bd'), text: v('--re-text', '#495057'),
            wave: v('--re-wave', '#556ee6'), cut: v('--re-cut', '#f46a6a'), mute: v('--re-mute', '#f1b44c'),
            blur: v('--re-blurbar', '#8b5cf6'), pix: v('--re-pixbar', '#0ea5a4'), sel: v('--re-sel', '#556ee6'), play: v('--re-play', '#e83e8c'),
        };
    }
    function makePatterns(g, col) {
        const mk = (color, a, gap) => {
            const c = document.createElement('canvas');
            c.width = c.height = gap;
            const x = c.getContext('2d');
            x.strokeStyle = color;
            x.globalAlpha = a;
            x.lineWidth = 2;
            x.beginPath();
            x.moveTo(-2, gap + 2);
            x.lineTo(gap + 2, -2);
            x.moveTo(-2, 2);
            x.lineTo(2, -2);
            x.moveTo(gap - 2, gap + 2);
            x.lineTo(gap + 2, gap - 2);
            x.stroke();
            return g.createPattern(c, 'repeat');
        };
        return { cut: mk(col.cut, 0.85, 8), mute: mk(col.mute, 0.95, 10), key: col.cut + col.mute };
    }
    const STEPS = [0.1, 0.2, 0.5, 1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200];
    const tickLabel = (t, step) => {
        if (step < 1) return Studio.time(t, true);
        return Studio.time(t);
    };

    function drawTimeline() {
        const cv = els.canvas, box = els.tl;
        if (!cv || !st.dur) return;
        const w = box.clientWidth || 800, L = tlLayout(), dpr = window.devicePixelRatio || 1;
        if (cv.width !== Math.round(w * dpr) || cv.height !== Math.round(L.h * dpr)) {
            cv.width = Math.round(w * dpr);
            cv.height = Math.round(L.h * dpr);
            cv.style.width = w + 'px';
            cv.style.height = L.h + 'px';
            els.inner.style.height = L.h + 'px';
        }
        const g = cv.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        const col = themeColors();
        if (!patterns || patterns.key !== col.cut + col.mute) patterns = makePatterns(g, col);
        const pps = st.view.pps, t0 = st.view.start, t1 = t0 + w / pps;
        const xOf = (t) => (t - t0) * pps;
        g.clearRect(0, 0, w, L.h);

        // ruler
        let step = STEPS[STEPS.length - 1];
        for (const s of STEPS) if (s * pps >= 76) { step = s; break; }
        g.font = '11px system-ui, -apple-system, "Segoe UI", sans-serif';
        g.textBaseline = 'middle';
        g.fillStyle = col.text;
        g.strokeStyle = col.tick;
        g.lineWidth = 1;
        g.beginPath();
        for (let t = Math.floor(t0 / step) * step; t <= t1 + step; t += step) {
            const x = Math.round(xOf(t)) + 0.5;
            g.moveTo(x, TL.ruler - 7);
            g.lineTo(x, TL.ruler);
            if (x > -40 && x < w + 40) g.fillText(tickLabel(t, step), x + 3, 8);
            for (let k = 1; k < 5; k++) {
                const xs = Math.round(xOf(t + (step * k) / 5)) + 0.5;
                g.moveTo(xs, TL.ruler - 3);
                g.lineTo(xs, TL.ruler);
            }
        }
        g.stroke();

        // lanes
        g.fillStyle = col.lane;
        g.fillRect(0, L.thumbsY, w, TL.thumbs);
        g.fillRect(0, L.waveY, w, TL.wave);
        g.fillRect(0, L.blurY, w, L.blurH);
        const endX = xOf(st.dur);
        if (endX < w) {
            g.clearRect(endX, L.thumbsY, w - endX, L.h - L.thumbsY);
        }

        // pictures: each slot shows the picture nearest its time
        const tw = Math.round(TL.thumbs * 16 / 9);
        if (st.thumbs.length) {
            const sorted = st.thumbs;
            const first = Math.floor(t0 * pps / tw);
            for (let k = first; k * tw / pps < Math.min(t1, st.dur); k++) {
                const x = k * tw - t0 * pps;
                const mid = (k * tw + tw / 2) / pps;
                let best = null, bd = Infinity;
                for (const th of sorted) {
                    const dd = Math.abs(th.t - mid);
                    if (dd < bd) {
                        bd = dd;
                        best = th;
                    }
                }
                if (best) g.drawImage(best.c, x, L.thumbsY, Math.min(tw, endX - x), TL.thumbs);
            }
        } else {
            g.fillStyle = col.text;
            g.fillText(st.thumbNote || '', 8, L.thumbsY + TL.thumbs / 2);
        }

        // the sound
        const mid = L.waveY + TL.wave / 2;
        if (st.wave) {
            const { bucket, peaks } = st.wave;
            const norm = st.wave.norm || 1;
            g.fillStyle = col.wave;
            for (let x = 0; x < Math.min(w, endX); x++) {
                const ta = t0 + x / pps, tb = ta + 1 / pps;
                const i0 = Math.max(0, Math.floor(ta / bucket)), i1 = Math.min(peaks.length - 1, Math.max(i0, Math.floor(tb / bucket)));
                let m = 0;
                for (let i = i0; i <= i1; i++) if (peaks[i] > m) m = peaks[i];
                const hh = Math.max(0.5, Math.min(1, m / norm) * (TL.wave / 2 - 2));
                g.fillRect(x, mid - hh, 1, hh * 2);
            }
        } else {
            g.fillStyle = col.text;
            g.fillText(st.waveNote || '', 8, mid);
        }

        // muted parts (over the sound), cuts (over pictures and sound)
        const off = -((t0 * pps) % 10);
        for (const m of st.edit.mutes) {
            if (m.e < t0 || m.s > t1) continue;
            const x = xOf(m.s), x2 = xOf(m.e);
            g.fillStyle = col.mute;
            g.globalAlpha = 0.18;
            g.fillRect(x, L.waveY, x2 - x, TL.wave);
            g.globalAlpha = 1;
            if (patterns.mute.setTransform) patterns.mute.setTransform(new DOMMatrix().translate(off, 0));
            g.fillStyle = patterns.mute;
            g.fillRect(x, L.waveY, x2 - x, TL.wave);
            g.fillStyle = col.mute;
            g.fillRect(x, L.waveY, x2 - x, 3);
        }
        for (const c of st.edit.cuts) {
            if (c.e < t0 || c.s > t1) continue;
            const x = xOf(c.s), x2 = Math.min(xOf(c.e), endX);
            g.fillStyle = col.cut;
            g.globalAlpha = 0.28;
            g.fillRect(x, L.thumbsY, x2 - x, L.waveY + TL.wave - L.thumbsY);
            g.globalAlpha = 1;
            if (patterns.cut.setTransform) patterns.cut.setTransform(new DOMMatrix().translate(off, 0));
            g.fillStyle = patterns.cut;
            g.fillRect(x, L.thumbsY, x2 - x, L.waveY + TL.wave - L.thumbsY);
            g.fillStyle = col.cut;
            g.fillRect(x, L.thumbsY, 2, L.waveY + TL.wave - L.thumbsY);
            g.fillRect(x2 - 2, L.thumbsY, 2, L.waveY + TL.wave - L.thumbsY);
            if (x2 - x > 44) {
                g.fillStyle = '#fff';
                g.font = '600 11px system-ui, sans-serif';
                g.fillText('CUT', Math.max(x, 0) + 6, L.thumbsY + 10);
            }
        }

        // blurs on their own lane
        g.font = '11px system-ui, sans-serif';
        for (const b of st.edit.blurs) {
            if (b.e < t0 || b.s > t1) continue;
            const row = Math.min(7, L.rows[b.id] || 0);
            const y = L.blurY + 3 + row * TL.row;
            const x = xOf(b.s), x2 = xOf(b.e);
            g.fillStyle = b.style === 'pixelate' ? col.pix : col.blur;
            g.globalAlpha = b.id === st.selBlur ? 1 : 0.78;
            g.beginPath();
            if (g.roundRect) g.roundRect(x, y, Math.max(3, x2 - x), TL.row - 3, 4);
            else g.rect(x, y, Math.max(3, x2 - x), TL.row - 3);
            g.fill();
            g.globalAlpha = 1;
            if (b.id === st.selBlur) {
                g.strokeStyle = col.text;
                g.lineWidth = 2;
                g.stroke();
            }
            if (x2 - x > 50) {
                g.fillStyle = '#fff';
                g.save();
                g.beginPath();
                g.rect(Math.max(0, x), y, x2 - Math.max(0, x), TL.row);
                g.clip();
                g.fillText(b.label || (b.style === 'pixelate' ? 'Pixelate' : 'Blur'), Math.max(0, x) + 5, y + (TL.row - 3) / 2);
                g.restore();
            }
        }
        if (!st.edit.blurs.length) {
            g.fillStyle = col.text;
            g.fillText('Blurs show here (press B)', 8, L.blurY + L.blurH / 2);
        }

        // the chosen part, the mark-in
        if (st.sel) {
            const x = xOf(st.sel.a), x2 = xOf(st.sel.b);
            g.fillStyle = col.sel;
            g.globalAlpha = 0.2;
            g.fillRect(x, L.thumbsY, x2 - x, L.h - L.thumbsY);
            g.globalAlpha = 1;
            g.fillRect(x - 1, 0, 2, L.h);
            g.fillRect(x2 - 1, 0, 2, L.h);
        }
        if (st.markIn !== null && !st.sel) {
            const x = xOf(st.markIn);
            g.fillStyle = col.sel;
            g.fillRect(x - 1, 0, 2, L.h);
            g.beginPath();
            g.moveTo(x, 0);
            g.lineTo(x + 8, 0);
            g.lineTo(x, 8);
            g.fill();
        }

        // the playhead
        const px = xOf(now());
        g.fillStyle = col.play;
        g.fillRect(Math.round(px) - 1, 0, 2, L.h);
        g.beginPath();
        g.moveTo(px - 6, 0);
        g.lineTo(px + 6, 0);
        g.lineTo(px, 8);
        g.fill();
        st.tlDirty = false;
    }

    function hitTest(x, y) {
        const L = tlLayout(), pps = st.view.pps;
        const t = clamp(st.view.start + x / pps, 0, st.dur);
        const tol = 6 / pps;
        if (y < L.thumbsY) return { zone: 'ruler', t };
        if (y >= L.blurY) {
            for (let i = st.edit.blurs.length - 1; i >= 0; i--) {
                const b = st.edit.blurs[i];
                const ry = L.blurY + 3 + Math.min(7, L.rows[b.id] || 0) * TL.row;
                if (y >= ry && y <= ry + TL.row - 2 && t >= b.s - tol && t <= b.e + tol) {
                    const edge = Math.abs(t - b.s) <= tol ? 's' : Math.abs(t - b.e) <= tol ? 'e' : 'body';
                    return { zone: 'blur', id: b.id, edge, t };
                }
            }
            return { zone: 'lane', t };
        }
        const kinds = y >= L.waveY ? ['mutes', 'cuts'] : ['cuts'];
        for (const kind of kinds) {
            const list = st.edit[kind];
            for (let i = 0; i < list.length; i++) {
                if (Math.abs(t - list[i].s) <= tol) return { zone: kind, i, edge: 's', t };
                if (Math.abs(t - list[i].e) <= tol) return { zone: kind, i, edge: 'e', t };
            }
        }
        return { zone: 'lane', t };
    }
    function canvasXY(e) {
        const r = els.canvas.getBoundingClientRect();
        return { x: e.clientX - r.left, y: e.clientY - r.top };
    }
    els.canvas.addEventListener('pointerdown', (e) => {
        if (!st.dur || st.rendering) return;
        const p = canvasXY(e);
        const h = hitTest(p.x, p.y);
        els.canvas.setPointerCapture(e.pointerId);
        if (h.zone === 'ruler') {
            st.tlDrag = { mode: 'scrub' };
            seek(h.t);
        } else if ((h.zone === 'cuts' || h.zone === 'mutes') && h.edge !== 'body') {
            pushUndo();
            st.tlDrag = { mode: 'edge', kind: h.zone, i: h.i, edge: h.edge };
        } else if (h.zone === 'blur') {
            selectBlur(h.id, false);
            const b = st.edit.blurs.find((x) => x.id === h.id);
            pushUndo();
            st.tlDrag = { mode: 'blur', id: h.id, edge: h.edge, t0: h.t, s0: b.s, e0: b.e };
        } else {
            st.tlDrag = { mode: 'select', a: h.t, x0: p.x, moved: false };
        }
    });
    els.canvas.addEventListener('pointermove', (e) => {
        const p = canvasXY(e);
        const d = st.tlDrag;
        if (!d) {
            const h = hitTest(p.x, p.y);
            els.canvas.style.cursor = h.zone === 'ruler' ? 'pointer' : (h.edge === 's' || h.edge === 'e') ? 'ew-resize' : h.zone === 'blur' ? 'grab' : 'crosshair';
            return;
        }
        const t = clamp(st.view.start + p.x / st.view.pps, 0, st.dur);
        if (d.mode === 'scrub') {
            seek(t);
        } else if (d.mode === 'edge') {
            const it = st.edit[d.kind][d.i];
            if (!it) return;
            if (d.edge === 's') it.s = r3(clamp(t, 0, it.e - 0.05));
            else it.e = r3(clamp(t, it.s + 0.05, st.maxT || st.dur));
            st.tlDirty = true;
            drawTimeline();
            renderStats();
        } else if (d.mode === 'blur') {
            const b = st.edit.blurs.find((x) => x.id === d.id);
            if (!b) return;
            const len = d.e0 - d.s0, max = st.maxT || st.dur;
            if (d.edge === 'body') {
                const s = clamp(d.s0 + (t - d.t0), 0, max - len);
                b.s = r3(s);
                b.e = r3(s + len);
            } else if (d.edge === 's') {
                b.s = r3(clamp(t, 0, b.e - 0.1));
            } else {
                b.e = r3(clamp(t, b.s + 0.1, max));
            }
            st.tlDirty = true;
            drawTimeline();
        } else if (d.mode === 'select') {
            if (Math.abs(p.x - d.x0) > 3) d.moved = true;
            if (d.moved) {
                st.sel = { a: r3(Math.min(d.a, t)), b: r3(Math.max(d.a, t)) };
                st.markIn = null;
                st.tlDirty = true;
                drawTimeline();
                renderSelection();
            }
        }
    });
    function endTlDrag(e) {
        const d = st.tlDrag;
        if (!d) return;
        st.tlDrag = null;
        if (d.mode === 'edge' || d.mode === 'blur') {
            tidy();
            if (snap() === st.undo[st.undo.length - 1]) st.undo.pop();
            else changed();
        } else if (d.mode === 'select') {
            if (!d.moved) {
                st.sel = null;
                renderSelection();
                seek(d.a);
            } else if (st.sel && st.sel.b - st.sel.a < 0.05) {
                st.sel = null;
                renderSelection();
            }
            st.tlDirty = true;
            drawTimeline();
        }
        if (e && els.canvas.hasPointerCapture && els.canvas.hasPointerCapture(e.pointerId)) els.canvas.releasePointerCapture(e.pointerId);
    }
    els.canvas.addEventListener('pointerup', endTlDrag);
    els.canvas.addEventListener('pointercancel', endTlDrag);
    els.canvas.addEventListener('dblclick', (e) => {
        const p = canvasXY(e);
        const t = clamp(st.view.start + p.x / st.view.pps, 0, st.dur);
        const i = X.find(t, st.edit.cuts);
        if (i >= 0) {
            st.sel = { a: st.edit.cuts[i].s, b: st.edit.cuts[i].e };
            renderSelection();
            st.tlDirty = true;
            drawTimeline();
        }
    });
    els.tl.addEventListener('wheel', (e) => {
        if (!st.dur) return;
        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            const p = canvasXY(e);
            setZoom(st.view.pps * (e.deltaY < 0 ? 1.25 : 0.8), p.x);
        } else if (Math.abs(e.deltaY) > Math.abs(e.deltaX) && !e.shiftKey && els.tl.scrollWidth > els.tl.clientWidth + 1) {
            e.preventDefault();
            els.tl.scrollLeft += e.deltaY;
        }
    }, { passive: false });
    els.tl.addEventListener('scroll', () => {
        st.view.start = els.tl.scrollLeft / st.view.pps;
        st.tlDirty = true;
        drawTimeline();
    });
    window.addEventListener('resize', () => {
        if (!st.dur) return;
        if (st.view.fit) setZoom(fitPps(), 0);
        else setZoom(st.view.pps);
        tick(true);
    });

    // ---------------- actions ----------------

    function needSel(what) {
        if (st.sel && st.sel.b - st.sel.a >= 0.05) return st.sel;
        toast('info', 'First choose a part: drag across the timeline, or press I at the start and O at the end. Then ' + what + '.');
        return null;
    }
    function cutSel() {
        const s = needSel('press X to cut it');
        if (!s) return;
        if (X.keptOf(s.a, s.b, st.edit.cuts) < 0.01) {
            toast('info', 'That part is cut already. Remove the cut in the list to bring it back.');
            return;
        }
        if (change((ed) => ed.cuts.push({ s: s.a, e: s.b }))) {
            toast('success', 'Cut ' + X.fmt(s.a) + ' – ' + X.fmt(s.b) + ' (' + r3(s.b - s.a) + ' s).');
            st.sel = null;
            renderSelection();
            drawTimeline();
        }
    }
    function muteSel() {
        const s = needSel('press M to mute it');
        if (!s) return;
        if (change((ed) => ed.mutes.push({ s: s.a, e: s.b }))) {
            toast('success', 'Muted ' + X.fmt(s.a) + ' – ' + X.fmt(s.b) + '.');
            st.sel = null;
            renderSelection();
            drawTimeline();
        }
    }
    function markIn() {
        const t = r3(now());
        st.markIn = t;
        if (st.sel && st.sel.b > t + 0.05) st.sel = { a: t, b: st.sel.b };
        else st.sel = null;
        renderSelection();
        st.tlDirty = true;
        drawTimeline();
    }
    function markOut() {
        const t = r3(now());
        const a = st.sel ? st.sel.a : st.markIn;
        if (a === null || a === undefined || t <= a + 0.05) {
            toast('info', 'Press I where the part starts, then O where it ends.');
            return;
        }
        st.sel = { a, b: t };
        st.markIn = null;
        renderSelection();
        st.tlDirty = true;
        drawTimeline();
    }
    function trimStart() {
        const t = r3(now());
        if (t < 0.1) {
            toast('info', 'Move the player to where the copy should start, then press Trim start.');
            return;
        }
        if (change((ed) => ed.cuts.push({ s: 0, e: t }))) toast('success', 'The copy starts at ' + X.fmt(t) + '.');
    }
    function trimEnd() {
        const t = r3(now()), end = st.maxT || st.dur;
        if (end - t < 0.1) {
            toast('info', 'Move the player to where the copy should end, then press Trim end.');
            return;
        }
        if (change((ed) => ed.cuts.push({ s: t, e: end }))) toast('success', 'The copy ends at ' + X.fmt(t) + '.');
    }
    function blurScreens() {
        const list = X.screenBlurs(st.d.layout, st.maxT || st.dur);
        if (!list.length) {
            toast('info', 'No screen share or shared video was recorded in this meeting\'s layout.');
            return;
        }
        const has = (b) => st.edit.blurs.some((o) => Math.abs(o.s - b.s) < 0.05 && Math.abs(o.e - b.e) < 0.05 && Math.abs(o.x - b.x) < 0.005 && Math.abs(o.y - b.y) < 0.005);
        const fresh = list.filter((b) => !has(b));
        if (!fresh.length) {
            toast('info', 'Every screen share is blurred already.');
            return;
        }
        if (change((ed) => ed.blurs.push(...fresh))) {
            toast('success', fresh.length + ' screen share' + (fresh.length === 1 ? '' : 's') + ' blurred (' + fresh.reduce((n, b) => n + b.e - b.s, 0).toFixed(0) + ' s in all).');
        }
    }
    function silentEnds() {
        if (!st.wave) {
            toast('info', st.waveNote && !/Loading/.test(st.waveNote) ? 'There is no sound to read, so silence cannot be found.' : 'The sound is still loading. Try again in a moment.');
            return;
        }
        const r = X.silentEnds(st.wave, st.maxT || st.dur);
        if (!r || (r.start === null && r.end === null)) {
            toast('info', 'No silent start or end longer than a second was found.');
            return;
        }
        const end = st.maxT || st.dur;
        if (change((ed) => {
            if (r.start !== null) ed.cuts.push({ s: 0, e: r.start });
            if (r.end !== null) ed.cuts.push({ s: r.end, e: end });
        })) {
            toast('success', 'Silence cut' + (r.start !== null ? ' at the start (' + X.fmt(r.start) + ')' : '') + (r.end !== null ? (r.start !== null ? ' and' : '') + ' at the end (from ' + X.fmt(r.end) + ')' : '') + '.');
        }
    }
    function deleteBlur(id) {
        change((ed) => {
            ed.blurs = ed.blurs.filter((b) => b.id !== id);
        });
        if (st.selBlur === id) st.selBlur = null;
        renderAll();
    }

    // ---------------- side panels ----------------

    function renderSelection() {
        const el = $id('reSel');
        if (!el) return;
        if (st.sel) {
            el.innerHTML = '<i class="bx bx-select-multiple me-1"></i>Chosen: <b>' + esc(X.fmt(st.sel.a)) + ' – ' + esc(X.fmt(st.sel.b)) + '</b> (' + esc((st.sel.b - st.sel.a).toFixed(1)) + ' s)'
                + ' <button type="button" class="btn btn-link btn-sm p-0 ms-1" id="reSelClear">clear</button>';
        } else if (st.markIn !== null) {
            el.innerHTML = '<i class="bx bx-log-in me-1"></i>From <b>' + esc(X.fmt(st.markIn)) + '</b>: press O at the end';
        } else {
            el.innerHTML = '<i class="bx bx-info-circle me-1"></i>Drag across the timeline (or press I and O) to choose a part';
        }
        $('#reCut, #reMute').prop('disabled', !!st.rendering).toggleClass('is-ready', !!st.sel);
    }

    function rangeItem(kind, r, i) {
        return '<div class="re-item" data-kind="' + kind + '" data-i="' + i + '">'
            + '<span class="re-chip re-chip-' + kind + '"></span>'
            + '<input class="form-control form-control-sm re-t" data-f="s" value="' + esc(X.fmt(r.s)) + '" aria-label="Start">'
            + '<span class="text-secondary">–</span>'
            + '<input class="form-control form-control-sm re-t" data-f="e" value="' + esc(X.fmt(r.e)) + '" aria-label="End">'
            + '<span class="small text-secondary re-len">' + esc((r.e - r.s).toFixed(1)) + ' s</span>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="go" title="Go there"><i class="bx bx-target-lock"></i></button>'
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="del" title="Remove"><i class="bx bx-trash"></i></button>'
            + '</div>';
    }
    function renderRanges() {
        const empty = (text) => '<div class="re-empty small text-secondary">' + text + '</div>';
        $('#reCutsN').text(st.edit.cuts.length);
        $('#reMutesN').text(st.edit.mutes.length);
        $('#reCuts').html(st.edit.cuts.length ? st.edit.cuts.map((c, i) => rangeItem('cuts', c, i)).join('') : empty('Nothing is cut yet. Choose a part and press X, or use Trim start / Trim end.'));
        $('#reMutes').html(st.edit.mutes.length ? st.edit.mutes.map((m, i) => rangeItem('mutes', m, i)).join('') : empty('Nothing is muted. Choose a part and press M to silence it (music, a slip of the tongue).'));
    }
    function renderBlurList() {
        $('#reBlursN').text(st.edit.blurs.length);
        if (!st.edit.blurs.length) {
            $('#reBlurs').html('<div class="re-empty small text-secondary">No blurs. Press B and drag a box over the picture, or blur every screen share at once.</div>');
            return;
        }
        $('#reBlurs').html(st.edit.blurs.map((b) => {
            const pct = Math.round(b.strength * 100);
            return '<div class="re-item re-blur' + (b.id === st.selBlur ? ' is-sel' : '') + '" data-kind="blurs" data-id="' + esc(b.id) + '">'
                + '<div class="d-flex align-items-center gap-2">'
                + '<span class="re-chip re-chip-' + (b.style === 'pixelate' ? 'pix' : 'blur') + '"></span>'
                + '<input class="form-control form-control-sm" data-f="label" maxlength="60" placeholder="' + (b.style === 'pixelate' ? 'Pixelate' : 'Blur') + '" value="' + esc(b.label || '') + '" aria-label="Name">'
                + '<button type="button" class="btn btn-sm btn-light" data-act="go" title="Show it"><i class="bx bx-target-lock"></i></button>'
                + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="del" title="Remove"><i class="bx bx-trash"></i></button>'
                + '</div>'
                + '<div class="d-flex align-items-center gap-2 mt-2">'
                + '<input class="form-control form-control-sm re-t" data-f="s" value="' + esc(X.fmt(b.s)) + '" aria-label="Start">'
                + '<span class="text-secondary">–</span>'
                + '<input class="form-control form-control-sm re-t" data-f="e" value="' + esc(X.fmt(b.e)) + '" aria-label="End">'
                + '<select class="form-select form-select-sm re-style" data-f="style" aria-label="Look"><option value="blur"' + (b.style === 'blur' ? ' selected' : '') + '>Blur</option><option value="pixelate"' + (b.style === 'pixelate' ? ' selected' : '') + '>Pixelate</option></select>'
                + '</div>'
                + '<div class="d-flex align-items-center gap-2 mt-2"><span class="small text-secondary">Strength</span>'
                + '<input type="range" class="form-range" min="0" max="1" step="0.05" data-f="strength" value="' + b.strength + '" aria-label="Strength">'
                + '<span class="small text-dark re-pct">' + pct + '%</span></div>'
                + '</div>';
        }).join(''));
    }
    function renderStats() {
        const out = X.keptLength(st.edit.cuts, st.dur, st.nominal);
        $('#reOrig').text(X.fmt(st.dur));
        $('#reEdited').text(X.fmt(out));
        const gone = st.dur - out;
        $('#reGone').text(gone > 0.05 ? '(' + X.fmt(gone) + ' cut)' : '');
        $('#reCounts').text(st.edit.cuts.length + ' cut' + (st.edit.cuts.length === 1 ? '' : 's') + ' · ' + st.edit.mutes.length + ' muted · ' + st.edit.blurs.length + ' blur' + (st.edit.blurs.length === 1 ? '' : 's'));
    }
    function renderTranscriptMarks() {
        document.querySelectorAll('#reTrList .re-line').forEach((el) => {
            const seg = st.d.transcript[Number(el.dataset.i)];
            if (!seg) return;
            const s = Number(seg.s), e = Math.max(s, Number(seg.e) || s);
            const kept = e > s ? X.keptOf(s, e, st.edit.cuts) : (X.find(s, st.edit.cuts) >= 0 ? 0 : 1);
            el.classList.toggle('is-cut', kept <= 0.05);
            el.classList.toggle('is-part', kept > 0.05 && kept < e - s - 0.05);
        });
    }
    function renderTranscript() {
        const list = (st.d && st.d.transcript) || [];
        if (!list.length) {
            $('#reTrList').html('<div class="re-empty text-center py-4"><i class="bx bx-text text-secondary" style="font-size: 2rem"></i><p class="text-dark mt-2 mb-1">No transcript.</p><small class="text-secondary">Make one on the recording page to cut by lines.</small></div>');
            $('#reTrTools').addClass('d-none');
            return;
        }
        $('#reTrTools').removeClass('d-none');
        const q = st.trQuery.toLowerCase();
        const html = list.map((seg, i) => {
            if (q && !String(seg.text || '').toLowerCase().includes(q) && !String(seg.speaker || '').toLowerCase().includes(q)) return '';
            return '<div class="re-line" data-i="' + i + '"><input class="form-check-input" type="checkbox" data-i="' + i + '"' + (st.checked.has(i) ? ' checked' : '') + ' aria-label="Choose this line">'
                + '<button type="button" class="re-line-t" data-t="' + Number(seg.s) + '">' + esc(X.fmt(seg.s)) + '</button>'
                + '<div class="re-line-x text-dark" data-t="' + Number(seg.s) + '">' + (seg.speaker ? '<b>' + esc(seg.speaker) + '</b> ' : '') + esc(seg.text || '') + '</div></div>';
        }).join('');
        $('#reTrList').html(html || '<div class="re-empty small text-secondary">Nothing matches.</div>');
        renderTranscriptMarks();
        renderTicks();
    }
    function renderTicks() {
        const n = st.checked.size;
        $('#reTrCut').prop('disabled', !n || !!st.rendering).html('<i class="bx bx-cut me-1"></i>Cut ' + (n ? n + ' line' + (n === 1 ? '' : 's') : 'these lines'));
        $('#reTrClear').toggleClass('d-none', !n);
    }
    function cutLines() {
        const lines = [...st.checked].sort((a, b) => a - b).map((i) => st.d.transcript[i]).filter(Boolean)
            .map((s) => ({ s: Number(s.s), e: Math.max(Number(s.s) + 0.1, Number(s.e) || Number(s.s)) }));
        if (!lines.length) return;
        // lines next to each other are cut with the pause between them
        const joined = [];
        for (const l of lines) {
            const last = joined[joined.length - 1];
            if (last && l.s - last.e < 0.6) last.e = Math.max(last.e, l.e);
            else joined.push({ s: l.s, e: l.e });
        }
        if (change((ed) => ed.cuts.push(...joined))) {
            toast('success', lines.length + ' line' + (lines.length === 1 ? '' : 's') + ' cut.');
            st.checked.clear();
            renderTranscript();
        }
    }

    function renderAll() {
        renderStats();
        renderRanges();
        renderBlurList();
        renderSelection();
        renderTranscriptMarks();
        renderSaved();
        $('#reUndo').prop('disabled', !st.undo.length);
        $('#reRedo').prop('disabled', !st.redo.length);
        st.tlDirty = true;
        tick(true);
    }

    // list edits
    $('#reEdits').on('change', 'input, select', function () {
        const $it = $(this).closest('.re-item');
        const kind = $it.data('kind'), f = this.dataset.f;
        if (!kind || !f) return;
        if (kind === 'blurs') {
            const id = String($it.data('id'));
            if (f === 'label' || f === 'style' || f === 'strength') {
                const v = f === 'strength' ? Number(this.value) : String(this.value);
                change((ed) => {
                    const b = ed.blurs.find((x) => x.id === id);
                    if (b) b[f] = v;
                });
                if (f === 'style') renderBlurList();
                return;
            }
        }
        const t = X.parseTime(this.value);
        if (t === null) {
            toast('warning', 'Write times like 12:03.5 (minutes:seconds).');
            renderAll();
            return;
        }
        const ok = change((ed) => {
            const it = kind === 'blurs' ? ed.blurs.find((x) => x.id === String($it.data('id'))) : ed[kind][Number($it.data('i'))];
            if (!it) return;
            it[f] = t;
            if (it.e - it.s < 0.05) {
                if (f === 's') it.e = Math.min(st.maxT || st.dur, t + 1);
                else it.s = Math.max(0, t - 1);
            }
        });
        if (!ok) renderAll();
    });
    $('#reEdits').on('input', 'input[type="range"]', function () {
        const $it = $(this).closest('.re-item');
        const b = st.edit.blurs.find((x) => x.id === String($it.data('id')));
        $it.find('.re-pct').text(Math.round(Number(this.value) * 100) + '%');
        if (b) {
            const el = els.boxes.querySelector('.re-box[data-id="' + b.id + '"]');
            if (el) boxStyle(el, Object.assign({}, b, { strength: Number(this.value) }), pictureRect());
        }
    });
    $('#reEdits').on('click', '[data-act]', function (e) {
        e.stopPropagation();
        const $it = $(this).closest('.re-item');
        const kind = $it.data('kind'), act = $(this).data('act');
        if (kind === 'blurs') {
            const id = String($it.data('id'));
            if (act === 'del') deleteBlur(id);
            else if (act === 'go') selectBlur(id, true);
            return;
        }
        const i = Number($it.data('i'));
        const it = st.edit[kind][i];
        if (!it) return;
        if (act === 'del') {
            change((ed) => ed[kind].splice(i, 1));
        } else if (act === 'go') {
            const was = st.asEdited;
            st.asEdited = false; // show what is under the cut
            seek(Math.max(0, it.s - 1));
            st.sel = { a: it.s, b: it.e };
            renderSelection();
            st.asEdited = was;
            drawTimeline();
        }
    });
    $('#reEdits').on('click', '.re-blur', function (e) {
        if ($(e.target).closest('input, select, button').length) return;
        selectBlur(String($(this).data('id')), true);
    });
    $('#reEdits').on('focus', '.re-blur input, .re-blur select', function () {
        const id = String($(this).closest('.re-blur').data('id'));
        if (st.selBlur !== id) {
            st.selBlur = id;
            $('.re-blur').removeClass('is-sel');
            $(this).closest('.re-blur').addClass('is-sel');
            st.tlDirty = true;
            tick(true);
        }
    });

    // transcript
    $('#reTrList').on('click', '.re-line-t, .re-line-x', function () {
        seek(Number($(this).data('t')));
    });
    $('#reTrList').on('change', 'input[type="checkbox"]', function () {
        const i = Number($(this).data('i'));
        if (this.checked) st.checked.add(i);
        else st.checked.delete(i);
        renderTicks();
    });
    $('#reTrSearch').on('input', function () {
        st.trQuery = String(this.value || '').trim();
        renderTranscript();
    });
    $('#reTrCut').on('click', cutLines);
    $('#reTrClear').on('click', () => {
        st.checked.clear();
        renderTranscript();
    });

    // buttons
    const btn = (id, fn) => {
        const el = $id(id);
        if (el) el.addEventListener('click', (e) => {
            e.preventDefault();
            fn();
            el.blur();
        });
    };
    btn('rePlay', togglePlay);
    btn('reBack', () => step(-5));
    btn('reFwd', () => step(5));
    btn('reStart', () => seek(0));
    btn('reEnd', () => seek(st.dur));
    btn('reIn', markIn);
    btn('reOut', markOut);
    btn('reCut', cutSel);
    btn('reMute', muteSel);
    btn('reBlur', startBlur);
    btn('reTrimStart', trimStart);
    btn('reTrimEnd', trimEnd);
    btn('reUndo', undo);
    btn('reRedo', redo);
    btn('reScreens', blurScreens);
    btn('reSilence', silentEnds);
    btn('reZoomIn', () => setZoom(st.view.pps * 1.6));
    btn('reZoomOut', () => setZoom(st.view.pps / 1.6));
    btn('reZoomFit', () => setZoom(fitPps(), 0));
    btn('reMake', makeCopy);
    $(document).on('click', '#reSelClear', () => {
        st.sel = null;
        st.markIn = null;
        renderSelection();
        drawTimeline();
    });
    $('#reAsEdited').on('change', function () {
        st.asEdited = this.checked;
        tick(true);
    });
    $('#reSound').on('click', function () {
        st.userMuted = !st.userMuted;
        $(this).find('i').attr('class', 'bx ' + (st.userMuted ? 'bx-volume-mute' : 'bx-volume-full'));
        tick(true);
    });

    // keys
    document.addEventListener('keydown', (e) => {
        if (st.rendering || !st.d || !st.d.video) return;
        const tag = (e.target && e.target.tagName) || '';
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(tag) || (e.target && e.target.isContentEditable)) return;
        if (document.querySelector('.modal.show')) return;
        const k = e.key;
        if ((e.ctrlKey || e.metaKey) && (k === 'z' || k === 'Z')) {
            e.preventDefault();
            if (e.shiftKey) redo();
            else undo();
            return;
        }
        if ((e.ctrlKey || e.metaKey) && (k === 'y' || k === 'Y')) {
            e.preventDefault();
            redo();
            return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        let done = true;
        switch (k) {
            case ' ': togglePlay(); break;
            case 'j': case 'J': step(-5); break;
            case 'k': case 'K': video.pause(); break;
            case 'l': case 'L': step(5); break;
            case 'ArrowLeft': step(e.shiftKey ? -5 : -1); break;
            case 'ArrowRight': step(e.shiftKey ? 5 : 1); break;
            case ',': step(-1 / 30); break;
            case '.': step(1 / 30); break;
            case 'Home': seek(0); break;
            case 'End': seek(st.dur); break;
            case 'i': case 'I': markIn(); break;
            case 'o': case 'O': markOut(); break;
            case 'x': case 'X': cutSel(); break;
            case 'Delete': case 'Backspace':
                if (st.selBlur && !st.sel) deleteBlur(st.selBlur);
                else cutSel();
                break;
            case 'm': case 'M': muteSel(); break;
            case 'b': case 'B': startBlur(); break;
            case 'u': undo(); break;
            case 'U': redo(); break;
            case '+': case '=': setZoom(st.view.pps * 1.6); break;
            case '-': case '_': setZoom(st.view.pps / 1.6); break;
            case '0': setZoom(fitPps(), 0); break;
            case 'Escape':
                if (st.drawing) stopBlur();
                else if (st.sel || st.markIn !== null) {
                    st.sel = null;
                    st.markIn = null;
                    renderSelection();
                } else if (st.selBlur) {
                    st.selBlur = null;
                    renderBlurList();
                }
                tick(true);
                break;
            default: done = false;
        }
        if (done) e.preventDefault();
    });

    // ---------------- making the copy ----------------

    function modal() {
        return bootstrap.Modal.getOrCreateInstance($id('reMakeModal'), { backdrop: 'static', keyboard: false });
    }
    function makeStep(title, p, line, sub) {
        $('#reMakeTitle').text(title);
        $('#reMakeBar').css('width', Math.round(clamp(p, 0, 1) * 1000) / 10 + '%').attr('aria-valuenow', Math.round(p * 100));
        $('#reMakeLine').text(line || '');
        $('#reMakeSub').text(sub || '');
    }
    async function makeCopy() {
        if (st.rendering || !st.d || !st.d.video) return;
        const why = await X.unsupported();
        if (why) {
            toast('error', X.NO_BROWSER, 'This browser cannot make the copy');
            return;
        }
        if (!st.edit.cuts.length && !st.edit.mutes.length && !st.edit.blurs.length) {
            toast('info', 'Nothing is changed yet: cut, mute or blur something first.');
            return;
        }
        st.dirty = true;
        const saved = await save();
        if (saved === false) {
            toast('error', 'The draft could not be saved, so the copy was not started: ' + (st.saveError || ''), 'Error!');
            return;
        }
        video.pause();
        stopBlur();
        // nothing on the page moves while the copy is made: live blur boxes and
        // animations would keep the graphics busy that the copy needs
        els.root.classList.add('is-rendering');
        document.body.classList.add('re-busy');
        const ctl = new AbortController();
        st.rendering = { ctl, phase: 'render' };
        $('#reMakeError').addClass('d-none').text('');
        $('#reMakeCancel').prop('disabled', false).text('Cancel');
        $('#reMakeDone').addClass('d-none');
        makeStep('Making the copy…', 0, 'Reading the recording…', '');
        modal().show();
        renderSelection();
        renderTicks();
        let made = null;
        try {
            made = await X.render({
                url: X.sameOrigin(st.d.video.url), edit: payload(), id: C.id, duration: st.dur, nominal: st.nominal,
                maxBytes: (C.limits && C.limits.maxBytes) || 0, signal: ctl.signal,
                onProgress: (p) => {
                    if (p.phase === 'render') {
                        makeStep('Making the copy…', 0.02 + 0.8 * p.p, X.fmt(p.done) + ' of ' + X.fmt(p.total) + ' made',
                            p.speed.toFixed(p.speed < 10 ? 1 : 0) + '× real time · about ' + Studio.time(p.left) + ' left');
                    } else if (p.phase === 'finish') {
                        makeStep('Finishing the file…', 0.83, X.fmt(p.total) + ' made', '');
                    }
                },
            });
            st.rendering.phase = 'upload';
            const title = String(st.d.recording.title || 'Recording').replace(/[\\/:*?"<>|]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160) || 'Recording';
            makeStep('Saving the copy to the library…', 0.84, Studio.bytes(made.file.size) + ' · made at ' + made.speed.toFixed(1) + '× real time', '');
            const media = await Studio.upload(made.file, {
                kind: 'video', source: 'meet', name: title + ' (edited).mp4', width: made.width, height: made.height,
                duration: made.duration, thumb: made.thumb || null, meta: { meetRecordingId: C.id },
            }, (p) => {
                if (ctl.signal.aborted) return;
                makeStep('Saving the copy to the library…', 0.84 + 0.14 * p, Math.round(p * 100) + '% of ' + Studio.bytes(made.file.size), '');
            });
            st.rendering.phase = 'link';
            makeStep('Linking it to the recording…', 0.99, '', '');
            await post(C.routes.action, { id: C.id, action: 'edited', mediaId: media.id, edit: payload() });
            await X.opfsRemove(made.name);
            makeStep('Done', 1, 'The edited copy is in the library.', '');
            st.rendering = null;
            els.root.classList.remove('is-rendering');
            document.body.classList.remove('re-busy');
            window.removeEventListener('beforeunload', warnUnload);
            toast('success', 'The edited copy is saved.', 'Done');
            setTimeout(() => {
                window.location.href = C.routes.back + '#edited';
            }, 600);
        } catch (e) {
            if (made) await X.opfsRemove(made.name);
            const stopped = e instanceof Stop || ctl.signal.aborted;
            st.rendering = null;
            els.root.classList.remove('is-rendering');
            document.body.classList.remove('re-busy');
            if (stopped) {
                modal().hide();
                toast('info', 'Stopped. Nothing was saved; the draft is kept.');
            } else {
                $('#reMakeError').removeClass('d-none').text(e.message || 'The copy could not be made.');
                makeStep('The copy was not made', 0, '', '');
                $('#reMakeCancel').text('Close');
            }
            renderSelection();
            renderTicks();
        }
    }
    $('#reMakeCancel').on('click', function () {
        if (st.rendering && st.rendering.ctl) {
            $(this).prop('disabled', true).text('Stopping…');
            st.rendering.ctl.abort();
            if (st.rendering.phase !== 'render') {
                // the upload/link cannot be stopped half-way safely: it finishes, then the page moves on
                $(this).text('Finishing the upload…');
            }
        } else {
            modal().hide();
        }
    });
    function warnUnload(e) {
        if (st.rendering) {
            e.preventDefault();
            e.returnValue = 'The copy is still being made.';
            return e.returnValue;
        }
        return undefined;
    }
    window.addEventListener('beforeunload', warnUnload);
    window.addEventListener('pagehide', () => {
        if (st.dirty && !st.rendering) beacon();
    });

    // ---------------- loading ----------------

    function loadPictures() {
        const url = X.sameOrigin(st.d.video.url);
        const count = Math.round(clamp(st.dur / 20, 12, 48));
        X.thumbnails(url, count, { w: 160, h: 90 }, (i, t, c) => {
            st.thumbs.push({ t, c });
            st.tlDirty = true;
            drawTimeline();
        }).then((n) => {
            if (!n) st.thumbNote = 'No pictures (this browser cannot read the video here).';
            st.tlDirty = true;
            drawTimeline();
        }).catch((e) => {
            console.warn('Meet edit: pictures', e);
            st.thumbNote = 'The pictures could not be loaded.';
            drawTimeline();
        });
    }
    function loadSound() {
        const d = st.d;
        let url = null;
        if (d.audio && d.audio.url) url = d.audio.url;
        else if (d.video && (d.video.sizeBytes || 0) < 400 * 1048576) url = d.video.url;
        if (!url) {
            st.waveNote = 'No waveform: this recording has no small audio copy.';
            drawTimeline();
            return;
        }
        X.peaks(X.sameOrigin(url), {
            duration: st.dur,
            onProgress: (f, part) => {
                st.wave = part;
                st.wave.norm = 0.5;
                st.waveNote = 'Loading the sound… ' + Math.round(f * 100) + '%';
                st.tlDirty = true;
                drawTimeline();
            },
        }).then((w) => {
            if (!w) {
                st.wave = null;
                st.waveNote = 'No sound to show.';
            } else {
                // the loud end of normal speech fills the lane
                const sorted = Array.from(w.peaks).filter((v) => v > 0).sort((a, b) => a - b);
                w.norm = Math.max(0.05, sorted.length ? sorted[Math.floor(sorted.length * 0.98)] : 1);
                st.wave = w;
            }
            st.tlDirty = true;
            drawTimeline();
        }).catch((e) => {
            console.warn('Meet edit: sound', e);
            st.wave = null;
            st.waveNote = 'The sound could not be read for the waveform.';
            drawTimeline();
        });
    }

    async function start() {
        let res;
        try {
            res = await Studio.get(C.routes.data, { id: C.id });
        } catch (e) {
            $('#reLoading').html('<p class="text-danger mb-0">' + esc(e.message) + '</p>');
            return;
        }
        const d = st.d = res.data;
        $('#reTitle').text(d.recording.title || 'Recording');
        if (!d.video) {
            $('#reLoading').html('<i class="bx bx-video-off text-secondary" style="font-size: 2.4rem"></i><p class="text-dark mt-2 mb-1">The video is not in the library yet.</p><small class="text-secondary">Come back when the recording has finished saving.</small>');
            $('#reMake').prop('disabled', true);
            return;
        }
        st.nominal = Number(d.lengthSec) || (d.recording.durationMs || d.video.durationMs || 0) / 1000;
        st.dur = st.nominal;
        st.maxT = st.nominal + ((C.limits && C.limits.slack) || 0.5) - 0.05;
        st.edit = X.normalize(d.edit || {}, st.maxT);
        if (d.recording.width && d.recording.height) els.stage.style.aspectRatio = d.recording.width + ' / ' + d.recording.height;
        video.src = X.sameOrigin(d.video.url);
        if (d.video.thumb) video.poster = d.video.thumb;
        els.root.classList.remove('re-loading');
        $('#reLoading').addClass('d-none');
        if (d.editedMedia) {
            $('#reHasCopy').removeClass('d-none').find('span').text('A copy made ' + (d.editedAt || 'before') + ' is linked to this recording; making a new one replaces the link (the old file stays in the Studio library).');
        }
        st.unsupported = await X.unsupported();
        if (st.unsupported) {
            $('#reSupport').html('<div class="alert alert-warning text-dark mb-3"><i class="bx bx-error me-2"></i>' + esc(X.NO_BROWSER) + ' You can still edit here: the draft is saved, and the copy can be made later from Chrome or Edge.</div>');
            $('#reMake').prop('disabled', true);
        } else {
            X.opfsSweep(6);
        }
        await new Promise((resolve) => {
            if (video.readyState >= 1) return resolve();
            video.addEventListener('loadedmetadata', resolve, { once: true });
            video.addEventListener('error', resolve, { once: true });
        });
        if (video.error) {
            $('#reStageMsg').removeClass('d-none').text('The video could not be played here.');
        }
        if (isFinite(video.duration) && video.duration > 0) st.dur = video.duration;
        if (!st.nominal) {
            st.nominal = st.dur;
            st.maxT = st.dur;
        }
        st.edit = X.normalize(st.edit, st.maxT);
        setZoom(fitPps(), 0);
        renderTranscript();
        renderAll();
        renderSaved();
        video.addEventListener('play', () => tick());
        video.addEventListener('pause', () => tick(true));
        video.addEventListener('seeked', () => tick(true));
        video.addEventListener('timeupdate', () => {
            if (video.paused) tick(true);
        });
        loadPictures();
        loadSound();
    }

    start();
})();
