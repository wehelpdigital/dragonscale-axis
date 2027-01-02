@extends('layouts.master')

@section('title') Contacts - CRM @endsection

@section('css')
@include('crm::partials._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') CRM @endslot
        @slot('title') Contacts @endslot
    @endcomponent

    <div id="crm">
        @include('crm::partials._nav', ['tab' => 'contacts'])

        @if (! $collect)
            <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                <i class="bx bx-pause-circle fs-4"></i>
                <div class="text-dark">Lead Finder's people do not come in by themselves now (<a href="{{ route('crm.settings') }}" class="fw-semibold">CRM &gt; Settings</a>).</div>
            </div>
        @endif

        {{-- tiles: each one filters the list --}}
        <div class="row g-3 mb-3">
            <div class="col-6 col-md"><button type="button" class="crm-tile" data-tile="all"><i class="bx bx-group"></i><div><b>{{ number_format($tiles['total']) }}</b><span>Contacts</span></div></button></div>
            <div class="col-6 col-md"><button type="button" class="crm-tile" data-tile="live"><i class="bx bx-envelope-open"></i><div><b>{{ number_format($tiles['live']) }}</b><span>Live emails (replied, clicked, opened)</span></div></button></div>
            <div class="col-6 col-md"><button type="button" class="crm-tile" data-tile="replied"><i class="bx bx-reply"></i><div><b>{{ number_format($tiles['replied']) }}</b><span>Replied</span></div></button></div>
            <div class="col-6 col-md"><button type="button" class="crm-tile" data-tile="canEmail"><i class="bx bx-paper-plane"></i><div><b>{{ number_format($tiles['canEmail']) }}</b><span>Can be emailed</span></div></button></div>
            <div class="col-12 col-md"><button type="button" class="crm-tile" data-tile="week"><i class="bx bx-calendar-plus"></i><div><b>{{ number_format($tiles['week']) }}</b><span>Added in the last 7 days</span></div></button></div>
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                    <div>
                        <h4 class="card-title mb-1">Contacts</h4>
                        <p class="text-secondary small mb-0">Everyone Lead Finder emailed whose address is live comes in by itself, tagged with our company the email was for and as a Lead.
                            @if ($lastRun && ! empty($lastRun['at']))<br>Last look at Lead Finder: {{ \Carbon\Carbon::parse($lastRun['at'])->diffForHumans() }}.@endif</p>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-light" id="btnImport"><i class="bx bx-upload me-1"></i>Import CSV</button>
                        <button type="button" class="btn btn-light" id="btnExport"><i class="bx bx-download me-1"></i>Export</button>
                        <button type="button" class="btn btn-primary" id="btnAdd"><i class="bx bx-plus me-1"></i>Add contact</button>
                    </div>
                </div>

                {{-- our companies --}}
                <div class="mb-2" role="group" aria-label="Our companies" id="companyPills">
                    <span class="text-secondary small me-1">Company:</span>
                    <button type="button" class="crm-pill" data-company="">All</button>
                    @foreach ($companies as $c)
                        <button type="button" class="crm-pill" data-company="{{ $c['key'] }}"><span class="crm-dot" style="background: {{ $c['color'] }}" aria-hidden="true"></span>{{ $c['name'] }} <span class="n">{{ number_format($c['count']) }}</span></button>
                    @endforeach
                    <button type="button" class="crm-pill" data-company="none">No company</button>
                </div>

                {{-- search, filters, views --}}
                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <div class="flex-grow-1" style="min-width: 14rem; max-width: 28rem;">
                        <label class="visually-hidden" for="q">Search</label>
                        <div class="input-group"><span class="input-group-text"><i class="bx bx-search"></i></span>
                            <input type="search" class="form-control" id="q" placeholder="Name, email, business, phone, town..."></div>
                    </div>
                    <button type="button" class="btn btn-light" id="btnFilters" aria-expanded="false" aria-controls="filters"><i class="bx bx-filter-alt me-1"></i>Filters <span class="badge bg-primary ms-1 d-none" id="filterCount"></span></button>
                    <button type="button" class="btn btn-link text-secondary d-none" id="btnClear">Clear the filters</button>
                    <div class="dropdown">
                        <button type="button" class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bx bx-bookmark me-1"></i>Views</button>
                        <div class="dropdown-menu" id="viewsMenu" style="min-width: 16rem;"></div>
                    </div>
                    <div class="ms-auto d-flex align-items-center gap-2">
                        <label class="small text-secondary mb-0" for="sort">Sort</label>
                        <select class="form-select form-select-sm" id="sort" style="width: auto;">
                            <option value="activity">Last activity</option><option value="added">Added</option><option value="name">Name</option>
                            <option value="business">Business</option><option value="email">Email</option><option value="status">Email status</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-light" id="dir" title="Newest / A first, or the other way" aria-label="Change the order"><i class="bx bx-sort-down"></i></button>
                    </div>
                </div>

                <div class="crm-filters d-none" id="filters">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <div class="form-label">Email status</div>
                            <div class="crm-check-list">
                                <div class="form-check"><input class="form-check-input f-status" type="checkbox" value="live" id="st-live"><label class="form-check-label text-dark" for="st-live"><strong>Live</strong> (replied, clicked, opened)</label></div>
                                @foreach ($statuses as $k => $label)
                                    <div class="form-check"><input class="form-check-input f-status" type="checkbox" value="{{ $k }}" id="st-{{ $k }}"><label class="form-check-label text-dark" for="st-{{ $k }}">{{ $label }}</label></div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-label d-flex justify-content-between align-items-center">Tags
                                <select class="form-select form-select-sm w-auto" id="tagMode" aria-label="How the tags count"><option value="any">any of them</option><option value="all">all of them</option><option value="none">none of them</option></select></div>
                            <div class="crm-check-list" id="tagChecks"></div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-label">Came from</div>
                            @foreach ($sources as $k => $label)
                                <div class="form-check"><input class="form-check-input f-source" type="checkbox" value="{{ $k }}" id="src-{{ $k }}"><label class="form-check-label text-dark" for="src-{{ $k }}">{{ $label }}</label></div>
                            @endforeach
                            <label class="form-label mt-2" for="canEmail">Can be emailed</label>
                            <select class="form-select form-select-sm" id="canEmail"><option value="">Either</option><option value="yes">Yes</option><option value="no">No (do not email, bounced, no address)</option></select>
                            <label class="form-label mt-2" for="inFlow">In a CRM flow now</label>
                            <select class="form-select form-select-sm" id="inFlow"><option value="">Either</option><option value="yes">Yes</option><option value="no">No</option></select>
                        </div>
                        <div class="col-md-3">
                            <div class="form-label">Added</div>
                            <div class="d-flex gap-1"><input type="date" class="form-control form-control-sm" id="addedFrom" aria-label="Added from"><input type="date" class="form-control form-control-sm" id="addedTo" aria-label="Added to"></div>
                            <div class="form-label mt-2">Last activity</div>
                            <div class="d-flex gap-1"><input type="date" class="form-control form-control-sm" id="activeFrom" aria-label="Active from"><input type="date" class="form-control form-control-sm" id="activeTo" aria-label="Active to"></div>
                        </div>
                        <div class="col-12">
                            <div class="form-label">Details and custom fields</div>
                            <div id="conditions"></div>
                            <button type="button" class="btn btn-sm btn-light" id="addCondition"><i class="bx bx-plus me-1"></i>Add a condition</button>
                        </div>
                    </div>
                </div>

                {{-- ticks --}}
                <div class="crm-bulk" id="bulk" role="region" aria-label="Ticked contacts">
                    <strong id="bulkCount">0 ticked</strong>
                    <span id="bulkAll" class="small"></span>
                    <span class="flex-grow-1"></span>
                    <button type="button" class="btn btn-warning" data-bulk="email"><i class="bx bx-envelope me-1"></i>Email them</button>
                    <button type="button" class="btn btn-light" data-bulk="flow"><i class="bx bx-git-branch me-1"></i>Put in a flow</button>
                    <div class="dropdown">
                        <button type="button" class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">More</button>
                        <div class="dropdown-menu dropdown-menu-end">
                            <button type="button" class="dropdown-item" data-bulk="tag_add"><i class="bx bx-purchase-tag me-1"></i>Add a tag</button>
                            <button type="button" class="dropdown-item" data-bulk="tag_remove"><i class="bx bx-purchase-tag-alt me-1"></i>Take a tag off</button>
                            <button type="button" class="dropdown-item" data-bulk="company_add"><i class="bx bx-buildings me-1"></i>Add to one of our companies</button>
                            <button type="button" class="dropdown-item" data-bulk="company_remove"><i class="bx bx-building me-1"></i>Take out of one of our companies</button>
                            <button type="button" class="dropdown-item" data-bulk="field_set"><i class="bx bx-edit me-1"></i>Set a detail or field</button>
                            <div class="dropdown-divider"></div>
                            <button type="button" class="dropdown-item" data-bulk="donotemail"><i class="bx bx-block me-1"></i>Mark "Do not email"</button>
                            <button type="button" class="dropdown-item" data-bulk="allow"><i class="bx bx-check-circle me-1"></i>Can be emailed again</button>
                            <button type="button" class="dropdown-item" data-bulk="export"><i class="bx bx-download me-1"></i>Export them</button>
                            <div class="dropdown-divider"></div>
                            <button type="button" class="dropdown-item text-danger" data-bulk="delete"><i class="bx bx-trash me-1"></i>Delete</button>
                        </div>
                    </div>
                    <button type="button" class="btn btn-outline-light" id="bulkClear">Untick</button>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover crm-table mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 2rem;"><input class="form-check-input" type="checkbox" id="tickPage" aria-label="Tick every contact on this page"></th>
                                <th>Contact</th>
                                <th>Email</th>
                                <th>Our companies</th>
                                <th>Tags</th>
                                <th class="text-nowrap" title="Opens / replies / emails sent">Opens · Replies · Sent</th>
                                <th class="text-nowrap">Last activity</th>
                            </tr>
                        </thead>
                        <tbody id="rows"><tr><td colspan="7" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</td></tr></tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                    <div class="small text-secondary" id="summary"></div>
                    <div class="d-flex align-items-center gap-2">
                        <label class="small text-secondary mb-0" for="per">A page</label>
                        <select class="form-select form-select-sm w-auto" id="per">@foreach ($perPage as $n)<option value="{{ $n }}" @selected($n === 50)>{{ $n }}</option>@endforeach</select>
                        <nav aria-label="Pages"><ul class="pagination pagination-sm mb-0" id="pager"></ul></nav>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ==================== modals ==================== --}}

    {{-- add a contact --}}
    <div class="modal fade crm-modal" id="addModal" tabindex="-1" aria-labelledby="addTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="addTitle"><i class="bx bx-user-plus text-primary me-2"></i>Add a contact</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <form id="addForm" novalidate>
                        <div class="row g-2">
                            @foreach ($standard as $k => $label)
                                <div class="col-md-{{ in_array($k, ['email', 'businessName', 'address', 'website'], true) ? 6 : 4 }}">
                                    <label class="form-label" for="add-{{ $k }}">{{ $label }}</label>
                                    <input type="{{ $k === 'email' ? 'email' : 'text' }}" class="form-control" id="add-{{ $k }}" name="{{ $k }}" @if ($k === 'country') value="Philippines" @endif>
                                    <div class="invalid-feedback"></div>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-3"><div class="form-label">Our companies</div>
                            @foreach ($companies as $c)
                                <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="companies[]" value="{{ $c['key'] }}" id="addc-{{ $c['key'] }}"><label class="form-check-label text-dark" for="addc-{{ $c['key'] }}">{{ $c['name'] }}</label></div>
                            @endforeach
                        </div>
                        <div class="mt-3"><div class="form-label">Tags</div><div id="addTags"></div></div>
                        <div class="mt-3" id="addFields"></div>
                    </form>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="addSave"><i class="bx bx-save me-1"></i>Add</button></div>
            </div>
        </div>
    </div>

    {{-- put in a flow --}}
    <div class="modal fade crm-modal" id="flowModal" tabindex="-1" aria-labelledby="flowTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="flowTitle"><i class="bx bx-git-branch text-primary me-2"></i>Put <span class="who"></span> in an email flow</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <p class="text-secondary small">Each flow is one of our companies': its emails go from that company's mailbox, inside its sending hours and daily limit, with an unsubscribe link. Contacts who cannot be emailed are left out, and the company is added to the ones put in.</p>
                    <div id="flowList"><div class="text-center text-secondary py-3"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading&hellip;</div></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="flowPut" disabled><i class="bx bx-log-in-circle me-1"></i>Put them in</button></div>
            </div>
        </div>
    </div>

    {{-- one email to many --}}
    <div class="modal fade crm-modal" id="manyModal" tabindex="-1" aria-labelledby="manyTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="manyTitle"><i class="bx bx-envelope text-primary me-2"></i>Email <span class="who"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="manyFrom">From (one of our companies)</label>
                        <select class="form-select" id="manyFrom"></select>
                        <div class="small mt-1" id="manySender"></div>
                    </div>
                    <div class="mb-2"><label class="form-label" for="manySubject">Subject</label><input type="text" class="form-control" id="manySubject" maxlength="250" placeholder="e.g. {first_name|Hi}, a quick idea for {business_name|your business}"></div>
                    <div class="mb-1"><label class="form-label" for="manyBody">Email</label><textarea class="form-control" id="manyBody" rows="9" maxlength="20000"></textarea></div>
                    <div class="crm-tokens mb-2" data-for="manyBody"></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="manyAnyHour"><label class="form-check-label text-dark" for="manyAnyHour">Send at any hour (off: inside the company's sending hours)</label></div>
                    <p class="small text-secondary mt-2 mb-0">It goes as a flow of its own ("Email: subject") in that company's Email flows, where you see who got it, opened it and clicked. Each person gets it once; those who cannot be emailed are left out.</p>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="manySend"><i class="bx bx-send me-1"></i>Send</button></div>
            </div>
        </div>
    </div>

    {{-- a tag / a company / a field for the ticked ones --}}
    <div class="modal fade crm-modal" id="pickModal" tabindex="-1" aria-labelledby="pickTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="pickTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body" id="pickBody"></div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="pickOk">OK</button></div>
            </div>
        </div>
    </div>

    {{-- import --}}
    <div class="modal fade crm-modal" id="importModal" tabindex="-1" aria-labelledby="importTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title" id="importTitle"><i class="bx bx-upload text-primary me-2"></i>Import contacts from a CSV file</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <div id="imp1">
                        <p class="text-dark">A .csv file with a header row (from Excel or Google Sheets: File &gt; Download / Save as &gt; CSV). 5 MB and 20,000 rows at most.</p>
                        <input type="file" class="form-control" id="impFile" accept=".csv,.txt,.tsv,text/csv" aria-label="The CSV file">
                    </div>
                    <div id="imp2" class="d-none">
                        <p class="text-dark mb-2"><strong id="impTotal"></strong> rows. Say where each column goes (the guesses are filled in):</p>
                        <div class="table-responsive"><table class="table table-sm crm-map"><thead class="table-light"><tr><th>Column in the file</th><th>Example</th><th style="width: 18rem;">Goes to</th></tr></thead><tbody id="impMap"></tbody></table></div>
                        <div class="row g-3">
                            <div class="col-md-4"><div class="form-label">Give everyone these companies of ours</div>
                                @foreach ($companies as $c)
                                    <div class="form-check"><input class="form-check-input imp-company" type="checkbox" value="{{ $c['key'] }}" id="impc-{{ $c['key'] }}"><label class="form-check-label text-dark" for="impc-{{ $c['key'] }}">{{ $c['name'] }}</label></div>
                                @endforeach
                            </div>
                            <div class="col-md-4"><div class="form-label">And these tags</div><div id="impTags" class="crm-check-list"></div></div>
                            <div class="col-md-4"><div class="form-label">An address that is a contact already</div>
                                <div class="form-check"><input class="form-check-input" type="radio" name="impDup" value="fill" id="dup-fill" checked><label class="form-check-label text-dark" for="dup-fill">Fill in only what it does not have yet</label></div>
                                <div class="form-check"><input class="form-check-input" type="radio" name="impDup" value="overwrite" id="dup-over"><label class="form-check-label text-dark" for="dup-over">Write the file's details over it</label></div>
                                <div class="form-check"><input class="form-check-input" type="radio" name="impDup" value="skip" id="dup-skip"><label class="form-check-label text-dark" for="dup-skip">Leave it as it is (the companies and tags above are still added)</label></div>
                            </div>
                        </div>
                    </div>
                    <div id="imp3" class="d-none"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-primary d-none" id="impGo"><i class="bx bx-upload me-1"></i>Import</button></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('crm::partials._js')
<script>
$(function () {
    const { esc, num, post, get, confirm, statusBadge, insertAt } = window.crm;
    const URLS = {
        data: @json(route('crm.contacts.data')), save: @json(route('crm.contact.save')), bulk: @json(route('crm.contacts.bulk')),
        flowOptions: @json(route('crm.flow-options')), flowPut: @json(route('crm.flow-put')), many: @json(route('crm.contacts.email-many')),
        viewSave: @json(route('crm.view.save')), viewDelete: @json(route('crm.view.delete')), exp: @json(route('crm.export')),
        impPreview: @json(route('crm.import.preview')), imp: @json(route('crm.import')), fieldsPage: @json(route('crm.fields')),
    };
    const COMPANIES = @json($companies);
    let TAGS = @json($tags);
    const FIELDS = @json($fields);
    const STANDARD = @json($standard);
    const TOKENS = @json($tokens);
    let VIEWS = @json($views);
    const START = @json((object) $start);
    const KEY = 'crm.contacts.state';
    const company = (k) => COMPANIES.find((c) => c.key === k);
    const tag = (id) => TAGS.find((t) => +t.id === +id);

    // ---------- state ----------
    let F = { q: '', companies: [], tags: [], tagMode: 'any', statuses: [], sources: [], canEmail: '', inFlow: '', addedFrom: '', addedTo: '', activeFrom: '', activeTo: '', conditions: [], sort: 'activity', dir: 'desc' };
    let page = 1, per = 50, total = 0, pageRows = [];
    const ticked = new Set();
    let allMatch = false;
    try {
        const saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');
        if (saved && !Object.keys(START).length) { F = Object.assign(F, saved.F || {}); page = saved.page || 1; per = saved.per || 50; }
    } catch (e) { /* a fresh list */ }
    if (Object.keys(START).length) { F = Object.assign(F, START); }

    const clean = () => {
        const out = {};
        Object.keys(F).forEach((k) => { const v = F[k]; if (Array.isArray(v) ? v.length : (v !== '' && v != null)) out[k] = v; });
        out.conditions = (F.conditions || []).filter((c) => c.field && c.op && (['empty', 'notempty'].includes(c.op) || String(c.value || '').trim() !== ''));
        if (!out.conditions.length) delete out.conditions;
        return out;
    };
    const countFilters = () => ['tags', 'statuses', 'sources'].reduce((n, k) => n + (F[k].length ? 1 : 0), 0)
        + ['canEmail', 'inFlow', 'addedFrom', 'addedTo', 'activeFrom', 'activeTo'].reduce((n, k) => n + (F[k] ? 1 : 0), 0) + (clean().conditions || []).length;

    // ---------- the filters' controls ----------
    function drawTagChecks() {
        $('#tagChecks').html(TAGS.length ? TAGS.map((t) => '<div class="form-check"><input class="form-check-input f-tag" type="checkbox" value="' + t.id + '" id="tg-' + t.id + '"' + (F.tags.map(Number).includes(+t.id) ? ' checked' : '') + '>'
            + '<label class="form-check-label text-dark" for="tg-' + t.id + '"><span class="crm-dot me-1" style="background:' + esc(t.color) + '"></span>' + esc(t.name) + ' <span class="text-secondary small">' + num(t.count) + '</span></label></div>').join('')
            : '<small class="text-secondary">No tags yet (<a href="' + esc(URLS.fieldsPage) + '">Fields &amp; tags</a>).</small>');
    }
    const condFields = () => Object.keys(STANDARD).map((k) => ({ value: k, label: STANDARD[k] })).concat(FIELDS.map((f) => ({ value: 'fields.' + f.key, label: f.label + ' (custom)' })));
    const OPS = [['is', 'is'], ['isnot', 'is not'], ['contains', 'has the words'], ['notcontains', 'does not have'], ['empty', 'is empty'], ['notempty', 'is not empty'], ['gt', 'is more than / after'], ['lt', 'is less than / before']];
    function drawConditions() {
        $('#conditions').html((F.conditions || []).map((c, i) => '<div class="d-flex flex-wrap gap-1 mb-1 cond" data-i="' + i + '">'
            + '<select class="form-select form-select-sm w-auto c-field" aria-label="Field"><option value="">- Field -</option>' + condFields().map((o) => '<option value="' + esc(o.value) + '"' + (o.value === c.field ? ' selected' : '') + '>' + esc(o.label) + '</option>').join('') + '</select>'
            + '<select class="form-select form-select-sm w-auto c-op" aria-label="How">' + OPS.map((o) => '<option value="' + o[0] + '"' + (o[0] === c.op ? ' selected' : '') + '>' + esc(o[1]) + '</option>').join('') + '</select>'
            + '<input type="text" class="form-control form-control-sm c-value" style="max-width: 14rem;" aria-label="Value" value="' + esc(c.value || '') + '"' + (['empty', 'notempty'].includes(c.op) ? ' disabled' : '') + '>'
            + '<button type="button" class="btn btn-sm btn-light c-del" aria-label="Take this condition out"><i class="bx bx-x"></i></button></div>').join(''));
    }
    function paint() {
        $('#q').val(F.q);
        $('#companyPills .crm-pill').each(function () { const k = String($(this).data('company')); $(this).toggleClass('on', k === '' ? !F.companies.length : F.companies.includes(k)).attr('aria-pressed', $(this).hasClass('on')); });
        $('.f-status').each(function () { this.checked = F.statuses.includes(this.value); });
        $('.f-source').each(function () { this.checked = F.sources.includes(this.value); });
        ['canEmail', 'inFlow', 'addedFrom', 'addedTo', 'activeFrom', 'activeTo', 'tagMode'].forEach((k) => $('#' + k).val(F[k] || (k === 'tagMode' ? 'any' : '')));
        $('#sort').val(F.sort); $('#dir i').attr('class', 'bx ' + (F.dir === 'asc' ? 'bx-sort-up' : 'bx-sort-down'));
        $('#per').val(String(per));
        drawTagChecks(); drawConditions();
        const n = countFilters();
        $('#filterCount').text(n).toggleClass('d-none', !n);
        $('#btnClear').toggleClass('d-none', !(n || F.q || F.companies.length));
    }

    // ---------- the list ----------
    let timer = null, req = 0;
    function load(keepPage) {
        if (!keepPage) page = 1;
        sessionStorage.setItem(KEY, JSON.stringify({ F: F, page: page, per: per }));
        const mine = ++req;
        get(URLS.data, { f: JSON.stringify(clean()), page: page, per: per }, null, { quiet: true }).done(function (r) {
            if (mine !== req) return;
            if (!r.success) { $('#rows').html('<tr><td colspan="7" class="text-center text-danger py-4">' + esc(r.message) + '</td></tr>'); return; }
            total = r.data.total; page = r.data.page; pageRows = r.data.rows;
            draw(r.data);
        });
    }
    function draw(d) {
        if (!d.rows.length) {
            $('#rows').html('<tr><td colspan="7"><div class="crm-empty"><i class="bx bx-user-x"></i><p class="text-dark mt-2 mb-1">' + (total === 0 && !countFilters() && !F.q && !F.companies.length ? 'No contacts yet.' : 'No contact fits these filters.') + '</p>'
                + '<small class="text-secondary">' + (total === 0 && !countFilters() && !F.q ? 'Lead Finder\'s live emails come in by themselves every 5 minutes; you can also add people or import a CSV file.' : 'Try fewer filters.') + '</small></div></td></tr>');
        } else {
            $('#rows').html(d.rows.map(row).join(''));
        }
        $('#summary').text(num(d.total) + ' ' + (d.total === 1 ? 'contact' : 'contacts') + ' · ' + num(d.canEmail) + ' can be emailed');
        pager(d.pages);
        bulkBar();
    }
    function row(c) {
        const on = allMatch || ticked.has(c.id);
        const comps = (c.companies || []).map((k) => { const x = company(k); return '<span class="crm-chip"><span class="crm-dot" style="background:' + esc(x ? x.color : '#adb5bd') + '"></span>' + esc(x ? x.name : k) + '</span>'; }).join('');
        const tags = (c.tags || []).map((id) => { const t = tag(id); return t ? '<span class="crm-chip"><span class="crm-dot" style="background:' + esc(t.color) + '"></span>' + esc(t.name) + '</span>' : ''; }).join('');
        const sub = [c.business && c.name ? c.business : '', c.jobTitle, c.place].filter(Boolean).join(' · ');
        return '<tr class="' + (on ? 'ticked' : '') + '" data-id="' + c.id + '">'
            + '<td><input class="form-check-input tick" type="checkbox" aria-label="Tick ' + esc(c.name || c.email || c.business) + '"' + (on ? ' checked' : '') + (allMatch ? ' disabled' : '') + '></td>'
            + '<td><a class="crm-name" href="' + esc(c.url) + '">' + esc(c.name || c.business || c.email || 'No name') + '</a>' + (sub ? '<div class="crm-sub">' + esc(sub) + '</div>' : '') + '</td>'
            + '<td><div class="text-dark small">' + esc(c.email || '—') + '</div>' + statusBadge(c.status)
            + (c.cannot ? ' <span class="badge bg-warning text-dark" title="Cannot be emailed"><i class="bx bx-block me-1"></i>' + esc(c.cannot) + '</span>' : '')
            + (c.inFlows ? ' <span class="badge bg-light text-dark" title="In a CRM email flow now"><i class="bx bx-git-branch me-1"></i>' + c.inFlows + '</span>' : '') + '</td>'
            + '<td>' + (comps || '<span class="text-secondary small">—</span>') + '</td>'
            + '<td>' + (tags || '<span class="text-secondary small">—</span>') + '</td>'
            + '<td class="text-dark small text-nowrap">' + num(c.opens) + ' · ' + num(c.replies) + ' · ' + num(c.sent) + '</td>'
            + '<td class="small text-secondary text-nowrap">' + esc(c.active) + '<div>added ' + esc(c.added) + '</div></td></tr>';
    }
    function pager(pages) {
        if (pages <= 1) { $('#pager').empty(); return; }
        const items = [];
        const add = (p, label, dis, act) => items.push('<li class="page-item' + (dis ? ' disabled' : '') + (act ? ' active' : '') + '"><a class="page-link" href="#" data-p="' + p + '"' + (act ? ' aria-current="page"' : '') + '>' + label + '</a></li>');
        add(page - 1, '&laquo;', page <= 1);
        const from = Math.max(1, page - 2), to = Math.min(pages, page + 2);
        if (from > 1) add(1, '1');
        if (from > 2) items.push('<li class="page-item disabled"><span class="page-link">…</span></li>');
        for (let p = from; p <= to; p++) add(p, String(p), false, p === page);
        if (to < pages - 1) items.push('<li class="page-item disabled"><span class="page-link">…</span></li>');
        if (to < pages) add(pages, String(pages));
        add(page + 1, '&raquo;', page >= pages);
        $('#pager').html(items.join(''));
    }

    // ---------- ticks and the bulk bar ----------
    const tickedCount = () => allMatch ? total : ticked.size;
    const who = () => { const n = tickedCount(); return num(n) + ' ' + (n === 1 ? 'contact' : 'contacts'); };
    function bulkBar() {
        const n = tickedCount();
        $('#bulk').toggleClass('show', n > 0);
        $('#bulkCount').text(allMatch ? 'All ' + num(total) + ' that match' : num(n) + ' ticked');
        const pageAll = pageRows.length && pageRows.every((c) => ticked.has(c.id));
        $('#tickPage').prop('checked', allMatch || pageAll).prop('indeterminate', !allMatch && !pageAll && pageRows.some((c) => ticked.has(c.id)));
        $('#bulkAll').html(!allMatch && pageAll && total > ticked.size ? '<a href="#" id="tickAll">Tick all ' + num(total) + ' that match</a>' : (allMatch ? '<a href="#" id="tickPageOnly">Only this page</a>' : ''));
    }
    const target = () => allMatch ? { all: 1, f: JSON.stringify(clean()) } : { ids: Array.from(ticked) };
    function clearTicks() { ticked.clear(); allMatch = false; $('#rows tr').removeClass('ticked').find('.tick').prop('checked', false).prop('disabled', false); bulkBar(); }

    $('#rows').on('change', '.tick', function () {
        const id = +$(this).closest('tr').data('id');
        this.checked ? ticked.add(id) : ticked.delete(id);
        $(this).closest('tr').toggleClass('ticked', this.checked);
        bulkBar();
    });
    $('#tickPage').on('change', function () {
        if (allMatch) { clearTicks(); return; }
        pageRows.forEach((c) => this.checked ? ticked.add(c.id) : ticked.delete(c.id));
        $('#rows tr[data-id]').toggleClass('ticked', this.checked).find('.tick').prop('checked', this.checked);
        bulkBar();
    });
    $('#bulk').on('click', '#tickAll', function (e) { e.preventDefault(); allMatch = true; $('#rows tr[data-id]').addClass('ticked').find('.tick').prop('checked', true).prop('disabled', true); bulkBar(); });
    $('#bulk').on('click', '#tickPageOnly', function (e) { e.preventDefault(); allMatch = false; ticked.clear(); pageRows.forEach((c) => ticked.add(c.id)); $('#rows .tick').prop('disabled', false); bulkBar(); });
    $('#bulkClear').on('click', clearTicks);

    // ---------- filter events ----------
    $('#q').on('input', function () { clearTimeout(timer); timer = setTimeout(() => { F.q = this.value.trim(); clearTicks(); paint(); load(); }, 350); });
    $('#companyPills').on('click', '.crm-pill', function () {
        const k = String($(this).data('company'));
        if (k === '') F.companies = []; else F.companies = F.companies.includes(k) ? F.companies.filter((x) => x !== k) : F.companies.concat([k]);
        clearTicks(); paint(); load();
    });
    $('#btnFilters').on('click', function () { const show = $('#filters').hasClass('d-none'); $('#filters').toggleClass('d-none', !show); $(this).attr('aria-expanded', show); });
    $('#filters').on('change', '.f-status, .f-source, .f-tag, #canEmail, #inFlow, #addedFrom, #addedTo, #activeFrom, #activeTo, #tagMode', function () {
        F.statuses = $('.f-status:checked').map((i, el) => el.value).get();
        F.sources = $('.f-source:checked').map((i, el) => el.value).get();
        F.tags = $('.f-tag:checked').map((i, el) => +el.value).get();
        ['canEmail', 'inFlow', 'addedFrom', 'addedTo', 'activeFrom', 'activeTo', 'tagMode'].forEach((k) => F[k] = $('#' + k).val() || '');
        clearTicks(); paint(); load();
    });
    $('#addCondition').on('click', function () { F.conditions = (F.conditions || []).concat([{ field: '', op: 'is', value: '' }]); drawConditions(); });
    $('#conditions').on('change input', '.c-field, .c-op, .c-value', function (e) {
        const i = +$(this).closest('.cond').data('i');
        const c = F.conditions[i];
        c.field = $(this).closest('.cond').find('.c-field').val(); c.op = $(this).closest('.cond').find('.c-op').val(); c.value = $(this).closest('.cond').find('.c-value').val();
        $(this).closest('.cond').find('.c-value').prop('disabled', ['empty', 'notempty'].includes(c.op));
        if (e.type === 'input') { clearTimeout(timer); timer = setTimeout(() => { clearTicks(); load(); }, 450); } else { clearTicks(); load(); }
        const n = countFilters(); $('#filterCount').text(n).toggleClass('d-none', !n);
    });
    $('#conditions').on('click', '.c-del', function () { F.conditions.splice(+$(this).closest('.cond').data('i'), 1); drawConditions(); clearTicks(); paint(); load(); });
    $('#btnClear').on('click', function () {
        F = Object.assign(F, { q: '', companies: [], tags: [], tagMode: 'any', statuses: [], sources: [], canEmail: '', inFlow: '', addedFrom: '', addedTo: '', activeFrom: '', activeTo: '', conditions: [] });
        clearTicks(); paint(); load();
    });
    $('[data-tile]').on('click', function () {
        const t = $(this).data('tile');
        F = Object.assign(F, { statuses: [], canEmail: '', addedFrom: '' });
        if (t === 'live') F.statuses = ['live'];
        if (t === 'replied') F.statuses = ['replied'];
        if (t === 'canEmail') F.canEmail = 'yes';
        if (t === 'week') { const d = new Date(Date.now() - 7 * 864e5); F.addedFrom = d.toISOString().slice(0, 10); }
        clearTicks(); paint(); load();
    });
    $('#sort').on('change', function () { F.sort = this.value; paint(); load(); });
    $('#dir').on('click', function () { F.dir = F.dir === 'asc' ? 'desc' : 'asc'; paint(); load(); });
    $('#per').on('change', function () { per = +this.value; load(); });
    $('#pager').on('click', 'a[data-p]', function (e) { e.preventDefault(); if ($(this).parent().hasClass('disabled')) return; page = +$(this).data('p'); load(true); });

    // ---------- saved views ----------
    function drawViews() {
        $('#viewsMenu').html((VIEWS.length ? VIEWS.map((v) => '<div class="d-flex align-items-center"><button type="button" class="dropdown-item flex-grow-1 v-apply" data-id="' + v.id + '">' + esc(v.name) + '</button>'
            + '<button type="button" class="btn btn-sm btn-link text-secondary v-del" data-id="' + v.id + '" aria-label="Delete the view ' + esc(v.name) + '"><i class="bx bx-trash"></i></button></div>').join('')
            : '<span class="dropdown-item-text small text-secondary">No saved views yet.</span>')
            + '<div class="dropdown-divider"></div><button type="button" class="dropdown-item" id="vSave"><i class="bx bx-save me-1"></i>Save these filters as a view</button>');
    }
    $('#viewsMenu').on('click', '.v-apply', function () {
        const v = VIEWS.find((x) => +x.id === +$(this).data('id'));
        if (!v) return;
        F = Object.assign({ q: '', companies: [], tags: [], tagMode: 'any', statuses: [], sources: [], canEmail: '', inFlow: '', addedFrom: '', addedTo: '', activeFrom: '', activeTo: '', conditions: [], sort: 'activity', dir: 'desc' }, v.filters || {});
        clearTicks(); paint(); load();
        if (countFilters()) { $('#filters').removeClass('d-none'); }
    });
    $('#viewsMenu').on('click', '.v-del', function (e) {
        e.stopPropagation();
        const id = +$(this).data('id'); const v = VIEWS.find((x) => +x.id === id);
        confirm({ title: 'Delete the view?', body: 'The view "' + (v ? v.name : '') + '" is deleted (the contacts stay).', ok: 'Delete' }).done(function (yes) {
            if (!yes) return;
            post(URLS.viewDelete, { viewId: id }).done((r) => { if (r.success) { VIEWS = VIEWS.filter((x) => +x.id !== id); drawViews(); } });
        });
    });
    $('#viewsMenu').on('click', '#vSave', function () {
        confirm({ title: 'Save these filters as a view', body: 'The company, the search, the filters and the order are kept under a name.', ask: 'Name of the view', placeholder: 'e.g. anee.io leads who opened', ok: 'Save', danger: false, required: true }).done(function (name) {
            if (!name) return;
            post(URLS.viewSave, { name: name, f: JSON.stringify(clean()) }).done((r) => {
                if (r.success) { VIEWS = VIEWS.filter((x) => +x.id !== +r.data.view.id).concat([r.data.view]).sort((a, b) => a.name.localeCompare(b.name)); drawViews(); }
            });
        });
    });

    // ---------- add a contact ----------
    const tagBoxes = (name, id) => TAGS.map((t) => '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="' + name + '" value="' + t.id + '" id="' + id + t.id + '"><label class="form-check-label text-dark" for="' + id + t.id + '">' + esc(t.name) + '</label></div>').join('') || '<small class="text-secondary">No tags yet.</small>';
    function fieldInput(f, prefix) {
        const id = prefix + f.key, name = 'fields[' + f.key + ']';
        let input;
        if (f.type === 'textarea') input = '<textarea class="form-control" rows="2" id="' + id + '" name="' + name + '"></textarea>';
        else if (f.type === 'select') input = '<select class="form-select" id="' + id + '" name="' + name + '"><option value="">-</option>' + (f.options || []).map((o) => '<option>' + esc(o) + '</option>').join('') + '</select>';
        else if (f.type === 'checkbox') return '<div class="col-md-4"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" value="1" id="' + id + '" name="' + name + '"><label class="form-check-label text-dark" for="' + id + '">' + esc(f.label) + '</label></div></div>';
        else input = '<input type="' + (f.type === 'number' ? 'number' : f.type === 'date' ? 'date' : f.type === 'url' ? 'url' : 'text') + '" class="form-control" id="' + id + '" name="' + name + '">';
        return '<div class="col-md-' + (f.type === 'textarea' ? 12 : 4) + '"><label class="form-label" for="' + id + '">' + esc(f.label) + '</label>' + input + '</div>';
    }
    $('#btnAdd').on('click', function () {
        $('#addForm')[0].reset(); $('#addForm .is-invalid').removeClass('is-invalid');
        $('#addTags').html(tagBoxes('tags[]', 'addt-'));
        $('#addFields').html(FIELDS.length ? '<div class="form-label">Custom fields</div><div class="row g-2">' + FIELDS.map((f) => fieldInput(f, 'addf-')).join('') + '</div>' : '');
        F.companies.length === 1 && F.companies[0] !== 'none' && $('#addc-' + F.companies[0]).prop('checked', true);
        $('#addModal').modal('show');
    });
    $('#addSave').on('click', function () {
        const $b = $(this);
        const data = $('#addForm').serializeArray();
        if (!data.some((x) => x.name === 'companies[]')) data.push({ name: 'companies', value: '' });
        $('#addForm [type=checkbox][name^="fields["]').each(function () { if (!this.checked) data.push({ name: this.name, value: '' }); });
        $('#addForm .is-invalid').removeClass('is-invalid');
        post(URLS.save, $.param(data), $b, { busy: 'Adding' }).done(function (r) {
            if (r.success) { $('#addModal').modal('hide'); load(); return; }
            Object.entries((r.data && r.data.errors) || {}).forEach(([k, msg]) => { const $i = $('#add-' + k); $i.addClass('is-invalid').siblings('.invalid-feedback').text(msg); });
        });
    });

    // ---------- bulk actions ----------
    function bulkDo(action, extra, $btn) {
        return post(URLS.bulk, Object.assign({ action: action }, target(), extra || {}), $btn).done(function (r) {
            if (!r.success) return;
            if (action === 'delete') clearTicks();
            if (r.data && r.data.tag && !tag(r.data.tag.id)) { TAGS.push(r.data.tag); drawTagChecks(); }
            load(true);
        });
    }
    function pick(title, body, onOk) {
        $('#pickTitle').text(title); $('#pickBody').html(body);
        $('#pickOk').off('click').on('click', function () { onOk($(this)); });
        $('#pickModal').modal('show');
    }
    const tagSelect = (withNew) => '<label class="form-label" for="pickTag">Tag</label><select class="form-select" id="pickTag">' + TAGS.map((t) => '<option value="' + t.id + '">' + esc(t.name) + '</option>').join('') + (withNew ? '<option value="new">+ A new tag...</option>' : '') + '</select>'
        + (withNew ? '<input type="text" class="form-control mt-2 d-none" id="pickNewTag" maxlength="60" placeholder="The new tag\'s name" aria-label="The new tag\'s name">' : '');
    const companySelect = () => '<label class="form-label" for="pickCompany">Our company</label><select class="form-select" id="pickCompany">' + COMPANIES.map((c) => '<option value="' + esc(c.key) + '">' + esc(c.name) + '</option>').join('') + '</select>';
    $('#pickModal').on('change', '#pickTag', function () { $('#pickNewTag').toggleClass('d-none', this.value !== 'new'); if (this.value === 'new') $('#pickNewTag').trigger('focus'); });

    $('#bulk').on('click', '[data-bulk]', function () {
        const a = $(this).data('bulk');
        if (a === 'email') return openMany();
        if (a === 'flow') return openFlows();
        if (a === 'export') { window.location = URLS.exp + '?' + $.param(allMatch ? { f: JSON.stringify(clean()) } : { ids: Array.from(ticked) }); return; }
        if (a === 'tag_add') return pick('Add a tag to ' + who(), tagSelect(true), ($b) => {
            const v = $('#pickTag').val();
            bulkDo('tag_add', v === 'new' ? { newTag: $('#pickNewTag').val() } : { tagId: v }, $b).done((r) => r.success && $('#pickModal').modal('hide'));
        });
        if (a === 'tag_remove') return pick('Take a tag off ' + who(), tagSelect(false), ($b) => bulkDo('tag_remove', { tagId: $('#pickTag').val() }, $b).done((r) => r.success && $('#pickModal').modal('hide')));
        if (a === 'company_add') return pick('Add ' + who() + ' to one of our companies', companySelect(), ($b) => bulkDo('company_add', { business: $('#pickCompany').val() }, $b).done((r) => r.success && $('#pickModal').modal('hide')));
        if (a === 'company_remove') return pick('Take ' + who() + ' out of one of our companies', companySelect(), ($b) => bulkDo('company_remove', { business: $('#pickCompany').val() }, $b).done((r) => r.success && $('#pickModal').modal('hide')));
        if (a === 'field_set') return pick('Set a detail of ' + who(), '<label class="form-label" for="pickField">Detail or field</label><select class="form-select mb-2" id="pickField">'
            + condFields().filter((o) => o.value !== 'email').map((o) => '<option value="' + esc(o.value) + '">' + esc(o.label) + '</option>').join('') + '</select>'
            + '<label class="form-label" for="pickValue">Set it to</label><input type="text" class="form-control" id="pickValue" maxlength="500"><small class="text-secondary">Empty clears it.</small>',
            ($b) => bulkDo('field_set', { field: $('#pickField').val(), value: $('#pickValue').val() }, $b).done((r) => r.success && $('#pickModal').modal('hide')));
        if (a === 'donotemail') return confirm({ title: 'Mark ' + who() + ' "Do not email"?', body: 'No CRM email or flow goes to them, and the flows they are in stop for them.', ask: 'Why (optional)', ok: 'Mark them' })
            .done((why) => { if (why !== false) bulkDo('donotemail', { why: why || '' }); });
        if (a === 'allow') return confirm({ title: 'Let ' + who() + ' be emailed again?', body: 'Only the CRM\'s own "Do not email" is taken off: a bounce, an unsubscribe and Lead Finder\'s do-not-email list still keep them out.', ok: 'Yes', danger: false })
            .done((yes) => yes && bulkDo('allow'));
        if (a === 'delete') return confirm({ title: 'Delete ' + who() + '?', body: 'They leave the CRM and its flows stop for them. Lead Finder keeps its own leads, and a contact who comes in from Lead Finder again comes back.', ok: 'Delete' })
            .done((yes) => yes && bulkDo('delete'));
    });

    // ---------- put in a flow ----------
    let FLOWS = null, flowPick = null;
    function openFlows() {
        $('#flowModal .who').text(who()); flowPick = null; $('#flowPut').prop('disabled', true);
        $('#flowModal').modal('show');
        get(URLS.flowOptions, {}, null, { quiet: true }).done(function (r) {
            if (!r.success) return;
            FLOWS = r.data.companies;
            $('#flowList').html(FLOWS.map((c) => '<div class="mb-3"><div class="d-flex align-items-center gap-2 mb-1"><span class="crm-dot" style="background:' + esc(c.color) + '"></span><strong class="text-dark">' + esc(c.name) + '</strong>'
                + '<span class="small ' + (c.problem ? 'text-danger' : 'text-secondary') + '">' + esc(c.problem ? 'Cannot send yet: ' + c.problem : 'From ' + c.sender) + '</span>'
                + '<a class="small ms-auto" href="' + esc(c.flowsUrl) + '" target="_blank" rel="noopener">Its flows <i class="bx bx-link-external"></i></a></div>'
                + (c.flows.length ? c.flows.map((f) => '<div class="form-check"><input class="form-check-input flow-radio" type="radio" name="flowPick" value="' + f.id + '" id="fp-' + f.id + '">'
                    + '<label class="form-check-label text-dark" for="fp-' + f.id + '">' + esc(f.name) + ' <span class="badge ' + (f.on ? 'bg-success' : 'bg-light text-dark') + '">' + (f.on ? 'On' : 'Off') + '</span> <span class="small text-secondary">' + esc(f.trigger) + '</span></label></div>').join('')
                    : '<small class="text-secondary">No flows yet: make one in <a href="' + esc(c.flowsUrl) + '" target="_blank" rel="noopener">its Email flows</a> (Start: "I put people in from the CRM").</small>') + '</div>').join(''));
        });
    }
    $('#flowList').on('change', '.flow-radio', function () { flowPick = +this.value; $('#flowPut').prop('disabled', false); });
    $('#flowPut').on('click', function () {
        if (!flowPick) return;
        post(URLS.flowPut, Object.assign({ flowId: flowPick }, target()), $(this), { busy: 'Putting them in' }).done(function (r) { if (r.success) { $('#flowModal').modal('hide'); load(true); } });
    });

    // ---------- one email to many ----------
    let manyOpts = null;
    const tokenButtons = (forId) => TOKENS.map((t) => '<button type="button" class="btn btn-light" data-token="' + esc(t.token) + '" data-for="' + forId + '" title="' + esc(t.label) + '">' + esc(t.token) + '</button>').join('') + '<button type="button" class="btn btn-light" data-token="{site_link}" data-for="' + forId + '" title="The company\'s website">{site_link}</button>';
    $(document).on('click', '.crm-tokens [data-token]', function () { insertAt(document.getElementById($(this).data('for')), $(this).data('token')); });
    function openMany() {
        $('#manyModal .who').text(who());
        $('.crm-tokens[data-for=manyBody]').html(tokenButtons('manyBody'));
        $('#manyModal').modal('show');
        get(URLS.flowOptions, {}, null, { quiet: true }).done(function (r) {
            if (!r.success) return;
            manyOpts = r.data.companies;
            const pre = F.companies.length === 1 ? F.companies[0] : ($('#manyFrom').val() || '');
            $('#manyFrom').html(manyOpts.map((c) => '<option value="' + esc(c.key) + '"' + (c.key === pre ? ' selected' : '') + '>' + esc(c.name) + '</option>').join('')).trigger('change');
        });
    }
    $('#manyFrom').on('change', function () {
        const c = (manyOpts || []).find((x) => x.key === this.value);
        $('#manySender').html(!c ? '' : c.problem ? '<span class="text-danger"><i class="bx bx-error me-1"></i>Cannot send yet: ' + esc(c.problem) + '</span>' : '<span class="text-secondary">Goes from ' + esc(c.sender) + ', at that company\'s pace (its Email flows\' Settings).</span>');
    });
    $('#manySend').on('click', function () {
        const $b = $(this);
        const data = Object.assign({ business: $('#manyFrom').val(), subject: $('#manySubject').val(), body: $('#manyBody').val(), anyHour: $('#manyAnyHour').is(':checked') ? 1 : 0 }, target());
        confirm({ title: 'Send to ' + who() + '?', body: 'Each one who can be emailed gets it once, from ' + $('#manyFrom option:selected').text() + '.', ok: 'Send', danger: false }).done(function (yes) {
            if (!yes) return;
            post(URLS.many, data, $b, { busy: 'Sending' }).done(function (r) {
                if (!r.success) return;
                $('#manyModal').modal('hide'); $('#manySubject, #manyBody').val('');
                if (r.data.flowUrl) toastr.info('<a href="' + esc(r.data.flowUrl) + '" class="text-white fw-semibold">Open its flow</a> to see who got it.', '', { escapeHtml: false, timeOut: 9000 });
                load(true);
            });
        });
    });

    // ---------- export ----------
    $('#btnExport').on('click', function () { window.location = URLS.exp + '?' + $.param({ f: JSON.stringify(clean()) }); });

    // ---------- import ----------
    let imp = null;
    $('#btnImport').on('click', function () {
        imp = null; $('#impFile').val(''); $('#imp1').removeClass('d-none'); $('#imp2, #imp3').addClass('d-none'); $('#impGo').addClass('d-none').prop('disabled', false);
        $('#impTags').html(TAGS.map((t) => '<div class="form-check"><input class="form-check-input imp-tag" type="checkbox" value="' + t.id + '" id="impt-' + t.id + '"><label class="form-check-label text-dark" for="impt-' + t.id + '">' + esc(t.name) + '</label></div>').join('') || '<small class="text-secondary">No tags yet (a "Tags" column makes them).</small>');
        $('.imp-company').prop('checked', false);
        $('#importModal').modal('show');
    });
    $('#impFile').on('change', function () {
        if (!this.files.length) return;
        const fd = new FormData(); fd.append('file', this.files[0]);
        $('#imp1').append('<div class="small text-secondary mt-2" id="impReading"><i class="bx bx-loader-alt bx-spin me-1"></i>Reading the file&hellip;</div>');
        post(URLS.impPreview, fd, null, { quiet: true }).done(function (r) {
            $('#impReading').remove();
            if (!r.success) { toastr.error(r.message); return; }
            imp = r.data;
            $('#impTotal').text(num(imp.total));
            $('#impMap').html(imp.header.map((h, i) => '<tr><td class="text-dark">' + esc(h || '(column ' + (i + 1) + ')') + '</td><td class="sample">' + esc(imp.sample.map((s) => s[i] || '').filter(Boolean).slice(0, 2).join(' · ')) + '</td>'
                + '<td><select class="form-select form-select-sm imp-to" data-i="' + i + '" aria-label="Where ' + esc(h) + ' goes">' + imp.targets.map((t) => '<option value="' + esc(t.value) + '"' + (t.value === imp.guess[i] ? ' selected' : '') + '>' + esc(t.label) + '</option>').join('') + '</select></td></tr>').join(''));
            $('#imp1').addClass('d-none'); $('#imp2').removeClass('d-none'); $('#impGo').removeClass('d-none');
            if (F.companies.length === 1) $('#impc-' + F.companies[0]).prop('checked', true);
        });
    });
    $('#impGo').on('click', function () {
        if (!imp) return;
        const map = {}; $('.imp-to').each(function () { if (this.value) map[$(this).data('i')] = this.value; });
        post(URLS.imp, { token: imp.token, map: JSON.stringify(map), duplicates: $('input[name=impDup]:checked').val(), companies: $('.imp-company:checked').map((i, el) => el.value).get(), tags: $('.imp-tag:checked').map((i, el) => el.value).get() },
            $(this), { busy: 'Importing', timeout: 600000 }).done(function (r) {
            if (!r.success) return;
            $('#imp2').addClass('d-none'); $('#impGo').addClass('d-none');
            $('#imp3').removeClass('d-none').html('<p class="text-dark"><i class="bx bx-check-circle text-success me-1"></i>' + esc(r.message) + '</p>'
                + (r.data.problems.length ? '<ul class="small text-danger">' + r.data.problems.map((p) => '<li>' + esc(p) + '</li>').join('') + '</ul>' : '')
                + '<p class="small text-secondary mb-0">What Lead Finder knows about the new addresses (opens, replies, bounces) was added to them.</p>');
            load();
        });
    });

    paint(); drawViews(); load(true);
});
</script>
@endsection
