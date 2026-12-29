{{-- Included inside each Comments manager page's script: toastr, escaping, busy buttons, posts, the confirm modal, the status card. --}}
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });
    const U = @json($urls);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (n) => Number(n || 0).toLocaleString();
    const fail = (xhr, fallback) => {
        const msg = xhr && xhr.responseJSON && xhr.responseJSON.message;
        const why = !xhr || !('status' in xhr) ? '' : xhr.status === 0 ? ' (no connection to the server)' : ' (HTTP ' + xhr.status + ')';
        toastr.error(msg || (fallback + why), 'Error!');
    };
    const busy = ($btn, on, html) => { if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + esc(html || 'Working')); } else { $btn.prop('disabled', false).html($btn.data('html')); } };
    const post = (url, data) => $.ajax({ url: url, type: 'POST', data: data });
    const emptyBox = (icon, title, hint) => '<div class="fbc-empty"><i class="bx ' + esc(icon) + '"></i><p class="text-dark mt-2 mb-1">' + esc(title) + '</p>' + (hint ? '<small class="text-secondary">' + esc(hint) + '</small>' : '') + '</div>';
    const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w.charAt(0).toUpperCase()).join('') || '?';
    /* The shared confirm modal: resolves true / false (with `input`, the typed text or null). */
    const fbcConfirm = (o) => new Promise(function (resolve) {
        const $m = $('#fbcConfirm');
        let done = false;
        $('#fbcConfirmTitle').text(o.title || 'Are you sure?');
        $('#fbcConfirmText').text(o.text || '');
        $('#fbcConfirmInputWrap').toggleClass('d-none', !o.input);
        if (o.input) { $('#fbcConfirmInputLabel').text(o.input.label || ''); $('#fbcConfirmInput').val(o.input.value || '').attr('placeholder', o.input.placeholder || ''); }
        $('#fbcConfirmOk').text(o.okText || 'OK').toggleClass('btn-danger', !!o.danger).toggleClass('btn-primary', !o.danger)
            .off('click').on('click', function () { done = true; $m.modal('hide'); resolve(o.input ? $('#fbcConfirmInput').val() : true); });
        $m.off('hidden.bs.modal').on('hidden.bs.modal', function () { if (!done) { resolve(o.input ? null : false); } });
        $m.modal('show');
        if (o.input) { setTimeout(function () { $('#fbcConfirmInput').trigger('focus'); }, 300); }
    });
    /* What the extension and the day's plan say, the same on every page: banners above the page's own cards. */
    const fbcBanners = (s, what) => {
        const out = [];
        const ext = s.extension;
        const note = (cls, icon, html) => out.push('<div class="fbc-note ' + cls + '"><i class="bx ' + icon + ' me-1"></i>' + html + '</div>');
        if (!ext.connected) {
            note('is-warn', 'bx-plug', 'The Sharer extension is not paired yet. Download it in <a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a>, add it to Chrome and pair it: it does the reading, the replies and the invites in your signed-in Chrome.');
        } else if (!ext.can) {
            note('is-warn', 'bx-download', 'Download the extension again in <a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a> and reload it in Chrome: version <b>' + esc(ext.needs) + '</b> is needed' + (ext.version ? ' (yours is ' + esc(ext.version) + ')' : '') + '.');
        } else if (!ext.seenRecently) {
            note('is-warn', 'bx-time-five', 'The extension was last seen ' + esc(ext.seen || 'never') + '. Keep Chrome open (signed in to Facebook) for it to work.');
        }
        if (ext.state === 'logged_out' || ext.state === 'challenge') {
            note('is-bad', 'bx-lock-alt', esc(ext.message || (ext.state === 'challenge' ? 'Facebook is asking for a security check.' : 'Chrome is not signed in to Facebook.')));
        }
        if (s.paused) note('is-bad', 'bx-pause-circle', '<b>Paused until ' + esc(s.paused.until) + '.</b> ' + esc(s.paused.why || ''));
        if (!s.ai && what === 'comments') note('is-warn', 'bx-bot', 'The AI has no key: add one in <a href="' + esc(U.studioSettings) + '">Studio &gt; Settings</a> (Claude, OpenAI or Gemini). Until then, write the replies yourself.');
        return out.join('');
    };
    /* Today's plan as a few facts: who planned it and why, the numbers, the spells. */
    const fbcPlan = (s, what) => {
        const p = s.plan;
        const by = p.by === 'ai' ? '<span class="badge bg-primary">Planned by the AI</span>' : '<span class="badge bg-light text-dark">Planned by the rules</span>';
        const nums = what === 'invites'
            ? '<b>' + num(p.invitesDone) + '</b> of ' + num(p.invites) + ' invites' + (p.friends ? ' · <b>' + num(p.friendsDone) + '</b> of ' + num(p.friends) + ' friend requests' : '') + ' · up to ' + num(p.perVisit) + ' a visit'
            : '<b>' + num(p.repliesDone) + '</b> of ' + num(p.replies) + ' replies · ' + esc(p.gap) + ' apart · at most ' + num(p.perHour) + ' an hour';
        return '<div class="fbc-plan">' + by + '<span class="text-dark">' + nums + '</span><span class="text-secondary"><i class="bx bx-time me-1"></i>' + p.windows.map(esc).join(', ') + '</span>'
            + (p.why ? '<span class="text-secondary w-100">' + esc(p.why) + '</span>' : '') + '</div>';
    };
