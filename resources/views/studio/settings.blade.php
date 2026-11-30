@extends('layouts.master')

@section('title') Settings · Studio @endsection

@section('css')
@include('studio._styles', ['fonts' => true])
@endsection

@php
    $connectApps = [
        'meta' => ['Facebook + Instagram', 'bxl-meta', '#1877f2'],
        'google' => ['YouTube', 'bxl-youtube', '#ff0000'],
        'tiktok' => ['TikTok', 'bxl-tiktok', '#111111'],
        'linkedin' => ['LinkedIn', 'bxl-linkedin-square', '#0a66c2'],
        'x' => ['X', 'bx-hash', '#000000'],
    ];
    $steps = [
        'meta' => [
            'At <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">developers.facebook.com/apps</a>, create an app (type <b>Business</b>), and add the use cases to manage a Page\'s content and to publish to Instagram.',
            'Under <b>Facebook Login &gt; Settings</b>, add the redirect address below to <b>Valid OAuth Redirect URIs</b>.',
            'The app needs these permissions: <code>pages_show_list</code>, <code>pages_read_engagement</code>, <code>pages_manage_posts</code>, <code>instagram_basic</code>, <code>instagram_content_publish</code>, <code>business_management</code>.',
            'Each Instagram account must be a <b>professional</b> (Business or Creator) account linked to its Facebook Page.',
            'While the app is in Development mode only people with a role on the app can connect. For anyone else, request Advanced Access in App Review.',
            'Copy the <b>App ID</b> and <b>App Secret</b> (App settings &gt; Basic) here.',
        ],
        'google' => [
            'At <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">console.cloud.google.com</a>, make a project and enable <b>YouTube Data API v3</b>.',
            'On the <b>OAuth consent screen</b> (External), add the scopes <code>youtube.upload</code> and <code>youtube.readonly</code>. While it is "Testing", add yourself as a test user; a Testing app\'s sign-in lasts only 7 days, so publish the consent screen to stay connected.',
            '<b>Credentials &gt; Create OAuth client ID &gt; Web application</b>, with the redirect address below under <b>Authorized redirect URIs</b>.',
            'Copy the <b>Client ID</b> and <b>Client Secret</b> here. YouTube allows 100 uploads a day per project.',
        ],
        'tiktok' => [
            'At <a href="https://developers.tiktok.com/apps" target="_blank" rel="noopener">developers.tiktok.com</a>, connect an app and add <b>Login Kit</b> and the <b>Content Posting API</b> (turn on <b>Direct Post</b>).',
            'Scopes: <code>user.info.basic</code>, <code>video.publish</code>, <code>video.upload</code>. Add the redirect address below under Login Kit (Web).',
            'Submit the app for review. Until TikTok audits it, videos can only be posted as <b>Only me</b>, to a private account, by up to 5 people a day.',
            'Copy the <b>Client Key</b> and <b>Client Secret</b> here.',
        ],
        'linkedin' => [
            'At <a href="https://www.linkedin.com/developers/apps" target="_blank" rel="noopener">linkedin.com/developers/apps</a>, create an app (it asks for one of your LinkedIn Pages). The LinkedIn module\'s app can be reused.',
            'Add the products <b>Share on LinkedIn</b> and <b>Sign In with LinkedIn using OpenID Connect</b>.',
            'Under <b>Auth</b>, add the redirect address below to <b>Authorized redirect URLs</b>.',
            'Copy the <b>Client ID</b> and <b>Client Secret</b> here. Posts go out on the profile that signs in; the sign-in lasts 60 days.',
        ],
        'x' => [
            'At <a href="https://developer.x.com/en/portal/dashboard" target="_blank" rel="noopener">developer.x.com</a>, make a Project and an App.',
            'In <b>User authentication settings</b>: OAuth 2.0, type <b>Web App</b>, permissions <b>Read and write</b>, callback address below.',
            'Copy the <b>OAuth 2.0 Client ID</b> and <b>Client Secret</b> here.',
            'X charges per post (pay-per-use credits, about $0.015 a post). Buy credits in the developer portal first.',
        ],
    ];
    $pageData = ['themes' => $themeData, 'routes' => ['save' => route('studio-settings.save'), 'brand' => route('studio-settings.brand'), 'theme' => route('studio-settings.theme'), 'account' => route('studio-settings.account')]];
    $brandRows = $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'website' => $b->website, 'themeId' => $b->themeId, 'description' => $b->description, 'defaultHashtags' => $b->defaultHashtags])->keyBy('id');
