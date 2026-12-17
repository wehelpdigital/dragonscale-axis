/*
 * Facebook > Friend finder in batches (2026-12-18): what its pages share. Helpers
 * (escape, numbers, errors, busy buttons, POST with the CSRF token), the company logo,
 * the status pill, the goal ring, numbers that count up, a confirm modal (never the
 * browser's own dialogs), running a batch (one at a time: asks before pausing the one
 * running), and the batch form: name and goal, the groups to search in a tab per
 * company, and who to look for.
 *
 *   FBF.form.init(PAGE.form, PAGE.routes, { onSaved(data, ran) })   once per page
 *   FBF.form.open(batch | null)                                        new or edit
 *   FBF.run(id, name) -> jqXHR-like promise                            run a batch
 */
(function (w, $) {
    'use strict';

    if (w.toastr) {
        w.toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    }
    const token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': token } });

    const reduced = w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (n) => Number(n || 0).toLocaleString();
    const big = (n) => (n === null || n === undefined) ? '—' : (n >= 1000000 ? (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M' : n >= 10000 ? Math.round(n / 1000) + 'k' : Number(n).toLocaleString());
    /* The server's message; without one (a proxy's error page, a time-out), what happened to the request. */
    const fail = (xhr, fallback) => {
        const msg = xhr && xhr.responseJSON && xhr.responseJSON.message;
        const why = !xhr || !('status' in xhr) ? '' : xhr.status === 0 ? ' (no connection to the server)'
            : [504, 524].includes(xhr.status) ? ' (the server took too long; try again)' : ' (HTTP ' + xhr.status + ')';
        w.toastr.error(msg || (fallback + why), 'Error!');
    };
    const busy = ($btn, on, text) => {
        if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + esc(text || 'Working')); }
        else if ($btn.data('html') !== undefined) { $btn.prop('disabled', false).html($btn.data('html')); }
    };
    const post = (url, data) => $.ajax({ url: url, type: 'POST', data: data });

    /* A company: its logo, else its initials on its colour. */
    function logo(c, lg) {
        if (!c) { return ''; }
        const cls = 'fbf-logo' + (lg ? ' is-lg' : '');
        if (c.icon) { return '<span class="' + cls + '" title="' + esc(c.name) + '"><img src="' + esc(c.icon) + '" alt="" loading="lazy"></span>'; }
        return '<span class="' + cls + ' is-text" style="background:' + esc(c.bg) + ';color:' + esc(c.ink) + '" title="' + esc(c.name) + '" aria-hidden="true">' + esc(c.initials) + '</span>';
    }

    function pill(status, label) {
        return '<span class="fbf-pill is-' + esc(status) + '">' + (status === 'running' ? '<span class="fbf-live" aria-hidden="true"></span>' : '') + esc(label) + '</span>';
    }

    /* The goal ring: starts empty, then fills to pct (ringSet) so it moves. */
    function ring(size, stroke, inner) {
        const r = (size - stroke) / 2;
        const len = (2 * Math.PI * r).toFixed(2);
        return '<span class="fbf-ringbox" style="width:' + size + 'px;height:' + size + 'px">'
            + '<svg class="fbf-ring" width="' + size + '" height="' + size + '" viewBox="0 0 ' + size + ' ' + size + '" aria-hidden="true">'
            + '<circle class="fbf-ring-bg" cx="' + size / 2 + '" cy="' + size / 2 + '" r="' + r + '" stroke-width="' + stroke + '"></circle>'
            + '<circle class="fbf-ring-fg" cx="' + size / 2 + '" cy="' + size / 2 + '" r="' + r + '" stroke-width="' + stroke + '" stroke-dasharray="' + len + '" stroke-dashoffset="' + len + '"></circle>'
            + '</svg><span class="fbf-ring-label">' + (inner || '') + '</span></span>';
    }
    function ringSet(box, pct, reached) {
        const fg = box && box.querySelector('.fbf-ring-fg');
        if (!fg) { return; }
        const len = parseFloat(fg.getAttribute('stroke-dasharray'));
        const to = len * (1 - Math.max(0, Math.min(100, pct || 0)) / 100);
        box.querySelector('.fbf-ring').classList.toggle('is-reached', !!reached);
        // a frame later, so a ring just drawn moves from empty
        requestAnimationFrame(() => requestAnimationFrame(() => { fg.style.strokeDashoffset = to; }));
    }

    /* A number that counts up (or down) from what it shows now. */
    function count(el, to, fmt) {
        if (!el) { return; }
        fmt = fmt || num;
        const from = parseFloat(el.dataset.v || '0') || 0;
        el.dataset.v = String(to);
        if (reduced || from === to || !isFinite(to)) { el.textContent = fmt(to); return; }
        const t0 = performance.now();
        const dur = Math.min(1200, 500 + Math.abs(to - from) * 8);
        const step = (t) => {
            const k = Math.min(1, (t - t0) / dur);
            const e = 1 - Math.pow(1 - k, 3);
            el.textContent = fmt(Math.round(from + (to - from) * e));
            if (k < 1 && el.dataset.v === String(to)) { requestAnimationFrame(step); }
        };
        requestAnimationFrame(step);
    }

    /* A yes / no question in a modal. Resolves true when OK is pressed. */
    function confirm(o) {
        let el = document.getElementById('fbfConfirm');
        if (!el) {
            el = document.createElement('div');
            el.className = 'modal fade';
            el.id = 'fbfConfirm';
            el.tabIndex = -1;
            el.setAttribute('aria-labelledby', 'fbfConfirmTitle');
            el.setAttribute('aria-hidden', 'true');
            el.innerHTML = '<div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header">'
                + '<h5 class="modal-title" id="fbfConfirmTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
                + '<div class="modal-body"><p class="text-dark mb-0" data-text></p><small class="text-secondary d-block mt-2" data-note></small></div>'
                + '<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn" data-ok></button></div></div></div>';
            document.body.appendChild(el);
        }
        el.querySelector('.modal-title').innerHTML = '<i class="bx ' + esc(o.icon || 'bx-help-circle') + ' me-2 ' + (o.danger ? 'text-danger' : 'text-primary') + '"></i>' + esc(o.title || 'Are you sure?');
        el.querySelector('[data-text]').textContent = o.text || '';
        el.querySelector('[data-note]').textContent = o.note || '';
        const ok = el.querySelector('[data-ok]');
        ok.className = 'btn ' + (o.danger ? 'btn-danger' : 'btn-primary');
        ok.textContent = o.okText || 'OK';
        const modal = w.bootstrap.Modal.getOrCreateInstance(el);
        return new Promise((resolve) => {
            // Bootstrap ignores hide() while the modal is still opening: a quick OK closes it once it has opened.
            let yes = false;
            let shown = false;
            ok.onclick = () => { yes = true; if (shown) { modal.hide(); } };
            el.addEventListener('shown.bs.modal', () => { shown = true; if (yes) { modal.hide(); } }, { once: true });
            el.addEventListener('hidden.bs.modal', () => resolve(yes), { once: true });
            modal.show();
        });
    }

    let R = {};
    /* Runs a batch; when another runs, asks first, then runs it instead. Resolves with the server's answer or null. */
    function run(id, name) {
        return new Promise((resolve) => {
            const go = (replace) => post(R.batchAction, { id: id, action: 'run', replace: replace ? 1 : 0 }).done((res) => {
                if (res.success) { w.toastr.success(res.message); resolve(res); } else { w.toastr.error(res.message); resolve(null); }
            }).fail((xhr) => {
                if (xhr.status === 409 && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.running) {
                    const other = xhr.responseJSON.data.running.name;
                    confirm({ title: 'Run ' + (name || 'this batch') + ' instead?', icon: 'bx-play-circle', okText: 'Pause it and run this one',
                        text: other + ' is running. Only one batch runs at a time.',
                        note: other + ' is paused, with everything it found kept; run it again any time.' })
                        .then((yes) => { if (yes) { go(true); } else { resolve(null); } });
                    return;
                }
                fail(xhr, 'Could not run the batch.');
                resolve(null);
            });
            go(false);
        });
    }

    // ==================== the batch form ====================
    const form = {
        cfg: null, opts: {}, batch: null, picked: new Set(), tab: null, touched: false, sort: 'members', q: '',
        init: function (cfg, routes, opts) {
            this.cfg = cfg || { companies: [], goals: {}, defaults: {}, lookFor: {} };
            this.opts = opts || {};
            R = routes || R;
            const $m = $('#fbfForm');
            const self = this;
            $m.on('change', 'input[name="goalKind"]', () => self.goalShown());
            $m.on('click', '[data-ctab]', function () { self.tab = parseInt(this.dataset.ctab, 10); self.renderTabs(); self.renderTiles(); });
            $m.on('keydown', '[data-ctab]', function (e) {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') { return; }
                const tabs = $m.find('[data-ctab]').get();
                const i = tabs.indexOf(this) + (e.key === 'ArrowRight' ? 1 : -1);
                const next = tabs[(i + tabs.length) % tabs.length];
                if (next) { next.click(); next.focus(); }
            });
            $m.on('change', '.fbf-gtile input', function () {
                const id = parseInt(this.value, 10);
                if (this.checked) { self.picked.add(id); } else { self.picked.delete(id); }
                self.renderTabs();
                self.summary();
                self.autoWords();
            });
            $m.on('input', '#fbfGroupSearch', function () { self.q = this.value.trim().toLowerCase(); self.filter(); });
            $m.on('change', '#fbfGroupSort', function () { self.sort = this.value; self.renderTiles(); });
            $m.on('click', '#fbfPickAll, #fbfPickNone', function () {
                const on = this.id === 'fbfPickAll';
                $m.find('.fbf-gtile:not(.is-hidden) input').each(function () {
                    this.checked = on;
                    const id = parseInt(this.value, 10);
                    if (on) { self.picked.add(id); } else { self.picked.delete(id); }
                });
                self.renderTabs();
                self.summary();
                self.autoWords();
            });
            $m.on('input', '#fbfLookFor', () => { self.touched = true; $('#fbfLookForHint').text(''); });
            $m.on('click', '#fbfLookForFill', () => { self.touched = false; self.autoWords(true); });
            $m.on('click', '#fbfSave, #fbfSaveRun', function () { self.save($(this), this.id === 'fbfSaveRun'); });
        },
        company: function (id) { return this.cfg.companies.find((c) => c.id === id); },
        groupCompany: function (gid) { return this.cfg.companies.find((c) => c.groups.some((g) => g.id === gid)); },
        open: function (batch) {
            this.batch = batch || null;
            this.picked = new Set(batch ? batch.groupIds : []);
            this.touched = !!(batch && batch.lookFor);
            this.q = '';
            const $m = $('#fbfForm');
            $('#fbfFormTitle').html(batch ? '<i class="bx bx-edit text-primary me-2"></i>Edit ' + esc(batch.name) : '<i class="bx bx-layer-plus text-primary me-2"></i>New batch');
            $('#fbfName').val(batch ? batch.name : '');
            const kind = batch ? batch.goalKind : 'friends';
            $m.find('input[name="goalKind"][value="' + kind + '"]').prop('checked', true);
            $('#fbfTarget').val(batch && batch.goalTarget ? batch.goalTarget : '');
            $('#fbfLookFor').val(batch ? batch.lookFor : '');
            $('#fbfLookForHint').text('');
            const d = this.cfg.defaults || {};
            $('#fbfScoreMin').val(batch && batch.scoreMin !== null && batch.scoreMin !== undefined ? batch.scoreMin : '').attr('placeholder', d.scoreMin);
            $('#fbfMinFollowers').val(batch && batch.minFollowers !== null && batch.minFollowers !== undefined ? batch.minFollowers : '').attr('placeholder', d.minFollowers);
            $('#fbfGroupSearch').val('');
            $('#fbfSaveRun').toggleClass('d-none', !!(batch && batch.status === 'running'));
            const first = this.cfg.companies.find((c) => c.groups.some((g) => this.picked.has(g.id))) || this.cfg.companies[0];
            this.tab = first ? first.id : null;
            this.goalShown();
            this.renderTabs();
            this.renderTiles();
            this.summary();
            if (!batch) { this.autoWords(); }
            w.bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfForm')).show();
        },
        goalShown: function () {
            const kind = $('#fbfForm input[name="goalKind"]:checked').val() || 'friends';
            const g = this.cfg.goals[kind] || {};
            $('#fbfTargetRow').toggleClass('d-none', kind === 'none');
            $('#fbfTargetUnit').text(g.unit || '');
            $('#fbfGoalHint').text(g.hint || '');
            const $t = $('#fbfTarget');
            if (kind !== 'none' && !$t.val()) { $t.val({ friends: 50, requests: 100, reach: 100000 }[kind] || 50); }
        },
        renderTabs: function () {
            const self = this;
            if (!this.cfg.companies.length) {
                $('#fbfCtabs').html('');
                return;
            }
            $('#fbfCtabs').html(this.cfg.companies.map(function (c) {
                const on = c.id === self.tab;
                const n = c.groups.filter((g) => self.picked.has(g.id)).length;
                return '<button type="button" class="fbf-ctab" role="tab" id="fbfCtab' + c.id + '" data-ctab="' + c.id + '" aria-selected="' + on + '" aria-controls="fbfCpane" tabindex="' + (on ? 0 : -1) + '">'
                    + logo(c) + '<span>' + esc(c.name) + '</span><span class="fbf-count' + (n ? ' is-some' : '') + '" aria-label="' + n + ' of ' + c.groups.length + ' picked">' + n + '/' + c.groups.length + '</span></button>';
            }).join(''));
            $('#fbfCpane').attr('aria-labelledby', 'fbfCtab' + this.tab);
        },
        renderTiles: function () {
            const c = this.company(this.tab);
            if (!c) {
                $('#fbfGtiles').html('<div class="fbf-noshow"><i class="bx bx-group d-block fs-2 mb-1"></i>No joined Facebook groups yet. Find and join groups for each company in '
                    + '<a href="' + esc(R.groups) + '">Studio &gt; Groups</a>; they show here by company.</div>');
                $('#fbfTools').addClass('d-none');
                return;
            }
            $('#fbfTools').removeClass('d-none');
            const list = c.groups.slice();
            const by = { members: (a, b) => (b.members || 0) - (a.members || 0), name: (a, b) => a.name.localeCompare(b.name), found: (a, b) => b.found - a.found || (b.members || 0) - (a.members || 0) };
            list.sort(by[this.sort] || by.members);
            const self = this;
            $('#fbfGtiles').html(list.map(function (g) {
                const used = (g.usedBy || []).filter((b) => !self.batch || b.id !== self.batch.id);
                const read = g.lastRead ? 'Read ' + esc(g.lastRead) + ' · ' + num(g.found) + ' found' + (g.friends ? ' · ' + num(g.friends) + ' friends' : '') : 'Not read yet';
                return '<label class="fbf-gtile" data-name="' + esc(g.name.toLowerCase()) + '">'
                    + '<input type="checkbox" value="' + g.id + '"' + (self.picked.has(g.id) ? ' checked' : '') + '>'
                    + '<span class="fbf-gtile-box" aria-hidden="true"><i class="bx bx-check"></i></span>'
                    + '<span class="fbf-gtile-name">' + esc(g.name) + '</span>'
                    + '<span class="fbf-gtile-meta"><span><i class="bx bx-group"></i>' + (g.members !== null ? big(g.members) + ' members' : 'Members not read') + '</span>'
                    + (g.privacy ? '<span><i class="bx ' + (g.privacy === 'private' ? 'bx-lock-alt' : 'bx-globe') + '"></i>' + (g.privacy === 'private' ? 'Private' : 'Public') + '</span>' : '')
                    + (g.postsWeek ? '<span><i class="bx bx-pulse"></i>' + num(g.postsWeek) + ' posts a week</span>' : '') + '</span>'
                    + '<span class="fbf-gtile-meta">' + read + '</span>'
                    + (used.length ? '<span class="fbf-gtile-used"><i class="bx bx-layer me-1"></i>Also in ' + used.map((b) => esc(b.name)).join(', ') + '</span>' : '')
                    + '</label>';
            }).join('') + '<div class="fbf-noshow d-none" id="fbfNoShow">No group of ' + esc(c.name) + ' matches.</div>');
            this.filter();
        },
        filter: function () {
            const q = this.q;
            let shown = 0;
            $('#fbfGtiles .fbf-gtile').each(function () {
                const hit = !q || this.dataset.name.includes(q);
                this.classList.toggle('is-hidden', !hit);
                if (hit) { shown++; }
            });
            $('#fbfNoShow').toggleClass('d-none', shown > 0);
        },
        summary: function () {
            const ids = Array.from(this.picked);
            const cos = new Set(ids.map((id) => (this.groupCompany(id) || {}).id).filter((v) => v !== undefined));
            $('#fbfPicked').toggleClass('is-none', !ids.length).html(ids.length
                ? '<i class="bx bx-check-circle"></i>' + ids.length + ' group' + (ids.length === 1 ? '' : 's') + ' picked' + (cos.size > 1 ? ' from ' + cos.size + ' companies' : '')
                : '<i class="bx bx-info-circle"></i>No group picked yet');
        },
        /* Who to look for: the companies' words of the groups picked, until the admin writes their own. */
        autoWords: function (force) {
            if (this.touched && !force) { return; }
            const seen = [];
            Array.from(this.picked).forEach((id) => { const c = this.groupCompany(id); if (c && !seen.includes(c.id)) { seen.push(c.id); } });
            const words = seen.map((id) => (this.cfg.lookFor || {})[id]).filter(Boolean).join('\n');
            $('#fbfLookFor').val(words);
            $('#fbfLookForHint').text(words ? 'Filled in from the companies picked. Change it freely: the AI scores everyone against these words.' : '');
        },
        save: function ($btn, andRun) {
            const self = this;
            const kind = $('#fbfForm input[name="goalKind"]:checked').val() || 'friends';
            const data = {
                id: this.batch ? this.batch.id : '',
                name: $('#fbfName').val().trim(),
                goalKind: kind,
                goalTarget: kind === 'none' ? '' : $('#fbfTarget').val(),
                lookFor: $('#fbfLookFor').val(),
                groupIds: Array.from(this.picked),
                scoreMin: $('#fbfScoreMin').val(),
                minFollowers: $('#fbfMinFollowers').val(),
                run: andRun ? 1 : 0
            };
            if (!data.name) { w.toastr.error('Give the batch a name.'); $('#fbfName').trigger('focus'); return; }
            if (kind !== 'none' && !(parseInt(data.goalTarget, 10) > 0)) { w.toastr.error('Say how many: the goal needs a number.'); $('#fbfTarget').trigger('focus'); return; }
            if (!data.groupIds.length) { w.toastr.error('Tick at least one group to search.'); return; }
            busy($btn, true, 'Saving');
            const done = (res, ran) => {
                w.bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfForm')).hide();
                if (self.opts.onSaved) { self.opts.onSaved(res.data || {}, ran); }
            };
            post(R.batchSave, data).done(function (res) {
                if (!res.success) { w.toastr.error(res.message); return; }
                w.toastr.success(res.message);
                done(res, andRun);
            }).fail(function (xhr) {
                const j = xhr.responseJSON || {};
                if (xhr.status === 409 && j.data && j.data.running) {
                    // saved; another batch runs: ask before pausing it
                    w.bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfForm')).hide();
                    run(j.data.id, data.name).then((r) => {
                        if (!r) { w.toastr.info('Saved ' + data.name + '; it is not running.'); }
                        if (self.opts.onSaved) { self.opts.onSaved(r ? r.data : { id: j.data.id }, !!r); }
                    });
                    return;
                }
                fail(xhr, 'Could not save the batch.');
            }).always(function () { busy($btn, false); });
        }
    };

    // ==================== the status card (facebook-friends/_status) ====================
    /* What runs, today's requests, the extension and the AI. reload() is called after Pause / Start again. */
    function statusInit(reload) {
        const act = (data, $btn) => {
            if ($btn) { busy($btn, true); }
            return post(R.switch, data).done((res) => {
                if (res.success) { w.toastr.success(res.message); } else { w.toastr.error(res.message); }
                reload();
            }).fail((xhr) => { fail(xhr, 'Could not change it.'); reload(); })
                .always(() => { if ($btn) { busy($btn, false); } });
        };
        $('#fbfPause').on('click', () => w.bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfPauseModal')).show());
        $('#fbfPauseGo').on('click', function () {
            act({ action: 'pause', days: $('#fbfPauseDays').val() }, $(this)).always(() => w.bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfPauseModal')).hide());
        });
        $('#fbfResume').on('click', function () { act({ action: 'resume' }, $(this)); });
    }

    function status(c) {
        const live = c.running && !c.paused;
        const batchLink = c.batch ? '<a href="' + esc(R.batch + '?id=' + c.batch.id) + '">' + esc(c.batch.name) + '</a>' : '';
        $('#fbfDot').toggleClass('is-on', live).toggleClass('is-paused', c.paused)
            .html('<i class="bx ' + (c.paused ? 'bx-pause' : 'bx-user-plus') + '"></i>');
        $('#fbfPause').toggleClass('d-none', c.paused || !(c.running || c.followUps));
        $('#fbfResume').toggleClass('d-none', !c.paused);

        let head;
        if (c.paused) {
            head = 'Paused until ' + esc(c.pausedUntil) + '.';
        } else if (!c.running) {
            head = c.followUps ? 'No batch running. The ' + num(c.followUps) + ' friend request' + (c.followUps === 1 ? '' : 's') + ' sent earlier are still checked.' : 'No batch running: nothing is read or sent.';
        } else if (c.restDay) {
            head = 'A day off today. Back tomorrow with ' + batchLink + '.';
        } else if (!c.inHours) {
            head = 'Running ' + batchLink + '. Outside your hours (' + esc(c.hours) + ').';
        } else {
            head = 'Running ' + batchLink + '.';
        }
        $('#fbfHeadline').html(head);

        const facts = [];
        const share = c.todayCap ? Math.min(100, Math.round(100 * c.sentToday / c.todayCap)) : 0;
        facts.push('<span>Today <b>' + num(c.sentToday) + ' of ' + num(c.todayCap) + '</b> requests<span class="fbf-meter" aria-hidden="true"><span style="width:' + share + '%"></span></span></span>');
        if (c.warmup < 1) { facts.push('<span>Warm-up: <b>' + Math.round(c.warmup * 100) + '%</b> of the usual number</span>'); }
        facts.push('<span>Waiting for an answer <b>' + num(c.pending) + '</b> (at most ' + num(c.pendingMax) + ')</span>');
        if (c.nextRequest && live) { facts.push('<span>Next request around <b>' + esc(c.nextRequest) + '</b></span>'); }
        const x = c.extension;
        if (!x.connected) {
            facts.push('<span class="text-danger"><i class="bx bx-error-circle me-1"></i>The Sharer extension is not connected (<a href="' + esc(R.studioSettings) + '">Studio &gt; Settings</a>)</span>');
        } else {
            facts.push('<span>Extension <b class="' + (x.online ? 'text-success' : 'text-secondary') + '">' + (x.online ? 'online' : 'last seen ' + esc(x.seen || 'never')) + '</b>' + (x.version ? ' · ' + esc(x.version) : '') + '</span>');
        }
        if (x.said && (c.running || c.followUps)) { facts.push('<span>The extension was told: <b>' + esc(x.said) + '</b></span>'); }
        if (!c.ai) { facts.push('<span class="text-danger"><i class="bx bx-brain me-1"></i>No AI key: add one in <a href="' + esc(R.studioSettings) + '">Studio &gt; Settings</a> so people can be scored</span>'); }
        $('#fbfFacts').html(facts.join(''));

        const banner = [];
        if (c.paused && c.pauseReason) { banner.push('<i class="bx bx-error me-1"></i>' + esc(c.pauseReason)); }
        if (x.connected && x.version && !x.ok) {
            banner.push('<i class="bx bx-download me-1"></i>Your Sharer extension is version ' + esc(x.version) + ': the friend finder needs ' + esc(x.min)
                + ' or later. <a href="' + esc(R.download) + '">Download the extension again</a>, unzip it over the old folder and press Reload on chrome://extensions.');
        }
        $('#fbfBanner').html(banner.join('<br>')).toggleClass('d-none', !banner.length);
    }

    const LOG_ICON = { limit: 'bx-error', run: 'bx-play-circle', done: 'bx-flag', batch: 'bx-layer', pause: 'bx-pause', resume: 'bx-play', settings: 'bx-cog', scan: 'bx-search', ai: 'bx-brain', rotate: 'bx-transfer-alt', switch: 'bx-power-off' };
    function log($el, rows, empty) {
        if (!rows.length) {
            $el.html('<li><i class="bx bx-info-circle"></i><span class="text-secondary">' + esc(empty || 'Nothing yet.') + '</span></li>');
            return;
        }
        $el.html(rows.map((l) => '<li class="is-' + esc(l.kind) + '"><i class="bx ' + (LOG_ICON[l.kind] || 'bx-radio-circle') + '" aria-hidden="true"></i><div><span class="text-dark">' + esc(l.message) + '</span><br><small class="text-secondary">' + esc(l.at) + '</small></div></li>').join(''));
    }

    w.FBF = { esc: esc, num: num, big: big, fail: fail, busy: busy, post: post, logo: logo, pill: pill, ring: ring, ringSet: ringSet, count: count,
        confirm: confirm, run: run, form: form, reduced: reduced, status: status, statusInit: statusInit, log: log, routes: (r) => { R = r || R; } };
})(window, jQuery);
