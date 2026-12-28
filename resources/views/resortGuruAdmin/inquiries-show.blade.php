@extends('layouts.master')

@section('title') Business Inquiry #{{ $row->id }} @endsection

@section('css')
<link href="{{ URL::asset('/build/libs/sweetalert2/sweetalert2.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Business Inquiry #{{ $row->id }} @endslot
@endcomponent

@php
    [$label, $color] = $statuses[$row->status] ?? [ucfirst($row->status), 'secondary'];
    $site = $row->website ? (preg_match('~^https?://~i', $row->website) ? $row->website : 'https://' . ltrim($row->website, '/')) : null;
    // opens the email window (_inquiry-email); the mailto: is only for when its script could not run
    $mailAttrs = 'data-id="' . e($row->id) . '" data-name="' . e($row->contact_name) . '" data-email="' . e($row->email) . '" data-business="' . e($row->business_name) . '"';
    $mailto = 'mailto:' . $row->email . '?subject=' . rawurlencode('Your listing on Tourist Guide PH: ' . $row->business_name);
@endphp

<div class="mb-3">
    <a href="{{ route('resort-guru-inquiries.index') }}" class="btn btn-sm btn-light"><i class="bx bx-arrow-back"></i> All inquiries</a>
</div>

<div class="row">
    <div class="col-xl-8">
        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                    <div>
                        <h4 class="mb-1">{{ $row->business_name }}</h4>
                        <p class="text-muted mb-0">{{ $types[$row->business_type] ?? $row->business_type }} &middot; {{ $row->town }}@if($row->town && $row->province), @endif{{ $row->province }}</p>
                    </div>
                    <span class="badge bg-{{ $color }} fs-6" id="inqStatusBadge">{{ $label }}</span>
                </div>

                <table class="table table-sm mb-4">
                    <tbody>
                        <tr><th style="width:12rem">Contact person</th><td>{{ $row->contact_name }}</td></tr>
                        <tr><th>Email</th><td><a href="{{ $mailto }}" class="inq-email" {!! $mailAttrs !!} title="Write to {{ $row->contact_name }} from TouristGuide.ph's mailbox">{{ $row->email }}</a></td></tr>
                        <tr><th>Phone</th><td>@if($row->phone)<a href="tel:{{ preg_replace('~[^0-9+]~', '', $row->phone) }}">{{ $row->phone }}</a>@else<span class="text-muted">Not given</span>@endif</td></tr>
                        <tr><th>Website / Facebook</th><td>@if($site)<a href="{{ $site }}" target="_blank" rel="noopener nofollow">{{ $row->website }}</a>@else<span class="text-muted">Not given</span>@endif</td></tr>
                        <tr><th>Agreed to be contacted</th><td>{{ $row->consent ? 'Yes' : 'No' }}</td></tr>
                        <tr><th>Sent from</th><td>@if($row->source_url)<a href="{{ $row->source_url }}" target="_blank" rel="noopener">{{ $row->source_url }}</a>@else<span class="text-muted">The form page</span>@endif @if($row->origin)<small class="text-muted">({{ $row->origin }})</small>@endif</td></tr>
                        <tr><th>Submitted</th><td>{{ \Carbon\Carbon::parse($row->created_at)->format('M j, Y g:i A') }} <small class="text-muted">({{ \Carbon\Carbon::parse($row->created_at)->diffForHumans() }})</small></td></tr>
                    </tbody>
                </table>

                <h6 class="text-uppercase text-muted small fw-bold">Their message</h6>
                <div class="p-3 rounded bg-light" style="white-space:pre-wrap">{{ $row->message ?: 'No message.' }}</div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                    <h5 class="card-title mb-0"><i class="bx bx-history me-1"></i>Emails with {{ $row->contact_name }}</h5>
                    <a href="{{ $mailto }}" class="btn btn-primary btn-sm text-nowrap inq-email" {!! $mailAttrs !!}><i class="bx bx-edit me-1"></i>Write an email</a>
                </div>
                <small class="text-secondary d-block mb-3">What was written to them from here or the Mailbox, what they wrote back, and the Email flows' emails. Newest first.</small>
                <div class="ie-history ie-page" data-inq-history="{{ $row->id }}" id="inqHistory"></div>
            </div>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title mb-3">Follow-up</h5>
                <form id="inqForm">
                    <div class="mb-3">
                        <label class="form-label" for="inqStatus">Status</label>
                        <select id="inqStatus" name="status" class="form-select">
                            @foreach($statuses as $key => [$l, $c])
                                <option value="{{ $key }}" @selected($row->status === $key)>{{ $l }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="inqNotes">Notes</label>
                        <textarea id="inqNotes" name="admin_notes" rows="6" class="form-control" placeholder="Calls, emails, what was agreed...">{{ $row->admin_notes }}</textarea>
                    </div>
                    <button type="submit" class="btn btn-primary w-100"><i class="bx bx-save"></i> Save</button>
                </form>
                @if($row->handled_at)
                    <p class="text-muted small mt-3 mb-0">Last updated {{ \Carbon\Carbon::parse($row->handled_at)->diffForHumans() }}@if($handler) by {{ $handler }}@endif.</p>
                @endif
            </div>
        </div>
        <div class="card">
            <div class="card-body">
                <a href="{{ $mailto }}" class="btn btn-outline-primary w-100 mb-2 inq-email" {!! $mailAttrs !!}><i class="bx bx-envelope"></i> Email {{ $row->contact_name }}</a>
                <button type="button" class="btn btn-outline-danger w-100" onclick="inqDelete()"><i class="bx bx-trash"></i> Delete inquiry</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@include('resortGuruAdmin._inquiry-email')
<script>
// the emails so far, and after a send: the new list (_inquiry-email fills it) and the status
InqEmail.render($('#inqHistory'), @json($emails));
$(document).on('inq-email:sent', function (e, id, d) {
    if (id !== {{ (int) $row->id }} || !d.status) return;
    $('#inqStatusBadge').attr('class', 'badge fs-6 bg-' + d.statusColor).text(d.statusLabel);
    $('#inqStatus').val(d.status);
});
document.getElementById('inqForm').addEventListener('submit', function (e) {
    e.preventDefault();
    $.post('{{ route("resort-guru-inquiries.update") }}', {
        _token: '{{ csrf_token() }}',
        id: {{ $row->id }},
        status: document.getElementById('inqStatus').value,
        admin_notes: document.getElementById('inqNotes').value
    }).done(function () {
        toastr.success('Saved.');
        setTimeout(function () { location.reload(); }, 700);
    }).fail(function (xhr) {
        toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not save.');
    });
});
function inqDelete() {
    Swal.fire({
        title: 'Delete this inquiry?',
        text: 'The details from {{ addslashes($row->business_name) }} will be removed for good.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, delete',
        confirmButtonColor: '#f46a6a',
    }).then(function (r) {
        if (!r.isConfirmed) return;
        $.ajax({ url: '{{ route("resort-guru-inquiries.destroy") }}', type: 'DELETE', data: { _token: '{{ csrf_token() }}', id: {{ $row->id }} } })
            .done(function () { toastr.success('Deleted.'); setTimeout(function () { location.href = '{{ route("resort-guru-inquiries.index") }}'; }, 700); })
            .fail(function () { toastr.error('Could not delete.'); });
    });
}
</script>
@endsection
