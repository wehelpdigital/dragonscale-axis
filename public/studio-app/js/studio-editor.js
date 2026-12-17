/*
 * DS AXIS Studio editor: the core (Studio.E).
 *
 * State and undo, the media cache, preview playback (one <video>/<audio> per
 * clip, sound through WebAudio so volume, fades and mutes are heard as they
 * will be exported), the timeline (move, trim, split, reorder, snap, drop),
 * the on-canvas handles (move, resize, rotate) and saving.
 * The panels and the inspector are in studio-editor-ui.js.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const clamp = Studio.clamp;
    const C = window.STUDIO_EDITOR;
    const E = Studio.E = { C };

    Studio.routes = C.routes;
    Studio.mediabunnyUrl = C.mediabunnyUrl;
    Studio.aacEncoderUrl = C.aacEncoderUrl;

    const MIN_LEN = 0.2;
    const HEAD_W = 168;

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------

    const st = E.st = {
        p: null,
        sel: null,
        time: 0,
        playing: false,
        zoom: 70, // px per second
        snap: true,
        undo: [],
        redo: [],
        dirty: false,
        saving: false,
        savedAt: null,
    };

    E.media = new Map((C.media || []).map((m) => [Number(m.id), m]));
    E.themes = new Map((C.themes || []).map((t) => [Number(t.id), t]));

    function defaultTracks() {
        return [
            { id: 't_text', type: 'overlay', name: 'Text', items: [] },
            { id: 't_over', type: 'overlay', name: 'Overlay', items: [] },
            { id: 't_main', type: 'main', name: 'Main video', items: [] },
            { id: 't_music', type: 'audio', name: 'Music', items: [] },
            { id: 't_voice', type: 'audio', name: 'Voice & sounds', items: [] },
        ];
    }

    function normalise(raw) {
        const pr = C.project;
        const p = Object.assign({ version: 1, background: '#000000', masterVolume: 1 }, raw || {});
        p.width = Number(pr.width) || p.width || 1080;
        p.height = Number(pr.height) || p.height || 1920;
        p.fps = Number(pr.fps) || p.fps || 30;
        p.themeId = p.themeId || pr.themeId || (C.themes[0] && C.themes[0].id);
        if (!Array.isArray(p.tracks) || !p.tracks.length) p.tracks = defaultTracks();
        if (!p.tracks.some((t) => t.type === 'main')) p.tracks.splice(Math.max(0, p.tracks.length - 2), 0, defaultTracks()[2]);
        for (const t of p.tracks) {
            t.id = t.id || Studio.uid('t');
            t.items = Array.isArray(t.items) ? t.items : [];
            for (const it of t.items) {
                it.id = it.id || Studio.uid();
                it.start = Number(it.start) || 0;
                it.in = Number(it.in) || 0;
                it.out = Number(it.out) || (it.in + 3);
                it.speed = Number(it.speed) || 1;
                if (p.version < 5) upgradeTrivia(it, Number(p.version) || 1);
            }
        }
        p.version = Math.max(5, Number(p.version) || 1);
        return p;
    }

    /**
     * A trivia card still on an old default moves to today's: from before
     * version 2 pop in / fade out / pop sound; from version 2 the short
     * 0.35 s sink (now its parts leave one by one, then the card, over
     * 0.7 s); before version 4 the "soft swell" sound (now a bubble pop);
     * before version 5 the sound played only as it appeared (now again as
     * it goes). A motion or sound someone picked on purpose is left alone.
     */
    function upgradeTrivia(it, from) {
        if (!R.isTrivia(it)) return;
        const en = it.enter || {}, ex = it.exit || {};
        if (from < 2) {
            if (en.type === 'pop' && Number(en.dur) === 0.5) it.enter = { type: 'rise', dur: 0.9 };
            if (ex.type === 'fade' && Number(ex.dur) === 0.35) it.exit = { type: 'rise', dur: 0.7 };
            if (it.sound === 'pop') it.sound = 'bubble';
        }
        if (ex.type === 'rise' && Number(ex.dur) === 0.35) it.exit = { type: 'rise', dur: 0.7 };
        if (it.sound === 'swell') it.sound = 'bubble';
        if (it.soundOut === undefined) it.soundOut = true;
    }

    E.loadProject = function () {
        st.p = normalise(C.project.timeline);
        packMain();
    };

    // ------------------------------------------------------------------
    // Model helpers
    // ------------------------------------------------------------------

    E.mainTrack = () => st.p.tracks.find((t) => t.type === 'main');
    E.find = function (id) {
        for (const track of st.p.tracks) {
            const item = track.items.find((i) => i.id === id);
            if (item) return { item, track };
        }
        return null;
    };
    E.selected = () => (st.sel ? E.find(st.sel) : null);
    E.duration = () => R.duration(st.p);
    E.preset = () => (C.presets[C.project.presetKey] || null);
    E.maxSeconds = () => Number(C.project.maxSeconds) || (E.preset() && E.preset().maxSeconds) || 0;

    function packMain() {
        const main = E.mainTrack();
        if (!main) return;
        let t = 0;
        for (const item of main.items) {
            item.start = t;
            t = R.end(item);
        }
    }
    E.packMain = packMain;

    function mediaLen(item) {
        const m = E.media.get(Number(item.mediaId));
        return m && m.duration ? Number(m.duration) : null;
    }
    E.mediaLen = mediaLen;

    E.accepts = function (track, item) {
        if (track.type === 'audio') return item.type === 'audio' || item.type === 'sfx';
        if (track.type === 'main') return item.type === 'video' || item.type === 'image';
        return item.type === 'video' || item.type === 'image' || item.type === 'text' || item.type === 'fx' || item.type === 'sticker' || item.type === 'frame';
    };

    // ------------------------------------------------------------------
    // Undo / change
    // ------------------------------------------------------------------

    let pending = null;

    /** Takes a snapshot before a change (once per gesture). */
    E.begin = function () {
        if (pending === null) pending = JSON.stringify(st.p);
    };

    /** Ends a change: records the snapshot, marks unsaved and redraws. */
    E.commit = function (opts) {
        opts = opts || {};
        if (pending !== null) {
            if (pending !== JSON.stringify(st.p)) {
                st.undo.push(pending);
                if (st.undo.length > 120) st.undo.shift();
                st.redo = [];
                markDirty();
            }
            pending = null;
        }
        packMain();
        E.syncPlayers(false);
        E.requestRender();
        if (opts.timeline !== false) E.renderTimeline();
        if (opts.inspector !== false && E.renderInspector) E.renderInspector();
        E.renderTop();
    };

    /** begin + fn + commit in one go. */
    E.change = function (fn, opts) {
        E.begin();
        fn();
        E.commit(opts);
    };

    E.undo = function () {
        if (!st.undo.length) return;
        st.redo.push(JSON.stringify(st.p));
        st.p = JSON.parse(st.undo.pop());
        afterRestore();
    };
    E.redo = function () {
        if (!st.redo.length) return;
        st.undo.push(JSON.stringify(st.p));
        st.p = JSON.parse(st.redo.pop());
        afterRestore();
    };
    function afterRestore() {
        if (st.sel && !E.find(st.sel)) st.sel = null;
        markDirty();
        packMain();
        E.ensurePlayers();
        E.syncPlayers(false);
        E.requestRender();
        E.renderTimeline();
        E.renderInspector && E.renderInspector();
        E.renderTop();
    }

    function markDirty() {
        st.dirty = true;
        E.scheduleSave();
    }
    E.markDirty = markDirty;

    // ------------------------------------------------------------------
    // Media cache
    // ------------------------------------------------------------------

    const MC = E.MC = {
        blobs: new Map(),
        urls: new Map(),
        images: new Map(),
        audio: new Map(),
        peaks: new Map(),
        progress: new Map(),
    };

    E.blob = function (id) {
        id = Number(id);
        if (!MC.blobs.has(id)) {
            const m = E.media.get(id);
            if (!m || !m.url) return Promise.reject(new Error('A file of this project is missing from the library.'));
            MC.progress.set(id, 0);
            E.renderLoading();
            const p = Studio.fetchBlob(m.url, (f) => {
                MC.progress.set(id, f);
                E.renderLoading();
            }).then((b) => {
                MC.progress.delete(id);
                E.renderLoading();
                return b;
            }, (e) => {
                MC.progress.delete(id);
                MC.blobs.delete(id);
                E.renderLoading();
                // name the file: a project can load several at once
                throw new Error('"' + (m.name || 'A file') + '": ' + e.message);
            });
            MC.blobs.set(id, p);
        }
        return MC.blobs.get(id);
    };

    E.url = async function (id) {
        id = Number(id);
        if (!MC.urls.has(id)) MC.urls.set(id, URL.createObjectURL(await E.blob(id)));
        return MC.urls.get(id);
    };

    /** The picture, loaded once; the promise carries it as .done once ready (the preview reads that synchronously). */
    E.image = function (id) {
        id = Number(id);
        if (!MC.images.has(id)) {
            const pr = (async () => {
                const img = new Image();
                img.src = await E.url(id);
                await img.decode();
                pr.done = img;
                E.requestRender();
                return img;
            })();
            pr.catch(() => MC.images.delete(id));
            MC.images.set(id, pr);
        }
        return MC.images.get(id);
    };

    E.audioBuffer = function (id) {
        id = Number(id);
        if (!MC.audio.has(id)) {
            MC.audio.set(id, (async () => {
                try {
                    const bytes = await (await E.blob(id)).arrayBuffer();
                    return await new OfflineAudioContext(2, 1, 48000).decodeAudioData(bytes);
                } catch (e) {
                    return null; // a video with no sound
                }
            })());
        }
        return MC.audio.get(id);
    };

    /** 1200 peaks of a file's sound (for the waveform). */
    E.peaks = function (id) {
        id = Number(id);
        if (!MC.peaks.has(id)) {
            MC.peaks.set(id, E.audioBuffer(id).then((buf) => {
                if (!buf) return null;
                const data = buf.getChannelData(0);
                const n = 1200;
                const step = Math.max(1, Math.floor(data.length / n));
                const out = new Float32Array(n);
                for (let i = 0; i < n; i++) {
                    let max = 0;
                    const from = i * step;
                    for (let j = 0; j < step; j += 4) {
                        const v = Math.abs(data[from + j] || 0);
                        if (v > max) max = v;
                    }
                    out[i] = max;
                }
                return { peaks: out, duration: buf.duration };
            }));
        }
        return MC.peaks.get(id);
    };

    E.renderLoading = function () {
        const el = document.getElementById('seLoading');
        if (!el) return;
        if (!MC.progress.size) {
            el.hidden = true;
            return;
        }
        let sum = 0;
        MC.progress.forEach((v) => (sum += v));
        el.hidden = false;
        el.querySelector('span').textContent = 'Loading ' + MC.progress.size + ' file' + (MC.progress.size > 1 ? 's' : '') + '… ' + Math.round(sum / MC.progress.size * 100) + '%';
    };

    // ------------------------------------------------------------------
    // Fonts and theme logos
    // ------------------------------------------------------------------

    const logos = new Map();
    E.theme = function (id) {
        return E.themes.get(Number(id)) || E.themes.get(Number(st.p.themeId)) || C.themes[0];
    };
    E.logo = function (theme) {
        if (!theme || !theme.logoUrl || !theme.style || !theme.style.showLogo) return null;
        if (!logos.has(theme.id)) {
            const img = new Image();
            img.onload = () => E.requestRender();
            img.src = theme.logoUrl;
            logos.set(theme.id, img);
        }
        const img = logos.get(theme.id);
        return img.complete && img.naturalWidth ? img : null;
    };

    /** Every theme logo the project's texts show, loaded (the export waits for them). */
    E.logosReady = function () {
        const waits = [];
        for (const track of st.p.tracks) {
            for (const item of track.items) {
                if (item.type !== 'text') continue;
                const theme = E.theme((item.text && item.text.themeId) || st.p.themeId);
                if (!E.logo(theme) && logos.has(theme.id)) {
                    const img = logos.get(theme.id);
                    waits.push(img.decode ? img.decode().catch(() => null) : null);
                }
            }
        }
        return Promise.all(waits);
    };

    let fontsPromise = null;
    E.fontsReady = function () {
        if (!fontsPromise) {
            const wanted = new Set();
            for (const t of C.themes) R.fontsFor(t).forEach((f) => wanted.add(f));
            const loads = Array.from(wanted).map((f) => document.fonts.load(f).catch(() => null));
            // the baybayin stickers, letters and frame (the font only loads for the letters asked for)
            if (R.BAYBAYIN_FONT) loads.push(document.fonts.load('400 40px "' + R.BAYBAYIN_FONT + '"', 'ᜀᜁᜂᜃᜄᜅᜆᜇᜈᜉᜊᜋᜌᜎᜏᜐᜑᜒᜓ᜔᜵᜶').catch(() => null));
            fontsPromise = Promise.all(loads).then(() => E.requestRender());
        }
        return fontsPromise;
    };

    // ------------------------------------------------------------------
    // Preview players and sound
    // ------------------------------------------------------------------

    const players = E.players = new Map();
    let actx = null, master = null;

    E.audioCtx = function () {
        if (!actx) {
            actx = new (window.AudioContext || window.webkitAudioContext)();
            master = actx.createGain();
            master.connect(actx.destination);
        }
        return actx;
    };

    function makePlayer(item) {
        const isVideo = item.type === 'video';
        const el = document.createElement(isVideo ? 'video' : 'audio');
        el.preload = 'auto';
        el.playsInline = true;
        el.crossOrigin = 'anonymous';
        if ('preservesPitch' in el) el.preservesPitch = false; // as the export will sound
        const p = { el, item: item.id, gain: null, pendingSeek: null, ready: false };
        el.addEventListener('seeked', () => {
            if (p.pendingSeek !== null) {
                const t = p.pendingSeek;
                p.pendingSeek = null;
                el.currentTime = t;
            }
            E.requestRender();
        });
        el.addEventListener('loadeddata', () => {
            p.ready = true;
            E.syncPlayers(st.playing);
            E.requestRender();
        });
        E.url(item.mediaId).then((url) => {
            el.src = url;
            try {
                const ctx = E.audioCtx();
                const src = ctx.createMediaElementSource(el);
                p.gain = ctx.createGain();
                p.gain.gain.value = 0;
                src.connect(p.gain);
                p.gain.connect(master);
            } catch (e) {
                el.muted = true;
            }
        }).catch((e) => Studio.toast('error', e.message));
        return p;
    }

    /** One player per video/audio clip; gone clips lose theirs. */
    E.ensurePlayers = function () {
        const want = new Set();
        for (const track of st.p.tracks) {
            for (const item of track.items) {
                if (item.type === 'video' || item.type === 'audio') {
                    want.add(item.id);
                    if (!players.has(item.id)) players.set(item.id, makePlayer(item));
                }
            }
        }
        for (const [id, p] of players) {
            if (!want.has(id)) {
                p.el.pause();
                p.el.removeAttribute('src');
                p.el.load();
                if (p.gain) p.gain.disconnect();
                players.delete(id);
            }
        }
        for (const track of st.p.tracks) {
            for (const item of track.items) {
                if (item.type === 'image') E.image(item.mediaId).then(() => E.requestRender()).catch(() => null);
            }
        }
    };

    function gainAt(item, track, t) {
        if (item.muted || track.muted || (track.hidden && track.type !== 'audio')) return 0;
        const vol = item.volume === undefined ? 1 : Number(item.volume);
        const local = t - item.start, len = R.len(item);
        let g = vol;
        if (item.fadeIn > 0 && local < item.fadeIn) g *= clamp(local / item.fadeIn, 0, 1);
        if (item.fadeOut > 0 && len - local < item.fadeOut) g *= clamp((len - local) / item.fadeOut, 0, 1);
        return g * (st.p.masterVolume === undefined ? 1 : Number(st.p.masterVolume));
    }

    function seekPlayer(p, time) {
        if (p.el.seeking) {
            p.pendingSeek = time;
        } else {
            p.el.currentTime = time;
        }
    }

    E.syncPlayers = function (playing) {
        const t = st.time;
        for (const [id, p] of players) {
            const found = E.find(id);
            if (!found) continue;
            const { item, track } = found;
            const el = p.el;
            if (!el.src) continue;
            let active = R.isActive(item, t);
            // under the next clip's transition the clip plays on (silent), or holds its last frame
            let tail = false;
            if (!active && track.type === 'main') {
                const end = R.end(item), more = R.tailOf(st.p, item);
                if (more > 0 && t >= end - 1e-6 && t < end + more) active = tail = true;
            }
            if (!active) {
                if (!el.paused) el.pause();
                if (p.gain) p.gain.gain.setTargetAtTime(0, actx.currentTime, 0.01);
                const until = item.start - t;
                if (until > 0 && until < 1 && Math.abs(el.currentTime - item.in) > 0.05 && !el.seeking) el.currentTime = item.in;
                continue;
            }
            let src = item.in + (t - item.start) * (item.speed || 1);
            if (tail && el.duration) src = Math.min(src, el.duration - 0.05);
            // at the very end of its file it holds still instead of playing again and again
            const held = tail && el.duration && src >= el.duration - 0.06;
            if (playing && !held) {
                if (el.playbackRate !== (item.speed || 1)) el.playbackRate = item.speed || 1;
                if (el.paused) {
                    el.currentTime = src;
                    el.play().catch(() => null);
                } else if (Math.abs(el.currentTime - src) > 0.3) {
                    el.currentTime = src;
                }
            } else {
                if (!el.paused) el.pause();
                if (Math.abs(el.currentTime - src) > 0.02) seekPlayer(p, src);
            }
            if (p.gain && actx) p.gain.gain.setTargetAtTime(playing && !tail ? gainAt(item, track, t) : 0, actx.currentTime, 0.015);
        }
    };

    // Built-in effects (and the "sound on appear" of texts/overlays) while playing.
    const sfxBuffers = new Map();
    function playSfx(name, vol) {
        const ctx = E.audioCtx();
        if (!sfxBuffers.has(name)) sfxBuffers.set(name, Studio.sfxBuffer(ctx, name));
        const buf = sfxBuffers.get(name);
        if (!buf) return;
        const src = ctx.createBufferSource();
        src.buffer = buf;
        const g = ctx.createGain();
        g.gain.value = vol;
        src.connect(g);
        g.connect(master);
        src.start();
    }
    E.playSfx = playSfx;

    function fireSfx(from, to) {
        const now = (at) => at >= from && at < to;
        for (const track of st.p.tracks) {
            for (const item of track.items) {
                if (item.type === 'sfx') {
                    if (now(item.start) && !item.muted && !track.muted) playSfx(item.sfx, Number(item.volume === undefined ? 1 : item.volume));
                    continue;
                }
                if (!item.sound || item.sound === 'none' || !R.isVisual(item) || track.hidden) continue;
                const vol = Number(item.soundVolume || 0.8);
                if (now(item.start)) playSfx(item.sound, vol);
                // the same sound again as it goes
                if (item.soundOut && now(R.soundOutAt(item))) playSfx(item.sound, vol);
            }
        }
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    let playFromNow = 0, playFromTime = 0, lastTick = 0;

    E.play = function () {
        if (st.playing) return;
        const ctx = E.audioCtx();
        if (ctx.state === 'suspended') ctx.resume();
        if (st.time >= E.duration() - 0.05) st.time = 0;
        st.playing = true;
        playFromNow = performance.now();
        playFromTime = st.time;
        // sounds at this very instant play now; the first frame starts after it (not twice)
        fireSfx(st.time - 0.001, st.time + 0.001);
        lastTick = st.time + 0.001;
        E.syncPlayers(true);
        E.renderTransport();
    };
    E.pause = function () {
        if (!st.playing) return;
        st.playing = false;
        E.syncPlayers(false);
        E.renderTransport();
    };
    E.toggle = () => (st.playing ? E.pause() : E.play());

    E.setTime = function (t, keepPlaying) {
        st.time = clamp(t, 0, Math.max(0, E.duration()));
        if (st.playing && keepPlaying) {
            playFromNow = performance.now();
            playFromTime = st.time;
            lastTick = st.time;
            E.syncPlayers(true);
        } else {
            if (st.playing) E.pause();
            E.syncPlayers(false);
        }
        E.requestRender();
        E.renderPlayhead();
        E.renderTransport();
    };

    E.step = (frames) => E.setTime(Math.round(st.time * st.p.fps + frames) / st.p.fps);

    // ------------------------------------------------------------------
    // Drawing the preview
    // ------------------------------------------------------------------

    let canvas, ctx2d, needRender = true;
    E.bounds = new Map();

    E.requestRender = () => (needRender = true);

    const previewEnv = {
        getSource(item) {
            if (item.type === 'video') {
                const p = players.get(item.id);
                return p && p.el.readyState >= 2 ? { el: p.el, w: p.el.videoWidth, h: p.el.videoHeight } : null;
            }
            const pr = MC.images.get(Number(item.mediaId));
            if (!pr) return null;
            const img = pr.done;
            return img ? { el: img, w: img.naturalWidth, h: img.naturalHeight } : null;
        },
        theme: (id) => E.theme(id),
        logo: (t) => E.logo(t),
        bounds: E.bounds,
    };

    function draw() {
        if (canvas.width !== st.p.width || canvas.height !== st.p.height) {
            canvas.width = st.p.width;
            canvas.height = st.p.height;
            E.fitStage();
        }
        R.renderFrame(ctx2d, st.p, st.time, previewEnv);
        E.renderHandles();
    }
    E.drawNow = draw;

    function loop(now) {
        if (st.playing) {
            // A frame's timestamp can be a little older than the moment Play
            // was pressed: never step back (a sound at the start played twice).
            const t = Math.max(playFromTime, playFromTime + (now - playFromNow) / 1000);
            const end = E.duration();
            if (t >= end) {
                st.time = end;
                E.pause();
            } else {
                st.time = t;
                if (t > lastTick) {
                    fireSfx(lastTick, t);
                    lastTick = t;
                }
                E.syncPlayers(true);
            }
            E.renderPlayhead();
            E.renderTransport();
            needRender = true;
        }
        if (needRender) {
            needRender = false;
            draw();
        }
        requestAnimationFrame(loop);
    }

    E.fitStage = function () {
        const wrap = document.getElementById('seStage');
        const box = document.getElementById('seCanvasBox');
        if (!wrap || !box) return;
        const pad = 24;
        // the rulers take a strip on the top and on the left (not in full screen)
        const rul = G.rulers && document.fullscreenElement !== wrap ? RUL : 0;
        const aw = Math.max(50, wrap.clientWidth - rul - pad * 2), ah = Math.max(50, wrap.clientHeight - rul - pad * 2);
        const s = Math.min(aw / st.p.width, ah / st.p.height);
        box.style.width = Math.round(st.p.width * s) + 'px';
        box.style.height = Math.round(st.p.height * s) + 'px';
        E.viewScale = s;
        E.renderHandles();
    };

    // ------------------------------------------------------------------
    // Turning (2026-12-14): every picture, video, text and sticker turns.
    // Main clips keep it in item.rot (the picture turns about the middle of
    // the frame), the rest in box.rot; both in degrees, -180..180.
    // ------------------------------------------------------------------

    /** Can this item turn? Videos and photos (main or on top), texts and stickers. */
    E.canTurn = (item) => !!item && (item.type === 'video' || item.type === 'image' || item.type === 'text' || item.type === 'sticker');
    /** Any angle as -180..180 (one decimal). */
    E.normDeg = function (d) {
        const n = ((((Number(d) || 0) % 360) + 540) % 360) - 180;
        return Math.round(n * 10) / 10;
    };
    /** found: { item, track } -> its angle. */
    E.rotOf = function (found) {
        if (!found) return 0;
        const { item, track } = found;
        if (track.type === 'main') return Number(item.rot) || 0;
        return item.box ? Number(item.box.rot) || 0 : 0;
    };
    /** Sets the angle (inside a change). A main clip turned back to 0 has no rot at all, as before. */
    E.setRot = function (found, deg) {
        const d = E.normDeg(deg);
        const { item, track } = found;
        if (track.type === 'main') {
            if (d) item.rot = d;
            else delete item.rot;
        } else if (item.box) {
            item.box.rot = d;
        }
    };
    /** Turns the selected item by delta degrees, or straight again (delta null), as one undo step. */
    E.turn = function (delta) {
        const f = E.selected();
        if (!f || !E.canTurn(f.item) || f.track.locked) return;
        E.change(() => E.setRot(f, delta === null ? 0 : E.rotOf(f) + delta), { timeline: false });
    };

    // ------------------------------------------------------------------
    // Guides (2026-12-14): rulers in the output's pixels, a grid, centre
    // lines and thirds, and the lines a dragged item snaps to. They are on
    // the screen only (over the canvas, not in it): never in a frame, a
    // photo export or the MP4. The choice is kept in this browser.
    // ------------------------------------------------------------------

    const RUL = 20; // the rulers' thickness (screen px)
    const GUIDE_KEY = 'studio.editorGuides';
    const G = E.guides = { rulers: true, grid: 0, centre: false, thirds: false, snap: true };
    try {
        const saved = JSON.parse(window.localStorage.getItem(GUIDE_KEY) || 'null');
        if (saved && typeof saved === 'object') Object.keys(G).forEach((k) => (saved[k] !== undefined ? (G[k] = saved[k]) : null));
    } catch (e) { /* storage blocked: the defaults */ }
    /** Grid sizes: squares across the frame (0 = no grid). */
    E.GRID_SIZES = [0, 8, 12, 24];

    E.setGuide = function (key, value) {
        G[key] = value;
        try {
            window.localStorage.setItem(GUIDE_KEY, JSON.stringify(G));
        } catch (e) { /* kept for this visit only */ }
        E.applyGuides();
    };
    E.applyGuides = function () {
        const stage = document.getElementById('seStage');
        if (stage) stage.classList.toggle('sv-has-rul', !!G.rulers);
        guideSig = '';
        rulerSig = '';
        E.fitStage();
        if (E.renderGuideMenu) E.renderGuideMenu();
    };

    // what a drag snapped to (frame px), shown as lines while dragging: { x: [], y: [] }
    let snapLines = null;
    // where the pointer is over the picture (frame px), marked on the rulers
    let pointer = null;
    let guideSig = '', rulerSig = '';

    /** Half the width and height of the upright box around a (turned) bounds. */
    function extent(b) {
        const r = (b.rot || 0) * Math.PI / 180, c = Math.abs(Math.cos(r)), s = Math.abs(Math.sin(r));
        return { ex: (b.w * c + b.h * s) / 2, ey: (b.w * s + b.h * c) / 2 };
    }
    const gridCell = () => (G.grid > 0 ? st.p.width / G.grid : 0);

    /**
     * What a moved or resized item snaps to (frame px): the frame's edges and
     * middle, the grid and the thirds when they are shown, and the edges and
     * middles of the other items on screen.
     */
    function snapTargets(exceptId) {
        const W = st.p.width, H = st.p.height;
        const xs = [0, W / 2, W], ys = [0, H / 2, H];
        const cell = gridCell();
        if (cell) {
            for (let x = cell; x < W - 0.5; x += cell) xs.push(x);
            for (let y = cell; y < H - 0.5; y += cell) ys.push(y);
        }
        if (G.thirds) {
            xs.push(W / 3, (2 * W) / 3);
            ys.push(H / 3, (2 * H) / 3);
        }
        E.bounds.forEach((b, id) => {
            if (id === exceptId || b.main) return;
            const f = E.find(id);
            if (!f || f.track.hidden || !E.canTurn(f.item)) return;
            const { ex, ey } = extent(b);
            xs.push(b.cx - ex, b.cx, b.cx + ex);
            ys.push(b.cy - ey, b.cy, b.cy + ey);
        });
        return { xs, ys };
    }

    /** The closest pull of any of points onto a target within tol: { d, at } or null. */
    function nearest(points, targets, tol) {
        let best = null;
        for (const p of points) {
            for (const t of targets) {
                const d = t - p;
                if (Math.abs(d) <= tol && (!best || Math.abs(d) < Math.abs(best.d))) best = { d, at: t };
            }
        }
        return best;
    }

    /** The grid, centre lines, thirds and snap lines, over the picture (screen only). */
    function drawGuides() {
        const c = document.getElementById('seGuides');
        if (!c) return;
        const s = E.viewScale || 1;
        const W = st.p.width, H = st.p.height;
        const dpr = window.devicePixelRatio || 1;
        const cw = Math.max(1, Math.round(W * s * dpr)), ch = Math.max(1, Math.round(H * s * dpr));
        const sig = [cw, ch, W, H, G.grid, G.centre, G.thirds, JSON.stringify(snapLines)].join('|');
        if (sig === guideSig) return;
        guideSig = sig;
        c.width = cw;
        c.height = ch;
        const g = c.getContext('2d');
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.clearRect(0, 0, cw, ch);
        const k = cw / W; // device px per frame px
        // each line twice: a dark halo, then the colour, so it shows on light and dark pictures
        const lines = (xs, ys, color, halo, width, dash) => {
            g.setLineDash(dash ? dash.map((v) => v * dpr) : []);
            [[halo, width + 2], [color, width]].forEach(([col, lw]) => {
                if (!col) return;
                g.strokeStyle = col;
                g.lineWidth = lw * dpr;
                g.beginPath();
                xs.forEach((x) => {
                    const p = Math.round(x * k) + 0.5;
                    g.moveTo(p, 0);
                    g.lineTo(p, ch);
                });
                ys.forEach((y) => {
                    const p = Math.round(y * k) + 0.5;
                    g.moveTo(0, p);
                    g.lineTo(cw, p);
                });
                g.stroke();
            });
        };
        const cell = gridCell();
        if (cell) {
            const xs = [], ys = [];
            for (let x = cell; x < W - 0.5; x += cell) xs.push(x);
            for (let y = cell; y < H - 0.5; y += cell) ys.push(y);
            lines(xs, ys, 'rgba(255,255,255,.34)', 'rgba(0,0,0,.16)', 1);
        }
        if (G.thirds) lines([W / 3, (2 * W) / 3], [H / 3, (2 * H) / 3], 'rgba(255,207,92,.9)', 'rgba(0,0,0,.3)', 1, [6, 4]);
        if (G.centre) lines([W / 2], [H / 2], 'rgba(34,211,238,.95)', 'rgba(0,0,0,.3)', 1, [8, 5]);
        if (snapLines) lines(snapLines.x, snapLines.y, '#ff3ea5', 'rgba(0,0,0,.45)', 1.5);
    }

    /** One ruler: ticks every few frame px, numbered, the frame lit, the selection and the pointer marked. */
    function paintRuler(c, axis, origin, s, size, band, mark) {
        const dpr = window.devicePixelRatio || 1;
        const len = axis === 'x' ? c.clientWidth : c.clientHeight;
        if (!len) return;
        const cw = axis === 'x' ? len : RUL, ch = axis === 'x' ? RUL : len;
        c.width = Math.round(cw * dpr);
        c.height = Math.round(ch * dpr);
        const g = c.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        // P(along, across): along the ruler, and from its outer edge (0) to the picture (RUL)
        const rect = (a, b, la, lb) => (axis === 'x' ? g.fillRect(a, b, la, lb) : g.fillRect(b, a, lb, la));
        g.fillStyle = '#141720';
        rect(0, 0, len, RUL);
        g.fillStyle = '#1f2331';
        rect(origin, 0, size * s, RUL);
        if (band) {
            g.fillStyle = 'rgba(85,110,230,.45)';
            rect(origin + band[0] * s, 0, (band[1] - band[0]) * s, RUL);
        }
        const steps = [1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000, 2000, 5000];
        const major = steps.find((v) => v * s >= 56) || 5000;
        let minor = major;
        for (const div of [10, 5, 4, 2]) {
            if (Number.isInteger(major / div) && (major / div) * s >= 6) {
                minor = major / div;
                break;
            }
        }
        const from = Math.ceil(-origin / s / minor) * minor, to = (len - origin) / s;
        g.fillStyle = '#8d94a8';
        g.font = '9px system-ui, -apple-system, "Segoe UI", sans-serif';
        for (let v = from; v <= to; v += minor) {
            const p = Math.round(origin + v * s) + 0.5;
            const isMajor = Math.abs(v / major - Math.round(v / major)) < 1e-6;
            const tick = isMajor ? RUL * 0.55 : (Math.abs(v / (major / 2) - Math.round(v / (major / 2))) < 1e-6 ? RUL * 0.35 : RUL * 0.2);
            rect(p - 0.5, RUL - tick, 1, tick);
            if (isMajor) {
                const label = String(Math.round(v));
                if (axis === 'x') {
                    g.textAlign = 'left';
                    g.textBaseline = 'top';
                    g.fillText(label, p + 2.5, 1.5);
                } else {
                    g.save();
                    g.translate(9.5, p + 2.5);
                    g.rotate(-Math.PI / 2);
                    g.textAlign = 'right';
                    g.textBaseline = 'middle';
                    g.fillText(label, 0, 0);
                    g.restore();
                }
            }
        }
        if (mark !== null && mark !== undefined) {
            g.fillStyle = '#f43f5e';
            rect(Math.round(origin + mark * s), 0, 1, RUL);
        }
        // the edge next to the picture
        g.fillStyle = '#2e3344';
        rect(0, RUL - 1, len, 1);
    }

    /** The top and left rulers, in the output's pixels (1080 × 1920...). */
    function drawRulers() {
        const stage = document.getElementById('seStage');
        const rx = document.getElementById('seRulX'), ry = document.getElementById('seRulY');
        const box = document.getElementById('seCanvasBox');
        if (!stage || !rx || !ry || !box || !G.rulers) return;
        const sr = stage.getBoundingClientRect(), br = box.getBoundingClientRect();
        const s = E.viewScale || 1;
        const found = E.selected();
        const b = found && E.bounds.get(found.item.id);
        let band = null;
        if (b && R.isActive(found.item, st.time)) {
            const { ex, ey } = b.main ? { ex: b.w / 2, ey: b.h / 2 } : extent(b);
            band = [b.cx - ex, b.cx + ex, b.cy - ey, b.cy + ey];
        }
        const ox = br.left - sr.left - RUL, oy = br.top - sr.top - RUL;
        const sig = [rx.clientWidth, ry.clientHeight, ox.toFixed(1), oy.toFixed(1), s.toFixed(5), st.p.width, st.p.height, band && band.map((v) => v.toFixed(1)).join(','), pointer && pointer.x.toFixed(0) + ',' + pointer.y.toFixed(0), window.devicePixelRatio].join('|');
        if (sig === rulerSig) return;
        rulerSig = sig;
        paintRuler(rx, 'x', ox, s, st.p.width, band && [band[0], band[1]], pointer && pointer.x);
        paintRuler(ry, 'y', oy, s, st.p.height, band && [band[2], band[3]], pointer && pointer.y);
    }

    /** A few words beside the picture while dragging (where it is, how wide, its angle). */
    function readout(text) {
        const el = document.getElementById('seReadout');
        if (!el) return;
        el.hidden = !text;
        if (text) el.textContent = text;
    }

    // ------------------------------------------------------------------
    // On-canvas handles (move / resize / turn the selected item; a main
    // clip turns only)
    // ------------------------------------------------------------------

    E.renderHandles = function () {
        const layer = document.getElementById('seHandles');
        if (!layer) return;
        drawGuides();
        drawRulers();
        const found = E.selected();
        const b = found && E.bounds.get(found.item.id);
        if (!found || !b || (b.main && !E.canTurn(found.item)) || !R.isActive(found.item, st.time) || found.track.locked) {
            if (layer.firstChild) layer.innerHTML = '';
            return;
        }
        const s = E.viewScale || 1;
        const kind = b.main ? 'main' : 'box';
        let box = layer.firstElementChild;
        if (!box || box.getAttribute('data-kind') !== kind) {
            const knob = '<b class="rot" title="Drag to turn (Shift: 15° steps)"><span class="bx bx-rotate-right"></span></b>';
            layer.innerHTML = b.main
                ? '<div class="se-sel sv-sel is-main" data-kind="main">' + knob + '</div>'
                : '<div class="se-sel sv-sel" data-kind="box"><i class="nw"></i><i class="ne"></i><i class="sw"></i><i class="se"></i>' + knob + '</div>';
            box = layer.firstElementChild;
        }
        box.style.width = (b.w * s) + 'px';
        box.style.height = (b.h * s) + 'px';
        box.style.left = (b.cx * s - b.w * s / 2) + 'px';
        box.style.top = (b.cy * s - b.h * s / 2) + 'px';
        box.style.transform = 'rotate(' + (b.main ? 0 : (b.rot || 0)) + 'deg)';
    };

    function stagePoint(e) {
        const r = canvas.getBoundingClientRect();
        const s = E.viewScale || 1;
        return { x: (e.clientX - r.left) / s, y: (e.clientY - r.top) / s };
    }

    /** The topmost visible overlay/text under a frame point (main clips last). */
    function pick(pt) {
        const order = R.drawOrder(st.p).slice().reverse();
        for (const track of order) {
            if (track.hidden) continue;
            for (let i = track.items.length - 1; i >= 0; i--) {
                const item = track.items[i];
                const b = E.bounds.get(item.id);
                if (b && !b.main && R.isActive(item, st.time) && R.inside(b, pt.x, pt.y, 8)) return item;
            }
        }
        const main = E.mainTrack();
        const m = main && main.items.find((i) => R.isActive(i, st.time));
        return m || null;
    }

    function initHandles() {
        const layer = document.getElementById('seHandles');
        const stageBox = document.getElementById('seCanvasBox');
        const stage = document.getElementById('seStage');
        // the pointer, marked on the rulers
        stage.addEventListener('pointermove', (e) => {
            if (!G.rulers) return;
            pointer = stagePoint(e);
            drawRulers();
        });
        stage.addEventListener('pointerleave', () => {
            pointer = null;
            drawRulers();
        });
        // a photo or video from the Media panel dropped on the picture: a layer on top of the
        // video, where it was dropped, at the playhead (2026-12-18); a sound goes under the video
        stageBox.addEventListener('dragover', (e) => {
            if (!e.dataTransfer.types.includes('text/studio-media')) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            stageBox.classList.add('is-drop');
        });
        stageBox.addEventListener('dragleave', (e) => {
            if (!stageBox.contains(e.relatedTarget)) stageBox.classList.remove('is-drop');
        });
        stageBox.addEventListener('drop', (e) => {
            const id = Number(e.dataTransfer.getData('text/studio-media'));
            stageBox.classList.remove('is-drop');
            if (!id) return;
            e.preventDefault();
            const m = E.media.get(id);
            if (!m) return;
            if (m.kind === 'audio') return E.addMedia(id);
            const pt = stagePoint(e);
            const added = E.addMedia(id, { overlay: true, at: { x: pt.x / st.p.width, y: pt.y / st.p.height } });
            if (added) Studio.toast('success', 'On top of the video, from ' + Studio.time(added.start) + '. Drag a corner to resize it.');
        });
        stageBox.addEventListener('pointerdown', (e) => {
            if (e.button !== 0) return;
            const pt = stagePoint(e);
            const handle = e.target.closest('.se-sel i, .se-sel b');
            let found = E.selected();
            if (!handle) {
                const hit = pick(pt);
                E.select(hit ? hit.id : null);
                found = E.selected();
            }
            if (!found || found.track.locked) return;
            const item = found.item;
            const b = E.bounds.get(item.id);
            if (!b) return;
            const mode = handle ? (handle.classList.contains('rot') ? 'rot' : 'size') : 'move';
            // a main clip only turns (it always fills the frame); the rest move, resize and turn
            if (b.main ? !(mode === 'rot' && E.canTurn(item)) : !item.box) return;
            e.preventDefault();
            stageBox.setPointerCapture(e.pointerId);
            const W = st.p.width, H = st.p.height;
            const start = {
                pt, box: item.box ? Object.assign({}, item.box) : null, b: Object.assign({}, b), rot: E.rotOf(found),
                ang: Math.atan2(pt.y - b.cy, pt.x - b.cx) * 180 / Math.PI,
            };
            const ext0 = extent(b);
            const targets = mode === 'rot' ? null : snapTargets(item.id);
            const tol = 7 / (E.viewScale || 1);
            E.begin();
            const move = (ev) => {
                const q = stagePoint(ev);
                const snapping = G.snap && !ev.altKey;
                let lines = null;
                if (mode === 'move') {
                    let cx = start.b.cx + (q.x - start.pt.x);
                    let cy = start.b.cy + (q.y - start.pt.y);
                    if (snapping) {
                        lines = { x: [], y: [] };
                        const sx = nearest([cx - ext0.ex, cx, cx + ext0.ex], targets.xs, tol);
                        const sy = nearest([cy - ext0.ey, cy, cy + ext0.ey], targets.ys, tol);
                        if (sx) {
                            cx += sx.d;
                            lines.x.push(sx.at);
                        }
                        if (sy) {
                            cy += sy.d;
                            lines.y.push(sy.at);
                        }
                    }
                    item.box.x = clamp(cx / W, -0.2, 1.2);
                    item.box.y = clamp(cy / H, -0.2, 1.2);
                    readout('x ' + Math.round(item.box.x * W) + '  ·  y ' + Math.round(item.box.y * H));
                } else if (mode === 'size') {
                    const d0 = Math.hypot(start.pt.x - start.b.cx, start.pt.y - start.b.cy);
                    const d1 = Math.hypot(q.x - start.b.cx, q.y - start.b.cy);
                    let f = d1 / Math.max(1, d0);
                    if (snapping) {
                        // it grows about its middle: the size that puts an edge on a line
                        let best = null;
                        const tryAxis = (c, half, list, axis) => {
                            if (!(half > 0)) return;
                            for (const t of list) {
                                const want = Math.abs(t - c) / half;
                                if (want < 0.02) continue;
                                const off = Math.abs(want - f) * half;
                                if (off <= tol && (!best || off < best.off)) best = { f: want, off, axis, at: t };
                            }
                        };
                        tryAxis(start.b.cx, ext0.ex, targets.xs, 'x');
                        // a text's height follows its wrapping, so only its sides snap
                        if (item.type !== 'text') tryAxis(start.b.cy, ext0.ey, targets.ys, 'y');
                        if (best) {
                            f = best.f;
                            lines = { x: best.axis === 'x' ? [best.at] : [], y: best.axis === 'y' ? [best.at] : [] };
                        }
                    }
                    item.box.w = clamp(start.box.w * f, 0.05, 3);
                    readout(Math.round(item.box.w * W) + ' px wide');
                } else {
                    const ang = Math.atan2(q.y - start.b.cy, q.x - start.b.cx) * 180 / Math.PI;
                    let deg = start.rot + (ang - start.ang);
                    if (ev.shiftKey) deg = Math.round(deg / 15) * 15;
                    else {
                        deg = Math.round(deg);
                        // straight and quarter turns pull a little (Alt: no pull)
                        const quarter = Math.round(deg / 90) * 90;
                        if (!ev.altKey && Math.abs(deg - quarter) <= 3) deg = quarter;
                    }
                    E.setRot(found, deg);
                    readout(Math.round(E.rotOf(found)) + '°');
                }
                snapLines = lines && (lines.x.length || lines.y.length) ? lines : null;
                E.requestRender();
                E.renderInspector && E.renderInspector(true);
            };
            const up = () => {
                stageBox.removeEventListener('pointermove', move);
                stageBox.removeEventListener('pointerup', up);
                stageBox.removeEventListener('pointercancel', up);
                snapLines = null;
                readout('');
                E.commit({ timeline: false });
            };
            stageBox.addEventListener('pointermove', move);
            stageBox.addEventListener('pointerup', up);
            stageBox.addEventListener('pointercancel', up);
        });
        layer.addEventListener('dblclick', () => {
            const f = E.selected();
            if (f && (f.item.type === 'text' || f.item.type === 'sticker') && E.focusText) E.focusText();
        });
    }

    // ------------------------------------------------------------------
    // Selection
    // ------------------------------------------------------------------

    E.select = function (id) {
        if (st.sel === id) return;
        st.sel = id;
        E.renderTimeline();
        E.renderInspector && E.renderInspector();
        E.requestRender();
    };

    // ------------------------------------------------------------------
    // Editing operations
    // ------------------------------------------------------------------

    /** Adds a library file to the timeline. */
    E.addMedia = function (mediaId, opts) {
        opts = opts || {};
        const m = E.media.get(Number(mediaId));
        if (!m) return null;
        const kind = m.kind;
        let track = opts.trackId ? st.p.tracks.find((t) => t.id === opts.trackId) : null;
        const item = { id: Studio.uid(), type: kind, mediaId: Number(m.id), start: 0, in: 0, out: 0, speed: 1, volume: 1 };
        if (kind === 'video' || kind === 'audio') {
            item.out = Number(m.duration) || 5;
        } else {
            item.out = 5;
        }
        if (!track) {
            if (kind === 'audio') track = st.p.tracks.find((t) => t.type === 'audio' && !t.items.length) || st.p.tracks.find((t) => t.type === 'audio');
            else if (!opts.overlay) track = E.mainTrack();
            // an overlay goes on a free overlay track, chosen when it is added
        }
        if (track ? !E.accepts(track, item) : !opts.overlay) {
            Studio.toast('warning', 'That track does not take this kind of file.');
            return null;
        }
        if (kind === 'audio' && m.source === 'library') {
            item.volume = 0.35;
            item.fadeIn = 1;
            item.fadeOut = 2;
            const end = E.duration();
            if (end > 0 && item.out > end) item.out = Math.max(1, end); // music as long as the video
        }
        if (track && track.type === 'main') {
            item.fit = 'cover';
            item.zoom = 1;
            item.panX = 0.5;
            item.panY = 0.5;
            const at = opts.time !== undefined ? indexAt(track, opts.time) : track.items.length;
            E.change(() => track.items.splice(at, 0, item));
        } else {
            if (!track || track.type === 'overlay') asLayer(item, opts.at); // opts.at: where it was dropped on the picture
            item.start = Math.max(0, opts.time !== undefined ? opts.time : st.time);
            if (!track || track.type === 'overlay') fitPhotoIn(item);
            E.change(() => (track || freeOverlayTrack(item.start, R.len(item), false)).items.push(item));
            if (opts.time === undefined && (!track || track.type === 'overlay')) showLayer(item);
        }
        E.ensurePlayers();
        E.select(item.id);
        E.fit && E.fit(false);
        return item;
    };

    /**
     * An overlay track with nothing in [start, start+len): a "Text…" track for
     * texts, a picture track (not Stickers / Effects / Frames) for pictures and
     * videos. When all are busy a new one is made (call inside a change, so
     * undo covers it): a text track on top; a picture track above the other
     * pictures but under the texts, stickers, effects and frames (2026-12-18;
     * it used to go on top of everything).
     */
    function freeOverlayTrack(start, len, forText) {
        const end = start + len;
        const isText = (t) => t.name.indexOf('Text') === 0;
        const pool = st.p.tracks.filter((t) => t.type === 'overlay' && !t.locked && (forText ? isText(t) : rankOf(t) === 8));
        const free = pool.find((t) => !t.items.some((i) => i.start < end - 0.01 && R.end(i) > start + 0.01));
        if (free) return free;
        const track = { id: Studio.uid('t'), type: 'overlay', name: (forText ? 'Text ' : 'Overlay ') + (pool.length + 1), items: [] };
        if (forText) {
            st.p.tracks.unshift(track);
        } else {
            let at = st.p.tracks.findIndex((t) => rankOf(t) >= 8);
            if (at < 0) at = st.p.tracks.length;
            st.p.tracks.splice(at, 0, track);
        }
        return track;
    }

    function indexAt(track, time) {
        for (let i = 0; i < track.items.length; i++) {
            const it = track.items[i];
            if (time < it.start + R.len(it) / 2) return i;
        }
        return track.items.length;
    }

    /**
     * A text (trivia, title...) at the playhead. opts (the ready-made trivia):
     * { themeId, answer, revealAt, len, label }, all in the same undo step.
     */
    E.addText = function (variant, text, opts) {
        opts = opts || {};
        const theme = E.theme(opts.themeId || st.p.themeId);
        const portrait = st.p.height > st.p.width;
        const defaults = {
            trivia: { box: { x: 0.5, y: portrait ? 0.3 : 0.35, w: portrait ? 0.86 : 0.6 }, len: 6, enter: 'rise', enterDur: 0.9, exit: 'rise', exitDur: 0.7, sound: 'bubble', soundOut: true },
            title: { box: { x: 0.5, y: portrait ? 0.2 : 0.25, w: 0.88 }, len: 3, enter: 'zoom', exit: 'fade', sound: 'whoosh' },
            lower: { box: { x: portrait ? 0.45 : 0.32, y: portrait ? 0.78 : 0.82, w: portrait ? 0.78 : 0.5 }, len: 5, enter: 'slide-right', exit: 'slide-left', sound: 'none' },
            bubble: { box: { x: 0.5, y: 0.35, w: 0.7 }, len: 4, enter: 'pop', exit: 'pop', sound: 'pop' },
            caption: { box: { x: 0.5, y: portrait ? 0.72 : 0.85, w: 0.86 }, len: 3, enter: 'fade', exit: 'fade', sound: 'none' },
            plain: { box: { x: 0.5, y: 0.5, w: 0.8 }, len: 3, enter: 'fade', exit: 'fade', sound: 'none' },
        }[variant] || {};
        const item = {
            id: Studio.uid(), type: 'text', start: st.time, in: 0, out: opts.len || defaults.len || 4, speed: 1,
            box: Object.assign({ rot: 0 }, defaults.box),
            enter: { type: defaults.enter || 'fade', dur: defaults.enterDur || 0.5 },
            exit: { type: defaults.exit || 'fade', dur: defaults.exitDur || 0.35 },
            sound: defaults.sound || 'none',
            soundOut: !!defaults.soundOut,
            text: {
                variant, themeId: theme.id, size: 1,
                label: opts.label ? opts.label : variant === 'trivia' ? theme.triviaLabel : variant === 'lower' ? (C.brandName || 'Your Name') : '',
                body: text || (variant === 'trivia' ? 'Type your trivia here. Wrap *a word* in stars to highlight it.' : variant === 'lower' ? 'Title or role' : 'Your text'),
            },
        };
        if (opts.answer) {
            item.text.answer = opts.answer;
            item.text.revealAt = opts.revealAt || 2.5;
        }
        E.change(() => freeOverlayTrack(item.start, R.len(item), true).items.push(item));
        E.select(item.id);
        return item;
    };

    /** What an effect layer does, in a few words: its effects, then its look. */
    E.fxName = function (item) {
        const names = Object.keys(item.fx || {}).filter((k) => R.FX && R.FX[k] && Number(item.fx[k]) > 0).map((k) => R.FX[k].label);
        const look = item.look && item.look !== 'none' && R.LOOKS[item.look] ? R.LOOKS[item.look].label : '';
        return names.concat(look ? [look] : []).join(' + ') || 'Effect layer';
    };

    /**
     * Where the layers that cover the picture go, top first: texts, stickers,
     * effect layers, frames, then pictures and the video. A free track of the
     * kind ("Stickers", "Effects", "Frames") is used, else one is made in its
     * place (call inside a change, so undo covers it).
     */
    const LAYER_RANK = { Text: 0, Stickers: 1, Effects: 2, Frames: 3 };
    const rankOf = (t) => {
        if (t.type !== 'overlay') return 9;
        for (const k in LAYER_RANK) if (t.name.indexOf(k) === 0) return LAYER_RANK[k];
        return 8;
    };
    function layerTrack(kind, start, len) {
        const end = start + len;
        const busy = (t) => t.items.some((i) => i.start < end - 0.01 && R.end(i) > start + 0.01);
        const free = st.p.tracks.find((t) => t.type === 'overlay' && !t.locked && t.name.indexOf(kind) === 0 && !busy(t));
        if (free) return free;
        const n = st.p.tracks.filter((t) => t.name.indexOf(kind) === 0).length;
        const track = { id: Studio.uid('t'), type: 'overlay', name: kind + (n ? ' ' + (n + 1) : ''), items: [] };
        let at = st.p.tracks.findIndex((t) => rankOf(t) > LAYER_RANK[kind]);
        if (at < 0) at = st.p.tracks.length;
        st.p.tracks.splice(at, 0, track);
        return track;
    }
    E.layerTrack = layerTrack;

    /** From the playhead to the end of the video (at most `most` s; 5 s on an empty edit). */
    function spanAt(start, most) {
        const left = E.duration() - start;
        return left > 0.5 ? Math.min(most || Infinity, left) : 5;
    }

    /**
     * An effect layer at the playhead (to the end of the video, at most 5 s):
     * it changes everything under its track. It goes on an "Effects" track
     * under the text and sticker tracks, so those stay sharp.
     */
    E.addFxLayer = function (props, opts) {
        opts = opts || {};
        const start = opts.start !== undefined ? opts.start : st.time;
        const len = opts.len || spanAt(start, 5);
        const item = Object.assign({ id: Studio.uid(), type: 'fx', start, in: 0, out: len, speed: 1, fx: {}, fadeIn: 0.3, fadeOut: 0.3 }, props || {});
        E.change(() => {
            layerTrack('Effects', start, len).items.push(item);
            if (opts.select !== false) st.sel = item.id;
        });
        return item;
    };

    /** What a sticker is, in a few words. */
    E.stickerName = function (item) {
        const s = item.sticker || {};
        const def = (R.STICKERS || {})[s.key];
        if (!def) return 'Sticker';
        if (s.key === 'emoji') return 'Emoji ' + (s.text || '');
        return def.label + (def.text && s.text ? ': ' + s.text : '');
    };

    /**
     * A sticker at the playhead (4 s), in the middle of the picture, popping
     * in. spec: a key, or { key, text, colors }; opts: { start, len, box, enter, exit, select }.
     */
    E.addSticker = function (spec, opts) {
        opts = opts || {};
        const s = typeof spec === 'string' ? { key: spec } : Object.assign({}, spec);
        const def = (R.STICKERS || {})[s.key];
        if (!def) return null;
        const start = opts.start !== undefined ? opts.start : st.time;
        const len = opts.len || 4;
        const ar = def.ar || 1;
        const item = {
            id: Studio.uid(), type: 'sticker', start, in: 0, out: len, speed: 1,
            sticker: s,
            box: Object.assign({ x: 0.5, y: 0.45, w: ar >= 2 ? 0.56 : ar >= 1.4 ? 0.42 : 0.3, rot: 0 }, opts.box || {}),
            enter: opts.enter || { type: 'pop', dur: 0.45 },
            exit: opts.exit || { type: 'fade', dur: 0.35 },
            sound: 'none',
        };
        E.change(() => {
            layerTrack('Stickers', start, len).items.push(item);
            if (opts.select !== false) st.sel = item.id;
        });
        return item;
    };

    /** An animated frame over the picture, from the playhead to the end of the video. */
    E.addFrame = function (key, opts) {
        opts = opts || {};
        if (!(R.FRAMES || {})[key]) return null;
        const start = opts.start !== undefined ? opts.start : st.time;
        const len = opts.len || spanAt(start);
        const item = { id: Studio.uid(), type: 'frame', start, in: 0, out: len, speed: 1, frame: Object.assign({ key }, opts.frame || {}), opacity: 1, fadeIn: 0.4, fadeOut: 0.4 };
        E.change(() => {
            layerTrack('Frames', start, len).items.push(item);
            if (opts.select !== false) st.sel = item.id;
        });
        return item;
    };

    /**
     * The layers of an occasion (R.OCCASIONS), made but not yet on the edit:
     * { frame, fx, texts: [greeting, its second line], sticker } (any of them
     * null). Its frame and falling things span [0, whole]; its greeting and
     * first sticker sit at `at` for `glen` s. head / label: words to use
     * instead of the occasion's own. Also used for the panel's previews.
     */
    E.occasionItems = function (o, opts) {
        const portrait = opts.portrait;
        const at = opts.at, glen = opts.glen, whole = opts.whole;
        const quiet = o.tone === 'quiet';
        const brand = C.brandName || '';
        const themeId = opts.themeId || st.p.themeId;
        const out = { frame: null, fx: null, texts: [], sticker: null };
        if (o.frame && R.FRAMES[o.frame]) {
            out.frame = { id: Studio.uid(), type: 'frame', start: 0, in: 0, out: whole, speed: 1, frame: { key: o.frame }, opacity: 1, fadeIn: 0.4, fadeOut: 0.4 };
            if (o.frameColors) out.frame.frame.colors = o.frameColors.slice();
        }
        if (o.fx && Object.keys(o.fx).length) {
            out.fx = { id: Studio.uid(), type: 'fx', start: 0, in: 0, out: whole, speed: 1, fx: Object.assign({}, o.fx), fadeIn: 0.6, fadeOut: 0.6 };
        }
        const ta = Object.assign({ inDur: quiet ? 1.6 : 1.1, out: quiet ? 'letters-fade' : o.tone === 'proud' ? 'words-fade' : 'letters-rise', outDur: 0.6, speed: 1, amount: 1 }, o.tanim || {});
        out.texts.push({
            id: Studio.uid(), type: 'text', start: at, in: 0, out: glen, speed: 1,
            box: { x: 0.5, y: portrait ? 0.44 : 0.48, w: portrait ? 0.86 : 0.7, rot: 0 },
            enter: { type: 'none', dur: 0.5 }, exit: { type: 'none', dur: 0.4 }, sound: 'none', soundOut: false,
            text: {
                variant: 'title', themeId, size: 1,
                label: opts.label !== undefined ? opts.label : R.occasionText(o, o.label, null, brand),
                body: opts.head !== undefined ? opts.head : R.occasionText(o, o.head, null, brand),
            },
            tanim: ta,
        });
        if (o.sub) {
            out.texts.push({
                id: Studio.uid(), type: 'text', start: at + 0.6, in: 0, out: Math.max(1, glen - 0.6), speed: 1,
                box: { x: 0.5, y: portrait ? 0.6 : 0.68, w: portrait ? 0.8 : 0.6, rot: 0 },
                enter: { type: 'none', dur: 0.5 }, exit: { type: 'none', dur: 0.4 }, sound: 'none', soundOut: false,
                text: { variant: 'plain', themeId, size: 0.6, label: '', body: R.occasionText(o, o.sub, null, brand) },
                tanim: { in: 'letters-fade', inDur: 1.2, out: 'letters-fade', outDur: 0.5 },
            });
        }
        const first = (o.stickers || [])[0];
        if (first) {
            const s = typeof first === 'string' ? { key: first } : JSON.parse(JSON.stringify(first));
            if (s.text) s.text = R.occasionText(o, s.text, null, brand);
            const def = R.STICKERS[s.key];
            if (def) {
                const ar = def.ar || 1;
                // wide ones wider, tall ones no taller than a sixth of the picture (clear of the greeting)
                const aspect = opts.aspect || (portrait ? 9 / 16 : 16 / 9);
                const w = Math.min((portrait ? 0.24 : 0.15) * Math.max(1, Math.min(2.2, ar)), ((portrait ? 0.15 : 0.22) * ar) / aspect);
                out.sticker = {
                    id: Studio.uid(), type: 'sticker', start: at, in: 0, out: glen, speed: 1, sticker: s,
                    box: { x: 0.5, y: portrait ? 0.25 : 0.22, w, rot: 0 },
                    enter: { type: quiet ? 'fade' : 'pop', dur: quiet ? 0.8 : 0.5 }, exit: { type: 'fade', dur: 0.4 }, sound: 'none',
                };
                if (!quiet) out.sticker.loop = { type: 'float', speed: 1, amount: 0.6 };
            }
        }
        return out;
    };

    /**
     * An occasion on the edit in one go, undone in one go: its frame and
     * falling things over the whole video, its greeting (letters animated)
     * and first sticker at the playhead (or the start, when the playhead is
     * at the end). parts: { frame, fx, greeting, sticker, head, label }.
     */
    E.applyOccasion = function (key, parts) {
        const o = R.occasion(key);
        if (!o) return null;
        parts = Object.assign({ frame: true, fx: true, greeting: true, sticker: true }, parts || {});
        const at = st.time >= E.duration() - 0.5 ? 0 : st.time;
        const made = E.occasionItems(o, {
            portrait: st.p.height > st.p.width, aspect: st.p.width / st.p.height, at, glen: spanAt(at, 5), whole: Math.max(E.duration(), 5),
            head: parts.head, label: parts.label,
        });
        const added = [];
        E.change(() => {
            if (parts.frame && made.frame) {
                layerTrack('Frames', 0, R.len(made.frame)).items.push(made.frame);
                added.push(made.frame);
            }
            if (parts.fx && made.fx) {
                layerTrack('Effects', 0, R.len(made.fx)).items.push(made.fx);
                added.push(made.fx);
            }
            if (parts.greeting) {
                for (const tx of made.texts) {
                    layerTrack('Text', tx.start, R.len(tx)).items.push(tx);
                    added.push(tx);
                }
            }
            if (parts.sticker && made.sticker) {
                layerTrack('Stickers', made.sticker.start, R.len(made.sticker)).items.push(made.sticker);
                added.push(made.sticker);
            }
            const text = added.find((i) => i.type === 'text');
            st.sel = text ? text.id : added.length ? added[0].id : st.sel;
        });
        return added;
    };

    E.addSfx = function (name) {
        const track = st.p.tracks.find((t) => t.type === 'audio' && t.name.indexOf('Voice') === 0) || st.p.tracks.filter((t) => t.type === 'audio').pop();
        if (!track) return;
        const item = { id: Studio.uid(), type: 'sfx', sfx: name, start: st.time, in: 0, out: Studio.SFX[name].seconds, speed: 1, volume: 0.9 };
        E.change(() => track.items.push(item));
        E.select(item.id);
        playSfx(name, 0.9);
    };

    /** Cuts the selected clip (or the main clip under the playhead) at the playhead. */
    E.split = function () {
        let found = E.selected();
        if (!found || !R.isActive(found.item, st.time)) {
            const main = E.mainTrack();
            const item = main.items.find((i) => R.isActive(i, st.time));
            found = item ? { item, track: main } : null;
        }
        if (!found) {
            Studio.toast('info', 'Put the playhead over a clip to cut it there.');
            return;
        }
        const { item, track } = found;
        const local = st.time - item.start;
        if (local < 0.05 || R.len(item) - local < 0.05) return;
        E.change(() => {
            const b = JSON.parse(JSON.stringify(item));
            b.id = Studio.uid();
            if (item.type === 'video' || item.type === 'audio') {
                const cut = item.in + local * (item.speed || 1);
                item.out = cut;
                b.in = cut;
            } else {
                const total = item.out - item.in;
                item.out = item.in + local;
                b.in = 0;
                b.out = total - local;
            }
            b.start = st.time;
            // a sticker's or frame's own motion carries on from where the cut is
            if (b.type === 'sticker' && b.sticker) b.sticker.t0 = (Number(item.sticker.t0) || 0) + local;
            if (b.type === 'frame' && b.frame) b.frame.t0 = (Number(item.frame.t0) || 0) + local;
            // the cut point is not a new entrance or exit, nor a transition
            if (item.exit) item.exit = Object.assign({}, item.exit, { type: track.type === 'main' ? 'none' : item.exit.type });
            if (b.enter && track.type === 'main') b.enter = { type: 'none', dur: 0 };
            delete b.trans;
            if (item.type === 'audio' || item.type === 'video') {
                b.fadeIn = 0;
                item.fadeOut = 0;
            }
            track.items.splice(track.items.indexOf(item) + 1, 0, b);
            st.sel = b.id;
        });
        E.ensurePlayers();
    };

    E.remove = function (id) {
        const found = E.find(id || st.sel);
        if (!found) return;
        E.change(() => {
            found.track.items.splice(found.track.items.indexOf(found.item), 1);
            if (st.sel === found.item.id) st.sel = null;
        });
        E.ensurePlayers();
    };

    E.duplicate = function () {
        const found = E.selected();
        if (!found) return;
        const { item, track } = found;
        const copy = JSON.parse(JSON.stringify(item));
        copy.id = Studio.uid();
        E.change(() => {
            if (track.type === 'main') {
                track.items.splice(track.items.indexOf(item) + 1, 0, copy);
            } else {
                copy.start = R.end(item);
                track.items.push(copy);
            }
            st.sel = copy.id;
        });
        E.ensurePlayers();
    };

    // ------------------------------------------------------------------
    // Layers (2026-12-18): a photo or video moves between the main video and
    // a layer on top of it, and a layer goes up or down past the ones it covers.
    // ------------------------------------------------------------------

    const isPicture = (item) => item.type === 'video' || item.type === 'image';
    const overlaps = (a, b) => a.start < R.end(b) - 0.01 && R.end(a) > b.start + 0.01;
    const mainEnd = () => {
        const main = E.mainTrack();
        return main && main.items.length ? R.end(main.items[main.items.length - 1]) : 0;
    };

    /** A clip from the main video made a layer (call inside a change): a box in the frame, it pops in. */
    function asLayer(item, at) {
        const clamp = (v, d) => (Number.isFinite(v) ? Math.max(0, Math.min(1, v)) : d);
        item.box = { x: clamp(at && at.x, 0.5), y: clamp(at && at.y, 0.45), w: item.type === 'video' ? 0.55 : 0.5, rot: Number(item.rot) || 0 };
        ['rot', 'fit', 'zoom', 'panX', 'panY', 'trans'].forEach((k) => delete item[k]);
        if (!item.enter || !item.enter.type || item.enter.type === 'none') item.enter = { type: 'pop', dur: 0.45 };
        if (!item.exit || !item.exit.type || item.exit.type === 'none') item.exit = { type: 'fade', dur: 0.3 };
        if (item.radius === undefined) item.radius = 0.06;
        if (item.shadow === undefined) item.shadow = true;
    }

    /** A layer made a clip of the main video (call inside a change): it fills the frame again. */
    function asMain(item) {
        const rot = item.box ? E.normDeg(item.box.rot) : 0;
        ['box', 'radius', 'shadow', 'border', 'opacity', 'outline', 'sound', 'soundOut', 'soundVolume'].forEach((k) => delete item[k]);
        Object.assign(item, { fit: 'cover', zoom: 1, panX: 0.5, panY: 0.5, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 } });
        if (rot) item.rot = rot;
    }

    /**
     * Moves a main clip onto a layer over the video (call inside a change).
     * opts: { time, track, at: {x, y} }. Without a time it goes in at the
     * playhead, kept over the video when the playhead is past its end.
     */
    function mainToLayer(item, opts) {
        opts = opts || {};
        const main = E.mainTrack();
        main.items.splice(main.items.indexOf(item), 1);
        if (main.items[0]) delete main.items[0].trans;
        packMain();
        const len = R.len(item);
        let start = opts.time !== undefined ? opts.time : st.time;
        const end = mainEnd();
        if (opts.time === undefined && end > 0 && start > end - 0.05) start = Math.max(0, end - len);
        item.start = Math.max(0, start);
        if (opts.time === undefined) fitPhotoIn(item);
        asLayer(item, opts.at);
        (opts.track || freeOverlayTrack(item.start, R.len(item), false)).items.push(item);
        st.sel = item.id;
    }

    /**
     * The playhead just past a new layer's entrance when it stands in it: a
     * layer pops in from nothing at its start, so there it would not show yet.
     */
    function showLayer(item) {
        const inEnd = item.start + (item.enter && item.enter.type && item.enter.type !== 'none' ? Number(item.enter.dur) || 0 : 0);
        if (st.time >= item.start - 0.01 && st.time < inEnd + 0.05) E.setTime(Math.min(R.end(item) - 0.05, inEnd + 0.05));
    }

    /** A photo layer that would run past the end of the video ends with it (at least 1 s), so the video does not get longer. */
    function fitPhotoIn(item) {
        const end = mainEnd();
        if (item.type !== 'image' || end <= 0) return;
        const left = end - item.start;
        if (left >= 1 && R.len(item) > left) item.out = item.in + left;
    }

    /** Moves a layer into the main video, between the clips at `time` (default: where it starts). */
    function layerToMain(item, track, time) {
        track.items.splice(track.items.indexOf(item), 1);
        const main = E.mainTrack();
        const at = indexAt(main, time !== undefined ? time : item.start);
        asMain(item);
        main.items.splice(at, 0, item);
        packMain();
        st.sel = item.id;
    }
    E.mainToLayer = mainToLayer;
    E.layerToMain = layerToMain;

    /** "Put it on top of the video": the selected main photo or video becomes a layer. */
    E.toLayer = function (id) {
        const found = E.find(id || st.sel);
        if (!found || found.track.type !== 'main' || !isPicture(found.item)) return null;
        if (found.track.locked) {
            Studio.toast('info', 'The main video track is locked. Unlock it first.');
            return null;
        }
        E.change(() => mainToLayer(found.item));
        E.ensurePlayers();
        showLayer(found.item);
        return found.item;
    };

    /** "Make it a main clip": a photo or video layer goes back into the main video. */
    E.toMain = function (id) {
        const found = E.find(id || st.sel);
        const main = E.mainTrack();
        if (!found || found.track.type !== 'overlay' || !isPicture(found.item) || !main) return null;
        if (found.track.locked || main.locked) {
            Studio.toast('info', 'Unlock the track first.');
            return null;
        }
        E.change(() => layerToMain(found.item, found.track));
        E.ensurePlayers();
        return found.item;
    };

    /** The kind of track a layer belongs on: texts, stickers, effects and frames keep their own. */
    function layerKind(item) {
        return { text: 'Text', sticker: 'Stickers', fx: 'Effects', frame: 'Frames' }[item.type] || 'Overlay';
    }
    const ofKind = (t, kind) => (kind === 'Overlay' ? rankOf(t) === 8 : t.name.indexOf(kind) === 0);

    /**
     * The nearest track above (dir -1) or below (dir 1) with a layer showing at
     * the same time as this one, or -1 when there is none: it is already on
     * top, or right over the video.
     */
    function coveringTrack(item, track, dir) {
        const tracks = st.p.tracks;
        for (let i = tracks.indexOf(track) + dir; i >= 0 && i < tracks.length; i += dir) {
            const t = tracks[i];
            if (t.type === 'main') return -1;
            if (t.type !== 'overlay') continue;
            if (t.items.some((o) => o !== item && overlaps(o, item))) return i;
        }
        return -1;
    }

    /** Whether the layer can go up / down (for the buttons). */
    E.layerMoves = function (id) {
        const found = E.find(id || st.sel);
        if (!found || found.track.type !== 'overlay') return { up: false, down: false };
        return { up: coveringTrack(found.item, found.track, -1) >= 0, down: coveringTrack(found.item, found.track, 1) >= 0 };
    };

    /**
     * Brings a layer forward (dir -1) or sends it back (dir 1), past the next
     * layer it overlaps: onto the free track of its kind just past that one,
     * else onto a new track made there. A track it leaves empty goes, unless
     * it is one of the starting ones.
     */
    E.layerStep = function (dir, id) {
        const found = E.find(id || st.sel);
        if (!found || found.track.type !== 'overlay') return false;
        if (found.track.locked) {
            Studio.toast('info', 'This track is locked. Unlock it first.');
            return false;
        }
        const { item, track } = found;
        const k = coveringTrack(item, track, dir);
        if (k < 0) {
            Studio.toast('info', dir < 0 ? 'It is already on top of everything it overlaps.' : 'It is already right over the video.');
            return false;
        }
        const kind = layerKind(item);
        E.change(() => {
            const tracks = st.p.tracks;
            track.items.splice(track.items.indexOf(item), 1);
            const next = tracks[k + dir];
            let dest = next && next !== track && next.type === 'overlay' && !next.locked && ofKind(next, kind) && !next.items.some((o) => overlaps(o, item)) ? next : null;
            if (!dest) {
                const n = tracks.filter((t) => t.name.indexOf(kind) === 0).length;
                dest = { id: Studio.uid('t'), type: 'overlay', name: kind + (n ? ' ' + (n + 1) : ''), items: [] };
                tracks.splice(dir < 0 ? k : k + 1, 0, dest);
            }
            dest.items.push(item);
            if (!track.items.length && track.id !== 't_text' && track.id !== 't_over') tracks.splice(tracks.indexOf(track), 1);
            st.sel = item.id;
        });
        return true;
    };

    E.addTrack = function (type) {
        const n = st.p.tracks.filter((t) => t.type === type).length + 1;
        const track = { id: Studio.uid('t'), type, name: (type === 'audio' ? 'Audio ' : 'Overlay ') + n, items: [] };
        E.change(() => {
            if (type === 'audio') st.p.tracks.push(track);
            else st.p.tracks.unshift(track);
        });
    };

    E.removeTrack = async function (id) {
        const track = st.p.tracks.find((t) => t.id === id);
        if (!track || track.type === 'main') return;
        if (track.items.length && !(await Studio.confirm('Its ' + track.items.length + ' clip' + (track.items.length > 1 ? 's go' : ' goes') + ' with it.', { title: 'Remove "' + track.name + '"?', ok: 'Remove', danger: true }))) return;
        if (!st.p.tracks.includes(track)) return;
        E.change(() => st.p.tracks.splice(st.p.tracks.indexOf(track), 1));
        E.ensurePlayers();
    };

    /** Everything after the platform's limit is cut away. */
    E.trimTo = function (limit) {
        if (!(limit > 0) || E.duration() <= limit) return;
        E.change(() => {
            for (const track of st.p.tracks) {
                track.items = track.items.filter((item) => item.start < limit - 0.05);
                for (const item of track.items) {
                    const over = R.end(item) - limit;
                    if (over > 0) item.out -= over * (item.speed || 1);
                }
            }
        });
        E.ensurePlayers();
        if (st.time > limit) E.setTime(limit);
    };

    // ------------------------------------------------------------------
    // Timeline
    // ------------------------------------------------------------------

    let tl;

    function rowHeight(track) {
        return track.type === 'main' ? 70 : track.type === 'audio' ? 52 : 46;
    }

    function laneWidth() {
        const visible = tl ? tl.clientWidth - HEAD_W : 800;
        return Math.max(visible, (E.duration() + 8) * st.zoom);
    }

    E.renderTimeline = function () {
        if (!tl) return;
        const width = laneWidth();
        const scrollLeft = tl.scrollLeft, scrollTop = tl.scrollTop;
        const limit = E.maxSeconds();
        let html = '<div class="se-tl-inner" style="width:' + (width + HEAD_W) + 'px">';
        html += '<div class="se-tl-row se-tl-ruler-row"><div class="se-tl-head se-tl-corner"><span>' + Studio.esc(Studio.time(E.duration(), true)) + '</span></div>'
            + '<div class="se-tl-lane se-ruler" style="width:' + width + 'px"><canvas id="seRuler" height="26"></canvas>'
            + (limit ? '<div class="se-limit" style="left:' + (limit * st.zoom) + 'px" title="This platform\'s limit: ' + Studio.time(limit) + '"></div>' : '')
            + '</div></div>';
        for (const track of st.p.tracks) {
            const h = rowHeight(track);
            const icon = track.type === 'main' ? 'bx-movie' : track.type === 'audio' ? 'bx-music' : (track.name.indexOf('Text') === 0 ? 'bx-text' : 'bx-layer');
            html += '<div class="se-tl-row" data-track="' + track.id + '" style="height:' + h + 'px">'
                + '<div class="se-tl-head"><i class="bx ' + icon + '"></i><span class="nm" title="Double-click to rename">' + Studio.esc(track.name) + '</span>'
                + '<button type="button" class="tb' + (track.muted ? ' on' : '') + '" data-tact="mute" title="' + (track.muted ? 'Unmute' : 'Mute') + '"><i class="bx ' + (track.muted ? 'bx-volume-mute' : 'bx-volume-full') + '"></i></button>'
                + (track.type !== 'audio' ? '<button type="button" class="tb' + (track.hidden ? ' on' : '') + '" data-tact="hide" title="' + (track.hidden ? 'Show' : 'Hide') + '"><i class="bx ' + (track.hidden ? 'bx-hide' : 'bx-show') + '"></i></button>' : '')
                + '<button type="button" class="tb' + (track.locked ? ' on' : '') + '" data-tact="lock" title="' + (track.locked ? 'Unlock' : 'Lock') + '"><i class="bx ' + (track.locked ? 'bx-lock' : 'bx-lock-open') + '"></i></button>'
                + (track.type !== 'main' ? '<button type="button" class="tb" data-tact="remove" title="Remove track"><i class="bx bx-x"></i></button>' : '')
                + '</div><div class="se-tl-lane' + (track.hidden ? ' is-hidden' : '') + '" style="width:' + width + 'px">';
            for (const item of track.items) html += clipHtml(item, track, h);
            if (!track.items.length) {
                html += '<div class="se-tl-empty">' + (track.type === 'main' ? 'Drop videos and photos here — they play one after another' : track.type === 'audio' ? 'Drop music, a voiceover or a sound here' : track.name.indexOf('Text') === 0 ? 'Texts go here, on top of the video' : 'Layers on top of the video: drop a photo or video here, or drag a clip up from the main video') + '</div>';
            }
            html += '</div></div>';
        }
        html += '<div class="se-playhead" id="sePlayhead"><b></b></div></div>';
        tl.innerHTML = html;
        tl.scrollLeft = scrollLeft;
        tl.scrollTop = scrollTop;
        drawRuler();
        E.renderPlayhead();
        drawWaves();
        loadThumbs();
    };

    function clipHtml(item, track, h) {
        const left = item.start * st.zoom;
        const w = Math.max(6, R.len(item) * st.zoom);
        const m = item.mediaId ? E.media.get(Number(item.mediaId)) : null;
        let label = '', cls = 'se-clip k-' + item.type;
        if (item.type === 'text') {
            label = '<i class="bx bx-text"></i> ' + Studio.esc((item.text && (item.text.body || item.text.label)) || 'Text');
        } else if (item.type === 'fx') {
            label = '<i class="bx bx-meteor"></i> ' + Studio.esc(E.fxName(item));
        } else if (item.type === 'sticker') {
            label = '<i class="bx bx-sticker"></i> ' + Studio.esc(E.stickerName(item));
        } else if (item.type === 'frame') {
            label = '<i class="bx bx-border-outer"></i> ' + Studio.esc(((R.FRAMES || {})[(item.frame || {}).key] || {}).label || 'Frame');
        } else if (item.type === 'sfx') {
            label = '<i class="bx bx-bell"></i> ' + Studio.esc((Studio.SFX[item.sfx] || {}).label || item.sfx);
        } else {
            label = '<i class="bx ' + (item.type === 'video' ? 'bx-video' : item.type === 'image' ? 'bx-image' : 'bx-music') + '"></i> ' + Studio.esc(m ? m.name : 'Missing file');
        }
        if (item.speed && item.speed !== 1) label += ' <em>' + item.speed + '×</em>';
        if (item.muted) label += ' <em><i class="bx bx-volume-mute"></i></em>';
        if (st.sel === item.id) cls += ' is-sel';
        if (track.locked) cls += ' is-locked';
        const thumb = m && m.thumb && (item.type === 'video' || item.type === 'image') ? ' data-thumb="' + Studio.esc(m.thumb) + '"' : '';
        const wave = (item.type === 'audio' || (item.type === 'video' && track.type === 'main')) ? '<canvas class="wave" data-wave="' + item.id + '"></canvas>' : '';
        // a transition from the clip before: a mark on the cut, as wide as it lasts
        const tr = track.type === 'main' && track.items.indexOf(item) > 0 && item.trans && item.trans.type && item.trans.type !== 'none' && R.TRANSITIONS && R.TRANSITIONS[item.trans.type]
            ? '<span class="trn" style="width:' + Math.max(14, Math.min(R.len(item) * 0.9, Number(item.trans.dur) || 0) * st.zoom) + 'px" title="Transition: ' + Studio.esc(R.TRANSITIONS[item.trans.type].label) + '"><i class="bx bx-transfer-alt"></i></span>' : '';
        return '<div class="' + cls + '" data-item="' + item.id + '" style="left:' + left + 'px;width:' + w + 'px"' + thumb + '>'
            + '<div class="th"></div>' + wave + tr + '<div class="lbl">' + label + '</div>'
            + '<span class="hd l"></span><span class="hd r"></span></div>';
    }

    function loadThumbs() {
        tl.querySelectorAll('.se-clip[data-thumb]').forEach((el) => {
            el.querySelector('.th').style.backgroundImage = 'url("' + el.getAttribute('data-thumb').replace(/"/g, '%22') + '")';
        });
    }

    function drawRuler() {
        const c = document.getElementById('seRuler');
        if (!c) return;
        const width = laneWidth();
        const dpr = window.devicePixelRatio || 1;
        c.width = Math.min(32000, width * dpr);
        c.height = 26 * dpr;
        c.style.width = (c.width / dpr) + 'px';
        const g = c.getContext('2d');
        g.scale(dpr, dpr);
        const styles = getComputedStyle(tl);
        g.strokeStyle = styles.getPropertyValue('--se-line') || '#555';
        g.fillStyle = styles.getPropertyValue('--se-muted') || '#999';
        g.font = '10px system-ui, sans-serif';
        const steps = [0.1, 0.25, 0.5, 1, 2, 5, 10, 15, 30, 60, 120, 300];
        const major = steps.find((s) => s * st.zoom >= 70) || 300;
        const minor = steps.slice().reverse().find((s) => s < major && s * st.zoom >= 9) || major;
        const end = width / st.zoom;
        g.beginPath();
        for (let t = 0; t <= end; t += minor) {
            const x = Math.round(t * st.zoom) + 0.5;
            const isMajor = Math.abs(t / major - Math.round(t / major)) < 1e-6;
            g.moveTo(x, isMajor ? 10 : 18);
            g.lineTo(x, 26);
            if (isMajor) g.fillText(Studio.time(t) + (major < 1 ? '.' + Math.round((t % 1) * 10) : ''), x + 3, 9);
        }
        g.stroke();
    }

    function drawWaves() {
        tl.querySelectorAll('canvas.wave').forEach((c) => {
            const found = E.find(c.getAttribute('data-wave'));
            if (!found) return;
            const item = found.item;
            E.peaks(item.mediaId).then((data) => {
                if (!data || !c.isConnected) return;
                const w = Math.min(8000, Math.max(4, Math.round(R.len(item) * st.zoom)));
                const h = c.clientHeight || 24;
                c.width = w;
                c.height = h;
                const g = c.getContext('2d');
                g.fillStyle = 'rgba(255,255,255,.55)';
                const n = data.peaks.length;
                const vol = item.muted ? 0 : (item.volume === undefined ? 1 : Number(item.volume));
                for (let x = 0; x < w; x++) {
                    const srcT = item.in + (x / st.zoom) * (item.speed || 1);
                    const v = data.peaks[Math.min(n - 1, Math.floor(srcT / data.duration * n))] || 0;
                    const bh = Math.max(1, v * h * Math.min(1.5, vol));
                    g.fillRect(x, (h - bh) / 2, 1, bh);
                }
            });
        });
    }

    E.renderPlayhead = function () {
        const ph = document.getElementById('sePlayhead');
        if (!ph) return;
        ph.style.left = (HEAD_W + st.time * st.zoom) + 'px';
        if (st.playing && tl) {
            const x = st.time * st.zoom;
            const view = tl.clientWidth - HEAD_W;
            if (x - tl.scrollLeft > view - 40 || x < tl.scrollLeft) tl.scrollLeft = Math.max(0, x - 80);
        }
    };

    E.setZoom = function (z, anchorTime) {
        const old = st.zoom;
        st.zoom = clamp(z, 4, 600);
        const anchor = anchorTime === undefined ? st.time : anchorTime;
        const viewX = anchor * old - tl.scrollLeft;
        E.renderTimeline();
        tl.scrollLeft = Math.max(0, anchor * st.zoom - viewX);
        const zr = document.getElementById('seZoom');
        if (zr) zr.value = Math.round(Math.log(st.zoom) * 100);
    };

    /** Zoom so the whole edit fits. */
    E.fit = function (always) {
        if (!tl) return;
        const d = E.duration();
        const view = tl.clientWidth - HEAD_W - 30;
        if (d <= 0) return;
        const z = clamp(view / d, 4, 300);
        if (always || d * st.zoom > view || d * st.zoom < view * 0.3) E.setZoom(z, 0);
    };

    function timeAt(e) {
        const r = tl.getBoundingClientRect();
        return Math.max(0, (e.clientX - r.left + tl.scrollLeft - HEAD_W) / st.zoom);
    }

    function snapPoints(exceptId) {
        const pts = [0, st.time];
        for (const track of st.p.tracks) {
            for (const it of track.items) {
                if (it.id === exceptId) continue;
                pts.push(it.start, R.end(it));
            }
        }
        const lim = E.maxSeconds();
        if (lim) pts.push(lim);
        return pts;
    }

    function snapTime(t, exceptId, ev) {
        if (!st.snap || (ev && ev.altKey)) return { t, hit: null };
        const tol = 8 / st.zoom;
        let best = null;
        for (const p of snapPoints(exceptId)) {
            if (Math.abs(p - t) <= tol && (best === null || Math.abs(p - t) < Math.abs(best - t))) best = p;
        }
        return best === null ? { t, hit: null } : { t: best, hit: best };
    }

    function showSnap(t) {
        let g = document.getElementById('seSnapGuide');
        if (t === null) {
            if (g) g.remove();
            return;
        }
        if (!g) {
            g = document.createElement('div');
            g.id = 'seSnapGuide';
            g.className = 'se-snap';
            tl.querySelector('.se-tl-inner').appendChild(g);
        }
        g.style.left = (HEAD_W + t * st.zoom) + 'px';
    }

    function trackAtPoint(e) {
        const el = document.elementFromPoint(e.clientX, e.clientY);
        const row = el && el.closest('.se-tl-row[data-track]');
        return row ? st.p.tracks.find((t) => t.id === row.getAttribute('data-track')) : null;
    }

    function initTimeline() {
        tl = document.getElementById('seTl');

        tl.addEventListener('pointerdown', (e) => {
            if (e.button !== 0) return;
            const head = e.target.closest('.se-tl-head');
            if (head) return;
            const clipEl = e.target.closest('.se-clip');
            const ruler = e.target.closest('.se-ruler');
            if (ruler || (!clipEl && e.target.closest('.se-tl-lane'))) {
                if (!ruler) E.select(null);
                scrub(e);
                return;
            }
            if (clipEl) clipDrag(e, clipEl);
        });

        tl.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-tact]');
            if (!btn) return;
            const track = st.p.tracks.find((t) => t.id === btn.closest('[data-track]').getAttribute('data-track'));
            const act = btn.getAttribute('data-tact');
            if (act === 'remove') return E.removeTrack(track.id);
            E.change(() => {
                if (act === 'mute') track.muted = !track.muted;
                if (act === 'hide') track.hidden = !track.hidden;
                if (act === 'lock') track.locked = !track.locked;
            });
        });

        tl.addEventListener('dblclick', async (e) => {
            const nm = e.target.closest('.se-tl-head .nm');
            if (!nm) return;
            const track = st.p.tracks.find((t) => t.id === nm.closest('[data-track]').getAttribute('data-track'));
            if (!track) return;
            const name = await Studio.ask('', { title: 'Track name', value: track.name, ok: 'Rename', maxlength: 40 });
            if (name && name.trim()) E.change(() => (track.name = name.trim().slice(0, 40)));
        });

        tl.addEventListener('wheel', (e) => {
            if (e.ctrlKey || e.metaKey) {
                e.preventDefault();
                E.setZoom(st.zoom * (e.deltaY < 0 ? 1.15 : 1 / 1.15), timeAt(e));
            }
        }, { passive: false });

        // Files dragged in from the media panel.
        tl.addEventListener('dragover', (e) => {
            if (!e.dataTransfer.types.includes('text/studio-media')) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
            tl.querySelectorAll('.se-tl-row.is-drop').forEach((r) => r.classList.remove('is-drop'));
            const row = e.target.closest('.se-tl-row[data-track]');
            if (row) row.classList.add('is-drop');
        });
        tl.addEventListener('dragleave', (e) => {
            if (!tl.contains(e.relatedTarget)) tl.querySelectorAll('.se-tl-row.is-drop').forEach((r) => r.classList.remove('is-drop'));
        });
        tl.addEventListener('drop', (e) => {
            const id = e.dataTransfer.getData('text/studio-media');
            if (!id) return;
            e.preventDefault();
            const track = trackAtPoint(e);
            const m = E.media.get(Number(id));
            let target = track;
            if (m && track) {
                const probe = { type: m.kind };
                if (!E.accepts(track, probe)) target = null;
            }
            E.addMedia(Number(id), { trackId: target ? target.id : undefined, time: snapTime(timeAt(e)).t, overlay: target && target.type === 'overlay' });
        });

        window.addEventListener('resize', () => {
            E.fitStage();
            E.renderTimeline();
        });
    }

    function scrub(e) {
        tl.setPointerCapture(e.pointerId);
        const go = (ev) => E.setTime(snapTime(timeAt(ev), null, ev).t);
        go(e);
        const up = () => {
            tl.removeEventListener('pointermove', go);
            tl.removeEventListener('pointerup', up);
        };
        tl.addEventListener('pointermove', go);
        tl.addEventListener('pointerup', up);
    }

    function clipDrag(e, clipEl) {
        const id = clipEl.getAttribute('data-item');
        const found = E.find(id);
        if (!found) return;
        E.select(id);
        // selecting draws the timeline again: move the clip that is on screen now
        clipEl = tl.querySelector('.se-clip[data-item="' + id + '"]') || clipEl;
        if (found.track.locked) return;
        e.preventDefault();
        const { item } = found;
        let track = found.track;
        const handle = e.target.closest('.hd');
        const mode = handle ? (handle.classList.contains('l') ? 'left' : 'right') : 'move';
        const t0 = timeAt(e);
        const orig = { start: item.start, in: item.in, out: item.out };
        const srcLen = mediaLen(item);
        let moved = false;
        // 2026-12-18: a main photo / video dragged up onto a layer track goes on top of the
        // video there; a photo / video layer dragged down onto the main track joins the video
        let swapTo = null;
        const rowOf = (t) => tl.querySelector('.se-tl-row[data-track="' + t.id + '"]');
        const rowTop = (t) => (rowOf(t) ? rowOf(t).offsetTop : 0);
        const markSwap = (to) => {
            if (swapTo === to) return;
            swapTo = to;
            tl.querySelectorAll('.se-tl-row.is-drop').forEach((r) => r.classList.remove('is-drop'));
            if (to && rowOf(to)) rowOf(to).classList.add('is-drop');
            // the timeline is drawn again while a layer moves: find its clip each time
            const el = tl.querySelector('.se-clip[data-item="' + item.id + '"]');
            if (el) el.classList.toggle('is-swap', !!to);
        };
        tl.setPointerCapture(e.pointerId);
        E.begin();

        const move = (ev) => {
            const dt = timeAt(ev) - t0;
            if (!moved && Math.abs(dt * st.zoom) < 3 && !(mode === 'move' && isPicture(item) && trackAtPoint(ev) !== track)) return;
            moved = true;
            const speed = item.speed || 1;
            const isMedia = item.type === 'video' || item.type === 'audio';
            if (mode === 'move') {
                const over = trackAtPoint(ev);
                if (track.type === 'main') {
                    markSwap(isPicture(item) && over && over.type === 'overlay' && !over.locked ? over : null);
                    clipEl.style.transform = 'translate(' + (dt * st.zoom) + 'px, ' + (swapTo ? (rowTop(swapTo) - rowTop(track)) : 0) + 'px)';
                    clipEl.classList.add('is-drag');
                    return;
                }
                const main = E.mainTrack();
                markSwap(isPicture(item) && over === main && !main.locked ? main : null);
                if (swapTo) return;
                if (over && over !== track && over.type !== 'main' && E.accepts(over, item) && !over.locked) {
                    track.items.splice(track.items.indexOf(item), 1);
                    over.items.push(item);
                    track = over;
                }
                let start = Math.max(0, orig.start + dt);
                const s1 = snapTime(start, item.id, ev);
                const s2 = snapTime(start + R.len(item), item.id, ev);
                if (s1.hit !== null) start = s1.t;
                else if (s2.hit !== null) start = s2.t - R.len(item);
                item.start = Math.max(0, start);
                showSnap(s1.hit !== null ? s1.hit : s2.hit);
            } else if (mode === 'right') {
                let end = snapTime(orig.start + (orig.out - orig.in) / speed + dt, item.id, ev);
                showSnap(end.hit);
                let out = orig.in + (end.t - orig.start) * speed;
                if (isMedia && srcLen) out = Math.min(out, srcLen);
                item.out = Math.max(orig.in + MIN_LEN * speed, out);
            } else {
                let start = snapTime(orig.start + dt, item.id, ev);
                showSnap(start.hit);
                let d = start.t - orig.start;
                if (isMedia) {
                    d = Math.max(d, -orig.in / speed);
                    let inn = orig.in + d * speed;
                    inn = Math.min(inn, orig.out - MIN_LEN * speed);
                    item.in = Math.max(0, inn);
                    if (track.type !== 'main') item.start = orig.start + (item.in - orig.in) / speed;
                } else {
                    d = Math.min(d, (orig.out - orig.in) - MIN_LEN);
                    if (track.type !== 'main') {
                        d = Math.max(d, -orig.start);
                        item.start = orig.start + d;
                    }
                    item.out = orig.out - d;
                    item.in = 0;
                }
            }
            if (track.type === 'main') packMain();
            E.renderTimeline();
            E.syncPlayers(false);
            E.requestRender();
        };
        const up = (ev) => {
            tl.removeEventListener('pointermove', move);
            tl.removeEventListener('pointerup', up);
            tl.removeEventListener('pointercancel', up);
            showSnap(null);
            const to = swapTo;
            markSwap(null);
            if (to && ev.type === 'pointerup') {
                if (to.type === 'overlay') {
                    const s = snapTime(Math.max(0, orig.start + (timeAt(ev) - t0)), item.id, ev);
                    mainToLayer(item, { track: to, time: Math.max(0, s.t) });
                    Studio.toast('success', 'On top of the video now, from ' + Studio.time(item.start) + '. Move and resize it on the picture.');
                } else {
                    layerToMain(item, track, timeAt(ev));
                    Studio.toast('success', 'Part of the main video now: it fills the frame.');
                }
                E.commit();
                E.ensurePlayers();
                return;
            }
            if (mode === 'move' && track.type === 'main' && moved) {
                const main = track;
                const dropT = timeAt(ev);
                main.items.splice(main.items.indexOf(item), 1);
                let at = main.items.length;
                for (let i = 0; i < main.items.length; i++) {
                    if (dropT < main.items[i].start + R.len(main.items[i]) / 2) {
                        at = i;
                        break;
                    }
                }
                packMain();
                main.items.splice(at, 0, item);
            }
            E.commit();
        };
        tl.addEventListener('pointermove', move);
        tl.addEventListener('pointerup', up);
        tl.addEventListener('pointercancel', up);
    }

    // ------------------------------------------------------------------
    // Top bar and transport
    // ------------------------------------------------------------------

    E.renderTop = function () {
        const len = document.getElementById('seLen');
        if (len) {
            const d = E.duration();
            const lim = E.maxSeconds();
            const over = lim && d > lim + 0.05;
            len.className = 'se-len' + (over ? ' over' : '');
            len.innerHTML = '<i class="bx bx-time-five"></i> ' + Studio.time(d, true)
                + (lim ? ' <span>/ ' + Studio.time(lim) + ' max</span>' : '')
                + (over ? ' <button type="button" class="btn btn-sm btn-warning py-0 ms-1" id="seTrimLimit">Trim to ' + Studio.time(lim) + '</button>' : '');
            const btn = document.getElementById('seTrimLimit');
            if (btn) btn.onclick = () => E.trimTo(lim);
        }
        const u = document.getElementById('seUndo'), r = document.getElementById('seRedo');
        if (u) u.disabled = !st.undo.length;
        if (r) r.disabled = !st.redo.length;
    };

    E.renderTransport = function () {
        // Runs every frame while playing: change the icon only when it
        // changes. Rewriting the button each frame swapped the icon between
        // mouse down and up, so a click (on Pause) never landed.
        const b = document.getElementById('sePlay');
        if (b) {
            const want = st.playing ? 'bx-pause' : 'bx-play';
            const icon = b.querySelector('i');
            if (!icon) b.innerHTML = '<i class="bx ' + want + '"></i>';
            else if (!icon.classList.contains(want)) icon.className = 'bx ' + want;
            const title = st.playing ? 'Pause (Space)' : 'Play (Space)';
            if (b.title !== title) b.title = title;
        }
        const tc = document.getElementById('seTimecode');
        if (tc) tc.textContent = Studio.time(st.time, true) + ' / ' + Studio.time(E.duration(), true);
    };

    // ------------------------------------------------------------------
    // Saving
    // ------------------------------------------------------------------

    let saveTimer = null;
    E.scheduleSave = function () {
        setSaveState('unsaved');
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => E.save(), 2500);
    };

    function setSaveState(state, text) {
        const el = document.getElementById('seSaveState');
        if (!el) return;
        const map = { unsaved: ['bx-pencil', 'Unsaved changes'], saving: ['bx-loader-alt bx-spin', 'Saving…'], saved: ['bx-check-circle', 'Saved'], error: ['bx-error-circle', text || 'Not saved'] };
        const [icon, label] = map[state];
        el.className = 'se-save is-' + state;
        el.innerHTML = '<i class="bx ' + icon + '"></i> ' + Studio.esc(label);
    }

    E.thumbnail = function () {
        try {
            return Studio.snapshot(canvas, canvas.width, canvas.height, 480);
        } catch (e) {
            return null;
        }
    };

    E.save = async function (opts) {
        opts = opts || {};
        clearTimeout(saveTimer);
        if (st.saving) {
            saveTimer = setTimeout(() => E.save(opts), 800);
            return;
        }
        if (!st.dirty && !opts.force) return;
        st.saving = true;
        setSaveState('saving');
        const snapshot = JSON.stringify(st.p);
        try {
            const res = await Studio.api('POST', C.routes.save, {
                id: C.project.id,
                name: C.project.name,
                presetKey: C.project.presetKey,
                width: st.p.width,
                height: st.p.height,
                fps: st.p.fps,
                maxSeconds: C.project.maxSeconds || null,
                themeId: st.p.themeId || null,
                brandId: C.project.brandId || null,
                durationMs: Math.round(E.duration() * 1000),
                timeline: snapshot,
                thumb: (opts.thumb || !st.savedAt || Date.now() - st.savedAt > 60000) && E.duration() > 0 ? E.thumbnail() : null,
            });
            st.savedAt = Date.now();
            if (JSON.stringify(st.p) === snapshot) st.dirty = false;
            setSaveState(st.dirty ? 'unsaved' : 'saved');
            if (st.dirty) E.scheduleSave();
            return res;
        } catch (e) {
            setSaveState('error', 'Not saved: ' + e.message);
            saveTimer = setTimeout(() => E.save(), 10000);
        } finally {
            st.saving = false;
        }
    };

    window.addEventListener('beforeunload', (e) => {
        if (st.dirty) {
            E.save();
            e.preventDefault();
            e.returnValue = '';
        }
    });

    // ------------------------------------------------------------------
    // Keyboard
    // ------------------------------------------------------------------

    function initKeys() {
        document.addEventListener('keydown', (e) => {
            const tag = (e.target.tagName || '').toLowerCase();
            if (tag === 'input' || tag === 'textarea' || tag === 'select' || e.target.isContentEditable) return;
            if (document.querySelector('.modal.show')) return;
            const k = e.key;
            const mod = e.ctrlKey || e.metaKey;
            if (k === ' ') {
                e.preventDefault();
                E.toggle();
            } else if (mod && (k === 'z' || k === 'Z')) {
                e.preventDefault();
                e.shiftKey ? E.redo() : E.undo();
            } else if (mod && (k === 'y' || k === 'Y')) {
                e.preventDefault();
                E.redo();
            } else if (mod && (k === 'd' || k === 'D')) {
                e.preventDefault();
                E.duplicate();
            } else if (mod && (k === 's' || k === 'S')) {
                e.preventDefault();
                E.save({ force: true, thumb: true });
            } else if (e.shiftKey && !mod && (k === 'r' || k === 'R')) {
                // the rulers (Shift+R, as in the Post designer) and the grid sizes in turn (Shift+G)
                E.setGuide('rulers', !G.rulers);
            } else if (e.shiftKey && !mod && (k === 'g' || k === 'G')) {
                E.setGuide('grid', E.GRID_SIZES[(E.GRID_SIZES.indexOf(Number(G.grid)) + 1) % E.GRID_SIZES.length]);
            } else if (k === 's' || k === 'S' || k === 'b' || k === 'B') {
                E.split();
            } else if (k === 'Delete' || k === 'Backspace') {
                if (st.sel) {
                    e.preventDefault();
                    E.remove();
                }
            } else if (k === 'ArrowLeft') {
                e.preventDefault();
                E.step(e.shiftKey ? -st.p.fps : -1);
            } else if (k === 'ArrowRight') {
                e.preventDefault();
                E.step(e.shiftKey ? st.p.fps : 1);
            } else if (k === 'Home') {
                E.setTime(0);
            } else if (k === 'End') {
                E.setTime(E.duration());
            } else if (k === 'Escape') {
                E.select(null);
            } else if (k === '+' || k === '=') {
                E.setZoom(st.zoom * 1.25);
            } else if (k === '-') {
                E.setZoom(st.zoom / 1.25);
            }
        });
    }

    // ------------------------------------------------------------------
    // Boot (called by studio-editor-ui.js once the DOM is built)
    // ------------------------------------------------------------------

    E.start = function () {
        canvas = document.getElementById('seCanvas');
        ctx2d = canvas.getContext('2d');
        canvas.width = st.p.width;
        canvas.height = st.p.height;
        initHandles();
        initTimeline();
        initKeys();
        E.ensurePlayers();
        E.applyGuides(); // the rulers' strip, then the stage fits (fitStage)
        document.addEventListener('fullscreenchange', () => E.fitStage());
        E.renderTimeline();
        E.renderTop();
        E.renderTransport();
        E.fontsReady();
        new ResizeObserver(() => E.fitStage()).observe(document.getElementById('seStage'));
        requestAnimationFrame(loop);
        setTimeout(() => E.fit(true), 60);
    };
})();
