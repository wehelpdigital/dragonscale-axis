/*
 * DS AXIS Studio: MP4 export (Studio.Export).
 *
 * Frame by frame, faster than real time where the machine allows: every video
 * clip is decoded with Mediabunny (WebCodecs) at exactly the source time each
 * output frame needs, the frame is drawn by the same compositor as the
 * preview (Studio.R), and encoded as H.264. All sound (clips, music,
 * voiceovers, effects) is mixed offline into one track and encoded as AAC.
 * Instagram, Facebook, TikTok, YouTube, LinkedIn and X all take the result.
 *
 * env: { blob(mediaId) -> Promise<Blob>, image(mediaId) -> Promise<HTMLImageElement>,
 *        audioBuffer(mediaId) -> Promise<AudioBuffer|null>, theme(id), logo(theme), fontsReady() }
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const R = Studio.R;
    const RATE = 48000;

    class AbortError extends Error {}

    /**
     * Reads frames of one clip at the source times the export asks for, in
     * order. tail: seconds it shows on after its end, under the next clip's
     * transition (playing on in the file while it has more, then holding).
     */
    class ClipReader {
        constructor(item, fps, MB, tail) {
            this.item = item;
            this.fps = fps;
            this.MB = MB;
            this.tail = tail || 0;
            this.first = Math.ceil(item.start * fps - 1e-6);
            this.last = Math.ceil((R.end(item) + this.tail) * fps - 1e-6) - 1;
            this.maxT = Infinity;
            this.iter = null;
            this.el = null;
        }

        sourceTime(i) {
            const it = this.item;
            const t = it.in + (i / this.fps - it.start) * (it.speed || 1);
            const end = this.tail > 0 ? Math.min(this.maxT, it.out + this.tail * (it.speed || 1)) : it.out;
            return Math.min(Math.max(it.in, t), Math.max(it.in, end - 0.001));
        }

        async open(blob) {
            const { Input, BlobSource, ALL_FORMATS, CanvasSink } = this.MB;
            try {
                this.input = new Input({ source: new BlobSource(blob), formats: ALL_FORMATS });
                const track = await this.input.getPrimaryVideoTrack();
                if (track && await track.canDecode()) {
                    if (this.tail > 0) {
                        try {
                            this.maxT = Math.max(this.item.out, (await track.computeDuration()) - 0.04);
                        } catch (e) {
                            this.maxT = this.item.out;
                        }
                    }
                    const sink = new CanvasSink(track, { poolSize: 2 });
                    const times = [];
                    for (let i = this.first; i <= this.last; i++) times.push(this.sourceTime(i));
                    this.iter = sink.canvasesAtTimestamps(times)[Symbol.asyncIterator]();
                    return;
                }
            } catch (e) {
                // falls back to seeking a <video>
            }
            this.el = document.createElement('video');
            this.el.muted = true;
            this.el.playsInline = true;
            this.el.preload = 'auto';
            this.el.src = URL.createObjectURL(blob);
            await Studio.once(this.el, 'loadeddata', 20000);
            if (this.tail > 0) this.maxT = Math.max(this.item.out, (this.el.duration || this.item.out) - 0.04);
        }

        /** The frame for output frame i (called once per frame, in order). */
        async frame(i) {
            if (this.iter) {
                const r = await this.iter.next();
                const w = r.value;
                return w && w.canvas ? { el: w.canvas, w: w.canvas.width, h: w.canvas.height } : this.lastFrame || null;
            }
            const t = this.sourceTime(i);
            if (Math.abs(this.el.currentTime - t) > 0.0005) {
                this.el.currentTime = t;
                await Studio.once(this.el, 'seeked', 10000).catch(() => null);
            }
            return { el: this.el, w: this.el.videoWidth, h: this.el.videoHeight };
        }

        async close() {
            try {
                if (this.iter && this.iter.return) await this.iter.return();
            } catch (e) { /* ignore */ }
            try {
                if (this.input && this.input.dispose) this.input.dispose();
            } catch (e) { /* ignore */ }
            if (this.el) {
                URL.revokeObjectURL(this.el.src);
                this.el.removeAttribute('src');
            }
        }
    }

    /** Every sound of the project in one stereo AudioBuffer of `seconds`. */
    async function mixAudio(project, seconds, env) {
        const ctx = new OfflineAudioContext(2, Math.max(1, Math.ceil(seconds * RATE)), RATE);
        const master = ctx.createGain();
        master.gain.value = project.masterVolume === undefined ? 1 : Number(project.masterVolume);
        master.connect(ctx.destination);

        const place = (buffer, item, vol, offset, length, rate) => {
            if (!buffer || item.start >= seconds) return;
            const src = ctx.createBufferSource();
            src.buffer = buffer;
            src.playbackRate.value = rate || 1;
            const g = ctx.createGain();
            const start = item.start;
            const end = item.start + length / (rate || 1);
            const fadeIn = Math.min(Number(item.fadeIn) || 0, (end - start) / 2);
            const fadeOut = Math.min(Number(item.fadeOut) || 0, (end - start) / 2);
            g.gain.setValueAtTime(fadeIn > 0 ? 0 : vol, start);
            if (fadeIn > 0) g.gain.linearRampToValueAtTime(vol, start + fadeIn);
            if (fadeOut > 0) {
                g.gain.setValueAtTime(vol, end - fadeOut);
                g.gain.linearRampToValueAtTime(0, end);
            }
            src.connect(g);
            g.connect(master);
            src.start(start, Math.max(0, offset), Math.max(0.001, length));
        };

        for (const track of project.tracks) {
            for (const item of track.items) {
                const trackOff = track.muted || (track.hidden && track.type !== 'audio');
                if (item.sound && item.sound !== 'none' && R.isVisual(item) && !track.hidden && Studio.SFX[item.sound]) {
                    const sv = Number(item.soundVolume || 0.8), secs = Studio.SFX[item.sound].seconds;
                    place(Studio.sfxBuffer(ctx, item.sound), item, sv, 0, secs, 1);
                    // the same sound again as it goes
                    if (item.soundOut) place(Studio.sfxBuffer(ctx, item.sound), { start: R.soundOutAt(item) }, sv, 0, secs, 1);
                }
                if (trackOff || item.muted) continue;
                const vol = item.volume === undefined ? 1 : Number(item.volume);
                if (vol <= 0) continue;
                if (item.type === 'sfx') {
                    const buf = Studio.sfxBuffer(ctx, item.sfx);
                    if (buf) place(buf, item, vol, 0, Math.min(buf.duration, R.len(item)), 1);
                } else if (item.type === 'video' || item.type === 'audio') {
                    const buf = await env.audioBuffer(item.mediaId);
                    if (buf) place(buf, item, vol, item.in, item.out - item.in, item.speed || 1);
                }
            }
        }
        return ctx.startRendering();
    }

    function sliceAudio(buffer, from, length) {
        const out = new AudioBuffer({ length, numberOfChannels: buffer.numberOfChannels, sampleRate: buffer.sampleRate });
        for (let c = 0; c < buffer.numberOfChannels; c++) {
            out.copyToChannel(buffer.getChannelData(c).subarray(from, from + length), c);
        }
        return out;
    }

    Studio.Export = {
        AbortError,

        /**
         * opts: { until (seconds, cut-off), quality ('high' | 'very-high' | 'medium'), onProgress(fraction, label), signal }
         * Resolves with an MP4 Blob.
         */
        async video(project, env, opts) {
            opts = opts || {};
            const progress = opts.onProgress || (() => {});
            const signal = opts.signal || { aborted: false };
            if (!Studio.canExport()) {
                throw new Error('This browser cannot make videos. Use Google Chrome or Microsoft Edge (version 110 or newer).');
            }
            const MB = await Studio.mediabunny();
            const W = project.width, H = project.height;
            const fps = project.fps || 30;
            const seconds = Math.min(R.duration(project), opts.until || Infinity);
            if (!(seconds > 0.1)) {
                throw new Error('There is nothing on the timeline to export yet.');
            }

            progress(0, 'Checking the encoder…');
            const quality = new MB.Quality(opts.quality || 'high');
            if (!(await MB.canEncodeVideo('avc', { width: W, height: H, frameRate: fps, quality }))) {
                throw new Error('This browser cannot encode H.264 at ' + W + '×' + H + '. Update Chrome/Edge, or pick a smaller size.');
            }
            if (!(await MB.canEncodeAudio('aac', { numberOfChannels: 2, sampleRate: RATE, quality }))) {
                progress(0, 'Loading the AAC audio encoder…');
                const aac = await import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js');
                aac.registerAacEncoder();
            }

            progress(0, 'Loading fonts and pictures…');
            await env.fontsReady();
            if (env.logosReady) await env.logosReady();
            const images = new Map();
            for (const track of project.tracks) {
                for (const item of track.items) {
                    if (item.type === 'image' && !images.has(item.mediaId)) {
                        images.set(item.mediaId, await env.image(item.mediaId));
                    }
                }
            }

            progress(0.01, 'Mixing the sound…');
            const audio = await mixAudio(project, seconds, env);
            if (signal.aborted) throw new AbortError('Canceled');

            // One reader per visible video clip.
            const readers = [];
            for (const track of R.drawOrder(project)) {
                if (track.hidden) continue;
                for (const item of track.items) {
                    if (item.type === 'video' && item.start < seconds) {
                        const r = new ClipReader(item, fps, MB, track.type === 'main' ? R.tailOf(project, item) : 0);
                        await r.open(await env.blob(item.mediaId));
                        readers.push(r);
                    }
                }
            }

            const canvas = document.createElement('canvas');
            canvas.width = W;
            canvas.height = H;
            const ctx = canvas.getContext('2d', { alpha: false });

            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
            const videoSource = new MB.CanvasSource(canvas, { codec: 'avc', quality, keyFrameInterval: 2 });
            output.addVideoTrack(videoSource, { frameRate: fps });
            const audioSource = new MB.AudioBufferSource({ codec: 'aac', quality: new MB.Quality('high') });
            output.addAudioTrack(audioSource);
            await output.start();

            const total = Math.max(1, Math.ceil(seconds * fps - 1e-6));
            const current = new Map();
            const env2 = {
                getSource(item) {
                    if (item.type === 'video') return current.get(item.id) || null;
                    const img = images.get(item.mediaId);
                    return img ? { el: img, w: img.naturalWidth, h: img.naturalHeight } : null;
                },
                theme: env.theme,
                logo: env.logo,
                bounds: null,
            };
            let audioDone = 0;
            const started = performance.now();
            try {
                for (let i = 0; i < total; i++) {
                    if (signal.aborted) throw new AbortError('Canceled');
                    const t = i / fps;
                    current.clear();
                    for (const r of readers) {
                        if (i >= r.first && i <= r.last) {
                            const f = await r.frame(i);
                            if (f) {
                                r.lastFrame = f;
                                current.set(r.item.id, f);
                            }
                        }
                    }
                    R.renderFrame(ctx, project, t, env2);
                    await videoSource.add(t, 1 / fps, i % (fps * 2) === 0 ? { keyFrame: true } : undefined);

                    // Feed the sound alongside, a second at a time, so the file interleaves.
                    const wantAudio = Math.min(audio.length, Math.ceil((t + 1) * RATE));
                    if (wantAudio > audioDone) {
                        await audioSource.add(sliceAudio(audio, audioDone, wantAudio - audioDone));
                        audioDone = wantAudio;
                    }
                    if (i % 5 === 0 || i === total - 1) {
                        const elapsed = (performance.now() - started) / 1000;
                        const rate = (i + 1) / Math.max(0.001, elapsed);
                        const left = (total - i - 1) / Math.max(0.001, rate);
                        progress(0.02 + 0.95 * ((i + 1) / total), 'Frame ' + (i + 1) + ' of ' + total + ' · about ' + Studio.time(left) + ' left');
                    }
                }
                if (audioDone < audio.length) {
                    await audioSource.add(sliceAudio(audio, audioDone, audio.length - audioDone));
                }
                progress(0.98, 'Finishing the file…');
                await output.finalize();
            } catch (e) {
                try {
                    await output.cancel();
                } catch (x) { /* already stopped */ }
                throw e;
            } finally {
                for (const r of readers) await r.close();
            }
            progress(1, 'Done');
            return new Blob([output.target.buffer], { type: 'video/mp4' });
        },

        /** Turns any recording (e.g. a MediaRecorder WebM) into a seekable H.264/AAC MP4. */
        async toMp4(blob, onProgress) {
            const MB = await Studio.mediabunny();
            const input = new MB.Input({ source: new MB.BlobSource(blob), formats: MB.ALL_FORMATS });
            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
            if (!(await MB.canEncodeAudio('aac', { numberOfChannels: 2, sampleRate: RATE }))) {
                const aac = await import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js');
                aac.registerAacEncoder();
            }
            const conversion = await MB.Conversion.init({
                input,
                output,
                video: { codec: 'avc', quality: new MB.Quality('high') },
                audio: { codec: 'aac', quality: new MB.Quality('high') },
            });
            if (!conversion.isValid) {
                const why = (conversion.discardedTracks || []).map((d) => d.reason).join(', ');
                throw new Error('This recording could not be converted to MP4' + (why ? ' (' + why + ')' : '') + '.');
            }
            if (onProgress) conversion.onProgress = (p) => onProgress(p);
            await conversion.execute();
            return new Blob([output.target.buffer], { type: 'video/mp4' });
        },
    };
})();
