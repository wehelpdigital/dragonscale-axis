/*
 * DS AXIS Meet: one recording after the meeting (window.MeetRec).
 *
 * The page (resources/views/meet/recording.blade.php): the player, the
 * transcript (click a line to seek, search, copy), AI clip ideas (preview,
 * edit, add from the player, find with AI), show notes and the public
 * episode page. Statuses refresh every 5 s while a transcript or the AI is on
 * its way (meet:run does the work). "Edit a copy" opens the editor
 * (meet-recording-edit.js); the "Edited copy" card plays, downloads,
 * schedules or unlinks the copy and can put it on the episode page. Reels
 * are always cut from the ORIGINAL, with the original's times.
 *
 * "Make reel", all in this browser:
 *   1. cut [start - 0.4, end + 0.4] out of the recording with Mediabunny,
 *      reading the file by HTTP ranges (UrlSource, same origin), into an
 *      H.264/AAC MP4 (the AAC encoder extension when the browser has none);
 *   2. Studio.upload it to the library (source "meet", size/length/thumb given);
 *   3. POST studio-project-create (preset reels, the room's company);
 *   4. POST studio-editor-save with a 1080x1920 timeline: the clip cut at
 *      speaker changes (pieces under 2.5 s join a neighbour), each piece
 *      cropped to the speaker's tile (fit cover + zoom/pan, the same maths as
 *      Studio.R.drawMain) or the whole frame on blurred bars; captions from
 *      the transcript's words (2-4 per caption, bottom third, the company's
 *      theme, a word animation); the clip's hook as a title for ~3.5 s;
 *   5. POST meet-clip-action made, and open the reel in the Studio editor.
 *
 * The pure parts (M.pieces, M.crop, M.framing, M.words, M.captionGroups,
 * M.buildTimeline) need no page, so they can be checked on their own.
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const M = window.MeetRec = window.MeetRec || {};
    const C = window.MEET_REC || null;

    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
    const r2 = (n) => Math.round(n * 100) / 100;
    const r3 = (n) => Math.round(n * 1000) / 1000;
    const r4 = (n) => Math.round(n * 10000) / 10000;
    const uid = () => (Studio.uid ? Studio.uid() : 'i' + Math.random().toString(36).slice(2, 10));

    /** The reel: Instagram Reels preset, padding around the clip, shortest camera piece. */
    M.REEL = { width: 1080, height: 1920, fps: 30, pad: 0.4, minPiece: 2.5, maxZoom: 4 };

    // ------------------------------------------------------------------
    // Times
    // ------------------------------------------------------------------

    M.fmt = (sec, tenths) => (Studio.time ? Studio.time(sec, tenths) : String(sec));

    /** A chapter time as YouTube lists it: "00:00", "04:05", "1:02:03". */
    M.stamp = function (sec) {
        sec = Math.max(0, Math.floor(Number(sec) || 0));
        const h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60), s = sec % 60;
        const two = (n) => String(n).padStart(2, '0');
        return h ? h + ':' + two(m) + ':' + two(s) : two(m) + ':' + two(s);
    };

    /** "1:02.5", "62.5", "1:01:02" → seconds (null when it is not a time). */
    M.parseTime = function (v) {
        v = String(v === null || v === undefined ? '' : v).trim().replace(',', '.');
        if (!v) return null;
        if (/^\d+(\.\d+)?$/.test(v)) return Number(v);
        const m = /^(?:(\d+):)?(\d{1,3}):(\d{1,2}(?:\.\d+)?)$/.exec(v);
        if (!m) return null;
        return Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + Number(m[3]);
    };

    // ------------------------------------------------------------------
    // Who is talking, where they sit in the frame
    // ------------------------------------------------------------------

    /** The speaker track ({track: [[tMs, peerId|null]]}) as [{a, b, peer}] in seconds, to `end`. */
    M.intervals = function (speakers, end) {
        const rows = ((speakers && speakers.track) || [])
            .filter((r) => Array.isArray(r) && isFinite(Number(r[0])))
            .map((r) => [Number(r[0]) / 1000, r[1] === null || r[1] === undefined || r[1] === '' ? null : String(r[1])])
            .sort((x, y) => x[0] - y[0]);
        const out = [];
        for (let i = 0; i < rows.length; i++) {
            const a = rows[i][0];
            const b = i + 1 < rows.length ? rows[i + 1][0] : Math.max(end, a);
            if (b > a) out.push({ a, b, peer: rows[i][1] });
        }
        return out;
    };

    /** The layout ({key: [x, y, w, h]} fractions of the frame) in force at t seconds. */
    M.layoutAt = function (layout, t) {
        const rows = (layout || []).filter((r) => Array.isArray(r) && r[1] && typeof r[1] === 'object' && isFinite(Number(r[0])))
            .sort((x, y) => Number(x[0]) - Number(y[0]));
        let hit = null;
        for (const r of rows) {
            if (Number(r[0]) / 1000 <= t + 1e-6) hit = r[1];
            else break;
        }
        return hit;
    };

    /**
     * [from, to] (recording seconds) cut where the speaker changes: [{a, b, peer}].
     * Silence keeps the one before on screen; a piece shorter than minLen
     * joins its neighbour, so the picture never flickers between people.
     */
    M.pieces = function (speakers, from, to, minLen) {
        minLen = minLen || M.REEL.minPiece;
        let parts = [];
        for (const x of M.intervals(speakers, to)) {
            const a = Math.max(x.a, from), b = Math.min(x.b, to);
            if (b - a > 1e-3) parts.push({ a, b, peer: x.peer });
        }
        if (!parts.length) return [{ a: from, b: to, peer: null }];
        parts[0].a = from;
        parts[parts.length - 1].b = to;
        for (let i = 1; i < parts.length; i++) parts[i].a = parts[i - 1].b;
        for (let i = 1; i < parts.length; i++) if (parts[i].peer === null) parts[i].peer = parts[i - 1].peer;
        for (let i = parts.length - 2; i >= 0; i--) if (parts[i].peer === null) parts[i].peer = parts[i + 1].peer;
        const join = () => {
            const out = [];
            for (const p of parts) {
                const last = out[out.length - 1];
                if (last && last.peer === p.peer) last.b = p.b;
                else out.push({ a: p.a, b: p.b, peer: p.peer });
            }
            parts = out;
        };
        join();
        for (let guard = 0; parts.length > 1 && guard < 10000; guard++) {
            let k = -1, len = Infinity;
            parts.forEach((p, i) => {
                if (p.b - p.a < minLen && p.b - p.a < len) {
                    k = i;
                    len = p.b - p.a;
                }
            });
            if (k < 0) break;
            if (k === 0) parts[1].a = parts[0].a;
            else parts[k - 1].b = parts[k].b; // the one who was talking stays on
            parts.splice(k, 1);
            join();
        }
        return parts;
    };

    const SHARED = /^(screen|media):/;
    const validTile = (t) => Array.isArray(t) && t.length >= 4 && t.slice(0, 4).every((n) => isFinite(Number(n))) && Number(t[2]) > 0.01 && Number(t[3]) > 0.01;

    /**
     * zoom/panX/panY for a main clip (fit cover) that fills a W x H frame with
     * the tile [x, y, w, h] (fractions) of a sw x sh source: the crop is the
     * tile's height plus 15%, as wide as the frame's shape needs, centred on
     * the tile. Same maths as Studio.R.drawMain: s = cover scale * zoom,
     * drawn at x = (W - sw*s) * panX.
     */
    M.crop = function (tile, sw, sh, W, H) {
        const x = Number(tile[0]), y = Number(tile[1]), w = Number(tile[2]), h = Number(tile[3]);
        const s0 = Math.max(W / sw, H / sh);
        const ch = Math.min(sh, h * sh * 1.15);
        const cw = ch * W / H;
        const zoom = clamp((W / cw) / s0, 1, M.REEL.maxZoom);
        const s = s0 * zoom;
        const dw = sw * s, dh = sh * s;
        const cx = (x + w / 2) * sw, cy = (y + h / 2) * sh;
        const panX = Math.abs(W - dw) < 0.5 ? 0.5 : clamp((W / 2 - cx * s) / (W - dw), 0, 1);
        const panY = Math.abs(H - dh) < 0.5 ? 0.5 : clamp((H / 2 - cy * s) / (H - dh), 0, 1);
        return { zoom: r4(zoom), panX: r4(panX), panY: r4(panY) };
    };

    /** How a piece is framed: on its speaker's tile, or the whole frame on blurred bars (screen share, no data). */
    M.framing = function (layout, piece, sw, sh, W, H) {
        const blur = { fit: 'blur', zoom: 1, panX: 0.5, panY: 0.5 };
        const lay = M.layoutAt(layout, (piece.a + piece.b) / 2);
        if (!lay || !sw || !sh) return blur;
        const keys = Object.keys(lay).filter((k) => validTile(lay[k]));
        // a shared screen or video on the stage: show all of it
        if (keys.some((k) => SHARED.test(k) && Number(lay[k][2]) * Number(lay[k][3]) >= 0.2)) return blur;
        let tile = piece.peer && validTile(lay[piece.peer]) ? lay[piece.peer] : null;
        if (!tile) {
            const cams = keys.filter((k) => !SHARED.test(k));
            if (cams.length === 1) tile = lay[cams[0]];
        }
        if (!tile) return blur;
        return Object.assign({ fit: 'cover' }, M.crop(tile, sw, sh, W, H));
    };

    // ------------------------------------------------------------------
    // Captions
    // ------------------------------------------------------------------

    /** A segment without word times: its words spread over it by length. */
    function spread(text, s, e) {
        const words = String(text).split(/\s+/).filter(Boolean);
        const weights = words.map((w) => w.length + 2);
        const total = weights.reduce((a, b) => a + b, 0) || 1;
        const out = [];
        let t = s;
        words.forEach((w, i) => {
            const d = (e - s) * weights[i] / total;
            out.push([t, t + d, w]);
            t += d;
        });
        return out;
    }

    /** The transcript's words in [from, to] (recording seconds): [{s, e, w, who}]. */
    M.words = function (transcript, from, to) {
        const out = [];
        for (const seg of transcript || []) {
            const s = Number(seg.s), e = Number(seg.e);
            if (!isFinite(s) || (isFinite(e) && e < from - 1) || s > to + 1) continue;
            const ws = Array.isArray(seg.words) && seg.words.length
                ? seg.words.map((w) => [Number(w[0]), Number(w[1]), String(w[2] === undefined ? '' : w[2])])
                : spread(seg.text || '', s, Math.max(isFinite(e) ? e : s, s + 0.3));
            for (const w of ws) {
                const text = w[2].trim();
                if (!text || !isFinite(w[0])) continue;
                const end = Math.max(w[0] + 0.05, isFinite(w[1]) ? w[1] : w[0]);
                const mid = (w[0] + end) / 2;
                if (mid >= from && mid <= to) out.push({ s: w[0], e: end, w: text, who: seg.speaker || null });
            }
        }
        return out.sort((x, y) => x.s - y.s);
    };

    /** Words in captions of 2-4 (a new one at a pause, a new speaker, the end of a sentence or ~22 letters). */
    M.captionGroups = function (words, opts) {
        opts = Object.assign({ maxWords: 4, maxChars: 22, gap: 0.6 }, opts || {});
        const groups = [];
        let cur = [];
        const flush = () => {
            if (cur.length) groups.push({ s: cur[0].s, e: cur[cur.length - 1].e, text: cur.map((w) => w.w).join(' ') });
            cur = [];
        };
        for (const w of words) {
            if (cur.length) {
                const prev = cur[cur.length - 1];
                const chars = cur.reduce((n, x) => n + x.w.length + 1, 0) + w.w.length;
                if (cur.length >= opts.maxWords || w.s - prev.e > opts.gap || w.who !== prev.who || chars > opts.maxChars
                    || (cur.length >= 2 && /[.!?,;:…]$/.test(prev.w))) flush();
            }
            cur.push(w);
        }
        flush();
        return groups;
    };

    // ------------------------------------------------------------------
    // The reel's timeline (the editor's format: codebase-architect §10.8)
    // ------------------------------------------------------------------

    /**
     * o: {mediaId, cutStart, cutDur (seconds of the cut file, which starts at
     * cutStart of the recording), sw, sh (the file's picture size), speakers,
     * layout, transcript, hook, themeId, mode: 'speaker'|'blur', captions: bool,
     * captionAnim: a Studio.R.TEXT_IN key or 'none'}
     */
    M.buildTimeline = function (o) {
        const W = M.REEL.width, H = M.REEL.height;
        const from = Number(o.cutStart) || 0;
        const dur = Number(o.cutDur);
        const to = from + dur;
        const themeId = o.themeId || null;
        const blur = { fit: 'blur', zoom: 1, panX: 0.5, panY: 0.5 };

        // main: the clip, cut where the speaker changes, each piece on its speaker
        const pieces = o.mode === 'blur' ? [{ a: from, b: to, peer: null }] : M.pieces(o.speakers, from, to);
        const main = [];
        let t = 0;
        pieces.forEach((p, i) => {
            const inn = r3(clamp(p.a - from, 0, dur));
            const out = i === pieces.length - 1 ? r3(dur) : r3(clamp(p.b - from, 0, dur));
            if (out - inn < 0.04) return;
            const f = o.mode === 'blur' ? blur : M.framing(o.layout, p, o.sw, o.sh, W, H);
            main.push({ id: uid(), type: 'video', mediaId: o.mediaId, start: r3(t), in: inn, out, speed: 1, volume: 1, fit: f.fit, zoom: f.zoom, panX: f.panX, panY: f.panY });
            t += out - inn;
        });
        // pieces stay back to back (the editor packs the main track the same way)
        if (main.length) main[0].in = 0;
        for (let i = 1; i < main.length; i++) main[i].in = main[i - 1].out;

        // captions from the words, on their own text track
        const caps = [];
        if (o.captions !== false) {
            const groups = M.captionGroups(M.words(o.transcript, from, to));
            let carry = '';
            for (let i = 0; i < groups.length; i++) {
                const g = groups[i], next = groups[i + 1];
                const s = clamp(g.s - from, 0, dur);
                let e = g.e - from + 0.12;
                if (next && next.s - g.e < 0.35) e = next.s - from;
                e = Math.min(dur, Math.max(e, s + 0.35));
                if (next) e = Math.min(e, Math.max(s, next.s - from));
                const text = (carry ? carry + ' ' : '') + g.text;
                if (e - s < 0.25) {
                    carry = text; // too short to read: goes with the next one
                    continue;
                }
                carry = '';
                const len = e - s;
                const item = {
                    id: uid(), type: 'text', start: r3(s), in: 0, out: r3(len), speed: 1,
                    box: { x: 0.5, y: 0.72, w: 0.86, rot: 0 },
                    enter: { type: 'none', dur: 0.2 }, exit: { type: 'none', dur: 0.2 }, sound: 'none', soundOut: false,
                    text: { variant: 'caption', themeId, size: 1.15, label: '', body: text },
                };
                const anim = o.captionAnim || 'words-pop';
                if (anim !== 'none') {
                    item.tanim = { in: anim, inDur: anim === 'karaoke' ? r2(Math.max(0.3, len * 0.9)) : r2(clamp(len * 0.6, 0.2, 0.5)), loop: 'none', out: 'none', outDur: 0.3, speed: 1, amount: 1 };
                }
                caps.push(item);
            }
        }

        // the hook at the top for the first seconds
        const top = [];
        const hook = String(o.hook || '').trim();
        if (hook) {
            top.push({
                id: uid(), type: 'text', start: 0, in: 0, out: r3(Math.min(3.5, dur)), speed: 1,
                box: { x: 0.5, y: 0.17, w: 0.88, rot: 0 },
                enter: { type: 'fade', dur: 0.3 }, exit: { type: 'fade', dur: 0.35 }, sound: 'whoosh', soundVolume: 0.5, soundOut: false,
                text: { variant: 'title', themeId, size: 0.8, label: '', body: hook },
                tanim: { in: 'words-pop', inDur: 0.8, loop: 'none', out: 'none', outDur: 0.6, speed: 1, amount: 1 },
            });
        }

        return {
            version: 5, width: W, height: H, fps: M.REEL.fps, background: '#000000', themeId, masterVolume: 1,
            tracks: [
                { id: 't_text', type: 'overlay', name: 'Text', items: top },
                { id: 't_caps', type: 'overlay', name: 'Text · captions', items: caps },
                { id: 't_over', type: 'overlay', name: 'Overlay', items: [] },
                { id: 't_main', type: 'main', name: 'Main video', items: main },
                { id: 't_music', type: 'audio', name: 'Music', items: [] },
                { id: 't_voice', type: 'audio', name: 'Voice & sounds', items: [] },
            ],
        };
    };

    // ------------------------------------------------------------------
    // Cutting (Mediabunny, in this browser)
    // ------------------------------------------------------------------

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

    const read = async (obj, method, prop) => (typeof obj[method] === 'function' ? obj[method]() : obj[prop]);

    /** A link to the same file on this page's origin (a canvas and fetch need same origin). */
    M.sameOrigin = function (url) {
        try {
            const u = new URL(url, location.href);
            return u.origin === location.origin ? u.href : u.pathname + u.search;
        } catch (e) {
            return url;
        }
    };

    /**
     * [start, end] of the file at `url` as an H.264/AAC MP4, read by HTTP ranges.
     * Resolves {buffer, width, height, duration}.
     */
    M.cut = async function (url, start, end, onProgress) {
        if (Studio.canExport && !Studio.canExport()) {
            throw new Error('This browser cannot make videos. Use Google Chrome or Microsoft Edge (version 110 or newer).');
        }
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.UrlSource(url, { requestInit: { credentials: 'same-origin' } }), formats: MB.ALL_FORMATS });
        try {
            const vt = await input.getPrimaryVideoTrack();
            if (!vt) throw new Error('The recording has no picture to cut a reel from.');
            const at = await input.getPrimaryAudioTrack();
            if (at) await ensureAac(MB, await read(at, 'getNumberOfChannels', 'numberOfChannels'), await read(at, 'getSampleRate', 'sampleRate'));
            const width = await read(vt, 'getDisplayWidth', 'displayWidth');
            const height = await read(vt, 'getDisplayHeight', 'displayHeight');
            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
            const quality = MB.QUALITY_HIGH || new MB.Quality('high');
            const options = { input, output, trim: { start, end }, video: { codec: 'avc', quality, forceTranscode: true } };
            if (at) options.audio = { codec: 'aac', quality };
            const conversion = await MB.Conversion.init(options);
            if (!conversion.isValid) {
                const why = (conversion.discardedTracks || []).map((d) => d.reason).join(', ');
                throw new Error('This recording could not be cut into an MP4 here' + (why ? ' (' + why + ')' : '') + '.');
            }
            if (onProgress) conversion.onProgress = (p) => onProgress(clamp(Number(p) || 0, 0, 1));
            await conversion.execute();
            return { buffer: output.target.buffer, width, height, duration: end - start };
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    /** A frame of an MP4 (ArrayBuffer) at t seconds, as a canvas. */
    M.frameOf = async function (buffer, t) {
        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.BufferSource(buffer), formats: MB.ALL_FORMATS });
        try {
            const track = await input.getPrimaryVideoTrack();
            if (!track) return null;
            const sink = new MB.CanvasSink(track, { poolSize: 0 });
            const got = await sink.getCanvas(t);
            if (!got || !got.canvas) return null;
            const c = document.createElement('canvas');
            c.width = got.canvas.width;
            c.height = got.canvas.height;
            c.getContext('2d').drawImage(got.canvas, 0, 0);
            return c;
        } catch (e) {
            return null;
        } finally {
            try {
                if (input.dispose) input.dispose();
            } catch (e) { /* gone */ }
        }
    };

    /** The reel's first frame (9:16) for the project card, framed like its first main clip. */
    M.reelThumb = function (frame, item) {
        if (!frame || !item) return null;
        const W = M.REEL.width, H = M.REEL.height;
        const c = document.createElement('canvas');
        c.width = 270;
        c.height = 480;
        const g = c.getContext('2d');
        g.scale(c.width / W, c.height / H);
        g.fillStyle = '#000';
        g.fillRect(0, 0, W, H);
        const sw = frame.width, sh = frame.height;
        if (item.fit === 'blur') {
            const b = Math.max(W / sw, H / sh) * 1.08;
            g.filter = 'blur(' + Math.round(W / 22) + 'px) brightness(0.62)';
            g.drawImage(frame, (W - sw * b) / 2, (H - sh * b) / 2, sw * b, sh * b);
            g.filter = 'none';
        }
        const s = (item.fit === 'cover' ? Math.max(W / sw, H / sh) : Math.min(W / sw, H / sh)) * (item.zoom || 1);
        const dw = sw * s, dh = sh * s;
        g.drawImage(frame, (W - dw) * (item.panX === undefined ? 0.5 : item.panX), (H - dh) * (item.panY === undefined ? 0.5 : item.panY), dw, dh);
        try {
            return c.toDataURL('image/jpeg', 0.75);
        } catch (e) {
            return null;
        }
    };

    /**
     * The whole "Make reel": cut, upload, project, timeline, mark made.
     * opts: {data (the page's data), mode, captions, captionAnim, clipAction (route)}
     * step(label, fraction). Resolves {mediaId, projectId, url, clip}.
     */
    M.makeReel = async function (clip, opts, step) {
        step = step || function () {};
        const d = opts.data;
        if (!d.video) throw new Error('The recording\'s video is not in the library yet.');
        const total = (d.recording.durationMs || d.video.durationMs || 0) / 1000 || Infinity;
        const cutStart = r3(Math.max(0, Number(clip.startSec) - M.REEL.pad));
        const cutEnd = r3(Math.min(total, Number(clip.endSec) + M.REEL.pad));
        if (!(cutEnd - cutStart > 1)) throw new Error('The clip is too short.');

        step('Cutting the clip out of the recording…', 0);
        const cut = await M.cut(M.sameOrigin(d.video.url), cutStart, cutEnd, (p) => step('Cutting the clip… ' + Math.round(p * 100) + '%', 0.02 + 0.66 * p));
        const cutDur = r3(cutEnd - cutStart);
        const frame = await M.frameOf(cut.buffer, Math.min(1, cutDur / 3));
        const thumb = frame && Studio.snapshot ? Studio.snapshot(frame, frame.width, frame.height, 480) : null;
        const blob = new Blob([cut.buffer], { type: 'video/mp4' });
        const title = String(clip.title || clip.hook || 'Clip').replace(/\*/g, '').trim();
        const safe = title.replace(/[\\/:*?"<>|]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 80) || 'Reel';

        step('Saving the clip to the library…', 0.7);
        const media = await Studio.upload(blob, {
            kind: 'video', source: 'meet', name: safe + '.mp4',
            width: cut.width || null, height: cut.height || null, duration: cutDur, thumb: thumb || null,
            meta: { meetRecordingId: d.recording.id, meetClipId: clip.id, from: cutStart, to: cutEnd },
        }, (p) => step('Saving the clip to the library… ' + Math.round(p * 100) + '%', 0.7 + 0.2 * p));

        step('Making the reel project…', 0.92);
        const brandId = d.brand ? d.brand.id : null;
        const created = await Studio.api('POST', d.links.projectCreate, { mediaId: media.id, presetKey: 'reels', name: title.slice(0, 150), brandId });
        const projectId = created.data.id;
        const timeline = M.buildTimeline({
            mediaId: media.id, cutStart, cutDur, sw: cut.width || d.recording.width, sh: cut.height || d.recording.height,
            speakers: d.speakers, layout: d.layout, transcript: d.transcript, hook: clip.hook || '',
            themeId: d.themeId, mode: opts.mode, captions: opts.captions, captionAnim: opts.captionAnim,
        });
        const firstMain = (timeline.tracks.find((t) => t.type === 'main') || { items: [] }).items[0];
        await Studio.api('POST', d.links.editorSave, {
            id: projectId,
            name: title.slice(0, 150),
            presetKey: 'reels',
            width: timeline.width,
            height: timeline.height,
            fps: timeline.fps,
            maxSeconds: (d.reel && d.reel.maxSeconds) || null,
            themeId: d.themeId || null,
            brandId,
            durationMs: Math.round(cutDur * 1000),
            timeline: JSON.stringify(timeline),
            thumb: M.reelThumb(frame, firstMain),
        });

        step('Done', 1);
        const made = await Studio.api('POST', opts.clipAction, { id: clip.id, action: 'made', mediaId: media.id, projectId });
        return { mediaId: media.id, projectId, url: created.data.url, clip: made.data };
    };

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    if (!C || typeof document === 'undefined' || !document.getElementById('meetRec')) return;

    if (C.studio) {
        Studio.routes = Object.assign({}, Studio.routes || {}, C.studio.routes || {});
        Studio.mediabunnyUrl = C.studio.mediabunnyUrl;
        Studio.aacEncoderUrl = C.studio.aacEncoderUrl;
    }
    const esc = Studio.esc;
    const $ = window.jQuery;
    const video = document.getElementById('mrVideo');
    const st = { d: null, editing: new Set(), making: null, preview: null, q: '', poll: null, userScrollAt: 0, nowLine: -1, adding: false };
    const busy = (s) => s === 'queued' || s === 'running';

    function toast(type, msg, title) {
        Studio.toast(type, msg, title);
    }

    async function copy(text, what) {
        text = String(text || '');
        try {
            await navigator.clipboard.writeText(text);
        } catch (e) {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            try {
                document.execCommand('copy');
            } catch (x) { /* nothing more to try */ }
            ta.remove();
        }
        toast('success', (what || 'Text') + ' copied.');
    }

    function confirmAsk(title, text, button, onYes) {
        $('#mrConfirmTitle').text(title);
        $('#mrConfirmText').text(text);
        $('#mrConfirmGo').text(button || 'Delete').off('click').on('click', async function () {
            const $b = $(this);
            $b.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Working…');
            try {
                await onYes();
                bootstrap.Modal.getOrCreateInstance(document.getElementById('mrConfirm')).hide();
            } catch (e) {
                toast('error', e.message, 'Error!');
            } finally {
                $b.prop('disabled', false).text(button || 'Delete');
            }
        });
        bootstrap.Modal.getOrCreateInstance(document.getElementById('mrConfirm')).show();
    }

    const post = (url, body) => Studio.api('POST', url, body);
    const act = (action, extra) => post(C.routes.action, Object.assign({ id: C.id, action }, extra || {}));

    /** "*word*" → bold-highlighted, the rest escaped. */
    const stars = (s) => esc(s).replace(/\*([^*]+)\*/g, '<b>$1</b>');

    // ---------------- loading / refreshing ----------------

    async function load(first) {
        let res;
        try {
            res = await Studio.get(C.routes.data, { id: C.id });
        } catch (e) {
            if (first) $('#mrTranscript').html('<div class="mr-empty"><p class="text-danger mb-0">' + esc(e.message) + '</p></div>');
            schedulePoll(true);
            return;
        }
        const before = st.d;
        first = first || !before; // the first answer that came through sets the page up
        const d = st.d = res.data;
        if (first) setupPlayer();
        syncVideo();
        renderHead();
        renderStatus();
        const tKey = (x) => (x ? x.recording.transcriptStatus + '|' + x.transcript.length + '|' + (x.transcript.length ? x.transcript[x.transcript.length - 1].e : '') : '');
        if (first || tKey(before) !== tKey(d)) renderTranscript();
        const cKey = (x) => (x ? x.recording.aiStatus + '|' + JSON.stringify(x.clips) : '');
        // an open edit form keeps what is being typed: the list catches up after Save or Cancel
        if (first || (cKey(before) !== cKey(d) && !st.editing.size)) renderClips();
        const nKey = (x) => (x ? x.recording.aiStatus + '|' + JSON.stringify(x.notes) : '');
        if (first || nKey(before) !== nKey(d)) renderNotes();
        if (first || !before.video !== !d.video) renderPublic();
        const eKey = (x) => (x ? JSON.stringify([x.editedMedia, x.episodeUsesEdit, x.editedAt, x.edit && x.edit.updatedAt]) : '');
        if (first || eKey(before) !== eKey(d)) renderEdited();
        if (first && location.hash === '#edited') {
            const card = document.getElementById('mrEditedCard');
            if (card) {
                card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                card.classList.add('is-new');
                setTimeout(() => card.classList.remove('is-new'), 2600);
            }
        }
        schedulePoll();
    }

    function schedulePoll(force) {
        clearTimeout(st.poll);
        const r = st.d && st.d.recording;
        if (force || (r && (busy(r.transcriptStatus) || busy(r.aiStatus) || ['recording', 'saving', 'uploading'].includes(r.status)))) {
            st.poll = setTimeout(() => load(false), 5000);
        }
    }

    // ---------------- player ----------------

    /** The video into the player once it is in the library (a recording still uploading gets it later). */
    function syncVideo() {
        const d = st.d;
        if (d.video && !video.getAttribute('src')) {
            video.src = M.sameOrigin(d.video.url);
            if (d.video.thumb) video.poster = d.video.thumb;
        }
    }

    function setupPlayer() {
        video.addEventListener('timeupdate', onTime);
        video.addEventListener('pause', () => {
            if (st.preview) {
                st.preview = null;
                $('.mr-clip').removeClass('is-playing');
            }
        });
        document.getElementById('mrTranscript').addEventListener('wheel', () => (st.userScrollAt = Date.now()), { passive: true });
        document.getElementById('mrTranscript').addEventListener('touchmove', () => (st.userScrollAt = Date.now()), { passive: true });
    }

    function seek(t, play) {
        if (!st.d || !st.d.video) {
            toast('warning', 'The video is not in the library yet.');
            return;
        }
        video.currentTime = Math.max(0, Number(t) || 0);
        if (play) {
            const p = video.play();
            if (p && p.catch) p.catch(() => null);
        }
    }

    function onTime() {
        const t = video.currentTime;
        if (st.preview && t >= st.preview.end) {
            video.pause();
            st.preview = null;
            $('.mr-clip').removeClass('is-playing');
        }
        // the line being said
        const tr = (st.d && st.d.transcript) || [];
        let lo = 0, hi = tr.length - 1, at = -1;
        while (lo <= hi) {
            const mid = (lo + hi) >> 1;
            if (tr[mid].s <= t + 0.05) {
                at = mid;
                lo = mid + 1;
            } else hi = mid - 1;
        }
        if (at !== st.nowLine) {
            st.nowLine = at;
            const box = document.getElementById('mrTranscript').querySelector('.mr-transcript');
            if (!box) return;
            box.querySelectorAll('.mr-line.is-now').forEach((el) => el.classList.remove('is-now'));
            const el = at >= 0 ? box.querySelector('.mr-line[data-i="' + at + '"]') : null;
            if (el) {
                el.classList.add('is-now');
                if (!video.paused && Date.now() - st.userScrollAt > 5000) {
                    const top = el.offsetTop - box.offsetTop;
                    if (top < box.scrollTop || top > box.scrollTop + box.clientHeight - el.offsetHeight) box.scrollTop = top - box.clientHeight / 3;
                }
            }
        }
    }

    // ---------------- head and statuses ----------------

    function renderHead() {
        const d = st.d, r = d.recording;
        if (!$('#mrTitle').find('input').length) $('#mrTitle').text(r.title || 'Untitled recording');
        const bits = [];
        if (r.date) bits.push(esc(r.date));
        if (r.durationMs) bits.push(esc(M.fmt(r.durationMs / 1000)));
        if (d.room) bits.push('<i class="bx bx-video me-1"></i>' + esc(d.room.title));
        if (d.brand) bits.push(esc(d.brand.name));
        $('#mrMeta').html(bits.join(' · '));
        if (d.video) {
            $('#mrSchedule').attr('href', d.links.scheduler).removeClass('disabled');
            $('#mrDownload').attr('href', d.video.downloadUrl).removeClass('disabled');
        } else {
            $('#mrSchedule, #mrDownload').attr('href', '#').addClass('disabled');
        }
        const hasT = d.transcript.length > 0;
        $('#mrTranscribe').html('<i class="bx bx-refresh me-1"></i>' + (hasT ? 'Transcribe again' : 'Transcribe')).prop('disabled', busy(r.transcriptStatus));
        $('#mrCopyTranscript').prop('disabled', !hasT);
        $('#mrFindClips').prop('disabled', busy(r.aiStatus) || !hasT || !d.ai.text)
            .attr('title', !d.ai.text ? 'Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.' : (!hasT ? 'Make the transcript first.' : ''));
        $('#mrNotesBtn').prop('disabled', busy(r.aiStatus) || !hasT || !d.ai.text).html('<i class="bx bx-bot me-1"></i>' + (d.notes ? 'Write again' : 'Write show notes'));
        $('#mrAddClip').prop('disabled', !d.video);

        // framing: speaker focus needs a recorded layout
        if (!d.layout.length) {
            $('#mrFrameSpeaker').prop('disabled', true);
            $('#mrFrameBlur').prop('checked', true);
            $('#mrFrameNote').text('No layout was recorded for this meeting, so reels fit the whole frame.');
        }
        if (Studio.canExport && !Studio.canExport()) {
            $('#mrFrameNote').text('Making reels needs Google Chrome or Microsoft Edge.');
        }
    }

    const SOURCE = { openai: 'OpenAI Whisper', gemini: 'Google Gemini', captions: 'the live captions' };

    function renderStatus() {
        const d = st.d, r = d.recording;
        const out = [];
        if (['recording', 'saving', 'uploading'].includes(r.status)) {
            out.push('<div class="alert alert-info mb-2 py-2"><i class="bx bx-loader-alt bx-spin me-2"></i>This recording is still being saved from the host\'s browser (' + esc(r.status) + ').</div>');
        } else if (r.status === 'failed') {
            out.push('<div class="alert alert-danger mb-2 py-2"><i class="bx bx-error-circle me-2"></i>The recording did not finish saving' + (r.error ? ': ' + esc(r.error) : '.') + '</div>');
        }
        if (busy(r.transcriptStatus)) {
            out.push('<div class="alert alert-info mb-2 py-2"><i class="bx bx-loader-alt bx-spin me-2"></i>' + (r.transcriptStatus === 'queued' ? 'The transcript is queued; it starts within a minute' : 'Making the transcript with ' + esc(SOURCE[d.ai.transcribe] || 'AI')) + '…</div>');
        } else if (r.transcriptStatus === 'failed') {
            out.push('<div class="alert alert-danger mb-2 py-2"><i class="bx bx-error-circle me-2"></i><strong>Transcript failed.</strong> ' + esc(r.transcriptError || '') + '</div>');
        }
        if (busy(r.aiStatus)) {
            out.push('<div class="alert alert-info mb-2 py-2"><i class="bx bx-loader-alt bx-spin me-2"></i>' + (r.aiStatus === 'queued' ? 'The AI will read the transcript within a minute' : 'The AI is reading the transcript for clips and show notes') + '…</div>');
        } else if (r.aiStatus === 'failed' && r.aiError) {
            out.push('<div class="alert alert-warning mb-2 py-2 text-dark"><i class="bx bx-error me-2"></i>' + esc(r.aiError) + '</div>');
        }
        $('#mrStatus').html(out.join(''));
    }

    // ---------------- transcript ----------------

    function highlight(text, q) {
        const safe = esc(text);
        if (!q) return safe;
        const needle = esc(q).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return safe.replace(new RegExp(needle, 'gi'), (m) => '<mark>' + m + '</mark>');
    }

    function renderTranscript() {
        const d = st.d, r = d.recording;
        const $box = $('#mrTranscript');
        if (!d.transcript.length) {
            let html;
            if (busy(r.transcriptStatus)) {
                html = '<i class="bx bx-loader-alt bx-spin text-secondary"></i><p class="text-dark mt-2 mb-1">The transcript is on its way.</p><small class="text-secondary">This page updates by itself.</small>';
            } else if (r.transcriptStatus === 'failed') {
                html = '<i class="bx bx-error-circle text-danger"></i><p class="text-dark mt-2 mb-1">The transcript could not be made.</p><small class="text-secondary">' + esc(r.transcriptError || '') + '</small>';
            } else {
                html = '<i class="bx bx-text text-secondary"></i><p class="text-dark mt-2 mb-1">No transcript yet.</p><small class="text-secondary">Press Transcribe' + (d.ai.transcribe ? ' (it uses ' + esc(SOURCE[d.ai.transcribe] || d.ai.transcribe) + ')' : '') + '.</small>';
            }
            $box.html('<div class="mr-empty">' + html + '</div>');
            return;
        }
        const q = st.q.toLowerCase();
        let shown = 0;
        const lines = d.transcript.map((seg, i) => {
            if (q && !String(seg.text || '').toLowerCase().includes(q) && !String(seg.speaker || '').toLowerCase().includes(q)) return '';
            shown++;
            return '<div class="mr-line" data-i="' + i + '" data-t="' + Number(seg.s) + '"><span class="t">' + esc(M.fmt(seg.s)) + '</span><div class="text-dark">'
                + (seg.speaker ? '<span class="who">' + highlight(seg.speaker, q) + '</span>' : '') + highlight(seg.text || '', q) + '</div></div>';
        }).join('');
        const src = r.transcriptSource ? '<div class="small text-secondary mt-2">Made with ' + esc(SOURCE[r.transcriptSource] || r.transcriptSource) + ' · ' + d.transcript.length + ' lines</div>' : '';
        $box.html(shown ? '<div class="mr-transcript">' + lines + '</div>' + src : '<div class="mr-empty"><p class="text-dark mb-0">Nothing matches “' + esc(st.q) + '”.</p></div>');
        st.nowLine = -1;
        onTime();
    }

    function transcriptText() {
        return (st.d.transcript || []).map((s) => '[' + M.fmt(s.s) + '] ' + (s.speaker ? s.speaker + ': ' : '') + s.text).join('\n');
    }

    // ---------------- clips ----------------

    function scoreClass(n) {
        if (n === null || n === undefined) return 'bg-light text-dark';
        return n >= 8 ? 'bg-success' : n >= 6 ? 'bg-primary' : n >= 4 ? 'bg-warning text-dark' : 'bg-secondary';
    }

    function clipHtml(c) {
        const len = Math.round(c.endSec - c.startSec);
        const tags = [];
        tags.push(c.source === 'ai' ? '<span class="badge bg-info text-white">AI idea</span>' : '<span class="badge bg-light text-dark">Yours</span>');
        if (c.status === 'made') tags.push('<span class="badge bg-success"><i class="bx bx-check me-1"></i>Reel made</span>');
        const postText = [c.caption, c.hashtags].filter(Boolean).join('\n\n');
        const canMake = !!(st.d.video && (!Studio.canExport || Studio.canExport()));
        const making = st.making === c.id;
        return '<div class="mr-clip" data-id="' + c.id + '">'
            + '<div class="d-flex gap-3">'
            + '<div class="mr-score badge ' + scoreClass(c.score) + '" title="How well it should hold a viewer (AI, 1-10)">' + (c.score === null || c.score === undefined ? '<i class="bx bx-cut"></i>' : esc(c.score)) + '</div>'
            + '<div class="flex-grow-1 min-w-0">'
            + '<div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong class="text-dark">' + esc(c.title || 'Untitled clip') + '</strong>' + tags.join('') + '</div>'
            + (c.hook ? '<div class="mr-hook text-dark mb-1">“' + stars(c.hook) + '”</div>' : '')
            + '<div class="small text-secondary"><i class="bx bx-time-five me-1"></i>' + esc(M.fmt(c.startSec, true)) + ' – ' + esc(M.fmt(c.endSec, true)) + ' · ' + len + ' s</div>'
            + (c.reason ? '<div class="small text-secondary mt-1"><i class="bx bx-bulb me-1"></i>' + esc(c.reason) + '</div>' : '')
            + (postText ? '<details class="mt-2"><summary class="small text-primary">Post caption & hashtags</summary><div class="mr-post text-dark mt-1">' + esc(postText) + '</div>'
                + '<button type="button" class="btn btn-link btn-sm p-0 mt-1" data-act="copy"><i class="bx bx-copy me-1"></i>Copy caption</button></details>' : '')
            + '<div class="d-flex flex-wrap gap-2 mt-2">'
            + '<button type="button" class="btn btn-outline-secondary btn-sm" data-act="preview"><i class="bx bx-play me-1"></i>Preview</button>'
            + '<button type="button" class="btn btn-primary btn-sm" data-act="reel"' + (canMake && !st.making ? '' : ' disabled') + ' title="' + (canMake ? 'Cut it, crop it to 9:16 with captions, and open it in the Studio editor' : 'Needs the video and Chrome or Edge') + '">'
            + (making ? '<i class="bx bx-loader-alt bx-spin me-1"></i>Making…' : '<i class="bx bx-movie-play me-1"></i>' + (c.status === 'made' ? 'Make again' : 'Make reel')) + '</button>'
            + (c.editorUrl ? '<a class="btn btn-success btn-sm" href="' + esc(c.editorUrl) + '" target="_blank" rel="noopener"><i class="bx bx-edit me-1"></i>Open reel</a>' : '')
            + '<button type="button" class="btn btn-outline-secondary btn-sm" data-act="edit"><i class="bx bx-pencil me-1"></i>Edit</button>'
            + '<button type="button" class="btn btn-outline-danger btn-sm" data-act="delete" title="Remove this clip idea"><i class="bx bx-trash"></i></button>'
            + '</div>'
            + '<div class="mr-progress mt-2' + (making ? '' : ' d-none') + '"><div class="progress"><div class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%"></div></div><div class="small text-secondary mt-1 lbl">Starting…</div></div>'
            + editForm(c)
            + '</div></div></div>';
    }

    function editForm(c) {
        const open = st.editing.has(c.id);
        return '<form class="mr-edit mt-3' + (open ? '' : ' d-none') + '" novalidate>'
            + '<div class="row g-2">'
            + '<div class="col-sm-6"><label class="form-label small mb-1">Start</label><div class="input-group input-group-sm"><input class="form-control" name="startSec" value="' + esc(M.fmt(c.startSec, true)) + '"><button type="button" class="btn btn-outline-secondary" data-act="from-player" data-field="startSec" title="Where the player is now"><i class="bx bx-target-lock"></i></button></div></div>'
            + '<div class="col-sm-6"><label class="form-label small mb-1">End</label><div class="input-group input-group-sm"><input class="form-control" name="endSec" value="' + esc(M.fmt(c.endSec, true)) + '"><button type="button" class="btn btn-outline-secondary" data-act="from-player" data-field="endSec" title="Where the player is now"><i class="bx bx-target-lock"></i></button></div></div>'
            + '<div class="col-12"><label class="form-label small mb-1">Title</label><input class="form-control form-control-sm" name="title" maxlength="150" value="' + esc(c.title || '') + '"></div>'
            + '<div class="col-12"><label class="form-label small mb-1">Hook (on screen for the first seconds; *stars* highlight a word)</label><input class="form-control form-control-sm" name="hook" maxlength="200" value="' + esc(c.hook || '') + '"></div>'
            + '<div class="col-12"><label class="form-label small mb-1">Post caption</label><textarea class="form-control form-control-sm" name="caption" rows="3" maxlength="5000">' + esc(c.caption || '') + '</textarea></div>'
            + '<div class="col-12"><label class="form-label small mb-1">Hashtags</label><input class="form-control form-control-sm" name="hashtags" maxlength="255" value="' + esc(c.hashtags || '') + '"></div>'
            + '</div>'
            + '<div class="d-flex gap-2 mt-2"><button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button><button type="button" class="btn btn-secondary btn-sm" data-act="cancel">Cancel</button>'
            + (c.source === 'ai' ? '<small class="text-secondary align-self-center">An edited idea stays when the AI looks again.</small>' : '') + '</div>'
            + '</form>';
    }

    function sortedClips() {
        return (st.d.clips || []).slice().sort((a, b) => {
            const sa = a.score === null || a.score === undefined ? -1 : a.score;
            const sb = b.score === null || b.score === undefined ? -1 : b.score;
            return sb - sa || a.startSec - b.startSec;
        });
    }

    function renderClips() {
        const d = st.d, r = d.recording;
        if (st.making) return; // the row being made keeps its progress; the list catches up after
        const head = busy(r.aiStatus)
            ? '<div class="alert alert-info py-2 mb-3"><i class="bx bx-loader-alt bx-spin me-2"></i>The AI is looking for moments that work as reels…</div>' : '';
        const clips = sortedClips();
        if (!clips.length) {
            const why = !d.transcript.length ? 'Make the transcript first, then let the AI find moments (20 to 75 seconds) that work as reels.'
                : !d.ai.text ? 'Add an AI key in Studio > Settings to find clips with AI, or play the recording and press Add clip from here.'
                    : 'Press Find clips with AI, or play the recording and press Add clip from here.';
            $('#mrClips').html(head + '<div class="mr-empty"><i class="bx bx-movie-play text-secondary"></i><p class="text-dark mt-2 mb-1">No clips yet.</p><small class="text-secondary">' + esc(why) + '</small></div>');
            return;
        }
        $('#mrClips').html(head + clips.map(clipHtml).join(''));
    }

    function clipById(id) {
        return (st.d.clips || []).find((c) => c.id === Number(id));
    }

    function replaceClip(row) {
        const list = st.d.clips || (st.d.clips = []);
        const i = list.findIndex((c) => c.id === row.id);
        if (i >= 0) list[i] = row;
        else list.push(row);
    }

    async function makeReel(clip, $row) {
        const opts = {
            data: st.d,
            mode: $('input[name="mrFrame"]:checked').val() === 'speaker' ? 'speaker' : 'blur',
            captions: $('#mrCaptions').is(':checked'),
            captionAnim: $('#mrCapAnim').val() || 'words-pop',
            clipAction: C.routes.clipAction,
        };
        // a tab opened now (a click allows it) is pointed at the editor when the reel is ready
        let win = null;
        try {
            win = window.open('', '_blank');
            if (win) {
                win.document.title = 'Making the reel…';
                win.document.body.innerHTML = '<div style="font: 16px/1.5 system-ui, sans-serif; padding: 40px; color: #141629"><h2 style="margin: 0 0 8px">Making the reel…</h2><p id="p" style="color: #4a4f66">Starting…</p><p style="color: #4a4f66">Keep the recording page open; this tab opens the Studio editor when the reel is ready.</p></div>';
            }
        } catch (e) {
            win = null;
        }
        st.making = clip.id;
        $('[data-act="reel"]').prop('disabled', true);
        $row.find('[data-act="reel"]').html('<i class="bx bx-loader-alt bx-spin me-1"></i>Making…');
        const $p = $row.find('.mr-progress').removeClass('d-none');
        const step = (label, f) => {
            $p.find('.progress-bar').css('width', Math.round(f * 100) + '%');
            $p.find('.lbl').text(label);
            try {
                if (win && !win.closed) win.document.getElementById('p').textContent = label;
            } catch (e) { /* the tab went elsewhere */ }
        };
        try {
            const res = await M.makeReel(clip, opts, step);
            if (res.clip) replaceClip(res.clip);
            toast('success', 'The reel is in the Studio editor.', 'Reel made');
            if (win && !win.closed) win.location.href = res.url;
            else if (!window.open(res.url, '_blank')) toast('info', 'Press Open reel to edit it.');
        } catch (e) {
            if (win && !win.closed) win.close();
            toast('error', e.message || 'The reel could not be made.', 'Error!');
        } finally {
            st.making = null;
            renderClips();
        }
    }

    async function saveClip(id, form) {
        const f = new FormData(form);
        const start = M.parseTime(f.get('startSec'));
        const end = M.parseTime(f.get('endSec'));
        if (start === null || end === null) {
            toast('warning', 'Write the times like 12:03.5 (minutes:seconds).');
            return;
        }
        const res = await post(C.routes.clipSave, {
            recordingId: C.id, id: id || null, startSec: start, endSec: end,
            title: f.get('title'), hook: f.get('hook'), caption: f.get('caption'), hashtags: f.get('hashtags'),
        });
        replaceClip(res.data);
        st.editing.delete(Number(id));
        toast('success', res.message || 'Saved');
        renderClips();
    }

    // ---------------- show notes ----------------

    function renderNotes() {
        const d = st.d, n = d.notes;
        if (!n) {
            const msg = busy(d.recording.aiStatus) ? '<i class="bx bx-loader-alt bx-spin text-secondary"></i><p class="text-dark mt-2 mb-1">The AI is writing them.</p>'
                : '<i class="bx bx-notepad text-secondary"></i><p class="text-dark mt-2 mb-1">No show notes yet.</p><small class="text-secondary">'
                    + (d.transcript.length ? (d.ai.text ? 'Press Write show notes for a title, a YouTube description with chapters, takeaways, quotes and tags.' : 'Add an AI key in Studio > Settings to write them.') : 'They are written from the transcript.') + '</small>';
            $('#mrNotes').html('<div class="mr-empty">' + msg + '</div>');
            return;
        }
        const copyBtn = (what, label) => '<button type="button" class="btn btn-link btn-sm mr-copy" data-copy="' + what + '"><i class="bx bx-copy me-1"></i>' + (label || 'Copy') + '</button>';
        const head = (title, extra) => '<div class="d-flex align-items-center justify-content-between mt-3 mb-1"><span class="small fw-semibold text-secondary text-uppercase">' + title + '</span><span>' + (extra || '') + '</span></div>';
        let html = '';
        html += head('Title', copyBtn('title') + '<button type="button" class="btn btn-link btn-sm mr-copy" id="mrUseTitle"><i class="bx bx-rename me-1"></i>Use it</button>')
            + '<div class="text-dark fw-semibold">' + esc(n.title || '') + '</div>';
        if (n.summary) html += head('Summary', copyBtn('summary')) + '<div class="text-dark">' + esc(n.summary) + '</div>';
        if (n.description) html += head('YouTube description', copyBtn('description')) + '<pre class="mr-pre text-dark">' + esc(n.description) + '</pre>';
        if (n.chapters && n.chapters.length) {
            html += head('Chapters', copyBtn('chapters')) + '<div>' + n.chapters.map((c) => '<button type="button" class="mr-chapter" data-t="' + Number(c.t) + '"><span class="t">' + esc(M.fmt(c.t)) + '</span><span class="text-dark">' + esc(c.title) + '</span></button>').join('') + '</div>';
        }
        if (n.takeaways && n.takeaways.length) html += head('Takeaways', copyBtn('takeaways')) + '<ul class="mb-0 ps-3">' + n.takeaways.map((t) => '<li class="text-dark">' + esc(t) + '</li>').join('') + '</ul>';
        if (n.quotes && n.quotes.length) {
            html += head('Quotes') + n.quotes.map((q) => '<div class="mb-2"><div class="text-dark">“' + esc(q.text) + '”</div><div class="small text-secondary">'
                + esc(q.speaker || '') + (q.t !== null && q.t !== undefined ? ' · <a href="#" class="mr-seek" data-t="' + Number(q.t) + '">' + esc(M.fmt(q.t)) + '</a>' : '') + '</div></div>').join('');
        }
        if (n.tags && n.tags.length) html += head('Tags', copyBtn('tags')) + '<div class="mr-tags d-flex flex-wrap gap-1">' + n.tags.map((t) => '<span class="badge bg-light text-dark">' + esc(t) + '</span>').join('') + '</div>';
        html += '<div class="mt-3">' + copyBtn('all', 'Copy everything') + '</div>';
        $('#mrNotes').html(html);
    }

    function notesText(what) {
        const n = st.d.notes || {};
        const chapters = (n.chapters || []).map((c) => M.stamp(c.t) + ' ' + c.title).join('\n');
        switch (what) {
            case 'title': return n.title || '';
            case 'summary': return n.summary || '';
            case 'description': return n.description || '';
            case 'chapters': return chapters;
            case 'takeaways': return (n.takeaways || []).map((t) => '• ' + t).join('\n');
            case 'tags': return (n.tags || []).join(', ');
            default:
                return [n.title, n.summary, n.description, (n.takeaways || []).length ? 'Takeaways\n' + (n.takeaways || []).map((t) => '• ' + t).join('\n') : '', (n.tags || []).join(', ')].filter(Boolean).join('\n\n');
        }
    }

    // ---------------- public page ----------------

    function renderPublic() {
        const r = st.d.recording;
        $('#mrPublic').prop('checked', !!r.isPublic).prop('disabled', !st.d.video);
        if (!r.isPublic || !r.publicUrl) {
            $('#mrPublicInfo').html('<small class="text-secondary">' + (st.d.video
                ? 'Turn it on for a page with the video, the show notes, chapters and the transcript, and a code to embed the player on a website.'
                : 'The page can be turned on once the video is in the library.') + '</small>');
            return;
        }
        $('#mrPublicInfo').html(
            '<label class="form-label small mb-1 text-dark">Link</label>'
            + '<div class="input-group input-group-sm mb-2"><input class="form-control" readonly value="' + esc(r.publicUrl) + '" aria-label="Public link">'
            + '<button type="button" class="btn btn-outline-secondary" data-copy-text="' + esc(r.publicUrl) + '" data-what="Link"><i class="bx bx-copy"></i></button>'
            + '<a class="btn btn-outline-primary" href="' + esc(r.publicUrl) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i></a></div>'
            + '<label class="form-label small mb-1 text-dark">Embed code</label>'
            + '<textarea class="form-control form-control-sm mr-embed mb-1" rows="3" readonly aria-label="Embed code">' + esc(r.embed || '') + '</textarea>'
            + '<button type="button" class="btn btn-link btn-sm p-0" data-copy-text="' + esc(r.embed || '') + '" data-what="Embed code"><i class="bx bx-copy me-1"></i>Copy embed code</button>');
    }

    // ---------------- the edited copy ----------------

    function editCounts(edit) {
        if (!edit) return '';
        const n = (list) => (list || []).length;
        const bits = [];
        const pieces = edit.pieces || [];
        if (n(edit.cuts)) bits.push(n(edit.cuts) + ' part' + (n(edit.cuts) === 1 ? '' : 's') + ' removed');
        if (pieces.some((p, i) => i > 0 && p.s < pieces[i - 1].s)) bits.push('pieces moved');
        if (n(edit.mutes)) bits.push(n(edit.mutes) + ' muted');
        if (n(edit.blurs)) bits.push(n(edit.blurs) + ' blur' + (n(edit.blurs) === 1 ? '' : 's'));
        return bits.join(', ');
    }

    function renderEdited() {
        const d = st.d, m = d.editedMedia, links = d.links || {};
        const editUrl = links.edit || $('#mrEditCopy').attr('href');
        $('#mrEditAgain').attr('href', editUrl).html('<i class="bx bx-edit me-1"></i>' + (m || editCounts(d.edit) ? 'Edit again' : 'Edit a copy'));
        if (!m) {
            const counts = editCounts(d.edit);
            $('#mrEdited').html(counts
                ? '<div class="text-dark mb-1"><i class="bx bx-edit-alt me-1"></i>An edit is in progress (' + esc(counts) + ').</div><small class="text-secondary">Open it and press Make the copy to get a video you can download, schedule or show on the episode page.</small>'
                : '<small class="text-secondary">Split it into pieces, cut or move them, mute or blur parts before you publish or download. The original stays as it is.</small>');
            return;
        }
        const bits = [];
        if (d.editedAt) bits.push('Made ' + esc(d.editedAt));
        if (m.durationMs) bits.push(esc(M.fmt(m.durationMs / 1000)) + (d.recording.durationMs ? ' (was ' + esc(M.fmt(d.recording.durationMs / 1000)) + ')' : ''));
        if (m.sizeBytes) bits.push(esc(Studio.bytes(m.sizeBytes)));
        const counts = editCounts(d.edit);
        $('#mrEdited').html(
            '<div class="mr-player mb-2"><video id="mrEditedVideo" controls playsinline preload="none"' + (m.thumb ? ' poster="' + esc(m.thumb) + '"' : '') + ' src="' + esc(M.sameOrigin(m.url)) + '"></video></div>'
            + '<div class="small text-secondary mb-2">' + bits.join(' · ') + (counts ? '<br>' + esc(counts) : '') + '</div>'
            + '<div class="d-flex flex-wrap gap-2 mb-3">'
            + '<a class="btn btn-outline-secondary btn-sm" href="' + esc(m.downloadUrl) + '"><i class="bx bx-download me-1"></i>Download</a>'
            + (links.editedScheduler ? '<a class="btn btn-primary btn-sm" href="' + esc(links.editedScheduler) + '" target="_blank" rel="noopener"><i class="bx bx-calendar-plus me-1"></i>Schedule this</a>' : '')
            + '<button type="button" class="btn btn-outline-danger btn-sm" id="mrDropEdit"><i class="bx bx-unlink me-1"></i>Remove the copy</button>'
            + '</div>'
            + '<div class="form-check form-switch mb-0">'
            + '<input class="form-check-input" type="checkbox" id="mrUseEdit"' + (d.episodeUsesEdit ? ' checked' : '') + '>'
            + '<label class="form-check-label text-dark" for="mrUseEdit">Use this copy on the episode page</label>'
            + '</div>'
            + '<small class="text-secondary">' + (d.episodeUsesEdit ? 'The episode page plays the copy; its chapters and transcript follow the edit.' : 'The episode page plays the original.') + ' Reels are cut from the original.</small>');
    }

    $('#mrEdited').on('change', '#mrUseEdit', async function () {
        const on = this.checked;
        const $s = $(this).prop('disabled', true);
        try {
            const res = await act('useEdit', { on: on ? 1 : 0 });
            st.d.episodeUsesEdit = !!res.data.episodeUsesEdit;
            renderEdited();
            toast('success', res.message);
        } catch (e) {
            this.checked = !on;
            $s.prop('disabled', false);
            toast('error', e.message, 'Error!');
        }
    });
    $('#mrEdited').on('click', '#mrDropEdit', function () {
        confirmAsk('Remove the copy', 'Take the edited copy off this recording? The file stays in the Studio library, the original is not touched, and the edit stays so you can make it again.', 'Remove', async () => {
            const res = await act('dropEdit');
            Object.assign(st.d, { editedMedia: res.data.editedMedia, editedAt: res.data.editedAt, episodeUsesEdit: res.data.episodeUsesEdit, edit: res.data.edit });
            renderEdited();
            toast('success', res.message);
        });
    });

    // ---------------- events ----------------

    $('#mrTranscript').on('click', '.mr-line', function () {
        seek($(this).data('t'), true);
    });
    $('#mrSearch').on('input', function () {
        st.q = String(this.value || '').trim();
        renderTranscript();
    });
    $('#mrCopyTranscript').on('click', () => copy(transcriptText(), 'Transcript'));

    $('#mrTranscribe').on('click', async function () {
        const $b = $(this).prop('disabled', true);
        try {
            const res = await act('transcribe');
            toast('success', res.message);
            await load(false);
        } catch (e) {
            toast('error', e.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#mrFindClips').on('click', async function () {
        const $b = $(this).prop('disabled', true);
        try {
            const res = await act('findClips');
            toast('success', res.message);
            await load(false);
        } catch (e) {
            toast('error', e.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#mrNotesBtn').on('click', async function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Writing…');
        try {
            const res = await act('notes');
            st.d.notes = res.data.notes;
            renderNotes();
            toast('success', res.message);
        } catch (e) {
            toast('error', e.message, 'Error!');
        } finally {
            renderHead();
        }
    });

    $('#mrAddClip').on('click', async function () {
        if (st.adding) return;
        const total = (st.d.recording.durationMs || (st.d.video && st.d.video.durationMs) || 0) / 1000;
        const start = Math.max(0, Math.round(video.currentTime * 10) / 10);
        const end = Math.min(total || start + 30, start + 30);
        if (end - start < 1) {
            toast('warning', 'Move the player to where the clip should start.');
            return;
        }
        st.adding = true;
        try {
            const res = await post(C.routes.clipSave, { recordingId: C.id, startSec: start, endSec: end, title: 'Clip at ' + M.fmt(start) });
            replaceClip(res.data);
            st.editing.add(res.data.id);
            renderClips();
            const el = document.querySelector('.mr-clip[data-id="' + res.data.id + '"]');
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            toast('success', 'Clip added. Set its end and words, then Make reel.');
        } catch (e) {
            toast('error', e.message, 'Error!');
        } finally {
            st.adding = false;
        }
    });

    $('#mrClips').on('click', '[data-act]', function (e) {
        const actName = $(this).data('act');
        const $row = $(this).closest('.mr-clip');
        const clip = clipById($row.data('id'));
        if (!clip) return;
        if (actName === 'preview') {
            st.preview = { id: clip.id, end: clip.endSec };
            $('.mr-clip').removeClass('is-playing');
            $row.addClass('is-playing');
            seek(clip.startSec, true);
            video.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else if (actName === 'reel') {
            if (!st.making) makeReel(clip, $row);
        } else if (actName === 'edit') {
            st.editing.add(clip.id);
            $row.find('.mr-edit').removeClass('d-none');
        } else if (actName === 'cancel') {
            st.editing.delete(clip.id);
            $row.find('.mr-edit').replaceWith(editForm(clip));
        } else if (actName === 'from-player') {
            e.preventDefault();
            $row.find('input[name="' + $(this).data('field') + '"]').val(M.fmt(video.currentTime, true));
        } else if (actName === 'copy') {
            copy([clip.caption, clip.hashtags].filter(Boolean).join('\n\n'), 'Caption');
        } else if (actName === 'delete') {
            confirmAsk('Remove clip', 'Remove "' + (clip.title || 'this clip') + '"? A reel already made stays in the Studio.', 'Remove', async () => {
                await post(C.routes.clipAction, { id: clip.id, action: 'delete' });
                st.d.clips = st.d.clips.filter((c) => c.id !== clip.id);
                st.editing.delete(clip.id);
                $row.fadeOut(300, function () {
                    renderClips();
                });
                toast('success', 'Clip removed.');
            });
        }
    });

    $('#mrClips').on('submit', '.mr-edit', async function (e) {
        e.preventDefault();
        const id = Number($(this).closest('.mr-clip').data('id'));
        const $b = $(this).find('[type="submit"]').prop('disabled', true);
        try {
            await saveClip(id, this);
        } catch (x) {
            toast('error', x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#mrNotes').on('click', '[data-copy]', function () {
        const what = $(this).data('copy');
        copy(notesText(what), what === 'all' ? 'Show notes' : what.charAt(0).toUpperCase() + what.slice(1));
    });
    $('#mrNotes').on('click', '.mr-chapter, .mr-seek', function (e) {
        e.preventDefault();
        seek($(this).data('t'), true);
        video.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
    $('#mrNotes').on('click', '#mrUseTitle', async function () {
        const title = String((st.d.notes || {}).title || '').trim();
        if (!title) return;
        try {
            await act('rename', { title });
            st.d.recording.title = title;
            renderHead();
            toast('success', 'Renamed.');
        } catch (e) {
            toast('error', e.message, 'Error!');
        }
    });

    $('#mrPublicInfo').on('click', '[data-copy-text]', function () {
        copy($(this).attr('data-copy-text'), $(this).data('what'));
    });
    $('#mrPublic').on('change', async function () {
        const on = this.checked;
        const $s = $(this).prop('disabled', true);
        try {
            const res = await act(on ? 'public' : 'private');
            Object.assign(st.d.recording, res.data);
            renderPublic();
            toast('success', res.message);
        } catch (e) {
            this.checked = !on;
            toast('error', e.message, 'Error!');
        } finally {
            $s.prop('disabled', !st.d.video);
        }
    });

    $('#mrTitle').on('click', function () {
        if ($(this).find('input').length) return;
        const current = st.d.recording.title || '';
        const $form = $('<form class="d-flex gap-2"><input class="form-control form-control-sm" maxlength="150" aria-label="Title"><button class="btn btn-primary btn-sm" type="submit">Save</button><button class="btn btn-secondary btn-sm" type="button">Cancel</button></form>');
        $form.find('input').val(current);
        $(this).empty().append($form);
        $form.find('input').trigger('focus').trigger('select');
        $form.find('button[type="button"]').on('click', (e) => {
            e.stopPropagation();
            $('#mrTitle').text(current);
        });
        $form.on('click', (e) => e.stopPropagation());
        $form.on('submit', async (e) => {
            e.preventDefault();
            const title = String($form.find('input').val() || '').trim();
            try {
                await act('rename', { title });
                st.d.recording.title = title;
                $('#mrTitle').text(title);
                toast('success', 'Renamed.');
            } catch (x) {
                toast('error', x.message, 'Error!');
            }
        });
    });

    $('#mrDelete').on('click', function () {
        confirmAsk('Remove recording', 'Remove "' + (st.d.recording.title || 'this recording') + '" with its transcript, clips and public page? Its video stays in the Studio library.', 'Remove', async () => {
            const res = await act('delete');
            window.location.href = (res.data && res.data.redirect) || C.routes.list;
        });
    });

    window.addEventListener('beforeunload', (e) => {
        if (st.making) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    load(true);
})();
