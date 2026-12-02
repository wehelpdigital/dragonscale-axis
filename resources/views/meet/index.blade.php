@extends('layouts.master')

@section('title') Meetings · Meet @endsection

@section('css')
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/css/meet-admin.css') }}" rel="stylesheet" type="text/css" />
@include('aniSensoAdmin.partials.dark')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Meet @endslot
        @slot('title') Meetings @endslot
    @endcomponent

@if (! $installed)
    <div class="card">
        <div class="card-body text-center py-5">
            <i class="bx bx-video text-secondary" style="font-size: 3rem;"></i>
            <h5 class="text-dark mt-3">Meet is not installed on this server yet</h5>
            <p class="text-secondary mb-0">Its tables are made by the migration <code>2026_12_02_900000_create_meet_tables</code> (<code>php artisan migrate</code>).</p>
        </div>
    </div>
@else
    @php
        $pageData = [
            'routes' => [
                'data' => route('meet.data'),
                'save' => route('meet-room.save'),
                'action' => route('meet-room.action'),
                'settings' => route('meet-settings.save'),
            ],
            'defaults' => $defaults,
        ];
        $switches = [
            'lobby' => ['Waiting room', 'Guests wait until you let them in.'],
            'guestsChat' => ['Guests can chat', 'Everyone can write in the meeting chat.'],
            'guestsScreen' => ['Guests can share their screen', 'Otherwise only you and co-hosts can.'],
            'guestsSfx' => ['Guests can play sound effects', 'Applause, drum roll... heard by everyone.'],
            'captions' => ['Live captions', 'Each person\'s browser writes what they say (Chrome or Edge).'],
            'autoClips' => ['Transcribe and find reel clips', 'After each recording, AI writes the transcript and picks moments for reels.'],
        ];
    @endphp

    <div id="meetAdmin">
        <div class="mt-bar">
            <div class="flex-fill" style="min-width: 0">
                <h4 class="text-dark mb-1">Meetings</h4>
                <p class="text-secondary mb-0">Video meetings by link: guests only type their name. Record a talk or podcast and get reel clips from it.</p>
            </div>
            <button type="button" class="btn btn-primary" id="mtNew"><i class="bx bx-plus me-1"></i>New meeting</button>
        </div>

        <div class="row">
            <div class="col-xl-8">
                <div id="mtRooms" class="mt-rooms">
                    <div class="card"><div class="card-body text-center py-5 text-secondary"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading your meetings…</div></div>
                </div>
            </div>

            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <h5 class="card-title text-dark mb-3"><i class="bx bx-bulb me-1"></i>How it works</h5>
                        <ol class="mt-steps mb-0">
                            <li><b class="text-dark">Create a meeting.</b> <span class="text-secondary">Its link stays the same every time (a weekly talk keeps one link).</span></li>
                            <li><b class="text-dark">Share the link.</b> <span class="text-secondary">Guests open it on a computer or phone and type their name. No account, no app.</span></li>
                            <li><b class="text-dark">Let them in.</b> <span class="text-secondary">With the waiting room on, you see who is at the door and press Admit.</span></li>
                            <li><b class="text-dark">Record.</b> <span class="text-secondary">Your browser records the meeting as one video, with everyone's picture and sound.</span></li>
                            <li><b class="text-dark">Get clips.</b> <span class="text-secondary">After the meeting the recording is transcribed and AI finds reel clips under <a href="{{ route('meet-recordings.index') }}">Meet &gt; Recordings &amp; clips</a>, ready for the Studio editor.</span></li>
                        </ol>
                    </div>
                </div>

                <div class="card">
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <h5 class="card-title text-dark mb-0"><i class="bx bx-film me-1"></i>Recent recordings</h5>
                            <a class="ms-auto small" href="{{ route('meet-recordings.index') }}">All recordings</a>
                        </div>
                        <div id="mtRecs" class="mt-recs">
                            <div class="text-secondary small"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading…</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Settings: TURN relay and transcription (shared by every admin) --}}
        <div class="card" id="settings">
            <div class="card-body">
                <h5 class="card-title text-dark mb-1"><i class="bx bx-cog me-1"></i>Settings</h5>
                <p class="text-secondary small mb-4">Shared by every admin's meetings.</p>
                <div class="row g-4">
                    <div class="col-lg-6">
                        <form id="mtTurnForm" autocomplete="off">
                            <h6 class="text-dark mb-1"><i class="bx bx-transfer-alt me-1"></i>Connection (TURN relay)</h6>
                            <p class="text-secondary small mb-2">
                                Browsers connect to each other directly, with free STUN servers. That works for most people.
                                A <b>TURN server</b> relays the call when a strict office or school firewall (or some mobile
                                networks) block direct connections. <b>Cloudflare Realtime TURN</b> has a free allowance of
                                1,000 GB a month (shared with Cloudflare's SFU), then $0.05 per GB (Cloudflare's pricing, checked December 2026).
                            </p>
                            <div class="btn-group btn-group-sm mb-3" role="group" aria-label="TURN server">
                                @foreach (['none' => 'STUN only', 'cloudflare' => 'Cloudflare', 'custom' => 'My own TURN'] as $k => $l)
                                    <input type="radio" class="btn-check" name="mode" id="mtTurn_{{ $k }}" value="{{ $k }}" @checked($turn['mode'] === $k)>
                                    <label class="btn btn-outline-primary" for="mtTurn_{{ $k }}">{{ $l }}</label>
                                @endforeach
                            </div>
                            <div class="mt-turn-part" data-mode="cloudflare">
                                <p class="text-secondary small mb-2">In the Cloudflare dashboard, go to <b>Realtime &gt; TURN Server</b> and create a TURN key. Copy its <b>key ID</b> and its <b>secret</b> here (Cloudflare shows the secret only once; if it is lost, make a new key).</p>
                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <label class="form-label text-dark small mb-1" for="mtCfKeyId">TURN key ID</label>
                                        <input type="text" class="form-control form-control-sm" id="mtCfKeyId" name="cfKeyId" value="{{ $turn['cfKeyId'] }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-dark small mb-1" for="mtCfToken">Key secret (API token)</label>
                                        <input type="password" class="form-control form-control-sm" id="mtCfToken" name="cfToken" placeholder="{{ $turn['cfToken'] ? $turn['cfToken'] . ' (saved; type to replace)' : 'Not set' }}" autocomplete="new-password">
                                        @if ($turn['cfToken'])<label class="form-check mt-1 mb-0"><input class="form-check-input" type="checkbox" name="clear_cfToken" value="1"> <span class="form-check-label text-dark small">Remove</span></label>@endif
                                    </div>
                                </div>
                            </div>
                            <div class="mt-turn-part" data-mode="custom">
                                <div class="mb-2">
                                    <label class="form-label text-dark small mb-1" for="mtTurnUrls">TURN addresses <span class="text-secondary">(one per line)</span></label>
                                    <textarea class="form-control form-control-sm" id="mtTurnUrls" name="urls" rows="3" placeholder="turn:turn.example.com:3478&#10;turns:turn.example.com:5349">{{ $turn['urls'] }}</textarea>
                                </div>
                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <label class="form-label text-dark small mb-1" for="mtTurnUser">Username</label>
                                        <input type="text" class="form-control form-control-sm" id="mtTurnUser" name="username" value="{{ $turn['username'] }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label text-dark small mb-1" for="mtTurnPass">Password (credential)</label>
                                        <input type="password" class="form-control form-control-sm" id="mtTurnPass" name="credential" placeholder="{{ $turn['credential'] ? $turn['credential'] . ' (saved; type to replace)' : 'Not set' }}" autocomplete="new-password">
                                        @if ($turn['credential'])<label class="form-check mt-1 mb-0"><input class="form-check-input" type="checkbox" name="clear_credential" value="1"> <span class="form-check-label text-dark small">Remove</span></label>@endif
                                    </div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save connection</button>
                        </form>
                    </div>

                    <div class="col-lg-6">
                        <form id="mtTxForm" autocomplete="off">
                            <h6 class="text-dark mb-1"><i class="bx bx-captions me-1"></i>Transcripts and reel clips</h6>
                            <p class="text-secondary small mb-2">
                                After a recording is saved, it is turned into text (with who said what), and AI picks the moments
                                that make good reels and writes their titles and captions. The AI keys are the ones in
                                <a href="{{ route('studio-settings.index') }}#ai">Studio &gt; Settings</a>:
                                OpenAI <span class="badge {{ $transcribe['hasOpenai'] ? 'bg-success' : 'bg-light text-dark' }}">{{ $transcribe['hasOpenai'] ? 'key saved' : 'no key' }}</span>,
                                Gemini <span class="badge {{ $transcribe['hasGemini'] ? 'bg-success' : 'bg-light text-dark' }}">{{ $transcribe['hasGemini'] ? 'key saved' : 'no key' }}</span>.
                            </p>
                            <div class="row g-2">
                                <div class="col-md-7">
                                    <label class="form-label text-dark small mb-1" for="mtTxProvider">Transcribe with</label>
                                    <select class="form-select form-select-sm" id="mtTxProvider" name="provider">
                                        @foreach ([
                                            'auto' => 'Automatic (OpenAI if it has a key, else Gemini, else captions)',
                                            'openai' => 'OpenAI (whisper-1)',
                                            'gemini' => 'Google Gemini',
                                            'captions' => 'The live captions only (free, rougher)',
                                        ] as $k => $l)
                                            <option value="{{ $k }}" @selected($transcribe['provider'] === $k)>{{ $l }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label text-dark small mb-1" for="mtTxModel">Gemini model <span class="text-secondary">(optional)</span></label>
                                    <input type="text" class="form-control form-control-sm" id="mtTxModel" name="geminiModel" value="{{ $transcribe['geminiModel'] }}" placeholder="gemini-2.5-flash">
                                </div>
                            </div>
                            <label class="form-check form-switch mt-3 mb-0">
                                <input class="form-check-input" type="checkbox" name="autoClips" value="1" @checked($transcribe['autoClips'])>
                                <span class="form-check-label text-dark"><b>Find reel clips by itself after each recording</b> <span class="text-secondary small d-block">Off: press Transcribe / Find clips on a recording when you want them. Each meeting can also turn it off.</span></span>
                            </label>
                            <button type="submit" class="btn btn-sm btn-primary mt-3"><i class="bx bx-save me-1"></i>Save transcription</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Create / edit a meeting --}}
    <div class="modal fade" id="mtRoomModal" tabindex="-1" aria-labelledby="mtRoomTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" id="mtRoomForm" autocomplete="off">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="mtRoomTitle"><i class="bx bx-video-plus me-2"></i><span>New meeting</span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id" value="">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label text-dark" for="mtTitle">Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="mtTitle" name="title" maxlength="150" placeholder="e.g. Friday Tech Talks" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-dark" for="mtMode">Kind</label>
                            <select class="form-select" id="mtMode" name="mode">
                                @foreach (\App\Models\MeetRoom::MODES as $k => $l)
                                    <option value="{{ $k }}">{{ $l }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-dark" for="mtDesc">About it <span class="text-secondary small">(optional, shown on the join page)</span></label>
                            <textarea class="form-control" id="mtDesc" name="description" rows="2" maxlength="2000" placeholder="What the meeting or episode is about"></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-dark" for="mtBrand">Company <span class="text-secondary small">(optional)</span></label>
                            <select class="form-select" id="mtBrand" name="brandId">
                                <option value="">None</option>
                                @foreach ($brands as $b)
                                    <option value="{{ $b->id }}">{{ $b->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-dark" for="mtTheme">Look</label>
                            <select class="form-select" id="mtTheme" name="themeId">
                                <option value="">The company's own</option>
                                @foreach ($themes as $t)
                                    <option value="{{ $t->id }}">{{ $t->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-dark" for="mtWhen">Next time <span class="text-secondary small">(optional)</span></label>
                            <input type="datetime-local" class="form-control" id="mtWhen" name="scheduledAt">
                        </div>
                    </div>

                    <h6 class="text-dark mt-4 mb-2">Settings</h6>
                    <div class="row g-2">
                        @foreach ($switches as $key => [$label, $hint])
                            <div class="col-md-6">
                                <label class="form-check form-switch mt-sw mb-0">
                                    <input class="form-check-input" type="checkbox" data-setting="{{ $key }}">
                                    <span class="form-check-label"><b class="text-dark">{{ $label }}</b><small class="text-secondary d-block">{{ $hint }}</small></span>
                                </label>
                            </div>
                        @endforeach
                    </div>
                    <div class="row g-3 mt-1">
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="mtLang">Captions language</label>
                            <select class="form-select" id="mtLang" data-setting="captionLang">
                                @foreach ($captionLangs as $k => $l)
                                    <option value="{{ $k }}">{{ $l }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="mtMax">Most people at once</label>
                            <input type="number" class="form-control" id="mtMax" data-setting="maxPeople" min="2" max="16" step="1">
                            <div class="form-text text-secondary">2 to 16. Everyone sends their video to everyone, so above 8 a phone or slow connection may struggle.</div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bx bx-save me-1"></i><span>Create meeting</span></button>
                </div>
            </form>
        </div>
    </div>

    {{-- Are you sure? (delete, new link, end) --}}
    <div class="modal fade" id="mtConfirmModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="mtConfirmTitle">Are you sure?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p class="text-dark mb-0" id="mtConfirmBody"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="mtConfirmGo">Yes</button>
                </div>
            </div>
        </div>
    </div>
@endif
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000, escapeHtml: true };
    window.MEET_ROOMS = @json($pageData);
</script>
<script src="{{ \App\Services\Studio\StudioStorage::versioned('meet-app/js/meet-rooms.js') }}"></script>
@endif
@endsection
