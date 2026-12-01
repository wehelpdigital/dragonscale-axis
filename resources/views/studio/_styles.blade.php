{{-- Studio pages' shared head: toastr's CSS, the Studio stylesheet, and the dark-mode layer. $fonts: also load the editor's Google Fonts. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
@if (! empty($fonts))
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?{{ collect(config('studio.fonts'))->map(fn ($f) => 'family=' . str_replace(' ', '+', $f) . ':wght@400;600;700;800;900')->implode('&') }}&display=swap" rel="stylesheet">
{{-- baybayin for the video editor's stickers, falling letters and the Buwan ng Wika frame --}}
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Tagalog&display=swap" rel="stylesheet">
@endif
<link href="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/css/studio.css') }}" rel="stylesheet" type="text/css" />
@include('aniSensoAdmin.partials.dark')
