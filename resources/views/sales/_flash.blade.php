{{-- Flash messages for the Sales & Orders and Settings pages. --}}
@foreach (['success' => ['alert-success', 'bx-check-circle'], 'warning' => ['alert-warning', 'bx-error'], 'error' => ['alert-danger', 'bx-error-circle']] as $key => [$class, $icon])
    @if (session($key))
        <div class="alert {{ $class }} alert-dismissible fade show" role="alert">
            <i class="bx {{ $icon }} me-2"></i><span class="text-dark">{{ session($key) }}</span>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif
@endforeach
