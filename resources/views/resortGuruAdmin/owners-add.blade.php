@extends('layouts.master')

@section('title') Add Client @endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('li_2') Clients @endslot
@slot('li_2_link') {{ route('resort-guru-owners.index') }} @endslot
@slot('title') Add Client @endslot
@endcomponent

@if($errors->any())
    <div class="alert alert-danger">@foreach($errors->all() as $e)<p class="mb-0">{{ $e }}</p>@endforeach</div>
@endif

<div class="row">
    <div class="col-lg-8">
        <form action="{{ route('resort-guru-owners.store') }}" method="POST">
            @csrf
            <div class="card">
                <div class="card-body">
                    <h4 class="card-title text-dark">New client account</h4>
                    <p class="text-secondary small mb-3">Made on {{ preg_replace('~^https?://~', '', $site) }}, where they sign in at /login.</p>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="name" class="form-label text-dark">Name <span class="text-danger">*</span></label>
                            <input type="text" id="name" name="name" class="form-control @error('name') is-invalid @enderror" value="{{ old('name') }}" maxlength="120" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="email" class="form-label text-dark">Email <span class="text-danger">*</span></label>
                            <input type="email" id="email" name="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" maxlength="191" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="phone" class="form-label text-dark">Phone</label>
                            <input type="text" id="phone" name="phone" class="form-control" value="{{ old('phone') }}" maxlength="32" placeholder="+63...">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="role" class="form-label text-dark">Account type</label>
                            <select id="role" name="role" class="form-select">
                                @foreach(\App\Support\RgAccounts::ROLES as $key => $label)
                                    <option value="{{ $key }}" {{ old('role', 'traveler') === $key ? 'selected' : '' }}>{{ $label }}{{ $key === 'traveler' ? ' (default)' : '' }}</option>
                                @endforeach
                            </select>
                            <small class="text-body-secondary" id="roleHelp"></small>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="password" class="form-label text-dark">Password</label>
                            <input type="text" id="password" name="password" class="form-control @error('password') is-invalid @enderror" placeholder="Empty: one is made up" autocomplete="off">
                            <small class="text-body-secondary">Shown once after the account is made, to share with the client.</small>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Create client</button>
                    <a href="{{ route('resort-guru-owners.index') }}" class="btn btn-light">Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection

@section('script')
<script>
(function () {
    const help = @json(\App\Support\RgAccounts::ROLE_HELP);
    const $role = $('#role');
    const show = function () { $('#roleHelp').text(help[$role.val()] || ''); };
    $role.on('change', show);
    show();
})();
</script>
@endsection
