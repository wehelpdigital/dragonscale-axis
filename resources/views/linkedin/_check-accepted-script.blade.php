{{-- "Check who accepted": asks the extension, then watches until it is done. Included inside a page's script, after _script-helpers. Triggers li:accepted on document when people were found. --}}
    (function () {
        const $btn = $('#liCheckAccepted');
        if (!$btn.length) { return; }
        const $note = $('#liAcceptedNote');
        const urls = { ask: @json(route('linkedin-check-accepted')), status: @json(route('linkedin-check-accepted.status')) };
        const at = (s) => { const d = new Date(String(s || '').replace(' ', 'T')); return isNaN(d) ? esc(s) : d.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); };
        let timer = null;

        function show(s) {
            const r = s.result;
            if (s.running) {
                $note.html('<i class="bx bx-loader-alt bx-spin"></i> Checking your newest connections…');
            } else if (r && r.error) {
                $note.html('<span class="text-danger">The check on ' + at(r.at) + ' failed: ' + esc(r.error) + '</span>');
            } else if (r) {
                $note.html('Checked ' + at(r.at) + ': <b class="text-dark">' + num(r.found) + ' accepted</b> · ' + num(r.read) + ' connections read · ' + num(r.waiting) + ' still waiting');
            } else {
                $note.text(s.lastCheckedAt ? 'Also checked by itself; last at ' + s.lastCheckedAt + '.' : 'Checked by itself while a flow with a connect request is on.');
            }
        }

        function poll(rounds, asked) {
            clearTimeout(timer);
            $.getJSON(urls.status).done((res) => {
                const s = (res && res.data) || {};
                show(s);
                if (s.running && rounds < 30) {
                    timer = setTimeout(() => poll(rounds + 1, asked), 8000);
                    return;
                }
                if (!asked) { return; }
                busy($btn, false);
                const r = s.result;
                if (s.running) {
                    toastr.info('The extension has not done the check yet. It runs as soon as Chrome is open with the extension on.', 'Check who accepted');
                } else if (r && r.error) {
                    toastr.error(r.error, 'Check who accepted');
                } else if (r) {
                    toastr.success(r.found ? num(r.found) + ' more ' + (r.found === 1 ? 'person' : 'people') + ' accepted your connect request.' : 'Nobody new has accepted yet.', 'Check who accepted');
                    if (r.found) { $(document).trigger('li:accepted'); }
                }
            }).fail(() => { if (asked) { busy($btn, false); } });
        }

        $btn.on('click', function () {
            busy($btn, true, 'Checking');
            post(urls.ask, {})
                .done((r) => { toastr.success(r.message || 'Asked.', 'Check who accepted'); poll(0, true); })
                .fail((x) => { fail(x, 'The check could not be asked for.'); busy($btn, false); });
        });

        poll(0, false);
    })();
