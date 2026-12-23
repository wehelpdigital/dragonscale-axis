@extends('layouts.master')

@section('title') Content growth · SEO Manager @endsection

@section('css')
@include('seo::_css')
<style>
    /* SEO Manager > Content growth */
    .gr-steps { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; }
    .gr-step { border: 1px solid #e9ebf0; border-radius: 8px; padding: 10px 12px; background: #fff; min-width: 0; }
    .gr-step-head { display: flex; align-items: center; gap: 6px; font-weight: 600; color: #191919; font-size: 13px; }
    .gr-step-head i { font-size: 18px; }
    .gr-step-state { font-size: 12px; color: #555b6d; margin-top: 2px; }
    .gr-step-note { font-size: 12px; color: #2a3042; margin-top: 6px; line-height: 1.45; }
    .gr-step[data-state="running"] { border-color: #84b9f3; background: #f5f9ff; }
    .gr-step[data-state="failed"] { border-color: #f1b0b7; background: #fff6f7; }
    .gr-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
    .gr-tile { background: #f6f8fb; border-radius: 8px; padding: 10px 12px; }
    .gr-tile b { display: block; font-size: 22px; color: #191919; font-variant-numeric: tabular-nums; }
    .gr-tile span { font-size: 12px; color: #555b6d; }
    .gr-articles { display: flex; flex-direction: column; gap: 10px; }
    .gr-art { border: 1px solid #e9ebf0; border-left: 4px solid #ced4da; border-radius: 8px; padding: 12px 14px; background: #fff; }
    .gr-art[data-status="written"] { border-left-color: #257de0; }
    .gr-art[data-status="published"], .gr-art[data-status="placed"] { border-left-color: #2ca67a; }
    .gr-art[data-status="failed"] { border-left-color: #d64545; }
    .gr-art-title { color: #191919; font-weight: 600; font-size: 15px; margin: 0 0 4px; }
    .gr-art-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 12px; color: #555b6d; }
    .gr-art-meta .badge { font-weight: 500; font-size: 12px; }
    .gr-art-angle { color: #2a3042; font-size: 13px; margin: 6px 0 0; white-space: pre-line; }
    .gr-art-acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; }
    .gr-pick { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 10px 12px; margin-bottom: 10px; border: 1px solid #e9ebf0; border-radius: 8px; background: #f8f9fb; }
    .gr-pick .form-check { margin: 0; }
    .gr-art-head { display: flex; gap: 10px; align-items: flex-start; }
    .gr-art-head .form-check-input { margin-top: 4px; flex: 0 0 auto; width: 1.15em; height: 1.15em; cursor: pointer; }
    .gr-art.is-picked { border-color: #556ee6; background: #f5f7ff; }
    .gr-table td, .gr-table th { font-size: 13px; color: #191919; vertical-align: top; }
    .gr-table td.gr-num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
    .gr-why { color: #555b6d; font-size: 12px; }
    .gr-scroll { max-height: 420px; overflow: auto; }
    .gr-q { display: flex; gap: 8px; padding: 6px 0; border-bottom: 1px solid #eef0f4; font-size: 13px; color: #191919; }
    .gr-q:last-child { border-bottom: 0; }
    .gr-q-where { display: block; font-size: 12px; color: #495057; margin-top: 2px; }
    .gr-q .badge { flex: 0 0 auto; align-self: flex-start; font-weight: 500; }
    .gr-plan-list li { padding: 4px 0; border-bottom: 1px solid #eef0f4; font-size: 13px; }
    .gr-plan-list li:last-child { border-bottom: 0; }
    .gr-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .gr-set .form-label { font-size: 13px; color: #191919; }
    .gr-set .form-text { color: #555b6d; }
    @media (max-width: 991.98px) { .gr-steps { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 575.98px) { .gr-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } .gr-steps { grid-template-columns: 1fr; } .gr-art-acts .btn { flex: 1 1 auto; } }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('seo.dashboard') }}">SEO Manager</a> @endslot
        @slot('title') Content growth @endslot
    @endcomponent

    <div class="seo-page" id="seoGrowth">
        @include('seo::_nav', ['active' => 'seo.growth'])

        @if (empty($sites))
            <div class="card"><div class="card-body"><div class="seo-empty"><i class="bx bx-trending-up"></i><p>Add a website first.</p>
                <small class="text-secondary">Then DS AXIS researches its keywords and writes articles for it every week.</small>
                <div class="seo-empty-acts mt-3"><a href="{{ route('seo.sites') }}?add=1" class="btn btn-primary btn-sm"><i class="bx bx-plus"></i>Add a website</a></div></div></div></div>
        @else
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                    <div>
                        <h4 class="card-title mb-1 text-dark">Content growth</h4>
                        <p class="text-secondary small mb-0">Every week DS AXIS finds keywords with real searches and low competition (Ubersuggest's keyword ideas, in rounds, until it has enough), what people ask on Google and AI assistants,
                            and plans articles for them. What is to be written goes into the <a class="text-primary" href="{{ route('seo.plans') }}">Action plan</a>: the week's best ideas by themselves, and any idea waiting here that you tick and add.
                            DS AXIS writes each one there by itself, by the SEO rules (Yoast's checks, titles, descriptions, pictures with alt texts, structured data, meta tags) and for AI answers.
                            Read them, publish them, take them down or write them again in the Action plan.</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#grSettings" aria-expanded="false" aria-controls="grSettings"><i class="bx bx-cog me-1" aria-hidden="true"></i>Settings</button>
                        <button type="button" class="btn btn-sm btn-primary" id="grNow"><i class="bx bx-play me-1" aria-hidden="true"></i>Grow now</button>
                    </div>
                </div>
                <div class="gr-filters mt-3">
                    <label class="visually-hidden" for="grSite">Website</label>
                    <select class="form-select form-select-sm w-auto" id="grSite">
                        @foreach ($sites as $s)
                            <option value="{{ $s['id'] }}" @selected($siteId === $s['id'])>{{ $s['name'] }} · {{ $s['business'] }}</option>
                        @endforeach
                    </select>
                    <span class="small text-secondary" id="grWhere"></span>
                </div>
                <p class="small text-secondary mt-2 mb-0" id="grNext">
                    @if ($set['on'] && $set['articles'])
                        Next week's run: {{ $nextAt }} (Manila), for every website that grows.
                    @else
                        The weekly run is off: turn it on in Settings, or press Grow now.
                    @endif
                </p>
                @if (!$aiReady)
                    <div class="alert alert-warning text-dark small mt-2 mb-0"><i class="bx bx-error me-1"></i>Add your Claude API key in <a href="{{ route('seo.settings') }}" class="text-primary">SEO Manager > Settings</a>: Claude thinks of the keywords and writes the articles.</div>
                @endif
                @if ($refit)
                    <div class="border rounded p-2 mt-2 small text-dark" id="grRefit">
                        <i class="bx bx-rocket me-1 text-primary" aria-hidden="true"></i><strong>anee.io's posts lead to anee.io.</strong>
                        @if ($set['refits'])
                            DS AXIS reads each post of the blog and the Farmers' questions: one that gives a ready amount, rate, product or schedule, or does not name the anee.io tool with a call to action, is rewritten by anee.io's writer (up to {{ $set['refits'] }} a day), with Undo in the action plan.
                        @else
                            Rewriting the posts that do not is off (Settings).
                        @endif
                        <span class="text-secondary">{{ $refit['read'] }} of {{ $refit['posts'] }} read: {{ $refit['ok'] }} led there already, {{ $refit['done'] }} rewritten{{ $refit['waiting'] ? ', ' . $refit['waiting'] . ' waiting' : '' }}{{ $refit['failed'] ? ', ' . $refit['failed'] . ' left as they were (the rewrite did not pass)' : '' }}{{ $refit['undone'] ? ', ' . $refit['undone'] . ' undone' : '' }}.</span>
                    </div>
                @endif
                @if (!$ubReady)
                    <div class="alert alert-warning text-dark small mt-2 mb-0"><i class="bx bx-error me-1"></i>Connect Ubersuggest in <a href="{{ route('seo.settings') }}" class="text-primary">SEO Manager > Settings</a>: the keyword research asks its keyword ideas.</div>
                @endif

                <div class="collapse mt-3" id="grSettings">
                    <form class="gr-set border-top pt-3" id="grSetForm">
                        <div class="row g-3">
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" id="grOn" name="on" value="1" @checked($set['on'])>
                                    <label class="form-check-label text-dark" for="grOn">Grow every week by itself</label>
                                </div>
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grDay">Day</label>
                                <select class="form-select form-select-sm" id="grDay" name="day">
                                    @foreach ([1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'] as $d => $label)
                                        <option value="{{ $d }}" @selected($set['day'] === $d)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grTime">Time (Manila)</label>
                                <input type="time" class="form-control form-control-sm" id="grTime" name="time" value="{{ $set['time'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grSetArticles">Articles a week, per website</label>
                                <input type="number" min="0" max="10" class="form-control form-control-sm" id="grSetArticles" name="articles" value="{{ $set['articles'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grSetAnswers">Answer pages a week, per website</label>
                                <input type="number" min="0" max="10" class="form-control form-control-sm" id="grSetAnswers" name="answers" value="{{ $set['answers'] }}" aria-describedby="grSetAnswersHelp">
                                <div class="form-text" id="grSetAnswersHelp">Short pages that each answer one question people ask.</div>
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grSetKeywords">Good keywords to find a week</label>
                                <input type="number" min="5" max="100" class="form-control form-control-sm" id="grSetKeywords" name="keywords" value="{{ $set['keywords'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grMinVolume">A good keyword has at least … searches a month</label>
                                <input type="number" min="0" class="form-control form-control-sm" id="grMinVolume" name="minVolume" value="{{ $set['minVolume'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grMaxSd">… and a difficulty of at most (0-100)</label>
                                <input type="number" min="1" max="100" class="form-control form-control-sm" id="grMaxSd" name="maxSd" value="{{ $set['maxSd'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grLookups">Ubersuggest searches a week, per website</label>
                                <input type="number" min="1" max="60" class="form-control form-control-sm" id="grLookups" name="lookups" value="{{ $set['lookups'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grRounds">Research rounds at most</label>
                                <input type="number" min="1" max="8" class="form-control form-control-sm" id="grRounds" name="rounds" value="{{ $set['rounds'] }}">
                            </div>
                            <div class="col-sm-6 col-lg-3">
                                <label class="form-label" for="grRefits">anee.io posts rewritten a day</label>
                                <input type="number" min="0" max="50" class="form-control form-control-sm" id="grRefits" name="refits" value="{{ $set['refits'] }}" aria-describedby="grRefitsHelp">
                                <div class="form-text" id="grRefitsHelp">Posts that do not lead to anee.io, rewritten by anee.io's writer. 0 = off.</div>
                            </div>
                            <div class="col-12">
                                <div class="form-label">Websites that grow</div>
                                <div class="d-flex flex-wrap gap-3">
                                    @foreach ($sites as $s)
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="sites[]" value="{{ $s['id'] }}" id="grSite{{ $s['id'] }}" @checked($s['growthOn'])>
                                            <label class="form-check-label text-dark" for="grSite{{ $s['id'] }}">{{ $s['name'] }} <span class="text-secondary small">({{ $s['format'] === 'anee' ? 'anee.io publishes' : ($s['format'] === 'tg' ? 'blog post' : 'desktop app') }})</span></label>
                                        </div>
                                    @endforeach
                                </div>
                                <div class="form-text">anee.io's and TouristGuide.ph's articles DS AXIS publishes itself; every other website's the desktop app adds to its code. Each search on Ubersuggest counts against your plan's daily searches.</div>
                            </div>
                            <div class="col-12"><button type="submit" class="btn btn-sm btn-primary"><i class="bx bx-save me-1" aria-hidden="true"></i>Save</button></div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                    <h5 class="axc-card-title mb-0" id="grRunTitle">This week</h5>
                    <span class="small text-secondary" id="grRunWhen"></span>
                </div>
                <div id="grRun"><div class="text-secondary small"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</div></div>
                <div class="gr-tiles mt-3" id="grTiles"></div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                    <h5 class="axc-card-title mb-0">In the action plan</h5>
                    <a class="btn btn-sm btn-light" id="grPlanLink" href="{{ route('seo.plans') }}"><i class="bx bx-task me-1" aria-hidden="true"></i>Open the Action plan</a>
                </div>
                <p class="small text-secondary mb-2">Every article and answer page to write is a thing in the Action plan. DS AXIS writes it there; read it, publish it, take it down or write it again there.</p>
                <div id="grInPlan"></div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <h5 class="axc-card-title mb-1" id="grIdeasTitle">Ideas waiting</h5>
                <p class="small text-secondary mb-2">Ideas for articles that are not in the action plan yet. Tick the ones to write and add them with one click; the others wait, and the weekly run picks its best ones by itself.</p>
                <div class="gr-articles" id="grArticles"></div>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-xl-7">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <h5 class="axc-card-title mb-0">Keywords</h5>
                            <label class="visually-hidden" for="grKwFilter">Which keywords</label>
                            <select class="form-select form-select-sm w-auto" id="grKwFilter">
                                <option value="good">Good, not written yet</option>
                                <option value="used">In an article</option>
                                <option value="weak">Too hard or too small</option>
                                <option value="off">Not about the site</option>
                                <option value="">All</option>
                            </select>
                        </div>
                        <div class="gr-scroll table-responsive" id="grKeywords"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-5">
                <div class="card h-100 mb-0">
                    <div class="card-body">
                        <h5 class="axc-card-title mb-1">What people ask</h5>
                        <p class="small text-secondary mb-2">From Google's suggestions, Search Console, and what people ask AI assistants. Each week they are answered: in an article, on a short answer page of their own, or in a section added to a page the website has. Each one says where.</p>
                        <div class="gr-scroll" id="grQuestions"></div>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>

@endsection

@section('script')
@include('seo::_js')
@if (!empty($sites))
<script>
(function () {
    'use strict';
    const R = {
        data: @json(route('seo.growth.data')), content: @json(route('seo.growth.content')), now: @json(route('seo.growth.now')), settings: @json(route('seo.growth.settings')),
        skip: @json(route('seo.growth.skip')), plan: @json(route('seo.growth.plan')), plans: @json(route('seo.plans')),
    };
    const { esc, num } = Seo;
    const st = { siteId: String($('#grSite').val()), d: null, kw: 'good', timer: null, sel: new Set() };
    const STATE = {
        waiting: ['bx-time-five text-secondary', 'Waiting'], running: ['bx-loader-alt bx-spin text-primary', 'Working'], done: ['bx-check-circle text-success', 'Done'],
        skipped: ['bx-minus-circle text-secondary', 'Skipped'], failed: ['bx-error-circle text-danger', 'Stopped'],
    };
    const STATUS = {
        idea: ['bg-light text-dark', 'Idea'], writing: ['bg-info text-white', 'Writing'], written: ['bg-primary', 'Written: read it'], published: ['bg-success', 'On the website'],
        placed: ['bg-success', 'Added by the desktop app'], failed: ['bg-danger', 'Could not be written'], skipped: ['bg-light text-dark', 'Skipped'], undone: ['bg-warning text-dark', 'Taken down'],
    };
    const KW = { good: ['bg-success', 'Good'], used: ['bg-info text-white', 'In an article'], weak: ['bg-warning text-dark', 'Too hard or small'], off: ['bg-light text-dark', 'Not about the site'] };
    const SRC = { google: 'Google', search_console: 'Search Console', ai: 'AI assistants' };
    const DONE = ['published', 'placed'];
    const badge = (pair) => '<span class="badge ' + pair[0] + '">' + esc(pair[1]) + '</span>';

    function load(quiet) {
        return Seo.get(R.data, { siteId: st.siteId }, { quiet: !!quiet }).then((res) => {
            st.d = res.data;
            draw();
            clearTimeout(st.timer);
            if (st.d.open || st.d.contents.some((c) => c.status === 'writing')) { st.timer = setTimeout(() => load(true), 20000); }
        }).catch(() => {});
    }

    function draw() {
        const d = st.d;
        $('#grWhere').text('Its articles go to ' + d.where + '.' + (d.growthOn ? '' : ' This website does not grow every week (Settings).'));
        drawRun(d.runs[0] || null);
        const c = d.counts;
        $('#grTiles').html([[c.good, 'good keywords waiting'], [c.used, 'keywords in articles'], [c.questions, 'things people ask'], [c.published, 'articles on the website']]
            .map((t) => '<div class="gr-tile"><b>' + num(t[0]) + '</b><span>' + esc(t[1]) + '</span></div>').join(''));
        drawInPlan();
        drawIdeas();
        drawKeywords();
        drawQuestions();
    }

    function drawRun(r) {
        if (!r) {
            $('#grRunTitle').text('This week');
            $('#grRunWhen').text('');
            $('#grRun').html('<div class="seo-empty py-3"><i class="bx bx-trending-up" aria-hidden="true"></i><p>Nothing grown for this website yet.</p><small class="text-secondary">Press Grow now, or wait for the weekly run.</small></div>');
            return;
        }
        $('#grRunTitle').text('Week of ' + r.week + (r.trigger === 'now' ? ' (started by you)' : ''));
        $('#grRunWhen').text(r.status === 'done' ? 'Finished ' + (r.finishedAt || '') : r.status === 'failed' ? 'Stopped ' + (r.finishedAt || '') : 'Started ' + (r.startedAt || 'soon') + ', a step a minute');
        const steps = Object.keys(r.steps || {}).map((k) => {
            const s = r.steps[k]; const m = STATE[s.state] || STATE.waiting;
            return '<li class="gr-step" data-state="' + esc(s.state) + '"><div class="gr-step-head"><i class="bx ' + m[0] + '" aria-hidden="true"></i>' + esc(s.label) + '</div>' +
                '<div class="gr-step-state">' + esc(m[1]) + '</div>' + (s.note ? '<div class="gr-step-note">' + esc(s.note) + '</div>' : '') + '</li>';
        }).join('');
        $('#grRun').html('<ol class="gr-steps">' + steps + '</ol>' +
            (r.error ? '<div class="alert alert-danger text-dark small mt-2 mb-0"><i class="bx bx-error-circle me-1"></i>' + esc(r.error) + '</div>' : '') +
            (r.batchId ? '<p class="small text-secondary mt-2 mb-0">Its articles are a batch in the <a class="text-primary" href="' + esc(R.plans + '?business=' + encodeURIComponent(current().businessKey) + '&batch=' + r.batchId) + '">Action plan</a>.</p>' : ''));
    }

    function current() { return @json($sites).find((s) => String(s.id) === st.siteId) || {}; }

    /** The website's articles in the action plan: how far they are, and the batches they are in (links). */
    function drawInPlan() {
        const p = st.d.inPlan || { total: 0, counts: {}, batches: [], business: current().businessKey };
        const link = (id) => R.plans + '?business=' + encodeURIComponent(p.business || '') + (id ? '&batch=' + id : '');
        $('#grPlanLink').attr('href', link(p.batches[0] ? p.batches[0].id : null));
        if (!p.total) {
            $('#grInPlan').html('<p class="text-secondary small mb-0">Nothing of this website in the action plan yet. The weekly run puts its articles there, and so do the ideas you add below.</p>');
            return;
        }
        const words = (c) => [[c.writing, 'being written'], [c.written, 'written'], [c.live, 'on the website'], [c.failed, 'could not be written']]
            .filter((x) => x[0]).map((x) => num(x[0]) + ' ' + x[1]).join(', ') || 'none';
        $('#grInPlan').html('<p class="text-dark mb-2"><strong>' + num(p.total) + ' to write</strong>: ' + esc(words(p.counts)) + '.</p>' +
            '<ul class="list-unstyled mb-0 gr-plan-list">' + p.batches.map((b) => '<li><a class="text-primary" href="' + esc(link(b.id)) + '">' + esc(b.name) + '</a> ' +
                '<span class="text-secondary">' + esc(words(b.counts)) + (b.open ? '' : ', the batch is marked done') + '</span></li>').join('') + '</ul>');
    }

    /** The ideas waiting, to tick and add to the action plan (or skip). */
    function drawIdeas() {
        const ideas = st.d.contents.filter((c) => c.status === 'idea');
        $('#grIdeasTitle').text('Ideas waiting' + (ideas.length ? ' (' + ideas.length + ')' : ''));
        // only ideas still waiting can be picked
        const waiting = new Set(ideas.map((c) => c.id));
        st.sel.forEach((id) => { if (!waiting.has(id)) { st.sel.delete(id); } });
        if (!ideas.length) {
            $('#grArticles').html('<div class="seo-empty py-3"><i class="bx bx-bulb" aria-hidden="true"></i><p>No ideas waiting.</p><small class="text-secondary">The weekly run plans new ones from the keyword research.</small></div>');
            return;
        }
        const bar = '<div class="gr-pick" id="grPick"><div class="form-check"><input class="form-check-input" type="checkbox" id="grPickAll"' + (ideas.every((c) => st.sel.has(c.id)) ? ' checked' : '') + '>'
            + '<label class="form-check-label text-dark" for="grPickAll">Select all ideas (' + num(ideas.length) + ')</label></div>'
            + '<span class="small text-secondary" id="grPickCount"></span>'
            + '<button type="button" class="btn btn-sm btn-primary ms-auto" id="grPickAdd" disabled><i class="bx bx-list-plus me-1" aria-hidden="true"></i>Add to the action plan</button></div>';
        $('#grArticles').html(bar + ideas.map(ideaCard).join(''));
        pickCount();
    }

    function pickCount() {
        const n = st.sel.size;
        $('#grPickCount').text(n ? n + ' picked' : 'Tick the ideas to write');
        $('#grPickAdd').prop('disabled', !n).html('<i class="bx bx-list-plus me-1" aria-hidden="true"></i>Add ' + (n ? n + ' ' : '') + 'to the action plan');
        const ideas = st.d.contents.filter((c) => c.status === 'idea');
        $('#grPickAll').prop('checked', ideas.length > 0 && ideas.every((c) => st.sel.has(c.id)));
    }

    /** The picked ideas into the action plan, where DS AXIS writes them. */
    function addToPlan(ids, btn) {
        const $b = $(btn).prop('disabled', true);
        return Seo.post(R.plan, { ids: ids }).then((res) => {
            ids.forEach((id) => st.sel.delete(id));
            const b = (res.data.batches || [])[0];
            toastr.success(res.message + (b ? ' Open the Action plan to see them.' : ''));
            return load(true);
        }).catch(() => {}).finally(() => $b.prop('disabled', false));
    }

    function ideaCard(c) {
        const on = st.sel.has(c.id);
        return '<div class="gr-art' + (on ? ' is-picked' : '') + '" data-id="' + c.id + '" data-status="idea">' +
            '<div class="gr-art-head"><input class="form-check-input gr-pick-one" type="checkbox" id="grPick' + c.id + '"' + (on ? ' checked' : '') + ' aria-label="Pick: ' + esc(c.title || c.focusKeyword) + '">' +
            '<label for="grPick' + c.id + '" class="gr-art-title mb-0" style="cursor:pointer">' + esc(c.title || c.focusKeyword) + '</label></div>' +
            '<div class="gr-art-meta">' + (c.kind === 'answer' ? '<span class="badge bg-info text-white" title="A short page that answers one question people ask">Answer page</span>' : '') +
                '<span>for "' + esc(c.focusKeyword) + '"' + (c.volume ? ', ' + num(c.volume) + ' searches a month' : '') + '</span>' +
                (c.keywords.length ? '<span>+ ' + c.keywords.length + ' more keyword' + (c.keywords.length === 1 ? '' : 's') + '</span>' : '') +
                (c.questions.length ? '<span>answers ' + c.questions.length + ' question' + (c.questions.length === 1 ? '' : 's') + '</span>' : '') +
            '</div>' +
            (c.angle ? '<p class="gr-art-angle">' + esc(c.angle) + '</p>' : '') +
            '<div class="gr-art-acts"><button type="button" class="btn btn-sm btn-primary" data-act="plan"><i class="bx bx-list-plus me-1" aria-hidden="true"></i>Add to the action plan</button>' +
            '<button type="button" class="btn btn-sm btn-light" data-act="skip"><i class="bx bx-hide me-1" aria-hidden="true"></i>Skip</button></div></div>';
    }

    function drawKeywords() {
        const list = st.d.keywords.filter((k) => !st.kw || k.status === st.kw);
        if (!list.length) { $('#grKeywords').html('<p class="text-secondary small mb-0">None yet.</p>'); return; }
        $('#grKeywords').html('<table class="table table-sm gr-table mb-0"><thead><tr><th scope="col">Keyword</th><th scope="col" class="text-end">Searches a month</th><th scope="col" class="text-end">Difficulty</th><th scope="col">Verdict</th></tr></thead><tbody>' +
            list.map((k) => '<tr><td>' + esc(k.keyword) + (k.place === 'world' ? ' <span class="badge bg-light text-dark" title="Ubersuggest had numbers only for the whole world">world</span>' : '') +
                (k.why ? '<div class="gr-why">' + esc(k.why) + '</div>' : '') + '</td><td class="gr-num">' + num(k.volume) + '</td><td class="gr-num">' + (k.sd === null ? '—' : num(k.sd)) + '</td><td>' + badge(KW[k.status] || KW.off) + '</td></tr>').join('') +
            '</tbody></table>');
    }

    function drawQuestions() {
        const q = st.d.questions;
        if (!q.length) { $('#grQuestions').html('<p class="text-secondary small mb-0">None yet.</p>'); return; }
        $('#grQuestions').html(q.map((x) => '<div class="gr-q"><span class="badge bg-light text-dark">' + esc(SRC[x.source] || x.source) + '</span><span>' + esc(x.text) +
            '<span class="gr-q-where">' + where(x) + '</span></span></div>').join(''));
    }

    /** Where a question is answered, in a few words. */
    function where(x) {
        const c = x.content;
        if (x.useAs === 'page') {
            return '<i class="bx bx-edit-alt me-1" aria-hidden="true"></i>A section of answers on ' + esc(x.page || 'a page') + (x.itemId ? ', in the action plan' : ', in this week\'s batch');
        }
        if (x.useAs === 'skip') { return '<i class="bx bx-minus-circle me-1" aria-hidden="true"></i>Left out: not for this website'; }
        if (c) {
            const what = c.kind === 'answer' ? 'Its own answer page' : 'An article';
            const how = DONE.includes(c.status) ? ', on the website' : c.status === 'idea' ? ' (an idea, written in a coming week)' : c.status === 'writing' ? ', being written' : c.status === 'written' ? ', written' : ' (' + esc((STATUS[c.status] || [0, c.status])[1]) + ')';
            return '<i class="bx ' + (DONE.includes(c.status) ? 'bx-check-circle text-success' : 'bx-file') + ' me-1" aria-hidden="true"></i>' + what + how + ': ' + esc(c.title);
        }
        return '<i class="bx bx-time-five me-1" aria-hidden="true"></i>Answered in the next weekly run';
    }

    /* ---------------------------------------------------------------- actions */
    function skip(id, btn) {
        const $b = $(btn).prop('disabled', true);
        return Seo.confirm({ title: 'Skip this idea?', okText: 'Skip', text: 'It is not written, and its keyword is not suggested again.' }).then((yes) => {
            if (!yes) { return $b.prop('disabled', false); }
            return Seo.post(R.skip, { id: id }).then((res) => { toastr.success(res.message); return load(true); }).catch(() => {}).finally(() => $b.prop('disabled', false));
        });
    }

    $('#grArticles').on('change', '.gr-pick-one', function () {
        const id = Number($(this).closest('.gr-art').data('id'));
        if (this.checked) { st.sel.add(id); } else { st.sel.delete(id); }
        $(this).closest('.gr-art').toggleClass('is-picked', this.checked);
        pickCount();
    });
    $('#grArticles').on('change', '#grPickAll', function () {
        const on = this.checked;
        st.d.contents.filter((c) => c.status === 'idea').forEach((c) => { if (on) { st.sel.add(c.id); } else { st.sel.delete(c.id); } });
        $('#grArticles .gr-pick-one').prop('checked', on).closest('.gr-art').toggleClass('is-picked', on);
        pickCount();
    });
    $('#grArticles').on('click', '#grPickAdd', function () { if (st.sel.size) { addToPlan(Array.from(st.sel), this); } });
    $('#grArticles').on('click', '[data-act]', function () {
        const id = Number($(this).closest('.gr-art').data('id'));
        if ($(this).data('act') === 'plan') { return addToPlan([id], this); }
        skip(id, this);
    });
    $('#grNow').on('click', function () {
        const $b = $(this).prop('disabled', true);
        Seo.askUb(R.now, { siteId: st.siteId }).then((res) => { toastr.success(res.message); return load(true); }).catch(() => {}).finally(() => $b.prop('disabled', false));
    });
    $('#grSite').on('change', function () {
        st.siteId = String($(this).val());
        st.sel.clear();
        const u = new URL(window.location.href); u.searchParams.set('siteId', st.siteId); history.replaceState(null, '', u);
        load();
    });
    $('#grKwFilter').on('change', function () { st.kw = String($(this).val()); drawKeywords(); });
    $('#grSetForm').on('submit', function (e) {
        e.preventDefault();
        const f = this;
        const data = { on: f.on.checked ? 1 : 0, day: f.day.value, time: f.time.value, articles: f.articles.value, answers: f.answers.value, keywords: f.keywords.value, minVolume: f.minVolume.value,
            maxSd: f.maxSd.value, lookups: f.lookups.value, rounds: f.rounds.value, refits: f.refits.value, sites: $(f).find('[name="sites[]"]:checked').map(function () { return this.value; }).get() };
        const $b = $(f).find('[type=submit]').prop('disabled', true);
        Seo.post(R.settings, data).then((res) => { toastr.success(res.message); return load(true); }).finally(() => $b.prop('disabled', false));
    });

    load();
})();
</script>
@endif
@endsection
