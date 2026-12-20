@extends('layouts.master')

@section('title') Batch · Friend finder @endsection

@section('css')
<link href="{{ asset('ai-flow/ai-flow-builder.css') }}?v=1.3.1" rel="stylesheet" type="text/css" />
<link href="{{ asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />
@include('facebook-friends._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Facebook @endslot
        @slot('title') Friend finder · Batch @endslot
    @endcomponent

    <div class="fbf axc">
        @include('facebook-friends._top')

        @if ($installed)
            <a href="{{ route('fb-friends.index') }}" class="fbf-back"><i class="bx bx-chevron-left"></i>All batches</a>

            {{-- The batch: where it is, its companies, who it looks for, its goal, what can be done --}}
            <div class="card">
                <div class="card-body" id="fbfHero">
                    <div class="text-center text-secondary py-4"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the batch…</div>
                </div>
            </div>

            <div class="fbf-tiles" id="fbfTiles" aria-label="The batch's numbers"></div>

            <div class="card">
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                        <h5 class="card-title text-dark mb-0">Flow</h5>
                        <small class="text-secondary">How many of this batch's people are at each step now, and went through it.</small>
                        <small class="text-secondary ms-auto" id="fbfUpdated"></small>
                    </div>
                    <div class="fbf-flow" id="fbfFlow" aria-label="The batch's steps, with how many people are at each">
                        <div class="text-center text-secondary py-5"><i class="bx bx-loader-alt bx-spin me-1"></i>Loading the flow…</div>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-xl-5">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <h5 class="card-title text-dark mb-1">From found to friends</h5>
                        <p class="text-secondary small mb-3">Each step, and the share of the step before that made it.</p>
                        <div class="fbf-funnel" id="fbfFunnel"></div>
                    </div></div>
                </div>
                <div class="col-xl-7">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <div class="axc-card-head">
                            <div><h5 class="axc-card-title">Each day</h5><div class="axc-card-sub" id="sub-days">Friend requests sent, accepted and cancelled since the batch started</div></div>
                            <button type="button" class="axc-table-toggle text-nowrap" data-card="days" aria-pressed="false" aria-controls="table-days">Show as table</button>
                        </div>
                        <div id="chart-days"></div>
                        <div class="d-none" id="table-days"></div>
                    </div></div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-xl-8">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
                            <div><h5 class="card-title text-dark mb-1">Recommended: next in line</h5>
                                <p class="text-secondary small mb-0">They fit the rules and the AI scored them high enough. Their request goes out by itself, best score first, within the day's number. Leave out anyone you don't want.</p></div>
                            <a class="btn btn-sm btn-light ms-auto d-none" id="fbfNextMore" href="#">All</a>
                        </div>
                        <ul class="fbf-recs" id="fbfNext"></ul>
                    </div></div>
                </div>
                <div class="col-xl-4">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <h5 class="card-title text-dark mb-1">Why people were left out</h5>
                        <p class="text-secondary small mb-3">Too strict, or too loose? Change the numbers on this batch (Edit) or in Settings: everyone already read is looked at again.</p>
                        <ul class="fbf-why" id="fbfWhy"></ul>
                    </div></div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-xl-8" id="fbfGroupsCard">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <h5 class="card-title text-dark mb-1">Groups</h5>
                        <p class="text-secondary small mb-3">The batch's groups: how often each was read, who was found there and who became a friend.</p>
                        <div class="table-responsive"><table class="table table-sm align-middle fbf-gtable mb-0">
                            <thead><tr><th scope="col" class="text-dark">Group</th><th scope="col" class="text-end text-dark">Members</th><th scope="col" class="text-end text-dark">Read</th>
                                <th scope="col" class="text-end text-dark">Found</th><th scope="col" class="text-end text-dark">Sent</th><th scope="col" class="text-dark">Accepted</th></tr></thead>
                            <tbody id="fbfGroups"></tbody>
                        </table></div>
                    </div></div>
                </div>
                <div class="col-xl-8 d-none" id="fbfListsCard">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <h5 class="card-title text-dark mb-1">Friends' lists</h5>
                        <p class="text-secondary small mb-3" id="fbfListsSub"></p>
                        <div class="table-responsive"><table class="table table-sm align-middle fbf-gtable mb-0">
                            <thead><tr><th scope="col" class="text-dark">Friends of</th><th scope="col" class="text-dark">Read</th><th scope="col" class="text-end text-dark">People</th>
                                <th scope="col" class="text-end text-dark">Kept</th><th scope="col" class="text-end text-dark">Sent</th><th scope="col" class="text-dark">Accepted</th></tr></thead>
                            <tbody id="fbfLists"></tbody>
                        </table></div>
                    </div></div>
                </div>
                <div class="col-xl-4">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <div class="axc-card-head">
                            <div><h5 class="axc-card-title">AI scores</h5><div class="axc-card-sub" id="sub-scores">How this batch's people were scored</div></div>
                            <button type="button" class="axc-table-toggle text-nowrap" data-card="scores" aria-pressed="false" aria-controls="table-scores">Show as table</button>
                        </div>
                        <div id="chart-scores"></div>
                        <div class="d-none" id="table-scores"></div>
                    </div></div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-xl-5">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <h5 class="card-title text-dark mb-3">Biggest new friends</h5>
                        <ul class="fbf-top" id="fbfTop"></ul>
                    </div></div>
                </div>
                <div class="col-xl-7">
                    <div class="card h-100 mb-0"><div class="card-body">
                        <h5 class="card-title text-dark mb-3">Lately in this batch</h5>
                        <ul class="fbf-log" id="fbfLog"></ul>
                    </div></div>
                </div>
            </div>

            {{-- What runs across the batches, today's numbers, the extension and the AI --}}
            @include('facebook-friends._status')

            @include('facebook-friends._batch-form')
        @endif
    </div>
@endsection

@section('script')
@if ($installed)
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ asset('axis-charts/axis-charts.js') }}"></script>
<script src="{{ asset('ai-flow/ai-flow-builder.js') }}?v=1.3.1"></script>
<script src="{{ asset('fbf-app/fbf-common.js') }}?v=1.1.0"></script>
<script>window.FBF_PAGE = @json($pageData);</script>
<script src="{{ asset('fbf-app/fbf-batch.js') }}?v=1.1.0"></script>
@endif
@endsection
