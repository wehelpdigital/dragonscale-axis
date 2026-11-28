@extends('layouts.master')

@section('title') LinkedIn Dashboard @endsection

@section('css')
@include('linkedin._styles', ['tables' => false])
@endsection

@php
    $now = \App\Models\LinkedinSetting::now();
    $online = $settings->agentOnline();
    $state = (string) $settings->agentState;
    $dot = in_array($state, ['logged_out', 'challenge'], true) ? 'bad' : ($online ? ($state === 'error' ? 'warn' : 'on') : ($settings->agentLastSeenAt ? 'warn' : ''));
    $stateLabel = \App\Models\LinkedinSetting::AGENT_STATES[$state] ?? $state;
    $paused = $settings->pausedUntil && $settings->pausedUntil->gt($now);
    $invitesPaused = $settings->invitesPausedUntil && $settings->invitesPausedUntil->gt($now);
    $daysLeft = $settings->tokenDaysLeft();
    $meters = [
        ['Connect requests today', $usage['invitesToday'], (int) $settings->dailyInviteLimit, 'bx-user-plus'],
        ['Connect requests this week', $usage['invitesWeek'], (int) $settings->weeklyInviteLimit, 'bx-calendar-week'],
        ['Messages today', $usage['messagesToday'], (int) $settings->dailyMessageLimit, 'bx-message-square-dots'],
        ['Comment replies today', $usage['repliesToday'], (int) $settings->dailyReplyLimit, 'bx-comment-check'],
    ];
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LinkedIn @endslot
        @slot('title') Dashboard @endslot
    @endcomponent

    <div id="li">
        @include('linkedin._status', ['status' => $status])
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        {{-- The extension and what is switched on --}}
        <div class="agent">
            <div class="d-flex align-items-center gap-2">
                <span class="dot {{ $dot }}"></span>
                <div>
                    <b>Chrome extension:</b>
                    <span class="text-dark">{{ $online ? ($state === 'ok' || $state === 'unknown' ? 'Working' : $stateLabel) : ($settings->agentLastSeenAt ? 'Not running' : 'Not connected yet') }}</span>
                    <div class="sub">
                        @if ($settings->agentLastSeenAt)
                            Last checked in {{ $settings->agentLastSeenAt->diffForHumans() }}
                        @else
                            Install it from <a href="{{ route('linkedin-settings.index') }}">Settings</a> to start.
                        @endif
                        @if ($settings->agentMessage) · {{ $settings->agentMessage }} @endif
                    </div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <i class="bx {{ $settings->outreachEnabled ? 'bx-check-circle text-success' : 'bx-pause-circle text-secondary' }} fs-5"></i>
                <span class="text-dark">Outreach {{ $settings->outreachEnabled ? 'on' : 'off' }}</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <i class="bx {{ $settings->commentsEnabled ? 'bx-check-circle text-success' : 'bx-pause-circle text-secondary' }} fs-5"></i>
                <span class="text-dark">Comment replies {{ $settings->commentsEnabled ? 'on' : 'off' }}</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <i class="bx {{ $settings->engageEnabled ? 'bx-check-circle text-success' : 'bx-pause-circle text-secondary' }} fs-5"></i>
                <a href="{{ route('linkedin-engage.index') }}" class="text-dark">Engage {{ $settings->engageEnabled ? 'on' : 'off' }}</a>
            </div>
            <div class="d-flex align-items-center gap-2">
                <i class="bx {{ $settings->officialConnected() ? 'bx-check-circle text-success' : 'bx-x-circle text-secondary' }} fs-5"></i>
                <span class="text-dark">Posting {{ $settings->officialConnected() ? 'connected' : 'not connected' }}</span>
            </div>
            <a href="{{ route('linkedin-settings.index') }}" class="btn btn-sm btn-outline-primary ms-md-auto"><i class="bx bx-cog me-1"></i>Settings</a>
        </div>

        @if ($paused)
            <div class="alert alert-warning">
                <i class="bx bx-pause-circle me-1"></i><b>Paused until {{ $settings->pausedUntil->format('M j, g:i A') }}.</b>
                {{ $settings->pauseReason }} <a href="{{ route('linkedin-settings.index') }}" class="alert-link">Resume in Settings</a>
            </div>
        @endif
        @if ($invitesPaused)
            <div class="alert alert-warning">
                <i class="bx bx-user-x me-1"></i>Connect requests are paused until <b>{{ $settings->invitesPausedUntil->format('M j, g:i A') }}</b> (LinkedIn's weekly limit). Messages and replies carry on.
            </div>
        @endif
        @if ($settings->liMemberId && $daysLeft !== null && $daysLeft < 7)
            <div class="alert alert-warning">
                <i class="bx bx-time-five me-1"></i>
                @if ($daysLeft < 0)
                    The LinkedIn sign-in for posting has run out, so scheduled posts can't go out.
                @else
                    The LinkedIn sign-in for posting runs out in {{ $daysLeft }} {{ $daysLeft === 1 ? 'day' : 'days' }}.
                @endif
                <a href="{{ route('linkedin-settings.index') }}" class="alert-link">Connect LinkedIn again</a> (LinkedIn asks every 60 days).
            </div>
        @elseif (! $settings->liMemberId)
            <div class="alert alert-info">
                <i class="bx bx-info-circle me-1"></i>Posting to LinkedIn isn't connected yet, so posts can only be saved as drafts.
                <a href="{{ route('linkedin-settings.index') }}" class="alert-link">Connect it in Settings</a>.
            </div>
        @endif

        {{-- Today's limits --}}
        <div class="row g-3 mb-3">
            @foreach ($meters as [$label, $used, $limit, $icon])
                @php $width = $limit > 0 ? min(100, round($used / $limit * 100)) : 100; @endphp
                <div class="col-6 col-xl-3">
                    <div class="stat">
                        <i class="bx {{ $icon }}"></i>
                        <div class="flex-grow-1">
                            <b>{{ number_format($used) }} <small class="d-inline">/ {{ number_format($limit) }}</small></b>
                            <span>{{ $label }}</span>
                            <div class="meter"><i class="{{ $limit < 1 || $used >= $limit ? 'full' : '' }}" style="width: {{ $width }}%"></i></div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Today's random plan --}}
        <div class="card">
            <div class="card-body d-flex flex-wrap align-items-center gap-3">
                <i class="bx bx-shuffle text-primary" style="font-size: 1.8rem;"></i>
                <div class="flex-grow-1">
                    <h5 class="card-title text-dark mb-1">Today's plan</h5>
                    @if ($plan['rest'])
                        <p class="text-dark mb-0"><b>Day off today</b>{{ $plan['reason'] ? ' — ' . $plan['reason'] : '' }}. No new connect requests or comments; replies to new connections and comments still go out.</p>
                    @elseif ($plan['invites'] < 1 && $plan['comments'] < 1)
                        <p class="text-dark mb-0">Nothing planned today: outreach and Engage are off, or the limits are used up.</p>
                    @else
                        @php
                            $parts = [];
                            if ($plan['invites'] > 0) { $parts[] = '≈' . $plan['invites'] . ' connect ' . ($plan['invites'] === 1 ? 'request' : 'requests'); }
                            if ($plan['comments'] > 0) { $parts[] = $plan['comments'] . ' ' . ($plan['comments'] === 1 ? 'comment' : 'comments') . ' on prospects\' posts'; }
                            $next = [];
                            if ($plan['nextInvite']) { $next[] = 'next connect request at ' . $plan['nextInvite']; }
                            if ($plan['nextComment']) { $next[] = 'next comment at ' . $plan['nextComment']; }
                        @endphp
                        <p class="text-dark mb-0">
                            {{ implode(' and ', $parts) }}@if ($plan['start'] && $plan['end']) between {{ $plan['start'] }} and {{ $plan['end'] }}@endif.
                            @if ($next) <span class="text-secondary">{{ ucfirst(implode(', ', $next)) }}.</span>@endif
                        </p>
                    @endif
                    <p class="sub mb-0 mt-1">A new random plan is made each morning (amounts and times), so nothing runs like clockwork.</p>
                </div>
            </div>
        </div>

        {{-- Period --}}
        <div class="card">
            <div class="card-body">
                <div class="filters row g-2 align-items-end" id="liFilters">
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fFrom">From</label>
                        <input type="date" class="form-control" id="fFrom" data-filter="dateFrom" value="{{ $now->copy()->subDays(29)->toDateString() }}">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fTo">To</label>
                        <input type="date" class="form-control" id="fTo" data-filter="dateTo" value="{{ $now->toDateString() }}">
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="form-label" for="fGroup">Group by</label>
                        <select class="form-select" id="fGroup" data-filter="group">
                            <option value="day">Day</option>
                            <option value="week">Week</option>
                            <option value="month">Month</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-3 col-xl-2">
                        <button type="button" class="btn btn-primary w-100" id="liRun"><i class="bx bx-filter-alt me-1"></i>Show</button>
                    </div>
                    <div class="col-12 col-xl-4">
                        <p class="sub mb-0">Philippine time. Acceptance and reply rates count the people invited or messaged in this period who answered since.</p>
                    </div>
                </div>
            </div>
        </div>

        {{-- KPIs --}}
        <div class="row g-3 mb-3">
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-user-plus"></i><div><b id="kInvites">—</b><span>connect requests sent</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-user-check"></i><div><b id="kAccepted">—</b><span>accepted</span><small id="kAcceptRate">acceptance —</small></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-message-square-dots"></i><div><b id="kMessages">—</b><span>messages sent</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-message-rounded-check"></i><div><b id="kReplies">—</b><span>replies</span><small id="kReplyRate">reply rate —</small></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-time-five"></i><div><b id="kPending">—</b><span>requests waiting for an answer</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-group"></i><div><b id="kWaiting">—</b><span>people waiting to be invited</span></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-news"></i><div><b id="kPosts">—</b><span>posts published</span><small id="kReactions">— reactions</small></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-comment-check"></i><div><b id="kComments">—</b><span>comments answered</span><small id="kCommentsFound">of — found</small></div></div></div>
            <div class="col-6 col-md-4 col-xl-4"><div class="stat"><i class="bx bx-conversation"></i><div><b id="kEngaged">—</b><span>comments on prospects' posts</span></div></div></div>
        </div>

        <div class="card"><div class="card-body">
            <h5 class="card-title text-dark">Activity <small>· click a name under the chart to hide or show it</small></h5>
            <div id="cActivity" class="chart-box"></div>
        </div></div>

        <div class="row">
            <div class="col-xl-7">
                <div class="card"><div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h5 class="card-title text-dark mb-0">Campaigns</h5>
                        <a href="{{ route('linkedin-campaigns.index') }}" class="btn btn-sm btn-outline-primary"><i class="bx bx-target-lock me-1"></i>All campaigns</a>
                    </div>
                    <div id="funnel"><div class="skel"></div><div class="skel"></div></div>
                </div></div>
                <div class="card"><div class="card-body">
                    <h5 class="card-title text-dark">Post engagement <small>· posts published in the period</small></h5>
                    <div id="cPosts" class="chart-box"></div>
                </div></div>
            </div>
            <div class="col-xl-5">
                <div class="card"><div class="card-body">
                    <h5 class="card-title text-dark">Recent activity</h5>
                    <ul class="feed" id="feed"><li><div class="skel w-100"></div></li></ul>
                </div></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function () {
@include('linkedin._script-helpers')

    const $filters = $('#liFilters');
    const URL_DATA = @json(route('linkedin.data'));
    const COLORS = ['#556ee6', '#34c38f', '#50a5f1', '#f1b44c', '#e83e8c', '#f46a6a', '#74788d'];
    const charts = {};

    const draw = (id, options) => {
        if (charts[id]) { charts[id].destroy(); }
        const el = document.getElementById(id);
        el.innerHTML = '';
        charts[id] = new ApexCharts(el, Object.assign({ colors: COLORS }, options));
        charts[id].render();
    };
    const share = (part, whole) => whole > 0 ? Math.round(part / whole * 100) + '%' : '—';

    function render(d) {
        const k = d.kpis;
        $('#kInvites').text(num(k.invites));
        $('#kAccepted').text(num(k.accepted));
        $('#kAcceptRate').text('acceptance ' + pct(k.acceptRate));
        $('#kMessages').text(num(k.messages));
        $('#kReplies').text(num(k.replies));
        $('#kReplyRate').text('reply rate ' + pct(k.replyRate));
        $('#kPending').text(num(k.pending));
        $('#kWaiting').text(num(k.waiting));
        $('#kPosts').text(num(k.posts));
        $('#kReactions').text(num(k.reactions) + ' reactions');
        $('#kComments').text(num(k.commentsReplied));
        $('#kCommentsFound').text('of ' + num(k.commentsFound) + ' found');
        $('#kEngaged').text(num(k.engaged));

        const anything = d.trend.series.some((s) => s.data.some((v) => v > 0));
        draw('cActivity', {
            chart: { type: 'line', height: 340, toolbar: { show: true }, zoom: { enabled: false } },
            series: anything ? d.trend.series.map((s) => ({ name: s.name, data: s.data })) : [],
            xaxis: { categories: d.trend.labels, labels: { rotate: -45, hideOverlappingLabels: true } },
            yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (v) => Math.round(v) } },
            stroke: { width: 3, curve: 'smooth' },
            markers: { size: d.trend.labels.length > 45 ? 0 : 3 },
            legend: { position: 'bottom' },
            tooltip: { shared: true, intersect: false },
            noData: { text: 'Nothing happened in this period yet' }
        });

        const posts = d.posts;
        draw('cPosts', {
            chart: { type: 'bar', height: 300, toolbar: { show: false } },
            series: posts.length ? [{ name: 'Reactions', data: posts.map((p) => p.reactions) }, { name: 'Comments', data: posts.map((p) => p.comments) }] : [],
            xaxis: { categories: posts.map((p) => p.label) },
            yaxis: { min: 0, forceNiceScale: true, labels: { formatter: (v) => Math.round(v) } },
            plotOptions: { bar: { borderRadius: 3, columnWidth: '55%' } },
            dataLabels: { enabled: false },
            legend: { position: 'bottom' },
            tooltip: { shared: true, intersect: false, x: { formatter: (v, o) => (o && posts[o.dataPointIndex]) ? posts[o.dataPointIndex].label + ' · ' + posts[o.dataPointIndex].excerpt : v } },
            noData: { text: 'No posts published in this period' }
        });

        $('#funnel').html(d.funnel.length ? d.funnel.map((c) =>
            '<div class="item">'
            + '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2">'
            + '<h6>' + esc(c.name) + '</h6>' + badge(c.statusBadge, c.statusLabel) + '</div>'
            + '<div class="funnel">'
            + '<div><b>' + num(c.found) + '</b><span>Found</span></div>'
            + '<div><b>' + num(c.invited) + '</b><span>Invited · ' + esc(share(c.invited, c.found)) + '</span></div>'
            + '<div><b>' + num(c.connected) + '</b><span>Accepted · ' + esc(share(c.connected, c.invited)) + '</span></div>'
            + '<div><b>' + num(c.messaged) + '</b><span>Messaged</span></div>'
            + '<div><b>' + num(c.replied) + '</b><span>Replied · ' + esc(share(c.replied, c.messaged)) + '</span></div>'
            + '</div></div>'
        ).join('') : emptyBox('bx-target-lock', 'No campaigns yet.', 'Make one under LinkedIn › Campaigns to start finding people.'));

        $('#feed').html(d.recent.length ? d.recent.map((a) =>
            '<li><i class="bx ' + esc(a.icon) + '"></i><div><div class="t">' + esc(a.summary) + '</div><div class="sub">' + esc(a.label) + ' · ' + esc(a.at) + '</div></div></li>'
        ).join('') : '<li class="d-block">' + emptyBox('bx-radio-circle', 'Nothing has happened yet.', 'Steps the extension takes show up here.') + '</li>');
    }

    function run() {
        const $btn = $('#liRun');
        busy($btn, true, 'Loading');
        $.get(URL_DATA, filterValues($filters))
            .done((r) => render(r.data))
            .fail((xhr) => fail(xhr, 'The report could not be loaded.'))
            .always(() => busy($btn, false));
    }

    $('#liRun').on('click', run);
    run();
});
</script>
@endsection
