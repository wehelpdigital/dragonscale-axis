@extends('layouts.master')

@section('title') Meetly Settings @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meetly @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">Plans</h4>
                <p class="text-secondary small mb-3">What Meetly shows and sells (GET /site), and what every checkout is priced from: monthly price × 1, or the yearly price for 12 months. Storage in MB. A plan that is not on sale cannot be bought; Free cannot be switched off. “Longest meeting” is in minutes: 1440 (a whole day) shows as “no time limit”. “Minutes / month” only counts while two or more people are in a meeting; 0 = no limit. Pro and Business are retired for good and not listed. Clients who still hold an old plan keep it until it ends.</p>
                <form method="POST" action="{{ route('meetly-settings.plans') }}">
                    @csrf
                    <div class="table-responsive">
                        <table class="table table-sm align-middle plan-table">
                            <thead class="table-light">
                                <tr>
                                    <th>Plan</th><th>Name</th><th>₱ / month</th><th>₱ / year</th><th>Max people</th><th>Longest meeting</th>
                                    <th>Minutes / month</th><th>Storage (MB)</th><th>Transcription (min)</th><th>AI clips</th><th>Watermark</th><th>On sale</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($plans as $key => $plan)
                                    @continue(\App\Services\Meetly\MeetlySettings::isRetired($key))
                                    <tr>
                                        <td class="mono text-dark">{{ $key }}</td>
                                        <td><input type="text" class="form-control form-control-sm" name="plans[{{ $key }}][name]" value="{{ old("plans.$key.name", $plan['name']) }}" maxlength="40" required></td>
                                        @if ($key === 'free')
                                            <td class="text-secondary">₱0</td><td class="text-secondary">₱0</td>
                                        @else
                                            <td><input type="number" step="0.01" min="0" class="form-control form-control-sm" name="plans[{{ $key }}][price]" value="{{ old("plans.$key.price", $plan['price']) }}" required></td>
                                            <td><input type="number" step="0.01" min="0" class="form-control form-control-sm" name="plans[{{ $key }}][yearlyPrice]" value="{{ old("plans.$key.yearlyPrice", $plan['yearlyPrice']) }}" required></td>
                                        @endif
                                        @foreach (\App\Services\Meetly\MeetlySettings::PLAN_INTS as $field)
                                            <td><input type="number" min="0" class="form-control form-control-sm" name="plans[{{ $key }}][{{ $field }}]" value="{{ old("plans.$key.$field", $plan[$field]) }}" required></td>
                                        @endforeach
                                        @foreach (\App\Services\Meetly\MeetlySettings::PLAN_BOOLS as $field)
                                            <td class="text-center">
                                                @if ($key === 'free' && $field === 'active')
                                                    <input type="hidden" name="plans[free][active]" value="1"><span class="badge bg-success">always</span>
                                                @else
                                                    <input type="checkbox" class="form-check-input" name="plans[{{ $key }}][{{ $field }}]" value="1" @checked($plan[$field]) aria-label="{{ $field }} for {{ $plan['name'] }}">
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <h5 class="text-dark mt-4 mb-1" id="webinar-time">Webinar time</h5>
                    <p class="text-secondary small mb-2">Needed only while an audience watches a webinar inside Meetly: its length comes off the client's balance, whatever the number of viewers (up to 200). Anyone can buy it, on Free too. What is left over stays until it expires.</p>
                    <div class="form-check form-switch mb-2">
                        <input type="hidden" name="hourPack[enabled]" value="0">
                        <input class="form-check-input" type="checkbox" id="wtEnabled" name="hourPack[enabled]" value="1" @checked(old('hourPack.enabled', $hourPack['enabled']))>
                        <label class="form-check-label text-dark" for="wtEnabled">Webinar time on sale</label>
                    </div>
                    <div class="row g-2" style="max-width: 48rem;">
                        <div class="col-6 col-md-3">
                            <label class="form-label text-dark" for="wtHours">Hours per pack</label>
                            <input type="number" min="1" class="form-control @error('hourPack.hours') is-invalid @enderror" id="wtHours" name="hourPack[hours]" value="{{ old('hourPack.hours', $hourPack['hours']) }}" required>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label text-dark" for="wtPrice">₱ per pack</label>
                            <input type="number" step="0.01" min="1" class="form-control @error('hourPack.price') is-invalid @enderror" id="wtPrice" name="hourPack[price]" value="{{ old('hourPack.price', $hourPack['price']) }}" required>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label text-dark" for="wtDays">Valid (days)</label>
                            <input type="number" min="1" max="3650" class="form-control @error('hourPack.validDays') is-invalid @enderror" id="wtDays" name="hourPack[validDays]" value="{{ old('hourPack.validDays', $hourPack['validDays']) }}" required>
                        </div>
                    </div>

                    <h5 class="text-dark mt-4 mb-1" id="storage">Extra storage</h5>
                    <p class="text-secondary small mb-2">More room for logos, slides, pictures and shared files in Meetly, for {{ $storagePacks[0]['validDays'] ?? 30 }} days a pack. A price of 0 takes a pack off sale.</p>
                    <div class="row g-2" style="max-width: 48rem;">
                        @foreach ($storagePacks as $pack)
                            <div class="col-6 col-md-3">
                                <label class="form-label text-dark" for="st{{ $pack['key'] }}">₱ for {{ $pack['label'] }}</label>
                                <input type="number" step="0.01" min="0" class="form-control @error('storage.'.$pack['key']) is-invalid @enderror" id="st{{ $pack['key'] }}" name="storage[{{ $pack['key'] }}]" value="{{ old('storage.'.$pack['key'], $pack['price']) }}" required>
                                @if ($pack['gcashOnly'])
                                    <div class="form-text">GCash only: PayPal's fee is more than this pack costs.</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                    <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Save plans &amp; prices</button>
                </form>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-xl-7">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">Payments</h4>
                        <p class="text-secondary small mb-3">How Meetly buyers pay. Every GCash receipt is read by the AI set in anee.io &rsaquo; anee.io AI and judged against these details.</p>
                        <form method="POST" action="{{ route('meetly-settings.pay') }}" enctype="multipart/form-data">
                            @csrf
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="gcashEnabled" name="gcashEnabled" value="1" @checked(old('gcashEnabled', $pay['gcashEnabled']))>
                                <label class="form-check-label text-dark" for="gcashEnabled">GCash on @if ($gcashReady)<span class="badge bg-success ms-1">ready</span>@else<span class="badge bg-warning text-dark ms-1">not ready</span>@endif</label>
                            </div>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="gcashName">Account name</label>
                                    <input type="text" class="form-control @error('gcashName') is-invalid @enderror" id="gcashName" name="gcashName" value="{{ old('gcashName', $pay['gcashName']) }}" maxlength="80">
                                    <div class="invalid-feedback">@error('gcashName'){{ $message }}@enderror</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="gcashNumber">GCash number</label>
                                    <input type="text" class="form-control @error('gcashNumber') is-invalid @enderror" id="gcashNumber" name="gcashNumber" value="{{ old('gcashNumber', $pay['gcashNumber']) }}" placeholder="09XXXXXXXXX">
                                    <div class="invalid-feedback">@error('gcashNumber'){{ $message }}@enderror</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="gcashNameOnReceipt">Name, as GCash prints it on receipts</label>
                                    <input type="text" class="form-control" id="gcashNameOnReceipt" name="gcashNameOnReceipt" value="{{ old('gcashNameOnReceipt', $pay['gcashNameOnReceipt']) }}" maxlength="80" placeholder="e.g. JU•••N D.">
                                    <small class="text-body-secondary">Blank: the account name. Used by the AI check when the receipt hides the number.</small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="gcashNote">Note for the buyer</label>
                                    <input type="text" class="form-control" id="gcashNote" name="gcashNote" value="{{ old('gcashNote', $pay['gcashNote']) }}" maxlength="500" placeholder="e.g. Send the exact amount.">
                                </div>
                                <div class="col-12 d-flex align-items-center gap-3 mt-2">
                                    @if ($qrUrl)<img src="{{ $qrUrl }}" alt="GCash QR" class="qr-preview">@endif
                                    <div class="flex-fill">
                                        <label class="form-label text-dark" for="gcashQrFile">QR code (picture)</label>
                                        <input type="file" class="form-control" id="gcashQrFile" name="gcashQrFile" accept="image/*">
                                        @if ($qrUrl)
                                            <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="gcashQrReset" name="gcashQrReset" value="1"><label class="form-check-label text-dark" for="gcashQrReset">Remove the QR</label></div>
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <hr>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="aiCheck" name="aiCheck" value="1" @checked(old('aiCheck', $pay['aiCheck']))>
                                <label class="form-check-label text-dark" for="aiCheck">The AI reads every GCash receipt</label>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="aiAutoApprove" name="aiAutoApprove" value="1" @checked(old('aiAutoApprove', $pay['aiAutoApprove']))>
                                <label class="form-check-label text-dark" for="aiAutoApprove">When every check passes, the AI marks it paid (otherwise a person reviews every payment)</label>
                            </div>
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <label class="form-label text-dark" for="reviewHours">Review within (hours)</label>
                                    <input type="number" min="1" max="168" class="form-control" id="reviewHours" name="reviewHours" value="{{ old('reviewHours', $pay['reviewHours']) }}" required>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label text-dark" for="supportEmail">Support email (shown in Meetly)</label>
                                    <input type="email" class="form-control" id="supportEmail" name="supportEmail" value="{{ old('supportEmail', $pay['supportEmail']) }}" maxlength="191">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="receiptGuide">More for the AI to know about genuine receipts (optional)</label>
                                    <textarea class="form-control" id="receiptGuide" name="receiptGuide" rows="2" maxlength="4000">{{ old('receiptGuide', $pay['receiptGuide']) }}</textarea>
                                </div>
                            </div>

                            <hr>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="paypalEnabled" name="paypalEnabled" value="1" @checked(old('paypalEnabled', $pay['paypalEnabled']))>
                                <label class="form-check-label text-dark" for="paypalEnabled">PayPal on @if ($paypal['ready'])<span class="badge bg-success ms-1">ready · {{ $paypal['mode'] }}</span>@endif</label>
                            </div>
                            <p class="text-secondary small mb-0">
                                @if ($paypal['source'] === 'env') Account: MEETLY_PAYPAL_CLIENT_ID / MEETLY_PAYPAL_SECRET ({{ $paypal['mode'] }}).
                                @elseif ($paypal['hasCredentials']) Account: the company PayPal saved in Games &rsaquo; Website &rsaquo; Payments ({{ $paypal['mode'] }}).
                                @else <span class="text-danger">No PayPal account yet:</span> set MEETLY_PAYPAL_CLIENT_ID / MEETLY_PAYPAL_SECRET / MEETLY_PAYPAL_MODE, or save the company account in Games &rsaquo; Website &rsaquo; Payments.
                                @endif
                                Charged in pesos (PHP).
                            </p>

                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Save payment settings</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1">Connection</h4>
                        <p class="text-secondary small mb-3">Both apps sign every call with one shared secret (Meetly's MOTHER_API_TOKEN = MEETLY_API_TOKEN here). Set in the environment only.</p>
                        <dl class="row mb-2">
                            <dt class="col-5 text-secondary fw-normal">MEETLY_APP_URL</dt>
                            <dd class="col-7 text-dark text-break">{{ $appUrl !== '' ? $appUrl : 'not set' }}</dd>
                            <dt class="col-5 text-secondary fw-normal">MEETLY_API_TOKEN</dt>
                            <dd class="col-7">@if ($tokenSet)<span class="badge bg-success">configured</span>@else<span class="badge bg-danger">not set</span>@endif</dd>
                            <dt class="col-5 text-secondary fw-normal">Meetly calls AXIS at</dt>
                            <dd class="col-7 text-dark text-break mono">{{ $apiBase }}</dd>
                            <dt class="col-5 text-secondary fw-normal">AXIS calls Meetly at</dt>
                            <dd class="col-7 text-dark text-break mono">{{ $appUrl !== '' ? $appUrl . '/api/axis/v1' : '—' }}</dd>
                        </dl>
                        <button type="button" class="btn btn-outline-primary" id="mlTest" @disabled($appUrl === '' || ! $tokenSet)><i class="bx bx-pulse me-1"></i>Test connection</button>
                        <div id="mlTestResult" class="mt-3">
                            @if ($lastHealth)
                                <div class="sub">Last checked {{ \App\Services\Meetly\MeetlyTime::show($lastHealth['at'] ?? null) }}:
                                    @if ($lastHealth['ok'] ?? false)<span class="badge bg-success">answering</span>@else<span class="badge bg-danger">not answering</span> {{ $lastHealth['message'] ?? '' }}@endif</div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
@include('meetly._script-helpers')

    $('#mlTest').on('click', function () {
        const $b = $(this);
        busy($b, true, 'Asking Meetly…');
        $.post(@json(route('meetly-settings.test')))
            .done((r) => {
                const d = r.data || {};
                $('#mlTestResult').html('<div class="alert alert-success mb-0"><div class="text-dark"><b>Meetly answered.</b> ' + esc(d.app || 'meetly') + ' ' + esc(d.version || '') + '</div>'
                    + '<div class="text-dark small">' + num(d.users) + ' users · ' + num(d.payingUsers) + ' paying'
                    + ' · Meetly sees AXIS: ' + (d.mother ? 'yes' : 'no') + '</div></div>');
                toastr.success('Meetly answered.');
            })
            .fail((x) => {
                $('#mlTestResult').html('<div class="alert alert-danger mb-0"><span class="text-dark">' + esc((x.responseJSON && x.responseJSON.message) || 'Meetly is not reachable.') + '</span></div>');
                fail(x, 'Meetly is not reachable.');
            })
            .always(() => busy($b, false));
    });
});
</script>
@endsection
