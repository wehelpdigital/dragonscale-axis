@extends('layouts.master')

@section('title') Settings · Email support @endsection

@section('css')
@include('vd::support._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Email support settings @endslot
    @endcomponent

    <div class="vd vds">
        @include('vd::support._top')

        @if ($installed)
            <div class="row g-3">
                <div class="col-xl-8">
                    {{-- The support mailbox --}}
                    <form class="card" data-section="mailbox" autocomplete="off">
                        <div class="card-body">
                            <h4 class="card-title">The support mailbox</h4>
                            <p class="text-secondary small">DS AXIS reads this mailbox every minute (IMAP) and makes a ticket of every new email. Replies go out from it (SMTP) after you approve them. Use the settings your email host gives for mail apps.</p>
                            @if ($s['lastError'])
                                <div class="alert alert-danger text-dark py-2"><i class="bx bx-error-circle me-1"></i>The last read did not work ({{ $s['lastTriedAt'] }}): {{ $s['lastError'] }}</div>
                            @elseif ($s['lastReadAt'])
                                <p class="small text-dark"><i class="bx bx-check-circle text-success me-1"></i>Last read: {{ $s['lastReadAt'] }}</p>
                            @endif

                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="fromEmail">The support address</label>
                                    <input type="email" class="form-control" id="fromEmail" name="fromEmail" maxlength="190" value="{{ $s['fromEmail'] }}" placeholder="support@example.com">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark" for="fromName">From name</label>
                                    <input type="text" class="form-control" id="fromName" name="fromName" maxlength="120" value="{{ $s['fromName'] }}" placeholder="Veterinary Dentistry Support">
                                </div>
                            </div>

                            <h6 class="text-dark mt-4">Reading (IMAP)</h6>
                            <div class="row g-2">
                                <div class="col-md-5"><label class="form-label text-dark small" for="imapHost">Host</label><input type="text" class="form-control" id="imapHost" name="imapHost" maxlength="190" value="{{ $s['imapHost'] }}" placeholder="mail.example.com"></div>
                                <div class="col-md-2"><label class="form-label text-dark small" for="imapPort">Port</label><input type="number" class="form-control" id="imapPort" name="imapPort" min="1" max="65535" value="{{ $s['imapPort'] }}"></div>
                                <div class="col-md-2"><label class="form-label text-dark small" for="imapEncryption">Security</label>
                                    <select class="form-select" id="imapEncryption" name="imapEncryption">
                                        @foreach (['ssl' => 'SSL', 'tls' => 'TLS', 'none' => 'None'] as $k => $label)<option value="{{ $k }}" @selected($s['imapEncryption'] === $k)>{{ $label }}</option>@endforeach
                                    </select></div>
                                <div class="col-md-3"><label class="form-label text-dark small" for="imapFolder">Folder</label><input type="text" class="form-control" id="imapFolder" name="imapFolder" maxlength="120" value="{{ $s['imapFolder'] }}"></div>
                                <div class="col-md-6"><label class="form-label text-dark small" for="imapUsername">Username</label><input type="text" class="form-control" id="imapUsername" name="imapUsername" maxlength="190" value="{{ $s['imapUsername'] }}"></div>
                                <div class="col-md-6"><label class="form-label text-dark small" for="imapPassword">Password</label>
                                    <input type="password" class="form-control" id="imapPassword" name="imapPassword" maxlength="300" autocomplete="new-password" placeholder="{{ $s['imapPassword'] ? 'Saved (type to change it)' : '' }}"></div>
                            </div>

                            <h6 class="text-dark mt-4">Sending (SMTP)</h6>
                            <div class="row g-2">
                                <div class="col-md-5"><label class="form-label text-dark small" for="smtpHost">Host</label><input type="text" class="form-control" id="smtpHost" name="smtpHost" maxlength="190" value="{{ $s['smtpHost'] }}" placeholder="mail.example.com"></div>
                                <div class="col-md-2"><label class="form-label text-dark small" for="smtpPort">Port</label><input type="number" class="form-control" id="smtpPort" name="smtpPort" min="1" max="65535" value="{{ $s['smtpPort'] }}"></div>
                                <div class="col-md-2"><label class="form-label text-dark small" for="smtpEncryption">Security</label>
                                    <select class="form-select" id="smtpEncryption" name="smtpEncryption">
                                        @foreach (['tls' => 'TLS', 'ssl' => 'SSL', 'none' => 'None'] as $k => $label)<option value="{{ $k }}" @selected($s['smtpEncryption'] === $k)>{{ $label }}</option>@endforeach
                                    </select></div>
                                <div class="col-md-3"></div>
                                <div class="col-md-6"><label class="form-label text-dark small" for="smtpUsername">Username</label><input type="text" class="form-control" id="smtpUsername" name="smtpUsername" maxlength="190" value="{{ $s['smtpUsername'] }}"></div>
                                <div class="col-md-6"><label class="form-label text-dark small" for="smtpPassword">Password</label>
                                    <input type="password" class="form-control" id="smtpPassword" name="smtpPassword" maxlength="300" autocomplete="new-password" placeholder="{{ $s['smtpPassword'] ? 'Saved (type to change it)' : '' }}"></div>
                            </div>

                            <div class="mt-4">
                                <label class="form-label text-dark" for="signature">Signature</label>
                                <textarea class="form-control" id="signature" name="signature" rows="3" maxlength="3000" placeholder="The Veterinary Dentistry team">{{ $s['signature'] }}</textarea>
                                <div class="form-text">Put under every reply. Merge fields work here too, e.g. {agent.first_name}.</div>
                            </div>

                            <div class="row g-2 mt-2 align-items-end">
                                <div class="col-md-6">
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" id="mailOn" name="mailOn" value="1" @checked($s['mailOn'])>
                                        <label class="form-check-label text-dark" for="mailOn">Read the mailbox every minute</label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label text-dark small" for="firstDays">The first time, bring in the emails of the last</label>
                                    <div class="input-group input-group-sm"><input type="number" class="form-control" id="firstDays" name="firstDays" min="1" max="14" value="{{ $s['firstDays'] }}"><span class="input-group-text">days</span></div>
                                </div>
                            </div>

                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <button type="button" class="btn btn-light btn-sm vds-test" data-what="imap"><i class="bx bx-download me-1"></i>Test reading</button>
                                <button type="button" class="btn btn-light btn-sm vds-test" data-what="smtp"><i class="bx bx-upload me-1"></i>Test sending</button>
                                <button type="button" class="btn btn-light btn-sm vds-test" data-what="read" title="Read the saved mailbox now"><i class="bx bx-refresh me-1"></i>Read now</button>
                                <button type="submit" class="btn btn-primary btn-sm ms-auto"><i class="bx bx-save me-1"></i>Save</button>
                            </div>
                            <div class="form-text">The tests use what is in the boxes (a password left empty uses the saved one). Nothing is sent by a test.</div>
                        </div>
                    </form>

                    {{-- Keap --}}
                    <form class="card" data-section="keap" autocomplete="off">
                        <div class="card-body">
                            <h4 class="card-title">Keap</h4>
                            <p class="text-secondary small">DS AXIS reads and changes Keap through Keap's REST API with a Service Account Key: in Keap, Settings &gt; API &gt; Service Account Keys &gt; New key. It is kept encrypted and never shown again.</p>
                            <div class="row g-2">
                                <div class="col-md-8">
                                    <label class="form-label text-dark" for="keapKey">Service Account Key</label>
                                    <input type="password" class="form-control" id="keapKey" name="keapKey" maxlength="300" autocomplete="new-password" placeholder="{{ $s['keapMasked'] ? 'Saved: ' . $s['keapMasked'] . ' (type to change it)' : 'KeapAK-…' }}">
                                    @if ($s['keapMasked'])
                                        <div class="form-text">Saved key: {{ $s['keapMasked'] }}{{ $s['keapTested'] ? ' · it worked on ' . $s['keapTested'] : '' }}</div>
                                    @endif
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label text-dark" for="keapApp">Keap app name <small class="text-secondary">(optional)</small></label>
                                    <input type="text" class="form-control" id="keapApp" name="keapApp" maxlength="20" value="{{ $s['keapApp'] }}" placeholder="ab123">
                                    <div class="form-text">For "Open in Keap" links: the part before .infusionsoft.com.</div>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <button type="button" class="btn btn-light btn-sm vds-test" data-what="keap"><i class="bx bx-plug me-1"></i>Test the key</button>
                                @if ($s['keapMasked'])
                                    <button type="button" class="btn btn-light btn-sm text-danger" id="vdsKeapRemove"><i class="bx bx-trash me-1"></i>Remove the key</button>
                                @endif
                                <button type="submit" class="btn btn-primary btn-sm ms-auto"><i class="bx bx-save me-1"></i>Save</button>
                            </div>
                        </div>
                    </form>

                    {{-- The course site --}}
                    <form class="card" data-section="course">
                        <div class="card-body">
                            <h4 class="card-title">The course site</h4>
                            <p class="text-secondary small">The LearnDash site with the DS AXIS Course Connector plugin: it says which courses a customer can open, makes password links and gives access.</p>
                            @if ($courseSites->isEmpty())
                                <p class="text-dark mb-2">{{ $courseMissing['message'] }}</p>
                                @if ($courseMissing['url'])<a href="{{ $courseMissing['url'] }}" class="btn btn-light btn-sm"><i class="bx bxl-wordpress me-1"></i>WordPress sites</a>@endif
                            @else
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-8">
                                        <label class="form-label text-dark" for="courseSiteId">Site</label>
                                        <select class="form-select" id="courseSiteId" name="courseSiteId">
                                            <option value="0">The first connected course site</option>
                                            @foreach ($courseSites as $site)
                                                <option value="{{ $site->id }}" @selected($s['courseSiteId'] === (int) $site->id)>{{ $site->name }} ({{ $site->url }}){{ $site->status !== 'connected' ? ' · not connected' : '' }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-4 d-flex gap-2">
                                        <button type="button" class="btn btn-light btn-sm vds-test" data-what="course"><i class="bx bx-plug me-1"></i>Test</button>
                                        <button type="submit" class="btn btn-primary btn-sm ms-auto"><i class="bx bx-save me-1"></i>Save</button>
                                    </div>
                                </div>
                                @if ($courseSite)
                                    <p class="small text-dark mt-2 mb-0"><i class="bx bx-check-circle text-success me-1"></i>Used now: {{ $courseSite->name }}</p>
                                @endif
                            @endif
                        </div>
                    </form>
                </div>

                <div class="col-xl-4">
                    {{-- The AI --}}
                    <form class="card" data-section="ai">
                        <div class="card-body">
                            <h4 class="card-title">The AI writer</h4>
                            @if ($aiReady)
                                <p class="small text-dark"><i class="bx bx-check-circle text-success me-1"></i>The AI has a key (Studio &gt; Settings &gt; AI).</p>
                            @else
                                <p class="small text-danger"><i class="bx bx-error-circle me-1"></i>The AI has no key.
                                    @if ($studioSettings)<a href="{{ $studioSettings }}">Add one in Studio &gt; Settings &gt; AI</a>.@else Add one in Studio &gt; Settings &gt; AI.@endif</p>
                            @endif
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="autoDraft" name="autoDraft" value="1" @checked($s['autoDraft'])>
                                <label class="form-check-label text-dark" for="autoDraft">Draft replies to new emails by itself</label>
                            </div>
                            <p class="small text-secondary">Its drafts and proposed changes wait for a person to approve them. Nothing is sent by itself.</p>
                            <label class="form-label text-dark small" for="perMinute">At most, drafts a minute</label>
                            <input type="number" class="form-control form-control-sm mb-2" id="perMinute" name="perMinute" min="1" max="10" value="{{ $s['perMinute'] }}">
                            <label class="form-label text-dark small" for="maxLookups">At most, lookups for one reply</label>
                            <input type="number" class="form-control form-control-sm" id="maxLookups" name="maxLookups" min="1" max="10" value="{{ $s['maxLookups'] }}">
                            <div class="text-end mt-3"><button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button></div>
                        </div>
                    </form>

                    {{-- Tickets --}}
                    <form class="card" data-section="tickets">
                        <div class="card-body">
                            <h4 class="card-title">Tickets</h4>
                            <label class="form-label text-dark small" for="defaultAssignee">New tickets go to</label>
                            <select class="form-select form-select-sm mb-2" id="defaultAssignee" name="defaultAssignee">
                                <option value="0">No one</option>
                                @foreach ($users as $u)
                                    <option value="{{ $u->id }}" @selected($s['defaultAssignee'] === (int) $u->id)>{{ $u->name }}</option>
                                @endforeach
                            </select>
                            <label class="form-label text-dark small" for="threadDays">An email without the ticket number joins a ticket with the same sender and subject from the last</label>
                            <div class="input-group input-group-sm"><input type="number" class="form-control" id="threadDays" name="threadDays" min="1" max="30" value="{{ $s['threadDays'] }}"><span class="input-group-text">days</span></div>
                            <div class="text-end mt-3"><button type="submit" class="btn btn-primary btn-sm"><i class="bx bx-save me-1"></i>Save</button></div>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
@include('vd::support._js')
@if ($installed)
<script>
    (function () {
        var urls = @json($urls);

        function values($form) {
            var out = { section: $form.data('section') };
            $form.find('input, select, textarea').each(function () {
                if (!this.name) return;
                out[this.name] = this.type === 'checkbox' ? (this.checked ? 1 : 0) : $(this).val();
            });
            return out;
        }

        $('form[data-section]').on('submit', function (e) {
            e.preventDefault();
            var $form = $(this);
            vds.post(urls.save, values($form), $form.find('button[type=submit]')).then(function (r) {
                if (r.success) {
                    $form.find('input[type=password]').val('');
                    if ($form.data('section') === 'keap' || $form.data('section') === 'mailbox') setTimeout(function () { location.reload(); }, 900);
                }
            });
        });

        $('.vds-test').on('click', function () {
            var $b = $(this), what = $b.data('what'), $form = $b.closest('form');
            var data = $.extend(values($form), { what: what });
            vds.post(urls.test, data, $b, { busy: 'Testing…', timeout: 150000 });
        });

        $('#vdsKeapRemove').on('click', function () {
            vds.confirm({ title: 'Remove the Keap key?', body: '<p class="mb-0">Email support can no longer read or change Keap until a key is added again.</p>', ok: 'Remove it', danger: true }).then(function (y) {
                if (!y) return;
                vds.post(urls.save, { section: 'keap', removeKey: 1, keapApp: $('#keapApp').val() }, $('#vdsKeapRemove')).then(function (r) {
                    if (r.success) setTimeout(function () { location.reload(); }, 700);
                });
            });
        });
    })();
</script>
@endif
@endsection
