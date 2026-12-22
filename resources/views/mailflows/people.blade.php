@extends('layouts.master')

@section('title') People - Email flows - {{ $a['name'] }} @endsection

@section('css')
@include('mailflows._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') {{ $a['crumb'] }} @endslot
        @slot('title') Email flows: people @endslot
    @endcomponent

    <div id="mf">
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
                    <div class="d-flex flex-wrap gap-2 align-items-end">
                        <div>
                            <label for="fQ" class="form-label small text-secondary mb-1">Search</label>
                            <input type="search" class="form-control" id="fQ" placeholder="Name or email">
                        </div>
                        <div>
                            <label for="fFlow" class="form-label small text-secondary mb-1">Flow</label>
                            <select class="form-select" id="fFlow">
                                <option value="">Every flow</option>
                                @foreach ($flows as $f)
                                    <option value="{{ $f->id }}" @selected((int) request('flow') === (int) $f->id)>{{ $f->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="fShow" class="form-label small text-secondary mb-1">Show</label>
                            <select class="form-select" id="fShow">
                                <option value="">Everyone</option>
                                <option value="in">In a flow now</option>
                                <option value="labelled">With a label</option>
                                <option value="unsubscribed">Unsubscribed</option>
                            </select>
                        </div>
                    </div>
                    <a href="{{ $urls['flows'] }}" class="btn btn-light"><i class="bx bx-list-ul me-1"></i>All flows</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="text-dark">Person</th>
                                <th class="text-dark">From</th>
                                <th class="text-dark">In flows</th>
                                <th class="text-dark">Emails</th>
                                <th class="text-dark">Last email</th>
                                <th class="text-dark text-end"></th>
                            </tr>
                        </thead>
                        <tbody id="rows"><tr><td colspan="6" class="text-center text-secondary py-4">Loading&hellip;</td></tr></tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-2">
                    <small class="text-secondary" id="total"></small>
                    <div class="btn-group btn-group-sm">
                        <button type="button" class="btn btn-light" id="prev" aria-label="Previous page"><i class="bx bx-chevron-left"></i></button>
                        <button type="button" class="btn btn-light" id="next" aria-label="Next page"><i class="bx bx-chevron-right"></i></button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade mf-modal" id="personModal" tabindex="-1" aria-labelledby="personTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="personTitle">Person</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="personBody"></div>
                <div class="modal-footer" id="personFoot"></div>
            </div>
        </div>
    </div>

    <div class="modal fade mf-modal" id="mailModal" tabindex="-1" aria-labelledby="mailTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="mailTitle">Email</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="mailBody"></div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('mailflows._helpers')
    const U = @json($urls);
    let page = 1, pages = 1, timer = null, current = null;
    const STATUS = { active: 'bg-primary', done: 'bg-success', stopped: 'bg-secondary', failed: 'bg-danger' };

    function load() {
        $.get(U.people_data, { q: $('#fQ').val(), flow: $('#fFlow').val(), show: $('#fShow').val(), page: page }).done(function (res) {
            const d = res.data;
            pages = d.pages;
            $('#total').text(num(d.total) + ' ' + (d.total === 1 ? 'person' : 'people') + ' · page ' + d.page + ' of ' + d.pages);
            $('#prev').prop('disabled', d.page <= 1);
            $('#next').prop('disabled', d.page >= d.pages);
            $('#rows').html(d.people.length ? d.people.map(function (p) {
                return '<tr><td><strong class="text-dark">' + esc(p.name || p.email) + '</strong>'
                    + (p.label ? ' <span class="badge bg-warning text-dark">' + esc(p.label) + '</span>' : '')
                    + (p.unsubscribed ? ' <span class="badge bg-secondary">Unsubscribed</span>' : '')
                    + '<br><small class="text-secondary">' + esc(p.email) + '</small></td>'
                    + '<td class="text-dark small">' + esc(p.source) + '<br><small class="text-secondary">since ' + esc(p.since) + '</small></td>'
                    + '<td class="text-dark">' + num(p.inFlows) + '</td><td class="text-dark">' + num(p.emails) + '</td>'
                    + '<td class="text-secondary small">' + esc(p.lastEmail || '—') + '</td>'
                    + '<td class="text-end"><button type="button" class="btn btn-sm btn-light open-person" data-id="' + p.id + '"><i class="bx bx-history me-1"></i>Open</button></td></tr>';
            }).join('') : '<tr><td colspan="6">' + emptyBox('bx-user', 'Nobody here yet.', 'People show up as they go into a flow.') + '</td></tr>');
        }).fail(function (xhr) { fail(xhr, 'Could not load the people.'); });
    }

    function openPerson(id) {
        current = id;
        $('#personBody').html('<div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div>');
        $('#personFoot').html('<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>');
        $('#personModal').modal('show');
        $.get(U.person, { id: id }).done(function (res) {
            const p = res.data.person;
            $('#personTitle').text(p.name || p.email);
            let html = '<p class="text-dark mb-1">' + esc(p.email) + (p.label ? ' <span class="badge bg-warning text-dark">' + esc(p.label) + '</span>' : '')
                + (p.unsubscribed ? ' <span class="badge bg-secondary">Unsubscribed</span>' : '') + '</p>'
                + '<p class="small text-secondary">' + esc(p.source) + '</p>';
            const facts = Object.keys(p.data || {}).filter((k) => !['account_id', 'inquiry_id'].includes(k));
            if (facts.length) {
                html += '<div class="small mb-3">' + facts.map((k) => '<span class="badge bg-light text-dark me-1 mb-1">' + esc(k.replace(/_/g, ' ')) + ': ' + esc(p.data[k]) + '</span>').join('') + '</div>';
            }
            html += '<h6 class="text-dark mt-3">Flows</h6>' + (res.data.runs.length ? res.data.runs.map(function (r) {
                return '<div class="border rounded p-2 mb-2"><div class="d-flex justify-content-between gap-2"><div><strong class="text-dark">' + esc(r.flow) + '</strong> '
                    + '<span class="badge ' + (STATUS[r.status] || 'bg-light text-dark') + '">' + esc(r.status) + '</span>'
                    + '<br><small class="text-secondary">Went in ' + esc(r.entered) + (r.step ? ' · now at ' + esc(r.step) : '') + (r.next ? ' · next look ' + esc(r.next) : '') + (r.outcome ? ' · ' + esc(r.outcome) : '') + '</small></div>'
                    + (r.status === 'active' ? '<button type="button" class="btn btn-sm btn-outline-danger stop-run" data-run="' + r.id + '">Take out</button>' : '') + '</div>'
                    + '<div class="trail mt-2">' + r.trail.slice(0, 12).map((t) => '<div><span>' + esc(t.at) + '</span><small class="text-dark">' + esc(t.text) + '</small></div>').join('') + '</div></div>';
            }).join('') : '<p class="text-secondary small">Not in any flow.</p>');
            html += '<h6 class="text-dark mt-3">Emails</h6>' + (res.data.sends.length ? '<div class="table-responsive"><table class="table table-sm mb-0"><tbody>' + res.data.sends.map(function (s) {
                return '<tr><td class="text-secondary small text-nowrap">' + esc(s.at) + '</td><td><a href="#" class="open-mail text-dark" data-id="' + s.id + '">' + esc(s.subject) + '</a>'
                    + '<br><small class="text-secondary">' + esc(s.flow) + '</small>' + (s.error ? '<br><small class="text-danger">' + esc(s.error) + '</small>' : '') + '</td>'
                    + '<td class="small text-nowrap">' + (s.status === 'failed' ? '<span class="badge bg-danger">Failed</span>' : (s.clicked ? '<span class="badge bg-success">Clicked</span>' : (s.opened ? '<span class="badge bg-info text-white">Opened</span>' : '<span class="badge bg-light text-dark">Sent</span>'))) + '</td></tr>';
            }).join('') + '</tbody></table></div>' : '<p class="text-secondary small">No emails yet.</p>');
            $('#personBody').html(html);
            $('#personFoot').html((p.unsubscribed
                ? '<button type="button" class="btn btn-outline-primary sub-person" data-sub="1">Let them get emails again</button>'
                : '<button type="button" class="btn btn-outline-danger sub-person" data-sub="0">Unsubscribe them</button>')
                + '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>');
        }).fail(function (xhr) { fail(xhr, 'Could not load the person.'); });
    }

    $(document).on('click', '.open-person', function () { openPerson($(this).data('id')); });
    $(document).on('click', '.stop-run', function () {
        const $b = $(this);
        busy($b, true, '');
        post(U.run_stop, { id: $b.data('run') }).done(function (res) { toastr.success(res.message); openPerson(current); load(); })
            .fail(function (xhr) { fail(xhr, 'Could not take them out.'); busy($b, false); });
    });
    $(document).on('click', '.sub-person', function () {
        const $b = $(this);
        busy($b, true, '');
        post(U.person_subscribe, { id: current, subscribed: $b.data('sub') }).done(function (res) { toastr.success(res.message); openPerson(current); load(); })
            .fail(function (xhr) { fail(xhr, 'Could not change it.'); busy($b, false); });
    });
    $(document).on('click', '.open-mail', function (e) {
        e.preventDefault();
        $.get(U.send, { id: $(this).data('id') }).done(function (res) {
            $('#mailTitle').text(res.data.subject);
            $('#mailBody').empty().append('<p class="small text-secondary">To ' + esc(res.data.to) + ' · ' + esc(res.data.at) + '</p>').append(mailFrame(res.data.html));
            $('#mailModal').modal('show');
        }).fail(function (xhr) { fail(xhr, 'Could not open the email.'); });
    });

    $('#fQ').on('input', function () { clearTimeout(timer); timer = setTimeout(function () { page = 1; load(); }, 350); });
    $('#fFlow, #fShow').on('change', function () { page = 1; load(); });
    $('#prev').on('click', function () { if (page > 1) { page--; load(); } });
    $('#next').on('click', function () { if (page < pages) { page++; load(); } });
    load();
});
</script>
@endsection
