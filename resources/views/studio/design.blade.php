@extends('layouts.master')

@section('title') {{ $project ? $project->name : 'Design a post' }} · Studio @endsection

@section('body')
    <body data-sidebar="dark" data-layout-mode="light" class="vertical-collpsed studio-editor studio-design{{ ! empty($embed) ? ' studio-embed' : '' }}">
@endsection

@section('css')
@include('studio._styles', ['fonts' => true])
{{-- 2026-12-14: rulers, grid, the View menu, Back, the AI result box, the post maker's parts --}}
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio-design.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    {{-- The Post designer is built by public/studio-app/js/studio-design-ui.js inside #se (drawing: studio-design.js). --}}
    <div id="se" class="se-design">
        <div class="d-flex align-items-center justify-content-center h-100 text-white-50">
            <i class="bx bx-loader-alt bx-spin fs-3 me-2"></i> Opening the designer…
        </div>
    </div>
    <noscript><div class="alert alert-warning m-3">The Post designer needs JavaScript.</div></noscript>
@endsection

@section('script')
<script>
    window.STUDIO_DESIGN = @json($config);
</script>
@include('studio._scripts', ['files' => ['studio-render', 'studio-calendar', 'studio-design', 'studio-design-blocks', 'studio-design-pack1', 'studio-design-pack2', 'studio-design-pack3', 'studio-design-pack4', 'studio-design-ph', 'studio-design-library', 'studio-design-ui']])
@endsection
