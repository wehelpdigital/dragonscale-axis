/*
 * DS AXIS Studio: Facebook > Group manager > Group finder (/studio-group-finder), 2026-12-27.
 *
 * Finding and joining Facebook groups in batches. Each batch is for one company,
 * picked when it is made, with its own search words and settings (the requirements,
 * how fast, how often the words are searched again, the AI's answers to the groups'
 * questions). The list (left, filtered by company) and the open batch (right): what
 * it is doing, its numbers, its search words (add, pause, remove) and the groups it
 * found (don't join / try again, through the Groups page's action). The editor is a
 * modal: a new batch, or a batch's name and settings.
 * Data: window.STUDIO_GROUP_FINDER (routes, brands, limits, defaults) and
 * GET routes.data?id=, refreshed every 30 s (not while the editor is open or words are typed).
 */
(function ($) {
    'use strict';

    const C = window.STUDIO_GROUP_FINDER;
    if (!C || !C.installed || !window.Studio) return;
    const esc = Studio.esc;
    const L = C.limits || {};
    const D = C.defaults || {};
    const S = { id: Number(C.picked) || 0, brand: 'all', data: null, loading: false, editing: null, start: false };
    const num = (n) => (n === null || n === undefined || n === '' ? '–' : Number(n).toLocaleString());
    const plural = (n, one, many) => num(n) + ' ' + (Number(n) === 1 ? one : (many || one + 's'));
    const form = () => document.getElementById('gfForm');
    const field = (name) => form().querySelector('[name="' + name + '"]');
    const modal = () => bootstrap.Modal.getOrCreateInstance(document.getElementById('gfModal'));
    const brandName = (id) => ((C.brands || []).find((b) => Number(b.id) === Number(id)) || {}).name || 'this company';
    const MEMBER_CLASS = { member: 'bg-success', not_member: 'bg-danger', requested: 'bg-warning text-dark', unknown: 'bg-light text-dark' };
    const PRIVACY = { any: 'public and private', public: 'public only', private: 'private only' };

    function load(quiet) {
        if (S.loading) return Promise.resolve();
        S.loading = true;
        return Studio.get(C.routes.data, S.id ? { id: S.id } : undefined)
            .then((res) => {
                S.data = res.data;
                if (S.data.current) S.id = S.data.current.id;
                render();
            })
            .catch((e) => {
                if (!quiet) toastr.error(e.message, 'Error!');
                if (!S.data) $('#gfList').html('<span class="small text-danger">' + esc(e.message) + '</span>');
            })
            .finally(() => { S.loading = false; });
    }

    function render() {
        renderAgent();
        renderBrands();
        renderList();
        renderDetail();
    }

    // ---------------- the extension, today (all batches together) ----------------
    function renderAgent() {
        const a = S.data.agent || {};
        const t = S.data.account || {};
        const hrs = S.data.hours || {};
        let h;
        if (!a.paired) h = '<span class="badge bg-light text-dark">Extension not set up</span> <a href="' + esc(C.routes.shareSettings) + '">Set it up</a>';
        else if (a.online) h = '<span class="badge bg-success"><i class="bx bx-wifi"></i> Extension online</span>';
        else h = '<span class="badge bg-warning text-dark"><i class="bx bx-wifi-off"></i> Extension offline</span> <span class="text-secondary">' + (a.seen ? 'last seen ' + esc(a.seen) : 'never seen') + '</span>';
        if (a.paired && t.agentCan === false) h += ' <span class="badge bg-danger">Extension ' + esc(t.minAgent) + ' needed</span>';
        if (t.pausedUntil) h += ' <span class="badge bg-danger" title="Facebook did not let you join a group"><i class="bx bx-block"></i> Paused by Facebook until ' + esc(t.pausedUntil) + '</span>';
        $('#gfAgent').html(h);
        $('#gfToday').html('All batches today: <b class="text-dark">' + num(t.joinsToday) + '</b> of ' + num(t.joinsMax) + ' joins · '
            + num(t.searchesToday) + ' of ' + num(t.searchesMax) + ' searches · ' + plural(t.waiting, 'request') + ' waiting for admins'
            + ' · hours ' + esc(hrs.start || '08:00') + '–' + esc(hrs.end || '21:00'));
    }

    // ---------------- the list ----------------
    function renderBrands() {
        const rows = S.data.batches || [];
        const ids = Array.from(new Set(rows.map((b) => b.brandId)));
        if (S.brand !== 'all' && !ids.includes(S.brand)) S.brand = 'all';
        if (ids.length < 2) {
            $('#gfBrands').empty().addClass('d-none');
            return;
        }
        const chip = (val, label, n) => '<button type="button" class="st-chip' + (S.brand === val ? ' is-on' : '') + '" data-brand="' + esc(String(val)) + '" aria-pressed="' + (S.brand === val ? 'true' : 'false') + '">'
            + esc(label) + ' <span class="text-secondary">' + num(n) + '</span></button>';
        $('#gfBrands').removeClass('d-none').html(chip('all', 'All', rows.length)
            + ids.map((id) => chip(id, (rows.find((b) => b.brandId === id) || {}).brandName || brandName(id), rows.filter((b) => b.brandId === id).length)).join(''));
    }

    function renderList() {
        const all = S.data.batches || [];
        if (!all.length) {
            $('#gfList').html('<div class="text-center py-3"><i class="bx bx-search-alt text-secondary" style="font-size: 2.2rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">No batches yet.</p><small class="text-secondary d-block mb-2">Make one for a company: its search words and settings, then start it.</small>'
                + '<button type="button" class="btn btn-sm btn-primary" data-new><i class="bx bx-plus me-1"></i>New batch</button></div>');
            return;
        }
        const rows = S.brand === 'all' ? all : all.filter((b) => b.brandId === S.brand);
        $('#gfList').html('<div class="gf-list" role="list">' + rows.map((b) => {
            const s = b.stats || {};
            const bits = [plural(s.found, 'group') + ' found', num(s.joined) + ' joined'];
            if (s.queued) bits.push(num(s.queued) + ' waiting');
            return '<button type="button" role="listitem" class="gf-item' + (b.id === S.id ? ' is-on' : '') + '" data-pick="' + b.id + '"' + (b.id === S.id ? ' aria-current="true"' : '') + '>'
                + '<span class="d-flex align-items-start gap-2"><b class="text-dark flex-grow-1">' + esc(b.name) + '</b><span class="badge ' + esc(b.statusClass) + '">' + esc(b.statusLabel) + '</span></span>'
                + '<small class="text-secondary d-block">' + esc(b.brandName) + ' · ' + plural(b.wordsOn, 'search word') + '</small>'
                + '<small class="text-dark d-block">' + esc(bits.join(' · ')) + '</small></button>';
        }).join('') + '</div>');
    }

    // ---------------- the open batch ----------------
    function planText(d) {
        const c = d.cfg || {};
        const size = 'at least ' + num(c.minMembers) + (c.maxMembers ? ' and at most ' + num(c.maxMembers) : '') + ' members';
        const again = c.repeatDays > 0 ? 'again every ' + plural(c.repeatDays, 'day') : 'once (then the batch finishes)';
        return 'Searches Facebook for ' + plural(d.wordsOn, 'search word') + ', ' + again + ', and joins groups with ' + size + ', ' + (PRIVACY[c.privacy] || 'public and private')
            + (c.minPostsWeek > 0 ? ', ' + num(c.minPostsWeek) + '+ posts a week' : '') + (c.skipWords && c.skipWords.length ? ', not mentioning ' + c.skipWords.map((w) => '“' + w + '”').join(', ') : '')
            + ': up to ' + plural(c.dailyMax, 'join') + ' and ' + plural(c.searchesPerDay, 'search', 'searches') + ' a day, ' + num(c.gapMin) + '–' + num(c.gapMax) + ' minutes apart.'
            + ' The AI ' + (c.answer ? 'answers' : 'does not answer') + ' the groups\' questions' + (c.answer ? '' : ' (groups that ask are skipped)') + '.';
    }

    function kpi(icon, value, label, sub) {
        return '<div class="card sa-kpi mb-0"><div class="card-body"><div class="ic"><i class="bx ' + icon + '"></i></div><div>'
            + '<b class="text-dark">' + value + '</b><small class="text-dark">' + esc(label) + '</small>' + (sub ? '<span class="sub text-secondary">' + esc(sub) + '</span>' : '') + '</div></div></div>';
    }

    function buttons(d) {
        const b = (act, label, cls, icon) => '<button type="button" class="btn btn-sm ' + cls + '" data-bact="' + act + '"><i class="bx ' + icon + ' me-1"></i>' + label + '</button>';
        const edit = '<button type="button" class="btn btn-sm btn-light" data-edit><i class="bx bx-edit-alt me-1"></i>Edit</button>';
        const remove = b('delete', 'Remove', 'btn-light text-danger', 'bx-trash');
        switch (d.status) {
            case 'draft': return b('start', 'Start', 'btn-primary', 'bx-play') + edit + remove;
            case 'running': return b('pause', 'Pause', 'btn-warning', 'bx-pause') + edit + remove;
            case 'paused': return b('resume', 'Resume', 'btn-primary', 'bx-play') + edit + remove;
            default: return b('again', 'Run again', 'btn-primary', 'bx-refresh') + edit + remove;
        }
    }

    function warnings(d) {
        const a = S.data.agent || {};
        const t = S.data.account || {};
        const out = [];
        if (d.brandGone) out.push(['danger', 'Its company was removed, so it does not run.']);
        if (d.status === 'running' && !a.paired) out.push(['warning', 'The Sharer extension is not set up yet (Studio > Settings): nothing is searched or joined until it is.']);
        if (d.status === 'running' && a.paired && !a.online) out.push(['warning', 'The extension has not checked in lately: open Chrome, signed in to Facebook, for the batch to run.']);
        if (d.status === 'running' && a.paired && t.agentCan === false) out.push(['warning', 'Download the extension again (Studio > Settings) and reload it: version ' + t.minAgent + ' is needed to find and join groups.']);
        if (d.status === 'running' && t.pausedUntil) out.push(['warning', 'Facebook did not let you join a group, so every batch waits until ' + t.pausedUntil + '.']);
        if (d.status !== 'done' && !d.wordsOn && !(d.stats || {}).queued) out.push(['info', d.words ? 'Every search word is paused: resume one, or add new ones.' : 'No search words yet: add what its groups are about below.']);
        if (d.status === 'running' && (t.waiting || 0) >= (L.pendingMax || 20)) out.push(['info', num(t.waiting) + ' join requests wait for the groups\' admins: no new ones until some are answered.']);
        if (d.status === 'paused') out.push(['info', 'Paused: nothing is searched or joined for it. Join requests already sent are still followed.']);
        if (d.status === 'done' && d.finishReason) out.push(['success', 'Finished' + (d.finishedText ? ' ' + d.finishedText : '') + ': ' + d.finishReason + ' Run it again to search its words once more.']);
        return out.map((w) => '<div class="alert alert-' + w[0] + ' text-dark py-2 small mb-2"><i class="bx bx-info-circle me-1"></i>' + esc(w[1]) + '</div>').join('');
    }

    function renderDetail() {
        const d = S.data.current;
        if (!d) {
            $('#gfDetail').html('<div class="card"><div class="card-body text-center py-5"><i class="bx bx-search-alt text-secondary" style="font-size: 3rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">Make a batch to find and join groups for a company.</p>'
                + '<small class="text-secondary d-block mb-3">Pick the company, type what its groups are about, set how many to join a day, and start it.</small>'
                + '<button type="button" class="btn btn-primary" data-new><i class="bx bx-plus me-1"></i>New batch</button></div></div>');
            return;
        }
        const s = d.stats || {};
        const c = d.cfg || {};
        const dates = [];
        if (d.startedText) dates.push('started ' + d.startedText);
        else dates.push('made ' + d.createdText);
        if (d.lastRunText) dates.push('last step ' + d.lastRunText);
        if (d.status === 'running' && d.next) dates.push('next around ' + d.next);
        const typing = $('#gfTermAdd [name="term"]').val() || '';
        let h = '<div class="card"><div class="card-body">'
            + '<div class="d-flex flex-wrap align-items-start gap-2 mb-2"><div class="flex-grow-1 min-w-0">'
            + '<h4 class="text-dark mb-1 gf-title">' + esc(d.name) + ' <span class="badge ' + esc(d.statusClass) + ' align-middle">' + esc(d.statusLabel) + '</span></h4>'
            + '<small class="text-secondary">' + esc(d.brandName) + ' · ' + esc(dates.join(' · ')) + '</small></div>'
            + '<div class="d-flex flex-wrap gap-2">' + buttons(d) + '</div></div>'
            + '<p class="text-dark small mb-2"><i class="bx bx-info-circle text-primary me-1"></i>' + esc(planText(d)) + '</p>'
            + warnings(d)
            + '</div></div>';
        h += '<div class="sa-kpis gf-kpis">'
            + kpi('bx-search-alt', num(s.found), 'Groups found', 'added to ' + d.brandName + '\'s list')
            + kpi('bx-time-five', num(s.queued), 'Waiting to join', 'today ' + num(d.joinsToday) + ' of ' + num(c.dailyMax) + ' joins')
            + kpi('bx-envelope', num(s.requested + s.unsure), 'Asked to join', 'waiting for the groups\' admins')
            + kpi('bx-check-circle', num(s.joined), 'Joined', '')
            + kpi('bx-x-circle', num(s.skipped + s.failed + s.unjoinable), 'Not joined', s.unjoinable ? num(s.unjoinable) + ' unjoinable' : 'skipped or failed')
            + '</div>';
        h += wordsCard(d) + groupsCard(d);
        $('#gfDetail').html(h);
        if (typing) $('#gfTermAdd [name="term"]').val(typing);
    }

    function wordsCard(d) {
        const terms = d.terms || [];
        let list;
        if (!terms.length) {
            list = '<div class="small text-secondary"><i class="bx bx-info-circle"></i> No search words yet. Add the topics its groups are about, like “rice farming” or “agriculture Philippines”.</div>';
        } else {
            list = terms.map((t) => {
                let facts = t.retrying ? 'searched again at its next turn' : (t.lastSearchedAt ? 'searched ' + t.lastSearchedAt : 'not searched yet');
                if (t.searches) facts += ' · ' + num(t.found) + ' added in all';
                return '<div class="gf-term' + (t.status === 'paused' ? ' is-paused' : '') + '" data-term="' + t.id + '">'
                    + '<i class="bx bx-search-alt"></i><b class="text-dark">' + esc(t.term) + '</b>'
                    + '<small class="text-secondary">' + esc(facts) + (t.status === 'paused' ? ' · paused' : '') + '</small>'
                    + (t.lastError ? '<small class="text-secondary gf-term-note" title="' + esc(t.lastError) + '"><i class="bx bx-info-circle" aria-label="' + esc(t.lastError) + '"></i></small>' : '')
                    + '<button type="button" class="btn btn-sm btn-link p-0" data-tact="' + (t.status === 'paused' ? 'resume' : 'pause') + '" title="' + (t.status === 'paused' ? 'Resume' : 'Pause') + '" aria-label="' + (t.status === 'paused' ? 'Resume' : 'Pause') + ' “' + esc(t.term) + '”"><i class="bx ' + (t.status === 'paused' ? 'bx-play' : 'bx-pause') + '"></i></button>'
                    + '<button type="button" class="btn btn-sm btn-link p-0 text-danger" data-tact="delete" title="Remove" aria-label="Remove “' + esc(t.term) + '”"><i class="bx bx-x"></i></button>'
                    + '</div>';
            }).join('');
        }
        return '<div class="card"><div class="card-body">'
            + '<div class="st-bar mb-2"><h5 class="card-title text-dark mb-0"><i class="bx bx-purchase-tag-alt me-1"></i>Search words</h5>'
            + '<small class="text-secondary push">' + num(terms.length) + ' of ' + num(L.termsMax) + '</small></div>'
            + '<form id="gfTermAdd" class="d-flex flex-wrap gap-2 align-items-center mb-2" autocomplete="off">'
            + '<input type="text" class="form-control form-control-sm gf-term-input" name="term" maxlength="120" placeholder="Search words, e.g. organic farming Philippines" aria-label="Search words">'
            + '<button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-plus me-1"></i>Add search words</button></form>'
            + '<div class="gf-terms">' + list + '</div></div></div>';
    }

    function groupRow(g) {
        const facts = [];
        if (g.memberCount !== null && g.memberCount !== undefined) facts.push(num(g.memberCount) + ' members');
        if (g.privacy) facts.push(g.privacy);
        if (g.postsWeek !== null && g.postsWeek !== undefined) facts.push('about ' + num(g.postsWeek) + ' posts a week');
        let info = '';
        if (g.searchTerm) info += '<div class="small text-secondary"><i class="bx bx-search-alt"></i> Found by “' + esc(g.searchTerm) + '”' + (g.addedText ? ' ' + esc(g.addedText) : '') + '</div>';
        else if (g.source !== 'finder') info += '<div class="small text-secondary"><i class="bx bx-hand"></i> Added by hand, joined by this batch</div>';
        if (g.joinStatus === 'requested' && g.joinRequestedAt) info += '<div class="small text-secondary">Asked to join ' + esc(g.joinRequestedAt) + '; unjoinable if not let in within ' + num(L.unjoinableDays) + ' days.</div>';
        if (g.joinError) info += '<div class="small ' + (['failed', 'unjoinable'].includes(g.joinStatus) ? 'text-danger' : 'text-secondary') + '">' + esc(g.joinError) + '</div>';
        if ((g.joinAnswers || []).length) {
            info += '<details class="small gf-answers"><summary class="text-primary">The group’s questions and the AI’s answers (' + g.joinAnswers.length + ')</summary>'
                + g.joinAnswers.map((x) => '<div class="mt-1"><b class="text-dark">' + esc(x.q) + '</b><div class="text-secondary">' + esc(x.a) + '</div></div>').join('') + '</details>';
        }
        let act = '';
        if (g.joinStatus === 'queued') act = '<button type="button" class="btn btn-sm btn-light text-danger" data-gact="nojoin"><i class="bx bx-x me-1"></i>Don’t join it</button>';
        else if (g.joinStatus === 'skipped' || g.joinStatus === 'failed') act = '<button type="button" class="btn btn-sm btn-light" data-gact="join"><i class="bx bx-redo me-1"></i>Try to join it</button>';
        const title = g.name || g.url;
        return '<tr data-group="' + g.id + '" data-title="' + esc(title) + '">'
            + '<td class="gf-name"><a class="text-dark fw-semibold" href="' + esc(g.url) + '" target="_blank" rel="noopener">' + esc(title) + ' <i class="bx bx-link-external small"></i></a>'
            + (facts.length ? '<div class="small text-secondary">' + esc(facts.join(' · ')) + '</div>' : '')
            + (g.brandName ? '<div class="small text-secondary">On ' + esc(g.brandName) + '\'s list</div>' : '')
            + info + '</td>'
            + '<td>' + (g.joinStatus ? '<span class="badge ' + esc(g.joinClass || 'bg-secondary') + '">' + esc(g.joinLabel) + '</span>' : '')
            + (g.membership && g.joinStatus !== 'joined' && g.membership !== 'not_member' && !(g.joinStatus === 'requested' && g.membership === 'requested') ? ' <span class="badge ' + (MEMBER_CLASS[g.membership] || 'bg-light text-dark') + '">' + esc(g.membershipLabel) + '</span>' : '') + '</td>'
            + '<td class="text-end">' + act + '</td></tr>';
    }

    function groupsCard(d) {
        const rows = d.groups || [];
        const body = rows.length
            ? '<div class="table-responsive"><table class="table table-sm align-middle gf-table mb-0"><thead><tr><th class="text-dark">Group</th><th class="text-dark">Joining</th><th></th></tr></thead><tbody>'
                + rows.map(groupRow).join('') + '</tbody></table></div>'
                + (d.groupsMore ? '<small class="text-secondary d-block mt-2">And ' + plural(d.groupsMore, 'older group') + ': see them on the <a href="' + esc(C.routes.groups + '?brand=' + d.brandId) + '">Groups</a> page.</small>' : '')
            : '<div class="text-center py-4"><i class="bx bx-group text-secondary" style="font-size: 2.5rem;"></i><p class="text-dark mt-2 mb-1">No groups found yet.</p>'
                + '<small class="text-secondary">' + (d.status === 'running' ? 'The extension searches its words at its next turn, inside your sharing hours.' : 'Start the batch to search its words.') + '</small></div>';
        return '<div class="card"><div class="card-body">'
            + '<div class="st-bar mb-2"><h5 class="card-title text-dark mb-0"><i class="bx bx-group me-1"></i>Groups it found</h5>'
            + '<small class="text-secondary push">Newest first. They go on ' + esc(d.brandName) + '\'s list on the <a href="' + esc(C.routes.groups + '?brand=' + d.brandId) + '">Groups</a> page.</small></div>'
            + body + '</div></div>';
    }

    // ---------------- the editor ----------------
    function setSettings(c) {
        field('dailyMax').value = c.dailyMax;
        field('searchesPerDay').value = c.searchesPerDay;
        field('gapMin').value = c.gapMin;
        field('gapMax').value = c.gapMax;
        field('minMembers').value = c.minMembers;
        field('maxMembers').value = c.maxMembers || '';
        field('privacy').value = c.privacy || 'any';
        field('minPostsWeek').value = c.minPostsWeek;
        field('skipWords').value = (c.skipWords || []).join(', ');
        field('answer').checked = !!c.answer;
        field('about').value = c.about || '';
        field('repeatDays').value = String(c.repeatDays === undefined ? 7 : c.repeatDays);
        $('#gfDaily').trigger('input');
    }

    function openEditor(d) {
        const f = form();
        f.reset();
        S.editing = d || null;
        field('id').value = d ? d.id : '';
        field('name').value = d ? d.name : '';
        const brand = d ? d.brandId : (S.brand !== 'all' ? S.brand : ((C.brands || [])[0] || {}).id);
        field('brandId').value = brand;
        const locked = !!(d && d.status !== 'draft');
        field('brandId').disabled = locked;
        $(f).find('[data-brand-locked]').toggleClass('d-none', !locked);
        $(f).find('[data-new-only]').toggle(!d);
        // the steps are numbered from 1 (the words are step 1 only for a new batch)
        $(f).find('[data-step]').each(function () { $(this).text(Number($(this).data('step')) - (d ? 1 : 0)); });
        const others = (S.data && S.data.batches) || [];
        $('#gfCopy').html('<option value="">Usual settings</option>' + others.map((b) => '<option value="' + b.id + '">' + esc(b.name) + ' (' + esc(b.brandName) + ')</option>').join(''));
        field('about').placeholder = C.voice ? 'Empty: your sharing voice is used (' + C.voice + ')' : 'e.g. I am Ana, I run anee.io, an AI farming app for Filipino farmers. I grow rice in Nueva Ecija.';
        setSettings(d ? d.cfg : D);
        $(f).find('[data-title]').text(d ? 'Edit "' + d.name + '"' : 'New batch');
        $(f).find('[data-save="1"]').toggle(!d || d.status === 'draft');
        $(f).find('[data-start-note]').toggle(!d || d.status === 'draft');
        modal().show();
    }

    $(document).on('click', '[data-new]', () => openEditor(null));
    $('#gfDetail').on('click', '[data-edit]', () => { if (S.data && S.data.current) openEditor(S.data.current); });
    $('#gfCopy').on('change', function () {
        const b = ((S.data && S.data.batches) || []).find((x) => x.id === Number(this.value));
        setSettings(b ? b.cfg : D);
    });
    $('#gfDaily').on('input', function () { $(this).toggleClass('is-warn', Number(this.value) > 3); });

    $('#gfForm').on('click', '[data-save]', function () { S.start = String($(this).data('save')) === '1'; });
    $('#gfForm').on('submit', async function (e) {
        e.preventDefault();
        const sub = e.originalEvent && e.originalEvent.submitter;
        const start = sub ? String($(sub).data('save')) === '1' : S.start;
        S.start = false;
        if (!field('name').value.trim()) {
            toastr.error('Give the batch a name, like "Rice farming groups".', 'Error!');
            field('name').focus();
            return;
        }
        const $btns = $(this).find('[type=submit]').prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.save, {
                id: field('id').value ? Number(field('id').value) : null,
                brandId: Number(field('brandId').value),
                name: field('name').value.trim(),
                words: S.editing ? '' : field('words').value,
                dailyMax: Number(field('dailyMax').value),
                searchesPerDay: Number(field('searchesPerDay').value),
                gapMin: Number(field('gapMin').value),
                gapMax: Number(field('gapMax').value),
                minMembers: Number(field('minMembers').value),
                maxMembers: field('maxMembers').value.trim() === '' ? '' : Number(field('maxMembers').value),
                privacy: field('privacy').value,
                minPostsWeek: Number(field('minPostsWeek').value),
                skipWords: field('skipWords').value.trim(),
                answer: field('answer').checked ? 1 : 0,
                about: field('about').value.trim(),
                repeatDays: Number(field('repeatDays').value),
                start: start ? 1 : 0,
            });
            toastr.success(res.message, 'Saved');
            if (res.data && res.data.id) {
                S.id = res.data.id;
                try { history.replaceState(null, '', location.pathname + '?id=' + S.id); } catch (x) { /* the address is a convenience */ }
            }
            modal().hide();
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btns.prop('disabled', false);
        }
    });

    // ---------------- the list, the batch's buttons, its words and groups ----------------
    $('#gfBrands').on('click', '[data-brand]', function () {
        const v = String($(this).data('brand'));
        S.brand = v === 'all' ? 'all' : Number(v);
        renderBrands();
        renderList();
    });

    $('#gfList').on('click', '[data-pick]', function () {
        S.id = Number($(this).data('pick'));
        try { history.replaceState(null, '', location.pathname + '?id=' + S.id); } catch (x) { /* the address is a convenience */ }
        $('#gfList .gf-item').removeClass('is-on').removeAttr('aria-current');
        $(this).addClass('is-on').attr('aria-current', 'true');
        load();
    });

    $('#gfDetail').on('click', '[data-bact]', async function () {
        const d = S.data && S.data.current;
        if (!d) return;
        const act = String($(this).data('bact'));
        if (act === 'delete' && !(await Studio.confirm('The groups it found stay on the Groups page; the ones still waiting are not joined. Its search words are removed.', { title: 'Remove the batch "' + d.name + '"?', ok: 'Remove', danger: true }))) return;
        if (act === 'again' && !(await Studio.confirm('Its words are searched again from the start; groups already found are not added twice.', { title: 'Run "' + d.name + '" again?', ok: 'Run again' }))) return;
        const $b = $(this).prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.action, { id: d.id, action: act });
            toastr.success(res.message);
            if (act === 'delete') {
                S.id = 0;
                try { history.replaceState(null, '', location.pathname); } catch (x) { /* the address is a convenience */ }
            }
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#gfDetail').on('submit', '#gfTermAdd', async function (e) {
        e.preventDefault();
        const d = S.data && S.data.current;
        const input = this.querySelector('[name="term"]');
        const term = input.value.trim();
        if (!d || !term) return;
        const $btn = $(this).find('[type=submit]').prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.terms, { batchId: d.id, term });
            toastr.success(res.message, 'Added');
            input.value = '';
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false);
        }
    });

    $('#gfDetail').on('click', '[data-tact]', async function () {
        const act = String($(this).data('tact'));
        const id = Number($(this).closest('[data-term]').data('term'));
        const t = (((S.data || {}).current || {}).terms || []).find((x) => x.id === id);
        if (act === 'delete' && !(await Studio.confirm('The groups they found stay on the list.', { title: 'Remove the search words "' + (t ? t.term : '') + '"?', ok: 'Remove', danger: true }))) return;
        const $b = $(this).prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.terms, { id, action: act });
            toastr.success(res.message);
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#gfDetail').on('click', '[data-gact]', async function () {
        const act = String($(this).data('gact'));
        const $row = $(this).closest('[data-group]');
        const id = Number($row.data('group'));
        if (act === 'join' && !(await Studio.confirm('It goes at the batch\'s next join turn, inside your hours and its daily limit.', { title: 'Let the extension join "' + $row.data('title') + '" with your personal Facebook?', ok: 'Join' }))) return;
        const $b = $(this).prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.groupAction, { id, action: act });
            toastr.success(res.message);
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    load();
    // live: every 30 s, but never while the editor is open or words are typed
    setInterval(() => {
        if (document.hidden || $('#gfModal').hasClass('show') || $('#gfTermAdd input:focus').length) return;
        load(true);
    }, 30000);
})(jQuery);
