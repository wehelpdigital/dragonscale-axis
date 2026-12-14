{{-- Why the outreach is or is not moving right now (LinkedinPlanner::status). $status: {level, title, detail, link}. --}}
@php
    $statusStyles = [
        'ok' => ['alert-success', 'bx-check-circle'],
        'warn' => ['alert-warning', 'bx-time-five'],
        'bad' => ['alert-danger', 'bx-error-circle'],
    ];
    [$statusClass, $statusIcon] = $statusStyles[$status['level']] ?? $statusStyles['warn'];
@endphp
<div class="alert {{ $statusClass }} d-flex align-items-start gap-2" role="status">
    <i class="bx {{ $statusIcon }} fs-4"></i>
    <div class="text-dark">
        <strong>{{ $status['title'] }}</strong>
        @if (! empty($status['detail']))
            <div>{{ $status['detail'] }}</div>
        @endif
        @if (($status['link'] ?? null) === 'settings')
            <a href="{{ route('linkedin-settings.index') }}" class="fw-semibold">Open LinkedIn &rsaquo; Settings</a>
        @elseif (($status['link'] ?? null) === 'flows')
            <a href="{{ route('linkedin-flows.index') }}" class="fw-semibold">Open LinkedIn &rsaquo; Flows</a>
        @endif
    </div>
</div>
