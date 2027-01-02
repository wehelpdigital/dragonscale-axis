@extends('layouts.master')

@section('title') {{ $event->title }} @endsection

@section('css')
@include('vd::partials._css')
<style>
    .vd .vd-draft { white-space: pre-wrap; color: #343a40; font-size: .9rem; }
    .vd .vd-step { border: 1px solid #e9ebf0; border-radius: .6rem; padding: .85rem 1rem; height: 100%; }
    .vd .vd-step h6 { display: flex; align-items: center; gap: .45rem; margin: 0 0 .35rem; color: #343a40; }
    .vd .vd-step h6 i { font-size: 1.2rem; color: #0f766e; }
</style>
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') AI Event Creator @endslot
        @slot('title') {{ \Illuminate\Support\Str::limit($event->title, 60) }} @endslot
    @endcomponent

    @php
        $local = $event->localStart();
        $d = is_array($event->drafts) ? $event->drafts : [];
    @endphp
    <div class="vd">
        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-start gap-2">
                    <div class="me-auto">
                        <h4 class="mb-1 text-dark">{{ $event->title }}</h4>
                        <p class="text-dark mb-1">
                            {{ $kinds[$event->kind] ?? $event->kind }} ·
                            {{ $local ? $local->format('l, F j, Y g:i A') : '' }} ({{ str_replace('_', ' ', $event->timezone) }}) ·
                            {{ $event->durationMinutes }} minutes
                        </p>
                        @if ($event->timezone !== 'Asia/Manila')<small class="text-secondary">In Manila: {{ $event->startsAt?->format('D, M j, Y g:i A') }}</small>@endif
                    </div>
                    @if ($event->status === 'canceled')<span class="badge bg-secondary fs-6">Canceled</span>
                    @elseif ($event->status === 'done')<span class="badge bg-success fs-6">Over</span>
                    @else<span class="badge bg-primary fs-6">Planned</span>@endif
                </div>
                <p class="vd-draft mt-3 mb-3">{{ $event->about }}</p>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-light btn-sm" id="vdEdit"><i class="bx bx-edit me-1"></i>Change</button>
                    @if ($event->status === 'canceled')
                        <button type="button" class="btn btn-light btn-sm vd-status" data-status="planned"><i class="bx bx-undo me-1"></i>Plan it again</button>
                    @elseif ($event->status === 'planned')
                        <button type="button" class="btn btn-light btn-sm vd-status" data-status="canceled"><i class="bx bx-x me-1"></i>Cancel the event</button>
                    @endif
                    <button type="button" class="btn btn-light btn-sm" id="vdDelete"><i class="bx bx-trash text-danger me-1"></i>Delete</button>
                </div>
            </div>
        </div>

        <div class="row g-3 mb-3">
            @foreach ($steps as $key => $s)
                <div class="col-sm-6 col-xl-3">
                    <div class="vd-step">
                        <h6><i class="bx {{ $stepInfo[$key]['icon'] }}"></i>{{ $loop->iteration }}. {{ $stepInfo[$key]['label'] }}</h6>
                        <span class="badge {{ $states[$s['state']][1] ?? 'bg-light text-dark' }}">{{ $states[$s['state']][0] ?? $s['state'] }}</span>
                        <p class="small text-secondary mt-2 mb-0">{{ $s['note'] ?: $stepInfo[$key]['about'] }}</p>
                        @if ($key === 'report')
                            <div class="mt-2">
                                <label for="vdReplay" class="form-label small text-dark mb-1">The replay's link</label>
                                <div class="input-group input-group-sm">
                                    <input type="url" class="form-control" id="vdReplay" value="{{ $event->replayUrl }}" placeholder="https://…">
                                    <button type="button" class="btn btn-outline-primary" id="vdReplaySave">Save</button>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        <div class="card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <h4 class="card-title mb-0 me-auto">The AI's texts</h4>
                    @if ($event->draftedAt)<small class="text-secondary">Written {{ $event->draftedAt->diffForHumans() }}</small>@endif
                    <button type="button" class="btn btn-primary btn-sm" id="vdWrite" @disabled(! $aiReady)><i class="bx bx-bot me-1"></i>{{ $d ? 'Write again' : 'Write them' }}</button>
                </div>
                @if (! $aiReady)
                    <div class="alert alert-warning text-dark mb-3"><i class="bx bx-key me-1"></i>Add an AI key in Studio &gt; Settings &gt; AI and the AI writes these texts.</div>
                @endif
                @if ($event->draftError && ! $d)
                    <p class="small text-danger"><i class="bx bx-error-circle me-1"></i>{{ $event->draftError }}</p>
                @endif
                <div id="vdDrafts">
                    @if (! $d)
                        <div class="vd-empty" id="vdNoDrafts">
                            <i class="bx bx-edit-alt text-secondary"></i>
                            <p class="text-dark mt-2 mb-1">No texts yet.</p>
                            <small class="text-secondary">Press Write them: the page, the Zoom topic and agenda, the emails and a post for the groups.</small>
                        </div>
                    @else
                        @if (! empty($d['page']))
                            <h5 class="text-dark mt-1"><i class="bx bx-window-alt me-1"></i>Event page</h5>
                            <div class="vd-code mb-3" style="word-break: normal;">
                                @if (! empty($d['page']['headline']))<h5 class="text-dark">{{ $d['page']['headline'] }}</h5>@endif
                                @if (! empty($d['page']['subhead']))<p class="text-secondary">{{ $d['page']['subhead'] }}</p>@endif
                                @if (! empty($d['page']['body']))<p class="vd-draft">{{ $d['page']['body'] }}</p>@endif
                                @if (! empty($d['page']['bullets']))<ul class="text-dark">@foreach ($d['page']['bullets'] as $b)<li>{{ $b }}</li>@endforeach</ul>@endif
                                @if (! empty($d['page']['cta']))<span class="badge bg-primary">{{ $d['page']['cta'] }}</span>@endif
                            </div>
                        @endif
                        @if (! empty($d['zoom']))
                            <h5 class="text-dark"><i class="bx bx-video me-1"></i>Zoom</h5>
                            <div class="vd-code mb-3" style="word-break: normal;">
                                <strong class="text-dark">{{ $d['zoom']['topic'] ?? '' }}</strong>
                                <p class="vd-draft mb-0 mt-1">{{ $d['zoom']['agenda'] ?? '' }}</p>
                            </div>
                        @endif
                        @if (! empty($d['emails']))
                            <h5 class="text-dark"><i class="bx bx-envelope me-1"></i>Keap emails</h5>
                            <div class="accordion mb-3" id="vdEmails">
                                @foreach ($d['emails'] as $i => $m)
                                    <div class="accordion-item">
                                        <h2 class="accordion-header" id="vdEmH{{ $i }}">
                                            <button class="accordion-button collapsed text-dark" type="button" data-bs-toggle="collapse" data-bs-target="#vdEm{{ $i }}" aria-expanded="false" aria-controls="vdEm{{ $i }}">
                                                <span class="me-2 badge bg-light text-dark">{{ $m['when'] ?? '' }}</span>{{ $m['subject'] ?? '' }}
                                            </button>
                                        </h2>
                                        <div id="vdEm{{ $i }}" class="accordion-collapse collapse" aria-labelledby="vdEmH{{ $i }}" data-bs-parent="#vdEmails">
                                            <div class="accordion-body"><p class="vd-draft mb-0">{{ $m['body'] ?? '' }}</p></div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        @if (! empty($d['social']))
                            <h5 class="text-dark"><i class="bx bx-group me-1"></i>A post for the groups</h5>
                            <div class="vd-code mb-0" style="word-break: normal;"><p class="vd-draft mb-0">{{ $d['social'] }}</p></div>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- write again with a note --}}
    <div class="modal fade" id="vdWriteModal" tabindex="-1" aria-labelledby="vdWriteTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="vdWriteTitle">Write the texts again</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label for="vdWriteNote" class="form-label text-dark">A note for the AI (optional)</label>
                    <textarea class="form-control" id="vdWriteNote" rows="3" maxlength="1000" placeholder="Shorter emails; say it is free for members…"></textarea>
                    <small class="text-body-secondary">The texts written before are replaced.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="vdWriteGo"><i class="bx bx-bot me-1"></i>Write</button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="vdConfirm" tabindex="-1" aria-labelledby="vdConfirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="vdConfirmTitle"><i class="bx bx-trash text-danger me-2"></i>Delete the event?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0">Delete <strong>{{ $event->title }}</strong> and its texts?</p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="vdConfirmGo">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('vd::partials._js')
@include('vd::events._form', ['event' => $event, 'defaultTz' => $event->timezone])
<script>
    $(function () {
        const id = {{ (int) $event->id }};
        const eventModal = new bootstrap.Modal('#vdEventModal');
        const writeModal = new bootstrap.Modal('#vdWriteModal');
        const confirmModal = new bootstrap.Modal('#vdConfirm');
        const hasDrafts = {{ $d ? 'true' : 'false' }};

        function write(note, $btn) {
            return vd.post('{{ route('vd-events.draft') }}', { id: id, note: note || '' }, $btn, 'The AI is writing…').done(function (r) {
                toastr.success(r.message);
                setTimeout(function () { location.href = '{{ route('vd-events.show', ['id' => $event->id]) }}'; }, 600);
            });
        }

        $('#vdEdit').on('click', function () { eventModal.show(); });
        $('#vdWrite').on('click', function () {
            if (hasDrafts) { writeModal.show(); } else { write('', $(this)); }
        });
        $('#vdWriteGo').on('click', function () {
            const note = $('#vdWriteNote').val();
            writeModal.hide();
            write(note, $('#vdWrite'));
        });
        const autoWrite = {{ request()->boolean('write') && ! $d && $aiReady ? 'true' : 'false' }};
        if (autoWrite) write('', $('#vdWrite'));

        $('#vdReplaySave').on('click', function () {
            vd.post('{{ route('vd-events.replay') }}', { id: id, replayUrl: $('#vdReplay').val() }, $(this), '').done(function (r) {
                toastr.success(r.message);
                setTimeout(function () { location.reload(); }, 700);
            });
        });
        $('.vd-status').on('click', function () {
            vd.post('{{ route('vd-events.status') }}', { id: id, status: $(this).data('status') }, $(this), '').done(function (r) {
                toastr.success(r.message);
                setTimeout(function () { location.reload(); }, 700);
            });
        });
        $('#vdDelete').on('click', function () { confirmModal.show(); });
        $('#vdConfirmGo').on('click', function () {
            vd.post('{{ route('vd-events.delete') }}', { id: id }, $(this), 'Deleting…').done(function () {
                location.href = '{{ route('vd-events.index') }}';
            });
        });
    });
</script>
@endsection
