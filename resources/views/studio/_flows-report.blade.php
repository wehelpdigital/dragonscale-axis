{{--
    Studio > Flows > Reports (2026-12-15): the results so far as charts.
    One filter row (range, company, platform) above everything; a filter change
    reloads the numbers from studio-flows.report (one JSON answer), no page
    reload. The charts are drawn by studio-flows-report.js the first time the
    tab opens. Every chart card has "Show as table" (.axc-table-toggle).
    Needs: $brands, $reportPlaces, $tab.
--}}
@php
    // [key, title, sub, column classes, empty icon]
    $frCards = [
        ['out', 'What went out each day', 'Posts live on each platform, plus shares to Facebook groups and to your profile', 'col-xl-8', 'bx-send'],
        ['clicks', 'Link clicks each day', 'People who opened a tracked link in a post or share', 'col-xl-4', 'bx-pointer'],
        ['followers', 'Followers gained', 'Change since the start of the range', 'col-xl-8', 'bx-user-plus'],
        ['hours', 'Clicks by hour of day', 'When people open the links (Manila time)', 'col-xl-4', 'bx-time-five'],
        ['place', 'Went out and failed, by platform', 'Posts and shares in the range', 'col-lg-6', 'bx-check-double'],
        ['placeClicks', 'Link clicks by platform', 'Where the clicked links were posted', 'col-lg-6', 'bx-pointer'],
        ['company', 'Went out and failed, by company', 'Posts and shares in the range', 'col-lg-6', 'bx-buildings'],
        ['companyClicks', 'Link clicks by company', 'Clicks on each company\'s links', 'col-lg-6', 'bx-pointer'],
        ['topPosts', 'Most-clicked posts', 'The top 10; the rest are added up as "Other"', 'col-lg-6', 'bx-trophy'],
        ['topGroups', 'Most-clicked Facebook groups', 'The top 10; the rest are added up as "Other"', 'col-lg-6', 'bx-group'],
        ['types', 'Clicks by kind of post', 'Video, photo, several photos or words only', 'col-lg-6', 'bx-category'],
    ];
@endphp
<div id="flViewReports" class="axc fr-pane" role="tabpanel" aria-labelledby="flViewReportsTab" @if ($tab !== 'reports') hidden @endif>
    <div class="card">
        <div class="card-body">
            <div class="axc-filters mb-2" id="frFilters">
                <div class="axc-range" id="frRange" role="group" aria-label="Range">
                    @foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 0 => 'All'] as $d => $label)
                        <button type="button" data-days="{{ $d }}" class="{{ $d === 30 ? 'active' : '' }}" aria-pressed="{{ $d === 30 ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
                <select class="form-select form-select-sm" id="frBrand" aria-label="Company">
                    <option value="">All companies</option>
                    @foreach ($brands as $b)
                        <option value="{{ $b->id }}">{{ $b->name }}</option>
                    @endforeach
                </select>
                <select class="form-select form-select-sm" id="frPlatform" aria-label="Platform">
                    <option value="">All platforms and shares</option>
                    @foreach ($reportPlaces as $p)
                        @unless ($p['off'])
                            <option value="{{ $p['key'] }}">{{ $p['label'] }}</option>
                        @endunless
                    @endforeach
                </select>
                <small class="text-secondary ms-auto" id="frUpdated" aria-live="polite"></small>
            </div>
            <small class="text-secondary d-block" id="frRangeNote">&nbsp;</small>
        </div>
    </div>

    <div class="axc-kpis" id="frKpis" aria-live="polite">
        <div class="axc-tile"><div class="axc-empty fr-tile-empty"><i class="bx bx-loader-alt bx-spin"></i><p>Loading…</p></div></div>
    </div>

    <div class="row">
        @foreach ($frCards as [$key, $title, $sub, $cols, $icon])
            <div class="{{ $cols }}" data-card-wrap="{{ $key }}">
                <div class="card fr-card" data-card="{{ $key }}" data-empty-icon="{{ $icon }}">
                    <div class="card-body">
                        <div class="axc-card-head">
                            <div class="min-w-0">
                                <h5 class="axc-card-title">{{ $title }}</h5>
                                <div class="axc-card-sub" data-sub>{{ $sub }}</div>
                            </div>
                            <button type="button" class="axc-table-toggle text-nowrap" data-table-toggle aria-pressed="false" hidden><i class="bx bx-table me-1"></i>Show as table</button>
                        </div>
                        <div class="fr-chart" data-chart><div class="axc-empty"><i class="bx bx-loader-alt bx-spin"></i><p>Loading…</p></div></div>
                        <div class="fr-table table-responsive" data-table hidden></div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>
