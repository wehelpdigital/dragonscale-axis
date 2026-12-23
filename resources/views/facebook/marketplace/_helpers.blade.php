{{-- Included inside each Marketplace manager page's script: toastr, escaping, busy buttons, posts, the confirm modal. --}}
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
    const emptyBox = (icon, title, hint) => '<div class="fbm-empty"><i class="bx ' + esc(icon) + '"></i><p class="text-dark mt-2 mb-1">' + esc(title) + '</p>' + (hint ? '<small class="text-secondary">' + esc(hint) + '</small>' : '') + '</div>';
    /* (2026-12-24, the user: "have a loader when images are being loaded"): a picture in a box that shimmers until it is in, an icon when it cannot load */
    window.fbmImgDone = function (img, ok) {
        const box = img.parentNode;
        if (!box) { return; }
        if (ok) { box.classList.add('is-loaded'); return; }
        box.classList.add('is-failed');
        img.remove();
        box.insertAdjacentHTML('beforeend', '<i class="bx bx-image-alt" aria-hidden="true"></i>');
    };
    const fbmImg = (src, alt, cls) => src
        ? '<span class="fbm-ph' + (cls ? ' ' + cls : '') + '"><img src="' + esc(src) + '" alt="' + esc(alt || '') + '" loading="lazy" decoding="async" onload="fbmImgDone(this, true)" onerror="fbmImgDone(this, false)"></span>'
        : '<span class="fbm-ph is-failed' + (cls ? ' ' + cls : '') + '"><i class="bx bx-image-alt" aria-hidden="true"></i></span>';
    const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w.charAt(0).toUpperCase()).join('') || '?';
    /* The shared confirm modal: resolves true / false (with `input`, the typed text or null). */
    const fbmConfirm = (o) => new Promise(function (resolve) {
        const $m = $('#fbmConfirm');
        let done = false;
        $('#fbmConfirmTitle').text(o.title || 'Are you sure?');
        $('#fbmConfirmText').text(o.text || '');
        $('#fbmConfirmInputWrap').toggleClass('d-none', !o.input);
        if (o.input) { $('#fbmConfirmInputLabel').text(o.input.label || ''); $('#fbmConfirmInput').val(o.input.value || '').attr('placeholder', o.input.placeholder || ''); }
        $('#fbmConfirmOk').text(o.okText || 'OK').toggleClass('btn-danger', !!o.danger).toggleClass('btn-primary', !o.danger)
            .off('click').on('click', function () { done = true; $m.modal('hide'); resolve(o.input ? $('#fbmConfirmInput').val() : true); });
        $m.off('hidden.bs.modal').on('hidden.bs.modal', function () { if (!done) { resolve(o.input ? null : false); } });
        $m.modal('show');
        if (o.input) { setTimeout(function () { $('#fbmConfirmInput').trigger('focus'); }, 300); }
    });
