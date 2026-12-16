{{--
    Lead Finder > Flows > Reports: tiles and charts of the results so far, from
    GET outreach.aiflows.report (one JSON for the whole tab). Drawn with
    public/axis-charts (ApexCharts) by partials/_flow-reports-js; loaded the first time
    the tab opens. Every chart card has a "Show as table" switch and an empty state.
--}}
@php
    // The cards in headed sections (like LinkedIn > Flows > Reports).
    $rptSections = [
        ['title' => 'Over time', 'cards' => [
            ['key' => 'sent', 'col' => 'col-xl-6', 'title' => 'Emails sent', 'sub' => 'Each day, with your daily limit as a dashed line'],
            ['key' => 'replies', 'col' => 'col-xl-6', 'title' => 'Replies', 'sub' => 'Businesses that answered, by the day of their first reply'],
            ['key' => 'losses', 'col' => 'col-xl-6', 'title' => 'Bounces and unsubscribes', 'sub' => 'Bounced emails by the day they went out; unsubscribes by the day they asked'],
            ['key' => 'seeds', 'col' => 'col-xl-6', 'title' => 'Spam check results', 'sub' => 'Where your test emails landed, per spam check'],
        ]],
        ['title' => 'How far they got', 'cards' => [
            ['key' => 'stages', 'col' => 'col-xl-6', 'title' => 'From finding to a reply', 'sub' => 'Businesses found in this period, and how far they got'],
            ['key' => 'check', 'col' => 'col-xl-6', 'title' => 'Email check results', 'sub' => 'What the email check (Reoon) said about the addresses it checked. Role addresses are info@, sales@ and the like.'],
            ['key' => 'steps', 'col' => 'col-12', 'title' => 'Each email step', 'sub' => 'Sent, opens, replies and bounces for each email. A reply counts for the last email before it.', 'split' => [
                ['slot' => 'sent', 'title' => 'Emails sent'],
                ['slot' => 'answers', 'title' => 'Replies and bounces'],
            ]],
        ]],
        ['title' => 'Side by side', 'cards' => [
            ['key' => 'flows', 'col' => 'col-xl-4', 'title' => 'Reply rate by flow', 'sub' => 'Of the businesses each flow emailed in this period, how many replied'],
            ['key' => 'kinds', 'col' => 'col-xl-4', 'title' => 'Reply rate by kind of business', 'sub' => 'The kinds of business you emailed most'],
            ['key' => 'places', 'col' => 'col-xl-4', 'title' => 'Reply rate by place', 'sub' => 'The places you emailed most'],
        ]],
        ['title' => 'When businesses answer', 'cards' => [
            ['key' => 'hours', 'col' => 'col-12', 'title' => 'Replies by hour of the day', 'sub' => 'The hour of each business\'s first reply, Philippine time'],
        ]],
    ];
@endphp

<div class="axc" id="reportsRoot" aria-live="polite">
    <!-- The filters (one row above everything they scope) and the headline numbers -->
    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2 mb-2">
                <div>
                    <h4 class="card-title mb-1">Reports</h4>
                    <p class="text-secondary small mb-0">What your flows sent and what came back. Pick a flow to see how far its leads got.</p>
                </div>
                <span class="small text-secondary" id="rptUpdated"></span>
            </div>
            <div class="axc-filters mt-3 mb-2" role="group" aria-label="What the report shows">
                <div class="axc-range" role="group" aria-label="Period" id="rptRange">
                    <button type="button" data-range="7" aria-pressed="false">7 days</button>
                    <button type="button" data-range="30" class="active" aria-pressed="true">30 days</button>
                    <button type="button" data-range="90" aria-pressed="false">90 days</button>
                    <button type="button" data-range="all" aria-pressed="false">All</button>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <label class="small text-secondary mb-0" for="rptFlow">Flow</label>
                    <select class="form-select form-select-sm" id="rptFlow">
                        <option value="0">All flows</option>
                    </select>
                </div>
            </div>
            <p class="text-secondary small mb-3" id="rptScope">Loading the results&hellip;</p>

            <div class="alert alert-light border d-none" id="rptNoData" role="status">
                <div class="d-flex gap-3 align-items-start">
                    <i class="bx bx-bar-chart-alt-2 text-secondary" style="font-size: 2rem;"></i>
                    <div>
                        <p class="text-dark fw-semibold mb-1">No results yet</p>
                        <small class="text-secondary">
                            Numbers show here once Lead Finder finds businesses and your flows email them:
                            find leads with Find Leads, switch a flow on, then turn on automatic sending on the Flows tab.
                        </small>
                    </div>
                </div>
            </div>

            <div class="axc-kpis mb-0" id="rptKpis">
                <div class="axc-tile"><div class="axc-tile-label">Loading&hellip;</div><div class="axc-tile-value">&ndash;</div></div>
            </div>
        </div>
    </div>

    @foreach($rptSections as $section)
        <h5 class="rpt-h text-dark mt-4 mb-2">{{ $section['title'] }}</h5>
        <div class="row">
            @foreach($section['cards'] as $c)
                <div class="{{ $c['col'] }}">
                    <div class="card rpt-card" data-card="{{ $c['key'] }}">
                        <div class="card-body">
                            <div class="axc-card-head">
                                <div class="min-w-0">
                                    <h5 class="axc-card-title">{{ $c['title'] }}</h5>
                                    <div class="axc-card-sub" data-sub>{{ $c['sub'] }}</div>
                                </div>
                                <button type="button" class="axc-table-toggle text-nowrap d-none" data-toggle-table aria-pressed="false">Show as table</button>
                            </div>
                            <div class="rpt-legend d-none" data-legend></div>
                            <div data-charts>
                                @if(!empty($c['split']))
                                    <div class="row g-3">
                                        @foreach($c['split'] as $part)
                                            <div class="col-lg-6">
                                                <div class="rpt-part-title">{{ $part['title'] }}</div>
                                                <div class="rpt-chart" data-chart="{{ $part['slot'] }}"></div>
                                                <div class="rpt-html d-none" data-html="{{ $part['slot'] }}"></div>
                                            </div>
                                        @endforeach
                                    </div>
                                @else
                                    <div class="rpt-chart" data-chart="main"></div>
                                    <div class="rpt-html d-none" data-html="main"></div>
                                @endif
                            </div>
                            <div class="rpt-table d-none" data-table></div>
                            <div class="d-none" data-empty></div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endforeach

    <p class="text-body-secondary small mb-0">
        Rates: replies and unsubscribes are out of the businesses emailed in the period, bounces out of the emails sent.
        The daily limit is for your whole account, so it shows for all flows; it uses today's settings (sending days, daily limit, slow start). Past 90 days the charts count by week.
    </p>
</div>
