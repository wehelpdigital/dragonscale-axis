@extends('layouts.master')

@section('title') LemonJuice.io Settings @endsection

@section('css')
@include('meetly._styles', ['tables' => false])
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') LemonJuice.io @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div id="ml">
        @include('meetly._flash')

        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">Plans</h4>
                <p class="text-secondary small mb-3">What Meetly shows and sells (GET /site), and what every checkout is priced from: monthly price × 1, or the yearly price for 12 months. Storage in MB. A plan that is not on sale cannot be bought; Free cannot be switched off. “Longest meeting” is in minutes: 1440 (a whole day) shows as “no time limit”. “Minutes / month” only counts while two or more people are in a meeting; 0 = no limit. “AI clips (min)” is how many minutes of video the AI may read for AI clips in the video editor each month, on a plan with AI clips ticked. Pro and Business are retired for good and not listed. Clients who still hold an old plan keep it until it ends.</p>
                <form method="POST" action="{{ route('meetly-settings.plans') }}">
                    @csrf
                    <div class="table-responsive">
                        <table class="table table-sm align-middle plan-table">
                            <thead class="table-light">
                                <tr>
                                    <th>Plan</th><th>Name</th><th>₱ / month</th><th>₱ / year</th><th>Max people</th><th>Longest meeting</th>
                                    <th>Minutes / month</th><th>Storage (MB)</th><th>AI clips (min)</th><th>AI clips</th><th>Watermark</th><th>On sale</th>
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
                                <label class="form-check-label text-dark" for="paypalEnabled">PayPal on
                                    @if ($paypal['ready'] && $pay['paypalSandbox'])<span class="badge bg-warning text-dark ms-1">ready · sandbox test</span>
                                    @elseif ($paypal['ready'])<span class="badge bg-success ms-1">ready · {{ $paypal['mode'] }}</span>
                                    @endif
                                </label>
                            </div>
                            <p class="text-secondary small mb-0">
                                @if ($paypal['source'] === 'env-sandbox') Account: MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX (PayPal's Sandbox).
                                @elseif ($paypal['source'] === 'env') Account: MEETLY_PAYPAL_CLIENT_ID / MEETLY_PAYPAL_SECRET ({{ $paypal['mode'] }}).
                                @elseif ($paypal['hasCredentials']) Account: the company PayPal saved in Games &rsaquo; Website &rsaquo; Payments ({{ $paypal['mode'] }}).
                                @elseif ($pay['paypalSandbox']) <span class="text-danger">No Sandbox account:</span> set MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX (a Sandbox app's, from developer.paypal.com). The test never uses the live account.
                                @else <span class="text-danger">No PayPal account yet:</span> set MEETLY_PAYPAL_CLIENT_ID / MEETLY_PAYPAL_SECRET / MEETLY_PAYPAL_MODE, or save the company account in Games &rsaquo; Website &rsaquo; Payments.
                                @endif
                                Charged in pesos (PHP).
                            </p>

                            <div class="form-check form-switch mt-3 mb-1">
                                <input class="form-check-input" type="checkbox" id="paypalSandbox" name="paypalSandbox" value="1" @checked(old('paypalSandbox', $pay['paypalSandbox']))>
                                <label class="form-check-label text-dark" for="paypalSandbox">Test with PayPal's Sandbox (fake money)</label>
                            </div>
                            <p class="text-secondary small mb-0">
                                Pay with a Sandbox buyer account (developer.paypal.com &rsaquo; Testing Tools &rsaquo; Sandbox Accounts) or a test card.
                                A test payment gives the plan or hours like a real one, is marked <span class="badge bg-warning text-dark">Test</span> in Payments, never goes into /ecom-orders and is left out of every money total.
                                @if (! $paypal['sandboxSet']) Needs MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX in the environment. @endif
                            </p>
                            @if ($pay['paypalSandbox'])
                                <div class="alert alert-warning small py-2 mt-2 mb-0" role="alert">
                                    <i class="bx bx-test-tube me-1"></i>Testing: PayPal takes fake money from PayPal's Sandbox only. Real buyers cannot pay with PayPal until you switch the test off.
                                </div>
                            @endif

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

        @php
            $aiForm = session()->hasOldInput('claudeModel');
            $aiBudget = $aiForm ? old('claudeBudgetUsd') : $ai['claudeBudgetUsd'];
            $usd = fn ($v) => 'US$'.number_format((float) $v, (float) $v > 0 && (float) $v < 0.1 ? 4 : 2);
            $aiCycle = $aiUsage['cycle'] ?? null;
            $aiClaude = (float) ($aiUsage['claude']['usd'] ?? 0);
        @endphp
        <div class="card mt-4" id="ai">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">AI clips</h4>
                <p class="text-secondary small mb-3">In Meetly's video editor, the AI reads a whole video and picks the parts that work as reels, Shorts or TikToks. The speech is turned into words on the person's own computer; only those words and a few small pictures of the video go to the AI. Claude goes first, until it has spent its budget in the cycle of the Claude credits (from the day they renew to that day a month later); then Gemini, which costs less. Gemini also takes over when Claude is out of credit or does not answer. The keys are set in Meetly's environment only: ANTHROPIC_API_KEY and GEMINI_API_KEY. Which plans have it, and how many minutes a month: the plan table above.</p>
                <div class="row g-4">
                    <div class="col-xl-7">
                        <form method="POST" action="{{ route('meetly-settings.ai') }}">
                            @csrf
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="aiEnabled" name="enabled" value="1" @checked($aiForm ? old('enabled') : $ai['enabled'])>
                                <label class="form-check-label text-dark" for="aiEnabled">AI clips in the video editor
                                    @if (! $ai['enabled'])<span class="badge bg-secondary ms-1">off</span>@elseif ($aiUsage && ! ($aiUsage['keys']['claude'] ?? false) && ! ($aiUsage['keys']['gemini'] ?? false))<span class="badge bg-warning text-dark ms-1">waiting for a key in Meetly</span>@else<span class="badge bg-success ms-1">on</span>@endif
                                </label>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="aiClaudeModel">Claude model</label>
                                    <input type="text" class="form-control mono @error('claudeModel') is-invalid @enderror" id="aiClaudeModel" name="claudeModel" value="{{ $aiForm ? old('claudeModel') : $ai['claudeModel'] }}" maxlength="70" required>
                                    <small class="text-body-secondary">claude-opus-5-6 needs the account's data kept for 30 days.</small>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label text-dark" for="aiBudget">Claude budget (US$)</label>
                                    <input type="number" step="0.01" min="0" class="form-control @error('claudeBudgetUsd') is-invalid @enderror" id="aiBudget" name="claudeBudgetUsd" value="{{ $aiBudget }}" placeholder="no limit">
                                    <small class="text-body-secondary">Per cycle. Blank: until the credits run out. 0: Gemini only.</small>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label text-dark" for="aiRenewDay">Claude credits renew on day</label>
                                    <input type="number" min="1" max="28" class="form-control @error('renewDay') is-invalid @enderror" id="aiRenewDay" name="renewDay" value="{{ $aiForm ? old('renewDay') : $ai['renewDay'] }}" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="aiGeminiModel">Then Gemini model</label>
                                    <input type="text" class="form-control mono @error('geminiModel') is-invalid @enderror" id="aiGeminiModel" name="geminiModel" value="{{ $aiForm ? old('geminiModel') : $ai['geminiModel'] }}" maxlength="70" required>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Save AI clips</button>
                        </form>
                    </div>
                    <div class="col-xl-5">
                        <div class="text-dark mb-1">This cycle</div>
                        @if ($aiUsage && $aiCycle)
                            <div class="small text-secondary mb-2">{{ \App\Services\Meetly\MeetlyTime::show($aiCycle['from'] ?? null, '—', 'M j') }} to {{ \App\Services\Meetly\MeetlyTime::show($aiCycle['until'] ?? null, '—', 'M j') }} · reported {{ \App\Services\Meetly\MeetlyTime::show($aiUsage['receivedAt'] ?? null, '—', 'M j, g:i A') }}</div>
                            <dl class="row mb-2 small">
                                <dt class="col-5 text-secondary fw-normal">Claude</dt>
                                <dd class="col-7 text-dark">{{ $usd($aiClaude) }}@if ($ai['claudeBudgetUsd'] !== null) of {{ $usd($ai['claudeBudgetUsd']) }}@endif · {{ number_format((int) ($aiUsage['claude']['calls'] ?? 0)) }} calls
                                    @if (($aiUsage['claude']['failed'] ?? 0) > 0)<span class="text-warning"> · {{ number_format((int) $aiUsage['claude']['failed']) }} failed</span>@endif
                                    @if ($ai['claudeBudgetUsd'] !== null && $aiClaude >= $ai['claudeBudgetUsd'])<span class="badge bg-warning text-dark ms-1">budget used: Gemini now</span>@endif
                                </dd>
                                <dt class="col-5 text-secondary fw-normal">Gemini</dt>
                                <dd class="col-7 text-dark">{{ $usd($aiUsage['gemini']['usd'] ?? 0) }} · {{ number_format((int) ($aiUsage['gemini']['calls'] ?? 0)) }} calls</dd>
                                <dt class="col-5 text-secondary fw-normal">Video read</dt>
                                <dd class="col-7 text-dark">{{ number_format((int) ($aiUsage['minutes'] ?? 0)) }} min in {{ number_format((int) ($aiUsage['runs'] ?? 0)) }} runs</dd>
                                <dt class="col-5 text-secondary fw-normal">ANTHROPIC_API_KEY</dt>
                                <dd class="col-7">@if ($aiUsage['keys']['claude'] ?? false)<span class="badge bg-success">set in Meetly</span>@else<span class="badge bg-danger">not set</span>@endif</dd>
                                <dt class="col-5 text-secondary fw-normal">GEMINI_API_KEY</dt>
                                <dd class="col-7">@if ($aiUsage['keys']['gemini'] ?? false)<span class="badge bg-success">set in Meetly</span>@else<span class="badge bg-danger">not set</span>@endif</dd>
                            </dl>
                            @if (! empty($aiUsage['claudeOff']))<div class="alert alert-warning small mb-0"><span class="text-dark">Claude is skipped for now: {{ $aiUsage['claudeOff'] }}</span></div>@endif
                            <p class="text-secondary small mb-0 mt-2">List prices, as Meetly counts them; the providers' own bills can differ a little.</p>
                        @else
                            <p class="text-secondary small mb-0">Meetly has not reported yet. It does every 10 minutes (meetly:sync), once it has this version.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @php
            $rmForm = session()->hasOldInput('beforeSubject');
            $rmDays = array_map('intval', $rmForm ? (array) old('days', []) : $reminders['days']);
            $rmReady = $resendKeySet && $reminders['from'] !== '';
        @endphp
        <div class="card mt-4" id="reminders">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">Reminder e-mails</h4>
                <p class="text-secondary small mb-3">E-mails to clients before their paid plan ends, and after it ended (plans don't renew by themselves). Sent through Resend by <span class="mono">meetly:run</span> every minute: each one once per plan period, and only the closest day (a plan first seen with half a day left gets the 1-day e-mail only, not the 7-day one too). Free, suspended and deleted clients get none.</p>
                <div class="row g-4">
                    <div class="col-xl-8">
                        <form method="POST" action="{{ route('meetly-settings.reminders') }}">
                            @csrf
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="rmEnabled" name="enabled" value="1" @checked($rmForm ? old('enabled') : $reminders['enabled'])>
                                <label class="form-check-label text-dark" for="rmEnabled">Send reminder e-mails
                                    @if ($reminders['enabled'] && $rmReady)<span class="badge bg-success ms-1">on</span>@elseif ($reminders['enabled'])<span class="badge bg-warning text-dark ms-1">waiting for {{ $resendKeySet ? 'a sender' : 'the Resend key' }}</span>@else<span class="badge bg-secondary ms-1">off</span>@endif
                                </label>
                            </div>

                            <div class="mb-3">
                                <div class="text-dark mb-1">When</div>
                                @foreach ($reminderDays as $day)
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" id="rmDay{{ $day }}" name="days[]" value="{{ $day }}" @checked(in_array($day, $rmDays, true))>
                                        <label class="form-check-label" for="rmDay{{ $day }}">{{ $day }} {{ $day === 1 ? 'day' : 'days' }} before</label>
                                    </div>
                                @endforeach
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input" type="checkbox" id="rmEnded" name="ended" value="1" @checked($rmForm ? old('ended') : $reminders['ended'])>
                                    <label class="form-check-label" for="rmEnded">When it has ended</label>
                                </div>
                                @error('days')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-7">
                                    <label class="form-label text-dark" for="rmFrom">Sender</label>
                                    <input type="text" class="form-control @error('from') is-invalid @enderror" id="rmFrom" name="from" value="{{ $rmForm ? old('from') : $reminders['from'] }}" maxlength="191" placeholder="LemonJuice.io <billing@your-domain.com>">
                                    @error('from')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    <div class="form-text">An address on a domain your Resend account has verified. Replies go to the support email above.</div>
                                </div>
                                <div class="col-md-5">
                                    <div class="form-label text-dark">Resend key</div>
                                    @if ($resendKeySet)<span class="badge bg-success">configured</span>@else<span class="badge bg-danger">not set</span>@endif
                                    <div class="form-text">MEETLY_RESEND_KEY in the environment (else RESEND_KEY).</div>
                                </div>
                            </div>

                            <div class="mb-2">
                                <label class="form-label text-dark" for="rmBeforeSubject">Before it ends: subject</label>
                                <input type="text" class="form-control @error('beforeSubject') is-invalid @enderror" id="rmBeforeSubject" name="beforeSubject" value="{{ $rmForm ? old('beforeSubject') : $reminders['beforeSubject'] }}" maxlength="200" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label text-dark" for="rmBeforeBody">Before it ends: text</label>
                                <textarea class="form-control @error('beforeBody') is-invalid @enderror" id="rmBeforeBody" name="beforeBody" rows="5" maxlength="4000" required>{{ $rmForm ? old('beforeBody') : $reminders['beforeBody'] }}</textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label text-dark" for="rmEndedSubject">When it has ended: subject</label>
                                <input type="text" class="form-control @error('endedSubject') is-invalid @enderror" id="rmEndedSubject" name="endedSubject" value="{{ $rmForm ? old('endedSubject') : $reminders['endedSubject'] }}" maxlength="200" required>
                            </div>
                            <div class="mb-2">
                                <label class="form-label text-dark" for="rmEndedBody">When it has ended: text</label>
                                <textarea class="form-control @error('endedBody') is-invalid @enderror" id="rmEndedBody" name="endedBody" rows="4" maxlength="4000" required>{{ $rmForm ? old('endedBody') : $reminders['endedBody'] }}</textarea>
                            </div>
                            <p class="text-secondary small mb-0">Plain text; a blank line starts a new paragraph, and a Renew button is added under it. Fill-ins: @foreach ($reminderFields as $field)<span class="mono">{{ $field }}</span>@if (! $loop->last), @endif @endforeach &mdash; {days} reads "7 days", and {renew_link} opens the client's Billing page.</p>

                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Save reminder e-mails</button>
                        </form>
                    </div>

                    <div class="col-xl-4">
                        <form method="POST" action="{{ route('meetly-settings.reminders-test') }}" class="mb-4">
                            @csrf
                            <div class="text-dark mb-1">Send a test</div>
                            <p class="text-secondary small mb-2">Uses the saved sender and texts, with made-up details.</p>
                            <input type="email" class="form-control mb-2 @error('to') is-invalid @enderror" name="to" value="{{ old('to', auth()->user()->email ?? '') }}" maxlength="191" placeholder="you@example.com" required aria-label="Send the test to">
                            <select class="form-select mb-2" name="which" aria-label="Which e-mail">
                                <option value="before" @selected(old('which') !== 'ended')>Before it ends</option>
                                <option value="ended" @selected(old('which') === 'ended')>When it has ended</option>
                            </select>
                            <button type="submit" class="btn btn-outline-primary" @disabled(! $rmReady)><i class="bx bx-envelope me-1"></i>Send test</button>
                        </form>

                        <div class="text-dark mb-1">Latest sent</div>
                        @forelse ($recentReminders as $reminder)
                            <div class="d-flex justify-content-between align-items-start border-bottom py-2 small">
                                <div class="me-2 text-break">
                                    <div class="text-dark">{{ $reminder->client->name ?? $reminder->ref }}</div>
                                    <div class="text-secondary">{{ $reminder->toEmail }} · {{ $reminder->kindLabel() }}</div>
                                    @if ($reminder->status === \App\Models\MeetlyPlanReminder::FAILED && $reminder->lastError)<div class="text-danger">{{ \Illuminate\Support\Str::limit($reminder->lastError, 140) }}</div>@endif
                                </div>
                                <div class="text-end text-nowrap">
                                    @if ($reminder->status === \App\Models\MeetlyPlanReminder::SENT)<span class="badge bg-success">sent</span>@elseif ($reminder->status === \App\Models\MeetlyPlanReminder::FAILED)<span class="badge bg-danger">failed</span>@else<span class="badge bg-secondary">sending</span>@endif
                                    <div class="text-secondary">{{ \App\Services\Meetly\MeetlyTime::show($reminder->sentAt ?? $reminder->created_at, '—', 'M j, g:i A') }}</div>
                                </div>
                            </div>
                        @empty
                            <p class="text-secondary small mb-0">None yet.</p>
                        @endforelse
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
