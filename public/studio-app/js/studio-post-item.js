/*
 * DS AXIS Studio: one post of the Post library (/studio-posts-item?id=,
 * 2026-12-07). Its files (one per platform) are drawn from its words and photo
 * the way the Post designer draws them (studio-design-library.js), unless a
 * file was opened and edited in the designer: then its design is drawn. Here:
 * the words, the captions, the photo, the thinking and sources, and the
 * schedule (each file drawn, saved to the library, handed to the Scheduler).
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
    let post = C.post;
    let pillars = C.pillars || [];
    let dirty = false;
    let busy = false;

    const pillarOf = (id) => pillars.find((p) => Number(p.id) === Number(id));
    const pillarKey = () => (pillarOf(post.pillarId) || {}).key || '';
    const brand = () => (C.brands || []).find((b) => Number(b.id) === Number(post.brandId)) || {};
    const plat = (k) => PLATFORMS[k] || { label: k, icon: 'bx-globe', color: '#6c757d', captionMax: 2200 };
    /** Only web addresses become links. */
    const web = (u) => (/^https?:\/\//i.test(String(u || '')) ? String(u) : '');
    (C.photos || []).forEach((m) => D.addPhoto(m));

    // ------------------------------------------------------------------
    // The words on the picture
    // ------------------------------------------------------------------

    /** The fields a pillar puts on its picture: [key, label, limit, kind]. */
    function fieldsFor(key) {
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
        if (!credit || !usesPhoto(f) || cap.indexOf(credit) !== -1) return cap;
        const max = plat(f.platform).captionMax || 2200;
        const full = cap + (cap ? '\n\n' : '') + credit;
        if (full.length <= max) return full;
        return cap + (cap ? '\n\n' : '') + 'Photo: ' + (post.photo.creator || 'see source') + ' (CC BY)';
    }

    function fileHtml(f) {
        const p = plat(f.platform);
        const size = SIZES[f.sizeKey] || { width: 1080, height: 1350, label: f.sizeKey };
        const last = f.lastPost ? '<div class="small text-dark mt-1"><i class="bx bx-calendar-check text-success me-1"></i>Last scheduled ' + esc(f.lastPost.at || f.lastScheduledAt || '') + ' (' + esc(f.lastPost.status) + ') · <a href="' + esc(f.lastPost.url) + '" target="_blank" rel="noopener">open in the Scheduler</a></div>' : '';
        const photoFlag = !f.doc && (post.photo.status === 'pending' || post.photo.status === 'fetching') ? '<span class="pl-flag"><i class="bx bx-loader-alt bx-spin"></i> Photo coming</span>' : '';
        return '<div class="pi-file" data-file="' + f.id + '">'
            + '<div><div class="pi-prev" style="aspect-ratio:' + size.width + '/' + size.height + '"><canvas aria-label="Preview of the ' + esc(p.label) + ' file"></canvas>' + photoFlag + '</div>'
            + '<div class="pi-actions">'
            + '<button type="button" class="btn btn-sm btn-primary" data-act="design"><i class="bx bx-palette me-1"></i>' + (f.projectId ? 'Open design' : 'Edit design') + '</button>'
            + '<button type="button" class="btn btn-sm btn-light" data-act="download" title="Download as JPG"><i class="bx bx-download"></i></button>'
            + (f.projectId ? '<button type="button" class="btn btn-sm btn-light" data-act="reset" title="Draw it from the post\'s words again"><i class="bx bx-reset"></i></button>' : '')
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="remove" title="Remove this file"><i class="bx bx-trash"></i></button>'
            + '</div></div>'
            + '<div><div class="pi-file-head"><h6><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i> ' + esc(p.label) + '</h6>'
            + '<small class="text-secondary">' + size.width + '×' + size.height + '</small>'
            + (f.projectId ? '<span class="badge bg-warning text-dark">Edited design</span>' : '<span class="badge bg-light text-dark">From the words</span>') + '</div>'
            + '<label class="visually-hidden" for="piCap_' + f.id + '">' + esc(p.label) + ' caption</label>'
            + '<textarea class="form-control" id="piCap_' + f.id + '" data-cap="' + f.id + '" rows="8">' + esc(f.caption) + '</textarea>'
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

    function fillForm() {
        $id('piTitle').value = post.title;
        renderOccasion();
        $id('piPillar').innerHTML = pillars.map((p) => '<option value="' + p.id + '"' + (Number(p.id) === Number(post.pillarId) ? ' selected' : '') + '>' + esc(p.name) + '</option>').join('');
        const tpls = Object.keys(D.TEMPLATES).filter((k) => /^lib/.test(k));
        $id('piTemplate').innerHTML = tpls.map((k) => '<option value="' + k + '"' + (k === post.template ? ' selected' : '') + '>' + esc(D.TEMPLATES[k].label) + '</option>').join('');
        $id('piThinking').value = post.thinking || '';
        $id('piSources').value = (post.sources || []).join('\n');
        $id('piAlt').value = post.alt || '';
        renderSourceLinks();
        renderWords();
        renderPhoto();
        renderFiles();
        renderSchedule();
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
        if (keepTyped) document.querySelectorAll('[data-cap]').forEach((ta) => (typed[ta.dataset.cap] = ta.value));
        if (fresh.photo && fresh.photo.mediaId && fresh.photo.url) D.addPhoto({ id: fresh.photo.mediaId, url: fresh.photo.url });
        post = fresh;
        if (keepTyped) post.files.forEach((f) => { if (typed[f.id] !== undefined) f.caption = typed[f.id]; });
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
            files: post.files.map((f) => ({ id: f.id, caption: ($id('piCap_' + f.id) || {}).value || '' })),
        };
        const btn = $id('piSave');
        btn.disabled = true;
        try {
            const res = await Studio.api('POST', R.postsSave, body);
            apply(res.data, false);
            markClean();
            if (!quiet) Studio.toast('success', 'Saved');
            renderPhoto();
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

    async function openDesign(f) {
        if (f.projectUrl) {
            window.open(f.projectUrl, '_blank', 'noopener');
            return;
        }
        if (dirty && !(await save(true))) return;
        const win = window.open('', '_blank'); // opened now, so the browser does not block it
        try {
            const doc = docFor(f);
            const res = await act('design', { fileId: f.id, doc: JSON.stringify(doc) });
            f.projectId = res.data.projectId;
            f.projectUrl = res.data.url;
            f.doc = doc;
            if (win) win.location = res.data.url;
            else location.href = res.data.url;
            renderFiles();
        } catch (e) {
            if (win) win.close();
            Studio.toast('error', e.message);
        }
    }

    /** The page gets the focus back: a design may have been edited in the other tab. */
    async function refresh() {
        try {
            const res = await Studio.get(R.postsItem, { id: post.id, json: 1 });
            (res.data.photos || []).forEach((m) => D.addPhoto(m));
            const before = JSON.stringify(post.files.map((f) => [f.id, f.projectId, f.doc])) + post.photo.status + post.photo.mediaId;
            const fresh = res.data.post;
            if (dirty) {
                // keep what was typed: only the designs and the photo come from the server
                post.files.forEach((f) => {
                    const g = fresh.files.find((x) => x.id === f.id);
                    if (g) Object.assign(f, { projectId: g.projectId, projectUrl: g.projectUrl, doc: g.doc, lastPost: g.lastPost });
                });
                post.photo = fresh.photo;
                if (fresh.photo.mediaId && fresh.photo.url) D.addPhoto({ id: fresh.photo.mediaId, url: fresh.photo.url });
            } else {
                apply(fresh, false);
            }
            const after = JSON.stringify(post.files.map((f) => [f.id, f.projectId, f.doc])) + post.photo.status + post.photo.mediaId;
            if (before !== after) {
                if (dirty) {
                    renderPhoto();
                    renderFiles();
                } else fillForm();
            }
        } catch (e) { /* offline for a moment */ }
    }

    // ------------------------------------------------------------------
    // Schedule
    // ------------------------------------------------------------------

    function tomorrowAt(h) {
        const d = new Date();
        d.setDate(d.getDate() + 1);
        d.setHours(h, 0, 0, 0);
        const pad = (n) => String(n).padStart(2, '0');
        return { date: d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()), time: pad(h) + ':00' };
    }

    function renderSchedule() {
        const at = tomorrowAt(19);
        const rows = ORDER.filter((k) => post.files.some((f) => f.platform === k)).map((k) => {
            // an account posts its own platform's file, or the one it shares (a Facebook profile: the Facebook file)
            const accs = (C.accounts || []).filter((a) => (a.file || a.platform) === k);
            const p = plat(k);
            if (!accs.length) {
                // saving the platform's app in Settings connects nothing: the company's own Connect button does
                const button = (C.connect || {})[k] || ((k === 'facebook' || k === 'instagram') ? 'Facebook + Instagram' : p.label);
                const who = brand().name || 'this company';
                return '<div class="pi-acc is-off"><i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i><span class="text-secondary small">No ' + esc(p.label) + ' connected for ' + esc(who) + ' yet. In <a href="' + esc(R.settings) + '" target="_blank" rel="noopener">Settings</a>, press <b>' + esc(button) + '</b> under ' + esc(who) + ' and tick its account.</span></div>';
            }
            return accs.map((a) => '<label class="pi-acc' + (a.connected ? '' : ' is-off') + '" for="piAcc_' + a.id + '">'
                + '<input class="form-check-input mt-0" type="checkbox" id="piAcc_' + a.id + '" data-acc="' + a.id + '" data-platform="' + esc(k) + '"' + (a.connected ? ' checked' : '') + '>'
                + '<i class="bx ' + esc(p.icon) + '" style="color:' + esc(p.color) + '"></i><span class="text-dark">' + esc(a.name) + (a.label && a.platform !== k ? ' <small class="text-secondary">(' + esc(a.label) + ')</small>' : '') + '</span>'
                + (a.connected ? '' : '<span class="badge bg-warning text-dark ms-auto">Reconnect</span>') + '</label>').join('');
        }).join('');
        $id('piSchedule').innerHTML = '<div class="row g-2 mb-3"><div class="col-7"><label class="form-label small" for="piDate">Date</label><input type="date" class="form-control" id="piDate" value="' + at.date + '"></div>'
            + '<div class="col-5"><label class="form-label small" for="piTime">Time</label><input type="time" class="form-control" id="piTime" value="' + at.time + '"></div></div>'
            + (rows || '<p class="text-secondary small">This post has no files.</p>')
            + '<div class="d-flex flex-wrap gap-2 mt-3"><button type="button" class="btn btn-success" data-when="later"><i class="bx bx-calendar-plus me-1"></i>Schedule</button>'
            + '<button type="button" class="btn btn-outline-primary" data-when="now"><i class="bx bx-send me-1"></i>Post now</button>'
            + '<button type="button" class="btn btn-light" data-when="draft"><i class="bx bx-edit me-1"></i>Save as drafts</button></div>'
            + '<div class="pi-progress mt-2" id="piProgress"></div>';
    }

    /** Pinterest pins and Reddit posts carry their own title: the post's title, not "title · platform" (2026-12-09). */
    function targetOptions(f, accountId) {
        const acc = (C.accounts || []).find((a) => Number(a.id) === Number(accountId)) || {};
        const max = { pinterest: 100, reddit: 300 }[acc.platform];
        if (!max) return {};
        const title = String(post.title || '').replace(/\*/g, '').trim();
        return title ? { title: title.length > max ? title.slice(0, max - 1).replace(/\s+\S*$/, '') + '…' : title } : {};
    }

    async function schedule(when) {
        if (busy) return;
        const picked = Array.from(document.querySelectorAll('[data-acc]:checked')).map((el) => ({ id: Number(el.dataset.acc), platform: el.dataset.platform }));
        const jobs = post.files.filter((f) => picked.some((a) => a.platform === f.platform));
        if (!jobs.length) {
            Studio.toast('warning', 'Tick at least one account.');
            return;
        }
        let scheduledAt = null;
        if (when === 'later') {
            const d = $id('piDate').value, t = $id('piTime').value;
            if (!d || !t) {
                Studio.toast('warning', 'Pick the date and time.');
                return;
            }
            scheduledAt = d + ' ' + t;
            if (new Date(d + 'T' + t) < new Date()) {
                Studio.toast('warning', 'That time has already passed.');
                return;
            }
        }
        for (const f of jobs) {
            const ta = $id('piCap_' + f.id);
            const full = captionFor(f, ta ? ta.value : f.caption);
            if (full.length > (plat(f.platform).captionMax || 2200)) {
                Studio.toast('warning', plat(f.platform).label + ': the caption is too long. Make it shorter first.');
                return;
            }
        }
        if (when === 'now' && !confirm('Post ' + jobs.length + ' file' + (jobs.length > 1 ? 's' : '') + ' now?')) return;
        busy = true;
        document.querySelectorAll('[data-when]').forEach((b) => (b.disabled = true));
        const box = $id('piProgress');
        box.innerHTML = jobs.map((f) => '<div id="piJob_' + f.id + '" class="text-dark"><i class="bx ' + esc(plat(f.platform).icon) + ' me-1"></i>' + esc(plat(f.platform).label) + ': <span>waiting…</span></div>').join('');
        const say = (f, html) => { const el = document.querySelector('#piJob_' + f.id + ' span'); if (el) el.innerHTML = html; };
        try {
            if (!(await save(true))) throw new Error('The post could not be saved.');
            const media = {}, postFor = {};
            for (const f of post.files.filter((x) => jobs.some((j) => j.id === x.id))) {
                try {
                    say(f, '<i class="bx bx-loader-alt bx-spin"></i> drawing…');
                    const img = await fullImage(f);
                    const m = await Studio.upload(img.blob, {
                        kind: 'image', name: fileName(f), source: 'export', projectId: f.projectId || null, width: img.doc.width, height: img.doc.height, duration: null,
                        thumb: Studio.snapshot(img.canvas, img.canvas.width, img.canvas.height, 480), meta: { presetKey: f.sizeKey },
                    }, (x) => say(f, '<i class="bx bx-loader-alt bx-spin"></i> saving to the library… ' + Math.round(x * 100) + '%'));
                    say(f, '<i class="bx bx-loader-alt bx-spin"></i> handing it to the Scheduler…');
                    const res = await Studio.api('POST', R.schedulerSave, {
                        brandId: post.brandId,
                        mediaId: m.id,
                        title: (post.title + ' · ' + plat(f.platform).label).slice(0, 150),
                        caption: captionFor(f),
                        when,
                        scheduledAt,
                        targets: picked.filter((a) => a.platform === f.platform).map((a) => ({ accountId: a.id, options: targetOptions(f, a.id) })),
                    });
                    media[f.id] = m.id;
                    postFor[f.id] = res.data.id;
                    say(f, '<i class="bx bx-check text-success"></i> ' + esc(res.message) + ' <a href="' + esc(R.schedulerShow + '?id=' + res.data.id) + '" target="_blank" rel="noopener">Open</a>');
                } catch (e) {
                    say(f, '<i class="bx bx-error-circle text-danger"></i> <span class="text-danger">' + esc(e.message) + '</span>');
                }
            }
            if (Object.keys(postFor).length) {
                const res = await act('scheduled', { media, postFor });
                apply(res.data, true);
                renderFiles();
                Studio.toast('success', when === 'draft' ? 'Saved as drafts in the Scheduler.' : when === 'now' ? 'Posting now.' : 'Scheduled.');
            }
        } catch (e) {
            Studio.toast('error', e.message);
        } finally {
            busy = false;
            document.querySelectorAll('[data-when]').forEach((b) => (b.disabled = false));
        }
    }

    // ------------------------------------------------------------------
    // Photo picker
    // ------------------------------------------------------------------

    let pickSeq = 0;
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
        post.template = tpl;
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
            if (!confirm('Draw this file from the post\'s words again? The edited design stays in your Studio projects.')) return;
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
            if (!confirm('Remove the ' + plat(f.platform).label + ' file from this post?')) return;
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
        const b = e.target.closest('[data-when]');
        if (b) schedule(b.dataset.when);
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
        if (!confirm('Delete this post? Its edited designs stay in your Studio projects.')) return;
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
})();
