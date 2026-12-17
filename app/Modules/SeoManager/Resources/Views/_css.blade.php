{{-- versioned by the file's content: Laravel Cloud dates every deployed file 1 Jan 1980, so filemtime never changed (2026-12-18) --}}
@php $seoV = fn ($p) => asset($p) . '?v=' . (is_file(public_path($p)) ? substr((string) hash_file('xxh3', public_path($p)), 0, 12) : '1'); @endphp
{{-- toastr: every SEO page reports with it, and layouts.master does not load it (2026-12-18: without it every button looked dead) --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ $seoV('seo-app/seo-manager.css') }}" rel="stylesheet" type="text/css" />
@if (!empty($charts))
<link href="{{ $seoV('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
@endif
@if (!empty($flow))
<link href="{{ $seoV('ai-flow/ai-flow-builder.css') }}" rel="stylesheet" type="text/css" />
@endif
