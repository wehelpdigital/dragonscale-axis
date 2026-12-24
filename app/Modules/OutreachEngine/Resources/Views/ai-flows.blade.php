@extends('layouts.master')

@section('title') Flows @endsection

@section('css')
<!-- Toastr -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<!-- Reports tab: the shared DS AXIS chart pieces -->
<link href="{{ URL::asset('axis-charts/axis-charts.css') }}" rel="stylesheet" type="text/css" />

<style>
/* ==================== Tabs + Reports ==================== */
#paneReports .axc-kpis { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); }
/* eight tiles (with Opened): two even rows of four on wider screens */
@media (min-width: 992px) { #paneReports .axc-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
#paneReports .axc-tile-note { min-height: 2.6em; }
#reportsRoot.rpt-loading .rpt-card, #reportsRoot.rpt-loading .axc-kpis { opacity: .55; transition: opacity .15s ease; }
#reportsRoot .rpt-rate { font-size: 15px; font-weight: 500; color: var(--axc-ink2); margin-left: .4rem; }
#reportsRoot .rpt-h { font-size: 15px; font-weight: 600; }
.rpt-card .min-w-0 { min-width: 0; }
.rpt-card .axc-card-head { align-items: flex-start; }
.rpt-part-title { color: #191919; font-size: 13px; font-weight: 600; margin: 4px 0 2px; }
.rpt-table { max-height: 320px; overflow: auto; }
.rpt-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; margin: 2px 0 6px; font-size: 13px; color: #191919; }
.rpt-key { display: inline-flex; align-items: center; gap: 5px; }
.rpt-key i { font-size: 15px; color: #495057; }
.rpt-swatch { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }

/* ==================== Colours (light / dark) ==================== */
:root {
    --aifp-stage-bg: #fafbfd;
    --aifp-stage-border: #eef0f4;
    --aifp-card: #fff;
    --aifp-border: #e9ebf0;
    --aifp-title: #343a40;
    --aifp-count: #212529;
    --aifp-muted: #5b626b;
    --aifp-meta: #495057;
    --aifp-link: #ced4da;
    --aifp-divider: #f1f3f6;
    --aifp-tile: #f6f7fb;
    --aifp-track: #e8ebf3;
    --aifp-bar: #556ee6;
    --aifp-on: #1a7a4c;
    --aifp-on-bg: #e3f4ec;
    --aifp-on-stripe: #34c38f;
    --aifp-off: #5b626b;
    --aifp-off-bg: #eef0f4;
    --aifp-hot: #a12a2a;
    --aifp-hot-bg: #fdecec;
    --aifp-shadow: 0 1px 2px rgba(30, 40, 80, .05), 0 2px 8px rgba(30, 40, 80, .05);
    --aifp-shadow-hover: 0 6px 14px rgba(30, 40, 80, .08), 0 14px 28px rgba(30, 40, 80, .1);
    --aifp-ease: cubic-bezier(.2, .7, .3, 1);
}
[data-bs-theme="dark"] {
    --aifp-stage-bg: #262c3c;
    --aifp-stage-border: #32394e;
    --aifp-card: #2a3042;
    --aifp-border: #3a4260;
    --aifp-title: #e1e5ef;
    --aifp-count: #f6f6f6;
    --aifp-muted: #b4bbd0;
    --aifp-meta: #c3cbe4;
    --aifp-link: #4a5376;
    --aifp-divider: #32394e;
    --aifp-tile: #262c3c;
    --aifp-track: #343b52;
    --aifp-bar: #7d8ff0;
    --aifp-on: #6ee0ad;
    --aifp-on-bg: rgba(52, 195, 143, .16);
    --aifp-off: #a9b1c7;
    --aifp-off-bg: #32394e;
    --aifp-hot: #ffb3b3;
    --aifp-hot-bg: rgba(244, 106, 106, .16);
    --aifp-shadow: 0 1px 2px rgba(0, 0, 0, .3), 0 2px 8px rgba(0, 0, 0, .2);
    --aifp-shadow-hover: 0 8px 18px rgba(0, 0, 0, .35), 0 14px 30px rgba(0, 0, 0, .25);
}

/* ==================== New flow ==================== */
.aif-starter {
    display: block;
    width: 100%;
    height: 100%;
    text-align: left;
    padding: 14px 16px;
    border: 1px solid var(--aifp-border);
    border-radius: 10px;
    background: var(--aifp-card);
    transition: border-color .15s ease, box-shadow .2s ease, translate .2s var(--aifp-ease);
}
.aif-starter:hover, .aif-starter:focus-visible {
    border-color: #556ee6;
    box-shadow: var(--aifp-shadow-hover);
    translate: 0 -2px;
    outline: none;
}
.aif-starter i { font-size: 26px; color: #556ee6; }
.aif-starter.is-busy { opacity: .6; pointer-events: none; }
.aif-flow-name { font-weight: 600; }

/* ==================== Flow cards ==================== */
/* A status pill (a slow pulsing dot while on), numbers that count up, a progress bar.
   Entrances play on the first load only, then only for a flow that is new; a poll that
   changes nothing leaves the list alone. */
.aifl-list .aifl-skel {
    height: 92px;
    border-radius: 12px;
    margin-bottom: 10px;
    background: linear-gradient(90deg, var(--aifp-tile) 0%, var(--aifp-stage-border) 50%, var(--aifp-tile) 100%);
    background-size: 200% 100%;
    animation: aifl-shim 1.2s linear infinite;
}
@keyframes aifl-shim { to { background-position: -200% 0; } }
.aifl-card {
    position: relative;
    overflow: hidden;
    border: 1px solid var(--aifp-border);
    border-radius: 12px;
    background: var(--aifp-card);
    box-shadow: var(--aifp-shadow);
    padding: 14px 16px 14px 20px;
    margin-bottom: 10px;
    transition: box-shadow .2s ease, border-color .2s ease, translate .2s var(--aifp-ease);
}
.aifl-card::before { content: ""; position: absolute; left: 0; top: 0; bottom: 0; width: 4px; background: var(--aifp-border); transition: background .3s ease; }
.aifl-card.is-on::before { background: var(--aifp-on-stripe); }
.aifl-card:hover { translate: 0 -2px; box-shadow: var(--aifp-shadow-hover); border-color: rgba(85, 110, 230, .35); }
.aifl-card:focus-within { border-color: rgba(85, 110, 230, .55); }
.aifl-top { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 10px 14px; }
.aifl-icon {
    flex: none;
    width: 40px;
    height: 40px;
    border-radius: 11px;
    display: grid;
    place-items: center;
    font-size: 20px;
    background: rgba(85, 110, 230, .12);
    color: #556ee6;
    transition: filter .3s ease, opacity .3s ease;
}
[data-bs-theme="dark"] .aifl-icon { color: #a9b6f6; background: rgba(125, 143, 240, .16); }
.aifl-card.is-off .aifl-icon { filter: grayscale(1); opacity: .65; }
.aifl-main { flex: 1 1 14rem; min-width: 0; }
.aifl-main .aif-flow-name { font-size: 15px; word-break: break-word; }
.aifl-main .aif-flow-name:hover { color: #556ee6 !important; }
.aifl-tags { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; margin-top: 5px; }
.aifl-tags .aifl-changed { font-size: 12px; color: var(--aifp-muted); }
.aifl-status { display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px 2px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 600; line-height: 1.4; }
.aifl-status.is-on { background: var(--aifp-on-bg); color: var(--aifp-on); }
.aifl-status.is-off { background: var(--aifp-off-bg); color: var(--aifp-off); }
.aifl-dot { position: relative; width: 8px; height: 8px; border-radius: 50%; background: currentColor; flex: none; }
.aifl-status.is-off .aifl-dot { background: transparent; box-shadow: inset 0 0 0 1.5px currentColor; }
.aifl-status.is-on .aifl-dot::after { content: ""; position: absolute; inset: 0; border-radius: 50%; background: currentColor; animation: aifl-ping 1.8s ease-out infinite; }
.aifl-status.aifl-flip { animation: aifl-pop .36s var(--aifp-ease); }
.aifl-actions { display: flex; gap: 6px; align-items: center; margin-left: auto; }
.aifl-stats, .aifl-foot { margin-left: 54px; }
.aifl-stats { display: grid; grid-template-columns: repeat(auto-fill, minmax(118px, 168px)); gap: 8px; margin-top: 12px; }
.aifl-stat { background: var(--aifp-tile); border-radius: 9px; padding: 7px 11px; min-width: 0; }
.aifl-stat b { display: block; font-size: 18px; line-height: 1.25; font-weight: 600; color: var(--aifp-count); font-variant-numeric: tabular-nums; }
.aifl-stat span { display: block; font-size: 12px; color: var(--aifp-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.aifl-stat.is-hot { background: var(--aifp-hot-bg); }
.aifl-stat-btn { border: 0; width: 100%; text-align: left; font: inherit; color: inherit; cursor: pointer; transition: box-shadow .15s ease, background-color .15s ease; }
.aifl-stat-btn:hover { box-shadow: inset 0 0 0 1px #556ee6; }
.aifl-stat-btn:focus-visible { outline: 2px solid #556ee6; outline-offset: 2px; }
.aifl-stat-btn span i { font-size: 13px; vertical-align: -2px; }
.aifl-stat.is-hot b, .aifl-stat.is-hot span { color: var(--aifp-hot); }
.aifl-foot { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 16px; margin-top: 10px; font-size: 12.5px; color: var(--aifp-muted); }
.aifl-foot i { vertical-align: -2px; margin-right: 3px; }
.aifl-prog { display: flex; align-items: center; gap: 10px; flex: 1 1 12rem; min-width: 10rem; }
.aifl-track { flex: 1 1 auto; height: 6px; border-radius: 999px; background: var(--aifp-track); overflow: hidden; }
.aifl-track i { display: block; height: 100%; border-radius: 999px; background: var(--aifp-bar); transform-origin: left center; transition: transform .8s var(--aifp-ease); transition-delay: var(--aifl-delay, 0ms); }
.aifl-card.is-off .aifl-track i { background: var(--aifp-muted); opacity: .55; }
.aifl-prog b { color: var(--aifp-count); font-variant-numeric: tabular-nums; }
.aifl-empty { text-align: center; padding: 36px 16px; border: 1px dashed var(--aifp-border); border-radius: 12px; }
.aifl-enter { animation: aifl-in .34s var(--aifp-ease) backwards; animation-delay: var(--aifl-delay, 0ms); }
.aifl-bump { animation: aifl-pop .4s var(--aifp-ease); }
@keyframes aifl-in { from { opacity: 0; translate: 0 10px; } to { opacity: 1; translate: 0 0; } }
@keyframes aifl-ping { 0% { transform: scale(1); opacity: .6; } 75%, 100% { transform: scale(2.8); opacity: 0; } }
@keyframes aifl-pop { 0% { transform: scale(.85); } 60% { transform: scale(1.08); } 100% { transform: scale(1); } }
@media (max-width: 575.98px) {
    .aifl-actions { margin-left: 0; width: 100%; }
    .aifl-stats, .aifl-foot { margin-left: 0; }
    .aifl-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .aifl-icon { width: 34px; height: 34px; font-size: 18px; border-radius: 9px; }
    .aifl-main { flex-basis: 0; }
}

/* ==================== Pipeline ==================== */
.flow-stage {
    border: 1px solid var(--aifp-stage-border);
    border-radius: 12px;
    background: var(--aifp-stage-bg);
    padding: 14px 14px 16px;
}
.flow-stage-label {
    font-size: 12px;
    font-weight: 600;
    letter-spacing: .4px;
    text-transform: uppercase;
    color: var(--aifp-meta);
    margin-bottom: 12px;
}
.flow-stage-label small {
    text-transform: none;
    letter-spacing: 0;
    font-weight: 400;
    color: var(--aifp-muted);
    margin-left: 6px;
}
.flow-row { display: flex; align-items: stretch; }
.flow-node {
    --c: #556ee6;
    position: relative;
    flex: 1 1 0;
    min-width: 0;
    background: var(--aifp-card);
    border: 1px solid var(--aifp-border);
    border-top: 3px solid var(--c);
    border-radius: 10px;
    padding: 12px 12px 10px;
    box-shadow: var(--aifp-shadow);
    transition: box-shadow .2s ease, translate .2s var(--aifp-ease);
}
.flow-node:hover { translate: 0 -2px; box-shadow: var(--aifp-shadow-hover); }
.flow-node-head { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
.flow-node-icon {
    width: 28px;
    height: 28px;
    flex: 0 0 28px;
    border-radius: 8px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: var(--c);
    background: color-mix(in srgb, var(--c) 12%, transparent);
    font-size: 16px;
}
.flow-node-title { font-size: 13px; font-weight: 600; color: var(--aifp-title); line-height: 1.2; }
.flow-node-count { font-size: 26px; font-weight: 700; color: var(--aifp-count); line-height: 1.1; font-variant-numeric: tabular-nums; }
.flow-node-sub { font-size: 12px; color: var(--aifp-muted); margin-top: 2px; }
.flow-node-meta {
    font-size: 12px;
    color: var(--aifp-meta);
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px dashed var(--aifp-border);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.flow-node-meta.is-wrap { white-space: normal; overflow: visible; }
/* Bootstrap's warning yellow is too light for small text on white */
.flow-node-meta.text-warning { color: #8a5a00 !important; }
[data-bs-theme="dark"] .flow-node-meta.text-warning { color: #f3c77a !important; }
.flow-node-actions { margin-top: 8px; display: flex; gap: 6px; flex-wrap: wrap; }
.flow-node-actions .btn { padding: 2px 8px; font-size: 12px; }
.flow-node.is-goal { flex-grow: 1.6; background: linear-gradient(180deg, color-mix(in srgb, var(--c) 7%, var(--aifp-card)), var(--aifp-card)); }
.flow-node::after, .flow-exit::after { content: ''; position: absolute; inset: -1px; border-radius: 10px; border: 2px solid var(--c); pointer-events: none; opacity: 0; }
.flow-node.flow-bump::after, .flow-exit.flow-bump::after { animation: flow-ring 1s ease-out; }
@keyframes flow-ring {
    0%   { opacity: .6; transform: scale(1); }
    100% { opacity: 0;  transform: scale(1.04, 1.12); }
}
.flow-node.aifp-enter, .flow-exit.aifp-enter, .flow-link.aifp-enter { animation: aifl-in .34s var(--aifp-ease) backwards; animation-delay: var(--aifl-delay, 0ms); }
.flow-plus {
    position: absolute;
    top: -11px;
    right: 10px;
    background: var(--c);
    color: #fff;
    border-radius: 10px;
    font-size: 11px;
    font-weight: 600;
    padding: 1px 7px;
    pointer-events: none;
    animation: flow-rise 1.8s ease forwards;
}
@keyframes flow-rise {
    0%   { opacity: 0; transform: translateY(6px); }
    15%  { opacity: 1; transform: translateY(0); }
    80%  { opacity: 1; }
    100% { opacity: 0; transform: translateY(-10px); }
}
.flow-link {
    --c: #556ee6;
    position: relative;
    flex: 0 0 52px;
    align-self: center;
    height: 2px;
    background: repeating-linear-gradient(90deg, var(--aifp-link) 0 6px, transparent 6px 12px);
}
/* A dot travelling along a link: the span spans the link and slides (transform only); the dot is its end. */
.flow-dot {
    position: absolute;
    inset: 0;
    pointer-events: none;
    opacity: 0;
    animation: flow-x 2.4s linear infinite;
}
.flow-dot::after {
    content: '';
    position: absolute;
    top: 50%;
    right: 0;
    width: 8px;
    height: 8px;
    margin-top: -4px;
    border-radius: 50%;
    background: var(--c);
    box-shadow: 0 0 6px var(--c);
}
.flow-dot:nth-of-type(2) { animation-delay: .8s; }
.flow-dot:nth-of-type(3) { animation-delay: 1.6s; }
@keyframes flow-x {
    0%   { transform: translateX(-100%); opacity: 0; }
    15%  { opacity: 1; }
    85%  { opacity: 1; }
    100% { transform: translateX(0); opacity: 0; }
}
.flow-link.is-idle .flow-dot, .flow-down.is-idle .flow-dot { display: none; }
.flow-down {
    --c: #556ee6;
    position: relative;
    width: 2px;
    height: 34px;
    margin: 0 auto;
    background: repeating-linear-gradient(180deg, var(--aifp-link) 0 6px, transparent 6px 12px);
}
.flow-down .flow-dot { animation-name: flow-y; animation-duration: 1.8s; }
.flow-down .flow-dot::after { top: auto; right: auto; bottom: 0; left: 50%; margin: 0 0 0 -4px; }
.flow-down .flow-dot:nth-of-type(2) { animation-delay: .9s; }
@keyframes flow-y {
    0%   { transform: translateY(-100%); opacity: 0; }
    20%  { opacity: 1; }
    80%  { opacity: 1; }
    100% { transform: translateY(0); opacity: 0; }
}
.flow-exits { display: flex; flex-direction: column; gap: 8px; flex: 1 1 0; min-width: 0; justify-content: center; }
.flow-exit {
    --c: #f1b44c;
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--aifp-card);
    border: 1px solid var(--aifp-border);
    border-left: 3px solid var(--c);
    border-radius: 8px;
    padding: 8px 12px;
    position: relative;
}
.flow-exit i { color: var(--c); font-size: 18px; }
.flow-exit-count { margin-left: auto; font-weight: 700; color: var(--aifp-count); font-variant-numeric: tabular-nums; }
@media (max-width: 991.98px) {
    .flow-row { flex-direction: column; }
    .flow-link { flex: 0 0 40px; width: 2px; height: auto; background: repeating-linear-gradient(180deg, var(--aifp-link) 0 6px, transparent 6px 12px); }
    .flow-link .flow-dot { animation-name: flow-y; }
    .flow-link .flow-dot::after { top: auto; right: auto; bottom: 0; left: 50%; margin: 0 0 0 -4px; }
    .flow-exits { margin-top: 12px; }
}
@media (prefers-reduced-motion: reduce) {
    .flow-dot { animation: none !important; opacity: .8; transform: translateX(calc(-50% + 4px)); }
    .flow-down .flow-dot { transform: translateY(calc(-50% + 4px)); }
    .flow-node.flow-bump::after, .flow-exit.flow-bump::after, .flow-plus { animation: none; }
    .flow-node, .aif-starter, .aifl-card, .aifl-icon, .aifl-track i, .aifl-card::before { transition: none; }
    .flow-node:hover, .aif-starter:hover, .aifl-card:hover { translate: none; }
    .aifl-enter, .aifp-enter, .aifl-bump, .aifl-status.aifl-flip, .aifl-status.is-on .aifl-dot::after, .aifl-list .aifl-skel { animation: none; }
}
@media (prefers-reduced-motion: reduce) and (max-width: 991.98px) {
    .flow-link .flow-dot { transform: translateY(calc(-50% + 4px)); }
}

/* ==================== Activity + spam check ==================== */
.activity-item {
    display: flex;
    gap: 10px;
    align-items: center;
    padding: 7px 0;
    border-bottom: 1px solid var(--aifp-divider);
    font-size: 13px;
}
.activity-item:last-child { border-bottom: 0; }
.activity-icon {
    width: 26px;
    height: 26px;
    flex: 0 0 26px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
}
.seed-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 10px;
    border: 1px solid var(--aifp-border);
    border-radius: 8px;
    margin-bottom: 6px;
    font-size: 13px;
}
.seed-row .seed-email { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1 1 auto; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
@slot('li_1') Lead Finder @endslot
@slot('title') Flows @endslot
@endcomponent

@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bx bx-error-circle me-2"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<!-- ==================== Tabs: the flows (default), Reports (?tab=reports) and Sender health (?tab=health) ==================== -->
<ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist" id="flowTabs">
    <li class="nav-item" role="presentation">
        <button class="nav-link {{ $tab === 'flows' ? 'active' : '' }}" id="tabFlows" data-bs-toggle="tab" data-bs-target="#paneFlows"
                type="button" role="tab" aria-controls="paneFlows" aria-selected="{{ $tab === 'flows' ? 'true' : 'false' }}">
            <i class="bx bx-git-branch me-1"></i>Flows
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link {{ $tab === 'reports' ? 'active' : '' }}" id="tabReports" data-bs-toggle="tab" data-bs-target="#paneReports"
                type="button" role="tab" aria-controls="paneReports" aria-selected="{{ $tab === 'reports' ? 'true' : 'false' }}">
            <i class="bx bx-bar-chart-alt-2 me-1"></i>Reports
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link {{ $tab === 'health' ? 'active' : '' }}" id="tabHealth" data-bs-toggle="tab" data-bs-target="#paneHealth"
                type="button" role="tab" aria-controls="paneHealth" aria-selected="{{ $tab === 'health' ? 'true' : 'false' }}">
            <i class="bx bx-pulse me-1"></i>Sender health
            @if(!empty($healthHolds))
                <span class="badge bg-warning text-dark ms-1">{{ count($healthHolds) }}</span>
            @endif
        </button>
    </li>
</ul>

<div class="tab-content">
<div id="paneFlows" class="tab-pane fade {{ $tab === 'flows' ? 'show active' : '' }}" role="tabpanel" aria-labelledby="tabFlows">

@foreach($healthHolds ?? [] as $hold)
    <div class="alert {{ $hold['action'] === 'pause' ? 'alert-danger' : 'alert-warning' }} d-flex align-items-start gap-2" role="alert">
        <i class="bx {{ $hold['action'] === 'pause' ? 'bx-pause-circle' : 'bx-tachometer' }} fs-4 flex-shrink-0"></i>
        <div class="text-dark">
            <strong>{{ $hold['name'] }} ({{ $hold['address'] }}): {{ $hold['label'] }}.</strong>
            @if($hold['why']) {{ rtrim($hold['why'], '.') }}. @endif
            <a href="{{ route('outreach.aiflows', ['tab' => 'health']) }}" class="alert-link" data-open-health>See Sender health</a>
        </div>
    </div>
@endforeach

<!-- ==================== Sending ==================== -->
<div class="card" id="sendingCard">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap align-items-center gap-4">
            <div class="form-check form-switch form-switch-lg mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="sendingSwitch">
                <label class="form-check-label fw-semibold text-dark" for="sendingSwitch" id="sendingLabel">Automatic sending is off</label>
            </div>
            <div>
                <small class="text-secondary d-block">Sent today</small>
                <span class="fw-semibold text-dark" id="todayText">&mdash;</span>
            </div>
            <div>
                <small class="text-secondary d-block">Slow start</small>
                <span class="fw-semibold text-dark" id="slowText">&mdash;</span>
            </div>
            <div>
                <small class="text-secondary d-block">Sending hours</small>
                <span class="fw-semibold text-dark" id="hoursText">&mdash;</span>
            </div>
            <div>
                <small class="text-secondary d-block">Next email</small>
                <span class="fw-semibold text-dark" id="nextText">&mdash;</span>
            </div>
            <div class="ms-lg-auto d-flex align-items-center gap-2">
                <span class="badge bg-light text-dark fs-6 fw-normal" id="reasonBadge">Loading&hellip;</span>
                <a href="{{ route('outreach.settings') }}" class="btn btn-light btn-sm" title="Sending hours, days, daily limit, slow start and the email check">
                    <i class="bx bx-cog me-1"></i>Sending settings
                </a>
            </div>
        </div>
        <p class="text-body-secondary small mb-0 mt-2">
            One switch for every flow. Each email still goes through your sending hours, daily limit, slow start, unsubscribe link and do-not-email list.
        </p>
        <div class="small mt-2 d-none" id="mailboxLine"></div>
    </div>
</div>

<!-- What is still missing -->
<div class="alert alert-warning d-none" id="setupAlert" role="alert">
    <div class="fw-semibold text-dark mb-1"><i class="bx bx-list-check me-1"></i><span id="setupTitle">Before you switch sending on</span></div>
    <ul class="mb-0 ps-3 text-dark" id="setupList"></ul>
</div>

<!-- ==================== Flows ==================== -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-start gap-3 mb-3">
            <div class="flex-grow-1">
                <h4 class="card-title mb-1">Your flows</h4>
                <p class="text-secondary mb-0">
                    Every email Lead Finder sends comes from a flow: send an email, wait, wait for a reply,
                    let the AI read the reply and pick a path, let the AI answer, notify you.
                    A reply, bounce or unsubscribe always stops the emails.
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="{{ route('outreach.aiflows.review') }}" class="btn btn-light">
                    <i class="bx bx-task me-1"></i>Review <span class="badge bg-danger ms-1 d-none" id="reviewBadge">0</span>
                </a>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#startersModal">
                    <i class="bx bx-plus me-1"></i>New flow
                </button>
            </div>
        </div>
        <div id="flowRows" class="aifl-list">
            <div class="aifl-skel"></div><div class="aifl-skel"></div>
            <span class="visually-hidden">Loading&hellip;</span>
        </div>
        <p class="text-body-secondary small mb-0 mt-3">
            A lead is in one flow at a time, and only leads that were never emailed go into a flow.
            Replies that ask to stop always put the address on the do-not-email list, whatever the flow says.
        </p>
    </div>
</div>

<!-- ==================== Pipeline ==================== -->
<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
            <div>
                <h4 class="card-title text-dark mb-1">From a map pin to a conversation</h4>
                <p class="text-secondary mb-0 small">Everything up to the reply runs by itself. When a business replies, its emails stop and you take over in the inbox.</p>
            </div>
            <small class="text-body-secondary" id="updatedText">Updating&hellip;</small>
        </div>

        <div class="flow-stage">
            <div class="flow-stage-label">1 &middot; Find &amp; check <small>runs in the background</small></div>
            <div class="flow-row" id="rowFind"></div>
        </div>
        <div class="flow-down" id="downOne"><span class="flow-dot"></span><span class="flow-dot"></span></div>
        <div class="flow-stage">
            <div class="flow-stage-label">2 &middot; Your flows <small>a reply, bounce or unsubscribe stops the emails</small></div>
            <div class="flow-row" id="rowFlows"></div>
        </div>
        <div class="flow-down" id="downTwo"><span class="flow-dot"></span><span class="flow-dot"></span></div>
        <div class="flow-stage">
            <div class="flow-stage-label">3 &middot; You take over</div>
            <div class="flow-row" id="rowEnd"></div>
        </div>
    </div>
</div>

<div class="row">
    <!-- ==================== Spam check ==================== -->
    <div class="col-xl-6">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">Spam check</h4>
                <p class="text-secondary small mb-2">Sends your first email to your own test inboxes and looks whether it landed in Inbox or Spam. It only looks: it never opens, moves or replies to anything.</p>
                <p class="text-dark small mb-3" id="spamEmailText"></p>

                <div id="seedList"></div>

                <div class="d-flex flex-wrap gap-2 mt-2">
                    <button type="button" class="btn btn-light btn-sm" id="btnAddSeed">
                        <i class="bx bx-plus me-1"></i>Add test inbox
                    </button>
                    <button type="button" class="btn btn-success btn-sm" id="btnSpamCheck">
                        <i class="bx bx-check-shield me-1"></i>Run spam check
                    </button>
                </div>

                <div class="mt-3" id="spamResults"></div>
            </div>
        </div>
    </div>

    <!-- ==================== Activity ==================== -->
    <div class="col-xl-6">
        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-2">Latest activity</h4>
                <div id="activityList">
                    <div class="text-secondary small py-2">Nothing has happened yet.</div>
                </div>
            </div>
        </div>
    </div>
</div>

</div><!-- /#paneFlows -->

<!-- ==================== Reports ==================== -->
<div id="paneReports" class="tab-pane fade {{ $tab === 'reports' ? 'show active' : '' }}" role="tabpanel" aria-labelledby="tabReports">
    @include('outreach::partials._flow-reports')
</div>

<!-- ==================== Sender health ==================== -->
<div id="paneHealth" class="tab-pane fade {{ $tab === 'health' ? 'show active' : '' }}" role="tabpanel" aria-labelledby="tabHealth">
    @include('outreach::partials._sender-health')
</div>
</div><!-- /.tab-content -->

<!-- ==================== Modals ==================== -->

<!-- New flow -->
<div class="modal fade" id="startersModal" tabindex="-1" aria-labelledby="startersTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="startersTitle"><i class="bx bx-git-branch me-2 text-primary"></i>Start a new flow</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary">Pick a ready-made flow and change it, or start empty. It stays off until you switch it on.</p>
                <div class="row g-3">
                    @foreach($starters as $key => $starter)
                        <div class="col-md-6">
                            <button type="button" class="aif-starter" data-starter="{{ $key }}">
                                <div class="d-flex gap-3">
                                    <i class="{{ $starter['icon'] }}"></i>
                                    <div>
                                        <div class="fw-semibold text-dark mb-1">{{ $starter['name'] }}</div>
                                        <div class="text-secondary small">{{ $starter['text'] }}</div>
                                    </div>
                                </div>
                            </button>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Delete a flow -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Delete this flow?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-1">Delete <strong id="deleteName"></strong>?</p>
                <p class="text-secondary small mb-0">Leads in it leave the flow. Nothing more is sent to them from it. Emails already sent stay in your Inbox.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
            </div>
        </div>
    </div>
</div>

<!-- Switch sending on -->
<div class="modal fade" id="sendingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-power-off text-success me-2"></i>Turn on automatic sending?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-2" id="sendingModalText"></p>
                <p class="text-secondary small mb-0">You can switch it off here at any time. Nothing more goes out while it is off.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success" id="confirmSending"><i class="bx bx-power-off me-1"></i>Turn on</button>
            </div>
        </div>
    </div>
</div>

<!-- Why addresses were held back by the Reoon check -->
<div class="modal fade" id="heldBackModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-badge-check me-1"></i>The Reoon check</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="heldBackBody"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Add a test inbox -->
<div class="modal fade" id="seedModal" tabindex="-1" aria-labelledby="seedModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark" id="seedModalLabel"><i class="bx bx-envelope-open me-2"></i>Add a test inbox</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary small">Use an inbox you own that is <strong>not</strong> your sending address, for example your personal Gmail. The spam check signs in to it only to look for the test email.</p>
                <div class="mb-3">
                    <label for="seedEmail" class="form-label text-dark">Email address <span class="text-danger">*</span></label>
                    <input type="email" class="form-control" id="seedEmail" maxlength="255" placeholder="you@gmail.com">
                </div>
                <div class="mb-3">
                    <label for="seedPassword" class="form-label text-dark">App password <span class="text-danger">*</span></label>
                    <input type="password" class="form-control" id="seedPassword" maxlength="255" autocomplete="new-password" placeholder="16 letters from Google">
                    <small class="text-body-secondary d-block mt-1">Gmail: turn on 2-Step Verification, then create one at myaccount.google.com/apppasswords. Your normal password will not work.</small>
                </div>
                <div class="row g-2">
                    <div class="col-8">
                        <label for="seedHost" class="form-label text-dark">IMAP server</label>
                        <input type="text" class="form-control" id="seedHost" value="imap.gmail.com" maxlength="255">
                    </div>
                    <div class="col-4">
                        <label for="seedPort" class="form-label text-dark">Port</label>
                        <input type="number" class="form-control" id="seedPort" value="993" min="1" max="65535">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="btnSaveSeed"><i class="bx bx-save me-1"></i>Save</button>
            </div>
        </div>
    </div>
</div>

<!-- Remove a test inbox -->
<div class="modal fade" id="removeSeedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Remove this test inbox?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-dark mb-0">Remove <strong id="removeSeedEmail"></strong> as a test inbox?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmRemoveSeed">Remove</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<!-- Toastr -->
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<!-- Reports tab: ApexCharts, then the shared DS AXIS chart helpers -->
<script src="{{ URL::asset('build/libs/apexcharts/apexcharts.min.js') }}"></script>
<script src="{{ URL::asset('axis-charts/axis-charts.js') }}"></script>

<script>
$(document).ready(function() {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' } });

    var URLS = {
        list: '{{ route('outreach.aiflows.data') }}',
        create: '{{ route('outreach.aiflows.create') }}',
        destroy: '{{ route('outreach.aiflows.destroy') }}',
        review: '{{ route('outreach.aiflows.review') }}',
        data: '{{ route('outreach.flow.data') }}',
        sending: '{{ route('outreach.flow.sending') }}',
        seedsSave: '{{ route('outreach.flow.seedsSave') }}',
        spamStart: '{{ route('outreach.flow.spamcheckStart') }}',
        spamStatus: '{{ route('outreach.flow.spamcheckStatus') }}',
        inbox: '{{ route('mailbox.index') }}',
        scraper: '{{ route('outreach.scraper') }}',
        leads: '{{ route('outreach.leads') }}',
        settings: '{{ route('outreach.settings') }}',
        mailboxSettings: '{{ route('mailbox.settings') }}'
    };

    var POLL_MS = 15000;
    var COLORS = {
        find: '#556ee6', email: '#50a5f1', check: '#34c38f', ready: '#6f42c1',
        flow: '#556ee6', sent: '#50a5f1', review: '#f46a6a',
        goal: '#34c38f', noReply: '#74788d', bounced: '#f46a6a', unsub: '#f1b44c'
    };

    var list = null;        // the flows (outreach.aiflows.data)
    var state = null;       // sending, pipeline, spam check, activity (outreach.flow.data)
    var built = null;       // rebuild the pipeline only when the Reoon requirement changes
    var shownCounts = {};
    var chartShown = false;
    var spamTimer = null;
    var seedToRemove = null;

    // ==================== helpers ====================

    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function fmt(n) {
        return Number(n || 0).toLocaleString();
    }

    function num(n, cls) {
        return n > 0 ? '<span class="fw-semibold ' + (cls || 'text-dark') + '">' + fmt(n) + '</span>' : '<span class="text-secondary">0</span>';
    }

    function errorText(xhr, fallback) {
        return (xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback;
    }

    function calm() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    // a number that counts from `from` to `to` (easing out); lands on the number even in a background tab
    function countUp(el, from, to, delay) {
        if (calm() || from === to || !window.requestAnimationFrame) {
            el.textContent = fmt(to);
            return;
        }
        var start = null;
        var duration = 700;
        el.textContent = fmt(from);
        function frame(ts) {
            if (start === null) { start = ts + (delay || 0); }
            var t = Math.max(0, Math.min(1, (ts - start) / duration));
            el.textContent = fmt(Math.round(from + (to - from) * (1 - Math.pow(1 - t, 3))));
            if (t < 1) { window.requestAnimationFrame(frame); }
        }
        window.requestAnimationFrame(frame);
        setTimeout(function() { if (el.isConnected) { el.textContent = fmt(to); } }, (delay || 0) + duration + 150);
    }

    function bump($el) {
        if (calm() || !$el.length) { return; }
        $el.removeClass('aifl-bump');
        void $el[0].offsetWidth;
        $el.addClass('aifl-bump');
    }

    function nodeHtml(o) {
        return '<div class="flow-node' + (o.goal ? ' is-goal' : '') + '" data-key="' + o.key + '" style="--c:' + o.color + '">' +
            '<div class="flow-node-head">' +
                '<span class="flow-node-icon"><i class="bx ' + o.icon + '"></i></span>' +
                '<span class="flow-node-title">' + esc(o.title) + '</span>' +
            '</div>' +
            '<div class="flow-node-count" data-count-for="' + o.key + '">0</div>' +
            '<div class="flow-node-sub" data-sub-for="' + o.key + '">' + esc(o.sub || '') + '</div>' +
            (o.meta !== undefined ? '<div class="flow-node-meta" data-meta-for="' + o.key + '">' + esc(o.meta) + '</div>' : '') +
            (o.actions ? '<div class="flow-node-actions">' + o.actions + '</div>' : '') +
        '</div>';
    }

    function linkHtml(color) {
        return '<div class="flow-link" style="--c:' + color + '"><span class="flow-dot"></span><span class="flow-dot"></span><span class="flow-dot"></span></div>';
    }

    function exitHtml(key, color, icon, label) {
        return '<div class="flow-exit" data-key="' + key + '" style="--c:' + color + '">' +
            '<i class="bx ' + icon + '"></i><span class="text-dark small">' + esc(label) + '</span>' +
            '<span class="flow-exit-count" data-count-for="' + key + '">0</span>' +
        '</div>';
    }

    // ==================== the flows ====================

    // The cards: the first load staggers in; later only a new flow comes in. Numbers count from what
    // was shown before. The 15-second poll redraws only when something changed, and replays nothing.
    var listSeen = {};
    var listShown = {};
    var listWasOn = {};
    var listFirst = true;
    var listDrawn = null;
    var reviewShown;

    function listCounted(key, value) {
        var to = Number(value || 0);
        var from = calm() ? to : (listShown[key] === undefined ? 0 : listShown[key]);
        listShown[key] = to;
        return '<b data-from="' + from + '" data-to="' + to + '">' + fmt(from) + '</b>';
    }

    function listTile(key, value, label, hot, emails, flowId) {
        // "emails sent", "opened" and "replied" open the list of those emails / replies (LfEmails, partials/_flow-emails)
        if (emails) {
            return '<button type="button" class="aifl-stat aifl-stat-btn" data-emails="' + emails + '" data-flow="' + flowId + '" title="' + ({ sent: 'See the emails sent', opened: 'See who opened', replied: 'See what they replied' })[emails] + '">' +
                listCounted(key, value) + '<span>' + esc(label) + ' <i class="bx bx-chevron-right" aria-hidden="true"></i></span></button>';
        }
        return '<div class="aifl-stat' + (hot ? ' is-hot' : '') + '">' + listCounted(key, value) + '<span>' + esc(label) + '</span></div>';
    }

    function renderList() {
        var waiting = list.review.approvals + list.review.needsYou + list.review.notices;
        $('#reviewBadge').text(waiting).toggleClass('d-none', waiting === 0);
        if (reviewShown !== undefined && reviewShown !== waiting && waiting) { bump($('#reviewBadge')); }
        reviewShown = waiting;
        setCount('review', waiting, false);

        var drawn = JSON.stringify(list.flows);
        if (drawn === listDrawn) {
            return;
        }
        listDrawn = drawn;

        if (!list.flows.length) {
            $('#flowRows').html(
                '<div class="aifl-empty">' +
                '<i class="bx bx-git-branch text-secondary" style="font-size: 2.5rem;"></i>' +
                '<p class="text-dark mt-2 mb-1">No flows yet.</p>' +
                '<small class="text-secondary">Click "New flow" and pick a ready-made one to start.</small>' +
                '</div>'
            );
            return;
        }

        var order = 0;
        $('#flowRows').html(list.flows.map(function(f) {
            var k = function(name) { return f.id + ':' + name; };
            var isNew = !listSeen[f.id] && !calm();
            var delay = isNew && listFirst ? Math.min(order++, 6) * 60 : 0;
            var flipped = listWasOn[f.id] !== undefined && listWasOn[f.id] !== !!f.on && !calm();
            listSeen[f.id] = true;
            listWasOn[f.id] = !!f.on;

            var tags = '<span class="aifl-status ' + (f.on ? 'is-on' : 'is-off') + (flipped ? ' aifl-flip' : '') + '"><span class="aifl-dot" aria-hidden="true"></span>' + (f.on ? 'On' : 'Off') + '</span>' +
                (f.company ? '<span class="badge text-white" style="background:' + esc(f.company.color) + ';" title="Sends from ' + esc(f.mailbox ? f.mailbox.label : '') + '">' + esc(f.company.name) + '</span>' : '') +
                (f.mailbox && !f.mailbox.ready ? '<span class="badge bg-warning text-dark" title="' + esc(f.mailbox.label) + '">Mailbox not set up</span>' : '') +
                (f.weekendsLabel ? '<span class="badge bg-light text-dark"><i class="bx bx-calendar-x me-1"></i>' + esc(f.weekendsLabel) + '</span>' : '') +
                (f.sendTimes === 'reading' ? '<span class="badge bg-light text-dark" title="First emails and follow-ups go in each lead\'s morning reading time, picked by the system"><i class="bx bx-alarm me-1"></i>Reading times</span>' : '') +
                (f.usesAi ? '<span class="badge bg-info text-white"><i class="bx bx-bot"></i> AI</span>' : '') +
                (f.emailFlow ? '<span class="badge bg-light text-dark" title="Made from your old Email Flow when it moved into Flows">From Email Flow</span>' : '') +
                (!f.newLeads ? '<span class="badge bg-warning text-dark" title="Its Start lets no new leads in: only the leads already in it carry on">No new leads</span>' : '') +
                // who its Start would let in now; none: why (2026-12-17)
                (f.newLeads && f.canEnter && f.canEnter.count === 0
                    ? '<span class="badge bg-warning text-dark" title="' + esc(f.canEnter.why || '') + '"><i class="bx bx-error me-1"></i>No lead can go in</span>'
                    : (f.newLeads && f.canEnter && f.canEnter.count > 0
                        ? '<span class="badge bg-light text-dark" title="Leads its Start would let in now, a few at a time within your limits"><i class="bx bx-log-in me-1"></i>' + fmt(f.canEnter.count) + ' can go in</span>'
                        : '')) +
                '<span class="aifl-changed">Changed ' + esc(f.updated) + '</span>';

            var stats = listTile(k('in'), f.inFlow, 'in the flow') +
                (f.needsYou ? listTile(k('needs'), f.needsYou, 'need you', true) : '') +
                listTile(k('done'), f.finished, 'finished') +
                listTile(k('sent'), f.sent, 'emails sent', false, 'sent', f.id) +
                listTile(k('opened'), f.opened, 'opened', false, 'opened', f.id) +
                listTile(k('replied'), f.replied, 'replied', false, 'replied', f.id);

            var total = Number(f.inFlow || 0) + Number(f.finished || 0);
            var share = total ? Math.max(0, Math.min(1, Number(f.finished || 0) / total)) : 0;
            var before = calm() ? share : (listShown[k('bar')] === undefined ? 0 : listShown[k('bar')]);
            listShown[k('bar')] = share;

            var foot = '<div class="aifl-prog" title="' + esc(fmt(f.finished) + ' of ' + fmt(total) + ' finished') + '">' +
                    '<div class="aifl-track" role="progressbar" aria-label="Finished" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + Math.round(share * 100) + '">' +
                    '<i style="transform: scaleX(' + before + ')" data-to="' + share + '"></i></div>' +
                    '<span>' + (total ? '<b>' + Math.round(share * 100) + '%</b> finished' : 'No leads in it yet') + '</span></div>' +
                '<span><i class="bx bx-git-commit"></i>' + fmt(f.steps) + ' step' + (Number(f.steps) === 1 ? '' : 's') + '</span>';

            return '<div class="aifl-card ' + (f.on ? 'is-on' : 'is-off') + (isNew ? ' aifl-enter' : '') + '" data-id="' + f.id + '" style="--aifl-delay: ' + delay + 'ms">' +
                '<div class="aifl-top">' +
                    '<div class="aifl-icon" aria-hidden="true"><i class="bx bx-git-branch"></i></div>' +
                    '<div class="aifl-main"><a href="' + esc(f.editUrl) + '" class="aif-flow-name text-dark">' + esc(f.name) + '</a>' +
                        '<div class="aifl-tags">' + tags + '</div></div>' +
                    '<div class="aifl-actions">' +
                        '<a href="' + esc(f.editUrl) + '" class="btn btn-sm btn-primary"><i class="bx bx-edit-alt me-1"></i>Open</a>' +
                        '<button type="button" class="btn btn-sm btn-outline-danger delete-btn" data-id="' + f.id + '" data-name="' + esc(f.name) + '" aria-label="Delete ' + esc(f.name) + '"><i class="bx bx-trash"></i></button>' +
                    '</div>' +
                '</div>' +
                // on, but nobody can go in: say why, where it shows on a phone too
                (f.on && f.newLeads && f.canEnter && f.canEnter.count === 0 && f.canEnter.why
                    ? '<div class="alert alert-warning text-dark py-2 px-3 mt-2 mb-0 small"><i class="bx bx-error me-1"></i><strong>No lead can go in.</strong> ' + esc(f.canEnter.why) + '</div>' : '') +
                '<div class="aifl-stats">' + stats + '</div>' +
                '<div class="aifl-foot">' + foot + '</div>' +
            '</div>';
        }).join(''));
        listFirst = false;

        var root = document.getElementById('flowRows');
        $(root).find('[data-to]').each(function() {
            if (this.tagName === 'I') { return; }
            var card = this.closest('.aifl-card');
            var delay = card ? (parseInt(card.style.getPropertyValue('--aifl-delay'), 10) || 0) + 120 : 0;
            countUp(this, Number(this.getAttribute('data-from')), Number(this.getAttribute('data-to')), delay);
        });
        var bars = $(root).find('.aifl-track i[data-to]').get();
        if (bars.length) {
            void root.offsetWidth;
            bars.forEach(function(b) { b.style.transform = 'scaleX(' + b.getAttribute('data-to') + ')'; });
        }
    }

    function loadList() {
        $.get(URLS.list).done(function(res) {
            if (!res.success) {
                toastr.error(res.message || 'Could not load the flows.');
                return;
            }
            list = res.data;
            renderList();
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not load the flows.'));
        });
    }

    $('.aif-starter').on('click', function() {
        var $btn = $(this);
        $('.aif-starter').addClass('is-busy');
        $.post(URLS.create, { starter: $btn.data('starter') }).done(function(res) {
            if (res.success) {
                window.location.href = res.data.editUrl;
            } else {
                toastr.error(res.message);
                $('.aif-starter').removeClass('is-busy');
            }
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not make the flow.'));
            $('.aif-starter').removeClass('is-busy');
        });
    });

    var toDelete = null;
    $(document).on('click', '.delete-btn', function() {
        toDelete = { id: $(this).data('id') };
        $('#deleteName').text($(this).data('name'));
        $('#deleteModal').modal('show');
    });

    $('#confirmDelete').on('click', function() {
        if (!toDelete) {
            return;
        }
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Deleting...');
        $.post(URLS.destroy, { id: toDelete.id }).done(function(res) {
            if (res.success) {
                $('#deleteModal').modal('hide');
                toastr.success(res.message);
                loadAll();
            } else {
                toastr.error(res.message);
            }
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not delete the flow.'));
        }).always(function() {
            $btn.prop('disabled', false).html('Delete');
            toDelete = null;
        });
    });

    // ==================== pipeline ====================

    function buildChart() {
        var c = state.counts;

        var find = '';
        find += nodeHtml({ key: 'leads', color: COLORS.find, icon: 'bx-map-pin', title: 'Find businesses', sub: 'found on Google Maps',
            actions: '<a class="btn btn-light" href="' + URLS.scraper + '">Find more</a>' });
        find += linkHtml(COLORS.find);
        find += nodeHtml({ key: 'withEmail', color: COLORS.email, icon: 'bx-search-alt', title: 'Find their email', sub: 'have an email address',
            actions: '<a class="btn btn-light" href="' + URLS.leads + '">See leads</a>' });
        find += linkHtml(COLORS.email);
        find += nodeHtml({ key: 'checked', color: COLORS.check, icon: 'bx-badge-check', title: 'Check the email', sub: c.requireVerified ? 'passed the Reoon check' : 'passed (not required)',
            meta: ' ', actions: '<button type="button" class="btn btn-light" id="btnHeldBack">Details</button>' });
        find += linkHtml(COLORS.check);
        find += nodeHtml({ key: 'ready', color: COLORS.ready, icon: 'bx-time', title: 'Ready to email', sub: 'never emailed, not in a flow yet' });
        $('#rowFind').html(find);

        var flows = '';
        flows += nodeHtml({ key: 'inFlows', color: COLORS.flow, icon: 'bx-git-branch', title: 'In a flow', sub: 'leads in a flow now', meta: '' });
        flows += linkHtml(COLORS.flow);
        flows += nodeHtml({ key: 'sentTotal', color: COLORS.sent, icon: 'bx-paper-plane', title: 'Emails sent', sub: 'by your flows' });
        flows += linkHtml(COLORS.review);
        flows += nodeHtml({ key: 'review', color: COLORS.review, icon: 'bx-task', title: 'Waiting for you', sub: 'drafts to approve, leads that need you',
            actions: '<a class="btn btn-light" href="' + URLS.review + '">Open Review</a>' });
        $('#rowFlows').html(flows);

        var end = '';
        end += nodeHtml({ key: 'replied', color: COLORS.goal, icon: 'bx-conversation', title: 'Replied: your turn', sub: 'businesses replied', goal: true,
            actions: '<a class="btn btn-success" href="' + URLS.inbox + '"><i class="bx bx-envelope-open me-1"></i>Open inbox <span class="badge bg-light text-dark ms-1 d-none" data-unread></span></a>' });
        end += linkHtml(COLORS.noReply);
        end += '<div class="flow-exits">' +
            exitHtml('noReply', COLORS.noReply, 'bx-moon', 'No reply (finished their flow)') +
            exitHtml('bounced', COLORS.bounced, 'bx-error-circle', 'Bounced (bad address)') +
            exitHtml('unsubscribed', COLORS.unsub, 'bx-block', 'Unsubscribed') +
        '</div>';
        $('#rowEnd').html(end);

        shownCounts = {};

        // the first build comes in row by row; a later rebuild (the Reoon setting changed) does not
        if (!chartShown && !calm()) {
            $('#rowFind, #rowFlows, #rowEnd').each(function(row) {
                $(this).children('.flow-node, .flow-link, .flow-exits').each(function(i) {
                    var pieces = $(this).hasClass('flow-exits') ? $(this).children('.flow-exit').get() : [this];
                    pieces.forEach(function(piece, j) {
                        piece.classList.add('aifp-enter');
                        piece.style.setProperty('--aifl-delay', Math.min(row * 120 + (i + j) * 45, 600) + 'ms');
                    });
                });
            });
        }
        chartShown = true;
    }

    function setCount(key, value, isFirstPaint) {
        var $el = $('[data-count-for="' + key + '"]');
        if (!$el.length) { return; }

        var from = shownCounts[key];
        shownCounts[key] = value;

        // the first paint counts up from 0; later polls count from what was shown and mark what grew
        if (from === undefined || isFirstPaint) {
            var $node0 = $el.closest('.flow-node, .flow-exit');
            var delay = parseInt(($node0[0] && $node0[0].style.getPropertyValue('--aifl-delay')) || '0', 10) || 0;
            countUp($el[0], 0, value, delay + 150);
            return;
        }
        if (value === from) { return; }

        countUp($el[0], from, value, 0);

        if (value > from && !calm()) {
            var $node = $el.closest('.flow-node, .flow-exit');
            $node.removeClass('flow-bump');
            void $node[0].offsetWidth;
            $node.addClass('flow-bump');
            $node.find('.flow-plus').remove();
            $node.append('<span class="flow-plus">+' + fmt(value - from) + '</span>');
            setTimeout(function() { $node.removeClass('flow-bump').find('.flow-plus').remove(); }, 1900);
        }
    }

    function updateChart(isFirstPaint) {
        var c = state.counts;
        var s = state.status;
        var on = state.setup.flowsOn > 0;

        setCount('leads', c.leads, isFirstPaint);
        setCount('withEmail', c.withEmail, isFirstPaint);
        setCount('checked', c.checked, isFirstPaint);
        renderVerify();
        setCount('ready', c.ready, isFirstPaint);

        setCount('inFlows', c.inFlows, isFirstPaint);
        $('[data-meta-for="inFlows"]').text(c.waitingFirst > 0 ? fmt(c.waitingFirst) + ' waiting for their first email' : (on ? state.setup.flowsOn + ' flow(s) on' : 'No flow is on'));
        setCount('sentTotal', c.sentTotal, isFirstPaint);
        $('[data-sub-for="sentTotal"]').text(c.emailed > 0 ? 'to ' + fmt(c.emailed) + ' business' + (c.emailed === 1 ? '' : 'es') : 'by your flows');
        if (list) {
            setCount('review', list.review.approvals + list.review.needsYou + list.review.notices, isFirstPaint);
        }

        setCount('replied', c.replied, isFirstPaint);
        $('[data-sub-for="replied"]').text(c.interested > 0 ? 'replied, ' + fmt(c.interested) + ' interested' : 'businesses replied');
        var $unread = $('[data-unread]');
        if (c.unread > 0) { $unread.text(fmt(c.unread) + ' new').removeClass('d-none'); } else { $unread.addClass('d-none'); }

        setCount('noReply', c.noReply, isFirstPaint);
        setCount('bounced', c.bounced, isFirstPaint);
        setCount('unsubscribed', c.unsubscribed, isFirstPaint);

        // Finding runs on its own schedule; the email rows move only while sending is on and a flow is on.
        var moving = s.enabled && on;
        $('#rowFind .flow-link').toggleClass('is-idle', c.leads === 0);
        $('#downOne').toggleClass('is-idle', !moving || c.ready === 0);
        $('#rowFlows .flow-link').toggleClass('is-idle', !moving);
        $('#downTwo').toggleClass('is-idle', !moving || c.sentTotal === 0);
        $('#rowEnd .flow-link').toggleClass('is-idle', !moving || c.sentTotal === 0);
    }

    // ==================== the Reoon check ====================

    var VERDICT_WORDS = {
        invalid: 'Not a real mailbox', catch_all: 'Catch-all (server accepts anything, mailbox unproven)', role_account: 'Role address (info@, sales@...)',
        disposable: 'Throwaway domain', disabled: 'Mailbox switched off', inbox_full: 'Inbox full', spamtrap: 'Spam trap (never send)', unknown: 'The server would not say'
    };

    function renderVerify() {
        var v = state.verify || {};
        var $meta = $('.flow-node[data-key="checked"] .flow-node-meta');
        var text, cls = '';
        if (!v.enabled) {
            text = 'Checking is switched off in Settings';
            cls = 'text-warning';
        } else if (!v.configured) {
            text = 'No Reoon key found (REOON_API)';
            cls = 'text-danger';
        } else if (v.paused) {
            text = 'Paused until ' + v.pausedUntil + ': ' + v.paused;
            cls = 'text-danger is-wrap';
        } else {
            var parts = [];
            parts.push(fmt(v.waiting) + (v.waiting ? ' being checked' : ' waiting'));
            if (v.heldTotal) parts.push(fmt(v.heldTotal) + ' held back');
            if (v.credits !== null && v.credits !== undefined) parts.push(fmt(v.credits) + ' credits left');
            text = parts.join(' · ');
            if (v.credits !== null && v.credits !== undefined && v.credits < Math.max(50, v.waiting || 0)) cls = 'text-warning';
        }
        var title = text + (v.creditsError ? ' (credits: ' + v.creditsError + ')' : '') + (v.lastCheckedAt ? ' · last check ' + v.lastCheckedAt : '')
            + (v.keySource === 'environment' ? ' · key from REOON_API' : v.keySource === 'settings' ? ' · key from Settings' : '');
        $meta.attr('class', 'flow-node-meta ' + cls).attr('title', title).text(text);
    }

    $(document).on('click', '#btnHeldBack', function() {
        var v = (state && state.verify) || {};
        var held = v.held || {};
        var keys = Object.keys(held);
        var rows = keys.length ? keys.map(function(k) {
            return '<tr><td class="text-dark">' + esc(VERDICT_WORDS[k] || k) + '</td><td class="text-end text-dark">' + fmt(held[k]) + '</td></tr>';
        }).join('') : '<tr><td class="text-secondary" colspan="2">Nothing held back yet.</td></tr>';
        var html = '<p class="text-dark small mb-2">Only addresses Reoon calls <strong>safe</strong> get emails. These were checked and held back, so they never cost you a bounce:</p>' +
            '<table class="table table-sm mb-2">' + rows + '</table>' +
            (v.failed ? '<p class="small text-secondary mb-1">' + fmt(v.failed) + ' could not be checked after 3 tries (their mail server kept timing out).</p>' : '') +
            (v.paused ? '<div class="alert alert-warning py-2 small text-dark mb-2"><strong>Paused until ' + esc(v.pausedUntil) + ':</strong> ' + esc(v.paused) + '<br>It starts again by itself.</div>' : '') +
            ((v.problems || []).length ? '<p class="text-dark small fw-semibold mb-1">Recent problems (these addresses are tried again)</p><ul class="small text-dark ps-3 mb-2">' +
                v.problems.map(function(p) { return '<li>' + esc(p.error) + ' <span class="text-secondary">(' + fmt(p.n) + ')</span></li>'; }).join('') + '</ul>' : '') +
            '<p class="small text-secondary mb-0">Mode: ' + esc(v.mode || 'power') + '. New addresses are checked every minute, a few at a time.</p>';
        $('#heldBackBody').html(html);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('heldBackModal')).show();
    });

    // ==================== sending card, setup list ====================

    function renderStatus() {
        var s = state.status;
        var setup = state.setup;
        var on = setup.flowsOn > 0;

        $('#sendingSwitch').prop('checked', s.enabled);
        $('#sendingLabel').text(s.enabled ? 'Automatic sending is on' : 'Automatic sending is off');
        $('#todayText').text(fmt(s.sentToday) + ' of ' + fmt(s.cap) + (s.cap < s.fullCap ? ' (slow start)' : '') + ((state.mailboxes || []).length ? ' (main mailbox)' : ''));

        // Each company with its own mailbox sends at its own pace.
        var boxes = state.mailboxes || [];
        $('#mailboxLine').toggleClass('d-none', !boxes.length).html(boxes.length ? '<span class="text-secondary">Each mailbox today:</span> ' + boxes.map(function (m) {
            var pace = !m.smtp ? '<span class="badge bg-warning text-dark">not set up</span>'
                : fmt(m.sentToday) + ' of ' + fmt(m.cap) + (m.slowStart && m.slowStartBegun && m.slowStartDay < m.slowStartFullDay ? ' (slow start day ' + m.slowStartDay + ' of ' + m.slowStartFullDay + ')'
                    : (m.slowStart && !m.slowStartBegun ? ' (slow start begins with its first email)' : ''));
            return '<span class="me-3 text-nowrap"><span class="badge text-white me-1" style="background:' + esc(m.color) + ';">' + esc(m.name) + '</span>' +
                '<span class="text-dark">' + pace + '</span></span>';
        }).join('') : '');
        $('#hoursText').text((s.hours || '—') + (s.days ? ', ' + s.days : ''));

        if (!s.slowStart) {
            $('#slowText').text('Off');
        } else if (!s.slowStartBegun) {
            $('#slowText').text('Starts with your first email (' + fmt(s.cap) + ' a day)');
        } else if (s.slowStartDay >= s.slowStartFullDay) {
            $('#slowText').text('Done: up to ' + fmt(s.fullCap) + ' a day');
        } else {
            $('#slowText').text('Day ' + s.slowStartDay + ' of ' + s.slowStartFullDay + ' (full ' + fmt(s.fullCap) + ' a day)');
        }

        $('#nextText').text(s.enabled && on ? (s.allowed ? 'As soon as a lead is due' : (s.nextAt || '—')) : '—');

        var badge = $('#reasonBadge').removeClass('bg-success bg-warning bg-light bg-secondary text-dark text-white');
        if (!s.enabled) {
            badge.addClass('bg-light text-dark').text('Sending is off');
        } else if (!on) {
            badge.addClass('bg-warning text-dark').text('No flow is on');
        } else if (s.allowed) {
            badge.addClass('bg-success text-white').text('Sending now');
        } else {
            badge.addClass('bg-warning text-dark').text(s.reason);
        }

        // What is still missing. The must-haves show even while sending is on.
        var musts = [];
        var nice = [];
        // the mailboxes the switched-on flows send from: the main one or a company's own
        if (!setup.saved || !setup.smtp) {
            musts.push(setup.noSmtp && setup.noSmtp.length
                ? 'Add the sending email (SMTP) of ' + esc(setup.noSmtp.join(', ')) + ' in <a href="' + URLS.mailboxSettings + '">Mailbox &gt; Settings</a> (a company\'s own: Company mailboxes). A flow that is on sends from it.'
                : 'Add a sending email (SMTP) in <a href="' + URLS.mailboxSettings + '">Mailbox &gt; Settings</a>: the main one, or a company\'s own in Company mailboxes.');
        }
        if (!setup.imap) {
            musts.push(setup.noImap && setup.noImap.length
                ? 'Add the inbox (IMAP) of ' + esc(setup.noImap.join(', ')) + ' in <a href="' + URLS.mailboxSettings + '">Mailbox &gt; Settings</a>, so replies are seen and stop the emails.'
                : 'Add your inbox (IMAP) in <a href="' + URLS.mailboxSettings + '">Mailbox &gt; Settings</a>, so replies are seen and stop the emails.');
        }
        if (setup.flows === 0) {
            musts.push('Make a flow: click <strong>New flow</strong>.');
        } else if (!on) {
            musts.push('Switch a flow on: open it and use the switch at the top.');
        }
        if (setup.aiNeeded && !setup.ai) {
            musts.push('A flow that is on uses AI steps: add an AI provider and key in <a href="' + URLS.settings + '">Settings</a>.');
        }
        if (state.verify && state.verify.enabled && !state.verify.configured) {
            musts.push('Add the Reoon key: set <code>REOON_API</code> in the Laravel Cloud environment (or save a key in <a href="' + URLS.settings + '">Settings</a>), so every email is checked before it is sent.');
        }
        if (setup.seeds.length === 0) {
            nice.push('Optional but smart: add a test inbox and run a spam check first.');
        }

        var items = s.enabled ? musts : musts.concat(nice);
        if (items.length) {
            $('#setupTitle').text(s.enabled ? 'Sending is on, but' : 'Before you switch sending on');
            $('#setupList').html(items.map(function(m) { return '<li>' + m + '</li>'; }).join(''));
            $('#setupAlert').removeClass('d-none');
        } else {
            $('#setupAlert').addClass('d-none');
        }

        $('#spamEmailText').html(setup.spamEmail
            ? 'It sends: <strong>' + esc(setup.spamEmail) + '</strong>'
            : '<span class="text-secondary">Nothing to send yet: write the first email of a flow.</span>');
    }

    function setSending(enable) {
        var $sw = $('#sendingSwitch');
        $sw.prop('disabled', true);
        $.ajax({ url: URLS.sending, type: 'POST', data: { enabled: enable ? 1 : 0 } })
            .done(function(res) { toastr.success(res.message); loadAll(); })
            .fail(function(xhr) {
                $sw.prop('checked', !enable);
                toastr.error(errorText(xhr, 'Could not change automatic sending.'));
            })
            .always(function() { $sw.prop('disabled', false); });
    }

    $('#sendingSwitch').on('change', function() {
        var enable = $(this).is(':checked');
        if (!enable) {
            setSending(false);
            return;
        }

        // Ask first, in a modal. The switch stays off until "Turn on".
        $(this).prop('checked', false);
        var cap = state ? state.status.cap : 0;
        var ready = state ? state.counts.ready : 0;
        var flowsOn = state ? state.setup.flowsOn : 0;
        var text = flowsOn > 0
            ? 'Your ' + (flowsOn === 1 ? 'switched-on flow starts' : flowsOn + ' switched-on flows start') + ' emailing: the first email to new leads (' + fmt(ready) + ' ready now), at most ' + fmt(cap) + ' today, spaced out during your sending hours. Follow-ups go out by themselves.'
            : 'No flow is on yet, so nothing goes out until you switch one on. Then it emails at most ' + fmt(cap) + ' a day, spaced out during your sending hours.';
        $('#sendingModalText').text(text);
        $('#sendingModal').modal('show');
    });

    $('#confirmSending').on('click', function() {
        $('#sendingModal').modal('hide');
        $('#sendingSwitch').prop('checked', true);
        setSending(true);
    });

    // ==================== activity ====================

    function renderActivity() {
        var items = state.activity || [];
        if (!items.length) {
            $('#activityList').html('<div class="text-secondary small py-2">Nothing has happened yet.</div>');
            return;
        }

        var looks = {
            email1: { icon: 'bx-paper-plane', bg: 'bg-primary', text: 'First email sent to ' },
            followup: { icon: 'bx-reply', bg: 'bg-info', text: 'Follow-up sent to ' },
            reply: { icon: 'bx-conversation', bg: 'bg-success', text: '' }
        };

        $('#activityList').html(items.map(function(item) {
            var look = looks[item.type] || looks.email1;
            var line = item.type === 'reply'
                ? '<strong class="text-dark">' + esc(item.name) + '</strong> <span class="text-dark">replied</span>'
                : '<span class="text-dark">' + look.text + '</span><strong class="text-dark">' + esc(item.name) + '</strong>';
            return '<div class="activity-item">' +
                '<span class="activity-icon ' + look.bg + ' text-white"><i class="bx ' + look.icon + '"></i></span>' +
                '<div class="flex-grow-1 text-truncate">' + line + '</div>' +
                '<small class="text-secondary text-nowrap">' + esc(item.when) + '</small>' +
            '</div>';
        }).join(''));
    }

    // ==================== spam check ====================

    function renderSeeds() {
        var seeds = state.setup.seeds || [];
        if (!seeds.length) {
            $('#seedList').html('<div class="text-secondary small mb-2">No test inbox yet. Add your personal Gmail (not your sending address).</div>');
            return;
        }

        $('#seedList').html(seeds.map(function(seed) {
            return '<div class="seed-row">' +
                '<i class="bx bx-envelope text-primary"></i>' +
                '<span class="seed-email text-dark" title="' + esc(seed.email) + '">' + esc(seed.email) + '</span>' +
                '<small class="text-secondary d-none d-sm-inline">' + esc(seed.host) + '</small>' +
                '<button type="button" class="btn btn-link btn-sm text-danger p-0 js-remove-seed" data-email="' + esc(seed.email) + '">Remove</button>' +
            '</div>';
        }).join(''));
    }

    function renderSpamResult(test) {
        if (!test) {
            $('#spamResults').html('');
            return;
        }

        var looks = {
            waiting: '<span class="badge bg-light text-dark"><i class="bx bx-loader-alt bx-spin me-1"></i>Looking&hellip;</span>',
            inbox: '<span class="badge bg-success">Inbox</span>',
            spam: '<span class="badge bg-danger">Spam</span>',
            missing: '<span class="badge bg-warning text-dark">Didn\'t arrive</span>',
            error: '<span class="badge bg-secondary">Couldn\'t check</span>'
        };

        var summary = test.status === 'checking'
            ? '<span class="text-dark">Checking where it landed&hellip;</span>'
            : (test.total > 0 && test.inbox === test.total
                ? '<span class="text-success fw-semibold">All in the inbox.</span>'
                : '<span class="text-dark fw-semibold">' + test.inbox + ' of ' + test.total + ' in the inbox.</span>');

        var rows = (test.results || []).map(function(row) {
            return '<div class="d-flex align-items-center gap-2 py-1">' +
                '<span class="text-dark small text-truncate flex-grow-1">' + esc(row.email) + '</span>' +
                (looks[row.result] || looks.error) +
            '</div>' +
            (row.detail ? '<div class="small text-secondary mb-1">' + esc(row.detail) + '</div>' : '');
        }).join('');

        $('#spamResults').html(
            '<div class="border rounded p-2">' +
                '<div class="small mb-1">' + summary + ' <span class="text-secondary">(' + esc(test.sentAt || '') + ')</span></div>' +
                rows +
                (test.status !== 'checking' && test.inbox < test.total
                    ? '<div class="small text-secondary mt-1">Spam? Check that the subject and links look normal, cut images and long signatures, and try again.</div>'
                    : '') +
            '</div>'
        );

        clearTimeout(spamTimer);
        spamTimer = null;
        if (test.status === 'checking') {
            spamTimer = setTimeout(function() { pollSpam(test.id); }, 8000);
        }
    }

    function pollSpam(id) {
        $.get(URLS.spamStatus, { id: id }).done(function(res) {
            if (res.success) { renderSpamResult(res.data); }
        }).fail(function(xhr) {
            toastr.error(errorText(xhr, 'Could not check the test inboxes.'));
        });
    }

    function saveSeeds(seeds, done) {
        $.ajax({ url: URLS.seedsSave, type: 'POST', data: { seeds: seeds } })
            .done(function(res) {
                toastr.success(res.message || 'Saved.');
                if (done) { done(); }
                loadData();
            })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not save the test inboxes.')); });
    }

    function seedsWithout(email) {
        return ((state && state.setup.seeds) || []).filter(function(seed) { return seed.email !== email; })
            .map(function(seed) { return { email: seed.email, host: seed.host, port: seed.port }; });
    }

    $('#btnAddSeed').on('click', function() {
        if (state && state.setup.seeds.length >= 3) {
            toastr.info('Up to 3 test inboxes.');
            return;
        }
        $('#seedEmail').val('');
        $('#seedPassword').val('');
        $('#seedHost').val('imap.gmail.com');
        $('#seedPort').val('993');
        $('#seedModal').modal('show');
    });

    $('#btnSaveSeed').on('click', function() {
        var email = $.trim($('#seedEmail').val()).toLowerCase();
        if (!email || !$.trim($('#seedPassword').val())) {
            toastr.error('Add the email address and its app password.');
            return;
        }
        if (state && state.setup.fromEmail && email === state.setup.fromEmail.toLowerCase()) {
            toastr.error('Use a different inbox than your sending address.');
            return;
        }

        var seeds = seedsWithout(email);
        seeds.push({ email: email, password: $('#seedPassword').val(), host: $('#seedHost').val(), port: $('#seedPort').val() });
        saveSeeds(seeds, function() { $('#seedModal').modal('hide'); });
    });

    $(document).on('click', '.js-remove-seed', function() {
        seedToRemove = $(this).data('email');
        $('#removeSeedEmail').text(seedToRemove);
        $('#removeSeedModal').modal('show');
    });

    $('#confirmRemoveSeed').on('click', function() {
        if (!seedToRemove) {
            return;
        }
        var email = seedToRemove;
        seedToRemove = null;
        saveSeeds(seedsWithout(email), function() { $('#removeSeedModal').modal('hide'); });
    });

    $('#btnSpamCheck').on('click', function() {
        var $btn = $(this);
        $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Sending');
        $.ajax({ url: URLS.spamStart, type: 'POST' })
            .done(function(res) {
                toastr.success(res.message);
                renderSpamResult(res.data);
            })
            .fail(function(xhr) { toastr.error(errorText(xhr, 'Could not run the spam check.')); })
            .always(function() { $btn.prop('disabled', false).html('<i class="bx bx-check-shield me-1"></i>Run spam check'); });
    });

    // ==================== polling ====================

    function loadData() {
        $.get(URLS.data).done(function(res) {
            if (!res.success) { return; }

            var firstPaint = state === null;
            state = res.data;

            var key = String(state.counts.requireVerified);
            if (key !== built) {
                built = key;
                buildChart();
                firstPaint = true;
            }

            updateChart(firstPaint);
            renderStatus();
            renderActivity();
            renderSeeds();

            if (state.lastTest && !spamTimer) {
                renderSpamResult(state.lastTest);
            }

            $('#updatedText').text('Updated ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }));
        }).fail(function(xhr) {
            $('#updatedText').text(errorText(xhr, 'Could not update. Retrying...'));
        });
    }

    function loadAll() {
        loadList();
        loadData();
    }

    // The flows tab polls only while it is the one showing; Reports loads its own numbers.
    function flowsShowing() {
        return $('#paneFlows').hasClass('active');
    }

    loadAll();
    setInterval(function() {
        if (!document.hidden && flowsShowing()) { loadAll(); }
    }, POLL_MS);
    $('#tabFlows').on('shown.bs.tab', loadAll);
});
</script>

@include('outreach::partials._flow-reports-js')
@include('outreach::partials._sender-health-js')
@include('outreach::partials._flow-emails')
<script>
    $('#flowRows').on('click', '[data-emails]', function () {
        LfEmails.open({ flowId: Number($(this).data('flow')), kind: String($(this).data('emails')) });
    });
</script>
@endsection
