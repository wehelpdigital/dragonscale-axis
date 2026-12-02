@extends('layouts.master')

@section('title') Recordings · Meet @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/css/meet-recording.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meet @endslot
        @slot('title') Recordings & clips @endslot
    @endcomponent

    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif
    @if (session('error'))
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div class="card">
        <div class="card-body">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                <div>
                    <h4 class="card-title mb-1">Recordings</h4>
                    <p class="text-secondary mb-0">Every recorded meeting: its transcript, AI clip ideas for reels, show notes and its public episode page.</p>
                </div>
                <div class="d-flex gap-2">
                    <input type="search" class="form-control form-control-sm" id="mrSearch" placeholder="Search titles" style="max-width: 220px" aria-label="Search recordings">
                    <a href="{{ route('meet.index') }}" class="btn btn-outline-primary btn-sm text-nowrap"><i class="bx bx-video me-1"></i>Meetings</a>
                </div>
            </div>
            <div id="mrList"></div>
        </div>
    </div>
@endsection

@section('script')
<script>window.MEET_RECS = @json($config);</script>
@include('studio._scripts')
<script>
$(function () {
    const C = window.MEET_RECS;
    const esc = Studio.esc;
    let rows = C.rows || [];
    let q = '';

    const T = {
        none: ['bg-light text-dark', 'No transcript'], queued: ['bg-warning text-dark', 'Transcript queued'],
        running: ['bg-info text-white', 'Transcribing…'], done: ['bg-success', 'Transcript'], failed: ['bg-danger', 'Transcript failed'],
    };
    const A = {
        queued: ['bg-warning text-dark', 'AI queued'], running: ['bg-info text-white', 'AI reading…'], failed: ['bg-danger', 'AI failed'],
    };
    const S = {
        recording: ['bg-danger', 'Recording'], saving: ['bg-info text-white', 'Saving…'], uploading: ['bg-info text-white', 'Uploading…'], failed: ['bg-danger', 'Recording failed'],
    };
    const chip = (pair, icon) => '<span class="badge ' + pair[0] + '">' + (icon ? '<i class="bx ' + icon + ' me-1"></i>' : '') + esc(pair[1]) + '</span>';

    function card(r) {
        const chips = [];
        if (S[r.status]) chips.push(chip(S[r.status]));
        chips.push(chip(T[r.transcriptStatus] || T.none, 'bx-text'));
        if (A[r.aiStatus]) chips.push(chip(A[r.aiStatus], 'bx-bot'));
        if (r.clips) chips.push(chip(['bg-primary', r.clips + (r.clips === 1 ? ' clip' : ' clips') + (r.made ? ' · ' + r.made + ' made' : '')], 'bx-movie-play'));
        return '<a class="mr-rec" href="' + esc(r.url) + '">'
            + '<div class="pic">' + (r.thumb ? '<img src="' + esc(r.thumb) + '" alt="" loading="lazy">' : '<i class="bx bx-video-recording"></i>')
            + (r.durationMs ? '<span class="dur">' + Studio.time(r.durationMs / 1000) + '</span>' : '')
            + (r.isPublic ? '<span class="pub badge bg-success"><i class="bx bx-globe me-1"></i>Public</span>' : '') + '</div>'
            + '<div class="body"><div class="title text-dark">' + esc(r.title || 'Untitled recording') + '</div>'
            + '<div class="small text-secondary">' + (r.room ? esc(r.room.title) + ' · ' : '') + esc(r.date) + '</div>'
            + '<div class="mr-chips mt-1">' + chips.join('') + '</div>'
            + '<div class="mt-auto pt-2 small text-primary fw-semibold">Open <i class="bx bx-right-arrow-alt"></i></div></div></a>';
    }

    function render() {
        const list = q ? rows.filter((r) => String(r.title || '').toLowerCase().includes(q) || String(r.room ? r.room.title : '').toLowerCase().includes(q)) : rows;
        if (!rows.length) {
            $('#mrList').html('<div class="text-center py-5"><i class="mdi mdi-video-off-outline text-secondary" style="font-size: 2.6rem;"></i>'
                + '<p class="text-dark mt-2 mb-1">No recordings yet.</p><small class="text-secondary">Start a meeting, press Record, and it shows up here when the meeting ends.</small></div>');
            return;
        }
        if (!list.length) {
            $('#mrList').html('<div class="text-center py-4"><p class="text-dark mb-1">Nothing matches “' + esc(q) + '”.</p></div>');
            return;
        }
        $('#mrList').html('<div class="mr-grid">' + list.map(card).join('') + '</div>');
    }

    $('#mrSearch').on('input', function () {
        q = String(this.value || '').trim().toLowerCase();
        render();
    });

    // statuses move on by themselves (meet:run): look again while something is on its way
    const busy = () => rows.some((r) => ['queued', 'running'].includes(r.transcriptStatus) || ['queued', 'running'].includes(r.aiStatus) || ['recording', 'saving', 'uploading'].includes(r.status));
    setInterval(async function () {
        if (!busy() || document.hidden) return;
        try {
            const res = await Studio.get(C.routes.list);
            rows = res.data || [];
            render();
        } catch (e) { /* next time */ }
    }, 8000);

    render();
});
</script>
@endsection
