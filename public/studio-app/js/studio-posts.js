/*
 * DS AXIS Studio: the Post library (/studio-posts, 2026-12-07). Company tabs,
 * pillar chips, a grid of posts drawn the way the Post designer draws them
 * (studio-design-library.js), the ready-made posts banner, and the photo
 * copier that runs while the page is open (the server also copies a few
 * every minute). A PH celebrations post shows when its celebration next
 * falls (studio-calendar.js), and that pillar lists the next ones first.
 */
(function () {
    'use strict';

    const Studio = window.Studio;
    const D = Studio.D;
    const C = window.STUDIO_DESIGN;
    const R = C.routes;
    const esc = Studio.esc;
    const $id = (id) => document.getElementById(id);
    if (!$id('plGrid')) return;

    // [icon, label] per kind of file (2026-12-09: + Pinterest, Reddit; X is off)
    const PLATFORM = C.filePlatforms || {
        facebook: ['bxl-facebook-circle', 'Facebook'], instagram: ['bxl-instagram', 'Instagram'], linkedin: ['bxl-linkedin-square', 'LinkedIn'],
    };
    const SIZES = C.sizes || {};
    const companies = C.companies || [];
    let pillars = C.pillars || [];
    const pillarOf = (id) => pillars.find((p) => Number(p.id) === Number(id));

    const saved = (() => { try { return JSON.parse(localStorage.getItem('studioPosts') || '{}'); } catch (e) { return {}; } })();
    const firstBrand = C.preBrand || saved.brandId;
    const st = {
        brandId: companies.some((c) => c.id === firstBrand) ? firstBrand : (companies[0] || {}).id,
        pillarId: C.prePillar || null,
        filter: 'all',
        q: '',
        page: 1,
        posts: [],
        more: false,
        total: 0,
        counts: {},
        photos: { waiting: 0, failed: 0 },
        loadSeq: 0,
        pumping: false,
    };
    const company = () => companies.find((c) => c.id === st.brandId) || {};
    const remember = () => { try { localStorage.setItem('studioPosts', JSON.stringify({ brandId: st.brandId })); } catch (e) { /* private mode */ } };

    // ------------------------------------------------------------------
    // Tabs, banner, pillar chips
    // ------------------------------------------------------------------

    function renderTabs() {
        // the AI post maker starts on the company shown
        if ($id('plMakeBtn') && R.make && st.brandId) $id('plMakeBtn').href = R.make + '?brand=' + st.brandId;
        $id('plTabs').innerHTML = companies.map((c) => '<button type="button" role="tab" class="pl-tab' + (c.id === st.brandId ? ' is-on' : '') + '" aria-selected="' + (c.id === st.brandId) + '" data-brand="' + c.id + '">'
            + esc(c.name) + ' <span class="pl-tab-n">' + c.posts + '</span></button>').join('');
    }

    function renderStarter() {
        const c = company();
        const left = Math.max(0, (c.starters || 0) - (c.loaded || 0));
        $id('plStarter').innerHTML = left > 0
            ? '<div class="pl-starter"><i class="bx bx-gift"></i><div class="flex-grow-1"><b class="text-dark">' + left + ' ready-made posts are waiting for ' + esc(c.name) + '</b>'
                + '<small class="text-secondary d-block">Each has its words, the thinking behind it, a real free-licence photo where its design takes one (a personal account\'s are words only, in its own look), and a caption for Facebook, Instagram and LinkedIn in the company\'s voice. All of it stays editable.</small></div>'
                + '<button type="button" class="btn btn-success" id="plStarterGo"><i class="bx bx-download me-1"></i>Add them to the library</button></div>'
            : '';
    }

    function renderPhotos() {
        const p = st.photos;
        const box = $id('plPhotos');
        if (!p.waiting && !p.failed) {
            box.innerHTML = '';
            return;
        }
        const total = Math.max(1, st.counts.all || 0);
        const done = Math.max(0, total - p.waiting - p.failed);
        box.innerHTML = '<div class="pl-photos">'
            + (p.waiting ? '<div class="d-flex align-items-center gap-2"><i class="bx bx-loader-alt bx-spin text-primary"></i><span class="text-dark">Copying the free photos into your library: <b>' + p.waiting + '</b> to go.</span>'
                + '<small class="text-secondary">Keep this page open to go faster; the server also copies some every minute.</small></div>'
                + '<div class="progress mt-2" style="height:6px" role="progressbar" aria-label="Photos copied" aria-valuenow="' + done + '" aria-valuemin="0" aria-valuemax="' + total + '"><div class="progress-bar" style="width:' + Math.round(done / total * 100) + '%"></div></div>' : '')
            + (p.failed ? '<div class="text-dark small mt-1"><i class="bx bx-error-circle text-danger me-1"></i>' + p.failed + ' photo' + (p.failed > 1 ? 's' : '') + ' could not be copied. Open the post to try again or choose another photo.</div>' : '')
            + '</div>';
    }

    function renderPillars() {
        const all = st.counts.all || 0;
        const chip = (id, name, n, color, icon) => '<button type="button" role="tab" class="pl-pchip' + (String(st.pillarId || '') === String(id || '') ? ' is-on' : '') + '" data-pillar="' + (id || '') + '" style="--pc:' + esc(color || '#556ee6') + '">'
            + (icon ? '<i class="bx ' + esc(icon) + '"></i>' : '') + esc(name) + ' <span>' + n + '</span></button>';
        $id('plPillars').innerHTML = chip(null, 'All pillars', all, '#495057', 'bx-grid-alt')
            + pillars.map((p) => chip(p.id, p.name, st.counts[p.id] || 0, p.color, p.icon)).join('');
    }

    // ------------------------------------------------------------------
    // The grid
    // ------------------------------------------------------------------

    /** When a post's celebration next falls: { date, days, text } (Studio.Cal.whenText), or null for any day. */
    function whenOf(o) {
        if (!o || !o.when || !Studio.Cal) return null;
        const d = Studio.Cal.nextOf({ when: o.when, span: o.span || 1 });
        return d ? Studio.Cal.whenText(d, o.span || 1, o.approx) : null;
    }

    /** The celebrations pillar: the next ones first, the any-day ones last. */
    function byNext(posts) {
        const at = (p) => {
            const w = whenOf(p.occasion);
            return w ? w.date.getTime() : (p.occasion ? 8.64e15 : 8.64e15 + 1);
        };
        return posts.map((p, i) => [at(p), i, p]).sort((a, b) => a[0] - b[0] || a[1] - b[1]).map((x) => x[2]);
    }

    function cardHtml(p) {
        const pl = pillarOf(p.pillarId) || { name: 'No pillar', color: '#6c757d', icon: 'bx-purchase-tag' };
        const size = SIZES[p.sizeKey] || SIZES.ig_portrait || { width: 1080, height: 1350 };
        const status = p.photo.status;
        const flag = status === 'pending' || status === 'fetching' ? '<span class="pl-flag" title="The photo is being copied into your library"><i class="bx bx-loader-alt bx-spin"></i> Photo</span>'
            : status === 'failed' ? '<span class="pl-flag is-bad" title="' + esc(p.photo.error || 'The photo could not be copied') + '"><i class="bx bx-error-circle"></i> Photo</span>' : '';
        const sched = p.timesScheduled ? '<span class="pl-sched"><i class="bx bx-calendar-check"></i> Scheduled ' + (p.timesScheduled > 1 ? p.timesScheduled + '×' : '') + '</span>' : '';
        const w = p.occasion ? whenOf(p.occasion) : null;
        const when = p.occasion ? '<span class="pl-when' + (w && w.days >= 0 && w.days <= 14 ? ' is-soon' : '') + '" title="' + esc(p.occasion.name + (w ? ': ' + w.text : ': any day')) + '"><i class="bx bx-calendar-event"></i>' + esc(w ? w.text : 'Any day') + '</span>' : '';
        return '<a class="st-card pl-card" href="' + esc(p.url) + '" data-id="' + p.id + '">'
            + '<div class="pl-pic" style="aspect-ratio:' + size.width + '/' + size.height + '">'
            + (p.editedThumb ? '<img src="' + esc(p.editedThumb) + '" alt="" loading="lazy">' : '<canvas aria-hidden="true"></canvas>')
            + flag + (p.edited ? '<span class="pl-edited" title="A file of this post was edited in the Post designer"><i class="bx bx-palette"></i></span>' : '')
            + (p.source === 'ai' ? '<span class="pl-ai' + (p.edited ? ' is-second' : '') + '" title="Made with the AI post maker"><i class="bx bxs-magic-wand"></i></span>' : '') + '</div>'
            + '<div class="body"><span class="pl-pillar" style="--pc:' + esc(pl.color) + '"><i class="bx ' + esc(pl.icon) + '"></i>' + esc(pl.name) + '</span>'
            + '<b title="' + esc(p.title) + '">' + esc(p.title) + '</b>'
            + '<small class="pl-meta">' + p.platforms.map((k) => '<i class="bx ' + (PLATFORM[k] || ['bx-globe'])[0] + '" title="' + esc((PLATFORM[k] || [k, k])[1]) + '"></i>').join('')
            + (p.reel ? '<i class="bx bx-movie-play" title="Has a reel (Facebook / Instagram Reels, YouTube Shorts, TikTok)"></i>' : '')
            + (p.format === 'words' ? '<i class="bx bx-text" title="Words only: the captions go out with no picture"></i>' : '') + when + sched + '</small></div></a>';
    }

    // drawn when it scrolls into view, one at a time
    const queue = [];
    let drawing = false;
    const seen = new IntersectionObserver((entries) => {
        entries.forEach((e) => {
            if (!e.isIntersecting) return;
            seen.unobserve(e.target);
            queue.push(e.target);
        });
        drain();
    }, { rootMargin: '300px' });

    async function drain() {
        if (drawing) return;
        drawing = true;
        while (queue.length) {
            const el = queue.shift();
            const p = st.posts.find((x) => String(x.id) === el.dataset.id);
            const canvas = el.querySelector('canvas');
            if (p && canvas && el.isConnected) {
                try {
                    await draw(canvas, p);
                } catch (e) {
                    console.warn('Post preview', p.id, e);
                }
            }
        }
        drawing = false;
    }

    async function draw(canvas, p) {
        const size = SIZES[p.sizeKey] || SIZES.ig_portrait;
        if (p.photo.mediaId && p.photo.url) D.addPhoto({ id: p.photo.mediaId, url: p.photo.url });
        const doc = D.libDoc(p.template, size.width, size.height, st.brandId, p.words, p.photo.mediaId);
        await Promise.all([D.fontsFor(doc), D.loadAll(doc)]);
        const w = Math.round(Math.min(560, Math.max(240, canvas.parentNode.clientWidth * (window.devicePixelRatio || 1))));
        const scale = w / size.width;
        canvas.width = w;
        canvas.height = Math.round(size.height * scale);
        D.render(canvas.getContext('2d'), doc, { scale, editing: false });
    }

    function renderGrid(append) {
        const grid = $id('plGrid');
        if (!st.posts.length) {
            const c = company();
            grid.innerHTML = '<div class="st-empty"><i class="bx bx-collection"></i><p class="text-dark mb-1">' + (st.q || st.filter !== 'all' || st.pillarId ? 'No posts match.' : 'No posts for ' + esc(c.name || 'this company') + ' yet.') + '</p>'
                + '<small class="text-secondary">' + (st.q || st.filter !== 'all' || st.pillarId ? 'Try another pillar or filter.' : 'Add the ready-made posts above, or make one with "New post".') + '</small></div>';
        } else {
            const from = append ? grid.querySelectorAll('.pl-card').length : 0;
            const html = st.posts.slice(from).map(cardHtml).join('');
            if (append) grid.insertAdjacentHTML('beforeend', html);
            else grid.innerHTML = html;
            grid.querySelectorAll('.pl-card').forEach((el, i) => {
                if (i >= from && el.querySelector('canvas')) seen.observe(el);
            });
        }
        $id('plMore').hidden = !st.more;
        $id('plTotal').textContent = st.total ? st.total + ' post' + (st.total > 1 ? 's' : '') : '';
    }

    async function load(append) {
        const seq = ++st.loadSeq;
        if (!append) st.page = 1;
        const params = { brandId: st.brandId, filter: st.filter, page: st.page };
        if (st.pillarId) params.pillarId = st.pillarId;
        if (st.q) params.q = st.q;
        const first = company();
        const waiting = Math.max(0, (first.starters || 0) - (first.loaded || 0)); // the server adds new ready-made posts on the visit
        if (!append) $id('plGrid').innerHTML = '<div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">' + (waiting ? 'Adding ' + waiting + ' ready-made posts for ' + esc(first.name) + '…' : 'Loading posts…') + '</p></div>';
        try {
            const res = await Studio.get(R.postsData, params);
            if (seq !== st.loadSeq) return;
            const d = res.data;
            st.posts = append ? st.posts.concat(d.posts) : d.posts;
            if (!append && (pillarOf(st.pillarId) || {}).key === 'ph_celebrations') st.posts = byNext(st.posts);
            st.more = d.more;
            st.total = d.total;
            st.counts = d.counts || {};
            st.photos = d.photos || { waiting: 0, failed: 0 };
            const c = company();
            c.posts = st.counts.all || 0;
            if (typeof d.loaded === 'number') c.loaded = d.loaded;
            renderTabs();
            renderStarter();
            renderPillars();
            renderPhotos();
            renderGrid(append);
            if (st.photos.waiting) pump();
        } catch (e) {
            if (seq !== st.loadSeq) return;
            $id('plGrid').innerHTML = '<div class="st-empty"><i class="bx bx-error-circle text-danger"></i><p class="text-dark mb-0">' + esc(e.message) + '</p></div>';
        }
    }

    /** The posts already on screen, again (their photos may have arrived). */
    async function refreshShown() {
        const params = { brandId: st.brandId, filter: st.filter, page: 1 };
        if (st.pillarId) params.pillarId = st.pillarId;
        if (st.q) params.q = st.q;
        const pages = st.page;
        try {
            let fresh = [];
            for (let i = 1; i <= pages; i++) {
                params.page = i;
                const res = await Studio.get(R.postsData, params);
                fresh = fresh.concat(res.data.posts);
                st.photos = res.data.photos || st.photos;
                st.counts = res.data.counts || st.counts;
            }
            const grid = $id('plGrid');
            fresh.forEach((p) => {
                const old = st.posts.find((x) => x.id === p.id);
                if (!old || old.photo.mediaId === p.photo.mediaId && old.photo.status === p.photo.status) return;
                Object.assign(old, p);
                const el = grid.querySelector('.pl-card[data-id="' + p.id + '"]');
                if (!el) return;
                el.outerHTML = cardHtml(old);
                const now = grid.querySelector('.pl-card[data-id="' + p.id + '"]');
                if (now && now.querySelector('canvas')) seen.observe(now);
            });
            renderPhotos();
        } catch (e) { /* the next round tries again */ }
    }

    /** Copies the waiting photos while the page is open. */
    async function pump() {
        if (st.pumping) return;
        st.pumping = true;
        let fails = 0;
        while (st.photos.waiting > 0 && fails < 3) {
            if (document.hidden) {
                await Studio.sleep(4000);
                continue;
            }
            try {
                const res = await Studio.api('POST', R.postsPhotos, {});
                const d = res.data;
                fails = 0;
                st.photos.waiting = d.left;
                if (d.done || d.failed) await refreshShown();
                else renderPhotos();
                if (!d.done && !d.failed && d.left) await Studio.sleep(15000); // all waiting for a retry time
            } catch (e) {
                fails++;
                await Studio.sleep(5000 * fails);
            }
        }
        st.pumping = false;
    }

    // ------------------------------------------------------------------
    // New post, pillars
    // ------------------------------------------------------------------

    function openNew() {
        $id('plNewBrand').innerHTML = companies.map((c) => '<option value="' + c.id + '"' + (c.id === st.brandId ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('');
        $id('plNewPillar').innerHTML = pillars.map((p) => '<option value="' + p.id + '"' + (Number(p.id) === Number(st.pillarId) ? ' selected' : '') + '>' + esc(p.name) + '</option>').join('');
        paintNewPlatforms();
        $id('plNewBrand').onchange = paintNewPlatforms;
        $id('plNewHead').value = '';
        bootstrap.Modal.getOrCreateInstance($id('plNewModal')).show();
    }

    /** The new post's files: the picked company's platforms (2026-12-09). */
    function paintNewPlatforms() {
        const c = companies.find((x) => Number(x.id) === Number($id('plNewBrand').value)) || {};
        const keys = (c.files && c.files.length ? c.files : Object.keys(PLATFORM)).filter((k) => PLATFORM[k]);
        $id('plNewPlatforms').innerHTML = keys.map((k) => '<div class="form-check"><input class="form-check-input" type="checkbox" id="plNewP_' + k + '" value="' + k + '" checked>'
            + '<label class="form-check-label text-dark" for="plNewP_' + k + '"><i class="bx ' + PLATFORM[k][0] + ' me-1"></i>' + esc(PLATFORM[k][1]) + '</label></div>').join('');
    }

    async function createPost() {
        const btn = $id('plNewGo');
        btn.disabled = true;
        try {
            const res = await Studio.api('POST', R.postsCreate, {
                brandId: Number($id('plNewBrand').value),
                pillarId: Number($id('plNewPillar').value),
                headline: $id('plNewHead').value,
                platforms: Array.from(document.querySelectorAll('#plNewPlatforms input:checked')).map((i) => i.value),
            });
            location.href = res.data.url;
        } catch (e) {
            Studio.toast('error', e.message);
            btn.disabled = false;
        }
    }

    function renderPillarList() {
        $id('plPillarList').innerHTML = pillars.map((p) => '<div class="pl-pillar-row" data-id="' + p.id + '">'
            + '<input type="color" class="form-control form-control-color" value="' + esc(p.color) + '" aria-label="Colour of ' + esc(p.name) + '">'
            + '<input type="text" class="form-control" value="' + esc(p.name) + '" maxlength="60" aria-label="Name of the pillar">'
            + '<button type="button" class="btn btn-light" data-op="rename" title="Save"><i class="bx bx-save"></i></button>'
            + '<button type="button" class="btn btn-light text-danger" data-op="delete" title="Delete"><i class="bx bx-trash"></i></button></div>').join('');
    }

    async function pillarOp(body) {
        try {
            const res = await Studio.api('POST', R.postsPillar, body);
            pillars = res.data;
            renderPillarList();
            renderPillars();
            Studio.toast('success', res.message);
            return true;
        } catch (e) {
            Studio.toast('error', e.message);
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Wiring
    // ------------------------------------------------------------------

    $id('plTabs').addEventListener('click', (e) => {
        const b = e.target.closest('[data-brand]');
        if (!b) return;
        st.brandId = Number(b.dataset.brand);
        st.pillarId = null;
        remember();
        load(false);
    });
    $id('plPillars').addEventListener('click', (e) => {
        const b = e.target.closest('[data-pillar]');
        if (!b) return;
        st.pillarId = b.dataset.pillar ? Number(b.dataset.pillar) : null;
        load(false);
    });
    $id('plFilter').addEventListener('click', (e) => {
        const b = e.target.closest('[data-filter]');
        if (!b) return;
        st.filter = b.dataset.filter;
        $id('plFilter').querySelectorAll('.st-chip').forEach((x) => x.classList.toggle('is-on', x === b));
        load(false);
    });
    let typing = null;
    $id('plSearch').addEventListener('input', (e) => {
        clearTimeout(typing);
        typing = setTimeout(() => {
            st.q = e.target.value.trim();
            load(false);
        }, 350);
    });
    $id('plMore').addEventListener('click', () => {
        st.page++;
        load(true);
    });
    $id('plStarter').addEventListener('click', async (e) => {
        const b = e.target.closest('#plStarterGo');
        if (!b) return;
        b.disabled = true;
        b.innerHTML = '<i class="bx bx-loader-alt bx-spin me-1"></i>Adding…';
        try {
            const res = await Studio.api('POST', R.postsStarter, { brandId: st.brandId });
            const c = company();
            c.loaded = (c.loaded || 0) + res.data.added + res.data.skipped;
            Studio.toast('success', res.message);
            load(false);
        } catch (e2) {
            Studio.toast('error', e2.message);
            b.disabled = false;
            b.innerHTML = '<i class="bx bx-download me-1"></i>Add them to the library';
        }
    });
    $id('plNewBtn').addEventListener('click', openNew);
    $id('plNewGo').addEventListener('click', createPost);
    $id('plPillarsBtn').addEventListener('click', () => {
        renderPillarList();
        bootstrap.Modal.getOrCreateInstance($id('plPillarModal')).show();
    });
    $id('plPillarList').addEventListener('click', async (e) => {
        const b = e.target.closest('[data-op]');
        if (!b) return;
        const row = b.closest('.pl-pillar-row');
        const id = Number(row.dataset.id);
        if (b.dataset.op === 'delete') {
            const p = pillarOf(id);
            if (!(await Studio.confirm('', { title: 'Delete the pillar "' + (p ? p.name : '') + '"?', ok: 'Delete', danger: true }))) return;
            pillarOp({ op: 'delete', id });
        } else {
            pillarOp({ op: 'rename', id, name: row.querySelector('input[type=text]').value, color: row.querySelector('input[type=color]').value });
        }
    });
    $id('plPillarAdd').addEventListener('click', async () => {
        const name = $id('plPillarName').value.trim();
        if (!name) {
            Studio.toast('warning', 'Name the pillar.');
            return;
        }
        if (await pillarOp({ op: 'add', name, color: $id('plPillarColor').value })) $id('plPillarName').value = '';
    });
    // a post edited or scheduled in another tab
    window.addEventListener('pageshow', (e) => { if (e.persisted) load(false); });

    renderTabs();
    load(false);
})();
