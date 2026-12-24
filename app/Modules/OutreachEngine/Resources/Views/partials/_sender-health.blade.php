{{--
    Lead Finder > Flows > Sender health (2026-12-24): one card per mailbox with its score out of
    100, what makes it up, what moved it, its score over 30 days and what the flows do about it;
    then the settings. From GET outreach.health.data, drawn by partials/_sender-health-js.
--}}
<style>
#healthRoot .hl-card { border: 1px solid rgba(11, 11, 11, .08); border-radius: 8px; padding: 16px; margin-bottom: 16px; background: #fff; }
#healthRoot .hl-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin-bottom: 12px; }
#healthRoot .hl-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; vertical-align: middle; }
#healthRoot .hl-hero { display: flex; align-items: center; gap: 16px; }
#healthRoot .hl-score { font-size: 44px; font-weight: 600; line-height: 1; color: #191919; font-variant-numeric: tabular-nums; }
#healthRoot .hl-score small { font-size: 16px; font-weight: 400; color: #666; }
#healthRoot .hl-grade { display: inline-flex; align-items: center; gap: 6px; border-radius: 999px; padding: 4px 12px; font-size: 13px; font-weight: 600; color: #191919; }
#healthRoot .hl-grade i { font-size: 16px; }
#healthRoot .hl-grade.good { background: #e7f7ea; } #healthRoot .hl-grade.good i { color: #0aac23; }
#healthRoot .hl-grade.watch { background: #fff6dc; } #healthRoot .hl-grade.watch i { color: #b77f00; }
#healthRoot .hl-grade.risk { background: #fdeee6; } #healthRoot .hl-grade.risk i { color: #d2642f; }
#healthRoot .hl-grade.bad { background: #fbe9e9; } #healthRoot .hl-grade.bad i { color: #dc3c3d; }
#healthRoot .hl-grade.unknown { background: #eef0f4; } #healthRoot .hl-grade.unknown i { color: #74788d; }
#healthRoot .hl-action { border-radius: 6px; padding: 10px 12px; margin: 12px 0; display: flex; gap: 10px; align-items: flex-start; }
#healthRoot .hl-action.none { background: #f3f6f9; }
#healthRoot .hl-action.slow, #healthRoot .hl-action.half { background: #fff6dc; }
#healthRoot .hl-action.pause { background: #fbe9e9; }
#healthRoot .hl-action i { font-size: 20px; line-height: 1.2; }
#healthRoot .hl-changes { list-style: none; padding: 0; margin: 0 0 12px; }
#healthRoot .hl-changes li { font-size: 13px; color: #191919; padding: 2px 0; }
#healthRoot .hl-changes i { margin-right: 6px; }
#healthRoot .hl-part { border-top: 1px solid #f0f1f4; padding: 8px 0; }
#healthRoot .hl-part:first-child { border-top: 0; }
#healthRoot .hl-part-row { cursor: pointer; background: none; border: 0; padding: 0; width: 100%; text-align: left; }
#healthRoot .hl-part-row .axc-meter-name i { margin-right: 6px; }
#healthRoot .hl-part-body { padding: 8px 0 4px 0; }
#healthRoot .hl-items td { font-size: 13px; vertical-align: top; }
#healthRoot .hl-fix { background: #f3f6f9; border-radius: 6px; padding: 8px 10px; font-size: 13px; color: #191919; margin-top: 6px; }
#healthRoot .hl-chart { min-height: 200px; }
#healthRoot .hl-test { font-size: 13px; }
</style>

