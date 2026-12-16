@extends('layouts.master')

@section('title') TouristGuidePh Settings @endsection

@section('content')
@component('components.breadcrumb')
@slot('li_1') TouristGuidePh @endslot
@slot('title') Settings @endslot
@endcomponent

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif
@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif
@if(session('warning'))
    <div class="alert alert-warning alert-dismissible fade show"><i class="bx bx-error me-1"></i>{{ session('warning') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif

{{-- Each row in rg_settings carries a `group` column. We render one
     tab per group with a Bootstrap nav-tabs control + tab-content
     panels below. The Frontend tab is populated by the
     App\Support\RgFrontend helper on first access (it self-seeds an
     `rg_frontend_url` row in rg_settings if missing). --}}

@php
    // Friendlier display labels for known group keys; the rest fall
    // through to a title-cased version of the raw group name.
    $labels = [
        'frontend' => 'Frontend',
        'pricing' => 'Pricing',
        'listing' => 'Listing',
        'general' => 'General',
        'integrations' => 'Integrations',
        'ai' => 'AI',
        'seo' => 'SEO',
        'email' => 'Email',
        'media' => 'Media',
        'bidding' => 'Bidding',
        'verification' => 'Search verification',
        'analytics' => 'Analytics',
        'ads' => 'Ads',
    ];
    $tabIcons = [
        'frontend' => 'bx-link-external',
        'pricing' => 'bx-dollar',
        'listing' => 'bx-list-ul',
        'general' => 'bx-cog',
        'integrations' => 'bx-plug',
        'ai' => 'bx-brain',
        'seo' => 'bx-search-alt',
        'email' => 'bx-envelope',
        'media' => 'bx-image',
        'bidding' => 'bx-trending-up',
        'verification' => 'bx-badge-check',
        'analytics' => 'bx-line-chart',
        'ads' => 'bx-purchase-tag',
    ];
    // code-like fields (verification codes, tracking IDs, ads.txt lines) are shown in monospace
    $isCode = fn ($row) => str_starts_with($row->key, 'verify_') || str_starts_with($row->key, 'analytics_') || str_starts_with($row->key, 'ads_');
    $frontendBase = rtrim(\App\Support\RgFrontend::url(), '/');
    // settings that are a choice between fixed values
    $selectOptions = [
        'ads_mode' => [
            'placeholder' => 'Placeholder: grey "Advertisement" boxes, no ads yet',
            'adsense' => 'Google AdSense: live ads',
            'off' => 'Off: no ads and no boxes',
        ],
    ];
    // Sort so "frontend" sits first — it's the most-actionable + new.
    $groupKeys = $grouped->keys()->all();
    // the site-launch tabs come right after it, the rest alphabetically
    $firstTabs = ['frontend', 'verification', 'analytics', 'ads'];
    usort($groupKeys, function ($a, $b) use ($firstTabs) {
        $ia = array_search($a, $firstTabs, true);
        $ib = array_search($b, $firstTabs, true);
        if ($ia !== false || $ib !== false) return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
        return strcmp($a, $b);
    });
@endphp

<form action="{{ route('resort-guru-settings.update') }}" method="POST">
    @csrf

    <div class="card">
        <div class="card-body">
            <ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist">
                @foreach($groupKeys as $i => $group)
                    @php
                        $label = $labels[$group] ?? ucwords(str_replace('_', ' ', $group));
                        $icon = $tabIcons[$group] ?? 'bx-cog';
                    @endphp
                    <li class="nav-item">
                        <a class="nav-link {{ $i === 0 ? 'active' : '' }}"
                           data-bs-toggle="tab" href="#rg-settings-tab-{{ $group }}" role="tab">
                            <i class="bx {{ $icon }} align-middle me-1"></i>
                            <span>{{ $label }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="tab-content">
                @foreach($groupKeys as $i => $group)
                    <div class="tab-pane fade {{ $i === 0 ? 'show active' : '' }}"
                         id="rg-settings-tab-{{ $group }}" role="tabpanel">
                        @if($group === 'verification')
                            <div class="alert alert-info small mb-3">
                                <div class="fw-semibold mb-1"><i class="bx bx-info-circle me-1"></i>Getting the site into Google and Bing</div>
                                <ol class="mb-2 ps-3">
                                    <li>In <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a>, add the site as a <strong>URL prefix</strong> property, choose <strong>HTML tag</strong> and paste the code (or the whole tag) below. A <strong>Domain</strong> property is verified with a DNS TXT record at the domain registrar instead.</li>
                                    <li>Save, then press <strong>Verify</strong> in Search Console. The public site picks up changes within about 5 minutes.</li>
                                    <li>Submit the sitemap in Search Console: <code>sitemap.xml</code>. Bing Webmaster Tools can import the site from Search Console.</li>
                                </ol>
                                <div class="d-flex flex-wrap gap-2">
                                    <a class="btn btn-sm btn-outline-primary" href="{{ $frontendBase }}/sitemap.xml" target="_blank" rel="noopener"><i class="bx bx-sitemap me-1"></i>sitemap.xml</a>
                                    <a class="btn btn-sm btn-outline-primary" href="{{ $frontendBase }}/robots.txt" target="_blank" rel="noopener"><i class="bx bx-bot me-1"></i>robots.txt</a>
                                    <a class="btn btn-sm btn-outline-primary" href="{{ $frontendBase }}/ads.txt" target="_blank" rel="noopener"><i class="bx bx-purchase-tag me-1"></i>ads.txt</a>
                                </div>
                                <div class="mt-2 text-muted">The live site on Laravel Cloud reads its own copy of these settings: they reach it with <code>php artisan rg:cloud-sync-db</code> from the frontend project (or set <code>RG_VERIFY_GOOGLE</code>, <code>RG_GA4_ID</code> in the Cloud environment).</div>
                            </div>
                        @elseif($group === 'ads')
                            <div class="alert alert-info small mb-3">
                                <div class="fw-semibold mb-1"><i class="bx bx-info-circle me-1"></i>Showing Google AdSense ads</div>
                                <ol class="mb-2 ps-3">
                                    <li>Paste your <strong>AdSense publisher ID</strong> (or the AdSense code snippet) and save. The site then carries the <code>google-adsense-account</code> tag and <code>/ads.txt</code> has the Google line, so in AdSense &gt; Sites you can add the site and ask for review while the mode is still Placeholder or Off.</li>
                                    <li>Once AdSense approves the site, either turn on <strong>Auto ads</strong> (Google places the ads), or create ad units in AdSense &gt; Ads &gt; By ad unit (Display for the banner and sidebar places, In-article for the places inside articles) and paste each unit's code into its field. Only the slot number is kept.</li>
                                    <li>Set <strong>Ads mode</strong> to Google AdSense and save. Ads never show on sign in, member, admin, preview or live-editor pages, or on the List your business form.</li>
                                </ol>
                                <div class="text-muted">The live site gets these settings with <code>php artisan rg:cloud-sync-db</code> from the frontend project. Changes show within about 5 minutes.</div>
                            </div>
                        @elseif($group === 'analytics')
                            <div class="alert alert-info small mb-3">
                                <i class="bx bx-info-circle me-1"></i>
                                Paste the ID, or the whole snippet the provider gives you: only the ID is kept. Tracking loads on the live (production) site only, never on member, admin, preview or live-editor pages. Use either the GA4 ID or a Tag Manager container that loads GA4, not both. Mention analytics and cookies on the Privacy page.
                            </div>
                        @endif
                        <div class="row g-3">
                            @foreach($grouped[$group] as $row)
                                @php
                                    // Frontend URL gets a full-width row with extra
                                    // formatting because it is the most-impactful
                                    // setting on this whole page.
                                    $isFullWidth = $row->key === 'rg_frontend_url' || $row->type === 'text';
                                @endphp
                                <div class="{{ $isFullWidth ? 'col-12' : 'col-md-6' }}">
                                    <label class="form-label">
                                        {{ $row->label }}
                                        <code class="ms-2 text-muted small">{{ $row->key }}</code>
                                    </label>
                                    @if(isset($selectOptions[$row->key]))
                                        <select name="{{ $row->key }}" class="form-select">
                                            @foreach($selectOptions[$row->key] as $optValue => $optLabel)
                                                <option value="{{ $optValue }}" {{ (string) $row->value === (string) $optValue ? 'selected' : '' }}>{{ $optLabel }}</option>
                                            @endforeach
                                        </select>
                                    @elseif($row->type === 'text')
                                        <textarea name="{{ $row->key }}" class="form-control" rows="{{ $isCode($row) ? 4 : 3 }}"
                                                  @if($isCode($row)) spellcheck="false" style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .8125rem;" @endif>{{ $row->value }}</textarea>
                                    @elseif($row->type === 'bool')
                                        <select name="{{ $row->key }}" class="form-select">
                                            <option value="1" {{ $row->value == '1' ? 'selected' : '' }}>Yes</option>
                                            <option value="0" {{ $row->value == '0' ? 'selected' : '' }}>No</option>
                                        </select>
                                    @elseif($row->type === 'int')
                                        <input type="number" name="{{ $row->key }}" value="{{ $row->value }}" class="form-control">
                                    @else
                                        <input type="text" name="{{ $row->key }}" value="{{ $row->value }}" class="form-control"
                                               @if($row->key === 'rg_frontend_url')
                                                   placeholder="http://localhost:8001"
                                                   spellcheck="false"
                                                   style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;"
                                               @elseif($isCode($row))
                                                   spellcheck="false" autocomplete="off"
                                                   style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;"
                                               @endif>
                                    @endif
                                    @if($row->help_text)
                                        <small class="text-muted d-block mt-1">{{ $row->help_text }}</small>
                                    @endif
                                    @if($row->key === 'rg_frontend_url')
                                        <div class="alert alert-info py-2 px-3 mt-2 mb-0 small">
                                            <i class="bx bx-info-circle me-1"></i>
                                            Set this to the URL where you can reach the public Resort Guru PH frontend in a browser.
                                            <strong>Do not include a trailing slash.</strong> This value powers the Live Editor preview iframe,
                                            every "View live" button, the URL slug previews on the create / edit page forms, and the schema
                                            validator.
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <div class="text-end mb-4">
        <button type="submit" class="btn btn-primary"><i class="bx bx-save"></i> Save All Settings</button>
    </div>
</form>
@endsection

@section('script')
<script>
// open the tab a link points at (e.g. #rg-settings-tab-analytics from Visitor Behavior > Tracking setup)
(function () {
    var h = location.hash;
    if (!h || h.indexOf('#rg-settings-tab-') !== 0) return;
    var a = document.querySelector('a[data-bs-toggle="tab"][href="' + h + '"]');
    if (a && window.bootstrap && bootstrap.Tab) bootstrap.Tab.getOrCreateInstance(a).show();
})();
</script>
@endsection
