{{-- ClassMarker's small helpers: toastr, escaping, and POST with the CSRF token ({success, message, data}). --}}
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
    window.vdcm = {
        esc: function (s) {
            return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        },
        busy: function ($btn, on, text) {
            if (!$btn || !$btn.length) return;
            if (on) {
                $btn.data('vdcm-html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + (text || 'Working…'));
            } else {
                $btn.prop('disabled', false).html($btn.data('vdcm-html'));
            }
        },
        post: function (url, data, $btn, text) {
            vdcm.busy($btn, true, text);
            const isForm = (typeof FormData !== 'undefined') && data instanceof FormData;
            return $.ajax({
                url: url,
                type: 'POST',
                data: data,
                processData: !isForm,
                contentType: isForm ? false : 'application/x-www-form-urlencoded; charset=UTF-8',
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'), 'Accept': 'application/json' },
            }).fail(function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'That did not work. Try again.');
            }).always(function () {
                vdcm.busy($btn, false);
            });
        },
    };
</script>
