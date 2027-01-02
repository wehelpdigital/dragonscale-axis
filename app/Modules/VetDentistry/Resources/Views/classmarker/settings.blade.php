@extends('layouts.master')

@section('title') ClassMarker settings @endsection

@section('css')
@include('vd::classmarker._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('li_2') ClassMarker @endslot
        @slot('li_2_link') {{ route('vd-classmarker.index') }} @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div class="vdcm">
        @include('vd::classmarker._flash')
        @include('vd::classmarker._nav', ['active' => 'vd-classmarker.settings'])

        <div class="row g-3">
            <div class="col-xl-7">
                {{-- ClassMarker and the report --}}
                <form class="card" id="vdcmSettings" novalidate>
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">ClassMarker</h4>
                        <p class="small text-secondary">In ClassMarker: My Account &gt; API keys. The key needs access to the links of the courses. Both are kept encrypted and never shown again.</p>
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label for="vdcmKey" class="form-label text-dark">API key</label>
                                <input type="password" class="form-control" id="vdcmKey" name="apiKey" autocomplete="off" placeholder="{{ $apiKey ? 'Saved: ' . $apiKey : 'Paste the API key' }}">
                            </div>
                            <div class="col-md-6">
                                <label for="vdcmSecret" class="form-label text-dark">API secret</label>
                                <input type="password" class="form-control" id="vdcmSecret" name="apiSecret" autocomplete="off" placeholder="{{ $apiSecret ? 'Saved: ' . $apiSecret : 'Paste the API secret' }}">
                            </div>
                        </div>
                        <small class="text-body-secondary d-block mb-3">Leave a box empty to keep what is saved.</small>
                        <div class="d-flex flex-wrap gap-2 mb-4">
                            <button type="button" class="btn btn-outline-primary" id="vdcmTest" @disabled(! $apiKey || ! $apiSecret)><i class="bx bx-plug me-1"></i>Test connection</button>
                            @if ($apiKey || $apiSecret)
                                <button type="button" class="btn btn-link text-danger" id="vdcmForget">Remove the key and secret</button>
                            @endif
                        </div>
                        <div id="vdcmTestResult" class="mb-3"></div>

                        <h4 class="card-title text-dark mb-2">The report</h4>
                        <div class="row g-2 mb-2">
                            <div class="col-md-4">
                                <label for="vdcmPass" class="form-label text-dark">Pass mark (%) <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" id="vdcmPass" name="passMark" min="0" max="100" step="0.01" value="{{ rtrim(rtrim(number_format($passMark, 2, '.', ''), '0'), '.') }}">
                            </div>
                            <div class="col-md-8">
                                <label for="vdcmTz" class="form-label text-dark">Months are counted in <span class="text-danger">*</span></label>
                                <select class="form-select" id="vdcmTz" name="timezone">
                                    @foreach ($timezones as $zone)
                                        <option value="{{ $zone }}" @selected($zone === $timezone)>{{ $zone }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <p class="small text-secondary mb-3">
                            The default is New York time (America/New_York): a test finished at 11 PM on the last day of the month in New York is in that month.
                            The old Course Report Generator used its own server's clock. The day in column F is the day in this time zone too.
                        </p>
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" role="switch" id="vdcmAuto" @checked($auto)>
                            <label class="form-check-label text-dark" for="vdcmAuto">Read new results by itself once a day</label>
                            <div><small class="text-body-secondary">ClassMarker gives only the last 3 months, so results are kept here as they come. "Get the results" reads them at any time too.</small></div>
                        </div>
                        <button type="submit" class="btn btn-primary" id="vdcmSave"><i class="bx bx-save me-1"></i>Save</button>
                    </div>
                </form>

                {{-- the states --}}
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">States read by the AI or set by you</h4>
                        <p class="small text-secondary">
                            What people typed as their state is read from a fixed list first (Texas is TX, Ontario is ON). A spelling the list does not know is read once by the AI and kept here.
                            Correct one and it is used for everyone who typed it. Nothing is guessed: a state nobody knows is left empty and the row is marked to check.
                        </p>
                        @if ($states->isEmpty())
                            <div class="vdcm-empty">
                                <i class="bx bx-map text-secondary"></i>
                                <p class="text-dark mt-2 mb-1">None yet.</p>
                                <small class="text-secondary">They show here after a report met a spelling the list does not know.</small>
                            </div>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light"><tr><th class="text-dark">Typed</th><th class="text-dark">Code</th><th class="text-dark">From</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach ($states as $s)
                                            <tr>
                                                <td class="text-dark">{{ $s->written }}</td>
                                                <td>@if ($s->code)<span class="vdcm-cell text-dark">{{ $s->code }}</span>@else<span class="badge bg-warning text-dark">Not known</span>@endif</td>
                                                <td><small class="text-secondary">{{ \App\Modules\VetDentistry\Models\VdCmState::SOURCES[$s->source] ?? $s->source }}</small></td>
                                                <td class="text-end vdcm-actions">
                                                    <button type="button" class="btn btn-sm btn-light vdcm-state-edit" data-written="{{ $s->written }}" data-code="{{ $s->code }}"><i class="bx bx-edit"></i></button>
                                                    <button type="button" class="btn btn-sm btn-link text-secondary vdcm-state-forget" data-id="{{ $s->id }}" title="Forget it: read it again next time">Forget</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                {{-- Google Sheets --}}
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">Google Sheets (optional)</h4>
                        <p class="small text-secondary">For "Write to the Google Sheet" on a course: the month's tab is made in the course's own Google Sheet, as the old tool did. The downloads work without it.</p>
                        @if ($googleEmail)
                            <div class="alert {{ $googleReady ? 'alert-success' : 'alert-danger' }} text-dark mb-2">
                                <i class="bx {{ $googleReady ? 'bx-check-circle' : 'bx-error-circle' }} me-1"></i>
                                {{ $googleReady ? 'Saved:' : 'Saved, but it cannot be read on this server:' }} <strong>{{ $googleEmail }}</strong>
                            </div>
                            <p class="small text-dark">Share each course's Google Sheet with that address as an <strong>Editor</strong>.</p>
                            <button type="button" class="btn btn-sm btn-link text-danger px-0" id="vdcmGoogleRemove">Remove the service account</button>
                            <hr>
                            <p class="small text-secondary mb-2">To use another one, paste it below.</p>
                        @endif
                        <ol class="small text-dark ps-3">
                            <li>In Google Cloud, switch on the <strong>Google Sheets API</strong> for the project.</li>
                            <li>IAM &amp; Admin &gt; Service accounts: open (or make) one, Keys &gt; Add key &gt; JSON.</li>
                            <li>Paste the whole file here, or pick it.</li>
                        </ol>
                        <form id="vdcmGoogle" novalidate>
                            <div class="mb-2">
                                <label for="vdcmGoogleKey" class="form-label text-dark">Service account JSON</label>
                                <textarea class="form-control font-monospace small" id="vdcmGoogleKey" name="key" rows="4" placeholder='{"type": "service_account", ...}' autocomplete="off" spellcheck="false"></textarea>
                            </div>
                            <div class="mb-3">
                                <label for="vdcmGoogleFile" class="form-label text-dark">or its file</label>
                                <input type="file" class="form-control" id="vdcmGoogleFile" name="keyFile" accept=".json,application/json">
                            </div>
                            <button type="submit" class="btn btn-primary" id="vdcmGoogleSave"><i class="bx bx-save me-1"></i>Save the service account</button>
                        </form>
                    </div>
                </div>

                {{-- reading --}}
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-2">Reading from ClassMarker</h4>
                        @php
                            $fmt = fn ($t) => $t ? \Carbon\Carbon::createFromTimestamp($t, 'Asia/Manila')->format('M j, Y g:i A') : 'never';
                        @endphp
                        <ul class="small text-dark ps-3 mb-0">
                            <li>Last complete read: {{ $fmt($fetch['doneAt']) }} (Manila){{ $fetch['saved'] !== null ? ', ' . $fetch['saved'] . ' results, ' . $fetch['new'] . ' new' : '' }}</li>
                            <li>Results here from {{ $fmt($fetch['from']) }} to {{ $fmt($fetch['upTo']) }}</li>
                            @if ($fetch['runFrom'] !== null)<li>A read stopped halfway; it goes on next.</li>@endif
                            <li>Calls in the last hour: {{ $calls }} of 30{{ $nextCallAt ? '; the next is possible at ' . \App\Modules\VetDentistry\Services\Classmarker\ClassmarkerApi::clock($nextCallAt) : '' }}</li>
                            @if ($fetch['error'])<li class="text-danger">Last problem ({{ $fmt($fetch['errorAt']) }}): {{ $fetch['error'] }}</li>@endif
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- set a state --}}
    <div class="modal fade" id="vdcmStateModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="vdcmStateForm" novalidate>
                <div class="modal-header">
                    <h5 class="modal-title text-dark">The code for “<span id="vdcmStateWritten"></span>”</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label for="vdcmStateCode" class="form-label text-dark">2-letter code</label>
                    <input type="text" class="form-control text-uppercase" id="vdcmStateCode" maxlength="2" placeholder="TX, ON, UK…">
                    <small class="text-body-secondary">Empty: nobody knows it (the file says STATE = N/A and the row is marked to check).</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="vdcmStateSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- confirm --}}
    <div class="modal fade" id="vdcmConfirm" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i><span id="vdcmConfirmTitle"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0" id="vdcmConfirmText"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="vdcmConfirmYes">Remove</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('vd::classmarker._js')
