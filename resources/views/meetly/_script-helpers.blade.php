{{-- Included inside each Meetly page's script (a copy of streamr/_script-helpers). --}}
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (n) => Number(n || 0).toLocaleString();
    const peso = (n) => '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const dash = '<span class="text-secondary">—</span>';
    const fail = (xhr, fallback) => toastr.error((xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback, 'Error!');
    const busy = ($btn, on, html) => { if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> ' + html); } else { $btn.prop('disabled', false).html($btn.data('html')); } };
    const badge = (cls, text) => '<span class="badge ' + esc(cls || 'bg-secondary') + '">' + esc(text) + '</span>';
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });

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
