/*
 * DS AXIS Studio: Swipe file (/studio-swipes), 2026-12-16.
 *
 * The posts saved from social sites with the "DS AXIS Swipe File" Chrome
 * extension (a Save button on each post), or added here by hand. On the left
 * the categories (pick one to see its saves, drop a card on one to move it,
 * the pencil to rename, recolour or remove it) and the extension's setup (the
 * download and its key). On the right the saves in columns, newest first:
 * search, site and order; each card with its screenshot, author, words, note
 * and category; open it for the whole screenshot and words, change its note,
 * open the post, copy its words, or start a post like it in the AI post maker
 * (?swipe=). Pick several to move or remove them together.
 * Data: window.STUDIO_SWIPES and GET routes.data; new saves show up when the
 * tab comes back into view.
 */
(function ($) {
    'use strict';

    const C = window.STUDIO_SWIPES;
    if (!C || !C.installed || !window.Studio) return;
    const esc = Studio.esc;
    const P = C.platforms || {};
    const NEW = '__new';
    const MIN_COL = 220;
    const GAP = 16;
    const S = {
        cats: C.categories || [], agent: C.agent || null,
        f: { category: '', platform: '', sort: 'new', q: '' },
        items: [], els: new Map(), page: 0, total: 0, more: false, counts: { all: 0, none: 0, platforms: {} },
        picked: new Set(), loading: false, cols: 0, loadedAt: 0, open: Number(C.open) || 0, current: null, editCat: null, pollUntil: 0,
    };
    const num = (n) => Number(n || 0).toLocaleString();
    const plural = (n, one, many) => num(n) + ' ' + (Number(n) === 1 ? one : (many || one + 's'));
    const platformOf = (k) => P[k] || P.web || { label: 'Web page', icon: 'bx-globe', color: '#475569' };
    const catOf = (id) => S.cats.find((c) => Number(c.id) === Number(id)) || null;
    const safeUrl = (u) => (/^https?:\/\//i.test(String(u || '')) ? String(u) : null);
    const itemOf = (id) => S.items.find((x) => Number(x.id) === Number(id)) || null;

    // ---------------- the extension ----------------

    /** "1.2.0" older than "1.10.0"? */
    function older(a, b) {
        const pa = String(a || '0').split('.').map(Number);
        const pb = String(b || '0').split('.').map(Number);
        for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
            const x = pa[i] || 0;
            const y = pb[i] || 0;
            if (x !== y) return x < y;
        }
        return false;
    }

    function renderAgent() {
        const a = S.agent;
        let html;
        if (!a || !a.paired) {
            html = '<span class="badge bg-light text-dark"><i class="bx bx-extension me-1"></i>Extension not set up</span>'
                + '<a href="#swSetup" class="small" data-goto-setup>Set it up</a>';
        } else if (!a.seenAt) {
            html = '<span class="badge bg-warning text-dark"><i class="bx bx-time-five me-1"></i>Key made, waiting for the extension</span>'
                + '<span class="text-secondary">Paste the key into the extension and press Connect.</span>';
        } else {
            html = '<span class="badge bg-success"><i class="bx bx-check me-1"></i>Extension connected</span>'
                + '<span class="text-secondary">last used ' + esc(a.seen || '') + (a.version ? ' · version ' + esc(a.version) : '') + '</span>';
        }
        if (a && a.version && older(a.version, C.version)) {
            html += '<span class="badge bg-warning text-dark">Version ' + esc(a.version) + ' is out of date: download ' + esc(C.version) + ', unzip it over the old folder, then press Reload on it in chrome://extensions</span>';
        }
        $('#swAgent').html(html);
        $('#swAgentMore').html(a && a.paired
            ? '<span class="text-dark">' + (a.seenAt ? 'Connected' : 'Not connected yet') + '</span> <span class="text-secondary">· key ends in ' + esc(a.hint || '') + '</span>'
            : '<span class="text-secondary">No key made yet.</span>');
        $('[data-key-word]').text(a && a.paired ? 'Make a new key' : 'Make extension key');
    }

    /** After a new key: asks every few seconds until the extension connects (5 minutes at most). */
    function pollAgent() {
        if (Date.now() > S.pollUntil) return;
        setTimeout(() => {
            Studio.get(C.routes.status).then((res) => {
                const before = S.agent && S.agent.seenAt;
                S.agent = res.data.agent;
                renderAgent();
                if (S.agent && S.agent.seenAt && S.agent.seenAt !== before) {
                    toastr.success('The extension is connected. Point at a post on Facebook, Instagram, LinkedIn, X, TikTok, YouTube, Reddit, Pinterest or Threads to see its Save button.', 'Connected');
                    S.pollUntil = 0;
                    return;
                }
                pollAgent();
            }).catch(() => pollAgent());
        }, 4000);
    }

    $('#swToken').on('click', async function () {
        const $b = $(this);
        if (S.agent && S.agent.paired && !(await Studio.confirm('The extension stops saving until you paste the new key into it.', { title: 'Make a new key?', ok: 'Make a new key', danger: true }))) return;
        $b.prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.token, {});
            $('#swKey').text(res.data.token);
            $('#swKeyBox').removeClass('d-none');
            S.agent = Object.assign({}, S.agent || {}, { paired: true, hint: res.data.token.slice(-4), seenAt: null, seen: null });
            renderAgent();
            $('#swAgentMore').html('<span class="text-dark">Copy this key now (it is shown only once), then paste it into the extension and press Connect.</span>');
            S.pollUntil = Date.now() + 5 * 60 * 1000;
            pollAgent();
        } catch (e) {
            toastr.error(e.message, 'Error!');
        } finally {
            $b.prop('disabled', false);
        }
    });
    $('#swKeyCopy').on('click', function () {
        copy($('#swKey').text(), 'Key copied. Paste it into the extension.');
    });
    $(document).on('click', '[data-goto-setup]', function (e) {
        e.preventDefault();
        document.getElementById('swSetup').scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    function copy(text, done) {
        if (!text) return;
        (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject(new Error('no clipboard')))
            .then(() => toastr.success(done || 'Copied'))
            .catch(() => toastr.warning('Your browser did not let the page copy. Select the words and copy them yourself.'));
    }

    // ---------------- categories ----------------

    function renderCats() {
        const f = S.f.category;
        const row = (filter, label, n, dot, id) => '<div class="sw-cat-row' + (String(f) === String(filter) ? ' is-on' : '') + '" role="listitem" data-drop="' + esc(filter) + '">'
            + '<button type="button" class="sw-cat-pick" data-filter="' + esc(filter) + '">'
            + (dot ? '<span class="dot" style="background:' + esc(dot) + '"></span>' : '<i class="bx ' + (filter === '' ? 'bx-bookmarks' : 'bx-folder-minus') + '"></i>')
            + '<span class="nm">' + esc(label) + '</span><span class="n">' + num(n) + '</span></button>'
            + (id ? '<button type="button" class="sw-cat-edit" data-edit="' + id + '" aria-label="Change ' + esc(label) + '" title="Rename, colour or remove"><i class="bx bx-pencil"></i></button>' : '')
            + '</div>';
        let html = row('', 'All saves', S.counts.all) + row('none', 'No category', S.counts.none);
        S.cats.forEach((c) => { html += row(String(c.id), c.name, c.count || 0, c.color, c.id); });
        if (!S.cats.length) html += '<p class="small text-secondary mt-2 mb-0">No categories yet. Make one below, or in the extension when you save.</p>';
        $('#swCats').html(html);
        fillSelects();
    }

    /** Every category list on the page (a card's, the bulk move, the add form, the open save). */
    function catOptions(selected, withNew) {
        let html = '<option value="">No category</option>';
        S.cats.forEach((c) => { html += '<option value="' + c.id + '"' + (Number(selected) === Number(c.id) ? ' selected' : '') + '>' + esc(c.name) + '</option>'; });
        if (withNew !== false) html += '<option value="' + NEW + '">+ New category…</option>';
        return html;
    }
    function fillSelects() {
        $('#swBulkCat').html(catOptions(null));
        const keep = $('#swAddCat').val();
        $('#swAddCat').html(catOptions(keep));
        $('#swGrid select[data-cat]').each(function () {
            const id = Number($(this).closest('.sw-card').data('id'));
            const it = itemOf(id);
            $(this).html(catOptions(it ? it.categoryId : null));
            paintSelect($(this), it ? it.categoryId : null);
        });
    }
    function paintSelect($sel, catId) {
        const c = catOf(catId);
        $sel.css('--c', c ? c.color : 'transparent').toggleClass('has-cat', !!c);
    }

    /** A select set to "+ New category…": asks the name, makes it, and answers its id (null when cancelled). */
    async function newCategory() {
        const name = await Studio.ask('', { title: 'New category', ok: 'Add', placeholder: 'e.g. Hooks, Carousels, Ads to copy', maxlength: 60 });
        if (!name || !name.trim()) return null;
        try {
            const res = await Studio.api('POST', C.routes.category, { action: 'add', name: name.trim() });
            S.cats = res.data.categories;
            renderCats();
            return res.data.category.id;
        } catch (e) {
            toastr.error(e.message, 'Error!');
            return null;
        }
    }

    $('#swCatAdd').on('submit', async function (e) {
        e.preventDefault();
        const name = $('#swCatName').val().trim();
        if (!name) return $('#swCatName').trigger('focus');
        try {
            const res = await Studio.api('POST', C.routes.category, { action: 'add', name });
            S.cats = res.data.categories;
            $('#swCatName').val('');
            renderCats();
            toastr.success(res.message);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        }
    });

    $('#swCats').on('click', '[data-filter]', function () {
        S.f.category = String($(this).data('filter'));
        renderCats();
        reload();
    });

    // the pencil: name, colour, remove
    $('#swCats').on('click', '[data-edit]', function () {
        const c = catOf($(this).data('edit'));
        if (!c) return;
        S.editCat = { id: c.id, color: c.color };
        $('#swCatEditName').val(c.name);
        renderSwatches();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('swCatModal')).show();
    });
    function renderSwatches() {
        $('#swCatColors').html((C.colors || []).map((col) => '<button type="button" class="sw-swatch' + (S.editCat && S.editCat.color === col ? ' is-on' : '') + '" role="radio" aria-checked="'
            + (S.editCat && S.editCat.color === col ? 'true' : 'false') + '" aria-label="' + esc(col) + '" data-color="' + esc(col) + '" style="background:' + esc(col) + '"></button>').join(''));
    }
    $('#swCatColors').on('click', '[data-color]', function () {
        S.editCat.color = String($(this).data('color'));
        renderSwatches();
    });
    document.getElementById('swCatModal').addEventListener('shown.bs.modal', () => $('#swCatEditName').trigger('focus'));
    $('#swCatForm').on('submit', async function (e) {
        e.preventDefault();
        const c = catOf(S.editCat && S.editCat.id);
        if (!c) return;
        const name = $('#swCatEditName').val().trim();
        if (!name) return $('#swCatEditName').trigger('focus');
        const $b = $(this).find('[type=submit]').prop('disabled', true);
        try {
            let res = null;
            if (name !== c.name) res = await Studio.api('POST', C.routes.category, { action: 'rename', id: c.id, name });
            if (S.editCat.color !== c.color) res = await Studio.api('POST', C.routes.category, { action: 'color', id: c.id, color: S.editCat.color });
            if (res) {
                S.cats = res.data.categories;
                renderCats();
                refreshCards();
            }
            bootstrap.Modal.getInstance(document.getElementById('swCatModal')).hide();
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $b.prop('disabled', false);
        }
    });
    $('#swCatDelete').on('click', async function () {
        const c = catOf(S.editCat && S.editCat.id);
        if (!c) return;
        const ok = await Studio.confirm('Its ' + plural(c.count || 0, 'save') + ' stay, under "No category".', { title: 'Remove "' + c.name + '"?', ok: 'Remove', danger: true });
        if (!ok) return;
        try {
            const res = await Studio.api('POST', C.routes.category, { action: 'delete', id: c.id });
            S.cats = res.data.categories;
            if (String(S.f.category) === String(c.id)) S.f.category = '';
            bootstrap.Modal.getInstance(document.getElementById('swCatModal')).hide();
            toastr.success(res.message);
            reload();
        } catch (x) {
            toastr.error(x.message, 'Error!');
        }
    });

    // drop a card (or the picked ones) on a category to move it
    $('#swCats').on('dragover', '[data-drop]', function (e) {
        if (!S.dragging) return;
        e.preventDefault();
        $(this).addClass('is-drop');
    }).on('dragleave', '[data-drop]', function () {
        $(this).removeClass('is-drop');
    }).on('drop', '[data-drop]', function (e) {
        e.preventDefault();
        $(this).removeClass('is-drop');
        const to = String($(this).data('drop'));
        const ids = S.dragging || [];
        S.dragging = null;
        if (!ids.length || to === '') return;
        move(ids, to === 'none' ? null : Number(to));
    });

    // ---------------- the saves ----------------

    function params(page) {
        const p = { page, sort: S.f.sort };
        if (S.f.category) p.category = S.f.category;
        if (S.f.platform) p.platform = S.f.platform;
        if (S.f.q) p.q = S.f.q;
        if (page === 1 && S.open) p.open = S.open;
        return p;
    }

    function reload() {
        S.page = 0;
        S.items = [];
        S.els.clear();
        S.picked.clear();
        S.cols = 0;
        $('#swGrid').html('<div class="st-empty"><i class="bx bx-loader-alt bx-spin"></i><p class="text-dark mb-0">Loading…</p></div>');
        renderBulk();
        return more();
    }

    function more() {
        if (S.loading) return Promise.resolve();
        S.loading = true;
        $('#swMore').prop('disabled', true);
        const page = S.page + 1;
        return Studio.get(C.routes.data, params(page)).then((res) => {
            const d = res.data;
            S.page = d.page;
            S.total = d.total;
            S.more = d.more;
            S.counts = d.counts;
            S.cats = d.categories;
            S.loadedAt = Date.now();
            const seen = new Set(S.items.map((x) => x.id));
            d.items.forEach((it) => { if (!seen.has(it.id)) S.items.push(it); });
            renderCats();
            renderGrid(page === 1);
            if (page === 1 && S.open) {
                const it = itemOf(S.open);
                S.open = 0;
                if (it) openItem(it.id);
            }
        }).catch((e) => {
            toastr.error(e.message, 'Error!');
            if (!S.items.length) $('#swGrid').html('<div class="st-empty"><i class="bx bx-error-circle text-danger"></i><p class="text-dark mb-0">' + esc(e.message) + '</p></div>');
        }).finally(() => {
            S.loading = false;
            $('#swMore').prop('disabled', false);
        });
    }

    /** New saves (from the extension, in another tab) on top, without losing the place. */
    function refreshTop() {
        if (S.loading || S.f.sort !== 'new' || Date.now() - S.loadedAt < 15000) return;
        S.loading = true;
        Studio.get(C.routes.data, params(1)).then((res) => {
            const d = res.data;
            S.counts = d.counts;
            S.cats = d.categories;
            S.total = d.total;
            S.loadedAt = Date.now();
            const seen = new Set(S.items.map((x) => x.id));
            const fresh = d.items.filter((it) => !seen.has(it.id));
            // changed elsewhere (the extension saved one again): its card is drawn again
            d.items.forEach((it) => {
                const i = S.items.findIndex((x) => x.id === it.id);
                if (i !== -1 && JSON.stringify(S.items[i]) !== JSON.stringify(it)) {
                    S.items[i] = it;
                    S.els.delete(it.id);
                }
            });
            renderCats();
            if (fresh.length) {
                S.items = fresh.concat(S.items);
                toastr.info(plural(fresh.length, 'new save') + ' from the extension.');
            }
            renderGrid(true);
        }).catch(() => { /* quiet: the next look tries again */ }).finally(() => { S.loading = false; });
    }
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refreshTop(); });
    window.addEventListener('focus', refreshTop);

    function summary() {
        const parts = [];
        if (S.f.category === 'none') parts.push('with no category');
        else if (S.f.category) parts.push('in ' + ((catOf(S.f.category) || {}).name || 'this category'));
        if (S.f.platform) parts.push('from ' + platformOf(S.f.platform).label);
        if (S.f.q) parts.push('matching "' + S.f.q + '"');
        return plural(S.total, 'save') + (parts.length ? ' ' + parts.join(', ') : '');
    }

    function emptyHtml() {
        if (S.counts.all > 0) {
            return '<div class="st-empty"><i class="bx bx-search-alt"></i><p class="text-dark mb-1">Nothing here.</p><small class="text-secondary">Try another category, site or search.</small></div>';
        }
        return '<div class="st-empty sw-empty"><i class="bx bx-bookmarks"></i><p class="text-dark mb-1"><b>Your swipe file is empty.</b></p>'
            + '<small class="text-secondary d-block mb-3">Set up the extension (on the left), then point at any post on Facebook, Instagram, LinkedIn, X, TikTok, YouTube, Reddit, Pinterest or Threads and press its Save button.</small>'
            + '<button type="button" class="btn btn-sm btn-light" data-add-link><i class="bx bx-link me-1"></i>Or add a link by hand</button></div>';
    }

    function renderGrid(rebuild) {
        $('#swSummary').text(S.items.length || S.total ? summary() : '');
        $('#swMore').toggleClass('d-none', !S.more);
        const grid = document.getElementById('swGrid');
        if (!S.items.length) {
            S.cols = 0;
            grid.innerHTML = emptyHtml();
            return;
        }
        const n = columns();
        if (rebuild || n !== S.cols || !grid.querySelector('.sw-col')) {
            S.cols = n;
            grid.innerHTML = '';
            for (let i = 0; i < n; i++) {
                const col = document.createElement('div');
                col.className = 'sw-col';
                grid.appendChild(col);
            }
        }
        const cols = Array.from(grid.querySelectorAll('.sw-col'));
        // each card into the shortest column, in order (left to right, top to bottom)
        S.items.forEach((it) => {
            let el = S.els.get(it.id);
            if (el && el.parentNode && el.parentNode.classList.contains('sw-col') && el.parentNode.parentNode === grid) return;
            if (!el) {
                el = cardEl(it);
                S.els.set(it.id, el);
            }
            let best = cols[0];
            cols.forEach((c) => { if (c.offsetHeight < best.offsetHeight) best = c; });
            best.appendChild(el);
        });
    }

    function columns() {
        const w = document.getElementById('swGrid').clientWidth || 800;
        return Math.max(1, Math.floor((w + GAP) / (MIN_COL + GAP)));
    }
    let resizeTimer = null;
    window.addEventListener('resize', () => {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => { if (S.items.length && columns() !== S.cols) renderGrid(true); }, 150);
    });

    function dates(it) {
        const out = [];
        if (it.postedOn) out.push('Posted ' + it.postedOn);
        if (it.savedAgo) out.push('saved ' + it.savedAgo);
        return out.join(' · ');
    }

    function statsHtml(stats) {
        const names = { likes: 'likes', comments: 'comments', shares: 'shares', reposts: 'reposts', views: 'views', saves: 'saves', score: 'points' };
        const icons = { likes: 'bx-like', comments: 'bx-comment', shares: 'bx-share', reposts: 'bx-repost', views: 'bx-show', saves: 'bx-bookmark', score: 'bx-up-arrow-alt' };
        return Object.keys(names).filter((k) => stats && stats[k]).map((k) => '<span class="sw-stat" title="' + esc(names[k]) + '"><i class="bx ' + icons[k] + '"></i>' + esc(stats[k]) + ' <span class="visually-hidden">' + esc(names[k]) + '</span></span>').join('');
    }

    function cardEl(it) {
        const p = platformOf(it.platform);
        const url = safeUrl(it.url);
        const wrap = document.createElement('div');
        const ratio = it.shotWidth && it.shotHeight ? ' width="' + Number(it.shotWidth) + '" height="' + Number(it.shotHeight) + '"' : '';
        const shot = it.shot
            ? '<img src="' + esc(it.shot) + '" alt="' + esc('Screenshot of the ' + p.label + ' post' + (it.authorName ? ' by ' + it.authorName : '')) + '" loading="lazy"' + ratio + '>'
            : '<div class="sw-shot-words" style="--pc:' + esc(p.color) + '"><i class="bx ' + esc(p.icon) + '"></i><span>' + esc(it.title || it.excerpt || it.host || 'No words were read from this post.') + '</span></div>';
        const showText = it.shot && (it.excerpt || it.title);
        wrap.innerHTML = '<article class="sw-card' + (S.picked.has(it.id) ? ' is-picked' : '') + '" data-id="' + it.id + '" draggable="true">'
            + '<label class="sw-pick" title="Pick"><input type="checkbox" class="form-check-input" data-pick' + (S.picked.has(it.id) ? ' checked' : '') + ' aria-label="Pick this save"></label>'
            + '<button type="button" class="sw-shot" data-open aria-label="Open this save">' + shot + '</button>'
            + '<div class="sw-body">'
            + '<div class="sw-meta"><span class="sw-pl" style="background:' + esc(p.color) + '" title="' + esc(p.label) + '"><i class="bx ' + esc(p.icon) + '"></i></span>'
            + '<span class="who"><b class="text-dark">' + esc(it.authorName || p.label) + '</b><small class="text-secondary">' + esc(dates(it)) + '</small></span></div>'
            + (showText ? (it.title ? '<div class="sw-title text-dark">' + esc(it.title) + '</div>' : '') + (it.excerpt ? '<p class="sw-text text-dark">' + esc(it.excerpt) + '</p>' : '') : '')
            + (it.note ? '<div class="sw-note text-dark"><i class="bx bx-note"></i><span>' + esc(it.note) + '</span></div>' : '')
            + (Object.keys(it.stats || {}).length ? '<div class="sw-stats text-secondary">' + statsHtml(it.stats) + '</div>' : '')
            + '<div class="sw-foot">'
            + '<select class="form-select form-select-sm sw-cat" data-cat aria-label="Category">' + catOptions(it.categoryId) + '</select>'
            + '<div class="sw-acts">'
            + (url ? '<a class="btn btn-sm btn-light" href="' + esc(url) + '" target="_blank" rel="noopener noreferrer" title="Open the post" aria-label="Open the post"><i class="bx bx-link-external"></i></a>' : '')
            + (it.text || it.title ? '<button type="button" class="btn btn-sm btn-light" data-copy title="Copy its words" aria-label="Copy its words"><i class="bx bx-copy"></i></button>' : '')
            + '<a class="btn btn-sm btn-light" href="' + esc(C.routes.make + '?swipe=' + it.id) + '" title="Make a post like this (AI post maker)" aria-label="Make a post like this"><i class="bx bx-bulb"></i></a>'
            + '<button type="button" class="btn btn-sm btn-light" data-del title="Remove" aria-label="Remove"><i class="bx bx-trash"></i></button>'
            + '</div></div></div></article>';
        const el = wrap.firstChild;
        paintSelect($(el).find('select[data-cat]'), it.categoryId);
        return el;
    }

    /** Draws the cards again (a category renamed or recoloured). */
    function refreshCards() {
        S.items.forEach((it) => {
            const c = catOf(it.categoryId);
            if (it.categoryId && !c) it.categoryId = null;
            it.category = c;
        });
        S.els.clear();
        renderGrid(true);
    }

    $('#swGrid').on('click', '[data-open]', function () {
        openItem($(this).closest('.sw-card').data('id'));
    });
    $('#swGrid').on('click', '.sw-body', function (e) {
        if ($(e.target).closest('a, button, select, input, label').length) return;
        openItem($(this).closest('.sw-card').data('id'));
    });
    $('#swGrid').on('click', '[data-copy]', function () {
        const it = itemOf($(this).closest('.sw-card').data('id'));
        if (it) copy([it.title, it.text].filter(Boolean).join('\n\n'), 'Words copied');
    });
    $('#swGrid').on('click', '[data-del]', async function () {
        const id = Number($(this).closest('.sw-card').data('id'));
        if (await Studio.confirm('It is removed from your swipe file, with its screenshot. The post itself stays where it is.', { title: 'Remove this save?', ok: 'Remove', danger: true })) remove([id]);
    });
    $('#swGrid').on('change', 'select[data-cat]', async function () {
        const $s = $(this);
        const id = Number($s.closest('.sw-card').data('id'));
        const it = itemOf(id);
        let to = $s.val();
        if (to === NEW) {
            to = await newCategory();
            if (to === null) {
                $s.val(it && it.categoryId ? String(it.categoryId) : '');
                return;
            }
        }
        move([id], to ? Number(to) : null);
    });
    $(document).on('click', '[data-add-link]', () => $('#swAddLink').trigger('click'));

    // picking several
    $('#swGrid').on('change', '[data-pick]', function () {
        const $card = $(this).closest('.sw-card');
        const id = Number($card.data('id'));
        if (this.checked) S.picked.add(id); else S.picked.delete(id);
        $card.toggleClass('is-picked', this.checked);
        renderBulk();
    });
    function renderBulk() {
        $('#swBulk').prop('hidden', !S.picked.size);
        $('#swBulkN').text(num(S.picked.size));
    }
    $('#swBulkClear').on('click', () => {
        S.picked.clear();
        $('#swGrid .sw-card.is-picked').removeClass('is-picked').find('[data-pick]').prop('checked', false);
        renderBulk();
    });
    $('#swBulkMove').on('click', async () => {
        let to = $('#swBulkCat').val();
        if (to === NEW) {
            to = await newCategory();
            if (to === null) return;
        }
        move(Array.from(S.picked), to ? Number(to) : null);
    });
    $('#swBulkCat').on('change', async function () {
        if ($(this).val() !== NEW) return;
        const id = await newCategory();
        $(this).val(id ? String(id) : '');
    });
    $('#swBulkDelete').on('click', async () => {
        const n = S.picked.size;
        if (await Studio.confirm('They are removed from your swipe file, with their screenshots. The posts themselves stay where they are.', { title: 'Remove ' + plural(n, 'save') + '?', ok: 'Remove', danger: true })) remove(Array.from(S.picked));
    });

    // dragging a card (the picked ones go along when it is one of them)
    $('#swGrid').on('dragstart', '.sw-card', function (e) {
        const id = Number($(this).data('id'));
        S.dragging = S.picked.has(id) ? Array.from(S.picked) : [id];
        $('#swCats').addClass('is-dragging');
        try { e.originalEvent.dataTransfer.setData('text/plain', String(id)); e.originalEvent.dataTransfer.effectAllowed = 'move'; } catch (x) { /* older browsers */ }
    }).on('dragend', '.sw-card', () => {
        $('#swCats').removeClass('is-dragging').find('.is-drop').removeClass('is-drop');
        setTimeout(() => { S.dragging = null; }, 0);
    });

    async function move(ids, categoryId) {
        try {
            const res = await Studio.api('POST', C.routes.action, { action: 'move', ids, categoryId });
            S.cats = res.data.categories;
            const moved = new Set((res.data.ids || []).map(Number));
            S.items.forEach((it) => {
                if (moved.has(Number(it.id))) {
                    it.categoryId = categoryId;
                    it.category = catOf(categoryId);
                }
            });
            toastr.success(res.message);
            // out of the category being looked at: they leave the list
            if (S.f.category && String(S.f.category) !== String(categoryId === null ? 'none' : categoryId)) {
                dropItems(moved);
            } else {
                moved.forEach((id) => S.els.delete(id));
                renderGrid(true);
            }
            recount();
            renderCats();
        } catch (e) {
            toastr.error(e.message, 'Error!');
            renderGrid(true);
        }
    }

    async function remove(ids) {
        try {
            const res = await Studio.api('POST', C.routes.action, { action: 'delete', ids });
            S.cats = res.data.categories;
            const gone = new Set((res.data.ids || []).map(Number));
            S.counts.all = Math.max(0, S.counts.all - gone.size);
            dropItems(gone);
            recount();
            renderCats();
            toastr.success(res.message);
        } catch (e) {
            toastr.error(e.message, 'Error!');
        }
    }

    function dropItems(ids) {
        S.items = S.items.filter((x) => !ids.has(Number(x.id)));
        ids.forEach((id) => { S.els.delete(id); S.picked.delete(id); });
        S.total = Math.max(0, S.total - ids.size);
        renderBulk();
        renderGrid(true);
    }

    /** "No category"'s count: all saves less those in a category (the categories' counts come back with each change). */
    function recount() {
        const inCats = S.cats.reduce((n, c) => n + (c.count || 0), 0);
        S.counts.none = Math.max(0, S.counts.all - inCats);
    }

    // ---------------- one save, opened ----------------

    function openItem(id) {
        const it = itemOf(id);
        if (!it) return;
        S.current = it.id;
        const p = platformOf(it.platform);
        const url = safeUrl(it.url);
        const authorUrl = safeUrl(it.authorUrl);
        const from = { button: 'the Save button', menu: 'the right-click menu', popup: 'the extension\'s toolbar button', shortcut: 'Alt+Shift+S', page: 'this page' }[it.savedFrom] || '';
        $('#swModalTitle').html('<span class="sw-pl me-2" style="background:' + esc(p.color) + '"><i class="bx ' + esc(p.icon) + '"></i></span>' + esc(it.title || it.authorName || p.label));
        const shot = it.shot
            ? '<a class="sw-full" href="' + esc(it.shot) + '" target="_blank" rel="noopener" title="Open the screenshot in a new tab"><img src="' + esc(it.shot) + '" alt="Screenshot of the post"></a>'
            : '<div class="sw-full sw-shot-words" style="--pc:' + esc(p.color) + '"><i class="bx ' + esc(p.icon) + '"></i><span>No screenshot came with this one.</span></div>';
        const words = [it.title, it.text].filter(Boolean).join('\n\n');
        $('#swModalBody').html('<div class="row g-4">'
            + '<div class="col-lg-6">' + shot + '</div>'
            + '<div class="col-lg-6">'
            + '<div class="sw-facts small mb-3">'
            + '<div><span class="text-secondary">From</span> <b class="text-dark">' + esc(p.label) + '</b>' + (it.authorName ? ' · ' + (authorUrl ? '<a href="' + esc(authorUrl) + '" target="_blank" rel="noopener noreferrer">' + esc(it.authorName) + '</a>' : '<span class="text-dark">' + esc(it.authorName) + '</span>') : '') + '</div>'
            + (it.postedOn ? '<div><span class="text-secondary">Posted</span> <span class="text-dark">' + esc(it.postedOn) + '</span></div>' : '')
            + '<div><span class="text-secondary">Saved</span> <span class="text-dark">' + esc(it.savedOn || '') + '</span>' + (from ? ' <span class="text-secondary">with ' + esc(from) + '</span>' : '') + '</div>'
            + (Object.keys(it.stats || {}).length ? '<div class="sw-stats text-secondary mt-1">' + statsHtml(it.stats) + '</div>' : '')
            + '</div>'
            + '<div class="d-flex flex-wrap gap-2 mb-3">'
            + (url ? '<a class="btn btn-sm btn-light" href="' + esc(url) + '" target="_blank" rel="noopener noreferrer"><i class="bx bx-link-external me-1"></i>Open the post</a>' : '<span class="small text-secondary">The post\'s own address could not be read.' + (safeUrl(it.pageUrl) ? ' <a href="' + esc(it.pageUrl) + '" target="_blank" rel="noopener noreferrer">The page it was saved from</a>' : '') + '</span>')
            + (words ? '<button type="button" class="btn btn-sm btn-light" data-modal-copy><i class="bx bx-copy me-1"></i>Copy its words</button>' : '')
            + '<a class="btn btn-sm btn-primary" href="' + esc(C.routes.make + '?swipe=' + it.id) + '"><i class="bx bx-bulb me-1"></i>Make a post like this</a>'
            + '</div>'
            + (words ? '<div class="st-sub mb-1">Its words</div><div class="sw-words text-dark mb-3">' + esc(words) + '</div>' : '')
            + '<label class="form-label text-dark" for="swModalCat">Category</label>'
            + '<select class="form-select mb-3" id="swModalCat">' + catOptions(it.categoryId) + '</select>'
            + '<label class="form-label text-dark" for="swModalNote">Your note</label>'
            + '<textarea class="form-control" id="swModalNote" rows="3" maxlength="5000" placeholder="Why it is worth keeping: the hook, the format, the offer…">' + esc(it.note || '') + '</textarea>'
            + '</div></div>');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('swModal')).show();
    }

    $('#swModalBody').on('click', '[data-modal-copy]', () => {
        const it = itemOf(S.current);
        if (it) copy([it.title, it.text].filter(Boolean).join('\n\n'), 'Words copied');
    });
    $('#swModalBody').on('change', '#swModalCat', async function () {
        if ($(this).val() !== NEW) return;
        const id = await newCategory();
        const it = itemOf(S.current);
        $('#swModalCat').html(catOptions(id || (it && it.categoryId)));
    });
    $('#swModalSave').on('click', async function () {
        const it = itemOf(S.current);
        if (!it) return;
        const $b = $(this).prop('disabled', true);
        try {
            const catId = $('#swModalCat').val();
            const res = await Studio.api('POST', C.routes.save, { id: it.id, categoryId: catId && catId !== NEW ? Number(catId) : null, note: $('#swModalNote').val(), title: it.title || '' });
            S.cats = res.data.categories;
            const fresh = res.data.item;
            const left = S.f.category && String(S.f.category) !== String(fresh.categoryId === null ? 'none' : fresh.categoryId);
            if (left) {
                dropItems(new Set([Number(fresh.id)]));
            } else {
                Object.assign(it, fresh);
                S.els.delete(it.id);
                renderGrid(true);
            }
            recount();
            renderCats();
            bootstrap.Modal.getInstance(document.getElementById('swModal')).hide();
            toastr.success(res.message);
        } catch (e) {
            toastr.error(e.message, 'Error!');
        } finally {
            $b.prop('disabled', false);
        }
    });
    $('#swModalDelete').on('click', async () => {
        const id = S.current;
        if (!id) return;
        if (!(await Studio.confirm('It is removed from your swipe file, with its screenshot. The post itself stays where it is.', { title: 'Remove this save?', ok: 'Remove', danger: true }))) return;
        bootstrap.Modal.getInstance(document.getElementById('swModal')).hide();
        remove([id]);
    });

    // ---------------- a link by hand ----------------

    $('#swAddLink').on('click', () => {
        const form = document.getElementById('swAddForm');
        form.reset();
        $('#swAddCat').html(catOptions(S.f.category && S.f.category !== 'none' ? S.f.category : null));
        bootstrap.Modal.getOrCreateInstance(document.getElementById('swAdd')).show();
    });
    document.getElementById('swAdd').addEventListener('shown.bs.modal', () => $('#swAddUrl').trigger('focus'));
    $('#swAddCat').on('change', async function () {
        if ($(this).val() !== NEW) return;
        const id = await newCategory();
        $(this).html(catOptions(id));
    });
    $('#swAddForm').on('submit', async function (e) {
        e.preventDefault();
        const url = $('#swAddUrl').val().trim();
        if (!/^https?:\/\/\S+$/i.test(url)) {
            $('#swAddUrl').addClass('is-invalid').trigger('focus');
            toastr.warning('Paste the post\'s whole address (it starts with https://).');
            return;
        }
        $('#swAddUrl').removeClass('is-invalid');
        const $b = $(this).find('[type=submit]').prop('disabled', true);
        const cat = $('#swAddCat').val();
        try {
            const res = await Studio.api('POST', C.routes.save, {
                url, title: $('#swAddTitleIn').val(), text: $('#swAddText').val(), note: $('#swAddNote').val(),
                categoryId: cat && cat !== NEW ? Number(cat) : null,
            });
            bootstrap.Modal.getInstance(document.getElementById('swAdd')).hide();
            toastr.success(res.message);
            S.cats = res.data.categories;
            reload();
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $b.prop('disabled', false);
        }
    });

    // ---------------- filters ----------------

    let searchTimer = null;
    $('#swSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            S.f.q = $(this).val().trim();
            reload();
        }, 300);
    });
    $('#swPlatform').on('change', function () {
        S.f.platform = $(this).val();
        reload();
    });
    $('#swSort').on('change', function () {
        S.f.sort = $(this).val();
        reload();
    });
    $('#swMore').on('click', () => more());

    renderAgent();
    renderCats();
    reload();
})(jQuery);
