/*
 * DS AXIS Studio: a post's reel (Studio.Reel, 2026-12-09).
 *
 * The post's design drawn at 9:16 and brought to life: every layer is drawn
 * on its own (laid out as in the whole design, studio-design.js D.render
 * `only`), then each frame puts them together with motion: the background and
 * the big photos push in slowly, the headline settles at once (the first
 * frame already says what the reel is about) and the rest come in one after
 * another from the top. Exported in the browser as an H.264/AAC MP4
 * (Mediabunny, like studio-export.js), with music from the picker
 * (studio-music.js: written here, Kevin MacLeod's, Openverse's, the admin's
 * own), or silence. Facebook and Instagram Reels, YouTube Shorts
 * and TikTok all take it.
 *
 *   Studio.Reel.scene(doc, scale)      the parts, drawn once (a Promise)
 *   Studio.Reel.draw(ctx, scene, t)    the frame at t seconds
 *   Studio.Reel.player(canvas, scene)  the preview, looping: { stop() }
 *   Studio.Reel.video(doc, opts)       the MP4: { blob, seconds, thumb, coverMs }
 *   Studio.Reel.open(opts)             the "Make a reel" window (preview, length, music, make, save)
 *
 * Needs studio-core.js, studio-music.js and studio-design.js (and the packs) first.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = Studio.D;
    if (!D) return;
    const C = window.STUDIO_DESIGN || {};
    if (!Studio.mediabunnyUrl && C.mediabunnyUrl) Studio.mediabunnyUrl = C.mediabunnyUrl;
    if (!Studio.aacEncoderUrl && C.aacEncoderUrl) Studio.aacEncoderUrl = C.aacEncoderUrl;
    const esc = Studio.esc;

    const RATE = 48000;
    const FPS = 30;
    const LENGTHS = [6, 8, 10, 15];

    const clamp01 = (v) => (v < 0 ? 0 : v > 1 ? 1 : v);
    const easeOut = (t) => 1 - Math.pow(1 - t, 3);
    const easeBack = (t) => {
        const c1 = 1.5, c3 = c1 + 1;
        return 1 + c3 * Math.pow(t - 1, 3) + c1 * Math.pow(t - 1, 2);
    };
    const easeInOut = (t) => (t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2);

    function makeCanvas(w, h) {
        const c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(w));
        c.height = Math.max(1, Math.round(h));
        return c;
    }

    /** The drawn pixels' box on a canvas ({x, y, w, h}), or null when it is empty. */
    function inkBox(ctx, cw, ch) {
        const data = new Uint32Array(ctx.getImageData(0, 0, cw, ch).data.buffer);
        let minX = cw, minY = ch, maxX = -1, maxY = -1;
        for (let y = 0; y < ch; y++) {
            const row = y * cw;
            let first = -1, last = -1;
            for (let x = 0; x < cw; x++) {
                if (data[row + x] >>> 24) {
                    first = x;
                    break;
                }
            }
            if (first === -1) continue;
            for (let x = cw - 1; x >= first; x--) {
                if (data[row + x] >>> 24) {
                    last = x;
                    break;
                }
            }
            if (first < minX) minX = first;
            if (last > maxX) maxX = last;
            if (y < minY) minY = y;
            maxY = y;
        }
        if (maxX < 0) return null;
        return { x: minX, y: minY, w: maxX - minX + 1, h: maxY - minY + 1 };
    }

    /** Layers that move together: a panel and the words it wraps, a layer and the one it rides `with`. */
    function groupsOf(doc) {
        const parent = new Map();
        const find = (a) => {
            while (parent.has(a) && parent.get(a) !== a) a = parent.get(a);
            return a;
        };
        const join = (a, b) => {
            if (!a || !b) return;
            if (!parent.has(a)) parent.set(a, a);
            if (!parent.has(b)) parent.set(b, b);
            const ra = find(a), rb = find(b);
            if (ra !== rb) parent.set(rb, ra);
        };
        for (const L of doc.layers) {
            if (!parent.has(L.id)) parent.set(L.id, L.id);
            if (L.with) join(L.with, L.id);
            if (Array.isArray(L.wrap)) L.wrap.forEach((id) => join(L.id, id));
        }
        const out = new Map();
        for (const L of doc.layers) out.set(L.id, find(L.id));
        return out;
    }

    // ------------------------------------------------------------------
    // The scene: the background and every layer drawn once
    // ------------------------------------------------------------------

    /**
     * doc: a design (studio-design.js). scale: the canvas size against the
     * design (1 for the file, less for a preview). Each part: its pixels,
     * where they go, how it comes in.
     */
    async function scene(doc0, scale) {
        scale = scale || 1;
        const doc = JSON.parse(JSON.stringify(doc0));
        await Promise.all([D.fontsFor(doc), D.loadAll(doc)]);
        const W = doc.width, H = doc.height;
        const cw = Math.round(W * scale), ch = Math.round(H * scale);
        const u = Math.min(W, H) / 1080;

        const bounds = new Map();
        const bg = makeCanvas(cw, ch);
        D.render(bg.getContext('2d'), doc, { scale, bounds, only: new Set() });
        const bgPhoto = !!(doc.bg && doc.bg.mediaId);

        const scratch = makeCanvas(cw, ch);
        const sctx = scratch.getContext('2d', { willReadFrequently: true });
        const group = groupsOf(doc);
        const parts = [];
        for (const L of doc.layers) {
            if (L.hidden || !bounds.has(L.id)) continue;
            sctx.clearRect(0, 0, cw, ch);
            D.render(sctx, doc, { scale, only: new Set([L.id]), noBg: true });
            const box = inkBox(sctx, cw, ch);
            if (!box) continue;
            const c = makeCanvas(box.w, box.h);
            c.getContext('2d').drawImage(scratch, box.x, box.y, box.w, box.h, 0, 0, box.w, box.h);
            const area = (box.w * box.h) / (cw * ch);
            const zoomable = L.type === 'image' && !!L.mediaId && L.fit !== 'contain' && !/^(phone|browser|polaroid)$/.test(L.frame || '');
            parts.push({
                id: L.id, L, type: L.type, role: L.role || '', group: group.get(L.id),
                canvas: c, x: box.x, y: box.y, w: box.w, h: box.h, area,
                back: (L.type === 'image' || L.type === 'shape' || L.type === 'deco') && area >= 0.4,
                zoomable,
                zoom0: Number(L.zoom) > 1 ? Number(L.zoom) : 1, // the crop picked in the designer
            });
        }
        const sc = { doc, W, H, cw, ch, scale, u, bg, bgPhoto, parts, seconds: 8, bgZoom0: bgPhoto && Number(doc.bg.zoom) > 1 ? Number(doc.bg.zoom) : 1 };
        plan(sc);
        return sc;
    }

    /**
     * When and how each part comes in. The group with the headline (or the
     * quote) is there from the first frame and settles; the others follow
     * from the top down, a group at a time.
     */
    function plan(sc) {
        const head = sc.parts.find((p) => p.role === 'headline') || sc.parts.find((p) => p.role === 'quote');
        const headGroup = head ? head.group : null;
        const content = sc.parts.filter((p) => !p.back);
        // groups in reading order (their top edge, then the left)
        const groups = new Map();
        for (const p of content) {
            if (!groups.has(p.group)) groups.set(p.group, []);
            groups.get(p.group).push(p);
        }
        const order = Array.from(groups.values()).map((list) => ({
            list: list.slice().sort((a, b) => (a.type === 'shape' ? -1 : 0) - (b.type === 'shape' ? -1 : 0) || a.y - b.y || a.x - b.x),
            top: Math.min(...list.map((p) => p.y)),
            left: Math.min(...list.map((p) => p.x)),
            head: list[0].group === headGroup,
        })).sort((a, b) => a.top - b.top || a.left - b.left);

        const queue = [];
        for (const g of order) {
            g.list.forEach((p, i) => {
                const isHead = g.head && (p.id === head.id || (p.type === 'shape' && p.L.wrap && p.L.wrap.indexOf(head.id) !== -1));
                p.anim = isHead ? 'settle' : animFor(p, sc);
                p.start = isHead ? 0 : null;
                if (!isHead) queue.push({ p, sameGroup: i > 0 });
            });
        }
        // the rest, one after another (closer within a group); all in by about 3 s
        let t = 0.45;
        const starts = [];
        queue.forEach((q, i) => {
            if (i > 0) t += q.sameGroup ? 0.14 : 0.26;
            starts.push(t);
        });
        const last = starts.length ? starts[starts.length - 1] : 0;
        const room = 2.6;
        const k = last > room ? (room - 0.45) / (last - 0.45) : 1;
        queue.forEach((q, i) => (q.p.start = 0.45 + (starts[i] - 0.45) * k));
        for (const p of sc.parts) {
            if (p.back) {
                p.anim = 'back';
                p.start = 0;
            }
            p.dur = { settle: 0.9, pop: 0.5, rise: 0.65, zoom: 0.8, fade: 0.7, grow: 0.55, back: 0 }[p.anim] || 0.6;
        }
        sc.settled = Math.max(0.9, ...sc.parts.map((p) => p.start + p.dur));
    }

    function animFor(p, sc) {
        if (p.type === 'logo') return 'fade';
        if (p.type === 'deco') return 'fade';
        if (p.type === 'image') return 'zoom';
        if (p.type === 'shape') return p.L.wrap ? 'grow' : (p.area < 0.03 ? 'pop' : 'grow');
        if (p.type === 'text' && (p.role === 'label' || p.role === 'cta' || p.L.chip || p.h < 0.045 * sc.ch)) return 'pop';
        return 'rise';
    }

    /** How much bigger the headline (and its panel, less) starts. */
    const settleBy = (p) => (p.type === 'shape' ? 0.03 : 0.05);

    /** How a part looks at t: {alpha, scale, dx, dy} (canvas pixels). */
    function stateOf(p, t, sc) {
        const s = { alpha: 1, scale: 1, dx: 0, dy: 0 };
        if (p.anim === 'back') return s;
        const f = clamp01((t - p.start) / p.dur);
        if (t < p.start) {
            s.alpha = p.anim === 'settle' ? 1 : 0;
            if (p.anim === 'settle') s.scale = 1 + settleBy(p);
            return s;
        }
        switch (p.anim) {
            case 'settle':
                s.scale = 1 + settleBy(p) * (1 - easeOut(f));
                break;
            case 'pop':
                s.alpha = clamp01(f * 2.2);
                s.scale = 0.6 + 0.4 * easeBack(f);
                break;
            case 'rise':
                s.alpha = clamp01(f * 1.6);
                s.dy = 0.032 * sc.ch * (1 - easeOut(f));
                break;
            case 'zoom':
                s.alpha = clamp01(f * 1.8);
                s.scale = 0.9 + 0.1 * easeOut(f);
                break;
            case 'grow':
                s.alpha = clamp01(f * 1.8);
                s.scale = 0.96 + 0.04 * easeOut(f);
                s.dy = 0.012 * sc.ch * (1 - easeOut(f));
                break;
            default: // fade
                s.alpha = easeOut(f);
                s.dy = 0.01 * sc.ch * (1 - easeOut(f));
        }
        if (p.type === 'deco') s.dy += Math.sin((t / 6) * Math.PI * 2) * 6 * sc.u * sc.scale;
        return s;
    }

    /** The frame at t seconds (of sc.seconds) on ctx (sc.cw × sc.ch). */
    function draw(ctx, sc, t) {
        const T = sc.seconds || 8;
        const slow = easeInOut(clamp01(t / T));
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.globalAlpha = 1;
        if (sc.bgPhoto) {
            // the background photo pushes in slowly
            sc.doc.bg.zoom = (sc.bgZoom0 || 1) * (1 + 0.06 * slow);
            const g = sc.bg.getContext('2d');
            g.clearRect(0, 0, sc.cw, sc.ch);
            D.render(g, sc.doc, { scale: sc.scale, only: new Set() });
        }
        ctx.drawImage(sc.bg, 0, 0);
        for (const p of sc.parts) {
            const s = stateOf(p, t, sc);
            if (s.alpha <= 0.001) continue;
            if (p.zoomable) {
                // a photo pushes in inside its frame
                p.L.zoom = (p.zoom0 || 1) * (1 + (p.back ? 0.08 : 0.05) * slow);
                const g = p.canvas.getContext('2d');
                g.clearRect(0, 0, p.w, p.h);
                D.render(g, sc.doc, { scale: sc.scale, only: new Set([p.id]), noBg: true, dx: p.x, dy: p.y });
            }
            ctx.globalAlpha = s.alpha;
            if (s.scale === 1 && !s.dx && !s.dy) {
                ctx.drawImage(p.canvas, p.x, p.y);
            } else {
                ctx.setTransform(s.scale, 0, 0, s.scale, p.x + p.w / 2 + s.dx, p.y + p.h / 2 + s.dy);
                ctx.drawImage(p.canvas, -p.w / 2, -p.h / 2);
                ctx.setTransform(1, 0, 0, 1, 0, 0);
            }
        }
        ctx.restore();
    }

    /** The preview: the reel looping on a canvas. */
    function player(canvas, sc) {
        canvas.width = sc.cw;
        canvas.height = sc.ch;
        const ctx = canvas.getContext('2d');
        let raf = 0, stopped = false;
        const started = performance.now();
        const tick = (now) => {
            if (stopped) return;
            if (!document.hidden) draw(ctx, sc, (((now - started) / 1000) % (sc.seconds || 8)));
            raf = requestAnimationFrame(tick);
        };
        raf = requestAnimationFrame(tick);
        return {
            stop() {
                stopped = true;
                cancelAnimationFrame(raf);
            },
        };
    }

    // ------------------------------------------------------------------
    // Sound and the MP4
    // ------------------------------------------------------------------

    /** A library sound file as an AudioBuffer. */
    async function musicBuffer(media) {
        const blob = await Studio.fetchBlob(media.url);
        return new OfflineAudioContext(2, 1, RATE).decodeAudioData(await blob.arrayBuffer());
    }

    /**
     * The music (or silence) for `seconds`, fading in and out. music.natural:
     * written for this length (Studio.Beats): as it is, it ends by itself.
     */
    async function mixMusic(music, seconds) {
        const ctx = new OfflineAudioContext(2, Math.max(1, Math.ceil(seconds * RATE)), RATE);
        if (music && music.buffer) {
            const src = ctx.createBufferSource();
            src.buffer = music.buffer;
            src.loop = !music.natural && music.buffer.duration < seconds;
            const g = ctx.createGain();
            const vol = music.volume === undefined ? 0.85 : Number(music.volume);
            g.gain.setValueAtTime(0, 0);
            g.gain.linearRampToValueAtTime(vol, music.natural ? 0.01 : 0.4);
            if (!music.natural) {
                g.gain.setValueAtTime(vol, Math.max(0.5, seconds - 1.2));
                g.gain.linearRampToValueAtTime(0, seconds);
            }
            src.connect(g);
            g.connect(ctx.destination);
            src.start(0, Math.max(0, Number(music.offset) || 0));
        }
        return ctx.startRendering();
    }

    function sliceAudio(buffer, from, length) {
        const out = new AudioBuffer({ length, numberOfChannels: buffer.numberOfChannels, sampleRate: buffer.sampleRate });
        for (let c = 0; c < buffer.numberOfChannels; c++) out.copyToChannel(buffer.getChannelData(c).subarray(from, from + length), c);
        return out;
    }

    /**
     * opts: { seconds, music: {buffer, volume?, offset?} | null, onProgress(fraction, label), signal }.
     * Resolves with { blob, seconds, thumb, coverMs } (coverMs: a frame with everything in).
     */
    async function video(doc, opts) {
        opts = opts || {};
        const progress = opts.onProgress || (() => {});
        const signal = opts.signal || { aborted: false };
        if (!Studio.canExport()) throw new Error('This browser cannot make videos. Use Google Chrome or Microsoft Edge (version 110 or newer).');
        const seconds = LENGTHS.indexOf(Number(opts.seconds)) !== -1 ? Number(opts.seconds) : 8;
        const MB = await Studio.mediabunny();
        const W = doc.width, H = doc.height;
        progress(0, 'Checking the encoder…');
        const quality = new MB.Quality('high');
        if (!(await MB.canEncodeVideo('avc', { width: W, height: H, frameRate: FPS, quality }))) {
            throw new Error('This browser cannot encode H.264 at ' + W + '×' + H + '. Update Chrome or Edge.');
        }
        if (!(await MB.canEncodeAudio('aac', { numberOfChannels: 2, sampleRate: RATE, quality }))) {
            progress(0, 'Loading the AAC audio encoder…');
            const aac = await import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js');
            aac.registerAacEncoder();
        }
        progress(0.01, 'Drawing the parts…');
        const sc = await scene(doc, 1);
        sc.seconds = seconds;
        progress(0.03, 'Mixing the sound…');
        const audio = await mixMusic(opts.music, seconds);
        if (signal.aborted) throw new Error('Canceled');

        const canvas = makeCanvas(W, H);
        const ctx = canvas.getContext('2d', { alpha: false });
        const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
        const videoSource = new MB.CanvasSource(canvas, { codec: 'avc', quality, keyFrameInterval: 2 });
        output.addVideoTrack(videoSource, { frameRate: FPS });
        const audioSource = new MB.AudioBufferSource({ codec: 'aac', quality: new MB.Quality('high') });
        output.addAudioTrack(audioSource);
        await output.start();
        const total = Math.round(seconds * FPS);
        let audioDone = 0;
        try {
            for (let i = 0; i < total; i++) {
                if (signal.aborted) throw new Error('Canceled');
                const t = i / FPS;
                ctx.fillStyle = '#000';
                ctx.fillRect(0, 0, W, H);
                draw(ctx, sc, t);
                await videoSource.add(t, 1 / FPS, i % (FPS * 2) === 0 ? { keyFrame: true } : undefined);
                const want = Math.min(audio.length, Math.ceil((t + 1) * RATE));
                if (want > audioDone) {
                    await audioSource.add(sliceAudio(audio, audioDone, want - audioDone));
                    audioDone = want;
                }
                if (i % 6 === 0 || i === total - 1) progress(0.04 + 0.92 * ((i + 1) / total), 'Frame ' + (i + 1) + ' of ' + total);
            }
            if (audioDone < audio.length) await audioSource.add(sliceAudio(audio, audioDone, audio.length - audioDone));
            progress(0.97, 'Finishing the file…');
            await output.finalize();
        } catch (e) {
            try {
                await output.cancel();
            } catch (x) { /* already stopped */ }
            throw e;
        }
        // the cover: everything in
        const coverAt = Math.min(seconds - 0.1, sc.settled + 0.3);
        draw(ctx, sc, coverAt);
        const thumb = Studio.snapshot(canvas, W, H, 480);
        progress(1, 'Done');
        return { blob: new Blob([output.target.buffer], { type: 'video/mp4' }), seconds, thumb, coverMs: Math.round(coverAt * 1000) };
    }

    // ------------------------------------------------------------------
    // The "Make a reel" window
    // ------------------------------------------------------------------

    let modal = null;
    function modalEl() {
        if (modal) return modal;
        modal = document.createElement('div');
        modal.className = 'modal fade rl-modal';
        modal.id = 'rlModal';
        modal.tabIndex = -1;
        modal.setAttribute('aria-labelledby', 'rlTitle');
        modal.setAttribute('aria-hidden', 'true');
        modal.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">'
            + '<div class="modal-header"><h5 class="modal-title" id="rlTitle"><i class="bx bx-movie-play text-primary me-2"></i>Make a reel</h5>'
            + '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            + '<div class="modal-body"><div class="row g-3">'
            + '<div class="col-md-5"><div class="rl-prev" id="rlPrev"><canvas aria-label="Preview of the reel"></canvas><span class="rl-load" id="rlLoad"><i class="bx bx-loader-alt bx-spin"></i> Drawing…</span></div>'
            + '<small class="text-body-secondary d-block mt-1">9:16 · it loops. Keep the important words away from the bottom fifth: the app\'s buttons and caption sit there.</small></div>'
            + '<div class="col-md-7" id="rlSide"></div>'
            + '</div></div>'
            + '<div class="modal-footer"><span class="me-auto small text-dark" id="rlStatus"></span>'
            + '<button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>'
            + '<button type="button" class="btn btn-primary" id="rlMake"><i class="bx bx-movie-play me-1"></i>Make the reel</button></div>'
            + '</div></div>';
        document.body.appendChild(modal);
        return modal;
    }

    /**
     * opts: { doc (the 9:16 design), name (file name), projectId?, onSaved({media, credits, seconds, coverMs}) (may return a Promise) }.
     * Music (2026-12-10): the shared picker (studio-music.js): music written
     * here for the reel's length, Kevin MacLeod's, Openverse's or the
     * admin's own; then how loud, where in the track it starts, and a
     * listen with the moving preview.
     */
    function open(opts) {
        const el = modalEl();
        const st = { seconds: 8, music: null, busy: false, preview: null, sc: null, picker: null, hearing: null, done: false };
        const side = el.querySelector('#rlSide');
        const status = el.querySelector('#rlStatus');
        const makeBtn = el.querySelector('#rlMake');
        makeBtn.disabled = false;
        makeBtn.hidden = false;
        status.textContent = '';

        const musicLine = () => {
            const m = st.music;
            if (!m) return '<div class="rl-picked is-none"><i class="bx bx-volume-mute text-secondary"></i><span class="text-dark">No music (silent). Pick one below.</span></div>';
            const room = m.buffer && !m.natural ? Math.max(0, m.buffer.duration - st.seconds) : 0;
            return '<div class="rl-picked"><i class="bx ' + (m.beat ? 'bxs-magic-wand' : 'bx-music') + ' text-primary"></i><div class="flex-grow-1 text-truncate"><div class="text-dark text-truncate">' + esc(m.name) + '</div>'
                + (m.attribution ? '<small class="text-secondary">Credit (added to the captions): ' + esc(m.attribution) + '</small>' : '<small class="text-secondary">' + (m.beat ? 'Made here for this reel: free, no credit.' : 'No credit needed.') + '</small>') + '</div>'
                + '<button type="button" class="btn btn-sm btn-light" data-rl="hear" title="Play the reel with this music"><i class="bx ' + (st.hearing ? 'bx-stop' : 'bx-play-circle') + '"></i></button>'
                + '<button type="button" class="btn btn-sm btn-light" data-rl="nomusic" title="No music"><i class="bx bx-x"></i></button></div>'
                + '<div class="rl-knobs"><label class="small text-dark">Volume <span data-rl-v>' + Math.round(m.volume * 100) + '%</span><input type="range" class="form-range" min="10" max="100" step="5" value="' + Math.round(m.volume * 100) + '" data-rl-set="volume"></label>'
                + (room > 0.5 ? '<label class="small text-dark">Starts at <span data-rl-o>' + Studio.time(m.offset) + '</span><input type="range" class="form-range" min="0" max="' + room.toFixed(1) + '" step="0.5" value="' + m.offset.toFixed(1) + '" data-rl-set="offset"></label>' : '')
                + '</div>';
        };
        const showMusic = () => (side.querySelector('#rlMusicNow').innerHTML = musicLine());

        function renderSide() {
            side.innerHTML = '<label class="form-label">How long</label>'
                + '<div class="btn-group mb-3 d-flex" role="group" aria-label="How long">' + LENGTHS.map((s) => '<input type="radio" class="btn-check" name="rlLen" id="rlLen' + s + '" value="' + s + '"' + (s === st.seconds ? ' checked' : '') + '>'
                    + '<label class="btn btn-outline-primary btn-sm" for="rlLen' + s + '">' + s + ' s</label>').join('') + '</div>'
                + '<label class="form-label">Music</label>' + '<div id="rlMusicNow">' + musicLine() + '</div>'
                + '<div class="rl-music mt-2" id="rlMusicPick"></div>'
                + '<p class="small text-secondary mt-2 mb-0">It goes to Facebook and Instagram Reels, YouTube Shorts and TikTok. A track that asks for credit gets it at the end of each reel caption.</p>'
                + '<div class="progress mt-3" id="rlBar" hidden style="height:.5rem"><div class="progress-bar" style="width:0%"></div></div>';
            if (st.picker) st.picker.destroy();
            st.picker = Studio.Music ? Studio.Music.picker(side.querySelector('#rlMusicPick'), {
                projectId: opts.projectId || null,
                seconds: () => st.seconds,
                beats: 'buffer',
                onPick: picked,
                onCredit: (m) => {
                    if (st.music && st.music.id === m.id) {
                        st.music.attribution = m.attribution || null;
                        showMusic();
                    }
                },
            }) : null;
        }

        async function preview() {
            if (st.preview) st.preview.stop();
            const canvas = el.querySelector('#rlPrev canvas');
            const box = el.querySelector('#rlPrev');
            if (!st.sc) {
                const w = Math.round(Math.min(540, Math.max(240, (box.clientWidth || 300) * (window.devicePixelRatio || 1))));
                st.sc = await scene(opts.doc, w / opts.doc.width);
                el.querySelector('#rlLoad').hidden = true;
            }
            st.sc.seconds = st.seconds;
            if (!st.done) st.preview = player(canvas, st.sc);
        }

        /** A track (or music written here) picked in the picker. */
        async function picked(p) {
            stopHearing();
            if (p.kind === 'beat') {
                st.music = { beat: p.beat, name: p.name, attribution: null, buffer: p.buffer, natural: true, volume: 0.9, offset: 0 };
            } else {
                status.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Bringing in the music…';
                const m = p.media;
                try {
                    const buffer = await musicBuffer(m);
                    st.music = { id: m.id, name: m.name, attribution: m.attribution || null, buffer, volume: 0.85, offset: Studio.Music.bestStart(buffer, st.seconds) };
                } finally {
                    status.textContent = '';
                }
            }
            showMusic();
            Studio.toast('success', 'Music set. Press ▶ next to it to hear the reel with it.');
        }

        /** Music written here is written again when the length changes (same tune and key). */
        async function ready() {
            const m = st.music;
            if (m && m.beat && Math.abs(m.buffer.duration - st.seconds) > 0.05) {
                m.buffer = await Studio.Beats.render(m.beat.style, st.seconds, { seed: m.beat.seed });
                m.beat = m.buffer.beat;
            }
            return m;
        }

        function stopHearing() {
            if (st.hearing) {
                try { st.hearing.stop(); } catch (e) { /* already */ }
                st.hearing = null;
            }
        }

        async function hear() {
            if (st.hearing) {
                stopHearing();
                showMusic();
                return;
            }
            if (st.picker) st.picker.stop();
            const m = await ready();
            if (!m) return;
            const mix = await mixMusic(m, st.seconds);
            const ctx = hearCtx();
            const src = ctx.createBufferSource();
            src.buffer = mix;
            src.connect(ctx.destination);
            if (!st.done && st.sc) {
                if (st.preview) st.preview.stop();
                st.preview = player(el.querySelector('#rlPrev canvas'), st.sc); // from the first frame, with the sound
            }
            src.start();
            st.hearing = src;
            src.onended = () => {
                if (st.hearing === src) {
                    st.hearing = null;
                    showMusic();
                }
            };
            showMusic();
        }

        async function make() {
            if (st.busy) return;
            st.busy = true;
            stopHearing();
            if (st.picker) st.picker.stop();
            makeBtn.disabled = true;
            const bar = side.querySelector('#rlBar');
            bar.hidden = false;
            const fill = bar.querySelector('.progress-bar');
            try {
                if (st.music && st.music.beat) status.textContent = 'Writing the music for ' + st.seconds + ' seconds…';
                const music = await ready();
                const res = await video(opts.doc, {
                    seconds: st.seconds,
                    music,
                    onProgress: (f, label) => {
                        fill.style.width = Math.round(f * 100) + '%';
                        status.textContent = label;
                    },
                });
                status.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Saving to your library… <span>0%</span>';
                const credits = st.music && st.music.attribution ? [st.music.attribution] : [];
                const media = await Studio.upload(res.blob, {
                    kind: 'video', name: (opts.name || 'reel').replace(/\.mp4$/i, '') + '.mp4', source: 'export', projectId: opts.projectId || null,
                    width: opts.doc.width, height: opts.doc.height, duration: res.seconds, thumb: res.thumb,
                    meta: { presetKey: 'story', attributions: credits, coverMs: res.coverMs },
                }, (x) => {
                    const s = status.querySelector('span');
                    if (s) s.textContent = Math.round(x * 100) + '%';
                });
                if (opts.onSaved) await opts.onSaved({ media, credits, seconds: res.seconds, coverMs: res.coverMs });
                st.done = true;
                if (st.preview) st.preview.stop();
                if (st.picker) st.picker.destroy();
                st.picker = null;
                const url = URL.createObjectURL(res.blob);
                el.querySelector('#rlPrev').innerHTML = '<video src="' + url + '" controls autoplay loop playsinline muted></video>';
                side.innerHTML = '<h5 class="text-dark"><i class="bx bx-check-circle text-success me-1"></i>Your reel is ready</h5>'
                    + '<p class="text-dark mb-2">' + res.seconds + ' seconds · ' + Studio.bytes(res.blob.size) + '. It is saved in your Studio library and on this post.</p>'
                    + '<button type="button" class="btn btn-sm btn-outline-primary" data-rl="download"><i class="bx bx-download me-1"></i>Download</button>';
                side.querySelector('[data-rl="download"]').onclick = () => Studio.download(res.blob, (opts.name || 'reel').replace(/\.mp4$/i, '') + '.mp4');
                status.textContent = '';
                makeBtn.hidden = true;
            } catch (e) {
                status.innerHTML = '<span class="text-danger">' + esc(e.message) + '</span>';
                makeBtn.disabled = false;
                bar.hidden = true;
            } finally {
                st.busy = false;
            }
        }

        renderSide();
        el.querySelector('#rlPrev').innerHTML = '<canvas aria-label="Preview of the reel"></canvas><span class="rl-load" id="rlLoad"><i class="bx bx-loader-alt bx-spin"></i> Drawing…</span>';
        side.onchange = (e) => {
            if (e.target.name === 'rlLen') {
                st.seconds = Number(e.target.value);
                if (st.sc) st.sc.seconds = st.seconds;
                stopHearing();
                if (st.music && !st.music.natural && st.music.buffer) {
                    st.music.offset = Math.min(st.music.offset, Math.max(0, st.music.buffer.duration - st.seconds));
                }
                showMusic();
            }
        };
        side.oninput = (e) => {
            const what = e.target.dataset.rlSet;
            if (!what || !st.music) return;
            const v = Number(e.target.value);
            if (what === 'volume') {
                st.music.volume = v / 100;
                side.querySelector('[data-rl-v]').textContent = v + '%';
            }
            if (what === 'offset') {
                st.music.offset = v;
                side.querySelector('[data-rl-o]').textContent = Studio.time(v);
            }
            if (st.hearing) {
                stopHearing();
                showMusic();
            }
        };
        side.onclick = (e) => {
            const b = e.target.closest('[data-rl]');
            if (!b) return;
            const what = b.dataset.rl;
            if (what === 'nomusic') {
                stopHearing();
                st.music = null;
                showMusic();
            }
            if (what === 'hear') {
                hear().catch((err) => Studio.toast('error', err.message));
            }
        };
        makeBtn.onclick = make;
        el.addEventListener('hidden.bs.modal', function gone() {
            el.removeEventListener('hidden.bs.modal', gone);
            stopHearing();
            if (st.picker) st.picker.destroy();
            st.picker = null;
            if (st.preview) st.preview.stop();
            const v = el.querySelector('#rlPrev video');
            if (v) {
                v.pause();
                URL.revokeObjectURL(v.src);
            }
        });
        el.addEventListener('shown.bs.modal', function shown() {
            el.removeEventListener('shown.bs.modal', shown);
            preview().catch((e) => {
                el.querySelector('#rlLoad').innerHTML = '<span class="text-danger">' + esc(e.message) + '</span>';
            });
        });
        bootstrap.Modal.getOrCreateInstance(el).show();
    }

    let hearing = null;
    function hearCtx() {
        if (!hearing) hearing = new (window.AudioContext || window.webkitAudioContext)();
        if (hearing.state === 'suspended') hearing.resume();
        return hearing;
    }

    /** The 9:16 design of a post (its words and photo in its layout). */
    function docOf(template, brandId, words, mediaId) {
        const size = C.reelSize || { width: 1080, height: 1920 };
        const doc = D.libDoc(template, size.width, size.height, brandId, words, mediaId);
        doc.width = size.width;
        doc.height = size.height;
        doc.sizeKey = 'story';
        if (!doc.brandId) doc.brandId = brandId;
        return doc;
    }

    /**
     * A design edited in the Post designer, at 9:16: its layers sit by fractions
     * of the canvas, so it re-flows like the designer's own size change.
     */
    function resized(doc) {
        const size = C.reelSize || { width: 1080, height: 1920 };
        const out = JSON.parse(JSON.stringify(doc));
        out.width = size.width;
        out.height = size.height;
        out.sizeKey = 'story';
        return out;
    }

    Studio.Reel = { LENGTHS, scene, draw, player, video, open, docOf, resized, mixMusic };
})();
