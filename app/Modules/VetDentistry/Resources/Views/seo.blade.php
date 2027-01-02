@extends('layouts.master')

@section('title') SEO Manager @endsection

@section('css')
@include('vd::partials._css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') SEO Manager @endslot
    @endcomponent

    <div class="vd">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title">The main website's SEO</h4>
                <ol class="vd-steps mt-3 mb-2">
                    <li>Add the main website in <a href="{{ route('vd-wordpress.index') }}">WordPress sites</a>, install the <strong>DS AXIS SEO Connector</strong> plugin there and paste its connection code.</li>
                    <li>Press <strong>Put it in SEO Manager</strong> below: the site is added to SEO Manager and the visitor tracking goes on its pages through the plugin.</li>
                    <li>On its SEO Manager page, connect Google Search Console and Analytics (Settings), then press <strong>Analyze</strong>: the AI reads the pages and the traffic and writes a batch of things to fix in the Action plan.</li>
                    <li>Approve each change: the plugin writes it on the page (the SEO title and description, in Yoast, Rank Math or its own fields) and reads it back, with Undo. Nothing changes on the site before you approve it.</li>
                    <li>Reports &gt; Fix impact and Batches show what the fixes did on Google, 1 to 12 weeks after.</li>
                </ol>
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="card"><div class="card-body vd-empty">
                <i class="bx bxl-wordpress text-secondary"></i>
                <p class="text-dark mt-2 mb-1">No main website yet.</p>
                @if ($canMain)
                    <a href="{{ route('vd-wordpress.index') }}" class="btn btn-primary btn-sm mt-2"><i class="bx bx-plus me-1"></i>Add it in WordPress sites</a>
                @endif
            </div></div>
        @else
            @foreach ($rows as $row)
                @php $wp = $row['wp']; $seo = $row['seo']; @endphp
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <div class="me-auto">
                                <h5 class="mb-1 text-dark">{{ $wp->name }}</h5>
                                <a href="{{ $wp->url }}" target="_blank" rel="noopener" class="small">{{ $wp->url }}</a>
                            </div>
                            @if ($wp->status === 'connected')<span class="badge bg-success">Plugin connected</span>@else<span class="badge bg-warning text-dark">Plugin not connected</span>@endif
                            @if ($seo)<span class="badge bg-success">In SEO Manager</span>@else<span class="badge bg-info text-white">Not in SEO Manager yet</span>@endif
                        </div>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            @if (! $seo)
                                <button type="button" class="btn btn-primary btn-sm vd-link" data-id="{{ $wp->id }}"><i class="bx bx-link me-1"></i>Put it in SEO Manager</button>
                            @else
                                <a href="{{ route('seo.site', ['id' => $seo->id]) }}" class="btn btn-primary btn-sm"><i class="bx bx-line-chart me-1"></i>Open it in SEO Manager</a>
                                <a href="{{ route('seo.plans') }}" class="btn btn-light btn-sm"><i class="bx bx-task me-1"></i>Action plan</a>
                                <a href="{{ route('seo.reports') }}" class="btn btn-light btn-sm"><i class="bx bx-bar-chart-alt-2 me-1"></i>Reports</a>
                                <a href="{{ route('seo.settings') }}" class="btn btn-light btn-sm"><i class="bx bx-cog me-1"></i>Google &amp; AI settings</a>
                                @if ($wp->status === 'connected')
                                    <button type="button" class="btn btn-outline-secondary btn-sm vd-snippet" data-id="{{ $wp->id }}"><i class="bx bx-code-alt me-1"></i>Put the visitor tracking on its pages again</button>
                                @endif
                            @endif
                        </div>
                        @if ($wp->lastError && $wp->status !== 'connected')
                            <p class="small text-danger mt-2 mb-0"><i class="bx bx-error-circle me-1"></i>{{ $wp->lastError }}</p>
                        @endif
                    </div>
                </div>
            @endforeach
        @endif
    </div>
@endsection

@section('script')
@include('vd::partials._js')
<script>
    $(function () {
        $('.vd-link').on('click', function () {
            const $b = $(this);
            vd.post('{{ route('vd.seo-link') }}', { id: $b.data('id') }, $b, 'Adding…').done(function (r) {
                toastr.success(r.message);
                setTimeout(function () { location.href = (r.data && r.data.url) || location.href; }, 1400);
            });
        });
        $('.vd-snippet').on('click', function () {
            const $b = $(this);
            vd.post('{{ route('vd.seo-snippet') }}', { id: $b.data('id') }, $b, 'Sending…').done(function (r) { toastr.success(r.message); });
        });
    });
</script>
@endsection
