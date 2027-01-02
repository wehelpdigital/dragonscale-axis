{{-- A list of events. $events. --}}
@php $evStates = \App\Modules\VetDentistry\Services\Events\EventPlanner::STATES; $evSteps = \App\Modules\VetDentistry\Services\Events\EventPlanner::STEPS; @endphp
<div class="table-responsive">
    <table class="table mb-0">
        <thead><tr><th class="text-dark">When</th><th class="text-dark">Event</th><th class="text-dark">Steps</th><th class="text-dark">Status</th></tr></thead>
        <tbody>
        @foreach ($events as $e)
            @php $local = $e->localStart(); $steps = \App\Modules\VetDentistry\Services\Events\EventPlanner::steps($e); @endphp
            <tr>
                <td class="text-nowrap">
                    <span class="text-dark">{{ $local ? $local->format('D, M j, Y g:i A') : '' }}</span><br>
                    <small class="text-secondary">{{ str_replace('_', ' ', $e->timezone) }}@if ($e->timezone !== 'Asia/Manila') · {{ $e->startsAt?->format('M j g:i A') }} Manila @endif</small>
                </td>
                <td>
                    <a href="{{ route('vd-events.show', ['id' => $e->id]) }}" class="fw-semibold">{{ $e->title }}</a><br>
                    <small class="text-secondary">{{ \App\Modules\VetDentistry\Services\Events\EventPlanner::KINDS[$e->kind] ?? $e->kind }} · {{ $e->durationMinutes }} minutes</small>
                </td>
                <td>
                    @foreach ($steps as $k => $s)
                        <span class="badge {{ $evStates[$s['state']][1] ?? 'bg-light text-dark' }} me-1" title="{{ $evSteps[$k]['label'] }}: {{ $evStates[$s['state']][0] ?? $s['state'] }}"><i class="bx {{ $evSteps[$k]['icon'] }}"></i></span>
                    @endforeach
                </td>
                <td>
                    @if ($e->status === 'canceled')<span class="badge bg-secondary">Canceled</span>
                    @elseif ($e->status === 'done')<span class="badge bg-success">Over</span>
                    @else<span class="badge bg-primary">Planned</span>@endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
