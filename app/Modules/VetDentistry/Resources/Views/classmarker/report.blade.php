@extends('layouts.master')

@section('title') {{ $course->name }}: {{ $report['label'] }} @endsection

@section('css')
@include('vd::classmarker._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('li_2') ClassMarker @endslot
        @slot('li_2_link') {{ route('vd-classmarker.index', ['month' => $month]) }} @endslot
        @slot('title') {{ $course->name }}: {{ $report['label'] }} @endslot
    @endcomponent

    @php
        $n = $report['counts'];
        $pass = rtrim(rtrim(number_format($report['passMark'], 2, '.', ''), '0'), '.');
        $icons = ['danger' => 'bx-error-circle text-danger', 'warning' => 'bx-error text-warning', 'info' => 'bx-info-circle text-primary'];
    @endphp

    <div class="vdcm">
        @include('vd::classmarker._flash')
        @include('vd::classmarker._nav', ['active' => 'vd-classmarker.index'])

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-end gap-3">
                    <form method="GET" action="{{ route('vd-classmarker.report') }}" class="d-flex flex-wrap align-items-end gap-2">
                        <div>
                            <label for="vdcmCourse" class="form-label text-dark mb-1">Course</label>
                            <select class="form-select" id="vdcmCourse" name="course" onchange="this.form.submit()">
                                @foreach ($courses as $c)
                                    <option value="{{ $c->id }}" @selected((int) $c->id === (int) $course->id)>{{ $c->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="vdcmMonth" class="form-label text-dark mb-1">Month</label>
                            <input type="month" class="form-control" id="vdcmMonth" name="month" value="{{ $month }}">
                        </div>
                        <button type="submit" class="btn btn-light"><i class="bx bx-show me-1"></i>Show</button>
                    </form>
                    <div class="ms-auto d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-primary" id="vdcmFetch" @disabled(! $apiReady)><i class="bx bx-refresh me-1"></i>Get the results again</button>
                        <a href="{{ route('vd-classmarker.download', ['course' => $course->id, 'month' => $month, 'format' => 'xlsx']) }}" class="btn btn-primary"><i class="bx bx-spreadsheet me-1"></i>Download .xlsx</a>
                        <a href="{{ route('vd-classmarker.download', ['course' => $course->id, 'month' => $month, 'format' => 'csv']) }}" class="btn btn-light">.csv</a>
                        @if ($googleReady && $course->spreadsheetId)
                            <button type="button" class="btn btn-light" id="vdcmSheet"><i class="bx bxl-google me-1"></i>Write to the Google Sheet</button>
                        @endif
                    </div>
                </div>
                <p class="text-dark mt-3 mb-0">
                    Results finished from <strong>{{ $report['window']['from'] }}</strong> to <strong>{{ $report['window']['to'] }}</strong> ({{ $report['tz'] }}),
                    with {{ $pass }}% or more and a license number. ClassMarker test {{ $course->testId }}, link {{ $course->linkId }}.
                </p>
                @if ($file && ($file->downloadedAt || $file->sheetAt || $file->sheetError))
                    <p class="small text-secondary mb-0 mt-1">
                        @if ($file->downloadedAt) Last downloaded {{ $file->downloadedAt->timezone('Asia/Manila')->format('M j, Y g:i A') }} (Manila, {{ $file->rowCount }} rows). @endif
                        @if ($file->sheetAt) Written to the Google Sheet {{ $file->sheetAt->timezone('Asia/Manila')->format('M j, Y g:i A') }}. @endif
                        @if ($file->sheetError) <span class="text-danger">The last Google Sheet write failed: {{ $file->sheetError }}</span> @endif
                    </p>
                @endif
            </div>
        </div>

        @if ($fetchNote)
            <div class="alert alert-warning text-dark" role="alert"><i class="bx bx-time-five me-1"></i>{{ $fetchNote }}</div>
        @endif
        @if ($report['aiNote'])
            <div class="alert alert-warning text-dark" role="alert"><i class="bx bx-brain me-1"></i>{{ $report['aiNote'] }}</div>
        @endif

        <div class="row g-3 mb-3">
            <div class="col-6 col-md-3"><div class="vdcm-tile"><div class="n">{{ $n['inMonth'] }}</div><div class="l">Results in the month</div></div></div>
            <div class="col-6 col-md-3"><div class="vdcm-tile"><div class="n">{{ $n['passing'] }}</div><div class="l">Passed ({{ $pass }}% or more)</div></div></div>
            <div class="col-6 col-md-3"><div class="vdcm-tile"><div class="n">{{ $n['inReport'] }}</div><div class="l">Rows in the file</div></div></div>
            <div class="col-6 col-md-3"><div class="vdcm-tile {{ $n['flagged'] ? 'is-warn' : '' }}"><div class="n">{{ $n['flagged'] }}</div><div class="l">Rows to check (state not known)</div></div></div>
        </div>
        <p class="small text-secondary">
            Left out: {{ $n['belowPass'] }} under the pass mark, {{ $n['noLicense'] }} without a license number{{ $n['excluded'] ? ', ' . $n['excluded'] . ' taken out by you' : '' }}.
            @if ($n['added']) {{ $n['added'] }} put in by hand with a license. @endif
        </p>

        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark">What goes in the file</h4>
                <div class="vdcm-file text-dark mb-3">
                    One worksheet named <span class="vdcm-cell">{{ $report['sheetName'] }}</span>, no header row. Every row:
                    A <span class="vdcm-cell">{{ $course->providerNumber }}</span>, B <span class="vdcm-cell">{{ $course->programNumber }}</span>,
                    C and D empty, E the license, F the day finished, G <span class="vdcm-cell">STATE = XX</span>, H <span class="vdcm-cell">PROFESSION = V</span> or <span class="vdcm-cell">VT</span>.
                </div>

                @if ($report['noResults'])
                    <div class="vdcm-empty">
                        <i class="bx bx-calendar-x text-secondary"></i>
                        <p class="text-dark mt-2 mb-1">Nobody is in this month's file.</p>
                        <small class="text-secondary">The file has one row:
                            <span class="vdcm-cell">{{ $course->providerNumber }} | {{ $course->programNumber }} | | | {{ $report['cells'][0][4] }}</span> (E to H merged).</small>
                    </div>
                @endif

                @if (count($report['rows']))
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0" id="vdcmRows">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-dark">#</th>
                                    <th class="text-dark">Person</th>
                                    <th class="text-dark">E License</th>
                                    <th class="text-dark">F Date</th>
                                    <th class="text-dark">G State</th>
                                    <th class="text-dark">H Profession</th>
                                    <th class="text-dark">Notes</th>
                                    <th class="text-dark text-end">Change</th>
                                </tr>
                            </thead>
                            <tbody>
                                @php($i = 0)
                                @foreach ($report['rows'] as $row)
                                    <tr class="{{ $row['excluded'] ? 'is-out' : 'is-' . $row['level'] }}" data-id="{{ $row['id'] }}">
                                        <td class="text-secondary">{{ $row['excluded'] ? '–' : ++$i }}</td>
                                        <td>
                                            <div class="text-dark fw-semibold">{{ $row['name'] }}</div>
                                            <small class="text-secondary">{{ $row['email'] }} · {{ $row['score'] }} · {{ $row['finished'] }}</small>
                                            @if ($row['excluded']) <span class="badge bg-secondary ms-1">Taken out</span> @endif
                                        </td>
                                        <td><span class="vdcm-cell text-dark">{{ $row['license'] }}</span>
                                            @if ($row['licenseRaw'] !== '' && $row['licenseRaw'] !== $row['license'])<div><small class="text-secondary">typed “{{ $row['licenseRaw'] }}”</small></div>@endif
                                        </td>
                                        <td><span class="vdcm-cell text-dark">{{ $row['date'] }}</span></td>
                                        <td><span class="vdcm-cell text-dark">{{ $row['cells'][6] }}</span>
                                            @if ($row['stateWritten'] !== '')<div><small class="text-secondary">typed “{{ $row['stateWritten'] }}”</small></div>@endif
                                        </td>
                                        <td><span class="vdcm-cell text-dark">{{ $row['cells'][7] }}</span>
                                            @if ($row['professionWritten'] !== '')<div><small class="text-secondary">“{{ \Illuminate\Support\Str::limit($row['professionWritten'], 40) }}”</small></div>@endif
                                        </td>
                                        <td>
                                            @if ($row['flags'])
                                                <ul class="vdcm-flags">
                                                    @foreach ($row['flags'] as [$level, $text])
                                                        <li><i class="bx {{ $icons[$level] ?? 'bx-info-circle text-primary' }}" aria-hidden="true"></i><span class="text-dark">{{ $text }}</span></li>
                                                    @endforeach
                                                </ul>
                                            @else
                                                <small class="text-success"><i class="bx bx-check"></i> Fine</small>
                                            @endif
                                        </td>
                                        <td class="text-end vdcm-actions">
                                            <button type="button" class="btn btn-sm btn-light vdcm-edit" title="Change this row"
                                                data-row="{{ json_encode(['id' => $row['id'], 'name' => $row['name'], 'license' => $row['license'], 'state' => $row['state'], 'stateWritten' => $row['stateWritten'], 'profession' => $row['profession'], 'add' => $row['added']]) }}"><i class="bx bx-edit"></i></button>
                                            <button type="button" class="btn btn-sm btn-light vdcm-out" data-id="{{ $row['id'] }}" data-out="{{ $row['excluded'] ? 0 : 1 }}">
                                                {{ $row['excluded'] ? 'Put back' : 'Take out' }}
                                            </button>
                                            @if ($row['edited'] || $row['excluded'] || $row['added'])
                                                <button type="button" class="btn btn-sm btn-link text-secondary vdcm-reset" data-id="{{ $row['id'] }}" title="Undo my changes to this row">Undo</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        @if (count($report['left']))
            <div class="card">
                <div class="card-body">
                    <h4 class="card-title text-dark">Left out of the file ({{ count($report['left']) }})</h4>
                    <p class="small text-secondary">Under the pass mark, or no license number the file can use. Someone who passed but typed their license wrong can be put in with the right one.</p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr><th class="text-dark">Person</th><th class="text-dark">Why</th><th class="text-dark text-end"></th></tr>
                            </thead>
                            <tbody>
                                @foreach ($report['left'] as $left)
                                    <tr>
                                        <td><div class="text-dark">{{ $left['name'] }}</div><small class="text-secondary">{{ $left['email'] }} · {{ $left['score'] }} · {{ $left['finished'] }}</small></td>
                                        <td><span class="badge {{ $left['why'] === 'below' ? 'bg-light text-dark' : 'bg-warning text-dark' }}">{{ $left['why'] === 'below' ? 'Under the pass mark' : 'No license' }}</span>
                                            <small class="text-dark ms-1">{{ $left['text'] }}</small></td>
                                        <td class="text-end">
                                            @if ($left['why'] === 'license')
                                                <button type="button" class="btn btn-sm btn-outline-primary vdcm-edit"
                                                    data-row="{{ json_encode(['id' => $left['id'], 'name' => $left['name'], 'license' => '', 'state' => '', 'stateWritten' => '', 'profession' => '', 'add' => true]) }}"><i class="bx bx-plus me-1"></i>Put in with a license</button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- change a row --}}
    <div class="modal fade" id="vdcmRowModal" tabindex="-1" aria-labelledby="vdcmRowTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="vdcmRowForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="vdcmRowTitle">Change the row</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id" id="vdcmRId">
                    <input type="hidden" name="add" id="vdcmRAdd" value="0">
                    <div class="mb-3">
                        <label for="vdcmRLicense" class="form-label text-dark">License number (E)</label>
                        <input type="text" class="form-control" id="vdcmRLicense" name="license" maxlength="40">
                        <small class="text-body-secondary" id="vdcmRLicenseHelp">Leave it as it is to keep what the rules made.</small>
                    </div>
                    <div class="mb-3">
                        <label for="vdcmRState" class="form-label text-dark">State (G)</label>
                        <input type="text" class="form-control text-uppercase" id="vdcmRState" name="state" maxlength="2" placeholder="TX, ON, UK…">
                        <div class="form-check mt-2 d-none" id="vdcmRRememberWrap">
                            <input class="form-check-input" type="checkbox" id="vdcmRRemember" name="rememberState" value="1">
                            <label class="form-check-label text-dark" for="vdcmRRemember">Use this for everyone who typed “<span id="vdcmRWritten"></span>”</label>
                        </div>
                    </div>
                    <div class="mb-1">
                        <label for="vdcmRProfession" class="form-label text-dark">Profession (H)</label>
                        <select class="form-select" id="vdcmRProfession" name="profession">
                            <option value="">As the rules made it</option>
                            <option value="V">V (veterinarian)</option>
                            <option value="VT">VT (anything else)</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="vdcmRSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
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
                    <p class="text-dark mb-1">The <span class="vdcm-cell">{{ $report['sheetName'] }}</span> tab is made again from the {{ $report['noResults'] ? 'NO RESULTS' : 'DEFAULT' }} tab, with {{ $report['noResults'] ? 'the "no new results" line' : $n['inReport'] . ' row' . ($n['inReport'] === 1 ? '' : 's') }}.</p>
                    <small class="text-secondary">A tab with that name is replaced. The sheet must be shared with {{ $googleEmail }} as an Editor.</small>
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
    const COURSE = @json($course->id);
    const MONTH = @json($month);
    const rowModal = new bootstrap.Modal(document.getElementById('vdcmRowModal'));
    const sheetModalEl = document.getElementById('vdcmSheetModal');
    const sheetModal = sheetModalEl ? new bootstrap.Modal(sheetModalEl) : null;
    const reload = function () { setTimeout(function () { location.reload(); }, 500); };

    $('.vdcm-edit').on('click', function () {
        const r = $(this).data('row');
        $('#vdcmRowTitle').text((r.add && !r.license ? 'Put in: ' : 'Change: ') + r.name);
        $('#vdcmRId').val(r.id);
        $('#vdcmRAdd').val(r.add ? 1 : 0);
        $('#vdcmRLicense').val(r.license || '');
        $('#vdcmRLicenseHelp').text(r.add ? 'Type the license number as it goes in the file.' : 'Leave it as it is to keep what the rules made.');
        $('#vdcmRState').val(r.state || '');
        $('#vdcmRProfession').val(r.profession || '');
        $('#vdcmRRemember').prop('checked', false);
        $('#vdcmRWritten').text(r.stateWritten || '');
        $('#vdcmRRememberWrap').toggleClass('d-none', !r.stateWritten);
        rowModal.show();
    });

    $('#vdcmRowForm').on('submit', function (e) {
        e.preventDefault();
        const data = {
            course: COURSE, month: MONTH,
            id: $('#vdcmRId').val(), add: $('#vdcmRAdd').val(),
            license: $('#vdcmRLicense').val().trim(),
            state: $('#vdcmRState').val().trim().toUpperCase(),
            profession: $('#vdcmRProfession').val(),
            rememberState: $('#vdcmRRemember').is(':checked') ? 1 : 0,
        };
        vdcm.post(@json(route('vd-classmarker.row-save')), data, $('#vdcmRSave'), 'Saving…').done(function (res) {
            if (res.success) { rowModal.hide(); toastr.success(res.message); reload(); }
        });
    });

    $('.vdcm-out').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.row-exclude')), { course: COURSE, month: MONTH, id: $(this).data('id'), excluded: $(this).data('out') }, $(this), '…').done(function (res) {
            if (res.success) { toastr.success(res.message); reload(); }
        });
    });

    $('.vdcm-reset').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.row-reset')), { course: COURSE, month: MONTH, id: $(this).data('id') }, $(this), '…').done(function (res) {
            if (res.success) { toastr.success(res.message); reload(); }
        });
    });

    $('#vdcmFetch').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.fetch')), { month: MONTH }, $(this), 'Reading ClassMarker…').done(function (res) {
            if (res.success) { toastr.success(res.message); reload(); }
        });
    });

    $('#vdcmSheet').on('click', function () { if (sheetModal) sheetModal.show(); });
    $('#vdcmSheetYes').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.sheet')), { course: COURSE, month: MONTH }, $(this), 'Writing…').done(function (res) {
            if (res.success) { sheetModal.hide(); toastr.success(res.message); }
        });
    });
});
</script>
@endsection
