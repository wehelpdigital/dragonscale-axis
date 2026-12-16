{{-- The reading times flows send at (Services/Flows/SendTime::windows()), as $readingTimes. --}}
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0">
        <thead>
            <tr>
                <th class="text-secondary fw-semibold" scope="col">Kind of business</th>
                <th class="text-secondary fw-semibold" scope="col">Emails go out</th>
                <th class="text-secondary fw-semibold" scope="col">Decided by</th>
            </tr>
        </thead>
        <tbody>
            @foreach($readingTimes as $window)
                <tr>
                    <td class="text-dark">{{ $window['label'] }}</td>
                    <td class="text-dark text-nowrap">{{ $window['text'] }}</td>
                    <td>
                        @if($window['learned'])
                            <span class="badge bg-success"><i class="bx bx-envelope-open me-1"></i>Learned from {{ $window['opens'] }} opens</span>
                        @else
                            <span class="text-secondary">A starting guess{{ $window['opens'] ? ' (' . $window['opens'] . ' of ' . \App\Modules\OutreachEngine\Services\Flows\SendTime::LEARN_MIN_OPENS . ' opens so far)' : '' }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
