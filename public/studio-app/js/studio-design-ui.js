/*
 * DS AXIS Studio: the Post designer's screen. Start (company → size →
 * template), then the workspace: panels (templates, text, elements, photos,
 * brand, AI), the canvas with move / resize / rotate handles and snapping,
 * the inspector and layers, autosave, and export to the library (JPG/PNG).
 * Drawing is studio-design.js (Studio.D).
 *
 * 2026-12-14: rulers (in the design's pixels), a grid, centre lines and
 * thirds (View menu, Shift+R / Shift+G, kept in localStorage), snapping with
 * guide lines to the grid, the centre, the edges and the other parts (Alt
 * moves freely), drawn on their own layer so they are never in an export or
 * a thumbnail; ?back= (a path on this site) for the Back button; the AI tab
 * keeps the prompt and shows the words it wrote in their own boxes ("Use
 * this", "Write again"); inside the AI post maker the designer fills the
 * whole window with the same top bar, its Back to Pick and Next buttons.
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
    // where Back goes: ?back= (checked on the server: a path on this site), else the Studio
    const BACK = !EMBED && C.back ? C.back : null;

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
        layoutPick: false, // the change being made is the post maker's own layout (it stays "untouched")
        // the AI tab's boxes live here, so switching tabs keeps them
        ai: { topic: '', words: null, busy: false, error: '', imgPrompt: '' },
        postPick: false, // the Photos tab is picking the post's own photo (post maker)
    };

    /*
     * Rulers, grid and guides (2026-12-14, the user: "add a ruler and grid
     * feature to align things better"). Kept in the browser for next time.
     */
    const MAX_PAGES = 20; // a design's pages: the most photos a post takes (StudioSchedulerController::MAX_FILES)
    const VIEW_KEY = 'studio-design-view-v1';
    const GRID_SIZES = [20, 40, 60, 90, 120];
    const RULER = 20; // px: the rulers' thickness
    const view = Object.assign({ rulers: true, grid: false, gridSize: 60, center: false, thirds: false, snap: true }, (() => {
        try {
            return JSON.parse(localStorage.getItem(VIEW_KEY) || '{}') || {};
        } catch (e) {
            return {};
        }
    })());
    if (GRID_SIZES.indexOf(Number(view.gridSize)) === -1) view.gridSize = 60;
    function saveView() {
        try {
            const keep = Object.assign({}, view);
            delete keep.paintMenu;
            localStorage.setItem(VIEW_KEY, JSON.stringify(keep));
        } catch (e) { /* private mode: it still works, it just won't be remembered */ }
    }
    /** An address of the designer that keeps ?back= (so its Back still goes there). */
    const withBack = (url) => (BACK ? url + (url.indexOf('?') === -1 ? '?' : '&') + 'back=' + encodeURIComponent(BACK) : url);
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
                + '<div class="sd-start-head"><a href="' + esc(BACK || C.routes.studio) + '" class="se-icon" title="' + esc(BACK ? C.backLabel || 'Back' : 'Back to Studio') + '"><i class="bx bx-arrow-back"></i></a><h4>Design a post</h4><span>Branded images for your social media, ready in a minute.</span></div>'
                + '<div class="sd-step"><b>1. Company</b><div class="sd-brands">' + brandList.map((b) => {
                    const t = C.themes.find((x) => Number(x.id) === Number(b.themeId)) || C.themes[0];
                    return '<button type="button" data-brand="' + b.id + '" class="' + (Number(b.id) === Number(pick.brandId) ? 'is-on' : '') + '">'
                        + brandIcon(b, 'sw')
                        + '<span><b>' + esc(b.name) + '</b><small>' + esc(t.name) + ' look</small></span></button>';
                }).join('') + '</div></div>'
                + '<div class="sd-step"><b>2. Size</b><div class="sd-sizes">' + Object.entries(C.sizes).map(([k, s]) => '<button type="button" data-size="' + k + '" class="' + (k === pick.sizeKey ? 'is-on' : '') + '">'
                    + '<span class="shape" style="aspect-ratio:' + s.width + '/' + s.height + '"></span><b><i class="bx ' + esc(s.icon) + '"></i> ' + esc(s.label) + '</b><small>' + s.width + '×' + s.height + ' · ' + esc(s.ratio) + '</small></button>').join('') + '</div></div>'
                + '<div class="sd-step"><b>3. Template</b> <small class="text-white-50">in ' + esc(brand ? brand.name : '') + '\'s colours, fonts and logo, or start from blank</small><div id="sdStartTpls"></div></div>'
                + '<div class="sd-start-go"><button type="button" class="btn btn-outline-light btn-lg me-2" id="sdBlank" title="An empty white page in this size, to build on yourself"><i class="bx bx-square me-1"></i>Start from blank</button>'
                + '<button type="button" class="btn btn-primary btn-lg" id="sdCreate"><i class="bx bx-right-arrow-alt me-1"></i>Start designing</button></div>'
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
            const create = async (e, template) => {
                const btn = e.currentTarget;
                const was = btn.innerHTML;
                root.querySelectorAll('#sdCreate, #sdBlank').forEach((b) => (b.disabled = true));
                btn.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i>Opening…';
                const doc = D.fromTemplate(template, size.width, size.height, null, pick.brandId);
                doc.brandId = pick.brandId;
                doc.themeId = brand ? brand.themeId : null;
                doc.sizeKey = pick.sizeKey;
                try {
                    const res = await Studio.api('POST', C.routes.designCreate, { sizeKey: pick.sizeKey, brandId: pick.brandId, doc: JSON.stringify(doc) });
                    window.location.href = withBack(res.data.url);
                } catch (err) {
                    Studio.toast('error', err.message);
                    root.querySelectorAll('#sdCreate, #sdBlank').forEach((b) => (b.disabled = false));
                    btn.innerHTML = was;
                }
            };
            root.querySelector('#sdCreate').onclick = (e) => create(e, pick.template);
            root.querySelector('#sdBlank').onclick = (e) => create(e, 'empty');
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
        if (!EMBED && Array.isArray(doc.pages) && doc.pages.length > 1) {
            // a design of several pages opens on page 1 (the one it keeps on top)
            doc.pages = doc.pages.slice(0, MAX_PAGES).map((p) => (p && typeof p === 'object' ? p : {}));
            for (const p of doc.pages) {
                p.layers = Array.isArray(p.layers) ? p.layers : [];
                for (const L of p.layers) L.id = L.id || Studio.uid('l');
            }
            doc.page = 0;
            Object.assign(doc, clone(doc.pages[0]));
        } else {
            delete doc.pages;
            delete doc.page;
        }
        doc.bg = doc.bg || { fill: 'primary' };
        for (const L of doc.layers) L.id = L.id || Studio.uid('l');
        st.doc = doc;
    }

    /** The View menu: rulers, grid (and its size), centre lines, thirds, snapping. */
    function viewMenu() {
        const row = (k, label, key) => '<label class="sd-vrow"><input type="checkbox" class="form-check-input mt-0" data-view="' + k + '"> <span>' + label + '</span>' + (key ? '<kbd>' + key + '</kbd>' : '') + '</label>';
        return '<div class="dropdown sd-view"><button type="button" class="se-icon" id="sdViewBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Rulers, grid and guides" aria-label="Rulers, grid and guides"><i class="bx bx-ruler"></i></button>'
            + '<div class="dropdown-menu dropdown-menu-end sd-view-menu">'
            + '<h6 class="dropdown-header">Rulers and grid</h6>'
            + row('rulers', 'Rulers', 'Shift R')
            + row('grid', 'Grid', 'Shift G')
            + '<div class="sd-vsizes" role="group" aria-label="Grid size">' + GRID_SIZES.map((n) => '<button type="button" data-gsize="' + n + '">' + n + '</button>').join('') + '<small>px</small></div>'
            + row('center', 'Centre lines')
            + row('thirds', 'Thirds')
            + '<div class="dropdown-divider"></div>'
            + row('snap', 'Snap to the grid, centre, edges and other parts')
            + '<p class="sd-vhint">Hold <kbd>Alt</kbd> while you drag to place it freely. These lines are only here to help: they are never in the picture.</p>'
            + '</div></div>';
    }

    function layout() {
        const size = sizeOf(st.doc.sizeKey);
        const sizeChip = '<button type="button" class="se-chip" id="sdSizeChip" title="' + (EMBED ? 'The size the post maker makes it in' : 'Change the size') + '"><i class="bx ' + esc(size.icon) + '"></i> ' + esc(size.label) + ' · ' + size.width + '×' + size.height + '</button>';
        const undoRedo = '<button type="button" class="se-icon" id="sdUndo" title="Undo (Ctrl+Z)" aria-label="Undo"><i class="bx bx-undo"></i></button>'
            + '<button type="button" class="se-icon" id="sdRedo" title="Redo (Ctrl+Shift+Z)" aria-label="Redo"><i class="bx bx-redo"></i></button>';
        let top;
        if (EMBED) {
            // the AI post maker's step 3: the same bar, with its own way back and on
            const b = brandById(st.doc.brandId);
            top = '<div class="se-top">'
                + '<button type="button" class="sd-back" id="sdBack" title="Step 2: the designs and the captions"><i class="bx bx-arrow-back"></i><span>Back to Pick</span></button>'
                + '<input id="sdName" class="se-name" maxlength="150" value="' + esc(st.project.name) + '" aria-label="Post title" title="The post\'s title (only you see it)">'
                + sizeChip
                + '<span class="sd-brand-pick is-fixed" title="Picked in step 1: the captions are written for it">' + brandIcon(b, 'sd-brand-ic') + '<b>' + esc(b ? b.name : '') + '</b></span>'
                + '<div class="se-grow"></div>'
                + viewMenu()
                + '<span id="sdSave" class="se-save is-saved"><i class="bx bx-check-circle"></i> Kept in your post</span>'
                + undoRedo
                + '<button type="button" class="btn btn-primary btn-sm sd-next" id="sdNext" title="Step 4: the words on the picture and the captions">Next: Words &amp; captions<i class="bx bx-right-arrow-alt ms-1"></i></button>'
                + '</div>';
        } else {
            top = '<div class="se-top">'
                + (BACK
                    ? '<a href="' + esc(BACK) + '" class="sd-back" id="sdBack" title="Saves first"><i class="bx bx-arrow-back"></i><span>' + esc(C.backLabel || 'Back') + '</span></a>'
                    : '<a href="' + esc(C.routes.studio) + '" class="se-icon" id="sdBack" title="Back to Studio" aria-label="Back to Studio"><i class="bx bx-arrow-back"></i></a>')
                + '<input id="sdName" class="se-name" maxlength="150" value="' + esc(st.project.name) + '" aria-label="Design name">'
                + sizeChip
                + '<label class="sd-brand-pick" title="Company">' + brandIcon(brandById(st.doc.brandId), 'sd-brand-ic') + '<select id="sdBrand">' + brandList.map((b) => '<option value="' + b.id + '"' + (Number(b.id) === Number(st.doc.brandId) ? ' selected' : '') + '>' + esc(b.name) + '</option>').join('') + '</select></label>'
                + '<div class="se-grow"></div>'
                + viewMenu()
                + '<span id="sdSave" class="se-save is-saved"><i class="bx bx-check-circle"></i> Saved</span>'
                + undoRedo
                + '<div class="dropdown"><button type="button" class="btn btn-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown"><i class="bx bx-export me-1"></i>Export</button>'
                + '<ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="#" data-export="jpg"><i class="bx bx-image me-2"></i>JPG (for Instagram & every platform)</a></li>'
                + '<li><a class="dropdown-item" href="#" data-export="png"><i class="bx bx-image-alt me-2"></i>PNG (sharpest)</a></li></ul></div>'
                + '</div>';
        }
        root.innerHTML = top
            + '<div class="se-body">'
            + '<aside class="se-left"><nav class="se-tabs">'
            + [['templates', 'bx-grid-alt', 'Templates'], ['text', 'bx-text', 'Text'], ['elements', 'bx-shape-square', 'Elements'], ['photos', 'bx-image', 'Photos'], ['brand', 'bx-palette', 'Brand'], ['ai', 'bx-bot', 'AI']]
                .map(([k, i, l]) => '<button type="button" data-tab="' + k + '"><i class="bx ' + i + '"></i><span>' + l + '</span></button>').join('')
            + '</nav><div class="se-panel" id="sdPanel"></div></aside>'
            + '<section class="se-center' + (EMBED ? '' : ' sd-has-pages') + '"><div class="se-stage" id="sdStage">'
            + '<canvas class="sd-ruler sd-ruler-h" id="sdRulerH" aria-hidden="true"></canvas><canvas class="sd-ruler sd-ruler-v" id="sdRulerV" aria-hidden="true"></canvas><span class="sd-ruler-corner" title="Rulers in the design\'s pixels"></span>'
            + '<div class="se-canvas-box" id="sdBox"><canvas id="sdCanvas"></canvas><canvas class="sd-overlay" id="sdOverlay" aria-hidden="true"></canvas><div class="se-handles" id="sdHandles"></div></div></div>'
            + (EMBED ? '' : '<div class="sd-pages" id="sdPages"></div>')
            + '<div class="se-transport"><span class="se-timecode" id="sdInfo"></span><div class="se-grow"></div><span class="sd-keys text-white-50 small me-2">Drag to move · <kbd>Alt</kbd> no snapping · double-click a photo to crop · <kbd>Del</kbd> delete · <kbd>Ctrl D</kbd> copy · <kbd>Shift R</kbd> rulers · <kbd>Shift G</kbd> grid</span></div></section>'
            + '<aside class="se-right" id="sdInspector"></aside>'
            + '</div>';
    }

    function wire() {
        canvas = document.getElementById('sdCanvas');
        ctx = canvas.getContext('2d');
        const name = document.getElementById('sdName');
        if (name) name.onchange = (e) => {
            if (EMBED) {
                // the post's title, kept by the maker
                st.project.name = e.target.value.trim() || st.project.name;
                if (bridge && bridge.rename) bridge.rename(st.project.name);
                return;
            }
            st.project.name = e.target.value.trim() || 'Untitled design';
            markDirty();
        };
        const brandPick = document.getElementById('sdBrand');
        if (brandPick) brandPick.onchange = (e) => setBrand(Number(e.target.value));
        const sizeChip = document.getElementById('sdSizeChip');
        if (sizeChip) sizeChip.onclick = () => showTab('templates', true);
        document.getElementById('sdUndo').onclick = undo;
        document.getElementById('sdRedo').onclick = redo;
        const back = document.getElementById('sdBack');
        if (back) back.addEventListener('click', (e) => {
            e.preventDefault();
            leave('back');
        });
        const next = document.getElementById('sdNext');
        if (next) next.onclick = () => leave('next');
        wireView();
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
        renderPages();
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
        const r = view.rulers ? RULER : 0;
        stage.classList.toggle('has-rulers', !!view.rulers);
        const s = Math.min((stage.clientWidth - r - 48) / st.doc.width, (stage.clientHeight - r - 48) / st.doc.height);
        st.scale = Math.max(0.05, s);
        box.style.width = Math.round(st.doc.width * st.scale) + 'px';
        box.style.height = Math.round(st.doc.height * st.scale) + 'px';
        const info = document.getElementById('sdInfo');
        if (info) info.textContent = st.doc.width + '×' + st.doc.height + ' · ' + Math.round(st.scale * 100) + '%';
        drawOverlay();
        renderHandles();
    }

    // ------------------------------------------------------------------
    // Rulers, grid, centre lines and thirds (2026-12-14). They are drawn on
    // their own canvases over the design, never into it: exports, thumbnails
    // and the post maker's previews draw the design alone.
    // ------------------------------------------------------------------

    function wireView() {
        const menu = root.querySelector('.sd-view-menu');
        if (!menu) return;
        const paint = () => {
            menu.querySelectorAll('[data-view]').forEach((cb) => (cb.checked = !!view[cb.getAttribute('data-view')]));
            menu.querySelectorAll('[data-gsize]').forEach((b) => {
                b.classList.toggle('is-on', Number(b.getAttribute('data-gsize')) === Number(view.gridSize));
                b.disabled = !view.grid;
            });
            const btn = document.getElementById('sdViewBtn');
            if (btn) btn.classList.toggle('is-on', !!(view.rulers || view.grid || view.center || view.thirds));
        };
        menu.querySelectorAll('[data-view]').forEach((cb) => cb.addEventListener('change', () => {
            setView(cb.getAttribute('data-view'), cb.checked);
            paint();
        }));
        menu.querySelectorAll('[data-gsize]').forEach((b) => (b.onclick = () => {
            view.gridSize = Number(b.getAttribute('data-gsize'));
            setView('grid', true);
            paint();
        }));
        view.paintMenu = paint;
        paint();
    }

    function setView(k, on) {
        view[k] = !!on;
        saveView();
        if (view.paintMenu) view.paintMenu();
        fit();
    }

    function drawOverlay() {
        const c = document.getElementById('sdOverlay');
        const box = document.getElementById('sdBox');
        if (!c || !box || !st.doc) return;
        const on = view.grid || view.center || view.thirds;
        c.style.display = on ? '' : 'none';
        if (!on) return;
        const dpr = window.devicePixelRatio || 1;
        const w = parseFloat(box.style.width) || box.clientWidth, h = parseFloat(box.style.height) || box.clientHeight;
        c.width = Math.max(1, Math.round(w * dpr));
        c.height = Math.max(1, Math.round(h * dpr));
        const g = c.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        g.clearRect(0, 0, w, h);
        const s = st.scale, W = st.doc.width, H = st.doc.height;
        // a dark edge under each line: they show on light and dark designs alike
        g.shadowColor = 'rgba(0,0,0,.45)';
        g.shadowOffsetX = 1;
        g.shadowOffsetY = 1;
        g.lineWidth = 1;
        const lines = (xs, ys, color, dash) => {
            g.strokeStyle = color;
            g.setLineDash(dash || []);
            g.beginPath();
            xs.forEach((x) => {
                const p = Math.round(x * s) + 0.5;
                g.moveTo(p, 0);
                g.lineTo(p, h);
            });
            ys.forEach((y) => {
                const p = Math.round(y * s) + 0.5;
                g.moveTo(0, p);
                g.lineTo(w, p);
            });
            g.stroke();
        };
        if (view.grid) {
            const n = Number(view.gridSize) || 60;
            const xs = [], ys = [];
            for (let x = n; x < W - 0.5; x += n) xs.push(x);
            for (let y = n; y < H - 0.5; y += n) ys.push(y);
            // too close together to see on this screen: every other line
            const skip = n * s < 6 ? Math.ceil(6 / (n * s)) : 1;
            lines(xs.filter((x, i) => (i + 1) % skip === 0), ys.filter((y, i) => (i + 1) % skip === 0), 'rgba(160,176,255,.55)');
        }
        if (view.thirds) lines([W / 3, W * 2 / 3], [H / 3, H * 2 / 3], 'rgba(255,209,102,.95)', [6, 4]);
        if (view.center) lines([W / 2], [H / 2], 'rgba(255,79,216,.95)', [6, 4]);
    }

    let mouseAt = null; // design pixels under the mouse, for the rulers
    let rulerFrame = 0;
    function rulersSoon() {
        if (!rulerFrame) rulerFrame = requestAnimationFrame(() => {
            rulerFrame = 0;
            drawRulers();
        });
    }
    function drawRulers() {
        const stage = document.getElementById('sdStage');
        const box = document.getElementById('sdBox');
        const hC = document.getElementById('sdRulerH'), vC = document.getElementById('sdRulerV');
        if (!stage || !box || !hC || !vC || !view.rulers || !st.doc) return;
        const sr = stage.getBoundingClientRect(), br = box.getBoundingClientRect();
        const L = selected(), b = L && !L.hidden ? bounds.get(L.id) : null;
        let span = null;
        if (b) {
            // the part's extent (a turned part: the box around it)
            const r = (b.rot || 0) * Math.PI / 180, cw = Math.abs(Math.cos(r)), sw = Math.abs(Math.sin(r));
            const ew = b.w * cw + b.h * sw, eh = b.w * sw + b.h * cw;
            span = { x: b.x + b.w / 2 - ew / 2, w: ew, y: b.y + b.h / 2 - eh / 2, h: eh };
        }
        paintRuler(hC, 'h', sr.width - RULER, br.left - sr.left - RULER, st.doc.width, span && [span.x, span.w], mouseAt && mouseAt.x);
        paintRuler(vC, 'v', sr.height - RULER, br.top - sr.top - RULER, st.doc.height, span && [span.y, span.h], mouseAt && mouseAt.y);
    }
    /** One ruler: len (CSS px) along, o = where the design's 0 is, in design pixels at st.scale. */
    function paintRuler(c, dir, len, o, max, span, mouse) {
        const dpr = window.devicePixelRatio || 1, s = st.scale, T = RULER;
        len = Math.max(1, Math.round(len));
        const cw = dir === 'h' ? len : T, ch = dir === 'h' ? T : len;
        if (c.width !== Math.round(cw * dpr) || c.height !== Math.round(ch * dpr)) {
            c.width = Math.round(cw * dpr);
            c.height = Math.round(ch * dpr);
        }
        const g = c.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        g.clearRect(0, 0, cw, ch);
        // along = position on the ruler (CSS px), across = 0 (far side) .. T (the side next to the design)
        const rect = (a0, a1, c0, c1) => (dir === 'h' ? g.fillRect(a0, c0, a1 - a0, c1 - c0) : g.fillRect(c0, a0, c1 - c0, a1 - a0));
        const line = (a, c0, c1) => {
            g.beginPath();
            if (dir === 'h') {
                g.moveTo(Math.round(a) + 0.5, c0);
                g.lineTo(Math.round(a) + 0.5, c1);
            } else {
                g.moveTo(c0, Math.round(a) + 0.5);
                g.lineTo(c1, Math.round(a) + 0.5);
            }
            g.stroke();
        };
        g.fillStyle = '#161922';
        rect(0, len, 0, T);
        // the design's own stretch is lighter
        g.fillStyle = '#232838';
        rect(Math.max(0, o), Math.min(len, o + max * s), 0, T);
        if (span) {
            g.fillStyle = 'rgba(85,110,230,.55)';
            rect(o + span[0] * s, o + (span[0] + span[1]) * s, 0, T);
        }
        // ticks: a number at least every 50 CSS px
        const steps = [1, 2, 5, 10, 20, 25, 50, 100, 200, 250, 500, 1000, 2000];
        const step = steps.find((v) => v * s >= 50) || 5000;
        const minor = (step / 5) * s >= 5 ? step / 5 : step / 2;
        const from = Math.floor(-o / s / minor) * minor, to = (len - o) / s;
        g.strokeStyle = '#5c6378';
        g.lineWidth = 1;
        g.fillStyle = '#a7aec0';
        g.font = '9.5px system-ui, -apple-system, "Segoe UI", sans-serif';
        g.textBaseline = 'top';
        for (let v = from; v <= to; v += minor) {
            const a = o + v * s;
            const major = Math.abs(v / step - Math.round(v / step)) < 1e-6;
            line(a, major ? 0 : T * 0.62, T);
            if (major) {
                const label = String(Math.round(v));
                if (dir === 'h') g.fillText(label, Math.round(a) + 3, 2);
                else {
                    g.save();
                    g.translate(2, Math.round(a) - 3);
                    g.rotate(-Math.PI / 2);
                    g.fillText(label, 0, 0);
                    g.restore();
                }
            }
        }
        if (mouse !== null && mouse !== undefined) {
            g.strokeStyle = '#ff4fd8';
            line(o + mouse * s, 0, T);
        }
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
            // the post maker's layout, as drawn from the words, until something is changed by hand
            if (!st.layoutPick && st.doc.untouched) {
                delete st.doc.untouched;
                makerLayoutsSoon();
            }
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
        renderPagesSoon();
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
        makerLayoutsSoon(); // undo / redo may go to or from a layout as drawn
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
        renderPages();
    }
    function renderUndo() {
        document.getElementById('sdUndo').disabled = !st.undo.length;
        document.getElementById('sdRedo').disabled = !st.redo.length;
    }

    let saveTimer = null;
    function markDirty() {
        st.dirty = true;
        st.thumbStale = true;
        clearTimeout(saveTimer);
        saveState('unsaved');
        if (EMBED) {
            saveTimer = setTimeout(save, 250);
            return;
        }
        saveTimer = setTimeout(save, 1500);
    }
    function saveState(s, text) {
        const el = document.getElementById('sdSave');
        if (!el) return;
        const map = EMBED
            // in the post maker every change goes straight into the post (kept in the browser)
            ? { unsaved: ['bx-loader-alt bx-spin', 'Keeping…'], saving: ['bx-loader-alt bx-spin', 'Keeping…'], saved: ['bx-check-circle', 'Kept in your post'], error: ['bx-error-circle', text || 'Not kept'] }
            : { unsaved: ['bx-pencil', 'Unsaved changes'], saving: ['bx-loader-alt bx-spin', 'Saving…'], saved: ['bx-check-circle', 'Saved'], error: ['bx-error-circle', text || 'Not saved'] };
        el.className = 'se-save is-' + s;
        el.innerHTML = '<i class="bx ' + map[s][0] + '"></i> ' + esc(map[s][1]);
    }
    function thumbData() {
        try {
            let c = canvas;
            if (st.crop || (pageCount() > 1 && st.doc.page !== 0)) {
                // not with the faint cut-off part of crop mode; page 1 when another page is open
                c = document.createElement('canvas');
                c.width = canvas.width;
                c.height = canvas.height;
                D.render(c.getContext('2d'), pageDocs()[0], { editing: true });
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
            saveState('saved');
            return;
        }
        if (st.saving) {
            saveTimer = setTimeout(save, 700);
            return;
        }
        if (!st.dirty && !force) return;
        st.saving = true;
        saveState('saving');
        const json = JSON.stringify(savedDoc(st.doc));
        try {
            const withThumb = force || Date.now() - st.savedAt > 30000;
            await Studio.api('POST', C.routes.designSave, {
                id: st.project.id, name: st.project.name, sizeKey: st.doc.sizeKey, brandId: st.doc.brandId, themeId: st.doc.themeId || null,
                doc: json, thumb: withThumb ? thumbData() : null,
            });
            st.savedAt = Date.now();
            const now = JSON.stringify(savedDoc(st.doc));
            if (withThumb && now === json) st.thumbStale = false;
            if (now === json) st.dirty = false;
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

    /** Saves what is waiting (and the small picture); true when everything is saved. */
    async function saveNow() {
        for (let i = 0; i < 150 && st.saving; i++) await Studio.sleep(100);
        if (st.dirty || st.thumbStale) await save(true);
        for (let i = 0; i < 150 && st.saving; i++) await Studio.sleep(100);
        return !st.dirty;
    }

    /**
     * Back (and, in the post maker, Next): nothing is lost on the way. The
     * plain designer saves first, then goes back where it was opened from
     * (?back=, e.g. the post's page) or to the Studio.
     */
    let leaving = false;
    async function leave(where) {
        if (st.crop) endCrop(true);
        if (EMBED) {
            save(true);
            const go = bridge && (where === 'next' ? bridge.next : bridge.back);
            if (go) go();
            return;
        }
        if (leaving) return;
        leaving = true;
        const to = BACK || C.routes.studio;
        const btn = document.getElementById('sdBack');
        if (btn) btn.classList.add('is-busy');
        try {
            if (st.dirty || st.thumbStale) saveState('saving');
            if (await saveNow()) {
                location.href = to;
                return;
            }
            const sure = await Studio.confirm('Your last changes are not saved yet. If you go now, they are lost.', { title: 'Leave without saving?', ok: 'Leave anyway', danger: true });
            if (sure) {
                st.dirty = false; // no second question from the browser
                location.href = to;
            }
        } finally {
            leaving = false;
            if (btn) btn.classList.remove('is-busy');
        }
    }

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
            if (pageCount() > 1) {
                fresh.pages = st.doc.pages;
                fresh.page = st.doc.page;
            }
            st.doc = fresh;
            st.sel = null;
        });
        D.fontsFor(st.doc).then(render);
    }

    // ------------------------------------------------------------------
    // Pages (2026-12-24, the user: "in the editor have an option to create more pages since the studio only allows
    // 1 media to be posted whereas posts can be multiple right?"). A design can have up to MAX_PAGES pages, one photo
    // each of a post with several photos (a carousel), in one size and one company. The page being edited lives in
    // doc.bg / doc.layers / doc.template as before (everything else here works on those); doc.pages keeps every page
    // and doc.page says which one is open (its entry there is brought up to date when another page opens or the
    // design is saved). Saved with page 1 on top (savedDoc), so whatever else reads a design sees page 1.
    // ------------------------------------------------------------------

    const clone = (o) => JSON.parse(JSON.stringify(o));
    /** One page of a design: what differs from page to page. */
    const pageOf = (doc) => ({ bg: clone(doc.bg || { fill: 'white' }), layers: clone(doc.layers || []), template: doc.template || null });
    const pageCount = () => (Array.isArray(st.doc.pages) && st.doc.pages.length > 1 ? st.doc.pages.length : 1);
    /** Every page as a design of its own (to draw or export): the design with that page's background and layers. */
    function pageDocs(doc) {
        doc = doc || st.doc;
        if (!Array.isArray(doc.pages) || doc.pages.length < 2) return [doc];
        return doc.pages.map((p, i) => (i === doc.page ? doc : Object.assign({}, doc, { pages: null, page: null }, p)));
    }
    /** The design as it is saved: every page, and page 1 on top. */
    function savedDoc(doc) {
        if (!Array.isArray(doc.pages) || doc.pages.length < 2) {
            if (doc.pages === undefined && doc.page === undefined) return doc;
            const one = Object.assign({}, doc);
            delete one.pages;
            delete one.page;
            return one;
        }
        const pages = doc.pages.map((p, i) => (i === doc.page ? pageOf(doc) : p));
        return Object.assign({}, doc, clone(pages[0]), { pages, page: 0 });
    }
    /** Shows page i: its background, layers and template in place of the page open. */
    function showPage(i) {
        const p = st.doc.pages[i] || {};
        st.doc.bg = clone(p.bg || { fill: 'white' });
        st.doc.layers = clone(Array.isArray(p.layers) ? p.layers : []);
        if (p.template) st.doc.template = p.template;
        else delete st.doc.template;
        for (const L of st.doc.layers) L.id = L.id || Studio.uid('l');
        st.doc.page = i;
        st.sel = null;
    }
    function afterPages() {
        render();
        renderInspector();
        renderLayers();
        renderPages();
        D.fontsFor(st.doc).then(render);
        if (st.tab === 'templates') showTab('templates');
    }
    /** Opens another page (not a change of the design: nothing to undo or save). */
    function goPage(i) {
        if (pageCount() < 2 || i < 0 || i >= st.doc.pages.length || i === st.doc.page) return;
        if (st.crop) endCrop(true);
        st.doc.pages[st.doc.page] = pageOf(st.doc);
        showPage(i);
        afterPages();
    }
    /** A new page after the one open: blank with the same background, an empty white page, or a copy of this page. */
    function addPage(kind) {
        if (pageCount() >= MAX_PAGES) {
            Studio.toast('warning', 'A post takes up to ' + MAX_PAGES + ' photos, so a design has up to ' + MAX_PAGES + ' pages.');
            return;
        }
        if (st.crop) endCrop(true);
        change(() => {
            if (pageCount() < 2) {
                st.doc.pages = [pageOf(st.doc)];
                st.doc.page = 0;
            } else {
                st.doc.pages[st.doc.page] = pageOf(st.doc);
            }
            const page = kind === 'copy' ? pageOf(st.doc)
                : { bg: kind === 'same' ? clone(st.doc.bg || { fill: 'white' }) : { fill: 'white' }, layers: [], template: kind === 'same' ? null : 'empty' };
            if (kind === 'copy') for (const L of page.layers) L.id = Studio.uid('l');
            st.doc.pages.splice(st.doc.page + 1, 0, page);
            showPage(st.doc.page + 1);
        });
        afterPages();
        Studio.toast('success', 'Page ' + (st.doc.page + 1) + ' of ' + pageCount() + (kind === 'copy' ? ': a copy of the page before.' : ' added: pick a template or add text, elements and photos.'));
    }
    function deletePage() {
        if (pageCount() < 2) return;
        if (st.crop) endCrop(true);
        const gone = st.doc.page;
        change(() => {
            st.doc.pages.splice(gone, 1);
            showPage(Math.min(gone, st.doc.pages.length - 1));
            if (st.doc.pages.length < 2) {
                delete st.doc.pages;
                delete st.doc.page;
            }
        });
        afterPages();
        Studio.toast('success', 'Page ' + (gone + 1) + ' deleted. Ctrl+Z brings it back.');
    }
    /** Moves the page open one place left (-1) or right (1). */
    function movePage(dir) {
        const i = pageCount() > 1 ? st.doc.page : -1, j = i + dir;
        if (i < 0 || j < 0 || j >= st.doc.pages.length) return;
        change(() => {
            const pages = st.doc.pages;
            pages[i] = pageOf(st.doc);
            [pages[i], pages[j]] = [pages[j], pages[i]];
            st.doc.page = j;
        });
        renderPages();
    }
    /** The page strip under the picture: a small picture of each page, Add page, and the open page's move / delete. */
    function renderPages() {
        const box = document.getElementById('sdPages');
        if (!box) return;
        const docs = pageDocs();
        const n = docs.length, cur = n > 1 ? st.doc.page : 0;
        const th = 46, tw = Math.max(26, Math.min(92, Math.round(th * st.doc.width / st.doc.height)));
        box.innerHTML = '<div class="sd-pages-list">'
            + docs.map((d, i) => '<button type="button" class="sd-page' + (i === cur ? ' is-on' : '') + '" data-page="' + i + '" title="Page ' + (i + 1) + (n > 1 ? ' (Page Up / Page Down)' : '') + '"><canvas width="' + tw + '" height="' + th + '"></canvas><b>' + (i + 1) + '</b></button>').join('')
            + '</div>'
            // outside the list that scrolls, so its menu is not cut off
            + '<div class="dropup"><button type="button" class="sd-page-add" data-bs-toggle="dropdown" aria-expanded="false"' + (n >= MAX_PAGES ? ' disabled title="Up to ' + MAX_PAGES + ' pages: the most photos a post takes"' : ' title="Another page: one more photo of the post"') + '><i class="bx bx-plus"></i><span>Add page</span></button>'
            + '<ul class="dropdown-menu"><li><a class="dropdown-item" href="#" data-addpage="same"><i class="bx bx-square me-2"></i>Blank, same background</a></li>'
            + '<li><a class="dropdown-item" href="#" data-addpage="empty"><i class="bx bx-file-blank me-2"></i>Empty white page</a></li>'
            + '<li><a class="dropdown-item" href="#" data-addpage="copy"><i class="bx bx-copy me-2"></i>Copy of this page</a></li></ul></div>'
            + (n > 1
                ? '<div class="sd-pages-acts"><span>Page ' + (cur + 1) + ' of ' + n + '</span>'
                    + '<button type="button" class="se-icon" data-pmove="-1" title="Move this page left"' + (cur === 0 ? ' disabled' : '') + '><i class="bx bx-chevron-left"></i></button>'
                    + '<button type="button" class="se-icon" data-pmove="1" title="Move this page right"' + (cur === n - 1 ? ' disabled' : '') + '><i class="bx bx-chevron-right"></i></button>'
                    + '<button type="button" class="se-icon" data-pdel title="Delete this page (Ctrl+Z brings it back)" aria-label="Delete this page"><i class="bx bx-trash"></i></button></div>'
                : '<div class="sd-pages-acts"><span class="sd-pages-hint">A post with several photos (a carousel)? Add a page for each.</span></div>');
        docs.forEach((d, i) => {
            const c = box.querySelector('[data-page="' + i + '"] canvas');
            if (c) thumb(c, d, tw);
        });
        box.querySelectorAll('[data-page]').forEach((b) => (b.onclick = () => goPage(Number(b.getAttribute('data-page')))));
        box.querySelectorAll('[data-addpage]').forEach((a) => a.addEventListener('click', (e) => {
            e.preventDefault();
            addPage(a.getAttribute('data-addpage'));
        }));
        box.querySelectorAll('[data-pmove]').forEach((b) => (b.onclick = () => movePage(Number(b.getAttribute('data-pmove')))));
        const del = box.querySelector('[data-pdel]');
        if (del) del.onclick = deletePage;
    }
    /** After a change: the open page's small picture drawn again (all of them when the pages changed). */
    let pagesTimer = null;
    function renderPagesSoon() {
        clearTimeout(pagesTimer);
        pagesTimer = setTimeout(() => {
            const box = document.getElementById('sdPages');
            if (!box) return;
            const n = pageCount(), cur = n > 1 ? st.doc.page : 0;
            const btns = box.querySelectorAll('[data-page]');
            if (btns.length !== n || !btns[cur] || !btns[cur].classList.contains('is-on')) return renderPages();
            const c = btns[cur].querySelector('canvas');
            if (c) thumb(c, st.doc, c.width);
        }, 350);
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

    /** The post maker's layouts for this post (its words drawn in each), and the way back to the one picked. */
    function makerLayouts(panel) {
        const host = panel.querySelector('#sdMkLayouts');
        if (!host || !bridge || !bridge.layouts) return;
        // the layout the design is drawn in (the maker hears of a change a moment later)
        const cur = st.doc.template || (bridge.template ? bridge.template() : null);
        const key = (st.doc.untouched ? 'u|' : 'e|') + cur;
        if (host.getAttribute('data-for') === key && host.firstChild) return; // as it is
        host.setAttribute('data-for', key);
        const list = bridge.layouts() || [];
        const tw = 130, th = Math.round(tw * st.doc.height / st.doc.width);
        host.innerHTML = '<label class="se-lab mt-0">Layouts for this post</label>'
            + '<p class="se-hint mb-2">Your words, drawn in each layout that suits this kind of post. Picking one starts the design again from it: <kbd>Ctrl Z</kbd> brings yours back.</p>'
            + (st.doc.untouched ? '' : '<button type="button" class="btn btn-sm btn-outline-light w-100 mb-2" id="sdMkReset" title="The layout as drawn from your words, without your changes"><i class="bx bx-reset me-1"></i>Back to the layout as drawn</button>')
            + '<div class="sd-tpls small">' + list.map((l) => '<button type="button" data-mklayout="' + esc(l.key) + '" class="' + (l.key === cur && st.doc.untouched ? 'is-on' : '') + '"><canvas width="' + tw + '" height="' + th + '"></canvas><b>' + esc(l.label) + '</b></button>').join('') + '</div>';
        host.querySelectorAll('[data-mklayout]').forEach((b) => {
            try {
                thumb(b.querySelector('canvas'), bridge.layoutDoc(b.getAttribute('data-mklayout')), tw);
            } catch (e) { /* drawn when it can be */ }
            b.onclick = () => useMakerLayout(b.getAttribute('data-mklayout'));
        });
        const reset = host.querySelector('#sdMkReset');
        if (reset) reset.onclick = () => useMakerLayout(cur, true);
    }

    /** The maker's layouts box again (its "Back to the layout as drawn" and the one picked), when Templates is open. */
    function makerLayoutsSoon() {
        if (!EMBED || st.tab !== 'templates') return;
        setTimeout(() => {
            const panel = document.getElementById('sdPanel');
            if (panel && st.tab === 'templates') makerLayouts(panel);
        }, 0);
    }

    /** The post maker's layout, drawn from the words (undoable: the design before it is one Ctrl+Z away). */
    function useMakerLayout(key, reset) {
        const fresh = bridge && bridge.layoutDoc ? bridge.layoutDoc(key) : null;
        if (!fresh || !Array.isArray(fresh.layers)) return;
        if (st.crop) endCrop(true);
        for (const L of fresh.layers) L.id = L.id || Studio.uid('l');
        st.layoutPick = true;
        try {
            change(() => {
                fresh.width = st.doc.width;
                fresh.height = st.doc.height;
                fresh.sizeKey = st.doc.sizeKey;
                fresh.brandId = st.doc.brandId;
                fresh.themeId = st.doc.themeId;
                fresh.untouched = true;
                st.doc = fresh;
                st.sel = null;
            });
        } finally {
            st.layoutPick = false;
        }
        D.fontsFor(st.doc).then(render);
        showTab('templates');
        Studio.toast('success', (reset ? 'Back to the layout as drawn from your words.' : 'Laid out again from your words.') + ' Ctrl+Z brings your design back.');
    }

    function panelTemplates(panel, focusSizes) {
        const size = sizeOf(st.doc.sizeKey);
        panel.innerHTML = '<div class="se-ph"><h6>Templates</h6></div>'
            + (EMBED && bridge && bridge.layouts ? '<div class="se-box mt-0 mb-3" id="sdMkLayouts"></div><label class="se-lab">All templates</label>' : '')
            + '<p class="se-hint mb-2">In this company\'s look. Picking one keeps the words and photos you already wrote.</p>'
            + '<div id="sdTpls"></div>'
            + (EMBED
                // one design, every size: the post maker lays it out for each platform in its last step
                ? '<div class="se-box mt-3" id="sdSizes"><label class="se-lab">Size</label><div class="sd-size-list"><button type="button" class="is-on" disabled><i class="bx ' + esc(size.icon) + '"></i> ' + esc(size.label) + ' <small>' + size.width + '×' + size.height + '</small></button></div>'
                    + '<p class="se-hint">You design it once, in this size. Step 5 (Every format) lays it out for each platform\'s size and makes the files, so there is no size list or Export here.</p></div>'
                : '<div class="se-box mt-3" id="sdSizes"><label class="se-lab">Size</label><div class="sd-size-list">' + Object.entries(C.sizes).map(([k, s]) => '<button type="button" data-size="' + k + '" class="' + (k === st.doc.sizeKey ? 'is-on' : '') + '"><i class="bx ' + esc(s.icon) + '"></i> ' + esc(s.label) + ' <small>' + s.width + '×' + s.height + '</small></button>').join('') + '</div>'
                    + '<p class="se-hint">After a size change, pick the template again to lay it out for the new shape.</p></div>');
        makerLayouts(panel);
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
            + '<label class="se-lab mt-3">Brand decoration</label><button type="button" class="btn btn-sm btn-outline-light w-100" data-deco="1"><i class="bx bx-star me-1"></i>Glows, sparkles or triangles, in the brand look</button>'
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

    /** In the post maker: the post's own photo (the AI read it for the captions; it is saved with the post). */
    function postPhotoBox() {
        if (!EMBED || !bridge || !bridge.setPhoto) return '';
        const p = bridge.postPhoto ? bridge.postPhoto() : null;
        return '<div class="se-box mt-0 mb-3 sd-postphoto"><label class="se-lab mt-0">The post\'s photo</label>'
            + '<div class="d-flex align-items-center gap-2">' + (p ? '<img src="' + esc(p.thumb || p.url) + '" alt="The post\'s photo">' : '<span class="sd-postphoto-none"><i class="bx bx-image"></i></span>')
            + '<p class="se-hint m-0">' + (p ? 'It goes into the post\'s photo boxes, the AI wrote the captions for it, and it is saved with the post.' : 'No photo: the design uses the company\'s own look.') + '</p></div>'
            + (st.postPick ? '<div class="alert alert-info py-1 px-2 small text-dark mt-2 mb-0">Pick the post\'s new photo below (<i class="bx bx-check"></i>), or upload one. <a href="#" id="sdPostPickCancel">Cancel</a></div>'
                : '<div class="d-flex flex-wrap gap-2 mt-2"><button type="button" class="btn btn-sm btn-outline-light flex-fill" id="sdPostPick"><i class="bx bx-image me-1"></i>' + (p ? 'Change it' : 'Add a photo') + '</button>'
                    + (p ? '<button type="button" class="btn btn-sm btn-outline-light" id="sdPostNone" title="No photo: the photo boxes are hidden"><i class="bx bx-x me-1"></i>No photo</button>' : '') + '</div>')
            + '</div>';
    }

    /** The post maker changes the post's photo (and the design with it), then hands the design back. */
    function setPostPhoto(m) {
        st.postPick = false;
        save(true); // the maker works from the latest design
        bridge.setPhoto(m || null);
    }

    function panelPhotos(panel) {
        const list = Array.from(D.photos.values()).sort((a, b) => b.id - a.id);
        const target = st.replaceTarget && layer(st.replaceTarget);
        const pickPost = EMBED && st.postPick;
        panel.innerHTML = '<div class="se-ph"><h6>Photos</h6><label class="btn btn-sm btn-primary mb-0"><i class="bx bx-upload me-1"></i>Upload<input type="file" id="sdUp" accept="image/*" multiple hidden></label></div>'
            + postPhotoBox()
            + (pickPost ? '' : target ? '<div class="alert alert-info py-1 px-2 small text-dark">Pick the photo for the selected box. <a href="#" id="sdCancelReplace">Cancel</a></div>' : '<p class="se-hint mb-2">Click a photo to add it, or use it as the background.</p>')
            + '<div id="sdUpList"></div>'
            + '<div class="se-grid">' + (list.length ? list.map((m) => '<div class="se-card" data-ph="' + m.id + '"><div class="pic"><img src="' + esc(m.thumb || m.url) + '" alt="" loading="lazy"></div><div class="nm">' + esc(m.name) + '</div>'
                + '<div class="acts" style="opacity:1">' + (pickPost ? '<button type="button" data-phpost="' + m.id + '" title="Make it the post\'s photo"><i class="bx bx-check"></i></button>'
                    : '<button type="button" data-phadd="' + m.id + '" title="' + (target ? 'Use in the box' : 'Add as a photo') + '"><i class="bx ' + (target ? 'bx-check' : 'bx-plus') + '"></i></button><button type="button" data-phbg="' + m.id + '" title="Use as the background"><i class="bx bx-landscape"></i></button>') + '</div></div>').join('')
                : '<div class="se-empty"><i class="bx bx-image"></i>No photos yet. Upload one, or make one with AI.</div>') + '</div>';
        const cancel = panel.querySelector('#sdCancelReplace');
        if (cancel) cancel.onclick = (e) => {
            e.preventDefault();
            st.replaceTarget = null;
            panelPhotos(panel);
        };
        const postPick = panel.querySelector('#sdPostPick');
        if (postPick) postPick.onclick = () => {
            st.postPick = true;
            st.replaceTarget = null;
            panelPhotos(panel);
        };
        const postCancel = panel.querySelector('#sdPostPickCancel');
        if (postCancel) postCancel.onclick = (e) => {
            e.preventDefault();
            st.postPick = false;
            panelPhotos(panel);
        };
        const postNone = panel.querySelector('#sdPostNone');
        if (postNone) postNone.onclick = async () => {
            if (await Studio.confirm('The post goes without a photo: its photo boxes are hidden, and the captions stay as they are.', { title: 'No photo for this post?', ok: 'No photo' })) setPostPhoto(null);
        };
        panel.querySelectorAll('[data-phpost]').forEach((b) => (b.onclick = () => {
            const m = D.photos.get(Number(b.getAttribute('data-phpost')));
            if (m) setPostPhoto(m);
        }));
        panel.querySelectorAll('[data-phadd]').forEach((b) => (b.onclick = () => usePhoto(Number(b.getAttribute('data-phadd')), false)));
        panel.querySelectorAll('[data-phbg]').forEach((b) => (b.onclick = () => usePhoto(Number(b.getAttribute('data-phbg')), true)));
        panel.querySelector('#sdUp').onchange = async (e) => {
            const box = panel.querySelector('#sdUpList');
            let last = null;
            for (const file of Array.from(e.target.files)) {
                const row = document.createElement('div');
                row.className = 'se-up';
                row.innerHTML = '<div class="nm">' + esc(file.name) + '</div><div class="bar"><i></i></div>';
                box.appendChild(row);
                try {
                    const m = await Studio.upload(file, { name: file.name, source: 'upload', kind: 'image', projectId: st.project.id }, (f) => (row.querySelector('i').style.width = Math.round(f * 100) + '%'));
                    D.addPhoto(m);
                    last = m;
                    row.remove();
                } catch (err) {
                    row.innerHTML = '<div class="err">' + esc(err.message) + '</div>';
                }
            }
            // picking the post's photo: the one just uploaded is it
            if (EMBED && st.postPick && last) return setPostPhoto(last);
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

    // the AI's words, as boxes to read and change before they go on the design
    const AI_FIELDS = [['label', 'Label'], ['headline', 'Headline'], ['sub', 'Line under it'], ['body', 'Body text', 'area'], ['points', 'Points (one per line)', 'area'], ['cta', 'Button'],
        ['number', 'Number'], ['quote', 'Quote', 'area'], ['name', 'Who said it'], ['role', 'Their role'], ['date', 'Date'], ['details', 'Details'], ['hashtags', 'Hashtags']];
    const POINT_ROLE = /^point[1-3]$/;
    /** The word boxes this design has (by role), so the result shows what will change. */
    function designRoles() {
        const roles = new Set();
        st.doc.layers.forEach((L) => {
            if (L.hidden) return;
            if (L.type === 'card') roles.add('headline'); // a theme card takes the headline
            if (!L.role) return;
            if (L.type === 'text') roles.add(POINT_ROLE.test(L.role) ? 'points' : L.role === 'month' || L.role === 'day' ? 'date' : L.role);
            else if (L.type === 'list' && L.role === 'points') roles.add('points');
        });
        return roles;
    }

    function panelAi(panel) {
        const brand = brandList.find((b) => Number(b.id) === Number(st.doc.brandId));
        const ai = st.ai;
        panel.innerHTML = '<div class="se-ph"><h6>AI help</h6></div>'
            + '<div class="se-box"><label class="se-lab" for="sdAiTopic"><i class="bx bx-text"></i> Write the words</label>'
            + (C.ai.text ? '<textarea class="form-control form-control-sm" id="sdAiTopic" rows="3" placeholder="Your prompt: what is the post about? e.g. Our new season planner launches Dec 12, free for 30 days">' + esc(ai.topic) + '</textarea>'
                + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="sdAiWrite"' + (ai.busy ? ' disabled' : '') + '>' + (ai.busy ? '<i class="bx bx-loader-alt bx-spin me-1"></i>Writing…' : '<i class="bx bx-magic-wand me-1"></i>' + (ai.words ? 'Write again' : 'Write it for ' + esc(brand ? brand.name : 'the brand'))) + '</button>'
                + '<p class="se-hint">Your prompt stays here: change it and write again as often as you like. Nothing on the design changes until you press <b>Use this</b>.</p>'
                + (ai.error ? '<p class="se-hint text-danger">' + esc(ai.error) + '</p>' : '')
                + '<div id="sdAiResult"></div>'
                : '<p class="se-hint">Add a Claude, OpenAI or Gemini key in <a href="' + esc(C.routes.settings) + '#ai">Settings</a>.</p>')
            + '</div>'
            + '<div class="se-box"><label class="se-lab" for="sdAiPrompt"><i class="bx bx-image"></i> Make a background photo</label>'
            + (C.ai.image.length ? '<textarea class="form-control form-control-sm" id="sdAiPrompt" rows="3" placeholder="e.g. Golden rice field at sunrise, soft light, no people">' + esc(ai.imgPrompt) + '</textarea>'
                + '<select class="form-select form-select-sm mt-2" id="sdAiModel">' + C.ai.image.map((m) => '<option value="' + esc(m.provider + '|' + m.model) + '">' + esc(m.label) + '</option>').join('') + '</select>'
                + '<button type="button" class="btn btn-sm btn-primary w-100 mt-2" id="sdAiImg"><i class="bx bx-image-add me-1"></i>Make it</button><div id="sdAiImgState" class="se-hint mt-2"></div>'
                : '<p class="se-hint">Add an OpenAI or Gemini key in <a href="' + esc(C.routes.settings) + '#ai">Settings</a>.</p>')
            + '</div>';
        const topicBox = panel.querySelector('#sdAiTopic');
        if (topicBox) topicBox.addEventListener('input', () => (ai.topic = topicBox.value));
        const imgBox = panel.querySelector('#sdAiPrompt');
        if (imgBox) imgBox.addEventListener('input', () => (ai.imgPrompt = imgBox.value));
        aiResult(panel);
        const w = panel.querySelector('#sdAiWrite');
        if (w) w.onclick = async () => {
            const topic = topicBox.value.trim();
            if (topic.length < 3) return topicBox.focus();
            ai.topic = topicBox.value;
            ai.busy = true;
            ai.error = '';
            panelAi(panel);
            try {
                const res = await Studio.api('POST', C.routes.aiText, { kind: 'post', topic, brandId: st.doc.brandId, template: ((D.TEMPLATES[st.doc.template] || {}).ai || (D.TEMPLATES[st.doc.template] || {}).label || '').slice(0, 200) });
                ai.words = res.data.words || {};
            } catch (e) {
                ai.error = e.message;
            } finally {
                ai.busy = false;
                if (st.tab === 'ai') panelAi(document.getElementById('sdPanel'));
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

    /** What the AI wrote, in its own boxes (the prompt above stays as typed): change it, then "Use this". */
    function aiResult(panel) {
        const host = panel.querySelector('#sdAiResult');
        const w = st.ai.words;
        if (!host || !w) return;
        const roles = designRoles();
        const filled = (k) => (k === 'points' ? (w.points || []).filter((p) => String(p || '').trim()).length > 0 : String(w[k] || '').trim() !== '');
        const on = AI_FIELDS.filter(([k]) => filled(k) && roles.has(k));
        const off = AI_FIELDS.filter(([k]) => filled(k) && !roles.has(k));
        host.innerHTML = '<div class="sd-ai-result"><div class="d-flex align-items-center mb-1"><label class="se-lab m-0 me-auto"><i class="bx bx-bot"></i> The AI wrote</label>'
            + '<button type="button" class="se-icon sd-ai-x" id="sdAiClear" title="Clear the result" aria-label="Clear the result"><i class="bx bx-x"></i></button></div>'
            + (on.length ? on.map(([k, label, kind]) => {
                const v = k === 'points' ? (w.points || []).join('\n') : String(w[k] || '');
                return '<div class="se-field"><label for="sdAiW_' + k + '">' + esc(label) + '</label>' + (kind === 'area'
                    ? '<textarea class="form-control form-control-sm" rows="' + (k === 'points' ? 3 : 2) + '" id="sdAiW_' + k + '" data-aiw="' + k + '">' + esc(v) + '</textarea>'
                    : '<input class="form-control form-control-sm" id="sdAiW_' + k + '" data-aiw="' + k + '" value="' + esc(v) + '">') + '</div>';
            }).join('') : '<p class="se-hint mt-0">None of these words has a box on this design. Pick a template with a headline (Templates), then use them.</p>')
            + (off.length ? '<p class="se-hint mt-0">Not on this design: ' + esc(off.map(([, l]) => l.replace(/ \(.*\)$/, '')).join(', ')) + '.</p>' : '')
            + '<button type="button" class="btn btn-sm btn-success w-100 mt-2" id="sdAiUse"' + (on.length ? '' : ' disabled') + '><i class="bx bx-check me-1"></i>Use this</button></div>';
        host.querySelectorAll('[data-aiw]').forEach((el) => el.addEventListener('input', () => {
            const k = el.getAttribute('data-aiw');
            w[k] = k === 'points' ? el.value.split('\n').map((p) => p.trim()).filter(Boolean) : el.value;
        }));
        host.querySelector('#sdAiClear').onclick = () => {
            st.ai.words = null;
            panelAi(panel);
        };
        host.querySelector('#sdAiUse').onclick = () => {
            const use = {};
            on.forEach(([k]) => (use[k] = w[k]));
            change(() => D.applyWords(st.doc, use));
            D.fontsFor(st.doc).then(render);
            Studio.toast('success', 'The words are on the design. Ctrl+Z takes them off again.');
        };
    }

    // ------------------------------------------------------------------
    // Inspector and layers
    // ------------------------------------------------------------------

    /*
     * Any colour (2026-12-24, the user: "in the background the only selection of colors is the company's colors,
     * no have options for color picker as well as hex selecto"). Every colour row (the background, text, highlight,
     * outline, box, shape, border) has after the company's colours: the colours you used (this design's own and the
     * last ones picked here, kept in this browser), "Any colour" (the colour picker, drawn live while it is open), a
     * hex field (#1a73e8, 1a73e8 or #17e; Enter or leaving the field uses it) and, in Chrome / Edge, a dropper that
     * takes a colour off the screen (a photo on the page, another website).
     */
    const COLORS_KEY = 'studio-design-colors-v1';
    const COLORS_MAX = 10;
    /** '#abc' / 'abc' / '#aabbcc' / 'rgb(170, 187, 204)' as '#aabbcc', else null. */
    function hexOf(v) {
        const s = String(v || '').trim();
        const m = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(s);
        if (m) return '#' + (m[1].length === 3 ? m[1].split('').map((c) => c + c).join('') : m[1]).toLowerCase();
        const rgb = /^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/i.exec(s);
        return rgb ? '#' + rgb.slice(1, 4).map((n) => Math.min(255, Number(n)).toString(16).padStart(2, '0')).join('') : null;
    }
    function recentColors() {
        try {
            const list = JSON.parse(localStorage.getItem(COLORS_KEY) || '[]');
            return Array.isArray(list) ? list.map(hexOf).filter(Boolean) : [];
        } catch (e) {
            return [];
        }
    }
    function rememberColor(hex) {
        try {
            localStorage.setItem(COLORS_KEY, JSON.stringify([hex].concat(recentColors().filter((c) => c !== hex)).slice(0, COLORS_MAX)));
        } catch (e) { /* private mode: the colour is used, just not remembered */ }
    }
    /** The colours you used: the ones this design has (not the company's), then the last ones picked. */
    function usedColors() {
        const out = [];
        const add = (v) => {
            const hex = typeof v === 'string' && v.charAt(0) === '#' ? hexOf(v.split('@')[0]) : null;
            if (hex && out.indexOf(hex) === -1) out.push(hex);
        };
        const bg = st.doc.bg || {};
        [bg.fill, bg.fill2, bg.tint].forEach(add);
        (st.doc.layers || []).forEach((L) => [L.color, L.hl, L.fill, L.fill2, L.bg, L.stroke && L.stroke.color, L.border && L.border.color].forEach(add));
        recentColors().forEach(add);
        return out.slice(0, COLORS_MAX);
    }
    /** What a colour is in hex as drawn now (a company colour as this company has it). */
    function hexNow(v) {
        const base = String(v || '').split('@')[0];
        return hexOf(base) || hexOf(D.color(st.doc, base)) || '#ffffff';
    }
    function swatchRow(path, current, allowNone) {
        const cur = String(current || '');
        const mine = cur.charAt(0) === '#' ? hexOf(cur.split('@')[0]) : null;
        const hex = cur ? hexNow(cur) : '';
        const used = usedColors();
        return '<div class="sd-colors" data-swpath="' + path + '">'
            + '<div class="sd-swatches small">'
            + (allowNone ? '<button type="button" data-v="" title="None" class="none' + (!current ? ' is-on' : '') + '"><i class="bx bx-block"></i></button>' : '')
            + TOKENS.map(([k, l]) => '<button type="button" data-v="' + k + '" title="' + esc(l) + '" class="' + (cur.split('@')[0] === k ? 'is-on' : '') + '" style="background:' + esc(D.color(st.doc, k)) + '"></button>').join('')
            + '</div>'
            + (used.length ? '<div class="sd-swatches small sd-used"><span class="sd-used-lab" title="Colours in this design and the last ones you picked">Yours</span>'
                + used.map((h) => '<button type="button" data-v="' + h + '" title="' + h + '" class="' + (mine === h ? 'is-on' : '') + '" style="background:' + h + '"></button>').join('') + '</div>' : '')
            + '<div class="sd-anycolor">'
            + '<label class="sd-pick" title="Pick any colour"><input type="color" value="' + (hex || '#ffffff') + '" aria-label="Any colour"><span class="sd-pick-ring"><span class="sd-pick-chip" style="background:' + (hex || 'transparent') + '"></span></span>Any colour</label>'
            + '<input type="text" class="form-control form-control-sm sd-hex" value="' + hex + '" maxlength="7" spellcheck="false" autocomplete="off" placeholder="#rrggbb" aria-label="Hex colour" title="A hex colour, e.g. #1a73e8. Enter to use it.">'
            + (window.EyeDropper ? '<button type="button" class="sd-drop" title="Take a colour from the screen"><i class="mdi mdi-eyedropper"></i></button>' : '')
            + '</div></div>';
    }
    function rng(label, path, min, max, step, value, fmt) {
        return '<div class="se-field"><label>' + label + '<output>' + (fmt ? fmt(value) : value) + '</output></label><input type="range" data-path="' + path + '" min="' + min + '" max="' + max + '" step="' + step + '" value="' + value + '"' + (fmt ? ' data-fmt="1"' : '') + '></div>';
    }
    const pct = (v) => Math.round(v * 100) + '%';
    const times = (v) => Number(v).toFixed(2) + '×';
    /**
     * Line height (2026-12-14, the user: "add line height options in text"):
     * a slider and three quick picks. A layer without `lh` keeps the spacing it
     * always had (def), so older designs do not move.
     */
    function lhField(L, def, label) {
        const v = Number(L.lh) || def;
        const picks = [[1, 'Tight'], [def, 'Normal'], [1.5, 'Loose']];
        return '<div class="se-field sd-lh"><label>' + (label || 'Line height') + '<output>' + v.toFixed(2) + '</output></label>'
            + '<input type="range" data-path="lh" min="0.7" max="2.4" step="0.01" value="' + v + '" data-fmt="1" aria-label="' + esc(label || 'Line height') + '">'
            + '<div class="se-seg mt-1">' + picks.map(([n, l]) => '<button type="button" data-lh="' + n + '" class="' + (Math.abs(v - n) < 0.005 ? 'is-on' : '') + '">' + l + '</button>').join('') + '</div></div>';
    }
    /** A theme card's own line spacing (its style's, in the design's theme): what "Normal" means for it. */
    function cardLh(L) {
        try {
            const R = Studio.R;
            if (R && R.lineHeightOf) return Math.round(R.lineHeightOf({ text: { variant: L.variant || 'trivia' } }, D._.themeOf(st.doc)) * 100) / 100;
        } catch (e) { /* the usual spacing */ }
        return 1.2;
    }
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
                + '<li>Drag a part to move it: it snaps to the centre, the edges and the other parts (hold <kbd>Alt</kbd> to place it freely). The ruler button at the top adds a grid.</li>'
                + (EMBED ? '<li>The company was picked in step 1: the captions are written for it.</li><li>No Export here: step 5 lays the design out for every platform\'s size and saves the post.</li>'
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
                    + lhField(L, 1.2)
                    + '<div class="se-field"><label>Weight</label><div class="se-seg" data-seg="weight">' + [[400, 'Regular'], [600, 'Semi'], [800, 'Bold'], [900, 'Black']].map(([v, l]) => '<button type="button" data-v="' + v + '" class="' + (Number(L.weight || 700) === v ? 'is-on' : '') + '">' + l + '</button>').join('') + '</div></div>'
                    + '<div class="se-field"><label>Colour</label>' + swatchRow('color', L.color) + '</div>'
                    + '<div class="se-field"><label>Highlight colour</label>' + swatchRow('hl', L.hl || 'accent') + '</div>'
                    + '<div class="se-field"><label>Align</label><div class="se-seg" data-seg="align">' + [['left', 'bx-align-left'], ['center', 'bx-align-middle'], ['right', 'bx-align-right']].map(([v, i]) => '<button type="button" data-v="' + v + '" class="' + ((L.align || 'left') === v ? 'is-on' : '') + '"><i class="bx ' + i + '"></i></button>').join('') + '</div></div>'
                    + '<div class="d-flex flex-wrap gap-3"><label class="se-check"><input type="checkbox" data-bool="upper"' + (L.upper ? ' checked' : '') + '> CAPITALS</label><label class="se-check"><input type="checkbox" data-bool="italic"' + (L.italic ? ' checked' : '') + '> Italic</label><label class="se-check"><input type="checkbox" data-bool="shadow"' + (L.shadow ? ' checked' : '') + '> Shadow</label></div>'
                    + rng('Letter spacing', 'ls', -0.05, 0.4, 0.01, L.ls || 0)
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
                html += '<div class="se-field"><label>Kind</label><select class="form-select form-select-sm" data-path="deco"><optgroup label="Brand"><option value="auto">The brand\'s own</option><option value="glow">Glows</option><option value="sparkles">Sparkles</option><option value="trail">Dashed trail</option><option value="facets">Faceted triangles</option><option value="dots">Dots</option><option value="rings">Rings</option></optgroup>'
                    + '<optgroup label="Celebrations">' + (D.MOTIFS || []).map(([v, l]) => '<option value="' + v + '">' + esc(l) + '</option>').join('') + '</optgroup>'
                    // a design saved before the switch to ribbons keeps its sun until it is changed
                    + (L.deco === 'sun' ? '<optgroup label="Older"><option value="sun">Sun and stars (not for ads: RA 8491)</option></optgroup>' : '') + '</select></div>'
                    + (L.deco === 'sun' ? '<p class="se-hint text-danger">The sun and stars are elements of the flag, which RA 8491 keeps out of advertising. Pick Ribbons and doves instead.</p>' : '')
                    + (Array.isArray(L.colors) && L.colors.length ? '<label class="se-check"><input type="checkbox" data-bool="brandColors"' + (L.brandColors ? ' checked' : '') + '> Use the brand\'s colours</label>' : '')
                    + '<p class="se-hint">Decorations in the company\'s look: glows for anee.io, sparkles for the games, faceted triangles for the facets look. For celebrations: a parol, banderitas, fireworks and more.</p>';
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
                    + lhField(L, 1.2, 'Row height')
                    + '<label class="se-check"><input type="checkbox" data-bool="card"' + (L.card !== false ? ' checked' : '') + '> Brand card behind</label>'
                    + '<p class="se-hint">✓ and ✕ turn green and red. Wrap a cell in *stars* to highlight it.</p>';
            } else if (L.type === 'list') {
                html += fieldOf('Items <small>one per line</small>', '<textarea class="form-control form-control-sm" rows="5" data-path="items" data-parse="lines">' + esc((L.items || []).join('\n')) + '</textarea>')
                    + '<div class="d-flex gap-2">' + fieldOf('Marker', pickList('marker', D.LIST_MARKERS || [['number', '1 2 3']])) + fieldOf('Style', pickList('style', D.LIST_STYLES || [['plain', 'On the page']])) + '</div>'
                    + '<div class="se-field"><label>Columns</label><div class="se-seg" data-seg="cols">' + [1, 2, 3].map((n) => '<button type="button" data-v="' + n + '" class="' + (Number(L.cols || 1) === n ? 'is-on' : '') + '">' + n + '</button>').join('') + '</div></div>'
                    + (L.style === 'cards' ? fieldOf('Highlight a card', pickList('hiItem', [['', 'None']].concat((L.items || []).map((t, i) => [i, String(t).slice(0, 30)])))) : '')
                    + rng('Text size', 'size', 14, 100, 1, L.size || 38)
                    + (L.style === 'chips' ? '' : lhField(L, 1.22))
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
                    + rng('Size', 'size', 0.4, 2.5, 0.05, L.size || 1, (v) => Number(v).toFixed(2) + '×')
                    + lhField(L, cardLh(L));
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
                if (out) out.textContent = input.getAttribute('data-fmt') ? (path === 'rot' || path === 'bg.angle' || path === 'angle' ? v + '°' : path === 'lh' ? Number(v).toFixed(2) : (path === 'size' && L && L.type === 'card') || path === 'zoom' || path === 'bg.zoom' ? times(v) : pct(v)) : v;
                if (path === 'lh') input.parentElement.querySelectorAll('[data-lh]').forEach((b) => b.classList.toggle('is-on', Math.abs(Number(b.getAttribute('data-lh')) - Number(v)) < 0.005));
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
        box.querySelectorAll('[data-lh]').forEach((b) => (b.onclick = () => change(() => (L.lh = Number(b.getAttribute('data-lh'))))));
        box.querySelectorAll('[data-seg]').forEach((seg) => seg.querySelectorAll('button').forEach((b) => (b.onclick = () => {
            const k = seg.getAttribute('data-seg');
            const v = b.getAttribute('data-v');
            change(() => (L[k] = k === 'weight' ? Number(v) : v));
        })));
        box.querySelectorAll('[data-swpath]').forEach((row) => {
            const path = row.getAttribute('data-swpath');
            const put = (v) => {
                if (L && path === 'bg') {
                    if (v) L.bg = v;
                    else delete L.bg;
                } else if (L) {
                    // a shape keeps its see-through amount whichever colour it gets (a hex one too, since 2026-12-24)
                    set(L, path, path === 'fill' ? withAlpha(v, alphaOf(L.fill)) : v);
                } else {
                    set(st.doc, path, v);
                }
            };
            row.querySelectorAll('button[data-v]').forEach((b) => (b.onclick = () => change(() => put(b.getAttribute('data-v')))));
            // any colour: drawn as it changes, one undo step when it is chosen
            const pick = row.querySelector('input[type=color]');
            const hexIn = row.querySelector('.sd-hex');
            const chip = row.querySelector('.sd-pick-chip');
            const preview = (hex) => {
                begin();
                put(hex);
                render();
                if (chip) chip.style.background = hex;
            };
            const choose = (hex) => {
                rememberColor(hex);
                begin();
                put(hex);
                commit();
            };
            if (pick) {
                pick.addEventListener('input', () => {
                    preview(pick.value.toLowerCase());
                    if (hexIn) {
                        hexIn.value = pick.value.toLowerCase();
                        hexIn.classList.remove('is-invalid');
                    }
                });
                pick.addEventListener('change', () => choose(pick.value.toLowerCase()));
            }
            if (hexIn) {
                hexIn.addEventListener('input', () => {
                    const typed = hexIn.value.trim();
                    const hex = hexOf(typed);
                    hexIn.classList.toggle('is-invalid', typed !== '' && !hex && !/^#?[0-9a-f]{0,5}$/i.test(typed));
                    if (hex && /^#?[0-9a-f]{6}$/i.test(typed)) preview(hex); // six digits: drawn at once (three wait for Enter)
                });
                hexIn.addEventListener('change', () => {
                    const hex = hexOf(hexIn.value);
                    if (hex) return choose(hex);
                    if (hexIn.value.trim() !== '') Studio.toast('warning', 'Write the colour as # and six letters or numbers, e.g. #1a73e8.');
                    commit(); // back to the colour it has
                });
                hexIn.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        hexIn.blur();
                    }
                });
            }
            const drop = row.querySelector('.sd-drop');
            if (drop) drop.onclick = async () => {
                let got = null;
                try {
                    got = await new window.EyeDropper().open();
                } catch (e) {
                    return; // closed with Esc
                }
                const hex = hexOf(got && got.sRGBHex);
                if (hex) choose(hex);
            };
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
        rulersSoon();
        const L = selected();
        const b = L && bounds.get(L.id);
        if (!L || !b || L.hidden) {
            layerEl.querySelectorAll('.se-sel').forEach((el) => el.remove());
            return;
        }
        const s = st.scale;
        let box = layerEl.querySelector('.se-sel');
        if (!box) {
            layerEl.insertAdjacentHTML('afterbegin', '<div class="se-sel sd-sel"><i class="nw"></i><i class="ne"></i><i class="sw"></i><i class="se"></i><i class="e"></i><i class="w"></i><i class="n"></i><i class="s"></i><b class="rot" title="Turn"></b></div>');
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
        const uniq = (a) => a.filter((v, i) => a.findIndex((w) => Math.abs(w - v) < 0.5) === i);
        uniq(xs).forEach((x) => el.insertAdjacentHTML('beforeend', '<div class="sd-guide v" style="left:' + (x * s) + 'px"></div>'));
        uniq(ys).forEach((y) => el.insertAdjacentHTML('beforeend', '<div class="sd-guide h" style="top:' + (y * s) + 'px"></div>'));
    }

    /**
     * Snapping (2026-12-14): the lines a part may snap to while it moves or is
     * resized: the design's edges and centre, the thirds (when shown), the
     * other parts' edges and centres (a turned part: its centre), and the grid
     * (when shown). The parts that move along with it are left out.
     */
    function snapLines(L) {
        const W = st.doc.width, H = st.doc.height;
        const xs = [0, W / 2, W], ys = [0, H / 2, H];
        if (view.thirds) {
            xs.push(W / 3, W * 2 / 3);
            ys.push(H / 3, H * 2 / 3);
        }
        // what rides with it: parts flowing after it or with it, panels wrapped round it
        const along = new Set([L.id]);
        for (let grew = true; grew;) {
            grew = false;
            for (const A of st.doc.layers) {
                if (along.has(A.id)) continue;
                if (along.has(A.after) || along.has(A.with) || (Array.isArray(A.wrap) && A.wrap.some((id) => along.has(id)))) {
                    along.add(A.id);
                    grew = true;
                }
            }
        }
        for (const A of st.doc.layers) {
            if (along.has(A.id) || A.hidden) continue;
            const b = bounds.get(A.id);
            if (!b || !b.w || !b.h) continue;
            if (Math.abs(b.rot || 0) > 0.5) {
                xs.push(b.x + b.w / 2);
                ys.push(b.y + b.h / 2);
                continue;
            }
            xs.push(b.x, b.x + b.w / 2, b.x + b.w);
            ys.push(b.y, b.y + b.h / 2, b.y + b.h);
        }
        return { xs, ys, grid: view.grid ? Number(view.gridSize) || 60 : 0 };
    }

    /**
     * The nudge (design px) that puts one of `at` (positions on one axis: an
     * edge, the middle...) on the nearest line within tol, or null. The grid
     * gives way to a real line at the same distance.
     */
    function snapTo(at, lines, grid, tol) {
        let best = null;
        for (const a of at) {
            for (const t of lines) {
                const d = t - a;
                if (Math.abs(d) <= tol && (!best || Math.abs(d) < Math.abs(best.d))) best = { d, line: t };
            }
            if (grid) {
                const g = Math.round(a / grid) * grid, d = g - a;
                if (Math.abs(d) <= tol && (!best || Math.abs(d) + 0.75 < Math.abs(best.d))) best = { d, line: g };
            }
        }
        return best;
    }

    /** The guide lines to show: every line one of `at` sits on now. */
    function onLines(at, lines, grid, snapped) {
        const out = [];
        for (const a of at) {
            for (const t of lines) if (Math.abs(t - a) < 0.5) out.push(t);
            if (grid && Math.abs(Math.round(a / grid) * grid - a) < 0.5) out.push(Math.round(a / grid) * grid);
        }
        if (snapped !== null && snapped !== undefined) out.push(snapped);
        return out;
    }

    function initPointer() {
        const boxEl = document.getElementById('sdBox');
        // the rulers mark where the mouse is
        const stageEl = document.getElementById('sdStage');
        stageEl.addEventListener('pointermove', (e) => {
            if (!view.rulers) return;
            mouseAt = point(e);
            rulersSoon();
        });
        stageEl.addEventListener('pointerleave', () => {
            mouseAt = null;
            rulersSoon();
        });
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
            const lines = snapLines(L);
            const turned = Math.abs(b0.rot || 0) > 0.5;
            const move = (ev) => {
                if (!pinned) {
                    // a layer that flowed below another stays where it is drawn now
                    D.pin(st.doc, L, b0, bounds);
                    L0 = JSON.parse(JSON.stringify(L));
                    pinned = true;
                }
                const q = point(ev);
                let dx = q.x - p.x, dy = q.y - p.y;
                const snapOn = view.snap && !ev.altKey;
                const tol = 7 / st.scale;
                if (mode === 'move') {
                    let nx = b0.x + dx, ny = b0.y + dy;
                    let xs = [], ys = [];
                    if (snapOn) {
                        // its left edge, middle or right edge (a turned part: its middle) onto the nearest line
                        const ax = turned ? [nx + b0.w / 2] : [nx, nx + b0.w / 2, nx + b0.w];
                        const ay = turned ? [ny + b0.h / 2] : [ny, ny + b0.h / 2, ny + b0.h];
                        const sx = snapTo(ax, lines.xs, lines.grid, tol), sy = snapTo(ay, lines.ys, lines.grid, tol);
                        if (sx) nx += sx.d;
                        if (sy) ny += sy.d;
                        xs = sx ? onLines(turned ? [nx + b0.w / 2] : [nx, nx + b0.w / 2, nx + b0.w], lines.xs, lines.grid, sx.line) : [];
                        ys = sy ? onLines(turned ? [ny + b0.h / 2] : [ny, ny + b0.h / 2, ny + b0.h], lines.ys, lines.grid, sy.line) : [];
                    }
                    guides(xs, ys);
                    L.x = L0.x + (nx - b0.x) / W;
                    L.y = L0.y + (ny - b0.y) / H;
                    mouseAt = q;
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
                    // the edge being pulled snaps too (not on a turned part)
                    let xs = [];
                    if (snapOn && !turned) {
                        const edge = (mode === 'e' ? b0.x + b0.w : b0.x) + dx;
                        const sx = snapTo([edge], lines.xs, lines.grid, tol);
                        if (sx) {
                            dx += sx.d;
                            xs = [sx.line];
                        }
                    }
                    guides(xs, []);
                    const dw = (mode === 'e' ? dx : -dx) / W;
                    L.w = Math.max(0.02, L0.w + dw);
                    if (mode === 'w') L.x = L0.x - (L.w - L0.w);
                } else if ((mode === 'n' || mode === 's') && L0.h !== undefined) {
                    let ys = [];
                    if (snapOn && !turned) {
                        const edge = (mode === 's' ? b0.y + b0.h : b0.y) + dy;
                        const sy = snapTo([edge], lines.ys, lines.grid, tol);
                        if (sy) {
                            dy += sy.d;
                            ys = [sy.line];
                        }
                    }
                    guides([], ys);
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
            // Shift+R rulers, Shift+G grid
            if (e.shiftKey && !mod && !e.altKey && (e.code === 'KeyR' || e.code === 'KeyG')) {
                e.preventDefault();
                const k = e.code === 'KeyR' ? 'rulers' : 'grid';
                setView(k, !view[k]);
                Studio.toast('info', (k === 'rulers' ? 'Rulers ' : 'Grid ') + (view[k] ? 'on' : 'off') + ' (Shift+' + (k === 'rulers' ? 'R' : 'G') + ').');
                return;
            }
            // Page Up / Page Down: the page before / after (a design of several pages)
            if (!mod && !e.altKey && (e.key === 'PageUp' || e.key === 'PageDown') && pageCount() > 1) {
                e.preventDefault();
                goPage(st.doc.page + (e.key === 'PageDown' ? 1 : -1));
                return;
            }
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

    /**
     * thenSchedule: opened from the Scheduler's "Export & schedule": go back there with the file(s) picked.
     * A design of several pages makes one image a page, all for one post (the Scheduler's ?media=1,2,3), saved to
     * the library from the last page to the first, so page 1 is the newest file (what the Scheduler's "Finish for
     * each platform" and the Exports page take first).
     */
    async function exportImage(kind, thenSchedule) {
        const m = modal();
        const body = m.querySelector('#sdExportBody');
        const count = pageCount();
        body.innerHTML = '<div class="text-center text-dark py-4"><i class="bx bx-loader-alt bx-spin fs-2"></i><p class="mb-0 mt-2">' + (count > 1 ? 'Making the ' + count + ' images…' : 'Making the image…') + '</p></div>';
        bootstrap.Modal.getOrCreateInstance(m).show();
        await save(true);
        const docs = pageDocs();
        const empty = docs.reduce((n, d) => n + d.layers.filter((L) => L.type === 'image' && !L.hidden && !L.mediaId).length, 0);
        await Promise.all(docs.map((d) => Promise.all([D.fontsFor(d), D.loadAll(d)])));
        const mime = kind === 'png' ? 'image/png' : 'image/jpeg';
        const brand = brandList.find((b) => Number(b.id) === Number(st.doc.brandId));
        const base = ((brand ? brand.name + '-' : '') + (st.project.name || 'design')).replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '-').slice(0, 76);
        const files = [];
        for (let i = 0; i < docs.length; i++) {
            const c = document.createElement('canvas');
            c.width = st.doc.width;
            c.height = st.doc.height;
            D.render(c.getContext('2d'), docs[i], { editing: false });
            const blob = await new Promise((r) => c.toBlob(r, mime, 0.93));
            files.push({ c, blob, url: URL.createObjectURL(blob), name: base + (docs.length > 1 ? '-' + (i + 1) : '') + '.' + kind });
        }
        const many = files.length > 1;
        const bytes = files.reduce((n, f) => n + f.blob.size, 0);
        body.innerHTML = '<div class="row g-3"><div class="col-md-5">'
            + (many
                ? '<div class="se-exp-pages">' + files.map((f, i) => '<button type="button" class="se-exp-page" data-dl="' + i + '" title="Download page ' + (i + 1) + ' only"><img src="' + f.url + '" alt="Page ' + (i + 1) + '"><b>' + (i + 1) + '</b></button>').join('') + '</div>'
                : '<div class="se-exp-prev"><img src="' + files[0].url + '" alt=""></div>')
            + '</div><div class="col-md-7"><h5 class="text-dark mb-1"><i class="bx bx-check-circle text-success me-1"></i>' + (many ? 'Your ' + files.length + ' images are ready' : 'Your image is ready') + '</h5>'
            + '<p class="text-secondary mb-2">' + (many ? files.length + ' pages' : esc(files[0].name)) + ' · ' + st.doc.width + '×' + st.doc.height + ' · ' + Studio.bytes(bytes) + '</p>'
            + (many ? '<p class="text-secondary small mb-2">One post with ' + files.length + ' photos, in this order (a carousel on Instagram and Facebook). Click a page to download only that one.</p>' : '')
            + (empty ? '<div class="alert alert-warning py-2 small">' + empty + ' photo box' + (empty > 1 ? 'es are' : ' is') + ' empty and left out. Choose a photo for ' + (empty > 1 ? 'them' : 'it') + ' to fill ' + (empty > 1 ? 'them' : 'it') + '.</div>' : '')
            + '<div id="sdExpSave" class="text-dark mb-3"><i class="bx bx-loader-alt bx-spin"></i> Saving to your library… <span>0%</span></div>'
            + '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-outline-primary" id="sdExpDl"><i class="bx bx-download me-1"></i>' + (many ? 'Download all ' + files.length : 'Download') + '</button>'
            + '<a class="btn btn-success disabled" id="sdExpSched" href="#"><i class="bx bx-calendar-plus me-1"></i>Schedule this post</a></div></div></div>';
        body.querySelector('#sdExpDl').onclick = async () => {
            for (const f of files) {
                Studio.download(f.blob, f.name);
                if (many) await Studio.sleep(400);
            }
        };
        body.querySelectorAll('[data-dl]').forEach((b) => (b.onclick = () => {
            const f = files[Number(b.getAttribute('data-dl'))];
            Studio.download(f.blob, f.name);
        }));
        const saveRow = body.querySelector('#sdExpSave');
        const ids = new Array(files.length);
        const exportKey = Studio.uid('x'); // the pages of this export, together (the hub's "Schedule last export")
        try {
            for (let k = files.length - 1, done = 0; k >= 0; k--, done++) {
                const f = files[k];
                const media = await Studio.upload(f.blob, {
                    kind: 'image', name: f.name, source: 'export', projectId: st.project.id, width: st.doc.width, height: st.doc.height, duration: null,
                    thumb: Studio.snapshot(f.c, f.c.width, f.c.height, 480), meta: many ? { presetKey: st.doc.sizeKey, pages: files.length, page: k + 1, exportKey } : { presetKey: st.doc.sizeKey },
                }, (x) => (saveRow.querySelector('span').textContent = (many ? (done + 1) + ' of ' + files.length + ' · ' : '') + Math.round(x * 100) + '%'));
                ids[k] = media.id;
            }
            saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library' + (many ? ' (' + files.length + ' files).' : '.')
                + (C.routes.exports ? ' <a href="' + esc(C.routes.exports + '?project=' + st.project.id) + '">See it in Exports <i class="bx bx-right-arrow-alt"></i></a>' : '');
            const sched = body.querySelector('#sdExpSched');
            sched.classList.remove('disabled');
            sched.href = C.routes.scheduler + '?media=' + ids.join(',') + (st.doc.brandId ? '&brand=' + st.doc.brandId : '');
            if (thenSchedule) {
                saveRow.innerHTML = '<i class="bx bx-check text-success"></i> Saved to your Studio library. Opening the Scheduler…';
                setTimeout(() => (location.href = sched.href), 700);
            }
        } catch (e) {
            const saved = ids.filter(Boolean).length;
            saveRow.innerHTML = '<span class="text-danger"><i class="bx bx-error-circle"></i> Not saved to the library: ' + esc(e.message) + (saved ? ' (' + saved + ' of ' + files.length + ' pages were saved.)' : '') + ' (Download still works.)</span>';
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
            // the maker changed the design itself (the post's photo): start from it, as when the designer opens
            bridge.reload = (next) => {
                if (!next || !Array.isArray(next.layers)) return;
                ((bridge.photos && bridge.photos()) || []).forEach((m) => D.addPhoto(m));
                if (st.crop) endCrop(true);
                st.project.doc = next;
                loadDoc();
                st.undo = [];
                st.redo = [];
                st.sel = null;
                st.dirty = false;
                D.fontsFor(st.doc).then(render);
                render();
                renderInspector();
                renderUndo();
                showTab(st.tab);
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
        openAtSize();
        autoExport();
        if (EMBED && bridge.ready) bridge.ready();
    }

    /**
     * ?size= (2026-12-14, the Scheduler's "Finish for each platform", checked
     * on the server: a known size key): the design in that platform's size,
     * made as pressing it in the Size list makes it (laid out again, undoable,
     * saved), and a note on what to do next with Export at hand.
     */
    function openAtSize() {
        const key = !EMBED && C.openSize && C.sizes[C.openSize] ? C.openSize : null;
        const stage = document.getElementById('sdStage');
        if (!key || !stage) return;
        if (st.doc.sizeKey !== key) setSize(C.openSize);
        const s = sizeOf(key);
        const forScheduler = /^\/studio-scheduler/i.test(BACK || '');
        stage.insertAdjacentHTML('beforeend', '<div class="sd-opennote" id="sdOpenNote" role="status"><i class="bx bx-info-circle"></i>'
            + '<span>Opened at <b>' + esc(s.label) + '</b> (' + s.width + '×' + s.height + ')' + (forScheduler ? ' for the Scheduler. Export it, then go back to the Scheduler tab: it picks up the new picture.' : '. Export it when it is ready.') + '</span>'
            + '<button type="button" class="btn btn-sm btn-primary" data-open-export="jpg"><i class="bx bx-export me-1"></i>Export JPG</button>'
            + '<button type="button" class="se-icon" id="sdOpenNoteX" title="Hide this" aria-label="Hide this"><i class="bx bx-x"></i></button></div>');
        const note = document.getElementById('sdOpenNote');
        note.querySelector('[data-open-export]').onclick = () => exportImage('jpg');
        note.querySelector('#sdOpenNoteX').onclick = () => note.remove();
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

    D.debug = { st, select, change, applyTemplate, setBrand, setSize, exportImage, bounds, placed, startCrop, endCrop, view, setView, snapLines, leave, useMakerLayout, goPage, addPage, deletePage, movePage, pageDocs, savedDoc };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
