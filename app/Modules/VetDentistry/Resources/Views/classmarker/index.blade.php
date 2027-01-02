@extends('layouts.master')

@section('title') ClassMarker @endsection

@section('css')
@include('vd::classmarker._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') ClassMarker @endslot
    @endcomponent

    <div class="vdcm">
        @include('vd::classmarker._flash')
        @include('vd::classmarker._nav', ['active' => 'vd-classmarker.index'])

        @if (! $apiReady)
            <div class="alert alert-warning text-dark" role="alert">
                <i class="bx bx-key me-1"></i>Add your ClassMarker API key and secret in <a href="{{ route('vd-classmarker.settings') }}" class="alert-link">Settings</a> so the results can be read.
            </div>
        @endif

        @if ($aiNote)
            <div class="alert alert-warning text-dark" role="alert"><i class="bx bx-brain me-1"></i>{{ $aiNote }}</div>
        @endif

        {{-- the month --}}
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-end gap-3">
                    <form method="GET" action="{{ route('vd-classmarker.index') }}" class="d-flex align-items-end gap-2">
                        <div>
                            <label for="vdcmMonth" class="form-label text-dark mb-1">Month</label>
                            <input type="month" class="form-control" id="vdcmMonth" name="month" value="{{ $month }}" max="{{ $thisMonth }}">
                        </div>
                        <button type="submit" class="btn btn-light"><i class="bx bx-show me-1"></i>Show</button>
                        @if ($month !== $previousMonth)
                            <a href="{{ route('vd-classmarker.index') }}" class="btn btn-link px-1">Last month</a>
                        @endif
                    </form>
                    <div class="ms-auto d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-primary" id="vdcmFetch" @disabled(! $apiReady)>
                            <i class="bx bx-download me-1"></i>Get the results
                        </button>
                        <a href="{{ route('vd-classmarker.download-all', ['month' => $month]) }}" class="btn btn-primary" id="vdcmAll">
                            <i class="bx bx-archive-in me-1"></i>Download all courses (.zip)
                        </a>
                    </div>
                </div>
                <p class="text-dark mt-3 mb-1">
                    The <strong>{{ $monthLabel }}</strong> report counts the results finished from the first second to the last second of the month,
                    in <strong>{{ $tz === 'America/New_York' ? 'New York time' : $tz }}</strong> ({{ $tz }}), with a score of {{ rtrim(rtrim(number_format($passMark, 2, '.', ''), '0'), '.') }}% or more and a license number.
                    Each file has one worksheet named <span class="vdcm-cell">{{ $sheetName }}</span> and no header row.
                </p>
                <p class="small text-secondary mb-0">
                    @if ($fetch['doneAt'])
                        Results last read from ClassMarker {{ \Carbon\Carbon::createFromTimestamp($fetch['doneAt'], 'Asia/Manila')->format('M j, Y g:i A') }} (Manila).
                    @else
                        Results have not been read from ClassMarker yet.
                    @endif
                    @if (! $coverage['full'] && $coverage['note'])
                        {{ $coverage['note'] }}
                    @endif
                    @if ($fetch['error'])
                        <span class="text-danger">Last problem: {{ $fetch['error'] }}</span>
                    @endif
                    ClassMarker allows 30 calls an hour; {{ $calls }} used in the last hour{{ $nextCallAt ? ', next call possible at ' . \App\Modules\VetDentistry\Services\Classmarker\ClassmarkerApi::clock($nextCallAt) : '' }}.
                </p>
            </div>
        </div>

        {{-- the courses --}}
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <h4 class="card-title text-dark mb-0 me-auto">Courses</h4>
                    <button type="button" class="btn btn-sm btn-success" id="vdcmAdd"><i class="bx bx-plus me-1"></i>Add a course</button>
                </div>

                @if (! count($rows))
                    <div class="vdcm-empty">
                        <i class="bx bx-book-open text-secondary"></i>
                        <p class="text-dark mt-2 mb-1">No courses yet.</p>
                        <small class="text-secondary">Add a course with its ClassMarker test and link.</small>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-dark">Course</th>
                                    <th class="text-dark">ClassMarker</th>
                                    <th class="text-dark">Columns A / B</th>
                                    <th class="text-dark">{{ $monthLabel }}</th>
                                    <th class="text-dark">Last file</th>
                                    <th class="text-dark">On</th>
                                    <th class="text-dark text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    @php($c = $row['course'])
                                    @php($n = $row['counts'])
                                    <tr data-id="{{ $c->id }}">
                                        <td>
                                            <a href="{{ route('vd-classmarker.report', ['course' => $c->id, 'month' => $month]) }}" class="fw-semibold text-dark">{{ $c->name }}</a>
                                            @if (! $c->spreadsheetId)
                                                <div><small class="text-secondary">No Google Sheet</small></div>
                                            @endif
                                        </td>
                                        <td><small class="text-secondary vdcm-nums">Test {{ $c->testId }}<br>Link {{ $c->linkId }}</small></td>
                                        <td><span class="vdcm-cell text-dark">{{ $c->providerNumber }} / {{ $c->programNumber }}</span></td>
                                        <td class="vdcm-nums">
                                            <span class="text-dark" title="Results finished in the month">{{ $n['inMonth'] }} results</span>
                                            <span class="text-secondary">·</span>
                                            <span class="text-dark" title="With the pass mark or more">{{ $n['passing'] }} passed</span>
                                            <span class="text-secondary">·</span>
                                            <strong class="text-dark" title="Rows in the file">{{ $n['inReport'] }} in the file</strong>
                                            @if ($n['flagged'])
                                                <span class="badge bg-danger ms-1" title="Rows with a state nobody could read">{{ $n['flagged'] }} to check</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($row['file'] && $row['file']->downloadedAt)
                                                <small class="text-dark">{{ $row['file']->downloadedAt->timezone('Asia/Manila')->format('M j, g:i A') }}</small>
                                                <small class="text-secondary">({{ $row['file']->downloadFormat }}, {{ $row['file']->rowCount }} rows)</small>
                                            @else
                                                <small class="text-secondary">Not yet</small>
                                            @endif
                                            @if ($row['file'] && $row['file']->sheetAt)
                                                <div><small class="text-success"><i class="bx bx-check"></i> Google Sheet {{ $row['file']->sheetAt->timezone('Asia/Manila')->format('M j, g:i A') }}</small></div>
                                            @elseif ($row['file'] && $row['file']->sheetError)
                                                <div><small class="text-danger" title="{{ $row['file']->sheetError }}"><i class="bx bx-error"></i> Google Sheet failed</small></div>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="form-check form-switch mb-0">
                                                <input class="form-check-input vdcm-toggle" type="checkbox" role="switch" data-id="{{ $c->id }}" @checked($c->isOn) aria-label="{{ $c->name }} is in Download all">
                                            </div>
                                        </td>
                                        <td class="text-end vdcm-actions">
                                            <a href="{{ route('vd-classmarker.report', ['course' => $c->id, 'month' => $month]) }}" class="btn btn-sm btn-primary"><i class="bx bx-list-check me-1"></i>Review</a>
                                            <div class="btn-group">
                                                <a href="{{ route('vd-classmarker.download', ['course' => $c->id, 'month' => $month, 'format' => 'xlsx']) }}" class="btn btn-sm btn-light" title="Download the .xlsx"><i class="bx bx-spreadsheet me-1"></i>.xlsx</a>
                                                <a href="{{ route('vd-classmarker.download', ['course' => $c->id, 'month' => $month, 'format' => 'csv']) }}" class="btn btn-sm btn-light" title="Download the .csv">.csv</a>
                                            </div>
                                            @if ($googleReady && $c->spreadsheetId)
                                                <button type="button" class="btn btn-sm btn-light vdcm-sheet" data-id="{{ $c->id }}" data-name="{{ $c->name }}" title="Write to the Google Sheet"><i class="bx bxl-google"></i></button>
                                            @endif
                                            <button type="button" class="btn btn-sm btn-light vdcm-edit" title="Edit"
                                                data-course="{{ json_encode(['id' => $c->id, 'name' => $c->name, 'testId' => $c->testId, 'linkId' => $c->linkId, 'providerNumber' => $c->providerNumber, 'programNumber' => $c->programNumber, 'spreadsheetId' => $c->spreadsheetId, 'sortOrder' => $c->sortOrder, 'isOn' => $c->isOn]) }}"><i class="bx bx-edit"></i></button>
                                            <button type="button" class="btn btn-sm btn-light text-danger vdcm-delete" data-id="{{ $c->id }}" data-name="{{ $c->name }}" title="Remove"><i class="bx bx-trash"></i></button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="small text-secondary mt-2 mb-0">
                        "Download all courses" makes one .xlsx per switched-on course; a course with nobody in it gets its "NO NEW RESULTS FOR {{ $sheetName }}" file.
                        @if (! $googleReady)
                            To write to the Google Sheets too, add a Google service account in <a href="{{ route('vd-classmarker.settings') }}">Settings</a>.
                        @endif
                    </p>
                @endif
            </div>
        </div>
    </div>

    {{-- add / edit a course --}}
    <div class="modal fade" id="vdcmCourseModal" tabindex="-1" aria-labelledby="vdcmCourseTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="vdcmCourseForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="vdcmCourseTitle">Add a course</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id" id="vdcmCId">
                    <div class="mb-3">
                        <label for="vdcmCName" class="form-label text-dark">Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vdcmCName" name="name" maxlength="120" required>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="vdcmCTest" class="form-label text-dark">ClassMarker test ID <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="vdcmCTest" name="testId" min="1" required>
                        </div>
                        <div class="col-6">
                            <label for="vdcmCLink" class="form-label text-dark">ClassMarker link ID <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="vdcmCLink" name="linkId" min="1" required>
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="vdcmCProvider" class="form-label text-dark">Provider number (A) <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="vdcmCProvider" name="providerNumber" maxlength="40" required>
                        </div>
                        <div class="col-6">
                            <label for="vdcmCProgram" class="form-label text-dark">Program number (B) <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="vdcmCProgram" name="programNumber" maxlength="40" required>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="vdcmCSheet" class="form-label text-dark">Google Sheet</label>
                        <input type="text" class="form-control" id="vdcmCSheet" name="spreadsheetId" maxlength="300" placeholder="The sheet's address, or its ID">
                        <small class="text-body-secondary">Optional. Needs a DEFAULT tab (the pattern for a month with results) and a NO RESULTS tab.</small>
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-6">
                            <label for="vdcmCOrder" class="form-label text-dark">Order in the list</label>
                            <input type="number" class="form-control" id="vdcmCOrder" name="sortOrder" min="0">
                        </div>
                        <div class="col-6">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="vdcmCOn" checked>
                                <label class="form-check-label text-dark" for="vdcmCOn">In "Download all"</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="vdcmCSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- remove a course --}}
    <div class="modal fade" id="vdcmDeleteModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Remove the course</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1">Remove <strong id="vdcmDeleteName"></strong>?</p>
                    <small class="text-secondary">Its results stay kept here. You can add the course again later.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="vdcmDeleteYes">Remove</button>
                </div>
            </div>
        </div>
    </div>

    {{-- write to the Google Sheet --}}
    <div class="modal fade" id="vdcmSheetModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bxl-google text-primary me-2"></i>Write to the Google Sheet</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1"><strong id="vdcmSheetName"></strong>: the <span class="vdcm-cell">{{ $sheetName }}</span> tab of its Google Sheet is made again from the DEFAULT tab (or NO RESULTS), with this month's rows.</p>
                    <small class="text-secondary">A tab with that name is replaced.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="vdcmSheetYes">Write it</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('vd::classmarker._js')
