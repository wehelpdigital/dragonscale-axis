@extends('layouts.master')

@section('title') Keap explorer · Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Keap explorer @endslot
    @endcomponent

    <div class="vd vds">
        @include('vd::support._top')

        @if ($installed && ! $keapReady)
            <div class="card">
                <div class="card-body">
                    <div class="vd-empty">
                        <i class="bx bx-id-card text-secondary"></i>
                        <p class="text-dark mt-2 mb-1">Keap is not connected yet.</p>
                        <small class="text-secondary">Add a Keap Service Account Key in Settings, then look up any customer here.</small>
                        <div class="mt-3"><a href="{{ $urls['settings'] }}" class="btn btn-primary btn-sm"><i class="bx bx-cog me-1"></i>Settings</a></div>
                    </div>
                </div>
            </div>
        @elseif ($installed)
            <ul class="nav nav-pills mb-3" id="vdsKTabs">
                <li class="nav-item"><button type="button" class="nav-link active" data-k="contacts"><i class="bx bx-user me-1"></i>Contacts</button></li>
                <li class="nav-item"><button type="button" class="nav-link" data-k="tags"><i class="bx bx-purchase-tag me-1"></i>Tags</button></li>
                <li class="nav-item"><button type="button" class="nav-link" data-k="campaigns"><i class="bx bx-git-branch me-1"></i>Campaigns</button></li>
            </ul>

            <div data-kpane="contacts">
                <div class="row g-3">
                    <div class="col-lg-4">
                        <div class="card">
                            <div class="card-body">
                                <form id="vdsKSearch" class="mb-3" autocomplete="off">
                                    <label class="form-label text-dark" for="vdsKQ">Find a contact</label>
                                    <div class="input-group">
                                        <input type="search" class="form-control" id="vdsKQ" maxlength="120" value="{{ $q }}" placeholder="Email, name or Keap id">
                                        <button type="submit" class="btn btn-primary" id="vdsKGo"><i class="bx bx-search"></i></button>
                                    </div>
                                    <div class="form-text">Part of an email works (e.g. "rhea@"). Names look for the first or last name.</div>
                                </form>
                                <div id="vdsKResults" class="list-group list-group-flush"></div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-8">
                        <div id="vdsKContact">
                            <div class="card"><div class="card-body"><div class="vd-empty">
                                <i class="bx bx-user-circle text-secondary"></i>
                                <p class="text-dark mt-2 mb-1">Look up a customer.</p>
                                <small class="text-secondary">See their details, tags, orders, subscriptions and notes, and change their tags or campaigns.</small>
                            </div></div></div>
                        </div>
                    </div>
                </div>
            </div>

            <div data-kpane="tags" class="d-none">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                            <h4 class="card-title mb-0 me-auto">Tags <small class="text-secondary fw-normal" id="vdsTagTotal"></small></h4>
                            <input type="search" class="form-control form-control-sm w-auto" id="vdsTagQ" placeholder="Find a tag">
                            <button type="button" class="btn btn-light btn-sm" id="vdsTagFresh" title="Read the tags from Keap again"><i class="bx bx-refresh"></i></button>
                        </div>
                        <div class="table-responsive vds-scroll" style="max-height:36rem">
                            <table class="table table-sm mb-0">
                                <thead><tr><th class="text-dark">Id</th><th class="text-dark">Name</th><th class="text-dark">Category</th><th class="text-dark">About</th></tr></thead>
                                <tbody id="vdsTagRows"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div data-kpane="campaigns" class="d-none">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <h4 class="card-title mb-0 me-auto">Campaigns and their sequences</h4>
                            <button type="button" class="btn btn-light btn-sm" id="vdsCampFresh" title="Read the campaigns from Keap again"><i class="bx bx-refresh"></i></button>
                        </div>
                        <p class="text-secondary small">To put a customer in a sequence, open their contact and press Add to a campaign.</p>
                        <div id="vdsCampaigns"></div>
                    </div>
                </div>
            </div>
        @endif

        <div class="modal fade" id="vdsLinkModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark"><i class="bx bx-key me-1"></i>Password link</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark mb-2" id="vdsLinkFor"></p>
                        <div class="vd-code vds-link-box mb-2" id="vdsLinkUrl"></div>
                        <small class="text-secondary">Anyone with this link can set the password: send it only to that address.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-primary" id="vdsLinkCopy"><i class="bx bx-copy me-1"></i>Copy</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('vd::support._js')
