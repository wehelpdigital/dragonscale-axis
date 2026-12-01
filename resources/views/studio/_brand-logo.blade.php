{{-- A company's logo tile: its uploaded logo, else its theme's mark, else its initials (also when the picture cannot be loaded). $b: StudioBrand. --}}
@php $logo = $b->iconUrl(); $tile = $b->tileColors(); @endphp
@if ($logo)
    <div class="st-logo has-img" title="{{ $b->name }}" data-initials="{{ $b->initials() }}" data-bg="{{ $tile['bg'] }}" data-ink="{{ $tile['ink'] }}"><img src="{{ $logo }}" alt="{{ $b->name }} logo" onerror="var d=this.parentNode;d.className='st-logo';d.style.background=d.dataset.bg;d.style.color=d.dataset.ink;d.textContent=d.dataset.initials;"></div>
@else
    <div class="st-logo" title="{{ $b->name }}" style="background: {{ $tile['bg'] }}; color: {{ $tile['ink'] }}">{{ $b->initials() }}</div>
@endif
