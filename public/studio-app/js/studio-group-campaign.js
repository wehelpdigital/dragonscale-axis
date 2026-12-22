/*
 * DS AXIS Studio: Group campaign (/studio-group-campaign), 2026-12-16.
 *
 * One company's Facebook Page posts shared more often into a few of its groups
 * (StudioGroupCampaigns). The campaigns on the left; the one picked on the
 * right: start, pause, resume, end, edit, copy, remove; its numbers; its groups
 * (and why one is left out); its posts; its shares with their words (approve,
 * share now, save, write again, skip, through the FB Groups page's route).
 * The editor (a modal): the company, the groups (the best N by their results,
 * or ticked), the posts (the newest of the last N days, or picked in order),
 * shares a day, days before the same group again, an end day, a note for the
 * AI. While a campaign is running or paused the regular group sharing is off.
 * Data: window.STUDIO_GROUP_CAMPAIGN and GET routes.data (?id), refreshed every
 * 30 s (not while words are being edited or the editor is open).
 * (2026-12-23) Its results: the result tiles, the Results card with charts, and every
 * number opening what is behind it (the comments, who reacted, each share's numbers):
 * studio-group-campaign-report.js (window.StudioGcReport). The charts are kept as they
 * are when a refresh brings the same results.
 */
(function ($) {
    'use strict';

    const C = window.STUDIO_GROUP_CAMPAIGN;
    if (!C || !C.installed || !window.Studio) return;
    const esc = Studio.esc;
    const L = C.limits || {};
    const S = { id: Number(C.picked) || 0, data: null, loading: false, filter: 'open', opts: null, optsBrand: 0, ticks: [], picks: [], editing: null, start: false, reportSig: '' };
    const R = window.StudioGcReport || null;
    const num = (n) => (n === null || n === undefined || n === '' ? '–' : Number(n).toLocaleString());
    const plural = (n, one, many) => num(n) + ' ' + (Number(n) === 1 ? one : (many || one + 's'));
    const OPEN = ['writing', 'review', 'ready', 'sharing', 'unsure', 'failed'];
    const DONE = ['pending', 'published', 'declined'];
    const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    const form = () => document.getElementById('gcForm');
    const field = (name) => form().querySelector('[name="' + name + '"]');
    const modal = () => bootstrap.Modal.getOrCreateInstance(document.getElementById('gcModal'));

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
                if (!S.data) $('#gcList').html('<span class="small text-danger">' + esc(e.message) + '</span>');
            })
            .finally(() => { S.loading = false; });
    }

    function render() {
        renderAgent();
        renderList();
        renderDetail();
    }

    // ---------------- the extension, today ----------------
    function renderAgent() {
        const a = S.data.agent || {};
        const st = S.data.settings || {};
        const t = S.data.today || {};
        const on = (S.data.campaigns || []).find((c) => c.status === 'running' || c.status === 'paused');
        let h;
        if (!a.paired) h = '<span class="badge bg-light text-dark">Extension not set up</span> <a href="' + esc(C.routes.shareSettings) + '">Set it up</a>';
        else if (a.online) h = '<span class="badge bg-success"><i class="bx bx-wifi"></i> Extension online</span>';
        else h = '<span class="badge bg-warning text-dark"><i class="bx bx-wifi-off"></i> Extension offline</span> <span class="text-secondary">' + (a.seen ? 'last seen ' + esc(a.seen) : 'never seen') + '</span>';
        if (a.paired && a.canGroups === false) h += ' <span class="badge bg-danger">Extension ' + esc(a.version) + ' is too old for groups</span>';
        h += on
            ? ' <span class="badge bg-dark" title="While a campaign is on, the FB Groups page shares nothing on its own"><i class="bx bx-block"></i> Regular group sharing: off (campaign on)</span>'
            : ' <span class="badge ' + (st.regularSwitch ? 'bg-light text-dark' : 'bg-light text-secondary') + '"><i class="bx bx-group"></i> Regular group sharing: ' + (st.regularSwitch ? 'on' : 'switched off') + '</span>';
        $('#gcAgent').html(h);
        $('#gcToday').html('Today: <b class="text-dark">' + num(t.shared) + '</b> of ' + num(t.max) + ' group shares · ' + num(t.planned) + ' planned'
            + ' · hours ' + esc(st.dayStart) + '–' + esc(st.dayEnd));
        $('[data-hours]').text((st.dayStart || '08:00') + '–' + (st.dayEnd || '21:00'));
    }

    // ---------------- the list ----------------
    function renderList() {
        const rows = S.data.campaigns || [];
        if (!rows.length) {
            $('#gcList').html('<div class="text-center py-3"><i class="bx bx-target-lock text-secondary" style="font-size: 2.2rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">No campaigns yet.</p><small class="text-secondary d-block mb-2">Make one to focus a company\'s posts on its most active groups.</small>'
                + '<button type="button" class="btn btn-sm btn-primary" data-new><i class="bx bx-plus me-1"></i>New campaign</button></div>');
            return;
        }
        $('#gcList').html('<div class="gc-list" role="list">' + rows.map((c) => {
            const s = c.stats || {};
            const bits = [plural(s.shared, 'shared', 'shared')];
            if (s.published) bits.push(num(s.published) + ' in groups');
            if (s.planned) bits.push(num(s.planned) + ' planned');
            return '<button type="button" role="listitem" class="gc-item' + (c.id === S.id ? ' is-on' : '') + '" data-pick="' + c.id + '"' + (c.id === S.id ? ' aria-current="true"' : '') + '>'
                + '<span class="d-flex align-items-start gap-2"><b class="text-dark flex-grow-1">' + esc(c.name) + '</b><span class="badge ' + esc(c.statusClass) + '">' + esc(c.statusLabel) + '</span></span>'
                + '<small class="text-secondary d-block">' + esc(c.brandName) + (c.endsText && c.status !== 'ended' ? ' · ends ' + esc(c.endsText) : '') + (c.endedText && c.status === 'ended' ? ' · ended ' + esc(c.endedText) : '') + '</small>'
                + '<small class="text-dark d-block">' + esc(bits.join(' · ')) + '</small></button>';
        }).join('') + '</div>');
    }

    // ---------------- the campaign ----------------
    function planText(d) {
        const g = d.groupMode === 'pick' ? plural(d.groupIds.length, 'group') + ' you picked' : 'the best ' + plural(d.autoCount, 'group') + ' by their results';
        const p = d.postMode === 'pick' ? plural(d.targetIds.length, 'Page post') + ' you picked' : 'the Page posts of the last ' + plural(d.postDays, 'day');
        return 'Shares ' + p + ' into ' + g + ': up to ' + plural(d.dailyMax, 'share') + ' a day, the same group again after ' + plural(d.gapDays, 'day')
            + (d.endsText ? ', until ' + d.endsText : '') + '.';
    }

    function kpi(icon, value, label, sub) {
        return '<div class="card sa-kpi mb-0"><div class="card-body"><div class="ic"><i class="bx ' + icon + '"></i></div><div>'
            + '<b class="text-dark">' + value + '</b><small class="text-dark">' + esc(label) + '</small>' + (sub ? '<span class="sub text-secondary">' + esc(sub) + '</span>' : '') + '</div></div></div>';
    }

    function buttons(d) {
        const b = (act, label, cls, icon) => '<button type="button" class="btn btn-sm ' + cls + '" data-cact="' + act + '"><i class="bx ' + icon + ' me-1"></i>' + label + '</button>';
        const edit = '<button type="button" class="btn btn-sm btn-light" data-edit><i class="bx bx-edit-alt me-1"></i>Edit</button>';
        switch (d.status) {
            case 'draft': return b('start', 'Start', 'btn-primary', 'bx-play') + edit + b('copy', 'Copy', 'btn-light', 'bx-copy') + b('delete', 'Remove', 'btn-light text-danger', 'bx-trash');
            case 'running': return b('pause', 'Pause', 'btn-warning', 'bx-pause') + edit + b('end', 'End', 'btn-light text-danger', 'bx-stop-circle') + b('copy', 'Copy', 'btn-light', 'bx-copy');
            case 'paused': return b('resume', 'Resume', 'btn-primary', 'bx-play') + edit + b('end', 'End', 'btn-light text-danger', 'bx-stop-circle') + b('copy', 'Copy', 'btn-light', 'bx-copy');
            default: return b('copy', 'Copy to run again', 'btn-primary', 'bx-copy') + b('delete', 'Remove', 'btn-light text-danger', 'bx-trash');
        }
    }

    function warnings(d) {
        const a = S.data.agent || {};
        const out = [];
        if (d.error) out.push(['danger', d.error]);
        if (d.status === 'running' && !a.paired) out.push(['warning', 'The Sharer extension is not set up yet (Studio > Settings): nothing is shared until it is.']);
        if (d.status === 'running' && a.paired && !a.online) out.push(['warning', 'The extension has not checked in lately: open Chrome, signed in to Facebook, for the shares to go out.']);
        if (d.status !== 'ended' && !(d.groups || []).some((g) => g.in)) out.push(['warning', 'None of its groups can take a share now (see why below). Nothing is shared until one can.']);
        if (d.status !== 'ended' && !(d.posts || []).length) out.push(['warning', d.postMode === 'pick' ? 'None of the picked posts can be shared (removed or no longer on the Page). Edit it to pick others.' : 'The company has no Facebook Page posts from the last ' + plural(d.postDays, 'day') + '. Nothing is shared until one goes up.']);
        else if (d.status !== 'ended' && (d.groups || []).length && (d.groups || []).filter((g) => g.in).every((g) => !g.postsLeft)) out.push(['info', 'Every group has had every post. They wait for a new Page post' + (d.postMode === 'pick' ? ' (pick more posts to keep going).' : '.')]);
        if (d.status === 'paused') out.push(['info', 'Paused: nothing is shared, and the regular group sharing stays off until you end it.']);
        return out.map((w) => '<div class="alert alert-' + w[0] + ' text-dark py-2 small mb-2"><i class="bx bx-info-circle me-1"></i>' + esc(w[1]) + '</div>').join('');
    }

    function renderDetail() {
        const d = S.data.current;
        if (!d) {
            if (R) R.drop();
            S.reportSig = '';
            $('#gcDetail').html('<div class="card"><div class="card-body text-center py-5"><i class="bx bx-target-lock text-secondary" style="font-size: 3rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">Pick a campaign, or make a new one.</p>'
                + '<small class="text-secondary d-block mb-3">A campaign shares one company\'s Page posts into a few groups, more often than the regular group sharing.</small>'
                + '<button type="button" class="btn btn-primary" data-new><i class="bx bx-plus me-1"></i>New campaign</button></div></div>');
            return;
        }
        const s = d.stats || {};
        const dates = [];
        if (d.startedText) dates.push('started ' + d.startedText);
        if (d.pausedText && d.status === 'paused') dates.push('paused ' + d.pausedText);
        if (d.endedText) dates.push('ended ' + d.endedText);
        else if (d.endsText) dates.push('ends ' + d.endsText);
        if (!dates.length) dates.push('made ' + d.createdText);
        let h = '<div class="card"><div class="card-body">'
            + '<div class="d-flex flex-wrap align-items-start gap-2 mb-2"><div class="flex-grow-1 min-w-0">'
            + '<h4 class="text-dark mb-1 gc-title">' + esc(d.name) + ' <span class="badge ' + esc(d.statusClass) + ' align-middle">' + esc(d.statusLabel) + '</span></h4>'
            + '<small class="text-secondary">' + esc(d.brandName) + ' · ' + esc(dates.join(' · ')) + '</small></div>'
            + '<div class="d-flex flex-wrap gap-2">' + buttons(d) + '</div></div>'
            + '<p class="text-dark small mb-2"><i class="bx bx-info-circle text-primary me-1"></i>' + esc(planText(d)) + '</p>'
            + (d.brief ? '<p class="small text-secondary mb-2"><i class="bx bx-bot me-1"></i>Note for the AI: <span class="text-dark">' + esc(d.brief) + '</span></p>' : '')
            + warnings(d)
            + '</div></div>';
        h += '<div class="sa-kpis gc-kpis">'
            + kpi('bx-share-alt', num(s.shared), 'Shared', s.planned ? num(s.planned) + ' planned' + (s.review ? ' · ' + num(s.review) + ' waiting for your OK' : '') : (s.groups ? 'into ' + plural(s.groups, 'group') : ''))
            + kpi('bx-check-circle', num(s.published), 'In the groups', s.declined ? num(s.declined) + ' declined by admins' : '')
            + kpi('bx-time', num(s.pending), 'Waiting for admins', s.failed ? num(s.failed) + ' failed or unsure' : '')
            + (R ? R.tiles(d) : '')
            + '</div>';
        h += '<div id="gcReportSlot"></div>' + groupsCard(d) + postsCard(d) + queueCard(d);
        // keep what is being typed when the page is redrawn
        const typing = {};
        $('#gcQueue [data-share]').each(function () {
            const $t = $(this).find('[data-text]');
            if ($t.length && $t.data('dirty')) typing[$(this).data('share')] = $t.val();
        });
        // the Results charts stay as they are when the same results come again (no redraw every 30 s)
        const sig = R && d.report ? d.id + '|' + JSON.stringify(d.report) + '|' + ((S.data.agent || {}).version || '') : '';
        const $keep = sig && sig === S.reportSig ? $('#gcReport').detach() : null;
        if (!$keep && R) R.drop();
        $('#gcDetail').html(h);
        Object.keys(typing).forEach((id) => { $('#gcQueue [data-share="' + id + '"] [data-text]').val(typing[id]).data('dirty', true); });
        if ($keep && $keep.length) {
            $('#gcReportSlot').replaceWith($keep);
        } else if (R && d.report) {
            $('#gcReportSlot').replaceWith(R.card(d, S.data.agent || {}));
            R.draw(d);
            S.reportSig = sig;
        } else {
            $('#gcReportSlot').remove();
            S.reportSig = '';
        }
    }

    /** "3 reactions · 2 comments" of a group or post, from the campaign's report. */
    function breakdown(rows) {
        const out = {};
        (rows || []).forEach((r) => {
            const parts = [r.reactions ? plural(r.reactions, 'reaction') : '', r.comments ? plural(r.comments, 'comment') : '', r.reshares ? plural(r.reshares, 'reshare') : ''].filter(Boolean);
            if (parts.length) out[r.id] = parts.join(' · ');
        });
        return out;
    }

    function groupsCard(d) {
        const rows = d.groups || [];
        const byGroup = breakdown(d.report && d.report.groups);
        const inN = rows.filter((g) => g.in).length;
        let body;
        if (!rows.length) {
            body = '<div class="text-center py-3"><p class="text-dark mb-1">No groups can take a share now.</p><small class="text-secondary">'
                + (d.groupMode === 'auto' ? 'A group counts once your Facebook is a member and it is not paused, rested or set to "never". See the FB Groups page.' : 'Edit the campaign to tick its groups.') + '</small></div>';
        } else {
            body = '<div class="table-responsive"><table class="table table-sm align-middle mb-0 gc-table"><thead><tr>'
                + '<th class="text-dark">Group</th><th class="text-dark">Standing</th><th class="text-dark">Shared here</th><th class="text-dark">Interactions</th><th class="text-dark">Posts left</th><th class="text-dark">Last · next</th>'
                + '</tr></thead><tbody>' + rows.map((g) => {
                    const r = g.rank || {};
                    const shared = g.shared
                        ? '<b class="text-dark">' + num(g.shared) + '</b><div class="small text-secondary">' + [g.published ? num(g.published) + ' in' : '', g.pending ? num(g.pending) + ' waiting' : '', g.declined ? num(g.declined) + ' declined' : ''].filter(Boolean).join(' · ') + '</div>'
                        : '<span class="text-secondary small">Not yet</span>';
                    return '<tr class="' + (g.in ? '' : 'gc-out') + '">'
                        + '<td class="gc-name">' + (r.rank ? '<span class="gc-rank" title="Rank ' + r.rank + '">' + r.rank + '</span> ' : '')
                        + (g.url ? '<a class="text-dark fw-semibold" href="' + esc(g.url) + '" target="_blank" rel="noopener">' + esc(g.name) + '</a>' : '<b class="text-dark">' + esc(g.name) + '</b>')
                        + '<div class="small text-secondary">' + (g.members ? num(g.members) + ' members' : '') + (g.needsApproval ? (g.members ? ' · ' : '') + 'admins approve posts' : '') + '</div>'
                        + (g.in ? '' : '<div class="small text-danger"><i class="bx bx-block"></i> Left out: ' + esc(g.why) + '</div>') + '</td>'
                        + '<td>' + (r.standingLabel ? '<span class="badge ' + esc(r.standingClass) + '"><i class="bx ' + esc(r.standingIcon) + ' me-1"></i>' + esc(r.standingLabel) + '</span>' : '')
                        + (r.rankMode === 'always' ? ' <span class="badge bg-primary"><i class="bx bx-pin me-1"></i>Always</span>' : '')
                        + (r.score !== null && r.score !== undefined ? '<div class="small text-secondary">Score <b class="text-dark">' + esc(r.score) + '</b></div>' : '') + '</td>'
                        + '<td>' + shared + '</td>'
                        + '<td>' + (g.interactions === null ? '<span class="text-secondary small">No numbers yet</span>'
                            : '<button type="button" class="btn btn-link p-0 gc-num-link" data-who="interactions" data-group="' + g.id + '" title="The comments, who reacted and each share\'s numbers">' + num(g.interactions) + ' <i class="bx bx-chevron-right"></i></button>'
                            + (byGroup[g.id] ? '<div class="small text-secondary">' + esc(byGroup[g.id]) + '</div>' : '')) + '</td>'
                        + '<td>' + (g.in ? (g.postsLeft ? '<b class="text-dark">' + num(g.postsLeft) + '</b>' : '<span class="small text-secondary" title="Every post is shared or planned here; it waits for a new one">None left</span>') : '<span class="text-secondary">–</span>') + '</td>'
                        + '<td class="small"><span class="text-dark">' + (g.lastSharedAt ? esc(g.lastSharedAt) : 'Never') + '</span>'
                        + (g.nextAt ? '<div class="text-secondary">next ' + esc(g.nextAt) + '</div>' : '') + '</td></tr>';
                }).join('') + '</tbody></table></div>';
        }
        return '<div class="card"><div class="card-body"><div class="st-bar mb-2"><h5 class="card-title text-dark mb-0"><i class="bx bx-group me-1"></i>Groups</h5>'
            + '<small class="text-secondary push">' + (d.groupMode === 'auto' ? 'The best ' + plural(d.autoCount, 'group') + ' today (picked again each day)' : num(inN) + ' of ' + plural(rows.length, 'ticked group') + ' can take a share now') + ' · the one shared longest ago goes first</small></div>'
            + body + '</div></div>';
    }

    function postsCard(d) {
        const rows = d.posts || [];
        const byPost = breakdown(d.report && d.report.posts);
        const body = rows.length
            ? '<div class="sf-rows">' + rows.map((p, i) => '<div class="sf-row"><div class="pic">' + (p.thumb ? '<img src="' + esc(p.thumb) + '" alt="" loading="lazy">' : '<i class="bx bxl-facebook"></i>') + '</div><div class="txt">'
                + '<b title="' + esc(p.excerpt) + '">' + (d.postMode === 'pick' ? '<span class="gc-order">' + (i + 1) + '</span> ' : '') + esc(p.excerpt || 'Page post') + '</b>'
                + '<small>Posted ' + esc(p.publishedAt) + '</small>'
                + '<small class="text-dark">' + (p.shared ? 'Shared to ' + plural(p.shared, 'group') + (p.published ? ' · ' + num(p.published) + ' in' : '') : 'Not shared to a group yet') + '</small>'
                + (byPost[p.id] ? '<small><button type="button" class="btn btn-link p-0 gc-num-link small" data-who="interactions" data-target="' + p.id + '"><i class="bx bx-like"></i> ' + esc(byPost[p.id]) + ' <i class="bx bx-chevron-right"></i></button></small>' : '')
                + '<div class="acts"><a class="btn btn-sm btn-light" href="' + esc(p.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i> Page post</a></div></div></div>').join('') + '</div>'
            : '<div class="text-center py-3"><p class="text-dark mb-1">No posts to share yet.</p><small class="text-secondary">'
                + (d.postMode === 'pick' ? 'Edit the campaign to pick its posts.' : 'Its Facebook Page posts from the last ' + plural(d.postDays, 'day') + ' show here.') + '</small></div>';
        return '<div class="card"><div class="card-body"><div class="st-bar mb-2"><h5 class="card-title text-dark mb-0"><i class="bx bxl-facebook-square me-1"></i>Posts</h5>'
            + '<small class="text-secondary push">' + (d.postMode === 'pick' ? 'In the order you picked them' : 'Newest first') + ' · each group gets each post once</small></div>' + body + '</div></div>';
    }

    // ---------------- the shares ----------------
    function shareRow(s) {
        const btn = (act, label, cls, icon) => '<button type="button" class="btn btn-sm ' + cls + '" data-sact="' + act + '"><i class="bx ' + icon + '"></i> ' + label + '</button>';
        let acts = '';
        if (s.status === 'review') acts = btn('approve', 'Approve', 'btn-primary', 'bx-check') + btn('now', 'Share now', 'btn-light', 'bx-send') + btn('rewrite', 'Write again', 'btn-light', 'bx-bot') + btn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        else if (s.status === 'ready') acts = btn('save', 'Save words', 'btn-light', 'bx-save') + btn('now', 'Share now', 'btn-light', 'bx-send') + btn('rewrite', 'Write again', 'btn-light', 'bx-bot') + btn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        else if (s.status === 'failed' || s.status === 'unsure') acts = btn('approve', 'Share again', 'btn-primary', 'bx-revision') + btn('done', 'It is in the group', 'btn-light', 'bx-check') + btn('skip', 'Skip', 'btn-light text-danger', 'bx-x');
        else if (s.status === 'skipped') acts = btn('approve', 'Share after all', 'btn-light', 'bx-undo');
        else if (s.canRead && !s.readAsked) acts = btn('read', 'Read again', 'btn-light', 'bx-refresh');
        if (s.postUrl) acts += '<a class="btn btn-sm btn-light" href="' + esc(s.postUrl) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i> Page post</a>';
        if (s.permalink) acts += '<a class="btn btn-sm btn-light" href="' + esc(s.permalink) + '" target="_blank" rel="noopener"><i class="bx bx-link-external"></i> In the group</a>';
        let when = '';
        if (['writing', 'review', 'ready'].includes(s.status) && s.dueAt) when = ' · around ' + s.dueAt;
        else if (s.sharedAt) when = ' · shared ' + s.sharedAt;
        const m = s.metrics || {};
        const has = ['reactions', 'comments', 'shares', 'views'].some((k) => m[k] !== null && m[k] !== undefined);
        const numbers = has ? '<div class="mt"><button type="button" class="btn btn-link p-0 gc-num-link text-dark" data-who="interactions" data-share-who="' + s.id + '" title="Its comments and who reacted">'
            + '<i class="bx bx-heart"></i> ' + num(m.reactions) + ' · <i class="bx bx-comment"></i> ' + num(m.comments) + ' · <i class="bx bx-share"></i> ' + num(m.shares)
            + (m.views !== null && m.views !== undefined ? ' · <i class="bx bx-show"></i> ' + num(m.views) : '') + ' <i class="bx bx-chevron-right"></i></button>'
            + (s.metricsAt ? ' <span class="text-secondary small">(' + esc(s.metricsAt) + ')</span>' : '')
            + (s.readAsked ? ' <span class="badge bg-info text-white">Waiting to be read again</span>' : '') + '</div>' : (s.readAsked ? '<div class="mt"><span class="badge bg-info text-white">Waiting to be read</span></div>' : '');
        let words = '';
        if (s.editable) words = '<textarea class="form-control" rows="4" maxlength="2000" data-text placeholder="What you say in the group when sharing it">' + esc(s.text) + '</textarea>';
        else if (s.text) words = '<div class="mt text-dark gc-words">“' + esc(s.text) + '”</div>';
        else if (s.status === 'writing') words = '<div class="mt"><i class="bx bx-loader-alt bx-spin"></i> The AI is writing the words…</div>';
        return '<div class="sf-row" data-share="' + s.id + '"><div class="pic"><i class="bx bx-group"></i></div><div class="txt">'
            + '<b title="' + esc(s.excerpt) + '">' + esc(s.groupName) + '</b>'
            + '<small>' + esc(s.excerpt || 'Page post') + '</small>'
            + '<small><span class="badge ' + esc(s.statusClass) + '">' + esc(s.statusLabel) + '</span>' + esc(when) + '</small>'
            + words + numbers
            + (s.lastError ? '<div class="err">' + esc(s.lastError) + '</div>' : '')
            + '<div class="acts">' + acts + '</div></div></div>';
    }

    function queueCard(d) {
        const all = d.queue || [];
        const rows = all.filter((q) => (S.filter === 'open' ? OPEN.includes(q.status) : S.filter === 'done' ? DONE.includes(q.status) : true));
        const chip = (k, label) => '<button type="button" class="st-chip' + (S.filter === k ? ' is-on' : '') + '" data-filter="' + k + '" aria-pressed="' + (S.filter === k) + '">' + label + '</button>';
        let body;
        if (!rows.length) {
            const hint = d.status === 'draft' ? 'Shares are planned once you start it.'
                : d.status === 'ended' ? 'It has ended.'
                    : S.filter === 'done' ? 'Shares show here once they are in a group, or waiting for its admins.'
                        : d.status === 'paused' ? 'Paused: resume it to plan its next shares.'
                            : 'The next shares are planned within today\'s limit and your sharing hours, or tomorrow.';
            body = '<div class="text-center py-4"><i class="bx bx-list-check text-secondary" style="font-size: 2.5rem;"></i><p class="text-dark mt-2 mb-1">Nothing here.</p><small class="text-secondary">' + esc(hint) + '</small></div>';
        } else {
            body = '<div class="sf-rows">' + rows.map(shareRow).join('') + '</div>';
        }
        return '<div class="card"><div class="card-body"><div class="st-bar mb-2"><h5 class="card-title text-dark mb-0"><i class="bx bx-list-check me-1"></i>Shares</h5>'
            + '<div class="st-chips push" role="group" aria-label="Which shares">' + chip('open', 'To do') + chip('done', 'Shared') + chip('all', 'All') + '</div></div>'
            + '<div id="gcQueue">' + body + '</div></div></div>';
    }

    // ---------------- the editor ----------------
    function setMode(name, value) {
        $(form()).find('[name="' + name + '"]').each(function () {
            this.checked = this.value === value;
            $(this).closest('.st-chip').toggleClass('is-on', this.checked);
        });
        const attr = name === 'groupMode' ? 'data-when-group' : 'data-when-post';
        $(form()).find('[' + attr + ']').each(function () { $(this).toggle($(this).attr(attr) === value); });
        paceText();
    }

    const modeOf = (name) => ($(form()).find('[name="' + name + '"]:checked').val() || '');

    function openEditor(d) {
        const f = form();
        f.reset();
        S.editing = d || null;
        field('id').value = d ? d.id : '';
        field('name').value = d ? d.name : '';
        const brand = d ? d.brandId : (S.data && S.data.current ? S.data.current.brandId : ((C.brands || [])[0] || {}).id);
        field('brandId').value = brand;
        const locked = !!(d && d.status !== 'draft');
        field('brandId').disabled = locked;
        $(f).find('[data-brand-locked]').toggleClass('d-none', !locked);
        field('autoCount').value = d ? d.autoCount : L.autoDefault;
        field('postDays').value = d ? d.postDays : L.postDaysDefault;
        field('dailyMax').value = d ? d.dailyMax : L.dailyDefault;
        field('gapDays').value = d ? d.gapDays : L.gapDefault;
        field('endsOn').value = d && d.endsOn ? d.endsOn : '';
        field('brief').value = d ? d.brief : '';
        S.ticks = d ? d.groupIds.slice() : [];
        S.picks = d ? d.targetIds.slice() : [];
        setMode('groupMode', d ? d.groupMode : 'auto');
        setMode('postMode', d ? d.postMode : 'newest');
        $(f).find('[data-title]').text(d ? 'Edit "' + d.name + '"' : 'New group campaign');
        const $go = $(f).find('[data-save="1"]');
        $go.toggle(!d || d.status === 'draft' || d.status === 'paused').find('span').text(d && d.status === 'paused' ? 'Save & resume' : 'Save & start');
        $(f).find('[data-start-note]').toggle(!d || d.status === 'draft');
        $('#gcGroupFilter, #gcPostFilter').val('');
        $(f).find('[data-brief-count]').text(field('brief').value.length);
        dailyHint();
        gapHint();
        modal().show();
        loadOptions(Number(brand));
    }

    function loadOptions(brandId) {
        S.optsBrand = brandId;
        S.opts = null;
        $('#gcGroupPick, #gcPostPick, #gcAutoPreview').html('<span class="small text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading…</span>');
        return Studio.get(C.routes.options, { brandId })
            .then((res) => {
                if (S.optsBrand !== brandId) return; // another company was picked meanwhile
                S.opts = res.data;
                // keep only what this company has (a draft moved to another company)
                const gids = (S.opts.groups || []).map((g) => g.id);
                S.ticks = S.ticks.filter((id) => gids.includes(id));
                renderPicks();
            })
            .catch((e) => {
                $('#gcGroupPick, #gcPostPick, #gcAutoPreview').html('<span class="small text-danger">' + esc(e.message) + '</span>');
            });
    }

    function renderPicks() {
        renderGroupPick();
        renderPostPick();
        renderAutoPreview();
        paceText();
    }

    function standing(r) {
        if (!r || !r.standingLabel) return '';
        return '<span class="badge ' + esc(r.standingClass) + '"><i class="bx ' + esc(r.standingIcon) + ' me-1"></i>' + esc(r.standingLabel) + '</span>'
            + (r.rankMode === 'always' ? ' <span class="badge bg-primary"><i class="bx bx-pin"></i> Always</span>' : '');
    }

    function renderAutoPreview() {
        if (!S.opts) return;
        const n = Math.max(1, Math.min(L.autoMax || 30, Number(field('autoCount').value) || 1));
        const ok = (S.opts.groups || []).filter((g) => !g.blocked);
        const top = ok.slice(0, n);
        const out = (S.opts.groups || []).length - ok.length;
        const below = ok.length - top.length;
        if (!top.length) {
            $('#gcAutoPreview').html('<div class="alert alert-warning text-dark small py-2 mb-0">None of this company\'s groups can take a share now'
                + ((S.opts.groups || []).length ? ' (not joined, paused, rested or set to "never").' : ': add groups on the FB Groups page first.') + '</div>');
            return;
        }
        $('#gcAutoPreview').html('<div class="small text-dark mb-1">Today that is' + (top.length < n ? ' (only ' + plural(top.length, 'group') + ' can take a share now)' : '') + ':</div>'
            + '<ol class="gc-top mb-0">' + top.map((g) => '<li><span class="text-dark">' + esc(g.name) + '</span> ' + standing(g.rank) + '</li>').join('') + '</ol>'
            + ((below || out) ? '<small class="text-secondary">' + [below ? plural(below, 'more group') + ' below the best ' + num(n) : '', out ? num(out) + ' cannot take a share now (paused, not joined, rested or "never")' : ''].filter(Boolean).join('; ') + '.</small>' : ''));
    }

    function renderGroupPick() {
        if (!S.opts) return;
        const q = String($('#gcGroupFilter').val() || '').trim().toLowerCase();
        const rows = (S.opts.groups || []).filter((g) => !q || String(g.name).toLowerCase().includes(q));
        $(form()).find('[data-group-count]').text(S.ticks.length);
        if (!(S.opts.groups || []).length) {
            $('#gcGroupPick').html('<div class="text-center py-3"><p class="text-dark mb-1">This company has no groups yet.</p><small class="text-secondary">Add or find them on the <a href="' + esc(C.routes.groups) + '">FB Groups</a> page.</small></div>');
            return;
        }
        if (!rows.length) {
            $('#gcGroupPick').html('<p class="small text-secondary mb-0">No group matches "' + esc(q) + '".</p>');
            return;
        }
        $('#gcGroupPick').html(rows.map((g) => {
            const on = S.ticks.includes(g.id);
            return '<label class="gc-opt' + (on ? ' is-on' : '') + (g.blocked ? ' is-blocked' : '') + '">'
                + '<input type="checkbox" class="form-check-input" data-tick="' + g.id + '"' + (on ? ' checked' : '') + '>'
                + '<span class="gc-opt-txt"><span class="text-dark fw-semibold">' + (g.rank && g.rank.rank ? '<span class="gc-rank sm">' + g.rank.rank + '</span> ' : '') + esc(g.name) + '</span>'
                + '<small class="text-secondary d-block">' + (g.members ? num(g.members) + ' members · ' : '') + (g.rank && g.rank.live ? num(g.rank.live) + ' went up' : 'no results yet') + '</small>'
                + (g.blocked ? '<small class="text-danger d-block"><i class="bx bx-block"></i> ' + esc(g.blocked) + ': left out until it can take a share</small>' : '')
                + '</span><span class="gc-opt-tag">' + standing(g.rank) + '</span></label>';
        }).join(''));
    }

    function renderPostPick() {
        if (!S.opts) return;
        const q = String($('#gcPostFilter').val() || '').trim().toLowerCase();
        const all = S.opts.posts || [];
        // picked posts first (in the order picked), then the rest, newest first
        const byId = {};
        all.forEach((p) => { byId[p.id] = p; });
        const ordered = S.picks.filter((id) => byId[id]).map((id) => byId[id]).concat(all.filter((p) => !S.picks.includes(p.id)));
        const rows = ordered.filter((p) => !q || String(p.excerpt).toLowerCase().includes(q));
        $(form()).find('[data-post-count]').text(S.picks.length);
        const missing = S.picks.filter((id) => !byId[id]).length;
        if (!all.length) {
            $('#gcPostPick').html('<div class="text-center py-3"><p class="text-dark mb-1">No Facebook Page posts in the last ' + plural(L.pickDays, 'day') + '.</p><small class="text-secondary">Post to the company\'s Page from the Scheduler first.</small></div>');
            return;
        }
        $('#gcPostPick').html((missing ? '<p class="small text-secondary mb-2">' + plural(missing, 'picked post') + ' older than ' + plural(L.pickDays, 'day') + ' stay' + (missing === 1 ? 's' : '') + ' picked.</p>' : '')
            + (rows.length ? rows.map((p) => {
                const i = S.picks.indexOf(p.id);
                return '<label class="gc-opt gc-post' + (i >= 0 ? ' is-on' : '') + '">'
                    + '<input type="checkbox" class="form-check-input" data-pickpost="' + p.id + '"' + (i >= 0 ? ' checked' : '') + '>'
                    + '<span class="gc-thumb">' + (p.thumb ? '<img src="' + esc(p.thumb) + '" alt="" loading="lazy">' : '<i class="bx bxl-facebook"></i>') + (i >= 0 ? '<span class="gc-order">' + (i + 1) + '</span>' : '') + '</span>'
                    + '<span class="gc-opt-txt"><span class="text-dark">' + esc(p.excerpt || 'Page post') + '</span>'
                    + '<small class="text-secondary d-block">Posted ' + esc(p.publishedAt) + ' · <a href="' + esc(p.url) + '" target="_blank" rel="noopener">open</a></small>'
                    + (p.noGroups ? '<small class="text-secondary d-block"><i class="bx bx-info-circle"></i> Set to "No groups" in the Scheduler: picking it here shares it anyway.</small>' : '')
                    + '</span></label>';
            }).join('') : '<p class="small text-secondary mb-0">No post matches "' + esc(q) + '".</p>'));
    }

    function dailyHint() {
        const n = Number(field('dailyMax').value) || 0;
        $(field('dailyMax')).toggleClass('is-warn', n > 5);
        $(form()).find('[data-daily-hint]').toggleClass('text-danger', n > 5).toggleClass('text-body-secondary', n <= 5)
            .text(n > 5 ? 'Above 5 a day is riskier for your account.' : '3 to 5 is safer.');
    }

    function gapHint() {
        const g = Math.max(1, Number(field('gapDays').value) || 1);
        $(form()).find('[data-gap-hint]').text('Shared on a Monday: ' + (g < 7 ? 'next on ' + DAYS[(1 + g) % 7] : 'next ' + g + ' days later (a ' + DAYS[(1 + g) % 7] + ')') + '.');
        $(field('gapDays')).toggleClass('is-warn', g < 2);
    }

    /** What the choices come to: shares a day in all, and how often each group gets one. */
    function paceText() {
        if (!form()) return;
        const d = Math.max(1, Number(field('dailyMax').value) || 1);
        const g = Math.max(1, Number(field('gapDays').value) || 1);
        let n;
        if (modeOf('groupMode') === 'pick') n = S.ticks.length;
        else n = S.opts ? Math.min(Number(field('autoCount').value) || 1, (S.opts.groups || []).filter((x) => !x.blocked).length) : Number(field('autoCount').value) || 1;
        if (!n) {
            $(form()).find('[data-pace]').html('<i class="bx bx-calculator text-primary me-1"></i>Pick the groups to see the pace.');
            return;
        }
        const perDay = Math.min(d, n / g);
        const every = Math.max(g, Math.ceil(n / d));
        $(form()).find('[data-pace]').html('<i class="bx bx-calculator text-primary me-1"></i>With ' + plural(n, 'group') + ': about <b>' + (Math.round(perDay * 10) / 10) + '</b> share' + (perDay === 1 ? '' : 's') + ' a day in all, each group about every <b>' + plural(every, 'day') + '</b>.');
    }

    // ---------------- events ----------------
    $(document).on('click', '#gcNew, [data-new]', () => openEditor(null));
    $('#gcList').on('click', '[data-pick]', function () {
        S.id = Number($(this).data('pick'));
        S.filter = 'open';
        try { history.replaceState(null, '', location.pathname + '?id=' + S.id); } catch (e) { /* the address is a convenience */ }
        load();
    });
    $('#gcDetail').on('click', '[data-edit]', () => { if (S.data && S.data.current) openEditor(S.data.current); });
    $('#gcDetail').on('click', '[data-filter]', function () {
        S.filter = String($(this).data('filter'));
        renderDetail();
    });
    $('#gcDetail').on('click', '[data-cact]', async function () {
        const d = S.data && S.data.current;
        if (!d) return;
        const act = String($(this).data('cact'));
        const ask = {
            start: ['The regular group sharing on the FB Groups page turns off until this campaign ends, and the group shares it planned are skipped. Then the campaign plans its own.', { title: 'Start "' + d.name + '"?', ok: 'Start it' }],
            end: ['Its planned shares are taken back and the regular group sharing comes back. An ended campaign cannot start again (copy it instead).', { title: 'End "' + d.name + '"?', ok: 'End it', danger: true }],
            delete: [d.status === 'ended' ? 'It goes from the list. Its shares stay in the groups and on the FB Groups page.' : 'The draft goes from the list.', { title: 'Remove "' + d.name + '"?', ok: 'Remove', danger: true }],
        }[act];
        if (ask && !(await Studio.confirm(ask[0], ask[1]))) return;
        const $b = $('#gcDetail [data-cact], #gcDetail [data-edit]').prop('disabled', true);
        try {
            const res = await Studio.api('POST', C.routes.action, { id: d.id, action: act });
            toastr.success(res.message);
            if (act === 'copy' && res.data && res.data.id) S.id = res.data.id;
            if (act === 'delete') S.id = 0;
            await load(true);
            if (act === 'copy' && S.data && S.data.current && S.data.current.id === S.id) openEditor(S.data.current);
        } catch (x) {
            toastr.error(x.message, 'Error!');
            $b.prop('disabled', false);
        }
    });

    $('#gcDetail').on('input', '[data-text]', function () { $(this).data('dirty', true); });
    $('#gcDetail').on('click', '[data-sact]', async function () {
        const $row = $(this).closest('[data-share]');
        const act = String($(this).data('sact'));
        const body = { id: Number($row.data('share')), action: act };
        const $text = $row.find('[data-text]');
        if ($text.length) body.text = $text.val();
        if (act === 'skip' && !(await Studio.confirm('It will not be shared. The group gets the next post instead.', { title: 'Skip this group share?', ok: 'Skip it', danger: true }))) return;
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

    if (form()) {
        const $f = $(form());
        $f.on('change', '[name="groupMode"]', function () { setMode('groupMode', this.value); });
        $f.on('change', '[name="postMode"]', function () { setMode('postMode', this.value); });
        $f.on('change', '[name="brandId"]', function () {
            S.ticks = [];
            S.picks = [];
            loadOptions(Number(this.value));
        });
        $f.on('input', '[name="autoCount"]', () => { renderAutoPreview(); paceText(); });
        $f.on('input', '[name="dailyMax"]', () => { dailyHint(); paceText(); });
        $f.on('input', '[name="gapDays"]', () => { gapHint(); paceText(); });
        $f.on('input', '[name="brief"]', function () { $f.find('[data-brief-count]').text(this.value.length); });
        $('#gcGroupFilter').on('input', renderGroupPick);
        $('#gcPostFilter').on('input', renderPostPick);
        $f.on('change', '[data-tick]', function () {
            const id = Number($(this).data('tick'));
            if (this.checked) {
                if (S.ticks.length >= (L.groupsMax || 50)) {
                    this.checked = false;
                    toastr.warning('At most ' + (L.groupsMax || 50) + ' groups in one campaign.');
                    return;
                }
                if (!S.ticks.includes(id)) S.ticks.push(id);
            } else {
                S.ticks = S.ticks.filter((x) => x !== id);
            }
            $(this).closest('.gc-opt').toggleClass('is-on', this.checked);
            $f.find('[data-group-count]').text(S.ticks.length);
            paceText();
        });
        $f.on('click', '[data-tick-best]', () => {
            if (!S.opts) return;
            S.ticks = (S.opts.groups || []).filter((g) => !g.blocked).slice(0, 5).map((g) => g.id);
            renderGroupPick();
            paceText();
        });
        $f.on('click', '[data-tick-none]', () => { S.ticks = []; renderGroupPick(); paceText(); });
        $f.on('change', '[data-pickpost]', function () {
            const id = Number($(this).data('pickpost'));
            if (this.checked) {
                if (S.picks.length >= (L.pickMax || 30)) {
                    this.checked = false;
                    toastr.warning('At most ' + (L.pickMax || 30) + ' picked posts in one campaign.');
                    return;
                }
                if (!S.picks.includes(id)) S.picks.push(id);
            } else {
                S.picks = S.picks.filter((x) => x !== id);
            }
            renderPostPick();
        });
        $f.on('click', '[data-pick-none]', () => { S.picks = []; renderPostPick(); });
        $f.on('click', '[data-save]', function () { S.start = $(this).data('save') === 1 || $(this).data('save') === '1'; });
        $f.on('submit', async function (e) {
            e.preventDefault();
            const sub = e.originalEvent && e.originalEvent.submitter;
            const start = sub ? String($(sub).data('save')) === '1' : S.start;
            S.start = false;
            if (!field('name').value.trim()) {
                toastr.error('Give the campaign a name, like "December sale".', 'Error!');
                field('name').focus();
                return;
            }
            const d = S.editing;
            if (start && (!d || d.status === 'draft')) {
                const ok = await Studio.confirm('The regular group sharing on the FB Groups page turns off until this campaign ends, and the group shares it planned are skipped.', { title: 'Save and start it?', ok: 'Start it' });
                if (!ok) return;
            }
            const $btns = $f.find('[type=submit]').prop('disabled', true);
            try {
                const res = await Studio.api('POST', C.routes.save, {
                    id: field('id').value ? Number(field('id').value) : null,
                    brandId: Number(field('brandId').value),
                    name: field('name').value.trim(),
                    groupMode: modeOf('groupMode'),
                    groupIds: S.ticks,
                    autoCount: Number(field('autoCount').value) || L.autoDefault,
                    postMode: modeOf('postMode'),
                    targetIds: S.picks,
                    postDays: Number(field('postDays').value) || L.postDaysDefault,
                    dailyMax: Number(field('dailyMax').value),
                    gapDays: Number(field('gapDays').value),
                    endsOn: field('endsOn').value || null,
                    brief: field('brief').value.trim(),
                    start: start ? 1 : 0,
                });
                if (res.data && res.data.started === false) toastr.warning(res.message, 'Saved');
                else toastr.success(res.message, 'Saved');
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
    }

    load();
    // "Read again" in the results' modal
    $(document).on('gc:reload', () => load(true));
    // live: every 30 s, but never while words are typed or the editor (or the results' modal) is open
    setInterval(() => {
        if (document.hidden || $('#gcModal').hasClass('show') || (R && R.isOpen()) || $('#gcQueue textarea:focus').length) return;
        if ($('#gcQueue [data-text]').filter(function () { return $(this).data('dirty'); }).length) return;
        load(true);
    }, 30000);
})(jQuery);
