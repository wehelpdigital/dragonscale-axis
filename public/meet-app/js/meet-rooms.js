/*
 * Meet > Meetings (resources/views/meet/index.blade.php): the admin's rooms as
 * cards (link + Copy + Open room, who is in now, next time, recordings),
 * the create/edit form, the room actions and the Settings forms.
 * window.MEET_ROOMS = {routes: {data, save, action, settings}, defaults}.
 * jQuery's ajax carries the CSRF token (layouts.vendor-scripts, retried on 419).
 */
(function ($) {
    'use strict';

    const C = window.MEET_ROOMS || { routes: {}, defaults: {} };
    let rooms = [];
    let loading = false;
    let confirmFn = null;

    const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const errorOf = (xhr) => (xhr && xhr.responseJSON && xhr.responseJSON.message) || 'Something went wrong. Try again.';

    function post(url, data, $btn) {
        const html = $btn ? $btn.html() : '';
        if ($btn) $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        return $.ajax({ url, type: 'POST', data, dataType: 'json' }).always(() => {
            if ($btn) $btn.prop('disabled', false).html(html);
        });
    }

    function copy(text) {
        const done = () => toastr.success('Link copied.');
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, () => fallbackCopy(text, done));
        } else {
            fallbackCopy(text, done);
        }
    }

    function fallbackCopy(text, done) {
        const $t = $('<textarea readonly>').val(text).css({ position: 'fixed', left: '-9999px' }).appendTo('body');
        $t[0].select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        if (ok) done(); else toastr.info(text, 'Copy this link');
        $t.remove();
    }

    function duration(ms) {
        const s = Math.round((ms || 0) / 1000);
        if (!s) return '';
        const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
        return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(r).padStart(2, '0');
    }

    // ------------------------------------------------------------------
    // rooms
    // ------------------------------------------------------------------

    function load(quiet) {
        if (loading) return;
        loading = true;
        $.ajax({ url: C.routes.data, dataType: 'json' })
            .done((res) => {
                rooms = (res.data && res.data.rooms) || [];
                drawRooms();
                drawRecordings((res.data && res.data.recordings) || []);
            })
            .fail((xhr) => { if (!quiet) toastr.error(errorOf(xhr), 'Meetings'); })
            .always(() => { loading = false; });
    }

    function badges(r) {
        let b = r.mode === 'talk'
            ? '<span class="badge bg-info text-white">' + esc(r.modeLabel) + '</span>'
            : '<span class="badge bg-primary">' + esc(r.modeLabel) + '</span>';
        if (r.live > 0) {
            b += ' <span class="badge bg-success"><span class="mt-dot"></span>Live now · ' + r.live + (r.live === 1 ? ' person' : ' people') + '</span>';
        } else if (r.status === 'ended') {
            b += ' <span class="badge bg-light text-dark">Ended</span>';
        }
        if (r.waiting > 0) b += ' <span class="badge bg-warning text-dark">' + r.waiting + ' waiting</span>';
        if (r.locked) b += ' <span class="badge bg-warning text-dark"><i class="bx bx-lock-alt"></i> Locked</span>';
        return b;
    }

    function roomCard(r) {
        const menu = [
            '<li><a class="dropdown-item" href="#" data-act="edit"><i class="bx bx-edit-alt me-2"></i>Edit</a></li>',
            '<li><a class="dropdown-item" href="#" data-act="newLink"><i class="bx bx-refresh me-2"></i>Make a new link</a></li>',
            '<li><a class="dropdown-item" href="#" data-act="series"><i class="bx bx-broadcast me-2"></i>' + (r.seriesUrl ? 'Turn off the public episode page' : 'Public episode page') + '</a></li>',
        ];
        if (r.locked) menu.push('<li><a class="dropdown-item" href="#" data-act="unlock"><i class="bx bx-lock-open-alt me-2"></i>Unlock</a></li>');
        if (r.status === 'live' || r.live > 0 || r.waiting > 0) menu.push('<li><a class="dropdown-item" href="#" data-act="end"><i class="bx bx-stop-circle me-2"></i>End the meeting</a></li>');
        menu.push('<li><hr class="dropdown-divider"></li><li><a class="dropdown-item text-danger" href="#" data-act="delete"><i class="bx bx-trash me-2"></i>Delete</a></li>');

        const meta = [];
        if (r.scheduledLabel) {
            meta.push('<span class="' + (r.scheduledPast ? 'text-secondary' : 'text-dark') + '"><i class="bx bx-calendar"></i>' + (r.scheduledPast ? 'Was set for ' : 'Next: ') + esc(r.scheduledLabel) + '</span>');
        }
        meta.push('<span class="text-secondary"><i class="bx bx-time-five"></i>' + (r.lastActiveLabel ? 'Last used ' + esc(r.lastActiveLabel) : 'Not used yet') + '</span>');
        meta.push('<span class="text-secondary"><i class="bx bx-film"></i>' + r.recordings + (r.recordings === 1 ? ' recording' : ' recordings') + '</span>');
        if (r.brandName) meta.push('<span class="text-secondary"><i class="bx bx-buildings"></i>' + esc(r.brandName) + '</span>');

        return '<div class="card mt-room' + (r.live > 0 ? ' is-live' : '') + '" data-id="' + r.id + '"><div class="card-body">'
            + '<div class="d-flex align-items-start gap-3">'
            + '<span class="mt-ic ' + (r.mode === 'talk' ? 'talk' : '') + '"><i class="bx ' + (r.mode === 'talk' ? 'bx-microphone' : 'bx-video') + '"></i></span>'
            + '<div class="flex-fill" style="min-width:0"><h5 class="text-dark mb-1" title="' + esc(r.title) + '">' + esc(r.title) + '</h5>'
            + '<div class="d-flex flex-wrap gap-1 align-items-center">' + badges(r) + '</div></div>'
            + '<div class="dropdown"><button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More"><i class="bx bx-dots-vertical-rounded"></i></button>'
            + '<ul class="dropdown-menu dropdown-menu-end">' + menu.join('') + '</ul></div>'
            + '</div>'
            + (r.description ? '<p class="text-secondary small mt-2 mb-0 mt-desc">' + esc(r.description) + '</p>' : '')
            + '<div class="input-group input-group-sm mt-3 mt-link">'
            + '<input type="text" class="form-control text-dark" readonly value="' + esc(r.joinUrl) + '" aria-label="Join link">'
            + '<button type="button" class="btn btn-light" data-copy="' + esc(r.joinUrl) + '"><i class="bx bx-copy"></i> <span>Copy</span></button>'
            + '<a class="btn btn-primary" href="' + esc(r.joinUrl) + '" target="_blank" rel="noopener"><i class="bx bx-door-open"></i> <span>Open room</span></a>'
            + '</div>'
            + '<div class="mt-meta">' + meta.join('') + '</div>'
            + (r.seriesUrl ? '<div class="mt-series text-secondary"><i class="bx bx-broadcast me-1"></i>Public episodes: <a href="' + esc(r.seriesUrl) + '" target="_blank" rel="noopener">' + esc(r.seriesUrl) + '</a> <a href="#" class="ms-1" data-copy="' + esc(r.seriesUrl) + '">Copy</a></div>' : '')
            + '</div></div>';
    }

    function drawRooms() {
        const $box = $('#mtRooms');
        if (!rooms.length) {
            $box.html('<div class="card mt-empty"><div class="card-body text-center py-5">'
                + '<i class="bx bx-video-plus text-secondary" style="font-size: 2.6rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">No meetings yet.</p>'
                + '<small class="text-secondary d-block mb-3">Create one and share its link. It can be used again and again.</small>'
                + '<button type="button" class="btn btn-primary" data-new><i class="bx bx-plus me-1"></i>New meeting</button>'
                + '</div></div>');
            return;
        }
        // keep an open menu open: do not redraw while one is showing
        if ($box.find('.dropdown-menu.show').length) return;
        $box.html(rooms.map(roomCard).join(''));
    }

    function drawRecordings(list) {
        const $box = $('#mtRecs');
        if (!list.length) {
            $box.html('<div class="text-center py-3"><i class="bx bx-film text-secondary" style="font-size: 2rem;"></i>'
                + '<p class="text-dark mt-1 mb-1">No recordings yet.</p><small class="text-secondary">Press Record in a meeting; it shows up here.</small></div>');
            return;
        }
        $box.html(list.map((x) => {
            const bits = [];
            if (x.roomTitle) bits.push(esc(x.roomTitle));
            if (x.createdLabel) bits.push(esc(x.createdLabel));
            if (x.durationMs) bits.push(duration(x.durationMs));
            let extra = '';
            if (x.transcriptStatus === 'queued' || x.transcriptStatus === 'running') extra = ' <span class="badge bg-info text-white">Transcribing</span>';
            else if (x.transcriptStatus === 'failed') extra = ' <span class="badge bg-danger">Transcript failed</span>';
            else if (x.clips > 0) extra = ' <span class="badge bg-light text-dark">' + x.clips + (x.clips === 1 ? ' clip' : ' clips') + '</span>';
            return '<div class="mt-rec"><span class="ic"><i class="bx bx-film"></i></span><div style="min-width:0">'
                + '<a href="' + esc(x.url) + '" class="text-dark d-block text-truncate">' + esc(x.title) + '</a>'
                + '<div class="sub text-secondary">' + bits.join(' · ') + '</div>'
                + '<div class="mt-1"><span class="badge ' + esc(x.statusClass) + '">' + esc(x.statusLabel) + '</span>' + extra + '</div>'
                + '</div></div>';
        }).join(''));
    }

    // ------------------------------------------------------------------
    // create / edit
    // ------------------------------------------------------------------

    function openForm(r) {
        const $f = $('#mtRoomForm');
        const s = $.extend({}, C.defaults, r ? r.settings : {});
        $f[0].reset();
        $f.find('[name=id]').val(r ? r.id : '');
        $f.find('[name=title]').val(r ? r.title : '');
        $f.find('[name=description]').val(r ? (r.description || '') : '');
        $f.find('[name=mode]').val(r ? r.mode : 'meeting');
        $f.find('[name=brandId]').val(r && r.brandId ? String(r.brandId) : '');
        $f.find('[name=themeId]').val(r && r.themeId ? String(r.themeId) : '');
        $f.find('[name=scheduledAt]').val(r && r.scheduledInput ? r.scheduledInput : '');
        $f.find('[data-setting]').each(function () {
            const key = $(this).data('setting');
            if (this.type === 'checkbox') this.checked = !!s[key];
            else $(this).val(s[key]);
        });
        $('#mtRoomTitle span').text(r ? 'Edit meeting' : 'New meeting');
        $f.find('[type=submit] span').text(r ? 'Save' : 'Create meeting');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('mtRoomModal')).show();
        setTimeout(() => $f.find('[name=title]').trigger('focus'), 300);
    }

    $('#mtRoomForm').on('submit', function (e) {
        e.preventDefault();
        const $f = $(this);
        const data = {
            id: $f.find('[name=id]').val(),
            title: $.trim($f.find('[name=title]').val()),
            description: $f.find('[name=description]').val(),
            mode: $f.find('[name=mode]').val(),
            brandId: $f.find('[name=brandId]').val(),
            themeId: $f.find('[name=themeId]').val(),
            scheduledAt: $f.find('[name=scheduledAt]').val(),
            settings: {},
        };
        if (!data.title) {
            toastr.error('Give the meeting a name.');
            return;
        }
        $f.find('[data-setting]').each(function () {
            data.settings[$(this).data('setting')] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : $(this).val();
        });
        const isNew = !data.id;
        post(C.routes.save, data, $f.find('[type=submit]'))
            .done((res) => {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('mtRoomModal')).hide();
                toastr.success(res.message || 'Saved.');
                if (isNew && res.data && res.data.joinUrl) copy(res.data.joinUrl);
                load(true);
            })
            .fail((xhr) => toastr.error(errorOf(xhr), 'Not saved'));
    });

    // ------------------------------------------------------------------
    // actions
    // ------------------------------------------------------------------

    function ask(title, body, button, fn) {
        $('#mtConfirmTitle').text(title);
        $('#mtConfirmBody').text(body);
        $('#mtConfirmGo').text(button);
        confirmFn = fn;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('mtConfirmModal')).show();
    }

    $('#mtConfirmGo').on('click', function () {
        const fn = confirmFn;
        confirmFn = null;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('mtConfirmModal')).hide();
        if (fn) fn();
    });

    function act(r, action) {
        return post(C.routes.action, { id: r.id, action })
            .done((res) => {
                toastr.success(res.message || 'Done.');
                if (action === 'newLink' && res.data && res.data.joinUrl) copy(res.data.joinUrl);
                load(true);
            })
            .fail((xhr) => toastr.error(errorOf(xhr)));
    }

    $(document).on('click', '#meetAdmin [data-act]', function (e) {
        e.preventDefault();
        const r = rooms.find((x) => x.id === Number($(this).closest('.mt-room').data('id')));
        if (!r) return;
        const action = $(this).data('act');
        if (action === 'edit') return openForm(r);
        if (action === 'delete') {
            return ask('Delete "' + r.title + '"?', 'Its link stops working' + (r.live ? ' and the ' + r.live + ' people in it now are sent out' : '') + '. Its recordings and clips stay under Recordings & clips.', 'Delete', () => act(r, 'delete'));
        }
        if (action === 'newLink') {
            return ask('Make a new link?', 'The old link stops working at once: anyone you sent it to will need the new one. People already in the meeting stay in.', 'Make a new link', () => act(r, 'newLink'));
        }
        if (action === 'end') {
            return ask('End "' + r.title + '"?', 'Everyone in it (and in the waiting room) is sent out. The link keeps working for the next time.', 'End meeting', () => act(r, 'end'));
        }
        act(r, action);
    });

    $(document).on('click', '#meetAdmin [data-copy]', function (e) {
        e.preventDefault();
        copy($(this).data('copy'));
    });
    $(document).on('click', '#mtNew, #meetAdmin [data-new]', () => openForm(null));

    // ------------------------------------------------------------------
    // settings
    // ------------------------------------------------------------------

    function turnParts() {
        const mode = $('#mtTurnForm [name=mode]:checked').val() || 'none';
        $('#mtTurnForm .mt-turn-part').each(function () { $(this).toggleClass('on', $(this).data('mode') === mode); });
    }
    $('#mtTurnForm [name=mode]').on('change', turnParts);
    turnParts();

    $('#mtTurnForm').on('submit', function (e) {
        e.preventDefault();
        post(C.routes.settings, $(this).serialize() + '&section=turn', $(this).find('[type=submit]'))
            .done((res) => {
                toastr.success(res.message || 'Saved.');
                $(this).find('[type=password]').val('');
            })
            .fail((xhr) => toastr.error(errorOf(xhr), 'Connection'));
    });

    $('#mtTxForm').on('submit', function (e) {
        e.preventDefault();
        post(C.routes.settings, $(this).serialize() + '&section=transcribe', $(this).find('[type=submit]'))
            .done((res) => toastr.success(res.message || 'Saved.'))
            .fail((xhr) => toastr.error(errorOf(xhr), 'Transcription'));
    });

    // ------------------------------------------------------------------

    load(false);
    // who is in each room, kept fresh while the page is open and seen
    setInterval(() => { if (!document.hidden) load(true); }, 20000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(true); });
})(jQuery);
