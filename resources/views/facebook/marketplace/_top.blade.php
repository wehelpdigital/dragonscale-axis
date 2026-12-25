{{-- Facebook > Marketplace manager: the page tabs (Overview, Listings, Inbox, Reply flows, Settings), the shared confirm modal, or why nothing shows yet. --}}
@php $fbmWaiting = $installed ? \App\Services\FbMarketplace\FbmWaiting::summary((int) auth()->id())['count'] : 0; @endphp
<ul class="nav nav-tabs nav-tabs-custom fbm-nav mb-3" role="navigation" aria-label="Marketplace manager pages">
    @foreach ([
        'overview' => ['fb-marketplace.index', 'bx bx-store-alt', 'Overview'],
        'listings' => ['fb-marketplace.listings', 'bx bx-purchase-tag-alt', 'Listings'],
        'inbox' => ['fb-marketplace.inbox', 'bx bx-chat', 'Inbox'],
        'flows' => ['fb-marketplace.flows', 'bx bx-git-repo-forked', 'Reply flows'],
        'settings' => ['fb-marketplace.settings', 'bx bx-cog', 'Settings'],
    ] as $key => [$route, $icon, $label])
        <li class="nav-item">
            <a class="nav-link{{ $tab === $key ? ' active' : '' }}" href="{{ route($route) }}" @if ($tab === $key) aria-current="page" @endif>
                <i class="{{ $icon }} me-1"></i>{{ $label }}
                @if ($key === 'inbox')<span class="badge rounded-pill bg-danger ms-1{{ $fbmWaiting ? '' : ' d-none' }}" data-fbm-waiting-count title="Chats waiting for your answer">{{ $fbmWaiting > 99 ? '99+' : $fbmWaiting }}</span>@endif
            </a>
        </li>
    @endforeach
</ul>

@unless ($installed)
    <div class="card">
        <div class="card-body text-center py-5">
            <img src="{{ asset('images/ventures/facebook.svg') }}" alt="" width="56" height="56">
            <h5 class="text-dark mt-3">The Marketplace manager is not installed on this server yet</h5>
            <p class="text-secondary mb-0">Its tables are made by the migration <code>2026_12_23_820000_create_fb_marketplace_tables</code> (<code>php artisan migrate</code>).</p>
        </div>
    </div>
@endunless

{{-- Asked before anything that cannot be taken back (no browser dialogs). fbmConfirm() in _helpers. --}}
<div class="modal fade fbm-modal" id="fbmConfirm" tabindex="-1" aria-labelledby="fbmConfirmTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="fbmConfirmTitle">Are you sure?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-0" id="fbmConfirmText"></p>
                <div class="mt-3 d-none" id="fbmConfirmInputWrap">
                    <label for="fbmConfirmInput" class="form-label text-dark" id="fbmConfirmInputLabel"></label>
                    <input type="text" class="form-control" id="fbmConfirmInput">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="fbmConfirmOk">OK</button>
            </div>
        </div>
    </div>
</div>
