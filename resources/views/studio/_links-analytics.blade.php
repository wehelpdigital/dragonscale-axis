{{-- Studio > Results > Link clicks (2026-12-04): clicks on the short links in posts and shares.
     Data: /studio-links-data (StudioLinkController@data); drawn by public/studio-app/js/studio-links.js,
     which follows the page's period, company and platform pickers. --}}
<style>
    #studio #slCard .sl-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .75rem; margin-bottom: 1.1rem; }
    #studio #slCard .sl-kpi { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: .7rem .9rem; min-width: 0; }
    #studio #slCard .sl-kpi small { display: block; font-size: .74rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #studio #slCard .sl-kpi b { display: block; font-size: 1.3rem; line-height: 1.25; }
    #studio #slCard .sl-chart { min-height: 240px; }
    #studio #slCard .sl-mini { display: flex; justify-content: space-between; gap: .5rem; font-size: .82rem; padding: .3rem 0; border-bottom: 1px solid var(--bs-border-color); }
    #studio #slCard .sl-mini:last-child { border-bottom: 0; }
    #studio #slCard .sl-chips { display: flex; flex-wrap: wrap; gap: .25rem; margin-top: .2rem; }
    #studio #slCard .sl-chips .sa-pl { width: 1.15rem; height: 1.15rem; font-size: .7rem; border-radius: .3rem; }
    #studio #slCard .sl-table td, #studio #slCard .sl-table th { font-size: .8rem; }
    @media (max-width: 767.98px) { #studio #slCard .sl-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>
<div class="card" id="slCard" data-url="{{ route('studio-links.data') }}" data-settings="{{ route('studio-settings.index') }}#links"
     data-groups="{{ \Illuminate\Support\Facades\Route::has('studio-groups.index') ? route('studio-groups.index') : '' }}">
    <div class="card-body">
        <div class="st-bar mb-1">
            <h5 class="card-title text-dark mb-0"><i class="bx bx-link me-1"></i>Link clicks</h5>
            <small class="text-secondary push" id="slNote"></small>
        </div>
        <p class="text-secondary small mb-3">People who clicked a link in a post or a share: each link goes out as a short link that counts the click, then takes them on. Bots and link previews (Facebook opens every link once when a post goes out) are not counted. A person counts once a day per link as unique.</p>

        <div class="sl-kpis" id="slKpis">
            @foreach (['Clicks', 'Unique people', 'Links shared', 'Bots & previews (not counted)'] as $label)
                <div class="sl-kpi"><small class="text-secondary">{{ $label }}</small><b class="text-dark">–</b></div>
            @endforeach
        </div>

        <div class="row g-3">
            <div class="col-xl-8">
                <div class="st-sub mb-1">By day</div>
                <div id="slChart" class="sl-chart"></div>
            </div>
            <div class="col-xl-4">
                <div class="st-sub mb-1">Where they clicked</div>
                <div id="slChannels"></div>
            </div>
        </div>

        <div class="row g-3 mt-1">
            <div class="col-xl-5">
                <div class="st-sub mb-2">Posts with the most clicks</div>
                <div id="slPosts" class="sa-list"></div>
            </div>
            <div class="col-xl-4">
                <div class="st-sub mb-2">Groups with the most clicks</div>
                <div id="slGroups"></div>
            </div>
            <div class="col-xl-3">
                <div class="st-sub mb-1">Devices</div>
                <div id="slDevices"></div>
                <div class="st-sub mt-3 mb-1">Came from</div>
                <div id="slFrom"></div>
            </div>
        </div>

        <details class="mt-3" id="slRecentBox">
            <summary class="text-dark small">Latest clicks</summary>
            <div class="table-responsive mt-2">
                <table class="table table-sm align-middle sl-table mb-0">
                    <thead class="table-light">
                        <tr><th>When</th><th>Where</th><th>Post</th><th>Device</th><th>Country</th><th>Came from</th></tr>
                    </thead>
                    <tbody id="slRecent"><tr><td colspan="6" class="text-center text-secondary py-3">Loading…</td></tr></tbody>
                </table>
            </div>
        </details>
    </div>
</div>