<script>
$(document).ready(function () {
    const MONTH = @json($month);
    const courseModal = new bootstrap.Modal(document.getElementById('vdcmCourseModal'));
    const deleteModal = new bootstrap.Modal(document.getElementById('vdcmDeleteModal'));
    const sheetModal = new bootstrap.Modal(document.getElementById('vdcmSheetModal'));
    let deleting = null;
    let sheeting = null;

    function fill(c) {
        $('#vdcmCourseTitle').text(c ? 'Edit ' + c.name : 'Add a course');
        $('#vdcmCId').val(c ? c.id : '');
        $('#vdcmCName').val(c ? c.name : '');
        $('#vdcmCTest').val(c ? c.testId : '');
        $('#vdcmCLink').val(c ? c.linkId : '');
        $('#vdcmCProvider').val(c ? c.providerNumber : '27209');
        $('#vdcmCProgram').val(c ? c.programNumber : '');
        $('#vdcmCSheet').val(c ? (c.spreadsheetId || '') : '');
        $('#vdcmCOrder').val(c ? c.sortOrder : '');
        $('#vdcmCOn').prop('checked', c ? !!c.isOn : true);
    }

    $('#vdcmAdd').on('click', function () { fill(null); courseModal.show(); });
    $('.vdcm-edit').on('click', function () { fill($(this).data('course')); courseModal.show(); });

    $('#vdcmCourseForm').on('submit', function (e) {
        e.preventDefault();
        const data = $(this).serializeArray();
        data.push({ name: 'isOn', value: $('#vdcmCOn').is(':checked') ? 1 : 0 });
        vdcm.post(@json(route('vd-classmarker.course-save')), $.param(data), $('#vdcmCSave'), 'Saving…').done(function (res) {
            if (res.success) {
                courseModal.hide();
                toastr.success(res.message);
                setTimeout(function () { location.reload(); }, 600);
            }
        });
    });

    $('.vdcm-delete').on('click', function () {
        deleting = { id: $(this).data('id'), row: $(this).closest('tr') };
        $('#vdcmDeleteName').text($(this).data('name'));
        deleteModal.show();
    });
    $('#vdcmDeleteYes').on('click', function () {
        if (!deleting) return;
        vdcm.post(@json(route('vd-classmarker.course-delete')), { id: deleting.id }, $(this), 'Removing…').done(function (res) {
            if (res.success) {
                deleteModal.hide();
                toastr.success(res.message);
                deleting.row.fadeOut(300, function () { $(this).remove(); });
            }
        }).always(function () { deleting = null; });
    });

    $('.vdcm-toggle').on('change', function () {
        const $t = $(this);
        vdcm.post(@json(route('vd-classmarker.course-toggle')), { id: $t.data('id'), isOn: $t.is(':checked') ? 1 : 0 }).done(function (res) {
            if (res.success) toastr.success(res.message);
        }).fail(function () { $t.prop('checked', !$t.is(':checked')); });
    });

    $('#vdcmFetch').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.fetch')), { month: MONTH }, $(this), 'Reading ClassMarker…').done(function (res) {
            if (res.success) {
                toastr.success(res.message);
                setTimeout(function () { location.reload(); }, 900);
            }
        });
    });

    $('#vdcmAll').on('click', function () {
        const $b = $(this);
        vdcm.busy($b, true, 'Making the files…');
        setTimeout(function () { vdcm.busy($b, false); }, 6000);
    });

    $('.vdcm-sheet').on('click', function () {
        sheeting = $(this).data('id');
        $('#vdcmSheetName').text($(this).data('name'));
        sheetModal.show();
    });
    $('#vdcmSheetYes').on('click', function () {
        if (!sheeting) return;
        vdcm.post(@json(route('vd-classmarker.sheet')), { course: sheeting, month: MONTH }, $(this), 'Writing…').done(function (res) {
            if (res.success) {
                sheetModal.hide();
                toastr.success(res.message);
            }
        });
    });
});
</script>
@endsection
