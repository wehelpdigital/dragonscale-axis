@extends('layouts.master')

@php use App\Models\MeetlySupportTicket; use App\Services\Meetly\MeetlyTime; @endphp

@section('title') {{ $ticket->number }} · Meetly Support @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meetly Support @endslot
        @slot('title') {{ $ticket->number }} @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h4 class="text-dark mb-1">{{ $ticket->subject }} <span class="badge {{ $ticket->statusBadge() }} align-middle">{{ $ticket->statusLabel() }}</span></h4>
                <div class="text-secondary"><span class="mono">{{ $ticket->number }}</span> · {{ $ticket->categoryLabel() }} · {{ MeetlyTime::show($ticket->created_at) }}</div>
            </div>
            <a href="{{ route('meetly-support.index') }}" class="btn btn-outline-secondary"><i class="bx bx-arrow-back me-1"></i>All tickets</a>
        </div>

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Message</div>
                        <pre class="notes">{{ $ticket->message }}</pre>
                        <a href="mailto:{{ $ticket->email }}?subject={{ rawurlencode('Re: [' . $ticket->number . '] ' . $ticket->subject) }}" class="btn btn-primary mt-3"><i class="bx bx-envelope me-1"></i>Reply by email</a>
                    </div>
                </div>
            </div>
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">From</div>
                        <div class="facts" style="grid-template-columns: 1fr;">
                            <div><span>Name</span><b>{{ $ticket->name }}</b></div>
                            <div><span>Email</span><b>{{ $ticket->email }}</b></div>
                            <div><span>Meetly client</span><b>@if ($client)<a href="{{ route('meetly-clients.show', ['ref' => $client->ref]) }}">{{ $client->name ?: $client->ref }}</a> · {{ ucfirst((string) $client->plan) }}@elseif ($ticket->ref)<span class="mono">{{ $ticket->ref }}</span>@else Not signed in @endif</b></div>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Status &amp; internal notes</div>
                        <form method="POST" action="{{ route('meetly-support.save') }}">
                            @csrf
                            <input type="hidden" name="id" value="{{ $ticket->id }}">
                            <label class="form-label text-dark" for="tStatus">Status</label>
                            <select class="form-select mb-2" id="tStatus" name="status">
                                @foreach (MeetlySupportTicket::STATUSES as $key => $label)
                                    <option value="{{ $key }}" @selected($ticket->status === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <label class="form-label text-dark" for="tNotes">Internal notes (never sent to the client)</label>
                            <textarea class="form-control" id="tNotes" name="internalNotes" rows="6" maxlength="20000">{{ old('internalNotes', $ticket->internalNotes) }}</textarea>
                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Save</button>
                        </form>
                        <p class="sub mt-3 mb-0">
                            @if ($ticket->answeredAt)Answered {{ MeetlyTime::show($ticket->answeredAt) }}. @endif
                            @if ($ticket->closedAt)Closed {{ MeetlyTime::show($ticket->closedAt) }}. @endif
                            @if ($handler)Last handled by {{ $handler->name }}.@endif
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
