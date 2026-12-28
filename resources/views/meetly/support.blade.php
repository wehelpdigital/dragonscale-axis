@extends('layouts.master')

@php use App\Models\MeetlySupportTicket; @endphp

@section('title') LemonJuice.io Support @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io @endslot
        @slot('title') Support @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="card">
            <div class="card-body">
                <h4 class="card-title mb-1 text-dark">Support tickets</h4>
                <p class="text-secondary small mb-3">What Meetly's support form sends. Open a ticket to reply: the client sees your answer in Meetly and gets an e-mail. Close it when it's done.</p>

                <div class="chips mb-3">
                    @foreach (MeetlySupportTicket::STATUSES as $key => $label)
                        <a href="{{ route('meetly-support.index', array_filter(['status' => $key, 'category' => $category, 'q' => $search])) }}" class="chip {{ $status === $key ? 'is-on' : '' }} {{ $key === 'open' && ($counts[$key] ?? 0) > 0 ? 'is-hot' : '' }}">{{ $label }} <span class="n">{{ $counts[$key] ?? 0 }}</span></a>
                    @endforeach
                    <a href="{{ route('meetly-support.index', array_filter(['status' => 'all', 'category' => $category, 'q' => $search])) }}" class="chip {{ ! isset(MeetlySupportTicket::STATUSES[$status]) ? 'is-on' : '' }}">All <span class="n">{{ array_sum($counts) }}</span></a>
                </div>

                <form method="GET" action="{{ route('meetly-support.index') }}" class="filters row g-2 mb-3">
                    <input type="hidden" name="status" value="{{ $status }}">
                    <div class="col-md-5 col-xl-4">
                        <label class="form-label" for="fQ">Search</label>
                        <input type="text" class="form-control" id="fQ" name="q" value="{{ $search }}" placeholder="Number, subject, name, email or ref">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fCat">Category</label>
                        <select class="form-select" id="fCat" name="category">
                            <option value="">Any</option>
                            @foreach (config('meetly.support_categories') as $key => $label)
                                <option value="{{ $key }}" @selected($category === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100"><i class="bx bx-filter-alt me-1"></i>Filter</button>
                    </div>
                </form>

                @if ($tickets->isEmpty())
                    <div class="text-center py-4">
                        <i class="bx bx-help-circle text-secondary" style="font-size: 2.5rem;"></i>
                        <p class="text-dark mt-2 mb-1">No tickets here.</p>
                        <small class="text-secondary">Tickets appear when Meetly users write to support.</small>
                    </div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr><th>Ticket</th><th>Subject</th><th>From</th><th>Category</th><th>Status</th><th>Received</th></tr></thead>
                            <tbody>
                                @foreach ($tickets as $t)
                                    <tr>
                                        <td><a href="{{ route('meetly-support.show', ['id' => $t->id]) }}" class="mono fw-semibold">{{ $t->number }}</a></td>
                                        <td><a href="{{ route('meetly-support.show', ['id' => $t->id]) }}" class="text-dark">{{ $t->subject }}</a></td>
                                        <td class="text-dark">{{ $t->name }}<div class="sub">{{ $t->email }}</div></td>
                                        <td class="text-dark">{{ $t->categoryLabel() }}</td>
                                        <td><span class="badge {{ $t->statusBadge() }}">{{ $t->statusLabel() }}</span></td>
                                        <td class="text-secondary">{{ \App\Services\Meetly\MeetlyTime::show($t->created_at) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">{{ $tickets->links() }}</div>
                @endif
            </div>
        </div>
    </div>
@endsection
