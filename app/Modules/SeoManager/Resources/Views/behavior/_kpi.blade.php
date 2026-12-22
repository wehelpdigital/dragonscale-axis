{{-- One KPI card. $label, $value, optional $sub, $delta ([text, colour] from SiteBehavior::delta), $help --}}
<div class="card bh-kpi h-100 mb-0">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2">
            <div class="bh-kpi__label" @if(!empty($help)) title="{{ $help }}" data-bs-toggle="tooltip" style="cursor:help" @endif>{{ $label }}@if(!empty($help)) <i class="bx bx-info-circle"></i>@endif</div>
            @if(!empty($delta))<span class="badge bg-{{ $delta[1] }}-subtle text-{{ $delta[1] }} badge-soft-{{ $delta[1] }}" title="Against the same number of days before">{{ $delta[0] }}</span>@endif
        </div>
        <div class="bh-kpi__value mt-1">{{ $value }}</div>
        @if(!empty($sub))<div class="bh-kpi__sub mt-1">{!! $sub !!}</div>@endif
    </div>
</div>
