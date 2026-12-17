/*
 * DS AXIS Studio: the AI post maker (/studio-make, 2026-12-09).
 *
 *   1. Brief   a photo (optional), the company (its theme is the design's
 *              look) and what the post is about.
 *   2. Pick    designs drawn here from the AI's ideas (two layouts each, a
 *              layout can be swapped), and two captions per platform, each
 *              rewritable with a prompt.
 *   3. Design  the chosen design in the Post designer itself, full screen as
 *              in Create & edit (an iframe of /studio-design?embed=1 over the
 *              page, handed the design through window.StudioDesignBridge):
 *              its templates, elements, photos, brand and AI tabs, layers,
 *              crop, rulers and grid, undo; this post's layouts and its photo
 *              under Templates and Photos; "Back to Pick" and "Next" in its
 *              own top bar. Edits are kept in st.edit.doc (null while the
 *              design is a layout as drawn from the words).
 *   4. Words   the words on the picture and the captions per platform.
 *
 * Every "rewrite with AI" keeps its prompt in its own box, and what the AI
 * wrote in another (editable): "Use this" puts it in, "Write again" re-runs.
 *   5. Save    the post drawn in every platform's size, a reel if you like
 *              (studio-reel.js), then saved to the Post library, to schedule
 *              from its page.
 *
 * The designs are the Post library's own (studio-design-library.js D.libDoc):
 * the AI writes the words, the layouts that take them cleanly (D.libFits) draw
 * them. Kept in localStorage while you work, so a reload loses nothing.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = Studio.D;
    const C = window.STUDIO_DESIGN;
    const R = C.routes;
    const esc = Studio.esc;
    const $id = (id) => document.getElementById(id);
    if (!$id('mkApp')) return;

    const KEY = 'studio-make-v1';
    const SIZES = C.sizes || {};
    const FILE_SIZES = C.fileSizes || {};
    const PLAT = C.platforms || {};
    const plat = (k) => PLAT[k] || { label: k, icon: 'bx-globe', color: '#6c757d', captionMax: 2200 };
    const REEL_LABELS = C.reelLabels || {};
    const TYPE_LABELS = { statement: 'Insight', tips: 'Tips', question: 'Question', myth: 'Myth vs fact', quote: 'Quote', announce: 'Announcement' };
    // the layouts that suit each kind best (others still come up with the shuffle)
    const PREFER = {
        statement: ['libtop', 'libsplit', 'libfull', 'libbold', 'captionbar', 'circlephoto', 'statement', 'explained', 'tipday'],
        tips: ['libtips', 'tips', 'howto', 'quickfacts'],
        question: ['libask', 'question', 'wouldyou'],
        myth: ['libmyth', 'myth'],
        quote: ['libquote', 'libquote2', 'quotephoto', 'quoteday'],
        announce: ['announce', 'libtop', 'fullcta', 'promo', 'update', 'feature', 'service', 'libfull'],
    };
    // layouts whose fixed parts say something the AI's words may not (stars of a review, a farm emoji, "swipe"...)
    const SKIP = new Set(['blank', 'mistakes', 'carousel', 'slide', 'endslide', 'quote', 'review', 'testiphoto', 'team', 'welcome', 'shoutout', 'anniversary', 'award', 'thisorthat', 'rule', 'partner', 'featuredin', 'cornerlabel']);
    // layouts made for one kind only (a ✕ / ✓ pair, A / B answers, numbered tips)
    const ONLY = { myth: 'myth', libmyth: 'myth', question: 'question', libask: 'question', wouldyou: 'question', quiz: 'question', react: 'question', rate: 'question', tips: 'tips', libtips: 'tips' };
    // the kinds of layout (D.TEMPLATES[k].group) each kind of post may use
    const GROUPS = { statement: ['photo', 'announce', 'teach'], tips: ['teach', 'photo'], question: ['engage', 'photo'], myth: ['teach', 'photo'], quote: ['people', 'engage', 'photo'], announce: ['announce', 'plan', 'photo'] };
    // made for one occasion (a job opening, a webinar, a sale...): only for announcements
    const NICHE = new Set(['hiring', 'webinar', 'giveaway', 'winner', 'preorder', 'sale', 'product', 'bundle', 'teaser', 'launch', 'milestone', 'agenda', 'savedate', 'deadline', 'reminder', 'roadmap']);
    // fine, but rarely the best: last in the list
    const LATE = new Set(['timeline', 'glossary', 'toolkit', 'lesson', 'bts', 'phone', 'browser', 'challenge', 'guess', 'caption', 'tagfriend', 'fillblank', 'polaroid']);
    const STEPS = [['brief', 'Brief'], ['pick', 'Pick'], ['design', 'Design'], ['edit', 'Words & captions'], ['save', 'Every format']];
    const MAIN = 'ig_portrait'; // the size the design is made in; every other size follows it
    (C.photos || []).forEach((m) => D.addPhoto(m));

    // ------------------------------------------------------------------
    // State (kept in the browser while you work)
    // ------------------------------------------------------------------

    function fresh() {
        return {
            v: 1, step: 'brief', brandId: C.preBrand || ((C.companies || [])[0] || {}).id || null, photo: null,
            brief: '', language: 'taglish', emoji: 'some', title: '', alt: '', ideas: [], designs: [], chosen: 0, caps: {}, edit: null, reel: null, reelCaps: {}, reelHow: {}, reelResult: {}, saved: null,
        };
    }
    function load() {
        try {
            const s = JSON.parse(localStorage.getItem(KEY) || 'null');
            return s && s.v === 1 ? s : null;
        } catch (e) {
            return null;
        }
    }
    function persist() {
        try {
            const copy = JSON.parse(JSON.stringify(st));
            // what is being fetched now is not kept
            Object.values(copy.caps || {}).forEach((byP) => Object.values(byP).forEach((c) => { delete c.busy; delete c.error; }));
            localStorage.setItem(KEY, JSON.stringify(copy));
        } catch (e) { /* full or blocked: it still works, it just won't survive a reload */ }
    }

    // a draft in progress survives a reload; a photo sent here, or another company's draft, starts afresh
    let st = load();
    if (!st || st.saved || C.prePhoto || C.preBrief || (C.preBrand && Number(C.preBrand) !== Number(st.brandId) && st.ideas.length)) st = fresh();
    if (C.prePhoto) st.photo = photoOf(C.prePhoto);
    if (C.preBrand) st.brandId = C.preBrand;
    // "Make a post like this" on a swipe file save (2026-12-16): its prompt is ready to change
    if (C.preBrief) st.brief = String(C.preBrief);
    if (st.photo) D.addPhoto(st.photo);
    // what was being written when the page went is not coming back
    Object.keys(st.reelCaps || {}).forEach((k) => { if (k.indexOf('_busy_') === 0) delete st.reelCaps[k]; });

    function photoOf(m) {
        return { id: Number(m.id), url: m.url, thumb: m.thumb || m.url, name: m.name || '' };
    }
    const company = () => (C.companies || []).find((c) => Number(c.id) === Number(st.brandId)) || null;
    const photoId = () => (st.photo ? st.photo.id : null);
    /** The platforms whose photo file gets a caption here (YouTube and TikTok only take the reel). */
    const capPlatforms = () => { const c = company(); return c ? c.captions.filter((k) => c.files.indexOf(k) !== -1) : []; };
    /** The reel's own captions: platforms with no photo file (YouTube Shorts, TikTok). */
    const reelCapPlatforms = () => { const c = company(); return c ? c.reels.filter((k) => c.files.indexOf(k) === -1 && PLAT[k]) : []; };
    const pillarByKey = (k) => (C.pillars || []).find((p) => p.key === k);

    // ------------------------------------------------------------------
    // Layouts: which designs take an idea's words cleanly
    // ------------------------------------------------------------------

    const FITS = new Map();
    function fitOf(key) {
        if (!FITS.has(key)) FITS.set(key, D.libFits(key));
        return FITS.get(key);
    }

    /** The idea's layouts, best first: they show its words (and the photo when there is one). */
    function candidates(idea) {
        const w = idea.words || {};
        const hasPhoto = !!photoId();
        const pts = (w.points || []).length;
        const main = idea.type === 'quote' ? 'quote' : 'headline';
        const scored = [];
        for (const key of Object.keys(D.TEMPLATES)) {
            const fit = fitOf(key);
            if (!fit || SKIP.has(key) || (ONLY[key] && ONLY[key] !== idea.type)) continue;
            if (NICHE.has(key) && idea.type !== 'announce') continue;
            if (GROUPS[idea.type] && GROUPS[idea.type].indexOf(D.TEMPLATES[key].group) === -1) continue;
            if (fit.photo && !hasPhoto) continue; // an empty photo box looks broken
            const roles = new Set(fit.roles);
            if (!roles.has(main)) continue;
            // a big number, a date's details or a person's role the AI does not write
            if (['number', 'details', 'role'].some((r) => roles.has(r) && !w[r])) continue;
            const takesPoints = roles.has('points') || roles.has('point1');
            if (!!pts !== takesPoints) continue;
            if (idea.type === 'myth' && !(roles.has('points') || roles.has('point2'))) continue;
            let score = 0;
            ['label', 'sub', 'body', 'cta', 'name'].forEach((k) => {
                if (w[k] && roles.has(k)) score += 2;
                else if (w[k]) score -= 2; // words that would not show
            });
            if (hasPhoto && fit.photo) score += 3;
            // the best-suited layouts first, in their order
            const best = (PREFER[idea.type] || []).indexOf(key);
            if (best !== -1) score += 12 - best * 0.5;
            if (LATE.has(key)) score -= 5;
            if (idea.type === 'quote' && roles.has('name')) score += 1;
            scored.push({ key, score });
        }
        scored.sort((a, b) => b.score - a.score);
        const out = scored.map((s) => s.key);
        if (!out.length) out.push(hasPhoto ? (PREFER[idea.type] || [])[0] || 'libtop' : 'statement');
        return out;
    }

    function docOf(tpl, sizeKey, words) {
        const size = SIZES[sizeKey] || SIZES.ig_portrait || { width: 1080, height: 1350 };
        const doc = D.libDoc(tpl, size.width, size.height, st.brandId, words, photoId());
        doc.width = size.width;
        doc.height = size.height;
        doc.sizeKey = sizeKey;
        if (!doc.brandId) doc.brandId = st.brandId;
        return doc;
    }

    /**
     * The post's design in a size: the one edited in the designer (its layers
     * sit by fractions of the canvas, so it re-flows like the designer's own
     * size change), else drawn from the layout and the words.
     */
    function docAt(sizeKey) {
        if (!st.edit.doc) return docOf(st.edit.template, sizeKey, st.edit.words);
        const size = SIZES[sizeKey] || SIZES[MAIN] || { width: 1080, height: 1350 };
        const doc = JSON.parse(JSON.stringify(st.edit.doc));
        doc.width = size.width;
        doc.height = size.height;
        doc.sizeKey = sizeKey;
        doc.brandId = st.brandId;
        return doc;
    }

    const POINT = /^point([1-3])$/;
    /** The words as the edited design shows them (what the reel, the captions and the library keep). */
    function wordsOf(doc, old) {
        const w = JSON.parse(JSON.stringify(old || {}));
        let pts = null;
        for (const L of doc.layers || []) {
            if (!L.role) continue;
            if (L.type === 'text') {
                const m = POINT.exec(L.role);
                if (m) {
                    pts = pts || (w.points || []).slice();
                    pts[Number(m[1]) - 1] = String(L.text || '');
                } else if (FIELD[L.role]) w[L.role] = String(L.text || '').trim();
            } else if (L.type === 'list' && L.role === 'points' && Array.isArray(L.items)) pts = L.items.map(String);
        }
        if (pts) w.points = pts.map((x) => String(x || '').trim()).filter(Boolean);
        Object.keys(w).forEach((k) => { if (w[k] === '' || (Array.isArray(w[k]) && !w[k].length)) delete w[k]; });
        return w;
    }

    /** The words typed in step 4 onto the edited design (an emptied box empties its text). */
    function putWords(doc, w, keys) {
        D.applyWords(doc, w);
        for (const L of doc.layers || []) {
            if (L.type !== 'text' || !L.role) continue;
            const m = POINT.exec(L.role);
            const key = m ? 'p' + (Number(m[1]) - 1) : L.role;
            if (keys.indexOf(key) === -1) continue;
            const v = m ? (w.points || [])[Number(m[1]) - 1] : w[L.role];
            if (!String(v || '').trim()) L.text = '';
        }
    }

    /** Draws a design on a canvas as wide as its box (sharp on any screen). */
    async function paint(el, doc, maxPx) {
        const seq = (el._seq = (el._seq || 0) + 1);
        await Promise.all([D.fontsFor(doc), D.loadAll(doc)]);
        if (seq !== el._seq) return;
        const w = Math.round(Math.min(maxPx || 720, Math.max(200, (el.parentNode.clientWidth || 300) * (window.devicePixelRatio || 1))));
        const scale = w / doc.width;
        el.width = w;
        el.height = Math.round(doc.height * scale);
        D.render(el.getContext('2d'), doc, { scale, editing: false });
    }
    let redrawT = null;
    D.onImage = () => {
        clearTimeout(redrawT);
        redrawT = setTimeout(drawStep, 150);
    };

    // ------------------------------------------------------------------
    // The steps
    // ------------------------------------------------------------------

    function go(step) {
        st.step = step;
        persist();
        render();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function renderSteps() {
        const at = STEPS.findIndex((s) => s[0] === st.step);
        const reach = (i) => i === 0 || (i === 1 && st.ideas.length) || (i >= 2 && st.edit);
        $id('mkSteps').innerHTML = STEPS.map((s, i) => '<button type="button" class="mk-step' + (i === at ? ' is-on' : i < at ? ' is-done' : '') + '" data-step="' + s[0] + '"' + (reach(i) && i !== at ? '' : ' disabled') + '>'
            + '<span>' + (i < at ? '<i class="bx bx-check"></i>' : i + 1) + '</span>' + esc(s[1]) + '</button>').join('<i class="bx bx-chevron-right mk-step-sep"></i>')
            + '<button type="button" class="btn btn-sm btn-light ms-auto" id="mkReset"><i class="bx bx-reset me-1"></i>Start over</button>';
    }

    function render() {
        renderSteps();
        if (st.step !== 'design') closeFrame(true);
        if (st.saved) return renderSaved();
        if (st.step === 'pick' && st.ideas.length) return renderPick();
        if (st.step === 'design' && st.edit) return renderDesign();
        if (st.step === 'edit' && st.edit) return renderEdit();
        if (st.step === 'save' && st.edit) return renderSave();
        st.step = 'brief';
        renderBrief();
    }

    function drawStep() {
        if (st.step === 'pick') drawDesigns();
        if (st.step === 'edit') drawEdit();
        if (st.step === 'save') drawFormats();
    }

    // ---------------- 1. Brief ----------------

    function renderBrief() {
        const cos = C.companies || [];
        $id('mkBody').innerHTML = '<div class="row g-3"><div class="col-lg-7"><div class="card"><div class="card-body">'
            + '<h4 class="card-title mb-3">What is the post about?</h4>'
            + (C.aiReady ? '' : '<div class="alert alert-warning text-dark"><i class="bx bx-error me-1"></i>No AI key yet. Add one (Claude, OpenAI or Gemini) in <a href="' + esc(R.settings) + '">Studio &gt; Settings</a> first.</div>')
            + '<div class="mb-3"><label class="form-label" for="mkBrand">Company <small class="text-body-secondary">(its colours, fonts and logo make the design)</small></label>'
            + '<select class="form-select" id="mkBrand">' + cos.map((c) => '<option value="' + c.id + '"' + (Number(c.id) === Number(st.brandId) ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('') + '</select>'
            + '<small class="text-body-secondary d-block mt-1" id="mkBrandNote"></small></div>'
            + '<div class="mb-3"><div class="d-flex"><label class="form-label me-auto" for="mkBrief">Your prompt</label><span class="pi-count" id="mkBriefN"></span></div>'
            + '<textarea class="form-control" id="mkBrief" rows="6" maxlength="2000" placeholder="e.g. Tell farmers why soil testing before planting saves money. Or: Our webinar on Dec 20, 7 PM, free, link in the comments.">' + esc(st.brief) + '</textarea>'
            + '<small class="text-body-secondary">Say what it is about, who it is for, and anything it must say (a date, a price, where to sign up). The AI only uses what you give it and what the photo shows.</small></div>'
            + '<div class="mb-3"><label class="form-label d-block">Language</label><div class="btn-group" role="group" aria-label="Language">'
            + '<input type="radio" class="btn-check" name="mkLang" id="mkLangT" value="taglish"' + (st.language !== 'english' ? ' checked' : '') + '><label class="btn btn-outline-primary btn-sm" for="mkLangT">Easy Taglish</label>'
            + '<input type="radio" class="btn-check" name="mkLang" id="mkLangE" value="english"' + (st.language === 'english' ? ' checked' : '') + '><label class="btn btn-outline-primary btn-sm" for="mkLangE">English</label></div></div>'
            // 2026-12-18 (the user: "a post that is text only as well as a post with emojis"): how many emojis the captions get
            + '<div class="mb-4"><label class="form-label d-block">Emojis in the captions</label><div class="btn-group" role="group" aria-label="Emojis in the captions">'
            + [['some', 'A few'], ['many', 'Lots'], ['none', 'None (text only)']].map(([v, l]) => '<input type="radio" class="btn-check" name="mkEmo" id="mkEmo_' + v + '" value="' + v + '"' + ((st.emoji || 'some') === v ? ' checked' : '') + '><label class="btn btn-outline-primary btn-sm" for="mkEmo_' + v + '">' + l + '</label>').join('')
            + '</div></div>'
            + '<button type="button" class="btn btn-primary btn-lg" id="mkGo"' + (C.aiReady ? '' : ' disabled') + '><i class="bx bxs-magic-wand me-1"></i>Design my post</button>'
            + '<div id="mkGoNote" class="mt-3"></div>'
            + '</div></div></div>'
            + '<div class="col-lg-5"><div class="card"><div class="card-body"><h4 class="card-title">Photo <small class="text-body-secondary fw-normal">(optional)</small></h4>'
            + '<p class="pi-hint">The AI looks at it and writes for it. Without one, the designs use the company\'s own look.</p><div id="mkPhoto"></div></div></div></div></div>';
        renderPhotoBox();
        brandNote();
        briefCount();
    }

    function brandNote() {
        const c = company();
        const el = $id('mkBrandNote');
        if (!el || !c) return;
        const names = capPlatforms().map((k) => plat(k).label);
        const reels = (c.reels || []).map((k) => REEL_LABELS[k] || plat(k).label);
        el.innerHTML = (c.personal ? 'Your own profile: the captions speak as you ("I"). ' : '')
            + (names.length ? 'Files for ' + esc(names.join(', ')) + '.' : 'No platform that takes photos is ticked for it yet (Studio &gt; Settings).')
            + (reels.length ? ' A reel can go to ' + esc(reels.join(', ')) + '.' : '');
    }

    function briefCount() {
        const ta = $id('mkBrief');
        if (ta) $id('mkBriefN').textContent = ta.value.length + ' / 2000';
    }

    function renderPhotoBox() {
        const box = $id('mkPhoto');
        if (!box) return;
        if (st.photo) {
            box.innerHTML = '<div class="mk-photo"><img src="' + esc(st.photo.thumb || st.photo.url) + '" alt="' + esc(st.alt || 'The post\'s photo') + '">'
                + '<div class="d-flex flex-wrap gap-2 mt-2"><button type="button" class="btn btn-sm btn-outline-primary" data-photo="pick"><i class="bx bx-image me-1"></i>Choose another</button>'
                + '<label class="btn btn-sm btn-light mb-0"><i class="bx bx-upload me-1"></i>Upload<input type="file" accept="image/jpeg,image/png,image/webp" hidden data-photo="file"></label>'
                + '<button type="button" class="btn btn-sm btn-light text-danger" data-photo="none"><i class="bx bx-x me-1"></i>No photo</button></div></div>';
        } else {
            box.innerHTML = '<label class="mk-drop" id="mkDrop"><i class="bx bx-image-add"></i><span class="text-dark">Drop a photo here, or click to upload</span><small class="text-secondary">JPG, PNG or WebP</small>'
                + '<input type="file" accept="image/jpeg,image/png,image/webp" hidden data-photo="file"></label>'
                + '<button type="button" class="btn btn-sm btn-outline-primary mt-2" data-photo="pick"><i class="bx bx-images me-1"></i>Choose from your library</button>';
        }
    }

    async function uploadPhoto(file) {
        if (!file || !/^image\//.test(file.type)) {
            Studio.toast('warning', 'Pick a photo (JPG, PNG or WebP).');
            return;
        }
        const box = $id('mkPhoto');
        box.innerHTML = '<div class="text-dark"><i class="bx bx-loader-alt bx-spin text-primary me-1"></i>Uploading… <span>0%</span></div>';
        try {
            const m = await Studio.upload(file, { kind: 'image', name: file.name, source: 'upload' }, (f) => {
                const s = box.querySelector('span');
                if (s) s.textContent = Math.round(f * 100) + '%';
            });
            setPhoto(m);
        } catch (e) {
            Studio.toast('error', e.message);
            renderPhotoBox();
        }
    }

    function setPhoto(m) {
        const was = photoId();
        st.photo = m ? photoOf(m) : null;
        if (m) D.addPhoto(st.photo);
        if (st.edit && !was && m && st.step === 'design') {
            // a design made without a photo has no box for it
            Studio.toast('info', 'Your design has no photo box yet: pick a layout with a photo under Templates, or click the photo in Photos to add it.');
        }
        if (st.edit && st.edit.doc && was) {
            // the edited design swaps the photo where it showed the old one (none: its photo boxes are hidden)
            const doc = st.edit.doc;
            // a new photo starts whole, in the middle (the crop was for the old one)
            const uncrop = (t) => ['zoom', 'panX', 'panY'].forEach((k) => delete t[k]);
            if (doc.bg && Number(doc.bg.mediaId) === was) {
                doc.bg.mediaId = m ? st.photo.id : null;
                uncrop(doc.bg);
            }
            doc.layers.forEach((L) => {
                if (L.type !== 'image' || Number(L.mediaId) !== was) return;
                if (m) L.mediaId = st.photo.id;
                else L.hidden = true;
                uncrop(L);
            });
        } else if (st.edit && !st.photo) {
            // a photo taken away changes which layouts fit
            const fit = fitOf(st.edit.template);
            if (fit && fit.photo) st.edit.template = candidates(currentIdea())[0];
        }
        persist();
        if (st.step === 'brief') renderPhotoBox();
        else if (st.step === 'design') reloadFrame();
        else if (st.step === 'edit') renderEdit();
    }

    async function makeIdeas(more) {
        const c = company();
        const brief = ($id('mkBrief') ? $id('mkBrief').value : st.brief).trim();
        if (!c) return Studio.toast('warning', 'Pick the company.');
        if (brief.length < 3) return Studio.toast('warning', 'Say what the post is about.');
        st.brief = brief;
        persist();
        const btn = more ? $id('mkMore') : $id('mkGo');
        if (btn) {
            btn.disabled = true;
            btn.dataset.html = btn.innerHTML;
            btn.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i>' + (more ? 'Thinking…' : 'Designing…');
        }
        if (!more && $id('mkGoNote')) $id('mkGoNote').innerHTML = '<div class="text-dark small"><i class="bx bx-bulb text-warning me-1"></i>The AI is ' + (st.photo ? 'looking at your photo and ' : '') + 'writing three ideas. This takes about half a minute.</div>';
        try {
            const res = await Studio.api('POST', R.makeIdeas, {
                brandId: c.id, brief, mediaId: photoId(), language: st.language,
                more: more ? st.ideas.map((i) => String(i.words.headline || i.words.quote || '').replace(/\*/g, '')) : [],
            });
            const data = res.data;
            if (!more) {
                st.ideas = [];
                st.designs = [];
                st.caps = {};
                st.chosen = 0;
                st.edit = null;
                st.reel = null;
                st.reelCaps = {};
                st.reelHow = {};
                st.reelResult = {};
                st.title = data.title || brief.slice(0, 80);
                st.alt = data.alt || '';
            }
            const first = st.designs.length;
            data.ideas.forEach((idea) => {
                const i = st.ideas.push(idea) - 1;
                candidates(idea).slice(0, 2).forEach((tpl) => st.designs.push({ idea: i, tpl }));
            });
            if (more) {
                persist();
                renderDesigns();
                const el = document.querySelector('.mk-design[data-d="' + first + '"]');
                if (el) el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } else {
                go('pick');
                writeCaptions(currentIdeaIndex());
            }
        } catch (e) {
            Studio.toast('error', e.message);
            if ($id('mkGoNote')) $id('mkGoNote').innerHTML = '';
        } finally {
            if (btn && btn.isConnected) {
                btn.disabled = false;
                btn.innerHTML = btn.dataset.html;
            }
        }
    }

    // ---------------- 2. Pick ----------------

    const currentIdeaIndex = () => ((st.designs[st.chosen] || st.designs[0] || {}).idea || 0);
    const currentIdea = () => st.ideas[currentIdeaIndex()] || st.ideas[0];

    function renderPick() {
        $id('mkBody').innerHTML = '<div class="card"><div class="card-body">'
            + '<div class="d-flex flex-wrap align-items-center gap-2 mb-1"><h4 class="card-title mb-0 me-auto">1. Pick a design</h4>'
            + '<button type="button" class="btn btn-sm btn-light" id="mkMore"><i class="bx bx-bulb me-1"></i>More ideas</button></div>'
            + '<p class="pi-hint mb-3">Each idea in two layouts, in ' + esc((company() || {}).name || 'the company') + '\'s look. <i class="bx bx-shuffle"></i> swaps a layout. You can change the words next.</p>'
            + '<div class="mk-designs" id="mkDesigns"></div></div></div>'
            + '<div class="card"><div class="card-body"><h4 class="card-title mb-1">2. Pick the words for each platform</h4>'
            + '<p class="pi-hint mb-3">Written for the design you picked, in each platform\'s own way. Pick one, or tell the AI how to rewrite it.</p>'
            + '<div id="mkCaps"></div></div></div>'
            + '<div class="mk-nav"><button type="button" class="btn btn-light" data-go="brief"><i class="bx bx-arrow-back me-1"></i>Back</button>'
            + '<button type="button" class="btn btn-primary" id="mkToEdit">Next: design it<i class="bx bx-arrow-forward ms-1"></i></button></div>';
        renderDesigns();
        renderCaps();
    }

    function renderDesigns() {
        const box = $id('mkDesigns');
        if (!box) return;
        box.innerHTML = st.designs.map((d, i) => {
            const idea = st.ideas[d.idea] || {};
            const tpl = D.TEMPLATES[d.tpl] || {};
            return '<div class="mk-design' + (i === st.chosen ? ' is-on' : '') + '" data-d="' + i + '">'
                + '<button type="button" class="mk-design-pick" data-pick="' + i + '" aria-label="Pick this design" aria-pressed="' + (i === st.chosen) + '"><canvas></canvas>'
                + (i === st.chosen ? '<span class="mk-tick"><i class="bx bx-check"></i></span>' : '') + '</button>'
                + '<div class="mk-design-meta"><span class="badge bg-light text-dark">' + esc(TYPE_LABELS[idea.type] || 'Idea') + '</span>'
                + '<small class="text-secondary text-truncate">' + esc(tpl.label || d.tpl) + '</small>'
                + '<button type="button" class="btn btn-sm btn-link p-0 ms-auto" data-relayout="' + i + '" title="Another layout" aria-label="Another layout"><i class="bx bx-shuffle"></i></button></div>'
                + (idea.angle && i % 2 === 0 ? '<small class="mk-angle text-secondary">' + esc(idea.angle) + '</small>' : '')
                + '</div>';
        }).join('');
        drawDesigns();
    }

    function drawDesigns() {
        st.designs.forEach((d, i) => {
            const el = document.querySelector('.mk-design[data-d="' + i + '"] canvas');
            const idea = st.ideas[d.idea];
            if (el && idea) paint(el, docOf(d.tpl, 'ig_portrait', idea.words), 520);
        });
    }

    function relayout(i) {
        const d = st.designs[i];
        const list = candidates(st.ideas[d.idea]);
        const shown = st.designs.filter((x) => x.idea === d.idea).map((x) => x.tpl);
        const at = list.indexOf(d.tpl);
        for (let k = 1; k <= list.length; k++) {
            const next = list[(at + k) % list.length];
            if (shown.indexOf(next) === -1 || list.length <= shown.length) {
                d.tpl = next;
                break;
            }
        }
        persist();
        renderDesigns();
    }

    function pickDesign(i) {
        const before = currentIdeaIndex();
        st.chosen = i;
        persist();
        renderDesigns();
        if (currentIdeaIndex() !== before) {
            renderCaps();
            writeCaptions(currentIdeaIndex());
        }
    }

    // captions: st.caps[ideaIndex][platform] = { options: [], pick, busy?, error? }
    function capsOf(ideaIdx) {
        if (!st.caps[ideaIdx]) st.caps[ideaIdx] = {};
        return st.caps[ideaIdx];
    }

    let inFlight = 0;
    const queue = [];
    function pump() {
        while (inFlight < 3 && queue.length) {
            const job = queue.shift();
            inFlight++;
            job().finally(() => {
                inFlight--;
                pump();
            });
        }
    }

    /** Captions for every platform still without them, for an idea (three at a time). */
    function writeCaptions(ideaIdx, platforms) {
        const caps = capsOf(ideaIdx);
        (platforms || capPlatforms()).forEach((p) => {
            const c = caps[p] || (caps[p] = { options: [], pick: 0 });
            if (c.options.length || c.busy) return;
            c.busy = true;
            c.error = null;
            queue.push(() => askCaptions(ideaIdx, p, null).then((list) => {
                c.options = list;
                c.pick = 0;
            }, (e) => {
                c.error = e.message;
            }).finally(() => {
                c.busy = false;
                persist();
                renderCap(ideaIdx, p);
            }));
        });
        renderCaps();
        pump();
    }

    function askCaptions(ideaIdx, platform, rewrite, words) {
        const idea = st.ideas[ideaIdx] || {};
        return Studio.api('POST', R.makeCaptions, {
            brandId: st.brandId, platform, brief: st.brief, mediaId: photoId(), language: st.language, emoji: st.emoji || 'some',
            words: words || idea.words || {}, rewrite: rewrite || null,
        }).then((res) => res.data.options || []);
    }

    function renderCaps() {
        const box = $id('mkCaps');
        if (!box) return;
        const list = capPlatforms();
        box.innerHTML = list.length ? list.map((p) => '<div class="mk-cap" data-p="' + p + '"></div>').join('')
            : '<p class="text-dark mb-0">' + esc((company() || {}).name || 'This company') + ' has no platform that takes photos ticked yet. Tick them under the company in <a href="' + esc(R.settings) + '">Studio &gt; Settings</a>.</p>';
        list.forEach((p) => renderCap(currentIdeaIndex(), p));
    }

    function renderCap(ideaIdx, p) {
        if (ideaIdx !== currentIdeaIndex() || st.step !== 'pick') return;
        const box = document.querySelector('.mk-cap[data-p="' + p + '"]');
        if (!box) return;
        const c = capsOf(ideaIdx)[p] || { options: [], pick: 0 };
        const P = plat(p);
        let body;
        if (c.busy && !c.options.length) body = '<div class="text-dark small py-2"><i class="bx bx-loader-alt bx-spin text-primary me-1"></i>Writing two captions…</div>';
        else if (c.error && !c.options.length) body = '<div class="small py-2"><span class="text-danger">' + esc(c.error) + '</span> <button type="button" class="btn btn-sm btn-light ms-1" data-again="' + p + '"><i class="bx bx-refresh me-1"></i>Try again</button></div>';
        else {
            body = '<div class="mk-opts">' + c.options.map((t, i) => '<label class="mk-opt' + (i === c.pick ? ' is-on' : '') + '"><input type="radio" class="form-check-input" name="mkOpt_' + p + '" value="' + i + '" data-opt="' + p + '"' + (i === c.pick ? ' checked' : '') + '>'
                + '<div class="mk-opt-text text-dark">' + esc(t) + '</div><small class="text-secondary">' + t.length + ' / ' + (P.captionMax || 2200) + '</small></label>').join('') + '</div>'
                + aiBox({
                    id: 'mkHow_' + p, how: c.how, result: c.result, busy: c.busy, max: P.captionMax || 2200,
                    label: 'Rewrite the picked one with AI', place: 'How? e.g. shorter, more Tagalog, start with a question',
                    attrs: { how: 'data-how="' + p + '"', write: 'data-rewrite="' + p + '"', res: 'data-cres="' + p + '"', use: 'data-cuse="' + p + '"', drop: 'data-cdrop="' + p + '"' },
                    extra: '<button type="button" class="btn btn-outline-secondary" data-again="' + p + '" title="Two new ones" aria-label="Two new ' + esc(P.label) + ' captions"' + (c.busy ? ' disabled' : '') + '><i class="bx bx-refresh"></i></button>',
                    useNote: 'It is added as another choice.',
                })
                + (c.error ? '<small class="text-danger d-block mt-1">' + esc(c.error) + '</small>' : '');
        }
        box.innerHTML = '<div class="mk-cap-head"><i class="bx ' + esc(P.icon) + '" style="color:' + esc(P.color) + '"></i><b class="text-dark">' + esc(P.label) + '</b></div>' + body;
    }

    /**
     * Write with AI (2026-12-14): the prompt and what the AI wrote are two
     * boxes. The prompt stays after writing (change it and write again); the
     * result can be edited, and only "Use this" puts it in.
     */
    function aiBox(o) {
        const a = o.attrs;
        const has = typeof o.result === 'string';
        let html = '<div class="mk-ai">'
            + '<label class="form-label small text-dark mb-1" for="' + o.id + '"><i class="bx bx-bot text-primary me-1"></i>' + esc(o.label) + '</label>'
            + '<div class="input-group input-group-sm"><input type="text" class="form-control" id="' + o.id + '" maxlength="600" ' + a.how + ' value="' + esc(o.how || '') + '" placeholder="' + esc(o.place) + '">'
            + '<button type="button" class="btn btn-outline-primary" ' + a.write + (o.busy ? ' disabled' : '') + '>' + (o.busy ? '<i class="bx bx-loader-alt bx-spin me-1"></i>Writing…' : '<i class="bx bx-revision me-1"></i>' + (has ? 'Write again' : 'Write it')) + '</button>'
            + (o.extra || '') + '</div>';
        if (has) {
            const n = o.result.trim().length;
            html += '<div class="mk-ai-result"><div class="d-flex align-items-center gap-2 mb-1"><b class="small text-dark">What the AI wrote</b><span class="pi-count ms-auto' + (n > o.max ? ' is-over' : '') + '">' + n + ' / ' + o.max + '</span></div>'
                + '<label class="visually-hidden" for="' + o.id + '_r">What the AI wrote (you can change it)</label>'
                + '<textarea class="form-control form-control-sm" rows="6" id="' + o.id + '_r" ' + a.res + '>' + esc(o.result) + '</textarea>'
                + '<div class="d-flex flex-wrap align-items-center gap-2 mt-2"><button type="button" class="btn btn-sm btn-primary" ' + a.use + '><i class="bx bx-check me-1"></i>Use this</button>'
                + '<button type="button" class="btn btn-sm btn-light" ' + a.write + (o.busy ? ' disabled' : '') + '><i class="bx bx-revision me-1"></i>Write again</button>'
                + '<button type="button" class="btn btn-sm btn-link text-secondary" ' + a.drop + '>Drop it</button>'
                + '<small class="text-body-secondary ms-auto">' + esc(o.useNote || '') + '</small></div></div>';
        }
        return html + '</div>';
    }

    async function rewritePick(p, fresh2) {
        const i = currentIdeaIndex();
        const c = capsOf(i)[p];
        if (!c || c.busy) return;
        const el = document.querySelector('[data-how="' + p + '"]');
        if (el) c.how = el.value;
        c.busy = true;
        c.error = null;
        renderCap(i, p);
        try {
            if (fresh2) {
                c.options = await askCaptions(i, p, null);
                c.pick = 0;
            } else {
                const out = await askCaptions(i, p, { text: c.options[c.pick] || '', how: String(c.how || '').trim() });
                if (out[0]) c.result = out[0];
            }
        } catch (e) {
            c.error = e.message;
        } finally {
            c.busy = false;
            persist();
            renderCap(i, p);
        }
    }

    // ---------------- 3. Design: the Post designer, full screen ----------------

    /*
     * 2026-12-14: the same Post designer as Studio > Create & edit, over the
     * whole page (an iframe of /studio-design?embed=1 in .mk-full), with its
     * own top bar: "Back to Pick" and "Next: Words & captions". It talks to the
     * maker through window.StudioDesignBridge:
     *   doc()            the design to open (untouched: true = the layout as drawn from the words)
     *   photos(), name   the post's photo, its title
     *   change(doc)      every change (untouched: true = a layout picked again, nothing edited)
     *   rename(t)        the title typed in the designer's top bar
     *   layouts(), layoutDoc(key), template()   this post's layouts, each drawn with its words
     *   postPhoto(), setPhoto(m|null)           the post's own photo (the AI read it for the captions)
     *   back(), next(), ready()
     * and the designer adds flush() (its last change, now) and reload(doc).
     */
    let bridge = null;
    let waitT = null;
    /** The designer goes: with `flush`, its last change comes back first. */
    function closeFrame(flush) {
        clearTimeout(waitT);
        const ov = $id('mkFull');
        if (ov) ov.remove();
        document.body.classList.remove('mk-designing');
        if (!bridge) return;
        if (flush && bridge.flush) {
            try {
                bridge.flush();
            } catch (e) { /* the frame is already gone */ }
        }
        bridge.dead = true;
        bridge = null;
    }

    function renderDesign() {
        // what shows under the designer (and if it cannot open)
        $id('mkBody').innerHTML = '<div class="card"><div class="card-body text-center py-5">'
            + '<i class="bx bx-palette text-primary" style="font-size:2.6rem"></i>'
            + '<h4 class="text-dark mt-2">Design it in the Post designer</h4>'
            + '<p class="text-dark mb-4">The designer opens over this page, with your post in it.</p>'
            + '<div class="d-flex flex-wrap justify-content-center gap-2"><button type="button" class="btn btn-light" data-go="pick"><i class="bx bx-arrow-back me-1"></i>Back to Pick</button>'
            + '<button type="button" class="btn btn-outline-primary" id="mkReopen"><i class="bx bx-palette me-1"></i>Open the designer</button>'
            + '<button type="button" class="btn btn-primary" id="mkToWords">Next: words &amp; captions<i class="bx bx-arrow-forward ms-1"></i></button></div></div></div>';
        openFrame();
    }

    /** The design as the designer opens it: the edited one, else the layout drawn from the words (marked untouched). */
    function frameDoc() {
        const doc = docAt(MAIN);
        if (!st.edit.doc) doc.untouched = true;
        return doc;
    }

    function openFrame() {
        closeFrame(false);
        const ov = document.createElement('div');
        ov.id = 'mkFull';
        ov.className = 'mk-full';
        ov.setAttribute('role', 'dialog');
        ov.setAttribute('aria-modal', 'true');
        ov.setAttribute('aria-label', 'The Post designer');
        ov.innerHTML = '<iframe id="mkFrame" title="The Post designer"></iframe>'
            + '<div class="mk-full-wait" id="mkFullWait"><div><i class="bx bx-loader-alt bx-spin"></i><p class="mb-0">Opening the Post designer…</p></div></div>';
        document.body.appendChild(ov);
        document.body.classList.add('mk-designing');
        const me = {
            dead: false,
            name: st.title || 'Post',
            doc: frameDoc,
            photos: () => (st.photo ? [st.photo] : []),
            change: (doc) => {
                if (me.dead || !st.edit) return;
                doc.brandId = st.brandId; // the company picked in step 1
                if (doc.template && D.TEMPLATES[doc.template]) st.edit.template = doc.template;
                if (doc.untouched) {
                    // a layout of this post, as drawn from the words: nothing of it edited
                    st.edit.doc = null;
                } else {
                    delete doc.untouched;
                    st.edit.doc = doc;
                    st.edit.words = wordsOf(doc, st.edit.words);
                }
                persist();
            },
            rename: (t) => {
                if (me.dead) return;
                st.title = String(t || '').slice(0, 150);
                persist();
            },
            layouts: () => (st.edit ? layoutOptions().map((k) => ({ key: k, label: (D.TEMPLATES[k] || {}).label || k })) : []),
            layoutDoc: (key) => {
                const doc = docOf(key, MAIN, st.edit.words);
                doc.untouched = true;
                return doc;
            },
            template: () => (st.edit ? st.edit.template : null),
            postPhoto: () => st.photo,
            setPhoto: (m) => {
                if (!me.dead) setPhoto(m);
            },
            back: () => {
                if (!me.dead) go('pick');
            },
            next: () => {
                if (!me.dead) go('edit');
            },
            ready: () => {
                if (me.dead) return;
                me.isReady = true;
                clearTimeout(waitT);
                const w = $id('mkFullWait');
                if (w) w.remove();
            },
        };
        bridge = me;
        window.StudioDesignBridge = me;
        // it did not open (a slow line, an error): a way out
        const stuck = (text) => {
            const w = $id('mkFullWait');
            if (me.dead || me.isReady || !w) return;
            w.innerHTML = '<div><i class="bx bx-error-circle text-warning"></i><p class="mb-3">' + esc(text) + '</p>'
                + '<div class="d-flex flex-wrap justify-content-center gap-2"><button type="button" class="btn btn-light" data-full="pick"><i class="bx bx-arrow-back me-1"></i>Back to Pick</button>'
                + '<button type="button" class="btn btn-primary" data-full="again"><i class="bx bx-refresh me-1"></i>Try again</button>'
                + '<button type="button" class="btn btn-outline-light" data-full="edit">Skip to words &amp; captions</button></div></div>';
        };
        const frameEl = $id('mkFrame');
        // the page came but the designer did not start in it (an error page)
        frameEl.addEventListener('load', () => {
            try {
                if (frameEl.contentWindow.location.href === 'about:blank') return;
            } catch (e) { /* not ours: it did not open */ }
            setTimeout(() => stuck('The designer did not open.'), 4000);
        });
        frameEl.src = R.designEmbed + (R.designEmbed.indexOf('?') === -1 ? '?' : '&') + 'brand=' + encodeURIComponent(st.brandId);
        waitT = setTimeout(() => stuck('The designer is taking long to open.'), 20000);
        ov.addEventListener('click', (e) => {
            const b = e.target.closest('[data-full]');
            if (!b) return;
            if (b.dataset.full === 'again') return openFrame();
            go(b.dataset.full);
        });
    }

    /** The maker changed the design itself (the post's photo): the open designer starts again from it. */
    function reloadFrame() {
        if (bridge && bridge.reload) {
            try {
                bridge.name = st.title || 'Post';
                bridge.reload(frameDoc());
                return;
            } catch (e) { /* opened again below */ }
        }
        renderDesign();
    }

    // ---------------- 4. Words & captions ----------------

    const FIELD = {
        label: ['Label', 24], headline: ['Headline', 80], sub: ['Line under it', 120], body: ['Body text', 180, 'area'], cta: ['Button', 26],
        quote: ['Quote', 160, 'area'], name: ['Who said it', 50], role: ['Their role', 50], number: ['Number', 12], details: ['Details', 80],
    };

    function pickedText(p) {
        const c = capsOf(currentIdeaIndex())[p];
        return c && c.options.length ? c.options[c.pick] || c.options[0] : '';
    }

    async function toEdit(step) {
        const d = st.designs[st.chosen];
        if (!d) return;
        const idea = currentIdea();
        const fresh2 = !st.edit || st.edit.design !== st.chosen || st.edit.tplFrom !== d.tpl;
        if (fresh2 && st.edit && st.edit.doc && !(await Studio.confirm('Your changes in the designer were for the other one.', { title: 'You picked another design. Start it fresh?', ok: 'Start it fresh' }))) return;
        if (fresh2) {
            const pillar = pillarByKey(idea.pillar) || (C.pillars || [])[0] || {};
            st.edit = {
                design: st.chosen, tplFrom: d.tpl, template: d.tpl, words: JSON.parse(JSON.stringify(idea.words || {})), pillarId: pillar.id || null,
                angle: idea.angle || '', captions: {}, captionSrc: {},
            };
        }
        capPlatforms().forEach((p) => {
            const t = pickedText(p);
            if (st.edit.captionSrc[p] !== t) {
                st.edit.captions[p] = t;
                st.edit.captionSrc[p] = t;
            }
        });
        go(step || 'design');
    }

    /** The word boxes the design has: the edited design's own text, else the layout's. */
    function rolesOf(edit) {
        if (!edit.doc) {
            const fit = fitOf(edit.template);
            return new Set(fit ? fit.roles : []);
        }
        const roles = new Set();
        edit.doc.layers.forEach((L) => {
            if (!L.role || L.hidden) return;
            if (L.type === 'list' && L.role === 'points') roles.add('points');
            else if (L.type === 'text') roles.add(POINT.test(L.role) ? 'point1' : L.role);
        });
        return roles;
    }

    function fieldsFor(edit) {
        const roles = rolesOf(edit);
        const w = edit.words || {};
        // an edited design: only the words it shows (a box deleted in the designer is gone)
        const keys = Object.keys(FIELD).filter((k) => roles.has(k) || (!edit.doc && String(w[k] || '').trim()));
        const out = keys.map((k) => [k].concat(FIELD[k]));
        if (roles.has('points') || roles.has('point1') || (!edit.doc && (w.points || []).length)) {
            const label = currentIdea().type === 'myth' ? ['The myth', 'The fact', 'Point 3'] : currentIdea().type === 'question' ? ['Answer A', 'Answer B', 'Answer C'] : ['Point 1', 'Point 2', 'Point 3'];
            const n = Math.max(currentIdea().type === 'tips' ? 3 : 2, (w.points || []).length);
            for (let i = 0; i < Math.min(3, n); i++) out.push(['p' + i, label[i], 80]);
        }
        return out;
    }

    function layoutOptions() {
        const idea = currentIdea();
        const list = candidates(Object.assign({}, idea, { words: st.edit.words }));
        if (list.indexOf(st.edit.template) === -1) list.unshift(st.edit.template);
        return list.slice(0, 24);
    }

    function renderEdit() {
        const e = st.edit;
        const w = e.words || {};
        const fields = fieldsFor(e).map(([k, label, limit, kind]) => {
            const id = 'mkW_' + k;
            const v = /^p\d$/.test(k) ? ((w.points || [])[Number(k[1])] || '') : (w[k] || '');
            const input = kind === 'area' ? '<textarea class="form-control" rows="3" id="' + id + '" data-w="' + k + '">' + esc(v) + '</textarea>'
                : '<input type="text" class="form-control" id="' + id + '" data-w="' + k + '" value="' + esc(v) + '">';
            return '<div class="mb-3"><div class="d-flex"><label class="form-label me-auto" for="' + id + '">' + esc(label) + '</label><span class="pi-count" data-for="' + id + '" data-limit="' + limit + '"></span></div>' + input + '</div>';
        }).join('');
        const caps = capPlatforms().map((p) => {
            const P = plat(p);
            return '<div class="mk-ecap" data-ecap="' + p + '"><div class="mk-cap-head"><i class="bx ' + esc(P.icon) + '" style="color:' + esc(P.color) + '"></i><b class="text-dark">' + esc(P.label) + '</b><span class="pi-count ms-auto" id="mkCN_' + p + '"></span></div>'
                + '<label class="visually-hidden" for="mkC_' + p + '">' + esc(P.label) + ' caption</label>'
                + '<textarea class="form-control" rows="7" id="mkC_' + p + '" data-c="' + p + '" data-textstyle>' + esc(e.captions[p] || '') + '</textarea>'
                + aiBox({
                    id: 'mkEHow_' + p, how: (e.how || {})[p], result: (e.result || {})[p], busy: ebusy.has(p), max: P.captionMax || 2200,
                    label: 'Rewrite it with AI', place: 'How? e.g. add a question at the end',
                    attrs: { how: 'data-ehow="' + p + '"', write: 'data-erewrite="' + p + '"', res: 'data-eres="' + p + '"', use: 'data-euse="' + p + '"', drop: 'data-edrop="' + p + '"' },
                    extra: e.undo && e.undo[p] !== undefined ? '<button type="button" class="btn btn-outline-secondary" data-undo="' + p + '" title="Back to the caption before you used the AI\'s" aria-label="Back to the caption before"><i class="bx bx-undo"></i></button>' : '',
                    useNote: 'It takes the caption\'s place.',
                })
                + '</div>';
        }).join('');
        $id('mkBody').innerHTML = '<div class="row g-3"><div class="col-lg-5"><div class="card mk-sticky"><div class="card-body">'
            + '<div class="mk-big"><canvas aria-label="The design"></canvas></div>'
            + '<div class="d-flex flex-wrap align-items-center gap-2 mt-3">'
            + (e.doc ? '<span class="badge bg-warning text-dark">Edited in the designer</span>' : '<span class="badge bg-light text-dark">' + esc((D.TEMPLATES[e.template] || {}).label || e.template) + '</span>')
            + '<button type="button" class="btn btn-sm btn-outline-primary ms-auto" data-go="design"><i class="bx bx-palette me-1"></i>Change the design</button></div>'
            + '</div></div></div>'
            + '<div class="col-lg-7"><div class="card"><div class="card-body"><h4 class="card-title mb-3">On the picture</h4>'
            + '<div class="row g-2 mb-3"><div class="col-md-8"><label class="form-label" for="mkTitle">Post title <small class="text-body-secondary">(only you see it)</small></label><input type="text" class="form-control" id="mkTitle" maxlength="150" value="' + esc(st.title) + '"></div>'
            + '<div class="col-md-4"><label class="form-label" for="mkPillar">Pillar</label><select class="form-select" id="mkPillar">' + (C.pillars || []).map((p) => '<option value="' + p.id + '"' + (Number(p.id) === Number(e.pillarId) ? ' selected' : '') + '>' + esc(p.name) + '</option>').join('') + '</select></div></div>'
            + '<p class="pi-hint">Short, so a stranger scrolling gets it in two seconds. Put <b>*one phrase*</b> of the headline in asterisks: it takes the company\'s highlight colour.</p>'
            + fields
            + (st.photo ? '<div class="mb-1"><label class="form-label" for="mkAlt">Photo description <small class="text-body-secondary">(for people who cannot see it)</small></label><input type="text" class="form-control" id="mkAlt" maxlength="300" value="' + esc(st.alt) + '"></div>' : '')
            + '</div></div>'
            + '<div class="card"><div class="card-body"><h4 class="card-title mb-3">Captions</h4>' + (caps || '<p class="text-dark mb-0">No platform that takes photos is ticked for this company.</p>') + '</div></div>'
            + '</div></div>'
            + '<div class="mk-nav"><button type="button" class="btn btn-light" data-go="design"><i class="bx bx-arrow-back me-1"></i>Back</button>'
            + '<button type="button" class="btn btn-primary" id="mkToSave">Next: every format<i class="bx bx-arrow-forward ms-1"></i></button></div>';
        document.querySelectorAll('#mkBody [data-w]').forEach(countWord);
        capPlatforms().forEach(countCap);
        drawEdit();
    }

    function drawEdit() {
        const el = document.querySelector('.mk-big canvas');
        if (el && st.edit) paint(el, docAt(MAIN), 900);
    }

    function countWord(el) {
        const c = document.querySelector('.pi-count[data-for="' + el.id + '"]');
        if (!c) return;
        const limit = Number(c.dataset.limit) || 0;
        const n = el.value.replace(/\*/g, '').length;
        c.textContent = limit ? n + ' / ' + limit : '';
        c.classList.toggle('is-over', !!limit && n > limit);
    }

    function countCap(p) {
        const ta = $id('mkC_' + p), el = $id('mkCN_' + p);
        if (!ta || !el) return;
        const max = plat(p).captionMax || 2200;
        el.textContent = ta.value.trim().length + ' / ' + max;
        el.classList.toggle('is-over', ta.value.trim().length > max);
    }

    function readWords() {
        const old = st.edit.words || {};
        const boxes = Array.from(document.querySelectorAll('#mkBody [data-w]'));
        const shown = new Set(boxes.map((el) => el.dataset.w));
        // words with no box here (not on this design) stay as they were
        const w = {};
        Object.keys(old).forEach((k) => { if (k !== 'points' && !shown.has(k)) w[k] = old[k]; });
        const pts = [];
        let anyPoint = false;
        boxes.forEach((el) => {
            const k = el.dataset.w, v = el.value.trim();
            if (/^p\d$/.test(k)) {
                pts[Number(k[1])] = v;
                anyPoint = true;
            } else if (v) w[k] = v;
            else delete w[k];
        });
        const points = anyPoint ? pts.filter((x) => x !== undefined && x !== '') : (old.points || []);
        if (points.length) w.points = points;
        return w;
    }

    /** The step's caption boxes again, as they are now (the prompt, the AI's version and where you were stay). */
    function refreshEditCap(p) {
        const box = document.querySelector('[data-ecap="' + p + '"]');
        if (!box || st.step !== 'edit') return;
        const P = plat(p);
        const e = st.edit;
        const ai = box.querySelector('.mk-ai');
        if (!ai) return;
        const tmp = document.createElement('div');
        tmp.innerHTML = aiBox({
            id: 'mkEHow_' + p, how: (e.how || {})[p], result: (e.result || {})[p], busy: ebusy.has(p), max: P.captionMax || 2200,
            label: 'Rewrite it with AI', place: 'How? e.g. add a question at the end',
            attrs: { how: 'data-ehow="' + p + '"', write: 'data-erewrite="' + p + '"', res: 'data-eres="' + p + '"', use: 'data-euse="' + p + '"', drop: 'data-edrop="' + p + '"' },
            extra: e.undo && e.undo[p] !== undefined ? '<button type="button" class="btn btn-outline-secondary" data-undo="' + p + '" title="Back to the caption before you used the AI\'s" aria-label="Back to the caption before"><i class="bx bx-undo"></i></button>' : '',
            useNote: 'It takes the caption\'s place.',
        });
        ai.replaceWith(tmp.firstChild);
        const ta = $id('mkC_' + p);
        if (ta && ta.value !== (e.captions[p] || '')) ta.value = e.captions[p] || '';
        countCap(p);
    }

    const ebusy = new Set();
    async function rewriteEdit(p) {
        const ta = $id('mkC_' + p);
        if (!ta || ebusy.has(p)) return;
        const el = document.querySelector('[data-ehow="' + p + '"]');
        st.edit.how = st.edit.how || {};
        if (el) st.edit.how[p] = el.value;
        ebusy.add(p);
        refreshEditCap(p);
        try {
            const out = await askCaptions(currentIdeaIndex(), p, { text: ta.value, how: String(st.edit.how[p] || '').trim() }, st.edit.words);
            if (out[0]) {
                st.edit.result = st.edit.result || {};
                st.edit.result[p] = out[0];
            }
        } catch (e) {
            Studio.toast('error', e.message);
        } finally {
            ebusy.delete(p);
            persist();
            refreshEditCap(p);
        }
    }

    // ---------------- 4. Every format + reel + save ----------------

    function reelSig() {
        return JSON.stringify([st.edit.template, st.edit.words, photoId(), st.brandId, st.edit.doc || null]);
    }

    function renderSave() {
        const c = company();
        const files = c ? c.files : [];
        const reels = c ? c.reels : [];
        $id('mkBody').innerHTML = '<div class="card"><div class="card-body"><h4 class="card-title mb-1">Every format</h4>'
            + '<p class="pi-hint mb-3">The same post, drawn in each platform\'s size, with its caption. ' + (st.edit.doc ? 'Your design is laid out again for each size: check them. After saving, any one can be fine-tuned on the post\'s page (Open design).' : 'After saving you can still change any of it on the post\'s page.') + '</p>'
            + '<div class="mk-formats">' + files.map((p) => {
                const sk = FILE_SIZES[p] || 'ig_portrait';
                const size = SIZES[sk] || { width: 1080, height: 1350 };
                const P = plat(p);
                return '<div class="mk-format" data-f="' + p + '"><div class="mk-fprev" style="aspect-ratio:' + size.width + '/' + size.height + '"><canvas></canvas></div>'
                    + '<div class="mk-cap-head mt-2"><i class="bx ' + esc(P.icon) + '" style="color:' + esc(P.color) + '"></i><b class="text-dark">' + esc(P.label) + '</b><small class="text-secondary ms-auto">' + size.width + '×' + size.height + '</small></div>'
                    + '<div class="mk-fcap text-secondary">' + esc(st.edit.captions[p] || '(a caption is written from the others when you save)') + '</div></div>';
            }).join('') + '</div></div></div>'
            + (reels.length ? '<div class="card"><div class="card-body"><div class="d-flex flex-wrap align-items-center gap-2 mb-1"><h4 class="card-title mb-0 me-auto"><i class="bx bx-movie-play text-primary me-1"></i>Reel <small class="text-body-secondary fw-normal">(optional)</small></h4>'
                + '<button type="button" class="btn btn-sm btn-primary" id="mkReel"' + (Studio.Reel ? '' : ' disabled') + '><i class="bx bx-movie-play me-1"></i>' + (st.reel ? 'Make it again' : 'Make a reel') + '</button></div>'
                + '<p class="pi-hint mb-3">This design, moving, at 9:16 for ' + esc(reels.map((k) => REEL_LABELS[k] || plat(k).label).join(', ')) + '. Made in your browser (Chrome or Edge).</p>'
                + '<div id="mkReelBox"></div></div></div>' : '')
            + '<div class="mk-nav"><button type="button" class="btn btn-light" data-go="edit"><i class="bx bx-arrow-back me-1"></i>Back</button>'
            + '<button type="button" class="btn btn-success btn-lg" id="mkSave"><i class="bx bx-save me-1"></i>Save to the Post library</button></div>';
        renderReelBox();
        drawFormats();
    }

    function drawFormats() {
        const c = company();
        (c ? c.files : []).forEach((p) => {
            const el = document.querySelector('.mk-format[data-f="' + p + '"] canvas');
            if (el) paint(el, docAt(FILE_SIZES[p] || MAIN), 560);
        });
    }

    function renderReelBox() {
        const box = $id('mkReelBox');
        if (!box) return;
        if (!st.reel) {
            box.innerHTML = '<p class="text-dark mb-0 small">No reel yet. The post is saved with its pictures; you can make the reel later on its page too.</p>';
            return;
        }
        const stale = st.reel.sig !== reelSig();
        const own = reelCapPlatforms();
        const shared = (company().reels || []).filter((k) => own.indexOf(k) === -1);
        box.innerHTML = '<div class="mk-reel"><div class="mk-reel-video"><video src="' + esc(st.reel.url) + '"' + (st.reel.thumb ? ' poster="' + esc(st.reel.thumb) + '"' : '') + ' controls playsinline muted loop aria-label="The reel"></video></div><div>'
            + (stale ? '<div class="alert alert-warning text-dark py-2 small"><i class="bx bx-error me-1"></i>You changed the design after making it. Make it again so the reel matches.</div>' : '')
            + (shared.length ? '<p class="small text-dark mb-2">' + esc(shared.map((k) => REEL_LABELS[k] || plat(k).label).join(' and ')) + ' use the ' + esc(shared.map((k) => plat(k).label).join(' and ')) + ' caption.</p>' : '')
            + own.map((p) => {
                const P = plat(p);
                const busy = rbusy.has(p);
                const has = !!String(st.reelCaps[p] || '').trim();
                return '<div class="mk-ecap"><div class="mk-cap-head"><i class="bx ' + esc(P.icon) + '" style="color:' + esc(P.color) + '"></i><b class="text-dark">' + esc(REEL_LABELS[p] || P.label) + '</b><span class="pi-count ms-auto" id="mkRN_' + p + '"></span></div>'
                    + (p === 'youtube' ? '<small class="text-secondary d-block mb-1">The first line is the Short\'s title.</small>' : '')
                    + (busy && !has ? '<div class="text-dark small py-2"><i class="bx bx-loader-alt bx-spin text-primary me-1"></i>Writing it…</div>'
                        : '<label class="visually-hidden" for="mkR_' + p + '">' + esc(P.label) + ' caption</label><textarea class="form-control" rows="5" id="mkR_' + p + '" data-rc="' + p + '" data-textstyle>' + esc(st.reelCaps[p] || '') + '</textarea>'
                        + (has ? aiBox({
                            id: 'mkRHow_' + p, how: (st.reelHow || {})[p], result: (st.reelResult || {})[p], busy, max: P.captionMax || 2200,
                            label: 'Rewrite it with AI', place: 'How? e.g. punchier',
                            attrs: { how: 'data-rhow="' + p + '"', write: 'data-rrewrite="' + p + '"', res: 'data-rres="' + p + '"', use: 'data-ruse="' + p + '"', drop: 'data-rdrop="' + p + '"' },
                            useNote: 'It takes the caption\'s place.',
                        }) : '<button type="button" class="btn btn-sm btn-outline-primary mt-2" data-rrewrite="' + p + '"><i class="bx bx-bot me-1"></i>Write it with AI</button>'))
                    + '</div>';
            }).join('')
            + '</div></div>';
        own.forEach(countReelCap);
    }

    function countReelCap(p) {
        const ta = $id('mkR_' + p), el = $id('mkRN_' + p);
        if (!ta || !el) return;
        const max = plat(p).captionMax || 2200;
        const n = ta.value.trim().length;
        let text = n + ' / ' + max;
        let over = n > max;
        if (p === 'youtube') {
            // as YouTube takes it: the first line without its hashtags (studio-post-item.js reelTitle)
            const t = (ta.value.trim().split('\n')[0] || '').replace(/#\S+/g, '').trim().length;
            text += ' · title ' + t + ' / 100';
            over = over || t > 100;
        }
        el.textContent = text;
        el.classList.toggle('is-over', over);
    }

    /** A reel caption: an empty one is written straight in; a rewrite (with its prompt) comes back as the AI's version to use or drop. */
    const rbusy = new Set();
    async function writeReelCap(p, rewrite) {
        if (rbusy.has(p)) return;
        rbusy.add(p);
        renderReelBox();
        try {
            const out = await askCaptions(currentIdeaIndex(), p, rewrite, st.edit.words);
            if (out[0] && rewrite) {
                st.reelResult = st.reelResult || {};
                st.reelResult[p] = out[0];
            } else if (out[0]) st.reelCaps[p] = out[0];
        } catch (e) {
            Studio.toast('error', e.message);
        } finally {
            rbusy.delete(p);
            persist();
            renderReelBox();
        }
    }

    function makeReel() {
        if (!Studio.canExport()) {
            Studio.toast('warning', 'Making a reel needs Google Chrome or Microsoft Edge.');
            return;
        }
        Studio.Reel.open({
            doc: st.edit.doc ? Studio.Reel.resized(Object.assign({}, st.edit.doc, { brandId: st.brandId })) : Studio.Reel.docOf(st.edit.template, st.brandId, st.edit.words, photoId()),
            name: ((company() || {}).name + '-' + st.title + '-reel').replace(/[^\w\- ]+/g, '').trim().replace(/\s+/g, '-').slice(0, 90),
            onSaved: (res) => {
                st.reel = { mediaId: res.media.id, url: res.media.url, thumb: res.media.thumb, credits: res.credits, seconds: res.seconds, sig: reelSig() };
                persist();
                const btn = $id('mkReel');
                if (btn) btn.innerHTML = '<i class="bx bx-movie-play me-1"></i>Make it again';
                renderReelBox();
                // YouTube Shorts and TikTok get their own captions
                reelCapPlatforms().forEach((p) => {
                    if (!st.reelCaps[p]) writeReelCap(p, null);
                });
            },
        });
    }

    async function save() {
        const c = company();
        if (!c || !st.edit) return;
        const captions = Object.assign({}, st.edit.captions);
        if (st.reel) reelCapPlatforms().forEach((p) => { if (st.reelCaps[p]) captions[p] = st.reelCaps[p]; });
        for (const p of Object.keys(captions)) {
            if (String(captions[p] || '').trim().length > (plat(p).captionMax || 2200)) {
                Studio.toast('warning', plat(p).label + ': the caption is too long. Make it shorter first.');
                return;
            }
        }
        const btn = $id('mkSave');
        btn.disabled = true;
        btn.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i>Saving…';
        try {
            // an edited design: each file keeps it (laid out for its size), with a small picture for the library
            let doc = null, thumbs = null;
            if (st.edit.doc) {
                doc = JSON.stringify(Object.assign({}, st.edit.doc, { brandId: c.id }));
                thumbs = {};
                for (const p of c.files) thumbs[p] = await thumbOf(docAt(FILE_SIZES[p] || MAIN));
            }
            const res = await Studio.api('POST', R.makeSave, {
                brandId: c.id, pillarId: st.edit.pillarId, title: (st.title || st.brief.slice(0, 80)).trim(), template: st.edit.template, words: st.edit.words,
                mediaId: photoId(), alt: st.photo ? st.alt : '', brief: st.brief, angle: st.edit.angle, captions, reelMediaId: st.reel ? st.reel.mediaId : null,
                doc, thumbs,
            });
            st.saved = { id: res.data.id, url: res.data.url, title: st.title, brandId: c.id };
            persist();
            render();
            Studio.toast('success', res.message);
        } catch (e) {
            Studio.toast('error', e.message);
            btn.disabled = false;
            btn.innerHTML = '<i class="bx bx-save me-1"></i>Save to the Post library';
        }
    }

    async function thumbOf(doc) {
        await Promise.all([D.fontsFor(doc), D.loadAll(doc)]);
        const scale = 480 / Math.max(doc.width, doc.height);
        const c = document.createElement('canvas');
        c.width = Math.round(doc.width * scale);
        c.height = Math.round(doc.height * scale);
        D.render(c.getContext('2d'), doc, { scale, editing: false });
        return Studio.snapshot(c, c.width, c.height, 480);
    }

    function renderSaved() {
        const s = st.saved;
        $id('mkSteps').querySelectorAll('.mk-step').forEach((b) => (b.disabled = true));
        $id('mkBody').innerHTML = '<div class="card"><div class="card-body text-center py-5">'
            + '<i class="bx bx-check-circle text-success" style="font-size:3rem"></i>'
            + '<h4 class="text-dark mt-2">Saved to the Post library</h4>'
            + '<p class="text-dark mb-4">"' + esc(s.title || 'Your post') + '" has a file for each platform' + (st.reel ? ' and its reel' : '') + '. Schedule it from its page.</p>'
            + '<div class="d-flex flex-wrap justify-content-center gap-2">'
            + '<a class="btn btn-success" href="' + esc(s.url) + '#schedule"><i class="bx bx-calendar-plus me-1"></i>Schedule it</a>'
            + '<a class="btn btn-outline-primary" href="' + esc(s.url) + '"><i class="bx bx-file me-1"></i>Open the post</a>'
            + '<button type="button" class="btn btn-light" id="mkAnother"><i class="bx bx-plus me-1"></i>Make another post</button>'
            + '<a class="btn btn-light" href="' + esc(R.posts + '?brand=' + s.brandId) + '"><i class="bx bx-library me-1"></i>The Post library</a></div></div></div>';
    }

    // ------------------------------------------------------------------
    // Photo picker (the library)
    // ------------------------------------------------------------------

    let pickSeq = 0;
    async function loadPick(q) {
        const seq = ++pickSeq;
        const grid = $id('mkPickGrid');
        grid.innerHTML = '<div class="text-dark"><i class="bx bx-loader-alt bx-spin"></i> Loading…</div>';
        try {
            const res = await Studio.get(R.library, Object.assign({ kind: 'image', per: 120 }, q ? { q } : {}));
            if (seq !== pickSeq) return;
            const list = (res.data || []).filter((m) => m.status === 'ready');
            grid._list = list;
            grid.innerHTML = list.length ? list.map((m) => '<button type="button" data-media="' + m.id + '" title="' + esc(m.name) + '"><img src="' + esc(m.thumb || m.url) + '" alt="' + esc(m.name) + '" loading="lazy"></button>').join('')
                : '<p class="text-dark mb-0">No photos found.</p>';
        } catch (e) {
            grid.innerHTML = '<p class="text-danger mb-0">' + esc(e.message) + '</p>';
        }
    }

    // ------------------------------------------------------------------
    // Wiring
    // ------------------------------------------------------------------

    const body = $id('mkBody');
    $id('mkSteps').addEventListener('click', async (e) => {
        if (e.target.closest('#mkReset')) {
            if (!(await Studio.confirm('What you have here now is cleared. Saved posts stay in the library.', { title: 'Start over?', ok: 'Start over', danger: true }))) return;
            st = fresh();
            persist();
            history.replaceState(null, '', location.pathname);
            render();
            return;
        }
        const b = e.target.closest('[data-step]');
        if (b && !b.disabled) {
            if (st.step === 'pick' && ['design', 'edit', 'save'].indexOf(b.dataset.step) !== -1) toEdit(b.dataset.step);
            else go(b.dataset.step);
        }
    });
    body.addEventListener('click', async (e) => {
        const t = e.target;
        const b = t.closest('button, [data-photo]');
        if (!b) return;
        if (b.id === 'mkGo') return makeIdeas(false);
        if (b.id === 'mkMore') return makeIdeas(true);
        if (b.id === 'mkToEdit') return toEdit('design');
        if (b.id === 'mkToWords') return go('edit');
        if (b.id === 'mkReopen') return openFrame();
        if (b.id === 'mkToSave') {
            st.title = ($id('mkTitle') || {}).value || st.title;
            return go('save');
        }
        if (b.id === 'mkSave') return save();
        if (b.id === 'mkReel') return makeReel();
        if (b.id === 'mkAnother') {
            const brandId = st.brandId;
            st = fresh();
            st.brandId = brandId;
            persist();
            history.replaceState(null, '', location.pathname);
            return render();
        }
        if (b.dataset.go) return go(b.dataset.go);
        if (b.dataset.pick !== undefined) return pickDesign(Number(b.dataset.pick));
        if (b.dataset.relayout !== undefined) return relayout(Number(b.dataset.relayout));
        if (b.dataset.rewrite) return rewritePick(b.dataset.rewrite, false);
        if (b.dataset.again) {
            const c = capsOf(currentIdeaIndex())[b.dataset.again];
            if (c && !c.options.length) {
                delete capsOf(currentIdeaIndex())[b.dataset.again];
                return writeCaptions(currentIdeaIndex(), [b.dataset.again]);
            }
            return rewritePick(b.dataset.again, true);
        }
        // Pick: the AI's rewrite becomes another choice, picked
        if (b.dataset.cuse) {
            const c = capsOf(currentIdeaIndex())[b.dataset.cuse];
            if (!c || typeof c.result !== 'string') return;
            const t = c.result.trim();
            if (t) {
                c.options.push(t);
                c.pick = c.options.length - 1;
            }
            delete c.result;
            persist();
            return renderCap(currentIdeaIndex(), b.dataset.cuse);
        }
        if (b.dataset.cdrop) {
            const c = capsOf(currentIdeaIndex())[b.dataset.cdrop];
            if (c) delete c.result;
            persist();
            return renderCap(currentIdeaIndex(), b.dataset.cdrop);
        }
        if (b.dataset.erewrite) return rewriteEdit(b.dataset.erewrite);
        // Words & captions: the AI's version takes the caption's place (the one before stays one click away)
        if (b.dataset.euse) {
            const p = b.dataset.euse;
            const t = String((st.edit.result || {})[p] || '').trim();
            if (t) {
                st.edit.undo = st.edit.undo || {};
                st.edit.undo[p] = st.edit.captions[p] || '';
                st.edit.captions[p] = t;
            }
            delete st.edit.result[p];
            persist();
            refreshEditCap(p);
            const ta = $id('mkC_' + p);
            if (ta) ta.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
        if (b.dataset.edrop) {
            if (st.edit.result) delete st.edit.result[b.dataset.edrop];
            persist();
            return refreshEditCap(b.dataset.edrop);
        }
        if (b.dataset.undo) {
            st.edit.captions[b.dataset.undo] = st.edit.undo[b.dataset.undo];
            delete st.edit.undo[b.dataset.undo];
            persist();
            return refreshEditCap(b.dataset.undo);
        }
        if (b.dataset.rrewrite) {
            const p = b.dataset.rrewrite;
            const ta = $id('mkR_' + p);
            const el = document.querySelector('[data-rhow="' + p + '"]');
            st.reelHow = st.reelHow || {};
            if (el) st.reelHow[p] = el.value;
            return writeReelCap(p, ta && ta.value.trim() ? { text: ta.value, how: String(st.reelHow[p] || '').trim() } : null);
        }
        if (b.dataset.ruse) {
            const p = b.dataset.ruse;
            const t = String((st.reelResult || {})[p] || '').trim();
            if (t) st.reelCaps[p] = t;
            delete st.reelResult[p];
            persist();
            return renderReelBox();
        }
        if (b.dataset.rdrop) {
            if (st.reelResult) delete st.reelResult[b.dataset.rdrop];
            persist();
            return renderReelBox();
        }
        if (b.dataset.photo === 'pick') {
            bootstrap.Modal.getOrCreateInstance($id('mkPickModal')).show();
            return loadPick('');
        }
        if (b.dataset.photo === 'none') return setPhoto(null);
    });
    body.addEventListener('change', async (e) => {
        const t = e.target;
        if (t.dataset.photo === 'file') return uploadPhoto(t.files[0]);
        if (t.id === 'mkBrand') {
            st.brandId = Number(t.value);
            persist();
            return brandNote();
        }
        if (t.name === 'mkLang') {
            st.language = t.value;
            return persist();
        }
        if (t.name === 'mkEmo') {
            st.emoji = t.value;
            return persist();
        }
        if (t.dataset.opt) {
            const c = capsOf(currentIdeaIndex())[t.dataset.opt];
            if (c) c.pick = Number(t.value);
            persist();
            return renderCap(currentIdeaIndex(), t.dataset.opt);
        }
        if (t.id === 'mkPillar') {
            st.edit.pillarId = Number(t.value);
            return persist();
        }
    });
    let typing = null;
    body.addEventListener('input', (e) => {
        const t = e.target;
        if (t.id === 'mkBrief') {
            st.brief = t.value;
            briefCount();
            clearTimeout(typing);
            typing = setTimeout(persist, 400);
            return;
        }
        if (t.id === 'mkTitle') st.title = t.value;
        if (t.id === 'mkAlt') st.alt = t.value;
        if (t.dataset.w) {
            countWord(t);
            st.edit.words = readWords();
            if (st.edit.doc) putWords(st.edit.doc, st.edit.words, fieldsFor(st.edit).map((f) => f[0]));
            clearTimeout(typing);
            typing = setTimeout(() => {
                drawEdit();
                persist();
            }, 250);
            return;
        }
        if (t.dataset.c) {
            st.edit.captions[t.dataset.c] = t.value;
            countCap(t.dataset.c);
        }
        if (t.dataset.rc) {
            st.reelCaps[t.dataset.rc] = t.value;
            countReelCap(t.dataset.rc);
        }
        // the prompts and the AI's versions (kept, so a new draw of the step shows them as they were)
        if (t.dataset.how) {
            const c = capsOf(currentIdeaIndex())[t.dataset.how];
            if (c) c.how = t.value;
        }
        if (t.dataset.cres) {
            const c = capsOf(currentIdeaIndex())[t.dataset.cres];
            if (c) c.result = t.value;
            aiCount(t);
        }
        if (t.dataset.ehow) (st.edit.how = st.edit.how || {})[t.dataset.ehow] = t.value;
        if (t.dataset.eres) {
            (st.edit.result = st.edit.result || {})[t.dataset.eres] = t.value;
            aiCount(t);
        }
        if (t.dataset.rhow) (st.reelHow = st.reelHow || {})[t.dataset.rhow] = t.value;
        if (t.dataset.rres) {
            (st.reelResult = st.reelResult || {})[t.dataset.rres] = t.value;
            aiCount(t);
        }
        clearTimeout(typing);
        typing = setTimeout(persist, 400);
    });
    /** The AI's version's length, as it is typed in. */
    function aiCount(ta) {
        const box = ta.closest('.mk-ai-result');
        const el = box && box.querySelector('.pi-count');
        if (!el) return;
        const max = Number((el.textContent.split('/')[1] || '').trim()) || 2200;
        const n = ta.value.trim().length;
        el.textContent = n + ' / ' + max;
        el.classList.toggle('is-over', n > max);
    }
    body.addEventListener('keydown', (e) => {
        if (e.key !== 'Enter' || e.target.tagName !== 'INPUT') return;
        const t = e.target;
        if (t.dataset.how) { e.preventDefault(); rewritePick(t.dataset.how, false); }
        if (t.dataset.ehow) { e.preventDefault(); rewriteEdit(t.dataset.ehow); }
        if (t.dataset.rhow) {
            e.preventDefault();
            const b = document.querySelector('[data-rrewrite="' + t.dataset.rhow + '"]');
            if (b && !b.disabled) b.click();
        }
    });
    // drop a photo on the box
    body.addEventListener('dragover', (e) => {
        const z = e.target.closest('#mkDrop');
        if (!z) return;
        e.preventDefault();
        z.classList.add('is-over');
    });
    body.addEventListener('dragleave', (e) => {
        const z = e.target.closest('#mkDrop');
        if (z) z.classList.remove('is-over');
    });
    body.addEventListener('drop', (e) => {
        const z = e.target.closest('#mkDrop');
        if (!z) return;
        e.preventDefault();
        z.classList.remove('is-over');
        if (e.dataTransfer.files[0]) uploadPhoto(e.dataTransfer.files[0]);
    });
    let pickTyping = null;
    $id('mkPickSearch').addEventListener('input', (e) => {
        clearTimeout(pickTyping);
        pickTyping = setTimeout(() => loadPick(e.target.value.trim()), 300);
    });
    $id('mkPickGrid').addEventListener('click', (e) => {
        const b = e.target.closest('[data-media]');
        if (!b) return;
        const m = ($id('mkPickGrid')._list || []).find((x) => String(x.id) === b.dataset.media);
        if (!m) return;
        bootstrap.Modal.getOrCreateInstance($id('mkPickModal')).hide();
        setPhoto(m);
    });
    let resizeT = null;
    window.addEventListener('resize', () => {
        clearTimeout(resizeT);
        resizeT = setTimeout(drawStep, 200);
    });

    render();
})();
