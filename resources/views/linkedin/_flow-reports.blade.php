{{-- LinkedIn > Flows > Reports: the filter row, the tiles and the chart cards (drawn by _flow-reports-script). --}}
<div class="axc" id="liReports" aria-live="polite">
    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2 mb-2">
                <div>
                    <h4 class="card-title mb-1">Reports</h4>
                    <p class="text-secondary small mb-0">What your flows did and what came back, by day (Philippine time). Pick a flow to see how far people got in it.</p>
                </div>
                <span class="small text-secondary" id="repRangeLabel"></span>
            </div>
            <div class="axc-filters mt-3 mb-3" role="group" aria-label="What the report shows">
                <div class="axc-range" role="group" aria-label="Range">
                    <button type="button" data-range="7" aria-pressed="false">7 days</button>
                    <button type="button" data-range="30" class="active" aria-pressed="true">30 days</button>
                    <button type="button" data-range="90" aria-pressed="false">90 days</button>
                    <button type="button" data-range="all" aria-pressed="false">All</button>
                </div>
                <label class="small text-secondary mb-0" for="repFlow">Flow</label>
                <select class="form-select form-select-sm" id="repFlow">
                    <option value="all">All flows</option>
                </select>
            </div>
            <div class="axc-kpis mb-0" id="repKpis">
                <div class="skel"></div><div class="skel"></div><div class="skel"></div><div class="skel"></div>
            </div>
        </div>
    </div>
    <div id="repSections"></div>
</div>
