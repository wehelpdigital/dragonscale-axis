{{-- ClassMarker's own page links. $active = the route name of this page. --}}
@php
    $vdcmPages = [
        'vd-classmarker.index' => ['Courses & reports', 'bx-spreadsheet'],
        'vd-classmarker.settings' => ['Settings', 'bx-cog'],
    ];
@endphp
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="ClassMarker pages">
    @foreach ($vdcmPages as $r => [$label, $icon])
        <a href="{{ route($r) }}" class="btn btn-sm {{ ($active ?? '') === $r ? 'btn-primary' : 'btn-light' }}" @if (($active ?? '') === $r) aria-current="page" @endif>
            <i class="bx {{ $icon }} me-1" aria-hidden="true"></i>{{ $label }}
        </a>
    @endforeach
</nav>
