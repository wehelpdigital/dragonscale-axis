@extends('layouts.master')

@section('title') People · Friend finder @endsection

@section('css')
@include('facebook-friends._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Friend finder · People @endslot
    @endcomponent

    <div class="fbf">
        @include('facebook-friends._top')

        @if ($installed)
            <div class="card">
                <div class="card-body">
                    <div class="row g-2 align-items-end" id="fbfFilters">
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fSource">Division</label>
                            <select class="form-select form-select-sm" id="fSource" data-filter="source">
                                <option value="">Both divisions</option>
                                @foreach ($pageData['sources'] as $key => $d)
                                    <option value="{{ $key }}" @selected($pageData['source'] === $key)>{{ $d['label'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fBatch">Batch</label>
                            <select class="form-select form-select-sm" id="fBatch" data-filter="batch">
                                <option value="">All batches</option>
                                @foreach ($pageData['batches'] as $b)
                                    <option value="{{ $b['id'] }}" @selected($pageData['batch'] === $b['id'])>{{ $b['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fGroup">Group</label>
                            <select class="form-select form-select-sm" id="fGroup" data-filter="group">
                                <option value="">All groups</option>
                                @foreach ($pageData['groups'] as $g)
                                    <option value="{{ $g['id'] }}">{{ $g['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fStatus">Status</label>
                            <select class="form-select form-select-sm" id="fStatus" data-filter="status">
                                @foreach (['' => 'Everyone', 'toRead' => 'To read', 'looked' => 'Read, to score', 'toSend' => 'To send', 'waiting' => 'Waiting for an answer',
                                    'accepted' => 'Friends now', 'cancelled' => 'Cancelled', 'declined' => 'Declined or gone', 'skipped' => 'Left out', 'failed' => 'Could not be read'] as $v => $label)
                                    <option value="{{ $v }}" @selected($pageData['status'] === $v)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fWhy">Left out because</label>
                            <select class="form-select form-select-sm" id="fWhy" data-filter="why">
                                <option value="">Any reason</option>
                                @foreach ($pageData['why'] as $key => $label)
                                    <option value="{{ $key }}" @selected(request('why') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fScore">AI score</label>
                            <select class="form-select form-select-sm" id="fScore" data-filter="score">
                                <option value="">Any</option>
                                <option value="50">50 or more</option>
                                <option value="70">70 or more</option>
                                <option value="80">80 or more</option>
                                <option value="90">90 or more</option>
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small text-secondary mb-1" for="fSort">Order</label>
                            <select class="form-select form-select-sm" id="fSort" data-filter="sort">
                                <option value="recent">Latest change first</option>
                                <option value="score">Highest score</option>
                                <option value="followers">Most followers</option>
                                <option value="posts">Most posts a week</option>
                                <option value="active">Most active in the groups</option>
                            </select>
                        </div>
                        <div class="col-12 col-md-6 col-xl-3">
                            <label class="form-label small text-secondary mb-1" for="fQ">Search</label>
                            <input type="search" class="form-control form-control-sm" id="fQ" data-filter="q" placeholder="Name, bio, work" maxlength="80">
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h5 class="card-title text-dark mb-0" id="fbfCount">People</h5>
                        <small class="text-secondary">Scores come from Claude. Someone left out gets no request unless you send one.</small>
                    </div>
                    <div class="table-responsive" id="fbfTableBox">
                        <table class="table table-sm align-middle fbf-table mb-0">
                            <thead>
                                <tr>
                                    <th scope="col" style="width:30px"><input type="checkbox" class="form-check-input" id="fbfAll" aria-label="Pick everyone on this page"></th>
                                    <th scope="col" class="text-secondary">Person</th>
                                    <th scope="col" class="text-secondary">Found in</th>
                                    <th scope="col" class="text-secondary text-end">Followers and posts</th>
                                    <th scope="col" class="text-secondary">AI score</th>
                                    <th scope="col" class="text-secondary">Status</th>
                                </tr>
                            </thead>
                            <tbody id="fbfRows"><tr><td colspan="6" class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</td></tr></tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2">
                        <small class="text-secondary" id="fbfPageInfo"></small>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Pages">
                            <button type="button" class="btn btn-light" id="fbfPrev"><i class="bx bx-chevron-left"></i> Back</button>
                            <button type="button" class="btn btn-light" id="fbfNext">Next <i class="bx bx-chevron-right"></i></button>
                        </div>
                    </div>
                    <div class="fbf-bulk mt-3 d-none" id="fbfBulk" role="region" aria-label="With the people picked">
                        <span id="fbfBulkCount">0 picked</span>
                        <button type="button" class="btn btn-sm btn-light" data-bulk="skip"><i class="bx bx-block me-1"></i>Leave out</button>
                        <button type="button" class="btn btn-sm btn-success" data-bulk="send"><i class="bx bx-user-plus me-1"></i>Send a request anyway</button>
                        <button type="button" class="btn btn-sm btn-light" data-bulk="reread"><i class="bx bx-refresh me-1"></i>Read again</button>
                        <button type="button" class="btn btn-sm btn-link text-white ms-auto" id="fbfBulkClear">Clear</button>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="fbfAskModal" tabindex="-1" aria-labelledby="fbfAskTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="fbfAskTitle">Are you sure?</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body"><p class="text-dark mb-0" id="fbfAskText"></p></div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn btn-primary" id="fbfAskGo">Yes</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
(function () {
    'use strict';
@include('facebook-friends._script-helpers')
    const PAGE = @json($pageData);
    const U = PAGE.routes;
    const st = { page: 1, pages: 1, picked: new Set(), rows: [], req: null, ask: null };

    const filters = () => {
        const out = { page: st.page };
        $('#fbfFilters [data-filter]').each(function () { const v = $(this).val(); if (v !== '' && v !== null) { out[$(this).data('filter')] = v; } });
        return out;
    };
    const initials = (name) => String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();

    function row(p) {
        const sub = [p.creator ? '<span class="badge bg-info text-white me-1">Professional</span>' : '', p.category ? esc(p.category) : ''].filter(Boolean).join(' ');
        const topics = p.topics.length ? '<div class="fbf-topics">' + p.topics.map((t) => '<span>' + esc(t) + '</span>').join('') + '</div>' : '';
        const active = !p.read ? '' : p.postsWeek === null ? '<small class="d-block text-secondary">Posts not read</small>'
            : '<small class="d-block text-secondary">' + Number(p.postsWeek) + ' posts a week' + (p.lastPost ? '<br>last ' + esc(p.lastPost) : '') + '</small>';
        const about = [p.work, p.location].filter(Boolean).map(esc).join(' · ');
        const seen = (p.posts || p.comments) ? '<small class="text-secondary d-block">Seen: ' + (p.posts ? num(p.posts) + ' post(s)' : '') + (p.posts && p.comments ? ', ' : '') + (p.comments ? num(p.comments) + ' comment(s)' : '') + '</small>' : '';
        const score = p.score === null || p.score === undefined ? '<span class="text-secondary">—</span>'
            : '<div class="d-flex gap-2 align-items-start"><span class="fbf-score" style="--v:' + Number(p.score) + '"><span>' + Number(p.score) + '</span></span>'
              + '<small class="text-secondary" style="max-width:240px">' + (p.influence !== null ? 'Reach ' + p.influence + ' · fit ' + p.fit + '<br>' : '') + esc(p.reason || '') + '</small></div>';
        const dates = [p.requestedAt ? 'Sent ' + esc(p.requestedAt) : '', p.acceptedAt ? 'Friends since ' + esc(p.acceptedAt) : '', p.cancelledAt ? 'Cancelled ' + esc(p.cancelledAt) : '',
            p.nextCheckAt && ['requested', 'unsure'].includes(p.status) ? 'Next check ' + esc(p.nextCheckAt) : ''].filter(Boolean).join('<br>');
        const note = p.skipReason || p.lastError;
        const can = p.can.skip || p.can.send || p.can.reread;
        return '<tr data-id="' + p.id + '">'
            + '<td>' + (can ? '<input type="checkbox" class="form-check-input fbf-pick" aria-label="Pick ' + esc(p.name) + '"' + (st.picked.has(p.id) ? ' checked' : '') + '>' : '') + '</td>'
            + '<td><div class="fbf-person"><span class="fbf-avatar" aria-hidden="true">' + esc(initials(p.name)) + '</span><div>'
            + '<a href="' + esc(p.url) + '" target="_blank" rel="noopener" class="text-dark fw-semibold">' + esc(p.name) + ' <i class="bx bx-link-external small text-secondary"></i></a>'
            + (sub ? '<small class="d-block text-secondary">' + sub + '</small>' : '')
            + (about ? '<small class="d-block text-secondary">' + about + '</small>' : '')
            + (p.bio ? '<small class="d-block text-dark mt-1">' + esc(p.bio) + '</small>' : '') + topics + '</div></div></td>'
            + '<td><span class="text-dark">' + esc(p.batch || '—') + '</span><small class="d-block text-secondary">' + esc(p.friendOf ? 'Friend of ' + p.friendOf : (p.group || '')) + '</small>'
            + (p.mutual ? '<small class="d-block text-secondary">' + num(p.mutual) + ' mutual friend' + (p.mutual === 1 ? '' : 's') + '</small>' : '') + seen + '</td>'
            + '<td class="text-end text-dark">' + big(p.followers) + (p.friends ? '<small class="d-block text-secondary">' + big(p.friends) + ' friends</small>' : '')
            + active + (p.engagement !== null ? '<small class="d-block text-secondary">~' + big(p.engagement) + ' reactions a post</small>' : '') + '</td>'
            + '<td>' + score + '</td>'
            + '<td><span class="badge ' + esc(p.statusClass) + '">' + esc(p.statusLabel) + '</span>'
            + (dates ? '<small class="d-block text-secondary mt-1">' + dates + '</small>' : '')
            + (note ? '<small class="d-block text-secondary mt-1">' + esc(note) + '</small>' : '') + '</td>'
            + '</tr>';
    }

    function load() {
        if (st.req) { st.req.abort(); }
        $('#fbfTableBox').addClass('fbf-loading');
        st.req = $.get(U.peopleData, filters()).done(function (res) {
            if (!res.success) { toastr.error(res.message); return; }
            const d = res.data;
            st.rows = d.rows;
            st.pages = d.pages;
            st.page = d.page;
            $('#fbfCount').text(num(d.total) + ' ' + (d.total === 1 ? 'person' : 'people'));
            $('#fbfRows').html(d.rows.length ? d.rows.map(row).join('')
                : '<tr><td colspan="6"><div class="fbf-empty"><i class="bx bx-user-x"></i><p class="text-dark mt-2 mb-1">Nobody here yet.</p><small class="text-secondary">People show up once a batch runs and the extension reads its groups or friends lists. With filters on, try fewer of them.</small></div></td></tr>');
            $('#fbfPageInfo').text(d.total ? 'Page ' + d.page + ' of ' + d.pages : '');
            $('#fbfPrev').prop('disabled', d.page <= 1);
            $('#fbfNext').prop('disabled', d.page >= d.pages);
            $('#fbfAll').prop('checked', false);
        }).fail(function (xhr) {
            if (xhr.statusText !== 'abort') { fail(xhr, 'Could not load the people.'); }
        }).always(function () { st.req = null; $('#fbfTableBox').removeClass('fbf-loading'); });
    }

    function picked() {
        $('#fbfBulk').toggleClass('d-none', st.picked.size === 0);
        $('#fbfBulkCount').text(st.picked.size + ' picked');
    }

    let typing = null;
    $('#fbfFilters').on('change', 'select', function () { st.page = 1; load(); });
    $('#fQ').on('input', function () { clearTimeout(typing); typing = setTimeout(function () { st.page = 1; load(); }, 350); });
    $('#fbfPrev').on('click', function () { if (st.page > 1) { st.page--; load(); } });
    $('#fbfNext').on('click', function () { if (st.page < st.pages) { st.page++; load(); } });
    $('#fbfRows').on('change', '.fbf-pick', function () {
        const id = parseInt($(this).closest('tr').data('id'), 10);
        if (this.checked) { st.picked.add(id); } else { st.picked.delete(id); }
        picked();
    });
    $('#fbfAll').on('change', function () {
        const on = this.checked;
        $('#fbfRows .fbf-pick').each(function () {
            const id = parseInt($(this).closest('tr').data('id'), 10);
            this.checked = on;
            if (on) { st.picked.add(id); } else { st.picked.delete(id); }
        });
        picked();
    });
    $('#fbfBulkClear').on('click', function () { st.picked.clear(); $('#fbfRows .fbf-pick, #fbfAll').prop('checked', false); picked(); });

    const ASK = {
        skip: ['Leave them out?', 'No friend request goes to the people picked. You can send one later from here.', 'Leave out', 'btn-secondary'],
        send: ['Send them a friend request?', 'The people picked go in line for a friend request, highest score first, within the day\'s number and your hours. People already friends or with a request open are left as they are.', 'Send anyway', 'btn-success'],
        reread: ['Read their profiles again?', 'The extension opens their profile again and the AI scores them again.', 'Read again', 'btn-primary']
    };
    $('[data-bulk]').on('click', function () {
        const action = $(this).data('bulk');
        const a = ASK[action];
        st.ask = action;
        $('#fbfAskTitle').text(a[0]);
        $('#fbfAskText').text(a[1]);
        $('#fbfAskGo').attr('class', 'btn ' + a[3]).text(a[2]);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfAskModal')).show();
    });
    $('#fbfAskGo').on('click', function () {
        const $b = $(this);
        busy($b, true);
        post(U.peopleAction, { action: st.ask, ids: Array.from(st.picked) }).done(function (res) {
            if (res.success) { toastr.success(res.message); st.picked.clear(); picked(); load(); } else { toastr.error(res.message); }
        }).fail(function (xhr) { fail(xhr, 'Could not change them.'); })
            .always(function () { busy($b, false); bootstrap.Modal.getOrCreateInstance(document.getElementById('fbfAskModal')).hide(); });
    });

    load();
})();
</script>
@endif
@endsection
