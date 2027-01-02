{{-- Veterinary Dentistry > ClassMarker: the look shared by its pages (vdcm- classes), and toastr's. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .vdcm .vdcm-tile { border: 1px solid #e9ebf0; border-radius: .5rem; padding: .75rem 1rem; height: 100%; background: #fff; }
    .vdcm .vdcm-tile .n { font-size: 1.5rem; font-weight: 600; line-height: 1.2; color: #343a40; }
    .vdcm .vdcm-tile .l { font-size: .8rem; color: #6c757d; }
    .vdcm .vdcm-tile.is-warn { border-color: #f1b44c; background: #fffaf0; }
    .vdcm .vdcm-nums { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .vdcm .vdcm-flags { list-style: none; padding: 0; margin: 0; font-size: .8rem; }
    .vdcm .vdcm-flags li { display: flex; gap: .35rem; align-items: flex-start; line-height: 1.35; margin-bottom: .15rem; }
    .vdcm .vdcm-flags li i { margin-top: .1rem; }
    .vdcm tr.is-out td { opacity: .55; }
    .vdcm tr.is-danger td:first-child { box-shadow: inset 3px 0 0 #f46a6a; }
    .vdcm tr.is-warning td:first-child { box-shadow: inset 3px 0 0 #f1b44c; }
    .vdcm .vdcm-cell { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .8rem; white-space: nowrap; }
    .vdcm .vdcm-file { background: #f8f9fa; border-radius: .4rem; padding: .6rem .8rem; font-size: .85rem; }
    .vdcm .table > :not(caption) > * > * { vertical-align: middle; }
    .vdcm .vdcm-actions { white-space: nowrap; }
    .vdcm .vdcm-empty { text-align: center; padding: 2rem 1rem; }
    .vdcm .vdcm-empty i { font-size: 2.5rem; }
</style>
