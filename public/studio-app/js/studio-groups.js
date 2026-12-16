/*
 * DS AXIS Studio: Facebook Groups (/studio-groups).
 *
 * A tab per company: its groups (membership, "Check now", approval, shares,
 * numbers, clicks; edit, pause, remove), adding one by its address, and the
 * queue of group shares with their words (approve, share now, save, write
 * again, skip). Settings for all companies are a plain form below.
 * 2026-12-08: "Find and join groups": the company's search words (add, pause,
 * remove), how joining is going, the joining settings; found groups show how
 * joining them went (waiting, requested, joined, unjoinable) and the answers
 * the AI gave to the group's questions.
 * 2026-12-15: groups ranked by how well sharing to them works (StudioGroupRank):
 * a rank and a standing per group (Top group, Being tested, Rested, Low
 * interaction, Mixed results), how many shares went up and the interactions
 * a live share gets, sorted by rank (or as added), and a modal per group to
 * always include it, never share to it, or reset its score.
 * 2026-12-16: a group campaign that is on (studio-group-campaign.js) shows as a
 * badge in the top bar, and its shares carry the campaign's name.
 * Data: window.STUDIO_GROUPS (routes, brands, the picked brand) and
 * GET routes.data, refreshed every 30 s (not while words are being edited).
 */
