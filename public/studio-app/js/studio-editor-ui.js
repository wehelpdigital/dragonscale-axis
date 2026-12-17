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
        ['media', 'bx-images', 'Media'], ['text', 'bx-text', 'Text'], ['trivia', 'bx-bulb', 'Trivia'], ['stickers', 'bx-sticker', 'Stickers'], ['effects', 'bx-meteor', 'Effects'],
        ['occasions', 'bx-party', 'Occasions'], ['audio', 'bx-music', 'Audio'], ['ai', 'bx-bot', 'AI'], ['voice', 'bx-microphone', 'Voice'], ['project', 'bx-slider-alt', 'Size'],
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
            // 2026-12-10: every file exported before, to download or schedule (Studio > Exports)
            + (C.routes.exports ? '<li><hr class="dropdown-divider"></li><li><a class="dropdown-item" href="' + esc(C.routes.exports + '?project=' + C.project.id) + '"><i class="bx bx-folder-open me-2"></i>Exports of this project</a></li>' : '')
            + '</ul></div>'
            + '</div>'
            + '<div class="se-body">'
            + '<aside class="se-left"><nav class="se-tabs">'
            + TABS.map(([k, icon, label]) => '<button type="button" data-tab="' + k + '"><i class="bx ' + icon + '"></i><span>' + label + '</span></button>').join('')
            + '</nav><div class="se-panel" id="sePanel"></div></aside>'
            + '<section class="se-center">'
            // rulers, grid and guide lines are screen-only layers over the canvas (never in an export)
            + '<div class="se-stage" id="seStage"><canvas class="sv-rul sv-rul-x" id="seRulX" aria-hidden="true"></canvas><canvas class="sv-rul sv-rul-y" id="seRulY" aria-hidden="true"></canvas><div class="sv-rul sv-rul-corner" title="Rulers in the video\'s own pixels">px</div>'
            + '<div class="se-canvas-box" id="seCanvasBox"><canvas id="seCanvas"></canvas><canvas class="sv-guides" id="seGuides" aria-hidden="true"></canvas><div class="se-handles" id="seHandles"></div><div class="sv-readout" id="seReadout" hidden></div></div></div>'
            + '<div class="se-transport">'
            + '<button type="button" class="se-icon" id="seStart" title="To the start (Home)"><i class="bx bx-skip-previous"></i></button>'
            + '<button type="button" class="se-icon" id="seBack" title="Back a frame (←)"><i class="bx bx-chevron-left"></i></button>'
            + '<button type="button" class="se-play" id="sePlay" title="Play / pause (Space)"><i class="bx bx-play"></i></button>'
            + '<button type="button" class="se-icon" id="seFwd" title="Forward a frame (→)"><i class="bx bx-chevron-right"></i></button>'
            + '<span id="seTimecode" class="se-timecode"></span>'
            + '<div class="se-grow"></div>'
            + '<button type="button" class="se-icon sv-tog" id="seRulerBtn" title="Rulers, in the video\'s pixels (Shift+R)"><i class="bx bx-ruler"></i></button>'
            + '<div class="dropup"><button type="button" class="se-icon sv-tog" id="seGridBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Grid, guides and snapping (Shift+G: grid size)"><i class="bx bx-grid-alt"></i></button>'
            + '<div class="dropdown-menu dropdown-menu-dark dropdown-menu-end sv-gmenu" id="seGridMenu"></div></div>'
            + '<span class="sep"></span>'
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
        wireGuides();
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

    /**
     * Rulers, grid, centre lines, thirds and snapping (E.guides, kept in this
     * browser): the ruler button, and the grid button's menu.
     */
    function wireGuides() {
        const G = E.guides;
        document.getElementById('seRulerBtn').onclick = () => E.setGuide('rulers', !G.rulers);
        const menu = document.getElementById('seGridMenu');
        menu.addEventListener('click', (e) => {
            const grid = e.target.closest('[data-grid]');
            const tog = e.target.closest('[data-guide]');
            if (grid) E.setGuide('grid', Number(grid.getAttribute('data-grid')));
            else if (tog) E.setGuide(tog.getAttribute('data-guide'), !G[tog.getAttribute('data-guide')]);
        });
        E.renderGuideMenu();
    }

    E.renderGuideMenu = function () {
        const G = E.guides;
        const menu = document.getElementById('seGridMenu');
        if (!menu) return;
        const check = (on) => '<i class="bx ' + (on ? 'bx-checkbox-checked' : 'bx-checkbox') + '"></i>';
        menu.innerHTML = '<h6 class="dropdown-header">Grid</h6><div class="sv-gsizes">'
            + E.GRID_SIZES.map((n) => '<button type="button" class="' + (Number(G.grid) === n ? 'is-on' : '') + '" data-grid="' + n + '">' + (n ? n + ' across' : 'Off') + '</button>').join('') + '</div>'
            + '<div class="dropdown-divider"></div>'
            + '<button type="button" class="dropdown-item" data-guide="centre">' + check(G.centre) + ' Centre lines</button>'
            + '<button type="button" class="dropdown-item" data-guide="thirds">' + check(G.thirds) + ' Rule of thirds</button>'
            + '<button type="button" class="dropdown-item" data-guide="rulers">' + check(G.rulers) + ' Rulers</button>'
            + '<div class="dropdown-divider"></div>'
            + '<button type="button" class="dropdown-item" data-guide="snap">' + check(G.snap) + ' Snap while moving</button>'
            + '<p class="sv-ghint">Things snap to the middle, the edges, the grid and each other. Hold <kbd>Alt</kbd> to place freely. Guides never show in the video.</p>';
        const rb = document.getElementById('seRulerBtn'), gb = document.getElementById('seGridBtn');
        if (rb) rb.classList.toggle('is-on', !!G.rulers);
        if (gb) gb.classList.toggle('is-on', !!(G.grid || G.centre || G.thirds));
    };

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
        stopHover();
        if (musicPicker && tab !== 'audio') {
            musicPicker.destroy(); // its preview stops with it
            musicPicker = null;
        }
        ({ media: panelMedia, text: panelText, trivia: panelTrivia, stickers: panelStickers, effects: panelEffects, occasions: panelOccasions, audio: panelAudio, ai: panelAi, voice: panelVoice, project: panelProject })[tab](panel);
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
            + '<p class="se-hint mt-2"><i class="bx bx-info-circle"></i> <b>Add</b> puts it at the end of the video. <b>On top</b> puts it over the video as a layer, at the playhead, to move and resize on the picture. You can also drag a file onto the picture or onto a track.</p>'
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
        // 2026-12-18: both ways in are always shown, in words (the hover-only icons were missed)
        return '<div class="se-card" draggable="true" data-media="' + m.id + '" title="' + esc(m.name) + (m.attribution ? '\n' + esc(m.attribution) : '') + '">'
            + '<div class="pic">' + pic + dur + '<span class="src">' + esc(m.sourceLabel || '') + '</span></div>'
            + '<div class="nm">' + esc(m.name) + '</div>'
            + '<div class="acts"><button type="button" class="is-add" data-add="' + m.id + '" title="' + (m.kind === 'audio' ? 'Add it under the video' : 'Add it at the end of the video: it plays after the last clip and fills the frame') + '"><i class="bx bx-plus"></i>Add</button>'
            + (canOverlay ? '<button type="button" class="is-ov" data-ov="' + m.id + '" title="Put it on top of the video as a layer, at the playhead: move and resize it on the picture"><i class="bx bx-layer"></i>On top</button>' : '')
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
            + '<button type="button" class="sv-trivia-link" id="seToTrivia"><i class="bx bx-bulb"></i><span><b>Ready-made trivia</b><small>True facts for each company, one click to add</small></span><i class="bx bx-chevron-right"></i></button>'
            + '<div class="se-box"><label class="se-lab">Quick trivia</label>'
            + '<textarea class="form-control form-control-sm" id="seQuickTrivia" rows="3" placeholder="Did you know rice is a grass? Put *stars* around words to highlight them."></textarea>'
            + '<input class="form-control form-control-sm mt-2" id="seQuickAnswer" placeholder="Answer, shown a moment later (optional)">'
            + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="seQuickAdd"><i class="bx bx-plus me-1"></i>Add trivia at the playhead</button></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-bot"></i> Trivia ideas from AI</label>'
            + '<div class="d-flex gap-2"><input class="form-control form-control-sm" id="seIdeaTopic" placeholder="Topic, e.g. rice farming"><button type="button" class="btn btn-sm btn-outline-light" id="seIdeaGo">Ideas</button></div>'
            + '<div id="seIdeas" class="se-ideas"></div></div>'
            + '<label class="se-lab">Emoji <small>(more in the Stickers tab)</small></label><div class="se-emojis">' + EMOJIS.map((e) => '<button type="button" data-emoji="' + e + '">' + e + '</button>').join('') + '</div>';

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
        panel.querySelectorAll('[data-emoji]').forEach((b) => (b.onclick = () => E.addSticker({ key: 'emoji', text: b.getAttribute('data-emoji') }, { box: { w: 0.22 } })));
        panel.querySelector('#seIdeaGo').onclick = suggestTrivia;
        panel.querySelector('#seToTrivia').onclick = () => showTab('trivia');
        E.fontsReady().then(drawVariantPreviews);
        drawVariantPreviews();
    }

    // ---- Ready-made trivia (2026-12-14) -------------------------------
    // C.trivia: per company { key, name, themeKey, topics: [{key, label, themeKey?}],
    // items: [{key, topic, body, answer?, source}] } (database/data/studio-trivia).
    // A click adds the card at the playhead in that company's look.

    let triviaBrand = null, triviaTopic = '', triviaFind = '';

    function triviaSets() {
        return Array.isArray(C.trivia) ? C.trivia : [];
    }

    /** The project's own company first. */
    function triviaDefaultBrand() {
        const sets = triviaSets();
        const own = (C.brands || []).find((b) => Number(b.id) === Number(C.project.brandId));
        const mine = own && sets.find((s) => s.key === own.key);
        return (mine || sets[0] || {}).key || null;
    }

    /** The theme a card of this set and topic takes: the topic's, else the company's, else the project's. */
    function triviaTheme(set, topicKey) {
        const topic = (set.topics || []).find((t) => t.key === topicKey) || {};
        const want = topic.themeKey || set.themeKey;
        const byKey = C.themes.find((t) => t.key === want);
        if (byKey) return byKey;
        const brand = (C.brands || []).find((b) => b.key === set.key);
        return E.theme(brand && brand.themeId ? brand.themeId : st.p.themeId);
    }

    /** Text with *highlights* as safe HTML. */
    function hlHtml(text) {
        return esc(text).replace(/\*([^*]+)\*/g, '<mark>$1</mark>');
    }

    /** Is this card already in the video? */
    function triviaUsed(item) {
        for (const t of st.p.tracks) for (const it of t.items) if (it.type === 'text' && it.text && it.text.body === item.body) return true;
        return false;
    }

    function panelTrivia(panel) {
        const sets = triviaSets();
        if (!triviaBrand || !sets.some((s) => s.key === triviaBrand)) triviaBrand = triviaDefaultBrand();
        const set = sets.find((s) => s.key === triviaBrand);
        panel.innerHTML = '<div class="se-ph"><h6>Ready-made trivia</h6></div>'
            + (sets.length ? '' : '<div class="se-empty"><i class="bx bx-bulb"></i>No ready-made trivia yet.</div>');
        if (!set) return;
        if (triviaTopic && !(set.topics || []).some((t) => t.key === triviaTopic)) triviaTopic = '';
        const count = (k) => set.items.filter((i) => !k || i.topic === k).length;
        panel.innerHTML += '<div class="se-chips sv-tbrands">' + sets.map((s) => '<button type="button" class="' + (s.key === triviaBrand ? 'is-on' : '') + '" data-tb="' + esc(s.key) + '">' + esc(s.name) + '</button>').join('') + '</div>'
            + '<div class="se-chips sv-ttopics">' + [{ key: '', label: 'All' }].concat(set.topics || []).map((t) => '<button type="button" class="' + (t.key === triviaTopic ? 'is-on' : '') + '" data-tt="' + esc(t.key) + '">' + esc(t.label) + ' <small>' + count(t.key) + '</small></button>').join('') + '</div>'
            + '<input type="search" class="form-control form-control-sm mb-2" id="seTFind" placeholder="Find a word…" value="' + esc(triviaFind) + '">'
            + '<div class="sv-tprev"><canvas id="seTPrev" width="480" height="300"></canvas><small id="seTPrevNote">Point at a card to see it here.</small></div>'
            + '<div class="sv-tlist" id="seTList"></div>'
            + '<p class="se-hint"><i class="bx bx-info-circle"></i> A click puts the card at the playhead in the company\'s look; the answer pops in a moment later. Change the words or the look on the right.</p>';
        panel.querySelectorAll('[data-tb]').forEach((b) => (b.onclick = () => {
            triviaBrand = b.getAttribute('data-tb');
            triviaTopic = '';
            panelTrivia(panel);
        }));
        panel.querySelectorAll('[data-tt]').forEach((b) => (b.onclick = () => {
            triviaTopic = b.getAttribute('data-tt');
            panelTrivia(panel);
        }));
        const find = panel.querySelector('#seTFind');
        find.oninput = () => {
            triviaFind = find.value;
            renderTriviaList(set);
        };
        renderTriviaList(set);
        E.fontsReady().then(() => {
            const first = document.querySelector('#seTList [data-ti]');
            if (first) previewTrivia(set, set.items[Number(first.getAttribute('data-ti'))]);
        });
    }

    function renderTriviaList(set) {
        const list = document.getElementById('seTList');
        if (!list) return;
        const q = triviaFind.trim().toLowerCase();
        const topicLabel = {};
        (set.topics || []).forEach((t) => (topicLabel[t.key] = t.label));
        const rows = [];
        set.items.forEach((it, i) => {
            if (triviaTopic && it.topic !== triviaTopic) return;
            if (q && (it.body + ' ' + (it.answer || '')).toLowerCase().indexOf(q) === -1) return;
            const used = triviaUsed(it);
            rows.push('<button type="button" class="sv-tcard' + (used ? ' is-used' : '') + '" data-ti="' + i + '" title="Add at the playhead' + (it.source ? '\nSource: ' + esc(it.source) : '') + '">'
                + '<span class="q">' + hlHtml(it.body) + '</span>'
                + (it.answer ? '<span class="a"><i class="bx bx-check-circle"></i> ' + hlHtml(it.answer) + '</span>' : '')
                + '<span class="m"><span class="tp">' + esc(topicLabel[it.topic] || it.topic) + '</span>' + (used ? '<span class="ok"><i class="bx bx-check"></i> In the video</span>' : '<span class="add"><i class="bx bx-plus"></i> Add</span>') + '</span></button>');
        });
        list.innerHTML = rows.length ? rows.join('') : '<div class="se-empty small"><i class="bx bx-search"></i>No card has those words.</div>';
        list.querySelectorAll('[data-ti]').forEach((b) => {
            const it = set.items[Number(b.getAttribute('data-ti'))];
            b.onmouseenter = () => previewTrivia(set, it);
            b.onfocus = () => previewTrivia(set, it);
            b.onclick = () => addTrivia(set, it);
        });
    }

    /** The card as it will look in this project (its company's theme, answer showing), cut out and blown up to fit. */
    let triviaOff = null;
    function previewTrivia(set, it) {
        const c = document.getElementById('seTPrev');
        if (!c || !it) return;
        const theme = triviaTheme(set, it.topic);
        const g = c.getContext('2d');
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.fillStyle = '#2b3040';
        g.fillRect(0, 0, c.width, c.height);
        const W = st.p.width, H = st.p.height;
        const proj = { width: W, height: H, themeId: theme.id };
        const off = triviaOff || (triviaOff = document.createElement('canvas'));
        off.width = W;
        off.height = H;
        const og = off.getContext('2d');
        const item = {
            id: 'tpv', type: 'text', start: 0, in: 0, out: 9, speed: 1, box: { x: 0.5, y: 0.5, w: H > W ? 0.86 : 0.6, rot: 0 },
            text: { variant: 'trivia', themeId: theme.id, size: 1, label: it.label || theme.triviaLabel, body: it.body, answer: it.answer || '', revealAt: 0 },
        };
        const bounds = new Map();
        try {
            R.drawText(og, item, 8, proj, { theme: (id) => E.theme(id), logo: (t) => E.logo(t), bounds });
        } catch (e) { /* preview only */ }
        const b = bounds.get('tpv');
        if (b && b.w > 0 && b.h > 0) {
            const pad = Math.max(24, b.w * 0.05);
            const sx = Math.max(0, b.cx - b.w / 2 - pad), sy = Math.max(0, b.cy - b.h / 2 - pad);
            const sw = Math.min(W - sx, b.w + pad * 2), sh = Math.min(H - sy, b.h + pad * 2);
            const k = Math.min(c.width / sw, c.height / sh);
            g.drawImage(off, sx, sy, sw, sh, (c.width - sw * k) / 2, (c.height - sh * k) / 2, sw * k, sh * k);
        }
        const note = document.getElementById('seTPrevNote');
        if (note) note.textContent = theme.name + (it.source ? ' · Source: ' + it.source : '');
    }

    /** One click: the card at the playhead, long enough to read, the answer a moment later. */
    function addTrivia(set, it) {
        const theme = triviaTheme(set, it.topic);
        const words = String(it.body).split(/\s+/).length;
        const reveal = Math.round(Math.min(5, Math.max(2.5, 1.2 + words * 0.24)) * 10) / 10;
        const len = Math.round(Math.min(10, Math.max(5, it.answer ? reveal + 2.5 + String(it.answer).split(/\s+/).length * 0.15 : 2 + words * 0.32)) * 10) / 10;
        E.addText('trivia', it.body, { themeId: theme.id, answer: it.answer || '', revealAt: reveal, len, label: it.label || '' });
        Studio.toast('success', 'Added at ' + Studio.time(st.time, true) + '.');
        renderTriviaList(set);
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

    // ---- Effects -----------------------------------------------------
    // Filters, effects, animations and transitions as pictures to click.

    let fxTab = 'filters';
    let fxPanelKey = '';
    let hoverAnim = null;

    const isPic = (item) => item && (item.type === 'video' || item.type === 'image');

    /** What a filter (forFilter) or an effect goes on: the clip, photo or effect layer selected; for a filter else the main clip under the playhead. */
    function fxTarget(forFilter) {
        const found = E.selected();
        if (found) return isPic(found.item) || found.item.type === 'fx' ? found : null;
        if (!forFilter) return null;
        const main = E.mainTrack();
        const item = main && main.items.find((i) => R.isActive(i, st.time));
        return item ? { item, track: main } : null;
    }
    function animTarget() {
        const found = E.selected();
        return found && R.isVisual(found.item) ? found : null;
    }
    /** The cut a transition goes on: before the selected main clip, else the cut nearest the playhead. */
    function cutTarget() {
        const main = E.mainTrack();
        if (!main || main.items.length < 2) return null;
        const found = E.selected();
        if (found && found.track === main && main.items.indexOf(found.item) > 0) return { item: found.item, index: main.items.indexOf(found.item) };
        let best = 1, gap = Infinity;
        for (let i = 1; i < main.items.length; i++) {
            const g = Math.abs(main.items[i].start - st.time);
            if (g < gap) {
                gap = g;
                best = i;
            }
        }
        return { item: main.items[best], index: best };
    }
    function itemName(item) {
        if (item.type === 'fx') return E.fxName(item);
        if (item.type === 'text') return (R.VARIANTS[(item.text || {}).variant] || 'Text') + ': ' + String((item.text || {}).body || '').replace(/\*/g, '').slice(0, 32);
        const m = item.mediaId ? E.media.get(Number(item.mediaId)) : null;
        return m ? m.name : (item.type === 'image' ? 'Photo' : 'Clip');
    }

    /** A small copy of a picture, for the filter previews. */
    function snap(el, w, h) {
        const c = document.createElement('canvas');
        const s = Math.min(1, 360 / Math.max(w, h, 1));
        c.width = Math.max(1, Math.round(w * s));
        c.height = Math.max(1, Math.round(h * s));
        c.getContext('2d').drawImage(el, 0, 0, c.width, c.height);
        return { el: c, w: c.width, h: c.height };
    }
    /** The picture the filter previews show: the clip's frame, else the frame on screen, else a made-up one. */
    function previewSource(item) {
        try {
            if (item && item.type === 'video') {
                const p = E.players.get(item.id);
                if (p && p.el.readyState >= 2 && p.el.videoWidth) return snap(p.el, p.el.videoWidth, p.el.videoHeight);
            }
            if (item && item.type === 'image') {
                const pr = E.MC.images.get(Number(item.mediaId));
                const img = pr && pr.done;
                if (img && img.naturalWidth) return snap(img, img.naturalWidth, img.naturalHeight);
            }
            const cv = document.getElementById('seCanvas');
            if (cv && cv.width && E.duration() > 0 && E.mainTrack().items.some((i) => R.isActive(i, st.time))) return snap(cv, cv.width, cv.height);
        } catch (e) { /* a made-up picture then */ }
        return R.fx.sample('a', 240, 168);
    }

    /** The video's own picture at the playhead (its first clip else), without texts or frames on it: under frame and occasion previews. */
    function clipPicture() {
        const main = E.mainTrack();
        const it = main && (main.items.find((i) => R.isActive(i, st.time)) || main.items[0]);
        try {
            if (it && it.type === 'video') {
                const p = E.players.get(it.id);
                if (p && p.el.readyState >= 2 && p.el.videoWidth) return snap(p.el, p.el.videoWidth, p.el.videoHeight);
            }
            if (it && it.type === 'image') {
                const pr = E.MC.images.get(Number(it.mediaId));
                const img = pr && pr.done;
                if (img && img.naturalWidth) return snap(img, img.naturalWidth, img.naturalHeight);
            }
        } catch (e) { /* the made-up picture then */ }
        return R.fx.sample('a', 240, 168);
    }

    function stopHover() {
        if (hoverAnim) cancelAnimationFrame(hoverAnim.raf);
        hoverAnim = null;
    }
    /** Plays a tile's preview while the pointer is over it (draw(seconds)); rest is the still frame. */
    function hoverable(el, draw, rest) {
        el.addEventListener('mouseenter', () => {
            stopHover();
            const t0 = performance.now();
            const run = { raf: 0 };
            const tick = (now) => {
                draw((now - t0) / 1000);
                run.raf = requestAnimationFrame(tick);
            };
            run.raf = requestAnimationFrame(tick);
            hoverAnim = run;
        });
        el.addEventListener('mouseleave', () => {
            stopHover();
            draw(rest);
        });
    }
    /** Plays the timeline from `from` for `secs`, then stops. */
    function playFor(from, secs) {
        E.setTime(Math.max(0, from));
        E.play();
        setTimeout(() => {
            if (st.playing) E.pause();
        }, secs * 1000);
    }

    function panelEffects(panel) {
        stopHover();
        panel.innerHTML = '<div class="se-ph"><h6>Effects</h6></div>'
            + '<div class="se-chips">' + [['filters', 'Filters'], ['effects', 'Effects'], ['falling', 'Falling'], ['anim', 'Animation'], ['text', 'Letters'], ['trans', 'Transitions']]
                .map(([k, l]) => '<button type="button" class="' + (fxTab === k ? 'is-on' : '') + '" data-fxtab="' + k + '">' + l + '</button>').join('') + '</div>'
            + '<div class="se-fx-target" id="seFxTarget"></div><div id="seFxBody"></div>';
        panel.querySelectorAll('[data-fxtab]').forEach((b) => (b.onclick = () => {
            fxTab = b.getAttribute('data-fxtab');
            panelEffects(panel);
        }));
        ({ filters: fxFilters, effects: fxEffects, falling: fxFalling, anim: fxAnims, text: fxText, trans: fxTrans })[fxTab](panel.querySelector('#seFxBody'), panel.querySelector('#seFxTarget'));
        fxPanelKey = effectsKey();
        markEffects();
    }
    function effectsKey() {
        const s = E.selected();
        return fxTab + '|' + (s ? s.item.id : '');
    }
    /** After any change: the panel is drawn again when what it works on changed, else only its highlights move. */
    let stFramesKey = '';
    function syncEffects() {
        if (currentTab === 'stickers' && stTab === 'frames') {
            const f = E.selected();
            const key = f && f.item.type === 'frame' ? f.item.id + f.item.frame.key : '';
            const body = document.getElementById('seStBody');
            if (body && key !== stFramesKey) stFrames(body);
            stFramesKey = key;
        }
        if (currentTab !== 'effects') return;
        const panel = document.getElementById('sePanel');
        if (!panel) return;
        if (effectsKey() !== fxPanelKey) panelEffects(panel);
        else markEffects();
    }

    function markEffects() {
        const panel = document.getElementById('sePanel');
        if (!panel || currentTab !== 'effects') return;
        const on = (sel, fn) => panel.querySelectorAll(sel).forEach((b) => b.classList.toggle('is-on', !!fn(b)));
        const range = (id, v, txt) => {
            const r = panel.querySelector('#' + id);
            if (r && document.activeElement !== r) r.value = v;
            const o = panel.querySelector('#' + id + 'Out');
            if (o) o.textContent = txt;
        };
        if (fxTab === 'filters') {
            const t = fxTarget(true);
            on('[data-look]', (b) => t && (t.item.look || 'none') === b.getAttribute('data-look'));
            if (t) {
                const a = t.item.lookAmount === undefined ? 1 : Number(t.item.lookAmount);
                range('seLookAmount', a, Math.round(a * 100) + '%');
            }
        } else if (fxTab === 'effects' || fxTab === 'falling') {
            const t = fxTarget(false);
            on('[data-fx]', (b) => t && t.item.fx && Number(t.item.fx[b.getAttribute('data-fx')]) > 0);
        } else if (fxTab === 'text') {
            const ta = ((textTarget() || {}).item || {}).tanim || {};
            on('[data-tin]', (b) => ta.in === b.getAttribute('data-tin'));
            on('[data-tloop]', (b) => ta.loop === b.getAttribute('data-tloop'));
            on('[data-tout]', (b) => ta.out === b.getAttribute('data-tout'));
        } else if (fxTab === 'anim') {
            const it = (animTarget() || {}).item;
            const cur = (o) => (o && o.type) || 'none';
            on('[data-enter]', (b) => it && cur(it.enter) === b.getAttribute('data-enter'));
            on('[data-exit]', (b) => it && cur(it.exit) === b.getAttribute('data-exit'));
            on('[data-loop]', (b) => it && cur(it.loop) === b.getAttribute('data-loop'));
            on('[data-motion]', (b) => it && cur(it.motion) === b.getAttribute('data-motion'));
        } else if (fxTab === 'trans') {
            const c = cutTarget();
            on('[data-trans]', (b) => c && ((c.item.trans && c.item.trans.type) || 'none') === b.getAttribute('data-trans'));
            if (c) {
                const d = c.item.trans && c.item.trans.dur ? Number(c.item.trans.dur) : 0.6;
                range('seTrDur', d, d.toFixed(2) + ' s');
            }
        }
    }

    function fxFilters(body, head) {
        const tg = fxTarget(true);
        head.innerHTML = tg ? '<i class="bx bx-target-lock"></i> On <b>' + esc(itemName(tg.item)) + '</b>' : '<i class="bx bx-info-circle"></i> Select a clip or a photo, or put the playhead over the video.';
        body.innerHTML = '<div class="se-fxgrid">' + Object.keys(R.LOOKS).map((k) => '<button type="button" data-look="' + k + '"><canvas width="120" height="84"></canvas><span>' + esc(R.LOOKS[k].label) + '</span></button>').join('') + '</div>'
            + (tg ? '<div class="se-box"><div class="se-field"><label>Strength<output id="seLookAmountOut"></output></label><input type="range" id="seLookAmount" min="0" max="1" step="0.01"></div>'
                + '<button type="button" class="btn btn-sm btn-outline-light w-100" id="seLookAll"><i class="bx bx-copy-alt me-1"></i>Use this look on every clip and photo</button></div>' : '')
            + '<p class="se-hint mt-2">Brightness, warmth, fade and more are under <b>Filter</b> on the right.</p>';
        const src = previewSource(tg ? tg.item : null);
        body.querySelectorAll('[data-look]').forEach((b) => {
            const k = b.getAttribute('data-look');
            const c = b.querySelector('canvas');
            try {
                R.fx.paint(c.getContext('2d'), src, { look: k, lookAmount: 1 }, c.width, c.height, 0);
            } catch (e) { /* preview only */ }
            b.onclick = () => {
                const t = fxTarget(true);
                if (!t) return Studio.toast('info', 'Select a clip or a photo first.');
                E.change(() => {
                    t.item.look = k;
                    if (t.item.lookAmount === undefined) t.item.lookAmount = 1;
                });
            };
        });
        const amount = body.querySelector('#seLookAmount');
        if (amount) {
            amount.oninput = () => {
                const t = fxTarget(true);
                if (!t) return;
                E.begin();
                t.item.lookAmount = Number(amount.value);
                body.querySelector('#seLookAmountOut').textContent = Math.round(amount.value * 100) + '%';
                E.requestRender();
            };
            amount.onchange = () => E.commit({ timeline: false });
            body.querySelector('#seLookAll').onclick = () => {
                const t = fxTarget(true);
                if (!t) return;
                let n = 0;
                E.change(() => {
                    for (const track of st.p.tracks) {
                        for (const it of track.items) {
                            if (!isPic(it)) continue;
                            it.look = t.item.look || 'none';
                            it.lookAmount = t.item.lookAmount === undefined ? 1 : t.item.lookAmount;
                            n++;
                        }
                    }
                });
                Studio.toast('success', 'The look is on ' + n + ' clip' + (n === 1 ? '' : 's') + ' and photo' + (n === 1 ? '' : 's') + '.');
            };
        }
    }

    function fxEffects(body, head) {
        const tg = fxTarget(false);
        head.innerHTML = tg ? '<i class="bx bx-target-lock"></i> On <b>' + esc(itemName(tg.item)) + '</b>'
            : '<i class="bx bx-layer-plus"></i> Nothing selected: an effect goes on an <b>effect layer</b> over the whole video, at the playhead.';
        body.innerHTML = '<div class="se-fxgrid">' + Object.keys(R.FX).filter((k) => R.FX[k].group !== 'particles').map(fxTile).join('') + '</div>'
            + '<p class="se-hint mt-2">Hover to see an effect move; click again to take it off. Each one\'s strength is under <b>Effects</b> on the right. An effect layer changes everything under its track: texts above it stay sharp. Snow, confetti, leaves and more are under <b>Falling</b>.</p>';
        wireFxTiles(body);
    }

    function fxAnims(body, head) {
        const tg = animTarget();
        head.innerHTML = tg ? '<i class="bx bx-target-lock"></i> On <b>' + esc(itemName(tg.item)) + '</b>' : '<i class="bx bx-info-circle"></i> Select a text, a photo or a clip to animate it.';
        const chips = (attr, list) => '<div class="se-chips se-fxchips">' + Object.entries(list).map(([k, l]) => '<button type="button" data-' + attr + '="' + k + '">' + esc(l) + '</button>').join('') + '</div>';
        body.innerHTML = '<label class="se-lab">Comes in</label>' + chips('enter', R.ENTER)
            + '<label class="se-lab">While on screen</label>' + chips('loop', R.LOOPS)
            + '<label class="se-lab">Goes out</label>' + chips('exit', R.EXIT)
            + (!tg || isPic(tg.item) ? '<label class="se-lab">Camera motion (photos and clips)</label>' + chips('motion', R.MOTIONS) : '')
            + '<p class="se-hint">Speed, strength and timing are under <b>Animation</b> on the right.</p>';
        const apply = (fn, after) => {
            const t = animTarget();
            if (!t) return Studio.toast('info', 'Select a text, a photo or a clip first.');
            E.change(() => fn(t.item));
            if (after) after(t.item);
        };
        body.querySelectorAll('[data-enter]').forEach((b) => (b.onclick = () => apply((it) => {
            it.enter = { type: b.getAttribute('data-enter'), dur: (it.enter && it.enter.dur) || 0.5 };
        }, (it) => previewEffect(it, 'enter.type'))));
        body.querySelectorAll('[data-exit]').forEach((b) => (b.onclick = () => apply((it) => {
            it.exit = { type: b.getAttribute('data-exit'), dur: (it.exit && it.exit.dur) || 0.4 };
        }, (it) => previewEffect(it, 'exit.type'))));
        body.querySelectorAll('[data-loop]').forEach((b) => (b.onclick = () => apply((it) => {
            it.loop = Object.assign({ speed: 1, amount: 1 }, it.loop, { type: b.getAttribute('data-loop') });
        }, (it) => playFor(it.start, Math.min(3, R.len(it))))));
        body.querySelectorAll('[data-motion]').forEach((b) => (b.onclick = () => {
            const t = animTarget();
            if (t && !isPic(t.item)) return Studio.toast('info', 'Camera motion is for photos and clips.');
            apply((it) => {
                it.motion = Object.assign({ amount: 0.5 }, it.motion, { type: b.getAttribute('data-motion') });
            }, (it) => playFor(it.start, Math.min(4, R.len(it))));
        }));
    }

    function fxTrans(body, head) {
        const cut = cutTarget();
        head.innerHTML = cut ? '<i class="bx bx-target-lock"></i> On the cut into clip <b>' + (cut.index + 1) + '</b> (' + esc(itemName(cut.item)) + ') at ' + esc(Studio.time(cut.item.start, true))
            : '<i class="bx bx-info-circle"></i> Put two or more clips on the main track: a transition goes on the cut between two of them.';
        body.innerHTML = '<div class="se-fxgrid">' + Object.keys(R.TRANSITIONS).map((k) => '<button type="button" data-trans="' + k + '"><canvas width="120" height="84"></canvas><span>' + esc(R.TRANSITIONS[k].label) + '</span></button>').join('') + '</div>'
            + (cut ? '<div class="se-box"><div class="se-field"><label>Length<output id="seTrDurOut"></output></label><input type="range" id="seTrDur" min="0.2" max="2" step="0.05"></div>'
                + '<button type="button" class="btn btn-sm btn-outline-light w-100" id="seTrAll"><i class="bx bx-copy-alt me-1"></i>Use it on every cut</button></div>' : '')
            + '<p class="se-hint mt-2">Hover a transition to see it. Select a clip on the main track to change the cut just before it.</p>';
        body.querySelectorAll('[data-trans]').forEach((b) => {
            const k = b.getAttribute('data-trans');
            const c = b.querySelector('canvas');
            const paint = (p) => {
                try {
                    R.fx.paintTransition(c.getContext('2d'), k, p, c.width, c.height);
                } catch (e) { /* preview only */ }
            };
            paint(0.5);
            hoverable(b, (s) => paint(Math.min(1, (s % 1.7) / 1.2)), 0.5);
            b.onclick = () => {
                const c2 = cutTarget();
                if (!c2) return Studio.toast('info', 'Put two or more clips on the main track first.');
                E.change(() => {
                    if (k === 'none') delete c2.item.trans;
                    else c2.item.trans = { type: k, dur: (c2.item.trans && c2.item.trans.dur) || R.TRANSITIONS[k].dur || 0.6 };
                });
                if (k !== 'none') playFor(c2.item.start - 0.6, c2.item.trans.dur + 1.3);
            };
        });
        const dur = body.querySelector('#seTrDur');
        if (dur) {
            dur.oninput = () => {
                const c2 = cutTarget();
                if (!c2 || !c2.item.trans) return;
                E.begin();
                c2.item.trans.dur = Number(dur.value);
                body.querySelector('#seTrDurOut').textContent = Number(dur.value).toFixed(2) + ' s';
                E.requestRender();
            };
            dur.onchange = () => E.commit({ inspector: true });
            body.querySelector('#seTrAll').onclick = () => {
                const c2 = cutTarget();
                if (!c2 || !c2.item.trans) return Studio.toast('info', 'Pick a transition first.');
                const main = E.mainTrack();
                E.change(() => main.items.forEach((it, i) => {
                    if (i > 0) it.trans = Object.assign({}, c2.item.trans);
                }));
                Studio.toast('success', R.TRANSITIONS[c2.item.trans.type].label + ' is on all ' + (main.items.length - 1) + ' cuts.');
            };
        }
    }

    // ---- Effects > Falling ---------------------------------------------
    // Falling and floating things, grouped by the situation they suit.

    function fxTile(k) {
        return '<button type="button" data-fx="' + k + '"><canvas width="120" height="84"></canvas><span>' + esc(R.FX[k].label) + '</span></button>';
    }
    /** Effect tiles: a still, a moving preview on hover, and a click that puts it on (or off). */
    function wireFxTiles(body) {
        const sample = R.fx.sample('a', 240, 168);
        body.querySelectorAll('[data-fx]').forEach((b) => {
            const k = b.getAttribute('data-fx');
            const c = b.querySelector('canvas');
            const paint = (t) => {
                try {
                    R.fx.paint(c.getContext('2d'), sample, { fx: { [k]: R.FX[k].def } }, c.width, c.height, t);
                } catch (e) { /* preview only */ }
            };
            paint(1.3);
            hoverable(b, paint, 1.3);
            b.onclick = () => {
                const t = fxTarget(false);
                if (!t) {
                    E.addFxLayer({ fx: { [k]: R.FX[k].def } });
                    Studio.toast('success', R.FX[k].label + ' is on an effect layer at the playhead. Drag its ends on the timeline to make it longer.');
                    return;
                }
                E.change(() => {
                    t.item.fx = Object.assign({}, t.item.fx);
                    if (Number(t.item.fx[k]) > 0) delete t.item.fx[k];
                    else t.item.fx[k] = R.FX[k].def;
                });
            };
        });
    }

    function fxFalling(body, head) {
        const tg = fxTarget(false);
        head.innerHTML = tg ? '<i class="bx bx-target-lock"></i> On <b>' + esc(itemName(tg.item)) + '</b>'
            : '<i class="bx bx-layer-plus"></i> Nothing selected: it goes on an <b>effect layer</b> over the whole picture, at the playhead.';
        const groups = {};
        Object.keys(R.FX).filter((k) => R.FX[k].group === 'particles').forEach((k) => (groups[R.FX[k].sit] = groups[R.FX[k].sit] || []).push(k));
        body.innerHTML = Object.keys(R.SITUATIONS || {}).filter((s) => groups[s]).map((s) => '<label class="se-lab">' + esc(R.SITUATIONS[s]) + '</label><div class="se-fxgrid">' + groups[s].map(fxTile).join('') + '</div>').join('')
            + '<p class="se-hint mt-2">Hover to see them move. Several can go on one layer; how many fall is each one\'s strength, under <b>Effects</b> on the right. The <i>Occasions</i> tab puts the right ones on for each celebration.</p>';
        wireFxTiles(body);
    }

    // ---- Effects > Text: letters and words ------------------------------

    function textTarget() {
        const f = E.selected();
        return f && R.textAnimates(f.item) ? f : null;
    }
    /** A sample title with a letter animation (kind in / loop / out) at time t. */
    function paintTextAnim(c, kind, k, t) {
        const g = c.getContext('2d');
        const theme = E.theme(st.p.themeId);
        const W = 1080, H = Math.round((1080 * c.height) / c.width);
        g.setTransform(c.width / W, 0, 0, c.height / H, 0, 0);
        g.fillStyle = '#2b3040';
        g.fillRect(0, 0, W, H);
        const ta = { inDur: 1, outDur: 1, speed: 1, amount: 1 };
        ta[kind] = k;
        if (k === 'karaoke') ta.inDur = 2;
        const item = {
            id: 'tpv', type: 'text', start: 0, in: 0, out: 3, speed: 1, box: { x: 0.5, y: 0.5, w: 0.94, rot: 0 },
            text: { variant: 'title', themeId: theme.id, size: 2, label: '', body: 'Hello *there*' }, tanim: ta,
        };
        try {
            R.drawText(g, item, t, { width: W, height: H, themeId: theme.id }, { theme: (id) => E.theme(id), logo: () => null, bounds: null });
        } catch (e) { /* preview only */ }
    }

    function fxText(body, head) {
        const tg = textTarget();
        const sel = E.selected();
        head.innerHTML = tg ? '<i class="bx bx-target-lock"></i> On <b>' + esc(itemName(tg.item)) + '</b>'
            : sel && R.isTrivia(sel.item) ? '<i class="bx bx-info-circle"></i> A trivia card moves part by part on its own. Select a title, caption, lower third, bubble or plain text.'
                : '<i class="bx bx-text"></i> Nothing selected: a click adds a title with that animation at the playhead.';
        const grid = (attr, list) => '<div class="se-fxgrid se-tagrid">' + Object.keys(list).filter((k) => k !== 'none')
            .map((k) => '<button type="button" data-' + attr + '="' + k + '"><canvas width="120" height="72"></canvas><span>' + esc(list[k]) + '</span></button>').join('') + '</div>';
        body.innerHTML = '<label class="se-lab">Letters come in</label>' + grid('tin', R.TEXT_IN)
            + '<label class="se-lab">While on screen</label>' + grid('tloop', R.TEXT_LOOP)
            + '<label class="se-lab">Letters go out</label>' + grid('tout', R.TEXT_OUT)
            + (tg && tg.item.tanim ? '<button type="button" class="btn btn-sm btn-outline-light w-100 mt-2" id="seTaOff"><i class="bx bx-x me-1"></i>Take the letter animations off</button>' : '')
            + '<p class="se-hint mt-2">Hover to see one. Their timing and strength are under <b>Letters & words</b> on the right.</p>';
        body.querySelectorAll('[data-tin],[data-tloop],[data-tout]').forEach((b) => {
            const kind = b.hasAttribute('data-tin') ? 'in' : b.hasAttribute('data-tloop') ? 'loop' : 'out';
            const k = b.getAttribute('data-t' + kind);
            const c = b.querySelector('canvas');
            const rest = kind === 'in' ? (k === 'karaoke' ? 1 : 0.55) : kind === 'out' ? 2.45 : 0.8;
            paintTextAnim(c, kind, k, rest);
            hoverable(b, (s) => paintTextAnim(c, kind, k, kind === 'in' ? s % 2.6 : kind === 'out' ? 1.4 + (s % 1.9) : s), rest);
            b.onclick = () => applyTextAnim(kind, k);
        });
        const off = body.querySelector('#seTaOff');
        if (off) off.onclick = () => {
            const t = textTarget();
            if (t) E.change(() => delete t.item.tanim);
        };
    }

    /** Puts a letter animation on the selected text (or on a new title). An entrance or exit of the whole text makes way. */
    function applyTextAnim(kind, k) {
        let t = textTarget();
        if (!t) {
            const sel = E.selected();
            if (sel && sel.item.type === 'text') return Studio.toast('info', 'A trivia card moves part by part on its own: try a title or a caption.');
            const item = E.addText('title', 'Your *text*');
            t = E.find(item.id);
        }
        const it = t.item;
        E.change(() => {
            it.tanim = Object.assign({ inDur: 1, outDur: 0.6, speed: 1, amount: 1 }, it.tanim, { [kind]: k });
            if (k === 'karaoke') it.tanim.inDur = Math.max(1, Math.round(R.len(it) * 0.7 * 10) / 10);
            if (kind === 'in' && it.enter && it.enter.type !== 'none') it.enter = { type: 'none', dur: it.enter.dur || 0.5 };
            if (kind === 'out' && it.exit && it.exit.type !== 'none') it.exit = { type: 'none', dur: it.exit.dur || 0.4 };
        });
        if (kind === 'out') playFor(Math.max(it.start, R.end(it) - (it.tanim.outDur || 0.6) - 0.8), (it.tanim.outDur || 0.6) + 0.8);
        else playFor(it.start, Math.min(kind === 'in' ? (it.tanim.inDur || 1) + 1 : 3, R.len(it)));
    }

    // ---- Stickers, emoji and frames ------------------------------------

    let stTab = 'stickers';

    function panelStickers(panel) {
        stopHover();
        panel.innerHTML = '<div class="se-ph"><h6>Stickers & frames</h6></div>'
            + '<div class="se-chips">' + [['stickers', 'Stickers'], ['emoji', 'Emoji'], ['frames', 'Frames']]
                .map(([k, l]) => '<button type="button" class="' + (stTab === k ? 'is-on' : '') + '" data-sttab="' + k + '">' + l + '</button>').join('') + '</div>'
            + '<div id="seStBody"></div>';
        panel.querySelectorAll('[data-sttab]').forEach((b) => (b.onclick = () => {
            stTab = b.getAttribute('data-sttab');
            panelStickers(panel);
        }));
        ({ stickers: stStickers, emoji: stEmoji, frames: stFrames })[stTab](panel.querySelector('#seStBody'));
    }

    /** Sticker tiles (keys or { key, text, colors }): a still, moving on hover; a click adds one at the playhead. */
    function stickerTiles(specs) {
        return '<div class="se-stgrid">' + specs.map((sp, i) => {
            const s = typeof sp === 'string' ? { key: sp } : sp;
            const def = R.STICKERS[s.key];
            if (!def) return '';
            const name = s.key === 'emoji' ? 'Emoji' : def.label;
            return '<button type="button" data-sticker="' + i + '" title="' + esc(name) + '"><canvas width="96" height="96"></canvas><span>' + esc(name) + '</span></button>';
        }).join('') + '</div>';
    }
    function wireStickerTiles(box, specs, onAdd) {
        box.querySelectorAll('[data-sticker]').forEach((b) => {
            const sp = specs[Number(b.getAttribute('data-sticker'))];
            const c = b.querySelector('canvas');
            const g = c.getContext('2d');
            const paint = (t) => R.deco.paintSticker(g, sp, c.width, c.height, t);
            paint(1.2);
            hoverable(b, paint, 1.2);
            b.onclick = () => {
                const item = E.addSticker(typeof sp === 'string' ? sp : JSON.parse(JSON.stringify(sp)));
                if (item && onAdd) onAdd(item);
            };
        });
    }

    function stStickers(body) {
        const cats = {};
        Object.keys(R.STICKERS).filter((k) => k !== 'emoji').forEach((k) => (cats[R.STICKERS[k].cat] = cats[R.STICKERS[k].cat] || []).push(k));
        body.innerHTML = Object.keys(R.STICKER_CATS).filter((c) => cats[c]).map((c) => '<label class="se-lab">' + esc(R.STICKER_CATS[c]) + '</label><div data-stcat="' + c + '">' + stickerTiles(cats[c]) + '</div>').join('')
            + '<p class="se-hint mt-2">Hover to see one move. It goes on at the playhead: drag it on the picture, and change its colours, words and motion on the right.</p>';
        body.querySelectorAll('[data-stcat]').forEach((box) => wireStickerTiles(box, cats[box.getAttribute('data-stcat')]));
    }

    function stEmoji(body) {
        body.innerHTML = Object.keys(R.EMOJI_SETS).map((g) => '<label class="se-lab">' + esc(g) + '</label><div class="se-emojis">'
            + R.EMOJI_SETS[g].map((e) => '<button type="button" data-emoji="' + esc(e) + '">' + esc(e) + '</button>').join('') + '</div>').join('')
            + '<div class="se-box"><label class="se-lab">Any emoji</label><div class="d-flex gap-2"><input class="form-control form-control-sm" id="seEmojiAny" maxlength="16" placeholder="Paste one, or Windows key + ."><button type="button" class="btn btn-sm btn-primary" id="seEmojiAdd">Add</button></div></div>'
            + '<p class="se-hint mt-2">An emoji is a sticker too: move it, size it, and give it an animation under <b>Animation</b> on the right.</p>';
        const add = (e) => E.addSticker({ key: 'emoji', text: e }, { box: { w: 0.22 } });
        body.querySelectorAll('[data-emoji]').forEach((b) => (b.onclick = () => add(b.getAttribute('data-emoji'))));
        body.querySelector('#seEmojiAdd').onclick = () => {
            const v = body.querySelector('#seEmojiAny').value.trim();
            if (!v) return body.querySelector('#seEmojiAny').focus();
            add(v);
        };
    }

    function stFrames(body) {
        const tall = st.p.height > st.p.width;
        const cw = tall ? 168 : 240, ch = tall ? 300 : 168;
        const sel = E.selected();
        const onFrame = sel && sel.item.type === 'frame' ? sel : null;
        const cats = {};
        Object.keys(R.FRAMES).forEach((k) => (cats[R.FRAMES[k].cat] = cats[R.FRAMES[k].cat] || []).push(k));
        body.innerHTML = '<div class="se-fx-target">' + (onFrame ? '<i class="bx bx-target-lock"></i> A click swaps the selected frame.' : '<i class="bx bx-border-outer"></i> A frame goes over the whole picture, from the playhead to the end of the video.') + '</div>'
            + Object.keys(R.FRAME_CATS).filter((c) => cats[c]).map((c) => '<label class="se-lab">' + esc(R.FRAME_CATS[c]) + '</label><div class="se-fxgrid se-framegrid' + (tall ? ' is-tall' : '') + '">'
                + cats[c].map((k) => '<button type="button" data-frame="' + k + '" class="' + (onFrame && onFrame.item.frame.key === k ? 'is-on' : '') + '"><canvas width="' + cw + '" height="' + ch + '"></canvas><span>' + esc(R.FRAMES[k].label) + (R.FRAMES[k].quiet ? ' <em>quiet</em>' : '') + '</span></button>').join('') + '</div>').join('')
            + '<p class="se-hint mt-2">Hover to see a frame move. Its colours, speed and strength are on the right once it is on.</p>';
        const src = clipPicture();
        body.querySelectorAll('[data-frame]').forEach((b) => {
            const k = b.getAttribute('data-frame');
            const c = b.querySelector('canvas');
            const g = c.getContext('2d');
            const paint = (t) => R.deco.paintFrame(g, k, c.width, c.height, t, src);
            paint(1.5);
            hoverable(b, paint, 1.5);
            b.onclick = () => {
                const f = E.selected();
                if (f && f.item.type === 'frame') {
                    E.change(() => (f.item.frame = { key: k }));
                    stFrames(body);
                    return;
                }
                E.addFrame(k);
                Studio.toast('success', R.FRAMES[k].label + ' is on to the end of the video. Drag its ends on the timeline to change when it shows.');
            };
        });
    }

    // ---- Occasions -------------------------------------------------------
    // Philippine celebrations and everyday moments: a frame, falling things,
    // a sticker and a greeting with its letters animated, in one click.

    let occCat = 'soon';
    let occSel = null;
    let occJob = 0;

    /** A small project of an occasion's layers over a picture, for its preview. */
    function occasionProject(o, w, h, src, words) {
        const made = E.occasionItems(o, { portrait: h > w, aspect: w / h, at: 0, glen: 5, whole: 5, head: words ? words.head : undefined, label: words ? words.label : undefined });
        const tracks = [
            { id: 'pt', type: 'overlay', name: 'Text', items: made.texts },
            { id: 'ps', type: 'overlay', name: 'Stickers', items: made.sticker ? [made.sticker] : [] },
            { id: 'pe', type: 'overlay', name: 'Effects', items: made.fx ? [made.fx] : [] },
            { id: 'pf', type: 'overlay', name: 'Frames', items: made.frame ? [made.frame] : [] },
            { id: 'pm', type: 'main', name: 'Main', items: [{ id: 'pbg', type: 'image', start: 0, in: 0, out: 5, speed: 1, fit: 'cover' }] },
        ];
        return { p: { width: w, height: h, fps: 30, background: '#000000', themeId: st.p.themeId, tracks }, env: { getSource: (it) => (it.id === 'pbg' ? src : null), theme: (id) => E.theme(id), logo: () => null, bounds: null } };
    }
    function paintOccasion(c, pr, t) {
        try {
            R.renderFrame(c.getContext('2d'), pr.p, t, pr.env);
        } catch (e) { /* preview only */ }
    }

    function panelOccasions(panel) {
        stopHover();
        const job = ++occJob;
        const list = R.occasionsSorted(occCat);
        const tall = st.p.height > st.p.width;
        const cw = tall ? 180 : 240, ch = tall ? 320 : 135;
        panel.innerHTML = '<div class="se-ph"><h6>Occasions</h6></div>'
            + '<div class="se-chips">' + Object.keys(R.OCCASION_CATS).map((k) => '<button type="button" class="' + (occCat === k ? 'is-on' : '') + '" data-occcat="' + k + '">' + esc(R.OCCASION_CATS[k]) + '</button>').join('') + '</div>'
            + '<div id="seOccDetail"></div>'
            + '<div class="se-occgrid' + (tall ? ' is-tall' : '') + '">' + list.map(({ o, w }) => '<button type="button" data-occ="' + o.key + '" class="' + (occSel === o.key ? 'is-on' : '') + '">'
                + '<canvas width="' + cw + '" height="' + ch + '"></canvas><b>' + esc(o.name) + '</b>'
                + '<small>' + esc(w ? w.text : 'Any day') + (o.tone === 'quiet' ? ' · <em>quiet</em>' : '') + '</small></button>').join('') + '</div>'
            + '<p class="se-hint mt-2">Dates are this year\'s; Islamic days follow the moon sighting, so check the proclamation. Quiet days get calm motion and no confetti.</p>';
        panel.querySelectorAll('[data-occcat]').forEach((b) => (b.onclick = () => {
            occCat = b.getAttribute('data-occcat');
            panelOccasions(panel);
        }));
        const src = clipPicture();
        const cards = Array.from(panel.querySelectorAll('[data-occ]'));
        cards.forEach((b) => {
            const o = R.occasion(b.getAttribute('data-occ'));
            const c = b.querySelector('canvas');
            let pr = null;
            const project = () => (pr = pr || occasionProject(o, c.width, c.height, src));
            hoverable(b, (s) => paintOccasion(c, project(), s % 5), 1.8);
            b.onclick = () => {
                occSel = o.key;
                cards.forEach((x) => x.classList.toggle('is-on', x === b));
                occDetail(panel.querySelector('#seOccDetail'), o, src);
                panel.querySelector('#seOccDetail').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            };
            b._paint = () => paintOccasion(c, project(), 1.8);
        });
        // the previews a few at a time, so the panel opens at once
        let i = 0;
        const step = () => {
            if (job !== occJob || currentTab !== 'occasions') return;
            for (let n = 0; n < 4 && i < cards.length; n++, i++) cards[i]._paint();
            if (i < cards.length) requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
        if (occSel && R.occasion(occSel) && cards.some((b) => b.getAttribute('data-occ') === occSel)) occDetail(panel.querySelector('#seOccDetail'), R.occasion(occSel), src);
    }

    function occDetail(box, o, src) {
        const brand = C.brandName || '';
        const w = R.occasionWhen(o);
        const tall = st.p.height > st.p.width;
        const cw = tall ? 216 : 360, ch = tall ? 384 : 203;
        const fxNames = Object.keys(o.fx || {}).filter((k) => R.FX[k]).map((k) => R.FX[k].label).join(', ');
        const tone = { festive: 'Festive', proud: 'Proud', quiet: 'Quiet: calm motion, no confetti, no selling' }[o.tone] || '';
        box.innerHTML = '<div class="se-occ">'
            + '<div class="se-occ-pv"><canvas width="' + cw + '" height="' + ch + '"></canvas></div>'
            + '<div class="se-occ-h"><b>' + esc(o.name) + '</b><span>' + esc(w ? w.text : 'Any day') + '</span></div>'
            + '<div class="se-occ-tone">' + esc(tone) + '</div>'
            + (o.note ? '<p class="se-hint"><i class="bx bx-info-circle"></i> ' + esc(o.note) + '</p>' : '')
            + '<div class="se-field"><label>Greeting <small>(*word* = highlight)</small></label><input class="form-control form-control-sm" id="seOccHead" maxlength="120" value="' + esc(R.occasionText(o, o.head, null, brand)) + '"></div>'
            + '<div class="se-field"><label>Small label above it</label><input class="form-control form-control-sm" id="seOccLabel" maxlength="60" value="' + esc(R.occasionText(o, o.label, null, brand)) + '"></div>'
            + '<button type="button" class="btn btn-sm btn-primary w-100" data-occadd="all"><i class="bx bx-party me-1"></i>Add it all</button>'
            + '<div class="se-occ-parts">'
            + (o.frame ? '<button type="button" data-occadd="frame"><i class="bx bx-border-outer"></i> ' + esc(R.FRAMES[o.frame].label) + '</button>' : '')
            + (fxNames ? '<button type="button" data-occadd="fx"><i class="bx bx-meteor"></i> ' + esc(fxNames) + '</button>' : '')
            + '<button type="button" data-occadd="greeting"><i class="bx bx-text"></i> Greeting</button></div>'
            + '<label class="se-lab">Its stickers</label><div id="seOccStickers">' + stickerTiles(o.stickers || []) + '</div>'
            + '<p class="se-hint">The frame and falling things cover the whole video; the greeting and a sticker go at the playhead for 5 s. One undo takes it all off.</p>'
            + '</div>';
        const c = box.querySelector('canvas');
        const words = () => ({ head: box.querySelector('#seOccHead').value, label: box.querySelector('#seOccLabel').value });
        let pr = occasionProject(o, cw, ch, src, words());
        // the big preview plays once, then on hover
        const t0 = performance.now();
        const run = () => {
            if (!box.isConnected || !c.isConnected) return;
            const s = (performance.now() - t0) / 1000;
            paintOccasion(c, pr, Math.min(s, 3.2));
            if (s < 3.2) requestAnimationFrame(run);
        };
        requestAnimationFrame(run);
        hoverable(box.querySelector('.se-occ-pv'), (s) => paintOccasion(c, pr, s % 5), 3.2);
        ['#seOccHead', '#seOccLabel'].forEach((id) => (box.querySelector(id).oninput = () => {
            pr = occasionProject(o, cw, ch, src, words());
            paintOccasion(c, pr, 3.2);
        }));
        box.querySelectorAll('[data-occadd]').forEach((b) => (b.onclick = () => {
            const part = b.getAttribute('data-occadd');
            const ws = words();
            const parts = part === 'all' ? { head: ws.head, label: ws.label }
                : { frame: part === 'frame', fx: part === 'fx', greeting: part === 'greeting', sticker: false, head: ws.head, label: ws.label };
            const added = E.applyOccasion(o.key, parts) || [];
            if (!added.length) return;
            Studio.toast('success', part === 'all' ? o.name + ' is on: ' + added.length + ' layers. Undo (Ctrl+Z) takes them all off.' : 'Added. Drag it on the timeline to change when it shows.');
            const first = added.find((i) => i.type === 'text') || added[0];
            if (first) playFor(first.type === 'text' ? first.start : 0, 4);
        }));
        wireStickerTiles(box.querySelector('#seOccStickers'), (o.stickers || []).map((sp) => {
            if (typeof sp === 'string') return sp;
            const s = JSON.parse(JSON.stringify(sp));
            if (s.text) s.text = R.occasionText(o, s.text, null, brand);
            return s;
        }));
    }

    // ---- Audio -------------------------------------------------------

    let previewAudio = null;
    let musicPicker = null;

    /**
     * 2026-12-10: the music picker shared with the reel window
     * (studio-music.js): music written here (saved to the library at the
     * video's length), Kevin MacLeod's, Openverse's music and sound
     * effects. "My audio" below: uploads, with a credit line on any track.
     */
    function panelAudio(panel) {
        if (musicPicker) musicPicker.destroy();
        musicPicker = null;
        panel.innerHTML = '<div class="se-ph"><h6>Audio</h6></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-music"></i> Music & sounds</label><div id="seMusicPick"></div></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-bell"></i> Built-in sounds (free, no credit)</label><div class="se-sfx">'
            + Object.keys(Studio.SFX).map((k) => '<span><button type="button" class="pv" data-sfxpv="' + k + '" title="Listen"><i class="bx bx-play"></i></button><button type="button" data-sfx="' + k + '">' + esc(Studio.SFX[k].label) + ' <i class="bx bx-plus"></i></button></span>').join('')
            + '</div></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-folder"></i> My audio</label><div id="seMyAudio" class="se-tracks"></div>'
            + '<label class="btn btn-sm btn-outline-light w-100 mt-2 mb-0"><i class="bx bx-upload me-1"></i>Upload music or a sound<input type="file" id="seAudioFile" hidden accept="audio/*"></label>'
            + '<p class="se-hint">From Audio Library, YouTube\'s Audio Library or your own Epidemic Sound plan: upload it, then press <i class="bx bx-copyright"></i> to add the credit it asks for. It goes under the post.</p>'
            + '<div id="seUploads"></div></div>';
        if (Studio.Music) {
            musicPicker = Studio.Music.picker(panel.querySelector('#seMusicPick'), {
                dark: true,
                sfx: true,
                mine: false,
                beats: 'save',
                projectId: C.project.id,
                seconds: () => Math.max(6, Math.min(180, Math.round(E.duration() || 15))),
                onPick: (p) => {
                    const m = p.media;
                    E.media.set(Number(m.id), m);
                    if (previewAudio) previewAudio.pause();
                    E.addMedia(Number(m.id));
                    Studio.toast('success', '"' + m.name + '" added under the video.' + (m.attribution ? ' Its credit is saved and offered when you schedule.' : ''));
                    renderMyAudio();
                },
            });
        }
        panel.querySelectorAll('[data-sfxpv]').forEach((b) => (b.onclick = () => {
            E.audioCtx().resume();
            E.playSfx(b.getAttribute('data-sfxpv'), 0.9);
        }));
        panel.querySelectorAll('[data-sfx]').forEach((b) => (b.onclick = () => E.addSfx(b.getAttribute('data-sfx'))));
        panel.querySelector('#seAudioFile').onchange = (e) => uploadFiles(Array.from(e.target.files)).then(renderMyAudio);
        renderMyAudio();
        if (!libraryLoaded) loadLibrary();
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

    function renderMyAudio() {
        const box = document.getElementById('seMyAudio');
        if (!box) return;
        const list = Array.from(E.media.values()).filter((m) => m.kind === 'audio' && m.status === 'ready').sort((a, b) => b.id - a.id);
        box.innerHTML = list.length ? list.map((m) => '<div class="se-track">'
            + '<button type="button" class="pv" data-apv="' + m.id + '" title="Listen"><i class="bx bx-play"></i></button>'
            + '<div class="info"><b>' + esc(m.name) + '</b><small>' + esc(m.sourceLabel) + (m.duration ? ' · ' + Studio.time(m.duration) : '') + (m.license ? ' · <span class="lic">' + esc(m.license) + '</span>' : '') + '</small></div>'
            + '<button type="button" class="btn btn-sm btn-outline-light" data-acredit="' + m.id + '" title="' + esc(m.attribution ? 'Credit: ' + m.attribution : 'Add the credit it asks for') + '"><i class="bx bx-copyright"></i></button>'
            + '<button type="button" class="btn btn-sm btn-outline-light" data-aadd="' + m.id + '" title="Add under the video"><i class="bx bx-plus"></i></button></div>').join('')
            : '<div class="se-hint">No audio yet.</div>';
        box.querySelectorAll('[data-apv]').forEach((b) => (b.onclick = () => togglePreview(b, E.media.get(Number(b.getAttribute('data-apv'))).url)));
        box.querySelectorAll('[data-aadd]').forEach((b) => (b.onclick = () => E.addMedia(Number(b.getAttribute('data-aadd')))));
        box.querySelectorAll('[data-acredit]').forEach((b) => (b.onclick = async () => {
            try {
                const m = await Studio.Music.credit(E.media.get(Number(b.getAttribute('data-acredit'))));
                if (m) {
                    E.media.set(Number(m.id), m);
                    renderMyAudio();
                }
            } catch (e) {
                Studio.toast('error', e.message);
            }
        }));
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
        if (f === 'spct') return (v > 0 ? '+' : '') + Math.round(v * 100) + '%';
        if (f === 's') return Number(v).toFixed(2) + ' s';
        if (f === 'deg') return Math.round(v) + '°';
        if (f === 'x') return Number(v).toFixed(2) + '×';
        if (f === 'lh') return Number(v).toFixed(2);
        return String(Math.round(v * 100) / 100);
    }

    E.focusText = function () {
        const t = document.querySelector('#seInspector [data-k="text.body"]') || document.querySelector('#seInspector [data-k="sticker.text"]');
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
                + '<div class="se-tips"><b>Tips</b><ul><li>Cut a clip with <kbd>S</kbd> at the playhead, then delete the part you do not want.</li><li>Drag clips on the main track to put them in another order.</li><li>To show a photo or video <b>on top of the video</b>, press <i class="bx bx-layer"></i> <b>On top</b> in Media, drop it on the picture, or drag its clip up onto a layer track. Select it for <i>Layer</i> on the right: up, down, or back into the main video.</li><li>Filters, effects, animations and transitions are in the <i>Effects</i> tab on the left.</li><li>Drag on the picture to move a text; drag a corner to resize it.</li><li>Turn anything with the round handle above it (<kbd>Shift</kbd>: 15° steps), or with <i>Turn</i> on the right.</li><li><i class="bx bx-ruler"></i> and <i class="bx bx-grid-alt"></i> under the picture show rulers, a grid and guides. Hold <kbd>Alt</kbd> while dragging to place freely.</li></ul></div>';
            syncEffects();
            return;
        }
        const { item, track } = found;
        const isMain = track.type === 'main';
        const isAudio = item.type === 'audio' || item.type === 'sfx';
        const isMedia = item.type === 'video' || item.type === 'audio';
        const visual = R.isVisual(item);
        const m = item.mediaId ? E.media.get(Number(item.mediaId)) : null;
        const title = item.type === 'text' ? (R.VARIANTS[(item.text || {}).variant] || 'Text') : item.type === 'sfx' ? 'Sound effect' : item.type === 'fx' ? 'Effect layer'
            : item.type === 'sticker' ? E.stickerName(item) : item.type === 'frame' ? 'Frame: ' + ((R.FRAMES[(item.frame || {}).key] || {}).label || '') : (m ? m.name : 'Clip');
        const icon = { video: 'bx-video', image: 'bx-image', text: 'bx-text', audio: 'bx-music', sfx: 'bx-bell', fx: 'bx-meteor', sticker: 'bx-sticker', frame: 'bx-border-outer' }[item.type];
        let html = '<div class="se-ins-head"><i class="bx ' + icon + '"></i><b title="' + esc(title) + '">' + esc(title) + '</b>'
            + '<button type="button" class="se-icon" data-act="dup" title="Duplicate"><i class="bx bx-duplicate"></i></button>'
            + '<button type="button" class="se-icon danger" data-act="del" title="Delete"><i class="bx bx-trash"></i></button></div>';

        // Layer (2026-12-18): a photo / video between the main video and a layer on top of it; any layer up or down
        const isPicture = item.type === 'video' || item.type === 'image';
        let layer = '';
        if (isMain && isPicture) {
            layer = section('Layer', '<button type="button" class="btn btn-sm btn-primary w-100" data-act="to-layer"><i class="bx bx-layer-plus me-1"></i>Put it on top of the video</button>'
                + '<p class="se-hint">It becomes a layer over the video, at the playhead, that you move, resize and turn on the picture. The clips after it close the gap.</p>');
        } else if (track.type === 'overlay') {
            const can = E.layerMoves(item.id);
            layer = section('Layer', '<div class="se-seg se-layer">'
                + '<button type="button" data-act="layer-up"' + (can.up ? '' : ' disabled') + ' title="' + (can.up ? 'Over the next layer it overlaps' : 'Nothing over it') + '"><i class="bx bx-up-arrow-alt"></i>Bring forward</button>'
                + '<button type="button" data-act="layer-down"' + (can.down ? '' : ' disabled') + ' title="' + (can.down ? 'Under the next layer it overlaps' : 'Right over the video') + '"><i class="bx bx-down-arrow-alt"></i>Send back</button></div>'
                + '<p class="se-hint">On <b>' + esc(track.name) + '</b>. ' + (can.up ? '' : 'Nothing is over it. ') + (can.down ? '' : 'It sits right over the video. ') + 'Higher tracks show over lower ones.</p>'
                + (isPicture ? '<button type="button" class="btn btn-sm btn-outline-light w-100" data-act="to-main"><i class="bx bx-layer-minus me-1"></i>Make it part of the main video</button>'
                    + '<p class="se-hint">It goes between the main clips where it starts, and fills the frame.</p>' : ''), isPicture);
        }
        if (isPicture) html += layer;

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
                // line height (2026-12-14): unset = the style's own spacing, so it starts where it always was
                + '<div class="se-field"><label><span>Line height <button type="button" class="se-mini" data-clear="text.lineHeight" title="Back to the style\'s own spacing">reset</button></span><output data-out="text.lineHeight"></output></label>'
                + '<input type="range" data-k="text.lineHeight" data-def="' + R.lineHeightOf(item, E.theme((item.text || {}).themeId)) + '" min="0.8" max="2.5" step="0.01" data-fmt="lh"></div>'
                + '<div class="se-field"><label>Align</label><div class="se-seg" data-seg="text.align"><button type="button" data-v="left"><i class="bx bx-align-left"></i></button><button type="button" data-v="center"><i class="bx bx-align-middle"></i></button><button type="button" data-v="right"><i class="bx bx-align-right"></i></button></div></div>'
                + '<div class="se-field"><label>Text colour <button type="button" class="se-mini" data-clear="text.color">theme</button></label><input type="color" class="form-control form-control-color" data-k="text.color"></div>');
        }

        if (item.type === 'sticker') {
            const sk = item.sticker || {};
            const def = R.STICKERS[sk.key] || {};
            const cols = R.deco.stickerColors(sk.key);
            const writes = def.text !== undefined || sk.key === 'emoji';
            html += section('Sticker',
                (writes ? '<div class="se-field"><label>' + (sk.key === 'emoji' ? 'Emoji' : sk.key === 'baybayin' ? 'Word <small>(written in baybayin)</small>' : 'Words') + '</label><input class="form-control form-control-sm" data-k="sticker.text" maxlength="' + (sk.key === 'emoji' ? 16 : 40) + '" data-def="' + esc(def.text || '') + '"></div>' : '')
                + (sk.key === 'baybayin' ? '<div class="se-baybayin" id="seBayPreview"></div>' + '<label class="se-check"><input type="checkbox" data-k="sticker.caption" data-bool="1" data-def="1"> Show the word in letters under it</label>' : '')
                + (cols.length ? '<div class="se-field"><label>Colours <button type="button" class="se-mini" data-clear="sticker.colors">reset</button></label><div class="se-swatches">'
                    + cols.map((c, i) => '<input type="color" class="form-control form-control-color" data-k="sticker.colors.' + i + '" data-def="' + esc(c) + '">').join('') + '</div></div>' : '')
                + slider('Its own motion', 'sticker.speed', 0, 3, 0.05, 1, 'x')
                + '<div class="d-flex gap-3">' + toggle('White outline', 'outline') + toggle('Shadow', 'shadow') + '</div>');
        }
        if (item.type === 'frame') {
            const fk = (item.frame || {}).key;
            const frames = {};
            Object.keys(R.FRAMES).forEach((k) => (frames[k] = R.FRAMES[k].label));
            const cols = R.deco.frameColors(fk);
            html += section('Frame', select('Frame', 'frame.key', frames)
                + (cols.length ? '<div class="se-field"><label>Colours <button type="button" class="se-mini" data-clear="frame.colors">reset</button></label><div class="se-swatches">'
                    + cols.map((c, i) => '<input type="color" class="form-control form-control-color" data-k="frame.colors.' + i + '" data-def="' + esc(c) + '">').join('') + '</div></div>' : '')
                + slider('Motion speed', 'frame.speed', 0, 3, 0.05, 1, 'x') + slider('Strength', 'opacity', 0, 1, 0.01, 1, 'pct')
                + slider('Fade in', 'fadeIn', 0, 5, 0.1, 0.4, 's') + slider('Fade out', 'fadeOut', 0, 5, 0.1, 0.4, 's')
                + '<div class="se-field"><label>Mirror <small>(both = upside down)</small></label><div class="d-flex gap-3">' + toggle('<i class="bx bx-reflect-vertical"></i> Across', 'flipX') + toggle('<i class="bx bx-reflect-horizontal"></i> Upside down', 'flipY') + '</div></div>'
                + '<p class="se-hint">It goes over everything on the tracks under it. More frames in the <b>Stickers</b> tab, under Frames.</p>');
        }
        if (R.textAnimates(item)) {
            const ta = item.tanim || {};
            html += section('Letters & words', select('Letters come in', 'tanim.in', R.TEXT_IN, 'none') + (ta.in && ta.in !== 'none' ? slider('In over', 'tanim.inDur', 0.2, 6, 0.05, 1, 's') : '')
                + select('While on screen', 'tanim.loop', R.TEXT_LOOP, 'none') + (ta.loop && ta.loop !== 'none' ? slider('Speed', 'tanim.speed', 0.25, 3, 0.05, 1, 'x') + slider('Strength', 'tanim.amount', 0, 2, 0.05, 1, 'pct') : '')
                + select('Letters go out', 'tanim.out', R.TEXT_OUT, 'none') + (ta.out && ta.out !== 'none' ? slider('Out over', 'tanim.outDur', 0.2, 4, 0.05, 0.6, 's') : '')
                + '<button type="button" class="btn btn-sm btn-outline-light w-100" data-act="ta-preview"><i class="bx bx-play-circle me-1"></i>Preview the letters</button>'
                + '<p class="se-hint">With pictures in the <b>Effects</b> tab, under Letters.</p>', !!(ta.in && ta.in !== 'none') || !!(ta.loop && ta.loop !== 'none') || !!(ta.out && ta.out !== 'none'));
        }

        html += section('Timing',
            (isMain ? '' : number('Starts at (s)', 'start', 0, 43200, 0.05))
            + '<div class="se-field se-num"><label>Length (s)</label><input type="number" class="form-control form-control-sm" data-len="1" min="0.2" max="43200" step="0.05"></div>'
            + (isMedia ? number('From (s, in the file)', 'in', 0, 43200, 0.05) + number('To (s, in the file)', 'out', 0, 43200, 0.05) : '')
            + (isMedia ? select('Speed', 'speed', SPEEDS.reduce((o, s) => ((o[s] = s + '×'), o), {}), 1) : ''));

        if (!isPicture) html += layer;

        if (visual && item.type !== 'text' && isMain) {
            html += section('Frame', '<div class="se-field"><label>Fit</label><div class="se-seg" data-seg="fit"><button type="button" data-v="cover">Fill</button><button type="button" data-v="contain">Whole</button><button type="button" data-v="blur">Blur bg</button></div></div>'
                + slider('Zoom', 'zoom', 1, 4, 0.01, 1, 'x') + slider('Left ↔ right', 'panX', 0, 1, 0.01, 0.5, 'pct') + slider('Up ↕ down', 'panY', 0, 1, 0.01, 0.5, 'pct'));
        }
        if (visual && !isMain) {
            html += section('Position', slider('Across', 'box.x', -0.2, 1.2, 0.005, 0.5, 'pct') + slider('Down', 'box.y', -0.2, 1.2, 0.005, 0.5, 'pct')
                + slider('Width', 'box.w', 0.05, 2, 0.005, 0.5, 'pct') + slider('Opacity', 'opacity', 0, 1, 0.01, 1, 'pct')
                + (isPic(item) ? slider('Round corners', 'radius', 0, 1, 0.01, 0, 'pct') + toggle('Shadow', 'shadow') + slider('Border', 'border.w', 0, 30, 1, 0) + '<div class="se-field"><label>Border colour</label><input type="color" class="form-control form-control-color" data-k="border.color" data-def="#ffffff"></div>' : '')
                + '<div class="se-field"><div class="se-seg"><button type="button" data-place="tl">↖</button><button type="button" data-place="tc">↑</button><button type="button" data-place="c">●</button><button type="button" data-place="bc">↓</button><button type="button" data-place="br">↘</button></div></div>');
        }
        // Turn & flip (2026-12-14): every video, photo, text and sticker; a main clip keeps it in rot, the rest in box.rot
        if (E.canTurn(item) && (isMain || item.box)) {
            const rotPath = isMain ? 'rot' : 'box.rot';
            const flips = item.type !== 'text';
            html += section('Turn' + (flips ? ' & flip' : ''),
                '<div class="se-field"><label>Angle <small>Shift-drag the round handle: 15° steps</small></label>'
                + '<div class="sv-turn"><button type="button" class="se-icon" data-turn="-90" title="Turn left 90°"><i class="bx bx-rotate-left"></i></button>'
                + '<div class="sv-deg"><input type="number" class="form-control form-control-sm" data-k="' + rotPath + '" data-num="1" data-def="0" min="-180" max="180" step="1" aria-label="Angle in degrees"><span>°</span></div>'
                + '<button type="button" class="se-icon" data-turn="90" title="Turn right 90°"><i class="bx bx-rotate-right"></i></button>'
                + '<button type="button" class="btn btn-sm btn-outline-light" data-turn="0" title="Back to straight">Straight</button></div></div>'
                + slider('Turn', rotPath, -180, 180, 1, 0, 'deg')
                + (flips ? '<div class="se-field"><label>Mirror</label><div class="d-flex gap-3">' + toggle('<i class="bx bx-reflect-vertical"></i> Flip across', 'flipX') + toggle('<i class="bx bx-reflect-horizontal"></i> Upside down', 'flipY') + '</div></div>' : '')
                + (isMain ? '<p class="se-hint">The picture turns about the middle. <b>Fill</b> keeps the frame covered; <b>Whole</b> shows all of it.</p>' : ''));
        }
        if (isMain && track.items.indexOf(item) > 0 && R.TRANSITIONS) {
            const trans = {};
            Object.keys(R.TRANSITIONS).forEach((k) => (trans[k] = R.TRANSITIONS[k].label));
            const has = item.trans && item.trans.type && item.trans.type !== 'none';
            html += section('Transition in', select('From the clip before', 'trans.type', trans, 'none')
                + (has ? slider('Length', 'trans.dur', 0.2, 2, 0.05, 0.6, 's') + '<div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-act="trans-preview"><i class="bx bx-play-circle me-1"></i>Preview</button>'
                    + '<button type="button" class="btn btn-sm btn-outline-light flex-fill" data-act="trans-all"><i class="bx bx-copy-alt me-1"></i>Every cut</button></div>' : ''), !!has);
        }
        if (visual) {
            const sounds = { none: 'No sound' };
            Object.keys(Studio.SFX).forEach((k) => (sounds[k] = Studio.SFX[k].label));
            const loop = item.loop && item.loop.type && item.loop.type !== 'none';
            const motion = item.motion && item.motion.type && item.motion.type !== 'none';
            html += section('Animation',
                select('Comes in with', 'enter.type', R.ENTER, 'none') + slider('In over', 'enter.dur', 0.1, 3, 0.05, 0.5, 's')
                + select('Goes out with', 'exit.type', R.EXIT, 'none') + slider('Out over', 'exit.dur', 0.1, 3, 0.05, 0.4, 's')
                + select('While on screen', 'loop.type', R.LOOPS, 'none')
                + (loop ? slider('Speed', 'loop.speed', 0.25, 3, 0.05, 1, 'x') + slider('Strength', 'loop.amount', 0, 2, 0.05, 1, 'pct') : '')
                + (isPic(item) ? select('Camera motion', 'motion.type', R.MOTIONS, 'none') + (motion ? slider('Motion strength', 'motion.amount', 0, 1, 0.05, 0.5, 'pct') : '') : '')
                + (isMain ? '' : select('Sound when it appears', 'sound', sounds, 'none') + toggle('Play it again when it goes', 'soundOut') + slider('Sound volume', 'soundVolume', 0, 1.5, 0.05, 0.8, 'pct'))
                + '<button type="button" class="btn btn-sm btn-outline-light w-100" data-act="preview"><i class="bx bx-play-circle me-1"></i>Preview the animation</button>');
        }
        if (isPic(item) || item.type === 'fx') {
            const looks = {};
            Object.keys(R.LOOKS).forEach((k) => (looks[k] = R.LOOKS[k].label));
            const f = item.filters || {};
            const tuned = (item.look && item.look !== 'none') || Object.keys(f).some((k) => f[k] !== undefined && f[k] !== null && Number(f[k]) !== (['brightness', 'contrast', 'saturate'].includes(k) ? 1 : 0));
            html += section('Filter', select('Look', 'look', looks, 'none') + slider('Look strength', 'lookAmount', 0, 1, 0.01, 1, 'pct')
                + slider('Brightness', 'filters.brightness', 0.3, 2, 0.01, 1, 'pct') + slider('Contrast', 'filters.contrast', 0.3, 2, 0.01, 1, 'pct')
                + slider('Colour', 'filters.saturate', 0, 3, 0.01, 1, 'pct') + slider('Warmth', 'filters.warmth', -1, 1, 0.01, 0, 'spct')
                + slider('Tint', 'filters.hue', -180, 180, 1, 0, 'deg') + slider('Fade', 'filters.fade', 0, 1, 0.01, 0, 'pct') + slider('Blur', 'filters.blur', 0, 30, 0.5, 0)
                + '<button type="button" class="btn btn-sm btn-outline-light w-100" data-act="filter-reset"><i class="bx bx-reset me-1"></i>Back to the original</button>', !!tuned || item.type === 'fx');
            const fx = item.fx || {};
            const on = Object.keys(fx).filter((k) => R.FX[k] && Number(fx[k]) > 0);
            const add = { '': 'Add an effect…' };
            Object.keys(R.FX).filter((k) => !on.includes(k)).forEach((k) => (add[k] = R.FX[k].label));
            html += section('Effects', on.map((k) => '<div class="se-fxrow">' + slider(esc(R.FX[k].label), 'fx.' + k, 0.05, 1, 0.01, R.FX[k].def, 'pct')
                    + '<button type="button" class="se-icon danger" data-fxdel="' + k + '" title="Take ' + esc(R.FX[k].label) + ' off"><i class="bx bx-x"></i></button></div>').join('')
                + '<select class="form-select form-select-sm" data-fxadd="1">' + Object.entries(add).map(([k, l]) => '<option value="' + esc(k) + '">' + esc(l) + '</option>').join('') + '</select>'
                + '<p class="se-hint">More with pictures in the <b>Effects</b> tab on the left.</p>', on.length > 0 || item.type === 'fx');
        }
        if (item.type === 'fx') {
            html += section('Effect layer', slider('Strength', 'opacity', 0, 1, 0.01, 1, 'pct') + slider('Fade in', 'fadeIn', 0, 5, 0.1, 0.3, 's') + slider('Fade out', 'fadeOut', 0, 5, 0.1, 0.3, 's')
                + '<p class="se-hint">It changes everything on the tracks under it. Texts on the tracks above stay sharp.</p>');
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
        bayPreview(box, item);
        if (isAudio) { /* nothing visual to place */ }
        syncEffects();
    };

    /** What a baybayin sticker will say, in the inspector. */
    function bayPreview(box, item) {
        const el = box.querySelector('#seBayPreview');
        if (!el || !item.sticker) return;
        const word = item.sticker.text === undefined || item.sticker.text === null ? 'Wika' : item.sticker.text;
        el.textContent = R.toBaybayin(word) || '…';
    }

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
                if (path === 'rot' || path === 'box.rot') E.setRot({ item, track }, v); // -180..180; a straight main clip has no rot
                else set(item, path, v);
                if ((path === 'enter.type' || path === 'exit.type') && !get(item, path.split('.')[0] + '.dur')) set(item, path.split('.')[0] + '.dur', path === 'enter.type' ? 0.5 : 0.4);
                if (path === 'trans.type' && !(item.trans.dur > 0)) item.trans.dur = (R.TRANSITIONS[v] || {}).dur || 0.6;
                if (path === 'frame.key') delete item.frame.colors;
                if (path === 'tanim.in' && v === 'karaoke') item.tanim.inDur = Math.max(1, Math.round(R.len(item) * 0.7 * 10) / 10);
                if (path === 'sticker.text') bayPreview(box, item);
                const out = box.querySelector('[data-out="' + path + '"]');
                if (out) out.textContent = fmtValue(input, Number(input.value));
                live();
            };
            input.addEventListener('input', apply);
            input.addEventListener('change', () => {
                apply();
                // these show or hide fields of their own
                const rebuild = ['text.variant', 'text.themeId', 'loop.type', 'motion.type', 'trans.type', 'frame.key', 'tanim.in', 'tanim.loop', 'tanim.out'].includes(path);
                E.commit({ inspector: rebuild, timeline: true });
                if (path === 'enter.type' || path === 'exit.type' || path === 'sound') previewEffect(item, path);
                if (path === 'loop.type' || path === 'motion.type') playFor(item.start, Math.min(3, R.len(item)));
                if (path === 'trans.type' && item.trans && item.trans.type !== 'none') playFor(item.start - 0.6, item.trans.dur + 1.3);
                if (path === 'tanim.in' || path === 'tanim.loop') playFor(item.start, Math.min(3, R.len(item)));
                if (path === 'tanim.out' && item.tanim.out !== 'none') playFor(Math.max(item.start, R.end(item) - (item.tanim.outDur || 0.6) - 0.8), (item.tanim.outDur || 0.6) + 0.8);
            });
        });
        box.querySelectorAll('[data-fxdel]').forEach((b) => (b.onclick = () => {
            E.change(() => {
                item.fx = Object.assign({}, item.fx);
                delete item.fx[b.getAttribute('data-fxdel')];
            });
        }));
        const fxAdd = box.querySelector('[data-fxadd]');
        if (fxAdd) fxAdd.onchange = () => {
            const k = fxAdd.value;
            if (!k || !R.FX[k]) return;
            E.change(() => (item.fx = Object.assign({}, item.fx, { [k]: R.FX[k].def })));
        };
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
        box.querySelectorAll('[data-turn]').forEach((b) => (b.onclick = () => {
            const turn = Number(b.getAttribute('data-turn'));
            const found = { item, track };
            E.change(() => E.setRot(found, turn === 0 ? 0 : E.rotOf(found) + turn), { inspector: false, timeline: false });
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
            if (act === 'to-layer' && E.toLayer(item.id)) Studio.toast('success', 'On top of the video now, from ' + Studio.time(item.start) + '. Move and resize it on the picture.');
            if (act === 'to-main' && E.toMain(item.id)) Studio.toast('success', 'Part of the main video now, at ' + Studio.time(item.start) + ': it fills the frame.');
            if (act === 'layer-up') E.layerStep(-1, item.id);
            if (act === 'layer-down') E.layerStep(1, item.id);
            if (act === 'preview') previewEffect(item, 'enter.type');
            if (act === 'ta-preview') playFor(item.start, Math.min(R.len(item), Math.max(3, ((item.tanim || {}).inDur || 1) + 1.5)));
            if (act === 'trans-preview' && item.trans) playFor(item.start - 0.6, (Number(item.trans.dur) || 0.6) + 1.3);
            if (act === 'trans-all' && item.trans) {
                const main = E.mainTrack();
                E.change(() => main.items.forEach((it, i) => {
                    if (i > 0) it.trans = Object.assign({}, item.trans);
                }));
                Studio.toast('success', (R.TRANSITIONS[item.trans.type] || {}).label + ' is on every cut.');
            }
            if (act === 'filter-reset') E.change(() => {
                item.look = 'none';
                item.lookAmount = 1;
                item.filters = {}; // (turning and mirroring are in "Turn & flip" and stay)
            });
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
            saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library.' + exportsLink();
            const sched = body.querySelector('#seExpSched');
            sched.classList.remove('disabled');
            sched.href = C.routes.scheduler + '?media=' + m.id + (C.project.brandId ? '&brand=' + C.project.brandId : '');
            if (backToScheduler && isVideo) {
                saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library. Opening the Scheduler…';
                setTimeout(() => (location.href = sched.href), 900);
            }
        } catch (e) {
            saveRow.innerHTML = '<span class="text-danger"><i class="bx bx-error-circle"></i> Not saved to the library: ' + esc(e.message) + ' (Download still works.)</span>';
        }
    }

    /** "See it in Exports": the page with every file this project exported. */
    function exportsLink() {
        return C.routes.exports ? ' <a href="' + esc(C.routes.exports + '?project=' + C.project.id) + '">See it in Exports <i class="bx bx-right-arrow-alt"></i></a>' : '';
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
        autoExport();
    }

    /** ?export=video[&schedule=1]: the Scheduler sent a video that has no exported file yet. */
    let backToScheduler = false;
    function autoExport() {
        let q;
        try { q = new URLSearchParams(location.search); } catch (e) { return; }
        if (q.get('export') !== 'video') return;
        backToScheduler = q.get('schedule') === '1';
        q.delete('export');
        q.delete('schedule');
        try { history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q.toString() : '') + location.hash); } catch (e) { /* a reload would ask again */ }
        setTimeout(openExport, 600);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
