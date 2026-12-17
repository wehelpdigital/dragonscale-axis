{{-- Included inside each Friend finder page's script. --}}
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (n) => Number(n || 0).toLocaleString();
    const big = (n) => (n === null || n === undefined) ? '—' : (n >= 1000000 ? (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M' : n >= 10000 ? Math.round(n / 1000) + 'k' : Number(n).toLocaleString());
    /* The server's message; without one (a proxy's error page, a time-out), what happened to the request. */
    const fail = (xhr, fallback) => {
        const msg = xhr && xhr.responseJSON && xhr.responseJSON.message;
        const why = !xhr || !('status' in xhr) ? '' : xhr.status === 0 ? ' (no connection to the server)'
            : [504, 524].includes(xhr.status) ? ' (the server took too long; try again)' : ' (HTTP ' + xhr.status + ')';
        toastr.error(msg || (fallback + why), 'Error!');
    };
    const busy = ($btn, on, text) => {
        if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + esc(text || 'Working')); }
        else { $btn.prop('disabled', false).html($btn.data('html')); }
    };
    const post = (url, data) => $.ajax({ url: url, type: 'POST', data: data });
