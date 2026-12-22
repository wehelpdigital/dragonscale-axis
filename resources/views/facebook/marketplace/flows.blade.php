@extends('layouts.master')

@section('title') Reply flows · Marketplace manager @endsection

@section('css')
@include('facebook.marketplace._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Marketplace manager · Reply flows @endslot
    @endcomponent

    <div class="fbm">
        @include('facebook.marketplace._top')

        @if ($installed)
            @unless ($ai)
                <div class="alert alert-info d-flex align-items-start gap-2" role="alert"><i class="bx bx-bot fs-4"></i><div class="text-dark"><strong>No AI key is set.</strong> AI replies and AI decisions need one (Studio &gt; Settings). Flows with written messages only work without it.</div></div>
            @endunless
            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <h5 class="card-title text-dark mb-0">Your reply flows</h5>
                        <button type="button" class="btn btn-primary btn-sm" id="fbmBlank"><i class="bx bx-plus me-1"></i>Blank flow</button>
                    </div>
                    <p class="text-secondary small mb-3">
                        A chat goes into its listing's own flow (Listings &gt; Edit), else into the <strong>default</strong> flow, else into another switched-on flow whose Start step takes it.
                        A chat is in one flow at a time; a buyer who writes after the flow ended starts it again.
                    </p>
                    <div class="row g-3" id="fbmFlows"></div>
                </div>
            </div>
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title text-dark mb-1">Start from a ready-made flow</h5>
                    <p class="text-secondary small mb-3">Every step can be changed afterwards. A new flow is off until you switch it on.</p>
                    <div class="row g-3">
                        @foreach ($templates as $t)
                            <div class="col-md-6 col-xl-4">
                                <button type="button" class="fbm-tpl" data-template="{{ $t['key'] }}">
                                    <span class="d-block text-dark fw-semibold mb-1"><i class="bx bx-git-repo-forked text-primary me-1"></i>{{ $t['name'] }}</span>
                                    <small class="text-secondary">{{ $t['about'] }}</small>
                                </button>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
@if ($installed)
<script>
$(document).ready(function () {
@include('facebook.marketplace._helpers')

    function card(f) {
        return '<div class="col-md-6 col-xl-4"><div class="fbm-flow-card">'
            + '<div class="d-flex justify-content-between align-items-start gap-2"><a href="' + esc(f.url) + '" class="text-dark fw-semibold fs-6">' + esc(f.name) + '</a>'
            + '<div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" role="switch" data-switch="' + f.id + '"' + (f.on ? ' checked' : '') + ' aria-label="On or off"></div></div>'
            + '<div class="d-flex flex-wrap gap-1">' + (f.default ? '<span class="badge bg-primary">Default</span>' : '') + (f.on ? '<span class="badge bg-success">On</span>' : '<span class="badge bg-secondary">Off</span>')
            + (f.ai ? '<span class="badge bg-light text-dark"><i class="bx bx-bot"></i> AI</span>' : '') + '<span class="badge bg-light text-dark">' + esc(f.scope) + '</span></div>'
            + '<div class="nums"><span><b>' + num(f.active) + '</b> in it now</span><span><b>' + num(f.done) + '</b> finished</span><span><b>' + num(f.sent) + '</b> sent</span><span><b>' + num(f.handed) + '</b> handed to you</span></div>'
            + (f.problem ? '<div class="small text-danger"><i class="bx bx-error-circle"></i> ' + esc(f.problem) + '</div>' : '')
            + '<div class="d-flex flex-wrap gap-1 mt-auto pt-1"><a class="btn btn-sm btn-primary" href="' + esc(f.url) + '"><i class="bx bx-edit me-1"></i>Open</a>'
            + (f.default ? '' : '<button type="button" class="btn btn-sm btn-light" data-default="' + f.id + '">Make default</button>')
            + '<button type="button" class="btn btn-sm btn-light" data-copy="' + f.id + '">Copy</button>'
            + '<button type="button" class="btn btn-sm btn-light text-danger" data-delete="' + f.id + '" data-name="' + esc(f.name) + '">Delete</button></div></div></div>';
    }

    function load() {
        $.get(U.flowsData).done(function (res) {
            const flows = res.data.flows;
            $('#fbmFlows').html(flows.length ? flows.map(card).join('') : '<div class="col-12">' + emptyBox('bx-git-repo-forked', 'No reply flows yet.', 'Start from a ready-made one below: "Answer every buyer (AI)" is a good first one.') + '</div>');
        }).fail((xhr) => fail(xhr, 'Could not load the flows.'));
    }

    function create(template, $btn) {
        if ($btn) { $btn.prop('disabled', true); }
        post(U.flowCreate, { template: template || '' }).done((res) => { location.href = res.data.url; })
            .fail((xhr) => { fail(xhr, 'Could not make the flow.'); if ($btn) { $btn.prop('disabled', false); } });
    }

    $('[data-template]').on('click', function () { create($(this).data('template'), $(this)); });
    $('#fbmBlank').on('click', function () { create('', $(this)); });

    $('#fbmFlows').on('change', '[data-switch]', function () {
        const $sw = $(this).prop('disabled', true);
        const on = this.checked;
        post(U.flowSwitch, { id: $sw.data('switch'), on: on ? 1 : 0 }).done((res) => { toastr.success(res.message, '', { timeOut: 8000 }); load(); })
            .fail((xhr) => { $sw.prop('checked', !on); fail(xhr, 'Could not switch it.'); }).always(() => $sw.prop('disabled', false));
    }).on('click', '[data-default]', function () {
        post(U.flowDefault, { id: $(this).data('default') }).done((res) => { toastr.success(res.message); load(); }).fail((xhr) => fail(xhr, 'Could not do that.'));
    }).on('click', '[data-copy]', function () {
        post(U.flowCopy, { id: $(this).data('copy') }).done((res) => { location.href = res.data.url; }).fail((xhr) => fail(xhr, 'Could not copy it.'));
    }).on('click', '[data-delete]', function () {
        const id = $(this).data('delete');
        fbmConfirm({ title: 'Delete this flow?', text: '"' + $(this).data('name') + '" is deleted. Chats in it leave it, and its replies that did not go yet are not sent.', okText: 'Delete', danger: true })
            .then((ok) => { if (ok) { post(U.flowDelete, { id: id }).done((res) => { toastr.success(res.message); load(); }).fail((xhr) => fail(xhr, 'Could not delete it.')); } });
    });

    load();
});
</script>
@endif
@endsection
