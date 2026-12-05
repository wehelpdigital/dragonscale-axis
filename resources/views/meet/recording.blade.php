@extends('layouts.master')

@section('title') {{ $rec->title }} · Meet @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/css/meet-recording.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meet @endslot
        @slot('title') Recording @endslot
    @endcomponent

    <div id="meetRec">
        <div class="row">
            {{-- player --}}
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="mr-player mb-3"><video id="mrVideo" controls playsinline preload="metadata"></video></div>
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
                            <div class="min-w-0">
                                <h4 class="mb-1 text-dark mr-title" id="mrTitle" title="Click to rename">{{ $rec->title }}</h4>
                                <div class="text-secondary small" id="mrMeta"></div>
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                <a class="btn btn-primary btn-sm" id="mrSchedule" href="#" target="_blank" rel="noopener"><i class="bx bx-calendar-plus me-1"></i>Schedule the full episode</a>
                                <a class="btn btn-outline-secondary btn-sm" id="mrDownload" href="#"><i class="bx bx-download me-1"></i>Download</a>
                                <a class="btn btn-outline-primary btn-sm" id="mrEditCopy" href="{{ route('meet-recording-edit.index', ['id' => $rec->id]) }}" title="Split, cut, move, mute or blur parts, in a copy (the original stays as it is)"><i class="bx bx-cut me-1"></i>Edit a copy</a>
                                <button type="button" class="btn btn-outline-danger btn-sm" id="mrDelete"><i class="bx bx-trash me-1"></i>Remove</button>
                            </div>
                        </div>
                        <div id="mrStatus" class="mt-3"></div>
                    </div>
                </div>
            </div>

            {{-- transcript --}}
            <div class="col-xl-5">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <h4 class="card-title mb-0"><i class="bx bx-text me-1"></i>Transcript</h4>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="mrCopyTranscript"><i class="bx bx-copy me-1"></i>Copy</button>
                                <button type="button" class="btn btn-outline-primary btn-sm" id="mrTranscribe"><i class="bx bx-refresh me-1"></i>Transcribe again</button>
                            </div>
                        </div>
                        <input type="search" class="form-control form-control-sm mb-2" id="mrSearch" placeholder="Search the transcript" aria-label="Search the transcript">
                        <div id="mrTranscript"><div class="mr-empty"><i class="bx bx-loader-alt bx-spin text-secondary"></i></div></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            {{-- AI clips --}}
            <div class="col-xl-7">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                            <h4 class="card-title mb-0"><i class="bx bx-movie-play me-1"></i>Clips for reels</h4>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-secondary btn-sm" id="mrAddClip" title="A new clip from where the player is"><i class="bx bx-plus me-1"></i>Add clip from here</button>
                                <button type="button" class="btn btn-primary btn-sm" id="mrFindClips"><i class="bx bx-bot me-1"></i>Find clips with AI</button>
                            </div>
                        </div>
                        <div class="mr-opts mb-3">
                            <div class="d-flex flex-wrap align-items-center gap-3">
                                <span class="small fw-semibold text-dark">Reel look:</span>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="radio" name="mrFrame" id="mrFrameSpeaker" value="speaker" checked>
                                    <label class="form-check-label small text-dark" for="mrFrameSpeaker">Speaker focus (crops to whoever talks)</label>
                                </div>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="radio" name="mrFrame" id="mrFrameBlur" value="blur">
                                    <label class="form-check-label small text-dark" for="mrFrameBlur">Fit whole frame (blurred bars)</label>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap align-items-center gap-3 mt-2">
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" id="mrCaptions" checked>
                                    <label class="form-check-label small text-dark" for="mrCaptions">Captions</label>
                                </div>
                                <select class="form-select form-select-sm w-auto" id="mrCapAnim" aria-label="Caption animation">
                                    <option value="words-pop">Pop word by word</option>
                                    <option value="karaoke">Karaoke (light up word by word)</option>
                                    <option value="words-rise">Rise word by word</option>
                                    <option value="letters-fade">Letters fade in</option>
                                    <option value="none">No animation</option>
                                </select>
                                <span class="small text-secondary" id="mrFrameNote"></span>
                            </div>
                        </div>
                        <div id="mrClips"></div>
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                {{-- the edited copy (pieces, muted parts, blurs: meet-recording-edit) --}}
                <div class="card" id="mrEditedCard">
                    <div class="card-body">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <h4 class="card-title mb-0"><i class="bx bx-cut me-1"></i>Edited copy</h4>
                            <a class="btn btn-outline-primary btn-sm" id="mrEditAgain" href="{{ route('meet-recording-edit.index', ['id' => $rec->id]) }}"><i class="bx bx-edit me-1"></i>Edit a copy</a>
                        </div>
                        <div id="mrEdited"><small class="text-secondary">Split it into pieces, cut or move them, mute or blur parts before you publish or download. The original stays as it is.</small></div>
                    </div>
                </div>

                {{-- publishing --}}
                <div class="card">
                    <div class="card-body">
                        <h4 class="card-title mb-3"><i class="bx bx-globe me-1"></i>Episode page</h4>
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" id="mrPublic">
                            <label class="form-check-label text-dark" for="mrPublic">Public page anyone with the link can watch</label>
                        </div>
                        <div id="mrPublicInfo"></div>
                    </div>
                </div>

                {{-- show notes --}}
                <div class="card">
                    <div class="card-body mr-notes">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                            <h4 class="card-title mb-0"><i class="bx bx-notepad me-1"></i>Show notes</h4>
                            <button type="button" class="btn btn-outline-primary btn-sm" id="mrNotesBtn"><i class="bx bx-bot me-1"></i>Write show notes</button>
                        </div>
                        <div id="mrNotes"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- confirm (clip / recording removal) --}}
    <div class="modal fade" id="mrConfirm" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bx bx-trash text-danger me-2"></i><span id="mrConfirmTitle">Confirm Delete</span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-0" id="mrConfirmText"></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="mrConfirmGo">Delete</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.MEET_REC = @json($config);</script>
@include('studio._scripts')
<script src="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/js/meet-recording.js') }}"></script>
@endsection
