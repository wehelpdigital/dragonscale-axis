@extends('layouts.master')

@php
    use App\Services\Meetly\MeetlyTime;
    $planName = $plans[$client->plan]['name'] ?? ucfirst((string) $client->plan);
    $effective = $client->effectivePlan();
@endphp

@section('title') {{ $client->name ?: $client->ref }} · Meetly @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meetly Clients @endslot
        @slot('title') {{ $client->name ?: $client->ref }} @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h4 class="text-dark mb-1">{{ $client->name ?: 'Unnamed client' }}
                    <span class="badge {{ \App\Models\MeetlyClient::STATUS_BADGES[$client->status] ?? 'bg-secondary' }} align-middle">{{ \App\Models\MeetlyClient::STATUSES[$client->status] ?? $client->status }}</span>
                </h4>
                <div class="text-secondary">{{ $client->email ?: 'no email' }} · <span class="mono">{{ $client->ref }}</span></div>
            </div>
            <a href="{{ route('meetly-clients.index') }}" class="btn btn-outline-secondary"><i class="bx bx-arrow-back me-1"></i>All clients</a>
        </div>

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Profile &amp; plan (as Meetly last sent it)</div>
                        <div class="facts">
                            <div><span>Plan</span><b>{{ $planName }}@if ($effective !== $client->plan) <small class="text-danger">(ended → Free)</small>@endif</b></div>
                            <div><span>Plan ends</span><b>{{ $client->planEndsAt ? MeetlyTime::show($client->planEndsAt, '', 'M j, Y') : ($client->plan === 'free' ? '—' : 'No end date') }}</b></div>
                            <div><span>Lifetime paid</span><b>₱{{ number_format($lifetimePaid, 2) }}</b></div>
                            <div><span>Mobile</span><b>{{ $client->phone ?: '—' }}</b></div>
                            <div><span>Registered</span><b>{{ MeetlyTime::show($client->registeredAt) }}</b></div>
                            <div><span>Last seen</span><b>{{ MeetlyTime::show($client->lastSeenAt) }}</b></div>
                            <div><span>Meetings</span><b>{{ number_format($client->stat('meetings')) }}</b></div>
                            <div><span>Meeting minutes</span><b>{{ number_format($client->stat('meetingMinutes')) }}</b></div>
                            <div><span>Webinar minutes</span><b>{{ number_format($client->stat('webinarMinutes')) }}</b></div>
                            <div><span>Recordings</span><b>{{ number_format($client->stat('recordings')) }}</b></div>
                            <div><span>Storage</span><b>{{ number_format($client->stat('storageBytes') / 1048576, 1) }} MB</b></div>
                            <div><span>Last synced</span><b>{{ MeetlyTime::show($client->syncedAt) }}</b></div>
                        </div>
                        @if ($client->isSuspended() && $client->statusReason)
                            <div class="alert alert-danger mt-3 mb-0"><span class="text-dark"><b>Suspended:</b> {{ $client->statusReason }}</span></div>
                        @endif
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="sec-title mb-0">Live from Meetly</div>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="mlLiveBtn" @disabled(! $linked)><i class="bx bx-refresh me-1"></i>Refresh</button>
                        </div>
                        <div id="mlLive">
                            @if ($linked)
                                <div class="skel" style="height: 8rem"></div>
                            @else
                                <p class="text-secondary mb-0">Meetly is not linked yet (MEETLY_APP_URL / MEETLY_API_TOKEN).</p>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <div class="sec-title mb-0">Payments</div>
                            <a href="{{ route('meetly-payments.index', ['ref' => $client->ref]) }}" class="btn btn-sm btn-outline-secondary">Filter in Payments</a>
                        </div>
                        @if ($payments->isEmpty())
                            <p class="text-secondary mb-0">No checkouts yet.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle mb-0">
                                    <thead class="table-light"><tr><th>Item</th><th class="text-end">Amount</th><th>Method</th><th>Status</th><th>Created</th></tr></thead>
                                    <tbody>
                                        @foreach ($payments as $p)
                                            <tr>
                                                <td><a href="{{ route('meetly-payments.show', ['id' => $p->id]) }}" class="text-dark fw-semibold">{{ $p->title }}</a></td>
                                                <td class="text-end text-dark">₱{{ number_format((float) $p->amount, 2) }}</td>
                                                <td class="text-dark">{{ $p->methodLabel() ?? '—' }}</td>
                                                <td><span class="badge {{ $p->statusBadge() }}">{{ $p->statusLabel() }}</span></td>
                                                <td class="text-secondary">{{ MeetlyTime::show($p->created_at) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Events sent to Meetly</div>
                        @if ($events->isEmpty())
                            <p class="text-secondary mb-0">No events for this client yet.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead class="table-light"><tr><th>Event</th><th>Details</th><th>Delivery</th><th>When</th></tr></thead>
                                    <tbody>
                                        @foreach ($events as $e)
                                            @php $data = $e->payload()['data'] ?? []; @endphp
                                            <tr>
                                                <td class="text-dark">{{ $e->typeLabel() }}<div class="sub mono">{{ $e->type }}</div></td>
                                                <td class="text-secondary small">
                                                    @if ($e->type === 'client.plan') {{ ucfirst((string) ($data['plan'] ?? '')) }} until {{ MeetlyTime::show($data['endsAt'] ?? null, 'no end', 'M j, Y') }}
                                                    @elseif ($e->type === 'client.status') {{ ucfirst((string) ($data['status'] ?? '')) }}
                                                    @elseif ($e->type === 'client.hours') @if ((float) ($data['hours'] ?? 0) > 0)+{{ (float) $data['hours'] }} h of webinar time for {{ (int) ($data['validDays'] ?? 0) }} days @else−{{ abs((float) ($data['hours'] ?? 0)) }} h of webinar time @endif
                                                    @elseif ($e->type === 'client.credits') @if ((int) ($data['credits'] ?? 0) > 0)+{{ number_format((int) $data['credits']) }} credits for {{ (int) ($data['validDays'] ?? 0) }} days @else−{{ number_format(abs((int) ($data['credits'] ?? 0))) }} credits @endif
                                                    @elseif ($e->type === 'payment.updated') {{ $data['title'] ?? '' }} → {{ $data['status'] ?? '' }}
                                                    @endif
                                                    @if (! empty($data['reason']))<div>“{{ $data['reason'] }}”</div>@endif
                                                </td>
                                                <td><span class="badge {{ $e->statusBadge() }}">{{ $e->statusLabel() }}</span>
                                                    <div class="sub">{{ $e->attempts }} attempt{{ $e->attempts === 1 ? '' : 's' }}@if ($e->lastError) · {{ $e->lastError }}@endif</div>
                                                    @if ($e->status !== 'delivered')
                                                        <form method="POST" action="{{ route('meetly-events.retry') }}" class="mt-1">@csrf<input type="hidden" name="id" value="{{ $e->id }}">
                                                            <button type="submit" class="btn btn-sm btn-outline-warning py-0">Send now</button></form>
                                                    @endif
                                                </td>
                                                <td class="text-secondary small">{{ MeetlyTime::show($e->created_at) }}</td>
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
                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Set plan &amp; end date</div>
                        <p class="text-secondary small">Sets, extends or comps a plan in Meetly at once (no charge). Free removes the paid plan.</p>
                        <form method="POST" action="{{ route('meetly-clients.action') }}">
                            @csrf
                            <input type="hidden" name="ref" value="{{ $client->ref }}">
                            <input type="hidden" name="action" value="plan">
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="form-label text-dark" for="mlPlan">Plan</label>
                                    <select class="form-select" id="mlPlan" name="plan">
                                        @foreach ($plans as $key => $plan)
                                            @continue(\App\Services\Meetly\MeetlySettings::isRetired($key))
                                            <option value="{{ $key }}" @selected(old('plan', $client->plan) === $key)>{{ $plan['name'] }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark" for="mlEnds">Ends on</label>
                                    <input type="date" class="form-control" id="mlEnds" name="endsAt" value="{{ old('endsAt', MeetlyTime::dateInput($client->planEndsAt)) }}">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="mlPlanReason">Reason <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="mlPlanReason" name="reason" maxlength="500" placeholder="e.g. Comped 1 month for the outage" required>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Set plan</button>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Add or remove webinar time</div>
                        <p class="text-secondary small">The hours an audience can watch this client's webinars inside Meetly. Added time is free (no payment); taking time away only touches what is unused. Meetly keeps the reason. The balance is under “Live from Meetly”.</p>
                        <form method="POST" action="{{ route('meetly-clients.action') }}">
                            @csrf
                            <input type="hidden" name="ref" value="{{ $client->ref }}">
                            <input type="hidden" name="action" value="hours">
                            <div class="row g-2">
                                <div class="col-12">
                                    <div class="btn-group w-100" role="group" aria-label="Add or remove webinar time">
                                        <input type="radio" class="btn-check" name="direction" id="mlHoursAdd" value="add" @checked(old('direction', 'add') === 'add')>
                                        <label class="btn btn-outline-success" for="mlHoursAdd"><i class="bx bx-plus me-1"></i>Add</label>
                                        <input type="radio" class="btn-check" name="direction" id="mlHoursRemove" value="remove" @checked(old('direction') === 'remove')>
                                        <label class="btn btn-outline-danger" for="mlHoursRemove"><i class="bx bx-minus me-1"></i>Remove</label>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark" for="mlHours">Hours</label>
                                    <input type="number" class="form-control" id="mlHours" name="hours" min="0.5" max="10000" step="0.5" value="{{ old('hours', $hourPack['hours']) }}" required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark" for="mlDays">Valid for (days)</label>
                                    <input type="number" class="form-control" id="mlDays" name="validDays" min="1" max="3650" value="{{ old('validDays', $hourPack['validDays']) }}">
                                    <div class="form-text">Only when adding.</div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="mlHoursReason">Reason <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="mlHoursReason" name="reason" maxlength="500" placeholder="e.g. Sorry for the dropped webinar" required>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-time-five me-1"></i>Save webinar time</button>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">{{ $client->isSuspended() ? 'Reactivate' : 'Suspend' }}</div>
                        <p class="text-secondary small">{{ $client->isSuspended() ? 'They can sign in and host again.' : 'A suspended client cannot sign in or host meetings.' }}</p>
                        <form method="POST" action="{{ route('meetly-clients.action') }}">
                            @csrf
                            <input type="hidden" name="ref" value="{{ $client->ref }}">
                            <input type="hidden" name="action" value="{{ $client->isSuspended() ? 'activate' : 'suspend' }}">
                            <label class="form-label text-dark" for="mlStatusReason">Reason <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="mlStatusReason" name="reason" maxlength="500" required>
                            <button type="submit" class="btn {{ $client->isSuspended() ? 'btn-success' : 'btn-danger' }} mt-3">
                                <i class="bx {{ $client->isSuspended() ? 'bx-check-circle' : 'bx-block' }} me-1"></i>{{ $client->isSuspended() ? 'Reactivate client' : 'Suspend client' }}
                            </button>
                        </form>
                    </div>
                </div>

                @include('meetly._account-card')

                <div class="card">
                    <div class="card-body">
                        <div class="sec-title">Admin notes</div>
                        <form method="POST" action="{{ route('meetly-clients.action') }}">
                            @csrf
                            <input type="hidden" name="ref" value="{{ $client->ref }}">
                            <input type="hidden" name="action" value="notes">
                            <textarea class="form-control" name="notes" rows="5" maxlength="10000" placeholder="Only admins see these.">{{ old('notes', $client->notes) }}</textarea>
                            <button type="submit" class="btn btn-outline-primary mt-2"><i class="bx bx-save me-1"></i>Save notes</button>
                        </form>
                    </div>
                </div>

                @if ($tickets->isNotEmpty())
                    <div class="card">
                        <div class="card-body">
                            <div class="sec-title">Support tickets</div>
                            @foreach ($tickets as $t)
                                <div class="mb-2"><a href="{{ route('meetly-support.show', ['id' => $t->id]) }}" class="mono">{{ $t->number }}</a>
                                    <span class="text-dark">{{ $t->subject }}</span> <span class="badge {{ $t->statusBadge() }}">{{ $t->statusLabel() }}</span></div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
@include('meetly._script-helpers')

    const meter = (used, cap, label) => {
        const pct = cap > 0 ? Math.min(100, Math.round(100 * used / cap)) : 0;
        return '<div class="mb-2"><div class="d-flex justify-content-between small"><span class="text-dark">' + esc(label) + '</span><span class="text-secondary">'
            + num(used) + (cap > 0 ? ' / ' + num(cap) : '') + '</span></div><div class="meter"><div class="' + (cap > 0 && used >= cap ? 'is-over' : '') + '" style="width:' + pct + '%"></div></div></div>';
    };
    const time = (minutes) => minutes < 60 ? num(minutes) + ' min' : num(Math.floor(minutes / 60)) + ' h' + (minutes % 60 ? ' ' + (minutes % 60) + ' min' : '');
    const load = () => {
        const $b = $('#mlLiveBtn');
        busy($b, true, '');
        $.get(@json(route('meetly-clients.live')), { ref: @json($client->ref) })
            .done((r) => {
                const d = r.data;
                $('#mlLive').html(
                    '<div class="facts mb-3"><div><span>Plan in Meetly</span><b>' + esc(d.plan || '—') + '</b></div><div><span>Ends</span><b>' + esc(d.planEndsAt || '—') + '</b></div>'
                    + '<div><span>Status</span><b>' + esc(d.status || '—') + '</b></div><div><span>Usage period</span><b>' + esc(d.period || '—') + '</b></div>'
                    + '<div><span>Recordings</span><b>' + num(d.recordings) + '</b></div></div>'
                    + '<div class="facts mb-3"><div><span>Webinar time left</span><b>' + esc(time(d.webinarTime.left)) + '</b></div><div><span>Used this period</span><b>' + esc(time(d.webinarTime.usedThisCycle)) + '</b></div></div>'
                    + (d.webinarTime.lots.length ? '<div class="table-responsive mb-3"><table class="table table-sm align-middle mb-0"><thead class="table-light"><tr><th>Webinar time</th><th class="text-end">Left</th><th>Expires</th><th>From</th></tr></thead><tbody>'
                        + d.webinarTime.lots.map((l) => '<tr><td class="text-dark">' + esc(time(l.minutes)) + (l.note ? '<div class="sub">' + esc(l.note) + '</div>' : '') + '</td><td class="text-end text-dark">' + esc(time(l.left)) + '</td><td class="text-secondary">' + esc(l.expiresAt) + '</td><td class="text-secondary">' + esc(l.source) + '</td></tr>').join('')
                        + '</tbody></table></div>' : '')
                    + (d.meetingMinutes.cap > 0 ? meter(d.meetingMinutes.used, d.meetingMinutes.cap, 'Free meeting minutes') : '')
                    + meter(d.transcription.used, d.transcription.cap, 'Transcription minutes')
                    + '<div class="mb-3"><div class="d-flex justify-content-between small"><span class="text-dark">Storage</span><span class="text-secondary">' + esc(d.storage.used) + ' / ' + esc(d.storage.cap) + '</span></div>'
                    + '<div class="meter"><div style="width:' + d.storage.pct + '%"></div></div></div>'
                    + (d.meetings.length ? '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead class="table-light"><tr><th>Meeting</th><th>Started</th><th class="text-end">Min</th><th class="text-end">Peak</th><th>Engine</th></tr></thead><tbody>'
                        + d.meetings.map((m) => '<tr><td class="text-dark">' + esc(m.title) + '</td><td class="text-secondary">' + esc(m.startedAt) + '</td><td class="text-end text-dark">' + num(m.minutes) + '</td><td class="text-end text-dark">' + num(m.peak) + '</td><td class="text-secondary">' + esc(m.engine) + '</td></tr>').join('')
                        + '</tbody></table></div>' : '<p class="text-secondary small mb-0">No meetings yet.</p>')
                );
            })
            .fail((x) => $('#mlLive').html('<p class="text-secondary mb-0"><i class="bx bx-error-circle me-1"></i>' + esc((x.responseJSON && x.responseJSON.message) || 'Meetly is not reachable just now.') + ' The rest of this page is from AXIS.</p>'))
            .always(() => busy($b, false));
    };
    $('#mlLiveBtn').on('click', load);
    @if ($linked)
        load();
    @endif
});
</script>
@endsection
