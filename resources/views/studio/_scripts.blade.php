{{-- The Studio's client code, in order. $files: which of the page scripts to add after the core (and the
     styled letters / emoji bar every textarea[data-textstyle] gets, 2026-12-18).
     Each link carries a fingerprint of the file (StudioStorage::versioned), so a new version is always fetched. --}}
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };</script>
@foreach (array_merge(['studio-core', 'studio-textstyle'], $files ?? []) as $file)
<script src="{{ \App\Services\Studio\StudioStorage::versioned('studio-app/js/' . $file . '.js') }}"></script>
@endforeach
