{{-- The look shared by Veterinary Dentistry's own pages (vd- classes), and toastr's. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .vd .vd-tile { border: 1px solid #e9ebf0; border-radius: .6rem; padding: 1rem 1.1rem; height: 100%; background: #fff; display: flex; flex-direction: column; }
    .vd .vd-tile h5 { font-size: 1rem; margin: 0 0 .35rem; color: #343a40; display: flex; align-items: center; gap: .5rem; }
    .vd .vd-tile h5 i { font-size: 1.35rem; color: #0f766e; }
    .vd .vd-tile p { color: #495057; font-size: .875rem; margin-bottom: .75rem; }
    .vd .vd-tile .vd-go { margin-top: auto; }
    .vd .vd-num { font-size: 1.6rem; font-weight: 600; line-height: 1.15; color: #343a40; font-variant-numeric: tabular-nums; }
    .vd .vd-label { font-size: .78rem; color: #6c757d; }
    .vd .vd-hero { background: linear-gradient(120deg, #0f766e, #115e59); color: #fff; border-radius: .75rem; padding: 1.25rem 1.5rem; margin-bottom: 1.25rem; }
    .vd .vd-hero h4 { color: #fff; margin: 0 0 .25rem; }
    .vd .vd-hero p { color: rgba(255, 255, 255, .88); margin: 0; }
    .vd .vd-code { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .78rem; word-break: break-all; background: #f8f9fa; border: 1px solid #e9ebf0; border-radius: .4rem; padding: .6rem .75rem; }
    .vd .vd-steps { counter-reset: vdstep; list-style: none; padding: 0; margin: 0; }
    .vd .vd-steps li { counter-increment: vdstep; position: relative; padding-left: 2rem; margin-bottom: .55rem; color: #343a40; }
    .vd .vd-steps li::before { content: counter(vdstep); position: absolute; left: 0; top: .05rem; width: 1.4rem; height: 1.4rem; border-radius: 50%; background: #ccfbf1; color: #115e59; font-size: .75rem; font-weight: 600; display: flex; align-items: center; justify-content: center; }
    .vd .vd-empty { text-align: center; padding: 2rem 1rem; }
    .vd .vd-empty i { font-size: 2.5rem; }
    .vd .table > :not(caption) > * > * { vertical-align: middle; }
</style>
