@extends('layouts.master')

@section('title') {{ $project->name }} · Studio editor @endsection

@section('body')
    <body data-sidebar="dark" data-layout-mode="light" class="vertical-collpsed studio-editor">
@endsection

@section('css')
@include('studio._styles', ['fonts' => true])
@endsection

@section('content')
    {{-- The whole editor is built by public/studio-app/js/studio-editor-ui.js inside #se. --}}
    <div id="se">
        <div class="d-flex align-items-center justify-content-center h-100 text-white-50">
            <i class="bx bx-loader-alt bx-spin fs-3 me-2"></i> Opening the editor…
        </div>
    </div>
    <noscript><div class="alert alert-warning m-3">The Studio editor needs JavaScript.</div></noscript>
@endsection

@section('script')
<script>
    window.STUDIO_EDITOR = @json($config);
</script>
@include('studio._scripts', ['files' => ['studio-render', 'studio-fx', 'studio-stickers', 'studio-decor', 'studio-calendar', 'studio-occasions', 'studio-export', 'studio-editor', 'studio-music', 'studio-editor-ui']])
@endsection