(function ($) {
    'use strict';

    const C = window.STUDIO_GROUPS;
    if (!C || !C.installed || !window.Studio) return;
    const esc = Studio.esc;
    const S = { brand: Number(C.brand) || 0, data: null, filter: 'open', loading: false, sort: 'rank' };
    const brandName = (id) => ((C.brands || []).find((b) => Number(b.id) === Number(id)) || {}).name || 'this company';
    const num = (n) => (n === null || n === undefined || n === '' ? '–' : Number(n).toLocaleString());
    const OPEN = ['writing', 'review', 'ready', 'sharing', 'unsure', 'failed'];
    const DONE = ['pending', 'published', 'declined'];
    const MEMBER_CLASS = { member: 'bg-success', not_member: 'bg-danger', requested: 'bg-warning text-dark', unknown: 'bg-light text-dark' };
    const field = (form, name) => form.querySelector('[name="' + name + '"]');

    function load(quiet) {
        if (S.loading) return Promise.resolve();
        S.loading = true;
        return Studio.get(C.routes.data)
            .then((res) => { S.data = res.data; render(); })
            .catch((e) => { if (!quiet) toastr.error(e.message, 'Error!'); })
            .finally(() => { S.loading = false; });
    }

    function render() {
        if (!S.data) return;
        $('[data-brand-name]').text(brandName(S.brand));
        renderAgent();
        renderTabs();
        renderGroups();
        renderJoin();
        renderQueue();
    }

    // ---------------- extension + today ----------------
    function renderAgent() {
        const a = S.data.agent || {};
        const st = S.data.settings || {};
        const t = S.data.today || {};
        let h = '';
        if (!a.paired) {
            h = '<span class="badge bg-light text-dark">Extension not set up</span> <a href="' + esc(C.routes.shareSettings) + '">Set it up</a>';
        } else {
            h = '<span class="badge ' + (a.online ? 'bg-success' : 'bg-warning text-dark') + '">' + (a.online ? 'Extension running' : 'Extension not seen lately') + '</span>'
                + (a.seen ? '<span class="text-secondary">last seen ' + esc(a.seen) + (a.version ? ' · version ' + esc(a.version) : '') + '</span>' : '');
            if (a.state === 'logged_out' || a.state === 'challenge') h += '<span class="text-danger">' + esc(a.stateMessage || 'Facebook needs you to sign in again in Chrome.') + '</span>';
        }
        // 2026-12-16: a group campaign that is on turns the regular group sharing off
        const camp = S.data.campaign;
        if (camp) h += '<a class="badge ' + (camp.status === 'running' ? 'bg-primary' : 'bg-warning text-dark') + ' text-decoration-none" href="' + esc(C.routes.campaign) + '"><i class="bx bx-target-lock"></i> Campaign ' + esc(camp.statusLabel.toLowerCase()) + ': ' + esc(camp.name) + '</a>';
        else if (!st.enabled) h += '<span class="badge bg-secondary">Groups are off</span>';
        $('#sgAgent').html(h);
        $('#sgToday').html('Today: <b class="text-dark">' + num(t.shared) + '</b> of ' + num(t.max) + ' group shares done, ' + num(t.planned) + ' still planned · hours ' + esc(st.dayStart || '') + '–' + esc(st.dayEnd || ''));
    }

    function renderTabs() {
        const groups = S.data.groups || [];
        const queue = S.data.queue || [];
        $('#sgTabs [data-brand]').each(function () {
            const id = Number($(this).data('brand'));
            $(this).toggleClass('active', id === S.brand).attr('aria-selected', id === S.brand ? 'true' : 'false');
            $(this).find('[data-count]').text(groups.filter((g) => g.brandId === id).length);
            const review = queue.filter((q) => q.brandId === id && (q.status === 'review' || q.status === 'unsure')).length;
            $(this).find('[data-review]').toggleClass('d-none', !review).text(review ? review + ' to check' : '');
        });
    }

    // ---------------- groups ----------------
    function groupRow(g) {
        const facts = [];
        if (g.privacy) facts.push(g.privacy === 'private' ? 'Private group' : 'Public group');
        if (g.memberCount) facts.push(num(g.memberCount) + ' members');
        if (g.status === 'paused') facts.push('<span class="badge bg-secondary">Paused</span>');
        const joining = ['queued', 'joining', 'skipped', 'failed', 'unjoinable'].includes(g.joinStatus);
        const check = joining ? '' : g.checkWaiting
            ? '<div class="small text-secondary"><i class="bx bx-time-five"></i> Check waiting for the extension</div>'
            : '<div class="small text-secondary">' + (g.checkedAt ? 'Checked ' + esc(g.checkedAt) : 'Not checked yet') + ' · <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-gact="check">Check now</button></div>';
        const approval = g.needsApproval === true ? ' <span class="badge bg-info text-white" title="The group\'s admins approve each post">Admins approve posts</span>'
            : (g.needsApproval === false ? ' <span class="badge bg-light text-dark">Posts go up at once</span>' : '');
        const shares = '<b class="text-dark">' + num(g.shares) + '</b> <small class="text-secondary">shared</small>'
            + '<div class="small text-secondary">' + num(g.published) + ' in the group · ' + num(g.pending) + ' pending' + (g.declined ? ' · ' + num(g.declined) + ' declined' : '') + (g.planned ? ' · ' + num(g.planned) + ' planned' : '') + '</div>'
            + '<div class="small text-secondary">' + (g.lastSharedAt ? 'Last: ' + esc(g.lastSharedAt) : 'Never shared yet') + '</div>';
        const numbers = g.measured
            ? '<b class="text-dark">' + num(g.avgReactions) + '</b> <small class="text-secondary">reactions</small><div><b class="text-dark">' + num(g.avgComments) + '</b> <small class="text-secondary">comments</small></div><div class="small text-secondary">average of ' + g.measured + ' post' + (g.measured === 1 ? '' : 's') + '</div>'
            : '<span class="text-secondary small">No numbers yet</span>';
        const clicks = '<b class="text-dark">' + num(g.clicks) + '</b>' + (g.clicks ? '<div class="small text-secondary">' + num(g.uniqueClicks) + ' unique</div>' : '');
        const r = C.ranking ? g.rank : null;
        const acts = (r ? '<button type="button" class="btn btn-sm btn-light" data-gact="rank" title="Ranking: always include, never share, reset the score" aria-label="Ranking of ' + esc(g.title) + '"><i class="bx bx-slider-alt"></i></button>' : '')
            + '<button type="button" class="btn btn-sm btn-light" data-gact="edit" title="Name and posting rules"><i class="bx bx-edit-alt"></i></button>'
            + (g.status === 'paused'
                ? '<button type="button" class="btn btn-sm btn-light" data-gact="resume" title="Resume"><i class="bx bx-play"></i></button>'
                : '<button type="button" class="btn btn-sm btn-light" data-gact="pause" title="Pause"><i class="bx bx-pause"></i></button>')
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-gact="delete" title="Remove"><i class="bx bx-trash"></i></button>';
        return '<tr data-group="' + g.id + '" class="' + (g.status === 'paused' || (g.membership === 'not_member' && g.joinStatus !== 'queued') || (r && (r.standing === 'rested' || r.rankMode === 'never')) ? 'sg-dim' : '') + '">'
            + (r ? '<td class="sg-rank-cell">' + rankCell(g, r) + '</td>' : '')
            + '<td class="sg-name"><a href="' + esc(g.url) + '" target="_blank" rel="noopener" class="fw-semibold text-dark">' + esc(g.title) + ' <i class="bx bx-link-external small text-secondary"></i></a>'
            + (facts.length ? '<div class="small text-secondary">' + facts.join(' · ') + '</div>' : '')
            + (g.notes ? '<div class="small text-secondary sg-notes" title="' + esc(g.notes) + '"><i class="bx bx-note"></i> ' + esc(g.notes) + '</div>' : '')
            + (g.checkError ? '<div class="small text-danger">' + esc(g.checkError) + '</div>' : '')
            + (g.membership === 'not_member' && !joining ? '<div class="small text-danger">Join this group with your personal Facebook, then press Check now. Nothing is shared to it until then.' + (C.finder ? ' Or <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-gact="join">let the extension join it</button>.' : '') + '</div>' : '')
            + joinInfo(g)
            + '</td>'
            + '<td>' + (joining ? '' : '<span class="badge ' + (MEMBER_CLASS[g.membership] || 'bg-light text-dark') + '">' + esc(g.membershipLabel) + '</span>')
            + (g.joinStatus && g.joinStatus !== 'joined' && !(g.joinStatus === 'requested' && g.membership === 'requested') ? ' <span class="badge ' + esc(g.joinClass || 'bg-secondary') + '">' + esc(g.joinLabel) + '</span>' : '')
            + approval + check + '</td>'
            + (r ? '<td class="sg-standing">' + standingCell(g, r) + '</td><td class="sg-live">' + rankShares(g, r) + '</td><td class="sg-inter">' + interactionCell(g, r) + '</td>'
                : '<td>' + shares + '</td><td>' + numbers + '</td><td>' + clicks + '</td>')
            + '<td class="text-end text-nowrap"><div class="btn-group">' + acts + '</div></td></tr>';
    }

    // ---------------- the ranking (2026-12-15) ----------------
    const pct = (n) => (n === null || n === undefined ? '–' : n + '%');

    /** Why a group has no rank number now. */
    function unranked(g, r) {
        if (r.rankMode === 'never') return 'Never shared (your choice)';
        if (r.standing === 'rested') return 'Rested';
        if (g.status === 'paused') return 'Paused';
        if (g.joinStatus === 'unjoinable') return 'Unjoinable';
        if (g.membership !== 'member') return 'Not joined yet';
        return 'Not ranked yet';
    }

    function rankCell(g, r) {
        if (r.rank) {
            return '<span class="sg-rank" title="Rank ' + r.rank + ' of ' + esc(brandName(g.brandId)) + '\'s groups (score ' + esc(r.score) + ')">'
                + '<span class="visually-hidden">Rank </span>' + r.rank + '</span>';
        }
        const why = unranked(g, r);
        return '<span class="text-secondary" title="' + esc(why) + '"><span aria-hidden="true">–</span><span class="visually-hidden">' + esc(why) + '</span></span>';
    }

    /** Why a group that is not rested gets no share now (never, paused, not joined), or ''. */
    function notShared(g, r) {
        if (r.rankMode === 'never') return 'You set it to never share: it is not planned, and its numbers stay.';
        if (g.status === 'paused') return 'Paused: not shared to until you resume it.';
        if (g.joinStatus === 'unjoinable') return 'Unjoinable: not shared to.';
        if (g.membership !== 'member') return 'Not shared to until you are a member.';
        return '';
    }

    function standingCell(g, r) {
        const off = r.standing === 'rested' ? '' : notShared(g, r);
        let h = r.rankMode === 'never' ? ''
            : '<span class="badge ' + esc(r.standingClass) + '"><i class="bx ' + esc(r.standingIcon) + ' me-1" aria-hidden="true"></i>' + esc(r.standingLabel) + '</span>';
        if (r.rankMode === 'always') h += ' <span class="badge bg-primary"><i class="bx bx-pin me-1" aria-hidden="true"></i>Always included</span>';
        if (r.rankMode === 'never') h += '<span class="badge bg-dark"><i class="bx bx-block me-1" aria-hidden="true"></i>Never shared</span>';
        if (off) h += '<div class="small text-secondary mt-1">' + esc(off) + '</div>';
        else if (r.standingTip) h += '<div class="small text-secondary mt-1">' + esc(r.standingTip) + '</div>';
        if (r.score !== null && r.score !== undefined) {
            h += '<div class="small text-secondary" title="' + esc('Chance a share goes up ' + pct(r.approval) + ' × (1 + ' + r.interaction + ' interactions a live share gets), counting the fair start') + '">'
                + 'Score <b class="text-dark">' + esc(r.score) + '</b> · ' + pct(r.approval) + ' × (1 + ' + esc(r.interaction) + ')</div>';
        }
        if (r.resetAt) h += '<div class="small text-secondary">Score reset ' + esc(r.resetAt) + '</div>';
        return h;
    }

    function rankShares(g, r) {
        const held = [];
        if (r.declinedN) held.push(num(r.declinedN) + ' declined');
        if (r.removedN) held.push(num(r.removedN) + ' removed');
        if (r.staleN) held.push(num(r.staleN) + ' never approved');
        if (r.cannotPostN) held.push(num(r.cannotPostN) + ' refused by Facebook');
        let h = '<b class="text-dark">' + num(r.live) + '</b> <small class="text-secondary">went up</small>';
        h += r.results
            ? '<div class="small text-dark">' + pct(r.approvalRaw) + ' approval <span class="text-secondary">(' + num(r.live) + ' of ' + num(r.results) + ')</span></div>'
            : '<div class="small text-secondary">No results yet</div>';
        if (held.length) h += '<div class="small text-danger"><i class="bx bx-x-circle" aria-hidden="true"></i> ' + esc(held.join(' · ')) + '</div>';
        const more = [];
        if (r.waiting) more.push(num(r.waiting) + ' waiting for the admins');
        if (g.planned) more.push(num(g.planned) + ' planned');
        if (more.length) h += '<div class="small text-secondary">' + esc(more.join(' · ')) + '</div>';
        h += '<div class="small text-secondary">' + (g.lastSharedAt ? 'Last: ' + esc(g.lastSharedAt) : 'Never shared yet') + '</div>';
        return h;
    }

    /** Interactions per live share, then the tracked-link clicks (they count in the score too). */
    function interactionCell(g, r) {
        const clicks = '<div class="small text-secondary"><i class="bx bx-link" aria-hidden="true"></i> <b class="text-dark">' + num(g.clicks) + '</b> link click' + (g.clicks === 1 ? '' : 's')
            + (g.clicks ? ' · ' + num(g.uniqueClicks) + ' unique' : '') + '</div>';
        if (!r.measuredN) return '<span class="text-secondary small">No numbers yet</span>' + (r.live ? '<div class="small text-secondary">Read ' + esc((S.data.settings.metricsDays || []).join(', ')) + ' days after a share goes up</div>' : '') + clicks;
        return '<b class="text-dark">' + num(r.avg) + '</b> <small class="text-secondary">per live share</small>'
            + (g.measured ? '<div class="small text-secondary">' + num(g.avgReactions) + ' reactions · ' + num(g.avgComments) + ' comments on average</div>' : '')
            + '<div class="small text-secondary">from ' + num(r.measuredN) + ' share' + (r.measuredN === 1 ? '' : 's') + ' with numbers</div>'
            + clicks;
    }

    /** By rank: ranked groups 1, 2, 3…; then the others that can take a share; then rested, never, not joined / paused. */
    function sortGroups(rows) {
        if (!C.ranking || S.sort !== 'rank') return rows;
        const tier = (g) => {
            const r = g.rank || {};
            if (r.rank) return 0;
            if (r.rankMode === 'never') return 3;
            if (r.standing === 'rested') return 2;
            return g.membership === 'member' && g.status === 'active' ? 1 : 4;
        };
        return rows.slice().sort((a, b) => tier(a) - tier(b) || ((a.rank || {}).rank || 0) - ((b.rank || {}).rank || 0)
            || ((b.rank || {}).score || 0) - ((a.rank || {}).score || 0) || a.id - b.id);
    }

    /** Where a found group came from, how joining it went, and the answers the AI gave. */
    function joinInfo(g) {
        if (!g.joinStatus && g.source !== 'finder') return '';
        let h = '';
        if (g.searchTerm) h += '<div class="small text-secondary"><i class="bx bx-search-alt"></i> Found by “' + esc(g.searchTerm) + '”' + (g.postsWeek !== null && g.postsWeek !== undefined ? ' · about ' + num(g.postsWeek) + ' posts a week' : '') + '</div>';
        if (g.joinStatus === 'requested' && g.joinRequestedAt) h += '<div class="small text-secondary">Asked to join ' + esc(g.joinRequestedAt) + '; unjoinable if not let in within 30 days.</div>';
        if (g.joinError) h += '<div class="small ' + (['failed', 'unjoinable'].includes(g.joinStatus) ? 'text-danger' : 'text-secondary') + '">' + esc(g.joinError) + '</div>';
        if (g.joinStatus === 'queued') h += '<div class="small"><button type="button" class="btn btn-link btn-sm p-0 align-baseline text-danger" data-gact="nojoin">Don’t join it</button></div>';
        if (g.joinStatus === 'skipped' || g.joinStatus === 'failed') h += '<div class="small"><button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-gact="join">Try to join it</button></div>';
        if ((g.joinAnswers || []).length) {
            h += '<details class="small sg-answers"><summary class="text-primary">The group’s questions and the AI’s answers (' + g.joinAnswers.length + ')</summary>'
                + g.joinAnswers.map((x) => '<div class="mt-1"><b class="text-dark">' + esc(x.q) + '</b><div class="text-secondary">' + esc(x.a) + '</div></div>').join('') + '</details>';
        }
        return h;
    }

    // ---------------- finding and joining ----------------
    function renderJoin() {
        const j = S.data.join;
        if (!j || !document.getElementById('sgTerms')) return;
        const c = j.cfg || {};
        let st = '';
        if (!c.enabled) st = '<span class="badge bg-secondary">Off</span> ';
        else if (!j.agentCan && (S.data.agent || {}).paired) st = '<span class="badge bg-warning text-dark">Extension ' + esc(j.minAgent) + ' needed</span> ';
        st += 'Today: <b class="text-dark">' + num(j.joinsToday) + '</b> of ' + num(c.dailyMax) + ' joins, ' + num(j.searchesToday) + ' of ' + num(c.searchesPerDay) + ' searches'
            + ' · ' + num(j.queued) + ' waiting to join · ' + num(j.waiting) + ' request' + (j.waiting === 1 ? '' : 's') + ' waiting for admins'
            + (j.next && c.enabled ? ' · next around ' + esc(j.next) : '');
        $('#sgJoinStatus').html(st);
        const terms = (j.terms || []).filter((t) => t.brandId === S.brand);
        if (!terms.length) {
            $('#sgTerms').html('<div class="small text-secondary"><i class="bx bx-info-circle"></i> No search words for ' + esc(brandName(S.brand)) + ' yet. Add the topics its groups are about, like “rice farming” or “agriculture Philippines”.</div>');
            return;
        }
        $('#sgTerms').html(terms.map((t) => {
            const facts = t.lastSearchedAt ? 'searched ' + t.lastSearchedAt + ' · ' + num(t.found) + ' added in all' : 'not searched yet';
            return '<div class="sg-term' + (t.status === 'paused' ? ' is-paused' : '') + '" data-term="' + t.id + '">'
                + '<i class="bx bx-search-alt"></i><b class="text-dark">' + esc(t.term) + '</b>'
                + '<small class="text-secondary">' + esc(facts) + (t.status === 'paused' ? ' · paused' : '') + '</small>'
                + (t.lastError ? '<small class="text-secondary sg-term-note" title="' + esc(t.lastError) + '"><i class="bx bx-info-circle"></i></small>' : '')
                + '<button type="button" class="btn btn-sm btn-link p-0" data-tact="' + (t.status === 'paused' ? 'resume' : 'pause') + '" title="' + (t.status === 'paused' ? 'Resume' : 'Pause') + '"><i class="bx ' + (t.status === 'paused' ? 'bx-play' : 'bx-pause') + '"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link p-0 text-danger" data-tact="delete" title="Remove"><i class="bx bx-x"></i></button>'
                + '</div>';
        }).join(''));
    }

    function renderGroups() {
        const rows = (S.data.groups || []).filter((g) => g.brandId === S.brand);
        if (!rows.length) {
            $('#sgGroups').html('<div class="text-center py-4"><i class="bx bx-group text-secondary" style="font-size: 2.5rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">No groups for ' + esc(brandName(S.brand)) + ' yet.</p>'
                + '<small class="text-secondary">Paste a Facebook group\'s address above. Join the group with your personal Facebook first.</small></div>');
            return;
        }
        const head = C.ranking
            ? '<th scope="col" title="Rank in this company: 1 is the best score">Rank</th><th scope="col">Group</th><th scope="col">Membership</th><th scope="col">Standing</th><th scope="col">Gone live</th><th scope="col" title="Reactions, comments, shares and link clicks a share that went up gets">Interaction</th>'
            : '<th>Group</th><th>Membership</th><th>Shares</th><th>Average numbers</th><th>Link clicks</th>';
        $('#sgGroups').html('<div class="table-responsive"><table class="table table-sm align-middle sg-table mb-0"><thead class="table-light"><tr>'
            + head + '<th class="text-end" scope="col">Actions</th>'
            + '</tr></thead><tbody>' + sortGroups(rows).map(groupRow).join('') + '</tbody></table></div>');
    }

    // ---------------- the queue ----------------
    function shareRow(s) {
        const btn = (act, label, cls, icon) => '<button type="button" class="btn btn-sm ' + cls + '" data-sact="' + act + '"><i class="bx ' + icon + '"></i> ' + label + '</button>';
        let acts = '';
        if (s.status === 'review') acts = btn('approve', 'Approve', 'btn-primary', 'bx-check') + btn('now', 'Share now', 'btn-light', 'bx-send') + btn('rewrite', 'Write again', 'btn-light', 'bx-bot') + btn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        else if (s.status === 'ready') acts = btn('save', 'Save words', 'btn-light', 'bx-save') + btn('now', 'Share now', 'btn-light', 'bx-send') + btn('rewrite', 'Write again', 'btn-light', 'bx-bot') + btn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        else if (s.status === 'failed' || s.status === 'unsure') acts = btn('approve', 'Share again', 'btn-primary', 'bx-revision') + btn('done', 'It is in the group', 'btn-light', 'bx-check') + btn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        else if (s.status === 'skipped') acts = btn('approve', 'Share after all', 'btn-light', 'bx-undo');
        acts += '<a class="btn btn-sm btn-light" href="' + esc(s.postUrl) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i> Page post</a>';
        if (s.permalink) acts += '<a class="btn btn-sm btn-light" href="' + esc(s.permalink) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i> In the group</a>';
        let when = '';
        if (['writing', 'review', 'ready'].includes(s.status) && s.dueAt) when = ' · around ' + s.dueAt;
        else if (s.sharedAt) when = ' · shared ' + s.sharedAt;
        const m = s.metrics || {};
        const hasNumbers = ['reactions', 'comments', 'shares', 'views'].some((k) => m[k] !== null && m[k] !== undefined);
        const numbers = hasNumbers ? '<div class="mt text-dark"><i class="bx bx-heart"></i> ' + num(m.reactions) + ' · <i class="bx bx-comment"></i> ' + num(m.comments) + ' · <i class="bx bx-share"></i> ' + num(m.shares) + (m.views !== null && m.views !== undefined ? ' · <i class="bx bx-show"></i> ' + num(m.views) : '') + (s.metricsAt ? ' <span class="text-secondary">(' + esc(s.metricsAt) + ')</span>' : '') + '</div>' : '';
        let words = '';
        if (s.editable) words = '<textarea class="form-control" rows="4" maxlength="2000" data-text placeholder="What you say in the group when sharing it">' + esc(s.text) + '</textarea>';
        else if (s.text) words = '<div class="mt text-dark sg-words">“' + esc(s.text) + '”</div>';
        else if (s.status === 'writing') words = '<div class="mt"><i class="bx bx-loader-alt bx-spin"></i> The AI is writing the words…</div>';
        return '<div class="sf-row" data-share="' + s.id + '"><div class="pic"><i class="bx bx-group"></i></div><div class="txt">'
            + '<b title="' + esc(s.excerpt) + '">' + esc(s.groupName) + '</b>'
            + '<small>' + esc(s.excerpt || 'Page post') + '</small>'
            + '<small><span class="badge ' + esc(s.statusClass) + '">' + esc(s.statusLabel) + '</span>'
            + (s.campaignId ? ' <span class="badge bg-primary-subtle text-primary" title="Planned by the group campaign"><i class="bx bx-target-lock"></i> ' + esc(s.campaign || 'Campaign') + '</span>' : '') + esc(when) + '</small>'
            + words + numbers
            + (s.lastError ? '<div class="err">' + esc(s.lastError) + '</div>' : '')
            + '<div class="acts">' + acts + '</div></div></div>';
    }

    function renderQueue() {
        const all = (S.data.queue || []).filter((q) => q.brandId === S.brand);
        const rows = all.filter((q) => (S.filter === 'open' ? OPEN.includes(q.status) : S.filter === 'done' ? DONE.includes(q.status) : true));
        // keep what is being typed when the list is redrawn
        const typing = {};
        $('#sgQueue [data-share]').each(function () {
            const $t = $(this).find('[data-text]');
            if ($t.length && $t.data('dirty')) typing[$(this).data('share')] = $t.val();
        });
        if (!rows.length) {
            const groups = (S.data.groups || []).filter((g) => g.brandId === S.brand);
            const hint = !groups.length ? 'Add a group above first.'
                : !groups.some((g) => g.membership === 'member') ? 'Group shares are planned once the extension has checked that you are a member of a group.'
                    : S.filter === 'done' ? 'Shares appear here once they are in a group, or waiting for its admins.'
                        : 'A group share is planned when the company has a Facebook Page post from the last 7 days that a joined group has not had yet.';
            $('#sgQueue').html('<div class="text-center py-4"><i class="bx bx-list-check text-secondary" style="font-size: 2.5rem;"></i><p class="text-dark mt-2 mb-1">Nothing here.</p><small class="text-secondary">' + esc(hint) + '</small></div>');
            return;
        }
        $('#sgQueue').html('<div class="sf-rows">' + rows.map(shareRow).join('') + '</div>');
        Object.keys(typing).forEach((id) => { $('#sgQueue [data-share="' + id + '"] [data-text]').val(typing[id]).data('dirty', true); });
    }

    // ---------------- events ----------------
    $('#sgTabs').on('click', '[data-brand]', function () {
        S.brand = Number($(this).data('brand'));
        try { history.replaceState(null, '', location.pathname + '?brand=' + S.brand); } catch (e) { /* the address is a convenience */ }
        render();
    });

    $('#sgFilter').on('click', '[data-filter]', function () {
        $('#sgFilter .st-chip').removeClass('is-on');
        $(this).addClass('is-on');
        S.filter = String($(this).data('filter'));
        renderQueue();
    });

    $('#sgAdd').on('submit', async function (e) {
        e.preventDefault();
        const $btn = $(this).find('[type=submit]');
        const html = $btn.html();
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Adding…');
        try {
            const res = await Studio.api('POST', C.routes.save, { brandId: S.brand, url: field(this, 'url').value.trim(), name: field(this, 'name').value.trim(), notes: field(this, 'notes').value.trim() });
            toastr.success(res.message, 'Added');
            this.reset();
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false).html(html);
        }
    });

    $('#sgGroups').on('click', '[data-gact]', async function () {
        const act = String($(this).data('gact'));
        const id = Number($(this).closest('[data-group]').data('group'));
        const g = (S.data.groups || []).find((x) => x.id === id);
        if (!g) return;
        if (act === 'rank') {
            openRank(g);
            return;
        }
        if (act === 'edit') {
            const f = document.getElementById('sgEditForm');
            field(f, 'id').value = g.id;
            field(f, 'name').value = g.name || '';
            field(f, 'notes').value = g.notes || '';
            $(f).find('[data-edit-url]').text(g.url);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('sgEditModal')).show();
            return;
        }
        if (act === 'delete' && !(await Studio.confirm('Its planned shares are skipped; past shares and their numbers stay.', { title: 'Remove "' + g.title + '" from ' + brandName(g.brandId) + '\'s groups?', ok: 'Remove', danger: true }))) return;
        if (act === 'pause' && !(await Studio.confirm('Nothing is shared to it, and its planned shares are skipped.', { title: 'Pause "' + g.title + '"?', ok: 'Pause' }))) return;
        if (act === 'join' && !(await Studio.confirm('It goes at its next join turn, inside your hours and today\'s limit.', { title: 'Let the extension join "' + g.title + '" with your personal Facebook?', ok: 'Join' }))) return;
        const $b = $(this).prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.action, { id, action: act });
            toastr.success(res.message);
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    // ---------------- the ranking modal and the sort (2026-12-15) ----------------
    $('#sgSort').on('click', '[data-sort]', function () {
        $('#sgSort .st-chip').removeClass('is-on').attr('aria-pressed', 'false');
        $(this).addClass('is-on').attr('aria-pressed', 'true');
        S.sort = String($(this).data('sort'));
        renderGroups();
    });

    function openRank(g) {
        const f = document.getElementById('sgRankForm');
        if (!f || !g.rank) return;
        const r = g.rank;
        field(f, 'id').value = g.id;
        $(f).find('[data-rank-name]').text(g.title);
        $(f).find('[name="rankMode"]').each(function () { this.checked = this.value === r.rankMode; });
        $(f).find('[data-rank-now]').html(standingCell(g, r)
            + '<div class="small text-dark mt-2">' + num(r.live) + ' of ' + num(r.results) + ' result' + (r.results === 1 ? '' : 's') + ' went up'
            + (r.measuredN ? ' · ' + num(r.avg) + ' interactions per live share' : '') + (r.rank ? ' · rank ' + r.rank + ' in ' + esc(brandName(g.brandId)) : '') + '</div>');
        $(f).find('[data-rank-reset]').prop('disabled', false);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('sgRankModal')).show();
    }

    async function rankAction(id, act) {
        const res = await Studio.api('POST', C.routes.action, { id, action: 'rank_' + act });
        toastr.success(res.message);
        await load(true);
    }

    $('#sgRankForm').on('submit', async function (e) {
        e.preventDefault();
        const id = Number(field(this, 'id').value);
        const g = (S.data.groups || []).find((x) => x.id === id);
        const picked = $(this).find('[name="rankMode"]:checked').val();
        if (!g || !picked || picked === (g.rank || {}).rankMode) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('sgRankModal')).hide();
            return;
        }
        if (picked === 'never' && !(await Studio.confirm('Its planned shares are skipped. It stays on the list with its numbers, and you can change this back any time.', { title: 'Never share to "' + g.title + '"?', ok: 'Never share', danger: true }))) return;
        const $btn = $(this).find('[type=submit]').prop('disabled', true);
        try {
            await rankAction(id, picked);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('sgRankModal')).hide();
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false);
        }
    });

    $('#sgRankForm').on('click', '[data-rank-reset]', async function () {
        const f = document.getElementById('sgRankForm');
        const id = Number(field(f, 'id').value);
        const g = (S.data.groups || []).find((x) => x.id === id);
        if (!g) return;
        if (!(await Studio.confirm('Its earlier shares stop counting, a rest ends, and it is tested again from a fair start. The shares themselves and their numbers stay.', { title: 'Reset the score of "' + g.title + '"?', ok: 'Reset the score', danger: true }))) return;
        const $b = $(this).prop('disabled', true);
        try {
            await rankAction(id, 'reset');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('sgRankModal')).hide();
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#sgTermAdd').on('submit', async function (e) {
        e.preventDefault();
        const input = field(this, 'term');
        const term = input.value.trim();
        if (!term) return;
        const $btn = $(this).find('[type=submit]').prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.terms, { brandId: S.brand, term });
            toastr.success(res.message, 'Added');
            input.value = '';
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false);
        }
    });

    $('#sgTerms').on('click', '[data-tact]', async function () {
        const act = String($(this).data('tact'));
        const id = Number($(this).closest('[data-term]').data('term'));
        const t = ((S.data.join || {}).terms || []).find((x) => x.id === id);
        if (act === 'delete' && !(await Studio.confirm('The groups they found stay on the list.', { title: 'Remove the search words "' + (t ? t.term : '') + '"?', ok: 'Remove', danger: true }))) return;
        $(this).prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.terms, { id, action: act });
            toastr.success(res.message);
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $(this).prop('disabled', false);
        }
    });

    $('#sgJoinSettings').on('submit', async function (e) {
        e.preventDefault();
        const f = this;
        const $btn = $(f).find('[type=submit]');
        const html = $btn.html();
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving…');
        try {
            const res = await Studio.api('POST', C.routes.joinSettings, {
                joinEnabled: field(f, 'joinEnabled').checked ? 1 : 0,
                joinAnswer: field(f, 'joinAnswer').checked ? 1 : 0,
                joinDailyMax: Number(field(f, 'joinDailyMax').value),
                joinSearchesPerDay: Number(field(f, 'joinSearchesPerDay').value),
                joinGapMin: Number(field(f, 'joinGapMin').value),
                joinGapMax: Number(field(f, 'joinGapMax').value),
                joinMinMembers: Number(field(f, 'joinMinMembers').value),
                joinMaxMembers: field(f, 'joinMaxMembers').value.trim() === '' ? '' : Number(field(f, 'joinMaxMembers').value),
                joinPrivacy: field(f, 'joinPrivacy').value,
                joinMinPostsWeek: Number(field(f, 'joinMinPostsWeek').value),
                joinSkipWords: field(f, 'joinSkipWords').value.trim(),
                joinAbout: field(f, 'joinAbout').value.trim(),
            });
            toastr.success(res.message, 'Saved');
            if (res.data && Array.isArray(res.data.skipWords)) field(f, 'joinSkipWords').value = res.data.skipWords.join(', ');
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false).html(html);
        }
    });
    $('#sgJoinDaily').on('input', function () {
        $(this).toggleClass('is-warn', Number(this.value) > 3);
    }).trigger('input');

    $('#sgEditForm').on('submit', async function (e) {
        e.preventDefault();
        const $btn = $(this).find('[type=submit]').prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.save, { id: Number(field(this, 'id').value), name: field(this, 'name').value.trim(), notes: field(this, 'notes').value.trim() });
            toastr.success(res.message);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('sgEditModal')).hide();
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false);
        }
    });

    $('#sgQueue').on('input', '[data-text]', function () { $(this).data('dirty', true); });
    $('#sgQueue').on('click', '[data-sact]', async function () {
        const $row = $(this).closest('[data-share]');
        const act = String($(this).data('sact'));
        const body = { id: Number($row.data('share')), action: act };
        const $text = $row.find('[data-text]');
        if ($text.length) body.text = $text.val();
        if (act === 'skip' && !(await Studio.confirm('It will not be shared.', { title: 'Skip this group share?', ok: 'Skip it', danger: true }))) return;
        const $b = $row.find('button').prop('disabled', true);
        if (act === 'rewrite') $(this).html('<i class="bx bx-loader-alt bx-spin"></i> Writing…');
        try {
            const res = await Studio.api('POST', C.routes.share, body);
            toastr.success(res.message);
            $text.data('dirty', false);
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
            if (act === 'rewrite') $(this).html('<i class="bx bx-bot"></i> Write again');
        }
    });

    $('#sgSettings').on('submit', async function (e) {
        e.preventDefault();
        const f = this;
        const $btn = $(f).find('[type=submit]');
        const html = $btn.html();
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving…');
        try {
            const res = await Studio.api('POST', C.routes.settings, {
                groupsEnabled: field(f, 'groupsEnabled').checked ? 1 : 0,
                groupsReviewFirst: field(f, 'groupsReviewFirst').checked ? 1 : 0,
                groupsLink: field(f, 'groupsLink').checked ? 1 : 0,
                groupsDailyMax: Number(field(f, 'groupsDailyMax').value),
                groupsGapDays: Number(field(f, 'groupsGapDays').value),
                groupsMinGapMinutes: Number(field(f, 'groupsMinGapMinutes').value),
                metricsDays: field(f, 'metricsDays').value.trim(),
                ...(field(f, 'groupsExplorePct') ? { groupsExplorePct: field(f, 'groupsExplorePct').value.trim() === '' ? '' : Number(field(f, 'groupsExplorePct').value) } : {}),
            });
            toastr.success(res.message, 'Saved');
            if (res.data && res.data.metricsDays) field(f, 'metricsDays').value = res.data.metricsDays.join(',');
            if (res.data && res.data.explorePct !== undefined) {
                if (field(f, 'groupsExplorePct')) field(f, 'groupsExplorePct').value = res.data.explorePct;
                $('[data-explore-pct]').text(res.data.explorePct);
            }
            await load(true);
        } catch (x) {
            toastr.error(x.message, 'Error!');
        } finally {
            $btn.prop('disabled', false).html(html);
        }
    });
    $('#sgDaily').on('input', function () {
        $(this).toggleClass('is-warn', Number(this.value) > 3);
    }).trigger('input');

    load();
    // live: every 30 s, but never while words are typed or a box is open
    setInterval(() => {
        if (document.hidden || $('#sgQueue textarea:focus, #sgAdd input:focus, #sgTermAdd input:focus').length || $('#sgEditModal, #sgRankModal').hasClass('show')) return;
        if ($('#sgQueue [data-text]').filter(function () { return $(this).data('dirty'); }).length) return;
        load(true);
    }, 30000);
})(jQuery);
