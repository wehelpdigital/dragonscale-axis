{{-- Small helpers for Veterinary Dentistry's own pages: toastr, escaping, a busy button, POST with the CSRF token ({success, message, data}). --}}
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
    window.vd = {
        esc: function (s) {
            return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        },
        busy: function ($btn, on, text) {
            if (!$btn || !$btn.length) return;
            if (on) {
                $btn.data('vd-html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + (text || 'Working…'));
            } else {
                $btn.prop('disabled', false).html($btn.data('vd-html'));
            }
        },
        post: function (url, data, $btn, text) {
            vd.busy($btn, true, text);
            return $.ajax({
                url: url, type: 'POST', data: data || {},
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'), 'Accept': 'application/json' },
            }).fail(function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'That did not work. Try again.');
            }).always(function () { vd.busy($btn, false); });
        },
    };
</script>
