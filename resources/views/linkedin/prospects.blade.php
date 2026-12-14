@extends('layouts.master')

@section('title') LinkedIn Prospects @endsection

@section('css')
@include('linkedin._styles', ['tables' => true])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Prospects @endslot
    @endcomponent

    <div id="li">
        <div class="card">
            <div class="card-body">
                <div class="mb-3">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Prospects</h4>
                        <p class="text-secondary mb-0 small">Everyone your flows' LinkedIn searches found, and where each one is: waiting for a connect request, invited, connected, messaged or replied. Nobody is ever invited twice. Times are Philippine time.</p>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                        @include('linkedin._check-accepted')
                        <a href="{{ route('linkedin-prospects.export') }}" class="btn btn-outline-success" id="liExport"><i class="bx bx-download me-1"></i>Export CSV</a>
                    </div>
                    <div class="small text-secondary mt-1" id="liAcceptedNote"></div>
                </div>

                <div class="filters row g-2 mb-3" id="liFilters">
                    <div class="col-md-4 col-xl-3">
                        <label class="form-label" for="fFlow">Flow</label>
                        <select class="form-select" id="fFlow" data-filter="flowId">
                            <option value="">All flows</option>
                            @foreach ($flows as $f)
                                <option value="{{ $f->id }}">{{ $f->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($campaigns->isNotEmpty())
                        <div class="col-md-4 col-xl-3">
                            <label class="form-label" for="fCampaign">Old campaign search</label>
                            <select class="form-select" id="fCampaign" data-filter="campaignId">
                                <option value="">Any</option>
                                @foreach ($campaigns as $c)
                                    <option value="{{ $c->id }}">{{ $c->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="col-md-4 col-xl-3">
                        <label class="form-label" for="fStatus">Status</label>
                        <select class="form-select" id="fStatus" data-filter="status">
                            <option value="">Any status</option>
                            @foreach ($statuses as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-xl-4">
                        <label class="form-label" for="fSearch">Search</label>
                        <input type="text" class="form-control" id="fSearch" data-filter="q" placeholder="Name, headline, company or location">
                    </div>
                    <div class="col-md-3 col-xl-2 d-flex align-items-end">
                        <button type="button" class="btn btn-outline-secondary w-100" id="liClear"><i class="bx bx-x me-1"></i>Clear</button>
                    </div>
                </div>

                <div class="bar d-none" id="liBulk">
                    <span class="text-dark"><strong id="liBulkCount">0</strong> selected</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bulk="skip"><i class="bx bx-skip-next me-1"></i>Skip</button>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-bulk="requeue"><i class="bx bx-redo me-1"></i>Put back in line</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-bulk="delete"><i class="bx bx-trash me-1"></i>Remove</button>
                    <button type="button" class="btn btn-sm btn-link text-secondary" id="liBulkClear">Clear selection</button>
                </div>

                <div class="table-responsive">
                    <table id="liProspects" class="table table-hover align-middle nowrap w-100">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 2rem;"><input type="checkbox" class="form-check-input" id="liAll" aria-label="Select all on this page"></th>
                                <th>Person</th>
                                <th>Flow</th>
                                <th>Status</th>
                                <th>Level</th>
                                <th>Invited</th>
                                <th>Connected</th>
                                <th>Messaged</th>
                                <th>Replied</th>
                                <th>Found</th>
                                <th></th>
                            </tr>
                        </thead>
                    </table>
                </div>
                <p class="small text-secondary mt-2 mb-0">
                    <strong class="text-dark">Skip</strong> stops anything more going to that person.
                    <strong class="text-dark">Put back in line</strong> returns a skipped or failed person to where they were.
                    <strong class="text-dark">Mark as replied</strong> stops the follow-up when they answered somewhere else.
                    <strong class="text-dark">Remove</strong> deletes people nobody contacted yet.
                </p>
            </div>
        </div>
    </div>

    {{-- One person --}}
    <div class="modal fade li-modal" id="liPerson" tabindex="-1" aria-labelledby="liPersonTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
            <div class="modal-content">
                <div class="modal-header">
                    <div class="min-w-0">
                        <h5 class="modal-title text-dark" id="liPersonTitle">Prospect</h5>
                        <div class="small text-secondary" id="liPersonSub"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="liPersonBody"><div class="skel" style="height: 10rem"></div></div>
                <div class="modal-footer">
                    <a href="#" target="_blank" rel="noopener" class="btn btn-outline-primary me-auto" id="liPersonLink"><i class="bx bxl-linkedin-square me-1"></i>Open on LinkedIn</a>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Remove confirmation --}}
    <div class="modal fade li-modal" id="liRemove" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Remove prospects</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark">Remove <strong id="liRemoveName"></strong>?</p>
                    <p class="small text-secondary mb-0">Only people nobody contacted yet (waiting, skipped or failed) can be removed; anyone else is left as they are.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="liRemoveGo">Remove</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/datatables.net/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-bs4/js/dataTables.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-responsive/js/dataTables.responsive.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-responsive-bs4/js/responsive.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

@include('linkedin._check-accepted-script')
    // people who accepted show as Connected at once
    $(document).on('li:accepted', () => table.ajax.reload(null, false));

    const U = {
        data: @json(route('linkedin-prospects.data')),
        show: @json(route('linkedin-prospects.show')),
        action: @json(route('linkedin-prospects.action')),
        exportBase: @json(route('linkedin-prospects.export')),
    };
    const $filters = $('#liFilters');
    const selected = new Set();
    const when = (d) => d ? '<span class="text-dark">' + esc(d) + '</span>' : dash;

    // Which actions the server allows for each status (LinkedinProspectsController::action).
    const CAN = {
        skip: ['new', 'connected', 'failed'],
        requeue: ['skipped', 'failed'],
        replied: ['connected', 'messaged', 'followed_up'],
        delete: ['new', 'skipped', 'failed'],
    };
    const LABELS = { skip: 'Skip', requeue: 'Put back in line', replied: 'Mark as replied', delete: 'Remove' };

    function actionsMenu(r) {
        const items = ['<li><button type="button" class="dropdown-item" data-open="' + esc(r.id) + '"><i class="bx bx-detail me-1"></i>Details</button></li>'];
        Object.keys(CAN).forEach((a) => {
            if (CAN[a].includes(r.status)) {
                items.push('<li><button type="button" class="dropdown-item' + (a === 'delete' ? ' text-danger' : '') + '" data-act="' + a + '" data-id="' + esc(r.id) + '" data-name="' + esc(r.name) + '">' + esc(LABELS[a]) + '</button></li>');
            }
        });
        return '<div class="dropdown"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">Actions</button>'
            + '<ul class="dropdown-menu dropdown-menu-end">' + items.join('') + '</ul></div>';
    }

    const table = $('#liProspects').DataTable({
        processing: true,
        serverSide: true,
        responsive: true,
        searching: false,
        order: [[9, 'desc']],
        pageLength: 25,
        ajax: {
            url: U.data,
            data: (d) => Object.assign(d, filterValues($filters)),
            error: () => toastr.error('The prospects could not be loaded.', 'Error!')
        },
        language: { emptyTable: 'Nobody here yet. Switch on a flow that finds people with a LinkedIn search, and the people it finds appear here.', zeroRecords: 'Nobody matches these filters.' },
        columns: [
            { data: 'id', name: 'id', orderable: false, searchable: false, render: (d) => '<input type="checkbox" class="form-check-input" data-pick="' + esc(d) + '"' + (selected.has(String(d)) ? ' checked' : '') + ' aria-label="Select">' },
            { data: 'name', name: 'fullName', render: (d, t, r) => (r.url ? '<a href="' + esc(r.url) + '" target="_blank" rel="noopener" class="fw-semibold text-dark">' + esc(d) + ' <i class="bx bx-link-external text-secondary"></i></a>' : '<span class="fw-semibold text-dark">' + esc(d) + '</span>')
                + (r.headline ? '<div class="sub text-truncate" style="max-width: 22rem;">' + esc(r.headline) + '</div>' : '')
                + ((r.companyName || r.location) ? '<div class="sub">' + esc([r.companyName, r.location].filter(Boolean).join(' · ')) + '</div>' : '') },
            { data: 'campaign', name: 'campaignId', orderable: false, searchable: false, render: (d) => '<span class="text-dark">' + esc(d) + '</span>' },
            { data: 'status', name: 'status', render: (d, t, r) => badge(r.statusBadge, r.statusLabel) + (r.statusNote ? '<div class="sub text-wrap" style="max-width: 14rem;">' + esc(r.statusNote) + '</div>' : '') },
            { data: 'networkDistance', name: 'networkDistance', render: (d, t, r) => r.distanceLabel ? '<span class="text-dark">' + esc(r.distanceLabel) + '</span>' : dash },
            { data: 'invited', name: 'invitedAt', render: (d) => when(d) },
            { data: 'connected', name: 'connectedAt', render: (d) => when(d) },
            { data: 'messaged', name: 'messagedAt', render: (d) => when(d) },
            { data: 'replied', name: 'repliedAt', render: (d) => when(d) },
            { data: 'found', name: 'created_at', render: (d) => when(d) },
            { data: null, orderable: false, searchable: false, render: (d, t, r) => actionsMenu(r) }
        ],
        drawCallback: () => { $('#liAll').prop('checked', false); }
    });

    const reload = (keepPage = true) => {
        table.ajax.reload(null, !keepPage);
        $('#liExport').attr('href', U.exportBase + '?' + $.param(filterValues($filters)));
    };
    let timer = null;
    $('#fSearch').on('keyup', () => { clearTimeout(timer); timer = setTimeout(() => reload(false), 400); });
    $filters.find('select').on('change', () => reload(false));
    $('#liClear').on('click', () => { $filters.find('input, select').val(''); reload(false); });

    // ---- selection
    const paintBulk = () => {
        $('#liBulkCount').text(num(selected.size));
        $('#liBulk').toggleClass('d-none', selected.size === 0);
    };
    $('#liProspects').on('change', '[data-pick]', function () {
        const id = String($(this).data('pick'));
        if (this.checked) { selected.add(id); } else { selected.delete(id); }
        paintBulk();
    });
    $('#liAll').on('change', function () {
        const on = this.checked;
        $('#liProspects [data-pick]').each(function () {
            this.checked = on;
            const id = String($(this).data('pick'));
            if (on) { selected.add(id); } else { selected.delete(id); }
        });
        paintBulk();
    });
    $('#liBulkClear').on('click', () => { selected.clear(); $('#liProspects [data-pick]').prop('checked', false); paintBulk(); });

    // ---- actions
    const removeModal = new bootstrap.Modal(document.getElementById('liRemove'));
    let pendingRemove = null;

    function run(ids, action) {
        return post(U.action, { ids: ids, action: action }).done((r) => {
            toastr.success(r.message || 'Updated.', 'Done');
            ids.forEach((id) => selected.delete(String(id)));
            paintBulk();
            reload();
        }).fail((x) => fail(x, 'That could not be done.'));
    }

    $('#liProspects').on('click', '[data-act]', function () {
        const id = String($(this).data('id'));
        const action = $(this).data('act');
        if (action === 'delete') {
            pendingRemove = [id];
            $('#liRemoveName').text($(this).data('name'));
            removeModal.show();
            return;
        }
        run([id], action);
    });
    $('#liBulk').on('click', '[data-bulk]', function () {
        const ids = Array.from(selected);
        if (!ids.length) { return; }
        const action = $(this).data('bulk');
        if (action === 'delete') {
            pendingRemove = ids;
            $('#liRemoveName').text(num(ids.length) + (ids.length === 1 ? ' person' : ' people'));
            removeModal.show();
            return;
        }
        const $btn = $(this);
        busy($btn, true, 'Working');
        run(ids, action).always(() => busy($btn, false));
    });
    $('#liRemoveGo').on('click', function () {
        if (!pendingRemove) { return; }
        const $btn = $(this);
        busy($btn, true, 'Removing');
        run(pendingRemove, 'delete').always(() => { busy($btn, false); removeModal.hide(); pendingRemove = null; });
    });

    // ---- details
    const personModal = new bootstrap.Modal(document.getElementById('liPerson'));
    const block = (title, text, cls) => text ? '<div class="sec"><h6>' + esc(title) + '</h6><div class="pre' + (cls ? ' ' + cls : '') + '">' + esc(text) + '</div></div>' : '';

    function paint(p) {
        $('#liPersonTitle').text(p.name);
        $('#liPersonSub').html(badge(p.statusBadge, p.statusLabel) + (p.campaign ? ' <span class="text-secondary">· ' + esc(p.campaign) + '</span>' : '')
            + (p.distanceLabel ? ' <span class="text-secondary">· ' + esc(p.distanceLabel) + '</span>' : ''));
        if (p.url) { $('#liPersonLink').attr('href', p.url).removeClass('d-none'); } else { $('#liPersonLink').addClass('d-none'); }

        const facts = [['Headline', p.headline], ['Company', p.companyName], ['Location', p.location], ['Note', p.statusNote]]
            .filter((f) => f[1]).map((f) => '<div class="col-sm-6"><div class="sub">' + esc(f[0]) + '</div><div class="text-dark">' + esc(f[1]) + '</div></div>').join('');
        const timeline = (p.timeline || []).map((t) => '<div><b class="text-dark fw-semibold">' + esc(t[0]) + '</b><span>' + esc(t[1]) + '</span></div>').join('');

        $('#liPersonBody').html(
            (facts ? '<div class="row g-3">' + facts + '</div>' : '')
            + (timeline ? '<div class="sec"><h6>What happened</h6><div class="timeline">' + timeline + '</div></div>' : '')
            + block('Connect note sent', p.inviteNote)
            + (p.status === 'connected' && p.welcomeDraft ? block('Welcome message the AI wrote (goes out at its flow\'s message step)', p.welcomeDraft) : '')
            + block('Message sent', p.messageText)
            + block('Their reply', p.replyText)
            + (p.lastError ? '<div class="sec"><h6>Last problem' + (p.attempts ? ' (' + esc(p.attempts) + ' tr' + (p.attempts === 1 ? 'y' : 'ies') + ')' : '') + '</h6><div class="pre text-danger">' + esc(p.lastError) + '</div></div>' : '')
        );
    }

    $('#liProspects').on('click', '[data-open]', function (e) {
        e.preventDefault();
        $('#liPersonTitle').text('Loading…'); $('#liPersonSub').text('');
        $('#liPersonBody').html('<div class="skel" style="height: 10rem"></div>');
        personModal.show();
        $.get(U.show, { id: $(this).data('open') }).done((r) => paint(r.data)).fail((x) => { personModal.hide(); fail(x, 'That person could not be opened.'); });
    });
});
</script>
@endsection
