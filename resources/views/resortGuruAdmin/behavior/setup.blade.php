@extends('layouts.master')

@section('title') Visitor behavior: tracking setup @endsection

@section('content')
@include('resortGuruAdmin.behavior._head', ['noRange' => true, 'res' => $status])

@php
    $st = ($status['ok'] ?? false) ? $status['data'] : null;
    $settingsUrl = route('resort-guru-settings.index');
    $live = \App\Support\RgInsights::liveUrl();
    $lastView = $st && $st['last_view_at'] ? \Carbon\Carbon::parse($st['last_view_at'], 'UTC')->setTimezone('Asia/Manila') : null;
    // [state, title, what it is] ; state: ok, warn, todo, info
    $badge = [
        'ok' => ['bg-success', 'bx-check', 'Working'],
        'warn' => ['bg-warning', 'bx-error', 'Check this'],
        'todo' => ['bg-danger', 'bx-x', 'Not set up'],
        'info' => ['bg-secondary', 'bx-info-circle', 'Optional'],
    ];
    $recState = !$st ? 'todo' : (!$st['tables'] || !$st['behavior_enabled'] ? 'todo' : ($st['collecting'] && $st['views_24h'] > 0 ? 'ok' : 'warn'));
@endphp

<style>
    .bh-step { border-left: 3px solid #e3e6ef; padding: .2rem 0 .2rem 1rem; }
    .bh-step + .bh-step { margin-top: 1.4rem; }
    .bh-step h5 { margin-bottom: .35rem; }
    .bh-step ol, .bh-step ul { padding-left: 1.2rem; margin-bottom: .4rem; }
    .bh-step li { margin-bottom: .2rem; }
    .bh-step code { white-space: nowrap; }
</style>

<div class="row g-3">
    <div class="col-xl-4 order-xl-2">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title mb-3">At a glance</h5>
                @foreach([
                    ['Visitor behavior (this admin)', $recState],
                    ['Connection to the site', ($status['ok'] ?? false) ? 'ok' : 'todo'],
                    ['Google Analytics 4', $st && $st['ga4'] ? 'ok' : 'todo'],
                    ['Microsoft Clarity', $st && $st['clarity'] ? 'ok' : 'todo'],
                    ['Search Console verification', $st && $st['verify_google'] ? 'ok' : 'warn'],
                    ['Search Console in this admin', $gscConfigured ? 'ok' : 'todo'],
                    ['Bing Webmaster Tools', $st && $st['verify_bing'] ? 'ok' : 'info'],
                ] as [$label, $s])
                    <div class="d-flex justify-content-between align-items-center py-2 border-bottom">
                        <span>{{ $label }}</span>
                        <span class="badge {{ $badge[$s][0] }}"><i class="bx {{ $badge[$s][1] }}"></i> {{ $badge[$s][2] }}</span>
                    </div>
                @endforeach
                @if($st)
                    <dl class="row small mb-0 mt-3">
                        <dt class="col-6 text-muted fw-normal">Site</dt><dd class="col-6 text-truncate">{{ $st['url'] }} ({{ $st['app_env'] }})</dd>
                        <dt class="col-6 text-muted fw-normal">Recording on this site</dt><dd class="col-6">{{ $st['collecting'] ? 'yes' : 'no' }}</dd>
                        <dt class="col-6 text-muted fw-normal">Last 24 hours</dt><dd class="col-6">{{ number_format($st['sessions_24h']) }} visits, {{ number_format($st['views_24h']) }} pages</dd>
                        <dt class="col-6 text-muted fw-normal">Last page recorded</dt><dd class="col-6">{{ $lastView ? $lastView->diffForHumans() : 'none yet' }}</dd>
                        <dt class="col-6 text-muted fw-normal">Own domain</dt><dd class="col-6">{{ $st['canonical_host'] ?: 'not set' }}</dd>
                    </dl>
                @endif
            </div>
        </div>
    </div>

    <div class="col-xl-8 order-xl-1">
        <div class="card">
            <div class="card-body">
                <div class="bh-step">
                    <h5><span class="badge {{ $badge[$recState][0] }} me-1"><i class="bx {{ $badge[$recState][1] }}"></i></span> 1. Visitor behavior, recorded by the site itself</h5>
                    <p class="mb-2">Every tab here comes from this. The site records page views, engaged time, scroll depth, the sections people read, clicks for the heatmaps and the main actions in its own database. No cookies, no IP addresses, no names: a visitor is a random id kept in their browser. It runs on the live site only, and skips bots.</p>
                    @if(!$st)
                        <p class="text-danger mb-1">The site did not answer, so nothing can be checked. See step 2.</p>
                    @elseif(!$st['tables'])
                        <p class="text-danger mb-1">The tables are missing on {{ $st['url'] }}: deploy the latest site code (Laravel Cloud runs the migration).</p>
                    @elseif(!$st['behavior_enabled'])
                        <p class="text-danger mb-1">Switched off in <a href="{{ $settingsUrl }}#rg-settings-tab-analytics">Settings > Analytics</a> ("Record visitor behavior"). Turn it on, then run <code>php artisan rg:cloud-sync-db</code> so the live site sees it.</p>
                    @elseif(!$st['collecting'])
                        <p class="text-warning mb-1">{{ $st['url'] }} is not the live site ({{ $st['app_env'] }}), so it does not record. Use the "Live site" switch at the top to read the live site.</p>
                    @elseif($st['views_24h'] === 0)
                        <p class="text-warning mb-1">On, but no pages were recorded in the last 24 hours. Open the site in a normal browser window and check again in a minute.</p>
                    @else
                        <p class="text-success mb-1">Working: {{ number_format($st['views_24h']) }} pages recorded in the last 24 hours.</p>
                    @endif
                    <p class="bh-help mb-0">Keep the team out of the numbers: open <code>{{ $live }}/?rg_notrack=1</code> once in each browser you use (<code>?rg_notrack=0</code> undoes it). Old records are deleted by themselves: clicks after 120 days, the rest after 400 days.</p>
                </div>

                <div class="bh-step">
                    <h5><span class="badge {{ ($status['ok'] ?? false) ? 'bg-success' : 'bg-danger' }} me-1"><i class="bx {{ ($status['ok'] ?? false) ? 'bx-check' : 'bx-x' }}"></i></span> 2. Connection between this admin and the site</h5>
                    <p class="mb-2">The live site keeps its records in its own database, so this admin asks the site for each report with a shared key.</p>
                    <ul>
                        <li>Key: {{ $keySet ? 'set' : 'missing' }}. Both apps already share the inquiry key (<code>RG_INQUIRY_KEY</code> here, <code>RG_MOTHER_INQUIRY_KEY</code> on the site), and that is used when <code>RG_INSIGHTS_KEY</code> is empty. For a separate key, set the same <code>RG_INSIGHTS_KEY</code> on both.</li>
                        <li>Site address: <code>RG_INSIGHTS_URL</code> here (now {{ $siteUrl }}). On the live admin it falls back to {{ $live }}.</li>
                        <li>Heatmaps load the real page inside this admin. The site allows that only for the admin's own address: it reads it from <code>RG_MOTHER_INQUIRY_URL</code>, or set <code>RG_ADMIN_ORIGINS</code> on the site (for example <code>{{ rtrim(url('/'), '/') }}</code>).</li>
                    </ul>
                </div>

                <div class="bh-step">
                    <h5><span class="badge {{ $st && $st['ga4'] ? 'bg-success' : 'bg-danger' }} me-1"><i class="bx {{ $st && $st['ga4'] ? 'bx-check' : 'bx-x' }}"></i></span> 3. Google Analytics 4 @if($st && $st['ga4'])<small class="text-muted">{{ implode(', ', $st['ga4']) }}</small>@endif</h5>
                    <p class="mb-2">For Google's own reports, audiences and ads. The site sends GA4 the same actions it records here.</p>
                    <ol>
                        <li>At <a href="https://analytics.google.com" target="_blank" rel="noopener">analytics.google.com</a>: Admin > Create > Property, then a <strong>Web</strong> data stream for <code>{{ $live }}</code>. Keep Enhanced measurement on.</li>
                        <li>Copy the Measurement ID (starts with <code>G-</code>) into <a href="{{ $settingsUrl }}#rg-settings-tab-analytics">Settings > Analytics</a> and save.</li>
                        <li>Run <code>php artisan rg:cloud-sync-db</code> from the site's folder so the live site gets it.</li>
                        <li>In GA4, Admin > Custom definitions: add event-scoped dimensions <code>label</code> and <code>page_type</code>. Each page also sends its type as the content group.</li>
                        <li>Admin > Events: mark <code>trip_created</code>, <code>plan_trip_click</code>, <code>sign_up_submit</code> and <code>inquiry_submit</code> as key events.</li>
                        <li>Link GA4 to Search Console (Admin > Product links) so the search queries show next to the visits.</li>
                    </ol>
                    <p class="bh-help mb-0">Events the site sends: search, search_select, search_no_results, plan_trip_click, planner_step, planner_destination, trip_created, save_to_trip, sign_up_click, sign_up_submit, sign_in_click, list_business_click, inquiry_submit, outbound, share, video_play, map_province, scroll_depth, section_view, page_read, rage_click.</p>
                </div>

                <div class="bh-step">
                    <h5><span class="badge {{ $st && $st['clarity'] ? 'bg-success' : 'bg-danger' }} me-1"><i class="bx {{ $st && $st['clarity'] ? 'bx-check' : 'bx-x' }}"></i></span> 4. Microsoft Clarity (free session recordings) @if($st && $st['clarity'])<small class="text-muted">{{ $st['clarity'] }}</small>@endif</h5>
                    <p class="mb-2">The heatmaps here are the site's own. Clarity adds screen recordings of real visits, which this admin does not keep.</p>
                    <ol class="mb-0">
                        <li>At <a href="https://clarity.microsoft.com" target="_blank" rel="noopener">clarity.microsoft.com</a> add a project for <code>{{ $live }}</code>.</li>
                        <li>Copy the project ID (Settings > Overview, about 10 letters) into <a href="{{ $settingsUrl }}#rg-settings-tab-analytics">Settings > Analytics</a>, then run <code>php artisan rg:cloud-sync-db</code>.</li>
                        <li>Optional: in Clarity, Settings > Setup, connect it to Google Analytics.</li>
                    </ol>
                </div>

                <div class="bh-step" id="gsc">
                    <h5><span class="badge {{ $st && $st['verify_google'] ? 'bg-success' : 'bg-warning' }} me-1"><i class="bx {{ $st && $st['verify_google'] ? 'bx-check' : 'bx-error' }}"></i></span> 5. Google Search Console</h5>
                    <p class="mb-2">What people searched on Google before they came, and where the site ranks.</p>
                    <ol>
                        <li>At <a href="https://search.google.com/search-console" target="_blank" rel="noopener">search.google.com/search-console</a> add the site. A <strong>Domain</strong> property (all addresses of the domain) is verified with a DNS TXT record at the domain registrar. A <strong>URL prefix</strong> property can use the HTML tag: paste it in <a href="{{ $settingsUrl }}#rg-settings-tab-verification">Settings > Search verification</a>, run <code>php artisan rg:cloud-sync-db</code>, then press Verify.
                            @if(!($st && $st['verify_google']))<br><span class="bh-muted">No Google tag or file is set on the site. A DNS verification cannot be seen from here, so ignore this if you used DNS.</span>@endif
                        </li>
                        <li>Sitemaps > add <code>{{ $live }}/sitemap.xml</code>.</li>
                        <li>To see the data in this admin (Search Console tab): in <a href="https://console.cloud.google.com" target="_blank" rel="noopener">Google Cloud</a> make a project, turn on the <strong>Google Search Console API</strong>, create a <strong>service account</strong> and download a JSON key.</li>
                        <li>In Search Console, Settings > Users and permissions > Add user: the service account's email, Restricted.</li>
                        <li>Put the key in this admin's environment as <code>RG_GSC_CREDENTIALS</code> (the JSON, its base64, or a file path). <code>RG_GSC_PROPERTY</code> is optional (<code>sc-domain:touristguide.ph</code> or <code>https://touristguide.ph/</code>).</li>
                    </ol>
                    <p class="mb-0">
                        @if($gscConfigured)
                            <span class="text-success"><i class="bx bx-check"></i> Key set for <code>{{ $gscEmail }}</code>.</span> <a href="{{ route('resort-guru-behavior.search') }}">Open the Search Console tab</a>.
                        @else
                            <span class="text-danger"><i class="bx bx-x"></i> No key in this admin yet.</span>
                        @endif
                    </p>
                </div>

                <div class="bh-step">
                    <h5><span class="badge {{ $st && $st['verify_bing'] ? 'bg-success' : 'bg-secondary' }} me-1"><i class="bx {{ $st && $st['verify_bing'] ? 'bx-check' : 'bx-info-circle' }}"></i></span> 6. Bing Webmaster Tools (optional)</h5>
                    <p class="mb-0">At <a href="https://www.bing.com/webmasters" target="_blank" rel="noopener">bing.com/webmasters</a> choose "Import from Google Search Console" once step 5 is done. It also feeds DuckDuckGo and Yahoo.</p>
                </div>

                <div class="bh-step">
                    <h5><span class="badge bg-secondary me-1"><i class="bx bx-info-circle"></i></span> 7. Privacy page</h5>
                    <p class="mb-0">Say on the privacy page that the site measures visits (pages, time, scrolling and clicks, without cookies or IP addresses), and name Google Analytics and Microsoft Clarity once they are on. Clarity's terms ask for that.</p>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
