@extends('layouts.master')

@section('title') Settings · SEO Manager @endsection

@section('css')
@include('seo::_css')
<style>
    #app .seo-app-when { border: 1px solid #e3e7f0; border-radius: 10px; padding: 12px 14px; margin-bottom: 12px; }
    #app .seo-app-days { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
    #app .seo-app-days .btn { min-width: 46px; }
    #app .seo-app-when :disabled + .btn { opacity: .5; }
    .seo-app-log { white-space: pre-wrap; word-break: break-word; font-size: 12px; color: #191919; background: #f8f9fa; border-radius: 8px; padding: 12px; max-height: 60vh; margin: 0; }
    #tags .seo-tags-body { transition: opacity .28s cubic-bezier(.22,1,.36,1); }
    #tags .seo-tags-body.is-loading { opacity: .45; pointer-events: none; }
    #tags .seo-tags-body > *, #tags #tResult > * { animation: seoTagsIn .28s cubic-bezier(.22,1,.36,1); }
    @keyframes seoTagsIn { from { opacity: 0; transform: translateY(6px); } to { opacity: 1; transform: none; } }
    @media (prefers-reduced-motion: reduce) { #tags .seo-tags-body { transition: none; } #tags .seo-tags-body > *, #tags #tResult > * { animation: none; } }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div class="seo-page" id="seoSettings">
        @include('seo::_nav', ['active' => 'seo.settings'])

        @if (session('error'))
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        @endif

        <div class="row">
            {{-- Google --}}
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bxl-google me-1"></i>Google: Search Console and Analytics</h4>
                        <p class="small text-secondary">One Google service account reads every site's Search Console and GA4, and changes GA4's settings when a thing in the Action plan asks for it (key events, how long data is kept, what it measures). Its key is kept encrypted and never shown again. What each website carries in its pages (the GA4 tag, the Search Console codes) is set in <a href="#tags">Analytics and search verification</a>, below.</p>
                        <div id="gState"></div>
                        <ol class="seo-steps-list small mt-3">
                            <li>In <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud</a>: make a project, turn on the <strong>Google Search Console API</strong>, the <strong>Google Analytics Data API</strong> and the <strong>Google Analytics Admin API</strong> (the last one lets DS AXIS change GA4's settings).</li>
                            <li>IAM &amp; Admin &gt; Service accounts &gt; Create. Then Keys &gt; Add key &gt; JSON. A .json file downloads.</li>
                            <li>Paste that file below (or pick it) and Save.</li>
                            <li>Add the account's email (shown above once saved) <strong>to each site's Search Console</strong> (Settings &gt; Users and permissions, Restricted is enough) <strong>and to its GA4 property as Editor</strong> (Admin &gt; Property access management). Viewer is enough to read; Editor lets DS AXIS do the Google Analytics things in the Action plan, each with Undo.</li>
                            <li>On Sites, type each site's GA4 property id and press Test.</li>
                        </ol>
                        <form id="gForm" class="mt-2" novalidate>
                            <label for="gJson" class="form-label">Service account key (JSON)</label>
                            <textarea class="form-control font-monospace small" id="gJson" name="json" rows="4" placeholder='{"type": "service_account", "client_email": "…", "private_key": "…"}' autocomplete="off" spellcheck="false"></textarea>
                            <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
                                <input type="file" class="form-control form-control-sm w-auto" id="gFile" accept=".json,application/json" aria-label="Or pick the .json file">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save the key</button>
                                <button type="button" class="btn btn-light btn-sm" id="gTest"><i class="bx bx-plug me-1"></i>Test</button>
                                <button type="button" class="btn btn-light btn-sm text-danger" id="gRemove"><i class="bx bx-trash me-1"></i>Remove</button>
                            </div>
                        </form>
                    </div>
                </div>

                {{-- checks --}}
                <div class="card" id="rsOptions">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-3"><i class="bx bx-slider-alt me-1"></i>Checks</h4>
                        <form id="oForm" novalidate>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="oDaily" name="dailyAnalyze" value="1">
                                <label class="form-check-label text-dark" for="oDaily">Check every site once a day (early morning), and keep the day's numbers</label>
                            </div>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" role="switch" id="oResearch" name="autoResearch" value="1">
                                <label class="form-check-label text-dark" for="oResearch">Research every site on Ubersuggest by itself, then let the AI study it all</label>
                            </div>
                            <div class="d-flex align-items-center gap-2 mb-3 ms-4 ps-1">
                                <label for="oResearchDays" class="small text-secondary mb-0">every</label>
                                <input type="number" class="form-control form-control-sm w-auto" id="oResearchDays" name="researchDays" min="3" max="60" step="1">
                                <span class="small text-secondary">days (each research uses about 10 of the day's Ubersuggest searches)</span>
                            </div>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" role="switch" id="oAutoApprove" name="autoApprove" value="1" aria-describedby="oAutoApproveHelp">
                                <label class="form-check-label text-dark" for="oAutoApprove">Change the pages DS AXIS keeps by itself, with Undo: the AI's new page titles and descriptions (TouristGuide.ph, anee.io), and pictures that do not load on anee.io's pages</label>
                            </div>
                            <div class="small text-secondary mb-3 ms-4 ps-1" id="oAutoApproveHelp">Titles: at most 10 pages of a site a day, never the same title twice within 4 weeks, never one whose change you undid. Pictures: a broken one gets the address where the same picture loads, or is taken off the page when two checks found it broken. Each change is in the Action plan with Undo.</div>
                            <label for="oCrawl" class="form-label">Pages to read in each check</label>
                            <div class="d-flex gap-2 align-items-center">
                                <input type="number" class="form-control w-auto" id="oCrawl" name="crawlLimit" min="5" max="200" step="1">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button>
                            </div>
                            <div class="form-text text-body-secondary">The pages Google shows most come first, then the sitemap. More pages = a longer check.</div>
                        </form>
                        <hr>
                        <form id="pForm" novalidate>
                            <h6 class="text-dark mb-1"><i class="bx bx-mobile-alt me-1"></i>Speed on phones (Core Web Vitals)</h6>
                            <p class="small text-secondary mb-2">Every check and analysis tests each website's home page and busiest pages on a phone in Google's PageSpeed Insights (free): how fast they load for real visitors, and what to fix first. What it finds goes into the <a href="{{ route('seo.plans') }}">Action plan</a>.</p>
                            <div id="pState" class="mb-2" aria-live="polite"></div>
                            <div id="pAccount" hidden>
                                <div class="small text-dark fw-semibold mb-1">Turn it on (no key needed)</div>
                                <ol class="seo-steps-list small mb-2">
                                    <li>Open <a href="#" id="pLib" target="_blank" rel="noopener">PageSpeed Insights API<i class="bx bx-link-external ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens in a new tab)</span></a> in Google Cloud. Look at the top that the project is <strong id="pProject"></strong> (the one of your service account), then press <strong>Enable</strong>. If it says <strong>Manage</strong>, it is on already.</li>
                                    <li>Do the same for the <a href="#" id="pLibVisitors" target="_blank" rel="noopener">Chrome UX Report API<i class="bx bx-link-external ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens in a new tab)</span></a>: it has the real visitors' numbers, which Google plans to take out of the first one.</li>
                                    <li>Wait two minutes and press <strong>Test</strong>. DS AXIS signs in with the service account it uses for Search Console.</li>
                                </ol>
                            </div>
                            <button type="button" class="btn btn-primary btn-sm" id="pTest"><i class="bx bx-check-shield me-1"></i>Test</button>
                            <button type="button" class="btn btn-link btn-sm" id="pHow" aria-expanded="false" aria-controls="pKeyBox">Use an API key instead</button>
                            <div id="pKeyBox" class="mt-2" hidden>
                                <ol class="seo-steps-list small">
                                    <li>Press <strong>Enable</strong> on these two pages, in one Google Cloud project: <a href="{{ \App\Modules\SeoManager\Services\PageSpeed::LIBRARY }}" target="_blank" rel="noopener">PageSpeed Insights API<i class="bx bx-link-external ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens in a new tab)</span></a> and <a href="{{ \App\Modules\SeoManager\Services\PageSpeed::LIBRARY_CRUX }}" target="_blank" rel="noopener">Chrome UX Report API<i class="bx bx-link-external ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens in a new tab)</span></a>.</li>
                                    <li>Open <a href="{{ \App\Modules\SeoManager\Services\PageSpeed::CREDENTIALS }}" target="_blank" rel="noopener">Credentials<i class="bx bx-link-external ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens in a new tab)</span></a> in the same project. Press <strong>Create credentials</strong>, then <strong>API key</strong>.</li>
                                    <li>Under <strong>API restrictions</strong> tick these two APIs and no other. Leave <strong>Authenticate API calls through a service account</strong> unticked, and leave the <strong>Application restrictions</strong> on <strong>None</strong>. Press <strong>Create</strong>.</li>
                                    <li>Copy the key (it starts with AIza), paste it here and press <strong>Save and test</strong>. A new key can take up to five minutes to start working.</li>
                                </ol>
                                <label for="pKey" class="visually-hidden">PageSpeed Insights API key</label>
                                <div class="d-flex flex-wrap gap-2">
                                    <input type="password" class="form-control w-auto flex-grow-1" id="pKey" autocomplete="off" placeholder="AIza…">
                                    <button type="submit" class="btn btn-primary btn-sm" id="pSave"><i class="bx bx-save me-1"></i>Save and test</button>
                                    <button type="button" class="btn btn-light btn-sm" id="pClear"><i class="bx bx-trash text-danger me-1"></i>Remove the key</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-xl-6">
                {{-- Ubersuggest --}}
                <div class="card" id="ub">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-bulb me-1"></i>Ubersuggest</h4>
                        <p class="small text-secondary">The automatic research asks Ubersuggest for each website's keywords, competitors, backlinks and link-building chances. Connect your account once: you sign in
                            on Ubersuggest's own page, and DS AXIS never sees your password. A free account is enough. After that it runs on the server by itself, with Chrome closed too.</p>
                        <div id="uState"></div>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <a href="{{ route('seo.ubersuggest.connect') }}" class="btn btn-primary btn-sm" id="uConnect"><i class="bx bx-plug me-1"></i><span>Connect Ubersuggest</span></a>
                            <button type="button" class="btn btn-light btn-sm" id="uTest"><i class="bx bx-check-shield me-1"></i>Test</button>
                            <a href="{{ route('seo.research') }}" class="btn btn-light btn-sm" id="uOpen"><i class="bx bx-search-alt me-1"></i>Ubersuggest research</a>
                            <button type="button" class="btn btn-light btn-sm text-danger" id="uOff"><i class="bx bx-unlink me-1"></i>Disconnect</button>
                        </div>
                        <div class="form-text text-body-secondary mt-2">It uses the same daily searches as Ubersuggest's site (asking again about the same website or keyword that day is free).</div>
                    </div>
                </div>

                {{-- Claude --}}
                <div class="card" id="ai">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-bot me-1"></i>AI: Claude</h4>
                        <p class="small text-secondary">Writes the findings, the "what to do" list and the new titles and descriptions. Your own key from
                            <a href="https://console.anthropic.com/" target="_blank" rel="noopener">console.anthropic.com</a> (API keys). Kept encrypted.</p>
                        <div id="aState"></div>
                        <form id="aForm" class="mt-2" novalidate>
                            <label for="aKey" class="form-label">Claude API key</label>
                            <input type="password" class="form-control" id="aKey" name="key" placeholder="sk-ant-…" autocomplete="new-password">
                            <div class="form-text text-body-secondary">Empty keeps the saved key.</div>
                            <div class="row g-2 mt-1">
                                <div class="col-sm-7">
                                    <label for="aModel" class="form-label">Model</label>
                                    <select class="form-select" id="aModel" name="model"></select>
                                </div>
                                <div class="col-sm-5">
                                    <label for="aEffort" class="form-label">How hard it thinks</label>
                                    <select class="form-select" id="aEffort" name="effort">
                                        <option value="low">Low (fast, cheaper)</option>
                                        <option value="medium">Medium</option>
                                        <option value="high">High (slower, deeper)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button>
                                <button type="button" class="btn btn-light btn-sm" id="aTest"><i class="bx bx-plug me-1"></i>Test</button>
                                <button type="button" class="btn btn-light btn-sm text-danger" id="aClear"><i class="bx bx-trash me-1"></i>Remove my key</button>
                            </div>
                        </form>
                    </div>
                </div>

                {{-- the extension --}}
                <div class="card" id="ext">
                    <div class="card-body">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-extension me-1"></i>SEO Helper (Chrome extension) <span class="badge bg-light text-dark align-middle">Optional</span></h4>
                        <p class="small text-secondary">The research does not need it. It is for when you look around on Ubersuggest yourself: the keyword ideas, backlinks and
                            top pages you open there are kept here too.</p>
                        <div id="eState"></div>
                        <ol class="seo-steps-list small mt-3">
                            <li><a href="{{ route('seo.settings.ext-download') }}" class="fw-semibold"><i class="bx bx-download"></i> Download the extension</a> and unzip it.</li>
                            <li>In Chrome open <code>chrome://extensions</code>, turn on <strong>Developer mode</strong>, press <strong>Load unpacked</strong> and pick the unzipped folder.</li>
                            <li>Press <strong>Make a key</strong> below, then click the extension's icon and paste the key.</li>
                            <li>Sign in to <a href="{{ rtrim(config('seo.ubersuggest.base'), '/') }}" target="_blank" rel="noopener">Ubersuggest</a> in the same Chrome. What you look at there now comes into SEO Manager.</li>
                        </ol>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary btn-sm" id="eKey"><i class="bx bx-key me-1"></i>Make a key</button>
                            <a href="{{ route('seo.settings.ext-download') }}" class="btn btn-light btn-sm"><i class="bx bx-download me-1"></i>Download</a>
                        </div>
                        <div class="mt-3" id="eNewKey" hidden>
                            <div class="small text-dark mb-1">Your new key (shown only now):</div>
                            <div class="seo-keybox" id="eKeyText"></div>
                            <button type="button" class="btn btn-sm btn-light mt-2" id="eCopy"><i class="bx bx-copy me-1"></i>Copy</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- what each website carries in its pages: analytics tags, pixels, search engines' codes (Services\SiteTags) --}}
        <div class="card" id="tags">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1"><i class="bx bx-line-chart me-1"></i>Analytics and search verification</h4>
                <p class="small text-secondary mb-3">What each website carries in its pages: the Google Analytics tag, the ad networks' pixels, and the codes that prove to Google Search Console, Bing and the others that the site is yours. Reading Search Console and GA4 here is the Google card above.</p>
                <div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-label="Website" id="tSites"></div>
                <div id="tBody" class="seo-tags-body" aria-live="polite"><div class="small text-secondary"><i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>Loading…</div></div>
            </div>
        </div>

        {{-- the desktop app: fixes the batches switched "Ready to be fixed", analyzes by itself (Services\Desktop) --}}
        @if (!empty($app))
        <div class="card" id="app">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-2">
                    <div class="flex-grow-1" style="min-width: 260px; max-width: 900px;">
                        <h4 class="card-title text-dark mb-1"><i class="bx bx-desktop me-1"></i>Desktop app: fixes the websites by itself</h4>
                        <p class="small text-secondary mb-0">A small Windows app that stays in the taskbar. On the days below it takes the batches you switched to
                            <strong class="text-dark">Ready to be fixed</strong> in the <a href="{{ route('seo.plans') }}">Action plan</a>, fixes them with Claude Code on that computer
                            (in each website's own git folder, and on anee.io in the page texts too, looking things up online and following your notes for the AI), puts the changes online, marks each thing done and sends the sitemap to Google. DS AXIS analyzes every website by itself too.</p>
                    </div>
                    <div id="dState"></div>
                </div>
                <div class="row g-4">
                    <div class="col-lg-6">
                        <h5 class="font-size-14 text-dark mb-2">Set it up once</h5>
                        <ol class="seo-steps-list small">
                            <li><strong>Download the app</strong>, put the file in a folder where it can stay (not Downloads) and open it. Windows may say "Windows protected your PC": press <strong>More info</strong>, then <strong>Run anyway</strong>. It goes to the taskbar, by the clock: click its icon to open it. An older version closes by itself.</li>
                            <li>The computer needs <strong>Claude Code</strong>, signed in (the one in VS Code is enough), and <strong>Git</strong> that can push to the websites' GitHub.</li>
                            <li>Press <strong>Make a connection code</strong> below and paste it in the app's <strong>Settings</strong> tab. There, also tick <strong>Start with Windows</strong>, so it is on when a day comes.</li>
                            <li>In the app's <strong>Websites</strong> tab, pick each website's folder on the computer (the git clone of its GitHub).</li>
                            <li>For the sitemap: in each website's Search Console give the Google service account <strong>Full</strong> permission (Restricted can read, not send a sitemap).</li>
                        </ol>
                        <div class="d-flex flex-wrap gap-2">
                            <a href="{{ route('seo.app.download') }}" class="btn btn-primary btn-sm" id="dDownload"><i class="bx bx-download me-1"></i>Download the app</a>
                            <button type="button" class="btn btn-light btn-sm" id="dKey"><i class="bx bx-key me-1"></i>Make a connection code</button>
                        </div>
                        <div class="mt-3" id="dNewKey" hidden>
                            <div class="small text-dark mb-1">The connection code (shown only now; it works like a password):</div>
                            <div class="seo-keybox" id="dKeyText"></div>
                            <button type="button" class="btn btn-sm btn-light mt-2" id="dCopy"><i class="bx bx-copy me-1"></i>Copy</button>
                        </div>
                        <h5 class="font-size-14 text-dark mt-4 mb-2">Websites</h5>
                        <div id="dSites"></div>
                    </div>
                    <div class="col-lg-6">
                        <form id="dForm" novalidate>
                            <fieldset class="seo-app-when">
                                <div class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" role="switch" id="dFix">
                                    <label class="form-check-label text-dark fw-semibold" for="dFix">Fix the batches that are ready, by itself</label>
                                </div>
                                <div class="seo-app-days" id="dFixDays" role="group" aria-label="Days to fix"></div>
                                <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                    <label for="dFixTime" class="small text-dark mb-0">at</label>
                                    <input type="time" class="form-control form-control-sm w-auto" id="dFixTime" step="300">
                                    <span class="small text-secondary" id="dFixNext"></span>
                                </div>
                                <div class="small text-secondary mt-1">Missed because the computer was off? It runs as soon as the computer and the app are on.</div>
                                <div class="form-check form-switch mt-2" id="dWhenReadyBox" hidden>
                                    <input class="form-check-input" type="checkbox" role="switch" id="dWhenReady">
                                    <label class="form-check-label text-dark" for="dWhenReady">Also as soon as a batch is ready</label>
                                    <div class="small text-secondary">A new batch, or one you switch to <strong>Ready to be fixed</strong>, is fixed within about 10 minutes, without waiting for these days. The batches of one analysis go in one run; what is left waits for the days.</div>
                                </div>
                            </fieldset>
                            <fieldset class="seo-app-when">
                                <div class="form-check form-switch mb-1">
                                    <input class="form-check-input" type="checkbox" role="switch" id="dAnalyze">
                                    <label class="form-check-label text-dark fw-semibold" for="dAnalyze">Analyze every website by itself</label>
                                </div>
                                <div class="seo-app-days" id="dAnalyzeDays" role="group" aria-label="Days to analyze"></div>
                                <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                    <label for="dAnalyzeTime" class="small text-dark mb-0">at</label>
                                    <input type="time" class="form-control form-control-sm w-auto" id="dAnalyzeTime" step="300">
                                    <span class="small text-secondary" id="dAnalyzeNext"></span>
                                </div>
                                <div class="small text-secondary mt-1">The complete analysis of each company, as "Analyze again" in the Action plan does: a new batch of things to do. DS AXIS does it, the computer can be off.</div>
                            </fieldset>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" role="switch" id="dReadyNew">
                                <label class="form-check-label text-dark" for="dReadyNew">New batches are <strong>Ready to be fixed</strong> by themselves</label>
                                <div class="small text-secondary">Off: you look at each new batch first and switch it on in the Action plan.</div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button>
                                <button type="button" class="btn btn-light btn-sm" id="dNow"><i class="bx bx-play me-1"></i>Fix now</button>
                            </div>
                        </form>
                        <h5 class="font-size-14 text-dark mt-4 mb-2">Its last runs</h5>
                        <div id="dRuns"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="dRunModal" tabindex="-1" aria-labelledby="dRunTitle" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title text-dark" id="dRunTitle">What the run did</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body"><div id="dRunHead" class="small text-dark mb-2"></div><pre class="seo-app-log" id="dRunLog"></pre></div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
                </div>
            </div>
        </div>
        @endif
    </div>
@endsection

@section('script')
@include('seo::_js')
<script>
(function () {
    'use strict';
    const R = {
        google: @json(route('seo.settings.google')), gRemove: @json(route('seo.settings.google-remove')), gTest: @json(route('seo.settings.google-test')),
        ai: @json(route('seo.settings.ai')), aTest: @json(route('seo.settings.ai-test')), options: @json(route('seo.settings.options')), psi: @json(route('seo.settings.psi')),
        ubTest: @json(route('seo.ubersuggest.test')), ubOff: @json(route('seo.ubersuggest.disconnect')),
        key: @json(route('seo.settings.ext-key')), status: @json(route('seo.settings.ext-status')),
    };
    const { esc } = Seo;
    let S = @json($state), stepsSet = false;
    const keyBox = (show) => { $('#pKeyBox').prop('hidden', !show); $('#pHow').text(show ? 'Hide the API key' : 'Use an API key instead').attr('aria-expanded', show ? 'true' : 'false'); };
    const MODEL_NAMES = { 'claude-opus-5-5': 'Claude Opus 5.5 (best, the default)', 'claude-sonnet-5-5': 'Claude Sonnet 5.5 (faster)', 'claude-fable-5-2': 'Claude Fable 5.2 (most capable, costs more)', 'claude-haiku-5-5': 'Claude Haiku 5.5 (fastest, cheapest)' };

    function render() {
        const g = S.google;
        $('#gState').html(g.email
            ? '<div class="alert alert-light text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i>' + (g.own ? 'Saved.' : 'Using the key TouristGuidePh already has (RG_GSC_CREDENTIALS) until you save one here.') +
              ' Add this email to each site\'s Search Console and GA4:<div class="seo-keybox mt-2 d-flex align-items-center justify-content-between gap-2"><span id="gEmail">' + esc(g.email) + '</span><button type="button" class="btn btn-sm btn-light" id="gCopy"><i class="bx bx-copy"></i><span class="visually-hidden">Copy</span></button></div></div>'
            : '<div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>No key yet: Search Console and GA4 are not read.</div>');
        $('#gRemove').toggle(!!g.own);

        const a = S.ai;
        $('#aState').html(a.ready
            ? '<div class="alert alert-light text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i>' + (a.own ? 'Your SEO Manager key is saved.' : 'Using the Claude key from <strong>' + esc(a.source) + '</strong> until you save one here.') + '</div>'
            : '<div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>No Claude key yet: checks still find problems by the rules, without the AI\'s findings or written fixes.</div>');
        $('#aModel').html(a.models.map((m) => '<option value="' + m + '"' + (m === a.model ? ' selected' : '') + '>' + esc(MODEL_NAMES[m] || m) + '</option>').join(''));
        $('#aEffort').val(a.effort);
        $('#aClear').toggle(!!a.own);

        const o = S.options;
        $('#oDaily').prop('checked', o.dailyAnalyze); $('#oCrawl').val(o.crawlLimit);
        $('#oResearch').prop('checked', o.autoResearch); $('#oResearchDays').val(o.researchDays);
        $('#oAutoApprove').prop('checked', o.autoApprove !== false);
        const sp = S.speed, last = sp.last, on = !!(last && last.ok);
        const WAY = { key: 'With your API key', account: 'With the Google service account' };
        const tried = (t) => '<div class="mt-1"><strong>' + WAY[t.way] + ':</strong> ' + esc(t.message) + (t.link ? ' <a href="' + esc(t.link) + '" target="_blank" rel="noopener">Open that page in Google Cloud<i class="bx bx-link-external ms-1" aria-hidden="true"></i></a>' : '') +
            (t.said ? '<div class="text-secondary" style="overflow-wrap: anywhere;">Google said: ' + esc(t.said) + '</div>' : '') + '</div>';
        $('#pState').html(on ? '<span class="badge bg-success"><i class="bx bx-check me-1"></i>On</span> ' + (last.pending ? '<i class="bx bx-loader-alt bx-spin text-dark" aria-hidden="true"></i> ' : '') + '<span class="small text-secondary">' + esc(last.message) + ' ' + (last.way === 'account' ? 'Through the Google service account, no key needed.' : 'With your API key.') + ' (' + esc(last.at) + ')</span>'
            : last ? '<div class="alert alert-warning text-dark mb-0 small"><i class="bx bx-error me-1"></i><strong>It does not work yet.</strong>' + (last.tries || []).map(tried).join('') + '</div>'
            : '<span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>' + (sp.own ? 'Key saved, not tried yet' : 'Off') + '</span> <span class="small text-secondary">' + (sp.own ? 'press Test' : 'speed on phones is not tested yet') + '</span>');
        $('#pAccount').prop('hidden', on || !sp.account);
        if (sp.account) { $('#pProject').text(sp.account.project || 'the one of your service account'); $('#pLib').attr('href', sp.links.library); $('#pLibVisitors').attr('href', sp.links.visitors); }
        $('#pTest').toggle(!!(sp.own || sp.account));
        $('#pClear').toggle(!!sp.own);
        if (!stepsSet) { stepsSet = true; keyBox(!sp.account && !on); }

        const u = S.ub;
        $('#uState').html(u.connected
            ? '<div class="alert alert-light text-dark mb-0"><i class="bx bx-check-circle text-success me-1"></i><strong>Connected</strong>' + (u.email ? ' as ' + esc(u.email) : '') + (u.since ? ' <span class="text-secondary">since ' + esc(u.since) + '</span>' : '') + '</div>'
            : '<div class="alert alert-warning text-dark mb-0"><i class="bx bx-info-circle me-1"></i>' + esc(u.problem || 'Not connected yet: websites are not researched.') + '</div>');
        $('#uConnect').toggleClass('btn-primary', !u.connected).toggleClass('btn-light', u.connected).find('span').text(u.connected ? 'Connect another account' : 'Connect Ubersuggest');
        $('#uTest, #uOpen, #uOff').toggleClass('d-none', !u.connected);

        ext(S.ext);
    }
    function ext(e) {
        let h;
        if (!e.paired) { h = '<span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>No key made yet</span>'; }
        else { h = '<span class="badge bg-light text-dark"><i class="bx bx-key me-1"></i>Key ' + esc(e.hint || 'made') + '</span> <span class="small text-secondary">' + (e.seenAt ? 'last used ' + esc(e.seenAt) + (e.version ? ', version ' + esc(e.version) : '') : 'not used yet') + '</span>'; }
        if (e.version && e.latest && e.version !== e.latest) { h += ' <span class="badge bg-info text-white">Version ' + esc(e.latest) + ' is out: download it again</span>'; }
        $('#eState').html(h);
    }

    $('#gFile').on('change', function () {
        const f = this.files[0]; if (!f) { return; }
        const r = new FileReader(); r.onload = () => $('#gJson').val(r.result); r.readAsText(f);
    });
    $('#gForm').on('submit', function (e) {
        e.preventDefault();
        const json = $('#gJson').val().trim();
        if (!json) { toastr.warning('Paste the key or pick the .json file.'); return; }
        Seo.post(R.google, { json }).then((res) => { toastr.success(res.message); $('#gJson').val(''); $('#gFile').val(''); S = res.data; render(); });
    });
    $('#gTest').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.gTest).then((res) => toastr.success(res.message, '', { timeOut: 9000 })).finally(() => $b.prop('disabled', false));
    });
    $('#gRemove').on('click', function () {
        Seo.confirm({ title: 'Remove the Google key?', text: 'Checks stop reading Search Console and GA4 (unless TouristGuidePh\'s key is there).', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.gRemove).then((res) => { toastr.success(res.message); S = res.data; render(); }); }
        });
    });
    $(document).on('click', '#gCopy', () => Seo.copy($('#gEmail').text()));

    $('#aForm').on('submit', function (e) {
        e.preventDefault();
        Seo.post(R.ai, { key: $('#aKey').val().trim(), model: $('#aModel').val(), effort: $('#aEffort').val() }).then((res) => { toastr.success(res.message); $('#aKey').val(''); S = res.data; render(); });
    });
    $('#aTest').on('click', function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Testing…');
        Seo.post(R.aTest).then((res) => toastr.success(res.message)).finally(() => $b.prop('disabled', false).html('<i class="bx bx-plug me-1"></i>Test'));
    });
    $('#aClear').on('click', function () {
        Seo.confirm({ title: 'Remove your Claude key?', text: 'SEO Manager then uses another module\'s Claude key if there is one.', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.ai, { clear: 1, model: $('#aModel').val(), effort: $('#aEffort').val() }).then((res) => { toastr.success('Removed.'); S = res.data; render(); }); }
        });
    });

    $('#uTest').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.post(R.ubTest).then((res) => { toastr.success(res.message, '', { timeOut: 8000 }); S = res.data; render(); }, (e) => { if (e && e.data) { S = e.data; render(); } }).finally(() => $b.prop('disabled', false));
    });
    $('#uOff').on('click', function () {
        Seo.confirm({ title: 'Disconnect Ubersuggest?', text: 'The automatic research stops until you connect it again. What came in stays.', okText: 'Disconnect', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.ubOff).then((res) => { toastr.success(res.message); S = res.data; render(); }); }
        });
    });

    $('#oForm').on('submit', function (e) {
        e.preventDefault();
        Seo.post(R.options, { dailyAnalyze: $('#oDaily').is(':checked') ? 1 : 0, crawlLimit: $('#oCrawl').val(),
            autoResearch: $('#oResearch').is(':checked') ? 1 : 0, researchDays: $('#oResearchDays').val(), autoApprove: $('#oAutoApprove').is(':checked') ? 1 : 0 })
            .then((res) => { toastr.success(res.message); S = res.data; render(); });
    });
    // the PageSpeed key: Google's own test of a page takes up to a minute
    $('#pHow').on('click', () => keyBox($('#pKeyBox').prop('hidden')));
    // Google let us in and still tests the page: its score comes by itself
    let looking = null;
    function look(n) {
        clearTimeout(looking);
        if (!S.speed.last || !S.speed.last.pending || n > 12) { return; }
        looking = setTimeout(() => Seo.post(R.psi, { look: 1 }, { quiet: true }).then((res) => { S = res.data; render(); look(n + 1); }, () => look(n + 1)), 10000);
    }
    look(0);
    function tryKey(data, $b) {
        const html = $b.html(), $all = $('#pSave, #pTest, #pClear, #pKey').prop('disabled', true);
        $b.html('<i class="bx bx-loader-alt bx-spin me-1"></i>Asking Google…');
        $('#pState').html('<span class="small text-dark">Asking Google…</span>');
        return Seo.post(R.psi, data).then((res) => {
            (res.data.works ? toastr.success : toastr.warning)(res.message, '', { timeOut: 10000 });
            $('#pKey').val(''); S = res.data; if (res.data.works) { keyBox(false); } look(0);
        }, () => {}).finally(() => { $all.prop('disabled', false); $b.html(html); render(); });
    }
    $('#pForm').on('submit', function (e) {
        e.preventDefault();
        const key = $('#pKey').val().trim();
        if (!key) { toastr.warning('Paste the API key first.'); return; }
        tryKey({ key }, $('#pSave'));
    });
    $('#pTest').on('click', function () { tryKey({ test: 1 }, $(this)); });
    $('#pClear').on('click', function () {
        Seo.confirm({ title: 'Remove the PageSpeed key?', text: S.speed.account ? 'Checks then use the Google service account.' : 'Checks stop testing speed on phones.', okText: 'Remove', danger: true }).then((yes) => {
            if (yes) { Seo.post(R.psi, { clear: 1 }).then((res) => { toastr.success(res.message); S = res.data; render(); }); }
        });
    });

    $('#eKey').on('click', function () {
        const go = () => Seo.post(R.key).then((res) => {
            toastr.success(res.message);
            $('#eKeyText').text(res.data.token); $('#eNewKey').prop('hidden', false);
            S = res.data.state; render();
        });
        if (S.ext.paired) {
            Seo.confirm({ title: 'Make a new key?', text: 'The extension\'s current key stops working; paste the new one in it.', okText: 'Make a new key' }).then((yes) => { if (yes) { go(); } });
        } else { go(); }
    });
    $('#eCopy').on('click', () => Seo.copy($('#eKeyText').text()));

    // ------------------------------------------------------------------ analytics and search verification (Services\SiteTags)
    const T = { get: @json(route('seo.settings.tags')), save: @json(route('seo.settings.tags-save')), check: @json(route('seo.settings.tags-check')), sites: @json(route('seo.sites')) };
    const TS = @json($tagSites ?? []);
    const LOOK = { ok: ['bx-check-circle text-success', 'Right'], missing: ['bx-error-circle text-danger', 'Not right'], info: ['bx-info-circle text-secondary', 'Note'] };
    let tSite = null, tState = null;
    function tSites() {
        $('#tSites').html(TS.length ? TS.map((x) => '<button type="button" class="btn btn-sm ' + (x.id === tSite ? 'btn-primary' : 'btn-light') + '" data-tsite="' + x.id + '" aria-pressed="' + (x.id === tSite ? 'true' : 'false') + '">' + esc(x.name) + '</button>').join('')
            : '<div class="small text-secondary">No websites yet: add them on <a href="' + T.sites + '">Sites</a>.</div>');
    }
    function tField(f) {
        const id = 'tf_' + String(f.key).replace(/[^a-z0-9]/gi, '_'), desc = f.help ? ' aria-describedby="' + id + 'H"' : '';
        const help = f.help ? '<div class="form-text" id="' + id + 'H">' + esc(f.help) + '</div>' : '';
        if (f.type === 'switch') {
            return '<div class="mb-3"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="' + id + '" data-tkey="' + esc(f.key) + '"' + (f.value ? ' checked' : '') + desc + '>' +
                '<label class="form-check-label text-dark" for="' + id + '">' + esc(f.label) + '</label></div>' + help + '</div>';
        }
        const box = f.type === 'code'
            ? '<textarea class="form-control form-control-sm font-monospace" rows="3" id="' + id + '" data-tkey="' + esc(f.key) + '" placeholder="' + esc(f.placeholder) + '" spellcheck="false"' + desc + '>' + esc(f.value) + '</textarea>'
            : '<input type="text" class="form-control form-control-sm" id="' + id + '" data-tkey="' + esc(f.key) + '" value="' + esc(f.value) + '" placeholder="' + esc(f.placeholder) + '" autocomplete="off" spellcheck="false"' + desc + '>';
        return '<div class="mb-3"><label class="form-label text-dark mb-1" for="' + id + '">' + esc(f.label) + '</label>' + box + help + '</div>';
    }
    function tReports(r) {
        const st = (s, err) => s === 'ok' ? '<span class="text-success">reads fine</span>' : (err ? '<span class="text-danger">' + esc(err) + '</span>' : '<span class="text-secondary">not tested</span>');
        return '<div class="small text-dark mb-2"><i class="bx bx-bar-chart-alt-2 me-1" aria-hidden="true"></i>For its reports SEO Manager reads ' +
            (r.ga4 ? 'GA4 property <code>' + esc(r.ga4) + '</code> (' + st(r.gaStatus, r.gaError) + ')' : 'no GA4 property') + ' and ' +
            (r.gsc ? 'Search Console <code>' + esc(r.gsc) + '</code> (' + st(r.gscStatus, r.gscError) + ')' : 'no Search Console property') +
            '. <a href="' + T.sites + '">Change them on Sites</a>.</div>';
    }
    function tRender() {
        const s = tState;
        if (!s) { return; }
        let h = '<div>' + tReports(s.reports);
        if (s.none) {
            h += '<div class="alert alert-light text-dark mb-0"><i class="bx bx-info-circle me-1" aria-hidden="true"></i>' + esc(s.none) + '</div>';
        } else {
            h += (s.about || []).map((a) => '<div class="small text-dark mb-1"><i class="bx ' + (a.kind === 'ok' ? 'bx-check-circle text-success' : 'bx-info-circle text-secondary') + ' me-1" aria-hidden="true"></i>' + esc(a.text) + '</div>').join('') +
                '<form id="tForm" class="mt-3" novalidate><div class="row g-4">' +
                s.groups.map((g) => '<div class="col-lg-' + (s.groups.length === 2 ? 6 : 4) + '"><h5 class="font-size-14 text-dark mb-3"><i class="bx ' + esc(g.icon) + ' me-1" aria-hidden="true"></i>' + esc(g.title) + '</h5>' + g.fields.map(tField).join('') + '</div>').join('') +
                '</div><div class="d-flex flex-wrap gap-2 align-items-center"><button type="submit" class="btn btn-primary btn-sm" id="tSave"><i class="bx bx-save me-1"></i>Save</button>' +
                '<button type="button" class="btn btn-light btn-sm" id="tCheck"><i class="bx bx-search-alt me-1"></i>Check the live site</button></div></form><div id="tResult" class="mt-3" aria-live="polite"></div>';
        }
        $('#tBody').html(h + '</div>');
    }
    function tLoad(id) {
        tSite = id; tSites();
        const $b = $('#tBody').addClass('is-loading');
        Seo.get(T.get, { site: id }).then((res) => { if (id === tSite) { tState = res.data; tRender(); } }, () => {}).finally(() => $b.removeClass('is-loading'));
    }
    function tValues() {
        const v = {};
        $('#tForm [data-tkey]').each(function () { v[$(this).data('tkey')] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : this.value; });
        return v;
    }
    $('#tSites').on('click', '[data-tsite]', function () { const id = Number($(this).data('tsite')); if (id !== tSite) { tLoad(id); } });
    $('#tBody').on('submit', '#tForm', function (e) {
        e.preventDefault();
        $('#tSave').prop('disabled', true);
        Seo.post(T.save, { site: tSite, values: tValues() }).then((res) => { toastr.success(res.message, '', { timeOut: 9000 }); tState = res.data; tRender(); }, () => {}).finally(() => $('#tSave').prop('disabled', false));
    });
    $('#tBody').on('click', '#tCheck', function () {
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>Reading the live site…');
        Seo.post(T.check, { site: tSite }).then((res) => {
            const r = res.data;
            $('#tResult').html('<div><div class="alert ' + (r.ok ? 'alert-success' : 'alert-warning') + ' text-dark mb-2 small">' + esc(r.message) + ' <span class="text-secondary text-break">(' + esc(r.url) + ')</span></div>' +
                (r.lines.length ? '<ul class="list-unstyled small mb-0">' + r.lines.map((l) => { const k = LOOK[l.state] || LOOK.info; return '<li class="d-flex gap-2 py-1 border-bottom"><i class="bx ' + k[0] + ' mt-1" aria-hidden="true"></i>' +
                    '<span class="text-dark"><span class="visually-hidden">' + k[1] + ': </span><strong>' + esc(l.label) + '</strong>. ' + esc(l.detail) + '</span></li>'; }).join('') + '</ul>' : '') + '</div>');
        }, () => {}).finally(() => $b.prop('disabled', false).html('<i class="bx bx-search-alt me-1"></i>Check the live site'));
    });
    tSites();
    const tFirst = TS.find((x) => x.can) || TS[0];
    if (tFirst) { tLoad(tFirst.id); } else { $('#tBody').empty(); }

    // ------------------------------------------------------------------ the desktop app
    const D = { status: @json(route('seo.app.status')), key: @json(route('seo.app.key')), save: @json(route('seo.app.save')), now: @json(route('seo.app.now')), run: @json(route('seo.app.run')), sitemap: @json(route('seo.app.sitemap')) };
    let A = @json($app ?? null);
    const SHORT = { 1: 'Mon', 2: 'Tue', 3: 'Wed', 4: 'Thu', 5: 'Fri', 6: 'Sat', 7: 'Sun' };
    const RUN = { running: ['bg-info text-white', 'Running'], done: ['bg-success', 'Done'], failed: ['bg-danger', 'Failed'], stopped: ['bg-warning text-dark', 'Stopped'] };
    const TRIG = { schedule: 'On its days', now: 'Fix now', ready: 'A batch was ready', missed: 'Missed day', manual: 'Started in the app' };
    const plural = (n, one, many) => n + ' ' + (n === 1 ? one : (many || one + 's'));
    function days(el, name, on) {
        $(el).html(Object.keys(A.days).map((d) => '<input type="checkbox" class="btn-check" id="' + name + d + '" value="' + d + '"' + (on.includes(Number(d)) ? ' checked' : '') + ' autocomplete="off">' +
            '<label class="btn btn-sm btn-outline-primary" for="' + name + d + '" title="' + esc(A.days[d]) + '">' + SHORT[d] + '</label>').join(''));
    }
    const picked = (el) => $(el).find('input:checked').map(function () { return Number(this.value); }).get();
    function appForm() {
        if (!A) { return; }
        $('#dFix').prop('checked', A.fix.on); days('#dFixDays', 'dfd', A.fix.days); $('#dFixTime').val(A.fix.time);
        $('#dAnalyze').prop('checked', A.analyze.on); days('#dAnalyzeDays', 'dad', A.analyze.days); $('#dAnalyzeTime').val(A.analyze.time);
        $('#dReadyNew').prop('checked', A.readyNew);
        $('#dWhenReadyBox').prop('hidden', A.fixWhenReady === null);
        $('#dWhenReady').prop('checked', !!A.fixWhenReady);
        whenOn();
    }
    function whenOn() {
        $('#dFixDays input, #dFixTime, #dWhenReady').prop('disabled', !$('#dFix').is(':checked'));
        $('#dAnalyzeDays input, #dAnalyzeTime').prop('disabled', !$('#dAnalyze').is(':checked'));
    }
    function app() {
        if (!A) { return; }
        const a = A.app;
        let h;
        if (!a.paired) { h = '<span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>Not set up yet</span>'; }
        else if (a.online) { h = '<span class="badge bg-success"><i class="bx bx-check me-1"></i>Running' + (a.machine ? ' on ' + esc(a.machine) : '') + '</span>'; }
        else { h = '<span class="badge bg-warning text-dark"><i class="bx bx-power-off me-1"></i>' + (a.seenAt ? 'Off since ' + esc(a.seenAt) : 'Code made, the app has not connected yet') + '</span>'; }
        if (a.paired && a.seenAt) { h += '<div class="small text-secondary mt-1">Version ' + esc(a.version || '?') + (a.online ? ', last seen ' + esc(a.seenAt) : '') + '</div>'; }
        const newer = (x, y) => { const p = String(x).split('.').map(Number), q = String(y).split('.').map(Number); for (let i = 0; i < 3; i++) { if ((p[i] || 0) !== (q[i] || 0)) { return (p[i] || 0) > (q[i] || 0); } } return false; };
        if (a.version && A.latest && newer(A.latest, a.version)) { h += '<div class="mt-1"><span class="badge bg-info text-white">Version ' + esc(A.latest) + ' is out: download it again</span></div>'; }
        if (A.running) { h += '<div class="small text-dark mt-1"><i class="bx bx-loader-alt bx-spin me-1"></i>Fixing now, since ' + esc(A.running.startedAt) + '</div>'; }
        $('#dState').html(h);
        $('#dDownload').toggleClass('disabled', !A.available).attr('aria-disabled', A.available ? null : 'true').attr('title', A.available ? null : 'Not on this server yet');
        $('#dKey').html('<i class="bx bx-key me-1"></i>' + (a.paired ? 'Make a new connection code' : 'Make a connection code'));
        const soon = A.fix.readyBatch === 'go' ? ' A batch is ready: the app starts on it at its next look.' : (A.fix.readyBatch === 'wait' ? ' A batch is ready: the app starts on it in a few minutes (it waits until every batch of an analysis is written).' : '');
        $('#dFixNext').html(A.fix.on ? 'Next: ' + esc(A.fix.next) + '. ' + (A.ready ? '<a href="{{ route('seo.plans') }}">' + plural(A.ready, 'thing') + ' ready to be fixed</a>' : 'Nothing is switched ready to be fixed yet.') + soon : 'Off: only Fix now runs it.');
        $('#dAnalyzeNext').text(A.analyze.on ? 'Next: ' + A.analyze.next + (A.analyze.last ? ', last ' + A.analyze.last : '') : 'Off');
        $('#dSites').html(A.sites.length ? '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th class="text-dark">Website</th><th class="text-dark">Folder in the app</th><th class="text-dark">Sitemap sent to Google</th></tr></thead><tbody>' +
            A.sites.map((x) => '<tr><td class="text-dark">' + esc(x.name) + '<div class="small text-secondary">' + esc(x.business) + '</div></td>' +
                '<td>' + (x.folder ? '<span class="badge bg-success"><i class="bx bx-check me-1"></i>Picked</span>' : '<span class="badge bg-light text-dark">Not picked</span>') + '</td>' +
                '<td class="small">' + (x.sitemap.error ? '<span class="text-danger">' + esc(x.sitemap.error) + '</span>' : (x.sitemap.sentAt ? '<span class="text-dark">' + esc(x.sitemap.sentAt) + '</span>' : '<span class="text-secondary">Not yet</span>')) +
                (x.sitemap.dueAt ? '<div class="text-secondary">Next: ' + esc(x.sitemap.dueAt) + '</div>' : '') +
                '<div class="mt-1"><button type="button" class="btn btn-sm btn-light" data-sitemap="' + x.id + '"><i class="bx bx-send me-1" aria-hidden="true"></i>Send now<span class="visually-hidden">: the sitemap of ' + esc(x.name) + '</span></button></div></td></tr>').join('') +
            '</tbody></table></div><div class="small text-secondary mt-2">Google decides when it reads the pages again; sending the sitemap asks it to look soon. Text changes DS AXIS makes itself (where it keeps the page) need no folder.</div>'
            : '<div class="small text-secondary">No websites in SEO Manager yet.</div>');
        const st = (r) => { const x = r.stats, out = []; if (x.fixed) { out.push(plural(x.fixed, 'thing fixed', 'things fixed')); } if (x.texts) { out.push(plural(x.texts, 'text changed', 'texts changed')); } if (x.pages) { out.push(plural(x.pages, 'page written', 'pages written')); } if (x.pushed) { out.push(plural(x.pushed, 'push to a website', 'pushes to websites')); }
            if (x.notPossible) { out.push(x.notPossible + ' not possible'); } if (x.failed) { out.push(x.failed + ' failed'); } if (x.held) { out.push(x.held + ' left for later'); } if (x.person) { out.push(plural(x.person, 'needs', 'need') + ' you'); } return out.join(', ') || 'Nothing to do'; };
        $('#dRuns').html(A.runs.length ? '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th class="text-dark">Started</th><th class="text-dark">Status</th><th class="text-dark">What it did</th><th></th></tr></thead><tbody>' +
            A.runs.map((r) => { const b = RUN[r.status] || RUN.done; return '<tr><td class="text-dark small">' + esc(r.startedAt) + '<div class="text-secondary">' + esc(TRIG[r.trigger] || r.trigger) + (r.minutes ? ', ' + r.minutes + ' min' : '') + '</div></td>' +
                '<td><span class="badge ' + b[0] + '">' + b[1] + '</span></td><td class="small text-dark">' + esc(st(r)) + (r.error ? '<div class="text-danger">' + esc(r.error) + '</div>' : '') + '</td>' +
                '<td class="text-end"><button type="button" class="btn btn-sm btn-light" data-run="' + r.id + '"><i class="bx bx-detail me-1"></i>Log</button></td></tr>'; }).join('') + '</tbody></table></div>'
            : '<div class="small text-secondary">No run yet.</div>');
    }
    if (A) {
        appForm(); app();
        $('#dFix, #dAnalyze').on('change', whenOn);
        $('#dForm').on('submit', function (e) {
            e.preventDefault();
            const $b = $(this).find('[type=submit]').prop('disabled', true);
            Seo.post(D.save, { autoFix: $('#dFix').is(':checked') ? 1 : 0, fixDays: picked('#dFixDays'), fixTime: $('#dFixTime').val(),
                autoAnalyze: $('#dAnalyze').is(':checked') ? 1 : 0, analyzeDays: picked('#dAnalyzeDays'), analyzeTime: $('#dAnalyzeTime').val(), readyNew: $('#dReadyNew').is(':checked') ? 1 : 0,
                ...(A.fixWhenReady === null ? {} : { fixWhenReady: $('#dWhenReady').is(':checked') ? 1 : 0 }) })
                .then((res) => { toastr.success(res.message); A = res.data; appForm(); app(); }, () => {}).finally(() => $b.prop('disabled', false));
        });
        $('#dNow').on('click', function () {
            const $b = $(this).prop('disabled', true);
            Seo.post(D.now).then((res) => { toastr.success(res.message, '', { timeOut: 8000 }); A = res.data; app(); }, () => {}).finally(() => $b.prop('disabled', false));
        });
        $('#dSites').on('click', '[data-sitemap]', function () {   // the sitemap to Google at once, e.g. after a permission was changed
            const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1" aria-hidden="true"></i>Sending…');
            Seo.post(D.sitemap, { id: $b.data('sitemap') }, { quiet: true }).then((res) => { toastr.success(res.message, '', { timeOut: 8000 }); A = res.data; app(); },
                (e) => { toastr.error(e.message, '', { timeOut: 15000 }); if (e.data && e.data.sites) { A = e.data; app(); } else { $b.prop('disabled', false).html('<i class="bx bx-send me-1" aria-hidden="true"></i>Send now'); } });
        });
        $('#dKey').on('click', function () {
            const go = () => Seo.post(D.key).then((res) => { toastr.success(res.message); $('#dKeyText').text(res.data.code); $('#dNewKey').prop('hidden', false); A = res.data.state; app(); }, () => {});
            if (A.app.paired) {
                Seo.confirm({ title: 'Make a new connection code?', text: 'The desktop app\'s current code stops working: paste the new one in the app.', okText: 'Make a new code' }).then((yes) => { if (yes) { go(); } });
            } else { go(); }
        });
        $('#dCopy').on('click', () => Seo.copy($('#dKeyText').text()));
        const runModal = new bootstrap.Modal(document.getElementById('dRunModal'));
        $('#dRuns').on('click', '[data-run]', function () {
            const $b = $(this).prop('disabled', true);
            Seo.get(D.run, { id: $(this).data('run') }).then((res) => {
                const r = res.data;
                $('#dRunHead').text('Started ' + r.startedAt + (r.finishedAt ? ', finished ' + r.finishedAt : '') + (r.machine ? ', on ' + r.machine : '') + (r.version ? ', app ' + r.version : ''));
                $('#dRunLog').text(r.log || 'Nothing written.');
                runModal.show();
            }, () => {}).finally(() => $b.prop('disabled', false));
        });
        setInterval(() => { if (!document.hidden) { Seo.get(D.status, {}, { quiet: true }).then((res) => { A = res.data; app(); }, () => {}); } }, 15000);
    }

    render();
    setInterval(() => { if (!document.hidden) { Seo.get(R.status, {}, { quiet: true }).then((res) => { S.ext = Object.assign(S.ext, res.data); ext(S.ext); }, () => {}); } }, 15000);
})();
</script>
@endsection
