{{-- The Studio's client code, in order. $files: which of the page scripts to add after the core. --}}
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };</script>
@foreach (array_merge(['studio-core'], $files ?? []) as $file)
<script src="{{ asset('studio-app/js/' . $file . '.js') }}?v={{ @filemtime(public_path('studio-app/js/' . $file . '.js')) }}"></script>
@endforeach
