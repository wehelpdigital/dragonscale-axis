{{-- Email support's top: the flash messages, the page tabs and the modals every page uses (never a browser dialog). --}}
@if (session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif
@if (session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif
@if (! $installed)
    <div class="alert alert-warning text-dark" role="alert">
        <i class="bx bx-wrench me-2"></i>Email support is not installed on this server yet. Its tables come with the next deploy (<code>php artisan migrate</code>).
    </div>
@endif

@php
    $vdsTabs = [
        'tickets' => ['vd-support.index', 'Tickets', 'bx-envelope'],
        'keap' => ['vd-support.keap', 'Keap explorer', 'bx-id-card'],
        'access' => ['vd-support.access', 'Course access', 'bx-book-open'],
        'templates' => ['vd-support.templates', 'Templates', 'bx-file'],
        'prompts' => ['vd-support.prompts', 'Teach the AI', 'bx-bulb'],
        'settings' => ['vd-support.settings', 'Settings', 'bx-cog'],
    ];
@endphp
<ul class="nav nav-tabs mb-3">
    @foreach ($vdsTabs as $key => [$route, $label, $icon])
        <li class="nav-item">
            <a class="nav-link {{ $tab === $key ? 'active' : '' }}" href="{{ route($route) }}">
                <i class="bx {{ $icon }} me-1"></i>{{ $label }}
                @if ($key === 'tickets' && $waiting > 0)<span class="badge rounded-pill bg-danger ms-1" title="Waiting for our answer">{{ $waiting }}</span>@endif
            </a>
        </li>
    @endforeach
</ul>

{{-- Are you sure? --}}
<div class="modal fade" id="vdsConfirm" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" data-vds="title">Are you sure?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" data-vds="body"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-vds="ok">Yes</button>
            </div>
        </div>
    </div>
</div>

{{-- A few words (a note for the AI, a reason) --}}
<div class="modal fade" id="vdsAsk" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" data-vds="title"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary small mb-2" data-vds="help"></p>
                <textarea class="form-control" rows="3" data-vds="value" maxlength="500"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-vds="ok">OK</button>
            </div>
        </div>
    </div>
</div>

{{-- Pick a Keap tag, or a campaign sequence --}}
<div class="modal fade" id="vdsPick" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" data-vds="title">Pick a tag</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="input-group input-group-sm mb-2" data-vds="searchRow">
                    <input type="search" class="form-control" data-vds="search" placeholder="Type part of the name">
                    <button type="button" class="btn btn-light" data-vds="fresh" title="Read the list from Keap again"><i class="bx bx-refresh"></i></button>
                </div>
                <div data-vds="list" class="list-group list-group-flush"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            </div>
        </div>
    </div>
</div>
