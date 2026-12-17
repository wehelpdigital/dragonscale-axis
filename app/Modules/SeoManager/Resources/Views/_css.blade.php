@php $seoV = fn ($p) => asset($p) . '?v=' . (@filemtime(public_path($p)) ?: 1); @endphp
<link href="{{ $seoV('seo-manager/seo-manager.css') }}" rel="stylesheet" type="text/css" />
@if (!empty($charts))
<link href="{{ $seoV('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
@endif
@if (!empty($flow))
<link href="{{ $seoV('ai-flow/ai-flow-builder.css') }}" rel="stylesheet" type="text/css" />
@endif
