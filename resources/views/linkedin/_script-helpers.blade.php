{{-- Included inside each LinkedIn page's script (in the manner of streamr/_script-helpers). --}}
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (n) => Number(n || 0).toLocaleString();
    const pct = (n) => (n === null || n === undefined) ? '—' : Number(n).toLocaleString(undefined, { maximumFractionDigits: 1 }) + '%';
    const dash = '<span class="text-secondary">—</span>';
    /* The server's message; without one (a proxy's error page, a time-out), what happened to the request. */
    const fail = (xhr, fallback) => {
        const msg = xhr && xhr.responseJSON && xhr.responseJSON.message;
        const why = !xhr || !('status' in xhr) ? '' : xhr.status === 0 ? ' (no connection to the server)'
            : [504, 524].includes(xhr.status) ? ' (the server took too long; try again)' : ' (HTTP ' + xhr.status + ')';
        toastr.error(msg || (fallback + why), 'Error!');
    };
    const busy = ($btn, on, html) => { if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + esc(html || 'Working')); } else { $btn.prop('disabled', false).html($btn.data('html')); } };
    const badge = (cls, text) => '<span class="badge ' + esc(cls || 'bg-secondary') + '">' + esc(text) + '</span>';
    const post = (url, data) => $.ajax({ url: url, type: 'POST', data: data });
    const emptyBox = (icon, title, hint) => '<div class="empty"><i class="bx ' + esc(icon) + '"></i><p class="text-dark mb-1">' + esc(title) + '</p>' + (hint ? '<small class="text-secondary">' + esc(hint) + '</small>' : '') + '</div>';

    /* Characters left in a textarea, shown in $counter. */
    const countInto = ($input, $counter, max) => {
        const update = () => { const n = ($input.val() || '').length; $counter.text(num(n) + ' / ' + num(max)).toggleClass('over', n > max); };
        $input.on('input', update); update();
    };

    /* Puts text at the cursor of a textarea (merge-field chips). */
    const insertAtCursor = (el, text) => {
        const start = el.selectionStart ?? el.value.length, end = el.selectionEnd ?? el.value.length;
        el.value = el.value.slice(0, start) + text + el.value.slice(end);
        el.selectionStart = el.selectionEnd = start + text.length;
        el.focus(); $(el).trigger('input');
    };

    /* The filters on the page, as query parameters (empty ones left out). */
    const filterValues = ($box) => {
        const out = {};
        $box.find('[data-filter]').each(function () {
            const $f = $(this);
            const value = $f.is(':checkbox') ? ($f.is(':checked') ? '1' : '0') : $f.val();
            if (value !== '' && value !== null) { out[$f.data('filter')] = value; }
        });
        return out;
    };
