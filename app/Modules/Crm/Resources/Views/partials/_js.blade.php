{{-- The CRM's helpers: toastr, escaping, calls that give back {success, message, data}, and the confirm / ask modals (never the browser's own boxes). --}}
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<div class="modal fade crm-modal" id="crmConfirm" tabindex="-1" aria-labelledby="crmConfirmTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="crmConfirmTitle">Are you sure?</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body"><p class="text-dark mb-2" id="crmConfirmBody"></p>
                <div id="crmConfirmAsk" class="d-none"><label class="form-label" for="crmConfirmInput" id="crmConfirmLabel"></label><input type="text" class="form-control" id="crmConfirmInput" maxlength="255"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="crmConfirmOk">OK</button></div>
        </div>
    </div>
</div>
<script>
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 5000, escapeHtml: true };
    window.crm = (function () {
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const num = (n) => Number(n || 0).toLocaleString();
        const busy = ($btn, on, text) => {
            if (!$btn || !$btn.length) return;
            if (on) { $btn.data('html', $btn.html()).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>' + esc(text || 'Working')); }
            else { $btn.prop('disabled', false).html($btn.data('html')); }
        };
        /** GET or POST; resolves with the JSON (a refusal too, success false) and toasts its message unless quiet. */
        function call(type, url, data, $btn, opts) {
            opts = opts || {};
            const d = $.Deferred();
            busy($btn, true, opts.busy);
            const ajax = { url: url, type: type, data: data || {}, timeout: opts.timeout || 120000,
                headers: { 'X-CSRF-TOKEN': @json(csrf_token()), 'Accept': 'application/json' } };
            if (data instanceof FormData) { ajax.processData = false; ajax.contentType = false; }
            $.ajax(ajax).done(function (r) {
                r = r || {};
                if (r.message && !opts.quiet && r.message !== 'ok') (r.success ? toastr.success : toastr.error)(r.message);
                d.resolve(r);
            }).fail(function (xhr) {
                const r = xhr.responseJSON || {};
                const msg = r.message || (xhr.status === 0 ? 'No connection to the server.' : 'Something went wrong (HTTP ' + xhr.status + ').');
                toastr.error(msg, 'Error!');
                d.resolve({ success: false, message: msg, data: r.data || {} });
            }).always(function () { busy($btn, false); });
            return d.promise();
        }
        /** A yes / no modal; with ask, it also takes a line of words. Resolves with true / the words, or false. */
        function confirm(o) {
            const d = $.Deferred();
            const $m = $('#crmConfirm');
            $('#crmConfirmTitle').text(o.title || 'Are you sure?');
            $('#crmConfirmBody').text(o.body || '');
            $('#crmConfirmAsk').toggleClass('d-none', !o.ask);
            $('#crmConfirmLabel').text(o.ask || '');
            $('#crmConfirmInput').val(o.value || '').attr('placeholder', o.placeholder || '');
            $('#crmConfirmOk').attr('class', 'btn ' + (o.danger === false ? 'btn-primary' : 'btn-danger')).text(o.ok || 'OK');
            let answered = false;
            $('#crmConfirmOk').off('click').on('click', function () {
                if (o.ask && o.required && !$('#crmConfirmInput').val().trim()) { $('#crmConfirmInput').addClass('is-invalid').trigger('focus'); return; }
                answered = true; $m.modal('hide'); d.resolve(o.ask ? $('#crmConfirmInput').val().trim() : true);
            });
            $('#crmConfirmInput').removeClass('is-invalid').off('keydown').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('#crmConfirmOk').trigger('click'); } });
            $m.off('hidden.bs.modal.crm').on('hidden.bs.modal.crm', function () { if (!answered) d.resolve(false); });
            $m.modal('show');
            if (o.ask) setTimeout(() => $('#crmConfirmInput').trigger('focus'), 300);
            return d.promise();
        }
        const STATUS = {
            replied: ['Replied', 'bg-success text-white', 'bx-reply'], clicked: ['Clicked', 'bg-success text-white', 'bx-pointer'], opened: ['Opened', 'bg-info text-white', 'bx-envelope-open'],
            delivered: ['Delivered', 'bg-primary text-white', 'bx-check'], checked: ['Checked', 'bg-light text-dark', 'bx-check-shield'], unknown: ['Not known yet', 'bg-light text-dark', 'bx-help-circle'],
            bounced: ['Bounced', 'bg-danger text-white', 'bx-error'],
        };
        const statusBadge = (s) => { const x = STATUS[s] || STATUS.unknown; return '<span class="badge ' + x[1] + '" title="Email status"><i class="bx ' + x[2] + ' me-1"></i>' + esc(x[0]) + '</span>'; };
        /** Puts {token} at the caret of a textarea / input. */
        function insertAt(el, text) {
            if (!el) return;
            const s = el.selectionStart ?? el.value.length, e = el.selectionEnd ?? el.value.length;
            el.value = el.value.slice(0, s) + text + el.value.slice(e);
            el.focus(); el.selectionStart = el.selectionEnd = s + text.length;
        }
        return { esc, num, busy, call, get: (u, d, b, o) => call('GET', u, d, b, o), post: (u, d, b, o) => call('POST', u, d, b, o), confirm, STATUS, statusBadge, insertAt };
    })();
</script>