@endphp

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div id="studio">
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @if ($pick)
            <div class="card border-primary" id="pick">
                <div class="card-body">
                    <h5 class="card-title text-dark"><i class="bx bxl-meta me-1"></i>Which of these belong to {{ $pick['brandName'] }}?</h5>
                    <p class="text-secondary small">Facebook gave the Pages (and their Instagram accounts) you manage. Tick the ones that post for {{ $pick['brandName'] }}.</p>
                    <form method="POST" action="{{ route('studio-oauth.pick') }}">
                        @csrf
                        <div class="row g-2">
                            @foreach ($pick['candidates'] as $i => $c)
                                <div class="col-md-6">
                                    <label class="st-acc mb-0" style="cursor:pointer">
                                        <input type="checkbox" class="form-check-input mt-0" name="picks[]" value="{{ $i }}">
                                        <span class="ic" style="background: {{ config('studio.platforms.' . $c['platform'] . '.color') }}"><i class="bx {{ config('studio.platforms.' . $c['platform'] . '.icon') }}"></i></span>
                                        @if (! empty($c['avatarUrl']))<img class="ava" src="{{ $c['avatarUrl'] }}" alt="" referrerpolicy="no-referrer">@endif
                                        <span class="who"><b>{{ $c['name'] ?? $c['username'] ?? $c['externalId'] }}</b><small>{{ config('studio.platforms.' . $c['platform'] . '.label') }}@if (! empty($c['username'])) · {{ '@' . ltrim($c['username'], '@') }}@endif @if (! empty($c['meta']['pageName'])) · through {{ $c['meta']['pageName'] }}@endif</small></span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-3 d-flex gap-2">
                            <button type="submit" class="btn btn-primary"><i class="bx bx-link me-1"></i>Connect the ticked ones</button>
                            <button type="submit" name="cancel" value="1" class="btn btn-light">Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        {{-- Companies and their accounts --}}
        <div class="st-bar">
            <h4 class="text-dark mb-0">Companies &amp; social accounts</h4>
            <button type="button" class="btn btn-sm btn-primary push" data-brand-edit=""><i class="bx bx-plus me-1"></i>Add a company</button>
        </div>
        <div class="row">
            @foreach ($brands as $b)
                <div class="col-xl-4 col-lg-6">
                    <div class="card">
                        <div class="card-body">
                            <div class="st-brand mb-3">
                                <div class="st-logo" style="background: {{ optional($b->theme)->colors['primary'] ?? '#556ee6' }}">@if ($b->logoUrl())<img src="{{ $b->logoUrl() }}" alt="">@else{{ $b->initials() }}@endif</div>
                                <div class="flex-fill" style="min-width:0">
                                    <b class="text-dark d-block">{{ $b->name }}</b>
                                    <small class="text-secondary">{{ $b->website ?: 'No website' }} · theme {{ optional($b->theme)->name ?: 'none' }}</small>
                                </div>
                                <button type="button" class="btn btn-sm btn-light" data-brand-edit="{{ $b->id }}" title="Edit"><i class="bx bx-edit"></i></button>
                            </div>
                            @forelse ($b->accounts as $a)
                                @php $info = $a->platformInfo(); $days = $a->daysLeft(); @endphp
                                <div class="st-acc">
                                    <span class="ic" style="background: {{ $info['color'] ?? '#777' }}"><i class="bx {{ $info['icon'] ?? 'bx-globe' }}"></i></span>
                                    <span class="who">
                                        <b>{{ $a->displayName() }}</b>
                                        <small>
                                            {{ $info['label'] ?? $a->platform }}
                                            @if ($a->status !== 'connected') · <span class="text-danger">needs reconnecting</span>
                                            @elseif ($days !== null && $days <= 10) · <span class="text-warning">sign-in ends in {{ max(0, $days) }} day(s)</span>
                                            @else · <span class="text-success">connected</span>@endif
                                        </small>
                                        @if ($a->lastError)<small class="d-block text-danger" title="{{ $a->lastError }}">{{ \Illuminate\Support\Str::limit($a->lastError, 90) }}</small>@endif
                                    </span>
                                    @if ($a->profileUrl)<a class="btn btn-sm btn-light" href="{{ $a->profileUrl }}" target="_blank" rel="noopener" title="Open"><i class="bx bx-link-external"></i></a>@endif
                                    <button type="button" class="btn btn-sm btn-light text-danger" data-disconnect="{{ $a->id }}" data-name="{{ $info['label'] ?? '' }} {{ $a->displayName() }}" title="Disconnect"><i class="bx bx-unlink"></i></button>
                                </div>
                            @empty
                                <p class="text-secondary small">No accounts connected yet.</p>
                            @endforelse
                            <div class="st-sub mt-3 mb-1">Connect</div>
                            <div class="st-connect">
                                @foreach ($connectApps as $app => [$label, $icon, $color])
                                    <a class="btn btn-sm {{ $apps[$app]['configured'] ? 'btn-outline-primary' : 'btn-outline-secondary' }}" href="{{ route('studio-oauth.start', ['app' => $app, 'brand' => $b->id]) }}"
                                       title="{{ $apps[$app]['configured'] ? 'Sign in with ' . $label : 'Set up the ' . $apps[$app]['label'] . ' app below first' }}"><i class="bx {{ $icon }}"></i>{{ $label }}</a>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="row">
            {{-- Platform apps --}}
            <div class="col-xl-7" id="apps">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1"><i class="bx bx-code-block me-1"></i>Platform apps</h5>
                        <p class="text-secondary small">Each platform needs one developer app of yours; it signs in every company's accounts. Use this redirect (callback) address in all of them:</p>
                        <div class="st-copy mb-3"><code id="stRedirect">{{ $redirect }}</code><button type="button" class="btn btn-sm btn-light" data-copy="#stRedirect"><i class="bx bx-copy"></i></button></div>
                        <div class="accordion" id="stApps">
                            @foreach ($apps as $key => $app)
                                <div class="accordion-item">
                                    <h2 class="accordion-header">
                                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#app-{{ $key }}">
                                            <i class="bx {{ $app['icon'] }} me-2 fs-5"></i>{{ $app['label'] }}
                                            <span class="badge {{ $app['configured'] ? 'bg-success' : 'bg-light text-dark' }} ms-2">{{ $app['configured'] ? 'Saved' : 'Not set up' }}</span>
                                        </button>
                                    </h2>
                                    <div id="app-{{ $key }}" class="accordion-collapse collapse" data-bs-parent="#stApps">
                                        <div class="accordion-body">
                                            <ol class="st-steps mb-3">@foreach ($steps[$key] as $s)<li>{!! $s !!}</li>@endforeach</ol>
                                            <form class="st-app-form" data-app="{{ $key }}">
                                                <div class="row g-2">
                                                    <div class="col-md-6">
                                                        <label class="form-label text-dark small mb-1">{{ $app['idLabel'] }}</label>
                                                        <input type="text" class="form-control form-control-sm" name="clientId" value="{{ $app['id'] }}" autocomplete="off">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label text-dark small mb-1">{{ $app['secretLabel'] }}</label>
                                                        <input type="password" class="form-control form-control-sm" name="clientSecret" placeholder="{{ $app['secret'] ? $app['secret'] . ' (saved; type to replace)' : '' }}" autocomplete="new-password">
                                                    </div>
                                                    @if (in_array($key, ['meta', 'linkedin'], true))
                                                        <div class="col-md-6">
                                                            <label class="form-label text-dark small mb-1">{{ $key === 'meta' ? 'Graph API version' : 'LinkedIn API version' }} <span class="text-secondary">(optional)</span></label>
                                                            <input type="text" class="form-control form-control-sm" name="version" value="{{ $versions[$key] }}" placeholder="{{ $key === 'meta' ? 'v27.0' : '202608' }}">
                                                        </div>
                                                    @endif
                                                </div>
                                                <div class="d-flex align-items-center gap-3 mt-2">
                                                    <button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                                                    @if ($app['secret'])<label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="clear" value="1"> <span class="form-check-label text-dark small">Remove the saved secret</span></label>@endif
                                                    <a class="small ms-auto" href="{{ $app['console'] }}" target="_blank" rel="noopener">Open the developer console <i class="bx bx-link-external"></i></a>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>

            {{-- AI --}}
            <div class="col-xl-5" id="ai">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-1"><i class="bx bx-bot me-1"></i>AI</h5>
                        <p class="text-secondary small">Pictures: OpenAI or Google Gemini. Videos: Google Gemini Omni (OpenAI's Sora and Google's Veo API were shut down in 2026). Trivia ideas and captions: any of the three. Left empty, the keys of the AI Technician settings are used.</p>
                        <form id="stAiForm">
                            @foreach (['openai' => 'OpenAI API key', 'gemini' => 'Google Gemini API key', 'claude' => 'Anthropic (Claude) API key'] as $p => $label)
                                <div class="mb-2">
                                    <label class="form-label text-dark small mb-1">{{ $label }}</label>
                                    <input type="password" class="form-control form-control-sm" name="{{ $p }}Key" placeholder="{{ $ai[$p] ? $ai[$p] . ' (saved; type to replace)' : 'Not set' }}" autocomplete="new-password">
                                    @if ($ai[$p])<label class="form-check mt-1 mb-0"><input class="form-check-input" type="checkbox" name="clear_{{ $p }}" value="1"> <span class="form-check-label text-dark small">Remove</span></label>@endif
                                </div>
                            @endforeach
                            <div class="row g-2 mt-1">
                                <div class="col-6">
                                    <label class="form-label text-dark small mb-1">Writes trivia & captions</label>
                                    <select class="form-select form-select-sm" name="textProvider">
                                        @foreach (['claude' => 'Claude', 'openai' => 'GPT', 'gemini' => 'Gemini'] as $k => $l)<option value="{{ $k }}" @selected($ai['textProvider'] === $k)>{{ $l }}</option>@endforeach
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark small mb-1">Its model <span class="text-secondary">(optional)</span></label>
                                    <input type="text" class="form-control form-control-sm" name="textModel" value="{{ $ai['textModel'] }}" placeholder="default">
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark small mb-1">Extra OpenAI picture model</label>
                                    <input type="text" class="form-control form-control-sm" name="openaiImageModel" value="{{ $ai['openaiImageModel'] }}" placeholder="e.g. a newer gpt-image-…">
                                </div>
                                <div class="col-6">
                                    <label class="form-label text-dark small mb-1">Extra Gemini picture model</label>
                                    <input type="text" class="form-control form-control-sm" name="geminiImageModel" value="{{ $ai['geminiImageModel'] }}" placeholder="optional">
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark small mb-1">Extra Gemini video model</label>
                                    <input type="text" class="form-control form-control-sm" name="geminiVideoModel" value="{{ $ai['geminiVideoModel'] }}" placeholder="optional, e.g. a newer gemini-omni-…">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save AI settings</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        {{-- Themes --}}
        <div class="card" id="themes">
            <div class="card-body">
                <div class="st-bar">
                    <h5 class="card-title text-dark mb-0"><i class="bx bx-palette me-1"></i>Text themes</h5>
                    <button type="button" class="btn btn-sm btn-light push" data-theme-edit=""><i class="bx bx-plus me-1"></i>New theme</button>
                </div>
                <p class="text-secondary small">How trivia cards, titles and lower thirds look in the editor. Each company starts its projects with its theme.</p>
                <div class="row g-3">
                    @foreach ($themes as $t)
                        <div class="col-xl-3 col-md-6">
                            <div class="st-theme-prev"><canvas width="540" height="400" data-preview="{{ $t->id }}"></canvas></div>
                            <div class="d-flex align-items-center mt-2">
                                <b class="text-dark flex-fill">{{ $t->name }}</b>
                                <button type="button" class="btn btn-sm btn-light" data-theme-edit="{{ $t->id }}"><i class="bx bx-edit"></i> Edit</button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    {{-- Company --}}
    <div class="modal fade st-modal" id="stBrandModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="stBrandForm" enctype="multipart/form-data">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-buildings me-2"></i><span id="stBrandTitle">Company</span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id">
                    <div class="mb-2"><label class="form-label text-dark">Name <span class="text-danger">*</span></label><input type="text" class="form-control" name="name" maxlength="80" required></div>
                    <div class="mb-2"><label class="form-label text-dark">Website</label><input type="url" class="form-control" name="website" placeholder="https://"></div>
                    <div class="mb-2"><label class="form-label text-dark">Theme</label><select class="form-select" name="themeId"><option value="">None</option>@foreach ($themes as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select></div>
                    <div class="mb-2"><label class="form-label text-dark">About (for the AI that writes trivia and captions)</label><textarea class="form-control" name="description" rows="3" maxlength="1500"></textarea></div>
                    <div class="mb-2"><label class="form-label text-dark">Usual hashtags</label><input type="text" class="form-control" name="defaultHashtags" maxlength="500" placeholder="#anee #farming"></div>
                    <div><label class="form-label text-dark">Logo</label><input type="file" class="form-control" name="logo" accept="image/png,image/jpeg,image/webp"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto" id="stBrandDelete">Remove</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Theme --}}
    <div class="modal fade st-modal" id="stThemeModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-xl">
            <form class="modal-content" id="stThemeForm" enctype="multipart/form-data">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-palette me-2"></i>Theme</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id">
                    <div class="row g-4">
                        <div class="col-lg-6">
                            <div class="mb-2"><label class="form-label text-dark">Name</label><input type="text" class="form-control" name="name" maxlength="80" required></div>
                            <div class="st-swatches mb-3">
                                @foreach (\App\Models\StudioTheme::COLOR_KEYS as $k => $label)
                                    <div><label for="tc-{{ $k }}">{{ $label }}</label><input type="color" class="form-control form-control-color" id="tc-{{ $k }}" name="colors[{{ $k }}]"></div>
                                @endforeach
                            </div>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label text-dark small mb-1">Heading font</label><select class="form-select form-select-sm" name="headingFont">@foreach ($fonts as $f)<option>{{ $f }}</option>@endforeach</select></div>
                                <div class="col-6"><label class="form-label text-dark small mb-1">Text font</label><select class="form-select form-select-sm" name="bodyFont">@foreach ($fonts as $f)<option>{{ $f }}</option>@endforeach</select></div>
                                <div class="col-6"><label class="form-label text-dark small mb-1">Trivia label</label><input type="text" class="form-control form-control-sm" name="triviaLabel" maxlength="40"></div>
                                <div class="col-3"><label class="form-label text-dark small mb-1">Emoji</label><input type="text" class="form-control form-control-sm" name="emoji" maxlength="16"></div>
                                <div class="col-3"><label class="form-label text-dark small mb-1">Corners</label><input type="number" class="form-control form-control-sm" name="radius" min="0" max="80"></div>
                                <div class="col-6"><label class="form-label text-dark small mb-1">Trivia card look</label><select class="form-select form-select-sm" name="card"><option value="classic">Classic: light card, label tag</option><option value="glass">Glass: dark tinted, timer bar</option><option value="pop">Playful: white card on a ledge</option><option value="pro">Clean: white card, progress line</option><option value="arcade">Game: bold outlines, ribbon label</option></select><div class="form-text text-body-secondary">Glass is tinted with the "Outline / shadow" colour; Accent colours the label, glow and bar. Playful uses Accent and Main colour for the label, highlights and bar; Clean uses Main colour for the line and label, Main to Accent for highlights; Game outlines in "Outline / shadow", the ribbon in Label, highlights and bar in Accent.</div></div>
                                <div class="col-6"><label class="form-label text-dark small mb-1">Card opacity</label><input type="range" class="form-range" name="cardOpacity" min="0.3" max="1" step="0.01"></div>
                                <div class="col-6"><label class="form-label text-dark small mb-1">Logo on trivia cards</label><input type="file" class="form-control form-control-sm" name="logo" accept="image/png,image/jpeg,image/webp"></div>
                            </div>
                            <div class="d-flex flex-wrap gap-3 mt-2">
                                <label class="form-check"><input class="form-check-input" type="checkbox" name="shadow" value="1"> <span class="form-check-label text-dark">Shadow</span></label>
                                <label class="form-check"><input class="form-check-input" type="checkbox" name="glow" value="1"> <span class="form-check-label text-dark">Neon glow</span></label>
                                <label class="form-check"><input class="form-check-input" type="checkbox" name="showLogo" value="1"> <span class="form-check-label text-dark">Show the logo</span></label>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <div class="st-theme-prev"><canvas width="1080" height="1350" id="stThemeCanvas"></canvas></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto" id="stThemeDelete">Remove</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save theme</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('script')
<script>window.STUDIO_SETTINGS = @json($pageData); window.STUDIO_BRANDS = @json($brandRows);</script>
@include('studio._scripts', ['files' => ['studio-render']])
<script>
$(function () {
    const C = window.STUDIO_SETTINGS;
    const R = Studio.R;
    const themes = new Map(C.themes.map((t) => [t.id, t]));

    $('[data-copy]').on('click', function () {
        navigator.clipboard.writeText($($(this).data('copy')).text().trim()).then(() => toastr.success('Copied.'));
    });

    async function send(url, data, $btn) {
        const html = $btn ? $btn.html() : '';
        if ($btn) $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i>');
        try {
            const res = await $.ajax({ url, type: 'POST', data, processData: !(data instanceof FormData), contentType: data instanceof FormData ? false : 'application/x-www-form-urlencoded; charset=UTF-8' });
            toastr.success(res.message, 'Saved');
            return res;
        } catch (xhr) {
            toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Something went wrong.', 'Error!');
            throw xhr;
        } finally {
            if ($btn) $btn.prop('disabled', false).html(html);
        }
    }

    $('.st-app-form').on('submit', async function (e) {
        e.preventDefault();
        const data = $(this).serialize() + '&section=apps&app=' + encodeURIComponent($(this).data('app'));
        try { await send(C.routes.save, data, $(this).find('[type=submit]')); setTimeout(() => location.reload(), 600); } catch (x) { /* shown */ }
    });
    $('#stAiForm').on('submit', async function (e) {
        e.preventDefault();
        try { await send(C.routes.save, $(this).serialize() + '&section=ai', $(this).find('[type=submit]')); setTimeout(() => location.reload(), 600); } catch (x) { /* shown */ }
    });

    $('[data-disconnect]').on('click', async function () {
        if (!window.confirm('Disconnect ' + $(this).data('name') + '?')) return;
        try { await send(C.routes.account, { id: $(this).data('disconnect'), action: 'disconnect' }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });

    // ---------------- company ----------------
    $('[data-brand-edit]').on('click', function () {
        const id = $(this).data('brand-edit');
        const b = id ? window.STUDIO_BRANDS[id] : {};
        const f = document.getElementById('stBrandForm');
        f.reset();
        ['id', 'name', 'website', 'themeId', 'description', 'defaultHashtags'].forEach((k) => (f.elements[k].value = b[k] || ''));
        $('#stBrandTitle').text(id ? 'Edit ' + b.name : 'Add a company');
        $('#stBrandDelete').toggle(!!id);
        $('#stBrandModal').modal('show');
    });
    $('#stBrandForm').on('submit', async function (e) {
        e.preventDefault();
        const data = new FormData(this);
        data.append('action', 'save');
        try { await send(C.routes.brand, data, $(this).find('[type=submit]')); location.reload(); } catch (x) { /* shown */ }
    });
    $('#stBrandDelete').on('click', async function () {
        const f = document.getElementById('stBrandForm');
        if (!window.confirm('Remove ' + f.elements.name.value + ' and disconnect its accounts?')) return;
        try { await send(C.routes.brand, { id: f.elements.id.value, action: 'delete' }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });

    // ---------------- themes ----------------
    const sample = (theme, variant) => ({
        id: 'pv-' + variant, type: 'text', start: 0, in: 0, out: 6, speed: 1,
        box: variant === 'trivia' ? { x: 0.5, y: 0.36, w: 0.86, rot: 0 } : variant === 'title' ? { x: 0.5, y: 0.14, w: 0.9, rot: 0 } : { x: 0.45, y: 0.82, w: 0.8, rot: 0 },
        text: { variant, themeId: theme.id, size: 1, label: variant === 'trivia' ? theme.triviaLabel : variant === 'lower' ? 'John Tugare' : '', body: variant === 'trivia' ? 'Rice plants are a type of *grass*, related to wheat and corn.' : variant === 'title' ? 'Did *you* know?' : 'Founder, Dragon Scale', answer: '' },
    });
    function drawPreview(canvas, theme) {
        const g = canvas.getContext('2d');
        const W = canvas.width, H = canvas.height;
        const grad = g.createLinearGradient(0, 0, W, H);
        grad.addColorStop(0, '#3a4258');
        grad.addColorStop(1, '#1b1f2b');
        g.setTransform(1, 0, 0, 1, 0, 0);
        g.fillStyle = grad;
        g.fillRect(0, 0, W, H);
        const env = { theme: () => theme, logo: () => null, bounds: null };
        const project = { width: W, height: H, themeId: theme.id };
        ['title', 'trivia', 'lower'].forEach((v) => {
            try { R.drawText(g, sample(theme, v), 3, project, env); } catch (e) { /* preview only */ }
        });
    }
    function drawAll() {
        document.querySelectorAll('[data-preview]').forEach((c) => {
            const t = themes.get(Number(c.getAttribute('data-preview')));
            if (t) drawPreview(c, t);
        });
    }
    Promise.all(C.themes.flatMap((t) => R.fontsFor(t).map((f) => document.fonts.load(f).catch(() => null)))).then(drawAll);
    drawAll();

    let editing = null;
    function formTheme() {
        const f = document.getElementById('stThemeForm');
        const colors = {};
        $(f).find('[name^="colors["]').each(function () { colors[this.name.slice(7, -1)] = this.value; });
        return {
            id: editing ? editing.id : 0, name: f.elements.name.value, colors,
            headingFont: f.elements.headingFont.value, bodyFont: f.elements.bodyFont.value, triviaLabel: f.elements.triviaLabel.value,
            radius: Number(f.elements.radius.value) || 0,
            style: { card: f.elements.card.value, emoji: f.elements.emoji.value, shadow: f.elements.shadow.checked, glow: f.elements.glow.checked, cardOpacity: Number(f.elements.cardOpacity.value) },
        };
    }
    function redrawEditing() {
        const t = formTheme();
        Promise.all(R.fontsFor(t).map((f) => document.fonts.load(f).catch(() => null))).then(() => drawPreview(document.getElementById('stThemeCanvas'), t));
    }
    $('[data-theme-edit]').on('click', function () {
        const id = Number($(this).data('theme-edit'));
        editing = id ? themes.get(id) : null;
        const t = editing || { name: '', colors: { primary: '#556ee6', accent: '#f1b44c', text: '#ffffff', card: '#ffffff', cardText: '#1f2937', label: '#556ee6', labelText: '#ffffff', stroke: '#000000' }, headingFont: 'Poppins', bodyFont: 'Poppins', triviaLabel: 'DID YOU KNOW?', radius: 24, style: { shadow: true, cardOpacity: 0.96 } };
        const f = document.getElementById('stThemeForm');
        f.reset();
        f.elements.id.value = editing ? editing.id : '';
        f.elements.name.value = t.name;
        Object.keys(t.colors).forEach((k) => { const el = f.elements['colors[' + k + ']']; if (el) el.value = t.colors[k]; });
        f.elements.headingFont.value = t.headingFont;
        f.elements.bodyFont.value = t.bodyFont;
        f.elements.triviaLabel.value = t.triviaLabel || '';
        f.elements.radius.value = t.radius;
        f.elements.emoji.value = (t.style && t.style.emoji) || '';
        f.elements.card.value = (t.style && ['glass', 'pop', 'pro', 'arcade'].indexOf(t.style.card) !== -1) ? t.style.card : 'classic';
        f.elements.cardOpacity.value = (t.style && t.style.cardOpacity) || 0.96;
        f.elements.shadow.checked = !t.style || t.style.shadow !== false;
        f.elements.glow.checked = !!(t.style && t.style.glow);
        f.elements.showLogo.checked = !!(t.style && t.style.showLogo);
        $('#stThemeDelete').toggle(!!editing);
        $('#stThemeModal').modal('show');
        setTimeout(redrawEditing, 150);
    });
    $('#stThemeForm').on('input change', 'input, select', redrawEditing);
    $('#stThemeForm').on('submit', async function (e) {
        e.preventDefault();
        const data = new FormData(this);
        data.append('action', 'save');
        ['shadow', 'glow', 'showLogo'].forEach((k) => { if (!this.elements[k].checked) data.set(k, '0'); });
        try { await send(C.routes.theme, data, $(this).find('[type=submit]')); location.reload(); } catch (x) { /* shown */ }
    });
    $('#stThemeDelete').on('click', async function () {
        if (!editing || !window.confirm('Remove the theme ' + editing.name + '?')) return;
        try { await send(C.routes.theme, { id: editing.id, action: 'delete' }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });
});
</script>
@endsection