<div class="axc" id="healthRoot" aria-live="polite">
    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2 mb-2">
                <div>
                    <h4 class="card-title mb-1">Sender health</h4>
                    <p class="text-secondary small mb-0">How much Gmail, Outlook and Yahoo can trust each of your mailboxes, out of 100. Read by itself every hour; the flows slow down or pause a mailbox when it drops, and speed up again step by step.</p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="small text-secondary" id="hlUpdated"></span>
                    <button type="button" class="btn btn-light btn-sm" id="hlCheckAll"><i class="bx bx-refresh me-1"></i>Check all now</button>
                </div>
            </div>
        </div>
    </div>

    <div id="hlCards">
        <div class="card"><div class="card-body text-center py-5">
            <i class="bx bx-loader-alt bx-spin text-secondary" style="font-size: 2rem;"></i>
            <p class="text-dark mt-2 mb-1">Reading your mailboxes&hellip;</p>
            <small class="text-secondary">The first time takes a little while: DNS, blocklists and the spam score are looked up.</small>
        </div></div>
    </div>

    <!-- ==================== Settings ==================== -->
    <div class="card">
        <div class="card-body">
            <h4 class="card-title mb-1">Settings</h4>
            <p class="text-secondary small mb-3">For every mailbox.</p>
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="hlAutoSlow">
                        <label class="form-check-label text-dark" for="hlAutoSlow">Slow down or pause a mailbox by itself when its health drops</label>
                    </div>
                    <p class="text-secondary small ms-4 mb-3">Under 70: 3/4 of its daily limit. Under 60, or bounces over 5%: half. Under 40, a major blocklist or bounces over 8%: paused (no new emails; replies to people who wrote still go). It speeds up one step a day once the score is back.</p>

                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="hlAutoTests">
                        <label class="form-check-label text-dark" for="hlAutoTests">Test inbox placement by itself</label>
                    </div>
                    <div class="d-flex align-items-center gap-2 ms-4 mb-2">
                        <select class="form-select form-select-sm" id="hlTestsPerWeek" style="width: auto; min-width: 170px;">
                            @for($i = 1; $i <= 7; $i++)
                                <option value="{{ $i }}">{{ $i }} {{ $i === 1 ? 'time' : 'times' }} a week</option>
                            @endfor
                        </select>
                        <span class="small text-secondary">per mailbox, in your sending hours</span>
                    </div>
                    <p class="text-secondary small ms-4 mb-0" id="hlSeeds">Each mailbox sends its real first email to your test inboxes and looks where it landed.</p>
                </div>
                <div class="col-lg-6">
                    <label class="form-label text-dark" for="hlSpamhausKey">Spamhaus key <span class="text-secondary fw-normal">(optional)</span></label>
                    <div class="input-group input-group-sm mb-1">
                        <input type="password" class="form-control" id="hlSpamhausKey" maxlength="64" autocomplete="off" placeholder="Not set">
                        <button type="button" class="btn btn-light" id="hlSaveKey"><i class="bx bx-save me-1"></i>Save key</button>
                    </div>
                    <button type="button" class="btn btn-link btn-sm p-0 text-danger d-none" id="hlClearKey">Remove the key</button>
                    <p class="text-secondary small mt-2 mb-0">Spamhaus, the biggest blocklist, does not answer questions sent through big shared DNS servers like this server's. With a key from its Data Query Service (free for low volumes: make an account at spamhaus.com, then check its terms fit your use) it can be asked too. The key is kept encrypted and never shown.</p>
                </div>
            </div>
            <hr class="my-3">
            <details>
                <summary class="text-dark small fw-semibold">How the score is made</summary>
                <ul class="small text-secondary mt-2 mb-0" id="hlWeights">
                    <li><strong class="text-dark">Inbox tests (30%)</strong>: where its test emails landed in the last 30 days, the newest counting twice.</li>
                    <li><strong class="text-dark">Setup (20%)</strong>: SPF, DKIM, DMARC and MX of its domain, and the sending server's reverse DNS.</li>
                    <li><strong class="text-dark">Blocklists (20%)</strong>: its sending servers and its domain on the public blocklists. A major one pauses it.</li>
                    <li><strong class="text-dark">Its results (15%)</strong>: bounces, people who called it spam, unsubscribes and replies over 30 days (from 20 emails). Opens are shown but never counted: Apple Mail and Gmail open pictures by themselves.</li>
                    <li><strong class="text-dark">What the receivers say (10%)</strong>: the DMARC reports Gmail, Outlook and Yahoo send about its domain.</li>
                    <li><strong class="text-dark">The emails' words (5%)</strong>: SpamAssassin's score of the emails its flows send.</li>
                    <li>A part with nothing to go on yet is left out; some findings hold the score down whatever the rest says (a major blocklist, many bounces, SPF or DKIM failing). No fake opens or replies are ever made: that is what gets warm-up tools' addresses blocked.</li>
                </ul>
            </details>
        </div>
    </div>
</div>
