/*
 * DS AXIS Studio: the Post designer's screen. Start (company → size →
 * template), then the workspace: panels (templates, text, elements, photos,
 * brand, AI), the canvas with move / resize / rotate handles and snapping,
 * the inspector and layers, autosave, and export to the library (JPG/PNG).
 * Drawing is studio-design.js (Studio.D).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = Studio.D;
    const esc = Studio.esc;
    const clamp = Studio.clamp;
    const C = window.STUDIO_DESIGN;
    const root = document.getElementById('se');
    /*
     * ?embed=1 (2026-12-09): the designer inside the AI post maker's Design step
     * (an iframe of /studio-make). The maker hands the design in through
     * window.parent.StudioDesignBridge {doc(), photos(), change(doc)} and takes
     * every change back; nothing is saved as a project here, and the size and
     * the company are the maker's.
     */
    const EMBED = !!C.embed;
    const bridge = EMBED ? (() => {
        try {
            return window.parent !== window ? window.parent.StudioDesignBridge || null : null;
        } catch (e) {
            return null;
        }
    })() : null;

    const st = {
        project: C.project,
        doc: null,
        sel: null,
        undo: [],
        redo: [],
        dirty: false,
        saving: false,
        savedAt: 0,
        scale: 1,
        tab: 'templates',
        replaceTarget: null,
        crop: null, // a photo layer's id (or 'bg'): its photo moves and zooms inside its frame
    };
    const bounds = new Map();
    const placed = new Map(); // where each photo went in the last render (D.render's opts.placed)
    let canvas, ctx, needRender = true;

    // the brand kit's colours first (they follow the company's look), then the theme's
    const TOKENS = D.KIT_TOKENS.concat([['primary', 'Main'], ['accent', 'Accent'], ['stroke', 'Dark'], ['card', 'Card'], ['cardText', 'Card text'], ['label', 'Label'], ['labelText', 'Label text'], ['text', 'Text'], ['white', 'White'], ['black', 'Black']]);
    const brandList = C.brands;
    const brandById = (id) => brandList.find((b) => Number(b.id) === Number(id)) || null;
    const ownTheme = (b) => C.themes.find((x) => Number(x.id) === Number(b && b.themeId)) || null;
    /**
     * A company's icon: its look's logo mark (the one its posts draw beside the
     * name: anee's leaves, the games' dragon, John Tugare's plane), else the logo
     * uploaded in Settings, else its initials.
     */
    function brandIcon(b, cls) {
        const own = ownTheme(b);
        const t = own || C.themes[0] || { colors: {} };
        const url = (own && own.logoUrl) || (b && b.logoUrl) || null;
        const c = t.colors.primary || '#556ee6';
        const bg = url ? '' : ';background:linear-gradient(135deg,' + esc(c) + ',' + esc(t.colors.accent || c) + ')';
        return '<span class="' + cls + (url ? ' has-logo' : '') + '" style="--c:' + esc(c) + bg + '">'
            + (url ? '<img src="' + esc(url) + '" alt="">' : esc(b ? b.initials : '')) + '</span>';
    }
    /** The top bar's company icon follows the company picked. */
    function paintBrandIcon() {
        const old = root.querySelector('.sd-brand-pick .sd-brand-ic');
        if (old) old.outerHTML = brandIcon(brandById(st.doc.brandId), 'sd-brand-ic');
    }
    const TEXT_KINDS = [['', 'Plain text'], ['label', 'Brand label'], ['button', 'Brand button'], ['badge', 'Badge (number or icon)']];
    const ICON = { text: 'bx-text', shape: 'bx-shape-square', image: 'bx-image', logo: 'bx-buildings', card: 'bx-card', deco: 'bx-star', chart: 'bx-bar-chart-alt-2', table: 'bx-table', list: 'bx-list-ul', calendar: 'bx-calendar' };
    const BLOCKS = { chart: 1, table: 1, list: 1, calendar: 1 };
    /** A select of [value, label] pairs. */
    const pickList = (path, opts) => '<select class="form-select form-select-sm" data-path="' + path + '">' + opts.map(([v, l]) => '<option value="' + esc(String(v)) + '">' + esc(l) + '</option>').join('') + '</select>';
    const fieldOf = (label, inner) => '<div class="se-field"><label>' + label + '</label>' + inner + '</div>';
    /** Text boxes that hold data: numbers, table rows, list lines. */
    function parseVal(kind, raw) {
        const lines = String(raw || '').split('\n').map((l) => l.trim()).filter(Boolean);
        if (kind === 'pairs') return lines.map((l) => {
            const i = l.lastIndexOf(',');
            return i > 0 ? [l.slice(0, i).trim(), Number(l.slice(i + 1).replace(/[^0-9.\-]/g, '')) || 0] : [l, 0];
        });
        if (kind === 'rows') return lines.map((l) => l.split('|').map((c) => c.trim()));
        if (kind === 'lines') return lines;
        if (kind === 'num' || kind === 'idx') return String(raw).trim() === '' ? undefined : Number(raw);
        return raw;
    }
    const sizeOf = (k) => C.sizes[k] || C.sizes.ig_square;

    // ------------------------------------------------------------------
    // Start: company, size, template
    // ------------------------------------------------------------------

    function startScreen() {
        const pick = { brandId: C.preBrand || (brandList[0] && brandList[0].id), sizeKey: 'ig_square', template: 'statement', group: 'announce' };
        root.classList.add('sd-start-mode');
        const draw = () => {
            const size = sizeOf(pick.sizeKey);
            const brand = brandList.find((b) => Number(b.id) === Number(pick.brandId));
            root.innerHTML = '<div class="sd-start">'
                + '<div class="sd-start-head"><a href="' + esc(C.routes.studio) + '" class="se-icon" title="Back to Studio"><i class="bx bx-arrow-back"></i></a><h4>Design a post</h4><span>Branded images for your social media, ready in a minute.</span></div>'
                + '<div class="sd-step"><b>1. Company</b><div class="sd-brands">' + brandList.map((b) => {
                    const t = C.themes.find((x) => Number(x.id) === Number(b.themeId)) || C.themes[0];
                    return '<button type="button" data-brand="' + b.id + '" class="' + (Number(b.id) === Number(pick.brandId) ? 'is-on' : '') + '">'
                        + brandIcon(b, 'sw')
                        + '<span><b>' + esc(b.name) + '</b><small>' + esc(t.name) + ' look</small></span></button>';
                }).join('') + '</div></div>'
                + '<div class="sd-step"><b>2. Size</b><div class="sd-sizes">' + Object.entries(C.sizes).map(([k, s]) => '<button type="button" data-size="' + k + '" class="' + (k === pick.sizeKey ? 'is-on' : '') + '">'
                    + '<span class="shape" style="aspect-ratio:' + s.width + '/' + s.height + '"></span><b><i class="bx ' + esc(s.icon) + '"></i> ' + esc(s.label) + '</b><small>' + s.width + '×' + s.height + ' · ' + esc(s.ratio) + '</small></button>').join('') + '</div></div>'
                + '<div class="sd-step"><b>3. Template</b> <small class="text-white-50">in ' + esc(brand ? brand.name : '') + '\'s colours, fonts and logo</small><div id="sdStartTpls"></div></div>'
                + '<div class="sd-start-go"><button type="button" class="btn btn-primary btn-lg" id="sdCreate"><i class="bx bx-right-arrow-alt me-1"></i>Start designing</button></div>'
                + '</div>';
            root.querySelectorAll('[data-brand]').forEach((b) => (b.onclick = () => { pick.brandId = Number(b.getAttribute('data-brand')); draw(); }));
            root.querySelectorAll('[data-size]').forEach((b) => (b.onclick = () => { pick.sizeKey = b.getAttribute('data-size'); draw(); }));
            const theme = brand ? brand.themeId : null;
            gallery(root.querySelector('#sdStartTpls'), {
                selected: pick.template, group: pick.group, size, width: 220, hints: true,
                onGroup: (g) => (pick.group = g),
                onPick: (k) => (pick.template = k),
                docFor: (k) => {
                    const doc = D.fromTemplate(k, size.width, size.height, null, pick.brandId);
                    doc.brandId = pick.brandId;
                    doc.themeId = theme;
                    return doc;
                },
            });
            root.querySelector('#sdCreate').onclick = async (e) => {
                const btn = e.currentTarget;
                btn.disabled = true;
                btn.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i>Opening…';
                const doc = D.fromTemplate(pick.template, size.width, size.height, null, pick.brandId);
                doc.brandId = pick.brandId;
                doc.themeId = brand ? brand.themeId : null;
                doc.sizeKey = pick.sizeKey;
                try {
                    const res = await Studio.api('POST', C.routes.designCreate, { sizeKey: pick.sizeKey, brandId: pick.brandId, doc: JSON.stringify(doc) });
                    window.location.href = res.data.url;
                } catch (err) {
                    Studio.toast('error', err.message);
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bx bx-right-arrow-alt me-1"></i>Start designing';
                }
            };
        };
        draw();
        const refonts = () => document.fonts.ready.then(() => setTimeout(draw, 50));
        Promise.all(C.themes.map((t) => document.fonts.load('900 40px "' + t.headingFont + '"').catch(() => null))).then(refonts);
    }

    /**
     * The template gallery: a search box, the groups (Announce & sell, ...,
     * PH celebrations: what is coming up first, with its date) and the
     * templates, drawn as they scroll into view.
     * o: { selected, group, size, width, small, hints, onGroup, onPick, docFor(key) }
     */
    function gallery(host, o) {
        const all = Object.keys(D.TEMPLATES);
        const count = (g) => all.filter((k) => (D.TEMPLATES[k].group || 'announce') === g).length;
        let group = o.group || (D.TEMPLATES[o.selected] || {}).group || 'announce';
        let chosen = o.selected;
        host.innerHTML = '<div class="sd-gal-bar"><input type="search" class="form-control form-control-sm" placeholder="Search ' + all.length + ' templates' + (o.small ? '' : ', e.g. chart, quiz, Pasko') + '" aria-label="Search templates">'
            + (o.small
                ? '<select class="form-select form-select-sm" aria-label="Template group">' + D.GROUPS.map(([g, label]) => '<option value="' + g + '"' + (g === group ? ' selected' : '') + '>' + esc(label) + ' (' + count(g) + ')</option>').join('') + '</select>'
                : '<div class="sd-gal-groups">' + D.GROUPS.map(([g, label, icon]) => '<button type="button" data-grp="' + g + '"><i class="bx ' + icon + '"></i>' + esc(label) + ' <small>' + count(g) + '</small></button>').join('') + '</div>')
            + '</div><div class="sd-tpls' + (o.small ? ' small' : '') + '"></div>';
        const groupSelect = host.querySelector('.sd-gal-bar select');
        if (groupSelect) groupSelect.onchange = () => {
            group = groupSelect.value;
            input.value = '';
            if (o.onGroup) o.onGroup(group);
            draw();
        };
        const input = host.querySelector('input'), grid = host.querySelector('.sd-tpls');
        const tw = o.width, th = Math.round(o.width * o.size.height / o.size.width);
        let watch = null;
        const paint = (b) => {
            try {
                thumb(b.querySelector('canvas'), o.docFor(b.getAttribute('data-tpl')), tw);
            } catch (e) {
                if (window.console) console.warn('Template preview failed', b.getAttribute('data-tpl'), e);
            }
        };
        const draw = () => {
            const q = input.value.trim().toLowerCase();
            host.querySelectorAll('[data-grp]').forEach((b) => b.classList.toggle('is-on', !q && b.getAttribute('data-grp') === group));
            const keys = all.filter((k) => {
                const t = D.TEMPLATES[k];
                return q ? (t.label + ' ' + (t.hint || '') + ' ' + (t.ai || '')).toLowerCase().indexOf(q) !== -1 : (t.group || 'announce') === group;
            });
            const when = {};
            keys.forEach((k) => (when[k] = D.whenOf ? D.whenOf(k) : null));
            // celebrations: what is coming up first
            if (keys.some((k) => when[k])) keys.sort((a, b) => ((when[a] && when[a].date) || 9e15) - ((when[b] && when[b].date) || 9e15));
            grid.innerHTML = keys.map((k) => {
                const t = D.TEMPLATES[k], w = when[k];
                return '<button type="button" data-tpl="' + k + '" class="' + (k === chosen ? 'is-on' : '') + '"><canvas width="' + tw + '" height="' + th + '"></canvas><b>' + esc(t.label) + '</b>'
                    + (w ? '<span class="sd-date' + (w.days < 15 ? ' is-soon' : '') + '">' + esc(w.text) + '</span>' : '')
                    + (o.hints && t.hint && !w ? '<small>' + esc(t.hint) + '</small>' : '') + '</button>';
            }).join('') || '<div class="sd-gal-empty">No template matches “' + esc(q) + '”.</div>';
            if (watch) watch.disconnect();
            watch = 'IntersectionObserver' in window ? new IntersectionObserver((entries) => entries.forEach((en) => {
                if (!en.isIntersecting) return;
                watch.unobserve(en.target);
                paint(en.target);
            }), { rootMargin: '500px' }) : null;
            grid.querySelectorAll('[data-tpl]').forEach((b) => {
                b.onclick = () => {
                    chosen = b.getAttribute('data-tpl');
                    grid.querySelectorAll('[data-tpl]').forEach((x) => x.classList.toggle('is-on', x === b));
                    o.onPick(chosen);
                };
                if (watch) watch.observe(b);
                else paint(b);
            });
        };
        host.querySelectorAll('[data-grp]').forEach((b) => (b.onclick = () => {
            group = b.getAttribute('data-grp');
            input.value = '';
            if (o.onGroup) o.onGroup(group);
            draw();
        }));
        input.addEventListener('input', draw);
        draw();
    }

    /** A small picture of a design (template gallery). */
    function thumb(c, doc, width) {
        const s = width / doc.width;
        c.width = Math.round(doc.width * s);
        c.height = Math.round(doc.height * s);
        const g = c.getContext('2d');
        D.render(g, doc, { scale: s, editing: true });
        // again once the fonts and the photos are in
        Promise.all([D.fontsFor(doc), D.loadAll(doc)]).then(() => D.render(g, doc, { scale: s, editing: true }));
    }

    // ------------------------------------------------------------------
    // Workspace
    // ------------------------------------------------------------------

    function loadDoc() {
        const p = st.project;
        const size = sizeOf(p.sizeKey);
        let doc = p.doc && Array.isArray(p.doc.layers) ? p.doc : D.fromTemplate('statement', size.width, size.height, null, p.brandId);
        doc.width = size.width;
        doc.height = size.height;
        doc.sizeKey = p.sizeKey;
        doc.brandId = doc.brandId || p.brandId || (brandList[0] && brandList[0].id);
        doc.themeId = doc.themeId || p.themeId || null;
        doc.bg = doc.bg || { fill: 'primary' };
        for (const L of doc.layers) L.id = L.id || Studio.uid('l');
        st.doc = doc;
    }

    function layout() {
        const size = sizeOf(st.doc.sizeKey);
        const top = EMBED
            ? '<div class="se-top">'
                + '<span class="se-chip" title="The post maker shows every other size next"><i class="bx ' + esc(size.icon) + '"></i> ' + esc(size.label) + ' · ' + size.width + '×' + size.height + '</span>'
                + '<span class="se-save is-saved d-none d-md-inline-flex"><i class="bx bx-check-circle"></i> Every change goes straight to your post</span>'
                + '<div class="se-grow"></div>'
                + '<button type="button" class="se-icon" id="sdUndo" title="Undo (Ctrl+Z)"><i class="bx bx-undo"></i></button>'
                + '<button type="button" class="se-icon" id="sdRedo" title="Redo (Ctrl+Shift+Z)"><i class="bx bx-redo"></i></button>'
                + '</div>'
            : null;
        root.innerHTML = ''
            + (top || '<div class="se-top">'
            + '<a href="' + esc(C.routes.studio) + '" class="se-icon" title="Back to Studio"><i class="bx bx-arrow-back"></i></a>'
            + '<input id="sdName" class="se-name" maxlength="150" value="' + esc(st.project.name) + '" aria-label="Design name">'
            + '<button type="button" class="se-chip" id="sdSizeChip"><i class="bx ' + esc(size.icon) + '"></i> ' + esc(size.label) + ' · ' + size.width + '×' + size.height + '</button>'
            + '<label class="sd-brand-pick" title="Company">' + brandIcon(brandById(st.doc.brandId), 'sd-brand-ic') + '<select id="sdBrand">' + brandList.map((b) => '<option value="' + b.id + '"' + (Number(b.id) === Number(st.doc.brandId) ? ' selected' : '') + '>' + esc(b.name) + '</option>').join('') + '</select></label>'
            + '<div class="se-grow"></div>'
            + '<span id="sdSave" class="se-save is-saved"><i class="bx bx-check-circle"></i> Saved</span>'
            + '<button type="button" class="se-icon" id="sdUndo" title="Undo (Ctrl+Z)"><i class="bx bx-undo"></i></button>'
            + '<button type="button" class="se-icon" id="sdRedo" title="Redo (Ctrl+Shift+Z)"><i class="bx bx-redo"></i></button>'
            + '<div class="dropdown"><button type="button" class="btn btn-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown"><i class="bx bx-export me-1"></i>Export</button>'
            + '<ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="#" data-export="jpg"><i class="bx bx-image me-2"></i>JPG (for Instagram & every platform)</a></li>'
            + '<li><a class="dropdown-item" href="#" data-export="png"><i class="bx bx-image-alt me-2"></i>PNG (sharpest)</a></li></ul></div>'
            + '</div>')
            + '<div class="se-body">'
            + '<aside class="se-left"><nav class="se-tabs">'
            + [['templates', 'bx-grid-alt', 'Templates'], ['text', 'bx-text', 'Text'], ['elements', 'bx-shape-square', 'Elements'], ['photos', 'bx-image', 'Photos'], ['brand', 'bx-palette', 'Brand'], ['ai', 'bx-bot', 'AI']]
                .map(([k, i, l]) => '<button type="button" data-tab="' + k + '"><i class="bx ' + i + '"></i><span>' + l + '</span></button>').join('')
            + '</nav><div class="se-panel" id="sdPanel"></div></aside>'
            + '<section class="se-center"><div class="se-stage" id="sdStage"><div class="se-canvas-box" id="sdBox"><canvas id="sdCanvas"></canvas><div class="se-handles" id="sdHandles"></div></div></div>'
            + '<div class="se-transport"><span class="se-timecode" id="sdInfo"></span><div class="se-grow"></div><span class="text-white-50 small me-2">Drag to move · corners resize · double-click a photo to crop · <kbd>Del</kbd> delete · <kbd>Ctrl D</kbd> copy</span></div></section>'
            + '<aside class="se-right" id="sdInspector"></aside>'
            + '</div>';
    }

    function wire() {
        canvas = document.getElementById('sdCanvas');
        ctx = canvas.getContext('2d');
        const name = document.getElementById('sdName');
        if (name) name.onchange = (e) => {
            st.project.name = e.target.value.trim() || 'Untitled design';
            markDirty();
        };
        const brandPick = document.getElementById('sdBrand');
        if (brandPick) brandPick.onchange = (e) => setBrand(Number(e.target.value));
        const sizeChip = document.getElementById('sdSizeChip');
        if (sizeChip) sizeChip.onclick = () => showTab('templates', true);
        document.getElementById('sdUndo').onclick = undo;
        document.getElementById('sdRedo').onclick = redo;
        root.querySelectorAll('[data-tab]').forEach((b) => (b.onclick = () => showTab(b.getAttribute('data-tab'))));
        root.querySelectorAll('[data-export]').forEach((a) => a.addEventListener('click', (e) => {
            e.preventDefault();
            exportImage(a.getAttribute('data-export'));
        }));
        initPointer();
        initKeys();
        new ResizeObserver(fit).observe(document.getElementById('sdStage'));
        D.onImage = () => (needRender = true);
        D.fontsFor(st.doc).then(() => (needRender = true));
        requestAnimationFrame(loop);
    }

    function loop() {
        if (needRender) {
            needRender = false;
            if (canvas.width !== st.doc.width || canvas.height !== st.doc.height) {
                canvas.width = st.doc.width;
                canvas.height = st.doc.height;
                fit();
            }
            if (st.crop && !cropTarget()) endCrop();
            D.render(ctx, st.doc, { bounds, placed, editing: true });
            if (st.crop) drawCropGhost();
            renderHandles();
        }
        requestAnimationFrame(loop);
    }
    const render = () => (needRender = true);

    function fit() {
        const stage = document.getElementById('sdStage');
        const box = document.getElementById('sdBox');
        if (!stage || !box) return;
        const s = Math.min((stage.clientWidth - 48) / st.doc.width, (stage.clientHeight - 48) / st.doc.height);
        st.scale = Math.max(0.05, s);
        box.style.width = Math.round(st.doc.width * st.scale) + 'px';
        box.style.height = Math.round(st.doc.height * st.scale) + 'px';
        const info = document.getElementById('sdInfo');
        if (info) info.textContent = st.doc.width + '×' + st.doc.height + ' · ' + Math.round(st.scale * 100) + '%';
        renderHandles();
    }

    // ------------------------------------------------------------------
    // Changes, undo, saving
    // ------------------------------------------------------------------

    let snapshot = null;
    function begin() {
        if (snapshot === null) snapshot = JSON.stringify(st.doc);
    }
    function commit(opts) {
        opts = opts || {};
        if (snapshot !== null && snapshot !== JSON.stringify(st.doc)) {
            st.undo.push(snapshot);
            if (st.undo.length > 100) st.undo.shift();
            st.redo = [];
            markDirty();
        }
        snapshot = null;
        render();
        if (opts.inspector !== false) renderInspector();
        renderLayers();
        renderUndo();
    }
    function change(fn, opts) {
        begin();
        fn();
        commit(opts);
    }
    function undo() {
        if (!st.undo.length) return;
        st.redo.push(JSON.stringify(st.doc));
        st.doc = JSON.parse(st.undo.pop());
        afterRestore();
    }
    function redo() {
        if (!st.redo.length) return;
        st.undo.push(JSON.stringify(st.doc));
        st.doc = JSON.parse(st.redo.pop());
        afterRestore();
    }
    function afterRestore() {
        if (st.sel && !layer(st.sel)) st.sel = null;
        if (st.crop && !cropTarget()) endCrop(true);
        const brandPick = document.getElementById('sdBrand');
        if (brandPick) brandPick.value = st.doc.brandId;
        paintBrandIcon();
        markDirty();
        render();
        renderInspector();
        renderLayers();
        renderUndo();
    }
    function renderUndo() {
        document.getElementById('sdUndo').disabled = !st.undo.length;
        document.getElementById('sdRedo').disabled = !st.redo.length;
    }

    let saveTimer = null;
    function markDirty() {
        st.dirty = true;
        clearTimeout(saveTimer);
        if (EMBED) {
            saveTimer = setTimeout(save, 250);
            return;
        }
        saveState('unsaved');
        saveTimer = setTimeout(save, 1500);
    }
    function saveState(s, text) {
        const el = document.getElementById('sdSave');
        if (!el) return;
        const map = { unsaved: ['bx-pencil', 'Unsaved changes'], saving: ['bx-loader-alt bx-spin', 'Saving…'], saved: ['bx-check-circle', 'Saved'], error: ['bx-error-circle', text || 'Not saved'] };
        el.className = 'se-save is-' + s;
        el.innerHTML = '<i class="bx ' + map[s][0] + '"></i> ' + esc(map[s][1]);
    }
    function thumbData() {
        try {
            let c = canvas;
            if (st.crop) {
                // not with the faint cut-off part of crop mode
                c = document.createElement('canvas');
                c.width = canvas.width;
                c.height = canvas.height;
                D.render(c.getContext('2d'), st.doc, { editing: true });
            }
            return Studio.snapshot(c, c.width, c.height, 480);
        } catch (e) {
            return null;
        }
    }
    async function save(force) {
        clearTimeout(saveTimer);
        if (EMBED) {
            // the maker keeps it (in the browser, with the rest of the post)
            if ((st.dirty || force) && bridge && bridge.change) bridge.change(JSON.parse(JSON.stringify(st.doc)));
            st.dirty = false;
            return;
        }
        if (st.saving) {
            saveTimer = setTimeout(save, 700);
            return;
        }
        if (!st.dirty && !force) return;
        st.saving = true;
        saveState('saving');
        const json = JSON.stringify(st.doc);
        try {
            await Studio.api('POST', C.routes.designSave, {
                id: st.project.id, name: st.project.name, sizeKey: st.doc.sizeKey, brandId: st.doc.brandId, themeId: st.doc.themeId || null,
                doc: json, thumb: (force || Date.now() - st.savedAt > 30000) ? thumbData() : null,
            });
            st.savedAt = Date.now();
            if (JSON.stringify(st.doc) === json) st.dirty = false;
            saveState(st.dirty ? 'unsaved' : 'saved');
            if (st.dirty) saveTimer = setTimeout(save, 1500);
        } catch (e) {
            saveState('error', 'Not saved: ' + e.message);
            saveTimer = setTimeout(save, 8000);
        } finally {
            st.saving = false;
        }
    }
    window.addEventListener('beforeunload', (e) => {
        if (st.dirty) {
            save(true);
            if (EMBED) return;
            e.preventDefault();
            e.returnValue = '';
        }
    });

    // ------------------------------------------------------------------
    // Model helpers
    // ------------------------------------------------------------------

    const layer = (id) => st.doc.layers.find((L) => L.id === id);
    const selected = () => (st.sel ? layer(st.sel) : null);

    function select(id) {
        if (st.crop && st.crop !== id) endCrop(true);
        st.sel = id;
        render();
        renderInspector();
        renderLayers();
    }

    function add(L) {
        change(() => st.doc.layers.push(L));
        select(L.id);
    }

    function setBrand(id) {
        const b = brandList.find((x) => Number(x.id) === Number(id));
        change(() => {
            st.doc.brandId = id;
            st.doc.themeId = b ? b.themeId : null;
        });
        const pick = document.getElementById('sdBrand');
        if (pick) pick.value = String(id);
        paintBrandIcon();
        D.fontsFor(st.doc).then(render);
        if (st.tab === 'templates' || st.tab === 'brand') showTab(st.tab);
        Studio.toast('success', 'Now in ' + (b ? b.name : 'the company') + '\'s colours, fonts and logo.');
    }

    function setSize(key) {
        const s = sizeOf(key);
        change(() => {
            st.doc.sizeKey = key;
            st.doc.width = s.width;
            st.doc.height = s.height;
        });
        st.project.sizeKey = key;
        const chip = document.getElementById('sdSizeChip');
        chip.innerHTML = '<i class="bx ' + esc(s.icon) + '"></i> ' + esc(s.label) + ' · ' + s.width + '×' + s.height;
        render();
        showTab('templates', true);
    }

    function applyTemplate(key) {
        change(() => {
            const fresh = D.fromTemplate(key, st.doc.width, st.doc.height, st.doc);
            fresh.brandId = st.doc.brandId;
            fresh.themeId = st.doc.themeId;
            fresh.sizeKey = st.doc.sizeKey;
            st.doc = fresh;
            st.sel = null;
        });
        D.fontsFor(st.doc).then(render);
    }

    // ------------------------------------------------------------------
    // Panels
    // ------------------------------------------------------------------

    function showTab(tab, sizes) {
        st.tab = tab;
        root.querySelectorAll('.se-tabs button').forEach((b) => b.classList.toggle('is-on', b.getAttribute('data-tab') === tab));
        const panel = document.getElementById('sdPanel');
        ({ templates: panelTemplates, text: panelText, elements: panelElements, photos: panelPhotos, brand: panelBrand, ai: panelAi })[tab](panel, sizes);
    }

    function panelTemplates(panel, focusSizes) {
        panel.innerHTML = '<div class="se-ph"><h6>Templates</h6></div>'
            + '<p class="se-hint mb-2">In this company\'s look. Picking one keeps the words and photos you already wrote.</p>'
            + '<div id="sdTpls"></div>'
            + (EMBED ? '' : '<div class="se-box mt-3" id="sdSizes"><label class="se-lab">Size</label><div class="sd-size-list">' + Object.entries(C.sizes).map(([k, s]) => '<button type="button" data-size="' + k + '" class="' + (k === st.doc.sizeKey ? 'is-on' : '') + '"><i class="bx ' + esc(s.icon) + '"></i> ' + esc(s.label) + ' <small>' + s.width + '×' + s.height + '</small></button>').join('') + '</div>'
            + '<p class="se-hint">After a size change, pick the template again to lay it out for the new shape.</p></div>');
        gallery(panel.querySelector('#sdTpls'), {
            selected: st.doc.template, group: st.galGroup, size: { width: st.doc.width, height: st.doc.height }, width: 130, small: true,
            onGroup: (g) => (st.galGroup = g),
            onPick: (k) => applyTemplate(k),
            docFor: (k) => {
                const doc = D.fromTemplate(k, st.doc.width, st.doc.height, st.doc);
                doc.brandId = st.doc.brandId;
                doc.themeId = st.doc.themeId;
                return doc;
            },
        });
        panel.querySelectorAll('[data-size]').forEach((b) => (b.onclick = () => setSize(b.getAttribute('data-size'))));
        if (focusSizes && document.getElementById('sdSizes')) document.getElementById('sdSizes').scrollIntoView({ block: 'nearest' });
    }

    function panelText(panel) {
        const presets = [
            ['Headline', { text: 'Your *headline* here', size: 96, weight: 900, font: 'heading', lh: 1.06, role: 'headline' }],
            ['Sub-line', { text: 'A short line that says more', size: 40, weight: 500, font: 'body', color: 'k.muted', lh: 1.3 }],
            ['Body text', { text: 'A few sentences of text. Keep it short: people read posts at a glance.', size: 34, weight: 400, font: 'body', lh: 1.4 }],
            ['Brand label', { kind: 'label', text: 'NEW', size: 27, w: 0.6 }],
            ['Brand button', { kind: 'button', text: 'Learn more →', size: 34, w: 0.6 }],
            ['Number badge', { kind: 'badge', text: '1', size: 30, w: 0.1 }],
            ['Website', { text: '{website}', size: 28, weight: 600, font: 'body', color: 'k.muted', hl: '' }],
            ['Hashtags', { text: '{hashtags}', size: 28, weight: 600, font: 'body', color: 'k.hl', hl: '' }],
            ['Outlined title', { text: 'BIG NEWS', size: 120, weight: 900, font: 'heading', color: 'white', stroke: { w: 14, color: 'stroke' }, upper: true }],
        ];
        const cards = [['trivia', 'Trivia card'], ['title', 'Theme title'], ['lower', 'Lower third'], ['bubble', 'Speech bubble'], ['caption', 'Caption']];
        panel.innerHTML = '<div class="se-ph"><h6>Text</h6></div>'
            + '<div class="sd-text-list">' + presets.map(([l], i) => '<button type="button" data-tp="' + i + '" class="sd-tp-' + i + '">' + esc(l) + '</button>').join('') + '</div>'
            + '<label class="se-lab mt-3">Brand cards (from the video editor\'s themes)</label><div class="sd-text-list">' + cards.map(([k, l]) => '<button type="button" data-card="' + k + '">' + esc(l) + '</button>').join('') + '</div>'
            + '<p class="se-hint mt-2"><b>{brand}</b>, <b>{website}</b> and <b>{hashtags}</b> fill in from the company. Put <b>*stars*</b> around a word to highlight it.</p>';
        panel.querySelectorAll('[data-tp]').forEach((b) => (b.onclick = () => {
            const p = presets[Number(b.getAttribute('data-tp'))][1];
            add(Object.assign({ id: Studio.uid('l'), type: 'text', name: presets[Number(b.getAttribute('data-tp'))][0], x: 0.08, y: 0.4, w: 0.84, color: 'k.ink', hl: 'k.hl', align: 'left' }, p));
        }));
        panel.querySelectorAll('[data-card]').forEach((b) => (b.onclick = () => {
            const v = b.getAttribute('data-card');
            add({ id: Studio.uid('l'), type: 'card', name: b.textContent, variant: v, x: 0.08, y: 0.35, w: 0.84, size: 1, label: v === 'lower' ? '{brand}' : v === 'trivia' ? '' : '', body: v === 'lower' ? 'Title or role' : 'Your words here, *highlight* one', answer: '' });
        }));
    }

    function panelElements(panel) {
        const W = st.doc.width, H = st.doc.height;
        const sq = (w) => w * W / H;
        const items = [
            ['Brand card', 'bx-card', { shape: 'panel', w: 0.6, h: 0.3 }],
            ['Rectangle', 'bx-square', { shape: 'rect', w: 0.5, h: 0.25, fill: 'k.btn' }],
            ['Circle', 'bx-circle', { shape: 'ellipse', w: 0.3, h: sq(0.3), fill: 'k.hl' }],
            ['Ring', 'bx-radio-circle', { shape: 'ring', w: 0.3, h: sq(0.3), fill: 'k.hl', stroke: { w: 16 } }],
            ['Pill', 'bx-minus', { shape: 'pill', w: 0.5, h: 0.08, fill: 'k.hl' }],
            ['Line', 'bx-minus', { shape: 'line', w: 0.4, h: 0.008, fill: 'k.hl' }],
            ['Triangle', 'bx-up-arrow', { shape: 'triangle', w: 0.25, h: sq(0.22), fill: 'k.hl' }],
            ['Star', 'bx-star', { shape: 'star', w: 0.22, h: sq(0.22), fill: 'k.hl' }],
            ['Sparkle', 'bx-star', { shape: 'sparkle', w: 0.12, h: sq(0.12), fill: 'k.hl' }],
            ['Burst', 'bx-sun', { shape: 'burst', w: 0.4, h: sq(0.4), fill: 'k.btn', kitOutline: true }],
            ['Arrow', 'bx-right-arrow-alt', { shape: 'arrow', w: 0.3, h: sq(0.3) * 0.55, fill: 'k.hl', kitOutline: true }],
            ['Heart', 'bx-heart', { shape: 'heart', w: 0.2, h: sq(0.2), fill: 'k.hl', kitOutline: true }],
            ['Ticket', 'bx-purchase-tag', { shape: 'ticket', w: 0.6, h: sq(0.6) * 0.38, fill: 'k.btn', kitOutline: true, shadow: true }],
            ['Speech bubble', 'bx-message-rounded', { shape: 'bubble', w: 0.5, h: sq(0.5) * 0.45, fill: 'white', tail: 'bl', shadow: true }],
            ['Blob', 'bx-shape-polygon', { shape: 'blob', w: 0.5, h: sq(0.5), fill: 'k.hl@0.25' }],
            ['Gradient band', 'bx-carousel', { shape: 'rect', w: 1, h: 0.3, fill: 'black@0', fill2: 'black@0.75', angle: 90, x: 0, y: 0.7 }],
        ];
        const now = new Date();
        const blocks = [
            ['Bar chart', 'bx-bar-chart-alt-2', { type: 'chart', name: 'Bar chart', chart: 'bar', data: [['First', 80], ['Second', 60], ['Third', 40]], w: 0.84, h: 0.36 }],
            ['Line chart', 'bx-line-chart', { type: 'chart', name: 'Line chart', chart: 'line', data: [['Jan', 20], ['Feb', 35], ['Mar', 30], ['Apr', 55], ['May', 70]], w: 0.84, h: 0.4 }],
            ['Donut', 'bx-doughnut-chart', { type: 'chart', name: 'Donut chart', chart: 'donut', suffix: '%', data: [['One', 50], ['Two', 30], ['Three', 20]], w: 0.84, h: 0.4 }],
            ['Progress', 'bx-slider-alt', { type: 'chart', name: 'Progress bars', chart: 'progress', suffix: '%', data: [['Goal one', 80], ['Goal two', 55]], w: 0.84, h: 0.3 }],
            ['Table', 'bx-table', { type: 'table', name: 'Table', rows: [['Item', 'Price'], ['First', '₱199'], ['Second', '₱299'], ['Third', '₱399']], header: true, w: 0.84 }],
            ['List', 'bx-list-ol', { type: 'list', name: 'List', items: ['The first point', 'The second point', 'The third point'], marker: 'number', style: 'plain', w: 0.84 }],
            ['Checklist', 'bx-list-check', { type: 'list', name: 'Checklist', items: ['Done one', 'Done two', 'Done three'], marker: 'check', style: 'card', w: 0.84 }],
            ['Calendar', 'bx-calendar', { type: 'calendar', name: 'Calendar', year: now.getFullYear(), month: now.getMonth() + 1, marks: String(now.getDate()), w: 0.6 }],
        ];
        const stickers = ['🌱', '🌾', '🍚', '🔥', '⭐', '✅', '💡', '🎮', '🏆', '🎖️', '📈', '🚀', '👉', '❤️', '🎉', '📌'];
        panel.innerHTML = '<div class="se-ph"><h6>Elements</h6></div>'
            + '<div class="sd-el-grid">' + items.map(([l, i], n) => '<button type="button" data-el="' + n + '"><i class="bx ' + i + '"></i><span>' + l + '</span></button>').join('') + '</div>'
            + '<label class="se-lab mt-3">Charts, tables and lists</label><div class="sd-el-grid">' + blocks.map(([l, i], n) => '<button type="button" data-blk="' + n + '"><i class="bx ' + i + '"></i><span>' + l + '</span></button>').join('') + '</div>'
            + '<label class="se-lab mt-3">Brand decoration</label><button type="button" class="btn btn-sm btn-outline-light w-100" data-deco="1"><i class="bx bx-star me-1"></i>Glows, sparkles or a trail, in the brand look</button>'
            + '<label class="se-lab mt-3">Celebration art</label><div class="sd-el-grid">' + (D.MOTIFS || []).map(([v, l]) => '<button type="button" data-motif="' + v + '"><i class="bx bx-party"></i><span>' + esc(l.replace(/ \(.*\)$/, '')) + '</span></button>').join('') + '</div>'
            + '<label class="se-lab mt-3">Logo</label><div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-logo="auto">Logo + name</button><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-logo="0">Colour</button><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-logo="1">White</button></div>'
            + '<label class="se-lab mt-3">Stickers</label><div class="se-emojis">' + stickers.map((e) => '<button type="button" data-st="' + e + '">' + e + '</button>').join('') + '</div>';
        panel.querySelectorAll('[data-el]').forEach((b) => (b.onclick = () => {
            const [name, , p] = items[Number(b.getAttribute('data-el'))];
            add(Object.assign({ id: Studio.uid('l'), type: 'shape', name, x: 0.25, y: 0.35 }, p));
        }));
        panel.querySelectorAll('[data-logo]').forEach((b) => (b.onclick = () => {
            const v = b.getAttribute('data-logo');
            add(v === 'auto' ? { id: Studio.uid('l'), type: 'logo', name: 'Logo', x: 0.35, y: 0.08, w: 0.3, white: 'auto', lockup: true } : { id: Studio.uid('l'), type: 'logo', name: 'Logo', x: 0.4, y: 0.08, w: 0.2, white: v === '1' });
        }));
        panel.querySelector('[data-deco]').onclick = () => add({ id: Studio.uid('l'), type: 'deco', name: 'Brand decoration', deco: 'auto', x: 0.55, y: 0.05, w: 0.4, h: sq(0.4) });
        panel.querySelectorAll('[data-blk]').forEach((b) => (b.onclick = () => {
            const [, , p] = blocks[Number(b.getAttribute('data-blk'))];
            add(Object.assign({ id: Studio.uid('l'), x: 0.08, y: 0.3, size: p.type === 'list' ? 38 : 30, card: p.type !== 'list' }, JSON.parse(JSON.stringify(p))));
        }));
        panel.querySelectorAll('[data-motif]').forEach((b) => (b.onclick = () => {
            const kind = b.getAttribute('data-motif');
            const wide = kind === 'banderitas' || kind === 'lights' || kind === 'confetti' || kind === 'ribbons';
            add({ id: Studio.uid('l'), type: 'deco', name: (D.MOTIFS.find((m) => m[0] === kind) || [0, kind])[1], deco: kind, x: wide ? 0 : 0.3, y: 0.02, w: wide ? 1 : 0.4, h: wide ? 0.22 : sq(0.4) });
        }));
        panel.querySelectorAll('[data-st]').forEach((b) => (b.onclick = () => add({ id: Studio.uid('l'), type: 'text', name: 'Sticker', text: b.getAttribute('data-st'), x: 0.42, y: 0.42, w: 0.2, size: 140, align: 'center', font: 'body', color: 'white' })));
    }

    function panelPhotos(panel) {
        const list = Array.from(D.photos.values()).sort((a, b) => b.id - a.id);
        const target = st.replaceTarget && layer(st.replaceTarget);
        panel.innerHTML = '<div class="se-ph"><h6>Photos</h6><label class="btn btn-sm btn-primary mb-0"><i class="bx bx-upload me-1"></i>Upload<input type="file" id="sdUp" accept="image/*" multiple hidden></label></div>'
            + (target ? '<div class="alert alert-info py-1 px-2 small text-dark">Pick the photo for the selected box. <a href="#" id="sdCancelReplace">Cancel</a></div>' : '<p class="se-hint mb-2">Click a photo to add it, or use it as the background.</p>')
            + '<div id="sdUpList"></div>'
            + '<div class="se-grid">' + (list.length ? list.map((m) => '<div class="se-card" data-ph="' + m.id + '"><div class="pic"><img src="' + esc(m.thumb || m.url) + '" alt="" loading="lazy"></div><div class="nm">' + esc(m.name) + '</div>'
                + '<div class="acts" style="opacity:1"><button type="button" data-phadd="' + m.id + '" title="' + (target ? 'Use in the box' : 'Add as a photo') + '"><i class="bx ' + (target ? 'bx-check' : 'bx-plus') + '"></i></button><button type="button" data-phbg="' + m.id + '" title="Use as the background"><i class="bx bx-landscape"></i></button></div></div>').join('')
                : '<div class="se-empty"><i class="bx bx-image"></i>No photos yet. Upload one, or make one with AI.</div>') + '</div>';
        const cancel = panel.querySelector('#sdCancelReplace');
        if (cancel) cancel.onclick = (e) => {
            e.preventDefault();
            st.replaceTarget = null;
            panelPhotos(panel);
        };
        panel.querySelectorAll('[data-phadd]').forEach((b) => (b.onclick = () => usePhoto(Number(b.getAttribute('data-phadd')), false)));
        panel.querySelectorAll('[data-phbg]').forEach((b) => (b.onclick = () => usePhoto(Number(b.getAttribute('data-phbg')), true)));
        panel.querySelector('#sdUp').onchange = async (e) => {
            const box = panel.querySelector('#sdUpList');
            for (const file of Array.from(e.target.files)) {
                const row = document.createElement('div');
                row.className = 'se-up';
                row.innerHTML = '<div class="nm">' + esc(file.name) + '</div><div class="bar"><i></i></div>';
                box.appendChild(row);
                try {
                    const m = await Studio.upload(file, { name: file.name, source: 'upload', kind: 'image', projectId: st.project.id }, (f) => (row.querySelector('i').style.width = Math.round(f * 100) + '%'));
                    D.addPhoto(m);
                    row.remove();
                } catch (err) {
                    row.innerHTML = '<div class="err">' + esc(err.message) + '</div>';
                }
            }
            panelPhotos(panel);
        };
    }

    function usePhoto(id, asBackground) {
        const target = st.replaceTarget && layer(st.replaceTarget);
        if (asBackground) {
            change(() => {
                st.doc.bg.mediaId = id;
                uncrop(st.doc.bg); // a new photo starts whole, in the middle
                if (!st.doc.bg.tint) {
                    st.doc.bg.tint = 'black';
                    st.doc.bg.tintAlpha = 0.25;
                }
            });
        } else if (target) {
            change(() => {
                target.mediaId = id;
                uncrop(target);
            });
            st.replaceTarget = null;
            select(target.id);
        } else {
            const m = D.photos.get(id);
            const ratio = m && m.width && m.height ? m.height / m.width : 0.75;
            const w = 0.5;
            add({ id: Studio.uid('l'), type: 'image', name: 'Photo', mediaId: id, x: 0.25, y: 0.25, w, h: Math.min(0.9, w * ratio * st.doc.width / st.doc.height), fit: 'cover', radius: 24 });
        }
        showTab('photos');
    }

    function panelBrand(panel) {
        const theme = D.themeOf(st.doc);
        panel.innerHTML = '<div class="se-ph"><h6>Company look</h6></div>'
            // in the post maker the company is already picked: its post, its look
            + (EMBED ? '<p class="se-hint">' + esc((brandById(st.doc.brandId) || {}).name || 'The company') + '\'s look. The company was picked in the post maker\'s first step.</p><div hidden>' : '')
            + '<div class="sd-brands vertical">' + brandList.map((b) => {
                const t = C.themes.find((x) => Number(x.id) === Number(b.themeId)) || C.themes[0];
                return '<button type="button" data-brand="' + b.id + '" class="' + (Number(b.id) === Number(st.doc.brandId) ? 'is-on' : '') + '">'
                    + brandIcon(b, 'sw')
                    + '<span><b>' + esc(b.name) + '</b><small>' + esc(t.headingFont) + ' · ' + esc(t.bodyFont) + '</small></span></button>';
            }).join('') + '</div>' + (EMBED ? '</div>' : '')
            + '<label class="se-lab mt-3">Colours (click to colour the selected item)</label><div class="sd-swatches">' + TOKENS.map(([k, l]) => '<button type="button" data-sw="' + k + '" title="' + esc(l) + '" style="background:' + esc(D.color(st.doc, k)) + '"></button>').join('') + '</div>'
            + '<p class="se-hint mt-3">Colours, fonts, the logo and the trivia label come from <a href="' + esc(C.routes.settings) + '#themes">Studio &gt; Settings &gt; Text themes</a> and the company\'s logo (Settings &gt; Companies).</p>'
            + '<div class="se-facts"><div><span>Headings</span><b style="font-family:\'' + esc(theme.headingFont) + '\'">' + esc(theme.headingFont) + '</b></div><div><span>Text</span><b style="font-family:\'' + esc(theme.bodyFont) + '\'">' + esc(theme.bodyFont) + '</b></div></div>';
        panel.querySelectorAll('[data-brand]').forEach((b) => (b.onclick = () => {
            if (document.getElementById('sdBrand')) document.getElementById('sdBrand').value = b.getAttribute('data-brand');
            setBrand(Number(b.getAttribute('data-brand')));
        }));
        panel.querySelectorAll('[data-sw]').forEach((b) => (b.onclick = () => {
            const L = selected();
            const tok = b.getAttribute('data-sw');
            if (!L) {
                change(() => {
                    st.doc.bg.fill = tok;
                    delete st.doc.bg.fill2;
                });
                return;
            }
            change(() => {
                if (L.type === 'text') L.color = tok;
                else if (L.type === 'shape') L.fill = tok;
            });
        }));
    }

    function panelAi(panel) {
        const brand = brandList.find((b) => Number(b.id) === Number(st.doc.brandId));
        panel.innerHTML = '<div class="se-ph"><h6>AI help</h6></div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-text"></i> Write the words</label>'
            + (C.ai.text ? '<textarea class="form-control form-control-sm" id="sdAiTopic" rows="3" placeholder="What is the post about? e.g. Our new season planner launches Dec 12, free for 30 days"></textarea>'
                + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="sdAiWrite"><i class="bx bx-magic-wand me-1"></i>Write it for ' + esc(brand ? brand.name : 'the brand') + '</button>'
                : '<p class="se-hint">Add a Claude, OpenAI or Gemini key in <a href="' + esc(C.routes.settings) + '#ai">Settings</a>.</p>')
            + '</div>'
            + '<div class="se-box"><label class="se-lab"><i class="bx bx-image"></i> Make a background photo</label>'
            + (C.ai.image.length ? '<textarea class="form-control form-control-sm" id="sdAiPrompt" rows="3" placeholder="e.g. Golden rice field at sunrise, soft light, no people"></textarea>'
                + '<select class="form-select form-select-sm mt-2" id="sdAiModel">' + C.ai.image.map((m) => '<option value="' + esc(m.provider + '|' + m.model) + '">' + esc(m.label) + '</option>').join('') + '</select>'
                + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="sdAiImg"><i class="bx bx-image-add me-1"></i>Make it</button><div id="sdAiImgState" class="se-hint mt-2"></div>'
                : '<p class="se-hint">Add an OpenAI or Gemini key in <a href="' + esc(C.routes.settings) + '#ai">Settings</a>.</p>')
            + '</div>';
        const w = panel.querySelector('#sdAiWrite');
        if (w) w.onclick = async () => {
            const topic = panel.querySelector('#sdAiTopic').value.trim();
            if (topic.length < 3) return panel.querySelector('#sdAiTopic').focus();
            w.disabled = true;
            w.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i>Writing…';
            try {
                const res = await Studio.api('POST', C.routes.aiText, { kind: 'post', topic, brandId: st.doc.brandId, template: ((D.TEMPLATES[st.doc.template] || {}).ai || (D.TEMPLATES[st.doc.template] || {}).label || '').slice(0, 200) });
                change(() => D.applyWords(st.doc, res.data.words));
                Studio.toast('success', 'The words are in. Change anything you like.');
            } catch (e) {
                Studio.toast('error', e.message);
            } finally {
                w.disabled = false;
                w.innerHTML = '<i class="bx bx-magic-wand me-1"></i>Write it for ' + esc(brand ? brand.name : 'the brand');
            }
        };
        const im = panel.querySelector('#sdAiImg');
        if (im) im.onclick = async () => {
            const prompt = panel.querySelector('#sdAiPrompt').value.trim();
            if (prompt.length < 5) return panel.querySelector('#sdAiPrompt').focus();
            const [provider, model] = panel.querySelector('#sdAiModel').value.split('|');
            const state = panel.querySelector('#sdAiImgState');
            im.disabled = true;
            state.innerHTML = '<i class="bx bx-loader-alt bx-spin"></i> Making the photo (10–60 seconds)…';
            try {
                const job = (await Studio.api('POST', C.routes.aiStart, { kind: 'image', provider, model, prompt, width: st.doc.width, height: st.doc.height, projectId: st.project.id })).data;
                Studio.api('POST', C.routes.aiRun, { id: job.id }).catch(() => null);
                for (let i = 0; i < 100; i++) {
                    await Studio.sleep(i < 10 ? 3000 : 6000);
                    const s = (await Studio.get(C.routes.aiStatus, { id: job.id })).data;
                    if (s.status === 'done' && s.media) {
                        D.addPhoto(s.media);
                        const photoBox = st.doc.layers.find((L) => L.type === 'image');
                        if (photoBox) change(() => (photoBox.mediaId = s.media.id));
                        else usePhoto(s.media.id, true);
                        state.innerHTML = '<i class="bx bx-check-circle text-success"></i> Done. It is also in your library.';
                        break;
                    }
                    if (s.status === 'failed') {
                        state.innerHTML = '<span class="text-danger">' + esc(s.error || 'The AI could not make it.') + '</span>';
                        break;
                    }
                }
            } catch (e) {
                state.innerHTML = '<span class="text-danger">' + esc(e.message) + '</span>';
            } finally {
                im.disabled = false;
            }
        };
    }

    // ------------------------------------------------------------------
    // Inspector and layers
    // ------------------------------------------------------------------

    function swatchRow(path, current, allowNone) {
        return '<div class="sd-swatches small" data-swpath="' + path + '">'
            + (allowNone ? '<button type="button" data-v="" title="None" class="none' + (!current ? ' is-on' : '') + '"><i class="bx bx-block"></i></button>' : '')
            + TOKENS.map(([k, l]) => '<button type="button" data-v="' + k + '" title="' + esc(l) + '" class="' + (String(current || '').split('@')[0] === k ? 'is-on' : '') + '" style="background:' + esc(D.color(st.doc, k)) + '"></button>').join('')
            + '<input type="color" title="Any colour" value="' + esc(/^#[0-9a-f]{6}$/i.test(String(current)) ? current : '#ffffff') + '"></div>';
    }
    function rng(label, path, min, max, step, value, fmt) {
        return '<div class="se-field"><label>' + label + '<output>' + (fmt ? fmt(value) : value) + '</output></label><input type="range" data-path="' + path + '" min="' + min + '" max="' + max + '" step="' + step + '" value="' + value + '"' + (fmt ? ' data-fmt="1"' : '') + '></div>';
    }
    const pct = (v) => Math.round(v * 100) + '%';
    const times = (v) => Number(v).toFixed(2) + '×';
    function get(o, p) {
        return p.split('.').reduce((a, k) => (a === undefined || a === null ? undefined : a[k]), o);
    }
    function set(o, p, v) {
        const ks = p.split('.');
        let a = o;
        for (let i = 0; i < ks.length - 1; i++) {
            if (typeof a[ks[i]] !== 'object' || a[ks[i]] === null) a[ks[i]] = {};
            a = a[ks[i]];
        }
        a[ks[ks.length - 1]] = v;
    }

    /** The photo in its frame (t: an image layer or the background): crop mode, zoom, which part shows. */
    function cropFields(t, key) {
        const on = st.crop === key, pre = key === 'bg' ? 'bg.' : '';
        return '<div class="se-field"><label>Photo in its frame</label><div class="d-flex gap-2">'
            + '<button type="button" class="btn btn-sm ' + (on ? 'btn-warning' : 'btn-outline-light') + ' flex-fill" data-act="' + (on ? 'cropdone' : key === 'bg' ? 'bgcrop' : 'crop') + '"><i class="bx ' + (on ? 'bx-check' : 'bx-crop') + ' me-1"></i>' + (on ? 'Done' : 'Move / crop the photo') + '</button>'
            + '<button type="button" class="btn btn-sm btn-outline-light" data-act="' + (key === 'bg' ? 'bgcropreset' : 'cropreset') + '" title="The whole photo again, in the middle"><i class="bx bx-reset"></i></button></div></div>'
            + rng('Zoom', pre + 'zoom', 1, 4, 0.01, Number(t.zoom) > 1 ? Number(t.zoom) : 1, times)
            + rng('Left ↔ right', pre + 'panX', 0, 1, 0.01, D.share(t.panX), pct)
            + rng('Up ↕ down', pre + 'panY', 0, 1, 0.01, D.share(t.panY), pct)
            + '<p class="se-hint">' + (on ? 'Drag the photo to pick what shows; scroll to zoom.' + (key === 'bg' ? '' : ' The faint part is cut off.') + ' <kbd>Enter</kbd> when done.'
                : 'Or double-click the photo' + (key === 'bg' ? ' (where nothing else is)' : '') + ', then drag it. Zoom in to crop more.') + '</p>';
    }

    function renderInspector() {
        const box = document.getElementById('sdInspector');
        if (!box) return;
        const L = selected();
        let html = '';
        if (!L) {
            const bg = st.doc.bg;
            html = '<div class="se-ins-head"><i class="bx bx-landscape"></i><b>Background</b></div><div class="se-sec-b pt-2">'
                + '<label class="se-check"><input type="checkbox" data-bool="bg.kit"' + (bg.kit ? ' checked' : '') + '> Brand page</label><p class="se-hint mt-0">The background of the company\'s own website.</p>'
                + '<div class="se-field"><label>Colour</label>' + swatchRow('bg.fill', bg.fill) + '</div>'
                + '<label class="se-check"><input type="checkbox" data-bool="bg.grad"' + (bg.fill2 ? ' checked' : '') + '> Gradient</label>'
                + (bg.fill2 ? '<div class="se-field"><label>Second colour</label>' + swatchRow('bg.fill2', bg.fill2) + '</div>' + rng('Direction', 'bg.angle', 0, 360, 5, bg.angle === undefined ? 135 : bg.angle, (v) => v + '°') : '')
                + '<div class="se-field"><label>Photo</label>' + (bg.mediaId ? '<div class="d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" data-act="bgphoto">Change photo</button><button type="button" class="btn btn-sm btn-outline-light" data-act="bgnophoto">Remove</button></div>' : '<button type="button" class="btn btn-sm btn-outline-light w-100" data-act="bgphoto"><i class="bx bx-image me-1"></i>Use a photo</button>') + '</div>'
                + (bg.mediaId ? rng('Darken', 'bg.tintAlpha', 0, 0.9, 0.05, bg.tintAlpha || 0, pct) + rng('Blur', 'bg.blur', 0, 40, 1, bg.blur || 0) + cropFields(bg, 'bg') : '')
                + '</div><div class="se-tips"><b>Tips</b><ul><li>Click any text or shape on the picture to change it.</li>'
                + (EMBED ? '<li>Drag a part to move it; pull a corner to resize it.</li><li>The post maker lays it out for every other size next.</li>'
                    : '<li>Switch company at the top: colours, fonts and logo follow.</li><li>Export as JPG for Instagram.</li>') + '</ul></div>';
        } else {
            const icon = ICON[L.type] || 'bx-square';
            html = '<div class="se-ins-head"><i class="bx ' + icon + '"></i><b>' + esc(L.name || L.type) + '</b>'
                + '<button type="button" class="se-icon" data-act="dup" title="Duplicate (Ctrl+D)"><i class="bx bx-duplicate"></i></button>'
                + '<button type="button" class="se-icon danger" data-act="del" title="Delete"><i class="bx bx-trash"></i></button></div><div class="se-sec-b pt-2">';
            if (L.type === 'text' && L.kind) {
                html += '<div class="se-field"><label>Style</label><select class="form-select form-select-sm" data-path="kind">' + TEXT_KINDS.map(([v, l]) => '<option value="' + v + '">' + l + '</option>').join('') + '</select></div>'
                    + '<div class="se-field"><label>Text</label><textarea class="form-control form-control-sm" rows="2" data-path="text">' + esc(L.text || '') + '</textarea></div>'
                    + (L.kind === 'badge' ? '<div class="se-field"><label>Colour</label><select class="form-select form-select-sm" data-path="tone"><option value="">Brand</option><option value="ok">Yes / done (green)</option><option value="no">No / wrong (red)</option></select></div>' : '')
                    + rng('Size', 'size', 12, 120, 1, L.size || 30)
                    + '<div class="se-field"><label>Align in its box</label><div class="se-seg" data-seg="align">' + [['left', 'bx-align-left'], ['center', 'bx-align-middle'], ['right', 'bx-align-right']].map(([v, i]) => '<button type="button" data-v="' + v + '" class="' + ((L.align || 'left') === v ? 'is-on' : '') + '"><i class="bx ' + i + '"></i></button>').join('') + '</div></div>'
                    + '<p class="se-hint">Drawn the way the company\'s website does it: switch the company and it follows.</p>';
            } else if (L.type === 'text') {
                const fonts = '<option value="heading">Brand heading font</option><option value="body">Brand text font</option>' + C.fonts.map((f) => '<option value="' + esc(f) + '">' + esc(f) + '</option>').join('');
                html += (D.websiteTwice && D.websiteTwice(st.doc, L) ? '<p class="se-hint">Not shown: the logo already says it. Type other words here to show this line.</p>' : '')
                    + '<div class="se-field"><label>Style</label><select class="form-select form-select-sm" data-path="kind">' + TEXT_KINDS.map(([v, l]) => '<option value="' + v + '">' + l + '</option>').join('') + '</select></div>'
                    + '<div class="se-field"><label>Text <small>*word* = highlight</small></label><textarea class="form-control form-control-sm" rows="3" data-path="text">' + esc(L.text || '') + '</textarea></div>'
                    + '<div class="se-field"><label>Font</label><select class="form-select form-select-sm" data-path="font">' + fonts + '</select></div>'
                    + rng('Size', 'size', 12, 320, 1, L.size || 60)
                    + '<div class="se-field"><label>Weight</label><div class="se-seg" data-seg="weight">' + [[400, 'Regular'], [600, 'Semi'], [800, 'Bold'], [900, 'Black']].map(([v, l]) => '<button type="button" data-v="' + v + '" class="' + (Number(L.weight || 700) === v ? 'is-on' : '') + '">' + l + '</button>').join('') + '</div></div>'
                    + '<div class="se-field"><label>Colour</label>' + swatchRow('color', L.color) + '</div>'
                    + '<div class="se-field"><label>Highlight colour</label>' + swatchRow('hl', L.hl || 'accent') + '</div>'
                    + '<div class="se-field"><label>Align</label><div class="se-seg" data-seg="align">' + [['left', 'bx-align-left'], ['center', 'bx-align-middle'], ['right', 'bx-align-right']].map(([v, i]) => '<button type="button" data-v="' + v + '" class="' + ((L.align || 'left') === v ? 'is-on' : '') + '"><i class="bx ' + i + '"></i></button>').join('') + '</div></div>'
                    + '<div class="d-flex flex-wrap gap-3"><label class="se-check"><input type="checkbox" data-bool="upper"' + (L.upper ? ' checked' : '') + '> CAPITALS</label><label class="se-check"><input type="checkbox" data-bool="italic"' + (L.italic ? ' checked' : '') + '> Italic</label><label class="se-check"><input type="checkbox" data-bool="shadow"' + (L.shadow ? ' checked' : '') + '> Shadow</label></div>'
                    + rng('Line height', 'lh', 0.8, 2, 0.02, L.lh || 1.2) + rng('Letter spacing', 'ls', -0.05, 0.4, 0.01, L.ls || 0)
                    + rng('Outline', 'stroke.w', 0, 30, 1, (L.stroke && L.stroke.w) || 0) + ((L.stroke && L.stroke.w) ? '<div class="se-field"><label>Outline colour</label>' + swatchRow('stroke.color', L.stroke.color || 'stroke') + '</div>' : '')
                    + '<div class="se-field"><label>Background (box / pill)</label>' + swatchRow('bg', L.bg, true) + '</div>'
                    + (L.bg ? '<div class="d-flex flex-wrap gap-3"><label class="se-check"><input type="checkbox" data-bool="pill"' + (L.pill ? ' checked' : '') + '> Round ends</label><label class="se-check"><input type="checkbox" data-bool="fitW"' + (L.fitW ? ' checked' : '') + '> As wide as the words</label><label class="se-check"><input type="checkbox" data-bool="bgShadow"' + (L.bgShadow ? ' checked' : '') + '> Shadow</label></div>' : '');
            } else if (L.type === 'shape') {
                const shapes = [['panel', 'Brand card'], ['rect', 'Rectangle'], ['ellipse', 'Ellipse'], ['ring', 'Ring'], ['pill', 'Pill'], ['line', 'Line'], ['triangle', 'Triangle'], ['star', 'Star'], ['sparkle', 'Sparkle'], ['burst', 'Burst'], ['arrow', 'Arrow'], ['heart', 'Heart'], ['ticket', 'Ticket / voucher'], ['blob', 'Blob'], ['bubble', 'Speech bubble']];
                html += '<div class="se-field"><label>Shape</label><select class="form-select form-select-sm" data-path="shape">' + shapes.map(([v, l]) => '<option value="' + v + '">' + l + '</option>').join('') + '</select></div>';
            }
            if (L.type === 'shape' && L.shape === 'panel') {
                html += '<div class="se-field"><label>Tone</label><select class="form-select form-select-sm" data-path="tone"><option value="">Plain card</option><option value="hl">Highlighted card</option></select></div>'
                    + (Array.isArray(L.wrap) ? '<p class="se-hint">It fits around its words. Moving or resizing it fixes its size.</p>' : '')
                    + '<p class="se-hint">A card the way the company\'s website draws them.</p>';
            } else if (L.type === 'shape') {
                html += '<div class="se-field"><label>Colour</label>' + swatchRow('fill', L.fill) + '</div>'
                    + rng('See-through', 'alpha', 0, 1, 0.05, alphaOf(L.fill), pct)
                    + '<label class="se-check"><input type="checkbox" data-bool="grad"' + (L.fill2 ? ' checked' : '') + '> Gradient</label>'
                    + (L.fill2 ? '<div class="se-field"><label>Second colour</label>' + swatchRow('fill2', L.fill2) + '</div>' + rng('Direction', 'angle', 0, 360, 5, L.angle === undefined ? 135 : L.angle, (v) => v + '°') : '')
                    + (L.shape === 'rect' ? rng('Round corners', 'radius', 0, 200, 1, L.radius || 0) : '')
                    + (L.shape === 'bubble' ? fieldOf('Tail', pickList('tail', D.BUBBLE_TAILS || [['bl', 'Bottom left']])) + rng('Tail length', 'tailLen', 0, 200, 1, L.tailLen === undefined ? 44 : L.tailLen) + rng('Round corners', 'radius', 0, 200, 1, L.radius === undefined ? 40 : L.radius) : '')
                    + '<label class="se-check"><input type="checkbox" data-bool="shadow"' + (L.shadow ? ' checked' : '') + '> Shadow</label>';
            } else if (L.type === 'image') {
                html += '<button type="button" class="btn btn-sm btn-outline-light w-100 mb-2" data-act="replace"><i class="bx bx-image me-1"></i>' + (L.mediaId ? 'Change photo' : 'Choose a photo') + '</button>'
                    + fieldOf('Frame', pickList('frame', [['', 'None'], ['kit', 'Brand frame'], ['phone', 'Phone'], ['browser', 'Browser window'], ['polaroid', 'Polaroid']]))
                    + (L.frame === 'polaroid' ? fieldOf('Caption', '<input class="form-control form-control-sm" data-path="caption" value="' + esc(L.caption || '') + '">') : '')
                    + (L.frame === 'browser' ? fieldOf('Address bar', '<input class="form-control form-control-sm" data-path="url" value="' + esc(L.url || '') + '" placeholder="{website}">') : '')
                    + '<div class="se-field"><label>Fit</label><div class="se-seg" data-seg="fit"><button type="button" data-v="cover" class="' + ((L.fit || 'cover') === 'cover' ? 'is-on' : '') + '">Fill</button><button type="button" data-v="contain" class="' + (L.fit === 'contain' ? 'is-on' : '') + '">Whole</button></div></div>'
                    + (L.mediaId ? cropFields(L, L.id) : '')
                    + rng('Round corners', 'radius', 0, 300, 1, L.radius || 0)
                    + '<div class="d-flex flex-wrap gap-3"><label class="se-check"><input type="checkbox" data-bool="circle"' + (L.circle ? ' checked' : '') + '> Circle</label><label class="se-check"><input type="checkbox" data-bool="shadow"' + (L.shadow ? ' checked' : '') + '> Shadow</label></div>'
                    + rng('Border', 'border.w', 0, 40, 1, (L.border && L.border.w) || 0) + ((L.border && L.border.w) ? '<div class="se-field"><label>Border colour</label>' + swatchRow('border.color', L.border.color || 'white') + '</div>' : '');
            } else if (L.type === 'logo') {
                html += '<div class="se-field"><label>Colour</label><select class="form-select form-select-sm" data-path="white"><option value="auto">Auto (white on dark brand pages)</option><option value="">Colour</option><option value="light">White name (on photos)</option><option value="true">White</option></select></div>'
                    + '<label class="se-check"><input type="checkbox" data-bool="lockup"' + (L.lockup ? ' checked' : '') + '> With the brand mark, beside the name</label>'
                    + '<p class="se-hint">The logo of the company picked at the top. Upload it in Settings &gt; Companies; without one, the brand mark and the name are drawn instead.</p>';
            } else if (L.type === 'deco') {
                html += '<div class="se-field"><label>Kind</label><select class="form-select form-select-sm" data-path="deco"><optgroup label="Brand"><option value="auto">The brand\'s own</option><option value="glow">Glows</option><option value="sparkles">Sparkles</option><option value="trail">Dashed trail</option><option value="dots">Dots</option><option value="rings">Rings</option></optgroup>'
                    + '<optgroup label="Celebrations">' + (D.MOTIFS || []).map(([v, l]) => '<option value="' + v + '">' + esc(l) + '</option>').join('') + '</optgroup>'
                    // a design saved before the switch to ribbons keeps its sun until it is changed
                    + (L.deco === 'sun' ? '<optgroup label="Older"><option value="sun">Sun and stars (not for ads: RA 8491)</option></optgroup>' : '') + '</select></div>'
                    + (L.deco === 'sun' ? '<p class="se-hint text-danger">The sun and stars are elements of the flag, which RA 8491 keeps out of advertising. Pick Ribbons and doves instead.</p>' : '')
                    + (Array.isArray(L.colors) && L.colors.length ? '<label class="se-check"><input type="checkbox" data-bool="brandColors"' + (L.brandColors ? ' checked' : '') + '> Use the brand\'s colours</label>' : '')
                    + '<p class="se-hint">Decorations in the company\'s look: glows for anee.io, sparkles for the games, the paper plane trail for John Tugare. For celebrations: a parol, banderitas, fireworks and more.</p>';
            } else if (L.type === 'chart') {
                const rows = (L.data || []).map((d) => (Array.isArray(d) ? d[0] + ', ' + d[1] : (d.label + ', ' + d.value))).join('\n');
                html += fieldOf('Chart', pickList('chart', D.CHART_KINDS || [['bar', 'Bars']]))
                    + fieldOf('Numbers <small>one per line: label, value</small>', '<textarea class="form-control form-control-sm" rows="5" data-path="data" data-parse="pairs">' + esc(rows) + '</textarea>')
                    + '<div class="d-flex gap-2">' + fieldOf('Before', '<input class="form-control form-control-sm" data-path="prefix" value="' + esc(L.prefix || '') + '" placeholder="₱">') + fieldOf('After', '<input class="form-control form-control-sm" data-path="suffix" value="' + esc(L.suffix || '') + '" placeholder="%">') + fieldOf('Max', '<input class="form-control form-control-sm" data-path="max" data-parse="num" value="' + esc(L.max === undefined ? '' : L.max) + '" placeholder="auto">') + '</div>'
                    + fieldOf('Highlight', pickList('hi', [['', 'Auto'], ['-1', 'None']].concat((L.data || []).map((d, i) => [i, (Array.isArray(d) ? d[0] : d.label) || ('Row ' + (i + 1))]))))
                    + (L.chart === 'venn' ? fieldOf('Middle words', '<input class="form-control form-control-sm" data-path="centre" value="' + esc(L.centre || '') + '">') : '')
                    + rng('Text size', 'size', 14, 70, 1, L.size || 30)
                    + '<div class="d-flex flex-wrap gap-3"><label class="se-check"><input type="checkbox" data-bool="card"' + (L.card !== false ? ' checked' : '') + '> Brand card behind</label><label class="se-check"><input type="checkbox" data-bool="multi"' + (L.multi ? ' checked' : '') + '> A colour each</label></div>'
                    + '<p class="se-hint">Bars, lines and slices draw in the company\'s colours. Before and after: a ₱ sign, %, k...</p>';
            } else if (L.type === 'table') {
                const rows = (L.rows || []).map((r) => (Array.isArray(r) ? r.join(' | ') : r)).join('\n');
                const head = (L.rows && L.rows[0]) || [];
                html += fieldOf('Rows <small>one per line, cells split by |</small>', '<textarea class="form-control form-control-sm" rows="6" data-path="rows" data-parse="rows">' + esc(rows) + '</textarea>')
                    + '<label class="se-check"><input type="checkbox" data-bool="header"' + (L.header !== false ? ' checked' : '') + '> The first row is the header</label>'
                    + fieldOf('Highlight a column', pickList('hiCol', [['', 'None']].concat(head.map((c, i) => [i, c || ('Column ' + (i + 1))]))))
                    + fieldOf('Highlight a row', pickList('hiRow', [['', 'None']].concat((L.rows || []).slice(L.header !== false ? 1 : 0).map((r, i) => [i, (Array.isArray(r) ? r[0] : r) || ('Row ' + (i + 1))]))))
                    + rng('Text size', 'size', 14, 60, 1, L.size || 30)
                    + '<label class="se-check"><input type="checkbox" data-bool="card"' + (L.card !== false ? ' checked' : '') + '> Brand card behind</label>'
                    + '<p class="se-hint">✓ and ✕ turn green and red. Wrap a cell in *stars* to highlight it.</p>';
            } else if (L.type === 'list') {
                html += fieldOf('Items <small>one per line</small>', '<textarea class="form-control form-control-sm" rows="5" data-path="items" data-parse="lines">' + esc((L.items || []).join('\n')) + '</textarea>')
                    + '<div class="d-flex gap-2">' + fieldOf('Marker', pickList('marker', D.LIST_MARKERS || [['number', '1 2 3']])) + fieldOf('Style', pickList('style', D.LIST_STYLES || [['plain', 'On the page']])) + '</div>'
                    + '<div class="se-field"><label>Columns</label><div class="se-seg" data-seg="cols">' + [1, 2, 3].map((n) => '<button type="button" data-v="' + n + '" class="' + (Number(L.cols || 1) === n ? 'is-on' : '') + '">' + n + '</button>').join('') + '</div></div>'
                    + (L.style === 'cards' ? fieldOf('Highlight a card', pickList('hiItem', [['', 'None']].concat((L.items || []).map((t, i) => [i, String(t).slice(0, 30)])))) : '')
                    + rng('Text size', 'size', 14, 100, 1, L.size || 38)
                    + '<p class="se-hint">"Title — more words" puts the words under the title. For emoji markers, start each line with the emoji. *Stars* highlight.</p>';
            } else if (L.type === 'calendar') {
                const months = (D.MONTHS || []).map((m, i) => [i + 1, m]);
                html += '<div class="d-flex gap-2">' + fieldOf('Month', pickList('month', months)) + fieldOf('Year', '<input class="form-control form-control-sm" data-path="year" data-parse="num" value="' + esc(L.year || new Date().getFullYear()) + '">') + '</div>'
                    + fieldOf('Circled days <small>e.g. 8, 25, 30</small>', '<input class="form-control form-control-sm" data-path="marks" value="' + esc(L.marks || '') + '">')
                    + '<div class="se-field"><label>Week starts</label><div class="se-seg" data-seg="start">' + [['0', 'Sunday'], ['1', 'Monday']].map(([v, l]) => '<button type="button" data-v="' + v + '" class="' + (String(L.start || 0) === v ? 'is-on' : '') + '">' + l + '</button>').join('') + '</div></div>'
                    + rng('Text size', 'size', 14, 60, 1, L.size || 30)
                    + '<div class="d-flex flex-wrap gap-3"><label class="se-check"><input type="checkbox" data-bool="title"' + (L.title !== false ? ' checked' : '') + '> Month name</label><label class="se-check"><input type="checkbox" data-bool="card"' + (L.card !== false ? ' checked' : '') + '> Brand card behind</label></div>';
            } else if (L.type === 'card') {
                html += '<div class="se-field"><label>Style</label><select class="form-select form-select-sm" data-path="variant">' + [['trivia', 'Trivia card'], ['title', 'Theme title'], ['lower', 'Lower third'], ['bubble', 'Speech bubble'], ['caption', 'Caption']].map(([v, l]) => '<option value="' + v + '">' + l + '</option>').join('') + '</select></div>'
                    + (L.variant === 'trivia' || L.variant === 'title' || L.variant === 'lower' ? '<div class="se-field"><label>' + (L.variant === 'lower' ? 'Name' : 'Label') + ' <small>(empty = theme label)</small></label><input class="form-control form-control-sm" data-path="label" value="' + esc(L.label || '') + '"></div>' : '')
                    + '<div class="se-field"><label>Text</label><textarea class="form-control form-control-sm" rows="3" data-path="body">' + esc(L.body || '') + '</textarea></div>'
                    + (L.variant === 'trivia' ? '<div class="se-field"><label>Answer (optional)</label><input class="form-control form-control-sm" data-path="answer" value="' + esc(L.answer || '') + '"></div>' : '')
                    + rng('Size', 'size', 0.4, 2.5, 0.05, L.size || 1, (v) => Number(v).toFixed(2) + '×');
            }
            html += '</div><details class="se-sec" open><summary>Position</summary><div class="se-sec-b">'
                + rng('Across', 'x', -0.5, 1.2, 0.005, L.x, pct) + rng('Down', 'y', -0.5, 1.2, 0.005, L.y, pct) + rng('Width', 'w', 0.02, 1.6, 0.005, L.w, pct)
                + ((L.type === 'shape' || L.type === 'image' || L.type === 'deco' || L.type === 'chart') ? rng('Height', 'h', 0.005, 1.6, 0.005, L.h, pct) : '')
                + rng('Turn', 'rot', -180, 180, 1, L.rot || 0, (v) => v + '°') + rng('Opacity', 'opacity', 0, 1, 0.01, L.opacity === undefined ? 1 : L.opacity, pct)
                + '<div class="se-field"><label>Order</label><div class="se-seg"><button type="button" data-act="front" title="To the front"><i class="bx bx-chevrons-up"></i></button><button type="button" data-act="up" title="Forward"><i class="bx bx-chevron-up"></i></button><button type="button" data-act="down" title="Backward"><i class="bx bx-chevron-down"></i></button><button type="button" data-act="back" title="To the back"><i class="bx bx-chevrons-down"></i></button></div></div>'
                + '<div class="se-field"><label>Place</label><div class="se-seg"><button type="button" data-act="cx" title="Centre across">↔ centre</button><button type="button" data-act="cy" title="Centre down">↕ centre</button></div></div>'
                + '</div></details>';
        }
        html += '<details class="se-sec" open><summary>Layers</summary><div class="se-sec-b" id="sdLayers"></div></details>';
        box.innerHTML = html;
        wireInspector(box, L);
        renderLayers();
    }

    function alphaOf(v) {
        const s = String(v || '');
        const at = s.lastIndexOf('@');
        return at > 0 ? Number(s.slice(at + 1)) : 1;
    }
    function withAlpha(v, a) {
        const base = String(v || 'primary').split('@')[0];
        return a >= 0.999 ? base : base + '@' + (Math.round(a * 100) / 100);
    }

    function wireInspector(box, L) {
        const target = () => (L ? L : st.doc);
        box.querySelectorAll('[data-path]').forEach((input) => {
            const path = input.getAttribute('data-path');
            if (input.tagName === 'SELECT') {
                const cur = get(L || st.doc, path);
                input.value = path === 'white' ? (cur === true ? 'true' : cur === 'auto' || cur === 'light' ? cur : '') : (cur || cur === 0 ? String(cur) : (path === 'font' ? 'heading' : path === 'kind' || path === 'tone' || path === 'frame' ? '' : path === 'month' ? String(new Date().getMonth() + 1) : input.value));
            }
            const apply = () => {
                begin();
                if (L && ['x', 'y', 'w', 'h'].indexOf(path) !== -1) D.pin(st.doc, L, bounds.get(L.id), bounds);
                let v = input.type === 'range' ? Number(input.value) : input.value;
                const parse = input.getAttribute('data-parse') || (['hi', 'hiCol', 'hiRow', 'hiItem'].indexOf(path) !== -1 ? 'idx' : path === 'month' ? 'num' : '');
                if (L && parse) {
                    v = parseVal(parse, input.value);
                    if (v === undefined) delete L[path];
                    else L[path] = v;
                } else if (L && path === 'alpha') {
                    L.fill = withAlpha(L.fill, v);
                } else if (L && path === 'kind') {
                    if (v) L.kind = v;
                    else delete L.kind;
                } else if (L && path === 'white') {
                    L.white = v === 'true' ? true : v === '' ? false : v;
                } else {
                    set(L ? L : st.doc, path, v);
                }
                if (!L && path === 'bg.tintAlpha' && !st.doc.bg.tint) st.doc.bg.tint = 'black';
                const out = input.parentElement.querySelector('output');
                if (out) out.textContent = input.getAttribute('data-fmt') ? (path === 'rot' || path === 'bg.angle' || path === 'angle' ? v + '°' : (path === 'size' && L && L.type === 'card') || path === 'zoom' || path === 'bg.zoom' ? times(v) : pct(v)) : v;
                render();
            };
            input.addEventListener('input', apply);
            input.addEventListener('change', () => {
                apply();
                const rebuild = (['variant', 'shape', 'text', 'kind', 'tone', 'deco', 'white', 'chart', 'marker', 'style', 'frame'].indexOf(path) !== -1 && input.tagName === 'SELECT')
                    || ['data', 'rows', 'items'].indexOf(path) !== -1;
                commit({ inspector: rebuild });
            });
        });
        box.querySelectorAll('[data-bool]').forEach((cb) => cb.addEventListener('change', () => {
            const k = cb.getAttribute('data-bool');
            change(() => {
                if (k === 'grad') {
                    if (cb.checked) {
                        L.fill2 = 'stroke';
                        L.angle = L.angle === undefined ? 135 : L.angle;
                    } else delete L.fill2;
                } else if (k === 'bg.kit') {
                    st.doc.bg.kit = cb.checked;
                } else if (k === 'frame') {
                    if (cb.checked) L.frame = 'kit';
                    else delete L.frame;
                } else if (k === 'bg.grad') {
                    if (cb.checked) {
                        st.doc.bg.fill2 = 'stroke';
                        st.doc.bg.angle = st.doc.bg.angle === undefined ? 135 : st.doc.bg.angle;
                    } else delete st.doc.bg.fill2;
                } else {
                    L[k] = cb.checked;
                }
            });
        }));
        box.querySelectorAll('[data-seg]').forEach((seg) => seg.querySelectorAll('button').forEach((b) => (b.onclick = () => {
            const k = seg.getAttribute('data-seg');
            const v = b.getAttribute('data-v');
            change(() => (L[k] = k === 'weight' ? Number(v) : v));
        })));
        box.querySelectorAll('[data-swpath]').forEach((row) => {
            const path = row.getAttribute('data-swpath');
            const setColor = (v) => change(() => {
                if (L && path === 'bg') {
                    if (v) L.bg = v;
                    else delete L.bg;
                } else if (L) {
                    const keepAlpha = path === 'fill' ? alphaOf(L.fill) : 1;
                    set(L, path, path === 'fill' && v.charAt(0) !== '#' ? withAlpha(v, keepAlpha) : v);
                } else {
                    set(st.doc, path, v);
                }
            });
            row.querySelectorAll('button').forEach((b) => (b.onclick = () => setColor(b.getAttribute('data-v'))));
            const pick = row.querySelector('input[type=color]');
            if (pick) pick.addEventListener('change', () => setColor(pick.value));
        });
        box.querySelectorAll('[data-act]').forEach((b) => (b.onclick = () => action(b.getAttribute('data-act'))));
        const ta = box.querySelector('textarea[data-path]');
        if (ta) D.focusText = () => {
            ta.focus();
            ta.select();
        };
        void target;
    }

    function action(act) {
        const L = selected();
        const layers = st.doc.layers;
        if (act === 'bgphoto') {
            st.replaceTarget = null;
            showTab('photos');
            return;
        }
        if (act === 'bgnophoto') return change(() => {
            delete st.doc.bg.mediaId;
            uncrop(st.doc.bg);
        });
        if (act === 'bgcrop') return startCrop('bg');
        if (act === 'cropdone') return endCrop();
        if (act === 'bgcropreset') return change(() => uncrop(st.doc.bg));
        if (!L) return;
        if (act === 'crop') return startCrop(L.id);
        if (act === 'cropreset') return change(() => uncrop(L));
        const i = layers.indexOf(L);
        if (act === 'del') return removeSel();
        if (act === 'dup') return duplicate();
        if (act === 'replace') {
            st.replaceTarget = L.id;
            showTab('photos');
            return;
        }
        change(() => {
            if (act === 'front') layers.push(layers.splice(i, 1)[0]);
            if (act === 'back') layers.unshift(layers.splice(i, 1)[0]);
            if (act === 'up' && i < layers.length - 1) [layers[i], layers[i + 1]] = [layers[i + 1], layers[i]];
            if (act === 'down' && i > 0) [layers[i], layers[i - 1]] = [layers[i - 1], layers[i]];
            const b = bounds.get(L.id);
            if ((act === 'cx' || act === 'cy') && b) D.pin(st.doc, L, b, bounds);
            if (act === 'cx' && b) L.x = (st.doc.width - b.w) / 2 / st.doc.width;
            if (act === 'cy' && b) L.y = (st.doc.height - b.h) / 2 / st.doc.height;
        });
    }

    function removeSel() {
        const L = selected();
        if (!L) return;
        change(() => {
            D.pin(st.doc, L, bounds.get(L.id), bounds); // the rest of its group stays put
            for (const o of st.doc.layers) {
                if (o.after === L.id || o.with === L.id) D.pin(st.doc, o, bounds.get(o.id));
                if (Array.isArray(o.wrap)) o.wrap = o.wrap.filter((id) => id !== L.id);
            }
            st.doc.layers.splice(st.doc.layers.indexOf(L), 1);
        });
        select(null);
    }
    function duplicate() {
        const L = selected();
        if (!L) return;
        const copy = JSON.parse(JSON.stringify(L));
        copy.id = Studio.uid('l');
        D.pin(st.doc, copy, bounds.get(L.id));
        copy.x += 0.03;
        copy.y += 0.03;
        delete copy.role;
        add(copy);
    }

    function renderLayers() {
        const box = document.getElementById('sdLayers');
        if (!box) return;
        const list = st.doc.layers.slice().reverse();
        box.innerHTML = list.map((L) => '<div class="sd-layer' + (L.id === st.sel ? ' is-on' : '') + (L.hidden ? ' is-hidden' : '') + '" data-ly="' + L.id + '">'
            + '<i class="bx ' + (ICON[L.type] || 'bx-square') + '"></i><span>' + esc(L.type === 'text' ? (L.text || '').replace(/\*/g, '').slice(0, 28) || L.name : L.name || L.type) + '</span>'
            + '<button type="button" data-hide="' + L.id + '" title="' + (L.hidden ? 'Show' : 'Hide') + '"><i class="bx ' + (L.hidden ? 'bx-hide' : 'bx-show') + '"></i></button>'
            + '<button type="button" data-lock="' + L.id + '" title="' + (L.locked ? 'Unlock' : 'Lock') + '"><i class="bx ' + (L.locked ? 'bx-lock' : 'bx-lock-open') + '"></i></button></div>').join('')
            || '<div class="se-hint">No layers yet.</div>';
        box.querySelectorAll('[data-ly]').forEach((row) => row.addEventListener('click', (e) => {
            if (e.target.closest('button')) return;
            select(row.getAttribute('data-ly'));
        }));
        box.querySelectorAll('[data-hide]').forEach((b) => (b.onclick = () => change(() => {
            const L = layer(b.getAttribute('data-hide'));
            L.hidden = !L.hidden;
        })));
        box.querySelectorAll('[data-lock]').forEach((b) => (b.onclick = () => change(() => {
            const L = layer(b.getAttribute('data-lock'));
            L.locked = !L.locked;
        })));
    }

    // ------------------------------------------------------------------
    // Crop mode (2026-12-09): a photo moves and zooms inside its frame
    // (the layer keeps its place). The layer or the background gets zoom
    // (1 to 4) and panX / panY (0 to 1; which part shows), as the video
    // editor's clips. Double-click a photo, or "Move / crop the photo".
    // ------------------------------------------------------------------

    const round3 = (v) => Math.round(v * 1000) / 1000;
    function cropTarget() {
        if (st.crop === 'bg') return st.doc.bg && st.doc.bg.mediaId ? st.doc.bg : null;
        const L = st.crop ? layer(st.crop) : null;
        return L && L.type === 'image' && L.mediaId ? L : null;
    }
    function uncrop(t) {
        delete t.zoom;
        delete t.panX;
        delete t.panY;
    }
    function startCrop(key) {
        const t = key === 'bg' ? st.doc.bg : layer(key);
        if (!t || !t.mediaId) return;
        st.sel = key === 'bg' ? null : key;
        st.crop = key;
        render();
        renderInspector();
        renderLayers();
        cropBar();
    }
    /** quiet: the caller draws the rest (a new selection, an undo). */
    function endCrop(quiet) {
        if (!st.crop) return;
        st.crop = null;
        cropBar();
        render();
        if (!quiet) renderInspector();
    }
    function cropBar() {
        const stage = document.getElementById('sdStage');
        const boxEl = document.getElementById('sdBox');
        if (boxEl) boxEl.classList.toggle('is-crop', !!st.crop);
        if (!stage) return;
        let bar = document.getElementById('sdCropBar');
        if (!st.crop) {
            if (bar) bar.remove();
            return;
        }
        if (!bar) {
            stage.insertAdjacentHTML('beforeend', '<div class="sd-cropbar" id="sdCropBar"><i class="bx bx-crop"></i><span></span><button type="button" class="btn btn-sm btn-warning py-0">Done</button></div>');
            bar = document.getElementById('sdCropBar');
            bar.querySelector('button').onclick = () => endCrop();
        }
        bar.querySelector('span').textContent = (st.crop === 'bg' ? 'Background photo: drag' : 'Drag the photo') + ' to pick what shows · scroll to zoom';
    }
    /** The whole photo, faint, around its frame: what the frame cuts off. */
    function drawCropGhost() {
        const at = st.crop !== 'bg' && placed.get(st.crop);
        if (!at) return;
        const { box, img } = at;
        ctx.save();
        ctx.setTransform(at.m);
        ctx.beginPath();
        ctx.rect(img.x, img.y, img.w, img.h);
        ctx.rect(box.x, box.y, box.w, box.h);
        ctx.clip('evenodd');
        ctx.globalAlpha = 0.38;
        ctx.drawImage(at.src, img.x, img.y, img.w, img.h);
        ctx.restore();
        ctx.save();
        ctx.setTransform(at.m);
        ctx.lineWidth = 2 / st.scale;
        ctx.setLineDash([8 / st.scale, 6 / st.scale]);
        ctx.strokeStyle = 'rgba(255,255,255,.9)';
        ctx.strokeRect(img.x, img.y, img.w, img.h);
        ctx.restore();
    }
    /** p (design pixels) in the photo's own frame (it may be turned). */
    const local = (at, p) => at.m.inverse().transformPoint(new DOMPoint(p.x, p.y));
    function cropHit(p) {
        const at = placed.get(st.crop);
        if (!at || !cropTarget()) return false;
        if (st.crop === 'bg') return true;
        const q = local(at, p);
        const inR = (r) => q.x >= r.x - 6 && q.x <= r.x + r.w + 6 && q.y >= r.y - 6 && q.y <= r.y + r.h + 6;
        return inR(at.box) || inR(at.img);
    }
    /** Dragging moves the photo inside its frame (the side that overflows). */
    function panPhoto(e, p, boxEl) {
        const t = cropTarget(), at = placed.get(st.crop);
        if (!t || !at) return;
        e.preventDefault();
        boxEl.setPointerCapture(e.pointerId);
        const a = local(at, p);
        const x0 = D.share(t.panX), y0 = D.share(t.panY);
        const sx = at.box.w - at.img.w, sy = at.box.h - at.img.h;
        boxEl.classList.add('is-panning');
        begin();
        let moved = false;
        const move = (ev) => {
            const b = local(at, point(ev));
            if (Math.abs(sx) > 0.5) t.panX = round3(clamp(x0 + (b.x - a.x) / sx, 0, 1));
            if (Math.abs(sy) > 0.5) t.panY = round3(clamp(y0 + (b.y - a.y) / sy, 0, 1));
            moved = moved || Math.hypot(b.x - a.x, b.y - a.y) > 4;
            render();
        };
        const up = () => {
            boxEl.removeEventListener('pointermove', move);
            boxEl.removeEventListener('pointerup', up);
            boxEl.removeEventListener('pointercancel', up);
            boxEl.classList.remove('is-panning');
            commit();
            if (moved && Math.abs(sx) <= 0.5 && Math.abs(sy) <= 0.5) Studio.toast('info', 'The photo fits its frame exactly: zoom in first, then drag it.');
        };
        boxEl.addEventListener('pointermove', move);
        boxEl.addEventListener('pointerup', up);
        boxEl.addEventListener('pointercancel', up);
    }
    /** A new zoom, keeping the part of the photo under p (the mouse) where it is. */
    function zoomPhoto(t, at, z, p) {
        const b = at.box;
        const before = D.place(at.src, b.x, b.y, b.w, b.h, at.fit, t.zoom, t.panX, t.panY);
        const after = D.place(at.src, b.x, b.y, b.w, b.h, at.fit, z, 0.5, 0.5);
        const c = p ? local(at, p) : { x: b.x + b.w / 2, y: b.y + b.h / 2 };
        const fu = (c.x - before.x) / before.w, fv = (c.y - before.y) / before.h;
        const sx = b.w - after.w, sy = b.h - after.h;
        t.zoom = round3(z);
        if (Math.abs(sx) > 0.5) t.panX = round3(clamp((c.x - fu * after.w - b.x) / sx, 0, 1));
        if (Math.abs(sy) > 0.5) t.panY = round3(clamp((c.y - fv * after.h - b.y) / sy, 0, 1));
    }
    /** Keys in crop mode: Enter / Esc done, arrows move the photo. True when the key was used. */
    function cropKey(e) {
        if (e.key === 'Escape' || e.key === 'Enter') {
            e.preventDefault();
            endCrop();
            return true;
        }
        if (e.key === 'Delete' || e.key === 'Backspace') {
            e.preventDefault();
            return true;
        }
        if (e.key.indexOf('Arrow') !== 0) return false;
        e.preventDefault();
        const t = cropTarget(), at = placed.get(st.crop);
        if (!t || !at) return true;
        const step = e.shiftKey ? 20 : 4;
        const dx = e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0;
        const dy = e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0;
        const sx = at.box.w - at.img.w, sy = at.box.h - at.img.h;
        change(() => {
            if (dx && Math.abs(sx) > 0.5) t.panX = round3(clamp(D.share(t.panX) + dx / sx, 0, 1));
            if (dy && Math.abs(sy) > 0.5) t.panY = round3(clamp(D.share(t.panY) + dy / sy, 0, 1));
        });
        return true;
    }

    // ------------------------------------------------------------------
    // Canvas handles: move, resize, rotate, snap
    // ------------------------------------------------------------------

    function renderHandles() {
        const layerEl = document.getElementById('sdHandles');
        if (!layerEl) return;
        const L = selected();
        const b = L && bounds.get(L.id);
        if (!L || !b || L.hidden) {
            layerEl.innerHTML = '';
            return;
        }
        const s = st.scale;
        let box = layerEl.querySelector('.se-sel');
        if (!box) {
            layerEl.innerHTML = '<div class="se-sel sd-sel"><i class="nw"></i><i class="ne"></i><i class="sw"></i><i class="se"></i><i class="e"></i><i class="w"></i><i class="n"></i><i class="s"></i><b class="rot" title="Turn"></b></div>';
            box = layerEl.querySelector('.se-sel');
        }
        box.classList.toggle('is-locked', !!L.locked);
        box.classList.toggle('is-crop', st.crop === L.id);
        box.classList.toggle('no-h', !(L.type === 'shape' || L.type === 'image' || L.type === 'chart' || L.type === 'deco'));
        box.style.left = (b.x * s) + 'px';
        box.style.top = (b.y * s) + 'px';
        box.style.width = (b.w * s) + 'px';
        box.style.height = (b.h * s) + 'px';
        box.style.transform = 'rotate(' + (b.rot || 0) + 'deg)';
    }

    function point(e) {
        const r = canvas.getBoundingClientRect();
        return { x: (e.clientX - r.left) / st.scale, y: (e.clientY - r.top) / st.scale };
    }

    function inside(b, p) {
        const r = -(b.rot || 0) * Math.PI / 180;
        const cx = b.x + b.w / 2, cy = b.y + b.h / 2;
        const dx = p.x - cx, dy = p.y - cy;
        const x = dx * Math.cos(r) - dy * Math.sin(r), y = dx * Math.sin(r) + dy * Math.cos(r);
        return Math.abs(x) <= b.w / 2 + 6 && Math.abs(y) <= b.h / 2 + 6;
    }

    function hit(p) {
        for (let i = st.doc.layers.length - 1; i >= 0; i--) {
            const L = st.doc.layers[i];
            const b = bounds.get(L.id);
            if (!L.hidden && !L.locked && b && inside(b, p)) return L;
        }
        return null;
    }

    function guides(xs, ys) {
        const el = document.getElementById('sdHandles');
        el.querySelectorAll('.sd-guide').forEach((g) => g.remove());
        const s = st.scale;
        xs.forEach((x) => el.insertAdjacentHTML('beforeend', '<div class="sd-guide v" style="left:' + (x * s) + 'px"></div>'));
        ys.forEach((y) => el.insertAdjacentHTML('beforeend', '<div class="sd-guide h" style="top:' + (y * s) + 'px"></div>'));
    }

    function initPointer() {
        const boxEl = document.getElementById('sdBox');
        boxEl.addEventListener('dblclick', () => {
            if (st.crop) return endCrop();
            const L = selected();
            // double-click a photo: move it in its frame (the background's, with nothing picked)
            if (L && L.type === 'image' && L.mediaId && placed.has(L.id)) return startCrop(L.id);
            if (!L && st.doc.bg && st.doc.bg.mediaId && placed.has('bg')) return startCrop('bg');
            if (L && D.focusText) D.focusText();
        });
        let wheelTimer = null;
        boxEl.addEventListener('wheel', (e) => {
            const t = st.crop && cropTarget(), at = st.crop && placed.get(st.crop);
            if (!t || !at) return;
            e.preventDefault();
            begin();
            const z = Number(t.zoom) > 1 ? Number(t.zoom) : 1;
            zoomPhoto(t, at, clamp(z * Math.exp(-e.deltaY * 0.0015), 1, 4), point(e));
            render();
            clearTimeout(wheelTimer);
            wheelTimer = setTimeout(() => commit(), 350);
        }, { passive: false });
        boxEl.addEventListener('pointerdown', (e) => {
            if (e.button !== 0) return;
            const p = point(e);
            if (st.crop) {
                if (cropHit(p)) return panPhoto(e, p, boxEl);
                endCrop(); // a click off the photo ends crop mode and goes on as usual
            }
            const handle = e.target.closest('.sd-sel i, .sd-sel b');
            let L = selected();
            if (!handle) {
                const h = hit(p);
                if (!h || h.id !== st.sel) select(h ? h.id : null);
                L = selected();
            }
            if (!L || L.locked) return;
            const b0 = Object.assign({}, bounds.get(L.id));
            if (!b0 || !b0.w) return;
            e.preventDefault();
            boxEl.setPointerCapture(e.pointerId);
            const W = st.doc.width, H = st.doc.height;
            let L0 = JSON.parse(JSON.stringify(L));
            const mode = handle ? (handle.classList.contains('rot') ? 'rot' : handle.className) : 'move';
            begin();
            let pinned = false;
            const move = (ev) => {
                if (!pinned) {
                    // a layer that flowed below another stays where it is drawn now
                    D.pin(st.doc, L, b0, bounds);
                    L0 = JSON.parse(JSON.stringify(L));
                    pinned = true;
                }
                const q = point(ev);
                const dx = q.x - p.x, dy = q.y - p.y;
                if (mode === 'move') {
                    let nx = b0.x + dx, ny = b0.y + dy;
                    const xs = [], ys = [];
                    if (!ev.altKey) {
                        const tol = 8 / st.scale;
                        const snapX = [[0, 0], [W / 2 - b0.w / 2, W / 2], [W - b0.w, W]];
                        const snapY = [[0, 0], [H / 2 - b0.h / 2, H / 2], [H - b0.h, H]];
                        for (const [to, g] of snapX) if (Math.abs(nx - to) < tol) { nx = to; xs.push(g); break; }
                        for (const [to, g] of snapY) if (Math.abs(ny - to) < tol) { ny = to; ys.push(g); break; }
                    }
                    guides(xs, ys);
                    L.x = L0.x + (nx - b0.x) / W;
                    L.y = L0.y + (ny - b0.y) / H;
                } else if (mode === 'rot') {
                    const cx = b0.x + b0.w / 2, cy = b0.y + b0.h / 2;
                    let deg = Math.atan2(q.y - cy, q.x - cx) * 180 / Math.PI + 90;
                    if (!ev.altKey) {
                        const s = Math.round(deg / 15) * 15;
                        if (Math.abs(deg - s) < 4) deg = s;
                    }
                    L.rot = Math.round(((deg + 540) % 360) - 180);
                } else if (['nw', 'ne', 'sw', 'se'].includes(mode)) {
                    // corners: everything grows together (text gets bigger too)
                    const cx = b0.x + b0.w / 2, cy = b0.y + b0.h / 2;
                    const f = clamp(Math.hypot(q.x - cx, q.y - cy) / Math.max(1, Math.hypot(p.x - cx, p.y - cy)), 0.05, 20);
                    L.w = L0.w * f;
                    if (L0.h !== undefined) L.h = L0.h * f;
                    if (L.type === 'text' || BLOCKS[L.type]) L.size = Math.max(6, (L0.size || 30) * f);
                    if (L.type === 'card') L.size = Math.max(0.2, (L0.size || 1) * f);
                    L.x = L0.x - (L.w - L0.w) / 2;
                    if (L0.h !== undefined) L.y = L0.y - (L.h - L0.h) / 2;
                    else L.y = (cy - (b0.h * f) / 2) / H;
                } else if (mode === 'e' || mode === 'w') {
                    const dw = (mode === 'e' ? dx : -dx) / W;
                    L.w = Math.max(0.02, L0.w + dw);
                    if (mode === 'w') L.x = L0.x - (L.w - L0.w);
                } else if ((mode === 'n' || mode === 's') && L0.h !== undefined) {
                    const dh = (mode === 's' ? dy : -dy) / H;
                    L.h = Math.max(0.005, L0.h + dh);
                    if (mode === 'n') L.y = L0.y - (L.h - L0.h);
                }
                render();
            };
            const up = () => {
                boxEl.removeEventListener('pointermove', move);
                boxEl.removeEventListener('pointerup', up);
                boxEl.removeEventListener('pointercancel', up);
                guides([], []);
                commit();
            };
            boxEl.addEventListener('pointermove', move);
            boxEl.addEventListener('pointerup', up);
            boxEl.addEventListener('pointercancel', up);
        });
    }

    function initKeys() {
        document.addEventListener('keydown', (e) => {
            const tag = (e.target.tagName || '').toLowerCase();
            if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
            if (document.querySelector('.modal.show')) return;
            const mod = e.ctrlKey || e.metaKey;
            const L = selected();
            if (st.crop && !mod && cropKey(e)) return;
            if (mod && (e.key === 'z' || e.key === 'Z')) {
                e.preventDefault();
                e.shiftKey ? redo() : undo();
            } else if (mod && (e.key === 'y' || e.key === 'Y')) {
                e.preventDefault();
                redo();
            } else if (mod && (e.key === 'd' || e.key === 'D')) {
                e.preventDefault();
                duplicate();
            } else if (mod && (e.key === 's' || e.key === 'S')) {
                e.preventDefault();
                save(true);
            } else if ((e.key === 'Delete' || e.key === 'Backspace') && L) {
                e.preventDefault();
                removeSel();
            } else if (e.key === 'Escape') {
                select(null);
            } else if (L && e.key.indexOf('Arrow') === 0) {
                e.preventDefault();
                const step = (e.shiftKey ? 10 : 1);
                change(() => {
                    D.pin(st.doc, L, bounds.get(L.id), bounds);
                    if (e.key === 'ArrowLeft') L.x -= step / st.doc.width;
                    if (e.key === 'ArrowRight') L.x += step / st.doc.width;
                    if (e.key === 'ArrowUp') L.y -= step / st.doc.height;
                    if (e.key === 'ArrowDown') L.y += step / st.doc.height;
                }, { inspector: false });
            }
        });
    }

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    function modal() {
        let m = document.getElementById('sdExportModal');
        if (m) return m;
        document.body.insertAdjacentHTML('beforeend', '<div class="modal fade se-modal" id="sdExportModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">'
            + '<div class="modal-header"><h5 class="modal-title"><i class="bx bx-export me-2"></i>Export</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>'
            + '<div class="modal-body" id="sdExportBody"></div></div></div></div>');
        return document.getElementById('sdExportModal');
    }

    /** thenSchedule: opened from the Scheduler's "Export & schedule": go back there with the file picked. */
    async function exportImage(kind, thenSchedule) {
        const m = modal();
        const body = m.querySelector('#sdExportBody');
        body.innerHTML = '<div class="text-center text-dark py-4"><i class="bx bx-loader-alt bx-spin fs-2"></i><p class="mb-0 mt-2">Making the image…</p></div>';
        bootstrap.Modal.getOrCreateInstance(m).show();
        const empty = st.doc.layers.filter((L) => L.type === 'image' && !L.hidden && !L.mediaId).length;
        await save(true);
        await Promise.all([D.fontsFor(st.doc), D.loadAll(st.doc)]);
        const c = document.createElement('canvas');
        c.width = st.doc.width;
        c.height = st.doc.height;
        D.render(c.getContext('2d'), st.doc, { editing: false });
        const mime = kind === 'png' ? 'image/png' : 'image/jpeg';
        const blob = await new Promise((r) => c.toBlob(r, mime, 0.93));
        const brand = brandList.find((b) => Number(b.id) === Number(st.doc.brandId));
        const fileName = ((brand ? brand.name + '-' : '') + (st.project.name || 'design')).replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '-').slice(0, 80) + '.' + kind;
        const url = URL.createObjectURL(blob);
        body.innerHTML = '<div class="row g-3"><div class="col-md-5"><div class="se-exp-prev"><img src="' + url + '" alt=""></div></div>'
            + '<div class="col-md-7"><h5 class="text-dark mb-1"><i class="bx bx-check-circle text-success me-1"></i>Your image is ready</h5>'
            + '<p class="text-secondary mb-2">' + esc(fileName) + ' · ' + st.doc.width + '×' + st.doc.height + ' · ' + Studio.bytes(blob.size) + '</p>'
            + (empty ? '<div class="alert alert-warning py-2 small">' + empty + ' photo box' + (empty > 1 ? 'es are' : ' is') + ' empty and left out. Choose a photo for ' + (empty > 1 ? 'them' : 'it') + ' to fill ' + (empty > 1 ? 'them' : 'it') + '.</div>' : '')
            + '<div id="sdExpSave" class="text-dark mb-3"><i class="bx bx-loader-alt bx-spin"></i> Saving to your library… <span>0%</span></div>'
            + '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-primary" id="sdExpDl"><i class="bx bx-download me-1"></i>Download</button>'
            + '<a class="btn btn-success disabled" id="sdExpSched" href="#"><i class="bx bx-calendar-plus me-1"></i>Schedule this post</a></div></div></div>';
        body.querySelector('#sdExpDl').onclick = () => Studio.download(blob, fileName);
        const saveRow = body.querySelector('#sdExpSave');
        try {
            const media = await Studio.upload(blob, {
                kind: 'image', name: fileName, source: 'export', projectId: st.project.id, width: st.doc.width, height: st.doc.height, duration: null,
                thumb: Studio.snapshot(c, c.width, c.height, 480), meta: { presetKey: st.doc.sizeKey },
            }, (f) => (saveRow.querySelector('span').textContent = Math.round(f * 100) + '%'));
            saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library.'
                + (C.routes.exports ? ' <a href="' + esc(C.routes.exports + '?project=' + st.project.id) + '">See it in Exports <i class="bx bx-right-arrow-alt"></i></a>' : '');
            const sched = body.querySelector('#sdExpSched');
            sched.classList.remove('disabled');
            sched.href = C.routes.scheduler + '?media=' + media.id + (st.doc.brandId ? '&brand=' + st.doc.brandId : '');
            if (thenSchedule) {
                saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library. Opening the Scheduler…';
                setTimeout(() => (location.href = sched.href), 700);
            }
        } catch (e) {
            saveRow.innerHTML = '<span class="text-danger"><i class="bx bx-error-circle"></i> Not saved to the library: ' + esc(e.message) + ' (Download still works.)</span>';
        }
    }

    // ------------------------------------------------------------------
    // Boot
    // ------------------------------------------------------------------

    function boot() {
        if (EMBED) {
            const doc = bridge && bridge.doc ? bridge.doc() : null;
            if (!doc || !Array.isArray(doc.layers)) {
                root.innerHTML = '<div class="d-flex align-items-center justify-content-center h-100 text-white-50 p-4 text-center">Open this from the AI post maker (Studio &gt; AI post maker).</div>';
                return;
            }
            ((bridge.photos && bridge.photos()) || []).forEach((m) => D.addPhoto(m));
            st.project = { id: null, name: bridge.name || 'Design', sizeKey: doc.sizeKey, brandId: doc.brandId, themeId: doc.themeId || null, doc };
            // the maker takes the last change before it moves on
            bridge.flush = () => {
                if (st.dirty) save(true);
            };
        } else if (!st.project) {
            startScreen();
            return;
        }
        loadDoc();
        layout();
        wire();
        showTab('templates');
        renderInspector();
        renderUndo();
        fit();
        autoExport();
    }

    /** ?export=jpg|png[&schedule=1]: the Scheduler sent a design that has no exported image yet. */
    function autoExport() {
        let q;
        try { q = new URLSearchParams(location.search); } catch (e) { return; }
        const kind = q.get('export');
        if (kind !== 'jpg' && kind !== 'png') return;
        const thenSchedule = q.get('schedule') === '1';
        q.delete('export');
        q.delete('schedule');
        try { history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q.toString() : '') + location.hash); } catch (e) { /* a reload would export again */ }
        setTimeout(() => exportImage(kind, thenSchedule), 400);
    }

    D.debug = { st, select, change, applyTemplate, setBrand, setSize, exportImage, bounds, placed, startCrop, endCrop };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
