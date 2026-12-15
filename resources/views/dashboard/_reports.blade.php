{{-- Dashboard > Reports: every business at a glance. The header card (range, tiles); the money cards and one section per business are drawn by dashboard._reports-script. --}}
<div class="axc" id="dashReports" aria-live="polite">
    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                <div>
                    <h4 class="card-title mb-1 text-dark">Every business at a glance</h4>
                    <p class="text-secondary small mb-0">
                        By day, in Philippine time. Money is in pesos. LinkedIn, Studio and Lead Finder show your own numbers;
                        the rest are for the whole business. Each business's own page has the detail.
                    </p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="small text-secondary" id="drUpdated"></span>
                    <button type="button" class="btn btn-light btn-sm" id="drRefresh" title="Read the numbers again now">
                        <i class="bx bx-refresh me-1" aria-hidden="true"></i>Refresh
                    </button>
                </div>
            </div>
            <div class="axc-filters mt-3 mb-3" role="group" aria-label="What the report shows">
                <div class="axc-range" role="group" aria-label="Range">
                    <button type="button" data-range="7" aria-pressed="false">7 days</button>
                    <button type="button" data-range="30" class="active" aria-pressed="true">30 days</button>
                    <button type="button" data-range="90" aria-pressed="false">90 days</button>
                    <button type="button" data-range="all" aria-pressed="false">All</button>
                </div>
                <span class="small text-secondary" id="drRangeLabel"></span>
            </div>
            <div class="axc-kpis mb-0" id="drKpis">
                <div class="dr-skel"></div><div class="dr-skel"></div><div class="dr-skel"></div><div class="dr-skel"></div>
            </div>
        </div>
    </div>
    <div id="drMoney"></div>
    <div id="drSections"></div>
</div>
