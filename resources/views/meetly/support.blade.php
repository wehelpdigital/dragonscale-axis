@extends('layouts.master')

@php use App\Models\MeetlySupportTicket; @endphp

@section('title') LemonJuice.io Support @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
<style>
    #ml .tk-tick { width: 2.25rem; }
    #ml .tk-bulk { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; padding: .5rem .75rem; margin-bottom: .75rem;
        border: 1px solid var(--bs-primary-border-subtle); background: var(--bs-primary-bg-subtle); border-radius: .5rem; }
    #ml .tk-bulk.d-none { display: none !important; }
</style>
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
                <p class="text-secondary small mb-3">What Meetly's support form sends. Open a ticket to reply: the client sees your answer in Meetly and gets an e-mail. Close it when it's done (Close on its row, or tick several and Close them): the sidebar's number counts open tickets only.</p>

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
                    @php $closable = $tickets->getCollection()->where('status', '!=', MeetlySupportTicket::CLOSED)->count(); @endphp
                    <div class="tk-bulk d-none" id="tkBulk" role="region" aria-label="The ticked tickets">
                        <span class="text-dark"><b id="tkBulkN">0</b> ticked</span>
                        <button type="button" class="btn btn-sm btn-dark" id="tkBulkClose"><i class="bx bx-check-circle me-1"></i>Close them</button>
                        <button type="button" class="btn btn-sm btn-light" id="tkBulkClear">Untick all</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light"><tr>
                                <th class="tk-tick">@if ($closable)<input type="checkbox" class="form-check-input" id="tkTickAll" aria-label="Tick every open ticket on this page">@endif</th>
                                <th>Ticket</th><th>Subject</th><th>From</th><th>Category</th><th>Status</th><th>Received</th><th class="text-end"><span class="visually-hidden">Close</span></th>
                            </tr></thead>
                            <tbody>
                                @foreach ($tickets as $t)
                                    <tr data-id="{{ $t->id }}">
                                        <td class="tk-tick">@if ($t->status !== MeetlySupportTicket::CLOSED)<input type="checkbox" class="form-check-input tk-tick-one" value="{{ $t->id }}" aria-label="Tick {{ $t->number }}">@endif</td>
                                        <td><a href="{{ route('meetly-support.show', ['id' => $t->id]) }}" class="mono fw-semibold">{{ $t->number }}</a></td>
                                        <td><a href="{{ route('meetly-support.show', ['id' => $t->id]) }}" class="text-dark">{{ $t->subject }}</a></td>
                                        <td class="text-dark">{{ $t->name }}<div class="sub">{{ $t->email }}</div></td>
                                        <td class="text-dark">{{ $t->categoryLabel() }}</td>
                                        <td><span class="badge {{ $t->statusBadge() }}">{{ $t->statusLabel() }}</span></td>
                                        <td class="text-secondary">{{ \App\Services\Meetly\MeetlyTime::show($t->created_at) }}</td>
                                        <td class="text-end">@if ($t->status !== MeetlySupportTicket::CLOSED)<button type="button" class="btn btn-sm btn-light tk-close" data-id="{{ $t->id }}" data-number="{{ $t->number }}" title="Close this ticket"><i class="bx bx-check-circle me-1"></i>Close</button>@endif</td>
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

    <div class="modal fade" id="tkCloseModal" tabindex="-1" aria-labelledby="tkCloseTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="tkCloseTitle"><i class="bx bx-check-circle text-success me-2"></i>Close <span id="tkCloseWhat">this ticket</span>?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cancel"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1">The client sees it as closed in Meetly, and it leaves the sidebar's number.</p>
                    <small class="text-secondary">If the client writes again, it opens again by itself and is counted again. You can also open it again on its page (Status: Open).</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-dark" id="tkCloseGo"><i class="bx bx-check-circle me-1"></i>Close</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
@include('meetly._script-helpers')

    // Close: one (its row's button) or the ticked ones
    const ticked = () => $('.tk-tick-one:checked').map(function () { return parseInt(this.value, 10); }).get();
    const showBulk = () => {
        const n = ticked().length;
        $('#tkBulkN').text(n);
        $('#tkBulk').toggleClass('d-none', n === 0);
        $('#tkTickAll').prop('checked', n > 0 && n === $('.tk-tick-one').length);
    };
    $(document).on('change', '.tk-tick-one', showBulk);
    $('#tkTickAll').on('change', function () { $('.tk-tick-one').prop('checked', this.checked); showBulk(); });
    $('#tkBulkClear').on('click', function () { $('.tk-tick-one').prop('checked', false); showBulk(); });

    let toClose = [];
    const askClose = (ids, what) => {
        toClose = ids;
        $('#tkCloseWhat').text(what);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('tkCloseModal')).show();
    };
    $(document).on('click', '.tk-close', function () { askClose([parseInt($(this).data('id'), 10)], String($(this).data('number'))); });
    $('#tkBulkClose').on('click', function () {
        const ids = ticked();
        if (ids.length) { askClose(ids, ids.length === 1 ? 'this ticket' : ids.length + ' tickets'); }
    });
    $('#tkCloseGo').on('click', function () {
        if (!toClose.length) { return; }
        const $b = $(this);
        busy($b, true, 'Closing…');
        $.post(@json(route('meetly-support.close')), { ids: toClose })
            .done(function (r) {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('tkCloseModal')).hide();
                toastr.success(r.message, 'Done');
                setTimeout(() => location.reload(), 800);
            })
            .fail(function (xhr) { fail(xhr, 'The tickets could not be closed.'); busy($b, false); });
    });
});
</script>
@endsection
