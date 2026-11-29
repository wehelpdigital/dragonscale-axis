/*
 * DS AXIS Studio recorder: camera, screen, or screen with a camera bubble,
 * drawn onto a canvas of the chosen platform size (TikTok 9:16, feed 4:5,
 * YouTube 16:9...) and recorded with the microphone. A teleprompter (only on
 * this screen, never in the video) helps read trivia while talking.
 * Drawing is paced by a Worker timer so it keeps going while you are in
 * another window (a screen recording would otherwise freeze).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const C = window.STUDIO_RECORD;
    const esc = Studio.esc;
    Studio.routes = C.routes;
    Studio.mediabunnyUrl = C.mediabunnyUrl;
    Studio.aacEncoderUrl = C.aacEncoderUrl;

    const $ = (id) => document.getElementById(id);
    const st = {
        mode: 'camera',
        preset: C.defaultPreset in C.presets ? C.defaultPreset : 'tiktok',
        fit: 'cover',
        mirror: true,
        bubble: 'br',
        bubbleSize: 0.3,
        countdown: true,
        autoStop: true,
        cam: null, // MediaStream
        screen: null,
        mic: null,
        camEl: null,
        screenEl: null,
        recorder: null,
        chunks: [],
        startedAt: 0,
        pausedFor: 0,
        pausedAt: 0,
        blob: null,
        audioCtx: null,
        analyser: null,
    };

    const canvas = $('srCanvas');
    const ctx = canvas.getContext('2d');

    function preset() {
        return C.presets[st.preset];
    }

    // ------------------------------------------------------------------
    // Devices
    // ------------------------------------------------------------------

    async function listDevices() {
        try {
            const devs = await navigator.mediaDevices.enumerateDevices();
            const fill = (sel, kind, label) => {
                const cur = sel.value;
                sel.innerHTML = '<option value="">' + label + '</option>' + devs.filter((d) => d.kind === kind && d.deviceId).map((d, i) =>
                    '<option value="' + esc(d.deviceId) + '">' + esc(d.label || (kind === 'videoinput' ? 'Camera ' : 'Microphone ') + (i + 1)) + '</option>').join('');
                sel.value = cur;
            };
            fill($('srCam'), 'videoinput', 'Default camera');
            fill($('srMic'), 'audioinput', 'Default microphone');
        } catch (e) { /* no devices */ }
    }

    function stopStream(s) {
        if (s) s.getTracks().forEach((t) => t.stop());
    }

    function videoFor(stream) {
        const v = document.createElement('video');
        v.muted = true;
        v.playsInline = true;
        v.srcObject = stream;
        v.play().catch(() => null);
        return v;
    }

    async function openCamera() {
        stopStream(st.cam);
        st.cam = null;
        st.camEl = null;
        if (st.mode === 'screen') return;
        const id = $('srCam').value;
        const portrait = preset().height > preset().width;
        st.cam = await navigator.mediaDevices.getUserMedia({
            video: Object.assign(id ? { deviceId: { exact: id } } : {}, portrait && st.mode === 'camera'
                ? { width: { ideal: 1920 }, height: { ideal: 1080 } }
                : { width: { ideal: 1920 }, height: { ideal: 1080 } }),
            audio: false,
        });
        st.camEl = videoFor(st.cam);
    }

    async function openMic() {
        stopStream(st.mic);
        st.mic = null;
        if (!$('srUseMic').checked) return;
        const id = $('srMic').value;
        st.mic = await navigator.mediaDevices.getUserMedia({ audio: Object.assign({ echoCancellation: true, noiseSuppression: true, autoGainControl: true }, id ? { deviceId: { exact: id } } : {}), video: false });
        meterFor(st.mic);
    }

    async function openScreen() {
        stopStream(st.screen);
        st.screen = await navigator.mediaDevices.getDisplayMedia({ video: { frameRate: 30 }, audio: true });
        st.screenEl = videoFor(st.screen);
        st.screen.getVideoTracks()[0].addEventListener('ended', () => {
            if (st.recorder && st.recorder.state !== 'inactive') stop();
            st.screen = null;
            st.screenEl = null;
            setStatus('Screen sharing stopped.');
        });
    }

    function meterFor(stream) {
        const ac = audioCtx();
        st.analyser = ac.createAnalyser();
        st.analyser.fftSize = 512;
        ac.createMediaStreamSource(stream).connect(st.analyser);
    }

    function audioCtx() {
        if (!st.audioCtx) st.audioCtx = new AudioContext();
        return st.audioCtx;
    }

    /** What went wrong with the camera or microphone, in plain words. */
    function mediaError(e) {
        const name = e && e.name;
        if (name === 'NotAllowedError' || name === 'SecurityError') return 'The browser was not allowed to use the camera or microphone. Allow it with the camera icon in the address bar, then reload the page.';
        if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'No camera or microphone was found. Plug one in or pick another one in the lists, then try again. Screen recording still works.';
        if (name === 'NotReadableError' || name === 'AbortError') return 'The camera or microphone is busy in another app (Zoom, Teams, Meet…). Close it there, then reload the page.';
        return (e && e.message) || 'The camera or microphone could not be opened.';
    }

    async function setup() {
        setStatus('<i class="bx bx-loader-alt bx-spin"></i> Opening the camera and microphone…');
        try {
            if (st.mode !== 'camera' && !st.screen) {
                $('srShare').hidden = false;
            } else {
                $('srShare').hidden = true;
            }
            await openCamera();
            await openMic();
            await listDevices();
            setStatus(st.mode !== 'camera' && !st.screen ? 'Press <b>Choose screen</b> to pick what to record.' : 'Ready. Press the red button to record.');
        } catch (e) {
            setStatus('<span class="text-danger">' + esc(mediaError(e)) + '</span>');
        }
    }

    // ------------------------------------------------------------------
    // Drawing
    // ------------------------------------------------------------------

    function drawFit(el, w, h, fit, mirror) {
        const W = canvas.width, H = canvas.height;
        if (!w || !h) return;
        ctx.save();
        if (fit === 'blur') {
            const s = Math.max(W / w, H / h) * 1.08;
            ctx.filter = 'blur(' + Math.round(W / 22) + 'px) brightness(0.6)';
            ctx.drawImage(el, (W - w * s) / 2, (H - h * s) / 2, w * s, h * s);
            ctx.filter = 'none';
        }
        const s = fit === 'cover' ? Math.max(W / w, H / h) : Math.min(W / w, H / h);
        const dw = w * s, dh = h * s;
        if (mirror) {
            ctx.translate(W, 0);
            ctx.scale(-1, 1);
        }
        ctx.drawImage(el, (W - dw) / 2, (H - dh) / 2, dw, dh);
        ctx.restore();
    }

    function drawBubble(el) {
        const W = canvas.width, H = canvas.height;
        const d = Math.min(W, H) * st.bubbleSize;
        const m = Math.min(W, H) * 0.05;
        const pos = { tl: [m, m], tr: [W - d - m, m], bl: [m, H - d - m], br: [W - d - m, H - d - m] }[st.bubble];
        const vw = el.videoWidth, vh = el.videoHeight;
        if (!vw) return;
        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,.45)';
        ctx.shadowBlur = d * 0.08;
        ctx.beginPath();
        ctx.arc(pos[0] + d / 2, pos[1] + d / 2, d / 2, 0, Math.PI * 2);
        ctx.fillStyle = '#fff';
        ctx.fill();
        ctx.shadowColor = 'transparent';
        ctx.beginPath();
        ctx.arc(pos[0] + d / 2, pos[1] + d / 2, d / 2 - d * 0.025, 0, Math.PI * 2);
        ctx.clip();
        const s = Math.max(d / vw, d / vh);
        if (st.mirror) {
            ctx.translate(pos[0] * 2 + d, 0);
            ctx.scale(-1, 1);
        }
        ctx.drawImage(el, pos[0] + (d - vw * s) / 2, pos[1] + (d - vh * s) / 2, vw * s, vh * s);
        ctx.restore();
    }

    function draw() {
        const p = preset();
        if (canvas.width !== p.width || canvas.height !== p.height) {
            canvas.width = p.width;
            canvas.height = p.height;
            fitPreview();
        }
        ctx.fillStyle = '#000';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        if (st.mode === 'camera') {
            if (st.camEl) drawFit(st.camEl, st.camEl.videoWidth, st.camEl.videoHeight, st.fit, st.mirror);
        } else {
            if (st.screenEl) drawFit(st.screenEl, st.screenEl.videoWidth, st.screenEl.videoHeight, st.fit, false);
            else {
                ctx.fillStyle = '#9aa3b2';
                ctx.font = Math.round(canvas.width / 22) + 'px system-ui, sans-serif';
                ctx.textAlign = 'center';
                ctx.fillText('Choose a screen or window to record', canvas.width / 2, canvas.height / 2);
                ctx.textAlign = 'left';
            }
            if (st.mode === 'both' && st.camEl) drawBubble(st.camEl);
        }
        meter();
        timer();
    }

    function meter() {
        const bar = $('srLevel');
        if (!st.analyser || !bar) return;
        const buf = new Uint8Array(st.analyser.fftSize);
        st.analyser.getByteTimeDomainData(buf);
        let peak = 0;
        for (const v of buf) peak = Math.max(peak, Math.abs(v - 128));
        bar.style.width = Math.min(100, peak / 1.28) + '%';
    }

    const ticker = new Worker(URL.createObjectURL(new Blob(['let t=null;onmessage=e=>{clearInterval(t);if(e.data>0)t=setInterval(()=>postMessage(0),e.data)}'], { type: 'text/javascript' })));
    ticker.onmessage = draw;
    ticker.postMessage(1000 / 30);

    /**
     * The page never scrolls on a desktop: #sr takes exactly the window's height
     * below where it starts (whatever the topbar, title or a notice above it
     * take), less any visible footer.
     */
    function fitHeight() {
        const sr = $('sr');
        if (window.innerWidth < 992) {
            sr.style.height = '';
            return;
        }
        const top = sr.getBoundingClientRect().top + window.scrollY;
        const footer = document.querySelector('.footer');
        const below = footer && footer.offsetParent !== null ? footer.offsetHeight : 0;
        sr.style.height = Math.max(300, Math.floor(window.innerHeight - top - below - 14)) + 'px';
    }

    /** The preview box: as big as the work area allows, in the preset's shape. */
    function fitPreview() {
        const wrap = $('srStage');
        const box = $('srBox');
        const p = preset();
        const s = Math.max(0.05, Math.min((wrap.clientWidth - 24) / p.width, (wrap.clientHeight - 24) / p.height));
        box.style.width = Math.round(p.width * s) + 'px';
        box.style.height = Math.round(p.height * s) + 'px';
    }
    window.addEventListener('resize', () => {
        fitHeight();
        fitPreview();
    });
    if (window.ResizeObserver) new ResizeObserver(fitPreview).observe($('srStage'));

    // ------------------------------------------------------------------
    // Recording
    // ------------------------------------------------------------------

    function elapsed() {
        if (!st.startedAt) return 0;
        const now = st.pausedAt || performance.now();
        return (now - st.startedAt - st.pausedFor) / 1000;
    }

    function timer() {
        const rec = st.recorder && st.recorder.state !== 'inactive';
        const t = rec ? elapsed() : 0;
        const max = preset().maxSeconds;
        $('srTime').textContent = Studio.time(t, true) + ' / ' + Studio.time(max);
        $('srProg').style.width = Math.min(100, t / max * 100) + '%';
        if (rec && st.autoStop && t >= max && st.recorder.state === 'recording') stop();
        if (rec && prompter.running && !st.pausedAt) prompterStep();
    }

    function pickMime() {
        const list = ['video/mp4;codecs=avc1.640028,mp4a.40.2', 'video/mp4;codecs=avc1,mp4a', 'video/mp4', 'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm'];
        return list.find((m) => window.MediaRecorder && MediaRecorder.isTypeSupported(m)) || '';
    }

    async function start() {
        if (st.mode !== 'camera' && !st.screen) {
            try {
                await openScreen();
            } catch (e) {
                return setStatus('<span class="text-danger">No screen was chosen.</span>');
            }
        }
        if (st.countdown) {
            for (let n = 3; n > 0; n--) {
                $('srCount').hidden = false;
                $('srCount').textContent = n;
                await Studio.sleep(800);
            }
            $('srCount').hidden = true;
        }
        const out = canvas.captureStream(30);
        const ac = audioCtx();
        await ac.resume();
        const dest = ac.createMediaStreamDestination();
        let hasAudio = false;
        if (st.mic) {
            ac.createMediaStreamSource(st.mic).connect(dest);
            hasAudio = true;
        }
        if (st.screen && st.screen.getAudioTracks().length && $('srScreenAudio').checked) {
            const g = ac.createGain();
            g.gain.value = 0.8;
            ac.createMediaStreamSource(new MediaStream(st.screen.getAudioTracks())).connect(g);
            g.connect(dest);
            hasAudio = true;
        }
        const tracks = out.getVideoTracks().concat(hasAudio ? dest.stream.getAudioTracks() : []);
        const mime = pickMime();
        const p = preset();
        st.chunks = [];
        st.recorder = new MediaRecorder(new MediaStream(tracks), Object.assign({ videoBitsPerSecond: p.width * p.height >= 2000000 ? 9000000 : 6000000, audioBitsPerSecond: 160000 }, mime ? { mimeType: mime } : {}));
        st.recorder.ondataavailable = (e) => e.data.size && st.chunks.push(e.data);
        st.recorder.onstop = done;
        st.recorder.start(1000);
        st.startedAt = performance.now();
        st.pausedFor = 0;
        st.pausedAt = 0;
        prompter.pos = 0;
        if ($('srPrompterAuto').checked) prompter.running = true;
        ui('recording');
    }

    function pause() {
        if (!st.recorder) return;
        if (st.recorder.state === 'recording') {
            st.recorder.pause();
            st.pausedAt = performance.now();
            ui('paused');
        } else if (st.recorder.state === 'paused') {
            st.pausedFor += performance.now() - st.pausedAt;
            st.pausedAt = 0;
            st.recorder.resume();
            ui('recording');
        }
    }

    function stop() {
        if (st.recorder && st.recorder.state !== 'inactive') st.recorder.stop();
        prompter.running = false;
    }

    function done() {
        const seconds = elapsed();
        st.startedAt = 0;
        st.blob = new Blob(st.chunks, { type: st.recorder.mimeType || 'video/webm' });
        st.blobSeconds = seconds;
        const v = $('srReview');
        v.src = URL.createObjectURL(st.blob);
        ui('review');
        setStatus('Recorded ' + Studio.time(seconds, true) + ' (' + Studio.bytes(st.blob.size) + '). Watch it back, then save it or record again.');
    }

    async function save(openEditor) {
        if (!st.blob) return;
        const btns = document.querySelectorAll('#srReviewBar button');
        btns.forEach((b) => (b.disabled = true));
        const p = preset();
        const name = p.label + ' recording ' + new Date().toLocaleString();
        let file = st.blob;
        try {
            if (Studio.canExport() && !/mp4/.test(st.blob.type)) {
                setStatus('<i class="bx bx-loader-alt bx-spin"></i> Making an MP4… <span id="srConv">0%</span>');
                try {
                    file = await Studio.Export.toMp4(st.blob, (f) => {
                        const el = $('srConv');
                        if (el) el.textContent = Math.round(f * 100) + '%';
                    });
                } catch (e) {
                    file = st.blob; // the editor can still read the WebM
                }
            } else if (Studio.canExport()) {
                try {
                    file = await Studio.Export.toMp4(st.blob);
                } catch (e) {
                    file = st.blob;
                }
            }
            setStatus('<i class="bx bx-loader-alt bx-spin"></i> Saving to your library… <span id="srUp">0%</span>');
            const media = await Studio.upload(file, {
                kind: 'video', name: name + (/mp4/.test(file.type) ? '.mp4' : '.webm'), source: 'record',
                width: p.width, height: p.height, duration: st.blobSeconds, meta: { presetKey: st.preset, mode: st.mode },
            }, (f) => {
                const el = $('srUp');
                if (el) el.textContent = Math.round(f * 100) + '%';
            });
            if (openEditor) {
                setStatus('<i class="bx bx-loader-alt bx-spin"></i> Opening the editor…');
                const res = await Studio.api('POST', C.routes.projectCreate, { mediaId: media.id, presetKey: st.preset, name: name, projectId: C.projectId || null, brandId: C.brandId || null });
                window.location.href = res.data.url;
                return;
            }
            setStatus('<i class="bx bx-check-circle text-success"></i> Saved to your library. <a href="' + esc(C.routes.studio) + '">Back to Studio</a>');
            Studio.toast('success', 'The recording is in your library.');
        } catch (e) {
            setStatus('<span class="text-danger">' + esc(e.message) + '</span>');
        } finally {
            btns.forEach((b) => (b.disabled = false));
        }
    }

    function retake() {
        st.blob = null;
        $('srReview').removeAttribute('src');
        ui('idle');
        setStatus('Ready. Press the red button to record.');
    }

    // ------------------------------------------------------------------
    // Teleprompter (on this screen only)
    // ------------------------------------------------------------------

    const prompter = { running: false, pos: 0 };

    function prompterStep() {
        const box = $('srPrompter');
        if (box.hidden) return;
        const speed = Number($('srPrompterSpeed').value) || 1;
        prompter.pos += speed * 0.9;
        box.querySelector('div').style.transform = 'translateY(' + (-prompter.pos) + 'px)';
    }

    function renderPrompter() {
        const text = $('srPrompterText').value.trim();
        const box = $('srPrompter');
        box.hidden = !text || !$('srPrompterOn').checked;
        box.querySelector('div').textContent = text;
        box.querySelector('div').style.transform = 'translateY(' + (-prompter.pos) + 'px)';
    }

    // ------------------------------------------------------------------
    // Screen state
    // ------------------------------------------------------------------

    function setStatus(html) {
        $('srStatus').innerHTML = html;
    }

    function ui(state) {
        const live = state === 'recording' || state === 'paused';
        $('srRecBar').hidden = state === 'review';
        $('srReviewBar').hidden = state !== 'review';
        $('srReview').hidden = state !== 'review';
        $('srBox').hidden = state === 'review';
        $('srRec').classList.toggle('is-live', live);
        $('srRec').title = live ? 'Stop' : 'Record';
        $('srRec').innerHTML = live ? '<i class="bx bx-stop"></i>' : '<i class="bx bxs-circle"></i>';
        $('srPause').hidden = !live;
        $('srPause').innerHTML = state === 'paused' ? '<i class="bx bx-play"></i> Resume' : '<i class="bx bx-pause"></i> Pause';
        $('srLive').hidden = !live;
        $('srLive').classList.toggle('is-paused', state === 'paused');
        document.querySelectorAll('.sr-setup input, .sr-setup select, .sr-setup button').forEach((el) => {
            if (!el.closest('.sr-prompter-set')) el.disabled = live;
        });
    }

    function renderPresets() {
        $('srPresets').innerHTML = Object.entries(C.presets).map(([k, p]) => '<button type="button" data-p="' + k + '" class="' + (st.preset === k ? 'is-on' : '') + '">'
            + '<span class="shape" style="aspect-ratio:' + p.width + '/' + p.height + '"></span><b><i class="bx ' + esc(p.icon) + '"></i> ' + esc(p.label) + '</b><small>' + p.ratio + ' · max ' + Studio.time(p.maxSeconds) + '</small></button>').join('');
        $('srPresets').querySelectorAll('[data-p]').forEach((b) => (b.onclick = () => {
            st.preset = b.getAttribute('data-p');
            renderPresets();
            fitPreview();
        }));
    }

    function renderMode() {
        document.querySelectorAll('[data-mode]').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-mode') === st.mode));
        $('srCamRow').hidden = st.mode === 'screen';
        $('srBubbleRow').hidden = st.mode !== 'both';
        $('srScreenRow').hidden = st.mode === 'camera';
        document.querySelectorAll('[data-fit]').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-fit') === st.fit));
    }

    function wire() {
        document.querySelectorAll('[data-mode]').forEach((b) => (b.onclick = () => {
            st.mode = b.getAttribute('data-mode');
            st.fit = st.mode === 'camera' ? 'cover' : 'blur';
            renderMode();
            setup();
        }));
        document.querySelectorAll('[data-fit]').forEach((b) => (b.onclick = () => {
            st.fit = b.getAttribute('data-fit');
            renderMode();
        }));
        document.querySelectorAll('[data-bubble]').forEach((b) => (b.onclick = () => {
            st.bubble = b.getAttribute('data-bubble');
            document.querySelectorAll('[data-bubble]').forEach((x) => x.classList.toggle('is-on', x === b));
        }));
        $('srBubbleSize').oninput = (e) => (st.bubbleSize = Number(e.target.value));
        const fail = (e) => setStatus('<span class="text-danger">' + esc(mediaError(e)) + '</span>');
        $('srCam').onchange = () => openCamera().then(() => setStatus('Ready. Press the red button to record.')).catch(fail);
        $('srMic').onchange = () => openMic().then(() => setStatus('Ready. Press the red button to record.')).catch(fail);
        $('srUseMic').onchange = () => openMic().catch(fail);
        $('srMirror').onchange = (e) => (st.mirror = e.target.checked);
        $('srCountdown').onchange = (e) => (st.countdown = e.target.checked);
        $('srAutoStop').onchange = (e) => (st.autoStop = e.target.checked);
        $('srShare').onclick = () => openScreen().then(() => setStatus('Ready. Press the red button to record.')).catch(() => setStatus('No screen was chosen.'));
        $('srRec').onclick = () => (st.recorder && st.recorder.state !== 'inactive' ? stop() : start());
        $('srPause').onclick = pause;
        $('srRetake').onclick = retake;
        $('srSave').onclick = () => save(false);
        $('srEdit').onclick = () => save(true);
        $('srDownload').onclick = () => st.blob && Studio.download(st.blob, 'recording.' + (/mp4/.test(st.blob.type) ? 'mp4' : 'webm'));
        ['srPrompterText', 'srPrompterOn'].forEach((id) => $(id).addEventListener('input', renderPrompter));
        $('srPrompterOn').addEventListener('change', renderPrompter);
        $('srPrompterReset').onclick = () => {
            prompter.pos = 0;
            renderPrompter();
        };
        $('srPrompterPlay').onclick = () => (prompter.running = !prompter.running);
        document.addEventListener('keydown', (e) => {
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) return;
            if (e.key === ' ' && !$('srRecBar').hidden) {
                e.preventDefault();
                $('srRec').click();
            }
        });
        window.addEventListener('beforeunload', (e) => {
            if (st.blob || (st.recorder && st.recorder.state !== 'inactive')) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
    }

    function boot() {
        if (!navigator.mediaDevices || !window.MediaRecorder) {
            setStatus('<span class="text-danger">This browser cannot record. Use Google Chrome or Microsoft Edge.</span>');
            return;
        }
        renderPresets();
        renderMode();
        wire();
        fitHeight();
        fitPreview();
        // fonts and the sidebar can shift things once loaded
        window.addEventListener('load', () => {
            fitHeight();
            fitPreview();
        });
        ui('idle');
        setup();
        navigator.mediaDevices.addEventListener && navigator.mediaDevices.addEventListener('devicechange', listDevices);
    }

    boot();
})();
