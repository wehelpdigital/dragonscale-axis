/*
 * DS AXIS Studio: Exports (2026-12-10).
 *
 * Every video and photo the Studio finished (the video editor, the Post
 * designer, reels, the Post library), newest first. Each card plays or opens
 * in a window that shows where it went (each post, its platforms, a link to
 * the post), its music credit and its project; and each one downloads or goes
 * to the Scheduler on its own. Rename and delete through the Studio's modals.
 * Data: window.STUDIO_EXPORTS.routes.data (?brand=&made=&kind=&state=&q=&project=&page=).
 *
 * Classic script, loaded after studio-core.js (Studio.get, Studio.api, Studio.esc, Studio.confirm, Studio.ask).
 */
$(function () {
    'use strict';

    const C = window.STUDIO_EXPORTS;
    const list = document.getElementById('exList');
    if (!C || !list) {
        return;
    }
    const esc = Studio.esc;
    const F = C.filters || {};
    const S = { brand: F.brand || '', made: F.made || 'all', kind: F.kind || 'all', state: F.state || 'all', q: F.q || '', project: F.project || '', page: 1, items: [], seq: 0, total: 0 };
    const $more = $('#exMore');
    const $summary = $('#exSummary');
    const modalEl = document.getElementById('exModal');
    let openId = null;

    // ---------------- loading ----------------
    async function load(more) {
        const seq = ++S.seq;
        S.page = more ? S.page + 1 : 1;
        list.classList.add('is-loading');
        $more.prop('disabled', true);
        try {
            const res = await Studio.get(C.routes.data, { brand: S.brand, made: S.made, kind: S.kind, state: S.state, q: S.q, project: S.project, page: S.page });
            if (seq !== S.seq) return;
            const d = res.data;
            S.items = more ? S.items.concat(d.items) : d.items;
            S.total = d.total;
            render();
            counts(d.counts);
            summary(d);
            $more.toggleClass('d-none', !d.hasMore);
            keepInAddress();
        } catch (e) {
            if (seq !== S.seq) return;
            if (more) {
                S.page -= 1;
                Studio.toast('error', e.message, 'Error!');
            } else {
                list.innerHTML = '<div class="st-empty"><i class="bx bx-error-circle text-danger"></i><p class="text-dark mb-1">The exports did not load.</p><small class="text-secondary">' + esc(e.message) + '</small></div>';
                $summary.text('');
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
        if (S.brand) q.set('brand', S.brand);
        if (S.made !== 'all') q.set('made', S.made);
        if (S.kind !== 'all') q.set('kind', S.kind);
        if (S.state !== 'all') q.set('state', S.state);
        if (S.q) q.set('q', S.q);
        if (S.project) q.set('project', S.project);
        try { history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q.toString() : '')); } catch (e) { /* the filters just reset on reload */ }
    }

    function counts(c) {
        if (!c) return;
        Object.keys(c.made || {}).forEach((k) => $('[data-count="' + k + '"]').text(c.made[k]));
        const $state = $('#exState');
        Object.keys(c.state || {}).forEach((k) => {
            const opt = $state.find('option[value="' + k + '"]');
            const label = k === 'all' ? 'Any status' : C.states[k];
            opt.text(label + ' (' + c.state[k] + ')');
        });
    }

    function summary(d) {
        if (!d.total) {
            $summary.text('');
            return;
        }
        const shown = Math.min(S.items.length, d.total);
        const fresh = (d.counts && d.counts.state && d.counts.state.new) || 0;
        $summary.text(d.total + (d.total === 1 ? ' export' : ' exports') + (shown < d.total ? ' · showing ' + shown : '')
            + (S.state === 'all' && fresh ? ' · ' + fresh + ' not scheduled yet' : '')
            + (d.capped ? ' · only the newest 2,000 are read' : ''));
    }

    // ---------------- cards ----------------
    const STATE_ICON = { new: 'bx-circle', scheduled: 'bx-time-five', posted: 'bx-check-circle', problem: 'bx-error-circle' };

    function platformIcons(r) {
        return (r.platforms || []).map((p) => '<span class="ex-plat is-' + esc(p.status) + '" style="--c:' + esc(p.color) + '" title="' + esc(p.label + ': ' + p.statusLabel) + '"><i class="bx ' + esc(p.icon) + '"></i></span>').join('');
    }

    function stateLine(r) {
        return '<i class="bx ' + (STATE_ICON[r.state] || 'bx-circle') + '"></i><span>' + esc(r.stateLabel) + (r.stateWhen ? ' ' + esc(r.stateWhen) : '') + '</span>'
            + (r.platforms && r.platforms.length ? '<span class="ex-plats">' + platformIcons(r) + '</span>' : '');
    }

    function menu(r) {
        const items = [];
        if (r.project && r.project.url) items.push('<li><a class="dropdown-item" href="' + esc(r.project.url) + '"><i class="bx ' + (r.project.design ? 'bx-palette' : 'bx-edit') + ' me-2"></i>Open in the ' + (r.project.design ? 'Post designer' : 'editor') + '</a></li>');
        if (r.post) items.push('<li><a class="dropdown-item" href="' + esc(r.post.url) + '"><i class="bx bx-collection me-2"></i>Open its Post library post</a></li>');
        if (r.credits && r.credits.length) items.push('<li><a class="dropdown-item" href="#" data-act="credit"><i class="bx bx-copyright me-2"></i>Copy the music credit</a></li>');
        items.push('<li><a class="dropdown-item" href="#" data-act="rename"><i class="bx bx-rename me-2"></i>Rename</a></li>');
        items.push('<li><hr class="dropdown-divider"></li><li><a class="dropdown-item text-danger" href="#" data-act="delete"><i class="bx bx-trash me-2"></i>Delete</a></li>');
        return '<div class="dropdown"><button type="button" class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-label="More"><i class="bx bx-dots-horizontal-rounded"></i></button>'
            + '<ul class="dropdown-menu dropdown-menu-end">' + items.join('') + '</ul></div>';
    }

    function card(r) {
        const pic = r.thumb
            ? '<img class="bg" src="' + esc(r.thumb) + '" alt="" loading="lazy"><img class="fg" src="' + esc(r.thumb) + '" alt="" loading="lazy">'
            : '<i class="bx ' + (r.kind === 'video' ? 'bx-video' : 'bx-image') + '"></i>';
        const facts = [r.preset, r.width && r.height ? r.width + '×' + r.height : '', r.size].filter(Boolean).join(' · ');
        return '<div class="st-card ex-card" data-id="' + r.id + '">'
            + '<a class="pic" href="#" data-open="' + r.id + '" title="' + (r.kind === 'video' ? 'Watch it' : 'See it') + '">' + pic
            + '<span class="tag"><i class="bx ' + esc(r.madeIcon) + '"></i> ' + esc(r.madeLabel) + '</span>'
            + (r.duration ? '<span class="dur">' + Studio.time(r.duration) + '</span>' : '')
            + '<span class="ex-play"><i class="bx ' + (r.kind === 'video' ? 'bx-play' : 'bx-expand') + '"></i></span></a>'
            + '<div class="body">'
            + '<a href="#" class="ex-name" data-open="' + r.id + '" title="' + esc(r.name) + '">' + esc(r.name) + '</a>'
            + (facts ? '<small>' + esc(facts) + '</small>' : '')
            + '<small>' + esc(r.at || '') + (r.brand ? ' · ' + esc(r.brand.name) : '') + '</small>'
            + (r.project && r.project.older ? '<span class="ex-old" title="This project has a newer export">Older version</span>' : '')
            + '<div class="ex-state is-' + esc(r.state) + '">' + stateLine(r) + '</div>'
            + '<div class="acts">'
            + '<a class="btn btn-sm btn-success" href="' + esc(r.schedule) + '"><i class="bx bx-calendar-plus me-1"></i>Schedule</a>'
            + '<a class="btn btn-sm btn-primary" href="' + esc(r.download) + '" title="Download"><i class="bx bx-download me-1"></i>Download</a>'
            + menu(r)
            + '</div></div></div>';
    }

    function render() {
        if (!S.items.length) {
            const filtered = S.brand || S.made !== 'all' || S.kind !== 'all' || S.state !== 'all' || S.q || S.project;
            list.innerHTML = '<div class="st-empty"><i class="bx bx-export"></i>'
                + (filtered
                    ? '<p class="text-dark mb-1">No exports match.</p><small class="text-secondary">Try another company, status or word.</small>'
                    : '<p class="text-dark mb-1">No exports yet.</p><small class="text-secondary">In the video editor or the Post designer, press <b>Export</b>: the finished file lands here, ready to download or schedule.</small>')
                + '</div>';
            return;
        }
        list.innerHTML = S.items.map(card).join('');
    }

    const find = (id) => S.items.find((x) => x.id === Number(id));

    // ---------------- one export, in a window ----------------
    function show(r) {
        openId = r.id;
        document.getElementById('exModalTitle').textContent = r.name;
        const player = r.kind === 'video'
            ? '<video src="' + esc(r.url) + '" controls autoplay playsinline preload="metadata"></video>'
            : '<img src="' + esc(r.url) + '" alt="' + esc(r.name) + '">';
        const facts = [
            ['Made in', esc(r.madeLabel)],
            ['Exported', esc(r.at || '') + (r.ago ? ' <span class="text-secondary">(' + esc(r.ago) + ')</span>' : '')],
            r.preset ? ['Size', esc(r.preset) + (r.width ? ' · ' + r.width + '×' + r.height : '')] : (r.width ? ['Size', r.width + '×' + r.height] : null),
            r.duration ? ['Length', Studio.time(r.duration, true)] : null,
            ['File', esc(r.size)],
            ['Company', r.brand ? esc(r.brand.name) : '<span class="text-secondary">None yet (pick one when you schedule)</span>'],
            r.project ? ['Project', r.project.url ? '<a href="' + esc(r.project.url) + '">' + esc(r.project.name) + '</a>' : esc(r.project.name) + ' <span class="text-secondary">(deleted)</span>'] : null,
            r.post ? ['Post library', '<a href="' + esc(r.post.url) + '">' + esc(r.post.title || 'Open the post') + '</a>'] : null,
        ].filter(Boolean);

        let html = '<div class="row g-4"><div class="col-lg-7"><div class="ex-player">' + player + '</div>'
            + '<div class="d-flex flex-wrap gap-2 mt-3">'
            + '<a class="btn btn-success" href="' + esc(r.schedule) + '"><i class="bx bx-calendar-plus me-1"></i>Schedule it</a>'
            + '<a class="btn btn-primary" href="' + esc(r.download) + '"><i class="bx bx-download me-1"></i>Download</a>'
            + (r.project && r.project.url ? '<a class="btn btn-light" href="' + esc(r.project.url) + '"><i class="bx ' + (r.project.design ? 'bx-palette' : 'bx-edit') + ' me-1"></i>Open the project</a>' : '')
            + '</div>'
            + (r.project && r.project.older ? '<div class="alert alert-warning text-dark py-2 mt-3 mb-0"><i class="bx bx-info-circle me-1"></i>This is an older version: the project has a newer export.</div>' : '')
            + '</div><div class="col-lg-5">'
            + '<dl class="ex-facts">' + facts.map((f) => '<dt>' + f[0] + '</dt><dd>' + f[1] + '</dd>').join('') + '</dl>';

        if (r.credits && r.credits.length) {
            html += '<div class="ex-credit"><div class="d-flex align-items-center gap-2 mb-1"><b class="text-dark"><i class="bx bx-music me-1"></i>Music credit</b>'
                + '<button type="button" class="btn btn-sm btn-light ms-auto" data-act="credit"><i class="bx bx-copy me-1"></i>Copy</button></div>'
                + '<div class="small text-dark">' + r.credits.map(esc).join('<br>') + '</div>'
                + '<small class="text-secondary d-block mt-1">The track asks for this in the post\'s caption. The Scheduler\'s Music credit button adds it.</small></div>';
        }

        html += '<h6 class="text-dark mt-3 mb-2">Where it went</h6>';
        if (!r.posts || !r.posts.length) {
            html += '<p class="text-secondary mb-0"><i class="bx bx-circle me-1"></i>Not scheduled yet. <a href="' + esc(r.schedule) + '">Schedule it</a>.</p>';
        } else {
            html += '<div class="ex-posts">' + r.posts.map((p) => '<div class="ex-post">'
                + '<div class="d-flex flex-wrap align-items-center gap-2"><span class="badge ' + esc(p.statusClass) + '">' + esc(p.statusLabel) + '</span>'
                + '<small class="text-secondary">' + esc(p.when) + (p.brand ? ' · ' + esc(p.brand) : '') + '</small>'
                + '<a class="ms-auto small" href="' + esc(p.open) + '">Open in Scheduler <i class="bx bx-right-arrow-alt"></i></a></div>'
                + '<div class="small text-dark mt-1 ex-post-words">' + esc(p.title) + '</div>'
                + (p.targets.length ? '<div class="ex-targets">' + p.targets.map((t) => '<div class="ex-target">'
                    + '<span class="ex-plat" style="--c:' + esc(t.color) + '"><i class="bx ' + esc(t.icon) + '"></i></span>'
                    + '<span class="text-dark">' + esc(t.label) + '</span><span class="badge ' + esc(t.statusClass) + '">' + esc(t.statusLabel) + '</span>'
                    + (t.url ? '<a class="small" href="' + esc(t.url) + '" target="_blank" rel="noopener">Open post <i class="bx bx-link-external"></i></a>' : '')
                    + (t.error ? '<div class="small text-danger w-100">' + esc(t.error) + '</div>' : '')
                    + '</div>').join('') + '</div>' : '')
                + '</div>').join('') + '</div>';
        }
        html += '</div></div>';
        document.getElementById('exModalBody').innerHTML = html;
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    modalEl.addEventListener('hidden.bs.modal', () => {
        openId = null;
        document.getElementById('exModalBody').innerHTML = '';
    });

    // ---------------- actions ----------------
    async function copyCredit(r) {
        try {
            await navigator.clipboard.writeText(r.credits.join('\n'));
            Studio.toast('success', 'Music credit copied.');
        } catch (e) {
            Studio.toast('error', 'The browser did not let the page copy. Select the credit and copy it by hand.', 'Error!');
        }
    }

    async function rename(r) {
        const name = await Studio.ask('', { title: 'Rename this export', value: r.name, maxlength: 190, ok: 'Rename' });
        if (name === null || !name.trim() || name.trim() === r.name) return;
        try {
            const res = await Studio.api('POST', C.routes.mediaAction, { id: r.id, action: 'rename', name: name.trim() });
            r.name = (res.data && res.data.name) || name.trim();
            render();
            Studio.toast('success', 'Renamed.');
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        }
    }

    async function remove(r) {
        const notes = ['"' + r.name + '" leaves your Studio. Posts that already went out stay where they are.'];
        if (r.post) notes.push('It is also the ' + (r.made === 'reel' ? 'reel' : 'photo') + ' of the Post library post "' + (r.post.title || '') + '": make it again there if you still need it.');
        if (r.flags && r.flags.scheduled) notes.push('A scheduled post still uses it: cancel or change that post in the Scheduler first.');
        const ok = await Studio.confirm(notes.join('\n\n'), { title: 'Delete this export?', ok: 'Delete', danger: true, icon: 'bx-trash text-danger' });
        if (!ok) return;
        try {
            await Studio.api('POST', C.routes.mediaAction, { id: r.id, action: 'delete' });
            S.items = S.items.filter((x) => x.id !== r.id);
            S.total = Math.max(0, S.total - 1);
            if (openId === r.id) bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            render();
            load(false); // the counts
            Studio.toast('success', 'Deleted.');
        } catch (e) {
            Studio.toast('error', e.message, 'Error!');
        }
    }

    $(list).on('click', '[data-open]', function (e) {
        e.preventDefault();
        const r = find($(this).data('open'));
        if (r) show(r);
    });
    $(list).on('click', '[data-act]', function (e) {
        e.preventDefault();
        const r = find($(this).closest('[data-id]').data('id'));
        if (!r) return;
        const act = $(this).data('act');
        if (act === 'credit') copyCredit(r);
        else if (act === 'rename') rename(r);
        else if (act === 'delete') remove(r);
    });
    $('#exModalBody').on('click', '[data-act="credit"]', function () {
        const r = find(openId);
        if (r) copyCredit(r);
    });

    // ---------------- filters ----------------
    $('#exBrands').on('click', '[data-brand]', function () {
        $('#exBrands .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        S.brand = String($(this).data('brand') || '');
        load(false);
    });
    $('#exMade').on('click', '[data-made]', function () {
        $('#exMade .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        S.made = String($(this).data('made') || 'all');
        load(false);
    });
    $('#exKind').on('change', function () { S.kind = this.value; load(false); });
    $('#exState').on('change', function () { S.state = this.value; load(false); });
    let qTimer = null;
    $('#exSearch').on('input', function () {
        clearTimeout(qTimer);
        qTimer = setTimeout(() => { S.q = this.value.trim(); load(false); }, 300);
    });
    $('#exProjectAll').on('click', function () {
        S.project = '';
        $('#exProject').addClass('d-none');
        load(false);
    });
    $more.on('click', () => load(true));

    load(false);
});
