/*
 * DS AXIS Studio editor: the screen (panels, inspector, export dialog).
 * Builds everything inside #se and starts the core (studio-editor.js).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const R = Studio.R;
    const E = Studio.E;
    const C = E.C;
    const st = E.st;
    const esc = Studio.esc;
    const clamp = Studio.clamp;

    // ------------------------------------------------------------------
    // Layout
    // ------------------------------------------------------------------

    const TABS = [
        ['media', 'bx-images', 'Media'], ['text', 'bx-text', 'Text'], ['audio', 'bx-music', 'Audio'],
        ['ai', 'bx-bot', 'AI'], ['voice', 'bx-microphone', 'Voice'], ['project', 'bx-slider-alt', 'Size'],
    ];

    function buildLayout() {
        const root = document.getElementById('se');
        const preset = E.preset();
        root.innerHTML = ''
            + '<div class="se-top">'
            + '<a href="' + esc(C.routes.studio) + '" class="se-icon" title="Back to Studio"><i class="bx bx-arrow-back"></i></a>'
            + '<input id="seName" class="se-name" maxlength="150" value="' + esc(C.project.name) + '" aria-label="Project name">'
            + '<button type="button" class="se-chip" id="sePresetChip" title="Change the size"></button>'
            + '<span id="seLen" class="se-len"></span>'
            + '<div class="se-grow"></div>'
            + '<span id="seLoading" class="se-loading" hidden><i class="bx bx-loader-alt bx-spin"></i> <span></span></span>'
            + '<span id="seSaveState" class="se-save is-saved"><i class="bx bx-check-circle"></i> Saved</span>'
            + '<button type="button" class="se-icon" id="seUndo" title="Undo (Ctrl+Z)"><i class="bx bx-undo"></i></button>'
            + '<button type="button" class="se-icon" id="seRedo" title="Redo (Ctrl+Shift+Z)"><i class="bx bx-redo"></i></button>'
            + '<div class="dropdown">'
            + '<button type="button" class="btn btn-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown"><i class="bx bx-export me-1"></i>Export</button>'
            + '<ul class="dropdown-menu dropdown-menu-end">'
            + '<li><a class="dropdown-item" href="#" data-export="video"><i class="bx bx-movie-play me-2"></i>Video (MP4)</a></li>'
            + '<li><a class="dropdown-item" href="#" data-export="jpg"><i class="bx bx-image me-2"></i>This frame as a photo (JPG)</a></li>'
            + '<li><a class="dropdown-item" href="#" data-export="png"><i class="bx bx-image-alt me-2"></i>This frame as a photo (PNG)</a></li>'
            + '</ul></div>'
            + '</div>'
            + '<div class="se-body">'
            + '<aside class="se-left"><nav class="se-tabs">'
            + TABS.map(([k, icon, label]) => '<button type="button" data-tab="' + k + '"><i class="bx ' + icon + '"></i><span>' + label + '</span></button>').join('')
            + '</nav><div class="se-panel" id="sePanel"></div></aside>'
            + '<section class="se-center">'
            + '<div class="se-stage" id="seStage"><div class="se-canvas-box" id="seCanvasBox"><canvas id="seCanvas"></canvas><div class="se-handles" id="seHandles"></div></div></div>'
            + '<div class="se-transport">'
            + '<button type="button" class="se-icon" id="seStart" title="To the start (Home)"><i class="bx bx-skip-previous"></i></button>'
            + '<button type="button" class="se-icon" id="seBack" title="Back a frame (←)"><i class="bx bx-chevron-left"></i></button>'
            + '<button type="button" class="se-play" id="sePlay" title="Play / pause (Space)"><i class="bx bx-play"></i></button>'
            + '<button type="button" class="se-icon" id="seFwd" title="Forward a frame (→)"><i class="bx bx-chevron-right"></i></button>'
            + '<span id="seTimecode" class="se-timecode"></span>'
            + '<div class="se-grow"></div>'
            + '<i class="bx bx-volume-full se-muted-ic"></i><input type="range" id="seMaster" min="0" max="1.5" step="0.05" title="Master volume" class="se-master">'
            + '<button type="button" class="se-icon" id="seFull" title="Full screen preview"><i class="bx bx-fullscreen"></i></button>'
            + '</div></section>'
            + '<aside class="se-right" id="seInspector"></aside>'
            + '</div>'
            + '<div class="se-tlbar">'
            + '<div class="se-grip" id="seGrip" title="Drag to make the timeline taller or shorter"></div>'
            + '<button type="button" class="se-btn" id="seSplit" title="Cut at the playhead (S)"><i class="bx bx-cut"></i><span>Cut</span></button>'
            + '<button type="button" class="se-btn" id="seDelete" title="Delete (Del)"><i class="bx bx-trash"></i><span>Delete</span></button>'
            + '<button type="button" class="se-btn" id="seDup" title="Duplicate (Ctrl+D)"><i class="bx bx-duplicate"></i><span>Duplicate</span></button>'
            + '<span class="sep"></span>'
            + '<button type="button" class="se-btn" id="seAddOverlay" title="A new layer on top"><i class="bx bx-layer-plus"></i><span>Overlay track</span></button>'
            + '<button type="button" class="se-btn" id="seAddAudio" title="A new sound track"><i class="bx bx-plus"></i><span>Audio track</span></button>'
            + '<div class="se-grow"></div>'
            + '<label class="se-check"><input type="checkbox" id="seSnap" checked> Snap</label>'
            + '<button type="button" class="se-icon" id="seFit" title="Fit the whole edit"><i class="bx bx-expand-horizontal"></i></button>'
            + '<i class="bx bx-zoom-out se-muted-ic"></i><input type="range" id="seZoom" min="139" max="640" class="se-zoom"><i class="bx bx-zoom-in se-muted-ic"></i>'
            + '</div>'
            + '<div class="se-tl" id="seTl"></div>';
        renderPresetChip(preset);
    }

    function renderPresetChip() {
        const p = E.preset();
        const chip = document.getElementById('sePresetChip');
        chip.innerHTML = '<i class="bx ' + esc(p ? p.icon : 'bx-crop') + '"></i> ' + esc(p ? p.label : 'Custom') + ' · ' + st.p.width + '×' + st.p.height;
    }

    function wireTop() {
        const name = document.getElementById('seName');
        name.addEventListener('change', () => {
            C.project.name = name.value.trim() || 'Untitled';
            E.markDirty();
        });
        document.getElementById('sePresetChip').onclick = () => showTab('project');
        document.getElementById('seUndo').onclick = () => E.undo();
        document.getElementById('seRedo').onclick = () => E.redo();
        document.getElementById('sePlay').onclick = () => E.toggle();
        document.getElementById('seBack').onclick = () => E.step(-1);
        document.getElementById('seFwd').onclick = () => E.step(1);
        document.getElementById('seStart').onclick = () => E.setTime(0);
        document.getElementById('seSplit').onclick = () => E.split();
        document.getElementById('seDelete').onclick = () => E.remove();
        document.getElementById('seDup').onclick = () => E.duplicate();
        document.getElementById('seAddOverlay').onclick = () => E.addTrack('overlay');
        document.getElementById('seAddAudio').onclick = () => E.addTrack('audio');
        document.getElementById('seFit').onclick = () => E.fit(true);
        const snap = document.getElementById('seSnap');
        snap.onchange = () => (st.snap = snap.checked);
        const zoom = document.getElementById('seZoom');
        zoom.value = Math.round(Math.log(st.zoom) * 100);
        zoom.oninput = () => E.setZoom(Math.exp(zoom.value / 100));
        const master = document.getElementById('seMaster');
        master.value = st.p.masterVolume === undefined ? 1 : st.p.masterVolume;
        master.oninput = () => {
            E.begin();
            st.p.masterVolume = Number(master.value);
        };
        master.onchange = () => E.commit({ timeline: false, inspector: false });
        wireGrip();
        document.getElementById('seFull').onclick = () => {
            const box = document.getElementById('seStage');
            if (document.fullscreenElement) document.exitFullscreen();
            else box.requestFullscreen && box.requestFullscreen();
        };
        document.querySelectorAll('[data-export]').forEach((a) => a.addEventListener('click', (e) => {
            e.preventDefault();
            const kind = a.getAttribute('data-export');
            if (kind === 'video') openExport();
            else exportFrame(kind);
        }));
    }

    /** The timeline's height: dragged on the bar's top edge, remembered in this browser. */
    function wireGrip() {
        const root = document.getElementById('se');
        const grip = document.getElementById('seGrip');
        const KEY = 'studio.timelineHeight';
        const apply = (h) => {
            h = clamp(Math.round(h), 120, Math.round(window.innerHeight * 0.65));
            root.style.setProperty('--se-tl-h', h + 'px');
            return h;
        };
        try {
            const saved = Number(window.localStorage.getItem(KEY));
            if (saved > 0) apply(saved);
        } catch (e) { /* storage blocked: keep the default */ }
        grip.addEventListener('pointerdown', (e) => {
            e.preventDefault();
            grip.setPointerCapture(e.pointerId);
            grip.classList.add('is-drag');
            let h = null;
            const move = (ev) => {
                // the timeline starts under the 40px bar that holds the grip
                h = apply(window.innerHeight - ev.clientY - 40);
                E.fitStage();
            };
            const up = () => {
                grip.removeEventListener('pointermove', move);
                grip.removeEventListener('pointerup', up);
                grip.classList.remove('is-drag');
                E.renderTimeline();
                if (h) {
                    try {
                        window.localStorage.setItem(KEY, String(h));
                    } catch (x) { /* fine */ }
                }
            };
            grip.addEventListener('pointermove', move);
            grip.addEventListener('pointerup', up);
        });
    }

    // ------------------------------------------------------------------
    // Panels
    // ------------------------------------------------------------------

    let currentTab = 'media';
    function showTab(tab) {
        currentTab = tab;
        document.querySelectorAll('.se-tabs button').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-tab') === tab));
        const panel = document.getElementById('sePanel');
        ({ media: panelMedia, text: panelText, audio: panelAudio, ai: panelAi, voice: panelVoice, project: panelProject })[tab](panel);
    }

    // ---- Media -------------------------------------------------------

    let mediaFilter = 'all';
    let libraryLoaded = false;

    function panelMedia(panel) {
        panel.innerHTML = '<div class="se-ph"><h6>Media</h6>'
            + '<label class="btn btn-sm btn-primary mb-0"><i class="bx bx-upload me-1"></i>Upload<input type="file" id="seFiles" multiple hidden accept="video/*,image/*,audio/*"></label></div>'
            + '<div class="se-chips">' + [['all', 'All'], ['video', 'Videos'], ['image', 'Photos'], ['audio', 'Audio'], ['export', 'Exports']]
                .map(([k, l]) => '<button type="button" class="' + (mediaFilter === k ? 'is-on' : '') + '" data-mf="' + k + '">' + l + '</button>').join('') + '</div>'
            + '<div id="seUploads"></div>'
            + '<div class="se-drop" id="seDrop"><i class="bx bx-cloud-upload"></i> Drop files here</div>'
            + '<div class="se-grid" id="seMediaGrid"></div>'
            + '<p class="se-hint mt-2"><i class="bx bx-info-circle"></i> Drag a file onto a track, or press <b>+</b> to add it at the end of the video. <i class="bx bx-layer"></i> puts it on top as an overlay.</p>'
            + '<a class="se-link" href="' + esc(C.routes.record) + '?project=' + C.project.id + '"><i class="bx bx-video-recording"></i> Record a new clip</a>';
        panel.querySelectorAll('[data-mf]').forEach((b) => (b.onclick = () => {
            mediaFilter = b.getAttribute('data-mf');
            panelMedia(panel);
        }));
        panel.querySelector('#seFiles').onchange = (e) => uploadFiles(Array.from(e.target.files));
        const drop = panel.querySelector('#seDrop');
        ['dragover', 'dragenter'].forEach((ev) => drop.addEventListener(ev, (e) => {
            if (!e.dataTransfer.types.includes('Files')) return;
            e.preventDefault();
            drop.classList.add('is-over');
        }));
        drop.addEventListener('dragleave', () => drop.classList.remove('is-over'));
        drop.addEventListener('drop', (e) => {
            e.preventDefault();
            drop.classList.remove('is-over');
            uploadFiles(Array.from(e.dataTransfer.files));
        });
        renderGrid();
        if (!libraryLoaded) loadLibrary();
    }

    async function loadLibrary() {
        try {
            const res = await Studio.get(C.routes.library, { per: 200 });
            res.data.forEach((m) => E.media.set(Number(m.id), m));
            libraryLoaded = true;
            if (currentTab === 'media') renderGrid();
            if (currentTab === 'audio') renderMyAudio();
        } catch (e) {
            Studio.toast('error', e.message);
        }
    }

    function mediaCard(m) {
        const pic = m.thumb ? '<img src="' + esc(m.thumb) + '" alt="" loading="lazy">' : '<i class="bx ' + (m.kind === 'audio' ? 'bx-music' : m.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>';
        const dur = m.duration ? '<span class="dur">' + Studio.time(m.duration) + '</span>' : '';
        const canOverlay = m.kind !== 'audio';
        return '<div class="se-card" draggable="true" data-media="' + m.id + '" title="' + esc(m.name) + (m.attribution ? '\n' + esc(m.attribution) : '') + '">'
            + '<div class="pic">' + pic + dur + '<span class="src">' + esc(m.sourceLabel || '') + '</span></div>'
            + '<div class="nm">' + esc(m.name) + '</div>'
            + '<div class="acts"><button type="button" data-add="' + m.id + '" title="Add to the video"><i class="bx bx-plus"></i></button>'
            + (canOverlay ? '<button type="button" data-ov="' + m.id + '" title="Add on top (overlay) at the playhead"><i class="bx bx-layer"></i></button>' : '')
            + '</div></div>';
    }

    function renderGrid() {
        const grid = document.getElementById('seMediaGrid');
        if (!grid) return;
        const list = Array.from(E.media.values())
            .filter((m) => m.status === 'ready')
            .filter((m) => mediaFilter === 'all' || (mediaFilter === 'export' ? m.source === 'export' : m.kind === mediaFilter && m.source !== 'export'))
            .sort((a, b) => b.id - a.id);
        grid.innerHTML = list.length ? list.map(mediaCard).join('') : '<div class="se-empty"><i class="bx bx-folder-open"></i>' + (libraryLoaded ? 'Nothing here yet. Upload a file or record one.' : 'Loading…') + '</div>';
        grid.querySelectorAll('[data-add]').forEach((b) => (b.onclick = () => E.addMedia(Number(b.getAttribute('data-add')))));
        grid.querySelectorAll('[data-ov]').forEach((b) => (b.onclick = () => E.addMedia(Number(b.getAttribute('data-ov')), { overlay: true })));
        grid.querySelectorAll('[draggable]').forEach((card) => card.addEventListener('dragstart', (e) => {
            e.dataTransfer.setData('text/studio-media', card.getAttribute('data-media'));
            e.dataTransfer.effectAllowed = 'copy';
        }));
    }

    async function uploadFiles(files) {
        const box = document.getElementById('seUploads');
        for (const file of files) {
            const kind = Studio.kindOf(file.type, file.name);
            if (!kind) {
                Studio.toast('warning', file.name + ' is not a video, photo or sound file.');
                continue;
            }
            const row = document.createElement('div');
            row.className = 'se-up';
            row.innerHTML = '<div class="nm">' + esc(file.name) + '</div><div class="bar"><i style="width:0%"></i></div>';
            box && box.appendChild(row);
            try {
                const m = await Studio.upload(file, { name: file.name, source: 'upload', projectId: C.project.id }, (f) => (row.querySelector('i').style.width = Math.round(f * 100) + '%'));
                E.media.set(Number(m.id), m);
                row.remove();
                renderGrid();
                Studio.toast('success', file.name + ' is in your library.');
            } catch (e) {
                row.classList.add('is-err');
                row.querySelector('.bar').outerHTML = '<div class="err">' + esc(e.message) + '</div>';
            }
        }
    }

    // ---- Text --------------------------------------------------------

    const EMOJIS = ['💡', '🌱', '🌾', '🔥', '⭐', '✅', '❓', '👉', '🎮', '🏆', '🎖️', '📈', '💰', '🚀', '❤️', '😂'];

    function panelText(panel) {
        const themeOpts = C.themes.map((t) => '<option value="' + t.id + '"' + (Number(st.p.themeId) === Number(t.id) ? ' selected' : '') + '>' + esc(t.name) + '</option>').join('');
        panel.innerHTML = '<div class="se-ph"><h6>Text & trivia</h6></div>'
            + '<label class="se-lab">Theme (brand look)</label><div class="d-flex gap-2"><select class="form-select form-select-sm" id="seThemeSel">' + themeOpts + '</select>'
            + '<button type="button" class="btn btn-sm btn-outline-light text-nowrap" id="seThemeAll" title="Give every text this theme">All texts</button></div>'
            + '<div class="se-variants" id="seVariants">' + Object.keys(R.VARIANTS).map((v) => '<button type="button" data-variant="' + v + '"><canvas width="240" height="150"></canvas><span>' + esc(R.VARIANTS[v]) + '</span></button>').join('') + '</div>'
            + '<div class="se-box"><label class="se-lab">Quick trivia</label>'
            + '<textarea class="form-control form-control-sm" id="seQuickTrivia" rows="3" placeholder="Did you know rice is a grass? Put *stars* around words to highlight them."></textarea>'
            + '<input class="form-control form-control-sm mt-2" id="seQuickAnswer" placeholder="Answer, shown a moment later (optional)">'
            + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="seQuickAdd"><i class="bx bx-plus me-1"></i>Add trivia at the playhead</button></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-bot"></i> Trivia ideas from AI</label>'
            + '<div class="d-flex gap-2"><input class="form-control form-control-sm" id="seIdeaTopic" placeholder="Topic, e.g. rice farming"><button type="button" class="btn btn-sm btn-outline-light" id="seIdeaGo">Ideas</button></div>'
            + '<div id="seIdeas" class="se-ideas"></div></div>'
            + '<label class="se-lab">Stickers</label><div class="se-emojis">' + EMOJIS.map((e) => '<button type="button" data-emoji="' + e + '">' + e + '</button>').join('') + '</div>';

        const sel = panel.querySelector('#seThemeSel');
        sel.onchange = () => {
            E.change(() => (st.p.themeId = Number(sel.value)));
            drawVariantPreviews();
        };
        panel.querySelector('#seThemeAll').onclick = () => E.change(() => {
            for (const t of st.p.tracks) for (const it of t.items) if (it.type === 'text') it.text.themeId = Number(sel.value);
        });
        panel.querySelectorAll('[data-variant]').forEach((b) => (b.onclick = () => E.addText(b.getAttribute('data-variant'))));
        panel.querySelector('#seQuickAdd').onclick = () => {
            const body = panel.querySelector('#seQuickTrivia').value.trim();
            if (!body) return panel.querySelector('#seQuickTrivia').focus();
            const item = E.addText('trivia', body);
            const answer = panel.querySelector('#seQuickAnswer').value.trim();
            if (answer) E.change(() => {
                item.text.answer = answer;
                item.text.revealAt = 2.5;
            });
            panel.querySelector('#seQuickTrivia').value = '';
            panel.querySelector('#seQuickAnswer').value = '';
        };
        panel.querySelectorAll('[data-emoji]').forEach((b) => (b.onclick = () => {
            const item = E.addText('plain', b.getAttribute('data-emoji'));
            E.change(() => {
                item.text.size = 2.2;
                item.box.w = 0.3;
                item.enter = { type: 'pop', dur: 0.4 };
            });
        }));
        panel.querySelector('#seIdeaGo').onclick = suggestTrivia;
        E.fontsReady().then(drawVariantPreviews);
        drawVariantPreviews();
    }

    function drawVariantPreviews() {
        const theme = E.theme(st.p.themeId);
        document.querySelectorAll('#seVariants [data-variant]').forEach((b) => {
            const v = b.getAttribute('data-variant');
            const c = b.querySelector('canvas');
            const g = c.getContext('2d');
            const proj = { width: 1080, height: 675, themeId: theme.id };
            g.setTransform(240 / 1080, 0, 0, 150 / 675, 0, 0);
            g.fillStyle = '#2b3040';
            g.fillRect(0, 0, 1080, 675);
            const sample = {
                trivia: 'Rice is a type of *grass*.', title: 'Big *news*', lower: 'Agri expert', bubble: 'Hi there!', caption: 'A caption line', plain: 'Plain text',
            }[v];
            const item = {
                id: 'pv', type: 'text', start: 0, in: 0, out: 5, speed: 1, box: { x: 0.5, y: 0.5, w: v === 'lower' ? 0.8 : 0.86, rot: 0 },
                text: { variant: v, themeId: theme.id, size: 1.25, label: v === 'trivia' ? theme.triviaLabel : v === 'lower' ? 'Your Name' : '', body: sample },
            };
            try {
                R.drawText(g, item, 3, proj, { theme: (id) => E.theme(id), logo: () => null, bounds: null });
            } catch (e) { /* preview only */ }
        });
    }

    async function suggestTrivia() {
        const topic = document.getElementById('seIdeaTopic').value.trim();
        const box = document.getElementById('seIdeas');
        if (!topic) return document.getElementById('seIdeaTopic').focus();
        box.innerHTML = '<div class="se-hint"><i class="bx bx-loader-alt bx-spin"></i> Thinking…</div>';
        try {
            const res = await Studio.api('POST', C.routes.aiText, { kind: 'trivia', topic, brandId: C.project.brandId || null });
            box.innerHTML = res.data.items.map((t, i) => '<button type="button" data-idea="' + i + '"><b>' + esc(t.body) + '</b>' + (t.answer ? '<small>' + esc(t.answer) + '</small>' : '') + '</button>').join('');
            box.querySelectorAll('[data-idea]').forEach((b) => (b.onclick = () => {
                const idea = res.data.items[Number(b.getAttribute('data-idea'))];
                const item = E.addText('trivia', idea.body);
                if (idea.answer) E.change(() => {
                    item.text.answer = idea.answer;
                    item.text.revealAt = 2.5;
                });
            }));
        } catch (e) {
            box.innerHTML = '<div class="se-hint text-danger">' + esc(e.message) + '</div>';
        }
    }

    // ---- Audio -------------------------------------------------------

    let musicResults = [];
    let previewAudio = null;

    function panelAudio(panel) {
        panel.innerHTML = '<div class="se-ph"><h6>Audio</h6></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-search"></i> Free music & sounds</label>'
            + '<div class="d-flex gap-2"><input class="form-control form-control-sm" id="seMusicQ" placeholder="e.g. upbeat, lofi, epic"><select class="form-select form-select-sm" id="seMusicCat" style="max-width:7.5rem"><option value="music">Music</option><option value="sfx">Sound effects</option></select></div>'
            + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="seMusicGo">Search</button>'
            + '<p class="se-hint mt-2">Creative Commons tracks that allow business use (from Jamendo, Freesound, Wikimedia via Openverse). Some ask for credit: it is saved with the track and offered when you schedule the post.</p>'
            + '<div id="seMusic" class="se-tracks"></div></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-bell"></i> Built-in sounds (free, no credit)</label><div class="se-sfx">'
            + Object.keys(Studio.SFX).map((k) => '<span><button type="button" class="pv" data-sfxpv="' + k + '" title="Listen"><i class="bx bx-play"></i></button><button type="button" data-sfx="' + k + '">' + esc(Studio.SFX[k].label) + ' <i class="bx bx-plus"></i></button></span>').join('')
            + '</div></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-folder"></i> My audio</label><div id="seMyAudio" class="se-tracks"></div>'
            + '<label class="btn btn-sm btn-outline-light w-100 mt-2 mb-0"><i class="bx bx-upload me-1"></i>Upload music or a sound<input type="file" id="seAudioFile" hidden accept="audio/*"></label>'
            + '<div id="seUploads"></div></div>';
        panel.querySelector('#seMusicGo').onclick = searchMusic;
        panel.querySelector('#seMusicQ').addEventListener('keydown', (e) => {
            if (e.key === 'Enter') searchMusic();
        });
        panel.querySelectorAll('[data-sfxpv]').forEach((b) => (b.onclick = () => {
            E.audioCtx().resume();
            E.playSfx(b.getAttribute('data-sfxpv'), 0.9);
        }));
        panel.querySelectorAll('[data-sfx]').forEach((b) => (b.onclick = () => E.addSfx(b.getAttribute('data-sfx'))));
        panel.querySelector('#seAudioFile').onchange = (e) => uploadFiles(Array.from(e.target.files)).then(renderMyAudio);
        renderMusic();
        renderMyAudio();
        if (!libraryLoaded) loadLibrary();
    }

    async function searchMusic() {
        const q = document.getElementById('seMusicQ').value.trim();
        const cat = document.getElementById('seMusicCat').value;
        const box = document.getElementById('seMusic');
        box.innerHTML = '<div class="se-hint"><i class="bx bx-loader-alt bx-spin"></i> Searching…</div>';
        try {
            const res = await Studio.get(C.routes.musicSearch, { q, category: cat });
            musicResults = res.data.results;
            renderMusic();
        } catch (e) {
            box.innerHTML = '<div class="se-hint text-danger">' + esc(e.message) + '</div>';
        }
    }

    function renderMusic() {
        const box = document.getElementById('seMusic');
        if (!box) return;
        if (!musicResults.length) {
            box.innerHTML = '';
            return;
        }
        box.innerHTML = musicResults.map((r, i) => '<div class="se-track">'
            + '<button type="button" class="pv" data-mpv="' + i + '" title="Listen"><i class="bx bx-play"></i></button>'
            + '<div class="info"><b>' + esc(r.title) + '</b><small>' + esc(r.creator || '') + (r.duration ? ' · ' + Studio.time(r.duration) : '') + ' · <span class="lic">' + esc(r.licenseLabel) + '</span></small></div>'
            + '<button type="button" class="btn btn-sm btn-primary" data-muse="' + i + '">Use</button></div>').join('');
        box.querySelectorAll('[data-mpv]').forEach((b) => (b.onclick = () => togglePreview(b, musicResults[Number(b.getAttribute('data-mpv'))].previewUrl)));
        box.querySelectorAll('[data-muse]').forEach((b) => (b.onclick = () => importMusic(b, musicResults[Number(b.getAttribute('data-muse'))])));
    }

    function togglePreview(btn, url) {
        if (previewAudio && previewAudio.dataset.url === url && !previewAudio.paused) {
            previewAudio.pause();
            btn.innerHTML = '<i class="bx bx-play"></i>';
            return;
        }
        if (previewAudio) previewAudio.pause();
        document.querySelectorAll('[data-mpv],[data-apv]').forEach((b) => (b.innerHTML = '<i class="bx bx-play"></i>'));
        previewAudio = new Audio(url);
        previewAudio.dataset.url = url;
        previewAudio.volume = 0.8;
        previewAudio.play().catch(() => Studio.toast('error', 'This track cannot be played right now.'));
        btn.innerHTML = '<i class="bx bx-pause"></i>';
        previewAudio.onended = () => (btn.innerHTML = '<i class="bx bx-play"></i>');
    }

    async function importMusic(btn, r) {
        btn.disabled = true;
        btn.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i>';
        try {
            const res = await Studio.api('POST', C.routes.musicImport, { openverseId: r.id, projectId: C.project.id });
            const m = res.data;
            E.media.set(Number(m.id), m);
            if (previewAudio) previewAudio.pause();
            E.addMedia(Number(m.id));
            Studio.toast('success', '"' + r.title + '" added under the video.' + (m.attribution ? ' Credit saved.' : ''));
            renderMyAudio();
        } catch (e) {
            Studio.toast('error', e.message);
        } finally {
            btn.disabled = false;
            btn.textContent = 'Use';
        }
    }

    function renderMyAudio() {
        const box = document.getElementById('seMyAudio');
        if (!box) return;
        const list = Array.from(E.media.values()).filter((m) => m.kind === 'audio' && m.status === 'ready').sort((a, b) => b.id - a.id);
        box.innerHTML = list.length ? list.map((m) => '<div class="se-track">'
            + '<button type="button" class="pv" data-apv="' + m.id + '" title="Listen"><i class="bx bx-play"></i></button>'
            + '<div class="info"><b>' + esc(m.name) + '</b><small>' + esc(m.sourceLabel) + (m.duration ? ' · ' + Studio.time(m.duration) : '') + (m.license ? ' · <span class="lic">' + esc(m.license) + '</span>' : '') + '</small></div>'
            + '<button type="button" class="btn btn-sm btn-outline-light" data-aadd="' + m.id + '"><i class="bx bx-plus"></i></button></div>').join('')
            : '<div class="se-hint">No audio yet.</div>';
        box.querySelectorAll('[data-apv]').forEach((b) => (b.onclick = () => togglePreview(b, E.media.get(Number(b.getAttribute('data-apv'))).url)));
        box.querySelectorAll('[data-aadd]').forEach((b) => (b.onclick = () => E.addMedia(Number(b.getAttribute('data-aadd')))));
    }

    // ---- AI ----------------------------------------------------------

    const aiJobs = [];

    function panelAi(panel) {
        const ai = C.ai;
        if (!ai.image.length && !ai.video.length) {
            panel.innerHTML = '<div class="se-ph"><h6>Make with AI</h6></div><div class="se-empty"><i class="bx bx-key"></i>Add an OpenAI or Google Gemini key in <a href="' + esc(C.routes.settings) + '#ai">Studio &gt; Settings</a> to make pictures and videos with AI.</div>';
            return;
        }
        const portrait = st.p.height > st.p.width;
        panel.innerHTML = '<div class="se-ph"><h6>Make with AI</h6></div>'
            + '<div class="se-seg" id="seAiKind"><button type="button" data-k="image" class="is-on"><i class="bx bx-image"></i> Picture</button><button type="button" data-k="video"' + (ai.video.length ? '' : ' disabled title="Add a Gemini key for video"') + '><i class="bx bx-video"></i> Video</button></div>'
            + '<label class="se-lab">Describe it</label><textarea class="form-control form-control-sm" id="seAiPrompt" rows="4" placeholder="A Filipino farmer smiling in a golden rice field at sunrise, cinematic"></textarea>'
            + '<label class="se-lab">Model</label><select class="form-select form-select-sm" id="seAiModel"></select>'
            + '<div id="seAiVideoOpts" hidden><div class="row g-2"><div class="col-6"><label class="se-lab">Length (s)</label><input type="number" class="form-control form-control-sm" id="seAiSecs" min="' + C.ai.seconds[0] + '" max="' + C.ai.seconds[1] + '" value="8"></div>'
            + '<div class="col-6"><label class="se-lab">Quality</label><select class="form-select form-select-sm" id="seAiRes">' + Object.entries(C.ai.resolutions).map(([k, l]) => '<option value="' + k + '">' + esc(l) + '</option>').join('') + '</select></div></div></div>'
            + '<p class="se-hint">Shape: <b>' + (portrait ? 'portrait' : st.p.width === st.p.height ? 'square' : 'landscape') + '</b>, from this project\'s size.</p>'
            + '<button type="button" class="btn btn-sm btn-primary w-100" id="seAiGo"><i class="bx bx-magic-wand me-1"></i>Generate</button>'
            + '<div id="seAiJobs" class="mt-3"></div>';
        let kind = 'image';
        const models = () => {
            const list = kind === 'image' ? ai.image : ai.video;
            panel.querySelector('#seAiModel').innerHTML = list.map((m) => '<option value="' + esc(m.provider + '|' + m.model) + '">' + esc(m.label) + '</option>').join('');
            panel.querySelector('#seAiVideoOpts').hidden = kind !== 'video';
        };
        panel.querySelectorAll('#seAiKind button').forEach((b) => (b.onclick = () => {
            kind = b.getAttribute('data-k');
            panel.querySelectorAll('#seAiKind button').forEach((x) => x.classList.toggle('is-on', x === b));
            models();
        }));
        models();
        panel.querySelector('#seAiGo').onclick = async () => {
            const prompt = panel.querySelector('#seAiPrompt').value.trim();
            if (prompt.length < 5) return panel.querySelector('#seAiPrompt').focus();
            const [provider, model] = panel.querySelector('#seAiModel').value.split('|');
            const btn = panel.querySelector('#seAiGo');
            btn.disabled = true;
            try {
                const res = await Studio.api('POST', C.routes.aiStart, {
                    kind, provider, model, prompt, width: st.p.width, height: st.p.height, projectId: C.project.id,
                    seconds: kind === 'video' ? Number(panel.querySelector('#seAiSecs').value) : null,
                    resolution: kind === 'video' ? panel.querySelector('#seAiRes').value : null,
                });
                const job = res.data;
                aiJobs.unshift(job);
                renderJobs();
                Studio.api('POST', C.routes.aiRun, { id: job.id }).catch(() => null);
                pollJob(job);
            } catch (e) {
                Studio.toast('error', e.message);
            } finally {
                btn.disabled = false;
            }
        };
        renderJobs();
    }

    async function pollJob(job) {
        for (let i = 0; i < 400; i++) {
            await Studio.sleep(i < 10 ? 3000 : 6000);
            try {
                const res = await Studio.get(C.routes.aiStatus, { id: job.id });
                Object.assign(job, res.data);
                renderJobs();
                if (job.status === 'done' || job.status === 'failed') {
                    if (job.media) {
                        E.media.set(Number(job.media.id), job.media);
                        Studio.toast('success', 'Your AI ' + job.kind + ' is ready.');
                    } else if (job.status === 'failed') {
                        Studio.toast('error', job.error || 'The AI could not make it.');
                    }
                    return;
                }
            } catch (e) { /* try again */ }
        }
    }

    function renderJobs() {
        const box = document.getElementById('seAiJobs');
        if (!box) return;
        box.innerHTML = aiJobs.map((j) => {
            if (j.status === 'done' && j.media) {
                return '<div class="se-job is-done"><div class="pic">' + (j.media.thumb ? '<img src="' + esc(j.media.thumb) + '">' : '') + '</div><div class="info"><b>' + esc(j.media.name) + '</b>'
                    + '<div class="d-flex gap-1 mt-1"><button type="button" class="btn btn-sm btn-primary" data-jadd="' + j.media.id + '">Add</button><button type="button" class="btn btn-sm btn-outline-light" data-jov="' + j.media.id + '">On top</button></div></div></div>';
            }
            if (j.status === 'failed') return '<div class="se-job is-err"><i class="bx bx-error-circle"></i><div class="info"><b>Not made</b><small>' + esc(j.error || '') + '</small></div></div>';
            return '<div class="se-job"><i class="bx bx-loader-alt bx-spin"></i><div class="info"><b>Making your ' + esc(j.kind) + '…</b><small>' + (j.kind === 'video' ? 'Videos take one to five minutes. You can keep editing.' : 'Usually 10–60 seconds.') + '</small></div></div>';
        }).join('');
        box.querySelectorAll('[data-jadd]').forEach((b) => (b.onclick = () => E.addMedia(Number(b.getAttribute('data-jadd')))));
        box.querySelectorAll('[data-jov]').forEach((b) => (b.onclick = () => E.addMedia(Number(b.getAttribute('data-jov')), { overlay: true })));
    }

    // ---- Voiceover ---------------------------------------------------

    let vo = null;

    function panelVoice(panel) {
        panel.innerHTML = '<div class="se-ph"><h6>Voiceover</h6></div>'
            + '<p class="se-hint">Talk over the video: the recording starts at the playhead and lands on the "Voice & sounds" track.</p>'
            + '<label class="se-lab">Microphone</label><select class="form-select form-select-sm" id="seMic"><option value="">Default microphone</option></select>'
            + '<label class="se-check mt-2"><input type="checkbox" id="seVoPlay" checked> Play the video while I talk (heard in headphones only)</label>'
            + '<label class="se-check"><input type="checkbox" id="seVoMute"> Mute the clips\' own sound under the voiceover</label>'
            + '<div class="se-meter mt-3"><i id="seVoLevel"></i></div>'
            + '<button type="button" class="btn btn-danger w-100 mt-3" id="seVoGo"><i class="bx bx-microphone me-1"></i>Start recording</button>'
            + '<div id="seVoState" class="se-hint mt-2"></div>';
        navigator.mediaDevices && navigator.mediaDevices.enumerateDevices().then((devs) => {
            const sel = panel.querySelector('#seMic');
            devs.filter((d) => d.kind === 'audioinput' && d.deviceId).forEach((d, i) => sel.insertAdjacentHTML('beforeend', '<option value="' + esc(d.deviceId) + '">' + esc(d.label || 'Microphone ' + (i + 1)) + '</option>'));
        }).catch(() => null);
        panel.querySelector('#seVoGo').onclick = () => (vo ? stopVoice() : startVoice(panel));
    }

    async function startVoice(panel) {
        const state = panel.querySelector('#seVoState');
        try {
            const deviceId = panel.querySelector('#seMic').value;
            const stream = await navigator.mediaDevices.getUserMedia({ audio: deviceId ? { deviceId: { exact: deviceId }, echoCancellation: true, noiseSuppression: true } : { echoCancellation: true, noiseSuppression: true } });
            const mime = ['audio/webm;codecs=opus', 'audio/mp4', 'audio/webm'].find((m) => window.MediaRecorder && MediaRecorder.isTypeSupported(m)) || '';
            const rec = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
            const chunks = [];
            rec.ondataavailable = (e) => e.data.size && chunks.push(e.data);
            const ctx = E.audioCtx();
            await ctx.resume();
            const an = ctx.createAnalyser();
            an.fftSize = 512;
            ctx.createMediaStreamSource(stream).connect(an);
            const buf = new Uint8Array(an.fftSize);
            const level = panel.querySelector('#seVoLevel');
            const meter = () => {
                if (!vo) return;
                an.getByteTimeDomainData(buf);
                let peak = 0;
                for (const v of buf) peak = Math.max(peak, Math.abs(v - 128));
                level.style.width = Math.min(100, peak / 1.28) + '%';
                requestAnimationFrame(meter);
            };
            for (let n = 3; n > 0; n--) {
                state.innerHTML = '<b class="se-count">' + n + '</b>';
                await Studio.sleep(700);
            }
            const startAt = st.time;
            vo = { stream, rec, chunks, startAt, muteClips: panel.querySelector('#seVoMute').checked };
            rec.start(500);
            if (panel.querySelector('#seVoPlay').checked) E.play();
            meter();
            const go = panel.querySelector('#seVoGo');
            go.className = 'btn btn-dark w-100 mt-3';
            go.innerHTML = '<i class="bx bx-stop-circle me-1"></i>Stop';
            const tick = () => {
                if (!vo) return;
                state.innerHTML = '<span class="se-rec"></span> Recording… ' + Studio.time((performance.now() - vo.t0) / 1000, true);
                setTimeout(tick, 200);
            };
            vo.t0 = performance.now();
            tick();
        } catch (e) {
            state.innerHTML = '<span class="text-danger">' + esc(e.name === 'NotAllowedError' ? 'The browser was not allowed to use the microphone.' : e.message) + '</span>';
        }
    }

    function stopVoice() {
        const v = vo;
        vo = null;
        E.pause();
        const panel = document.getElementById('sePanel');
        const state = panel.querySelector('#seVoState');
        v.rec.onstop = async () => {
            v.stream.getTracks().forEach((t) => t.stop());
            const blob = new Blob(v.chunks, { type: v.rec.mimeType || 'audio/webm' });
            const seconds = (performance.now() - v.t0) / 1000;
            state.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Saving the voiceover…';
            try {
                const m = await Studio.upload(blob, { kind: 'audio', name: 'Voiceover ' + new Date().toLocaleTimeString(), source: 'voiceover', projectId: C.project.id, duration: seconds, width: null, height: null, thumb: null });
                if (!m.duration) m.duration = seconds;
                E.media.set(Number(m.id), m);
                const track = st.p.tracks.find((t) => t.type === 'audio' && t.name.indexOf('Voice') === 0) || st.p.tracks.filter((t) => t.type === 'audio').pop();
                const item = { id: Studio.uid(), type: 'audio', mediaId: Number(m.id), start: v.startAt, in: 0, out: m.duration || seconds, speed: 1, volume: 1 };
                E.change(() => {
                    track.items.push(item);
                    if (v.muteClips) {
                        for (const t of st.p.tracks) for (const it of t.items) {
                            if (it.type === 'video' && it.start < item.start + R.len(item) && R.end(it) > item.start) it.muted = true;
                        }
                    }
                });
                E.ensurePlayers();
                E.select(item.id);
                state.innerHTML = '<i class="bx bx-check-circle text-success"></i> Voiceover added.';
            } catch (e) {
                state.innerHTML = '<span class="text-danger">' + esc(e.message) + '</span>';
            }
            const go = panel.querySelector('#seVoGo');
            if (go) {
                go.className = 'btn btn-danger w-100 mt-3';
                go.innerHTML = '<i class="bx bx-microphone me-1"></i>Start recording';
            }
        };
        v.rec.stop();
    }

    // ---- Project / size ----------------------------------------------

    function panelProject(panel) {
        const presets = C.presets;
        const brandOpts = '<option value="">No brand</option>' + C.brands.map((b) => '<option value="' + b.id + '"' + (Number(C.project.brandId) === Number(b.id) ? ' selected' : '') + '>' + esc(b.name) + '</option>').join('');
        panel.innerHTML = '<div class="se-ph"><h6>Size & length</h6></div>'
            + '<div class="se-presets">' + Object.entries(presets).map(([k, p]) => '<button type="button" data-preset="' + k + '" class="' + (C.project.presetKey === k ? 'is-on' : '') + '">'
                + '<span class="shape" style="aspect-ratio:' + p.width + '/' + p.height + '"></span><b><i class="bx ' + esc(p.icon) + '"></i> ' + esc(p.label) + '</b><small>' + p.ratio + ' · up to ' + Studio.time(p.maxSeconds) + '<br>Best: ' + esc(p.ideal) + '</small></button>').join('') + '</div>'
            + '<div class="row g-2 mt-1"><div class="col-6"><label class="se-lab">Width</label><input type="number" class="form-control form-control-sm" id="seW" value="' + st.p.width + '" min="240" max="3840" step="2"></div>'
            + '<div class="col-6"><label class="se-lab">Height</label><input type="number" class="form-control form-control-sm" id="seH" value="' + st.p.height + '" min="240" max="3840" step="2"></div>'
            + '<div class="col-6"><label class="se-lab">Frame rate</label><select class="form-select form-select-sm" id="seFps">' + [24, 25, 30, 60].map((f) => '<option' + (st.p.fps === f ? ' selected' : '') + '>' + f + '</option>').join('') + '</select></div>'
            + '<div class="col-6"><label class="se-lab">Longest (s)</label><input type="number" class="form-control form-control-sm" id="seMax" value="' + (E.maxSeconds() || '') + '" min="1" max="43200"></div></div>'
            + '<div class="se-lenbox mt-2" id="seLenBox"></div>'
            + '<label class="se-lab">Fit the main clips</label><div class="se-seg" id="seFitAll"><button type="button" data-fit="cover">Fill (crop)</button><button type="button" data-fit="contain">Whole (bars)</button><button type="button" data-fit="blur">Whole on blur</button></div>'
            + '<label class="se-lab">Background</label><input type="color" class="form-control form-control-color" id="seBg" value="' + esc(st.p.background || '#000000') + '">'
            + '<label class="se-lab">Brand</label><select class="form-select form-select-sm" id="seBrand">' + brandOpts + '</select>'
            + '<p class="se-hint mt-1">The brand sets the default theme of new texts and the accounts offered when you schedule.</p>'
            + '<div class="se-box mt-3"><label class="se-lab">Keyboard</label><div class="se-keys"><span><kbd>Space</kbd> play</span><span><kbd>S</kbd> cut</span><span><kbd>Del</kbd> delete</span><span><kbd>Ctrl Z</kbd> undo</span><span><kbd>Ctrl D</kbd> duplicate</span><span><kbd>← →</kbd> frame</span><span><kbd>Ctrl wheel</kbd> zoom</span><span><kbd>Alt</kbd> drag without snap</span></div></div>';

        panel.querySelectorAll('[data-preset]').forEach((b) => (b.onclick = () => applyPreset(b.getAttribute('data-preset'))));
        const size = () => {
            const w = clamp(Math.round(Number(panel.querySelector('#seW').value) / 2) * 2, 240, 3840);
            const h = clamp(Math.round(Number(panel.querySelector('#seH').value) / 2) * 2, 240, 3840);
            C.project.presetKey = 'custom';
            E.change(() => {
                st.p.width = w;
                st.p.height = h;
            });
            C.project.width = w;
            C.project.height = h;
            renderPresetChip();
            panelProject(panel);
        };
        panel.querySelector('#seW').onchange = size;
        panel.querySelector('#seH').onchange = size;
        panel.querySelector('#seFps').onchange = (e) => {
            E.change(() => (st.p.fps = Number(e.target.value)));
            C.project.fps = st.p.fps;
        };
        panel.querySelector('#seMax').onchange = (e) => {
            C.project.maxSeconds = Number(e.target.value) || null;
            E.markDirty();
            E.renderTop();
            E.renderTimeline();
            renderLenBox();
        };
        panel.querySelectorAll('[data-fit]').forEach((b) => (b.onclick = () => E.change(() => {
            for (const it of E.mainTrack().items) it.fit = b.getAttribute('data-fit');
        })));
        panel.querySelector('#seBg').oninput = (e) => {
            E.begin();
            st.p.background = e.target.value;
            E.requestRender();
        };
        panel.querySelector('#seBg').onchange = () => E.commit();
        panel.querySelector('#seBrand').onchange = (e) => {
            C.project.brandId = e.target.value ? Number(e.target.value) : null;
            const brand = C.brands.find((b) => Number(b.id) === C.project.brandId);
            if (brand && brand.themeId) E.change(() => (st.p.themeId = Number(brand.themeId)));
            E.markDirty();
        };
        renderLenBox();
    }

    function renderLenBox() {
        const box = document.getElementById('seLenBox');
        if (!box) return;
        const d = E.duration(), lim = E.maxSeconds();
        const pct = lim ? Math.min(100, d / lim * 100) : 0;
        box.innerHTML = '<div class="d-flex justify-content-between"><span>This edit: <b>' + Studio.time(d, true) + '</b></span>' + (lim ? '<span>Limit: <b>' + Studio.time(lim) + '</b></span>' : '') + '</div>'
            + (lim ? '<div class="se-meter mt-1"><i style="width:' + pct + '%" class="' + (d > lim ? 'over' : '') + '"></i></div>' : '')
            + (lim && d > lim ? '<button type="button" class="btn btn-sm btn-warning w-100 mt-2" id="seTrimBtn"><i class="bx bx-cut me-1"></i>Cut everything after ' + Studio.time(lim) + '</button>' : '');
        const b = document.getElementById('seTrimBtn');
        if (b) b.onclick = () => {
            E.trimTo(lim);
            renderLenBox();
        };
    }

    function applyPreset(key) {
        const p = C.presets[key];
        if (!p) return;
        C.project.presetKey = key;
        C.project.maxSeconds = p.maxSeconds;
        C.project.width = p.width;
        C.project.height = p.height;
        E.change(() => {
            st.p.width = p.width;
            st.p.height = p.height;
        });
        renderPresetChip();
        E.fitStage();
        showTab('project');
        Studio.toast('info', p.label + ': ' + p.width + '×' + p.height + ', up to ' + Studio.time(p.maxSeconds) + '. Texts and overlays keep their places.');
    }

    // ------------------------------------------------------------------
    // Inspector
    // ------------------------------------------------------------------

    const SPEEDS = [0.25, 0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4];

    function get(obj, path) {
        return path.split('.').reduce((o, k) => (o === undefined || o === null ? undefined : o[k]), obj);
    }
    function set(obj, path, value) {
        const keys = path.split('.');
        let o = obj;
        for (let i = 0; i < keys.length - 1; i++) {
            if (typeof o[keys[i]] !== 'object' || o[keys[i]] === null) o[keys[i]] = {};
            o = o[keys[i]];
        }
        o[keys[keys.length - 1]] = value;
    }

    function slider(label, path, min, max, step, def, fmt) {
        return '<div class="se-field"><label>' + label + '<output data-out="' + path + '"></output></label>'
            + '<input type="range" data-k="' + path + '" data-def="' + def + '" min="' + min + '" max="' + max + '" step="' + step + '"' + (fmt ? ' data-fmt="' + fmt + '"' : '') + '></div>';
    }
    function number(label, path, min, max, step) {
        return '<div class="se-field se-num"><label>' + label + '</label><input type="number" class="form-control form-control-sm" data-k="' + path + '" data-num="1" min="' + min + '" max="' + max + '" step="' + step + '"></div>';
    }
    function select(label, path, options, def) {
        return '<div class="se-field"><label>' + label + '</label><select class="form-select form-select-sm" data-k="' + path + '" data-def="' + esc(def === undefined ? '' : def) + '">'
            + Object.entries(options).map(([k, v]) => '<option value="' + esc(k) + '">' + esc(v) + '</option>').join('') + '</select></div>';
    }
    function toggle(label, path) {
        return '<label class="se-check"><input type="checkbox" data-k="' + path + '" data-bool="1"> ' + label + '</label>';
    }
    function section(title, body, open) {
        return '<details class="se-sec"' + (open === false ? '' : ' open') + '><summary>' + title + '</summary><div class="se-sec-b">' + body + '</div></details>';
    }

    function fmtValue(input, v) {
        const f = input.getAttribute('data-fmt');
        if (f === 'pct') return Math.round(v * 100) + '%';
        if (f === 's') return Number(v).toFixed(2) + ' s';
        if (f === 'deg') return Math.round(v) + '°';
        if (f === 'x') return Number(v).toFixed(2) + '×';
        return String(Math.round(v * 100) / 100);
    }

    E.focusText = function () {
        const t = document.querySelector('#seInspector [data-k="text.body"]');
        if (t) {
            t.focus();
            t.select();
        }
    };

    E.renderInspector = function (soft) {
        const box = document.getElementById('seInspector');
        if (!box) return;
        const found = E.selected();
        if (soft && found) {
            fillInspector(box, found.item);
            return;
        }
        if (!found) {
            const d = E.duration();
            box.innerHTML = '<div class="se-ins-head"><i class="bx bx-slider"></i><b>Properties</b></div>'
                + '<div class="se-empty small"><i class="bx bx-pointer"></i>Select a clip, a text or a sound to change it.</div>'
                + '<div class="se-facts"><div><span>Size</span><b>' + st.p.width + '×' + st.p.height + '</b></div><div><span>Length</span><b>' + Studio.time(d, true) + '</b></div><div><span>Frame rate</span><b>' + st.p.fps + ' fps</b></div></div>'
                + '<div class="se-tips"><b>Tips</b><ul><li>Cut a clip with <kbd>S</kbd> at the playhead, then delete the part you do not want.</li><li>Drag clips on the main track to put them in another order.</li><li>Trivia pops in with its effect: pick it under <i>Effects</i>.</li><li>Drag on the picture to move a text; drag a corner to resize it.</li></ul></div>';
            return;
        }
        const { item, track } = found;
        const isMain = track.type === 'main';
        const isAudio = item.type === 'audio' || item.type === 'sfx';
        const isMedia = item.type === 'video' || item.type === 'audio';
        const visual = R.isVisual(item);
        const m = item.mediaId ? E.media.get(Number(item.mediaId)) : null;
        const title = item.type === 'text' ? (R.VARIANTS[(item.text || {}).variant] || 'Text') : item.type === 'sfx' ? 'Sound effect' : (m ? m.name : 'Clip');
        const icon = { video: 'bx-video', image: 'bx-image', text: 'bx-text', audio: 'bx-music', sfx: 'bx-bell' }[item.type];
        let html = '<div class="se-ins-head"><i class="bx ' + icon + '"></i><b title="' + esc(title) + '">' + esc(title) + '</b>'
            + '<button type="button" class="se-icon" data-act="dup" title="Duplicate"><i class="bx bx-duplicate"></i></button>'
            + '<button type="button" class="se-icon danger" data-act="del" title="Delete"><i class="bx bx-trash"></i></button></div>';

        if (item.type === 'text') {
            const themes = {};
            C.themes.forEach((t) => (themes[t.id] = t.name));
            const variant = (item.text || {}).variant;
            html += section('Text',
                select('Style', 'text.variant', R.VARIANTS)
                + select('Theme', 'text.themeId', themes)
                + (variant === 'title' || variant === 'trivia' || variant === 'lower' ? '<div class="se-field"><label>' + (variant === 'lower' ? 'Name' : 'Label') + '</label><input class="form-control form-control-sm" data-k="text.label" maxlength="60"></div>' : '')
                + '<div class="se-field"><label>' + (variant === 'lower' ? 'Title / role' : 'Text') + ' <small>(*word* = highlight)</small></label><textarea class="form-control form-control-sm" rows="4" data-k="text.body" maxlength="600"></textarea></div>'
                + (variant === 'trivia' ? '<div class="se-field"><label>Answer <small>(pops in later)</small></label><input class="form-control form-control-sm" data-k="text.answer" maxlength="200"></div>' + slider('Show the answer after', 'text.revealAt', 0, Math.max(1, R.len(item)), 0.1, 2.5, 's') : '')
                + slider('Size', 'text.size', 0.4, 3, 0.05, 1, 'x')
                + '<div class="se-field"><label>Align</label><div class="se-seg" data-seg="text.align"><button type="button" data-v="left"><i class="bx bx-align-left"></i></button><button type="button" data-v="center"><i class="bx bx-align-middle"></i></button><button type="button" data-v="right"><i class="bx bx-align-right"></i></button></div></div>'
                + '<div class="se-field"><label>Text colour <button type="button" class="se-mini" data-clear="text.color">theme</button></label><input type="color" class="form-control form-control-color" data-k="text.color"></div>');
        }

        html += section('Timing',
            (isMain ? '' : number('Starts at (s)', 'start', 0, 43200, 0.05))
            + '<div class="se-field se-num"><label>Length (s)</label><input type="number" class="form-control form-control-sm" data-len="1" min="0.2" max="43200" step="0.05"></div>'
            + (isMedia ? number('From (s, in the file)', 'in', 0, 43200, 0.05) + number('To (s, in the file)', 'out', 0, 43200, 0.05) : '')
            + (isMedia ? select('Speed', 'speed', SPEEDS.reduce((o, s) => ((o[s] = s + '×'), o), {}), 1) : ''));

        if (visual && item.type !== 'text' && isMain) {
            html += section('Frame', '<div class="se-field"><label>Fit</label><div class="se-seg" data-seg="fit"><button type="button" data-v="cover">Fill</button><button type="button" data-v="contain">Whole</button><button type="button" data-v="blur">Blur bg</button></div></div>'
                + slider('Zoom', 'zoom', 1, 4, 0.01, 1, 'x') + slider('Left ↔ right', 'panX', 0, 1, 0.01, 0.5, 'pct') + slider('Up ↕ down', 'panY', 0, 1, 0.01, 0.5, 'pct'));
        }
        if (visual && !isMain) {
            html += section('Position', slider('Across', 'box.x', -0.2, 1.2, 0.005, 0.5, 'pct') + slider('Down', 'box.y', -0.2, 1.2, 0.005, 0.5, 'pct')
                + slider('Width', 'box.w', 0.05, 2, 0.005, 0.5, 'pct') + slider('Turn', 'box.rot', -180, 180, 1, 0, 'deg') + slider('Opacity', 'opacity', 0, 1, 0.01, 1, 'pct')
                + (item.type !== 'text' ? slider('Round corners', 'radius', 0, 1, 0.01, 0, 'pct') + toggle('Shadow', 'shadow') + slider('Border', 'border.w', 0, 30, 1, 0) + '<div class="se-field"><label>Border colour</label><input type="color" class="form-control form-control-color" data-k="border.color" data-def="#ffffff"></div>' : '')
                + '<div class="se-field"><div class="se-seg"><button type="button" data-place="tl">↖</button><button type="button" data-place="tc">↑</button><button type="button" data-place="c">●</button><button type="button" data-place="bc">↓</button><button type="button" data-place="br">↘</button></div></div>');
        }
        if (visual) {
            const sounds = { none: 'No sound' };
            Object.keys(Studio.SFX).forEach((k) => (sounds[k] = Studio.SFX[k].label));
            html += section('Effects',
                select('Comes in with', 'enter.type', R.ENTER, 'none') + slider('In over', 'enter.dur', 0.1, 3, 0.05, 0.5, 's')
                + select('Goes out with', 'exit.type', R.EXIT, 'none') + slider('Out over', 'exit.dur', 0.1, 3, 0.05, 0.4, 's')
                + (isMain ? '' : select('Sound when it appears', 'sound', sounds, 'none') + toggle('Play it again when it goes', 'soundOut') + slider('Sound volume', 'soundVolume', 0, 1.5, 0.05, 0.8, 'pct'))
                + '<button type="button" class="btn btn-sm btn-outline-light w-100" data-act="preview"><i class="bx bx-play-circle me-1"></i>Preview the effect</button>');
        }
        if (item.type === 'video' || item.type === 'image') {
            const looks = {};
            Object.keys(R.LOOKS).forEach((k) => (looks[k] = R.LOOKS[k].label));
            html += section('Look', select('Filter', 'look', looks, 'none') + slider('Brightness', 'filters.brightness', 0.3, 2, 0.01, 1, 'pct') + slider('Contrast', 'filters.contrast', 0.3, 2, 0.01, 1, 'pct')
                + slider('Colour', 'filters.saturate', 0, 3, 0.01, 1, 'pct') + slider('Blur', 'filters.blur', 0, 30, 0.5, 0), false);
        }
        if (isMedia || item.type === 'sfx') {
            html += section('Sound', slider('Volume', 'volume', 0, 2, 0.01, 1, 'pct') + toggle('Mute this clip', 'muted')
                + (item.type !== 'sfx' ? slider('Fade in', 'fadeIn', 0, 10, 0.1, 0, 's') + slider('Fade out', 'fadeOut', 0, 10, 0.1, 0, 's') : ''));
        }
        if (m && m.attribution) {
            html += '<div class="se-credit"><i class="bx bx-copyright"></i> ' + esc(m.attribution) + '</div>';
        }
        box.innerHTML = html;
        fillInspector(box, item);
        wireInspector(box, item, track);
        if (isAudio) { /* nothing visual to place */ }
    };

    function fillInspector(box, item) {
        box.querySelectorAll('[data-k]').forEach((input) => {
            if (document.activeElement === input && input.type !== 'range') return;
            const path = input.getAttribute('data-k');
            let v = get(item, path);
            if (v === undefined || v === null || v === '') v = input.getAttribute('data-def');
            if (input.getAttribute('data-bool')) {
                input.checked = !!v;
            } else if (input.type === 'color') {
                const theme = E.theme((item.text || {}).themeId);
                input.value = v || (path === 'text.color' ? (item.text && item.text.variant === 'trivia' ? theme.colors.cardText : theme.colors.text) : '#ffffff');
            } else {
                input.value = v === undefined || v === null ? '' : (input.type === 'number' ? Math.round(Number(v) * 1000) / 1000 : v);
            }
            const out = box.querySelector('[data-out="' + path + '"]');
            if (out) out.textContent = fmtValue(input, Number(input.value));
        });
        const len = box.querySelector('[data-len]');
        if (len && document.activeElement !== len) len.value = Math.round(R.len(item) * 1000) / 1000;
        box.querySelectorAll('[data-seg]').forEach((seg) => {
            const v = get(item, seg.getAttribute('data-seg')) || (seg.getAttribute('data-seg') === 'fit' ? 'cover' : (item.text && item.text.variant === 'lower' ? 'left' : 'center'));
            seg.querySelectorAll('button').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-v') === v));
        });
    }

    function wireInspector(box, item, track) {
        const live = () => {
            E.requestRender();
            if (track.type === 'main') E.packMain();
        };
        box.querySelectorAll('[data-k]').forEach((input) => {
            const path = input.getAttribute('data-k');
            const read = () => {
                if (input.getAttribute('data-bool')) return input.checked;
                if (input.type === 'range' || input.getAttribute('data-num')) return Number(input.value);
                if (path === 'text.themeId') return Number(input.value);
                if (path === 'speed') return Number(input.value);
                return input.value;
            };
            const apply = () => {
                E.begin();
                let v = read();
                if (path === 'in') v = clamp(v, 0, item.out - 0.2);
                if (path === 'out') v = Math.max(item.in + 0.2, E.mediaLen(item) ? Math.min(v, E.mediaLen(item)) : v);
                if (path === 'start') v = Math.max(0, v);
                set(item, path, v);
                if ((path === 'enter.type' || path === 'exit.type') && !get(item, path.split('.')[0] + '.dur')) set(item, path.split('.')[0] + '.dur', path === 'enter.type' ? 0.5 : 0.4);
                const out = box.querySelector('[data-out="' + path + '"]');
                if (out) out.textContent = fmtValue(input, Number(input.value));
                live();
            };
            input.addEventListener('input', apply);
            input.addEventListener('change', () => {
                apply();
                const rebuild = path === 'text.variant';
                E.commit({ inspector: rebuild, timeline: true });
                if (path === 'enter.type' || path === 'exit.type' || path === 'sound') previewEffect(item, path);
            });
        });
        const len = box.querySelector('[data-len]');
        if (len) len.addEventListener('change', () => {
            const want = Math.max(0.2, Number(len.value) || 0.2);
            E.change(() => {
                const speed = item.speed || 1;
                let out = item.in + want * speed;
                const ml = E.mediaLen(item);
                if ((item.type === 'video' || item.type === 'audio') && ml) out = Math.min(out, ml);
                item.out = out;
            }, { inspector: false });
            fillInspector(box, item);
        });
        box.querySelectorAll('[data-seg]').forEach((seg) => seg.querySelectorAll('button').forEach((b) => (b.onclick = () => {
            E.change(() => set(item, seg.getAttribute('data-seg'), b.getAttribute('data-v')), { inspector: false });
            fillInspector(box, item);
        })));
        box.querySelectorAll('[data-clear]').forEach((b) => (b.onclick = () => {
            E.change(() => set(item, b.getAttribute('data-clear'), null), { inspector: false });
            fillInspector(box, item);
        }));
        box.querySelectorAll('[data-place]').forEach((b) => (b.onclick = () => {
            const p = { tl: [0.28, 0.14], tc: [0.5, 0.14], c: [0.5, 0.5], bc: [0.5, 0.84], br: [0.72, 0.86] }[b.getAttribute('data-place')];
            E.change(() => {
                item.box.x = p[0];
                item.box.y = p[1];
            }, { inspector: false });
            fillInspector(box, item);
        }));
        box.querySelectorAll('[data-act]').forEach((b) => (b.onclick = () => {
            const act = b.getAttribute('data-act');
            if (act === 'del') E.remove(item.id);
            if (act === 'dup') E.duplicate();
            if (act === 'preview') previewEffect(item, 'enter.type');
        }));
    }

    /** Plays the selected item's entrance (or exit) once. */
    function previewEffect(item, path) {
        const exit = path === 'exit.type';
        const from = exit ? Math.max(item.start, R.end(item) - (item.exit.dur || 0.4) - 0.6) : item.start;
        E.setTime(from);
        E.play();
        setTimeout(() => {
            if (st.playing) E.pause();
        }, ((exit ? (item.exit.dur || 0.4) + 0.6 : (item.enter && item.enter.dur ? item.enter.dur : 0.5) + 1.2)) * 1000);
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    let exportAbort = null;

    function exportModal() {
        let m = document.getElementById('seExportModal');
        if (m) return m;
        document.body.insertAdjacentHTML('beforeend', '<div class="modal fade se-modal" id="seExportModal" tabindex="-1" data-bs-backdrop="static"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">'
            + '<div class="modal-header"><h5 class="modal-title"><i class="bx bx-export me-2"></i>Export</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>'
            + '<div class="modal-body" id="seExportBody"></div></div></div></div>');
        m = document.getElementById('seExportModal');
        m.addEventListener('hidden.bs.modal', () => {
            if (exportAbort) exportAbort.aborted = true;
        });
        return m;
    }

    function openExport() {
        E.pause();
        const d = E.duration();
        if (d <= 0.1) return Studio.toast('warning', 'Add a clip, a photo or a text first.');
        const lim = E.maxSeconds();
        const modal = exportModal();
        const body = modal.querySelector('#seExportBody');
        body.innerHTML = '<div class="se-exp-form">'
            + '<div class="row g-3"><div class="col-md-6"><div class="se-facts dark"><div><span>Size</span><b>' + st.p.width + '×' + st.p.height + '</b></div><div><span>Length</span><b>' + Studio.time(d, true) + '</b></div><div><span>Format</span><b>MP4 · H.264 · AAC</b></div></div></div>'
            + '<div class="col-md-6"><label class="form-label text-dark">Quality</label><select class="form-select" id="seExpQ"><option value="high" selected>High (recommended)</option><option value="very-high">Very high (bigger file)</option><option value="medium">Medium (smaller file)</option></select>'
            + (lim && d > lim ? '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="seExpCut" checked><label class="form-check-label text-dark" for="seExpCut">Stop at the ' + Studio.time(lim) + ' limit of ' + esc(E.preset() ? E.preset().label : 'this size') + '</label></div>' : '')
            + '</div></div>'
            + (Studio.canExport() ? '' : '<div class="alert alert-warning mt-3 mb-0">This browser cannot make videos. Open the Studio in Google Chrome or Microsoft Edge.</div>')
            + '<p class="text-secondary small mt-3 mb-0"><i class="bx bx-info-circle"></i> The video is made here on your computer (keep this tab open), then saved to your Studio library so you can schedule it.</p>'
            + '<div class="text-end mt-3"><button type="button" class="btn btn-primary" id="seExpGo"' + (Studio.canExport() ? '' : ' disabled') + '><i class="bx bx-movie-play me-1"></i>Make the video</button></div></div>';
        bootstrap.Modal.getOrCreateInstance(modal).show();
        body.querySelector('#seExpGo').onclick = () => runExport(body, {
            quality: body.querySelector('#seExpQ').value,
            until: body.querySelector('#seExpCut') && body.querySelector('#seExpCut').checked ? lim : null,
        });
    }

    async function runExport(body, opts) {
        await E.save({ force: true, thumb: true });
        exportAbort = { aborted: false };
        const signal = exportAbort;
        body.innerHTML = '<div class="se-exp-run"><div class="d-flex justify-content-between text-dark"><b id="seExpLabel">Starting…</b><span id="seExpPct">0%</span></div>'
            + '<div class="progress mt-2" style="height:10px"><div class="progress-bar progress-bar-striped progress-bar-animated" id="seExpBar" style="width:0%"></div></div>'
            + '<div class="text-end mt-3"><button type="button" class="btn btn-outline-secondary" id="seExpCancel">Cancel</button></div></div>';
        body.querySelector('#seExpCancel').onclick = () => (signal.aborted = true);
        const show = (f, label) => {
            const bar = document.getElementById('seExpBar');
            if (!bar) return;
            bar.style.width = Math.round(f * 100) + '%';
            document.getElementById('seExpPct').textContent = Math.round(f * 100) + '%';
            if (label) document.getElementById('seExpLabel').textContent = label;
        };
        try {
            const blob = await Studio.Export.video(st.p, {
                blob: E.blob, image: E.image, audioBuffer: E.audioBuffer, theme: E.theme, logo: E.logo, fontsReady: E.fontsReady, logosReady: E.logosReady,
            }, Object.assign({}, opts, { onProgress: show, signal }));
            await finishExport(body, blob, 'video', opts.until ? Math.min(E.duration(), opts.until) : E.duration());
        } catch (e) {
            if (e instanceof Studio.Export.AbortError || signal.aborted) {
                body.innerHTML = '<div class="text-center text-dark py-4"><i class="bx bx-x-circle fs-1 text-secondary"></i><p class="mb-0">Export canceled.</p></div>';
                return;
            }
            console.error(e);
            body.innerHTML = '<div class="alert alert-danger mb-0"><b>The video could not be made.</b><br>' + esc(e.message) + '</div>';
        } finally {
            exportAbort = null;
        }
    }

    async function exportFrame(kind) {
        E.pause();
        E.drawNow();
        const canvas = document.getElementById('seCanvas');
        const mime = kind === 'png' ? 'image/png' : 'image/jpeg';
        const blob = await new Promise((r) => canvas.toBlob(r, mime, 0.92));
        const modal = exportModal();
        bootstrap.Modal.getOrCreateInstance(modal).show();
        await finishExport(modal.querySelector('#seExportBody'), blob, kind, null);
    }

    async function finishExport(body, blob, kind, seconds) {
        const isVideo = kind === 'video';
        const ext = isVideo ? 'mp4' : kind;
        const fileName = (C.project.name || 'studio').replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '-') + (isVideo ? '' : '-frame') + '.' + ext;
        const url = URL.createObjectURL(blob);
        body.innerHTML = '<div class="row g-3"><div class="col-md-5"><div class="se-exp-prev">' + (isVideo ? '<video src="' + url + '" controls playsinline></video>' : '<img src="' + url + '" alt="">') + '</div></div>'
            + '<div class="col-md-7"><h5 class="text-dark mb-1"><i class="bx bx-check-circle text-success me-1"></i>' + (isVideo ? 'Your video is ready' : 'Your photo is ready') + '</h5>'
            + '<p class="text-secondary mb-3">' + esc(fileName) + ' · ' + Studio.bytes(blob.size) + (seconds ? ' · ' + Studio.time(seconds, true) : '') + '</p>'
            + '<div id="seExpSave" class="text-dark mb-3"><i class="bx bx-loader-alt bx-spin"></i> Saving to your library… <span>0%</span></div>'
            + '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-primary" id="seExpDl"><i class="bx bx-download me-1"></i>Download</button>'
            + '<a class="btn btn-success disabled" id="seExpSched" href="#"><i class="bx bx-calendar-plus me-1"></i>Schedule this post</a></div></div></div>';
        body.querySelector('#seExpDl').onclick = () => Studio.download(blob, fileName);
        const saveRow = body.querySelector('#seExpSave');
        try {
            const m = await Studio.upload(blob, {
                kind: isVideo ? 'video' : 'image', name: fileName, source: 'export', projectId: C.project.id,
                width: st.p.width, height: st.p.height, duration: seconds, thumb: E.thumbnail(),
                meta: { presetKey: C.project.presetKey, attributions: credits() },
            }, (f) => (saveRow.querySelector('span').textContent = Math.round(f * 100) + '%'));
            E.media.set(Number(m.id), m);
            saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library.';
            const sched = body.querySelector('#seExpSched');
            sched.classList.remove('disabled');
            sched.href = C.routes.scheduler + '?media=' + m.id + (C.project.brandId ? '&brand=' + C.project.brandId : '');
        } catch (e) {
            saveRow.innerHTML = '<span class="text-danger"><i class="bx bx-error-circle"></i> Not saved to the library: ' + esc(e.message) + ' (Download still works.)</span>';
        }
    }

    /** The credit lines of the music used (CC BY asks for one). */
    function credits() {
        const out = [];
        for (const t of st.p.tracks) {
            for (const it of t.items) {
                const m = it.mediaId ? E.media.get(Number(it.mediaId)) : null;
                if (m && m.attribution && out.indexOf(m.attribution) === -1) out.push(m.attribution);
            }
        }
        return out;
    }

    // ------------------------------------------------------------------
    // Boot
    // ------------------------------------------------------------------

    function boot() {
        E.loadProject();
        buildLayout();
        wireTop();
        document.querySelectorAll('.se-tabs button').forEach((b) => (b.onclick = () => showTab(b.getAttribute('data-tab'))));
        E.start();
        showTab(C.startTab || (E.duration() > 0 ? 'text' : 'media'));
        E.renderInspector();
        if (!Studio.canExport()) {
            Studio.toast('warning', 'Exporting needs Google Chrome or Microsoft Edge. Editing works here, exporting will not.');
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
