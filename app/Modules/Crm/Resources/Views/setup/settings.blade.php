@extends('layouts.master')

@section('title') Settings - CRM @endsection

@section('css')
@include('crm::partials._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') CRM @endslot
        @slot('title') Settings @endslot
    @endcomponent

    <div id="crm">
        @include('crm::partials._nav', ['tab' => 'settings'])

        @unless ($leadFinder)
            <div class="alert alert-warning text-dark" role="alert"><i class="bx bx-info-circle me-1"></i>Lead Finder's tables are not there yet, so nothing comes in by itself. People can still be added by hand or from a CSV file.</div>
        @endunless

        <div class="row g-3">
            <div class="col-lg-7">
                <div class="card"><div class="card-body">
                    <h4 class="card-title mb-1">Who comes in from Lead Finder by itself</h4>
                    <p class="text-secondary small">Every 5 minutes the CRM looks at Lead Finder: its flow emails, the opens, the bounces, the Mailbox's replies and the do-not-email list. An address comes in once (one contact per email address), tagged with the company each email was for and, when switched on, as a Lead.</p>
                    <form id="settingsForm">
                        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="collect" name="collect" @checked($s['collect'])>
                            <label class="form-check-label text-dark fw-semibold" for="collect">Bring people in from Lead Finder</label></div>
                        <div class="ps-3 border-start mb-3" id="collectRules">
                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="collectReplied" name="collectReplied" @checked($s['collectReplied'])>
                                <label class="form-check-label text-dark" for="collectReplied">Everyone who <strong>replied</strong> to one of our emails</label></div>
                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="collectOpened" name="collectOpened" @checked($s['collectOpened'])>
                                <label class="form-check-label text-dark" for="collectOpened">Everyone who <strong>opened</strong> a flow email (when the open tracker is on in Lead Finder)</label></div>
                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="collectDelivered" name="collectDelivered" @checked($s['collectDelivered'])>
                                <label class="form-check-label text-dark" for="collectDelivered">Everyone a flow emailed whose email <strong>did not bounce</strong>, with or without an answer, after</label>
                                <div class="d-inline-flex align-items-center gap-1 ms-1"><input type="number" class="form-control form-control-sm" style="width: 4.5rem;" id="deliveredDays" name="deliveredDays" min="1" max="30" value="{{ $s['deliveredDays'] }}" aria-label="Days"><span class="small text-dark">days</span></div></div>
                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="collectChecked" name="collectChecked" @checked($s['collectChecked'])>
                                <label class="form-check-label text-dark" for="collectChecked">Also leads whose address passed the email check but were never emailed</label></div>
                            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="collectStopped" name="collectStopped" @checked($s['collectStopped'])>
                                <label class="form-check-label text-dark" for="collectStopped">Those who unsubscribed or asked to stop, marked <strong>Do not email</strong> (so nobody emails them by mistake)</label></div>
                            <p class="small text-secondary mb-0">An address that bounced never comes in by itself. Opens are a rough sign: some mail apps open every email by themselves.</p>
                        </div>
                        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="tagLead" name="tagLead" @checked($s['tagLead'])>
                            <label class="form-check-label text-dark" for="tagLead">Tag everyone Lead Finder brings in as <strong>Lead</strong></label></div>
                        <div class="mb-3" style="max-width: 26rem;">
                            <label class="form-label" for="noCompanyBusiness">An email from the main mailbox with no company is for</label>
                            <select class="form-select" id="noCompanyBusiness" name="noCompanyBusiness">
                                <option value="">None of our companies</option>
                                @foreach ($companies as $k => $c)<option value="{{ $k }}" @selected($s['noCompanyBusiness'] === $k)>{{ $c['name'] }}</option>@endforeach
                            </select>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary" id="btnSave"><i class="bx bx-save me-1"></i>Save</button>
                            <button type="button" class="btn btn-light" id="btnNow" @disabled(! $leadFinder)><i class="bx bx-refresh me-1"></i>Look at Lead Finder now</button>
                        </div>
                    </form>
                </div></div>
            </div>
            <div class="col-lg-5 crm-side">
                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-time-five"></i>The last look</h5>
                    @if ($lastRun && ! empty($lastRun['at']))
                        <dl class="crm-kv">
                            <dt>When</dt><dd>{{ \Carbon\Carbon::parse($lastRun['at'])->timezone('Asia/Manila')->format('M j, Y g:i A') }}</dd>
                            <dt>Addresses looked at</dt><dd>{{ number_format($lastRun['looked'] ?? 0) }}</dd>
                            <dt>New contacts</dt><dd>{{ number_format($lastRun['added'] ?? 0) }}</dd>
                            <dt>Brought up to date</dt><dd>{{ number_format($lastRun['updated'] ?? 0) }}</dd>
                        </dl>
                    @else
                        <p class="text-secondary small mb-0">Not yet: the first look reads everything Lead Finder has, a few thousand addresses at a time.</p>
                    @endif
                </div></div>
                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-group"></i>Contacts by where they came from</h5>
                    <dl class="crm-kv">
                        @foreach ($sources as $k => $label)<dt>{{ $label }}</dt><dd>{{ number_format($bySource[$k] ?? 0) }}</dd>@endforeach
                    </dl>
                </div></div>
                <div class="card"><div class="card-body">
                    <h5><i class="bx bx-envelope"></i>Email flows, per company</h5>
                    <p class="small text-secondary">Each company's flows send from its own mailbox (Mailbox &gt; Settings &gt; Company mailboxes), the same one Lead Finder's cold emails use, so their daily limit starts at 60.</p>
                    @foreach ($flows as $f)
                        <a class="crm-chip text-decoration-none" href="{{ $f['url'] }}"><span class="crm-dot" style="background: {{ $f['color'] }}"></span>{{ $f['name'] }}</a>
                    @endforeach
                </div></div>
            </div>
        </div>
    </div>
@endsection

@section('script')
@include('crm::partials._js')
<script>
$(function () {
    const { post } = window.crm;
    const rules = () => $('#collectRules').find('input').prop('disabled', !$('#collect').is(':checked'));
    $('#collect').on('change', rules); rules();
    $('#btnSave').on('click', function () {
        const d = {};
        ['collect', 'collectReplied', 'collectOpened', 'collectDelivered', 'collectChecked', 'collectStopped', 'tagLead'].forEach((k) => d[k] = $('#' + k).is(':checked') ? 1 : 0);
        d.deliveredDays = $('#deliveredDays').val(); d.noCompanyBusiness = $('#noCompanyBusiness').val();
        post(@json(route('crm.settings.save')), d, $(this), { busy: 'Saving' });
    });
    $('#btnNow').on('click', function () {
        post(@json(route('crm.collect-now')), {}, $(this), { busy: 'Looking', timeout: 90000 }).done((r) => { if (r.success) setTimeout(() => location.reload(), 1500); });
    });
});
</script>
@endsection
