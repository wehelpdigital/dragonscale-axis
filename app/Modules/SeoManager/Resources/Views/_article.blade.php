{{-- One article the content growth wrote: read it (as it will show, its checks, meta, structured data) and write it again.
     The Action plan includes this (with seo::_article_js); the article is acted on there, not on Content growth (2026-12-23). --}}
<style>
    .sa-serp { border: 1px solid #e9ebf0; border-radius: 8px; padding: 12px 14px; background: #fff; }
    .sa-serp-url { color: #202124; font-size: 12px; word-break: break-all; }
    .sa-serp-title { color: #1a0dab; font-size: 18px; line-height: 1.3; margin: 2px 0; }
    .sa-serp-desc { color: #4d5156; font-size: 13px; }
    .sa-read { border: 1px solid #e9ebf0; border-radius: 8px; width: 100%; height: 60vh; background: #fff; }
    .sa-code { background: #f6f8fb; border-radius: 8px; padding: 10px 12px; font-size: 12px; max-height: 320px; overflow: auto; white-space: pre-wrap; word-break: break-word; color: #191919; }
    .sa-check { display: flex; gap: 6px; font-size: 13px; color: #191919; padding: 3px 0; }
    .sa-check i { font-size: 16px; flex: 0 0 auto; margin-top: 1px; }
    .sa-check small { display: block; color: #555b6d; }
</style>

<div class="modal fade" id="saRead" tabindex="-1" aria-labelledby="saReadTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="saReadTitle">Article</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="saReadBody"></div>
            <div class="modal-footer" id="saReadActs"></div>
        </div>
    </div>
</div>

<div class="modal fade" id="saAgain" tabindex="-1" aria-labelledby="saAgainTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="saAgainTitle">Write it again</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label text-dark" for="saAgainNote">What should be different? <span class="text-secondary">(optional)</span></label>
                <textarea class="form-control" id="saAgainNote" rows="4" maxlength="800" placeholder="For example: shorter, more about prices in 2026, for first-time farmers"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="saAgainGo"><i class="bx bx-revision me-1" aria-hidden="true"></i>Write it again</button>
            </div>
        </div>
    </div>
</div>
