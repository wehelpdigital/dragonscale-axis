@extends('layouts.master')

@section('title') Group Poster @endsection

@section('css')
@include('vd::partials._css')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Veterinary Dentistry @endslot
        @slot('title') Studio &amp; Group Poster @endslot
    @endcomponent

    <div class="vd">
        @if (! $brand)
            <div class="alert alert-warning text-dark" role="alert">
                <i class="bx bx-error me-1"></i>The Veterinary Dentistry company is not in Studio yet. It is added by this update's migration; run it (it runs by itself on deploy).
            </div>
        @endif

        <div class="row g-3">
            <div class="col-lg-7">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title">How it works</h4>
                        <ol class="vd-steps mt-3">
                            <li><strong>Add the groups.</strong> In Studio &gt; Settings, under Veterinary Dentistry, add each Facebook group to post in (its address). The profile signed in to Facebook in your Chrome must be a member.</li>
                            <li><strong>Install the Sharer extension</strong> (Studio &gt; Settings &gt; "DS AXIS Sharer", version 1.22.0 or newer) in that Chrome and keep Chrome open: it writes the post in the group for you.</li>
                            <li><strong>Make the post</strong> in the Post designer (the company's templates) or from the Post library, or upload your own photos and videos.</li>
                            <li><strong>Post it now or schedule it</strong> in the Scheduler: tick the groups it goes to and pick the time. Each group's post is checked afterwards, and a group that holds posts for its admins' approval says so.</li>
                        </ol>
                        <p class="small text-secondary mb-0">Templates in the company's own look come once the earlier post images are in: until then the designer uses its general templates with the company's colours.</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title">Open</h4>
                        <div class="d-grid gap-2 mt-3">
                            @isset($links['design'])<a href="{{ $links['design'] }}" class="btn btn-primary text-start"><i class="bx bx-palette me-2"></i>Post designer</a>@endisset
                            @isset($links['scheduler'])<a href="{{ $links['scheduler'] }}" class="btn btn-light text-start"><i class="bx bx-calendar me-2"></i>Scheduler: post now or schedule</a>@endisset
                            @isset($links['posts'])<a href="{{ $links['posts'] }}" class="btn btn-light text-start"><i class="bx bx-collection me-2"></i>Post library</a>@endisset
                            @isset($links['drafts'])<a href="{{ $links['drafts'] }}" class="btn btn-light text-start"><i class="bx bx-edit me-2"></i>Drafts</a>@endisset
                            @isset($links['media'])<a href="{{ $links['media'] }}" class="btn btn-light text-start"><i class="bx bx-images me-2"></i>Media library</a>@endisset
                            @isset($links['settings'])<a href="{{ $links['settings'] }}" class="btn btn-light text-start"><i class="bx bx-cog me-2"></i>Groups, extension &amp; company settings</a>@endisset
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 mt-1">
            <div class="col-lg-5">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title">Groups to post in</h4>
                        @if ($groups->isEmpty())
                            <div class="vd-empty">
                                <i class="bx bx-group text-secondary"></i>
                                <p class="text-dark mt-2 mb-1">No group yet.</p>
                                <small class="text-secondary">Add them in Studio &gt; Settings under Veterinary Dentistry.</small>
                            </div>
                        @else
                            <ul class="list-unstyled mb-0 mt-3">
                                @foreach ($groups as $g)
                                    <li class="d-flex align-items-center gap-2 mb-2">
                                        <i class="bx bxl-facebook-circle text-primary fs-4"></i>
                                        <div class="flex-grow-1">
                                            <strong class="text-dark">{{ $g->name }}</strong>
                                            @if ($g->profileUrl)<br><a href="{{ $g->profileUrl }}" target="_blank" rel="noopener" class="small">{{ \Illuminate\Support\Str::limit($g->profileUrl, 60) }}</a>@endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card h-100">
                    <div class="card-body">
                        <h4 class="card-title">Your next posts</h4>
                        @if ($upcoming->isEmpty())
                            <div class="vd-empty">
                                <i class="bx bx-calendar text-secondary"></i>
                                <p class="text-dark mt-2 mb-1">Nothing waiting.</p>
                                <small class="text-secondary">Schedule a post in the Scheduler and it shows here.</small>
                            </div>
                        @else
                            <div class="table-responsive mt-2">
                                <table class="table table-sm mb-0">
                                    <thead><tr><th class="text-dark">When</th><th class="text-dark">Where</th><th class="text-dark">Post</th><th class="text-dark">Status</th></tr></thead>
                                    <tbody>
                                    @foreach ($upcoming as $t)
                                        @php $st = \App\Models\StudioPostTarget::STATUSES[$t->status] ?? [ucfirst($t->status), 'bg-light text-dark']; @endphp
                                        <tr>
                                            <td class="text-dark text-nowrap">{{ $t->scheduledAt ? $t->scheduledAt->timezone('Asia/Manila')->format('M j, g:i A') : 'Now' }}</td>
                                            <td class="text-dark">{{ $t->account?->name ?? ucfirst($t->platform) }}</td>
                                            <td class="text-secondary">{{ \Illuminate\Support\Str::limit((string) ($t->post?->title ?: $t->caption ?: $t->post?->caption), 60) }}</td>
                                            <td><span class="badge {{ $st[1] }}">{{ $st[0] }}</span></td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
