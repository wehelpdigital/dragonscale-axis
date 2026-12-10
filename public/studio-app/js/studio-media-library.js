/*
 * DS AXIS Studio: Media library (2026-12-10).
 *
 * Every file of the admin (videos, photos, music and sounds) with where it is
 * used and the space it takes. "Not used" lists what nothing needs any more;
 * tick files (or Select all, which takes the whole view, also what is not
 * shown yet) and delete them. Deleted files wait in "Recently deleted" for
 * C.days days: put back, or delete forever. A file a post on its way or a
 * Meet recording uses cannot be ticked. Questions in the Studio's modals.
 * Data: window.STUDIO_MEDIA_LIBRARY.routes.data (?view=&kind=&source=&sort=&q=&page=),
 * actions: routes.action (POST action=delete|restore|forever, ids[]).
 *
 * Classic script, loaded after studio-core.js (Studio.get, Studio.api, Studio.esc, Studio.bytes, Studio.confirm).
 */
$(function () {
    'use strict';

    const C = window.STUDIO_MEDIA_LIBRARY;
    const list = document.getElementById('mlList');
    if (!C || !list) {
        return;
    }
    const esc = Studio.esc;
    const F = C.filters || {};
    const S = { view: F.view || 'all', kind: F.kind || 'all', source: F.source || 'all', sort: F.sort || 'new', q: F.q || '', page: 1, items: [], all: [], seq: 0, sel: new Map() };
    const $more = $('#mlMore');
    const modalEl = document.getElementById('mlModal');
    let openId = null;

    const bytes = (n) => Studio.bytes(Number(n) || 0);
    const files = (n) => n + (n === 1 ? ' file' : ' files');
    const trash = () => S.view === 'trash';

    // ---------------- loading ----------------
    async function load(more) {
        const seq = ++S.seq;
        S.page = more ? S.page + 1 : 1;
        list.classList.add('is-loading');
        $more.prop('disabled', true);
        try {
            const res = await Studio.get(C.routes.data, { view: S.view, kind: S.kind, source: S.source, sort: S.sort, q: S.q, page: S.page });
            if (seq !== S.seq) return;
            const d = res.data;
            S.items = more ? S.items.concat(d.items) : d.items;
            S.all = d.all || [];
            if (!more) {
                // what is still in this view stays ticked
                const still = new Set(S.all.map((x) => x[0]));
                Array.from(S.sel.keys()).forEach((id) => { if (!still.has(id)) S.sel.delete(id); });
            }
            render();
            stats(d.stats);
            counts(d.counts);
            summary(d);
            bulkBar();
            $more.toggleClass('d-none', !d.hasMore);
            keepInAddress();
        } catch (e) {
            if (seq !== S.seq) return;
            if (more) {
                S.page -= 1;
                Studio.toast('error', e.message, 'Error!');
            } else {
                list.innerHTML = '<div class="st-empty"><i class="bx bx-error-circle text-danger"></i><p class="text-dark mb-1">The files did not load.</p><small class="text-secondary">' + esc(e.message) + '</small></div>';
                $more.addClass('d-none');
            }
        } finally {
            if (seq === S.seq) {
                list.classList.remove('is-loading');
                $more.prop('disabled', false);
            }
        }
    }

    function keepInAddress() {
        const q = new URLSearchParams();
        if (S.view !== 'all') q.set('view', S.view);
        if (S.kind !== 'all') q.set('kind', S.kind);
        if (S.source !== 'all') q.set('source', S.source);
        if (S.sort !== 'new') q.set('sort', S.sort);
        if (S.q) q.set('q', S.q);
        try { history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q.toString() : '')); } catch (e) { /* the filters just reset on reload */ }
    }

    function stats(s) {
        if (!s) return;
        $('#mlStatFiles').text(files(s.files));
        $('#mlStatBytes').text(bytes(s.bytes));
        $('#mlStatUnused').text(files(s.unused));
        $('#mlStatUnusedBytes').text(bytes(s.unusedBytes) + (s.unused ? ' you can free' : ''));
        $('#mlStatTrash').text(files(s.trash));
        $('#mlStatTrashBytes').text(bytes(s.trashBytes));
        $('.ml-stat').removeClass('is-on').filter('[data-go="' + S.view + '"]').addClass('is-on');
    }

    function counts(c) {
        Object.keys(c || {}).forEach((k) => $('[data-count="' + k + '"]').text(c[k]));
    }

    function summary(d) {
        $('.ml-note').each(function () { $(this).toggle($(this).data('for') === S.view); });
        $('#mlSummary').text(d.total ? files(d.total) + (S.items.length < d.total ? ' · showing ' + S.items.length : '') + (d.capped ? ' · only the newest 3,000 are read' : '') : '');
    }

    // ---------------- cards ----------------
    const KIND_ICON = { video: 'bx-video', image: 'bx-image', audio: 'bx-music' };
    const KIND_WORD = { video: 'Video', image: 'Photo', audio: 'Sound' };

    function useIcon(r) {
        return r.blocked ? 'bx-lock-alt' : r.needed ? 'bx-link' : 'bx-check-circle';
    }

    function card(r) {
        const pic = r.thumb
            ? '<img class="bg" src="' + esc(r.thumb) + '" alt="" loading="lazy"><img class="fg" src="' + esc(r.thumb) + '" alt="" loading="lazy">'
            : '<i class="bx ' + (KIND_ICON[r.kind] || 'bx-file') + '"></i>';
        const on = S.sel.has(r.id);
        const lockTitle = r.blocked ? 'Cannot be deleted: ' + r.blockedWhy : 'Select';
        const facts = [KIND_WORD[r.kind] || r.kind, r.width && r.height && r.kind !== 'audio' ? r.width + '×' + r.height : '', r.sizeLabel].filter(Boolean).join(' · ');
        let acts;
        if (r.deleted) {
            acts = '<button type="button" class="btn btn-sm btn-success" data-act="restore"><i class="bx bx-undo me-1"></i>Put back</button>'
                + '<button type="button" class="btn btn-sm btn-light text-danger" data-act="forever" title="Delete forever"><i class="bx bx-x-circle me-1"></i>Delete forever</button>';
        } else {
            acts = (r.download ? '<a class="btn btn-sm btn-light" href="' + esc(r.download) + '" title="Download"><i class="bx bx-download"></i></a>' : '')
                + (r.blocked
                    ? '<button type="button" class="btn btn-sm btn-light" data-open="' + r.id + '" title="' + esc(r.blockedWhy) + '"><i class="bx bx-lock-alt me-1"></i>In use</button>'
                    : '<button type="button" class="btn btn-sm btn-light text-danger" data-act="delete"><i class="bx bx-trash me-1"></i>Delete</button>');
        }
        return '<div class="st-card ml-card' + (on ? ' is-sel' : '') + (r.needed && !r.deleted ? ' is-used' : '') + '" data-id="' + r.id + '">'
            + '<div class="pic"><a href="#" class="ml-open" data-open="' + r.id + '" aria-label="Open ' + esc(r.name) + '">' + pic + '</a>'
            + '<label class="ml-tick" title="' + esc(lockTitle) + '"><input type="checkbox" class="form-check-input" data-tick="' + r.id + '"' + (on ? ' checked' : '') + (r.blocked && !r.deleted ? ' disabled' : '') + '></label>'
            + '<span class="tag">' + esc(r.sourceLabel) + '</span>'
            + (r.duration ? '<span class="dur">' + Studio.time(r.duration) + '</span>' : '')
            + '</div>'
            + '<div class="body">'
            + '<a href="#" class="ml-name" data-open="' + r.id + '" title="' + esc(r.name) + '">' + esc(r.name) + '</a>'
            + '<small>' + esc(facts) + '</small>'
            + '<small>' + esc(r.deleted ? 'Deleted ' + r.deletedAt : r.createdAt || '') + '</small>'
            + (r.deleted
                ? '<div class="ml-use is-trash"><i class="bx bx-time-five"></i><span>Removed for good on ' + esc(r.goneOn) + '</span></div>'
                : '<div class="ml-use ' + (r.blocked ? 'is-locked' : r.needed ? 'is-used' : 'is-free') + '"><i class="bx ' + useIcon(r) + '"></i><span>' + esc(r.useLine) + '</span></div>')
            + '<div class="acts">' + acts + '</div>'
            + '</div></div>';
    }

    function render() {
        if (!S.items.length) {
            const empty = {
                all: ['bx-images', 'No files yet.', 'Record, upload, make something with AI or export from the editor.'],
                unused: ['bx-party', 'Every file is in use.', 'Nothing to clear out right now.'],
                used: ['bx-folder-open', 'No file is in use.', 'Files in projects, designs, posts, the Post library or Meet show here.'],
                trash: ['bx-trash', 'Nothing deleted lately.', 'Deleted files wait here for ' + C.days + ' days.'],
            }[S.view];
            const filtered = S.kind !== 'all' || S.source !== 'all' || S.q;
            list.innerHTML = '<div class="st-empty"><i class="bx ' + empty[0] + '"></i><p class="text-dark mb-1">' + (filtered ? 'Nothing matches.' : esc(empty[1])) + '</p><small class="text-secondary">' + (filtered ? 'Try another kind, source or word.' : esc(empty[2])) + '</small></div>';
            return;
        }
        list.innerHTML = S.items.map(card).join('');
    }

    const find = (id) => S.items.find((x) => x.id === Number(id));

    // ---------------- picking ----------------
    function bulkBar() {
        const n = S.sel.size;
        const size = Array.from(S.sel.values()).reduce((a, b) => a + (Number(b) || 0), 0);
        $('#mlSel').text(n ? n + ' selected · ' + bytes(size) : '');
        $('#mlAllN').text(S.all.length ? '(' + S.all.length + ')' : '');
        const all = document.getElementById('mlAll');
        all.disabled = !S.all.length;
        all.checked = S.all.length > 0 && S.all.every((x) => S.sel.has(x[0]));
        all.indeterminate = n > 0 && !all.checked;
        $('[data-bulk="delete"]').toggle(!trash()).prop('disabled', !n);
        $('[data-bulk="restore"], [data-bulk="forever"]').toggle(trash()).prop('disabled', !n);
        $('[data-bulk="clear"]').prop('disabled', !n);
        $('#mlBulk').toggleClass('has-sel', n > 0);
    }

    $(list).on('change', '[data-tick]', function () {
        const r = find($(this).data('tick'));
        if (!r) return;
        if (this.checked) S.sel.set(r.id, r.size);
        else S.sel.delete(r.id);
        $(this).closest('.ml-card').toggleClass('is-sel', this.checked);
        bulkBar();
    });
    $('#mlAll').on('change', function () {
        if (this.checked) S.all.forEach((x) => S.sel.set(x[0], x[1]));
        else S.sel.clear();
        render();
        bulkBar();
    });
    $('[data-bulk="clear"]').on('click', () => { S.sel.clear(); render(); bulkBar(); });

    // ---------------- doing ----------------
    async function run(action, ids, $btn) {
        const label = $btn ? $btn.html() : null;
        if ($btn) $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        try {
            const res = await Studio.api('POST', C.routes.action, { action, ids });
            const d = res.data || {};
            Studio.toast('success', res.message + (d.bytes && action !== 'restore' ? ' (' + bytes(d.bytes) + ')' : ''));
            if (d.skipped && d.skipped.length) {
                Studio.toast('warning', d.skipped.slice(0, 3).map((s) => '"' + s.name + '": ' + s.why).join(' · ') + (d.skipped.length > 3 ? ' · and ' + (d.skipped.length - 3) + ' more' : ''), 'Kept');
            }
            ids.forEach((id) => S.sel.delete(id));
            if (openId && ids.includes(openId)) bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            await load(false);
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        } finally {
            if ($btn) $btn.prop('disabled', false).html(label);
        }
    }

    /** What the question says before files are deleted: how many, how big, and what still uses them. */
    function askDelete(rows, count, size) {
        const used = rows.filter((r) => r.needed);
        let msg = 'Delete ' + files(count) + ' (' + bytes(size) + ')? '
            + (count === 1 ? 'It waits' : 'They wait') + ' in Recently deleted for ' + C.days + ' days, then ' + (count === 1 ? 'it is' : 'they are') + ' removed for good.';
        if (used.length) {
            msg += '\n\n' + (used.length === 1 ? '1 of them is still used' : used.length + ' of them are still used') + ': '
                + used.slice(0, 3).map((r) => '"' + r.name + '" (' + r.useLine.toLowerCase() + ')').join(', ')
                + (used.length > 3 ? ', …' : '') + '. Where a project or post uses it, the file will be missing.';
        }
        return Studio.confirm(msg, { title: count === 1 ? 'Delete this file?' : 'Delete ' + count + ' files?', ok: 'Delete', danger: true, icon: 'bx-trash text-danger' });
    }

    async function deleteRows(rows, $btn) {
        if (!rows.length) return;
        const size = rows.reduce((a, r) => a + (Number(r.size) || 0), 0);
        if (!(await askDelete(rows, rows.length, size))) return;
        run('delete', rows.map((r) => r.id), $btn);
    }

    async function forever(ids, size, $btn) {
        const ok = await Studio.confirm('Remove ' + files(ids.length) + ' (' + bytes(size) + ') for good? This cannot be undone.', { title: 'Delete forever?', ok: 'Delete forever', danger: true, icon: 'bx-x-circle text-danger' });
        if (ok) run('forever', ids, $btn);
    }

    $('[data-bulk="delete"]').on('click', function () {
        const ids = Array.from(S.sel.keys());
        const known = ids.map(find).filter(Boolean);
        const size = Array.from(S.sel.values()).reduce((a, b) => a + (Number(b) || 0), 0);
        // the question names the ones in use among those shown; the server keeps the ones it must
        askDelete(known, ids.length, size).then((ok) => { if (ok) run('delete', ids, $(this)); });
    });
    $('[data-bulk="restore"]').on('click', function () { run('restore', Array.from(S.sel.keys()), $(this)); });
    $('[data-bulk="forever"]').on('click', function () {
        forever(Array.from(S.sel.keys()), Array.from(S.sel.values()).reduce((a, b) => a + (Number(b) || 0), 0), $(this));
    });

    $(list).on('click', '[data-act]', function (e) {
        e.preventDefault();
        const r = find($(this).closest('[data-id]').data('id'));
        if (!r) return;
        const act = $(this).data('act');
        if (act === 'delete') deleteRows([r], $(this));
        else if (act === 'restore') run('restore', [r.id], $(this));
        else if (act === 'forever') forever([r.id], r.size, $(this));
    });

    // ---------------- one file, in a window ----------------
    function show(r) {
        openId = r.id;
        document.getElementById('mlModalTitle').textContent = r.name;
        const player = !r.url ? '<div class="text-white-50 p-4">No preview</div>'
            : r.kind === 'video' ? '<video src="' + esc(r.url) + '" controls autoplay playsinline preload="metadata"></video>'
                : r.kind === 'image' ? '<img src="' + esc(r.url) + '" alt="' + esc(r.name) + '">'
                    : '<audio src="' + esc(r.url) + '" controls autoplay class="w-100 m-4"></audio>';
        const facts = [
            ['Kind', esc(KIND_WORD[r.kind] || r.kind)],
            ['From', esc(r.sourceLabel)],
            ['Added', esc(r.createdAt || '')],
            r.width && r.kind !== 'audio' ? ['Size', r.width + '×' + r.height] : null,
            r.duration ? ['Length', Studio.time(r.duration, true)] : null,
            ['File', esc(r.sizeLabel)],
            r.license ? ['Licence', esc(r.license)] : null,
            r.attribution ? ['Credit', esc(r.attribution)] : null,
            r.deleted ? ['Deleted', esc(r.deletedAt) + ' <span class="text-secondary">(removed for good on ' + esc(r.goneOn) + ')</span>'] : null,
        ].filter(Boolean);
        const uses = r.uses || [];
        let html = '<div class="row g-4"><div class="col-lg-7"><div class="ml-player">' + player + '</div><div class="d-flex flex-wrap gap-2 mt-3">';
        if (r.deleted) {
            html += '<button type="button" class="btn btn-success" data-mact="restore"><i class="bx bx-undo me-1"></i>Put back</button>'
                + '<button type="button" class="btn btn-outline-danger" data-mact="forever"><i class="bx bx-x-circle me-1"></i>Delete forever</button>';
        } else {
            if (r.schedule) html += '<a class="btn btn-success" href="' + esc(r.schedule) + '"><i class="bx bx-calendar-plus me-1"></i>Schedule it</a>';
            if (r.download) html += '<a class="btn btn-primary" href="' + esc(r.download) + '"><i class="bx bx-download me-1"></i>Download</a>';
            html += r.blocked
                ? '<span class="btn btn-light disabled"><i class="bx bx-lock-alt me-1"></i>Cannot be deleted</span>'
                : '<button type="button" class="btn btn-outline-danger" data-mact="delete"><i class="bx bx-trash me-1"></i>Delete</button>';
        }
        html += '</div></div><div class="col-lg-5"><dl class="ml-facts">' + facts.map((f) => '<dt>' + f[0] + '</dt><dd>' + f[1] + '</dd>').join('') + '</dl>'
            + '<h6 class="text-dark mt-3 mb-2">Where it is used</h6>';
        if (!uses.length) {
            html += '<p class="text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i>Nowhere. Nothing needs it.</p>';
        } else {
            html += '<ul class="ml-uses">' + uses.map((u) => '<li class="' + (u.blocks ? 'is-locked' : u.needed ? 'is-used' : 'is-info') + '">'
                + '<i class="bx ' + (u.blocks ? 'bx-lock-alt' : u.needed ? 'bx-link' : 'bx-info-circle') + '"></i>'
                + '<span>' + (u.url ? '<a href="' + esc(u.url) + '">' + esc(u.label) + '</a>' : esc(u.label)) + (u.needed ? '' : ' <small class="text-secondary">(does not need the file)</small>') + '</span></li>').join('') + '</ul>';
            if (r.blocked) html += '<div class="alert alert-warning text-dark py-2 mt-2 mb-0"><i class="bx bx-lock-alt me-1"></i>' + esc(r.blockedWhy) + ': it cannot be deleted while that is so.</div>';
        }
        html += '</div></div>';
        document.getElementById('mlModalBody').innerHTML = html;
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    modalEl.addEventListener('hidden.bs.modal', () => {
        openId = null;
        document.getElementById('mlModalBody').innerHTML = '';
    });
    $('#mlModalBody').on('click', '[data-mact]', function () {
        const r = find(openId);
        if (!r) return;
        const act = $(this).data('mact');
        if (act === 'delete') deleteRows([r], $(this));
        else if (act === 'restore') run('restore', [r.id], $(this));
        else if (act === 'forever') forever([r.id], r.size, $(this));
    });
    $(list).on('click', '[data-open]', function (e) {
        e.preventDefault();
        const r = find($(this).data('open'));
        if (r) show(r);
    });

    // ---------------- filters ----------------
    function setView(view) {
        if (view === S.view) return;
        S.view = view;
        S.sel.clear();
        $('#mlViews .st-chip').removeClass('is-on').filter('[data-view="' + view + '"]').addClass('is-on');
        load(false);
    }
    $('#mlViews').on('click', '[data-view]', function () { setView(String($(this).data('view'))); });
    $('.ml-stat').on('click', function () { setView(String($(this).data('go'))); });
    $('#mlKind').on('change', function () { S.kind = this.value; load(false); });
    $('#mlSource').on('change', function () { S.source = this.value; load(false); });
    $('#mlSort').on('change', function () { S.sort = this.value; load(false); });
    let qTimer = null;
    $('#mlSearch').on('input', function () {
        clearTimeout(qTimer);
        qTimer = setTimeout(() => { S.q = this.value.trim(); load(false); }, 300);
    });
    $more.on('click', () => load(true));

    load(false);
});