@if ($installed && $keapReady)
<script>
    (function () {
        var urls = @json($urls);
        var courseReady = @json((bool) $courseSite);
        var esc = vds.esc, current = null;

        $('#vdsKTabs .nav-link').on('click', function () {
            $('#vdsKTabs .nav-link').removeClass('active');
            $(this).addClass('active');
            var k = $(this).data('k');
            $('[data-kpane]').addClass('d-none');
            $('[data-kpane=' + k + ']').removeClass('d-none');
            if (k === 'tags' && !$('#vdsTagRows').children().length) loadTags(false);
            if (k === 'campaigns' && !$('#vdsCampaigns').children().length) loadCampaigns(false);
        });

        // ------------------------------------------------------------ contacts

        function search() {
            var q = $.trim($('#vdsKQ').val());
            if (q.length < 2) { toastr.error('Type an email, a name or a Keap id.'); return; }
            history.replaceState(null, '', '?q=' + encodeURIComponent(q));
            $('#vdsKResults').html('<div class="vds-loading p-2"><i class="bx bx-loader-alt bx-spin me-1"></i>Asking Keap…</div>');
            vds.get(urls.search, { q: q }, $('#vdsKGo'), { quiet: true, quietError: true }).then(function (r) {
                if (!r.success) { $('#vdsKResults').html('<div class="text-danger small p-2">' + esc(r.message) + '</div>'); return; }
                var items = r.data.items || [];
                if (!items.length) { $('#vdsKResults').html('<div class="text-secondary small p-2">No contact found.</div>'); return; }
                $('#vdsKResults').html(items.map(function (c) {
                    return '<button type="button" class="list-group-item list-group-item-action vds-kc" data-id="' + esc(c.id) + '">'
                        + '<div class="text-dark">' + esc(c.name || '(no name)') + ' <small class="text-secondary">#' + esc(c.id) + '</small></div>'
                        + '<small class="text-secondary">' + esc(c.email) + (c.tickets ? ' · ' + c.tickets + ' ticket' + (c.tickets === 1 ? '' : 's') : '') + '</small></button>';
                }).join(''));
                if (items.length === 1) open(items[0].id);
            });
        }
        $('#vdsKSearch').on('submit', function (e) { e.preventDefault(); search(); });
        $('#vdsKResults').on('click', '.vds-kc', function () {
            $('#vdsKResults .vds-kc').removeClass('active');
            $(this).addClass('active');
            open(String($(this).data('id')));
        });

        function open(id, fresh) {
            $('#vdsKContact').html('<div class="card"><div class="card-body vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the contact…</div></div>');
            vds.get(urls.contact, { id: id, fresh: fresh ? 1 : 0 }, null, { quiet: true, quietError: true }).then(function (r) {
                if (!r.success) { $('#vdsKContact').html('<div class="card"><div class="card-body text-danger">' + esc(r.message) + '</div></div>'); return; }
                current = r.data;
                var q = new URLSearchParams(location.search);
                q.set('id', id);
                history.replaceState(null, '', '?' + q.toString());
                show(r.data);
            });
        }

        function table(head, rows) {
            return '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr>' + head.map(function (h) { return '<th class="text-dark">' + esc(h) + '</th>'; }).join('')
                + '</tr></thead><tbody>' + rows.join('') + '</tbody></table></div>';
        }

        function show(d) {
            var c = d.contact, html = '';
            html += '<div class="card mb-3"><div class="card-body">'
                + '<div class="d-flex flex-wrap align-items-start gap-2 mb-2"><div class="me-auto"><h4 class="card-title mb-0 text-dark">' + esc(c.name || '(no name)') + '</h4>'
                + '<small class="text-secondary">Keap contact #' + esc(c.id) + (c.created ? ' · since ' + vds.date(c.created, false) : '') + (c.updated ? ' · changed ' + vds.date(c.updated) : '') + '</small></div>'
                + (c.url ? '<a class="btn btn-light btn-sm" href="' + esc(c.url) + '" target="_blank" rel="noopener"><i class="bx bx-link-external me-1"></i>Open in Keap</a>' : '')
                + '<button type="button" class="btn btn-light btn-sm" id="vdsKFresh" title="Read again"><i class="bx bx-refresh"></i></button></div>'
                + '<div class="d-flex flex-wrap gap-2 mb-3">'
                + '<button type="button" class="btn btn-soft-primary btn-sm" id="vdsKApply"><i class="bx bx-purchase-tag me-1"></i>Apply a tag</button>'
                + '<button type="button" class="btn btn-soft-primary btn-sm" id="vdsKSeq"><i class="bx bx-git-branch me-1"></i>Add to a campaign</button>'
                + '<button type="button" class="btn btn-soft-primary btn-sm" id="vdsKNote"><i class="bx bx-note me-1"></i>Add a note</button>'
                + (courseReady ? '<button type="button" class="btn btn-soft-primary btn-sm" id="vdsKLink"><i class="bx bx-key me-1"></i>Password link</button>'
                    + '<a class="btn btn-soft-primary btn-sm" href="' + esc(urls.access) + '?email=' + encodeURIComponent(c.email) + '"><i class="bx bx-book-open me-1"></i>Course access</a>' : '')
                + '</div><dl class="vds-kv">';
            html += '<dt>Emails</dt><dd>' + ((c.emails || []).map(function (e) { return esc(e.email) + ' <small class="text-secondary">' + esc(e.field) + '</small>'; }).join('<br>') || '<span class="text-secondary">None</span>') + '</dd>';
            if ((c.phones || []).length) html += '<dt>Phones</dt><dd>' + c.phones.map(function (p) { return esc(p.number) + ' <small class="text-secondary">' + esc(p.type || p.field) + '</small>'; }).join('<br>') + '</dd>';
            (c.addresses || []).forEach(function (a) {
                var line = [a.line1, a.line2, a.locality, a.region, a.postal_code, a.country_code].filter(Boolean).join(', ');
                if (line) html += '<dt>Address <small>' + esc(a.field) + '</small></dt><dd>' + esc(line) + '</dd>';
            });
            [['company', 'Company'], ['job_title', 'Job title'], ['website', 'Website'], ['birth_date', 'Birthday'], ['preferred_name', 'Goes by'], ['time_zone', 'Time zone']].forEach(function (f) {
                if (c[f[0]]) html += '<dt>' + f[1] + '</dt><dd>' + esc(c[f[0]]) + '</dd>';
            });
            html += '</dl></div></div>';

            html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">Tags (' + (c.tags || []).length + ')</h5>'
                + ((c.tags || []).map(function (g) {
                    return '<span class="vds-tag">' + esc(g.name || ('Tag ' + g.id)) + ' <small>#' + esc(g.id) + (g.applied ? ' · ' + vds.date(g.applied) : '') + '</small>'
                        + '<button type="button" class="vds-ktag-x" data-id="' + esc(g.id) + '" data-name="' + esc(g.name) + '" title="Remove this tag"><i class="bx bx-x"></i></button></span>';
                }).join('') || '<p class="text-secondary mb-0">No tag.</p>') + '</div></div>';

            if ((c.custom_fields || []).length) {
                html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">Custom fields</h5><dl class="vds-kv">'
                    + c.custom_fields.map(function (f) { return '<dt>' + esc(f.label) + '</dt><dd>' + esc(f.value) + '</dd>'; }).join('') + '</dl></div></div>';
            }

            html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">Orders</h5>'
                + (d.ordersError ? '<p class="text-danger small">' + esc(d.ordersError) + '</p>' : '')
                + ((d.orders || []).length ? table(['Date', 'Order', 'Items', 'Total', 'Paid', 'Due', 'Status'], d.orders.map(function (o) {
                    return '<tr><td class="text-dark text-nowrap">' + vds.date(o.date, false) + '</td><td class="text-dark">' + esc(o.title || o.id) + (o.invoice ? ' <small class="text-secondary">#' + esc(o.invoice) + '</small>' : '') + '</td>'
                        + '<td class="text-secondary small">' + esc((o.items || []).map(function (i) { return (i.quantity > 1 ? i.quantity + ' × ' : '') + i.name; }).join(', ')) + '</td>'
                        + '<td class="text-dark">' + esc(o.total) + '</td><td class="text-dark">' + esc(o.paid) + '</td><td class="text-dark">' + esc(o.due) + '</td>'
                        + '<td><span class="badge bg-light text-dark">' + esc(o.status) + '</span>' + (o.refund && o.refund !== 'NOT_REFUNDED' ? ' <span class="badge bg-warning text-dark">' + esc(o.refund) + '</span>' : '') + '</td></tr>';
                })) : (d.ordersError ? '' : '<p class="text-secondary mb-0">No order.</p>')) + '</div></div>';

            html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">Subscriptions</h5>'
                + (d.subscriptionsError ? '<p class="text-danger small">' + esc(d.subscriptionsError) + '</p>' : '')
                + ((d.subscriptions || []).length ? table(['Product', 'Amount', 'Every', 'Started', 'Next bill', 'Status'], d.subscriptions.map(function (s) {
                    return '<tr><td class="text-dark">#' + esc(s.productId) + '</td><td class="text-dark">' + esc(s.amount) + '</td><td class="text-dark">' + esc(s.cycle) + '</td>'
                        + '<td class="text-dark">' + vds.date(s.start, false) + '</td><td class="text-dark">' + vds.date(s.nextBill, false) + '</td>'
                        + '<td>' + (s.active ? '<span class="badge bg-success text-white">Active</span>' : '<span class="badge bg-secondary text-white">Stopped</span>' + (s.stopped ? ' <small class="text-secondary">' + esc(s.stopped) + '</small>' : '')) + '</td></tr>';
                })) : (d.subscriptionsError ? '' : '<p class="text-secondary mb-0">No subscription.</p>')) + '</div></div>';

            html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">Notes</h5>'
                + (d.notesError ? '<p class="text-danger small">' + esc(d.notesError) + '</p>' : '')
                + ((d.notes || []).map(function (n) {
                    return '<div class="vds-msg vds-note"><div class="vds-msg-head"><strong class="text-dark">' + esc(n.title || 'Note') + '</strong><span class="ms-auto text-secondary">' + vds.date(n.created) + '</span></div>'
                        + '<div class="vds-msg-body vds-pre">' + vds.text(n.text) + '</div></div>';
                }).join('') || (d.notesError ? '' : '<p class="text-secondary mb-0">No note.</p>')) + '</div></div>';

            if ((d.tickets || []).length) {
                html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">Support tickets</h5>' + d.tickets.map(function (t) {
                    return '<div class="small mb-1"><a class="vds-num" href="' + esc(t.url) + '">' + esc(t.number) + '</a> <span class="text-dark">' + esc(t.subject) + '</span> <span class="text-secondary">· ' + esc(t.status) + '</span></div>';
                }).join('') + '</div></div>';
            }
            $('#vdsKContact').html(html);
        }

        function kAct(payload, $btn) {
            return vds.post(urls.act, payload, $btn).then(function (r) {
                if (r.success && r.data.contact && current) { current.contact = r.data.contact; show(current); }
                return r;
            });
        }

        $(document).on('click', '#vdsKFresh', function () { if (current) open(current.contact.id, true); });
        $(document).on('click', '#vdsKApply', function () {
            var c = current.contact;
            vds.pickTag(urls.lists, 'Apply a tag to ' + (c.name || c.email), (c.tags || []).map(function (g) { return String(g.id); })).then(function (tag) {
                if (!tag) return;
                vds.confirm({ title: 'Apply this tag?', body: '<p class="mb-0">Apply <strong>' + esc(tag.name) + '</strong> to ' + esc(c.name || c.email) + ' in Keap. Campaigns that start with this tag start for them.</p>', ok: 'Apply the tag' })
                    .then(function (y) { if (y) kAct({ action: 'apply_tag', contactId: c.id, tagId: tag.id }); });
            });
        });
        $(document).on('click', '.vds-ktag-x', function () {
            var c = current.contact, id = String($(this).data('id')), name = String($(this).data('name'));
            vds.confirm({ title: 'Remove this tag?', body: '<p class="mb-0">Remove <strong>' + esc(name) + '</strong> from ' + esc(c.name || c.email) + ' in Keap.</p>', ok: 'Remove the tag', danger: true })
                .then(function (y) { if (y) kAct({ action: 'remove_tag', contactId: c.id, tagId: id }); });
        });
        $(document).on('click', '#vdsKSeq', function () {
            var c = current.contact;
            vds.pickSequence(urls.lists).then(function (s) {
                if (!s) return;
                vds.confirm({ title: 'Put them in this sequence?', body: '<p class="mb-0">Put ' + esc(c.name || c.email) + ' in <strong>' + esc(s.campaignName) + ' › ' + esc(s.sequenceName) + '</strong>. Keap may send them its emails.</p>', ok: 'Put them in it' })
                    .then(function (y) { if (y) kAct({ action: 'add_sequence', contactId: c.id, campaignId: s.campaignId, sequenceId: s.sequenceId }); });
            });
        });
        $(document).on('click', '#vdsKNote', function () {
            var c = current.contact;
            vds.ask({ title: 'A note on ' + (c.name || c.email), help: 'Kept on the contact in Keap.', ok: 'Add the note' }).then(function (text) {
                if (text) kAct({ action: 'add_note', contactId: c.id, title: 'Note from DS AXIS', text: text }).then(function (r) { if (r.success) open(c.id, true); });
            });
        });
        $(document).on('click', '#vdsKLink', function () {
            var c = current.contact, emails = (c.emails || []).map(function (e) { return e.email; });
            if (!emails.length) { toastr.error('This contact has no email.'); return; }
            var body = '<p class="mb-2">A link to set a new password on the course site. Anyone with it can use it, so send it only to that address.</p>'
                + '<select class="form-select" id="vdsKLinkEmail">' + emails.map(function (e) { return '<option>' + esc(e) + '</option>'; }).join('') + '</select>';
            vds.confirm({ title: 'Make a password link?', body: body, ok: 'Make the link' }).then(function (y) {
                if (!y) return;
                var email = $('#vdsKLinkEmail').val() || emails[0];
                vds.post(urls.act, { action: 'password_link', contactId: c.id, email: email }, $('#vdsKLink'), { quiet: true }).then(function (r) {
                    if (!r.success) return;
                    $('#vdsLinkFor').text('For ' + r.data.email + ' (it works ' + r.data.hours + ' hours):');
                    $('#vdsLinkUrl').text(r.data.url);
                    $('#vdsLinkCopy').off('click').on('click', function () { vds.copy(r.data.url); });
                    $('#vdsLinkModal').modal('show');
                });
            });
        });

        // ------------------------------------------------------------ tags and campaigns

        var tagTimer = null;
        function loadTags(fresh) {
            $('#vdsTagRows').html('<tr><td colspan="4" class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading Keap\'s tags…</td></tr>');
            vds.get(urls.lists, { what: 'tags', q: $.trim($('#vdsTagQ').val()), fresh: fresh ? 1 : 0 }, null, { quiet: true, quietError: true }).then(function (r) {
                if (!r.success) { $('#vdsTagRows').html('<tr><td colspan="4" class="text-danger">' + esc(r.message) + '</td></tr>'); return; }
                $('#vdsTagTotal').text(r.data.total ? '(' + r.data.total + ' in Keap)' : '');
                $('#vdsTagRows').html((r.data.items || []).map(function (t) {
                    return '<tr><td class="text-secondary vds-num">' + esc(t.id) + '</td><td class="text-dark">' + esc(t.name) + '</td><td class="text-secondary">' + esc(t.category) + '</td><td class="text-secondary small">' + esc(t.description) + '</td></tr>';
                }).join('') || '<tr><td colspan="4" class="text-secondary">No tag with those words.</td></tr>');
            });
        }
        $('#vdsTagQ').on('input', function () { clearTimeout(tagTimer); tagTimer = setTimeout(function () { loadTags(false); }, 300); });
        $('#vdsTagFresh').on('click', function () { loadTags(true); });

        function loadCampaigns(fresh) {
            $('#vdsCampaigns').html('<div class="vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading Keap\'s campaigns…</div>');
            vds.get(urls.lists, { what: 'campaigns', fresh: fresh ? 1 : 0 }, null, { quiet: true, quietError: true }).then(function (r) {
                if (!r.success) { $('#vdsCampaigns').html('<p class="text-danger">' + esc(r.message) + '</p>'); return; }
                $('#vdsCampaigns').html((r.data.items || []).map(function (c) {
                    return '<div class="vds-course"><div class="d-flex gap-2"><strong class="text-dark me-auto">' + esc(c.name) + ' <small class="text-secondary fw-normal">#' + esc(c.id) + '</small></strong>'
                        + (c.published ? '<span class="badge bg-success text-white">Published</span>' : '<span class="badge bg-warning text-dark">Not published</span>')
                        + ' <span class="badge bg-light text-dark">' + esc(c.active) + ' in it</span></div>'
                        + ((c.sequences || []).map(function (s) { return '<div class="small text-dark ps-3">› ' + esc(s.name) + ' <span class="text-secondary">#' + esc(s.id) + ' · ' + esc(s.active || 0) + ' in it</span></div>'; }).join('')
                            || '<div class="small text-secondary ps-3">No sequence.</div>') + '</div>';
                }).join('') || '<p class="text-secondary">No campaign.</p>');
            });
        }
        $('#vdsCampFresh').on('click', function () { loadCampaigns(true); });

        @if ($contactId)
            open(@json($contactId));
        @endif
        if ($.trim($('#vdsKQ').val()).length >= 2) search();
    })();
</script>
@endif
@endsection
