@extends('layouts.master')

@section('title') Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Email support @endslot
    @endcomponent

    <div class="vd vds">
        @include('vd::support._top')

        @if ($installed)
            @if (! $mailReady)
                <div class="alert alert-info text-dark" role="alert">
                    <i class="bx bx-envelope me-2"></i>No support mailbox yet. Add its IMAP and SMTP settings in
                    <a href="{{ route('vd-support.settings') }}" class="alert-link">Settings</a>: every email to it becomes a ticket here.
                </div>
            @elseif (! $mailOn)
                <div class="alert alert-warning text-dark" role="alert">
                    <i class="bx bx-pause-circle me-2"></i>Reading the mailbox is switched off, so no new email comes in.
                    <a href="{{ route('vd-support.settings') }}" class="alert-link">Switch it on in Settings</a>.
                </div>
            @endif

            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <h4 class="card-title mb-0 me-auto">Tickets</h4>
                        <button type="button" class="btn btn-primary btn-sm" id="vdsNew"><i class="bx bx-edit me-1"></i>New email</button>
                    </div>

                    <div class="vds-pills mb-2" id="vdsPills">
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="ours">Waiting for us<span class="badge bg-danger text-white" data-count="waiting_for_us">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="active">Not solved<span class="badge bg-light text-dark" data-count="active">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="new">New<span class="badge bg-light text-dark" data-count="new">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="open">Open<span class="badge bg-light text-dark" data-count="open">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="waiting">Waiting on customer<span class="badge bg-light text-dark" data-count="waiting">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="solved">Solved<span class="badge bg-light text-dark" data-count="solved">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="closed">Closed<span class="badge bg-light text-dark" data-count="closed">0</span></button>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-status="all">All<span class="badge bg-light text-dark" data-count="all">0</span></button>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text"><i class="bx bx-search"></i></span>
                                <input type="search" class="form-control" id="vdsQ" placeholder="A ticket number, an email, a name or words in the emails">
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <select class="form-select form-select-sm" id="vdsAssignee" aria-label="Given to">
                                <option value="">Given to anyone</option>
                                <option value="me">Mine</option>
                                <option value="none">Given to no one</option>
                                @foreach ($users as $u)
                                    <option value="{{ $u['id'] }}">{{ $u['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-2">
                            <select class="form-select form-select-sm" id="vdsPriority" aria-label="Priority">
                                <option value="">Any priority</option>
                                @foreach (\App\Modules\VetDentistry\Models\VdSupportTicket::PRIORITIES as $k => $label)
                                    <option value="{{ $k }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2 d-flex align-items-center">
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" id="vdsUnread">
                                <label class="form-check-label text-dark" for="vdsUnread">Unread only <span class="badge bg-light text-dark" data-count="unread">0</span></label>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th class="text-dark" style="width:1.2rem"></th>
                                    <th class="text-dark">Ticket</th>
                                    <th class="text-dark">Customer</th>
                                    <th class="text-dark">Status</th>
                                    <th class="text-dark">Given to</th>
                                    <th class="text-dark text-end">Last email</th>
                                </tr>
                            </thead>
                            <tbody id="vdsRows">
                                <tr><td colspan="6" class="vds-loading py-4 text-center"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="text-center mt-3">
                        <button type="button" class="btn btn-light btn-sm d-none" id="vdsMore">Show more</button>
                    </div>
                </div>
            </div>

            {{-- New email --}}
            <div class="modal fade" id="vdsNewModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title text-dark"><i class="bx bx-edit me-1"></i>New email</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="text-secondary small">This starts a ticket with your email as its first draft. It is sent only when you press Approve and send on the ticket's page.</p>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="vdsNewEmail">Their email <span class="text-danger">*</span></label>
                                    <input type="email" class="form-control" id="vdsNewEmail" maxlength="190">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="vdsNewName">Their name</label>
                                    <input type="text" class="form-control" id="vdsNewName" maxlength="190">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="vdsNewSubject">Subject <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="vdsNewSubject" maxlength="200">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="vdsNewBody">Email</label>
                                    <textarea class="form-control" id="vdsNewBody" rows="7" maxlength="20000" placeholder="Hi {customer.first_name}, …"></textarea>
                                    <div class="form-text">You can use merge fields like {customer.first_name} and {ticket.number}, and change it on the ticket's page.</div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="vdsNewGo"><i class="bx bx-right-arrow-alt me-1"></i>Start the ticket</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@include('vd::support._js')
@if ($installed)
<script>
    (function () {
        var urls = @json($urls);
        var esc = vds.esc;
        var state = { status: 'active', page: 1, loading: false };
        var saved = {};
        try { saved = JSON.parse(localStorage.getItem('vdsTicketsFilter') || '{}') || {}; } catch (e) { saved = {}; }
        if (saved.status) state.status = saved.status;
        $('#vdsAssignee').val(saved.assignee || '');
        $('#vdsPriority').val(saved.priority || '');
        $('#vdsUnread').prop('checked', !!saved.unread);

        function filters() {
            return { status: state.status, q: $.trim($('#vdsQ').val()), assignee: $('#vdsAssignee').val(), priority: $('#vdsPriority').val(), unread: $('#vdsUnread').is(':checked') ? 1 : '' };
        }

        function pills(counts) {
            counts = counts || {};
            var active = (counts.new || 0) + (counts.open || 0) + (counts.waiting || 0);
            $('[data-count]').each(function () {
                var k = $(this).data('count');
                $(this).text(k === 'active' ? active : (counts[k] || 0));
            });
            $('#vdsPills .btn').each(function () {
                var on = $(this).data('status') === state.status;
                $(this).toggleClass('btn-primary', on).toggleClass('btn-outline-primary', !on);
            });
        }

        function row(t) {
            var tags = (t.tags || []).map(function (x) { return '<span class="vds-tag">' + esc(x) + '</span>'; }).join('');
            var ai = t.aiReady ? ' <span class="badge bg-info text-white" title="The AI wrote a reply: it waits for your approval"><i class="bx bx-bot"></i> Draft ready</span>'
                : (t.aiState === 'working' ? ' <span class="badge bg-light text-dark"><i class="bx bx-loader-alt bx-spin"></i> AI writing</span>' : '');
            var who = t.lastFrom === 'customer' ? '<i class="bx bx-reply text-danger" title="The customer wrote last"></i> ' : '';
            return '<tr class="vds-row' + (t.unread ? ' vds-unread' : '') + '" data-url="' + esc(t.url) + '">'
                + '<td>' + (t.unread ? '<span class="vds-dot" title="Unread"></span>' : '') + '</td>'
                + '<td><div class="vds-subj text-dark">' + who + esc(t.subject || '(no subject)') + ai
                + (t.priority === 'high' || t.priority === 'urgent' ? ' ' + vds.priority(t.priority) : '') + '</div>'
                + '<div class="vds-preview">' + esc(t.preview) + '</div>'
                + '<div><span class="vds-num text-secondary">' + esc(t.number) + '</span> <small class="text-secondary">· ' + esc(t.count) + ' email' + (t.count === 1 ? '' : 's') + '</small> ' + tags + '</div></td>'
                + '<td><div class="text-dark">' + esc(t.name || '') + '</div><small class="text-secondary">' + esc(t.email) + '</small></td>'
                + '<td>' + vds.status(t.status) + '</td>'
                + '<td class="text-dark">' + (t.assignee ? esc(t.assignee) : '<span class="text-secondary">No one</span>') + '</td>'
                + '<td class="text-end text-secondary small text-nowrap">' + esc(t.at) + '</td></tr>';
        }

        function load(more) {
            if (state.loading) return;
            state.loading = true;
            state.page = more ? state.page + 1 : 1;
            var f = filters();
            localStorage.setItem('vdsTicketsFilter', JSON.stringify({ status: f.status, assignee: f.assignee, priority: f.priority, unread: f.unread }));
            vds.get(urls.data, $.extend({ page: state.page }, f), more ? $('#vdsMore') : null, { quiet: true }).then(function (r) {
                state.loading = false;
                if (!r.success) {
                    if (!more) $('#vdsRows').html('<tr><td colspan="6" class="text-danger text-center py-4">' + esc(r.message) + '</td></tr>');
                    return;
                }
                pills(r.data.counts);
                var items = r.data.items || [];
                var html = items.map(row).join('');
                if (!more) {
                    $('#vdsRows').html(html || '<tr><td colspan="6"><div class="vd-empty"><i class="bx bx-envelope-open text-secondary"></i>'
                        + '<p class="text-dark mt-2 mb-1">No ticket here.</p><small class="text-secondary">'
                        + (f.q ? 'Nothing matches "' + esc(f.q) + '".' : 'Emails to the support mailbox show here as tickets.') + '</small></div></td></tr>');
                } else {
                    $('#vdsRows').append(html);
                }
                $('#vdsMore').toggleClass('d-none', !r.data.more);
            });
        }

        $('#vdsRows').on('click', '.vds-row', function (e) {
            if ($(e.target).closest('a, button').length) return;
            var url = $(this).data('url');
            if (e.ctrlKey || e.metaKey) { window.open(url, '_blank'); } else { window.location.href = url; }
        });
        $('#vdsPills').on('click', '.btn', function () { state.status = $(this).data('status'); load(false); });
        var timer = null;
        $('#vdsQ').on('input', function () { clearTimeout(timer); timer = setTimeout(function () { load(false); }, 350); });
        $('#vdsAssignee, #vdsPriority, #vdsUnread').on('change', function () { load(false); });
        $('#vdsMore').on('click', function () { load(true); });

        // every minute, when the page is open and no more pages were loaded
        setInterval(function () { if (!document.hidden && state.page === 1) load(false); }, 60000);

        $('#vdsNew').on('click', function () { $('#vdsNewModal').modal('show'); });
        $('#vdsNewGo').on('click', function () {
            vds.post(urls.new, { email: $('#vdsNewEmail').val(), name: $('#vdsNewName').val(), subject: $('#vdsNewSubject').val(), body: $('#vdsNewBody').val() }, $(this))
                .then(function (r) { if (r.success && r.data.url) window.location.href = r.data.url; });
        });

        load(false);
    })();
</script>
@endif
@endsection
