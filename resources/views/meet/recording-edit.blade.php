@extends('layouts.master')

@section('title') Edit a copy · {{ $rec->title }} · Meet @endsection

@section('css')
@include('studio._styles')
<link href="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/css/meet-recording-edit.css') }}" rel="stylesheet" type="text/css" />
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meet @endslot
        @slot('title') Edit a copy @endslot
    @endcomponent

    <div id="meetEdit" class="re-loading">
        {{-- head: what it is, the lengths, the draft, make --}}
        <div class="card re-head">
            <div class="card-body py-3 d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div class="min-w-0">
                    <div class="small text-secondary text-uppercase fw-semibold mb-1"><i class="bx bx-cut me-1"></i>Edit a copy</div>
                    <h4 class="mb-1 text-dark text-truncate" id="reTitle">{{ $rec->title }}</h4>
                    <div class="small text-secondary d-flex flex-wrap gap-2 align-items-center">
                        <span>Original <b class="text-dark" id="reOrig">–</b></span>
                        <i class="bx bx-right-arrow-alt"></i>
                        <span>Edited copy <b class="text-dark" id="reEdited">–</b> <span id="reGone"></span></span>
                        <span class="re-dot">·</span>
                        <span id="reCounts"></span>
                        <span class="re-dot">·</span>
                        <span id="reSaved"></span>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-secondary btn-sm" href="{{ route('meet-recording.show', ['id' => $rec->id]) }}"><i class="bx bx-arrow-back me-1"></i>Back to the recording</a>
                    <button type="button" class="btn btn-primary btn-sm" id="reMake" title="Make the edited copy in this browser and save it to the Studio library"><i class="bx bx-movie me-1"></i>Make the copy</button>
                </div>
            </div>
        </div>

        <div id="reSupport"></div>
        <div class="alert alert-info text-dark d-none mb-3" id="reHasCopy"><i class="bx bx-info-circle me-2"></i><span></span></div>

        <div id="reLoading" class="card"><div class="card-body text-center py-5"><i class="bx bx-loader-alt bx-spin text-secondary" style="font-size: 2rem"></i><p class="text-dark mt-2 mb-0">Loading the recording…</p></div></div>

        <div class="re-main">
            {{-- the picture, the transport, the tools --}}
            <div class="card re-stage-card mb-0">
                <div class="card-body">
                    <div class="re-stage" id="reStage">
                        <video id="reVideo" playsinline preload="metadata"></video>
                        <div class="re-boxes" id="reBoxes"></div>
                        <div class="re-badge d-none" id="reBadge"></div>
                        <div class="re-hint d-none" id="reHint"></div>
                        <div class="re-stage-msg d-none" id="reStageMsg"></div>
                    </div>

                    <div class="re-transport">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Play">
                            <button type="button" class="btn btn-light" id="reStart" title="To the start (Home)"><i class="bx bx-skip-previous"></i></button>
                            <button type="button" class="btn btn-light" id="reBack" title="Back 5 s (J)"><i class="bx bx-rewind"></i></button>
                            <button type="button" class="btn btn-primary" id="rePlay" title="Play / pause (Space)"><i class="bx bx-play"></i></button>
                            <button type="button" class="btn btn-light" id="reFwd" title="Forward 5 s (L)"><i class="bx bx-fast-forward"></i></button>
                            <button type="button" class="btn btn-light" id="reEnd" title="To the end (End)"><i class="bx bx-skip-next"></i></button>
                        </div>
                        <div class="re-clock">
                            <span class="text-dark fw-semibold" id="reClock">0:00.0 / 0:00.0</span>
                            <span class="small text-secondary" id="reClockOut"></span>
                        </div>
                        <div class="d-flex align-items-center gap-3 ms-auto">
                            <div class="form-check form-switch mb-0" title="Play the pieces in the copy's order and silence muted parts">
                                <input class="form-check-input" type="checkbox" id="reAsEdited" checked>
                                <label class="form-check-label small text-dark" for="reAsEdited">Play as edited</label>
                            </div>
                            <button type="button" class="btn btn-light btn-sm" id="reSound" title="Sound on / off"><i class="bx bx-volume-full"></i></button>
                        </div>
                    </div>

                    <div class="re-tools">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Choose a part">
                            <button type="button" class="btn btn-outline-secondary" id="reIn" title="Mark the start of a part (I)"><i class="bx bx-log-in me-1"></i>In <kbd>I</kbd></button>
                            <button type="button" class="btn btn-outline-secondary" id="reOut" title="Mark the end of a part (O)"><i class="bx bx-log-out me-1"></i>Out <kbd>O</kbd></button>
                        </div>
                        <button type="button" class="btn btn-dark btn-sm" id="reSplit" title="Split the piece at the player into two pieces (S)"><i class="bx bx-columns me-1"></i>Split <kbd>S</kbd></button>
                        <button type="button" class="btn btn-danger btn-sm" id="reCut" title="Remove the chosen part or the chosen piece from the copy (X or Delete)"><i class="bx bx-cut me-1"></i>Cut <kbd>X</kbd></button>
                        <button type="button" class="btn btn-warning btn-sm text-dark" id="reMute" title="Silence the chosen part (M)"><i class="bx bx-volume-mute me-1"></i>Mute <kbd>M</kbd></button>
                        <button type="button" class="btn btn-purple btn-sm" id="reBlur" title="Drag a box over the picture to blur it (B)"><i class="bx bx-shape-square me-1"></i>Blur <kbd>B</kbd></button>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Trim">
                            <button type="button" class="btn btn-outline-secondary" id="reTrimStart" title="Remove everything of the copy before the player"><i class="bx bx-arrow-to-left me-1"></i>Trim start</button>
                            <button type="button" class="btn btn-outline-secondary" id="reTrimEnd" title="Remove everything of the copy after the player">Trim end<i class="bx bx-arrow-to-right ms-1"></i></button>
                        </div>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Undo">
                            <button type="button" class="btn btn-outline-secondary" id="reUndo" title="Undo (U or Ctrl+Z)"><i class="bx bx-undo"></i></button>
                            <button type="button" class="btn btn-outline-secondary" id="reRedo" title="Redo (Shift+U)"><i class="bx bx-redo"></i></button>
                        </div>
                        <div class="dropdown">
                            <button type="button" class="btn btn-outline-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bx bx-customize me-1"></i>Helpers</button>
                            <div class="dropdown-menu">
                                <button type="button" class="dropdown-item" id="reScreens"><i class="bx bx-desktop me-2"></i>Blur every screen share</button>
                                <button type="button" class="dropdown-item" id="reSilence"><i class="bx bx-volume-low me-2"></i>Remove the silent start and end</button>
                                <button type="button" class="dropdown-item" id="reOrder"><i class="bx bx-sort me-2"></i>Put the pieces back in the recording's order</button>
                            </div>
                        </div>
                        <div class="small text-secondary w-100 mt-1" id="reSel"></div>
                    </div>
                </div>
            </div>

            {{-- the edits and the transcript --}}
            <div class="card re-side mb-0">
                <div class="card-body p-0 d-flex flex-column">
                    <ul class="nav nav-tabs nav-tabs-custom nav-justified" role="tablist">
                        <li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#reEditsTab" role="tab"><i class="bx bx-list-ul me-1"></i>Edits</a></li>
                        <li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#reTrTab" role="tab"><i class="bx bx-text me-1"></i>Transcript</a></li>
                    </ul>
                    <div class="tab-content re-side-body">
                        <div class="tab-pane active" id="reEditsTab" role="tabpanel">
                            <div id="reEdits">
                                <p class="small text-body-secondary mb-3"><i class="bx bx-time-five me-1"></i>Times in this list are times of the original recording.</p>
                                <section class="re-sec">
                                    <h6 class="re-sec-h text-dark"><span class="re-chip re-chip-piece"></span>Pieces, in the copy's order <span class="badge bg-light text-dark" id="rePiecesN">0</span></h6>
                                    <div id="rePieces"></div>
                                </section>
                                <section class="re-sec">
                                    <h6 class="re-sec-h text-dark"><span class="re-chip re-chip-cuts"></span>Removed <span class="badge bg-light text-dark" id="reRemovedN">0</span></h6>
                                    <div id="reRemoved"></div>
                                </section>
                                <section class="re-sec">
                                    <h6 class="re-sec-h text-dark"><span class="re-chip re-chip-mutes"></span>Muted <span class="badge bg-light text-dark" id="reMutesN">0</span></h6>
                                    <div id="reMutes"></div>
                                </section>
                                <section class="re-sec">
                                    <h6 class="re-sec-h text-dark"><span class="re-chip re-chip-blur"></span>Blurs <span class="badge bg-light text-dark" id="reBlursN">0</span></h6>
                                    <div id="reBlurs"></div>
                                </section>
                                <details class="re-keys">
                                    <summary class="small text-primary">Keyboard keys</summary>
                                    <div class="small text-dark mt-2">
                                        <div><kbd>Space</kbd> play / pause · <kbd>J</kbd> <kbd>L</kbd> 5 s back / on · <kbd>K</kbd> pause</div>
                                        <div><kbd>←</kbd> <kbd>→</kbd> 1 s (<kbd>Shift</kbd> 5 s) · <kbd>,</kbd> <kbd>.</kbd> one frame</div>
                                        <div><kbd>S</kbd> split at the player · <kbd>Delete</kbd> remove the chosen piece or part · <kbd>[</kbd> <kbd>]</kbd> move the chosen piece</div>
                                        <div><kbd>I</kbd> <kbd>O</kbd> mark in / out · <kbd>X</kbd> cut · <kbd>M</kbd> mute · <kbd>B</kbd> blur</div>
                                        <div><kbd>U</kbd> undo · <kbd>Shift</kbd>+<kbd>U</kbd> redo · <kbd>+</kbd> <kbd>-</kbd> <kbd>0</kbd> zoom · <kbd>Esc</kbd> clear</div>
                                    </div>
                                </details>
                            </div>
                        </div>
                        <div class="tab-pane" id="reTrTab" role="tabpanel">
                            <div class="re-tr-tools d-none" id="reTrTools">
                                <input type="search" class="form-control form-control-sm" id="reTrSearch" placeholder="Search the transcript" aria-label="Search the transcript">
                                <div class="d-flex gap-2 mt-2">
                                    <button type="button" class="btn btn-danger btn-sm" id="reTrCut" disabled><i class="bx bx-cut me-1"></i>Cut these lines</button>
                                    <button type="button" class="btn btn-link btn-sm d-none" id="reTrClear">Clear ticks</button>
                                </div>
                            </div>
                            <div id="reTrList"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- the timeline --}}
        <div class="card re-tl-card">
            <div class="card-body">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                    <div class="d-flex flex-wrap align-items-center gap-3 small text-secondary">
                        <span class="fw-semibold text-dark"><i class="bx bx-film me-1"></i>The copy</span>
                        <span><span class="re-chip re-chip-piece"></span>Piece</span>
                        <span><span class="re-chip re-chip-mutes"></span>Muted</span>
                        <span><span class="re-chip re-chip-blur"></span>Blur</span>
                        <span><span class="re-chip re-chip-pix"></span>Pixelate</span>
                        <span>Click a piece to choose it · drag it to move it · drag its edges to trim · drag along the time ruler to choose a part · Ctrl + wheel to zoom</span>
                    </div>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Zoom">
                        <button type="button" class="btn btn-light" id="reZoomOut" title="Zoom out (-)"><i class="bx bx-zoom-out"></i></button>
                        <button type="button" class="btn btn-light" id="reZoomFit" title="The whole copy (0)"><i class="bx bx-expand-horizontal"></i></button>
                        <button type="button" class="btn btn-light" id="reZoomIn" title="Zoom in (+)"><i class="bx bx-zoom-in"></i></button>
                    </div>
                </div>
                <div class="re-tl" id="reTl"><div class="re-tl-inner" id="reTlInner"><canvas id="reTlCanvas"></canvas></div></div>
            </div>
        </div>
    </div>

    {{-- making the copy --}}
    <div class="modal fade" id="reMakeModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-movie text-primary me-2"></i><span id="reMakeTitle">Making the copy…</span></h5>
                </div>
                <div class="modal-body">
                    <div class="progress re-make-progress mb-2" role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar" id="reMakeBar" style="width: 0%"></div>
                    </div>
                    <div class="text-dark" id="reMakeLine"></div>
                    <div class="small text-secondary" id="reMakeSub"></div>
                    <div class="alert alert-danger mt-3 mb-0 d-none" id="reMakeError"></div>
                    <p class="small text-secondary mt-3 mb-0">Keep this tab open. Chrome or Edge makes the copy on this computer, then saves it to the Studio library. The original recording is not changed.</p>
                </div>
                <div class="modal-footer">
                    <span class="d-none" id="reMakeDone"></span>
                    <button type="button" class="btn btn-secondary" id="reMakeCancel">Cancel</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>window.MEET_EDIT = @json($config);</script>
@include('studio._scripts')
<script src="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/js/meet-recording-edit.js') }}"></script>
@endsection