<script>
$(document).ready(function () {
    const stateModal = new bootstrap.Modal(document.getElementById('vdcmStateModal'));
    const confirmModal = new bootstrap.Modal(document.getElementById('vdcmConfirm'));
    let confirmDo = null;
    let stateWritten = null;
    const reload = function () { setTimeout(function () { location.reload(); }, 700); };

    function ask(title, text, then) {
        $('#vdcmConfirmTitle').text(title);
        $('#vdcmConfirmText').text(text);
        confirmDo = then;
        confirmModal.show();
    }
    $('#vdcmConfirmYes').on('click', function () {
        if (confirmDo) confirmDo($(this));
    });

    $('#vdcmSettings').on('submit', function (e) {
        e.preventDefault();
        vdcm.post(@json(route('vd-classmarker.settings-save')), {
            apiKey: $('#vdcmKey').val().trim(), apiSecret: $('#vdcmSecret').val().trim(),
            passMark: $('#vdcmPass').val(), timezone: $('#vdcmTz').val(), auto: $('#vdcmAuto').is(':checked') ? 1 : 0,
        }, $('#vdcmSave'), 'Saving…').done(function (res) {
            if (res.success) { toastr.success(res.message); reload(); }
        });
    });

    $('#vdcmTest').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.settings-test')), {}, $(this), 'Asking ClassMarker…').done(function (res) {
            const ok = res.success && !(res.data && res.data.missing && res.data.missing.length);
            $('#vdcmTestResult').html('<div class="alert ' + (ok ? 'alert-success' : 'alert-warning') + ' text-dark mb-0"><i class="bx ' + (ok ? 'bx-check-circle' : 'bx-error') + ' me-1"></i>' + vdcm.esc(res.message) + '</div>');
        }).fail(function (xhr) {
            $('#vdcmTestResult').html('<div class="alert alert-danger text-dark mb-0"><i class="bx bx-error-circle me-1"></i>' + vdcm.esc((xhr.responseJSON && xhr.responseJSON.message) || 'That did not work.') + '</div>');
        });
    });

    $('#vdcmForget').on('click', function () {
        ask('Remove the ClassMarker key', 'The key and secret are removed from DS AXIS. Results already read stay here.', function ($b) {
            vdcm.post(@json(route('vd-classmarker.settings-forget')), {}, $b, 'Removing…').done(function (res) {
                if (res.success) { confirmModal.hide(); toastr.success(res.message); reload(); }
            });
        });
    });

    $('#vdcmGoogle').on('submit', function (e) {
        e.preventDefault();
        const fd = new FormData();
        fd.append('key', $('#vdcmGoogleKey').val());
        const f = $('#vdcmGoogleFile')[0].files[0];
        if (f) fd.append('keyFile', f);
        vdcm.post(@json(route('vd-classmarker.google-save')), fd, $('#vdcmGoogleSave'), 'Saving…').done(function (res) {
            if (res.success) { toastr.success(res.message); reload(); }
        });
    });

    $('#vdcmGoogleRemove').on('click', function () {
        ask('Remove the service account', 'DS AXIS stops writing to the Google Sheets. The downloads keep working.', function ($b) {
            vdcm.post(@json(route('vd-classmarker.google-remove')), {}, $b, 'Removing…').done(function (res) {
                if (res.success) { confirmModal.hide(); toastr.success(res.message); reload(); }
            });
        });
    });

    $('.vdcm-state-edit').on('click', function () {
        stateWritten = String($(this).data('written'));
        $('#vdcmStateWritten').text(stateWritten);
        $('#vdcmStateCode').val($(this).data('code') || '');
        stateModal.show();
    });
    $('#vdcmStateForm').on('submit', function (e) {
        e.preventDefault();
        vdcm.post(@json(route('vd-classmarker.state-save')), { written: stateWritten, code: $('#vdcmStateCode').val().trim().toUpperCase() }, $('#vdcmStateSave'), 'Saving…').done(function (res) {
            if (res.success) { stateModal.hide(); toastr.success(res.message); reload(); }
        });
    });

    $('.vdcm-state-forget').on('click', function () {
        vdcm.post(@json(route('vd-classmarker.state-delete')), { id: $(this).data('id') }, $(this), '…').done(function (res) {
            if (res.success) { toastr.success(res.message); reload(); }
        });
    });
});
</script>
@endsection
