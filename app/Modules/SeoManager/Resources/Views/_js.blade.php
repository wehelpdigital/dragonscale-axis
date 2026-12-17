@php $seoV = fn ($p) => asset($p) . '?v=' . (@filemtime(public_path($p)) ?: 1); @endphp
@if (!empty($charts))
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ $seoV('axis-charts/axis-charts.js') }}"></script>
@endif
@if (!empty($flow))
<script src="{{ $seoV('ai-flow/ai-flow-builder.js') }}"></script>
@endif
<script src="{{ $seoV('seo-manager/seo-manager.js') }}"></script>
