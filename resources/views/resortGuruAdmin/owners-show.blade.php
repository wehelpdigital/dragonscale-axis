@extends('layouts.master')

@section('title') {{ $owner['name'] ?? 'Client' }} @endsection

@section('css')
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .rgc-role { display: block; border: 2px solid #e9ebee; border-radius: 10px; padding: 12px 14px; cursor: pointer; transition: border-color .15s, background-color .15s; }
    .rgc-role:hover { border-color: #b9c3f5; }
    .rgc-role input { margin-top: 3px; }
    .rgc-role.is-picked { border-color: #556ee6; background: #f3f5fe; }
    .rgc-role .rgc-now { display: none; }
    .rgc-role.is-current .rgc-now { display: inline-block; }
</style>
@endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('li_2') Clients @endslot
@slot('li_2_link') {{ route('resort-guru-owners.index') }} @endslot
@slot('title') {{ $owner['name'] ?? 'Client' }} @endslot
@endcomponent

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if(session('warning'))
    <div class="alert alert-warning text-dark"><i class="bx bx-error me-2"></i>{{ session('warning') }}</div>
@endif
@if(session('new_password'))
    <div class="alert alert-info text-dark">
        <i class="bx bx-key me-2"></i>Their password: <code class="fs-6">{{ session('new_password') }}</code>
        <span class="d-block small text-secondary mt-1">Shown this once. Share it securely; they can change it on the site.</span>
    </div>
@endif
@if($errors->any())
    <div class="alert alert-danger">@foreach($errors->all() as $e)<p class="mb-0">{{ $e }}</p>@endforeach</div>
@endif

@if(!$owner)
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bx bx-user-x text-secondary" style="font-size: 2.5rem;"></i>
            <p class="text-dark mt-2 mb-1">This client could not be opened.</p>
            <small class="text-secondary d-block mb-3">{{ $error }}</small>
            <a href="{{ route('resort-guru-owners.index') }}" class="btn btn-primary btn-sm"><i class="bx bx-arrow-back me-1"></i>Back to Clients</a>
        </div>
    </div>
@else
@php
    $roles = \App\Support\RgAccounts::ROLES;
    $help = \App\Support\RgAccounts::ROLE_HELP;
    $roleBadges = \App\Support\RgAccounts::ROLE_BADGES;
    $statusBadges = \App\Support\RgAccounts::STATUS_BADGES;
    $businessList = $owner['businessList'] ?? [];
    $shownBusinesses = collect($businessList)->where('status', '!=', 'hidden')->count();
    $hiddenByRole = collect($businessList)->where('hiddenByRole', true)->count();
    $onlyAdmin = !empty($owner['admin']['onlyAdmin']);
@endphp

<div class="row">
    <div class="col-lg-5">
        <div class="card">
            <div class="card-body">
                <div class="d-flex align-items-center mb-3">
                    <div class="avatar-md me-3 flex-shrink-0">
                        <span class="avatar-title rounded-circle bg-primary text-white font-size-24">{{ strtoupper(mb_substr($owner['name'] ?: '?', 0, 1)) }}</span>
                    </div>
                    <div class="min-w-0">
                        <h4 class="mb-1 text-dark">{{ $owner['name'] }}</h4>
                        <p class="text-secondary mb-1 text-break">{{ $owner['email'] }}</p>
                        <span class="badge {{ $roleBadges[$owner['role']] ?? 'bg-secondary' }}" id="roleBadge">{{ $roles[$owner['role']] ?? $owner['role'] }}</span>
                        <span class="badge {{ $statusBadges[$owner['status']] ?? 'bg-secondary' }}">{{ ucfirst($owner['status']) }}</span>
                    </div>
                </div>

                <form action="{{ route('resort-guru-owners.update') }}" method="POST">
                    @csrf
                    <input type="hidden" name="id" value="{{ $owner['id'] }}">
                    <div class="mb-2">
                        <label for="name" class="form-label small text-dark">Name</label>
                        <input type="text" id="name" name="name" class="form-control form-control-sm" value="{{ old('name', $owner['name']) }}" maxlength="120" required>
                    </div>
                    <div class="mb-2">
                        <label for="phone" class="form-label small text-dark">Phone</label>
                        <input type="text" id="phone" name="phone" class="form-control form-control-sm" value="{{ old('phone', $owner['phone']) }}" maxlength="32">
                    </div>
                    <div class="mb-3">
                        <label for="clientStatus" class="form-label small text-dark">Status</label>
                        <select id="clientStatus" name="status" class="form-select form-select-sm">
                            @foreach(\App\Support\RgAccounts::STATUSES as $key => $label)
                                <option value="{{ $key }}" {{ old('status', $owner['status']) === $key ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                        <small class="text-body-secondary">A suspended client cannot sign in.</small>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bx bx-save me-1"></i>Save</button>
                </form>

                <hr>
                <ul class="list-unstyled small text-secondary mb-0">
                    <li>Signed up {{ \App\Support\RgAccounts::when($owner['createdAt']) }} with {{ $owner['signupMethod'] === 'google' ? 'Google' : 'an email and password' }}@if($owner['google'] && $owner['signupMethod'] !== 'google'), Google sign-in linked @endif</li>
                    <li>Last sign-in: {{ \App\Support\RgAccounts::when($owner['lastLoginAt'], true) }}</li>
                    <li>Trips: {{ $owner['trips'] }}</li>
                    <li>The email is changed by the client on the site.</li>
                </ul>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-dark"><i class="bx bx-key me-1"></i>New password</h5>
                <p class="text-secondary small">Type one, or leave it empty to make one up. It is shown once, to share with the client.</p>
                <div class="input-group input-group-sm">
                    <input type="text" id="newPwd" class="form-control" placeholder="At least 8 characters, or empty" autocomplete="off">
                    <button type="button" class="btn btn-warning" id="pwdBtn"><i class="bx bx-refresh me-1"></i>Set</button>
                </div>
                <div id="pwdResult" class="mt-2"></div>
                @if($owner['role'] === 'admin')
                    <small class="text-body-secondary d-block mt-2">This changes their member sign-in only, not the password of the site's admin.</small>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title text-dark mb-1"><i class="bx bx-id-card me-1"></i>Account type</h5>
                <p class="text-secondary small mb-3">What this client can do on {{ preg_replace('~^https?://~', '', $site) }}.</p>

                <div class="d-grid gap-2" id="roleChoices">
                    @foreach($roles as $key => $label)
                        <label class="rgc-role {{ $owner['role'] === $key ? 'is-picked is-current' : '' }}" data-role="{{ $key }}">
                            <div class="d-flex gap-2">
                                <input class="form-check-input flex-shrink-0" type="radio" name="role" value="{{ $key }}" {{ $owner['role'] === $key ? 'checked' : '' }}>
                                <div>
                                    <span class="fw-semibold text-dark">{{ $label }}</span>
                                    @if($key === 'traveler')<span class="text-secondary small">(default)</span>@endif
                                    <span class="badge bg-light text-dark ms-1 rgc-now">Now</span>
                                    <div class="small text-secondary">{{ $help[$key] }}</div>
                                </div>
                            </div>
                        </label>
                    @endforeach
                </div>

                <div class="form-check mt-3 {{ $shownBusinesses > 0 ? '' : 'd-none' }}" id="hideWrap">
                    <input class="form-check-input" type="checkbox" id="hideBusinesses" checked>
                    <label class="form-check-label text-dark small" for="hideBusinesses">
                        Hide their {{ $shownBusinesses }} {{ $shownBusinesses === 1 ? 'business' : 'businesses' }} from the site too
                        <span class="d-block text-secondary">They come back by themselves if you make them a store owner again.</span>
                    </label>
                </div>
                @if($hiddenByRole > 0)
                    <p class="small text-secondary mt-3 mb-0" id="showNote"><i class="bx bx-info-circle me-1"></i>{{ $hiddenByRole }} {{ $hiddenByRole === 1 ? 'business was' : 'businesses were' }} hidden when they were made a regular client. Making them a store owner or admin shows {{ $hiddenByRole === 1 ? 'it' : 'them' }} again.</p>
                @endif
                @if($onlyAdmin)
                    <p class="small text-secondary mt-3 mb-0"><i class="bx bx-shield me-1"></i>This is the site's only admin. Make another client an admin before changing this one.</p>
                @endif

                <div class="d-flex justify-content-end mt-3">
                    <button type="button" class="btn btn-primary btn-sm" id="roleSave" disabled><i class="bx bx-save me-1"></i>Change account type</button>
                </div>

                @if(!empty($owner['admin']))
                    <hr>
                    <p class="small text-secondary mb-0">
                        Site admin: <span class="text-dark">{{ $owner['admin']['active'] ? 'on' : 'off' }}</span>
                        ({{ $owner['admin']['role'] === 'editor' ? 'editor' : 'admin' }}){{ $owner['admin']['lastLoginAt'] ? ', last sign-in ' . \App\Support\RgAccounts::when($owner['admin']['lastLoginAt'], true) : '' }}.
                        @if($owner['admin']['active'])<a href="{{ $owner['adminUrl'] }}" target="_blank" rel="noopener" class="text-primary">Open the site's admin</a>@endif
                    </p>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                    <h5 class="card-title text-dark mb-0"><i class="bx bx-store me-1"></i>Businesses ({{ count($businessList) }})</h5>
                    @if(!empty($businessList))
                        <a href="{{ count($businessList) === 1 ? route('resort-guru-store-traffic.show', ['id' => $businessList[0]['id']]) : route('resort-guru-store-traffic.index', ['owner' => $owner['id']]) }}" class="btn btn-sm btn-outline-primary"><i class="bx bx-line-chart me-1"></i>Store traffic</a>
                    @endif
                </div>
                @if(empty($businessList))
                    <p class="text-secondary small mb-0">No businesses yet. A store owner adds them on the site under My businesses.</p>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach($businessList as $b)
                            @php $bc = ['published' => 'bg-success', 'draft' => 'bg-warning text-dark', 'hidden' => 'bg-danger'][$b['status']] ?? 'bg-secondary'; @endphp
                            <li class="list-group-item px-0 d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    @if($b['status'] === 'published')
                                        <a href="{{ $b['url'] }}" target="_blank" rel="noopener" class="text-dark fw-semibold">{{ $b['name'] }}</a>
                                    @else
                                        <span class="text-dark fw-semibold">{{ $b['name'] }}</span>
                                    @endif
                                    <div class="small text-secondary">{{ $b['type'] }}{{ $b['place'] ? ' · ' . $b['place'] : '' }}</div>
                                    @if($b['status'] === 'hidden' && $b['hiddenReason'])
                                        <div class="small text-secondary">Hidden: {{ $b['hiddenReason'] }}</div>
                                    @endif
                                </div>
                                <div class="text-end">
                                    <span class="badge {{ $bc }}">{{ $b['status'] === 'published' ? 'Live' : ucfirst($b['status']) }}</span>
                                    <div><a href="{{ route('resort-guru-store-traffic.show', ['id' => $b['id']]) }}" class="small text-primary text-nowrap" title="Who visits this store's page, the heatmaps and the visits"><i class="bx bx-line-chart"></i> Traffic</a></div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="roleModal" tabindex="-1" aria-labelledby="roleModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="roleModalTitle"><i class="bx bx-id-card text-primary me-2"></i>Change account type</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-2">Make <strong>{{ $owner['name'] }}</strong> <strong id="roleModalTo"></strong>?</p>
                <ul class="small text-secondary mb-0 ps-3" id="roleModalWhat"></ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="roleConfirm">Change</button>
            </div>
        </div>
    </div>
</div>
@endif
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if($owner)
<script>
toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };

(function () {
    const current = @json($owner['role']);
    const labels = @json($roles);
    const shownBusinesses = {{ (int) $shownBusinesses }};
    const hiddenByRole = {{ (int) $hiddenByRole }};
    const isAdminNow = current === 'admin';
    const $choices = $('#roleChoices .rgc-role');
    const $save = $('#roleSave');
    let picked = current;

    function pick(role) {
        picked = role;
        $choices.removeClass('is-picked').filter('[data-role="' + role + '"]').addClass('is-picked');
        $('#hideWrap').toggleClass('d-none', !(role === 'traveler' && current !== 'traveler' && shownBusinesses > 0));
        $save.prop('disabled', role === current);
    }
    $choices.find('input[type=radio]').on('change', function () { pick(this.value); });
    pick(current);

    function esc(s) { return $('<div>').text(s).html(); }

    $save.on('click', function () {
        if (picked === current) return;
        const what = [];
        if (picked === 'traveler') {
            what.push('Their business tools (My businesses) are switched off.');
            if (shownBusinesses > 0) {
                what.push($('#hideBusinesses').is(':checked')
                    ? 'Their ' + shownBusinesses + ' ' + (shownBusinesses === 1 ? 'business is' : 'businesses are') + ' hidden from the site.'
                    : 'Their businesses stay on the site as they are.');
            }
        } else if (current === 'traveler') {
            what.push('Their business tools (My businesses) are switched on.');
        }
        if (hiddenByRole > 0 && picked !== 'traveler') {
            what.push('The ' + hiddenByRole + ' ' + (hiddenByRole === 1 ? 'business' : 'businesses') + ' hidden when they were made a regular client ' + (hiddenByRole === 1 ? 'is' : 'are') + ' checked again and shown.');
        }
        if (picked === 'admin') {
            what.push('They can open the site\'s admin, signing in there with Google or their current password.');
        } else if (isAdminNow) {
            what.push('They can no longer open the site\'s admin.');
        }
        $('#roleModalTo').text(picked === 'admin' ? 'an admin' : 'a ' + labels[picked].toLowerCase());
        $('#roleModalWhat').html(what.map(function (w) { return '<li>' + esc(w) + '</li>'; }).join(''));
        $('#roleModal').modal('show');
    });

    $('#roleConfirm').on('click', function () {
        const $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Changing...');
        $.ajax({
            url: @json(route('resort-guru-owners.role')),
            type: 'POST',
            data: {
                _token: @json(csrf_token()),
                id: {{ (int) $owner['id'] }},
                role: picked,
                hide_businesses: $('#hideBusinesses').is(':checked') ? 1 : 0
            },
            success: function (r) {
                $('#roleModal').modal('hide');
                toastr.success(r.message, 'Done');
                setTimeout(function () { location.reload(); }, 900);
            },
            error: function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The account type could not be changed.', 'Not changed');
            },
            complete: function () {
                $btn.prop('disabled', false).html('Change');
            }
        });
    });

    $('#pwdBtn').on('click', function () {
        const pwd = $('#newPwd').val();
        if (pwd && pwd.length < 8) { toastr.warning('A password needs at least 8 characters, or leave it empty.'); return; }
        const $btn = $(this);
        $btn.prop('disabled', true);
        $.ajax({
            url: @json(route('resort-guru-owners.reset-password')),
            type: 'POST',
            data: { _token: @json(csrf_token()), id: {{ (int) $owner['id'] }}, password: pwd },
            success: function (r) {
                $('#pwdResult').html('<div class="alert alert-success small p-2 mb-0 text-dark">New password: <code>' + esc(r.temporary_password) + '</code><br>Shown this once. Share it securely with the client.</div>');
                $('#newPwd').val('');
            },
            error: function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The password could not be set.', 'Not changed');
            },
            complete: function () { $btn.prop('disabled', false); }
        });
    });
})();
</script>
@endif
@endsection
