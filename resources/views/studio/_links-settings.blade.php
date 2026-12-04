{{-- Studio > Settings > Links (2026-12-04): short links that count clicks, UTM codes, the short address.
     Saved by StudioLinkController@settings; the page's script is public/studio-app/js/studio-links.js. --}}
@php
    $lkReady = \App\Services\Studio\StudioLinks::installed();
    $lkBase = \App\Services\Studio\StudioLinks::base();
    $lkSaved = \App\Models\StudioSetting::get('links.base');
    $lkAppHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'this app';
    $lkHosts = $lkReady ? \App\Services\Studio\StudioLinks::companyHosts() : [];
@endphp
<div class="card" id="links">
    <div class="card-body">
        <div class="st-bar mb-1">
            <h5 class="card-title text-dark mb-0"><i class="bx bx-link me-1"></i>Tracked links</h5>
            @if ($lkReady)
                <span class="push badge {{ \App\Services\Studio\StudioLinks::enabled() ? 'bg-success' : 'bg-secondary' }}" id="stLinksBadge">{{ \App\Services\Studio\StudioLinks::enabled() ? 'On' : 'Off' }}</span>
            @endif
        </div>
        <p class="text-secondary small">Every link in a post that goes out from the Studio is sent as a short link that counts who clicks it, then takes them on to the page. Links to a company's own website also get UTM codes, so Google Analytics on that website sees which post and platform each visit came from. The clicks are on <a href="{{ route('studio-analytics.index') }}">Studio &gt; Results</a>. Facebook's link preview opens every link once when a post goes out: it is not counted as a click.</p>
        @if (! $lkReady)
            <div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>Not installed on this server yet (php artisan migrate).</div>
        @else
            <form id="stLinksForm" data-url="{{ route('studio-links.settings') }}">
                <div class="row g-4">
                    <div class="col-lg-6">
                        <label class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1" @checked(\App\Services\Studio\StudioLinks::enabled())>
                            <span class="form-check-label text-dark"><b>Shorten the links in posts</b> <span class="text-secondary small">(and count the clicks)</span></span>
                        </label>
                        <label class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" name="utm" value="1" @checked(\App\Services\Studio\StudioLinks::utmOn())>
                            <span class="form-check-label text-dark"><b>Add UTM codes</b> to links to a company website</span>
                        </label>
                        <div class="small text-secondary mb-1">For example <code>utm_source=facebook&amp;utm_medium=social&amp;utm_campaign=studio-123&amp;utm_content=aneeio</code>. A link that already has a <code>utm_source</code> is left as it is.</div>
                        <div class="small text-dark">
                            Company websites:
                            @forelse ($lkHosts as $h)<span class="badge bg-light text-dark me-1">{{ $h }}</span>@empty<span class="text-secondary">none yet: add each company's website above (Edit).</span>@endforelse
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <label class="form-label text-dark small mb-1" for="stLinksBase">Short link address <span class="text-secondary">(optional)</span></label>
                        <input type="url" class="form-control form-control-sm" id="stLinksBase" name="base" value="{{ $lkSaved }}" placeholder="https://go.anee.io" maxlength="120">
                        <div class="form-text text-body-secondary">Empty: the links use this app's own address ({{ $lkAppHost }}). For a short one of your own, first add a subdomain such as <b>go.anee.io</b> to this app in Laravel Cloud (Domains) and point its DNS there as Laravel Cloud shows; once it opens, save it here. It is checked before it is saved.</div>
                        <div class="st-copy mt-2"><code id="stLinksSample">{{ $lkBase }}/go?c=Ab3xY7q</code></div>
                    </div>
                </div>
                <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save link settings</button>
            </form>
        @endif
    </div>
</div>
