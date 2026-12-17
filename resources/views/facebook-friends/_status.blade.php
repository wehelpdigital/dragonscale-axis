{{-- Facebook > Friend finder: the status card (the batch running, today's requests, the extension, the AI) and its pause modal. FBF_STATUS in fbf-batches.js / fbf-batch.js fills it. --}}
<div class="card">
    <div class="card-body">
        <div class="fbf-status">
            <div class="fbf-dot" id="fbfDot" aria-hidden="true"><i class="bx bx-user-plus"></i></div>
            <div>
                <p class="fbf-headline" id="fbfHeadline">Loading…</p>
                <div class="fbf-facts" id="fbfFacts"></div>
            </div>
            <div class="d-flex flex-wrap gap-2 justify-content-lg-end">
                <button type="button" class="btn btn-sm btn-light d-none" id="fbfPause"><i class="bx bx-pause me-1"></i>Pause everything</button>
                <button type="button" class="btn btn-sm btn-warning text-dark d-none" id="fbfResume"><i class="bx bx-play me-1"></i>Start again</button>
                <a href="{{ route('fb-friends.settings') }}" class="btn btn-sm btn-light"><i class="bx bx-cog me-1"></i>Settings</a>
            </div>
        </div>
        <div class="alert alert-warning text-dark py-2 mt-3 mb-0 d-none" id="fbfBanner"></div>
        <div class="fbf-safety mt-3">
            <i class="bx bx-shield-quarter me-1"></i>
            It works slowly on purpose: a small, different number of friend requests each day, minutes apart, only in your waking hours,
            with days off, a two-week warm-up, and a stop of several days the moment Facebook shows a limit.
            <strong>Facebook can still restrict the account.</strong> These limits lower that risk; nothing makes automation undetectable.
        </div>
    </div>
</div>

{{-- Pause for some days --}}
<div class="modal fade" id="fbfPauseModal" tabindex="-1" aria-labelledby="fbfPauseTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="fbfPauseTitle"><i class="bx bx-pause-circle text-warning me-2"></i>Pause the friend finder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label for="fbfPauseDays" class="form-label text-dark">For how long?</label>
                <select class="form-select" id="fbfPauseDays">
                    <option value="1">1 day</option>
                    <option value="3" selected>3 days</option>
                    <option value="7">A week</option>
                    <option value="14">Two weeks</option>
                    <option value="30">A month</option>
                </select>
                <small class="text-secondary d-block mt-2">Nothing is read, sent or checked until then, whatever batch runs. Requests already sent stay as they are.</small>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-warning text-dark" id="fbfPauseGo"><i class="bx bx-pause me-1"></i>Pause</button>
            </div>
        </div>
    </div>
</div>
