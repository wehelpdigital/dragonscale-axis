@extends('layouts.master')

@section('title') Batch Search @endsection

@section('css')
    <link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
    <style>
        .batch-progress { height: 6px; border-radius: 3px; }
        .batch-name-cell { cursor: pointer; }
        .batch-name-cell:hover .rename-hint { visibility: visible; }
        .rename-hint { visibility: hidden; }
        .stat-mini { font-size: 12px; }
        .co-badge { color: #fff; font-weight: 500; }
        .co-tags { display: inline-flex; flex-wrap: wrap; gap: 4px; align-items: center; margin-top: 4px; }
        .co-edit { padding: 0 6px; font-size: 11px; line-height: 18px; }
    </style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Lead Finder @endslot
        @slot('title') Batch Search @endslot
    @endcomponent

    <div class="row">
        <div class="col-md-4">
            <div class="card">
                <div class="card-body d-flex align-items-center">
                    <div class="avatar-sm me-3">
                        <span class="avatar-title rounded-circle" style="background:#556ee6;">
                            <i class="bx bx-layer text-white font-size-20"></i>
                        </span>
                    </div>
                    <div>
                        <p class="text-secondary mb-1">Total Searches</p>
                        <h4 class="mb-0 text-dark">{{ number_format($totalBatches) }}</h4>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card">
                <div class="card-body d-flex align-items-center">
                    <div class="avatar-sm me-3">
                        <span class="avatar-title rounded-circle" style="background:#34c38f;">
                            <i class="bx bx-check-double text-white font-size-20"></i>
                        </span>
                    </div>
                    <div>
                        <p class="text-secondary mb-1">Fully Processed</p>
                        <h4 class="mb-0 text-dark">{{ number_format($completeBatches) }}</h4>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card">
                <div class="card-body d-flex align-items-center">
                    <div class="avatar-sm me-3">
                        <span class="avatar-title rounded-circle" style="background:#50a5f1;">
                            <i class="bx bx-mail-send text-white font-size-20"></i>
                        </span>
                    </div>
                    <div>
                        <p class="text-secondary mb-1">Verified Emails</p>
                        <h4 class="mb-0 text-dark" id="totalValidEmails">&mdash;</h4>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="row mb-3">
                <div class="{{ count($companies) ? 'col-md-4' : 'col-md-5' }}">
                    <label for="filterSearch" class="form-label text-dark">Search</label>
                    <input type="text" class="form-control" id="filterSearch" autocomplete="off"
                           placeholder="Name, business type or region">
                </div>
                <div class="{{ count($companies) ? 'col-md-3' : 'col-md-4' }}">
                    <label for="filterStatus" class="form-label text-dark">Stage</label>
                    <select class="form-select" id="filterStatus">
                        <option value="">All stages</option>
                        @foreach($statuses as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if(count($companies))
                    <div class="col-md-3">
                        <label for="filterCompany" class="form-label text-dark">Company</label>
                        <select class="form-select" id="filterCompany">
                            <option value="">All companies</option>
                            @foreach($companies as $company)
                                <option value="{{ $company['id'] }}">{{ $company['name'] }}</option>
                            @endforeach
                            <option value="none">No company yet</option>
                        </select>
                    </div>
                @endif
                <div class="{{ count($companies) ? 'col-md-2' : 'col-md-3' }} d-flex align-items-end">
                    <button type="button" class="btn btn-light w-100" id="resetFilters">
                        <i class="bx bx-reset me-1"></i>Reset
                    </button>
                </div>
            </div>

            <div class="alert alert-light border">
                <i class="bx bx-info-circle me-1 text-dark"></i>
                <span class="text-dark">A search is <strong>Complete</strong> once every grid cell is worked,
                every lead has been through the email hunt, and every address found has been checked by the
                verifier. The line under the stage is read live: while the map is being searched it says when a cell
                was last searched, and a search that stopped or stalled gets a <strong>Continue</strong> button. Once the
                map is done it shows the email hunt: the free website check, then the AI research, which you can
                <strong>Pause</strong> and <strong>Resume</strong> here (it is one switch for all searches). Click a name
                to rename it. The coloured tags say which companies a search is for (several are fine): new searches are
                tagged by each company's rule in Mailbox &gt; Settings &gt; Company mailboxes, and <i class="bx bx-purchase-tag-alt"></i> changes them.</span>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="text-dark">Search</th>
                            <th class="text-dark">Stage</th>
                            <th class="text-dark" style="min-width:170px;">Progress</th>
                            <th class="text-dark text-center">Leads</th>
                            <th class="text-dark text-center">With Email</th>
                            <th class="text-dark text-center">Verified Good</th>
                            <th class="text-dark">Started</th>
                            <th class="text-dark text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="batchRows">
                        <tr><td colspan="8" class="text-center py-4 text-secondary">
                            <i class="bx bx-loader-alt bx-spin me-1"></i>Loading searches&hellip;
                        </td></tr>
                    </tbody>
                </table>
            </div>

            <nav class="mt-3">
                <ul class="pagination pagination-sm mb-0 justify-content-end" id="batchPager"></ul>
            </nav>
        </div>
    </div>

    <!-- Rename -->
    <div class="modal fade" id="renameModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-edit me-2"></i>Rename Search</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label for="renameInput" class="form-label text-dark">Name</label>
                    <input type="text" class="form-control" id="renameInput" maxlength="190">
                    <small class="text-secondary">Leave it blank to go back to the automatic name.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmRename">Save</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Companies -->
    <div class="modal fade" id="companiesModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-purchase-tag-alt me-2"></i>Which companies is this search for?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-2" id="companiesFor"></p>
                    <div id="companiesChecks"></div>
                    <small class="text-secondary d-block mt-2">A flow set to take only its company's searches enrols
                    the leads of the searches tagged with that company.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="confirmCompanies"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Details -->
    <div class="modal fade" id="batchModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="batchModalTitle">Search</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="batchModalBody"></div>
            </div>
        </div>
    </div>

    <!-- Delete -->
    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Remove Search</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1">Remove <strong id="deleteItemName" class="text-dark"></strong> from this list?</p>
                    <small class="text-secondary">The leads it found are kept. They are deduplicated by Google place id,
                    so deleting them would only let a later search pay to find the same businesses again.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDelete">Remove</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
    toastr.options = { closeButton: true, progressBar: true, positionClass: "toast-top-right", timeOut: 3000 };

    var CSRF_TOKEN = '{{ csrf_token() }}';
    var DATA_URL   = '{{ route('outreach.batches.data') }}';
    var SHOW_URL   = '{{ route('outreach.batches.show') }}';
    var RENAME_URL = '{{ route('outreach.batches.rename') }}';
    var DELETE_URL = '{{ route('outreach.batches.destroy') }}';
    var RESUME_URL = '{{ route('outreach.batches.resume') }}';
    var AI_SWITCH_URL = '{{ route('outreach.aiResearch.switch', [], false) }}';
    var COMPANIES_URL = '{{ route('outreach.batches.companies') }}';
    var COMPANIES = @json($companies);
    var companyById = {};
    COMPANIES.forEach(function (c) { companyById[c.id] = c; });
    var companiesTarget = null;

    var page = 1, renameTarget = null, deleteTarget = null, pollTimer = null, searchTimer = null;

    function escapeHtml(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function filters() {
        return { search: $('#filterSearch').val(), status: $('#filterStatus').val(), company: $('#filterCompany').val() || '', page: page };
    }

    // Only poll while something is actually moving. A list of finished searches
    // cannot change on its own, and a timer left running would reload it forever.
    function schedulePoll(rows) {
        if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; }
        var busy = rows.some(function (r) { return r.status !== 'complete' && r.status !== 'cancelled'; });
        if (busy) pollTimer = setTimeout(load, 15000);
    }

    function load() {
        $.ajax({
            url: DATA_URL, type: 'GET', data: filters(),
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not load searches.'); return; }
                render(res.data);
            },
            error: function () { toastr.error('Could not load searches.'); }
        });
    }

    function render(paginator) {
        var rows = paginator.data || [];
        var $body = $('#batchRows').empty();

        if (!rows.length) {
            $body.append(
                '<tr><td colspan="8" class="text-center py-4">' +
                '<i class="bx bx-layer text-secondary" style="font-size:2.5rem;"></i>' +
                '<p class="text-dark mt-2 mb-1">No searches yet.</p>' +
                '<small class="text-secondary">Run one from Find Leads and it will appear here.</small>' +
                '</td></tr>'
            );
            $('#batchPager').empty();
            $('#totalValidEmails').text('0');
            return;
        }

        var totalValid = 0;

        rows.forEach(function (r) {
            totalValid += r.leadsValid;
            var bar = r.status === 'complete' ? 'bg-success' : 'bg-primary';

            $body.append(
                '<tr data-id="' + r.id + '">' +
                  '<td class="batch-name-cell" data-name="' + escapeHtml(r.name) + '" data-label="' + escapeHtml(r.displayName) + '">' +
                    '<strong class="text-dark">' + escapeHtml(r.displayName) + '</strong> ' +
                    '<i class="bx bx-edit-alt text-secondary rename-hint"></i>' +
                    '<br><small class="text-secondary">' + escapeHtml(r.businessType) + ' &middot; ' +
                    escapeHtml(r.regionLabel) + ' &middot; ' + escapeHtml(r.radiusKm) + ' km</small>' +
                    companyTags(r) +
                  '</td>' +
                  '<td>' + stageCell(r) + '</td>' +
                  '<td>' +
                    '<div class="progress batch-progress mb-1"><div class="progress-bar ' + bar + '" style="width:' + r.progress + '%"></div></div>' +
                    '<small class="text-secondary stat-mini">' + r.progress + '% &middot; ' +
                    (r.totalCells - r.pendingCells) + '/' + r.totalCells + ' cells</small>' +
                  '</td>' +
                  '<td class="text-center text-dark">' + r.totalLeads + '</td>' +
                  '<td class="text-center text-dark">' + r.leadsWithEmail + '</td>' +
                  '<td class="text-center"><strong class="text-dark">' + r.leadsValid + '</strong>' +
                    (r.leadsVerified > r.leadsValid
                      ? '<br><small class="text-secondary stat-mini">' + (r.leadsVerified - r.leadsValid) + ' rejected</small>'
                      : '') +
                  '</td>' +
                  '<td class="text-dark">' + escapeHtml(r.startedAt || '-') + '</td>' +
                  '<td class="text-center">' +
                    '<div class="d-flex flex-wrap gap-1 justify-content-center">' +
                      (r.activity && r.activity.canContinue
                        ? '<button class="btn btn-sm btn-success continue-btn" title="Continue this search"><i class="bx bx-play me-1"></i>Continue</button>'
                        : '') +
                      aiSwitchButton(r) +
                      '<button class="btn btn-sm btn-outline-info view-btn" title="Details"><i class="bx bx-info-circle"></i></button>' +
                      '<a href="{{ route('outreach.leads') }}?batchId=' + encodeURIComponent(r.batchId) + '" class="btn btn-sm btn-outline-primary" title="Open leads"><i class="bx bx-list-ul"></i></a>' +
                      '<button class="btn btn-sm btn-outline-danger delete-btn" data-label="' + escapeHtml(r.displayName) + '" title="Remove"><i class="bx bx-trash"></i></button>' +
                    '</div>' +
                  '</td>' +
                '</tr>'
            );
        });

        $('#totalValidEmails').text(totalValid);
        renderPager(paginator);
        schedulePoll(rows);
    }

    // The companies a search is for, and the button to change them.
    function companyTags(r) {
        if (!COMPANIES.length) return '';
        var html = '<div class="co-tags">';
        (r.companyIds || []).forEach(function (id) {
            var c = companyById[id];
            if (c) html += '<span class="badge co-badge" style="background:' + escapeHtml(c.color) + ';">' + escapeHtml(c.name) + '</span>';
        });
        html += '<button type="button" class="btn btn-light border co-edit companies-btn" data-ids="' + escapeHtml((r.companyIds || []).join(',')) +
            '" data-label="' + escapeHtml(r.displayName) + '" title="Which companies is this search for?">' +
            '<i class="bx bx-purchase-tag-alt"></i>' + ((r.companyIds || []).length ? '' : ' Tag') + '</button>';
        return html + '</div>';
    }

    // The stage badge plus one live line read from the cells, so a sweep that is
    // working says when it last searched, and one that stopped says so and why.
    var ACTIVITY_BADGES = {
        stalled: '<span class="badge bg-warning text-dark"><i class="bx bx-error me-1"></i>Stalled</span>',
        paused: '<span class="badge bg-warning text-dark"><i class="bx bx-pause-circle me-1"></i>Paused</span>',
        stopped: '<span class="badge bg-secondary text-white"><i class="bx bx-stop-circle me-1"></i>Stopped</span>'
    };

    function stageCell(r) {
        var a = r.activity;
        if (!a) {
            return r.statusBadge;
        }

        var badge = ACTIVITY_BADGES[a.state] || r.statusBadge;
        var icon = '';
        if (a.state === 'searching') {
            icon = '<i class="bx bx-loader-alt bx-spin text-success me-1"></i>';
        } else if (a.state === 'stalled' || a.state === 'paused') {
            icon = '<i class="bx bx-time-five text-warning me-1"></i>';
        }

        // Once the cells are done, the line says where the email hunt stands instead:
        // "Every cell searched" next to "Finding emails" read as done and not done.
        var line = a.state === 'done' ? emailLine(r) :
            '<div class="stat-mini text-dark mt-1" style="max-width:320px;">' + icon + escapeHtml(a.text) + '</div>';

        return badge + line;
    }

    function fmt(n) {
        return Number(n || 0).toLocaleString('en-PH');
    }

    // After the map search: the website check and the AI research, read live from the leads.
    function emailLine(r) {
        var e = r.emails, ai = r.aiResearch || {};
        if (!e || !e.leads || r.status === 'cancelled') {
            return '';
        }

        var icon = '';
        var text;

        if (e.remaining > 0) {
            text = 'Map search done. Finding emails: ' + fmt(e.done) + ' of ' + fmt(e.leads) + ' leads checked, ' +
                fmt(e.withEmail) + ' emails found';
            if (ai.on && e.aiToGo > 0) {
                text += '. AI research: ' + fmt(e.aiToGo) + ' to go';
            }
            if (e.checking > 0) {
                text += '. Website check: ' + fmt(e.checking) + ' to go';
            }
            icon = '<i class="bx bx-loader-alt bx-spin text-success me-1"></i>';
        } else {
            text = 'Map search done. ' + fmt(e.withEmail) + ' emails found in ' + fmt(e.leads) + ' leads';
        }

        if (!ai.on && e.notResearched > 0) {
            text += '. AI research ' + (ai.switchOn ? 'cannot run: ' + (ai.reason || '') : 'paused') +
                ' (' + fmt(e.notResearched) + ' leads not researched)';
            icon = '<i class="bx bx-pause-circle text-warning me-1"></i>';
        }

        return '<div class="stat-mini text-dark mt-1" style="max-width:340px;">' + icon + escapeHtml(text) + '</div>';
    }

    // Pause / Resume the AI research: the paid part of finding emails. It is one
    // switch for the account (Settings > Spending), so it covers every search.
    function aiSwitchButton(r) {
        var e = r.emails, ai = r.aiResearch || {};
        if (!e || r.status === 'cancelled') {
            return '';
        }
        if (ai.on && e.aiToGo > 0) {
            return '<button class="btn btn-sm btn-outline-warning ai-switch-btn" data-enabled="0" ' +
                'title="Pause the AI research (it covers every search; the free website check carries on)">' +
                '<i class="bx bx-pause me-1"></i>Pause AI</button>';
        }
        if (!ai.switchOn && e.notResearched > 0) {
            return '<button class="btn btn-sm btn-success ai-switch-btn" data-enabled="1" title="Resume the AI research">' +
                '<i class="bx bx-play me-1"></i>Resume AI</button>';
        }
        return '';
    }

    function renderPager(p) {
        var $p = $('#batchPager').empty();
        if (!p.last_page || p.last_page < 2) return;
        for (var i = 1; i <= p.last_page; i++) {
            $p.append('<li class="page-item ' + (i === p.current_page ? 'active' : '') + '">' +
                      '<a class="page-link" href="#" data-page="' + i + '">' + i + '</a></li>');
        }
    }

    $('#batchPager').on('click', 'a', function (e) {
        e.preventDefault(); page = parseInt($(this).data('page'), 10) || 1; load();
    });

    $('#filterStatus, #filterCompany').on('change', function () { page = 1; load(); });
    $('#filterSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { page = 1; load(); }, 350);
    });
    $('#resetFilters').on('click', function () {
        $('#filterSearch').val(''); $('#filterStatus').val(''); $('#filterCompany').val(''); page = 1; load();
    });

    // ---- companies ----
    $('#batchRows').on('click', '.companies-btn', function (e) {
        e.stopPropagation();
        companiesTarget = $(this).closest('tr').data('id');
        var ids = String($(this).data('ids') || '').split(',').filter(Boolean).map(Number);
        $('#companiesFor').text($(this).data('label'));
        $('#companiesChecks').html(COMPANIES.map(function (c) {
            return '<div class="form-check mb-1"><input class="form-check-input" type="checkbox" value="' + c.id + '" id="coChk' + c.id + '"' +
                (ids.indexOf(c.id) !== -1 ? ' checked' : '') + '><label class="form-check-label text-dark" for="coChk' + c.id + '">' +
                '<span class="badge co-badge me-1" style="background:' + escapeHtml(c.color) + ';">&nbsp;</span>' + escapeHtml(c.name) + '</label></div>';
        }).join(''));
        $('#companiesModal').modal('show');
    });

    $('#confirmCompanies').on('click', function () {
        if (!companiesTarget) return;
        var ids = $('#companiesChecks input:checked').map(function () { return this.value; }).get();
        var $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving...');
        $.ajax({
            url: COMPANIES_URL, type: 'POST',
            data: { _token: CSRF_TOKEN, id: companiesTarget, companyIds: ids },
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not save.'); return; }
                $('#companiesModal').modal('hide');
                toastr.success(res.message);
                load();
            },
            error: function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not save.'); },
            complete: function () { $btn.prop('disabled', false).html('<i class="bx bx-save me-1"></i>Save'); companiesTarget = null; }
        });
    });

    // ---- rename ----
    $('#batchRows').on('click', '.batch-name-cell', function (e) {
        if ($(e.target).closest('.companies-btn').length) return;
        renameTarget = $(this).closest('tr').data('id');
        $('#renameInput').val($(this).data('name'));
        $('#renameModal').modal('show');
    });

    $('#confirmRename').on('click', function () {
        if (!renameTarget) return;
        var $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving...');
        $.ajax({
            url: RENAME_URL, type: 'POST',
            data: { _token: CSRF_TOKEN, id: renameTarget, name: $('#renameInput').val() },
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not rename.'); return; }
                $('#renameModal').modal('hide');
                toastr.success(res.message, 'Success!');
                load();
            },
            error: function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not rename.'); },
            complete: function () { $btn.prop('disabled', false).html('Save'); renameTarget = null; }
        });
    });

    // ---- details ----
    $('#batchRows').on('click', '.view-btn', function () {
        var id = $(this).closest('tr').data('id');
        $('#batchModalBody').html('<div class="text-center py-4 text-secondary"><i class="bx bx-loader-alt bx-spin"></i> Loading&hellip;</div>');
        $('#batchModal').modal('show');

        $.ajax({
            url: SHOW_URL, type: 'GET', data: { id: id },
            success: function (res) {
                if (!res || !res.success) { $('#batchModalBody').html('<p class="text-dark">Could not load this search.</p>'); return; }
                var b = res.data.batch, leads = res.data.leads || [];
                $('#batchModalTitle').text(b.displayName);

                var html =
                  '<div class="row mb-3">' +
                    tile('Leads found', b.totalLeads) + tile('With an email', b.leadsWithEmail) +
                    tile('Checked', b.leadsVerified) + tile('Good to send', b.leadsValid) +
                  '</div>' +
                  '<p class="text-secondary mb-3">' + b.statusBadge + ' &middot; ' + b.progress + '% complete' +
                  (b.completedAt ? ' &middot; finished ' + escapeHtml(b.completedAt) : '') + '</p>';

                if (!leads.length) {
                    html += '<div class="text-center py-3"><p class="text-dark mb-1">No verified addresses yet.</p>' +
                            '<small class="text-secondary">They appear here once the verifier confirms them.</small></div>';
                } else {
                    html += '<h6 class="text-dark">Verified contacts <small class="text-secondary">(first 50)</small></h6>' +
                            '<div class="table-responsive"><table class="table table-sm mb-0"><thead class="table-light"><tr>' +
                            '<th class="text-dark">Business</th><th class="text-dark">Category</th>' +
                            '<th class="text-dark">Location</th><th class="text-dark">Email</th></tr></thead><tbody>';
                    leads.forEach(function (l) {
                        html += '<tr><td class="text-dark">' + escapeHtml(l.businessName) + '</td>' +
                                '<td class="text-secondary">' + escapeHtml(l.category || '-') + '</td>' +
                                '<td class="text-secondary">' + escapeHtml(l.location || '-') + '</td>' +
                                '<td><a class="text-primary" href="mailto:' + escapeHtml(l.email) + '">' + escapeHtml(l.email) + '</a></td></tr>';
                    });
                    html += '</tbody></table></div>';
                }
                $('#batchModalBody').html(html);
            },
            error: function () { $('#batchModalBody').html('<p class="text-dark">Could not load this search.</p>'); }
        });
    });

    function tile(label, value) {
        return '<div class="col-6 col-md-3"><div class="border rounded p-2 text-center">' +
               '<div class="text-secondary stat-mini">' + label + '</div>' +
               '<div class="h5 mb-0 text-dark">' + value + '</div></div></div>';
    }

    // ---- continue ----
    $('#batchRows').on('click', '.continue-btn', function () {
        var $btn = $(this);
        var id = $btn.closest('tr').data('id');
        if (!id) return;

        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Continuing...');
        $.ajax({
            url: RESUME_URL, type: 'POST', data: { _token: CSRF_TOKEN, id: id },
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not continue this search.'); return; }
                toastr.success(res.message, 'Continuing', { timeOut: 7000 });
                load();
            },
            error: function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not continue this search.');
                $btn.prop('disabled', false).html('<i class="bx bx-play me-1"></i>Continue');
            }
        });
    });

    // ---- pause / resume AI research ----
    $('#batchRows').on('click', '.ai-switch-btn', function () {
        var $btn = $(this);
        var enabled = String($btn.data('enabled')) === '1';
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        $.ajax({
            url: AI_SWITCH_URL, type: 'POST', data: { _token: CSRF_TOKEN, enabled: enabled ? 1 : 0 },
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not change the AI research.'); return; }
                toastr.success(res.message, enabled ? 'AI research resumed' : 'AI research paused', { timeOut: 7000 });
            },
            error: function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not change the AI research.');
            },
            complete: function () { load(); }
        });
    });

    // ---- delete ----
    $('#batchRows').on('click', '.delete-btn', function () {
        deleteTarget = $(this).closest('tr').data('id');
        $('#deleteItemName').text($(this).data('label'));
        $('#deleteModal').modal('show');
    });

    $('#confirmDelete').on('click', function () {
        if (!deleteTarget) return;
        var $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Removing...');
        $.ajax({
            url: DELETE_URL, type: 'POST', data: { _token: CSRF_TOKEN, id: deleteTarget },
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not remove.'); return; }
                $('#deleteModal').modal('hide');
                toastr.success(res.message, 'Removed');
                load();
            },
            error: function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not remove.'); },
            complete: function () { $btn.prop('disabled', false).html('Remove'); deleteTarget = null; }
        });
    });

    load();
});
</script>
@endsection
