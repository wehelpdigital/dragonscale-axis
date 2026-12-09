/*
 * DS AXIS Studio: more music (2026-12-10).
 *
 * Studio.Beats: music written in the browser, on the spot. Twelve styles
 * (lo-fi, pop, tropical, business, epic, hip hop, acoustic, dance, Pasko,
 * calm, funk, playful); every take is new (a seed picks the key, the chords,
 * the tune and the groove), it is drawn with the Web Audio API (drums, bass,
 * keys, guitar, strings, bells... all synthesised) and it ends on a last
 * chord exactly when the video does. Nobody else owns it: no credit, no
 * Content ID claim.
 *
 *   Studio.Beats.STYLES                       [{ key, name, about, icon }]
 *   Studio.Beats.render(style, seconds, opts) an AudioBuffer (48 kHz stereo); opts: { seed }
 *                                             resolves with it; buffer.beat = { style, seed, bpm, key }
 *   Studio.Beats.encode(buffer)               a Blob to keep: AAC in .m4a (Mediabunny), else WAV
 *
 * Studio.Music: the music picker the reel window and the video editor share.
 *
 *   Studio.Music.picker(el, opts)   tabs: Made here · Kevin MacLeod · More free music · Your music
 *       opts: { dark, projectId, seconds() (how long a new beat is), sfx (offer sound effects),
 *               mine (show "Your music", default true), beats: 'buffer' | 'save',
 *               onPick(pick) (may return a Promise) }
 *       pick: { kind: 'media', media } | { kind: 'beat', buffer, name, beat }
 *       returns { stop(), destroy() }
 *   Studio.Music.bestStart(buffer, seconds)   where the track gets going (skips a quiet intro)
 *   Studio.Music.credit(media)                asks for a track's credit line (Studio.ask) and saves it
 *
 * Needs studio-core.js first.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    if (!Studio) return;
    const esc = Studio.esc;
    const RATE = 48000;

    // ------------------------------------------------------------------
    // Music theory
    // ------------------------------------------------------------------

    const NAMES = ['C', 'C#', 'D', 'Eb', 'E', 'F', 'F#', 'G', 'Ab', 'A', 'Bb', 'B'];
    const SCALES = {
        major: [0, 2, 4, 5, 7, 9, 11],
        minor: [0, 2, 3, 5, 7, 8, 10],
        dorian: [0, 2, 3, 5, 7, 9, 10],
        mixo: [0, 2, 4, 5, 7, 9, 10],
    };
    const hz = (m) => 440 * Math.pow(2, (m - 69) / 12);

    function rng(seed) {
        let a = (seed >>> 0) || 1;
        return function () {
            a = (a + 0x6D2B79F5) >>> 0;
            let t = a;
            t = Math.imul(t ^ (t >>> 15), t | 1);
            t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }
    const pick = (rnd, list) => list[Math.floor(rnd() * list.length) % list.length];

    /** The midi note of scale degree `deg` (0 = the tonic; may be negative or past 6). */
    function degNote(tonic, scale, deg) {
        const o = Math.floor(deg / 7);
        const i = ((deg % 7) + 7) % 7;
        return tonic + o * 12 + scale[i];
    }

    /** A chord on degree `d`: its notes' degrees (triad, 7th, 9th). */
    function chordDegs(d, size) {
        return [d, d + 2, d + 4, d + 6, d + 8].slice(0, size || 3);
    }

    /** Notes of a chord voiced near `center` (each moved by octaves; closest to the last voicing). */
    function voice(tonic, scale, d, size, center) {
        return chordDegs(d, size).map((x) => {
            let m = degNote(tonic, scale, x);
            while (m < center - 6) m += 12;
            while (m >= center + 6) m -= 12;
            return m;
        }).sort((a, b) => a - b);
    }

    // ------------------------------------------------------------------
    // The instruments (Web Audio, on an OfflineAudioContext)
    // ------------------------------------------------------------------

    function kit(ctx, rnd, opts) {
        const end = ctx.length / ctx.sampleRate;
        const noise = ctx.createBuffer(1, ctx.sampleRate * 2, ctx.sampleRate);
        const nd = noise.getChannelData(0);
        for (let i = 0; i < nd.length; i++) nd[i] = rnd() * 2 - 1;

        // master: (warm filter) → glue compressor → limiter → out
        const master = ctx.createGain();
        master.gain.value = 0.9;
        let head = master;
        if (opts.warm) {
            const lp = ctx.createBiquadFilter();
            lp.type = 'lowpass';
            lp.frequency.value = opts.warm;
            lp.Q.value = 0.5;
            head.connect(lp);
            head = lp;
        }
        const glue = ctx.createDynamicsCompressor();
        glue.threshold.value = -16;
        glue.ratio.value = 3;
        glue.attack.value = 0.012;
        glue.release.value = 0.2;
        const limit = ctx.createDynamicsCompressor();
        limit.threshold.value = -4;
        limit.knee.value = 0;
        limit.ratio.value = 20;
        limit.attack.value = 0.002;
        limit.release.value = 0.08;
        head.connect(glue);
        glue.connect(limit);
        limit.connect(ctx.destination);

        // reverb: a made-up room (noise fading away), sent from each strip
        const room = ctx.createConvolver();
        const len = Math.floor(ctx.sampleRate * (opts.room || 1.8));
        const ir = ctx.createBuffer(2, len, ctx.sampleRate);
        for (let c = 0; c < 2; c++) {
            const d = ir.getChannelData(c);
            for (let i = 0; i < len; i++) d[i] = (rnd() * 2 - 1) * Math.pow(1 - i / len, 2.6);
        }
        room.buffer = ir;
        const wet = ctx.createGain();
        wet.gain.value = opts.wet === undefined ? 0.3 : opts.wet;
        room.connect(wet);
        wet.connect(master);

        // the pumping bus (dance music's "sidechain"): ducks on every beat
        const pump = ctx.createGain();
        pump.connect(master);

        /** A mixer channel: volume, pan, reverb send, pumped or not. */
        function strip(vol, pan, send, pumped) {
            const g = ctx.createGain();
            g.gain.value = vol;
            const p = ctx.createStereoPanner();
            p.pan.value = pan || 0;
            g.connect(p);
            p.connect(pumped ? pump : master);
            if (send) {
                const s = ctx.createGain();
                s.gain.value = send;
                p.connect(s);
                s.connect(room);
            }
            return g;
        }

        const stopAt = (node, t) => node.stop(Math.min(end, t));

        function noiseSrc(t, dur) {
            const s = ctx.createBufferSource();
            s.buffer = noise;
            s.loop = true;
            s.start(t, rnd() * 1.4);
            stopAt(s, t + dur + 0.05);
            return s;
        }
        function filt(type, f, q) {
            const b = ctx.createBiquadFilter();
            b.type = type;
            b.frequency.value = f;
            if (q !== undefined) b.Q.value = q;
            return b;
        }
        /** A gain that hits `peak` and dies away (tau: seconds to fall to a third). */
        function hit(t, peak, attack, tau, out) {
            const g = ctx.createGain();
            g.gain.setValueAtTime(0, t);
            g.gain.linearRampToValueAtTime(peak, t + attack);
            g.gain.setTargetAtTime(0, t + attack, tau);
            g.connect(out);
            return g;
        }
        /** A held note's gain: up, held, let go at `off`. */
        function held(t, off, peak, attack, release, out, decayTo) {
            const g = ctx.createGain();
            g.gain.setValueAtTime(0, t);
            g.gain.linearRampToValueAtTime(peak, t + attack);
            if (decayTo !== undefined) g.gain.setTargetAtTime(peak * decayTo, t + attack, Math.max(0.05, (off - t) * 0.5));
            g.gain.setTargetAtTime(0, Math.max(t + attack, off), release / 3);
            g.connect(out);
            return g;
        }
        function osc(type, f, t, stop) {
            const o = ctx.createOscillator();
            o.type = type;
            o.frequency.setValueAtTime(f, t);
            o.start(t);
            stopAt(o, stop);
            return o;
        }

        const K = { ctx, strip, end };

        K.kick = function (out, t, vel, tone) {
            tone = tone || 1;
            const o = osc('sine', 150 * tone, t, t + 0.6);
            o.frequency.exponentialRampToValueAtTime(46 * tone, t + 0.1);
            o.connect(hit(t, vel, 0.002, 0.13, out));
            const n = noiseSrc(t, 0.02);
            const f = filt('highpass', 2500);
            n.connect(f);
            f.connect(hit(t, vel * 0.25, 0.001, 0.006, out));
        };
        K.snare = function (out, t, vel, len) {
            const n = noiseSrc(t, 0.4);
            const bp = filt('bandpass', 1900, 0.8);
            const hp = filt('highpass', 800);
            n.connect(bp);
            bp.connect(hp);
            hp.connect(hit(t, vel * 0.9, 0.001, (len || 1) * 0.06, out));
            const o = osc('triangle', 190, t, t + 0.25);
            o.frequency.exponentialRampToValueAtTime(150, t + 0.08);
            o.connect(hit(t, vel * 0.55, 0.001, 0.03, out));
        };
        K.clap = function (out, t, vel) {
            const n = noiseSrc(t, 0.35);
            const bp = filt('bandpass', 1150, 1.3);
            n.connect(bp);
            const g = ctx.createGain();
            g.gain.setValueAtTime(0, t);
            [0, 0.011, 0.022].forEach((d) => {
                g.gain.setValueAtTime(vel, t + d);
                g.gain.setTargetAtTime(vel * 0.15, t + d + 0.001, 0.004);
            });
            g.gain.setValueAtTime(vel * 0.7, t + 0.031);
            g.gain.setTargetAtTime(0, t + 0.032, 0.05);
            bp.connect(g);
            g.connect(out);
        };
        K.hat = function (out, t, vel, open) {
            const n = noiseSrc(t, open ? 0.5 : 0.1);
            const hp = filt('highpass', 7200);
            const bp = filt('bandpass', 10000, 0.6);
            n.connect(hp);
            hp.connect(bp);
            bp.connect(hit(t, vel, 0.001, open ? 0.1 : 0.016, out));
        };
        K.shaker = function (out, t, vel) {
            const n = noiseSrc(t, 0.12);
            const bp = filt('bandpass', 5600, 1.1);
            n.connect(bp);
            bp.connect(hit(t, vel, 0.012, 0.025, out));
        };
        K.block = function (out, t, vel, f) {
            const o = osc('sine', f || 900, t, t + 0.15);
            o.connect(hit(t, vel, 0.001, 0.025, out));
        };
        K.tom = function (out, t, vel, f) {
            const o = osc('sine', f * 1.7, t, t + 0.9);
            o.frequency.exponentialRampToValueAtTime(f, t + 0.12);
            o.connect(hit(t, vel, 0.002, 0.2, out));
            const n = noiseSrc(t, 0.2);
            const lp = filt('lowpass', 900);
            n.connect(lp);
            lp.connect(hit(t, vel * 0.35, 0.001, 0.04, out));
        };
        K.crash = function (out, t, vel, len) {
            const n = noiseSrc(t, (len || 1.6) + 0.2);
            const hp = filt('highpass', 4800);
            n.connect(hp);
            hp.connect(hit(t, vel, 0.003, (len || 1.6) / 3, out));
        };
        K.riser = function (out, t, dur, vel) {
            const n = noiseSrc(t, dur);
            const bp = filt('bandpass', 400, 2);
            bp.frequency.setValueAtTime(400, t);
            bp.frequency.exponentialRampToValueAtTime(7000, t + dur);
            n.connect(bp);
            const g = ctx.createGain();
            g.gain.setValueAtTime(0.0001, t);
            g.gain.exponentialRampToValueAtTime(vel, t + dur);
            g.gain.setValueAtTime(0, Math.min(end, t + dur + 0.01));
            bp.connect(g);
            g.connect(out);
        };
        K.sleigh = function (out, t, vel) {
            const n = noiseSrc(t, 0.25);
            const bp = filt('bandpass', 9000, 2.5);
            n.connect(bp);
            bp.connect(hit(t, vel, 0.004, 0.05, out));
            [5200, 6650, 7900].forEach((f, i) => {
                const o = osc('sine', f * (1 + (rnd() - 0.5) * 0.01), t, t + 0.3);
                o.connect(hit(t + i * 0.004, vel * 0.12, 0.001, 0.04, out));
            });
        };
        K.crackle = function (out, from, to, vel) {
            // vinyl: rare ticks over a quiet hiss
            const n = noiseSrc(from, to - from);
            const bp = filt('bandpass', 2500, 0.4);
            n.connect(bp);
            const g = ctx.createGain();
            g.gain.value = vel * 0.25;
            bp.connect(g);
            g.connect(out);
            for (let t = from; t < to; t += 0.05 + rnd() * 0.35) {
                const c = noiseSrc(t, 0.004);
                const hp = filt('highpass', 3000);
                c.connect(hp);
                hp.connect(hit(t, vel * (0.4 + rnd() * 1.4), 0.0005, 0.0015, out));
            }
        };

        // ---- pitched ----
        K.sub = function (out, t, m, dur, vel) {
            const o = osc('sine', hz(m), t, t + dur + 0.3);
            const o2 = osc('triangle', hz(m) * 2, t, t + dur + 0.3);
            const g = held(t, t + dur, vel, 0.006, 0.08, out, 0.75);
            o.connect(g);
            const g2 = ctx.createGain();
            g2.gain.value = 0.12;
            o2.connect(g2);
            g2.connect(g);
        };
        K.boom = function (out, t, m, dur, vel) {
            // an 808: a slide down into a long low note
            const o = osc('sine', hz(m + 7), t, t + dur + 0.4);
            o.frequency.exponentialRampToValueAtTime(hz(m), t + 0.05);
            const ws = ctx.createWaveShaper();
            const curve = new Float32Array(256);
            for (let i = 0; i < 256; i++) {
                const x = i / 127.5 - 1;
                curve[i] = Math.tanh(x * 1.8);
            }
            ws.curve = curve;
            o.connect(ws);
            ws.connect(held(t, t + dur, vel, 0.004, 0.12, out, 0.6));
        };
        K.sawBass = function (out, t, m, dur, vel, bright) {
            const o = osc('sawtooth', hz(m), t, t + dur + 0.2);
            const lp = filt('lowpass', 300, 5);
            lp.frequency.setValueAtTime(300 + 2200 * (bright || 0.5), t);
            lp.frequency.setTargetAtTime(260, t, 0.07);
            o.connect(lp);
            lp.connect(held(t, t + dur, vel, 0.004, 0.05, out, 0.8));
        };
        K.pluckBass = function (out, t, m, dur, vel) {
            const o = osc('triangle', hz(m), t, t + dur + 0.3);
            const lp = filt('lowpass', 1100, 1);
            o.connect(lp);
            lp.connect(hit(t, vel, 0.004, Math.min(0.35, dur * 0.6 + 0.1), out));
        };
        K.pad = function (out, t, notes, dur, vel, o) {
            o = o || {};
            const lp = filt('lowpass', o.cutoff || 1600, 0.7);
            lp.connect(held(t, t + dur, vel, o.attack || 0.25, o.release || 0.6, out));
            notes.forEach((m) => {
                [-1, 1].forEach((side) => {
                    const v = osc(o.wave || 'sawtooth', hz(m), t, t + dur + (o.release || 0.6) + 0.2);
                    v.detune.value = side * (o.detune || 8);
                    const g = ctx.createGain();
                    g.gain.value = 1 / (notes.length * 2.2);
                    v.connect(g);
                    g.connect(lp);
                });
            });
        };
        K.strings = function (out, t, notes, dur, vel) {
            const lp = filt('lowpass', 2000, 0.6);
            lp.connect(held(t, t + dur, vel, 0.45, 0.8, out));
            const lfo = osc('sine', 5.2, t, t + dur + 1);
            const depth = ctx.createGain();
            depth.gain.value = 7; // cents
            lfo.connect(depth);
            notes.forEach((m) => {
                [-6, 0, 6].forEach((det) => {
                    const v = osc('sawtooth', hz(m), t, t + dur + 1);
                    v.detune.value = det;
                    depth.connect(v.detune);
                    const g = ctx.createGain();
                    g.gain.value = 1 / (notes.length * 3);
                    v.connect(g);
                    g.connect(lp);
                });
            });
        };
        K.ep = function (out, t, m, dur, vel) {
            // an electric piano: a soft FM bell that fades
            const f = hz(m);
            const car = osc('sine', f, t, t + dur + 0.6);
            const mod = osc('sine', f, t, t + dur + 0.6);
            const idx = ctx.createGain();
            idx.gain.setValueAtTime(f * 2.2, t);
            idx.gain.setTargetAtTime(f * 0.25, t, 0.25);
            mod.connect(idx);
            idx.connect(car.frequency);
            const g = held(t, t + dur, vel, 0.004, 0.25, out, 0.35);
            car.connect(g);
        };
        K.piano = function (out, t, m, dur, vel) {
            const f = hz(m);
            const decay = 0.9 * Math.pow(0.97, m - 60);
            [[1, 1, 1], [2, 0.38, 0.6], [3, 0.14, 0.4], [4, 0.06, 0.3]].forEach(([n, a, d]) => {
                const o = osc(n === 1 ? 'triangle' : 'sine', f * n * (1 + (n - 1) * 0.0008), t, t + dur + 0.5);
                const g = held(t, t + dur, vel * a, 0.003, 0.18, out);
                g.gain.setTargetAtTime(0, t + 0.004, decay * d);
                o.connect(g);
            });
            const n = noiseSrc(t, 0.03);
            const bp = filt('bandpass', f * 3, 1);
            n.connect(bp);
            bp.connect(hit(t, vel * 0.08, 0.001, 0.008, out));
        };
        K.pluck = function (out, t, m, dur, vel, bright) {
            const o = osc('sawtooth', hz(m), t, t + Math.max(dur, 0.4) + 0.2);
            const o2 = osc('square', hz(m) * 1.003, t, t + Math.max(dur, 0.4) + 0.2);
            const lp = filt('lowpass', 500, 3);
            lp.frequency.setValueAtTime(800 + 5200 * (bright || 0.6), t);
            lp.frequency.setTargetAtTime(500, t, 0.06);
            const g2 = ctx.createGain();
            g2.gain.value = 0.4;
            o.connect(lp);
            o2.connect(g2);
            g2.connect(lp);
            lp.connect(hit(t, vel * 0.5, 0.002, 0.12 + Math.min(0.2, dur * 0.3), out));
        };
        K.marimba = function (out, t, m, dur, vel) {
            const f = hz(m);
            const o = osc('sine', f, t, t + 1);
            o.connect(hit(t, vel, 0.002, 0.16, out));
            const o2 = osc('sine', f * 4, t, t + 0.3);
            o2.connect(hit(t, vel * 0.22, 0.001, 0.03, out));
        };
        K.bell = function (out, t, m, dur, vel) {
            const f = hz(m);
            [[1, 1, 0.8], [2.76, 0.35, 0.35], [5.4, 0.18, 0.18], [8.93, 0.07, 0.1]].forEach(([r, a, d]) => {
                const o = osc('sine', f * r, t, t + 3);
                o.connect(hit(t, vel * a, 0.002, d, out));
            });
        };
        K.lead = function (out, t, m, dur, vel, o) {
            o = o || {};
            const v = osc(o.wave || 'square', hz(m), t, t + dur + 0.3);
            const lfo = osc('sine', 5.5, t, t + dur + 0.3);
            const depth = ctx.createGain();
            depth.gain.setValueAtTime(0, t);
            depth.gain.linearRampToValueAtTime(o.vibrato || 9, t + Math.min(dur, 0.35));
            lfo.connect(depth);
            depth.connect(v.detune);
            const lp = filt('lowpass', o.cutoff || 2400, 1);
            v.connect(lp);
            lp.connect(held(t, t + dur, vel, o.attack || 0.012, 0.09, out, 0.8));
        };
        K.clav = function (out, t, m, dur, vel) {
            const v = osc('square', hz(m), t, t + 0.4);
            const bp = filt('bandpass', 1300, 2.2);
            const hp = filt('highpass', 300);
            v.connect(hp);
            hp.connect(bp);
            bp.connect(hit(t, vel, 0.002, Math.min(0.08, dur * 0.4 + 0.02), out));
        };
        K.stab = function (out, t, notes, dur, vel) {
            const lp = filt('lowpass', 2600, 1);
            lp.connect(hit(t, vel, 0.004, Math.min(0.12, dur * 0.5), out));
            notes.forEach((m) => {
                const v = osc('sawtooth', hz(m), t, t + 0.6);
                const g = ctx.createGain();
                g.gain.value = 1 / notes.length;
                v.connect(g);
                g.connect(lp);
            });
        };

        // A plucked string (Karplus-Strong), one buffer per pitch, re-used
        const strings = new Map();
        K.string = function (out, t, m, dur, vel, bright) {
            const key = m + '|' + (bright || 0.5);
            let buf = strings.get(key);
            if (!buf) {
                const sr = ctx.sampleRate;
                const n = Math.floor(sr * 2.4);
                buf = ctx.createBuffer(1, n, sr);
                const d = buf.getChannelData(0);
                const N = Math.max(2, Math.round(sr / hz(m)));
                const line = new Float32Array(N);
                let prev = 0;
                for (let i = 0; i < N; i++) {
                    const x = rnd() * 2 - 1;
                    prev = prev + (x - prev) * (0.35 + 0.6 * (bright || 0.5));
                    line[i] = prev;
                }
                const damp = 0.996 - Math.max(0, m - 60) * 0.0006;
                let idx = 0;
                for (let i = 0; i < n; i++) {
                    const next = (idx + 1) % N;
                    const y = line[idx];
                    d[i] = y;
                    line[idx] = damp * 0.5 * (y + line[next]);
                    idx = next;
                }
                strings.set(key, buf);
            }
            const s = ctx.createBufferSource();
            s.buffer = buf;
            s.start(t);
            stopAt(s, t + Math.min(2.4, dur + 0.3));
            const g = held(t, t + Math.min(2.3, dur), vel, 0.001, 0.12, out);
            s.connect(g);
        };

        K.pumpAt = function (t, beat) {
            pump.gain.setValueAtTime(0.38, t);
            pump.gain.setTargetAtTime(1, t + 0.01, beat * 0.16);
        };

        return K;
    }

    // ------------------------------------------------------------------
    // The styles
    // ------------------------------------------------------------------

    /*
     * Each style: bpm (lowest, highest), scale, keys (tonic pitch classes),
     * progressions (scale degrees, one chord a bar), chord size, swing, the
     * room, and setup(K) → its mixer channels, bar(P) → the notes of one bar,
     * last(P, t) → the final chord. P: the bar's helpers (see play()).
     */
    const STYLES = [
        {
            key: 'lofi', ring: 2.2, name: 'Lo-fi chill', icon: 'bx-coffee', about: 'Warm, dusty, laid back. Cafés, study, slow days.',
            bpm: [76, 86], scale: 'major', keys: [2, 5, 7, 9, 10], size: 4, swing: 0.16, room: 1.6, wet: 0.28, warm: 5200,
            progs: [[1, 4, 0, 5], [3, 2, 1, 0], [0, 5, 1, 4], [3, 4, 2, 5]],
            setup: (K) => ({ kick: K.strip(0.85), snare: K.strip(0.32, 0, 0.15), hat: K.strip(0.13, 0.25), keys: K.strip(0.34, -0.1, 0.35), bass: K.strip(0.5), lead: K.strip(0.16, 0.2, 0.4), dust: K.strip(0.5, 0) }),
            bar(P) {
                const { K, ch } = P;
                [0, 7, 10].forEach((s, i) => P.on(s) && K.kick(ch.kick, P.at(s), i ? 0.75 : 0.95, 0.95));
                [4, 12].forEach((s) => P.on(s) && K.snare(ch.snare, P.at(s), 0.8, 1.3));
                for (let s = 0; s < 16; s += 2) P.on(s) && K.hat(ch.hat, P.at(s), s % 4 ? 0.5 : 0.85);
                P.chordAt(0, 10, (t, m, d) => K.ep(ch.keys, t, m, d, 0.5));
                if (P.alt) P.chordAt(10, 6, (t, m, d) => K.ep(ch.keys, t, m, d, 0.32));
                P.bass([[0, 6, 0], [7, 3, 0], [10, 4, 4]], (t, m, d) => K.sub(ch.bass, t, m, d, 0.85));
                if (P.part === 'B') P.melody((t, m, d) => K.ep(ch.lead, t, m, Math.min(d, 0.6), 0.55));
                K.crackle(ch.dust, P.t0, Math.min(P.end, P.t0 + 16 * P.step), 0.05);
            },
            last(P, t) { P.final((m) => P.K.ep(P.ch.keys, t, m, 2.5, 0.45)); P.K.sub(P.ch.bass, t, P.root(), 1.5, 0.7); },
        },
        {
            key: 'pop', ring: 1.2, name: 'Upbeat pop', icon: 'bx-party', about: 'Bright and catchy. Promos, launches, good news.',
            bpm: [110, 122], scale: 'major', keys: [0, 2, 5, 7, 9], size: 3, room: 1.3, wet: 0.2,
            progs: [[0, 4, 5, 3], [5, 3, 0, 4], [0, 5, 3, 4], [3, 0, 4, 5]],
            setup: (K) => ({ kick: K.strip(0.95), clap: K.strip(0.4, 0, 0.2), hat: K.strip(0.12, 0.3), chords: K.strip(0.3, -0.15, 0.25, true), pad: K.strip(0.12, 0, 0.3, true), bass: K.strip(0.42, 0, 0, true), lead: K.strip(0.2, 0.15, 0.3), fx: K.strip(0.18, 0, 0.3) }),
            bar(P) {
                const { K, ch } = P;
                [0, 6, 8].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), s === 6 ? 0.7 : 1));
                [4, 12].forEach((s) => P.on(s) && K.clap(ch.clap, P.at(s), 0.9));
                for (let s = 0; s < 16; s += 2) P.on(s) && K.hat(ch.hat, P.at(s), s % 4 ? 0.9 : 0.5);
                if (P.on(14) && P.fill) K.hat(ch.hat, P.at(14), 0.8, true);
                P.chordAt([0, 3, 6, 10, 12], 2, (t, m, d) => K.pluck(ch.chords, t, m, d, 0.6, 0.55));
                P.chordAt(0, 16, (t, m, d) => K.pad(ch.pad, t, [m], d, 0.6, { wave: 'triangle', cutoff: 2200 }), true);
                P.bass([[0, 2, 0], [2, 2, 0], [4, 2, 0], [6, 2, 7], [8, 2, 0], [10, 2, 0], [12, 2, 0], [14, 2, 7]], (t, m, d) => K.sawBass(ch.bass, t, m, d, 0.6, 0.35));
                if (P.part === 'B') P.melody((t, m, d) => K.lead(ch.lead, t, m + 12, d, 0.5, { wave: 'triangle', cutoff: 3500 }));
                if (P.fill) for (let s = 12; s < 16; s++) P.on(s) && K.snare(ch.clap, P.at(s), 0.25 + 0.15 * (s - 12));
                for (let b = 0; b < 4; b++) P.on(b * 4) && K.pumpAt(P.at(b * 4), P.beat);
            },
            last(P, t) { P.K.kick(P.ch.kick, t, 1); P.K.crash(P.ch.fx, t, 0.6, 1.4); P.final((m) => P.K.pluck(P.ch.chords, t, m, 1.4, 0.7, 0.4)); P.K.sawBass(P.ch.bass, t, P.root(), 0.9, 0.5, 0.2); },
        },
        {
            key: 'tropical', ring: 1.2, name: 'Summer / tropical', icon: 'bx-sun', about: 'Island breeze, marimba and shakers. Beach, travel, summer sale.',
            bpm: [100, 112], scale: 'major', keys: [0, 2, 5, 7, 9], size: 3, room: 1.4, wet: 0.24,
            progs: [[5, 3, 0, 4], [0, 4, 5, 3], [3, 4, 0, 5], [0, 3, 4, 3]],
            setup: (K) => ({ kick: K.strip(0.8), snap: K.strip(0.35, 0.1, 0.25), shake: K.strip(0.12, -0.35), block: K.strip(0.18, 0.4, 0.2), chords: K.strip(0.28, -0.2, 0.3, true), bass: K.strip(0.45, 0, 0, true), lead: K.strip(0.34, 0.15, 0.3), fx: K.strip(0.2, 0, 0.3) }),
            bar(P) {
                const { K, ch } = P;
                [0, 4, 8, 12].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), 0.85));
                [4, 12].forEach((s) => P.on(s) && K.clap(ch.snap, P.at(s), 0.75));
                for (let s = 0; s < 16; s++) P.on(s) && K.shaker(ch.shake, P.at(s), s % 2 ? 0.9 : 0.55);
                [3, 6, 11, 14].forEach((s) => P.on(s) && K.block(ch.block, P.at(s), 0.7, s === 6 || s === 14 ? 1250 : 950));
                P.chordAt([2, 6, 10, 14], 2, (t, m, d) => K.pluck(ch.chords, t, m, d, 0.55, 0.45));
                P.bass([[0, 3, 0], [3, 1, 0], [6, 2, 4], [8, 3, 0], [11, 1, 7], [14, 2, 4]], (t, m, d) => K.pluckBass(ch.bass, t, m, d, 0.9));
                if (P.part === 'B' || P.bars <= 4) P.melody((t, m, d) => K.marimba(ch.lead, t, m + 12, d, 0.7));
                for (let b = 0; b < 4; b++) P.on(b * 4) && K.pumpAt(P.at(b * 4), P.beat);
            },
            last(P, t) { P.K.kick(P.ch.kick, t, 0.9); P.final((m) => P.K.marimba(P.ch.lead, t, m + 12, 1, 0.5)); P.final((m) => P.K.pluck(P.ch.chords, t, m, 1, 0.5, 0.3)); P.K.pluckBass(P.ch.bass, t, P.root(), 1, 0.9); },
        },
        {
            key: 'corporate', ring: 2.4, name: 'Business / inspiring', icon: 'bx-briefcase', about: 'Clean piano and a steady pulse. Services, tips, trust.',
            bpm: [96, 110], scale: 'major', keys: [0, 2, 4, 7, 9], size: 3, room: 2.0, wet: 0.3,
            progs: [[0, 4, 5, 3], [3, 0, 4, 5], [0, 3, 5, 4], [5, 3, 0, 4]],
            setup: (K) => ({ kick: K.strip(0.75), clap: K.strip(0.3, 0, 0.3), shake: K.strip(0.1, 0.3), piano: K.strip(0.36, -0.1, 0.3), pad: K.strip(0.14, 0, 0.4), bass: K.strip(0.4), lead: K.strip(0.2, 0.2, 0.45), fx: K.strip(0.18, 0, 0.4) }),
            bar(P) {
                const { K, ch } = P;
                if (P.i > 0 || P.bars <= 3) {
                    [0, 8, 10].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), s === 10 ? 0.6 : 0.9));
                    [4, 12].forEach((s) => P.on(s) && K.clap(ch.clap, P.at(s), 0.7));
                    for (let s = 0; s < 16; s += 2) P.on(s) && K.shaker(ch.shake, P.at(s), s % 4 ? 0.9 : 0.6);
                }
                P.arp([0, 1, 2, 3, 2, 1, 0, 1], 2, (t, m, d) => K.piano(ch.piano, t, m, d * 1.6, 0.5));
                P.chordAt(0, 16, (t, m, d) => K.pad(ch.pad, t, [m], d, 0.55, { wave: 'triangle', cutoff: 1800, attack: 0.4 }), true);
                P.bass([[0, 4, 0], [4, 4, 0], [8, 4, 0], [12, 4, 4]], (t, m, d) => K.pluckBass(ch.bass, t, m, d, 0.85));
                if (P.part === 'B') P.melody((t, m, d) => K.bell(ch.lead, t, m + 12, d, 0.32));
            },
            last(P, t) { P.final((m) => P.K.piano(P.ch.piano, t, m, 2.5, 0.55)); P.final((m) => P.K.piano(P.ch.piano, t, m - 12, 2.5, 0.35)); P.K.crash(P.ch.fx, t, 0.35, 2); P.K.pluckBass(P.ch.bass, t, P.root(), 1.5, 0.9); },
        },
        {
            key: 'epic', ring: 2.6, name: 'Epic / cinematic', icon: 'bx-landscape', about: 'Big drums and strings. Reveals, countdowns, big news.',
            bpm: [84, 96], scale: 'minor', keys: [0, 2, 4, 7, 9], size: 3, room: 3.0, wet: 0.38,
            progs: [[0, 5, 2, 6], [0, 6, 5, 6], [0, 3, 5, 4], [5, 6, 0, 0]],
            setup: (K) => ({ drum: K.strip(0.75, 0, 0.3), snare: K.strip(0.4, 0, 0.45), strings: K.strip(0.34, 0, 0.45), low: K.strip(0.3, 0, 0.2), bass: K.strip(0.4), lead: K.strip(0.18, 0.1, 0.5), fx: K.strip(0.3, 0, 0.5) }),
            bar(P) {
                const { K, ch } = P;
                [[0, 1, 62], [3, 0.6, 74], [6, 0.8, 62], [8, 1, 55], [11, 0.6, 74], [14, 0.7, 88]].forEach(([s, v, f]) => P.on(s) && K.tom(ch.drum, P.at(s), v, f));
                if (P.on(12)) K.snare(ch.snare, P.at(12), 0.9, 2.2);
                if (P.i % 4 === 0 && P.on(0)) K.crash(ch.fx, P.at(0), 0.25, 2.4);
                P.chordAt(0, 16, (t, m, d) => K.strings(ch.strings, t, [m], d, 0.6), true);
                for (let s = 0; s < 16; s += 2) P.on(s) && K.pluck(ch.low, P.at(s), P.root() + 12 + (s % 8 === 6 ? 7 : 0), P.step * 1.6, 0.7, 0.3);
                P.bass([[0, 16, 0]], (t, m, d) => K.sub(ch.bass, t, m, d, 0.8));
                if (P.part === 'B') P.melody((t, m, d) => K.strings(ch.lead, t, [m + 12], d, 0.6));
                if (P.fill) for (let s = 8; s < 16; s++) P.on(s) && K.tom(ch.drum, P.at(s), 0.3 + 0.08 * (s - 8), 110);
            },
            last(P, t) { P.K.tom(P.ch.drum, t, 1, 50); P.K.crash(P.ch.fx, t, 0.5, 3); P.final((m) => P.K.strings(P.ch.strings, t, [m], 2.5, 0.7)); P.K.sub(P.ch.bass, t, P.root(), 2, 0.9); },
        },
        {
            key: 'hiphop', ring: 1.6, name: 'Hip hop', icon: 'bx-microphone', about: 'Head-nodding beat, deep 808. Streetwear, food, youth.',
            bpm: [86, 96], scale: 'minor', keys: [0, 1, 3, 5, 8], size: 3, swing: 0.1, room: 1.2, wet: 0.2,
            progs: [[0, 5, 3, 4], [0, 3, 5, 6], [0, 0, 5, 4], [5, 3, 0, 0]],
            setup: (K) => ({ kick: K.strip(1), snare: K.strip(0.45, 0, 0.15), hat: K.strip(0.14, 0.3), keys: K.strip(0.2, -0.2, 0.3), bass: K.strip(0.6), lead: K.strip(0.22, 0.25, 0.35) }),
            bar(P) {
                const { K, ch } = P;
                [0, 3, 8, 10].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), s === 3 ? 0.6 : 1, 0.9));
                [4, 12].forEach((s) => P.on(s) && K.snare(ch.snare, P.at(s), 1, 1.5));
                for (let s = 0; s < 16; s += 2) P.on(s) && K.hat(ch.hat, P.at(s), s % 4 ? 0.6 : 0.9);
                if (P.fill) [13, 14, 15].forEach((s) => P.on(s) && K.hat(ch.hat, P.at(s), 0.6));
                P.chordAt(0, 16, (t, m, d) => K.pad(ch.keys, t, [m], d, 0.7, { wave: 'triangle', cutoff: 1300, attack: 0.05 }), true);
                P.bass([[0, 6, 0], [8, 2, 0], [10, 5, 0]], (t, m, d) => K.boom(ch.bass, t, m, d, 0.8));
                P.melody((t, m, d) => K.bell(ch.lead, t, m + 12, d, 0.4));
            },
            last(P, t) { P.K.kick(P.ch.kick, t, 1, 0.9); P.K.boom(P.ch.bass, t, P.root(), 1.6, 0.8); P.final((m) => P.K.bell(P.ch.lead, t, m + 12, 1, 0.28)); },
        },
        {
            key: 'acoustic', ring: 1.8, name: 'Acoustic', icon: 'bx-leaf', about: 'Strummed guitar and claps. Farm, home, honest stories.',
            bpm: [92, 108], scale: 'major', keys: [0, 2, 4, 7, 9], size: 3, room: 1.4, wet: 0.22,
            progs: [[0, 4, 5, 3], [0, 3, 0, 4], [3, 0, 4, 5], [0, 5, 3, 4]],
            setup: (K) => ({ kick: K.strip(0.6), clap: K.strip(0.3, 0.1, 0.3), shake: K.strip(0.12, -0.3), gtr: K.strip(0.55, -0.12, 0.25), gtr2: K.strip(0.3, 0.3, 0.3), bass: K.strip(0.38), lead: K.strip(0.15, 0.15, 0.4) }),
            bar(P) {
                const { K, ch } = P;
                [0, 8].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), 0.8, 0.9));
                [4, 12].forEach((s) => P.on(s) && K.clap(ch.clap, P.at(s), 0.6));
                for (let s = 0; s < 16; s += 2) P.on(s) && K.shaker(ch.shake, P.at(s), s % 4 ? 0.9 : 0.5);
                // down, down-up, up-down-up
                [[0, 1, 1], [4, 1, 0.8], [6, -1, 0.6], [10, -1, 0.6], [12, 1, 0.8], [14, -1, 0.55]].forEach(([s, dir, v]) => P.on(s) && P.strum(P.at(s), dir, (t, m) => K.string(ch.gtr, t, m, P.step * 4, v * 0.5, 0.55)));
                P.bass([[0, 6, 0], [8, 6, 4]], (t, m, d) => K.pluckBass(ch.bass, t, m, d, 0.8));
                if (P.part === 'B') P.melody((t, m, d) => K.string(ch.gtr2, t, m + 12, d, 0.5, 0.8));
            },
            last(P, t) { P.strum(t, 1, (tt, m) => P.K.string(P.ch.gtr, tt, m, 2.3, 0.55, 0.5)); P.K.pluckBass(P.ch.bass, t, P.root(), 1.5, 0.8); P.K.kick(P.ch.kick, t, 0.7); },
        },
        {
            key: 'dance', ring: 1.6, name: 'Dance / EDM', icon: 'bx-music', about: 'Four on the floor, pumping. Events, gyms, big sales.',
            bpm: [122, 128], scale: 'minor', keys: [0, 2, 5, 7, 9], size: 3, room: 1.6, wet: 0.22,
            progs: [[0, 5, 2, 6], [5, 6, 0, 0], [0, 3, 5, 6], [5, 3, 0, 6]],
            setup: (K) => ({ kick: K.strip(1), clap: K.strip(0.38, 0, 0.25), hat: K.strip(0.14, 0.25), pad: K.strip(0.26, 0, 0.3, true), bass: K.strip(0.4, 0, 0, true), lead: K.strip(0.22, 0.2, 0.3, true), fx: K.strip(0.25, 0, 0.3) }),
            bar(P) {
                const { K, ch } = P;
                [0, 4, 8, 12].forEach((s) => { if (P.on(s)) { K.kick(ch.kick, P.at(s), 1); K.pumpAt(P.at(s), P.beat); } });
                [4, 12].forEach((s) => P.on(s) && K.clap(ch.clap, P.at(s), 0.9));
                [2, 6, 10, 14].forEach((s) => P.on(s) && K.hat(ch.hat, P.at(s), 0.9, true));
                for (let s = 0; s < 16; s++) P.on(s) && s % 2 && K.hat(ch.hat, P.at(s), 0.35);
                P.chordAt(0, 16, (t, m, d) => K.pad(ch.pad, t, [m], d, 0.75, { cutoff: 2600, attack: 0.02, detune: 12 }), true);
                [2, 6, 10, 14].forEach((s) => P.on(s) && K.sawBass(ch.bass, P.at(s), P.root(), P.step * 2, 0.7, 0.4));
                if (P.part === 'B') P.arp([0, 1, 2, 3, 2, 1, 2, 3, 0, 1, 2, 3, 2, 1, 2, 3], 1, (t, m, d) => K.pluck(ch.lead, t, m + 12, d, 0.55, 0.75));
                if (P.fill) for (let s = 8; s < 16; s++) P.on(s) && K.snare(ch.clap, P.at(s), 0.2 + 0.08 * (s - 8));
                if (P.i === P.bars - 1) K.riser(ch.fx, Math.max(P.t0, P.bodyEnd - P.beat * 4), Math.min(P.beat * 4, P.bodyEnd - P.t0), 0.5);
            },
            last(P, t) { P.K.kick(P.ch.kick, t, 1); P.K.crash(P.ch.fx, t, 0.6, 2); P.final((m) => P.K.pad(P.ch.pad, t, [m], 1.6, 0.6, { cutoff: 2000, attack: 0.01 })); P.K.sawBass(P.ch.bass, t, P.root(), 1, 0.6, 0.2); },
        },
        {
            key: 'pasko', ring: 1.8, name: 'Pasko / Christmas', icon: 'bx-gift', about: 'Sleigh bells, bells and a merry bounce. December posts.',
            bpm: [108, 120], scale: 'major', keys: [0, 2, 5, 7, 10], size: 3, swing: 0.12, room: 1.8, wet: 0.3,
            progs: [[0, 5, 3, 4], [0, 3, 4, 0], [0, 1, 4, 0], [3, 4, 0, 5]],
            setup: (K) => ({ kick: K.strip(0.7), snare: K.strip(0.3, 0, 0.3), bells: K.strip(0.12, 0.35, 0.2), piano: K.strip(0.32, -0.15, 0.3), bass: K.strip(0.38), lead: K.strip(0.3, 0.15, 0.4) }),
            bar(P) {
                const { K, ch } = P;
                [0, 8].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), 0.85));
                [4, 12].forEach((s) => P.on(s) && K.snare(ch.snare, P.at(s), 0.7, 1));
                for (let s = 0; s < 16; s += 2) P.on(s) && K.sleigh(ch.bells, P.at(s), s % 4 ? 0.7 : 1);
                P.chordAt([0, 4, 8, 12], 3, (t, m, d) => K.piano(ch.piano, t, m, d, 0.42));
                P.bass([[0, 4, 0], [4, 4, 2], [8, 4, 4], [12, 4, 5]], (t, m, d) => K.pluckBass(ch.bass, t, m, d, 0.85));
                P.melody((t, m, d) => K.bell(ch.lead, t, m + 12, d, 0.45));
            },
            last(P, t) { P.final((m) => P.K.bell(P.ch.lead, t, m + 12, 2, 0.35)); P.final((m) => P.K.piano(P.ch.piano, t, m, 2, 0.45)); P.K.sleigh(P.ch.bells, t, 1); P.K.pluckBass(P.ch.bass, t, P.root(), 1.5, 0.85); },
        },
        {
            key: 'calm', ring: 2.8, name: 'Calm / ambient', icon: 'bx-water', about: 'Soft pads and far bells, no drums. Wellness, quotes, sunsets.',
            bpm: [66, 76], scale: 'major', keys: [0, 2, 4, 5, 7, 9], size: 4, room: 3.5, wet: 0.5,
            progs: [[0, 2, 3, 0], [3, 0, 5, 4], [0, 3, 0, 3], [5, 3, 0, 4]],
            setup: (K) => ({ pad: K.strip(0.36, 0, 0.5), bell: K.strip(0.2, 0.25, 0.7), bass: K.strip(0.3) }),
            bar(P) {
                const { K, ch } = P;
                P.chordAt(0, 16, (t, m, d) => K.pad(ch.pad, t, [m], d + 0.3, 0.7, { wave: 'triangle', cutoff: 1500, attack: 1.2, release: 1.6, detune: 10 }), true);
                P.bass([[0, 16, 0]], (t, m, d) => K.sub(ch.bass, t, m, d, 0.6));
                P.melody((t, m, d) => K.bell(ch.bell, t, m + 12, d, 0.35), 0.35);
            },
            last(P, t) { P.final((m) => P.K.pad(P.ch.pad, t, [m], 1.4, 0.6, { wave: 'triangle', cutoff: 1300, attack: 0.3, release: 1.6 })); P.K.bell(P.ch.bell, t, P.root() + 36, 2, 0.3); },
        },
        {
            key: 'funk', ring: 1.0, name: 'Funky groove', icon: 'bx-disc', about: 'Slap of a bass, clavinet, 16th hats. Food, fashion, fun.',
            bpm: [100, 112], scale: 'dorian', keys: [0, 2, 4, 7, 9], size: 4, room: 1.0, wet: 0.16,
            progs: [[0, 3, 0, 3], [0, 0, 3, 6], [0, 3, 6, 3], [1, 4, 0, 0]],
            setup: (K) => ({ kick: K.strip(0.9), snare: K.strip(0.4, 0, 0.15), hat: K.strip(0.12, 0.3), clav: K.strip(0.3, -0.25, 0.15), stab: K.strip(0.18, 0.2, 0.25), bass: K.strip(0.45) }),
            bar(P) {
                const { K, ch } = P;
                [0, 3, 10].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), s ? 0.75 : 1));
                [4, 12].forEach((s) => P.on(s) && K.snare(ch.snare, P.at(s), 1, 1.2));
                [7, 15].forEach((s) => P.on(s) && K.snare(ch.snare, P.at(s), 0.22, 0.6));
                for (let s = 0; s < 16; s++) P.on(s) && K.hat(ch.hat, P.at(s), s % 2 ? 0.45 : 0.8, s === 14);
                P.chordAt([2, 6, 9, 14], 1, (t, m, d) => K.clav(ch.clav, t, m, d, 0.6));
                if (P.part === 'B' && P.on(0)) K.stab(ch.stab, P.at(0), P.chord(), P.step * 2, 0.8);
                P.bass([[0, 1, 0], [3, 1, 0], [6, 1, 7], [7, 1, 0], [10, 1, 4], [12, 1, 6], [14, 1, 7]], (t, m, d) => K.sawBass(ch.bass, t, m, d, 0.75, 0.55));
            },
            last(P, t) { P.K.kick(P.ch.kick, t, 1); P.K.stab(P.ch.stab, t, P.chord(0), 0.4, 0.8); P.K.sawBass(P.ch.bass, t, P.root(), 0.6, 0.7, 0.3); P.K.hat(P.ch.hat, t, 0.8, true); },
        },
        {
            key: 'playful', ring: 1.2, name: 'Playful', icon: 'bx-happy-beaming', about: 'Ukulele, claps and a xylophone. Kids, pets, funny posts.',
            bpm: [116, 128], scale: 'major', keys: [0, 2, 5, 7], size: 3, room: 1.0, wet: 0.18,
            progs: [[0, 3, 4, 0], [0, 4, 0, 4], [0, 5, 3, 4], [3, 4, 0, 0]],
            setup: (K) => ({ kick: K.strip(0.7), clap: K.strip(0.38, 0, 0.2), block: K.strip(0.2, 0.35), uke: K.strip(0.5, -0.2, 0.2), bass: K.strip(0.42), lead: K.strip(0.34, 0.2, 0.25) }),
            bar(P) {
                const { K, ch } = P;
                [0, 8].forEach((s) => P.on(s) && K.kick(ch.kick, P.at(s), 0.85, 1.1));
                [4, 12].forEach((s) => P.on(s) && K.clap(ch.clap, P.at(s), 0.85));
                [2, 6, 10, 14].forEach((s) => P.on(s) && K.block(ch.block, P.at(s), 0.6, s % 8 === 2 ? 1300 : 1000));
                [[0, 1], [4, 1], [6, -1], [8, 1], [12, 1], [14, -1]].forEach(([s, dir]) => P.on(s) && P.strum(P.at(s), dir, (t, m) => K.string(ch.uke, t, m + 12, P.step * 2, 0.4, 0.75), 0.008));
                P.bass([[0, 2, 0], [4, 2, 4], [8, 2, 0], [12, 2, 4]], (t, m, d) => K.pluckBass(ch.bass, t, m, d, 0.9));
                P.melody((t, m, d) => K.marimba(ch.lead, t, m + 24, d, 0.6));
            },
            last(P, t) { P.strum(t, 1, (tt, m) => P.K.string(P.ch.uke, tt, m + 12, 1.5, 0.45, 0.7), 0.008); P.K.marimba(P.ch.lead, t, P.root() + 36, 1, 0.6); P.K.kick(P.ch.kick, t, 0.8); P.K.pluckBass(P.ch.bass, t, P.root(), 1, 0.9); },
        },
    ];
    const BY = {};
    STYLES.forEach((s) => (BY[s.key] = s));

    // ------------------------------------------------------------------
    // Writing one
    // ------------------------------------------------------------------

    /** A two-bar tune: [{ s (16th step 0-31), len, deg }] (scale degrees above the tonic). */
    function motif(rnd, density) {
        const out = [];
        let deg = pick(rnd, [0, 2, 4, 4, 7]);
        for (let s = 0; s < 32; s += 2) {
            const strong = s % 8 === 0;
            const p = strong ? density + 0.3 : (s % 4 === 0 ? density : density * 0.6);
            if (rnd() < p) {
                out.push({ s, deg });
                deg += pick(rnd, [-2, -1, -1, 1, 1, 2, 0, 3, -3]);
                if (deg < -1) deg += 3;
                if (deg > 9) deg -= 4;
            }
        }
        if (!out.length || out[0].s !== 0) out.unshift({ s: 0, deg: 4 });
        for (let i = 0; i < out.length; i++) {
            const next = i + 1 < out.length ? out[i + 1].s : 32;
            out[i].len = Math.min(next - out[i].s, 6);
        }
        // the second bar ends home (on the tonic or the fifth)
        const lastIn = out.filter((n) => n.s >= 16);
        if (lastIn.length) lastIn[lastIn.length - 1].deg = pick(rnd, [0, 4, 7]);
        return out;
    }

    /** A strum across a chord (dir 1 down, -1 up), a few ms between the strings. */
    function strummer(chord) {
        return function (t, dir, play, gap) {
            const notes = chord.concat([chord[0] + 12]);
            (dir > 0 ? notes : notes.slice().reverse()).forEach((m, k) => play(t + k * (gap || 0.014), m));
        };
    }

    /** How fast, so the bars end on time: { bpm, beats, body } (body: seconds before the last chord). */
    function fit(style, seconds, rnd) {
        const want = style.bpm[0] + rnd() * (style.bpm[1] - style.bpm[0]);
        const ring = Math.min(style.ring || 2, Math.max(0.8, seconds * 0.15));
        const body = Math.max(1, seconds - ring);
        let best = null;
        const base = Math.max(2, Math.round(body / (60 / want)));
        for (let beats = Math.max(2, base - 3); beats <= base + 3; beats++) {
            const bpm = (60 * beats) / body;
            const off = Math.abs(Math.log(bpm / want));
            if (!best || off < best.off) best = { bpm, beats, off };
        }
        return { bpm: best.bpm, beats: best.beats, body };
    }

    async function render(styleKey, seconds, opts) {
        opts = opts || {};
        const style = BY[styleKey] || STYLES[0];
        seconds = Math.max(3, Math.min(240, Number(seconds) || 10));
        const seed = opts.seed === undefined ? Math.floor(Math.random() * 1e9) : (opts.seed >>> 0);
        const rnd = rng(seed);
        const rate = opts.rate || RATE;
        const ctx = new OfflineAudioContext(2, Math.ceil(seconds * rate), rate);
        const K = kit(ctx, rnd, { room: style.room, wet: style.wet, warm: style.warm });
        const ch = style.setup(K);

        const { bpm, beats, body } = fit(style, seconds, rnd);
        const beat = 60 / bpm;
        const step = beat / 4;
        const scale = SCALES[style.scale];
        const tonicPc = pick(rnd, style.keys);
        const tonic = 48 + tonicPc; // the chords' home octave
        const prog = pick(rnd, style.progs);
        const tune = motif(rnd, style.key === 'calm' ? 0.18 : style.key === 'hiphop' ? 0.32 : 0.42);
        const totalSteps = Math.round(beats * 4);
        const bars = Math.ceil(totalSteps / 16);
        let lastVoicing = 60;

        // Each bar's notes are made just before it plays (the renderer pauses
        // there): made all at once, every one of them would be worked through
        // from the very start, and a minute of music took twenty seconds.
        function scheduleBar(i) {
            const t0 = i * 16 * step;
            const d = prog[i % prog.length];
            const chord = voice(tonic, scale, d, style.size, lastVoicing);
            lastVoicing = Math.round(chord.reduce((a, b) => a + b, 0) / chord.length);
            const rootNote = degNote(tonic - 24 + (tonicPc > 6 ? -12 : 0), scale, d);
            const swingAt = (s) => (s % 2 ? (style.swing || 0) * step : 0);
            const phrase = i % 8;
            const P = {
                K, ch, i, bars, beat, step, t0, end: seconds, bodyEnd: body,
                part: bars <= 2 ? 'B' : (phrase >= 4 || (bars <= 4 && i >= 1) ? 'B' : 'A'),
                fill: (i % 4 === 3) && i < bars - 1,
                alt: i % 2 === 1,
                on: (s) => i * 16 + s < totalSteps,
                at: (s) => t0 + s * step + swingAt(s),
                root: () => rootNote,
                chord: (x) => (x === 0 ? voice(tonic, scale, 0, style.size, 60) : chord),
            };
            /** The chord at steps (one or many), each note `len` steps long; together: no human spread (pads). */
            P.chordAt = function (steps, len, play, together) {
                [].concat(steps).forEach((s) => {
                    if (!P.on(s)) return;
                    const dur = Math.min(len, totalSteps - (i * 16 + s)) * step;
                    chord.forEach((m) => play(Math.max(0, P.at(s) + (together ? 0 : (rnd() - 0.5) * 0.006)), m, dur));
                });
            };
            /** The bass line: [[step, len, chord-tone (0 root, 2 third, 4 fifth, 6 sixth/seventh, 7 octave)]]. */
            P.bass = function (line, play) {
                line.forEach(([s, len, tone]) => {
                    if (!P.on(s)) return;
                    const left = Math.min(len, totalSteps - (i * 16 + s));
                    const m = tone === 7 ? rootNote + 12 : tone ? degNote(tonic - 24 + (tonicPc > 6 ? -12 : 0), scale, d + tone) : rootNote;
                    play(P.at(s), m, left * step * 0.95);
                });
            };
            /** Chord tones in turn: pattern of chord-tone indexes, every `every` steps. */
            P.arp = function (pattern, every, play) {
                const tones = chord.concat(chord.map((m) => m + 12));
                for (let s = 0, k = 0; s < 16; s += every, k++) {
                    if (!P.on(s)) continue;
                    play(P.at(s), tones[pattern[k % pattern.length] % tones.length], every * step);
                }
            };
            P.strum = strummer(chord);
            /** The tune for this bar (bars of a phrase: the motif, then again with its ending). */
            P.melody = function (play, density) {
                const half = (i % 2) * 16;
                tune.forEach((n) => {
                    if (n.s < half || n.s >= half + 16) return;
                    if (density !== undefined && rnd() > density * 2) return;
                    const s = n.s - half;
                    if (!P.on(s)) return;
                    let deg = n.deg;
                    if (s % 8 === 0) {
                        // a strong beat: onto the nearest note of the chord
                        const tones = chordDegs(d, 3);
                        let bestDeg = deg, bestOff = 99;
                        tones.forEach((cd) => {
                            for (let o = -14; o <= 14; o += 7) {
                                const off = Math.abs(cd + o - deg);
                                if (off < bestOff) { bestOff = off; bestDeg = cd + o; }
                            }
                        });
                        deg = bestDeg;
                    }
                    const left = Math.min(n.len, totalSteps - (i * 16 + s));
                    play(P.at(s), degNote(tonic + 12, scale, deg), left * step * 0.92);
                });
            };
            P.final = function (play) {
                voice(tonic, scale, 0, style.size, 62).forEach(play);
            };
            style.bar(P);
            if (i === bars - 1) {
                const home = voice(tonic, scale, 0, style.size, 62);
                const L = Object.assign({}, P, { chord: () => home, root: () => degNote(tonic - 24 + (tonicPc > 6 ? -12 : 0), scale, 0), strum: strummer(home) });
                style.last(L, body);
            }
        }
        let failed = null;
        for (let i = 0; i < bars; i++) {
            const at = i * 16 * step - 0.4;
            if (at <= 0.05) {
                scheduleBar(i);
                continue;
            }
            ctx.suspend(at).then(() => {
                try {
                    if (!failed) scheduleBar(i);
                } catch (e) {
                    failed = e;
                }
                ctx.resume();
            });
        }

        const buffer = await ctx.startRendering();
        if (failed) throw failed;
        finish(buffer, seconds);
        buffer.beat = { style: style.key, seed, bpm: Math.round(bpm), key: NAMES[tonicPc] + (style.scale === 'minor' ? ' minor' : style.scale === 'dorian' ? ' dorian' : ' major') };
        return buffer;
    }

    /**
     * Every style about as loud (-15 dB RMS, the peaks under -1 dB: at most
     * 4 dB of them rounded off softly), no click at either end, silent at
     * the very end.
     */
    function finish(buffer, seconds) {
        let peak = 0, sum = 0, n = 0;
        for (let c = 0; c < buffer.numberOfChannels; c++) {
            const d = buffer.getChannelData(c);
            for (let i = 0; i < d.length; i++) {
                const a = Math.abs(d[i]);
                if (a > peak) peak = a;
                sum += d[i] * d[i];
                n++;
            }
        }
        const rms = Math.sqrt(sum / Math.max(1, n));
        const byPeak = peak > 0.0001 ? 0.89 / peak : 1;
        const byRms = rms > 0.00001 ? Math.pow(10, -15 / 20) / rms : byPeak;
        const gain = Math.min(byRms, byPeak * 1.585);
        const knee = 0.7;
        const soft = (v) => {
            const a = Math.abs(v);
            return a <= knee ? v : Math.sign(v) * (knee + 0.29 * Math.tanh((a - knee) / 0.29));
        };
        const sr = buffer.sampleRate;
        const fadeIn = Math.floor(sr * 0.008);
        const fadeOut = Math.floor(sr * Math.min(0.6, seconds * 0.06));
        for (let c = 0; c < buffer.numberOfChannels; c++) {
            const d = buffer.getChannelData(c);
            const n = d.length;
            for (let i = 0; i < n; i++) {
                let g = gain;
                if (i < fadeIn) g *= i / fadeIn;
                if (i > n - fadeOut) g *= Math.max(0, (n - i) / fadeOut);
                d[i] = soft(d[i] * g);
            }
        }
    }

    // ------------------------------------------------------------------
    // Keeping one: AAC (.m4a) through Mediabunny, else a WAV
    // ------------------------------------------------------------------

    function wav(buffer) {
        const ch = buffer.numberOfChannels;
        const n = buffer.length;
        const out = new DataView(new ArrayBuffer(44 + n * ch * 2));
        const str = (o, s) => { for (let i = 0; i < s.length; i++) out.setUint8(o + i, s.charCodeAt(i)); };
        str(0, 'RIFF');
        out.setUint32(4, 36 + n * ch * 2, true);
        str(8, 'WAVE');
        str(12, 'fmt ');
        out.setUint32(16, 16, true);
        out.setUint16(20, 1, true);
        out.setUint16(22, ch, true);
        out.setUint32(24, buffer.sampleRate, true);
        out.setUint32(28, buffer.sampleRate * ch * 2, true);
        out.setUint16(32, ch * 2, true);
        out.setUint16(34, 16, true);
        str(36, 'data');
        out.setUint32(40, n * ch * 2, true);
        const data = [];
        for (let c = 0; c < ch; c++) data.push(buffer.getChannelData(c));
        let o = 44;
        for (let i = 0; i < n; i++) {
            for (let c = 0; c < ch; c++) {
                const v = Math.max(-1, Math.min(1, data[c][i]));
                out.setInt16(o, v < 0 ? v * 0x8000 : v * 0x7fff, true);
                o += 2;
            }
        }
        return new Blob([out.buffer], { type: 'audio/wav' });
    }

    async function encode(buffer) {
        try {
            if (typeof window.AudioEncoder !== 'function') throw new Error('no AudioEncoder');
            const MB = await Studio.mediabunny();
            const quality = new MB.Quality('high');
            if (!(await MB.canEncodeAudio('aac', { numberOfChannels: 2, sampleRate: buffer.sampleRate, quality }))) {
                const aac = await import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js');
                aac.registerAacEncoder();
            }
            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
            const src = new MB.AudioBufferSource({ codec: 'aac', quality });
            output.addAudioTrack(src);
            await output.start();
            await src.add(buffer);
            await output.finalize();
            return { blob: new Blob([output.target.buffer], { type: 'audio/mp4' }), ext: 'm4a' };
        } catch (e) {
            return { blob: wav(buffer), ext: 'wav' };
        }
    }

    Studio.Beats = {
        STYLES: STYLES.map((s) => ({ key: s.key, name: s.name, about: s.about, icon: s.icon })),
        render,
        encode,
        wav,
    };

    // ------------------------------------------------------------------
    // Helpers for picked tracks
    // ------------------------------------------------------------------

    /** Seconds into the track where it gets going: the first moment it is near its usual loudness. */
    function bestStart(buffer, seconds) {
        if (!buffer || buffer.duration <= seconds + 1) return 0;
        const sr = buffer.sampleRate;
        const win = Math.floor(sr * 0.25);
        const d = buffer.getChannelData(0);
        const levels = [];
        for (let i = 0; i + win <= d.length; i += win) {
            let sum = 0;
            for (let j = i; j < i + win; j += 4) sum += d[j] * d[j];
            levels.push(Math.sqrt(sum / (win / 4)));
        }
        const sorted = levels.slice().sort((a, b) => a - b);
        const usual = sorted[Math.floor(sorted.length * 0.7)] || 0;
        const latest = Math.max(0, buffer.duration - seconds);
        for (let k = 0; k < levels.length; k++) {
            if (levels[k] >= usual * 0.7) return Math.min(latest, Math.max(0, k * 0.25 - 0.1));
        }
        return 0;
    }

    /** Asks for a track's credit line and saves it with the track. Resolves with the media (or null). */
    async function credit(media) {
        const R = Studio.routes || {};
        const text = await Studio.ask('The credit this track asks for, as it should read under your posts (for example: Music: "Title" by Artist). Leave it empty if it needs none.', {
            title: 'Credit for ' + (media.name || 'this track'), value: media.attribution || '', placeholder: 'Music: "Title" by Artist (website)', maxlength: 400, ok: 'Save', icon: 'bx-copyright text-primary',
        });
        if (text === null) return null;
        const res = await Studio.api('POST', R.mediaAction, { id: media.id, action: 'credit', credit: text });
        Studio.toast('success', res.message || 'Saved');
        return res.data;
    }

    // ------------------------------------------------------------------
    // The picker
    // ------------------------------------------------------------------

    const OPTIONS = () => (window.STUDIO_DESIGN && window.STUDIO_DESIGN.musicOptions) || (window.STUDIO_EDITOR && window.STUDIO_EDITOR.musicOptions) || { moods: [], lengths: [], tempos: [] };

    let audioCtx = null;
    function playCtx() {
        if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        if (audioCtx.state === 'suspended') audioCtx.resume();
        return audioCtx;
    }

    function picker(el, opts) {
        opts = opts || {};
        const R = Studio.routes || {};
        const O = OPTIONS();
        const st = {
            tab: 'made', audio: null, node: null, playing: null, rows: {}, more: {}, page: {}, busy: false,
            q: { kevin: '', free: '' }, mood: { kevin: '', free: '' }, length: { kevin: '', free: '' }, tempo: '', credit: false, cat: 'music',
            seeds: {}, takes: {},
        };
        const mine = opts.mine !== false;
        el.classList.add('sm', opts.dark ? 'sm-dark' : 'sm-light');

        const tabs = [['made', 'bxs-magic-wand', 'Made here'], ['kevin', 'bx-music', 'Kevin MacLeod'], ['free', 'bx-globe', 'More free music']].concat(mine ? [['mine', 'bx-folder', 'Your music']] : []);
        el.innerHTML = '<div class="sm-tabs" role="tablist">' + tabs.map(([k, ic, label]) => '<button type="button" role="tab" class="sm-tab" data-tab="' + k + '"><i class="bx ' + ic + '"></i><span>' + label + '</span></button>').join('') + '</div>'
            + '<div class="sm-body"></div>';
        const body = el.querySelector('.sm-body');

        function stop() {
            if (st.audio) {
                st.audio.pause();
                st.audio.removeAttribute('src'); // stops its download too (it would slow the server's)
                st.audio.load();
                st.audio = null;
            }
            if (st.node) {
                try { st.node.stop(); } catch (e) { /* already */ }
                st.node = null;
            }
            st.playing = null;
            el.querySelectorAll('[data-play] i').forEach((i) => (i.className = 'bx bx-play'));
        }

        function chips(where) {
            return '<div class="sm-chips">' + O.moods.map((m) => '<button type="button" class="sm-chip' + (st.mood[where] === m.key ? ' on' : '') + '" data-mood="' + esc(m.key) + '">' + esc(m.label) + '</button>').join('') + '</div>';
        }
        function select(name, list, value, first) {
            return '<select class="form-select form-select-sm" data-f="' + name + '"><option value="">' + esc(first) + '</option>'
                + list.map((x) => '<option value="' + esc(x.key) + '"' + (value === x.key ? ' selected' : '') + '>' + esc(x.label) + '</option>').join('') + '</select>';
        }

        function render() {
            el.querySelectorAll('.sm-tab').forEach((b) => b.classList.toggle('on', b.dataset.tab === st.tab));
            const t = st.tab;
            if (t === 'made') {
                body.innerHTML = '<p class="sm-note"><i class="bx bx-check-shield"></i> Written for you right here, a new take every time. Free, no credit, never claimed. It ends with the video.</p>'
                    + '<div class="sm-styles">' + Studio.Beats.STYLES.map((s) => {
                        const take = st.takes[s.key];
                        return '<div class="sm-style" data-style="' + s.key + '"><div class="sm-style-top"><i class="bx ' + s.icon + '"></i><b>' + esc(s.name) + '</b></div>'
                            + '<small>' + esc(s.about) + '</small>'
                            + (take ? '<small class="sm-take">' + esc(take.key) + ' · ' + take.bpm + ' BPM</small>' : '')
                            + '<div class="sm-style-acts"><button type="button" class="btn btn-sm sm-btn" data-play="beat:' + s.key + '" title="Listen"><i class="bx bx-play"></i></button>'
                            + '<button type="button" class="btn btn-sm sm-btn" data-take="' + s.key + '" title="Another take (new tune and key)"><i class="bx bx-shuffle"></i></button>'
                            + '<button type="button" class="btn btn-sm btn-primary" data-usebeat="' + s.key + '">Use</button></div></div>';
                    }).join('') + '</div>';
                return;
            }
            if (t === 'mine') {
                body.innerHTML = '<div class="sm-bar"><label class="btn btn-sm btn-outline-primary mb-0"><i class="bx bx-upload me-1"></i>Upload music<input type="file" accept="audio/*" hidden data-upload></label>'
                    + '<button type="button" class="btn btn-sm sm-btn" data-reload title="Refresh"><i class="bx bx-refresh"></i></button></div>'
                    + '<p class="sm-note"><i class="bx bx-info-circle"></i> Music from Audio Library, YouTube\'s Audio Library or your own Epidemic Sound plan: download it there, upload it here, then press <i class="bx bx-copyright"></i> to add the credit it asks for. The credit goes under every post that uses it.</p>'
                    + '<div class="sm-list" data-list="mine"></div>';
                loadMine();
                return;
            }
            const where = t;
            body.innerHTML = '<div class="sm-search"><input type="search" class="form-control form-control-sm" data-q placeholder="' + (where === 'kevin' ? 'Search 1,400 tracks: piano, ukulele, happy…' : 'Search: guitar, summer, lofi…') + '" value="' + esc(st.q[where]) + '">'
                + '<button type="button" class="btn btn-sm btn-primary" data-go><i class="bx bx-search"></i></button></div>'
                + chips(where)
                + '<div class="sm-filters">' + select('length', O.lengths, st.length[where], 'Any length')
                + (where === 'kevin' ? select('tempo', O.tempos, st.tempo, 'Any tempo') : '')
                + (where === 'free' && opts.sfx ? '<select class="form-select form-select-sm" data-f="cat"><option value="music"' + (st.cat === 'music' ? ' selected' : '') + '>Music</option><option value="sfx"' + (st.cat === 'sfx' ? ' selected' : '') + '>Sound effects</option></select>' : '')
                + (where === 'free' ? '<label class="sm-check"><input type="checkbox" data-f="credit"' + (st.credit ? ' checked' : '') + '> No credit needed</label>' : '')
                + '</div>'
                + '<p class="sm-note">' + (where === 'kevin'
                    ? '<i class="bx bx-info-circle"></i> Kevin MacLeod\'s own music (incompetech.com), free for business under CC BY 4.0. Its credit is added at the end of the captions; keep it there (YouTube checks for it).'
                    : '<i class="bx bx-info-circle"></i> Creative Commons music from Jamendo, Freesound and Wikimedia (Openverse), only licences that allow business use. Most ask for a credit: it is added to the captions.') + '</p>'
                + '<div class="sm-list" data-list="' + where + '"></div>';
            if (st.rows[where]) list(where);
            else search(where, false);
        }

        function rowHtml(r, i, where) {
            const meta = [r.creator, r.duration ? Studio.time(r.duration) : '', r.tags || ''].filter(Boolean).join(' · ');
            const lic = r.from === 'own' ? (r.license || (r.attribution ? 'Credit given' : '')) : r.licenseLabel;
            return '<div class="sm-row"><button type="button" class="btn btn-sm sm-btn" data-play="' + where + ':' + i + '" title="Listen"><i class="bx bx-play"></i></button>'
                + '<div class="sm-info"><b title="' + esc(r.title + (r.about ? '\n' + r.about : '')) + '">' + esc(r.title) + '</b><small>' + esc(meta) + (lic ? ' · <span class="sm-lic">' + esc(lic) + '</span>' : '') + '</small></div>'
                + (where === 'free' && r.id && st.cat === 'music' ? '<button type="button" class="btn btn-sm sm-btn" data-like="' + i + '" title="More like this"><i class="bx bx-git-branch"></i></button>' : '')
                + (where === 'mine' ? '<button type="button" class="btn btn-sm sm-btn" data-credit="' + i + '" title="Credit line"><i class="bx bx-copyright"></i></button>' : '')
                + '<button type="button" class="btn btn-sm btn-primary" data-use="' + where + ':' + i + '">Use</button></div>';
        }

        function list(where) {
            const box = body.querySelector('[data-list="' + where + '"]');
            if (!box) return;
            const rows = st.rows[where] || [];
            box.innerHTML = rows.length ? rows.map((r, i) => rowHtml(r, i, where)).join('')
                + (st.more[where] ? '<button type="button" class="btn btn-sm sm-btn w-100 mt-1" data-more>More</button>' : '')
                : '<p class="sm-empty">' + (where === 'mine' ? 'No music in your library yet.' : 'Nothing found. Try other words or fewer filters.') + '</p>';
        }

        async function search(where, append, related) {
            stop();
            const box = body.querySelector('[data-list="' + where + '"]');
            if (!append && box) box.innerHTML = '<p class="sm-empty"><i class="bx bx-loader-alt bx-spin"></i> Looking…</p>';
            st.page[where] = append ? (st.page[where] || 1) + 1 : 1;
            const q = related ? { related } : {
                q: st.q[where], mood: st.mood[where], length: st.length[where], page: st.page[where],
                from: where === 'kevin' ? 'kevin' : 'openverse',
                tempo: where === 'kevin' ? st.tempo : '',
                credit: where === 'free' && st.credit ? 'none' : '',
                category: where === 'free' ? st.cat : 'music',
            };
            const ticket = (st.seq = (st.seq || 0) + 1);
            try {
                const res = await Studio.get(R.musicSearch, q);
                if (ticket !== st.seq) return; // a newer search is on its way
                const rows = (res.data && res.data.results) || [];
                st.rows[where] = append ? (st.rows[where] || []).concat(rows) : rows;
                st.more[where] = !!(res.data && res.data.hasMore);
                if (st.tab === where) list(where);
            } catch (e) {
                if (ticket === st.seq && box) box.innerHTML = '<p class="sm-empty text-danger">' + esc(e.message) + '</p>';
            }
        }

        async function loadMine() {
            const box = body.querySelector('[data-list="mine"]');
            box.innerHTML = '<p class="sm-empty"><i class="bx bx-loader-alt bx-spin"></i> Loading…</p>';
            try {
                const res = await Studio.get(R.library, { kind: 'audio', per: 80 });
                st.rows.mine = (res.data || []).filter((m) => m.status === 'ready').map((m) => ({ from: 'own', media: m, title: m.name, duration: m.duration, previewUrl: m.url, license: m.license, attribution: m.attribution, creator: m.sourceLabel }));
                st.more.mine = false;
                if (st.tab === 'mine') list('mine');
            } catch (e) {
                box.innerHTML = '<p class="sm-empty text-danger">' + esc(e.message) + '</p>';
            }
        }

        async function beat(style, seconds, fresh) {
            if (fresh || st.seeds[style] === undefined) st.seeds[style] = Math.floor(Math.random() * 1e9);
            const buffer = await Studio.Beats.render(style, seconds, { seed: st.seeds[style] });
            st.takes[style] = buffer.beat;
            return buffer;
        }

        function playBuffer(buffer, key, btn) {
            const ctx = playCtx();
            const src = ctx.createBufferSource();
            src.buffer = buffer;
            src.connect(ctx.destination);
            src.start();
            st.node = src;
            st.playing = key;
            btn.querySelector('i').className = 'bx bx-pause';
            src.onended = () => {
                if (st.node === src) stop();
            };
        }

        async function play(btn) {
            const key = btn.dataset.play;
            const again = st.playing === key;
            stop();
            if (again) return;
            if (key.indexOf('beat:') === 0) {
                const style = key.slice(5);
                btn.querySelector('i').className = 'bx bx-loader-alt bx-spin';
                try {
                    const secs = Math.min(12, Math.max(6, opts.seconds ? opts.seconds() : 10));
                    const buf = await beat(style, secs, false);
                    st.lastDemo = { style, buf };
                    const card = btn.closest('.sm-style');
                    const take = card && card.querySelector('.sm-take');
                    const label = buf.beat.key + ' · ' + buf.beat.bpm + ' BPM';
                    if (take) take.textContent = label;
                    else if (card) card.querySelector('small').insertAdjacentHTML('afterend', '<small class="sm-take">' + esc(label) + '</small>');
                    playBuffer(buf, key, btn);
                } catch (e) {
                    btn.querySelector('i').className = 'bx bx-play';
                    Studio.toast('error', 'This browser could not write the music: ' + e.message);
                }
                return;
            }
            const [where, i] = key.split(':');
            const r = (st.rows[where] || [])[Number(i)];
            if (!r || !r.previewUrl) return;
            const a = new Audio(r.previewUrl);
            st.audio = a;
            a.volume = 0.85;
            st.playing = key;
            btn.querySelector('i').className = 'bx bx-loader-alt bx-spin';
            a.oncanplay = () => { if (st.audio === a) btn.querySelector('i').className = 'bx bx-pause'; };
            a.onended = () => { if (st.audio === a) stop(); };
            a.play().catch(() => {
                if (st.audio !== a) return; // stopped on purpose
                stop();
                Studio.toast('warning', 'That track would not play here.');
            });
        }

        async function use(btn) {
            if (st.busy) return;
            const [where, i] = btn.dataset.use.split(':');
            const r = (st.rows[where] || [])[Number(i)];
            if (!r) return;
            stop();
            st.busy = true;
            const label = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i>';
            const slow = r.media ? null : setTimeout(() => {
                btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Downloading';
                Studio.toast('info', 'Still bringing it in from ' + (where === 'kevin' ? 'incompetech.com' : 'the music library') + ': a long track can take a minute.');
            }, 7000);
            try {
                let media = r.media;
                if (!media) {
                    const body = where === 'kevin' ? { from: 'kevin', id: r.id } : { openverseId: r.id };
                    body.projectId = opts.projectId || null;
                    const res = await Studio.api('POST', R.musicImport, body);
                    media = res.data;
                }
                clearTimeout(slow);
                if (opts.onPick) await opts.onPick({ kind: 'media', media, row: r });
            } catch (e) {
                Studio.toast('error', e.message);
            } finally {
                clearTimeout(slow);
                st.busy = false;
                btn.disabled = false;
                btn.innerHTML = label;
            }
        }

        async function useBeat(btn) {
            if (st.busy) return;
            const style = btn.dataset.usebeat;
            stop();
            st.busy = true;
            const label = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i>';
            try {
                const secs = opts.seconds ? opts.seconds() : 15;
                const buffer = await beat(style, secs, false);
                const s = Studio.Beats.STYLES.find((x) => x.key === style);
                const name = s.name + ' (' + buffer.beat.key + ', ' + buffer.beat.bpm + ' BPM)';
                if (opts.beats === 'save') {
                    btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Saving';
                    const enc = await encode(buffer);
                    const media = await Studio.upload(enc.blob, {
                        kind: 'audio', name: name.replace(/[^\w ().,-]+/g, ' ') + '.' + enc.ext, source: 'upload', projectId: opts.projectId || null,
                        duration: buffer.duration, meta: { beat: buffer.beat },
                    });
                    if (opts.onPick) await opts.onPick({ kind: 'media', media, beat: buffer.beat });
                } else if (opts.onPick) {
                    await opts.onPick({ kind: 'beat', buffer, name, beat: buffer.beat });
                }
            } catch (e) {
                Studio.toast('error', e.message);
            } finally {
                st.busy = false;
                btn.disabled = false;
                btn.innerHTML = label;
            }
        }

        el.addEventListener('click', async (e) => {
            const b = e.target.closest('button');
            if (!b || !el.contains(b)) return;
            if (b.dataset.tab) {
                stop();
                st.tab = b.dataset.tab;
                render();
            } else if (b.dataset.play) {
                play(b);
            } else if (b.dataset.take) {
                stop();
                st.seeds[b.dataset.take] = undefined;
                const playBtn = b.closest('.sm-style').querySelector('[data-play]');
                st.playing = null;
                play(playBtn);
            } else if (b.dataset.usebeat) {
                useBeat(b);
            } else if (b.dataset.use) {
                use(b);
            } else if (b.dataset.mood !== undefined) {
                const where = st.tab;
                st.mood[where] = st.mood[where] === b.dataset.mood ? '' : b.dataset.mood;
                body.querySelectorAll('.sm-chip').forEach((c) => c.classList.toggle('on', c.dataset.mood === st.mood[where]));
                search(where, false);
            } else if (b.hasAttribute('data-go')) {
                st.q[st.tab] = body.querySelector('[data-q]').value.trim();
                search(st.tab, false);
            } else if (b.hasAttribute('data-more')) {
                b.disabled = true;
                search(st.tab, true);
            } else if (b.dataset.like !== undefined) {
                const r = st.rows.free[Number(b.dataset.like)];
                if (r) {
                    st.mood.free = '';
                    search('free', false, r.id);
                    Studio.toast('info', 'Tracks like "' + r.title + '"');
                }
            } else if (b.dataset.credit !== undefined) {
                const r = st.rows.mine[Number(b.dataset.credit)];
                if (!r) return;
                try {
                    const m = await credit(r.media);
                    if (m) {
                        Object.assign(r, { media: m, attribution: m.attribution, license: m.license });
                        list('mine');
                        if (opts.onCredit) opts.onCredit(m);
                    }
                } catch (err) {
                    Studio.toast('error', err.message);
                }
            } else if (b.hasAttribute('data-reload')) {
                loadMine();
            }
        });
        el.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' && e.target.matches('[data-q]')) {
                e.preventDefault();
                st.q[st.tab] = e.target.value.trim();
                search(st.tab, false);
            }
        });
        el.addEventListener('change', async (e) => {
            const f = e.target.dataset.f;
            if (f === 'length') st.length[st.tab] = e.target.value;
            if (f === 'tempo') st.tempo = e.target.value;
            if (f === 'credit') st.credit = e.target.checked;
            if (f === 'cat') {
                st.cat = e.target.value;
                st.mood.free = '';
                st.rows.free = null; // music and sound effects are different searches
            }
            if (f) {
                if (f === 'cat') render();
                else search(st.tab, false);
                return;
            }
            if (e.target.hasAttribute('data-upload') && e.target.files.length) {
                const file = e.target.files[0];
                const box = body.querySelector('[data-list="mine"]');
                box.insertAdjacentHTML('afterbegin', '<p class="sm-empty" data-up><i class="bx bx-loader-alt bx-spin"></i> Uploading ' + esc(file.name) + '… <span>0%</span></p>');
                try {
                    const media = await Studio.upload(file, { kind: 'audio', name: file.name, source: 'upload', projectId: opts.projectId || null }, (x) => {
                        const s = box.querySelector('[data-up] span');
                        if (s) s.textContent = Math.round(x * 100) + '%';
                    });
                    Studio.toast('success', 'Uploaded. Press the © button if it asks for a credit.');
                    if (opts.onUpload) opts.onUpload(media);
                    loadMine();
                } catch (err) {
                    const up = box.querySelector('[data-up]');
                    if (up) up.outerHTML = '<p class="sm-empty text-danger">' + esc(err.message) + '</p>';
                }
                e.target.value = '';
            }
        });

        render();
        return {
            stop,
            destroy() {
                stop();
                el.innerHTML = '';
            },
        };
    }

    Studio.Music = { picker, bestStart, credit };
})();
