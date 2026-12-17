/*
 * DS AXIS Studio: one post of the Post library (/studio-posts-item?id=,
 * 2026-12-07). Its files (one per platform) are drawn from its words and photo
 * the way the Post designer draws them (studio-design-library.js), unless a
 * file was opened and edited in the designer: then its design is drawn. Here:
 * the words, the captions, the photo, the thinking and sources, and the
 * schedule (each file drawn, saved to the library, handed to the Scheduler).
 * 2026-12-09: the reel (the design moving at 9:16, studio-reel.js) with a
 * caption per platform (Facebook / Instagram Reels, YouTube Shorts, TikTok),
 * scheduled with the files; word fields for every part the layout shows.
 * 2026-12-14: "Words only" (the captions go out with no picture), more photos
 * after a file's picture (f.mediaIds), and Schedule hands everything to the
 * Scheduler's composer (sessionStorage 'studio.sched.library', then
 * /studio-scheduler?library=<id>): one way to schedule.
 * 2026-12-18: "Custom" (the admin wrote it; its captions go to Studio > My
 * writing for the AI writer to learn from), "Text only" for words only, and the
 * styled-letters / emoji bar on the captions (studio-textstyle.js).
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = Studio.D;
    const C = window.STUDIO_DESIGN;
    const R = C.routes;
    const esc = Studio.esc;
    const $id = (id) => document.getElementById(id);
    if (!$id('piFiles')) return;

    const SIZES = C.sizes || {};
    const PLATFORMS = C.platforms || {};
    const ORDER = Object.keys(C.fileSizes || PLATFORMS);
    const REELS = C.reelPlatforms || {};
    const REEL_ORDER = Object.keys(REELS);
    let post = C.post;
    let pillars = C.pillars || [];
    let dirty = false;
    let busy = false;

    const pillarOf = (id) => pillars.find((p) => Number(p.id) === Number(id));
    const pillarKey = () => (pillarOf(post.pillarId) || {}).key || '';
    const brand = () => (C.brands || []).find((b) => Number(b.id) === Number(post.brandId)) || {};
    const plat = (k) => PLATFORMS[k] || { label: k, icon: 'bx-globe', color: '#6c757d', captionMax: 2200 };
    const reelPlat = (k) => REELS[k] || { label: k, icon: 'bx-movie-play', color: '#6c757d', captionMax: 2200 };
    const reelFiles = () => (post.reel ? post.reel.files : []);
    /** Only web addresses become links. */
    const web = (u) => (/^https?:\/\//i.test(String(u || '')) ? String(u) : '');
    (C.photos || []).forEach((m) => D.addPhoto(m));

    // ------------------------------------------------------------------
    // The words on the picture
    // ------------------------------------------------------------------

    /** The fields a pillar puts on its picture: [key, label, limit, kind]. */
    function pillarFields(key) {
        switch (key) {
            case 'quotes':
                return [['quote', 'Quote', 160, 'area'], ['name', 'Who said it', 50], ['quoteType', 'Kind of quote', 0, 'type']];
            case 'tips':
                return [['label', 'Label', 24], ['headline', 'Headline', 60], ['p0', 'Tip 1', 60], ['p1', 'Tip 2', 60], ['p2', 'Tip 3', 60]];
            case 'myth_fact':
                return [['label', 'Label', 24], ['headline', 'Topic', 60], ['p0', 'The myth', 80], ['p1', 'The fact', 100]];
            case 'questions':
                return [['label', 'Label', 24], ['headline', 'The question', 80], ['p0', 'Answer A (optional)', 45], ['p1', 'Answer B (optional)', 45]];
            case 'critical_opinion':
                return [['label', 'Label', 24], ['headline', 'The stand', 80], ['sub', 'Because…', 120]];
            default:
                return [['label', 'Label', 24], ['headline', 'Headline', 70], ['sub', 'Line under it', 120]];
        }
    }

    /** Parts a layout can show besides the pillar's (the AI post maker's layouts, 2026-12-09). */
    const EXTRA_FIELDS = {
        sub: ['sub', 'Line under it', 120],
        body: ['body', 'Body text', 180, 'area'],
        cta: ['cta', 'Button', 26],
        quote: ['quote', 'Quote', 160, 'area'],
        name: ['name', 'Who said it', 50],
        role: ['role', 'Their role', 50],
        number: ['number', 'Number', 12],
        details: ['details', 'Details', 80],
    };

    /** The pillar's fields, then any part the layout shows or the post already has words for (so none are lost on save). */
    function fieldsFor(key) {
        const out = pillarFields(key);
        const have = new Set(out.map((f) => f[0]));
        const fit = D.libFits ? D.libFits(post.template) : null;
        const roles = new Set(fit ? fit.roles : []);
        const w = post.words || {};
        Object.keys(EXTRA_FIELDS).forEach((k) => {
            if (!have.has(k) && (roles.has(k) || String(w[k] || '').trim())) {
                out.push(EXTRA_FIELDS[k]);
                have.add(k);
            }
        });
        if (!have.has('p0') && (roles.has('points') || roles.has('point1') || (w.points || []).length)) {
            [0, 1, 2].forEach((i) => out.push(['p' + i, 'Point ' + (i + 1), 80]));
        }
        return out;
    }

    function wordValue(k) {
        const w = post.words || {};
        if (/^p\d$/.test(k)) return (w.points || [])[Number(k[1])] || '';
        return w[k] || '';
    }

    function renderWords() {
        const html = fieldsFor(pillarKey()).map(([k, label, limit, kind]) => {
            const id = 'piW_' + k;
            const v = wordValue(k);
            if (kind === 'type') {
                return '<div class="mb-3"><label class="form-label" for="' + id + '">' + label + '</label><select class="form-select" id="' + id + '" data-w="' + k + '">'
                    + '<option value="original"' + (v !== 'verified' ? ' selected' : '') + '>Our own line, signed with the company</option>'
                    + '<option value="verified"' + (v === 'verified' ? ' selected' : '') + '>A real person\'s quote (documented in the sources)</option></select></div>';
            }
            const input = kind === 'area'
                ? '<textarea class="form-control" rows="3" id="' + id + '" data-w="' + k + '">' + esc(v) + '</textarea>'
                : '<input type="text" class="form-control" id="' + id + '" data-w="' + k + '" value="' + esc(v) + '">';
            return '<div class="mb-3"><div class="d-flex"><label class="form-label me-auto" for="' + id + '">' + label + '</label><span class="pi-count" data-for="' + id + '" data-limit="' + limit + '"></span></div>' + input + '</div>';
        }).join('');
        $id('piWords').innerHTML = html;
        $id('piWords').querySelectorAll('[data-w]').forEach(count);
    }

    function count(el) {
        const c = document.querySelector('.pi-count[data-for="' + el.id + '"]');
        if (!c) return;
        const limit = Number(c.dataset.limit) || 0;
        const n = el.value.replace(/\*/g, '').length;
        c.textContent = limit ? n + ' / ' + limit : '';
        c.classList.toggle('is-over', !!limit && n > limit);
    }

    function readWords() {
        const w = {};
        const pts = [];
        $id('piWords').querySelectorAll('[data-w]').forEach((el) => {
            const k = el.dataset.w, v = el.value.trim();
            if (/^p\d$/.test(k)) pts[Number(k[1])] = v;
            else if (v) w[k] = v;
        });
        const points = pts.filter((p) => p !== undefined);
        if (points.some(Boolean)) w.points = points.filter(Boolean);
        return w;
    }

    // ------------------------------------------------------------------
    // The files
    // ------------------------------------------------------------------

    function docFor(f) {
        const size = SIZES[f.sizeKey] || SIZES.ig_portrait;
        const doc = f.doc ? JSON.parse(JSON.stringify(f.doc)) : D.libDoc(post.template, size.width, size.height, post.brandId, post.words, post.photo.mediaId);
        doc.width = size.width;
        doc.height = size.height;
        doc.sizeKey = f.sizeKey;
        if (!doc.brandId) doc.brandId = post.brandId;
        return doc;
    }

    function usesPhoto(f) {
        const id = Number(post.photo.mediaId);
        if (!id) return false;
        const doc = docFor(f);
        return (doc.bg && Number(doc.bg.mediaId) === id) || doc.layers.some((L) => L.type === 'image' && !L.hidden && Number(L.mediaId) === id);
    }

    /** The caption that is posted: the file's own, and the photo's credit when its licence asks for one. */
    function captionFor(f, text) {
        const cap = String(text === undefined ? f.caption || '' : text).trim();
        const credit = post.photo.needsCredit && post.photo.credit;
        if (!credit || words() || !usesPhoto(f) || cap.indexOf(credit) !== -1) return cap;
        const max = plat(f.platform).captionMax || 2200;
        const full = cap + (cap ? '\n\n' : '') + credit;
        if (full.length <= max) return full;
        return cap + (cap ? '\n\n' : '') + 'Photo: ' + (post.photo.creator || 'see source') + ' (CC BY)';
    }

    const words = () => post.format === 'words';
    /** The more photos a file carries after its drawn picture (a carousel, 2026-12-14). */
    function extrasHtml(f) {
        const p = plat(f.platform);
        const max = Math.max(0, Number(p.images || 1) - 1);
        const list = f.extras || [];
        if (!max) return '';
        return '<div class="pi-extras" aria-label="More photos after the picture">' + list.map((m) => '<span class="pi-extra"><img src="' + esc(m.thumb || m.url) + '" alt="' + esc(m.name) + '">'
            + '<button type="button" data-act="unextra" data-m="' + m.id + '" aria-label="Take this photo out"><i class="bx bx-x"></i></button></span>').join('')
            + (list.length < max ? '<button type="button" class="btn btn-sm btn-light" data-act="extra" title="Photos that come after the picture (' + esc(p.label) + ' takes ' + (max + 1) + ' in one post)"><i class="bx bx-plus me-1"></i>Photos</button>' : '')
            + '</div>';
    }

    function fileHtml(f) {
        const p = plat(f.platform);
        const size = SIZES[f.sizeKey] || { width: 1080, height: 1350, label: f.sizeKey };
        if (words()) {
            return '<div class="pi-file is-words" id="file-' + f.id + '" data-file="' + f.id + '">'
                + '<div><div class="pi-words-only"><i class="bx bx-text"></i><span>Text only: no picture</span></div>'
                + '<div class="pi-actions"><button type="button" class="btn btn-sm btn-light text-danger" data-act="remove" title="Remove this file"><i class="bx bx-trash"></i></button></div></div>'
                + '<div><div class="pi-file-head"><h6><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i> ' + esc(p.label) + '</h6>'
                + (p.text === false ? '<span class="badge bg-warning text-dark">Takes no post with words only</span>' : '') + '</div>'
                + '<label class="visually-hidden" for="piCap_' + f.id + '">' + esc(p.label) + ' caption</label>'
                + '<textarea class="form-control" id="piCap_' + f.id + '" data-cap="' + f.id + '" data-textstyle rows="8">' + esc(f.caption) + '</textarea>'
                + '<div class="d-flex align-items-center gap-2 mt-1"><span class="pi-count" id="piCapN_' + f.id + '"></span>'
                + '<button type="button" class="btn btn-link btn-sm p-0 ms-auto" data-act="copy"><i class="bx bx-copy me-1"></i>Copy caption</button></div></div></div>';
        }
        const last = f.lastPost ? '<div class="small text-dark mt-1"><i class="bx bx-calendar-check text-success me-1"></i>Last scheduled ' + esc(f.lastPost.at || f.lastScheduledAt || '') + ' (' + esc(f.lastPost.status) + ') · <a href="' + esc(f.lastPost.url) + '" target="_blank" rel="noopener">open in the Scheduler</a></div>' : '';
        const photoFlag = !f.doc && (post.photo.status === 'pending' || post.photo.status === 'fetching') ? '<span class="pl-flag"><i class="bx bx-loader-alt bx-spin"></i> Photo coming</span>' : '';
        return '<div class="pi-file" id="file-' + f.id + '" data-file="' + f.id + '">'
            + '<div><div class="pi-prev" style="aspect-ratio:' + size.width + '/' + size.height + '"><canvas aria-label="Preview of the ' + esc(p.label) + ' file"></canvas>' + photoFlag + '</div>'
            + '<div class="pi-actions">'
            + '<button type="button" class="btn btn-sm btn-primary" data-act="design"><i class="bx bx-palette me-1"></i>' + (f.projectId ? 'Open design' : 'Edit design') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="download" title="Download as JPG"><i class="bx bx-download"></i></button>'
            + (f.projectId ? '<button type="button" class="btn btn-sm btn-light" data-act="reset" title="Draw it from the post\'s words again"><i class="bx bx-reset"></i></button>' : '')
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="remove" title="Remove this file"><i class="bx bx-trash"></i></button>'
            + '</div>' + extrasHtml(f) + '</div>'
            + '<div><div class="pi-file-head"><h6><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i> ' + esc(p.label) + '</h6>'
            + '<small class="text-secondary">' + size.width + '×' + size.height + '</small>'
            + (f.projectId ? '<span class="badge bg-warning text-dark">Edited design</span>' : '<span class="badge bg-light text-dark">From the words</span>') + '</div>'
            + '<label class="visually-hidden" for="piCap_' + f.id + '">' + esc(p.label) + ' caption</label>'
            + '<textarea class="form-control" id="piCap_' + f.id + '" data-cap="' + f.id + '" data-textstyle rows="8">' + esc(f.caption) + '</textarea>'
            + '<div class="d-flex align-items-center gap-2 mt-1"><span class="pi-count" id="piCapN_' + f.id + '"></span>'
            + '<button type="button" class="btn btn-link btn-sm p-0 ms-auto" data-act="copy"><i class="bx bx-copy me-1"></i>Copy caption</button></div>'
            + last + '</div></div>';
    }

    function capCount(f) {
        const el = $id('piCapN_' + f.id);
        const ta = $id('piCap_' + f.id);
        if (!el || !ta) return;
        const max = plat(f.platform).captionMax || 2200;
        const full = captionFor(f, ta.value);
        const extra = full.length - ta.value.trim().length;
        el.textContent = full.length + ' / ' + max + (extra > 0 ? ' (with the photo credit)' : '');
        el.classList.toggle('is-over', full.length > max);
    }

    function renderFiles() {
        // captions typed and not saved yet survive the redraw
        document.querySelectorAll('[data-cap]').forEach((ta) => {
            const f = post.files.find((x) => String(x.id) === ta.dataset.cap);
            if (f) f.caption = ta.value;
        });
        const files = post.files.slice().sort((a, b) => ORDER.indexOf(a.platform) - ORDER.indexOf(b.platform));
        $id('piFiles').innerHTML = files.length ? files.map(fileHtml).join('') : '<div class="st-empty"><i class="bx bx-file-blank"></i><p class="text-dark mb-0">No files. Add one with "+ File".</p></div>';
        files.forEach(capCount);
        drawAll();
        const missing = ORDER.filter((k) => !post.files.some((f) => f.platform === k));
        $id('piAddFile').innerHTML = missing.length
            ? missing.map((k) => '<li><button type="button" class="dropdown-item" data-add="' + k + '"><i class="bx ' + esc(plat(k).icon) + ' me-2"></i>' + esc(plat(k).label) + '</button></li>').join('')
            : '<li><span class="dropdown-item-text text-secondary small">Every platform has its file.</span></li>';
    }

    let drawSeq = 0;
    async function drawAll() {
        const seq = ++drawSeq;
        for (const f of post.files) {
            const el = document.querySelector('.pi-file[data-file="' + f.id + '"] canvas');
            if (!el) continue;
            const doc = docFor(f);
            await Promise.all([D.fontsFor(doc), D.loadAll(doc)]);
            if (seq !== drawSeq) return;
            const w = Math.round(Math.min(720, Math.max(300, el.parentNode.clientWidth * (window.devicePixelRatio || 1))));
            const scale = w / doc.width;
            el.width = w;
            el.height = Math.round(doc.height * scale);
            D.render(el.getContext('2d'), doc, { scale, editing: false });
        }
    }
    D.onImage = () => { clearTimeout(D._redraw); D._redraw = setTimeout(drawAll, 120); };

    async function fullImage(f) {
        const doc = docFor(f);
        await Promise.all([D.fontsFor(doc), D.loadAll(doc)]);
        const c = document.createElement('canvas');
        c.width = doc.width;
        c.height = doc.height;
        D.render(c.getContext('2d'), doc, { editing: false });
        const blob = await new Promise((r) => c.toBlob(r, 'image/jpeg', 0.92));
        return { blob, canvas: c, doc };
    }

    function fileName(f) {
        return ((brand().name || 'post') + '-' + post.title + '-' + f.platform).replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '-').slice(0, 90) + '.jpg';
    }

    // ------------------------------------------------------------------
    // Photo, thinking, sources
    // ------------------------------------------------------------------

    function renderPhoto() {
        const p = post.photo;
        let html;
        if (p.status === 'ready' && p.mediaId) {
            html = '<div class="pi-photo"><img src="' + esc(p.thumb || p.url) + '" alt="' + esc(post.alt || '') + '"><div class="small">'
                + (p.credit ? '<div class="text-dark mb-1">' + esc(p.credit) + '</div>' : '<div class="text-dark mb-1">A photo from your library.</div>')
                + (p.license ? '<div class="text-secondary">Licence: ' + (web(p.licenseUrl) ? '<a href="' + esc(p.licenseUrl) + '" target="_blank" rel="noopener">' + esc(p.license) + '</a>' : esc(p.license)) + (p.needsCredit ? ' · the credit goes in each caption' : ' · no credit needed') + '</div>' : '')
                + (web(p.pageUrl) ? '<a href="' + esc(p.pageUrl) + '" target="_blank" rel="noopener">Where it comes from</a>' : '')
                + '</div></div>';
        } else if (p.status === 'pending' || p.status === 'fetching') {
            html = '<div class="text-dark"><i class="bx bx-loader-alt bx-spin text-primary me-1"></i>The free photo' + (p.title ? ' "' + esc(p.title) + '"' : '') + ' is being copied into your library.</div>'
                + (p.error ? '<small class="text-secondary d-block">Last try: ' + esc(p.error) + '</small>' : '')
                + '<button type="button" class="btn btn-sm btn-light mt-2" data-photo="retry"><i class="bx bx-refresh me-1"></i>Copy it now</button>';
        } else if (p.status === 'failed') {
            html = '<div class="text-dark"><i class="bx bx-error-circle text-danger me-1"></i>The free photo could not be copied: ' + esc(p.error || 'unknown error') + '</div>'
                + (web(p.pageUrl) ? '<a class="small" href="' + esc(p.pageUrl) + '" target="_blank" rel="noopener">See the photo</a>' : '')
                + '<div><button type="button" class="btn btn-sm btn-light mt-2" data-photo="retry"><i class="bx bx-refresh me-1"></i>Try again</button></div>';
        } else {
            html = '<p class="text-dark mb-0">No photo yet.</p>';
        }
        $id('piPhoto').innerHTML = html + '<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-primary" data-photo="pick"><i class="bx bx-image me-1"></i>Choose another photo</button></div>';
    }

    function renderSourceLinks() {
        const links = $id('piSources').value.split('\n').map((s) => s.trim()).filter((s) => /^https?:\/\//i.test(s));
        $id('piSourceLinks').innerHTML = links.map((u) => '<div><i class="bx bx-link-external me-1"></i><a href="' + esc(u) + '" target="_blank" rel="noopener noreferrer">' + esc(u) + '</a></div>').join('');
    }

    /** A PH celebrations post: the celebration and when it next falls (studio-calendar.js). */
    function renderOccasion() {
        const o = post.occasion;
        const box = $id('piOccasion');
        if (!box) return;
        box.hidden = !o;
        if (!o) return;
        const d = o.when && Studio.Cal ? Studio.Cal.nextOf({ when: o.when, span: o.span || 1 }) : null;
        const w = d ? Studio.Cal.whenText(d, o.span || 1, o.approx) : null;
        box.innerHTML = '<i class="bx bx-calendar-event"></i>' + esc(o.name) + ' · ' + esc(w ? w.text : 'any day');
        box.title = o.tone === 'quiet' ? 'A quiet day: keep it calm and respectful, no selling.' : 'Schedule it a little before the day.';
    }

    /** Custom (2026-12-18): the admin wrote it; its captions are kept in My writing. */
    function renderCustom() {
        const b = $id('piCustom');
        if (!b) return;
        const on = !!post.custom;
        b.classList.toggle('is-on', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        b.innerHTML = '<i class="bx ' + (on ? 'bx-check' : 'bx-pen') + ' me-1"></i>Custom';
    }

    function fillForm() {
        renderCustom();
        $id('piTitle').value = post.title;
        $id(post.format === 'words' ? 'piFormatWords' : 'piFormatPicture').checked = true;
        renderOccasion();
        $id('piPillar').innerHTML = pillars.map((p) => '<option value="' + p.id + '"' + (Number(p.id) === Number(post.pillarId) ? ' selected' : '') + '>' + esc(p.name) + '</option>').join('');
        const tpls = Object.keys(D.TEMPLATES).filter((k) => /^lib/.test(k));
        // a layout picked in the AI post maker stays on the list
        if (post.template && D.TEMPLATES[post.template] && tpls.indexOf(post.template) === -1) tpls.unshift(post.template);
        $id('piTemplate').innerHTML = tpls.map((k) => '<option value="' + k + '"' + (k === post.template ? ' selected' : '') + '>' + esc(D.TEMPLATES[k].label) + '</option>').join('');
        $id('piThinking').value = post.thinking || '';
        $id('piSources').value = (post.sources || []).join('\n');
        $id('piAlt').value = post.alt || '';
        renderSourceLinks();
        renderWords();
        renderPhoto();
        renderFiles();
        renderReel();
        renderSchedule();
    }

    // ------------------------------------------------------------------
    // The reel (2026-12-09): the design moving at 9:16, a caption per platform
    // ------------------------------------------------------------------

    function reelDoc() {
        // a design edited in the Post designer makes the reel from that design (Instagram's or Facebook's first)
        const f = ['instagram', 'facebook'].map((k) => post.files.find((x) => x.platform === k && x.doc)).find(Boolean) || post.files.find((x) => x.doc);
        if (f && Studio.Reel.resized) return Studio.Reel.resized(Object.assign({}, f.doc, { brandId: f.doc.brandId || post.brandId }));
        return Studio.Reel.docOf(post.template, post.brandId, post.words, post.photo.mediaId);
    }

    function reelShowsPhoto() {
        const id = Number(post.photo.mediaId);
        if (!id || !Studio.Reel) return false;
        const doc = reelDoc();
        return (doc.bg && Number(doc.bg.mediaId) === id) || doc.layers.some((L) => L.type === 'image' && !L.hidden && Number(L.mediaId) === id);
    }

    /** A reel caption as posted: its own, then the photo's credit (when the reel shows the photo) and the music's. */
    function reelCaptionFor(f, text) {
        let cap = String(text === undefined ? f.caption || '' : text).trim();
        const max = reelPlat(f.platform).captionMax || 2200;
        const credit = post.photo.needsCredit && post.photo.credit;
        if (credit && cap.indexOf(credit) === -1 && reelShowsPhoto()) {
            const full = cap + (cap ? '\n\n' : '') + credit;
            cap = full.length <= max ? full : cap + (cap ? '\n\n' : '') + 'Photo: ' + (post.photo.creator || 'see source') + ' (CC BY)';
        }
        ((post.reel && post.reel.credits) || []).forEach((c) => {
            if (cap.indexOf(c) === -1) cap += (cap ? '\n\n' : '') + 'Music: ' + c;
        });
        return cap;
    }

    /** A YouTube Short's title: the caption's first line. */
    function reelTitle(text) {
        return (String(text || '').trim().split('\n')[0] || '').replace(/#\S+/g, '').trim();
    }

    function reelCapHtml(f) {
        const p = reelPlat(f.platform);
        const last = f.lastPost ? '<div class="small text-dark mt-1"><i class="bx bx-calendar-check text-success me-1"></i>Last scheduled ' + esc(f.lastPost.at || f.lastScheduledAt || '') + ' (' + esc(f.lastPost.status) + ') · <a href="' + esc(f.lastPost.url) + '" target="_blank" rel="noopener">open in the Scheduler</a></div>' : '';
        const hint = f.platform === 'youtube' ? '<small class="text-secondary d-block mb-1">The first line is the Short\'s title (100 characters at most).</small>'
            : f.platform === 'tiktok' ? '<small class="text-secondary d-block mb-1">Short: TikTok shows about the first 150 characters.</small>' : '';
        return '<div class="pi-reel-cap"><div class="pi-file-head"><h6><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i> ' + esc(p.label) + '</h6></div>' + hint
            + '<label class="visually-hidden" for="piRCap_' + f.id + '">' + esc(p.label) + ' caption</label>'
            + '<textarea class="form-control" id="piRCap_' + f.id + '" data-rcap="' + f.id + '" data-textstyle rows="5">' + esc(f.caption) + '</textarea>'
            + '<div class="d-flex align-items-center gap-2 mt-1"><span class="pi-count" id="piRCapN_' + f.id + '"></span>'
            + '<button type="button" class="btn btn-link btn-sm p-0 ms-auto" data-ract="copy" data-f="' + f.id + '"><i class="bx bx-copy me-1"></i>Copy caption</button></div>'
            + last + '</div>';
    }

    function reelCount(f) {
        const el = $id('piRCapN_' + f.id), ta = $id('piRCap_' + f.id);
        if (!el || !ta) return;
        const max = reelPlat(f.platform).captionMax || 2200;
        const full = reelCaptionFor(f, ta.value);
        let text = full.length + ' / ' + max + (full.length > ta.value.trim().length ? ' (with the credits)' : '');
        let over = full.length > max;
        if (f.platform === 'youtube') {
            const n = reelTitle(ta.value).length;
            text += ' · title ' + n + ' / 100';
            over = over || n > 100;
        }
        el.textContent = text;
        el.classList.toggle('is-over', over);
    }

    function syncReelCaptions() {
        reelFiles().forEach(reelCount);
    }

    function renderReel() {
        const box = $id('piReel'), btn = $id('piReelMake');
        if (!box) return;
        const who = brand().name || 'This company';
        if (!REEL_ORDER.length || !Studio.Reel) {
            btn.hidden = true;
            box.innerHTML = '<p class="text-dark mb-0">' + esc(who) + ' posts to none of Facebook, Instagram, YouTube or TikTok, which take reels. Tick one under the company in <a href="' + esc(R.settings) + '" target="_blank" rel="noopener">Settings</a> first.</p>';
            return;
        }
        btn.hidden = false;
        btn.innerHTML = post.reel ? '<i class="bx bx-refresh me-1"></i>Make it again' : '<i class="bx bx-movie-play me-1"></i>Make a reel';
        if (!post.reel) {
            box.innerHTML = '<div class="pi-reel-none"><i class="bx bx-movie-play"></i><div><p class="text-dark mb-1">This post\'s design, moving: 6 to 15 seconds at 9:16, with music if you like.</p>'
                + '<small class="text-secondary">For ' + esc(REEL_ORDER.map((k) => reelPlat(k).label).join(', ')) + '. Made in your browser (Chrome or Edge); its captions are written from the post\'s own, and you can change them.</small></div></div>';
            return;
        }
        const r = post.reel;
        const files = r.files.slice().sort((a, b) => REEL_ORDER.indexOf(a.platform) - REEL_ORDER.indexOf(b.platform));
        box.innerHTML = '<div class="pi-reel"><div><div class="pi-reel-video"><video src="' + esc(r.url) + '"' + (r.thumb ? ' poster="' + esc(r.thumb) + '"' : '') + ' controls playsinline preload="none" aria-label="The reel"></video></div>'
            + '<small class="text-secondary d-block mt-1">' + (r.duration ? esc(Studio.time(r.duration)) + ' · ' : '') + '9:16</small>'
            + (r.credits.length ? '<small class="text-secondary d-block">Music: ' + esc(r.credits.join('; ')) + '</small>' : '')
            + '<div class="pi-actions"><button type="button" class="btn btn-sm btn-light text-danger" data-ract="remove"><i class="bx bx-trash me-1"></i>Remove reel</button></div></div>'
            + '<div>' + files.map(reelCapHtml).join('') + '</div></div>';
        files.forEach(reelCount);
    }

    async function makeReel() {
        if (!Studio.Reel) return;
        if (!Studio.canExport()) {
            Studio.toast('warning', 'Making a reel needs Google Chrome or Microsoft Edge.');
            return;
        }
        if (dirty && !(await save(true))) return;
        const again = !!post.reel;
        Studio.Reel.open({
            doc: reelDoc(),
            name: fileName({ platform: 'reel' }).replace(/\.jpg$/, ''),
            onSaved: async (res) => {
                // made again: the captions typed for it stay
                const captions = {};
                if (again) reelFiles().forEach((f) => { const ta = $id('piRCap_' + f.id); captions[f.platform] = ta ? ta.value : f.caption; });
                const out = await act('reel', { mediaId: res.media.id, captions });
                apply(out.data, true);
                renderReel();
                renderSchedule();
                Studio.toast('success', out.message);
            },
        });
    }

    // ------------------------------------------------------------------
    // Save, actions
    // ------------------------------------------------------------------

    function markDirty() {
        dirty = true;
        $id('piSave').classList.add('btn-warning');
        $id('piSave').classList.remove('btn-primary');
    }
    function markClean() {
        dirty = false;
        $id('piSave').classList.remove('btn-warning');
        $id('piSave').classList.add('btn-primary');
    }

    /** Applies the server's copy of the post, keeping captions typed since. */
    function apply(fresh, keepTyped) {
        const typed = {};
        if (keepTyped) document.querySelectorAll('[data-cap], [data-rcap]').forEach((ta) => (typed[ta.dataset.cap || ta.dataset.rcap] = ta.value));
        if (fresh.photo && fresh.photo.mediaId && fresh.photo.url) D.addPhoto({ id: fresh.photo.mediaId, url: fresh.photo.url });
        post = fresh;
        if (keepTyped) post.files.concat(reelFiles()).forEach((f) => { if (typed[f.id] !== undefined) f.caption = typed[f.id]; });
    }

    async function save(quiet) {
        const words = readWords();
        const body = {
            id: post.id,
            title: $id('piTitle').value.trim(),
            pillarId: Number($id('piPillar').value),
            words,
            thinking: $id('piThinking').value,
            sources: $id('piSources').value.split('\n').map((s) => s.trim()).filter(Boolean),
            alt: $id('piAlt').value,
            format: post.format || 'picture',
            files: post.files.map((f) => ({ id: f.id, caption: ($id('piCap_' + f.id) || {}).value || '', mediaIds: (f.extras || []).map((m) => m.id) }))
                .concat(reelFiles().map((f) => ({ id: f.id, caption: ($id('piRCap_' + f.id) || {}).value || '' }))),
        };
        const btn = $id('piSave');
        btn.disabled = true;
        try {
            const res = await Studio.api('POST', R.postsSave, body);
            apply(res.data, false);
            markClean();
            if (!quiet) Studio.toast('success', 'Saved');
            renderPhoto();
            syncReelCaptions();
            return true;
        } catch (e) {
            Studio.toast('error', e.message);
            return false;
        } finally {
            btn.disabled = false;
        }
    }

    async function act(action, extra) {
        const res = await Studio.api('POST', R.postsAction, Object.assign({ id: post.id, action }, extra || {}));
        return res;
    }

    /**
     * The file's design opens in the Post designer, in this tab (2026-12-14):
     * its Back comes back to this post, at this file (?back=, checked on the
     * server). What is typed here is saved first.
     */
    async function openDesign(f) {
        if (dirty && !(await save(true))) return;
        const back = location.pathname + location.search + '#file-' + f.id;
        const withBack = (url) => url + (url.indexOf('?') === -1 ? '?' : '&') + 'back=' + encodeURIComponent(back);
        if (f.projectUrl) {
            location.href = withBack(f.projectUrl);
            return;
        }
        try {
            const doc = docFor(f);
            const res = await act('design', { fileId: f.id, doc: JSON.stringify(doc) });
            f.projectId = res.data.projectId;
            f.projectUrl = res.data.url;
            f.doc = doc;
            location.href = withBack(res.data.url);
        } catch (e) {
            Studio.toast('error', e.message);
        }
    }

    /** The page gets the focus back: a design may have been edited in the other tab. */
    async function refresh() {
        try {
            const res = await Studio.get(R.postsItem, { id: post.id, json: 1 });
            (res.data.photos || []).forEach((m) => D.addPhoto(m));
            const reelId = (p) => (p.reel ? p.reel.mediaId : 0);
            const before = JSON.stringify(post.files.map((f) => [f.id, f.projectId, f.doc])) + post.photo.status + post.photo.mediaId + '|' + reelId(post);
            const fresh = res.data.post;
            if (dirty) {
                // keep what was typed: only the designs and the photo come from the server
                post.files.forEach((f) => {
                    const g = fresh.files.find((x) => x.id === f.id);
                    if (g) Object.assign(f, { projectId: g.projectId, projectUrl: g.projectUrl, doc: g.doc, lastPost: g.lastPost });
                });
                post.photo = fresh.photo;
                if (fresh.photo.mediaId && fresh.photo.url) D.addPhoto({ id: fresh.photo.mediaId, url: fresh.photo.url });
                if (reelId(fresh) !== reelId(post)) post.reel = fresh.reel;
            } else {
                apply(fresh, false);
            }
            const after = JSON.stringify(post.files.map((f) => [f.id, f.projectId, f.doc])) + post.photo.status + post.photo.mediaId + '|' + reelId(post);
            if (before !== after) {
                if (dirty) {
                    renderPhoto();
                    renderFiles();
                    renderReel();
                    renderSchedule();
                } else fillForm();
            }
        } catch (e) { /* offline for a moment */ }
    }

    // ------------------------------------------------------------------
    // Schedule
    // ------------------------------------------------------------------

    /**
     * Schedule (2026-12-14): one way to schedule. Each picture is drawn and saved
     * to the library, then the Scheduler's composer opens with the pictures (and
     * their more photos), the reel and every caption ready; there the admin picks
     * the accounts (of any company), the sharing and the time.
     */
    function renderSchedule() {
        const has = post.files.length || post.reel;
        $id('piSchedule').innerHTML = (has ? '' : '<p class="text-dark small">This post has no files. Add one with "+ File".</p>')
            + '<button type="button" class="btn btn-success" id="piToScheduler"' + (has ? '' : ' disabled') + '><i class="bx bx-calendar-plus me-1"></i>Schedule in the Scheduler</button>'
            + (words() ? '<small class="text-dark d-block mt-2">Text only: the captions go out with no picture (Facebook, LinkedIn and Reddit take that).</small>' : '')
            + '<div class="pi-progress mt-2" id="piProgress"></div>';
    }

    /** Each reel platform's Scheduler options. */
    function reelOptions(f) {
        if (f.platform === 'facebook') return { as: 'reel' };
        if (f.platform === 'instagram') return { shareToFeed: true };
        if (f.platform === 'youtube') return { title: (reelTitle(f.caption) || String(post.title || '').replace(/\*/g, '')).slice(0, 100), privacy: 'public', madeForKids: false };
        if (f.platform === 'tiktok') return { mode: 'inbox' };
        return {};
    }

    /** Pinterest pins and Reddit posts carry their own title: the post's title, not "title · platform" (2026-12-09). */
    function targetOptions(f) {
        const max = { pinterest: 100, reddit: 300 }[f.platform];
        if (!max) return {};
        const title = String(post.title || '').replace(/\*/g, '').trim();
        return title ? { title: title.length > max ? title.slice(0, max - 1).replace(/\s+\S*$/, '') + '…' : title } : {};
    }

    async function toScheduler() {
        if (busy) return;
        const asWords = words();
        for (const f of post.files) {
            const ta = $id('piCap_' + f.id);
            const full = asWords ? String(ta ? ta.value : f.caption || '').trim() : captionFor(f, ta ? ta.value : f.caption);
            if (asWords && plat(f.platform).text && !full) {
                Studio.toast('warning', plat(f.platform).label + ': write the caption first. A post with words only needs words.');
                return;
            }
            if (full.length > (plat(f.platform).captionMax || 2200)) {
                Studio.toast('warning', plat(f.platform).label + ': the caption is too long. Make it shorter first.');
                return;
            }
        }
        for (const f of reelFiles()) {
            const ta = $id('piRCap_' + f.id);
            const text = ta ? ta.value : f.caption;
            if (reelCaptionFor(f, text).length > (reelPlat(f.platform).captionMax || 2200)) {
                Studio.toast('warning', reelPlat(f.platform).label + ': the caption is too long. Make it shorter first.');
                return;
            }
            if (f.platform === 'youtube' && reelTitle(text).length > 100) {
                Studio.toast('warning', 'YouTube Shorts: the first line (the title) can be 100 characters at most.');
                return;
            }
        }
        busy = true;
        const btn = $id('piToScheduler');
        if (btn) btn.disabled = true;
        const box = $id('piProgress');
        const say = (html) => { if (box) box.innerHTML = '<div class="text-dark">' + html + '</div>'; };
        try {
            if (!(await save(true))) throw new Error('The post could not be saved.');
            const slots = [];
            for (const f of post.files) {
                const ta = $id('piCap_' + f.id);
                if (asWords) {
                    slots.push({ fileId: f.id, platform: f.platform, variant: 'picture', media: [], caption: String(ta ? ta.value : f.caption || '').trim(), options: targetOptions(f) });
                    continue;
                }
                say('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(plat(f.platform).label) + ': drawing…');
                const img = await fullImage(f);
                const m = await Studio.upload(img.blob, {
                    kind: 'image', name: fileName(f), source: 'export', projectId: f.projectId || null, width: img.doc.width, height: img.doc.height, duration: null,
                    thumb: Studio.snapshot(img.canvas, img.canvas.width, img.canvas.height, 480), meta: { presetKey: f.sizeKey },
                }, (x) => say('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(plat(f.platform).label) + ': saving to the library… ' + Math.round(x * 100) + '%'));
                slots.push({ fileId: f.id, platform: f.platform, variant: 'picture', media: [m].concat(f.extras || []), caption: captionFor(f, ta ? ta.value : f.caption), options: targetOptions(f) });
            }
            if (post.reel) {
                const r = post.reel;
                const video = { id: r.mediaId, kind: 'video', url: r.url, thumb: r.thumb, duration: r.duration, width: r.width, height: r.height, mime: 'video/mp4', name: post.title + ' (reel)', status: 'ready', credits: r.credits || [] };
                reelFiles().forEach((f) => {
                    const ta = $id('piRCap_' + f.id);
                    slots.push({ fileId: f.id, platform: f.platform, variant: 'reel', media: [video], caption: reelCaptionFor(f, ta ? ta.value : f.caption), options: reelOptions(Object.assign({}, f, { caption: ta ? ta.value : f.caption })) });
                });
            }
            const handoff = { id: post.id, brandId: post.brandId, brandName: brand().name || '', title: String(post.title || '').replace(/\*/g, ''), slots };
            try {
                sessionStorage.setItem('studio.sched.library', JSON.stringify(handoff));
            } catch (e) {
                throw new Error('The browser did not let this page hand the post over (private mode?). Try in a normal window.');
            }
            say('<i class="bx bx-check text-success me-1"></i>Opening the Scheduler…');
            dirty = false;
            location.href = R.scheduler + '?library=' + post.id;
        } catch (e) {
            say('<span class="text-danger"><i class="bx bx-error-circle me-1"></i>' + esc(e.message) + '</span>');
            busy = false;
            if (btn) btn.disabled = false;
        }
    }

    // ------------------------------------------------------------------
    // Photo picker
    // ------------------------------------------------------------------

    let pickSeq = 0;
    let pickFor = null; // a file whose more photos are being picked (else the post's photo)
    async function loadPick(q) {
        const seq = ++pickSeq;
        const grid = $id('piPickGrid');
        grid.innerHTML = '<div class="text-dark"><i class="bx bx-loader-alt bx-spin"></i> Loading…</div>';
        try {
            const res = await Studio.get(R.library, Object.assign({ kind: 'image', per: 120 }, q ? { q } : {}));
            if (seq !== pickSeq) return;
            const list = (res.data || []).filter((m) => m.status === 'ready');
            grid.innerHTML = list.length ? list.map((m) => '<button type="button" data-media="' + m.id + '" title="' + esc(m.name) + '"><img src="' + esc(m.thumb || m.url) + '" alt="' + esc(m.name) + '" loading="lazy"></button>').join('')
                : '<p class="text-dark mb-0">No photos found.</p>';
            grid._list = list;
        } catch (e) {
            grid.innerHTML = '<p class="text-danger mb-0">' + esc(e.message) + '</p>';
        }
    }

    // ------------------------------------------------------------------
    // Wiring
    // ------------------------------------------------------------------

    let redraw = null;
    $id('piWords').addEventListener('input', (e) => {
        if (!e.target.dataset.w) return;
        count(e.target);
        markDirty();
        clearTimeout(redraw);
        redraw = setTimeout(() => {
            post.words = readWords();
            drawAll();
            post.files.forEach(capCount);
            syncReelCaptions();
        }, 250);
    });
    $id('piWords').addEventListener('change', (e) => {
        if (e.target.tagName === 'SELECT') {
            markDirty();
            post.words = readWords();
        }
    });
    ['piTitle', 'piThinking', 'piAlt'].forEach((id) => $id(id).addEventListener('input', markDirty));
    $id('piSources').addEventListener('input', () => {
        markDirty();
        renderSourceLinks();
    });
    $id('piPillar').addEventListener('change', () => {
        post.words = readWords();
        post.pillarId = Number($id('piPillar').value);
        renderWords();
        markDirty();
    });
    $id('piTemplate').addEventListener('change', async (e) => {
        const tpl = e.target.value;
        post.words = readWords();
        post.template = tpl;
        renderWords();
        drawAll();
        try {
            await act('template', { template: tpl });
        } catch (err) {
            Studio.toast('error', err.message);
        }
    });
    $id('piSave').addEventListener('click', () => save(false));
    $id('piFiles').addEventListener('input', (e) => {
        const id = e.target.dataset.cap;
        if (!id) return;
        const f = post.files.find((x) => String(x.id) === id);
        if (f) capCount(f);
        markDirty();
    });
    $id('piFiles').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-act]');
        if (!b) return;
        const f = post.files.find((x) => String(x.id) === b.closest('[data-file]').dataset.file);
        if (!f) return;
        const what = b.dataset.act;
        if (what === 'extra') {
            // more photos after the picture: picked from the library
            pickFor = f;
            $id('piPickWhat').textContent = 'Add a photo after the ' + plat(f.platform).label + ' picture';
            bootstrap.Modal.getOrCreateInstance($id('piPickModal')).show();
            loadPick('');
            return;
        }
        if (what === 'unextra') {
            f.extras = (f.extras || []).filter((m) => String(m.id) !== b.dataset.m);
            markDirty();
            renderFiles();
            return;
        }
        if (what === 'design') openDesign(f);
        if (what === 'download') {
            b.disabled = true;
            try {
                const img = await fullImage(f);
                Studio.download(img.blob, fileName(f));
            } finally {
                b.disabled = false;
            }
        }
        if (what === 'copy') {
            const text = captionFor(f, $id('piCap_' + f.id).value);
            try {
                await navigator.clipboard.writeText(text);
                Studio.toast('success', 'Caption copied' + (text !== $id('piCap_' + f.id).value.trim() ? ' (with the photo credit)' : '') + '.');
            } catch (err) {
                Studio.toast('error', 'The browser did not allow copying.');
            }
        }
        if (what === 'reset') {
            if (!(await Studio.confirm('The edited design stays in your Studio projects.', { title: 'Draw this file from the post\'s words again?', ok: 'Draw it again' }))) return;
            try {
                const res = await act('resetDesign', { fileId: f.id });
                f.projectId = null;
                f.projectUrl = null;
                f.doc = null;
                Studio.toast('success', res.message);
                renderFiles();
            } catch (err) {
                Studio.toast('error', err.message);
            }
        }
        if (what === 'remove') {
            if (!(await Studio.confirm('', { title: 'Remove the ' + plat(f.platform).label + ' file from this post?', ok: 'Remove', danger: true }))) return;
            try {
                const res = await act('removeFile', { fileId: f.id });
                apply(res.data, true);
                renderFiles();
                renderSchedule();
            } catch (err) {
                Studio.toast('error', err.message);
            }
        }
    });
    $id('piAddFile').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-add]');
        if (!b) return;
        try {
            const res = await act('addFile', { platform: b.dataset.add });
            apply(res.data, true);
            renderFiles();
            renderSchedule();
        } catch (err) {
            Studio.toast('error', err.message);
        }
    });
    $id('piPhoto').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-photo]');
        if (!b) return;
        if (b.dataset.photo === 'pick') {
            pickFor = null;
            $id('piPickWhat').textContent = 'Choose a photo';
            bootstrap.Modal.getOrCreateInstance($id('piPickModal')).show();
            loadPick('');
            return;
        }
        b.disabled = true;
        try {
            const res = await act('retryPhoto');
            apply(res.data, true);
            Studio.toast(res.data.photo.status === 'ready' ? 'success' : 'info', res.message);
            renderPhoto();
            renderFiles();
        } catch (err) {
            Studio.toast('error', err.message);
            b.disabled = false;
        }
    });
    let pickTyping = null;
    $id('piPickSearch').addEventListener('input', (e) => {
        clearTimeout(pickTyping);
        pickTyping = setTimeout(() => loadPick(e.target.value.trim()), 300);
    });
    $id('piPickGrid').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-media]');
        if (!b) return;
        const m = ($id('piPickGrid')._list || []).find((x) => String(x.id) === b.dataset.media);
        if (pickFor) {
            const f = pickFor;
            const max = Math.max(0, Number(plat(f.platform).images || 1) - 1);
            f.extras = f.extras || [];
            if (m && !f.extras.some((x) => x.id === m.id) && f.extras.length < max) f.extras.push(m);
            pickFor = null;
            bootstrap.Modal.getOrCreateInstance($id('piPickModal')).hide();
            markDirty();
            renderFiles();
            Studio.toast('success', 'Added after the ' + plat(f.platform).label + ' picture. Save to keep it.');
            return;
        }
        try {
            if (m) D.addPhoto(m);
            const res = await act('setPhoto', { mediaId: Number(b.dataset.media) });
            apply(res.data, true);
            bootstrap.Modal.getOrCreateInstance($id('piPickModal')).hide();
            renderPhoto();
            renderFiles();
            Studio.toast('success', res.message + (post.files.some((f) => f.doc) ? '. Edited designs keep the photo they had.' : '.'));
        } catch (err) {
            Studio.toast('error', err.message);
        }
    });
    $id('piSchedule').addEventListener('click', (e) => {
        if (e.target.closest('#piToScheduler')) toScheduler();
    });
    // Picture | Words only (2026-12-14)
    $id('piFormat').addEventListener('change', (e) => {
        if (e.target.name !== 'piFormat') return;
        post.format = e.target.value;
        markDirty();
        renderFiles();
        renderSchedule();
    });
    $id('piReelMake').addEventListener('click', makeReel);
    $id('piReel').addEventListener('input', (e) => {
        const id = e.target.dataset.rcap;
        if (!id) return;
        const f = reelFiles().find((x) => String(x.id) === id);
        if (f) reelCount(f);
        markDirty();
    });
    $id('piReel').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-ract]');
        if (!b) return;
        if (b.dataset.ract === 'copy') {
            const f = reelFiles().find((x) => String(x.id) === b.dataset.f);
            if (!f) return;
            const text = reelCaptionFor(f, $id('piRCap_' + f.id).value);
            try {
                await navigator.clipboard.writeText(text);
                Studio.toast('success', 'Caption copied.');
            } catch (err) {
                Studio.toast('error', 'The browser did not allow copying.');
            }
        }
        if (b.dataset.ract === 'remove') {
            if (!(await Studio.confirm('The video stays in your Studio library.', { title: 'Remove the reel from this post?', ok: 'Remove', danger: true }))) return;
            try {
                const res = await act('removeReel');
                apply(res.data, true);
                renderReel();
                renderSchedule();
                Studio.toast('success', res.message);
            } catch (err) {
                Studio.toast('error', err.message);
            }
        }
    });
    $id('piCustom').addEventListener('click', async (e) => {
        const b = e.currentTarget;
        b.disabled = true;
        try {
            if (dirty && !post.custom && !(await save(true))) return; // what is typed is kept first, so it is what gets learned
            const res = await act('custom', { on: post.custom ? 0 : 1 });
            post.custom = !!res.data.custom;
            renderCustom();
            Studio.toast('success', res.message);
        } catch (err) {
            Studio.toast('error', err.message);
        } finally {
            b.disabled = false;
        }
    });
    $id('piDuplicate').addEventListener('click', async () => {
        try {
            const res = await act('duplicate');
            location.href = res.data.url;
        } catch (err) {
            Studio.toast('error', err.message);
        }
    });
    $id('piDelete').addEventListener('click', async () => {
        if (!(await Studio.confirm('Its edited designs stay in your Studio projects.', { title: 'Delete this post?', ok: 'Delete', danger: true }))) return;
        try {
            await act('delete');
            location.href = R.posts + '?brand=' + post.brandId;
        } catch (err) {
            Studio.toast('error', err.message);
        }
    });
    window.addEventListener('focus', refresh);
    window.addEventListener('beforeunload', (e) => {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });
    // the photo may still be on its way: look again now and then
    setInterval(() => {
        if (!document.hidden && (post.photo.status === 'pending' || post.photo.status === 'fetching')) refresh();
    }, 20000);

    fillForm();

    // back from the Post designer (#file-<id>): bring that platform's file into view and flash it
    function showHashFile() {
        const m = /^#file-(\d+)$/.exec(location.hash || '');
        const el = m ? $id('file-' + m[1]) : null;
        if (!el) return;
        el.scrollIntoView({ block: 'center' });
        el.classList.remove('pi-flash');
        void el.offsetWidth; // restart the flash
        el.classList.add('pi-flash');
        setTimeout(() => el.classList.remove('pi-flash'), 2200);
    }
    setTimeout(showHashFile, 150);
    window.addEventListener('hashchange', showHashFile);
})();
