@extends('layouts.master')

@section('title') Settings · Studio @endsection

@section('css')
@include('studio._styles', ['fonts' => true])
@endsection

@php
    // app => [label, icon, colour, the company platforms it signs in] (2026-12-09: only a company's own platforms are offered)
    $connectApps = [
        'meta' => ['Facebook + Instagram', 'bxl-meta', '#1877f2', ['facebook', 'instagram']],
        'instagram' => ['Instagram (no Page)', 'bxl-instagram', '#e1306c', ['instagram']],
        'google' => ['YouTube', 'bxl-youtube', '#ff0000', ['youtube']],
        'tiktok' => ['TikTok', 'bxl-tiktok', '#111111', ['tiktok']],
        'linkedin' => ['LinkedIn profile', 'bxl-linkedin-square', '#0a66c2', ['linkedin']],
        'linkedin_pages' => ['LinkedIn Page', 'bxl-linkedin', '#004182', ['linkedin_page']],
        'pinterest' => ['Pinterest', 'bxl-pinterest', '#e60023', ['pinterest']],
    ];
    $steps = [
        'meta' => [
            'At <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">developers.facebook.com/apps</a>, <b>Create app</b> with the use cases <b>Manage everything on your Page</b> and <b>Manage messaging &amp; content on Instagram</b> (if one is greyed out, pick <b>Other &gt; Business</b> instead). Do not pick "Authenticate and request data from users with Facebook Login": it cannot post to Pages.',
            'In the Page use case, press <b>Add</b> next to <code>pages_manage_posts</code> and <code>pages_read_engagement</code>. In the Instagram use case, open <b>API setup with Facebook Login</b> and press <b>Add all required permissions</b>. The Studio asks for <code>pages_show_list</code>, <code>pages_read_engagement</code>, <code>pages_manage_posts</code>, <code>instagram_basic</code>, <code>instagram_content_publish</code> and <code>business_management</code>: if one is missing from the app, Facebook says "Invalid Scopes".',
            'Under <b>Facebook Login for Business &gt; Settings</b> (add that product if it is not in the left menu), put the redirect address below in <b>Valid OAuth Redirect URIs</b> and press <b>Check URI</b>.',
            'Each Instagram account must be a <b>professional</b> (Business or Creator) account linked to its Facebook Page.',
            'Add everyone who will press Connect under <b>App roles</b>; your own Pages need no App Review. Fill in <b>App settings &gt; Basic</b> (privacy policy and data deletion addresses, icon, category) and <b>Publish</b> the app, or its posts may be seen only by people with a role on it.',
            'Copy the <b>App ID</b> and <b>App Secret</b> from <b>App settings &gt; Basic</b> here (not the "Instagram app ID" shown in the Instagram use case). Saving the app connects nothing yet: then press <b>Connect &gt; Facebook + Instagram</b> on each company above, sign in as yourself (an admin of its Page) on a computer, and tick its Page and Instagram.',
            'If Facebook then shows "This content isn\'t available": open <b>Facebook Login for Business &gt; Configurations</b>, press <b>Create configuration</b> (token type <b>User access token</b>, the permissions above, your Pages and Instagram accounts), and paste its <b>Configuration ID</b> in the box below. The sign-in then uses it instead of the permission list.',
        ],
        'google' => [
            'At <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">console.cloud.google.com</a>, make a project and enable <b>YouTube Data API v3</b> (APIs &amp; Services &gt; Library).',
            'Open <b>Google Auth Platform</b> (in the left menu, or type it in the search box at the top; check the project picker shows this project). If its Overview has a <b>Get started</b> button, press it and fill in the app name, support email and audience <b>External</b>. <b>No Get started button</b> means this project already has it set up: fill in the same things on <b>Branding</b> (app name, support email, then <b>Save</b>) and check <b>Audience</b> says User type <b>External</b> (if it says Internal, press <b>Make external</b>).',
            'In <b>Data Access &gt; Add or remove scopes</b>, add <code>youtube.upload</code> and <code>youtube.readonly</code> (type "youtube" in the filter), then <b>Update</b> and <b>Save</b>. In <b>Audience &gt; Test users</b>, press <b>Add users</b> and add the Google account that manages each channel.',
            '<b>Clients &gt; Create client</b>, type <b>Web application</b>, with the redirect address below under <b>Authorized redirect URIs</b>. Google can take a few minutes to start taking it.',
            'Copy the <b>Client ID</b> and <b>Client Secret</b> here right away: Google shows the secret only once, in the dialog after you create the client (later, add a new secret).',
            'A "Testing" app\'s sign-in lasts only 7 days. To stay connected, add a home page and privacy policy link and this site\'s domain under <b>Branding</b>, then <b>Audience &gt; Publish app</b>. Google then shows "Google hasn\'t verified this app" when you connect: for your own channels, press <b>Advanced</b> and continue. When connecting, tick <b>both</b> YouTube boxes. YouTube allows about 100 uploads a day per project.',
        ],
        'tiktok' => [
            'At <a href="https://developers.tiktok.com/apps" target="_blank" rel="noopener">developers.tiktok.com</a>, create an app and add <b>Login Kit</b> and the <b>Content Posting API</b> (turn on <b>Direct Post</b>).',
            'Scopes: <code>user.info.basic</code>, <code>video.publish</code>, <code>video.upload</code>. Add the redirect address below under Login Kit &gt; <b>Web</b> (TikTok takes only https addresses).',
            'Copy the <b>Client Key</b> and <b>Client Secret</b> here. To try it before TikTok approves the app, switch to its <b>Sandbox</b>, add your TikTok accounts as <b>target users</b>, and use the key and secret shown there.',
            'For <b>Submit for review</b>, TikTok wants the website, Terms and Privacy Policy addresses verified, and a demo video.',
            'Posting for everyone needs a second check: apply at <a href="https://developers.tiktok.com/application/content-posting-api" target="_blank" rel="noopener">Content Posting API audit</a>. Until it passes, each TikTok account must be set to <b>Private</b> (TikTok app &gt; Settings and privacy &gt; Privacy), videos go out as <b>Only me</b>, by up to 5 people a day.',
        ],
        'linkedin' => [
            'At <a href="https://www.linkedin.com/developers/apps" target="_blank" rel="noopener">linkedin.com/developers/apps</a>, create an app (it asks for one of your LinkedIn Pages). The LinkedIn module\'s app can be reused.',
            'Add the products <b>Share on LinkedIn</b> and <b>Sign In with LinkedIn using OpenID Connect</b>.',
            'Under <b>Auth</b>, add the redirect address below to <b>Authorized redirect URLs</b>.',
            'Copy the <b>Client ID</b> and <b>Client Secret</b> here. Posts go out on the profile that signs in; the sign-in lasts 60 days.',
            'Every company posts to LinkedIn on <b>your own profile</b>. Press <b>Connect &gt; LinkedIn profile</b> once, on any company: the same profile is then connected on every company that posts to LinkedIn (and a company you tick LinkedIn for later gets it too). Reconnecting it renews it everywhere; disconnecting it removes it from all of them. Each admin connects their own: the LinkedIn posts you make go on your profile, another admin\'s on theirs.',
        ],
        'linkedin_pages' => [
            'At <a href="https://www.linkedin.com/developers/apps" target="_blank" rel="noopener">linkedin.com/developers/apps</a>, create a <b>new</b> app just for company Pages (not the profile app): LinkedIn only gives the Community Management API to an app that has no other products. Pick the company\'s LinkedIn Page as the app\'s Page, and give the app a name without "LinkedIn" or "In" in it.',
            'On the app\'s <b>Settings</b> tab press <b>Verify</b> next to the Page and send the link to a <b>Super admin</b> of that Page. LinkedIn only reviews verified apps.',
            'On <b>Products</b>, request <b>Community Management API</b>. LinkedIn asks for the company\'s registered legal name and address, its website, a privacy policy link, and a <b>business email</b> on the company\'s own domain (it sends a code to it; Gmail or Yahoo addresses fail). For the use case pick <b>Page Management</b> (and <b>Page Analytics</b> for the numbers). Only registered businesses are approved.',
            'LinkedIn reviews the request by hand and gives no time; expect a few days to a few weeks. The first level, <b>Development tier</b>, allows 500 calls a day for the app and 100 per person, which is plenty for the Studio. The app has to be upgraded to <b>Standard tier</b> within 12 months: in Products, fill in the Standard tier form with a screen recording of Connect &gt; LinkedIn Page, a post going out to the Page, and the post\'s numbers on Results.',
            'Under <b>Auth</b>, add the redirect address below to <b>Authorized redirect URLs</b>. The Studio asks for <code>w_organization_social</code>, <code>r_organization_social</code> and <code>rw_organization_admin</code>; once approved, they should be listed under OAuth 2.0 scopes.',
            'Copy the <b>Client ID</b> and <b>Client Secret</b> here. Then press <b>Connect &gt; LinkedIn Page</b> on each company, sign in as a <b>Super admin</b> (or Content admin) of that company\'s Page, and tick the company\'s own Page. Followers and post numbers need a Super admin. The LinkedIn API version box on the profile app is used for this app too.',
            'The sign-in lasts 60 days. If LinkedIn gives the app refresh tokens (approved Community Management apps usually get them), the Studio renews it by itself for up to a year; after that, connect the Page again. Until the app is approved, a company can still post to your own profile: tick <b>LinkedIn profile</b> under the company (Edit).',
        ],
        'instagram' => [
            'First make the Instagram account a professional one: in the Instagram app open <b>Settings &gt; Account type and tools &gt; Switch to professional account</b> and pick <b>Creator</b>. No Facebook Page is needed. Apps cannot post to personal accounts.',
            'At <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">developers.facebook.com/apps</a>, open your Meta app (the Facebook one works) or create a <b>Business</b> app, and add the use case <b>Manage messaging &amp; content on Instagram</b>.',
            'In that use case open <b>API setup with Instagram login</b> and add the permissions <code>instagram_business_basic</code> and <code>instagram_business_content_publish</code>, plus <code>instagram_business_manage_insights</code> if "Read views and reach" (on the Facebook + Instagram app) is on.',
            'Under <b>3. Set up Instagram business login &gt; Business login settings</b>, put the redirect address below in <b>OAuth redirect URIs</b> and save. The same screen shows the <b>Instagram app ID</b> and <b>Instagram app secret</b>: copy those here. Do not use the App ID from App settings &gt; Basic; that one is for Facebook.',
            'While the app is in Development mode, the Instagram account needs a role on it: <b>App roles &gt; Roles &gt; Add People &gt; Instagram Tester</b>, type the username, then accept the invite in Instagram (on instagram.com on a computer: <b>Settings &gt; Apps and websites &gt; Tester invites</b>). Alternatively, use <b>Generate access tokens &gt; Add account</b> in the use case. Accounts you own need no App Review.',
            'First sign in to <a href="https://www.instagram.com/" target="_blank" rel="noopener">instagram.com</a> in this browser as that account (log out of any other). Then press <b>Connect &gt; Instagram (no Page)</b> on your Personal account (or on the company without a Page): Instagram asks only to <b>Allow</b> and comes back here. (Signing in on Instagram\'s own page from Connect often lands on the Instagram feed instead of coming back: if that happens, come back here and press Connect again.) The sign-in lasts 60 days and the Studio renews it by itself (Page growth reads the account every day).',
        ],
        'pinterest' => [
            'Pinterest apps need a <b>business account</b>: sign in to Pinterest as the account that owns the company\'s boards and switch it to a free business account (<a href="https://www.pinterest.com/business/convert/" target="_blank" rel="noopener">pinterest.com/business/convert</a>, or Settings &gt; Account management &gt; Convert to a business account). Make at least one <b>board</b> there for the company\'s pins.',
            'At <a href="https://developers.pinterest.com/apps/" target="_blank" rel="noopener">developers.pinterest.com/apps</a>, press <b>Connect app</b>. Fill in the app name (it may not contain "Pinterest"), a short description, the company website and its <b>privacy policy</b> address, then submit. Pinterest reviews it and emails you when the app has <b>Trial access</b> (this can take a few days).',
            'Open the app (<b>Manage</b>) and under <b>Configure &gt; Redirect URIs</b> add the redirect address below, exactly, then save. There are no permissions to tick in the console: when you connect, the Studio asks for <code>user_accounts:read</code>, <code>boards:read</code>, <code>boards:read_secret</code>, <code>boards:write</code>, <code>pins:read</code>, <code>pins:read_secret</code>, <code>pins:write</code> and <code>pins:write_secret</code>.',
            'Copy the <b>App ID</b> and the <b>App secret key</b> (press <b>Show</b> on the app page) here. Then press <b>Connect &gt; Pinterest</b> on a company and tick the boards its pins go to. Secret and protected boards are offered too, but their pins are not public.',
            'While the app has <b>Trial access</b>, tick <b>My app has Trial access</b> below <b>before</b> you connect. Pins are then made in Pinterest\'s sandbox: only you see them, the sandbox does not show the boards you made on pinterest.com (the Studio makes a board called "Studio test pins" there), it takes photos but no videos, and it gives no numbers. A Trial app may make about 300 pins and 1,000 reads a day.',
            'To post for real, ask for <b>Standard access</b>: on <a href="https://developers.pinterest.com/apps/" target="_blank" rel="noopener">My apps</a> press <b>Upgrade</b> on the app\'s card, check the use case and privacy policy, and upload a <b>screen recording</b> of the app at work: press <b>Connect &gt; Pinterest</b> here, show Pinterest\'s sign-in and permission screen, tick a board, then post a photo pin with <b>Post now</b> and open the pin. Pinterest wants the whole sign-in in the video, even when you are the only user, and emails its decision.',
            'Once the app has Standard access, untick <b>My app has Trial access</b>, press <b>Connect &gt; Pinterest</b> on each company again and tick its real boards, then remove the old "Studio test pins" boards. The sign-in renews itself as long as the Studio uses it at least once every 60 days (Page growth reads it daily).',
        ],
    ];
    $pageData = ['themes' => $themeData, 'routes' => ['save' => route('studio-settings.save'), 'brand' => route('studio-settings.brand'), 'theme' => route('studio-settings.theme'), 'account' => route('studio-settings.account'),
        'shareSave' => route('studio-share.save'), 'shareToken' => route('studio-share.token'), 'shareTest' => route('studio-share.test'), 'shareStatus' => route('studio-share.status')]];
    $brandRows = $brands->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'personal' => $b->isPersonal(), 'website' => $b->website, 'themeId' => $b->themeId, 'description' => $b->description, 'defaultHashtags' => $b->defaultHashtags,
        'logoUrl' => $b->logoUrl(), 'platforms' => $b->platformKeys()])->keyBy('id');
    $themeMarks = $themes->mapWithKeys(fn ($t) => [$t->id => $t->logoUrl()]);
    $lowerName = trim((string) optional(auth()->user())->name) ?: 'Your name'; // the themes' lower-third sample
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
                    @php $pickApp = $pick['app'] ?? 'meta'; @endphp
                    <h5 class="card-title text-dark"><i class="bx {{ config('studio.apps.' . $pickApp . '.icon', 'bxl-meta') }} me-1"></i>Which of these belong to {{ $pick['brandName'] }}?</h5>
                    <p class="text-secondary small">
                        @if ($pickApp === 'pinterest') Pinterest gave your boards. Tick the boards {{ $pick['brandName'] }}'s pins go to (each ticked board gets the pins you schedule to it).
                        @elseif ($pickApp === 'linkedin_pages') LinkedIn gave the Pages you are an admin of. Tick {{ $pick['brandName'] }}'s own Page.
                        @else Facebook gave the Pages (and their Instagram accounts) you manage. Tick the ones that post for {{ $pick['brandName'] }}.@endif
                    </p>
                    <form method="POST" action="{{ route('studio-oauth.pick') }}">
                        @csrf
                        <div class="row g-2">
                            @foreach ($pick['candidates'] as $i => $c)
                                <div class="col-md-6">
                                    <label class="st-acc mb-0" style="cursor:pointer">
                                        <input type="checkbox" class="form-check-input mt-0" name="picks[]" value="{{ $i }}">
                                        <span class="ic" style="background: {{ config('studio.platforms.' . $c['platform'] . '.color') }}"><i class="bx {{ config('studio.platforms.' . $c['platform'] . '.icon') }}"></i></span>
                                        @if (! empty($c['avatarUrl']))<img class="ava" src="{{ $c['avatarUrl'] }}" alt="" referrerpolicy="no-referrer">@endif
                                        <span class="who"><b>{{ $c['name'] ?? $c['username'] ?? $c['externalId'] }}</b><small>{{ config('studio.platforms.' . $c['platform'] . '.label') }}@if (! empty($c['username'])) · {{ '@' . ltrim($c['username'], '@') }}@endif @if (! empty($c['meta']['pageName'])) · through {{ $c['meta']['pageName'] }}@endif @if (! empty($c['meta']['role'])) · your role: {{ ['ADMINISTRATOR' => 'Super admin', 'CONTENT_ADMINISTRATOR' => 'Content admin', 'CONTENT_ADMIN' => 'Content admin', 'DIRECT_SPONSORED_CONTENT_POSTER' => 'Sponsored content poster'][$c['meta']['role']] ?? strtolower((string) $c['meta']['role']) }}@if ($c['meta']['role'] !== 'ADMINISTRATOR') <span class="text-warning">(followers and post numbers need a Super admin)</span>@endif @endif @if (! empty($c['meta']['boardOwner'])) · a group board of {{ $c['meta']['boardOwner'] }}@endif @if (! empty($c['meta']['note'])) · <span class="text-warning">{{ $c['meta']['note'] }}</span>@endif</small></span>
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

        {{-- Companies and their accounts (2027-01-02: a sub account changes only its own companies' accounts; the apps, the AI and new companies are the admins') --}}
        @php $stLocked = \App\Support\ModuleAccess::sharedSettingsLocked(); @endphp
        <div class="st-bar">
            <h4 class="text-dark mb-0">Companies &amp; social accounts</h4>
            @unless ($stLocked)
                <button type="button" class="btn btn-sm btn-primary push" data-brand-edit=""><i class="bx bx-plus me-1"></i>Add a company</button>
            @endunless
        </div>
        <div class="row">
            @foreach ($brands as $b)
                <div class="col-xl-4 col-lg-6">
                    <div class="card">
                        <div class="card-body">
                            <div class="st-brand mb-3">
                                @include('studio._brand-logo', ['b' => $b])
                                <div class="flex-fill" style="min-width:0">
                                    @if ($b->isPersonal())
                                        {{-- (2026-12-31) each admin's own: their Facebook profile, Instagram and LinkedIn --}}
                                        <b class="text-dark d-block">Personal account</b>
                                        <small class="text-secondary">{{ $b->name }} · your own profiles · theme {{ optional($b->theme)->name ?: 'none' }}</small>
                                    @else
                                        <b class="text-dark d-block">{{ $b->name }}</b>
                                        <small class="text-secondary">{{ $b->website ?: 'No website' }} · theme {{ optional($b->theme)->name ?: 'none' }}</small>
                                    @endif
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
                                            @if (! empty($a->meta['sandbox'])) <span class="badge bg-warning text-dark" title="Made with a Trial-access app: its pins go to Pinterest's sandbox, seen only by you">Sandbox</span>@endif
                                            @if (\App\Services\Studio\Platforms\StudioPlatforms::oneForAll((string) $a->platform)) <span class="badge bg-light text-dark border" title="Your own LinkedIn profile: the posts you make for every company that posts to LinkedIn go on it (each admin connects their own)">your own, all companies</span>@endif
                                        </small>
                                        @if ($a->lastError)<small class="d-block text-danger" title="{{ $a->lastError }}">{{ \Illuminate\Support\Str::limit($a->lastError, 90) }}</small>@endif
                                    </span>
                                    @if ($a->profileUrl)<a class="btn btn-sm btn-light" href="{{ $a->profileUrl }}" target="_blank" rel="noopener" title="Open"><i class="bx bx-link-external"></i></a>@endif
                                    <button type="button" class="btn btn-sm btn-light text-danger" data-disconnect="{{ $a->id }}" data-name="{{ $info['label'] ?? '' }} {{ $a->displayName() }}{{ \App\Services\Studio\Platforms\StudioPlatforms::oneForAll((string) $a->platform) ? ' from every company' : '' }}" title="Disconnect"><i class="bx bx-unlink"></i></button>
                                </div>
                            @empty
                                <p class="text-secondary small">No accounts connected yet.</p>
                            @endforelse
                            @php
                                $uses = $b->platformKeys();
                                $hasProfile = $b->accounts->contains(fn ($a) => $a->platform === 'fbprofile');
                            @endphp
                            <div class="st-sub mt-3 mb-1">Posts to</div>
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                @foreach ($uses as $pk)
                                    <span class="badge bg-light text-dark border"><i class="bx {{ $platforms[$pk]['icon'] ?? 'bx-globe' }} me-1" style="color: {{ $platforms[$pk]['color'] ?? '#777' }}"></i>{{ $platforms[$pk]['label'] ?? $pk }}</span>
                                @endforeach
                                <button type="button" class="btn btn-link btn-sm p-0 ms-1" data-brand-edit="{{ $b->id }}">change</button>
                            </div>
                            <div class="st-sub mt-2 mb-1">Connect</div>
                            <div class="st-connect">
                                @foreach ($connectApps as $app => [$label, $icon, $color, $needs])
                                    @continue(! isset($apps[$app]) || ! array_intersect($needs, $uses))
                                    @continue($app === 'instagram' && in_array('facebook', $uses, true)) {{-- a company with a Page connects its Instagram through it --}}
                                    @php $label = $app === 'meta' && ! in_array('facebook', $uses, true) ? 'Instagram (through a Page)' : $label; @endphp
                                    <a class="btn btn-sm {{ $apps[$app]['configured'] ? 'btn-outline-primary' : 'btn-outline-secondary' }}" href="{{ route('studio-oauth.start', ['app' => $app, 'brand' => $b->id]) }}"
                                       title="{{ $apps[$app]['configured'] ? ($app === 'linkedin' ? 'Your own LinkedIn profile: connect it once and the posts you make for every company that posts to LinkedIn go on it (each admin connects their own)' : 'Sign in with ' . $label) : 'Set up the ' . $apps[$app]['label'] . ' app below first' }}"><i class="bx {{ $icon }}"></i>{{ $label }}</a>
                                @endforeach
                                @if (isset($apps['instagram']) && $apps['instagram']['configured'] && in_array('instagram', $uses, true) && ! in_array('facebook', $uses, true))
                                    <a class="btn btn-sm btn-link px-1" href="{{ route('studio-oauth.start', ['app' => 'instagram', 'brand' => $b->id, 'fresh' => 1]) }}" title="Asks for the Instagram username and password (if Instagram then shows its feed, come back and press Instagram (no Page) again)">another Instagram account</a>
                                @endif
                                @if (in_array('fbprofile', $uses, true) && ! $hasProfile)
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-ext-add="fbprofile" data-brand="{{ $b->id }}" title="Posts go on your own Facebook profile through the DS AXIS Facebook Sharer extension"><i class="bx bxl-facebook-square"></i>My Facebook profile</button>
                                @endif
                                @if (in_array('tiktok', $uses, true) && ! $b->accounts->contains(fn ($acc) => $acc->platform === 'tiktok' && \App\Services\Studio\Platforms\StudioPlatforms::viaExtensionAccount($acc)))
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-ext-add="tiktok" data-brand="{{ $b->id }}" data-brand-name="{{ $b->name }}" title="TikTok videos go out through the DS AXIS Facebook Sharer extension, on tiktok.com signed in to your TikTok account in Chrome (no TikTok developer app needed)"><i class="bx bxl-tiktok"></i>My TikTok (through the extension)</button>
                                @endif
                                @if (in_array('fbgroup', $uses, true))
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-ext-add="fbgroup" data-brand="{{ $b->id }}" data-brand-name="{{ $b->name }}" title="Posts go into this Facebook group through the DS AXIS Facebook Sharer extension, as the Facebook profile signed in to Chrome (a member of the group)"><i class="bx bx-group"></i>Add a Facebook group</button>
                                @endif
                                @if (in_array('reddit', $uses, true))
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-ext-add="reddit" data-brand="{{ $b->id }}" data-brand-name="{{ $b->name }}" title="Reddit posts go out through the DS AXIS Facebook Sharer extension, signed in to Reddit in your Chrome"><i class="bx bxl-reddit"></i>Add a subreddit</button>
                                @endif
                            </div>
                            @if (isset($apps['instagram']) && in_array('instagram', $uses, true) && ! in_array('facebook', $uses, true) && ! $b->accounts->contains(fn ($acc) => $acc->platform === 'instagram' && $acc->delete_status === 'active'))
                                <small class="text-body-secondary d-block mt-1"><i class="bx bxl-instagram me-1"></i>Before <b>Instagram (no Page)</b>: sign in to <a href="https://www.instagram.com/" target="_blank" rel="noopener">instagram.com</a> in this browser as {{ $b->name }}'s own account. Then Instagram only asks you to Allow, and comes back here.</small>
                            @endif
                            @php
                                // 2026-12-26: TikTok counts when its account was added through the extension
                                $extHas = fn ($pk) => $b->accounts->contains(fn ($acc) => $acc->platform === $pk && \App\Services\Studio\Platforms\StudioPlatforms::viaExtensionAccount($acc));
                                $extPlaces = array_values(array_filter(['fbprofile', 'fbgroup', 'reddit', 'tiktok'], fn ($pk) => in_array($pk, $uses, true) && ($pk !== 'tiktok' || $extHas('tiktok'))));
                            @endphp
                            @if ($extPlaces)
                                <small class="text-body-secondary d-block mt-1">{{ implode(' and ', array_map(fn ($pk) => $platforms[$pk]['label'], $extPlaces)) }} posts go out through the <a href="#share">DS AXIS Facebook Sharer</a> extension in your Chrome (no app needed).</small>
                                @php
                                    $extUsed = array_values(array_filter($extPlaces, fn ($pk) => $extHas($pk)));
                                    $extNote = $extUsed ? \App\Services\Studio\StudioExtensionPosts::extensionNote((int) auth()->id(), $extUsed[0]) : null;
                                @endphp
                                @if ($extNote)<small class="text-dark d-block mt-1"><i class="bx bx-error-circle text-danger me-1"></i>{{ $extNote }}</small>@endif
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        @unless ($stLocked)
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
                                            <ol class="st-steps mb-3">@foreach ($steps[$key] ?? [] as $s)<li>{!! $s !!}</li>@endforeach</ol>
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
                                                            <label class="form-label text-dark small mb-1">{{ $key === 'meta' ? 'Graph API version' : 'LinkedIn API version (the Pages app uses it too)' }} <span class="text-secondary">(optional)</span></label>
                                                            <input type="text" class="form-control form-control-sm" name="version" value="{{ $versions[$key] }}" placeholder="{{ $key === 'meta' ? 'v27.0' : '202611' }}">
                                                        </div>
                                                    @endif
                                                    @if ($key === 'meta')
                                                        <div class="col-md-6">
                                                            <label class="form-label text-dark small mb-1">Login configuration ID <span class="text-secondary">(optional)</span></label>
                                                            <input type="text" class="form-control form-control-sm" name="configId" value="{{ $metaConfigId }}" inputmode="numeric" autocomplete="off" placeholder="only if Connect fails">
                                                        </div>
                                                    @endif
                                                    @if ($key === 'pinterest')
                                                        <div class="col-12">
                                                            <input type="hidden" name="sandboxField" value="1">
                                                            <label class="form-check mb-0">
                                                                <input class="form-check-input" type="checkbox" name="sandbox" value="1" @checked($pinterestSandbox)>
                                                                <span class="form-check-label text-dark small"><b>My app has Trial access</b> (Pinterest's sandbox): pins are made in Pinterest's test space that only you can see. Untick it once Pinterest gives the app Standard access.</span>
                                                            </label>
                                                        </div>
                                                    @endif
                                                    @if (in_array($key, ['meta', 'tiktok'], true))
                                                        <div class="col-12">
                                                            <input type="hidden" name="statsField" value="1">
                                                            <label class="form-check mb-0">
                                                                <input class="form-check-input" type="checkbox" name="stats" value="1" @checked($stats[$key])>
                                                                @if ($key === 'meta')
                                                                    <span class="form-check-label text-dark small"><b>Read views and reach</b> for Studio &gt; Results. Add <code>read_insights</code> (Page use case) and <code>instagram_manage_insights</code> (Instagram use case) to the app first, or Facebook says "Invalid Scopes"; then press Connect again for each company. Likes, comments and shares are read without it.</span>
                                                                @else
                                                                    <span class="form-check-label text-dark small"><b>Read TikTok stats</b> (views, likes, comments, shares) for Studio &gt; Results. Add the <code>video.list</code> scope (Display API) to the app first; then press Connect again. TikTok gives no numbers for private ("Only me") videos.</span>
                                                                @endif
                                                            </label>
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

        @else
            <div class="alert alert-light border text-dark"><i class="bx bx-info-circle me-1 text-primary" aria-hidden="true"></i>The platform apps and the AI keys are set by an admin.</div>
        @endunless

        {{-- Share to my Facebook profile (the "DS AXIS Facebook Sharer" Chrome extension) --}}
        <div class="card" id="share">
            <div class="card-body">
                <div class="st-bar mb-1">
                    <h5 class="card-title text-dark mb-0"><i class="bx bx-user-circle me-1"></i>Share to my Facebook profile</h5>
                    @if ($share)
                        <span class="push badge {{ ! $share->paired() ? 'bg-light text-dark' : (! $share->enabled ? 'bg-secondary' : ($share->agentOnline() ? 'bg-success' : 'bg-warning text-dark')) }}" id="stShareBadge">
                            {{ ! $share->paired() ? 'Not set up' : (! $share->enabled ? 'Off' : ($share->agentOnline() ? 'Running' : 'Extension not seen lately')) }}
                        </span>
                    @endif
                </div>
                <p class="text-secondary small">When a company's Facebook Page post goes live, the <b>DS AXIS Facebook Sharer</b> Chrome extension shares it to your own Facebook profile with a few words the AI writes in your voice. It does it in your own signed-in Chrome, the way you would by hand (Facebook lets apps post only to Pages, never to a personal profile): it waits a random time after the Page post, shares only in your sharing hours, and never more than your daily limit.</p>
                <p class="text-secondary small">The same extension also posts what you schedule to a <b>Facebook profile</b> account (your own posts, on your Personal account), to your <b>subreddits</b> and, since version 1.18.0, to a <b>TikTok</b> account added with "My TikTok (through the extension)", at the scheduled time while Chrome is open. It needs no app from Facebook, Reddit or TikTok: keep Chrome signed in to them.</p>
                @if (! $share)
                    <div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>Not installed on this server yet (php artisan migrate).</div>
                @else
                    @php
                        $fbBrands = $brands->filter(fn ($b) => $b->accounts->contains('platform', 'facebook'))->pluck('id')->all();
                        $picked = is_array($share->brandIds) ? array_map('intval', $share->brandIds) : null;
                    @endphp
                    <div class="row g-4">
                        <div class="col-lg-5">
                            <div class="st-sub mb-2">1. Install the extension</div>
                            @if ($share->agentVersion && version_compare((string) $share->agentVersion, (string) $shareVersion, '<'))
                                <div class="alert alert-warning py-2 mb-2 text-dark small"><i class="bx bx-error me-1"></i>Your Chrome has version {{ $share->agentVersion }}; the newest is {{ $shareVersion }}. Download it, unzip it over the old folder, then press the reload arrow on it in <code>chrome://extensions</code>. Your key stays.</div>
                            @endif
                            <ol class="st-steps small mb-2">
                                <li><a href="{{ route('studio-share.download') }}">Download the extension</a> (version {{ $shareVersion }}) and unzip it.</li>
                                <li>In Chrome, open <code>chrome://extensions</code>, switch on <b>Developer mode</b>, press <b>Load unpacked</b> and pick the unzipped folder.</li>
                                <li>Press <b>{{ $share->paired() ? 'Make a new key' : 'Make extension key' }}</b> below. Open the extension (the puzzle icon, then DS AXIS Facebook Sharer), paste the key and press <b>Connect</b>.</li>
                                <li>Keep Chrome signed in to Facebook. Facebook in English works best (Facebook &gt; Settings &gt; Language).</li>
                                <li>While it posts, Chrome shows a bar saying the extension "started debugging this browser". That is how its tab stays awake in the background, so videos and boxes load. Leave the bar; it goes away by itself.</li>
                            </ol>
                            <div class="d-flex flex-wrap gap-2">
                                <a class="btn btn-sm btn-primary" href="{{ route('studio-share.download') }}"><i class="bx bx-download me-1"></i>Download extension</a>
                                <button type="button" class="btn btn-sm btn-light" id="stShareToken"><i class="bx bx-key me-1"></i>{{ $share->paired() ? 'Make a new key' : 'Make extension key' }}</button>
                            </div>
                            <div class="st-copy mt-2 d-none" id="stShareKeyBox"><code id="stShareKey"></code><button type="button" class="btn btn-sm btn-light" data-copy="#stShareKey"><i class="bx bx-copy"></i></button></div>
                            <div class="small text-dark mt-2" id="stShareAgent">
                                @if (! $share->paired())
                                    <span class="text-secondary">No key made yet.</span>
                                @else
                                    Extension: {{ $share->agentSeenAt ? 'last seen ' . $share->agentSeenAt->diffForHumans() : 'not connected yet' }}{{ $share->agentVersion ? ' · version ' . $share->agentVersion : '' }} · key ends in {{ $share->agentTokenHint }}
                                    @if (in_array($share->agentState, ['logged_out', 'challenge'], true))<span class="d-block text-danger">{{ $share->agentMessage ?: 'Facebook needs you to sign in again in Chrome.' }}</span>@endif
                                @endif
                            </div>

                            <div class="st-sub mt-4 mb-2">2. Try it without posting</div>
                            <p class="small text-secondary mb-2">The extension opens a Facebook post in Chrome, presses Share, types the words and stops before Post. The tab stays open so you can see it worked.</p>
                            <div class="input-group input-group-sm">
                                <input type="url" class="form-control" id="stShareTestUrl" placeholder="A Facebook post address (empty: the latest Page post)">
                                <button type="button" class="btn btn-light" id="stShareTest"><i class="bx bx-test-tube me-1"></i>Try it</button>
                            </div>
                            <div class="small mt-2" id="stShareTestOut">
                                @if ($share->testResult)
                                    @php $tr = $share->testResult; @endphp
                                    <span class="{{ ! empty($tr['ok']) ? 'text-success' : 'text-danger' }}">Last test ({{ \Carbon\Carbon::parse($tr['at'], 'Asia/Manila')->diffForHumans() }}): {{ ! empty($tr['ok']) ? 'every step worked, nothing was posted.' : ($tr['message'] ?? 'it stopped.') }}</span>
                                @endif
                            </div>
                        </div>
                        <div class="col-lg-7">
                            <form id="stShareForm">
                                <div class="st-sub mb-2">3. How it shares</div>
                                <label class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" name="enabled" value="1" @checked($share->enabled)>
                                    <span class="form-check-label text-dark"><b>Share new Page posts to my profile</b></span>
                                </label>
                                <label class="form-check form-switch mb-3">
                                    <input class="form-check-input" type="checkbox" name="reviewFirst" value="1" @checked($share->reviewFirst)>
                                    <span class="form-check-label text-dark"><b>Let me approve the words first</b> <span class="text-secondary small">(in Studio &gt; Flows; recommended for the first weeks)</span></span>
                                </label>

                                <label class="form-label text-dark small mb-1">Companies whose Page posts are shared</label>
                                <div class="st-share-brands mb-3">
                                    <label class="form-check mb-1"><input class="form-check-input" type="checkbox" name="allBrands" value="1" id="stShareAll" @checked($picked === null)> <span class="form-check-label text-dark small">All companies</span></label>
                                    @foreach ($brands as $b)
                                        <label class="form-check mb-1 st-share-brand"><input class="form-check-input" type="checkbox" name="brandIds[]" value="{{ $b->id }}" @checked($picked === null || in_array($b->id, $picked ?? [], true))>
                                            <span class="form-check-label text-dark small">{{ $b->name }} @unless (in_array($b->id, $fbBrands, true))<span class="text-secondary">(no Facebook Page connected yet)</span>@endunless</span></label>
                                    @endforeach
                                </div>

                                <div class="row g-2">
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark small mb-1">Wait after the Page post (minutes)</label>
                                        <div class="input-group input-group-sm">
                                            <input type="number" class="form-control" name="delayMin" min="5" max="720" value="{{ $share->delayMin }}" aria-label="Shortest wait">
                                            <span class="input-group-text">to</span>
                                            <input type="number" class="form-control" name="delayMax" min="5" max="1440" value="{{ $share->delayMax }}" aria-label="Longest wait">
                                        </div>
                                        <div class="form-text">A random time in this range, so it never looks automatic.</div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark small mb-1">Sharing hours (Philippine time)</label>
                                        <div class="input-group input-group-sm">
                                            <input type="time" class="form-control" name="dayStart" value="{{ $share->dayStart }}" aria-label="From">
                                            <span class="input-group-text">to</span>
                                            <input type="time" class="form-control" name="dayEnd" value="{{ $share->dayEnd }}" aria-label="Until">
                                        </div>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label text-dark small mb-1">At most per day</label>
                                        <input type="number" class="form-control form-control-sm" name="dailyMax" min="1" max="10" value="{{ $share->dailyMax }}">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label text-dark small mb-1">About you, for the AI <span class="text-secondary">(optional)</span></label>
                                        <textarea class="form-control form-control-sm" name="voice" rows="3" maxlength="1500" placeholder="e.g. I'm the founder of anee.io and Dragon Scale Games. Friendly, a bit funny, I write in Taglish. I like to thank my team.">{{ $share->voice }}</textarea>
                                        <div class="form-text">Who you are and how you talk, so the words sound like you.</div>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save sharing settings</button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        </div>

        {{-- Tracked links: short links that count clicks, UTM codes (2026-12-04) --}}
        @include('studio._links-settings')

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
                    <div class="mb-2">
                        <label class="form-label text-dark mb-1">Posts to</label>
                        <input type="hidden" name="platformsField" value="1">
                        <div class="row g-1">
                            @foreach ($platforms as $pk => $pl)
                                <div class="col-6">
                                    <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="platforms[]" value="{{ $pk }}"> <span class="form-check-label text-dark small"><i class="bx {{ $pl['icon'] }}" style="color: {{ $pl['color'] }}"></i> {{ $pl['label'] }}</span></label>
                                </div>
                            @endforeach
                        </div>
                        <div class="form-text text-body-secondary">The Scheduler, the Post library and Page growth show only these. A person's brand posts on your own profiles (Facebook profile, LinkedIn profile); a company on its Pages.</div>
                    </div>
                    <div>
                        <label class="form-label text-dark">Logo</label>
                        <div class="st-brand mb-2">
                            <div class="st-logo has-img" id="stBrandLogoTile"><img id="stBrandLogoImg" alt=""><span id="stBrandLogoLetter"></span></div>
                            <small class="text-secondary" id="stBrandLogoNote"></small>
                        </div>
                        <input type="file" class="form-control" name="logo" accept="image/png,image/jpeg,image/webp,image/svg+xml,image/gif">
                        <div class="form-text text-body-secondary">A square logo on a see-through background (PNG) looks best. SVG files and big pictures are turned into a PNG of up to 1024 px before they are sent.</div>
                        <label class="form-check mt-2 mb-0" id="stBrandLogoClear"><input class="form-check-input" type="checkbox" name="removeLogo" value="1"> <span class="form-check-label text-dark small">Remove the uploaded logo</span></label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-danger me-auto" id="stBrandDelete">Remove</button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- A subreddit (2026-12-09): Reddit posts go out through the Sharer extension --}}
    <div class="modal fade st-modal" id="stRedditModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="stRedditForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bxl-reddit me-2" style="color:#ff4500"></i>Add a subreddit for <span id="stRedditBrand"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="brand">
                    <div class="alert alert-warning small py-2 text-dark">
                        Reddit removes or bans accounts that post ads. Pick your company's own subreddit or profile, and only communities whose rules allow posts like yours; write their rules below so the AI follows them.
                    </div>
                    <div class="mb-2">
                        <label class="form-label text-dark">Subreddit <span class="text-danger">*</span></label>
                        <div class="input-group"><span class="input-group-text">r/</span><input type="text" class="form-control" name="subreddit" maxlength="40" placeholder="aneeio, or u_yourname for your profile" required></div>
                        <div class="form-text text-body-secondary">To post on the Reddit account's own profile, write <code>u_</code> and the username.</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label text-dark">Reddit account that posts <span class="text-danger">*</span></label>
                        <div class="input-group"><span class="input-group-text">u/</span><input type="text" class="form-control" name="username" maxlength="40" required></div>
                        <div class="form-text text-body-secondary">Chrome must be signed in to Reddit as this account; if it is not, the post waits and says so.</div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label text-dark">Post as</label>
                            <select class="form-select" name="postAs"><option value="image">Picture + title</option><option value="text">Text post</option></select>
                        </div>
                        <div class="col-6">
                            <label class="form-label text-dark">Days between posts</label>
                            <input type="number" class="form-control" name="gapDays" min="1" max="60" value="7">
                        </div>
                    </div>
                    <div class="mb-2"><label class="form-label text-dark">Flair <span class="text-secondary">(optional)</span></label><input type="text" class="form-control" name="flair" maxlength="64" placeholder="as the subreddit names it"></div>
                    <div class="mb-0"><label class="form-label text-dark">The subreddit's rules, for the AI <span class="text-secondary">(optional)</span></label><textarea class="form-control" name="notes" rows="3" maxlength="500" placeholder="e.g. No links in the title. Self-promotion only on Saturdays. Questions must end with a question mark."></textarea></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-plus me-1"></i>Add</button>
                </div>
            </form>
        </div>
    </div>

    {{-- My TikTok (2026-12-26): videos go out through the Sharer extension on tiktok.com --}}
    <div class="modal fade st-modal" id="stTiktokModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="stTiktokForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bxl-tiktok me-2" style="color:#111"></i>My TikTok for <span id="stTiktokBrand"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="brand">
                    <p class="text-dark small mb-2">The DS AXIS Facebook Sharer extension posts each video on TikTok's own upload page (TikTok Studio) in your Chrome, so no TikTok developer app is needed and the videos can be public.</p>
                    <div class="mb-2">
                        <label class="form-label text-dark">TikTok username <span class="text-danger">*</span></label>
                        <div class="input-group"><span class="input-group-text">@</span><input type="text" class="form-control" name="username" maxlength="40" placeholder="yourname" required></div>
                        <div class="form-text text-body-secondary">Chrome must be signed in to tiktok.com as this account; if it is not, the post waits and says so. Version 1.18.0 of the extension or newer.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-plus me-1"></i>Add</button>
                </div>
            </form>
        </div>
    </div>

    {{-- A Facebook group (2027-01-02): posts go into it through the Sharer extension, as the signed-in profile --}}
    <div class="modal fade st-modal" id="stGroupModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="stGroupForm">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-group me-2" style="color:#4267b2"></i>Add a Facebook group for <span id="stGroupBrand"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="brand">
                    <p class="text-dark small mb-2">The DS AXIS Facebook Sharer extension writes each scheduled post in the group's own "Write something..." box in your Chrome, as the Facebook profile signed in there. That profile must be a member of the group, and the group must let members post.</p>
                    <div class="mb-2">
                        <label class="form-label text-dark">Group address <span class="text-danger">*</span></label>
                        <input type="url" class="form-control" name="groupUrl" maxlength="300" placeholder="https://www.facebook.com/groups/yourgroup/" required>
                        <div class="form-text text-body-secondary">Open the group in Facebook and copy its address from the address bar.</div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label text-dark">Its name <span class="text-secondary">(optional)</span></label>
                        <input type="text" class="form-control" name="groupName" maxlength="120" placeholder="as you call it, e.g. Veterinary Dentistry Study Group">
                        <div class="form-text text-body-secondary">Shown in the Scheduler. Version 1.22.0 of the extension or newer.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-plus me-1"></i>Add</button>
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
                                <div class="col-6"><label class="form-label text-dark small mb-1">Trivia card look</label><select class="form-select form-select-sm" name="card"><option value="classic">Classic: light card, label tag</option><option value="glass">Glass: dark tinted, timer bar</option><option value="pop">Playful: white card on a ledge</option><option value="pro">Clean: white card, progress line</option><option value="arcade">Game: bold outlines, ribbon label</option><option value="facets">Facets: deep navy, faceted triangles</option></select><div class="form-text text-body-secondary">Glass is tinted with the "Outline / shadow" colour; Accent colours the label, glow and bar. Playful uses Accent and Main colour for the label, highlights and bar; Clean uses Main colour for the line and label, Main to Accent for highlights; Game outlines in "Outline / shadow", the ribbon in Label, highlights and bar in Accent. Facets uses Card for the navy, Main colour and Accent for the triangles and highlights, Label for the eyebrow; its speech bubbles and lower thirds, and the Post designer, take the same look.</div></div>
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
<script>window.STUDIO_SETTINGS = @json($pageData); window.STUDIO_BRANDS = @json($brandRows); window.STUDIO_THEME_MARKS = @json($themeMarks); window.STUDIO_DEFAULT_PLATFORMS = @json(\App\Models\StudioBrand::defaultPlatforms(''));</script>
@include('studio._scripts', ['files' => ['studio-render', 'studio-links']])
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
    // ---------------- share to my Facebook profile ----------------
    const syncAll = () => {
        const all = $('#stShareAll').is(':checked');
        $('.st-share-brand input').prop('disabled', all);
        if (all) $('.st-share-brand input').prop('checked', true);
    };
    $('#stShareAll').on('change', syncAll);
    syncAll();
    $('#stShareForm').on('submit', async function (e) {
        e.preventDefault();
        $('.st-share-brand input').prop('disabled', false);
        const data = $(this).serialize();
        syncAll();
        try { await send(C.routes.shareSave, data, $(this).find('[type=submit]')); setTimeout(() => location.reload(), 700); } catch (x) { /* shown */ }
    });
    $('#stShareToken').on('click', async function () {
        if ($(this).text().indexOf('new key') !== -1 && !(await Studio.confirm('The extension stops working until you paste the new key into it.', { title: 'Make a new key?', ok: 'Make a new key', danger: true }))) return;
        try {
            const res = await send(C.routes.shareToken, {}, $(this));
            $('#stShareKey').text(res.data.token);
            $('#stShareKeyBox').removeClass('d-none');
            $('#stShareAgent').html('<span class="text-dark">Copy this key now (it is shown only once), then paste it into the extension and press Connect.</span>');
        } catch (x) { /* shown */ }
    });

    let shareTimer = null;
    function shareStatus(until) {
        clearTimeout(shareTimer);
        $.getJSON(C.routes.shareStatus).done((res) => {
            const d = res.data || {};
            const t = d.test;
            if (d.testWaiting) {
                $('#stShareTestOut').html('<span class="text-dark"><i class="bx bx-loader-alt bx-spin me-1"></i>' + (d.testRunning ? 'The extension is trying it now…' : 'Waiting for the extension\'s next check (within a minute' + (d.online ? '' : '; it has not checked in lately, so open Chrome') + ')…') + '</span>');
            } else if (t) {
                const steps = (t.steps || []).map((s) => '<li>' + Studio.esc(s) + '</li>').join('');
                $('#stShareTestOut').html('<span class="' + (t.ok ? 'text-success' : 'text-danger') + '">' + (t.ok ? 'Every step worked; nothing was posted. The Facebook tab is left open in Chrome.' : 'It stopped: ' + Studio.esc(t.message || '')) + '</span>'
                    + (steps ? '<ol class="small text-secondary mb-0 mt-1">' + steps + '</ol>' : ''));
            }
            if (d.testWaiting && Date.now() < until) shareTimer = setTimeout(() => shareStatus(until), 4000);
        });
    }
    $('#stShareTest').on('click', async function () {
        try {
            await send(C.routes.shareTest, { url: $('#stShareTestUrl').val().trim() }, $(this));
            shareStatus(Date.now() + 5 * 60 * 1000);
        } catch (x) { /* shown */ }
    });
    if (location.hash === '#share' && document.getElementById('share')) document.getElementById('share').scrollIntoView({ block: 'start' });

    $('#stAiForm').on('submit', async function (e) {
        e.preventDefault();
        try { await send(C.routes.save, $(this).serialize() + '&section=ai', $(this).find('[type=submit]')); setTimeout(() => location.reload(), 600); } catch (x) { /* shown */ }
    });

    // accounts the Sharer extension posts to (2026-12-09): my Facebook profile, a subreddit
    $('[data-ext-add]').on('click', async function () {
        const platform = $(this).data('ext-add');
        if (platform === 'reddit') {
            const f = document.getElementById('stRedditForm');
            f.reset();
            f.elements.brand.value = $(this).data('brand');
            $('#stRedditBrand').text($(this).data('brand-name'));
            $('#stRedditModal').modal('show');
            return;
        }
        if (platform === 'fbgroup') {
            const f = document.getElementById('stGroupForm');
            f.reset();
            f.elements.brand.value = $(this).data('brand');
            $('#stGroupBrand').text($(this).data('brand-name'));
            $('#stGroupModal').modal('show');
            return;
        }
        if (platform === 'tiktok') {
            const f = document.getElementById('stTiktokForm');
            f.reset();
            f.elements.brand.value = $(this).data('brand');
            $('#stTiktokBrand').text($(this).data('brand-name'));
            $('#stTiktokModal').modal('show');
            return;
        }
        try { await send(C.routes.account, { action: 'add', brand: $(this).data('brand'), platform: platform }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });
    $('#stRedditForm').on('submit', async function (e) {
        e.preventDefault();
        try { await send(C.routes.account, $(this).serialize() + '&action=add&platform=reddit', $(this).find('[type=submit]')); location.reload(); } catch (x) { /* shown */ }
    });
    $('#stTiktokForm').on('submit', async function (e) {
        e.preventDefault();
        try { await send(C.routes.account, $(this).serialize() + '&action=add&platform=tiktok', $(this).find('[type=submit]')); location.reload(); } catch (x) { /* shown */ }
    });
    $('#stGroupForm').on('submit', async function (e) {
        e.preventDefault();
        try { await send(C.routes.account, $(this).serialize() + '&action=add&platform=fbgroup', $(this).find('[type=submit]')); location.reload(); } catch (x) { /* shown */ }
    });

    $('[data-disconnect]').on('click', async function () {
        if (!(await Studio.confirm('', { title: 'Disconnect ' + $(this).data('name') + '?', ok: 'Disconnect', danger: true }))) return;
        try { await send(C.routes.account, { id: $(this).data('disconnect'), action: 'disconnect' }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });

    // ---------------- company ----------------
    let brandEditing = {};
    let pickedLogo = null;
    /** The modal's logo tile: the picked file, else the uploaded logo, else the theme's mark, else the initial. */
    function paintBrandLogo() {
        const f = document.getElementById('stBrandForm');
        const own = f.elements.removeLogo.checked ? null : brandEditing.logoUrl;
        const mark = (window.STUDIO_THEME_MARKS || {})[f.elements.themeId.value] || null;
        const url = (pickedLogo && pickedLogo.url) || own || mark;
        const tile = document.getElementById('stBrandLogoTile');
        const img = document.getElementById('stBrandLogoImg');
        tile.classList.toggle('has-img', !!url);
        tile.style.background = url ? '' : '#556ee6';
        tile.style.color = url ? '' : '#fff';
        $('#stBrandLogoLetter').text(url ? '' : ((f.elements.name.value || '').trim().charAt(0).toUpperCase() || 'B'));
        if (url) img.src = url; else img.removeAttribute('src');
        img.hidden = !url;
        $('#stBrandLogoNote').text(pickedLogo ? 'The new logo. It is saved when you press Save.'
            : own ? 'The uploaded logo.'
            : mark ? 'No logo uploaded: the theme\'s mark stands in for it.'
            : 'No logo: the initials stand in for it.');
        $('#stBrandLogoClear').toggle(!!brandEditing.logoUrl && !pickedLogo);
    }
    $('[data-brand-edit]').on('click', function () {
        const id = $(this).data('brand-edit');
        const b = id ? window.STUDIO_BRANDS[id] : {};
        brandEditing = b;
        if (pickedLogo) URL.revokeObjectURL(pickedLogo.url);
        pickedLogo = null;
        const f = document.getElementById('stBrandForm');
        f.reset();
        ['id', 'name', 'website', 'themeId', 'description', 'defaultHashtags'].forEach((k) => (f.elements[k].value = b[k] || ''));
        const using = id ? (b.platforms || []) : (window.STUDIO_DEFAULT_PLATFORMS || []);
        $(f).find('[name="platforms[]"]').each(function () { this.checked = using.indexOf(this.value) !== -1; });
        $('#stBrandTitle').text(id ? (b.personal ? 'Edit your personal account' : 'Edit ' + b.name) : 'Add a company');
        $('#stBrandDelete').toggle(!!id && !b.personal); // (2026-12-31) a personal account stays
        paintBrandLogo();
        $('#stBrandModal').modal('show');
    });
    $('#stBrandForm').on('change', '[name=themeId], [name=removeLogo]', paintBrandLogo);
    $('#stBrandForm').on('input', '[name=name]', paintBrandLogo);
    $('#stBrandForm').on('change', '[name=logo]', async function () {
        if (pickedLogo) URL.revokeObjectURL(pickedLogo.url);
        pickedLogo = null;
        const file = this.files && this.files[0];
        if (file) {
            try {
                const ready = await logoForUpload(file);
                pickedLogo = { file: ready, url: URL.createObjectURL(ready) };
            } catch (err) {
                this.value = '';
                toastr.error(err.message, 'Logo');
            }
        }
        paintBrandLogo();
    });
    /**
     * The logo as the server takes it (PNG, JPG or WebP, at most 2 MB): an SVG,
     * a GIF or a big picture is drawn into a PNG of up to 1024 px, keeping a
     * see-through background.
     */
    async function logoForUpload(file) {
        const MAX = 1024;
        const svg = file.type === 'image/svg+xml' || /\.svg$/i.test(file.name);
        const url = URL.createObjectURL(file);
        let im;
        try {
            im = await new Promise((resolve, reject) => {
                const i = new Image();
                i.onload = () => resolve(i);
                i.onerror = () => reject(new Error('That file is not a picture the browser can open. Use a PNG, JPG, WebP or SVG logo.'));
                i.src = url;
            });
        } finally {
            setTimeout(() => URL.revokeObjectURL(url), 0);
        }
        let w = im.naturalWidth, h = im.naturalHeight;
        if (!w || !h) { w = MAX; h = MAX; }
        const plain = ['image/png', 'image/jpeg', 'image/webp'].indexOf(file.type) !== -1;
        if (plain && !svg && Math.max(w, h) <= MAX && file.size <= 1.8 * 1024 * 1024) return file;
        const k = svg ? MAX / Math.max(w, h) : Math.min(1, MAX / Math.max(w, h));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(w * k));
        canvas.height = Math.max(1, Math.round(h * k));
        canvas.getContext('2d').drawImage(im, 0, 0, canvas.width, canvas.height);
        const blob = (type, q) => new Promise((resolve) => canvas.toBlob(resolve, type, q));
        let out = await blob('image/png');
        if (out && out.size > 1.9 * 1024 * 1024) out = await blob('image/webp', 0.92);
        if (!out) throw new Error('The logo could not be prepared in this browser. Save it as a PNG and pick that.');
        if (out.size > 2 * 1024 * 1024) throw new Error('The logo is still over 2 MB after shrinking it. Use a simpler picture.');
        const base = (file.name || 'logo').replace(/\.[^.]+$/, '') || 'logo';
        return new File([out], base + (out.type === 'image/webp' ? '.webp' : '.png'), { type: out.type });
    }
    $('#stBrandForm').on('submit', async function (e) {
        e.preventDefault();
        const data = new FormData(this);
        data.delete('logo');
        if (pickedLogo) data.append('logo', pickedLogo.file, pickedLogo.file.name);
        data.append('action', 'save');
        try { await send(C.routes.brand, data, $(this).find('[type=submit]')); location.reload(); } catch (x) { /* shown */ }
    });
    $('#stBrandDelete').on('click', async function () {
        const f = document.getElementById('stBrandForm');
        if (!(await Studio.confirm('', { title: 'Remove ' + f.elements.name.value + ' and disconnect its accounts?', ok: 'Remove', danger: true }))) return;
        try { await send(C.routes.brand, { id: f.elements.id.value, action: 'delete' }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });

    // ---------------- themes ----------------
    const sample = (theme, variant) => ({
        id: 'pv-' + variant, type: 'text', start: 0, in: 0, out: 6, speed: 1,
        box: variant === 'trivia' ? { x: 0.5, y: 0.36, w: 0.86, rot: 0 } : variant === 'title' ? { x: 0.5, y: 0.14, w: 0.9, rot: 0 } : { x: 0.45, y: 0.82, w: 0.8, rot: 0 },
        text: { variant, themeId: theme.id, size: 1, label: variant === 'trivia' ? theme.triviaLabel : variant === 'lower' ? @json($lowerName) : '', body: variant === 'trivia' ? 'Rice plants are a type of *grass*, related to wheat and corn.' : variant === 'title' ? 'Did *you* know?' : 'Founder, Dragon Scale', answer: '' },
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
        f.elements.card.value = (t.style && ['glass', 'pop', 'pro', 'arcade', 'facets'].indexOf(t.style.card) !== -1) ? t.style.card : 'classic';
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
        if (!editing || !(await Studio.confirm('', { title: 'Remove the theme ' + editing.name + '?', ok: 'Remove', danger: true }))) return;
        try { await send(C.routes.theme, { id: editing.id, action: 'delete' }, $(this)); location.reload(); } catch (x) { /* shown */ }
    });
});
</script>
@endsection
