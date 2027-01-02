@extends('layouts.master')

@section('title') Course access · Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Course access @endslot
    @endcomponent

    <div class="vd vds">
        @include('vd::support._top')

        @if ($installed && ! $courseSite)
            <div class="card">
                <div class="card-body">
                    <div class="vd-empty">
                        <i class="bx bx-book-open text-secondary"></i>
                        <p class="text-dark mt-2 mb-1">{{ $courseMissing['message'] }}</p>
                        <small class="text-secondary">Install the DS AXIS Course Connector plugin on the LearnDash site and connect it. Then any customer's courses show here.</small>
                        @if ($courseMissing['url'])
                            <div class="mt-3"><a href="{{ $courseMissing['url'] }}" class="btn btn-primary btn-sm"><i class="bx bxl-wordpress me-1"></i>WordPress sites</a></div>
                        @endif
                    </div>
                </div>
            </div>
        @elseif ($installed)
            <div class="card">
                <div class="card-body">
                    <form id="vdsAForm" class="row g-2 align-items-end" autocomplete="off">
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="vdsAEmail">The customer's email</label>
                            <input type="email" class="form-control" id="vdsAEmail" maxlength="190" value="{{ $email }}" placeholder="name@example.com">
                        </div>
                        <div class="col-md-6 d-flex gap-2">
                            <button type="submit" class="btn btn-primary" id="vdsAGo"><i class="bx bx-search me-1"></i>Check their access</button>
                            <span class="small text-secondary align-self-center">On {{ $courseSite->name }}{{ $keapReady ? ', with their Keap tags' : '' }}.</span>
                        </div>
                    </form>
                    @if (! $keapReady)
                        <p class="small text-secondary mt-2 mb-0"><i class="bx bx-info-circle me-1"></i>Keap is not connected, so access can only be given by enrolling directly. <a href="{{ $urls['settings'] }}">Connect Keap</a> to give it by tag.</p>
                    @endif
                </div>
            </div>

            <div id="vdsAResult"></div>
        @endif
    </div>
@endsection

