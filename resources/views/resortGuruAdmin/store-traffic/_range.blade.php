{{--
    The dates of a Store traffic page: a preset or custom dates, the page's other query values kept.
    Expects $rg (RgInsights::range) and $action (the page's address).
--}}
@php
    $stPresets = ['1' => 'Today', '7' => 'Last 7 days', '28' => 'Last 28 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'custom' => 'Custom dates'];
@endphp
<form method="GET" action="{{ $action }}" class="d-flex flex-wrap align-items-center gap-2" aria-label="Dates">
    @foreach(request()->except(['range', 'from', 'to', 'page']) as $k => $v)
        @if(is_string($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
    @endforeach
    <select name="range" class="form-select form-select-sm" style="width:auto" aria-label="Dates" onchange="var f=this.form,c=this.value==='custom';f.querySelectorAll('[data-st-custom]').forEach(function(e){e.classList.toggle('d-none',!c)});if(!c){f.querySelectorAll('[data-st-custom] input').forEach(function(i){i.disabled=true});f.submit();}else{f.querySelectorAll('[data-st-custom] input').forEach(function(i){i.disabled=false});this.disabled=true;}">
        @foreach($stPresets as $k => $label)
            <option value="{{ $k }}" @selected($rg['range'] === (string) $k)>{{ $label }}</option>
        @endforeach
    </select>
    <span class="d-flex align-items-center gap-1 {{ $rg['range'] === 'custom' ? '' : 'd-none' }}" data-st-custom>
        <input type="date" name="from" value="{{ $rg['from'] }}" class="form-control form-control-sm" aria-label="From" @disabled($rg['range'] !== 'custom')>
        <span class="st-muted">to</span>
        <input type="date" name="to" value="{{ $rg['to'] }}" class="form-control form-control-sm" aria-label="To" @disabled($rg['range'] !== 'custom')>
        <button class="btn btn-sm btn-primary" onclick="this.form.querySelector('select[name=range]').disabled=true">Apply</button>
    </span>
</form>
