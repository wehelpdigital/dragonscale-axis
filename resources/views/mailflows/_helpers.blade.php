{{-- Included inside each Email flows page's script: toastr, escaping, busy buttons, posts. --}}
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (n) => Number(n || 0).toLocaleString();
    const pct = (a, b) => b > 0 ? Math.round(a * 100 / b) + '%' : '—';
    const fail = (xhr, fallback) => {
        const msg = xhr && xhr.responseJSON && xhr.responseJSON.message;
        const why = !xhr || !('status' in xhr) ? '' : xhr.status === 0 ? ' (no connection to the server)' : ' (HTTP ' + xhr.status + ')';
        toastr.error(msg || (fallback + why), 'Error!');
    };
    const busy = ($btn, on, html) => { if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + esc(html || 'Working')); } else { $btn.prop('disabled', false).html($btn.data('html')); } };
    const post = (url, data) => $.ajax({ url: url, type: 'POST', data: data });
    const emptyBox = (icon, title, hint) => '<div class="empty"><i class="bx ' + esc(icon) + '"></i><p class="text-dark mt-2 mb-1">' + esc(title) + '</p>' + (hint ? '<small class="text-secondary">' + esc(hint) + '</small>' : '') + '</div>';
    /* An email shown in a sandboxed frame (no scripts, links open in a new tab). */
    const mailFrame = (html) => {
        const f = document.createElement('iframe');
        f.className = 'mail';
        f.setAttribute('sandbox', 'allow-popups allow-popups-to-escape-sandbox');
        f.srcdoc = String(html || '').replace('<head>', '<head><base target="_blank">');
        return f;
    };