@section('script')
@include('vd::support._js')
@if ($installed && $courseSite)
<script>
    (function () {
        var urls = @json($urls);
        var esc = vds.esc, last = null;

        function lookup(fresh) {
            var email = $.trim($('#vdsAEmail').val()).toLowerCase();
            if (!email) { toastr.error('Type an email address.'); return; }
            history.replaceState(null, '', '?email=' + encodeURIComponent(email));
            $('#vdsAResult').html('<div class="card"><div class="card-body vds-loading"><i class="bx bx-loader-alt bx-spin me-1"></i>Asking the course site…</div></div>');
            vds.get(urls.lookup, { email: email, fresh: fresh ? 1 : 0 }, $('#vdsAGo'), { quiet: true, quietError: true }).then(function (r) {
                if (!r.success) { $('#vdsAResult').html('<div class="card"><div class="card-body text-danger">' + esc(r.message) + '</div></div>'); return; }
                last = r.data;
                show(r.data, []);
            });
        }

        function show(d, steps) {
            var c = d.course || {}, k = d.keap || {}, html = '';
            if (steps && steps.length) {
                html += '<div class="card mb-3"><div class="card-body"><h5 class="card-title text-dark">What was done</h5>' + steps.map(function (s) {
                    return '<div class="small">' + vds.action(s.status) + ' <span class="text-dark">' + esc(s.label) + '</span>' + (s.error ? ' <span class="text-danger">' + esc(s.error) + '</span>' : '') + '</div>';
                }).join('') + '</div></div>';
            }
            if (!c.found) {
                $('#vdsAResult').html(html + '<div class="card"><div class="card-body"><div class="vd-empty"><i class="bx bx-user-x text-secondary"></i>'
                    + '<p class="text-dark mt-2 mb-1">The course site has no account with ' + esc(d.email) + '.</p>'
                    + '<small class="text-secondary">They may use another email: ask them, or look them up in the Keap explorer.</small>'
                    + '<div class="mt-3"><a class="btn btn-light btn-sm" href="' + esc(urls.keap) + '?q=' + encodeURIComponent(d.email) + '"><i class="bx bx-id-card me-1"></i>Keap explorer</a></div></div></div></div>');
                return;
            }
            var u = c.user || {};
            html += '<div class="row g-3"><div class="col-lg-4"><div class="card"><div class="card-body vds-side">'
                + '<h5 class="text-dark"><i class="bx bx-user"></i>Their account</h5><dl class="vds-kv">'
                + '<dt>Name</dt><dd>' + esc(u.name || '') + '</dd><dt>Sign-in name</dt><dd>' + esc(u.login || '') + '</dd><dt>Email</dt><dd>' + esc(u.email || d.email) + '</dd>'
                + '<dt>Since</dt><dd>' + vds.date(u.registered, false) + '</dd><dt>Last sign-in</dt><dd>' + (u.last_login ? vds.date(u.last_login) : '<span class="text-secondary">Not known</span>') + '</dd>'
                + '<dt>Roles</dt><dd>' + esc((u.roles || []).join(', ')) + '</dd>'
                + ((c.groups || []).length ? '<dt>Groups</dt><dd>' + esc(c.groups.map(function (g) { return g.title; }).join(', ')) + '</dd>' : '') + '</dl>'
                + '<h5 class="text-dark mt-3"><i class="bx bx-id-card"></i>Keap</h5>';
            if (k.contactId) {
                html += '<p class="small text-dark mb-1">Contact #' + esc(k.contactId) + (k.url ? ' · <a href="' + esc(k.url) + '" target="_blank" rel="noopener">Open in Keap</a>' : '')
                    + ' · <a href="' + esc(urls.keap) + '?id=' + encodeURIComponent(k.contactId) + '">Explorer</a></p>'
                    + '<p class="small text-secondary mb-0">' + (k.tagIds || []).length + ' tag' + ((k.tagIds || []).length === 1 ? '' : 's') + ' in Keap'
                    + (c.keap && c.keap.bridge ? '; the course site reads them with ' + esc(c.keap.bridge) : '') + '.</p>';
            } else {
                html += '<p class="small text-secondary mb-0">' + esc(k.error || 'No Keap contact.') + '</p>';
            }
            html += '<div class="mt-3"><button type="button" class="btn btn-light btn-sm vds-acc" data-do="sync"><i class="bx bx-sync me-1"></i>Read their Keap tags again</button></div>'
                + '</div></div></div><div class="col-lg-8"><div class="card"><div class="card-body">'
                + '<div class="d-flex align-items-center mb-2"><h5 class="card-title text-dark mb-0 me-auto">Courses</h5>'
                + '<button type="button" class="btn btn-light btn-sm" id="vdsAFresh" title="Ask again"><i class="bx bx-refresh"></i></button></div>';
            html += (c.courses || []).map(function (co) {
                var tags = (co.tags_needed || []).map(function (id) {
                    var has = (k.tagIds || []).indexOf(String(id)) !== -1;
                    return '<span class="badge ' + (has ? 'bg-success text-white' : 'bg-light text-dark') + ' me-1">' + esc((k.names || {})[id] || ('Tag ' + id)) + (has ? ' ✓' : '') + '</span>';
                }).join('');
                var btns = co.access
                    ? '<button type="button" class="btn btn-link btn-sm text-danger p-0 vds-acc" data-do="unenroll" data-id="' + co.id + '" data-title="' + esc(co.title) + '">Remove access</button>'
                    : ((co.tags_needed || []).length && k.contactId ? '<button type="button" class="btn btn-soft-success btn-sm vds-acc" data-do="give_tags" data-id="' + co.id + '" data-title="' + esc(co.title) + '"><i class="bx bx-purchase-tag me-1"></i>Give access by Keap tag</button> ' : '')
                        + '<button type="button" class="btn btn-light btn-sm vds-acc" data-do="enroll" data-id="' + co.id + '" data-title="' + esc(co.title) + '"><i class="bx bx-log-in me-1"></i>Enrol directly</button>';
                return '<div class="vds-course"><div class="d-flex gap-2 align-items-start"><div class="me-auto"><a class="text-dark fw-semibold" href="' + esc(co.url) + '" target="_blank" rel="noopener">' + esc(co.title) + '</a>'
                    + ' <small class="text-secondary">#' + co.id + '</small></div>'
                    + (co.access ? '<span class="badge bg-success text-white">Has access</span>' : '<span class="badge bg-warning text-dark">No access</span>') + '</div>'
                    + (co.access ? '<div class="progress my-2"><div class="progress-bar bg-success" style="width:' + Math.max(0, Math.min(100, co.percent)) + '%"></div></div>'
                        + '<div class="small text-secondary">' + co.percent + '% · ' + co.steps_done + ' of ' + co.steps_total + ' steps'
                        + (co.access_from ? ' · since ' + vds.date(co.access_from, false) : '') + (co.last_activity ? ' · last active ' + vds.date(co.last_activity, false) : '')
                        + (co.completed_at ? ' · finished ' + vds.date(co.completed_at, false) : '') + '</div>' : '')
                    + (tags ? '<div class="small text-secondary mt-1">Keap tags that give it: ' + tags + '</div>' : '<div class="small text-secondary mt-1">No Keap tag gives it: enrol directly.</div>')
                    + '<div class="mt-2">' + btns + '</div></div>';
            }).join('') || '<p class="text-secondary mb-0">No course on the course site.</p>';
            html += '</div></div></div></div>';
            $('#vdsAResult').html(html);
        }

        $('#vdsAForm').on('submit', function (e) { e.preventDefault(); lookup(false); });
        $(document).on('click', '#vdsAFresh', function () { lookup(true); });
        $(document).on('click', '.vds-acc', function () {
            if (!last) return;
            var $b = $(this), what = $b.data('do'), id = $b.data('id'), title = String($b.data('title') || ''), email = last.email;
            var co = ((last.course || {}).courses || []).filter(function (x) { return x.id === id; })[0];
            var missing = co ? (co.tags_needed || []).filter(function (t) { return ((last.keap || {}).tagIds || []).indexOf(String(t)) === -1; }) : [];
            var texts = {
                give_tags: ['Give access by Keap tag?', 'Apply ' + (missing.length ? missing.map(function (t) { return '"' + ((last.keap.names || {})[t] || ('Tag ' + t)) + '"'; }).join(', ') : 'no new tag (they have them)')
                    + ' to ' + email + ' in Keap, then the course site reads their tags again so "' + title + '" opens for them. Campaigns that start with the tag start for them too.', 'Give access'],
                enroll: ['Enrol directly?', 'The course site gives ' + email + ' access to "' + title + '" now, without a Keap tag.', 'Enrol'],
                unenroll: ['Remove access?', email + ' can no longer open "' + title + '". If one of their Keap tags gives it, the course site may give it back.', 'Remove access'],
                sync: ['Read their Keap tags again?', 'The course site reads ' + email + '\'s Keap tags again, so access follows them.', 'Read them again'],
            }[what];
            vds.confirm({ title: texts[0], body: '<p class="mb-0">' + esc(texts[1]) + '</p>', ok: texts[2], danger: what === 'unenroll' }).then(function (y) {
                if (!y) return;
                vds.post(urls.act, { action: what, email: email, courseId: id || '' }, $b, { busy: 'Working…' }).then(function (r) {
                    if (r.data && r.data.course) { last.course = r.data.course; last.keap = r.data.keap; show(last, r.data.steps || []); }
                });
            });
        });

        if ($.trim($('#vdsAEmail').val())) lookup(false);
    })();
</script>
@endif
@endsection
