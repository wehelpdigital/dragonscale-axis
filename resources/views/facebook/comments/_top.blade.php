{{-- Facebook > Comments manager: the page tabs (Comments, Invite people, Settings), the shared confirm modal, or why nothing shows yet. --}}
@php $fbcToApprove = $installed ? \App\Services\FbComments\FbComments::toApproveCount((int) auth()->id()) : 0; @endphp
<ul class="nav nav-tabs nav-tabs-custom fbc-nav mb-3" role="navigation" aria-label="Comments manager pages">
    @foreach ([
        'comments' => ['fb-comments.index', 'bx bx-message-square-dots', 'Comments'],
        'invites' => ['fb-comments.invites', 'bx bx-user-plus', 'Invite people'],
        'settings' => ['fb-comments.settings', 'bx bx-cog', 'Settings'],
    ] as $key => [$route, $icon, $label])
        <li class="nav-item">
            <a class="nav-link{{ $tab === $key ? ' active' : '' }}" href="{{ route($route) }}" @if ($tab === $key) aria-current="page" @endif>
                <i class="{{ $icon }} me-1"></i>{{ $label }}
                @if ($key === 'comments' && $fbcToApprove)<span class="badge rounded-pill bg-warning text-dark ms-1" title="Replies waiting for your OK">{{ $fbcToApprove > 99 ? '99+' : $fbcToApprove }}</span>@endif
            </a>
        </li>
    @endforeach
</ul>

@unless ($installed)
    <div class="card">
        <div class="card-body text-center py-5">
            <img src="{{ asset('images/ventures/facebook.svg') }}" alt="" width="56" height="56">
            <h5 class="text-dark mt-3">The Comments manager is not installed on this server yet</h5>
            <p class="text-secondary mb-0">Its tables are made by the migration <code>2026_12_29_500000_create_fb_comments_tables</code> (<code>php artisan migrate</code>).</p>
        </div>
    </div>
@endunless

{{-- Asked before anything that cannot be taken back (no browser dialogs). fbcConfirm() in _helpers. --}}
<div class="modal fade fbc-modal" id="fbcConfirm" tabindex="-1" aria-labelledby="fbcConfirmTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="fbcConfirmTitle">Are you sure?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-0" id="fbcConfirmText"></p>
                <div class="mt-3 d-none" id="fbcConfirmInputWrap">
                    <label for="fbcConfirmInput" class="form-label text-dark" id="fbcConfirmInputLabel"></label>
                    <textarea class="form-control" id="fbcConfirmInput" rows="3" maxlength="400"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="fbcConfirmOk">OK</button>
            </div>
        </div>
    </div>
</div>
