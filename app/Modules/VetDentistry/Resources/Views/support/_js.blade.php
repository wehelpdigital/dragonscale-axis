{{-- Email support's helpers: calls that give back {success, message, data} (a 422 too), the confirm / ask / pick modals, badges. --}}
@include('vd::partials._js')
<script>
    window.vds = (function () {
        var esc = vd.esc;
        var STATUS = {
            new: ['New', 'bg-info text-white'], open: ['Open', 'bg-primary text-white'], waiting: ['Waiting on customer', 'bg-warning text-dark'],
            solved: ['Solved', 'bg-success text-white'], closed: ['Closed', 'bg-secondary text-white'],
        };
        var PRIORITY = { low: ['Low', 'bg-light text-dark'], normal: ['Normal', 'bg-light text-dark'], high: ['High', 'bg-warning text-dark'], urgent: ['Urgent', 'bg-danger text-white'] };
        var ACTION = {
            proposed: ['Waiting for approval', 'bg-warning text-dark'], running: ['Working…', 'bg-info text-white'], done: ['Done', 'bg-success text-white'],
            failed: ['Failed', 'bg-danger text-white'], unknown: ['Not sure it was done', 'bg-danger text-white'], rejected: ['Rejected', 'bg-secondary text-white'],
        };

        /** GET or POST; resolves with the JSON (failures too, success false); toasts the message unless quiet. */
        function call(type, url, data, $btn, opts) {
            opts = opts || {};
            var d = $.Deferred();
            if ($btn) vd.busy($btn, true, opts.busy);
            $.ajax({
                url: url, type: type, data: data || {}, timeout: opts.timeout || 120000,
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'), 'Accept': 'application/json' },
            }).done(function (r) {
                r = r || {};
                if (r.message && !opts.quiet) (r.success ? toastr.success : toastr.error)(r.message);
                d.resolve(r);
            }).fail(function (xhr) {
                var r = xhr.responseJSON || {};
                if (!r.message) {
                    r.message = xhr.status === 419 ? 'The page was open too long: reload it and try again.'
                        : xhr.status === 429 ? 'Too many at once: wait a moment and try again.'
                        : xhr.statusText === 'timeout' ? 'That took too long. It may still be working: reload in a minute.'
                        : 'That did not work. Try again.';
                }
                r.success = false;
                r.status = xhr.status;
                if (!opts.quietError) toastr.error(r.message);
                d.resolve(r);
            }).always(function () { if ($btn) vd.busy($btn, false); });

            return d.promise();
        }

        function modal(id) {
            var el = document.getElementById(id);
            return {
                show: function () { $(el).modal('show'); },
                hide: function () { $(el).modal('hide'); },
                $: $(el),
            };
        }

        /** Resolves true when Yes was pressed. o: title, body (html, escape it first), ok, danger */
        function confirm(o) {
            return new Promise(function (resolve) {
                var m = modal('vdsConfirm'), done = false;
                m.$.find('[data-vds=title]').text(o.title || 'Are you sure?');
                m.$.find('[data-vds=body]').html(o.body || '');
                m.$.find('[data-vds=ok]').attr('class', 'btn ' + (o.danger ? 'btn-danger' : 'btn-primary')).text(o.ok || 'Yes')
                    .off('click').on('click', function () { done = true; m.hide(); resolve(true); });
                m.$.off('hidden.bs.modal').on('hidden.bs.modal', function () { if (!done) resolve(false); });
                m.show();
            });
        }

        /** Resolves with the words typed ('' allowed when o.optional), or null when cancelled. */
        function ask(o) {
            return new Promise(function (resolve) {
                var m = modal('vdsAsk'), done = false, $v = m.$.find('[data-vds=value]');
                m.$.find('[data-vds=title]').text(o.title || '');
                m.$.find('[data-vds=help]').text(o.help || '');
                $v.val(o.value || '').attr('placeholder', o.placeholder || '');
                m.$.find('[data-vds=ok]').text(o.ok || 'OK').off('click').on('click', function () {
                    var v = $.trim($v.val());
                    if (!v && !o.optional) { $v.addClass('is-invalid'); return; }
                    done = true; m.hide(); resolve(v);
                });
                $v.removeClass('is-invalid');
                m.$.off('hidden.bs.modal').on('hidden.bs.modal', function () { if (!done) resolve(null); });
                m.$.off('shown.bs.modal').on('shown.bs.modal', function () { $v.trigger('focus'); });
                m.show();
            });
        }

        /** Pick a Keap tag: resolves {id, name} or null. */
        function pickTag(listsUrl, title, skipIds) {
            return new Promise(function (resolve) {
                var m = modal('vdsPick'), done = false, timer = null;
                var $list = m.$.find('[data-vds=list]'), $q = m.$.find('[data-vds=search]');
                skipIds = skipIds || [];
                m.$.find('[data-vds=title]').text(title || 'Pick a tag');
                m.$.find('[data-vds=searchRow]').show();
                function load(fresh) {
                    $list.html('<div class="vds-loading p-2"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading Keap\'s tags…</div>');
                    call('GET', listsUrl, { what: 'tags', q: $q.val(), fresh: fresh ? 1 : 0 }, null, { quiet: true, quietError: true }).then(function (r) {
                        if (!r.success) { $list.html('<div class="text-danger small p-2">' + esc(r.message) + '</div>'); return; }
                        var items = (r.data.items || []).filter(function (t) { return skipIds.indexOf(String(t.id)) === -1; });
                        if (!items.length) { $list.html('<div class="text-secondary small p-2">No tag with those words.</div>'); return; }
                        $list.html(items.slice(0, 200).map(function (t) {
                            return '<button type="button" class="list-group-item list-group-item-action text-dark" data-id="' + esc(t.id) + '" data-name="' + esc(t.name) + '">'
                                + esc(t.name) + ' <small class="text-secondary">#' + esc(t.id) + (t.category ? ' · ' + esc(t.category) : '') + '</small></button>';
                        }).join('') + (items.length > 200 ? '<div class="text-secondary small p-2">Type more of the name to see the rest.</div>' : ''));
                    });
                }
                $q.val('').off('input').on('input', function () { clearTimeout(timer); timer = setTimeout(function () { load(false); }, 300); });
                m.$.find('[data-vds=fresh]').off('click').on('click', function () { load(true); });
                $list.off('click').on('click', 'button[data-id]', function () {
                    done = true; m.hide(); resolve({ id: String($(this).data('id')), name: String($(this).data('name')) });
                });
                m.$.off('hidden.bs.modal').on('hidden.bs.modal', function () { if (!done) resolve(null); });
                m.$.off('shown.bs.modal').on('shown.bs.modal', function () { $q.trigger('focus'); });
                load(false);
                m.show();
            });
        }

        /** Pick a campaign sequence: resolves {campaignId, campaignName, sequenceId, sequenceName} or null. */
        function pickSequence(listsUrl) {
            return new Promise(function (resolve) {
                var m = modal('vdsPick'), done = false, all = [];
                var $list = m.$.find('[data-vds=list]'), $q = m.$.find('[data-vds=search]');
                m.$.find('[data-vds=title]').text('Put them in a campaign sequence');
                m.$.find('[data-vds=searchRow]').show();
                function show() {
                    var q = $.trim($q.val()).toLowerCase(), html = '';
                    all.forEach(function (c) {
                        var seqs = (c.sequences || []).filter(function (s) { return !q || (c.name + ' ' + s.name).toLowerCase().indexOf(q) !== -1; });
                        if (!seqs.length) return;
                        html += '<div class="list-group-item bg-light text-dark small fw-semibold">' + esc(c.name)
                            + (c.published ? '' : ' <span class="badge bg-warning text-dark ms-1">Not published</span>') + '</div>';
                        seqs.forEach(function (s) {
                            html += '<button type="button" class="list-group-item list-group-item-action text-dark ps-4" data-c="' + esc(c.id) + '" data-cn="' + esc(c.name)
                                + '" data-s="' + esc(s.id) + '" data-sn="' + esc(s.name) + '">' + esc(s.name) + ' <small class="text-secondary">'
                                + esc(s.active || 0) + ' in it</small></button>';
                        });
                    });
                    $list.html(html || '<div class="text-secondary small p-2">No campaign sequence found.</div>');
                }
                function load(fresh) {
                    $list.html('<div class="vds-loading p-2"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading Keap\'s campaigns…</div>');
                    call('GET', listsUrl, { what: 'campaigns', fresh: fresh ? 1 : 0 }, null, { quiet: true, quietError: true }).then(function (r) {
                        if (!r.success) { $list.html('<div class="text-danger small p-2">' + esc(r.message) + '</div>'); return; }
                        all = r.data.items || [];
                        show();
                    });
                }
                $q.val('').off('input').on('input', show);
                m.$.find('[data-vds=fresh]').off('click').on('click', function () { load(true); });
                $list.off('click').on('click', 'button[data-s]', function () {
                    var $b = $(this);
                    done = true; m.hide();
                    resolve({ campaignId: String($b.data('c')), campaignName: String($b.data('cn')), sequenceId: String($b.data('s')), sequenceName: String($b.data('sn')) });
                });
                m.$.off('hidden.bs.modal').on('hidden.bs.modal', function () { if (!done) resolve(null); });
                load(false);
                m.show();
            });
        }

        function badge(map, key) {
            var b = map[key] || [key, 'bg-light text-dark'];
            return '<span class="badge ' + b[1] + '">' + esc(b[0]) + '</span>';
        }

        /** An ISO time as a short local date ("Jan 5, 2027, 10:00 AM"). */
        function date(iso, withTime) {
            if (!iso) return '';
            var d = new Date(iso);
            if (isNaN(d.getTime())) return esc(iso);
            var o = { year: 'numeric', month: 'short', day: 'numeric' };
            if (withTime !== false) { o.hour = 'numeric'; o.minute = '2-digit'; }
            return esc(d.toLocaleString('en-US', o));
        }

        /** Plain words with line breaks, addresses as links. */
        function text(s) {
            return esc(s).replace(/(https?:\/\/[^\s<]+)/g, function (u) {
                return '<a href="' + u + '" target="_blank" rel="noopener noreferrer">' + u + '</a>';
            }).replace(/\n/g, '<br>');
        }

        function copy(value) {
            var done = function () { toastr.success('Copied.'); };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value).then(done);
            } else {
                var $t = $('<textarea>').val(value).css({ position: 'fixed', top: '-1000px' }).appendTo('body');
                $t[0].select();
                try { document.execCommand('copy'); done(); } catch (e) { /* the box shows it */ }
                $t.remove();
            }
        }

        return {
            esc: esc, get: function (url, data, $btn, opts) { return call('GET', url, data, $btn, opts); },
            post: function (url, data, $btn, opts) { return call('POST', url, data, $btn, opts); },
            confirm: confirm, ask: ask, pickTag: pickTag, pickSequence: pickSequence,
            status: function (s) { return badge(STATUS, s); }, priority: function (p) { return badge(PRIORITY, p); }, action: function (s) { return badge(ACTION, s); },
            date: date, text: text, copy: copy, STATUS: STATUS, PRIORITY: PRIORITY,
        };
    })();
</script>
