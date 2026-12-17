{{-- Facebook > Friend finder: make or change a batch (FBF.form in public/fbf-app/fbf-common.js fills it). --}}
<div class="modal fade fbf-form" id="fbfForm" tabindex="-1" aria-labelledby="fbfFormTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="fbfFormTitle">New batch</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- 1. name and goal --}}
                <section class="fbf-step" aria-labelledby="fbfStep1">
                    <div class="fbf-step-head"><span class="fbf-step-n" aria-hidden="true">1</span><h6 id="fbfStep1">Name and goal</h6></div>
                    <div class="row g-3">
                        <div class="col-lg-4">
                            <label class="form-label text-dark" for="fbfName">Batch name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="fbfName" maxlength="120" placeholder="e.g. Agri vloggers, December" required>
                            <small class="text-secondary d-block mt-1">Only you see it: it names this batch's flow and reports.</small>
                        </div>
                        <div class="col-lg-8">
                            <span class="form-label text-dark d-block" id="fbfGoalLabel">Goal</span>
                            <div class="fbf-goals" role="radiogroup" aria-labelledby="fbfGoalLabel">
                                @foreach (\App\Models\FbfBatch::GOALS as $key => $g)
                                    <label class="fbf-goal">
                                        <input type="radio" name="goalKind" value="{{ $key }}" @checked($key === 'friends')>
                                        <i class="bx {{ $g['icon'] }}" aria-hidden="true"></i>
                                        <b>{{ $g['label'] }}</b>
                                    </label>
                                @endforeach
                            </div>
                            <div class="fbf-target" id="fbfTargetRow">
                                <label class="text-dark mb-0" for="fbfTarget">How many</label>
                                <input type="number" class="form-control" id="fbfTarget" min="1" max="100000000" inputmode="numeric">
                                <span class="text-secondary" id="fbfTargetUnit"></span>
                            </div>
                            <small class="text-secondary d-block mt-2" id="fbfGoalHint"></small>
                        </div>
                    </div>
                </section>

                {{-- 2. the groups, a tab per company --}}
                <section class="fbf-step" aria-labelledby="fbfStep2">
                    <div class="fbf-step-head flex-wrap">
                        <span class="fbf-step-n" aria-hidden="true">2</span><h6 id="fbfStep2">Groups to search</h6>
                        <small>The Facebook groups you joined, by company. Pick from one company or several.</small>
                        <span class="fbf-picked ms-auto" id="fbfPicked" aria-live="polite"></span>
                    </div>
                    <div class="fbf-ctabs" id="fbfCtabs" role="tablist" aria-label="Companies"></div>
                    <div class="fbf-cpane" id="fbfCpane" role="tabpanel">
                        <div class="fbf-tools" id="fbfTools">
                            <div class="fbf-search">
                                <i class="bx bx-search" aria-hidden="true"></i>
                                <input type="search" class="form-control form-control-sm" id="fbfGroupSearch" placeholder="Find a group" aria-label="Find a group" maxlength="80">
                            </div>
                            <select class="form-select form-select-sm w-auto" id="fbfGroupSort" aria-label="Order of the groups">
                                <option value="members">Most members</option>
                                <option value="found">Most people found</option>
                                <option value="name">Name</option>
                            </select>
                            <div class="ms-auto d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-light" id="fbfPickAll"><i class="bx bx-check-double me-1"></i>Pick all shown</button>
                                <button type="button" class="btn btn-sm btn-light" id="fbfPickNone"><i class="bx bx-x me-1"></i>Clear</button>
                            </div>
                        </div>
                        <div class="fbf-gtiles" id="fbfGtiles"></div>
                    </div>
                </section>

                {{-- 3. who to look for --}}
                <section class="fbf-step" aria-labelledby="fbfStep3">
                    <div class="fbf-step-head"><span class="fbf-step-n" aria-hidden="true">3</span><h6 id="fbfStep3">Who to look for</h6>
                        <button type="button" class="btn btn-link btn-sm p-0 ms-auto" id="fbfLookForFill"><i class="bx bx-revision me-1"></i>Use the companies' words</button></div>
                    <label class="visually-hidden" for="fbfLookFor">Who to look for (the AI reads this)</label>
                    <textarea class="form-control" id="fbfLookFor" rows="3" maxlength="1500" placeholder="e.g. Rice and vegetable farmers with a following in Luzon, agri vloggers, farm supply owners."></textarea>
                    <small class="text-secondary d-block mt-1" id="fbfLookForHint"></small>
                    <details class="mt-3">
                        <summary class="text-dark small">Who gets a request in this batch</summary>
                        <div class="row g-3 mt-1">
                            <div class="col-sm-4">
                                <label class="form-label text-dark small" for="fbfScoreMin">AI score needed</label>
                                <input type="number" class="form-control form-control-sm" id="fbfScoreMin" min="0" max="100" inputmode="numeric">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label text-dark small" for="fbfMinFollowers">Fewest followers</label>
                                <input type="number" class="form-control form-control-sm" id="fbfMinFollowers" min="0" max="10000000" inputmode="numeric">
                            </div>
                            <div class="col-sm-4 d-flex align-items-end">
                                <small class="text-secondary">Empty: the numbers in Settings (shown greyed).</small>
                            </div>
                        </div>
                    </details>
                </section>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-outline-primary" id="fbfSave"><i class="bx bx-save me-1"></i>Save</button>
                <button type="button" class="btn btn-primary" id="fbfSaveRun"><i class="bx bx-play me-1"></i>Save and run</button>
            </div>
        </div>
    </div>
</div>
