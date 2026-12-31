@extends('layouts.master')

@php use App\Models\MeetlySupportTicket; use App\Services\Meetly\MeetlyTime; @endphp

@section('title') {{ $ticket->number }} · LemonJuice.io Support @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
<style>
    #ml .thread { display: grid; gap: .75rem; }
    #ml .thread .msg { max-width: 92%; }
    #ml .thread .msg.is-staff { margin-left: auto; }
    #ml .thread .msg.is-staff pre.notes { background: var(--bs-primary-bg-subtle); }
    #ml .thread .who { font-size: .8rem; font-weight: 600; color: var(--bs-emphasis-color); margin-bottom: .25rem; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io Support @endslot
        @slot('title') {{ $ticket->number }} @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h4 class="text-dark mb-1">{{ $ticket->subject }} <span class="badge {{ $ticket->statusBadge() }} align-middle">{{ $ticket->statusLabel() }}</span></h4>
                <div class="text-secondary"><span class="mono">{{ $ticket->number }}</span> · {{ $ticket->categoryLabel() }} · {{ MeetlyTime::show($ticket->created_at) }}</div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                @if ($ticket->status !== MeetlySupportTicket::CLOSED)
                    <button type="button" class="btn btn-dark" data-bs-toggle="modal" data-bs-target="#tkCloseModal"><i class="bx bx-check-circle me-1"></i>Close ticket</button>
                @endif
                <a href="{{ route('meetly-support.index') }}" class="btn btn-outline-secondary"><i class="bx bx-arrow-back me-1"></i>All tickets</a>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Conversation</div>
                        <div class="thread">
                            <div class="msg is-customer">
                                <div class="who">{{ $ticket->name }} <span class="sub">· {{ MeetlyTime::show($ticket->created_at) }}</span></div>
                                <pre class="notes">{{ $ticket->message }}</pre>
                            </div>
                            @foreach ($messages as $m)
                                <div class="msg {{ $m->isStaff() ? 'is-staff' : 'is-customer' }}">
                                    <div class="who">{{ $m->authorName ?: ($m->isStaff() ? 'Support' : $ticket->name) }}
                                        <span class="sub">· {{ $m->isStaff() ? 'Staff' . ($m->via === 'meetly' ? ', from LemonJuice admin' : '') : 'Client' }} · {{ MeetlyTime::show($m->created_at) }}</span></div>
                                    <pre class="notes">{{ $m->body }}</pre>
                                </div>
                            @endforeach
                        </div>

                        @if ($threads)
                            <form method="POST" action="{{ route('meetly-support.reply') }}" class="mt-3">
                                @csrf
                                <input type="hidden" name="id" value="{{ $ticket->id }}">
                                <label class="form-label text-dark" for="tReply">Reply to {{ $ticket->name }}</label>
                                <textarea class="form-control" id="tReply" name="body" rows="5" maxlength="10000" required placeholder="Write in plain, friendly words. The client sees it in Meetly and gets an e-mail with a link.">{{ $errors->reply->any() ? old('body') : '' }}</textarea>
                                @if ($errors->reply->has('body'))<div class="text-danger small mt-1">{{ $errors->reply->first('body') }}</div>@endif
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <button type="submit" class="btn btn-primary"><i class="bx bx-send me-1"></i>Send reply</button>
                                    <a href="mailto:{{ $ticket->email }}?subject={{ rawurlencode('Re: [' . $ticket->number . '] ' . $ticket->subject) }}" class="btn btn-outline-secondary"><i class="bx bx-envelope me-1"></i>Reply by email instead</a>
                                </div>
                                <p class="sub mt-2 mb-0">Sending marks the ticket answered. Your first name is shown to the client.</p>
                            </form>
                        @else
                            <a href="mailto:{{ $ticket->email }}?subject={{ rawurlencode('Re: [' . $ticket->number . '] ' . $ticket->subject) }}" class="btn btn-primary mt-3"><i class="bx bx-envelope me-1"></i>Reply by email</a>
                        @endif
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

    @if ($ticket->status !== MeetlySupportTicket::CLOSED)
        <div class="modal fade" id="tkCloseModal" tabindex="-1" aria-labelledby="tkCloseTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" action="{{ route('meetly-support.close') }}" class="modal-content">
                    @csrf
                    <input type="hidden" name="id" value="{{ $ticket->id }}">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="tkCloseTitle"><i class="bx bx-check-circle text-success me-2"></i>Close {{ $ticket->number }}?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark mb-1">The client sees it as closed in Meetly, and it leaves the sidebar's number.</p>
                        <small class="text-secondary">If the client writes again, it opens again by itself. You can also open it again here (Status: Open). Your internal notes stay as they are.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-dark"><i class="bx bx-check-circle me-1"></i>Close ticket</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection
