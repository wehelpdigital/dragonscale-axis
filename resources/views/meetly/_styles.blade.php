{{-- The Meetly pages' shared styles (a copy of streamr/_styles, scoped under #ml). $tables: the page has DataTables. --}}
@if (! empty($tables))
<link href="{{ URL::asset('build/libs/datatables.net-bs4/css/dataTables.bootstrap4.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ URL::asset('build/libs/datatables.net-responsive-bs4/css/responsive.bootstrap4.min.css') }}" rel="stylesheet" type="text/css" />
@endif
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    /* Scoped under #ml. Colours come from Bootstrap's variables, so the admin's dark mode dresses it too. */
    #ml .stat { border-radius: .9rem; padding: .9rem 1rem; background: var(--bs-tertiary-bg); height: 100%; display: flex; gap: .8rem; align-items: center; }
    #ml .stat i { font-size: 1.6rem; color: var(--bs-primary); }
    #ml .stat b { display: block; font-size: 1.3rem; line-height: 1.2; color: var(--bs-emphasis-color); word-break: break-word; }
    #ml .stat span { font-size: .8rem; color: var(--bs-secondary-color); }
    #ml .stat a { color: inherit; }
    #ml .stat.is-hot { background: var(--bs-warning-bg-subtle); }
    #ml .stat.is-hot i { color: var(--bs-warning-text-emphasis); }
    #ml .filters .form-label { font-size: .75rem; margin-bottom: .2rem; color: var(--bs-secondary-color); }
    #ml table.dataTable td, #ml .table td { vertical-align: middle; }
    #ml .sub { font-size: .76rem; color: var(--bs-secondary-color); }
    #ml .mono { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .8rem; }
    #ml .chips { display: flex; flex-wrap: wrap; gap: .4rem; }
    #ml .chip { border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); color: var(--bs-body-color); border-radius: 999px;
        padding: .3rem .8rem; font-size: .85rem; font-weight: 500; display: inline-flex; align-items: center; gap: .4rem; text-decoration: none;
        transition: background .25s ease, color .25s ease, border-color .25s ease; }
    #ml .chip:hover { border-color: var(--bs-primary); }
    #ml .chip.is-on { background: var(--bs-primary); border-color: var(--bs-primary); color: #fff; }
    #ml .chip .n { font-size: .72rem; padding: 0 .45rem; border-radius: 999px; background: var(--bs-secondary-bg); color: var(--bs-body-color); }
    #ml .chip.is-on .n { background: rgb(255 255 255 / .25); color: #fff; }
    #ml .chip.is-hot .n { background: var(--bs-danger); color: #fff; }
    #ml .empty { text-align: center; color: var(--bs-secondary-color); padding: 2.5rem 1rem; border: 1px dashed var(--bs-border-color); border-radius: .75rem; }
    #ml .skel { height: 3.6rem; border-radius: .75rem; margin-bottom: .5rem;
        background: linear-gradient(90deg, var(--bs-secondary-bg) 0%, var(--bs-tertiary-bg) 50%, var(--bs-secondary-bg) 100%);
        background-size: 200% 100%; animation: mlShim 1.2s linear infinite; }
    @keyframes mlShim { to { background-position: -200% 0; } }
    #ml .facts { display: grid; grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr)); gap: .6rem 1rem; }
    #ml .facts div { min-width: 0; }
    #ml .facts span { display: block; font-size: .74rem; color: var(--bs-secondary-color); }
    #ml .facts b { font-weight: 600; word-break: break-word; color: var(--bs-emphasis-color); }
    #ml .sec-title { font-size: .74rem; text-transform: uppercase; letter-spacing: .06em; color: var(--bs-secondary-color); margin-bottom: .6rem; font-weight: 600; }
    #ml .proof img { max-width: 100%; max-height: 34rem; border-radius: .6rem; border: 1px solid var(--bs-border-color); cursor: zoom-in; display: block; }
    #ml .verdict { display: block; padding: .6rem .8rem; border-radius: .6rem; }
    #ml .verdict.pass { background: var(--bs-success-bg-subtle); color: var(--bs-success-text-emphasis); }
    #ml .verdict.fail { background: var(--bs-danger-bg-subtle); color: var(--bs-danger-text-emphasis); }
    #ml .verdict.unsure, #ml .verdict.error, #ml .verdict.running { background: var(--bs-warning-bg-subtle); color: var(--bs-warning-text-emphasis); }
    #ml .verdict.skipped { background: var(--bs-secondary-bg); color: var(--bs-body-color); }
    #ml .checks { margin-top: .6rem; display: grid; gap: .45rem; }
    #ml .check { display: flex; gap: .55rem; align-items: flex-start; }
    #ml .check i { flex: none; width: 1.35rem; height: 1.35rem; border-radius: 999px; display: grid; place-items: center; font-style: normal; font-size: .75rem; font-weight: 700; margin-top: .1rem; }
    #ml .check i.y { background: var(--bs-success-bg-subtle); color: var(--bs-success-text-emphasis); }
    #ml .check i.n { background: var(--bs-danger-bg-subtle); color: var(--bs-danger-text-emphasis); }
    #ml .check i.q { background: var(--bs-warning-bg-subtle); color: var(--bs-warning-text-emphasis); }
    #ml .check small { display: block; color: var(--bs-secondary-color); }
    #ml .meter { height: .5rem; border-radius: 999px; background: var(--bs-secondary-bg); overflow: hidden; }
    #ml .meter > div { height: 100%; background: var(--bs-primary); border-radius: 999px; transition: width .4s ease; }
    #ml .meter > div.is-over { background: var(--bs-danger); }
    #ml pre.notes { white-space: pre-wrap; word-break: break-word; font-size: .85rem; background: var(--bs-tertiary-bg); color: var(--bs-body-color);
        border-radius: .5rem; padding: .7rem .85rem; margin: 0; max-height: 26rem; overflow: auto; font-family: inherit; }
    #ml .qr-preview { width: 8rem; aspect-ratio: 1; border-radius: .6rem; border: 1px solid var(--bs-border-color); object-fit: contain; background: #fff; padding: .25rem; }
    #ml .plan-table input.form-control { min-width: 5.5rem; }
    #ml .plan-table th { font-size: .75rem; white-space: nowrap; }
    #ml tr.is-review td { background: var(--bs-warning-bg-subtle); }
    .ml-zoom { position: fixed; inset: 0; z-index: 1090; background: rgb(0 0 0 / .85); display: grid; place-items: center; padding: 1rem; opacity: 0;
        pointer-events: none; transition: opacity .25s ease; cursor: zoom-out; }
    .ml-zoom.is-on { opacity: 1; pointer-events: auto; }
    .ml-zoom img { max-width: 100%; max-height: 100%; border-radius: .5rem; }
    @media (prefers-reduced-motion: reduce) {
        #ml .chip, .ml-zoom, #ml .meter > div { transition: none; }
        #ml .skel { animation: none; }
    }
</style>
@include('aniSensoAdmin.partials.dark')
<style>
    [data-bs-theme="dark"] #ml .qr-preview { background: #fff; }
</style>
