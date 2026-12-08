{{-- The client page's Account card (MeetlyAccountController): each button is a signed call to Meetly, done at once. Needs $client and $linked. --}}
<div class="card" id="mlAccount">
    <div class="card-body">
        <div class="sec-title">Account</div>
        @if (! $linked)
            <p class="text-secondary small mb-0">Meetly is not linked yet (MEETLY_APP_URL / MEETLY_API_TOKEN), so account actions are off.</p>
        @else
            <p class="text-secondary small">Done in Meetly straight away. Meetly keeps who did it in its audit log.</p>
            @if ($errors->account->any())
                <div class="alert alert-danger py-2"><span class="text-dark">{{ $errors->account->first() }}</span></div>
            @endif

            <div class="d-flex flex-wrap gap-2">
                @foreach ([
                    ['password-reset-link', 'bx-envelope', 'Send password reset link'],
                    ['sign-in-link', 'bx-log-in', 'Send one-time sign-in link'],
                    ['verify-email', 'bx-badge-check', 'Mark e-mail verified'],
                ] as [$act, $icon, $label])
                    <form method="POST" action="{{ route('meetly-clients.account') }}">
                        @csrf
                        <input type="hidden" name="ref" value="{{ $client->ref }}">
                        <input type="hidden" name="action" value="{{ $act }}">
                        <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bx {{ $icon }} me-1"></i>{{ $label }}</button>
                    </form>
                @endforeach
            </div>
            <p class="sub mt-2">Links go to {{ $client->email ?: 'the client\'s e-mail' }}. A sign-in link works once, for 30 minutes.</p>

            <hr>
            <form method="POST" action="{{ route('meetly-clients.account') }}" autocomplete="off">
                @csrf
                <input type="hidden" name="ref" value="{{ $client->ref }}">
                <input type="hidden" name="action" value="password">
                <div class="fw-semibold text-dark mb-2">Set a new password</div>
                <div class="row g-2">
                    <div class="col-sm-6">
                        <label class="form-label text-dark" for="mlPw">New password</label>
                        <input type="password" class="form-control" id="mlPw" name="password" minlength="8" maxlength="200" autocomplete="new-password" required>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label text-dark" for="mlPw2">Type it again</label>
                        <input type="password" class="form-control" id="mlPw2" name="password_confirmation" minlength="8" maxlength="200" autocomplete="new-password" required>
                    </div>
                </div>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="mlPwNotify" name="notify" value="1" checked>
                    <label class="form-check-label text-dark" for="mlPwNotify">E-mail them that their password was changed (the e-mail never contains the password)</label>
                </div>
                <p class="sub mt-1 mb-2">They are signed out everywhere. Share the new password with them yourself, safely.</p>
                <button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-key me-1"></i>Set password</button>
            </form>

            <hr>
            <form method="POST" action="{{ route('meetly-clients.account') }}" class="d-flex flex-wrap align-items-end gap-2">
                @csrf
                <input type="hidden" name="ref" value="{{ $client->ref }}">
                <input type="hidden" name="action" value="admin">
                <div>
                    <label class="form-label text-dark" for="mlAdminMake">Meetly /admin access</label>
                    <select class="form-select form-select-sm" id="mlAdminMake" name="make">
                        <option value="1">Give admin access</option>
                        <option value="0">Remove admin access</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bx bx-shield-quarter me-1"></i>Save</button>
            </form>
            <p class="sub mt-1">Meetly refuses to remove its last admin.</p>

            <hr>
            <form method="POST" action="{{ route('meetly-clients.account') }}" onsubmit="return confirm('Delete this Meetly account for good? Their meetings, recordings and files are removed.');">
                @csrf
                <input type="hidden" name="ref" value="{{ $client->ref }}">
                <input type="hidden" name="action" value="delete">
                <div class="fw-semibold text-danger mb-1">Delete account</div>
                <p class="sub mb-2">Closes the account for good: meetings, recordings and files are removed and the e-mail is freed. Payments stay here for the books.</p>
                <label class="form-label text-dark" for="mlDelEmail">Type <b>{{ $client->email ?: 'their e-mail' }}</b> to confirm</label>
                <input type="email" class="form-control form-control-sm" id="mlDelEmail" name="confirmEmail" maxlength="191" autocomplete="off" required>
                <button type="submit" class="btn btn-sm btn-danger mt-2"><i class="bx bx-trash me-1"></i>Delete account</button>
            </form>
        @endif
    </div>
</div>
