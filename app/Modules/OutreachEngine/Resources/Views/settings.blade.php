@extends('layouts.master')

@section('title') Lead Finder Settings @endsection

@section('css')
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .master-switch-card {
        border-left: 4px solid #f1b44c;
    }
    .master-switch-card.is-on {
        border-left-color: #34c38f;
    }
    .master-switch-card .form-check-input {
        width: 3.25rem;
        height: 1.6rem;
        cursor: pointer;
    }
    .secret-input {
        font-family: monospace;
        letter-spacing: .5px;
    }
    .secret-hint {
        font-family: monospace;
        font-size: 12px;
        color: #495057;
        word-break: break-all;
    }
    .form-section-title {
        font-size: 13px;
        font-weight: 600;
        color: #495057;
        margin-bottom: 12px;
        padding-bottom: 8px;
        border-bottom: 1px solid #f0f0f0;
        text-transform: uppercase;
        letter-spacing: .4px;
    }
    .form-section-title i {
        margin-right: 6px;
        color: #556ee6;
    }
    .test-panel {
        background: #f8f9fa;
        border: 1px solid #e9ecef;
        border-radius: 6px;
        padding: 14px 16px;
    }
    .copy-box input {
        font-family: monospace;
        font-size: 12.5px;
        background: #f8f9fa;
        color: #2a3042;
    }
    .cap-meter {
        height: 8px;
        border-radius: 4px;
        background: #eff2f7;
        overflow: hidden;
    }
    .cap-meter span {
        display: block;
        height: 100%;
        background: #34c38f;
        transition: width .25s ease, background-color .25s ease;
    }
    .cap-meter.is-hot span {
        background: #f1b44c;
    }
    .cap-meter.is-max span {
        background: #f46a6a;
    }
    .warmup-day {
        border: 1px solid #e9ecef;
        border-radius: 6px;
        padding: 8px 4px;
        text-align: center;
        background: #fff;
    }
    .warmup-day .day-label {
        font-size: 11px;
        letter-spacing: .3px;
        text-transform: uppercase;
    }
    .warmup-day .day-value {
        font-size: 18px;
        font-weight: 600;
    }
    .dns-table td, .dns-table th {
        vertical-align: middle;
    }
    .dns-record {
        font-family: monospace;
        font-size: 11.5px;
        color: #495057;
        word-break: break-all;
    }
    .nav-tabs-custom .nav-link {
        font-weight: 500;
    }
    .company-card { border: 1px solid #e9ecef; border-left: 4px solid var(--co, #556ee6); border-radius: 6px; }
    .company-card .co-line { font-size: 12.5px; }
    .co-logo { width: 34px; height: 34px; border-radius: 8px; flex: 0 0 34px; display: inline-flex; align-items: center; justify-content: center;
        background: var(--co, #556ee6); color: #fff; font-weight: 600; font-size: 15px; overflow: hidden; }
    .co-logo img { width: 100%; height: 100%; object-fit: contain; background: #fff; padding: 3px; }
    .co-biz { border: 1px dashed #ced4da; border-radius: 6px; padding: 10px 12px; height: 100%; display: flex; align-items: center; gap: 10px; }
    .co-biz .co-biz-text { min-width: 0; flex: 1; }
    .co-biz small { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    [data-bs-theme="dark"] .co-biz { border-color: #32394e; }
    .mailbox-note { border-left: 3px solid #556ee6; background: #f5f7ff; padding: 8px 12px; border-radius: 4px; font-size: 12.5px; }
    [data-bs-theme="dark"] .mailbox-note { background: rgba(85, 110, 230, .12); }
    [data-bs-theme="dark"] .company-card { border-color: #32394e; }
    /* DNS & DMARC window */
    .sd-checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 8px; }
    .sd-check { border: 1px solid #e9ecef; border-radius: 6px; padding: 8px 10px; font-size: 12px; overflow-wrap: anywhere; min-width: 0; }
    .sd-check strong { font-size: 13px; }
    .sd-check.is-pass { border-left: 3px solid #34c38f; }
    .sd-check.is-warn { border-left: 3px solid #f1b44c; }
    .sd-check.is-fail { border-left: 3px solid #f46a6a; }
    .sd-policy { border: 1px solid #e9ecef; border-radius: 6px; padding: 8px 10px; cursor: pointer; height: 100%; display: block; }
    .sd-policy.is-picked { border-color: #556ee6; background: #f5f7ff; }
    .sd-policy small { display: block; }
    .sd-value { font-family: monospace; font-size: 12px; word-break: break-all; background: #f8f9fa; border: 1px solid #e9ecef;
        border-radius: 4px; padding: 4px 6px; color: #2a3042; }
    .sd-records td { vertical-align: top; font-size: 12.5px; }
    .sd-steps { padding-left: 18px; margin-bottom: 0; font-size: 12.5px; }
    .sd-steps li { margin-bottom: 4px; }
    [data-bs-theme="dark"] .sd-check, [data-bs-theme="dark"] .sd-policy { border-color: #32394e; }
    [data-bs-theme="dark"] .sd-policy.is-picked { background: rgba(85, 110, 230, .12); }
    [data-bs-theme="dark"] .sd-value { background: #2a3042; border-color: #32394e; color: #e9ecef; }
    .save-bar {
        position: sticky;
        bottom: 0;
        z-index: 5;
        background: rgba(255, 255, 255, .96);
        border-top: 1px solid #e9ecef;
        padding: 12px 16px;
        margin: 0 -20px -20px;
        border-radius: 0 0 4px 4px;
    }
    @media (max-width: 575.98px) {
        .nav-tabs-custom .nav-link {
            padding: 8px 10px;
            font-size: 12.5px;
        }
        .save-bar {
            margin: 0 -12px -12px;
        }
    }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Lead Finder @endslot
        @slot('title') Settings @endslot
    @endcomponent

    {{--
        One form wraps the whole screen, master switch included, so a single serialize()
        posts every tab. Switching tabs never loses what was typed on another one.
    --}}
    <form id="outreachSettingsForm" autocomplete="off" novalidate>
        @csrf

        <!-- ============ MASTER KILL SWITCH ============ -->
        <div class="card master-switch-card {{ $settings->outreachEnabled ? 'is-on' : '' }}" id="masterSwitchCard">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                    <div class="d-flex align-items-start">
                        <div class="form-check form-switch me-3 pt-1">
                            <input class="form-check-input" type="checkbox" role="switch"
                                   id="outreachEnabled" name="outreachEnabled" value="1"
                                   {{ $settings->outreachEnabled ? 'checked' : '' }}>
                        </div>
                        <div>
                            <h5 class="mb-1 text-dark">
                                Enable outreach sending
                                <span id="masterSwitchBadge" class="ms-1">
                                    @if($settings->outreachEnabled)
                                        <span class="badge bg-success">Outreach ON</span>
                                    @else
                                        <span class="badge bg-warning text-dark">Outreach OFF</span>
                                    @endif
                                </span>
                            </h5>
                            <p class="text-secondary mb-0" style="max-width: 720px;">
                                This is the master switch for the whole module. It ships <strong class="text-dark">OFF</strong>
                                and stays off until you turn it on here &mdash; nothing is emailed to a single lead while it is off.
                                Scraping and enrichment keep working either way, so you can build a list first and start
                                sending when you are ready.
                            </p>
                        </div>
                    </div>
                    <div class="text-lg-end">
                        <div class="text-secondary" style="font-size: 12px;">Today's effective cap</div>
                        <div class="h4 mb-0 text-dark"><span id="effectiveCapValue">{{ $effectiveDailyCap }}</span> <span class="text-secondary" style="font-size: 13px;">emails</span></div>
                    </div>
                </div>

                <div class="alert alert-warning mt-3 mb-0 d-flex align-items-start" role="alert">
                    <i class="bx bx-shield-quarter me-2 mt-1"></i>
                    <div class="text-dark">
                        The switch refuses to come on until SMTP is complete (host, username, password and From address).
                        Send to a domain you own first, then turn this on.
                    </div>
                </div>
            </div>
        </div>

        <!-- ============ TABS ============ -->
        <div class="card">
            <div class="card-body">
                <ul class="nav nav-tabs nav-tabs-custom" role="tablist" id="settingsTabs">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'google' ? 'active' : '' }}" id="google-tab" data-tab-key="google"
                                data-bs-toggle="tab" data-bs-target="#tab-google" type="button" role="tab">
                            <i class="bx bx-key me-1"></i> Google &amp; AI
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'smtp' ? 'active' : '' }}" id="smtp-tab" data-tab-key="smtp"
                                data-bs-toggle="tab" data-bs-target="#tab-smtp" type="button" role="tab">
                            <i class="bx bx-mail-send me-1"></i> SMTP
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'imap' ? 'active' : '' }}" id="imap-tab" data-tab-key="imap"
                                data-bs-toggle="tab" data-bs-target="#tab-imap" type="button" role="tab">
                            <i class="bx bx-envelope-open me-1"></i> IMAP
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'companies' ? 'active' : '' }}" id="companies-tab" data-tab-key="companies"
                                data-bs-toggle="tab" data-bs-target="#tab-companies" type="button" role="tab">
                            <i class="bx bx-buildings me-1"></i> Companies
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'verifier' ? 'active' : '' }}" id="verifier-tab" data-tab-key="verifier"
                                data-bs-toggle="tab" data-bs-target="#tab-verifier" type="button" role="tab">
                            <i class="bx bx-badge-check me-1"></i> Verifier
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'limits' ? 'active' : '' }}" id="limits-tab" data-tab-key="limits"
                                data-bs-toggle="tab" data-bs-target="#tab-limits" type="button" role="tab">
                            <i class="bx bx-shield me-1"></i> Limits &amp; Safety
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'spending' ? 'active' : '' }}" id="spending-tab" data-tab-key="spending"
                                data-bs-toggle="tab" data-bs-target="#tab-spending" type="button" role="tab">
                            <i class="bx bx-wallet me-1"></i> Spending
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $activeTab === 'cron' ? 'active' : '' }}" id="cron-tab" data-tab-key="cron"
                                data-bs-toggle="tab" data-bs-target="#tab-cron" type="button" role="tab">
                            <i class="bx bx-time-five me-1"></i> Cron
                        </button>
                    </li>
                </ul>

                <div class="tab-content p-1 pt-4">

                    <!-- ==================== GOOGLE & AI ==================== -->
                    <div class="tab-pane {{ $activeTab === 'google' ? 'active' : '' }}" id="tab-google" role="tabpanel">
                        <div class="row">
                            <div class="col-lg-7">
                                <div class="form-section-title"><i class="bx bx-map-pin"></i>Google Places</div>

                                <div class="mb-3">
                                    <label for="googlePlacesApiKey" class="form-label text-dark">Places API key</label>
                                    <input type="password" class="form-control secret-input" id="googlePlacesApiKey"
                                           name="googlePlacesApiKey" autocomplete="new-password"
                                           placeholder="{{ $maskedKeys['googlePlacesApiKey'] }}">
                                    <small class="text-body-secondary d-block mt-1">
                                        Stored: <span class="secret-hint">{{ $maskedKeys['googlePlacesApiKey'] }}</span>.
                                        Leave blank to keep the saved value.
                                    </small>
                                    <small class="text-body-secondary d-block mt-1">
                                        Use a <strong class="text-dark">server key</strong>: in Google Cloud Console enable
                                        <strong class="text-dark">Places API (New)</strong>, set Application restrictions to
                                        <em>None</em> and API restrictions to Places API (New). A browser key restricted to
                                        websites (like a Maps JavaScript key) is always refused here.
                                    </small>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-search-alt"></i>Google Custom Search (email discovery)</div>

                                <div class="mb-3">
                                    <label for="googleSearchApiKey" class="form-label text-dark">Custom Search API key</label>
                                    <input type="password" class="form-control secret-input" id="googleSearchApiKey"
                                           name="googleSearchApiKey" autocomplete="new-password"
                                           placeholder="{{ $maskedKeys['googleSearchApiKey'] }}">
                                    <small class="text-body-secondary d-block mt-1">
                                        Stored: <span class="secret-hint">{{ $maskedKeys['googleSearchApiKey'] }}</span>.
                                        Leave blank to keep the saved value.
                                    </small>
                                </div>

                                <div class="mb-3">
                                    <label for="googleSearchEngineId" class="form-label text-dark">Search engine ID (cx)</label>
                                    <input type="text" class="form-control" id="googleSearchEngineId" name="googleSearchEngineId"
                                           value="{{ $settings->googleSearchEngineId }}" maxlength="255" placeholder="a1b2c3d4e5f6g7h8i">
                                    <small class="text-body-secondary">Both the key and this ID are needed before a lead without a website can be searched for.</small>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-bot"></i>AI provider</div>

                                <div class="row">
                                    <div class="col-sm-6 mb-3">
                                        <label for="llmProvider" class="form-label text-dark">Provider</label>
                                        <select class="form-select" id="llmProvider" name="llmProvider">
                                            @foreach($providerLabels as $value => $label)
                                                <option value="{{ $value }}" {{ $settings->llmProvider === $value ? 'selected' : '' }}>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-sm-6 mb-3">
                                        <label for="llmModel" class="form-label text-dark">Model <span class="text-secondary">(optional)</span></label>
                                        <input type="text" class="form-control" id="llmModel" name="llmModel"
                                               value="{{ $settings->llmModel }}" maxlength="120" placeholder="Leave blank for the provider default">
                                        <small class="text-body-secondary d-block mt-1">
                                            Blank uses {{ \App\Modules\OutreachEngine\Services\LlmService::DEFAULT_MODELS['claude'] }} for Claude.
                                            Type claude-sonnet-5-5 or claude-haiku-5-5 to spend less.
                                        </small>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label for="llmApiKey" class="form-label text-dark">AI API key</label>
                                    <input type="password" class="form-control secret-input" id="llmApiKey"
                                           name="llmApiKey" autocomplete="new-password"
                                           placeholder="{{ $maskedKeys['llmApiKey'] }}">
                                    <small class="text-body-secondary d-block mt-1">
                                        Stored: <span class="secret-hint">{{ $maskedKeys['llmApiKey'] }}</span>.
                                        Leave blank to keep the saved value.
                                    </small>
                                </div>
                            </div>

                            <div class="col-lg-5">
                                <div class="test-panel">
                                    <h6 class="text-dark mb-1"><i class="bx bx-plug me-1"></i>Connection tests</h6>
                                    <p class="text-secondary mb-3" style="font-size: 12.5px;">
                                        Save first &mdash; the tests read the stored keys, not what is on screen.
                                        A Places test spends one real API call.
                                    </p>

                                    <div class="mb-3">
                                        <label for="placesKeyword" class="form-label text-dark" style="font-size: 12.5px;">Probe keyword</label>
                                        <input type="text" class="form-control form-control-sm" id="placesKeyword" placeholder="restaurant" maxlength="80">
                                    </div>

                                    <div class="d-grid gap-2">
                                        <button type="button" class="btn btn-primary btn-sm test-btn"
                                                data-test-url="{{ route('outreach.settings.testPlaces') }}"
                                                data-result="#placesResult"
                                                data-payload="places">
                                            <i class="bx bx-map-pin me-1"></i> Test Places key
                                        </button>
                                        <div id="placesResult"></div>

                                        <button type="button" class="btn btn-primary btn-sm test-btn"
                                                data-test-url="{{ route('outreach.settings.testLlm') }}"
                                                data-result="#llmResult">
                                            <i class="bx bx-bot me-1"></i> Test AI provider
                                        </button>
                                        <div id="llmResult"></div>
                                    </div>
                                </div>

                                <div class="alert alert-info mt-3 mb-0" role="alert">
                                    <div class="text-dark" style="font-size: 12.5px;">
                                        <i class="bx bx-info-circle me-1"></i>
                                        The AI provider is only used to find hard-to-reach emails and to vary the wording of
                                        your templates. Everything else works without it.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ==================== SMTP ==================== -->
                    <div class="tab-pane {{ $activeTab === 'smtp' ? 'active' : '' }}" id="tab-smtp" role="tabpanel">
                        <div class="row">
                            <div class="col-lg-7">
                                <div class="mailbox-note text-dark mb-3">
                                    <i class="bx bx-info-circle me-1"></i>This is the <strong>main mailbox</strong>. Flows with no
                                    company, and companies set to use the main mailbox, send from it. A company with its own
                                    address (johntugare.com, touristguide.ph, ...) is set up in the <strong>Companies</strong> tab.
                                </div>
                                <div class="form-section-title"><i class="bx bx-server"></i>Outgoing mail server</div>

                                <div class="row">
                                    <div class="col-sm-8 mb-3">
                                        <label for="smtpHost" class="form-label text-dark">SMTP host <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="smtpHost" name="smtpHost"
                                               value="{{ $settings->smtpHost }}" maxlength="255" placeholder="smtp.yourdomain.com">
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="smtpPort" class="form-label text-dark">Port</label>
                                        <input type="number" class="form-control" id="smtpPort" name="smtpPort"
                                               value="{{ $settings->smtpPort }}" min="1" max="65535" placeholder="587">
                                    </div>
                                </div>

                                <div class="row">
                                    <div class="col-sm-8 mb-3">
                                        <label for="smtpUsername" class="form-label text-dark">Username <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="smtpUsername" name="smtpUsername"
                                               value="{{ $settings->smtpUsername }}" maxlength="255" autocomplete="off">
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="smtpEncryption" class="form-label text-dark">Encryption</label>
                                        <select class="form-select" id="smtpEncryption" name="smtpEncryption">
                                            <option value="tls" {{ $settings->smtpEncryption === 'tls' ? 'selected' : '' }}>TLS (587)</option>
                                            <option value="ssl" {{ $settings->smtpEncryption === 'ssl' ? 'selected' : '' }}>SSL (465)</option>
                                            <option value="none" {{ $settings->smtpEncryption === 'none' ? 'selected' : '' }}>None</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label for="smtpPassword" class="form-label text-dark">Password <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control secret-input" id="smtpPassword"
                                           name="smtpPassword" autocomplete="new-password"
                                           placeholder="{{ $maskedKeys['smtpPassword'] }}">
                                    <small class="text-body-secondary d-block mt-1">
                                        Stored: <span class="secret-hint">{{ $maskedKeys['smtpPassword'] }}</span>.
                                        Leave blank to keep the saved value.
                                    </small>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-user-voice"></i>Sender identity</div>

                                <div class="row">
                                    <div class="col-sm-6 mb-3">
                                        <label for="smtpFromName" class="form-label text-dark">From name</label>
                                        <input type="text" class="form-control" id="smtpFromName" name="smtpFromName"
                                               value="{{ $settings->smtpFromName }}" maxlength="255" placeholder="Dragon Scale Web">
                                    </div>
                                    <div class="col-sm-6 mb-3">
                                        <label for="smtpFromEmail" class="form-label text-dark">From email <span class="text-danger">*</span></label>
                                        <input type="email" class="form-control" id="smtpFromEmail" name="smtpFromEmail"
                                               value="{{ $settings->smtpFromEmail }}" maxlength="255" placeholder="hello@yourdomain.com">
                                        <small class="text-body-secondary">The DNS check below reads its domain from this address.</small>
                                    </div>
                                </div>
                            </div>

                            <div class="col-lg-5">
                                <div class="test-panel">
                                    <h6 class="text-dark mb-1"><i class="bx bx-plug me-1"></i>Connection &amp; DNS</h6>
                                    <p class="text-secondary mb-3" style="font-size: 12.5px;">
                                        Runs two checks: an authenticated SMTP login, then SPF / DKIM / DMARC / MX for your
                                        sending domain. Fill in a test address to also deliver a real message.
                                    </p>

                                    <div class="mb-3">
                                        <label for="smtpTestEmail" class="form-label text-dark" style="font-size: 12.5px;">Send a test email to <span class="text-secondary">(optional)</span></label>
                                        <input type="email" class="form-control form-control-sm" id="smtpTestEmail" placeholder="you@yourdomain.com" maxlength="255">
                                    </div>

                                    <div class="mb-3">
                                        <label for="dkimSelector" class="form-label text-dark" style="font-size: 12.5px;">DKIM selector</label>
                                        <input type="text" class="form-control form-control-sm" id="dkimSelector" value="default" maxlength="60">
                                        <small class="text-body-secondary">Google Workspace uses <code>google</code>, most panels use <code>default</code>.</small>
                                    </div>

                                    <div class="d-grid">
                                        <button type="button" class="btn btn-primary btn-sm" id="btnTestSmtpDns"
                                                data-smtp-url="{{ route('outreach.settings.testSmtp') }}"
                                                data-dns-url="{{ route('outreach.settings.testDns') }}">
                                            <i class="bx bx-check-shield me-1"></i> Test Connection &amp; DNS Check
                                        </button>
                                    </div>

                                    <div id="smtpResult" class="mt-3"></div>
                                    <div id="dnsResult" class="mt-3"></div>
                                </div>

                                <div class="test-panel mt-3">
                                    <div class="form-section-title"><i class="bx bx-shield-quarter"></i>DNS &amp; DMARC set-up</div>
                                    <p class="text-secondary mb-2" style="font-size: 12.5px;">
                                        The records your sending domain needs (SPF, DKIM, DMARC), worked out for your mail
                                        provider and where your DNS is kept, with the steps, your DMARC policy and a check.
                                        Companies with their own mailbox have the same button on their card.
                                    </p>
                                    <div class="d-grid">
                                        <button type="button" class="btn btn-outline-primary btn-sm sd-open" data-mailbox="main">
                                            <i class="bx bx-shield-quarter me-1"></i> DNS &amp; DMARC for the main mailbox
                                        </button>
                                    </div>
                                </div>

                                <div class="mt-3" style="font-size: 12.5px;">
                                    <div class="text-secondary">
                                        Sending domain currently on file:
                                        <strong class="text-dark">{{ $sendingDomain !== '' ? $sendingDomain : 'not set' }}</strong>
                                    </div>
                                    <div class="text-secondary mt-1">
                                        Last connection test:
                                        {!! $settings->test_status_badge !!}
                                        @if($settings->lastTestedAt)
                                            <span class="text-dark ms-1">{{ $settings->lastTestedAt->format('M j, Y g:i A') }}</span>
                                        @endif
                                    </div>
                                    @if($settings->lastTestStatus === 'failed' && $settings->lastTestError)
                                        <div class="text-danger mt-1">{{ \Illuminate\Support\Str::limit($settings->lastTestError, 200) }}</div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ==================== IMAP ==================== -->
                    <div class="tab-pane {{ $activeTab === 'imap' ? 'active' : '' }}" id="tab-imap" role="tabpanel">
                        <div class="row">
                            <div class="col-lg-7">
                                <div class="mailbox-note text-dark mb-3">
                                    <i class="bx bx-info-circle me-1"></i>The <strong>main mailbox</strong>'s replies. Each company with
                                    its own mailbox reads its replies with the IMAP details in the <strong>Companies</strong> tab, and
                                    the Inbox shows every mailbox.
                                </div>
                                <div class="form-section-title"><i class="bx bx-download"></i>Incoming mail (reply detection)</div>

                                <div class="row">
                                    <div class="col-sm-8 mb-3">
                                        <label for="imapHost" class="form-label text-dark">IMAP host</label>
                                        <input type="text" class="form-control" id="imapHost" name="imapHost"
                                               value="{{ $settings->imapHost }}" maxlength="255" placeholder="imap.yourdomain.com">
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="imapPort" class="form-label text-dark">Port</label>
                                        <input type="number" class="form-control" id="imapPort" name="imapPort"
                                               value="{{ $settings->imapPort }}" min="1" max="65535" placeholder="993">
                                    </div>
                                </div>

                                <div class="row">
                                    <div class="col-sm-8 mb-3">
                                        <label for="imapUsername" class="form-label text-dark">Username</label>
                                        <input type="text" class="form-control" id="imapUsername" name="imapUsername"
                                               value="{{ $settings->imapUsername }}" maxlength="255" autocomplete="off">
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="imapEncryption" class="form-label text-dark">Encryption</label>
                                        <select class="form-select" id="imapEncryption" name="imapEncryption">
                                            <option value="ssl" {{ $settings->imapEncryption === 'ssl' ? 'selected' : '' }}>SSL (993)</option>
                                            <option value="tls" {{ $settings->imapEncryption === 'tls' ? 'selected' : '' }}>STARTTLS (143)</option>
                                            <option value="none" {{ $settings->imapEncryption === 'none' ? 'selected' : '' }}>None</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="row">
                                    <div class="col-sm-8 mb-3">
                                        <label for="imapPassword" class="form-label text-dark">Password</label>
                                        <input type="password" class="form-control secret-input" id="imapPassword"
                                               name="imapPassword" autocomplete="new-password"
                                               placeholder="{{ $maskedKeys['imapPassword'] }}">
                                        <small class="text-body-secondary d-block mt-1">
                                            Stored: <span class="secret-hint">{{ $maskedKeys['imapPassword'] }}</span>.
                                            Leave blank to keep the saved value.
                                        </small>
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="imapFolder" class="form-label text-dark">Folder</label>
                                        <input type="text" class="form-control" id="imapFolder" name="imapFolder"
                                               value="{{ $settings->imapFolder }}" maxlength="120" placeholder="INBOX">
                                    </div>
                                </div>

                                <div class="alert alert-info mb-0" role="alert">
                                    <div class="text-dark" style="font-size: 12.5px;">
                                        <i class="bx bx-info-circle me-1"></i>
                                        Replies are read with <code>BODY.PEEK</code>, so nothing is marked as read on the
                                        server &mdash; your normal mail client still sees every message as new. Read state
                                        lives in the Lead Finder inbox instead.
                                    </div>
                                </div>
                            </div>

                            <div class="col-lg-5">
                                <div class="test-panel">
                                    <h6 class="text-dark mb-1"><i class="bx bx-plug me-1"></i>Mailbox test</h6>
                                    <p class="text-secondary mb-3" style="font-size: 12.5px;">
                                        Signs in and opens the folder. Nothing is downloaded and nothing is marked read.
                                    </p>
                                    <div class="d-grid">
                                        <button type="button" class="btn btn-primary btn-sm test-btn"
                                                data-test-url="{{ route('outreach.settings.testImap') }}"
                                                data-result="#imapResult">
                                            <i class="bx bx-envelope-open me-1"></i> Test IMAP login
                                        </button>
                                    </div>
                                    <div id="imapResult" class="mt-3"></div>
                                </div>

                                <div class="alert alert-warning mt-3 mb-0" role="alert">
                                    <div class="text-dark" style="font-size: 12.5px;">
                                        <i class="bx bx-error-circle me-1"></i>
                                        Without IMAP the module still sends, but it can never see a reply &mdash; which means
                                        it can never stop a follow-up to someone who already answered.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ==================== LIMITS & SAFETY ==================== -->
                    <!-- ==================== COMPANIES ==================== -->
                    {{-- No named inputs here: the company form is its own modal, outside the settings form. --}}
                    <div class="tab-pane {{ $activeTab === 'companies' ? 'active' : '' }}" id="tab-companies" role="tabpanel">
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
                            <div style="max-width: 780px;">
                                <div class="form-section-title"><i class="bx bx-buildings"></i>Our businesses you email for</div>
                                <p class="text-secondary mb-0">
                                    Set up each of our businesses that Lead Finder emails for. Each one sends from
                                    <strong class="text-dark">its own mailbox</strong> (its own address, daily limit and slow start,
                                    so a new address starts low and climbs a little each day) or from the main mailbox in the
                                    SMTP / IMAP tabs. A flow picks the business it emails for. New searches are tagged with every
                                    business whose rule matches (a resort search can be for John Tugare and TouristGuide.ph).
                                    Replies come into the Inbox under each mailbox.
                                </p>
                            </div>
                        </div>
                        <div id="companyCards" class="row g-3">
                            <div class="col-12 text-center py-4 text-secondary"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading companies&hellip;</div>
                        </div>
                        <div id="companyToSetUp" class="d-none mt-4">
                            <div class="form-section-title"><i class="bx bx-plus-circle"></i>Not set up yet</div>
                            <div id="companyBizTiles" class="row g-2"></div>
                        </div>
                    </div>

                    <!-- ==================== EMAIL VERIFIER ==================== -->
                    <div class="tab-pane {{ $activeTab === 'verifier' ? 'active' : '' }}" id="tab-verifier" role="tabpanel">
                        <div class="alert alert-light border">
                            <i class="bx bx-info-circle me-1 text-dark"></i>
                            <span class="text-dark">Every address found by the email hunt is checked here before
                            anything is sent to it. Only addresses the verifier confirms as deliverable are marked
                            good &mdash; catch-all, role (info@, sales@) and unknown results are kept but held back,
                            because a bounce costs sender reputation that is far harder to win back than a
                            verification credit.</span>
                        </div>

                        <div class="mb-3 form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="verificationEnabled"
                                   name="verificationEnabled" value="1"
                                   {{ $settings->verificationEnabled ? 'checked' : '' }}>
                            <label class="form-check-label text-dark" for="verificationEnabled">
                                Verify addresses before sending
                            </label>
                            <div><small class="text-secondary">Turn this off and addresses skip straight to the send
                            queue unchecked.</small></div>
                        </div>

                        <div class="mb-3 form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="requireVerifiedEmail"
                                   name="requireVerifiedEmail" value="1"
                                   {{ $settings->requireVerifiedEmail ? 'checked' : '' }}>
                            <label class="form-check-label text-dark" for="requireVerifiedEmail">
                                Only send to verified-good addresses
                            </label>
                            <div><small class="text-secondary">Recommended. With this off, the queue will mail an
                            address the verifier rejected.</small></div>
                        </div>

                        <div class="mb-3">
                            <label for="reoonApiKey" class="form-label text-dark">Reoon API Key</label>
                            <input type="password" class="form-control" id="reoonApiKey" name="reoonApiKey"
                                   autocomplete="new-password"
                                   placeholder="{{ $maskedKeys['reoonApiKey'] ?? (trim((string) config('outreach.reoon.api_key')) !== '' ? 'Using REOON_API from the server' : 'Not configured') }}">
                            @if (trim((string) config('outreach.reoon.api_key')) !== '' && empty($maskedKeys['reoonApiKey']))
                                <small class="text-success d-block"><i class="bx bx-check-circle me-1"></i>The key comes from the server's <code>REOON_API</code> setting (Laravel Cloud). Nothing to type here.</small>
                            @else
                                <small class="text-secondary">Leave blank to keep the saved value. Without one, the server's <code>REOON_API</code> setting is used.</small>
                            @endif
                        </div>

                        <div class="mb-3">
                            <label for="verifierMode" class="form-label text-dark">Check Depth</label>
                            <select class="form-select" id="verifierMode" name="verifierMode">
                                <option value="power" {{ $settings->verifierMode === 'power' ? 'selected' : '' }}>
                                    Power &mdash; opens an SMTP conversation with the mail server (recommended)
                                </option>
                                <option value="quick" {{ $settings->verifierMode === 'quick' ? 'selected' : '' }}>
                                    Quick &mdash; syntax, domain and MX only
                                </option>
                            </select>
                            <small class="text-secondary">Quick is cheaper and faster, but it cannot tell a live
                            mailbox from a well-formed guess &mdash; which is the whole reason to verify before a
                            cold send.</small>
                        </div>

                        <button type="button" class="btn btn-primary btn-sm test-btn"
                                data-test-url="{{ route('outreach.settings.testVerifier') }}"
                                data-payload="verifier"
                                data-result="#verifierResult">
                            <i class="bx bx-badge-check me-1"></i> Test verifier key
                        </button>
                        <div id="verifierResult"></div>
                    </div>

                    <div class="tab-pane {{ $activeTab === 'limits' ? 'active' : '' }}" id="tab-limits" role="tabpanel">
                        <div class="row">
                            <div class="col-lg-7">
                                <div class="form-section-title"><i class="bx bx-tachometer"></i>Daily volume</div>

                                <div class="mb-2">
                                    <label for="dailySendCap" class="form-label text-dark">
                                        Daily send cap <span class="text-danger">*</span>
                                        <span class="text-secondary" style="font-weight: 400;">(1 &ndash; 50)</span>
                                    </label>
                                    <div class="row g-2 align-items-center">
                                        <div class="col-8">
                                            <input type="range" class="form-range" id="dailySendCapRange" min="1" max="50" step="1"
                                                   value="{{ (int) $settings->dailySendCap }}">
                                        </div>
                                        <div class="col-4">
                                            <input type="number" class="form-control" id="dailySendCap" name="dailySendCap"
                                                   min="1" max="50" step="1" value="{{ (int) $settings->dailySendCap }}" required>
                                        </div>
                                    </div>
                                    <div class="cap-meter mt-2" id="capMeter"><span style="width: 0;"></span></div>
                                    <div class="d-flex justify-content-between mt-1" style="font-size: 12px;">
                                        <span class="text-secondary">1 &mdash; safest</span>
                                        <span class="text-secondary">50 &mdash; hard maximum</span>
                                    </div>
                                    <div id="capAdvice" class="mt-2"></div>
                                    <small class="text-body-secondary d-block mt-1">
                                        50 a day is the ceiling this module will accept, and it is deliberate. A brand new
                                        domain pushing more than that reads as a spam source to Gmail and Outlook, and the
                                        damage to a domain's reputation takes months to undo.
                                    </small>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-time"></i>Sending window (Asia/Manila)</div>
                                <p class="text-body-secondary small mb-2">
                                    A flow set to send at reading times (the default, in each flow's settings) sends first emails and
                                    follow-ups only in each lead's reading time below, on your sending days. Replies to people who
                                    wrote back, and flows set to "any time in your sending hours", go within this window.
                                </p>

                                <div class="row">
                                    <div class="col-sm-6 mb-3">
                                        <label for="sendWindowStart" class="form-label text-dark">Window opens <span class="text-danger">*</span></label>
                                        <input type="time" class="form-control" id="sendWindowStart" name="sendWindowStart"
                                               value="{{ substr((string) $settings->sendWindowStart, 0, 5) }}" required>
                                    </div>
                                    <div class="col-sm-6 mb-3">
                                        <label for="sendWindowEnd" class="form-label text-dark">Window closes <span class="text-danger">*</span></label>
                                        <input type="time" class="form-control" id="sendWindowEnd" name="sendWindowEnd"
                                               value="{{ substr((string) $settings->sendWindowEnd, 0, 5) }}" required>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label text-dark">Sending days <span class="text-danger">*</span></label>
                                    <div class="d-flex flex-wrap gap-3">
                                        @foreach($dayLabels as $dayNumber => $dayLabel)
                                            <div class="form-check">
                                                <input class="form-check-input send-day" type="checkbox" name="sendDays[]"
                                                       value="{{ $dayNumber }}" id="sendDay{{ $dayNumber }}"
                                                       {{ in_array($dayNumber, $selectedDays, true) ? 'checked' : '' }}>
                                                <label class="form-check-label text-dark" for="sendDay{{ $dayNumber }}">{{ substr($dayLabel, 0, 3) }}</label>
                                            </div>
                                        @endforeach
                                    </div>
                                    <small class="text-body-secondary">Weekday mornings get read. Weekend sends get deleted.</small>
                                </div>

                                <div class="row">
                                    <div class="col-sm-6 mb-3">
                                        <label for="minDelayMinutes" class="form-label text-dark">Minimum gap between sends (minutes) <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="minDelayMinutes" name="minDelayMinutes"
                                               min="0" max="1440" value="{{ (int) $settings->minDelayMinutes }}" required>
                                    </div>
                                    <div class="col-sm-6 mb-3">
                                        <label for="maxDelayMinutes" class="form-label text-dark">Maximum gap (minutes) <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="maxDelayMinutes" name="maxDelayMinutes"
                                               min="0" max="1440" value="{{ (int) $settings->maxDelayMinutes }}" required>
                                        <small class="text-body-secondary">The cron picks a random gap in this range so the send pattern never looks mechanical.</small>
                                    </div>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-alarm"></i>Reading times (Asia/Manila)</div>
                                <p class="text-body-secondary small mb-2">
                                    When each kind of business wakes up and checks email, so a flow's email is on top of the inbox.
                                    The system picks a minute in it for each lead. Each starts as a guess; once the open tracker has
                                    seen {{ \App\Modules\OutreachEngine\Services\Flows\SendTime::LEARN_MIN_OPENS }} opens from a kind of business,
                                    the hour they open most decides (from an hour before it to an hour into it).
                                </p>
                                <div class="mb-3">
                                    @include('outreach::partials._reading-times', ['readingTimes' => $readingTimes])
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-trending-up"></i>Warm-up ramp</div>

                                <div class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" role="switch" id="warmupEnabled"
                                           name="warmupEnabled" value="1" {{ $settings->warmupEnabled ? 'checked' : '' }}>
                                    <label class="form-check-label text-dark" for="warmupEnabled">Ease into the daily cap instead of starting at it</label>
                                </div>

                                <div class="alert alert-light border mb-3" role="alert">
                                    <div class="text-dark" style="font-size: 13px;">
                                        <strong>In plain language:</strong> on the first day the module sends only
                                        <strong id="warmupPlainStart">{{ (int) $settings->warmupStartCap }}</strong> emails.
                                        Every day after that it allows
                                        <strong id="warmupPlainIncrement">{{ (int) $settings->warmupIncrementPerDay }}</strong> more,
                                        and it keeps climbing until it reaches your daily cap of
                                        <strong id="warmupPlainCap">{{ (int) $settings->dailySendCap }}</strong> &mdash; which takes about
                                        <strong id="warmupPlainDays">&mdash;</strong> days. Mailbox providers trust a slow, steady
                                        increase; a domain that sends nothing for a year and then 50 in one morning gets filtered.
                                    </div>
                                </div>

                                <div class="row g-2 mb-3" id="warmupPreview"></div>

                                <div class="row">
                                    <div class="col-sm-4 mb-3">
                                        <label for="warmupStartCap" class="form-label text-dark">Day-one cap <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="warmupStartCap" name="warmupStartCap"
                                               min="1" max="50" value="{{ (int) $settings->warmupStartCap }}" required>
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="warmupIncrementPerDay" class="form-label text-dark">Added per day <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="warmupIncrementPerDay" name="warmupIncrementPerDay"
                                               min="0" max="50" value="{{ (int) $settings->warmupIncrementPerDay }}" required>
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="warmupStartedOn" class="form-label text-dark">Ramp started on</label>
                                        <input type="date" class="form-control" id="warmupStartedOn" name="warmupStartedOn"
                                               value="{{ $settings->warmupStartedOn ? \Carbon\Carbon::parse($settings->warmupStartedOn)->toDateString() : '' }}">
                                        <small class="text-body-secondary">Blank means today, stamped on the first save.</small>
                                    </div>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-map"></i>Grid search defaults</div>

                                <div class="row">
                                    <div class="col-sm-4 mb-3">
                                        <label for="defaultGridRadiusKm" class="form-label text-dark">Default radius (km) <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="defaultGridRadiusKm" name="defaultGridRadiusKm"
                                               min="0.5" max="50" step="0.1" value="{{ (float) $settings->defaultGridRadiusKm }}" required>
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="minGridRadiusKm" class="form-label text-dark">Smallest radius (km) <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="minGridRadiusKm" name="minGridRadiusKm"
                                               min="0.1" max="50" step="0.1" value="{{ (float) $settings->minGridRadiusKm }}" required>
                                    </div>
                                    <div class="col-sm-4 mb-3">
                                        <label for="maxSubdivisionDepth" class="form-label text-dark">Max subdivisions <span class="text-danger">*</span></label>
                                        <input type="number" class="form-control" id="maxSubdivisionDepth" name="maxSubdivisionDepth"
                                               min="0" max="8" value="{{ (int) $settings->maxSubdivisionDepth }}" required>
                                        <small class="text-body-secondary">A saturated cell splits into four smaller ones, up to this depth.</small>
                                    </div>
                                </div>

                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch" id="aiRephraseEnabled"
                                           name="aiRephraseEnabled" value="1" {{ $settings->aiRephraseEnabled ? 'checked' : '' }}>
                                    <label class="form-check-label text-dark" for="aiRephraseEnabled">
                                        Let the AI vary each subject line and opening sentence
                                    </label>
                                    <div><small class="text-body-secondary">Identical copies of one message landing in fifty inboxes is the single loudest spam signal there is.</small></div>
                                </div>

                                <div class="form-check form-switch mt-3 mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch" id="trackOpens"
                                           name="trackOpens" value="1" {{ $settings->trackOpens === null || $settings->trackOpens ? 'checked' : '' }}>
                                    <label class="form-check-label text-dark" for="trackOpens">
                                        Track when flow emails are opened
                                    </label>
                                    <div><small class="text-body-secondary">
                                        Each flow email gets a tiny invisible picture. When the lead's email app shows it, the email
                                        counts as opened: in Flows, the lead's timeline, the Inbox and Reports. It is a rough sign:
                                        Apple Mail opens every email by itself, and some inboxes block pictures, so an email can be
                                        read without showing as opened. Turn it off to send emails without the picture.
                                    </small></div>
                                </div>
                            </div>

                            <div class="col-lg-5">
                                <div class="test-panel">
                                    <h6 class="text-dark mb-2"><i class="bx bx-calculator me-1"></i>What today allows</h6>
                                    <table class="table table-sm mb-0">
                                        <tbody>
                                            <tr>
                                                <td class="text-secondary">Your daily cap</td>
                                                <td class="text-dark text-end"><strong id="summaryCap">{{ (int) $settings->dailySendCap }}</strong></td>
                                            </tr>
                                            <tr>
                                                <td class="text-secondary">Warm-up allows today</td>
                                                <td class="text-dark text-end"><strong>{{ $effectiveDailyCap }}</strong></td>
                                            </tr>
                                            <tr>
                                                <td class="text-secondary">Sending window</td>
                                                <td class="text-dark text-end"><strong id="summaryWindow">{{ $settings->send_window_label }}</strong></td>
                                            </tr>
                                            <tr>
                                                <td class="text-secondary">Sending days</td>
                                                <td class="text-dark text-end"><strong id="summaryDays">{{ $settings->send_days_label }}</strong></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                    <small class="text-body-secondary d-block mt-2">
                                        The saved figures. Save the form to refresh them.
                                    </small>
                                </div>

                                <div class="alert alert-warning mt-3 mb-0" role="alert">
                                    <div class="text-dark" style="font-size: 12.5px;">
                                        <i class="bx bx-shield-quarter me-1"></i>
                                        These numbers are guard rails, not targets. The whole point of a cold outreach system
                                        that respects them is that it is still delivering mail in six months.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ==================== CRON ==================== -->
                    <!-- ==================== SPENDING ==================== -->
                    <div class="tab-pane {{ $activeTab === 'spending' ? 'active' : '' }}" id="tab-spending" role="tabpanel">
                        @include('outreach::partials._spend-meter')

                        <div class="row mt-3">
                            <div class="col-lg-7">
                                <div class="form-section-title"><i class="bx bx-shield-quarter"></i>Monthly spending limits</div>
                                <p class="text-secondary" style="font-size: 12.5px;">
                                    When this calendar month's spend reaches a limit, that side pauses by itself:
                                    sweeps keep their cells waiting, and AI work keeps its leads waiting. It carries on
                                    as soon as you raise the limit, or on the 1st of next month. Leave a field blank for
                                    no limit. Amounts are list prices in pesos at the rate shown above, so they can differ
                                    a little from the providers' bills.
                                </p>

                                <div class="row">
                                    <div class="col-sm-6 mb-3">
                                        <label for="googleMonthlyLimitPhp" class="form-label text-dark">Google API limit (&#8369; a month)</label>
                                        <input type="number" class="form-control" id="googleMonthlyLimitPhp" name="googleMonthlyLimitPhp"
                                               min="0" step="1" placeholder="No limit"
                                               value="{{ $settings->googleMonthlyLimitPhp !== null ? (float) $settings->googleMonthlyLimitPhp : '' }}">
                                        <small class="text-body-secondary d-block mt-1">Google Places sweeps and Custom Search. The first 1,000 Places searches each month are free.</small>
                                    </div>
                                    <div class="col-sm-6 mb-3">
                                        <label for="aiMonthlyLimitPhp" class="form-label text-dark">AI limit (&#8369; a month)</label>
                                        <input type="number" class="form-control" id="aiMonthlyLimitPhp" name="aiMonthlyLimitPhp"
                                               min="0" step="1" placeholder="No limit"
                                               value="{{ $settings->aiMonthlyLimitPhp !== null ? (float) $settings->aiMonthlyLimitPhp : '' }}">
                                        <small class="text-body-secondary d-block mt-1">Every Claude call: categorising, email reading, template wording, and the AI research while it has no budget of its own below.</small>
                                    </div>
                                </div>

                                <div class="form-section-title mt-3"><i class="bx bx-calendar-check"></i>AI research budget</div>
                                <p class="text-secondary" style="font-size: 12.5px;">
                                    For Claude API credits that renew every month. The research of leads runs until this much is used,
                                    then waits for the day below, when the count starts again from zero. While a budget is set here, the
                                    research answers only to it, and the AI limit above is for the other AI work. You can change both any time.
                                </p>
                                <div class="row">
                                    <div class="col-sm-6 mb-3">
                                        <label for="aiResearchBudgetUsd" class="form-label text-dark">Budget (US$ each cycle)</label>
                                        <input type="number" class="form-control" id="aiResearchBudgetUsd" name="aiResearchBudgetUsd"
                                               min="0" step="0.01" placeholder="No budget of its own"
                                               value="{{ $settings->aiResearchBudgetUsd !== null ? (float) $settings->aiResearchBudgetUsd : '' }}">
                                        <small class="text-body-secondary d-block mt-1">
                                            US$10 pays for about 280 leads on the default model. Keep it under your credits if the same key
                                            also writes for other parts of DS AXIS: only the Lead Finder's research is counted here.
                                        </small>
                                    </div>
                                    <div class="col-sm-6 mb-3">
                                        <label for="aiResearchResetDay" class="form-label text-dark">Starts again on day</label>
                                        <select class="form-select" id="aiResearchResetDay" name="aiResearchResetDay">
                                            @foreach(range(1, 28) as $n)
                                                <option value="{{ $n }}" {{ (int) ($settings->aiResearchResetDay ?: 15) === $n ? 'selected' : '' }}>{{ $n }}</option>
                                            @endforeach
                                        </select>
                                        <small class="text-body-secondary d-block mt-1">
                                            The day of the month your credits renew. Counted from midnight in Manila that day to the day before it a month later.
                                        </small>
                                    </div>
                                </div>

                                <div class="form-section-title mt-3"><i class="bx bx-bot"></i>AI research of each lead</div>

                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" id="aiWebSearchEnabled" name="aiWebSearchEnabled" value="1"
                                           {{ $settings->aiWebSearchEnabled ? 'checked' : '' }}>
                                    <label class="form-check-label text-dark" for="aiWebSearchEnabled">
                                        Research every lead without an email online with AI
                                    </label>
                                </div>
                                <small class="text-body-secondary d-block mb-3">
                                    When a lead's own website shows no email (or it has none), Claude looks the business up:
                                    its Facebook page, website, Google listing, booking sites and directories, and saves the email,
                                    phone, Facebook page, website and contact person it finds, with a short note on the business.
                                    This runs by itself in the background, a few leads a minute. Needs Claude as the AI provider.
                                    Each lead costs its tokens plus $10 per 1,000 web searches (about &#8369;2 a lead on the default model),
                                    so set a budget above. Switching this off takes waiting leads off the queue.
                                </small>

                                <div class="mb-3" style="max-width: 420px;">
                                    <label for="aiSearchModel" class="form-label text-dark">AI search model <span class="text-secondary">(optional)</span></label>
                                    <input type="text" class="form-control" id="aiSearchModel" name="aiSearchModel" maxlength="120"
                                           value="{{ $settings->aiSearchModel }}"
                                           placeholder="{{ \App\Modules\OutreachEngine\Services\AiContactSearchService::DEFAULT_MODEL }}">
                                    <small class="text-body-secondary d-block mt-1">
                                        Blank uses {{ \App\Modules\OutreachEngine\Services\AiContactSearchService::DEFAULT_MODEL }}: about &#8369;2 a lead.
                                        In testing it found the same details as claude-sonnet-5-5 (about &#8369;9 a lead) and
                                        claude-opus-5-5 (about &#8369;17 a lead).
                                    </small>
                                </div>

                                <div class="mb-3" style="max-width: 260px;">
                                    <label for="aiSearchesPerLead" class="form-label text-dark">Most web searches per lead</label>
                                    <select class="form-select" id="aiSearchesPerLead" name="aiSearchesPerLead">
                                        @foreach([1, 2, 3, 4, 5] as $n)
                                            <option value="{{ $n }}" {{ (int) ($settings->aiSearchesPerLead ?: 3) === $n ? 'selected' : '' }}>{{ $n }}</option>
                                        @endforeach
                                    </select>
                                    <small class="text-body-secondary d-block mt-1">Fewer is cheaper; 3 finds most businesses.</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane {{ $activeTab === 'cron' ? 'active' : '' }}" id="tab-cron" role="tabpanel">
                        <div class="row">
                            <div class="col-lg-8">
                                <div class="form-section-title"><i class="bx bx-terminal"></i>Server cron entry</div>

                                <p class="text-secondary">
                                    The queue runs on <code>sync</code>, which means nothing happens in the background on its own.
                                    Everything in this module is driven by Laravel's scheduler, and the scheduler is driven by
                                    this one crontab line. Add it once on the server and the four commands below take care of themselves.
                                </p>

                                <div class="mb-2 copy-box">
                                    <label for="cronCommand" class="form-label text-dark">Crontab line</label>
                                    <div class="input-group">
                                        <input type="text" class="form-control" id="cronCommand" readonly
                                               value="{{ $cronCommand }}">
                                        <button class="btn btn-primary copy-btn" type="button" data-copy-target="#cronCommand">
                                            <i class="bx bx-copy me-1"></i> Copy
                                        </button>
                                    </div>
                                    <small class="text-body-secondary">Run <code>crontab -e</code> on the server and paste this as a new line.</small>
                                </div>

                                <div class="form-section-title mt-4"><i class="bx bx-list-check"></i>What the scheduler runs</div>

                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th class="text-dark">Command</th>
                                                <th class="text-dark">Frequency</th>
                                                <th class="text-dark">What it does</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td><code class="text-dark">outreach:process-queue</code></td>
                                                <td><span class="badge bg-info text-white">Every minute</span></td>
                                                <td class="text-secondary">Sends at most one email per run, and only inside the window, under the cap, after the random gap.</td>
                                            </tr>
                                            <tr>
                                                <td><code class="text-dark">outreach:fetch-replies</code></td>
                                                <td><span class="badge bg-info text-white">Every minute</span></td>
                                                <td class="text-secondary">Polls IMAP, files replies against leads, and stops any campaign the moment someone answers.</td>
                                            </tr>
                                            <tr>
                                                <td><code class="text-dark">outreach:scrape-grids --limit=3</code></td>
                                                <td><span class="badge bg-info text-white">Every 2 minutes</span></td>
                                                <td class="text-secondary">Works through pending map cells, splitting the crowded ones into four smaller cells.</td>
                                            </tr>
                                            <tr>
                                                <td><code class="text-dark">outreach:enrich-leads --limit=5</code></td>
                                                <td><span class="badge bg-info text-white">Every 3 minutes</span></td>
                                                <td class="text-secondary">Hunts for the contact email of leads that do not have one yet.</td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>

                                <small class="text-body-secondary d-block mt-2">
                                    Each one runs with <code>withoutOverlapping()</code>, so a slow run can never be
                                    started twice. <code>php artisan outreach:status</code> prints a diagnostic table any time.
                                </small>

                                <div class="form-section-title mt-4"><i class="bx bx-broadcast"></i>Inbound webhook</div>

                                <p class="text-secondary">
                                    Optional. If your mail provider can push incoming mail instead of waiting to be polled,
                                    point it here and replies arrive instantly rather than within five minutes. The token in
                                    the URL is the only thing that authenticates the call &mdash; treat it like a password.
                                </p>

                                @if($webhookUrl)
                                    <div class="mb-2 copy-box">
                                        <label for="webhookUrl" class="form-label text-dark">Webhook URL</label>
                                        <div class="input-group">
                                            <input type="text" class="form-control" id="webhookUrl" readonly value="{{ $webhookUrl }}">
                                            <button class="btn btn-primary copy-btn" type="button" data-copy-target="#webhookUrl">
                                                <i class="bx bx-copy me-1"></i> Copy
                                            </button>
                                        </div>
                                        <small class="text-body-secondary">
                                            Accepts a JSON POST. It is the one endpoint in this module with no login &mdash; the
                                            <code>token</code> parameter is compared with <code>hash_equals</code> before a single
                                            byte of the payload is read.
                                        </small>
                                    </div>
                                @else
                                    <div class="alert alert-warning mb-0" role="alert">
                                        <div class="text-dark">
                                            <i class="bx bx-info-circle me-1"></i>
                                            Save your settings once and the webhook URL appears here &mdash; its token is derived
                                            from the saved row.
                                        </div>
                                    </div>
                                @endif
                            </div>

                            <div class="col-lg-4">
                                <div class="test-panel">
                                    <h6 class="text-dark mb-2"><i class="bx bx-help-circle me-1"></i>Checking it works</h6>
                                    <ol class="ps-3 mb-0 text-secondary" style="font-size: 12.5px;">
                                        <li class="mb-2">Add the crontab line above.</li>
                                        <li class="mb-2">Wait a minute, then run <code class="text-dark">php artisan outreach:status</code>.</li>
                                        <li class="mb-2">It prints pending grids, lead counts, how many went out today against the cap, and whether the window is open right now.</li>
                                        <li class="mb-0">If the window says closed and you expected it open, check the days and times on the Limits tab &mdash; everything is Asia/Manila.</li>
                                    </ol>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>

                <!-- ============ SAVE BAR ============ -->
                <div class="save-bar mt-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <small class="text-body-secondary mb-0">
                            Blank secret fields keep whatever is already stored &mdash; they are never sent back to this page.
                        </small>
                        <div class="d-flex gap-2">
                            <a href="{{ route('outreach.dashboard') }}" class="btn btn-secondary">
                                <i class="bx bx-arrow-back me-1"></i> Back
                            </a>
                            <button type="submit" class="btn btn-primary" id="saveSettingsBtn">
                                <i class="bx bx-save me-1"></i> Save Settings
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>

    <!-- ============ COMPANY (add / edit) ============ -->
    <div class="modal fade" id="companyModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form id="companyForm" autocomplete="off" novalidate>
                    <div class="modal-header">
                        <h5 class="modal-title text-dark d-flex align-items-center gap-2 mb-0">
                            <span class="co-logo" id="coModalLogo"></span>
                            <span>
                                <span id="companyModalTitle">Set up</span>
                                <small class="d-block text-secondary fw-normal" id="coModalWebsite" style="font-size:12.5px;"></small>
                            </span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id" id="coId">

                        {{-- Shown only for a company typed in before the list of our businesses, which matched none of them. --}}
                        <div id="coBusinessWrap" class="mb-3 d-none">
                            <label for="coBusiness" class="form-label text-dark">Which of our businesses is it? <span class="text-danger">*</span></label>
                            <select class="form-select" id="coBusiness" name="businessKey"></select>
                            <small class="text-body-secondary">Its name, website and colour come from the business.</small>
                        </div>

                        <div class="form-section-title"><i class="bx bx-purchase-tag-alt"></i>Which searches are for it</div>
                        <div class="mb-2">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="autoTag" id="coTagWords" value="words">
                                <label class="form-check-label text-dark" for="coTagWords">Searches whose business type has one of these words</label>
                            </div>
                            <textarea class="form-control mt-2 mb-2" id="coTagText" name="autoTagWords" rows="2" maxlength="2000"
                                      placeholder="resort, hotel, beach, inn, homestay"></textarea>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="autoTag" id="coTagAll" value="all">
                                <label class="form-check-label text-dark" for="coTagAll">Every new search</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="autoTag" id="coTagOff" value="off">
                                <label class="form-check-label text-dark" for="coTagOff">Only when I tag them (on the Batch Search page)</label>
                            </div>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="applyToPast" value="1" id="coApplyPast">
                            <label class="form-check-label text-dark" for="coApplyPast">Also tag the past searches that match</label>
                        </div>

                        <div class="form-section-title mt-2"><i class="bx bx-envelope"></i>Mailbox it sends from</div>
                        <div class="d-flex flex-wrap gap-3 mb-3">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="mailboxMode" id="coModeOwn" value="own">
                                <label class="form-check-label text-dark" for="coModeOwn">Its own mailbox</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="mailboxMode" id="coModeMain" value="main">
                                <label class="form-check-label text-dark" for="coModeMain">The main mailbox (SMTP / IMAP tabs)</label>
                            </div>
                        </div>

                        <div id="coOwnFields">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="coFromName" class="form-label text-dark">From name</label>
                                    <input type="text" class="form-control" id="coFromName" name="fromName" maxlength="255" placeholder="Rina from TouristGuide.ph">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="coFromEmail" class="form-label text-dark">From address <span class="text-danger">*</span></label>
                                    <input type="email" class="form-control" id="coFromEmail" name="fromEmail" maxlength="255" placeholder="hello@touristguide.ph">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="coPreset" class="form-label text-dark">Mail provider</label>
                                <select class="form-select" id="coPreset">
                                    <option value="">Fill in the servers below by hand</option>
                                    <option value="google">Google Workspace / Gmail</option>
                                    <option value="microsoft">Microsoft 365 / Outlook</option>
                                    <option value="zoho">Zoho Mail</option>
                                    <option value="hostinger">Hostinger</option>
                                    <option value="privateemail">Namecheap Private Email</option>
                                </select>
                                <small class="text-body-secondary" id="coPresetHint"></small>
                            </div>

                            <div class="row">
                                <div class="col-sm-6 mb-3">
                                    <label for="coSmtpHost" class="form-label text-dark">SMTP host</label>
                                    <input type="text" class="form-control" id="coSmtpHost" name="smtpHost" maxlength="255" placeholder="smtp.gmail.com">
                                </div>
                                <div class="col-sm-3 mb-3">
                                    <label for="coSmtpPort" class="form-label text-dark">Port</label>
                                    <input type="number" class="form-control" id="coSmtpPort" name="smtpPort" min="1" max="65535" placeholder="587">
                                </div>
                                <div class="col-sm-3 mb-3">
                                    <label for="coSmtpEnc" class="form-label text-dark">Security</label>
                                    <select class="form-select" id="coSmtpEnc" name="smtpEncryption">
                                        <option value="tls">TLS</option>
                                        <option value="ssl">SSL</option>
                                        <option value="none">None</option>
                                    </select>
                                </div>
                                <div class="col-sm-6 mb-3">
                                    <label for="coSmtpUser" class="form-label text-dark">Username</label>
                                    <input type="text" class="form-control" id="coSmtpUser" name="smtpUsername" maxlength="255" placeholder="hello@touristguide.ph">
                                </div>
                                <div class="col-sm-6 mb-3">
                                    <label for="coSmtpPass" class="form-label text-dark">Password</label>
                                    <input type="password" class="form-control secret-input" id="coSmtpPass" name="smtpPassword" maxlength="400" autocomplete="new-password">
                                    <small class="text-body-secondary" id="coSmtpPassHint">For Google, an app password.</small>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                                <span class="text-dark fw-semibold" style="font-size:13px;">Reading replies (IMAP)</span>
                                <div class="form-check mb-0">
                                    <input class="form-check-input" type="checkbox" name="imapSameLogin" value="1" id="coImapSame">
                                    <label class="form-check-label text-dark" for="coImapSame">Same username and password as sending</label>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-sm-6 mb-3">
                                    <label for="coImapHost" class="form-label text-dark">IMAP host</label>
                                    <input type="text" class="form-control" id="coImapHost" name="imapHost" maxlength="255" placeholder="imap.gmail.com">
                                </div>
                                <div class="col-sm-3 mb-3">
                                    <label for="coImapPort" class="form-label text-dark">Port</label>
                                    <input type="number" class="form-control" id="coImapPort" name="imapPort" min="1" max="65535" placeholder="993">
                                </div>
                                <div class="col-sm-3 mb-3">
                                    <label for="coImapEnc" class="form-label text-dark">Security</label>
                                    <select class="form-select" id="coImapEnc" name="imapEncryption">
                                        <option value="ssl">SSL</option>
                                        <option value="tls">TLS</option>
                                        <option value="none">None</option>
                                    </select>
                                </div>
                                <div class="col-sm-5 mb-3 co-imap-login">
                                    <label for="coImapUser" class="form-label text-dark">Username</label>
                                    <input type="text" class="form-control" id="coImapUser" name="imapUsername" maxlength="255">
                                </div>
                                <div class="col-sm-4 mb-3 co-imap-login">
                                    <label for="coImapPass" class="form-label text-dark">Password</label>
                                    <input type="password" class="form-control secret-input" id="coImapPass" name="imapPassword" maxlength="400" autocomplete="new-password">
                                    <small class="text-body-secondary" id="coImapPassHint"></small>
                                </div>
                                <div class="col-sm-3 mb-3">
                                    <label for="coImapFolder" class="form-label text-dark">Folder</label>
                                    <input type="text" class="form-control" id="coImapFolder" name="imapFolder" maxlength="120" placeholder="INBOX">
                                </div>
                            </div>

                            <div class="form-section-title mt-2"><i class="bx bx-trending-up"></i>Pace (low to high, never all at once)</div>
                            <div class="row">
                                <div class="col-sm-4 mb-3">
                                    <label for="coCap" class="form-label text-dark">Daily limit</label>
                                    <input type="number" class="form-control" id="coCap" name="dailySendCap" min="1" max="{{ \App\Modules\OutreachEngine\Models\OutreachSetting::MAX_DAILY_SEND_CAP }}">
                                </div>
                                <div class="col-sm-4 mb-3">
                                    <label for="coWarmStart" class="form-label text-dark">Slow start: day 1</label>
                                    <input type="number" class="form-control" id="coWarmStart" name="warmupStartCap" min="1" max="{{ \App\Modules\OutreachEngine\Models\OutreachSetting::MAX_DAILY_SEND_CAP }}">
                                </div>
                                <div class="col-sm-4 mb-3">
                                    <label for="coWarmStep" class="form-label text-dark">Then more each day</label>
                                    <input type="number" class="form-control" id="coWarmStep" name="warmupIncrementPerDay" min="0" max="50">
                                </div>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" name="warmupEnabled" value="1" id="coWarm">
                                    <label class="form-check-label text-dark" for="coWarm">Slow start on</label>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <label for="coWarmOn" class="form-label text-dark mb-0" style="font-size:13px;">Started on</label>
                                    <input type="date" class="form-control form-control-sm" id="coWarmOn" name="warmupStartedOn" style="width:160px;">
                                </div>
                            </div>
                            <p class="text-secondary mb-3" id="coPaceText" style="font-size:12.5px;"></p>
                        </div>

                        <div id="coMainNote" class="mailbox-note text-dark mb-3 d-none">
                            It sends from the main mailbox (SMTP tab), and shares its daily limit and slow start with every
                            flow that sends from there. Its replies show in the Inbox under the main mailbox.
                        </div>

                        <div class="form-section-title mt-2"><i class="bx bx-pen"></i>Signature</div>
                        <textarea class="form-control" id="coSignature" name="signature" rows="3" maxlength="2000"
                                  placeholder="Rina&#10;TouristGuide.ph"></textarea>
                        <small class="text-body-secondary">Put under your replies in the Inbox for this company.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="companySaveBtn"><i class="bx bx-save me-1"></i>Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ============ COMPANY: test sending ============ -->
    <div class="modal fade" id="companyTestModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-paper-plane me-2"></i>Test <span id="coTestName"></span>'s sending</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label for="coTestEmail" class="form-label text-dark">Send a test email to (optional)</label>
                    <input type="email" class="form-control" id="coTestEmail" maxlength="255" placeholder="you@yourdomain.com">
                    <small class="text-secondary">Leave it blank to only sign in to the mail server.</small>
                    <div id="coTestResult" class="mt-3"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-primary" id="coTestGo"><i class="bx bx-paper-plane me-1"></i>Test</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============ COMPANY: delete ============ -->
    <div class="modal fade" id="companyDeleteModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Stop emailing for a business</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1">Stop emailing for <strong id="coDeleteName" class="text-dark"></strong> and remove its mailbox here?</p>
                    <small class="text-secondary">Its searches lose this tag. Its conversations stay in the Inbox (under All),
                    and nothing already sent is touched. Flows that email for it must be given another business first.
                    You can set it up again any time.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="coDeleteGo">Remove</button>
                </div>
            </div>
        </div>
    </div>

    <!-- ============ DNS & DMARC (per mailbox) ============ -->
    <div class="modal fade" id="senderDnsModal" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-shield-quarter me-2"></i>DNS &amp; DMARC for <span id="sdDomain"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="sdLoading" class="text-center py-5">
                        <i class="bx bx-loader-alt bx-spin text-secondary" style="font-size: 2rem;"></i>
                        <p class="text-secondary mt-2 mb-0">Loading...</p>
                    </div>
                    <div id="sdBody" class="d-none">
                        <p class="text-dark mb-1" id="sdFor"></p>
                        <p class="text-secondary small mb-3" id="sdShared"></p>

                        <!-- what is there now -->
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                            <div class="form-section-title border-0 mb-0 pb-0"><i class="bx bx-search-alt"></i>What is there now</div>
                            <div class="d-flex align-items-center gap-2">
                                <small class="text-secondary" id="sdCheckedAt"></small>
                                <button type="button" class="btn btn-sm btn-primary" id="sdCheck"><i class="bx bx-refresh me-1"></i>Check now</button>
                            </div>
                        </div>
                        <div class="sd-checks mb-2" id="sdChecks"></div>
                        <div id="sdStage" class="mb-3"></div>

                        <div class="row g-4">
                            <!-- settings -->
                            <div class="col-lg-5">
                                <div class="form-section-title"><i class="bx bx-slider-alt"></i>Your settings</div>
                                <div class="row g-2 mb-2">
                                    <div class="col-sm-6">
                                        <label for="sdProvider" class="form-label text-dark small mb-1">Email is with</label>
                                        <select class="form-select form-select-sm" id="sdProvider"></select>
                                    </div>
                                    <div class="col-sm-6">
                                        <label for="sdHost" class="form-label text-dark small mb-1">DNS is kept at</label>
                                        <select class="form-select form-select-sm" id="sdHost"></select>
                                    </div>
                                </div>
                                <small class="text-body-secondary d-block mb-2">Guessed from the domain's mail servers and name servers. Change them if they are wrong.</small>
                                <div class="mb-3">
                                    <label for="sdSelector" class="form-label text-dark small mb-1">DKIM selector <span class="text-secondary">(optional)</span></label>
                                    <input type="text" class="form-control form-control-sm" id="sdSelector" maxlength="63">
                                    <small class="text-body-secondary" id="sdSelectorHint"></small>
                                </div>

                                <label class="form-label text-dark small mb-1">DMARC policy</label>
                                <div class="row g-2 mb-2" id="sdPolicies"></div>
                                <div class="row g-2 mb-2">
                                    <div class="col-sm-5" id="sdPctWrap">
                                        <label for="sdPct" class="form-label text-dark small mb-1">For how much failing email</label>
                                        <select class="form-select form-select-sm" id="sdPct"></select>
                                    </div>
                                    <div class="col">
                                        <label for="sdReport" class="form-label text-dark small mb-1">Send the daily reports to</label>
                                        <input type="email" class="form-control form-control-sm" id="sdReport" maxlength="190" placeholder="dmarc@yourdomain.com">
                                    </div>
                                </div>
                                <div id="sdReportNote" class="mb-2"></div>
                                <button type="button" class="btn btn-sm btn-success" id="sdSave"><i class="bx bx-save me-1"></i>Save</button>
                            </div>

                            <!-- records + steps -->
                            <div class="col-lg-7">
                                <div class="form-section-title"><i class="bx bx-list-check"></i>Records to add or change</div>
                                <div class="table-responsive">
                                    <table class="table table-sm sd-records mb-2">
                                        <thead><tr><th class="text-dark">Record</th><th class="text-dark">Type</th><th class="text-dark">Name</th><th class="text-dark">Value</th></tr></thead>
                                        <tbody id="sdRecords"></tbody>
                                    </table>
                                </div>

                                <div class="form-section-title mt-3"><i class="bx bx-world"></i>Adding a record at <span id="sdHostName"></span></div>
                                <ol class="sd-steps text-dark mb-3" id="sdHostSteps"></ol>

                                <div class="form-section-title"><i class="bx bx-key"></i>DKIM at <span id="sdProviderName"></span></div>
                                <div id="sdDkimNow" class="mb-2"></div>
                                <ol class="sd-steps text-dark mb-3" id="sdDkimSteps"></ol>

                                <div class="mailbox-note text-dark">
                                    <strong>The order to go in:</strong> SPF and DKIM first, then DMARC on "Monitor only".
                                    After a week or two of clean reports, "Quarantine" at 25%, then 100%, then "Reject".
                                    Changes in DNS can take a few minutes to a few hours to show; press "Check now" after.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>

<script>
$(document).ready(function () {

    toastr.options = {
        closeButton: true,
        progressBar: true,
        positionClass: "toast-top-right",
        timeOut: 3000,
        escapeHtml: true
    };

    var CSRF_TOKEN = '{{ csrf_token() }}';
    var SAVE_URL = '{{ route('outreach.settings.save') }}';
    var HARD_CAP = {{ \App\Modules\OutreachEngine\Models\OutreachSetting::MAX_DAILY_SEND_CAP }};

    // Every value that reaches innerHTML goes through this first. Server messages carry
    // host names, mail errors and DNS records - all of them attacker-influencable text.
    function escapeHtml(value) {
        if (value === null || typeof value === 'undefined') return '';
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // ==================== TAB MEMORY ====================

    // The screen is long and the tests live on specific tabs, so a reload after a save
    // should land where the operator was, not back on the first tab.
    $('#settingsTabs button[data-tab-key]').on('shown.bs.tab', function () {
        try {
            localStorage.setItem('outreach-settings-tab', $(this).data('tab-key'));
        } catch (e) {
            // Private browsing blocks storage; the tab simply does not persist.
        }
    });

    (function restoreTab() {
        @if(!request()->filled('tab'))
            var saved = null;
            try {
                saved = localStorage.getItem('outreach-settings-tab');
            } catch (e) {
                saved = null;
            }
            if (saved) {
                var $target = $('#settingsTabs button[data-tab-key="' + saved.replace(/[^a-z]/g, '') + '"]');
                if ($target.length) {
                    new bootstrap.Tab($target[0]).show();
                }
            }
        @endif
    })();

    // ==================== MASTER SWITCH ====================

    $('#outreachEnabled').on('change', function () {
        var on = $(this).is(':checked');

        $('#masterSwitchCard').toggleClass('is-on', on);
        $('#masterSwitchBadge').html(on
            ? '<span class="badge bg-success">Outreach ON</span>'
            : '<span class="badge bg-warning text-dark">Outreach OFF</span>');

        if (on) {
            toastr.warning('Outreach will start sending on the next cron minute once you save.', 'Master switch ON');
        }
    });

    // ==================== TEST RESULT RENDERING ====================

    function renderResult($box, ok, message) {
        $box.html(
            '<div class="alert alert-' + (ok ? 'success' : 'danger') + ' d-flex align-items-start mb-0" role="alert">'
            + '<i class="bx ' + (ok ? 'bx-check-circle' : 'bx-error-circle') + ' me-2 mt-1"></i>'
            + '<div class="text-dark" style="font-size: 12.5px;">' + escapeHtml(message) + '</div>'
            + '</div>'
        );
    }

    function renderSpinner($box, label) {
        $box.html(
            '<div class="alert alert-light border d-flex align-items-center mb-0" role="alert">'
            + '<i class="bx bx-loader-alt bx-spin me-2"></i>'
            + '<span class="text-dark" style="font-size: 12.5px;">' + escapeHtml(label) + '</span>'
            + '</div>'
        );
    }

    function busy($btn, label) {
        $btn.data('original-html', $btn.html())
            .prop('disabled', true)
            .html('<i class="bx bx-loader-alt bx-spin me-1"></i> ' + escapeHtml(label));
    }

    function restore($btn) {
        var html = $btn.data('original-html');
        $btn.prop('disabled', false);
        if (html) $btn.html(html);
    }

    // Generic single-endpoint test button (Places, LLM, IMAP).
    $('.test-btn').on('click', function () {
        var $btn = $(this);
        var url = $btn.data('test-url');
        var $box = $($btn.data('result'));
        var payload = { _token: CSRF_TOKEN };

        if ($btn.data('payload') === 'places') {
            payload.keyword = $.trim($('#placesKeyword').val() || '');
        }

        // Send whatever is typed but not yet saved, so a key can be checked
        // before it is committed. Blank falls back to the stored value.
        if ($btn.data('payload') === 'verifier') {
            payload.reoonApiKey = $('#reoonApiKey').val() || '';
            payload.verifierMode = $('#verifierMode').val() || 'power';
        }

        busy($btn, 'Testing...');
        renderSpinner($box, 'Contacting the service...');

        $.ajax({
            url: url,
            type: 'POST',
            data: payload,
            success: function (response) {
                renderResult($box, !!response.success, response.message || 'No message was returned.');
            },
            error: function (xhr) {
                renderResult($box, false, (xhr.responseJSON && xhr.responseJSON.message)
                    ? xhr.responseJSON.message
                    : 'The test could not be completed.');
            },
            complete: function () {
                restore($btn);
            }
        });
    });

    // ==================== SMTP + DNS ====================

    function dnsBadge(status) {
        if (status === 'pass') return '<span class="badge bg-success">Pass</span>';
        if (status === 'warn') return '<span class="badge bg-warning text-dark">Warning</span>';
        return '<span class="badge bg-danger">Fail</span>';
    }

    // Fixed order, fixed labels: the four rows always render even when a check is missing
    // from the payload, so a silent gap can never read as "nothing wrong here".
    var DNS_ROWS = [
        { key: 'spf', label: 'SPF', hint: 'Who may send as your domain' },
        { key: 'dkim', label: 'DKIM', hint: 'Cryptographic signature on each message' },
        { key: 'dmarc', label: 'DMARC', hint: 'What receivers do when SPF or DKIM fails' },
        { key: 'mx', label: 'MX', hint: 'Where replies to you are delivered' }
    ];

    function renderDns($box, response) {
        var data = response.data || {};
        var checks = data.checks || {};
        var domain = data.domain || '';

        var html = ''
            + '<div class="alert alert-' + (response.success ? 'success' : 'danger') + ' d-flex align-items-start mb-2" role="alert">'
            + '<i class="bx ' + (response.success ? 'bx-check-shield' : 'bx-error-circle') + ' me-2 mt-1"></i>'
            + '<div class="text-dark" style="font-size: 12.5px;">' + escapeHtml(response.message || '') + '</div>'
            + '</div>';

        html += '<div class="table-responsive"><table class="table table-sm dns-table mb-0"><tbody>';

        for (var i = 0; i < DNS_ROWS.length; i++) {
            var row = DNS_ROWS[i];
            var check = checks[row.key] || {};
            var status = check.status || 'fail';
            var message = check.message || 'This record could not be checked.';
            var record = check.record || '';

            html += '<tr>'
                + '<td style="width: 78px;"><strong class="text-dark">' + escapeHtml(row.label) + '</strong>'
                + '<div class="text-secondary" style="font-size: 11px;">' + escapeHtml(row.hint) + '</div></td>'
                + '<td style="width: 82px;">' + dnsBadge(status) + '</td>'
                + '<td><div class="text-dark" style="font-size: 12.5px;">' + escapeHtml(message) + '</div>'
                + (record ? '<div class="dns-record mt-1">' + escapeHtml(record) + '</div>' : '')
                + '</td>'
                + '</tr>';
        }

        html += '</tbody></table></div>';

        if (domain) {
            html += '<small class="text-body-secondary d-block mt-1">Checked against <strong class="text-dark">'
                + escapeHtml(domain) + '</strong>'
                + (data.selector ? ' with DKIM selector <strong class="text-dark">' + escapeHtml(data.selector) + '</strong>' : '')
                + '.</small>';
        }

        $box.html(html);
    }

    $('#btnTestSmtpDns').on('click', function () {
        var $btn = $(this);
        var smtpUrl = $btn.data('smtp-url');
        var dnsUrl = $btn.data('dns-url');
        var $smtpBox = $('#smtpResult');
        var $dnsBox = $('#dnsResult');
        var testEmail = $.trim($('#smtpTestEmail').val() || '');

        busy($btn, 'Checking...');
        renderSpinner($smtpBox, testEmail ? 'Sending a test message...' : 'Connecting to the SMTP server...');
        renderSpinner($dnsBox, 'Waiting for the SMTP result...');

        $.ajax({
            url: smtpUrl,
            type: 'POST',
            data: { _token: CSRF_TOKEN, testEmail: testEmail },
            success: function (response) {
                renderResult($smtpBox, !!response.success, response.message || 'No message was returned.');
            },
            error: function (xhr) {
                renderResult($smtpBox, false, (xhr.responseJSON && xhr.responseJSON.message)
                    ? xhr.responseJSON.message
                    : 'The SMTP test could not be completed.');
            },
            complete: function () {
                // The DNS check runs regardless of the SMTP outcome: a refused login and a
                // missing SPF record are separate problems, and the operator wants both.
                renderSpinner($dnsBox, 'Reading DNS records...');

                $.ajax({
                    url: dnsUrl,
                    type: 'POST',
                    data: {
                        _token: CSRF_TOKEN,
                        smtpFromEmail: $.trim($('#smtpFromEmail').val() || ''),
                        dkimSelector: $.trim($('#dkimSelector').val() || '')
                    },
                    success: function (response) {
                        renderDns($dnsBox, response);
                    },
                    error: function (xhr) {
                        renderResult($dnsBox, false, (xhr.responseJSON && xhr.responseJSON.message)
                            ? xhr.responseJSON.message
                            : 'The DNS check could not be completed.');
                    },
                    complete: function () {
                        restore($btn);
                    }
                });
            }
        });
    });

    // ==================== DAILY CAP ====================

    function clampCap(value) {
        var n = parseInt(value, 10);
        if (isNaN(n)) n = 1;
        return Math.max(1, Math.min(n, HARD_CAP));
    }

    function paintCap(value) {
        var cap = clampCap(value);
        var percent = Math.round((cap / HARD_CAP) * 100);

        $('#capMeter').removeClass('is-hot is-max')
            .addClass(cap > 40 ? 'is-max' : (cap > 25 ? 'is-hot' : ''))
            .find('span').css('width', percent + '%');

        var advice;
        if (cap <= 10) {
            advice = '<div class="text-dark" style="font-size: 12.5px;"><i class="bx bx-check-circle text-success me-1"></i>'
                + escapeHtml(cap + ' a day is a safe volume, and the right place for a domain that has not sent cold email before.')
                + '</div>';
        } else if (cap <= 25) {
            advice = '<div class="text-dark" style="font-size: 12.5px;"><i class="bx bx-check-circle text-success me-1"></i>'
                + escapeHtml(cap + ' a day is comfortable for a domain with a few weeks of clean sending behind it.')
                + '</div>';
        } else if (cap <= 40) {
            advice = '<div class="text-dark" style="font-size: 12.5px;"><i class="bx bx-error-circle text-warning me-1"></i>'
                + escapeHtml(cap + ' a day only belongs on a warmed domain with a reply rate you are already happy with.')
                + '</div>';
        } else {
            advice = '<div class="text-dark" style="font-size: 12.5px;"><i class="bx bx-error text-danger me-1"></i>'
                + escapeHtml(cap + ' a day is at the ceiling. ' + HARD_CAP + ' is the hard maximum and the form will not accept more.')
                + '</div>';
        }

        $('#capAdvice').html(advice);
        $('#warmupPlainCap').text(cap);
    }

    $('#dailySendCap').on('input change', function () {
        var cap = clampCap($(this).val());
        $(this).val(cap);
        $('#dailySendCapRange').val(cap);
        paintCap(cap);
        paintWarmup();
    });

    $('#dailySendCapRange').on('input change', function () {
        var cap = clampCap($(this).val());
        $('#dailySendCap').val(cap);
        paintCap(cap);
        paintWarmup();
    });

    // ==================== WARM-UP PREVIEW ====================

    function paintWarmup() {
        var cap = clampCap($('#dailySendCap').val());
        var start = Math.max(1, parseInt($('#warmupStartCap').val(), 10) || 1);
        var step = Math.max(0, parseInt($('#warmupIncrementPerDay').val(), 10) || 0);
        var enabled = $('#warmupEnabled').is(':checked');

        $('#warmupPlainStart').text(enabled ? start : cap);
        $('#warmupPlainIncrement').text(step);

        // Days until the ramp reaches the cap. With no increment it never gets there, and
        // saying so plainly is more useful than printing Infinity.
        var daysToCap;
        if (!enabled) {
            daysToCap = 0;
        } else if (start >= cap) {
            daysToCap = 1;
        } else if (step <= 0) {
            daysToCap = -1;
        } else {
            daysToCap = Math.ceil((cap - start) / step) + 1;
        }

        if (!enabled) {
            $('#warmupPlainDays').text('no');
        } else if (daysToCap < 0) {
            $('#warmupPlainDays').text('never - "added per day" is 0, so it stays at ' + start);
        } else {
            $('#warmupPlainDays').text(daysToCap);
        }

        var html = '';
        for (var day = 1; day <= 6; day++) {
            var allowed = enabled ? Math.min(cap, start + (step * (day - 1))) : cap;
            var label = day === 6 ? 'Day 6+' : 'Day ' + day;
            var atCap = allowed >= cap;

            html += '<div class="col-4 col-md-2">'
                + '<div class="warmup-day">'
                + '<div class="day-label text-secondary">' + escapeHtml(label) + '</div>'
                + '<div class="day-value ' + (atCap ? 'text-success' : 'text-dark') + '">' + escapeHtml(String(allowed)) + '</div>'
                + '</div></div>';
        }

        $('#warmupPreview').html(html);
    }

    $('#warmupStartCap, #warmupIncrementPerDay').on('input change', paintWarmup);
    $('#warmupEnabled').on('change', paintWarmup);

    paintCap($('#dailySendCap').val());
    paintWarmup();

    // ==================== COPY TO CLIPBOARD ====================

    $('.copy-btn').on('click', function () {
        var $btn = $(this);
        var $input = $($btn.data('copy-target'));
        var value = $input.val();

        function done() {
            var html = $btn.html();
            $btn.html('<i class="bx bx-check me-1"></i> Copied');
            toastr.success('Copied to the clipboard.', 'Copied');
            setTimeout(function () { $btn.html(html); }, 1600);
        }

        // navigator.clipboard needs a secure context, which plain-http XAMPP is not,
        // so the old select-and-execCommand path is a real fallback here, not a relic.
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(done).catch(function () {
                $input[0].select();
                document.execCommand('copy');
                done();
            });
            return;
        }

        $input[0].select();
        $input[0].setSelectionRange(0, 99999);
        try {
            document.execCommand('copy');
            done();
        } catch (e) {
            toastr.error('Select the text and copy it manually.', 'Could not copy');
        }
    });

    // ==================== SAVE ====================

    $('#outreachSettingsForm').on('submit', function (event) {
        event.preventDefault();

        var $btn = $('#saveSettingsBtn');
        var payload = $(this).serialize() + '&_token=' + encodeURIComponent(CSRF_TOKEN);

        busy($btn, 'Saving...');

        $.ajax({
            url: SAVE_URL,
            type: 'POST',
            data: payload,
            success: function (response) {
                if (!response.success) {
                    toastr.error(response.message || 'The settings could not be saved.', 'Not saved');
                    return;
                }

                toastr.success(response.message, 'Saved');

                var data = response.data || {};

                // Re-mask every secret from the fresh server values and clear the inputs, so
                // the form goes straight back to "blank means keep" for the next save.
                if (data.maskedKeys) {
                    $.each(data.maskedKeys, function (attribute, masked) {
                        var $field = $('#' + attribute);
                        if ($field.length) {
                            $field.val('').attr('placeholder', masked);
                            $field.closest('.mb-3').find('.secret-hint').text(masked);
                        }
                    });
                }

                if (typeof data.effectiveDailyCap !== 'undefined') {
                    $('#effectiveCapValue').text(data.effectiveDailyCap);
                }
                if (typeof data.sendDaysLabel !== 'undefined') {
                    $('#summaryDays').text(data.sendDaysLabel);
                }
                if (typeof data.sendWindowLabel !== 'undefined') {
                    $('#summaryWindow').text(data.sendWindowLabel);
                }
                $('#summaryCap').text(clampCap($('#dailySendCap').val()));

                // The webhook token only exists once the row has an id, so the box can appear
                // on the very first save. A reload is the honest way to render it.
                if (data.webhookUrl && !$('#webhookUrl').length) {
                    window.location.reload();
                }
            },
            error: function (xhr) {
                var message = (xhr.responseJSON && xhr.responseJSON.message)
                    ? xhr.responseJSON.message
                    : 'The settings could not be saved.';

                if (xhr.status === 422) {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Check the form',
                        text: message,
                        confirmButtonColor: '#556ee6'
                    });
                } else {
                    toastr.error(message, 'Error');
                }
            },
            complete: function () {
                restore($btn);
            }
        });
    });

    // ==================== COMPANIES ====================

    var CO_URLS = {
        data: '{{ route('outreach.companies.data') }}',
        save: '{{ route('outreach.companies.save') }}',
        destroy: '{{ route('outreach.companies.destroy') }}',
        applyTags: '{{ route('outreach.companies.applyTags') }}',
        testSmtp: '{{ route('outreach.companies.testSmtp') }}',
        testImap: '{{ route('outreach.companies.testImap') }}',
        batches: '{{ route('outreach.batches') }}',
        flows: '{{ route('outreach.aiflows') }}'
    };
    var CO_PRESETS = {
        google: { smtpHost: 'smtp.gmail.com', smtpPort: 587, smtpEnc: 'tls', imapHost: 'imap.gmail.com', imapPort: 993, imapEnc: 'ssl',
            hint: 'Google needs an app password (Google Account > Security > 2-Step Verification > App passwords), and IMAP on in Gmail settings.' },
        microsoft: { smtpHost: 'smtp.office365.com', smtpPort: 587, smtpEnc: 'tls', imapHost: 'outlook.office365.com', imapPort: 993, imapEnc: 'ssl',
            hint: 'Microsoft 365 needs "Authenticated SMTP" on for this mailbox (admin centre > Users > Mail).' },
        zoho: { smtpHost: 'smtp.zoho.com', smtpPort: 587, smtpEnc: 'tls', imapHost: 'imap.zoho.com', imapPort: 993, imapEnc: 'ssl',
            hint: 'Paid Zoho plans use smtppro.zoho.com and imappro.zoho.com. Turn IMAP on in Zoho Mail settings.' },
        hostinger: { smtpHost: 'smtp.hostinger.com', smtpPort: 465, smtpEnc: 'ssl', imapHost: 'imap.hostinger.com', imapPort: 993, imapEnc: 'ssl',
            hint: 'Use the full address as the username.' },
        privateemail: { smtpHost: 'mail.privateemail.com', smtpPort: 465, smtpEnc: 'ssl', imapHost: 'mail.privateemail.com', imapPort: 993, imapEnc: 'ssl',
            hint: 'Use the full address as the username.' }
    };
    var coList = [], coBiz = [], coBizByKey = {}, coById = {}, coTestTarget = null, coDeleteTarget = null;

    // A business's icon, or its first letter on its colour.
    function coLogo(item) {
        item = item || {};
        return '<span class="co-logo" style="--co:' + escapeHtml(item.color || '#556ee6') + ';">' +
            (item.icon ? '<img src="' + escapeHtml(item.icon) + '" alt="">' : escapeHtml(String(item.name || '?').charAt(0).toUpperCase())) +
            '</span>';
    }

    function coWebsiteLink(url) {
        if (!url) return '';
        var href = /^https?:\/\//i.test(url) ? url : 'https://' + url;
        return '<small><a class="text-secondary" href="' + escapeHtml(href) + '" target="_blank" rel="noopener noreferrer">' +
            escapeHtml(url.replace(/^https?:\/\//i, '')) + '</a></small>';
    }

    function coBadge(ok, tested, label) {
        if (tested === 'success') return '<span class="badge bg-success">' + label + ' tested</span>';
        if (tested === 'failed') return '<span class="badge bg-danger">' + label + ' failed</span>';
        return ok ? '<span class="badge bg-info text-white">' + label + ' set, not tested</span>'
            : '<span class="badge bg-warning text-dark">' + label + ' not set up</span>';
    }

    function coCard(c) {
        var own = c.mailboxMode === 'own';
        var mailbox = own
            ? '<i class="bx bx-envelope me-1"></i>Its own mailbox: <strong class="text-dark">' + escapeHtml(c.fromEmail || 'no address yet') + '</strong>'
            : '<i class="bx bx-envelope me-1"></i>Sends from the <strong class="text-dark">main mailbox</strong>';
        var pace = own
            ? 'Today up to <strong class="text-dark">' + c.capToday + '</strong> emails' +
              (c.warmupEnabled ? ' (slow start day ' + c.slowStartDay + ' of ' + c.slowStartFullDay + ', then ' + c.dailySendCap + ' a day)' : ' (limit ' + c.dailySendCap + ' a day)')
            : 'Shares the main mailbox\'s daily limit';
        var flows = (c.flows || []).length
            ? (c.flows || []).map(function (f) { return escapeHtml(f.name) + (f.on ? '' : ' (off)'); }).join(', ')
            : 'none yet: pick it in a flow\'s settings';
        var errors = '';
        if (own && c.smtpTestStatus === 'failed' && c.smtpTestError) errors += '<div class="text-danger co-line mt-1">Sending: ' + escapeHtml(c.smtpTestError) + '</div>';
        if (own && c.imapTestStatus === 'failed' && c.imapTestError) errors += '<div class="text-danger co-line mt-1">Reading: ' + escapeHtml(c.imapTestError) + '</div>';
        if (own && c.lastFetchError) errors += '<div class="text-danger co-line mt-1">Last reply check: ' + escapeHtml(c.lastFetchError) + '</div>';

        return '<div class="col-xl-6"><div class="company-card p-3 h-100" style="--co:' + escapeHtml(c.color) + ';">' +
            '<div class="d-flex align-items-start justify-content-between gap-2">' +
              '<div class="d-flex align-items-center gap-2">' + coLogo(c) +
                '<div><h5 class="mb-0 text-dark">' + escapeHtml(c.name) + '</h5>' + coWebsiteLink(c.website) + '</div></div>' +
              '<div class="d-flex flex-wrap gap-1 justify-content-end">' +
                (own ? coBadge(c.smtpReady, c.smtpTestStatus, 'Sending') + coBadge(c.imapReady, c.imapTestStatus, 'Reading') : '') +
              '</div>' +
            '</div>' +
            (c.businessKey ? '' : '<div class="alert alert-warning text-dark co-line py-1 px-2 mt-2 mb-0"><i class="bx bx-info-circle me-1"></i>' +
                'Typed in by hand before. Press Edit and pick which of our businesses it is.</div>') +
            '<div class="co-line text-secondary mt-2">' + mailbox + '</div>' +
            '<div class="co-line text-secondary mt-1"><i class="bx bx-trending-up me-1"></i>' + pace + '</div>' +
            '<div class="co-line text-secondary mt-1"><i class="bx bx-purchase-tag-alt me-1"></i>' + escapeHtml(c.tagRule) +
              ' &middot; <a href="' + CO_URLS.batches + '" class="text-primary">' + c.searches + ' ' + (c.searches === 1 ? 'search' : 'searches') + ' tagged</a></div>' +
            '<div class="co-line text-secondary mt-1"><i class="bx bx-git-branch me-1"></i>Flows: ' + flows + '</div>' +
            (c.dmarc ? '<div class="co-line text-secondary mt-1"><i class="bx bx-shield-quarter me-1"></i>' + escapeHtml(c.dmarc.domain) + ': ' +
                sdBadge(c.dmarc) + (own ? '' : ' <span class="text-secondary">(the main mailbox\'s domain)</span>') + '</div>' : '') +
            errors +
            '<div class="d-flex flex-wrap gap-1 mt-3">' +
              '<button type="button" class="btn btn-sm btn-primary co-edit" data-id="' + c.id + '"><i class="bx bx-edit me-1"></i>Edit</button>' +
              (own ? '<button type="button" class="btn btn-sm btn-outline-primary co-test-smtp" data-id="' + c.id + '"><i class="bx bx-paper-plane me-1"></i>Test sending</button>' +
                     '<button type="button" class="btn btn-sm btn-outline-primary co-test-imap" data-id="' + c.id + '"><i class="bx bx-download me-1"></i>Test reading</button>' : '') +
              ((own ? c.fromEmail : c.dmarc) ? '<button type="button" class="btn btn-sm btn-outline-primary sd-open" data-mailbox="c' + c.id + '"><i class="bx bx-shield-quarter me-1"></i>DNS &amp; DMARC</button>' : '') +
              (c.autoTag !== 'off' ? '<button type="button" class="btn btn-sm btn-outline-secondary co-apply" data-id="' + c.id + '"><i class="bx bx-purchase-tag-alt me-1"></i>Tag past searches</button>' : '') +
              '<button type="button" class="btn btn-sm btn-outline-danger co-delete ms-auto" data-id="' + c.id + '" title="Stop emailing for it"><i class="bx bx-trash"></i></button>' +
            '</div>' +
        '</div></div>';
    }

    function coRender() {
        var $cards = $('#companyCards').empty();
        coById = {};
        coBizByKey = {};
        coList.forEach(function (c) { coById[c.id] = c; });
        coBiz.forEach(function (b) { coBizByKey[b.key] = b; });

        if (!coList.length) {
            $cards.html('<div class="col-12"><div class="text-center py-4 border rounded">' +
                '<i class="bx bx-buildings text-secondary" style="font-size:2.5rem;"></i>' +
                '<p class="text-dark mt-2 mb-1">None of our businesses is set up yet.</p>' +
                '<small class="text-secondary">Set up the ones you email for below. Until then every flow sends from the main mailbox.</small>' +
                '</div></div>');
        } else {
            $cards.html(coList.map(coCard).join(''));
        }

        var todo = coBiz.filter(function (b) { return !b.companyId; });
        $('#companyToSetUp').toggleClass('d-none', !todo.length);
        $('#companyBizTiles').html(todo.map(function (b) {
            return '<div class="col-md-6 col-xl-4"><div class="co-biz">' + coLogo(b) +
                '<div class="co-biz-text"><strong class="text-dark">' + escapeHtml(b.name) + '</strong>' +
                (b.website ? '<small class="text-secondary">' + escapeHtml(b.website.replace(/^https?:\/\//i, '')) + '</small>' : '') + '</div>' +
                '<button type="button" class="btn btn-sm btn-primary co-setup" data-key="' + escapeHtml(b.key) + '"><i class="bx bx-plus me-1"></i>Set up</button>' +
                '</div></div>';
        }).join(''));
    }

    function coLoad() {
        $.get(CO_URLS.data).done(function (res) {
            if (!res || !res.success) { toastr.error((res && res.message) || 'The companies could not be loaded.'); return; }
            coList = res.data.companies || [];
            coBiz = res.data.businesses || [];
            coRender();
        }).fail(function () {
            $('#companyCards').html('<div class="col-12"><p class="text-danger">The companies could not be loaded.</p></div>');
        });
    }

    function coPace() {
        var cap = Math.max(1, Math.min(HARD_CAP, parseInt($('#coCap').val(), 10) || 1));
        var start = Math.max(1, parseInt($('#coWarmStart').val(), 10) || 1);
        var step = Math.max(0, parseInt($('#coWarmStep').val(), 10) || 0);

        if (!$('#coWarm').is(':checked')) {
            $('#coPaceText').html('Up to <strong class="text-dark">' + cap + '</strong> emails a day from the first day. A new address should start slow: turn the slow start on.');
            return;
        }

        var days = start >= cap ? 1 : (step > 0 ? 1 + Math.ceil((cap - start) / step) : null);
        $('#coPaceText').html('Day 1: <strong class="text-dark">' + Math.min(start, cap) + '</strong> emails, then ' +
            (step > 0 ? '+' + step + ' a day' : 'no more each day') +
            (days ? ', reaching <strong class="text-dark">' + cap + '</strong> a day on day ' + days : ', and it stays there') +
            '. Day 1 is the day its first email goes out. Emails go one at a time, at least a few minutes apart, only in the sending hours.');
    }

    function coModeToggle() {
        var own = $('input[name="mailboxMode"]:checked').val() !== 'main';
        $('#coOwnFields').toggleClass('d-none', !own);
        $('#coMainNote').toggleClass('d-none', own);
    }

    function coSameToggle() {
        $('.co-imap-login').toggleClass('d-none', $('#coImapSame').is(':checked'));
    }

    // c: a company that is set up; bizKey: the business to set up (c null).
    function coOpen(c, bizKey) {
        var key = c ? c.businessKey : bizKey;
        var biz = key ? coBizByKey[key] : null;
        var shown = biz || c || {};
        if (!c && !biz) return;

        var f = $('#companyForm')[0];
        f.reset();
        $('#coId').val(c ? c.id : '');

        var logo = $('#coModalLogo')[0];
        logo.style.setProperty('--co', shown.color || '#556ee6');
        logo.innerHTML = shown.icon ? '<img src="' + escapeHtml(shown.icon) + '" alt="">' : escapeHtml(String(shown.name || '?').charAt(0).toUpperCase());
        $('#companyModalTitle').text(c ? shown.name : 'Set up ' + shown.name);
        $('#coModalWebsite').text(String(shown.website || '').replace(/^https?:\/\//i, ''));

        // Only a company typed in by hand before (no business yet) is asked which business it is.
        var choices = coBiz.filter(function (b) { return !b.companyId || b.key === key || (c && b.companyId === c.id); });
        $('#coBusiness').html((biz ? '' : '<option value="">Choose...</option>') + choices.map(function (b) {
            return '<option value="' + escapeHtml(b.key) + '">' + escapeHtml(b.name) + '</option>';
        }).join('')).val(key || '');
        $('#coBusinessWrap').toggleClass('d-none', !!biz);

        var host = String(shown.website || '').replace(/^https?:\/\//i, '').replace(/^www\./i, '').replace(/[\/?#].*$/, '');
        var mail = 'hello@' + (host && !/\.laravel\.cloud$/i.test(host) ? host : 'yourdomain.com');
        $('#coFromName').attr('placeholder', 'Your name from ' + (shown.name || 'the business'));
        $('#coFromEmail, #coSmtpUser').attr('placeholder', mail);
        $('#coSignature').attr('placeholder', 'Your name\n' + (shown.name || ''));

        $('input[name="autoTag"][value="' + (c ? c.autoTag : 'words') + '"]').prop('checked', true);
        $('#coTagText').val(c ? c.autoTagWords : '');
        $('#coApplyPast').prop('checked', !c);
        $('input[name="mailboxMode"][value="' + (c ? c.mailboxMode : (biz.mailboxMode || 'own')) + '"]').prop('checked', true);
        $('#coFromName').val(c ? c.fromName : '');
        $('#coFromEmail').val(c ? c.fromEmail : '');
        $('#coPreset').val('');
        $('#coPresetHint').text('');
        $('#coSmtpHost').val(c ? c.smtpHost : '');
        $('#coSmtpPort').val(c && c.smtpPort ? c.smtpPort : '');
        $('#coSmtpEnc').val(c ? c.smtpEncryption : 'tls');
        $('#coSmtpUser').val(c ? c.smtpUsername : '');
        $('#coSmtpPass').val('').attr('placeholder', c && c.smtpPasswordSet ? 'Saved: leave blank to keep' : '');
        $('#coImapHost').val(c ? c.imapHost : '');
        $('#coImapPort').val(c && c.imapPort ? c.imapPort : '');
        $('#coImapEnc').val(c ? c.imapEncryption : 'ssl');
        $('#coImapUser').val(c ? c.imapUsername : '');
        $('#coImapPass').val('').attr('placeholder', c && c.imapPasswordSet ? 'Saved: leave blank to keep' : '');
        $('#coImapFolder').val(c ? c.imapFolder : 'INBOX');
        $('#coImapSame').prop('checked', !c || (c.imapUsername !== '' && c.imapUsername === c.smtpUsername));
        $('#coCap').val(c ? c.dailySendCap : 20);
        $('#coWarm').prop('checked', c ? c.warmupEnabled : true);
        $('#coWarmStart').val(c ? c.warmupStartCap : 5);
        $('#coWarmStep').val(c ? c.warmupIncrementPerDay : 1);
        $('#coWarmOn').val(c && c.warmupStartedOn ? c.warmupStartedOn : '');
        $('#coSignature').val(c ? c.signature : '');
        coModeToggle();
        coSameToggle();
        coPace();
        $('#companyModal').modal('show');
    }

    $('#companyBizTiles').on('click', '.co-setup', function () { coOpen(null, String($(this).data('key'))); });
    $('#companyCards').on('click', '.co-edit', function () { coOpen(coById[$(this).data('id')]); });
    $('input[name="mailboxMode"]').on('change', coModeToggle);
    $('#coImapSame').on('change', coSameToggle);
    $('#coCap, #coWarmStart, #coWarmStep').on('input', coPace);
    $('#coWarm').on('change', coPace);
    $('#coTagText').on('focus', function () { $('#coTagWords').prop('checked', true); });

    $('#coPreset').on('change', function () {
        var p = CO_PRESETS[$(this).val()];
        $('#coPresetHint').text(p ? p.hint : '');
        if (!p) return;
        $('#coSmtpHost').val(p.smtpHost); $('#coSmtpPort').val(p.smtpPort); $('#coSmtpEnc').val(p.smtpEnc);
        $('#coImapHost').val(p.imapHost); $('#coImapPort').val(p.imapPort); $('#coImapEnc').val(p.imapEnc);
        if (!$('#coSmtpUser').val() && $('#coFromEmail').val()) $('#coSmtpUser').val($('#coFromEmail').val());
    });

    $('#coFromEmail').on('change', function () {
        if (!$('#coSmtpUser').val()) $('#coSmtpUser').val($(this).val());
    });

    $('#companyForm').on('submit', function (e) {
        e.preventDefault();
        var $btn = $('#companySaveBtn').prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Saving...');

        $.ajax({
            url: CO_URLS.save, type: 'POST',
            data: $(this).serialize() + '&_token=' + encodeURIComponent(CSRF_TOKEN) +
                  ($('#coWarm').is(':checked') ? '' : '&warmupEnabled=0'),
            success: function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'The company could not be saved.'); return; }
                $('#companyModal').modal('hide');
                toastr.success(res.message, 'Saved');
                coLoad();
            },
            error: function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The company could not be saved.', 'Check the form');
            },
            complete: function () { $btn.prop('disabled', false).html('<i class="bx bx-save me-1"></i>Save'); }
        });
    });

    function coShowResult($el, res) {
        $el.html('<div class="alert ' + (res && res.success ? 'alert-success' : 'alert-danger') + ' mb-0 text-dark">' +
            '<i class="bx ' + (res && res.success ? 'bx-check-circle' : 'bx-error-circle') + ' me-1"></i>' +
            escapeHtml((res && res.message) || 'The test could not run.') + '</div>');
    }

    $('#companyCards').on('click', '.co-test-smtp', function () {
        coTestTarget = coById[$(this).data('id')];
        $('#coTestName').text(coTestTarget ? coTestTarget.name : '');
        $('#coTestEmail').val('');
        $('#coTestResult').empty();
        $('#companyTestModal').modal('show');
    });

    $('#coTestGo').on('click', function () {
        if (!coTestTarget) return;
        var $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Testing...');
        $.post(CO_URLS.testSmtp, { _token: CSRF_TOKEN, id: coTestTarget.id, testEmail: $('#coTestEmail').val() })
            .done(function (res) { coShowResult($('#coTestResult'), res); coLoad(); })
            .fail(function (xhr) { coShowResult($('#coTestResult'), xhr.responseJSON); })
            .always(function () { $btn.prop('disabled', false).html('<i class="bx bx-paper-plane me-1"></i>Test'); });
    });

    $('#companyCards').on('click', '.co-test-imap', function () {
        var $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Signing in...');
        $.post(CO_URLS.testImap, { _token: CSRF_TOKEN, id: $(this).data('id') })
            .done(function (res) { toastr[res && res.success ? 'success' : 'error']((res && res.message) || 'The test could not run.'); coLoad(); })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The test could not run.'); })
            .always(function () { $btn.prop('disabled', false).html('<i class="bx bx-download me-1"></i>Test reading'); });
    });

    $('#companyCards').on('click', '.co-apply', function () {
        var $btn = $(this).prop('disabled', true);
        $.post(CO_URLS.applyTags, { _token: CSRF_TOKEN, id: $(this).data('id') })
            .done(function (res) { toastr[res && res.success ? 'success' : 'warning']((res && res.message) || 'Done.'); coLoad(); })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The searches could not be tagged.'); })
            .always(function () { $btn.prop('disabled', false); });
    });

    $('#companyCards').on('click', '.co-delete', function () {
        coDeleteTarget = coById[$(this).data('id')];
        $('#coDeleteName').text(coDeleteTarget ? coDeleteTarget.name : '');
        $('#companyDeleteModal').modal('show');
    });

    $('#coDeleteGo').on('click', function () {
        if (!coDeleteTarget) return;
        var $btn = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Removing...');
        $.post(CO_URLS.destroy, { _token: CSRF_TOKEN, id: coDeleteTarget.id })
            .done(function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not remove it.'); return; }
                $('#companyDeleteModal').modal('hide');
                toastr.success(res.message);
                coLoad();
            })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not remove it.'); })
            .always(function () { $btn.prop('disabled', false).html('Remove'); coDeleteTarget = null; });
    });

    // ==================== DNS & DMARC (per mailbox) ====================

    var SD_URLS = {
        show: '{{ route('outreach.senderDns') }}',
        save: '{{ route('outreach.senderDns.save') }}',
        check: '{{ route('outreach.senderDns.check') }}'
    };
    var sdMailbox = null, sdData = null;

    function sdBadge(s) {
        var cls = { success: 'bg-success', warning: 'bg-warning text-dark', danger: 'bg-danger', secondary: 'bg-light text-dark border' }[s.tone] || 'bg-light text-dark border';
        return '<span class="badge ' + cls + '">' + escapeHtml(s.label) + '</span>';
    }

    var SD_STATE = {
        ok: '<span class="badge bg-success">Already there</span>',
        add: '<span class="badge bg-warning text-dark">Add</span>',
        change: '<span class="badge bg-warning text-dark">Change</span>',
        fix: '<span class="badge bg-danger">Fix</span>'
    };
    var SD_ICON = { pass: 'bx-check-circle text-success', warn: 'bx-error text-warning', fail: 'bx-x-circle text-danger' };

    function sdOptions($sel, map, picked) {
        $sel.html(Object.keys(map).map(function (k) {
            return '<option value="' + escapeHtml(k) + '"' + (k === picked ? ' selected' : '') + '>' + escapeHtml(map[k]) + '</option>';
        }).join(''));
    }

    function sdPolicyPicked() { return $('input[name="sdPolicy"]:checked').val() || 'none'; }

    function sdRender(d) {
        sdData = d;
        var s = d.settings;
        $('#sdDomain').text(d.domain);
        $('#sdFor').html('For <strong class="text-dark">' + escapeHtml(d.mailboxLabel) + '</strong>. The records are for the whole domain <strong class="text-dark">' + escapeHtml(d.domain) + '</strong>.');
        $('#sdShared').text((d.sharedWith || []).length ? 'They cover these mailboxes too: ' + d.sharedWith.join(', ') + '.' : '');
        $('#sdCheckedAt').text(d.checkedAt ? 'Last checked ' + d.checkedAt : 'Not checked yet');

        // what is there now
        var names = { spf: 'SPF', dkim: 'DKIM', dmarc: 'DMARC', mx: 'MX (replies)' };
        $('#sdChecks').html(Object.keys(names).map(function (k) {
            var c = d.check[k];
            if (!c) return '<div class="sd-check"><strong class="text-dark">' + names[k] + '</strong><div class="text-secondary">Not checked yet</div></div>';
            return '<div class="sd-check is-' + escapeHtml(c.status) + '"><strong class="text-dark"><i class="bx ' + (SD_ICON[c.status] || '') + ' me-1"></i>' + names[k] +
                (k === 'dkim' && c.selector ? ' <span class="text-secondary fw-normal">(' + escapeHtml(c.selector) + ')</span>' : '') + '</strong>' +
                '<div class="text-dark mt-1">' + escapeHtml(c.message) + '</div>' +
                (c.record ? '<div class="sd-value mt-1">' + escapeHtml(c.record) + '</div>' : '') + '</div>';
        }).join(''));
        $('#sdStage').html(
            '<div class="alert alert-info text-dark py-2 px-3 mb-' + (d.stage.caution ? '2' : '0') + '" style="font-size:12.5px;"><i class="bx bx-navigation me-1"></i><strong>Next:</strong> ' + escapeHtml(d.stage.now) + '</div>' +
            (d.stage.caution ? '<div class="alert alert-warning text-dark py-2 px-3 mb-0" style="font-size:12.5px;"><i class="bx bx-error me-1"></i>' + escapeHtml(d.stage.caution) + '</div>' : ''));

        // settings
        sdOptions($('#sdProvider'), d.providers, s.mailProvider);
        sdOptions($('#sdHost'), d.hosts, s.dnsHost);
        $('#sdSelector').val(s.dkimSelector).attr('placeholder', (d.dkimSelectors || []).join(', '));
        $('#sdSelectorHint').text(s.dkimSelector ? 'DKIM is looked for under this name only.' : 'Blank: looked for under ' + (d.dkimSelectors || []).join(', ') + '.');
        $('#sdPolicies').html(d.rollout.map(function (r) {
            return '<div class="col-md-4"><label class="sd-policy' + (r.policy === s.dmarcPolicy ? ' is-picked' : '') + '">' +
                '<input type="radio" class="form-check-input me-1" name="sdPolicy" value="' + escapeHtml(r.policy) + '"' + (r.policy === s.dmarcPolicy ? ' checked' : '') + '>' +
                '<strong class="text-dark small">' + escapeHtml(r.name) + '</strong><small class="text-secondary mt-1">' + escapeHtml(r.text) + '</small></label></div>';
        }).join(''));
        $('#sdPct').html(d.percents.map(function (p) {
            return '<option value="' + p + '"' + (p === s.dmarcPct ? ' selected' : '') + '>' + p + '%' + (p === 100 ? ' (all of it)' : '') + '</option>';
        }).join(''));
        $('#sdPctWrap').toggleClass('d-none', s.dmarcPolicy === 'none');
        $('#sdReport').val(s.dmarcReportEmail);
        $('#sdReportNote').html(d.reportNote ? '<small class="text-dark d-block mailbox-note">' + escapeHtml(d.reportNote) + '</small>' : '');

        // records + steps
        $('#sdRecords').html(d.records.map(function (r, i) {
            return '<tr><td class="text-dark"><strong>' + escapeHtml(r.what) + '</strong><div class="mt-1">' + (SD_STATE[r.state] || '') + '</div></td>' +
                '<td class="text-dark">' + escapeHtml(r.type) + '</td>' +
                '<td class="text-nowrap"><span class="sd-value d-inline-block">' + escapeHtml(r.name) + '</span>' +
                    ' <button type="button" class="btn btn-sm btn-link p-0 sd-copy" data-copy="' + escapeHtml(r.name) + '" title="Copy the name"><i class="bx bx-copy"></i></button></td>' +
                '<td><div class="d-flex gap-1 align-items-start"><div class="sd-value flex-grow-1">' + escapeHtml(r.value) + '</div>' +
                    '<button type="button" class="btn btn-sm btn-outline-primary sd-copy" data-copy="' + escapeHtml(r.value) + '" title="Copy the value"><i class="bx bx-copy"></i></button></div>' +
                    '<small class="d-block mt-1 ' + (r.state === 'ok' ? 'text-secondary' : 'text-dark') + '">' + escapeHtml(r.note) + '</small></td></tr>';
        }).join(''));
        $('#sdHostName').text(d.hosts[s.dnsHost] || '');
        $('#sdHostSteps').html(d.hostSteps.map(function (t) { return '<li>' + escapeHtml(t) + '</li>'; }).join(''));
        $('#sdProviderName').text(d.providers[s.mailProvider] || '');
        var dk = d.check.dkim;
        $('#sdDkimNow').html(dk && dk.status === 'pass'
            ? '<small class="text-success"><i class="bx bx-check-circle me-1"></i>DKIM is on (selector "' + escapeHtml(dk.selector || '') + '"). Nothing to do here.</small>'
            : '<small class="text-dark">' + (dk ? 'Not found yet. ' : '') + 'Your mail provider makes the DKIM record; it cannot be written here:</small>');
        $('#sdDkimSteps').toggleClass('d-none', !!(dk && dk.status === 'pass'))
            .html(d.dkimSteps.map(function (t) { return '<li>' + escapeHtml(t) + '</li>'; }).join(''));

        $('#sdLoading').addClass('d-none');
        $('#sdBody').removeClass('d-none');
    }

    $(document).on('click', '.sd-open', function () {
        sdMailbox = String($(this).attr('data-mailbox') || 'main');
        $('#sdDomain').text('');
        $('#sdBody').addClass('d-none');
        $('#sdLoading').removeClass('d-none');
        $('#senderDnsModal').modal('show');
        $.get(SD_URLS.show, { mailbox: sdMailbox })
            .done(function (res) {
                if (!res || !res.success) { $('#senderDnsModal').modal('hide'); toastr.error((res && res.message) || 'Could not load it.'); return; }
                sdRender(res.data);
                // never read yet: read it now
                if (!res.data.checkedAt) $('#sdCheck').trigger('click');
            })
            .fail(function (xhr) {
                $('#senderDnsModal').modal('hide');
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not load it.');
            });
    });

    $('#senderDnsModal').on('change', 'input[name="sdPolicy"]', function () {
        $('#sdPolicies .sd-policy').removeClass('is-picked');
        $(this).closest('.sd-policy').addClass('is-picked');
        $('#sdPctWrap').toggleClass('d-none', sdPolicyPicked() === 'none');
    });

    $('#sdCheck').on('click', function () {
        if (!sdMailbox) return;
        var $btn = $(this);
        busy($btn, 'Reading...');
        $.post(SD_URLS.check, { _token: CSRF_TOKEN, mailbox: sdMailbox })
            .done(function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'The check could not run.'); return; }
                sdRender(res.data);
                if (res.message) toastr.info(res.message);
                coLoad();
            })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The check could not run.'); })
            .always(function () { restore($btn); });
    });

    $('#sdSave').on('click', function () {
        if (!sdMailbox) return;
        var $btn = $(this);
        busy($btn, 'Saving...');
        $.post(SD_URLS.save, {
            _token: CSRF_TOKEN, mailbox: sdMailbox,
            mailProvider: $('#sdProvider').val(), dnsHost: $('#sdHost').val(), dkimSelector: $.trim($('#sdSelector').val() || ''),
            dmarcPolicy: sdPolicyPicked(), dmarcPct: $('#sdPct').val(), dmarcReportEmail: $.trim($('#sdReport').val() || '')
        })
            .done(function (res) {
                if (!res || !res.success) { toastr.error((res && res.message) || 'Could not save it.'); return; }
                sdRender(res.data);
                toastr.success(res.message || 'Saved.');
                coLoad();
            })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not save it.'); })
            .always(function () { restore($btn); });
    });

    $('#senderDnsModal').on('click', '.sd-copy', function () {
        var text = String($(this).attr('data-copy') || '');
        var done = function () { toastr.success('Copied.'); };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, function () { toastr.error('Could not copy. Select the text and copy it.'); });
        } else {
            var $t = $('<textarea class="position-fixed" style="top:-1000px;">').val(text).appendTo('body');
            $t[0].select();
            try { document.execCommand('copy'); done(); } catch (e) { toastr.error('Could not copy. Select the text and copy it.'); }
            $t.remove();
        }
    });

    // The settings save bar is for the other tabs; companies save from their own form.
    function saveBarForTab(key) { $('.save-bar').toggleClass('d-none', key === 'companies'); }
    $('#settingsTabs button[data-tab-key]').on('shown.bs.tab', function () { saveBarForTab($(this).data('tab-key')); });
    saveBarForTab($('#settingsTabs .nav-link.active').data('tab-key'));

    coLoad();
});
</script>
@endsection
