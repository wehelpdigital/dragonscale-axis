{{--
    The comment flow's comments and the answers to replies under them (what LinkedIn > Engage listed until 2026-12-15).
    Used on the comment flow's page (every tab, with "Check posts now") and on the flows' Review page (what waits for an OK).
    Its script is _engage-list-script, included inside the page's script after _script-helpers.
    $checkNow (bool): show "Check posts now".
--}}
<style>
    #li .quote.clamp { max-height: 9.2rem; overflow: hidden; }
</style>
<div class="bar">
    <div class="chips" id="liTabs"></div>
    @if ($checkNow ?? false)
        <button type="button" class="btn btn-sm btn-primary push" id="liCheckNow" title="Look at {{ \App\Services\Linkedin\LinkedinPlanner::ENGAGE_NOW_PROFILES }} people's recent posts now, whatever the hours and today's plan"><i class="bx bx-search-alt me-1"></i>Check posts now</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="liRefresh"><i class="bx bx-refresh me-1"></i>Refresh</button>
    @else
        <button type="button" class="btn btn-sm btn-outline-secondary push" id="liRefresh"><i class="bx bx-refresh me-1"></i>Refresh</button>
    @endif
</div>
<div id="liRound" class="alert d-none mb-3" role="status"></div>
<div id="liList"><div class="skel"></div><div class="skel"></div></div>
