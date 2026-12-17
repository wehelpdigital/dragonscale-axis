@php $seoV = fn ($p) => asset($p) . '?v=' . (is_file(public_path($p)) ? substr((string) hash_file('xxh3', public_path($p)), 0, 12) : '1'); @endphp
{{-- toastr before seo-manager.js, which sets its options; layouts.master does not load it --}}
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if (!empty($charts))
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ $seoV('axis-charts/axis-charts.js') }}"></script>
@endif
@if (!empty($flow))
<script src="{{ $seoV('ai-flow/ai-flow-builder.js') }}"></script>
@endif
<script src="{{ $seoV('seo-app/seo-manager.js') }}"></script>
