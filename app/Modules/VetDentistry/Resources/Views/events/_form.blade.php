{{-- The new / change event window. $event (optional), $kinds, $timezones, $defaultTz. --}}
@php
    $evLocal = isset($event) && $event ? $event->localStart() : null;
    $evTz = isset($event) && $event ? $event->timezone : ($defaultTz ?? 'America/New_York');
@endphp
<div class="modal fade" id="vdEventModal" tabindex="-1" aria-labelledby="vdEventTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vdEventTitle">{{ isset($event) && $event ? 'Change the event' : 'New event' }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="vdEvId" value="{{ isset($event) && $event ? $event->id : '' }}">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label for="vdEvTitle" class="form-label text-dark">Title <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="vdEvTitle" maxlength="191" value="{{ isset($event) && $event ? $event->title : '' }}" placeholder="Extractions without the stress: a live webinar">
                    </div>
                    <div class="col-md-4">
                        <label for="vdEvKind" class="form-label text-dark">Kind</label>
                        <select class="form-select" id="vdEvKind">
                            @foreach ($kinds as $k => $label)
                                <option value="{{ $k }}" @selected((isset($event) && $event ? $event->kind : 'webinar') === $k)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="vdEvStart" class="form-label text-dark">Date and time <span class="text-danger">*</span></label>
                        <input type="datetime-local" class="form-control" id="vdEvStart" value="{{ $evLocal ? $evLocal->format('Y-m-d\TH:i') : '' }}">
                    </div>
                    <div class="col-md-5">
                        <label for="vdEvTz" class="form-label text-dark">Time zone</label>
                        <select class="form-select" id="vdEvTz">
                            @foreach ($timezones as $tz)
                                <option value="{{ $tz }}" @selected($evTz === $tz)>{{ str_replace('_', ' ', $tz) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="vdEvDur" class="form-label text-dark">Minutes</label>
                        <input type="number" class="form-control" id="vdEvDur" min="10" max="1440" step="5" value="{{ isset($event) && $event ? $event->durationMinutes : 60 }}">
                    </div>
                    <div class="col-12">
                        <label for="vdEvAbout" class="form-label text-dark">What the event is <span class="text-danger">*</span></label>
                        <textarea class="form-control" id="vdEvAbout" rows="5" maxlength="6000" placeholder="Who it is for, what it teaches, who presents it, anything the page and the emails must say.">{{ isset($event) && $event ? $event->about : '' }}</textarea>
                        <small class="text-body-secondary">The AI writes the event page, the Zoom topic and agenda, the Keap emails and the replay email from this.</small>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="vdEvSave"><i class="bx bx-save me-1"></i>Save</button>
            </div>
        </div>
    </div>
</div>
<script>
    $(function () {
        $('#vdEvSave').on('click', function () {
            const data = {
                id: $('#vdEvId').val(), title: $('#vdEvTitle').val(), kind: $('#vdEvKind').val(), startsAt: $('#vdEvStart').val(),
                timezone: $('#vdEvTz').val(), durationMinutes: $('#vdEvDur').val(), about: $('#vdEvAbout').val(),
            };
            if (!data.id) delete data.id;
            vd.post('{{ route('vd-events.save') }}', data, $(this), 'Saving…').done(function (r) {
                toastr.success(r.message);
                setTimeout(function () { location.href = (r.data && r.data.url) || location.href; }, 700);
            });
        });
    });
</script>
