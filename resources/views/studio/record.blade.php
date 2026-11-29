@extends('layouts.master')

@section('title') Record · Studio @endsection

@section('body')
    <body data-sidebar="dark" data-layout-mode="light" class="studio-record">
@endsection

@section('css')
@include('studio._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') <a href="{{ route('studio.index') }}">Studio</a> @endslot
        @slot('title') Record @endslot
    @endcomponent

    @if ($project)
        <div class="alert alert-info text-dark py-2"><i class="bx bx-info-circle me-1"></i>The recording will be added to the end of <b>{{ $project->name }}</b>.</div>
    @endif

    {{-- Sized to the window (studio.css): the settings scroll on their own, the camera fits the work area. --}}
    <div id="sr" class="{{ $project ? 'has-note' : '' }}">
        {{-- Setup --}}
        <div class="card mb-0 sr-side">
            <div class="card-body sr-setup">
                <div class="sr-sec mt-0">What to record</div>
                <div class="sr-seg">
                    <button type="button" data-mode="camera"><i class="bx bx-camera"></i> Camera</button>
                    <button type="button" data-mode="screen"><i class="bx bx-desktop"></i> Screen</button>
                    <button type="button" data-mode="both"><i class="bx bx-user-pin"></i> Screen + me</button>
                </div>

                <div class="sr-sec">Size (where it will be posted)</div>
                <div class="sr-presets" id="srPresets"></div>

                <div class="sr-sec">Fit</div>
                <div class="sr-seg">
                    <button type="button" data-fit="cover">Fill the frame</button>
                    <button type="button" data-fit="contain">Whole picture</button>
                    <button type="button" data-fit="blur">Whole on blur</button>
                </div>

                <div id="srCamRow">
                    <div class="sr-sec">Camera</div>
                    <select class="form-select form-select-sm" id="srCam"><option value="">Default camera</option></select>
                    <div class="form-check form-switch mt-2">
                        <input class="form-check-input" type="checkbox" id="srMirror" checked>
                        <label class="form-check-label text-dark" for="srMirror">Mirror (like a selfie)</label>
                    </div>
                </div>

                <div id="srBubbleRow">
                    <div class="sr-sec">Camera bubble</div>
                    <div class="sr-seg">
                        <button type="button" data-bubble="tl">↖ Top left</button>
                        <button type="button" data-bubble="tr">↗ Top right</button>
                        <button type="button" data-bubble="bl">↙ Bottom left</button>
                        <button type="button" data-bubble="br" class="is-on">↘ Bottom right</button>
                    </div>
                    <label class="form-label text-secondary small mt-2 mb-0" for="srBubbleSize">Bubble size</label>
                    <input type="range" class="form-range" id="srBubbleSize" min="0.15" max="0.5" step="0.01" value="0.3">
                </div>

                <div id="srScreenRow">
                    <button type="button" class="btn btn-outline-primary btn-sm w-100 mt-3" id="srShare"><i class="bx bx-window-open me-1"></i>Choose screen</button>
                    <div class="form-check form-switch mt-2">
                        <input class="form-check-input" type="checkbox" id="srScreenAudio" checked>
                        <label class="form-check-label text-dark" for="srScreenAudio">Record the screen's sound too (when shared)</label>
                    </div>
                </div>

                <div class="sr-sec">Microphone</div>
                <select class="form-select form-select-sm" id="srMic"><option value="">Default microphone</option></select>
                <div class="sr-level mt-2"><i id="srLevel"></i></div>
                <div class="form-check form-switch mt-2">
                    <input class="form-check-input" type="checkbox" id="srUseMic" checked>
                    <label class="form-check-label text-dark" for="srUseMic">Record my voice</label>
                </div>

                <div class="sr-sec">Recording</div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="srCountdown" checked>
                    <label class="form-check-label text-dark" for="srCountdown">3-second countdown</label>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="srAutoStop" checked>
                    <label class="form-check-label text-dark" for="srAutoStop">Stop at the platform's time limit</label>
                </div>

                <div class="sr-prompter-set">
                    <div class="sr-sec">Teleprompter <small class="text-secondary text-lowercase">(only you see it)</small></div>
                    <textarea class="form-control form-control-sm" id="srPrompterText" rows="4" placeholder="Paste your script or trivia here to read while you record."></textarea>
                    <div class="d-flex align-items-center gap-2 mt-2">
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="srPrompterOn" checked>
                            <label class="form-check-label text-dark" for="srPrompterOn">Show</label>
                        </div>
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input" type="checkbox" id="srPrompterAuto" checked>
                            <label class="form-check-label text-dark" for="srPrompterAuto">Scroll when recording</label>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2 mt-1">
                        <label class="text-secondary small mb-0" for="srPrompterSpeed">Speed</label>
                        <input type="range" class="form-range" id="srPrompterSpeed" min="0.3" max="3" step="0.1" value="1">
                        <button type="button" class="btn btn-sm btn-light" id="srPrompterPlay" title="Scroll / stop"><i class="bx bx-play"></i></button>
                        <button type="button" class="btn btn-sm btn-light" id="srPrompterReset" title="Back to the top"><i class="bx bx-reset"></i></button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Stage --}}
        <div class="sr-main">
            <div class="sr-stage" id="srStage">
                <div class="sr-box" id="srBox">
                    <canvas id="srCanvas" width="1080" height="1920"></canvas>
                    <div class="sr-prompter" id="srPrompter" hidden><div></div></div>
                    <div class="sr-live" id="srLive" hidden><i></i> REC</div>
                    <div class="sr-count" id="srCount" hidden></div>
                </div>
                <video class="sr-review" id="srReview" controls playsinline hidden></video>
            </div>
            <div class="sr-status" id="srStatus"></div>
            <div>
                <div class="sr-bar" id="srRecBar">
                    <button type="button" class="sr-rec" id="srRec" title="Record (Space)"><i class="bx bxs-circle"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-light" id="srPause" hidden><i class="bx bx-pause"></i> Pause</button>
                    <span class="sr-time" id="srTime">0:00.0</span>
                    <div class="sr-prog"><i id="srProg"></i></div>
                </div>
                <div class="sr-bar" id="srReviewBar" hidden>
                    <button type="button" class="btn btn-outline-light" id="srRetake"><i class="bx bx-revision me-1"></i>Record again</button>
                    <button type="button" class="btn btn-outline-light" id="srDownload"><i class="bx bx-download me-1"></i>Download</button>
                    <div class="ms-auto d-flex gap-2">
                        <button type="button" class="btn btn-light" id="srSave"><i class="bx bx-save me-1"></i>Save to library</button>
                        <button type="button" class="btn btn-primary" id="srEdit"><i class="bx bx-edit me-1"></i>Save &amp; edit</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script>
    window.STUDIO_RECORD = @json($config);
</script>
@include('studio._scripts', ['files' => ['studio-export', 'studio-recorder']])
@endsection
