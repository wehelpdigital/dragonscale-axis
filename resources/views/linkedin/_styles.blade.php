{{-- The LinkedIn pages' shared styles (in the manner of streamr/_styles, scoped under #li). $tables: the page has DataTables. --}}
@if (! empty($tables))
<link href="{{ URL::asset('build/libs/datatables.net-bs4/css/dataTables.bootstrap4.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ URL::asset('build/libs/datatables.net-responsive-bs4/css/responsive.bootstrap4.min.css') }}" rel="stylesheet" type="text/css" />
@endif
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    /* Scoped under #li (and .li-modal for the modals, which vendor-scripts moves to <body>).
       Colours come from Bootstrap's variables, so the admin's dark mode dresses it too. */
    #li .stat { border-radius: .9rem; padding: .9rem 1rem; background: var(--bs-tertiary-bg); height: 100%; display: flex; gap: .8rem; align-items: center; min-width: 0; }
    #li .stat > div { min-width: 0; }
    #li .stat i { font-size: 1.6rem; color: var(--bs-primary); flex: none; }
    #li .stat b { display: block; font-size: 1.25rem; line-height: 1.2; color: var(--bs-emphasis-color); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #li .stat span { font-size: .8rem; color: var(--bs-secondary-color); }
    #li .stat small { display: block; font-size: .72rem; color: var(--bs-secondary-color); }
    #li .filters .form-label { font-size: .75rem; margin-bottom: .2rem; color: var(--bs-secondary-color); }
    #li table.dataTable td, #li .table td { vertical-align: middle; }
    .li-sub, #li .sub { font-size: .76rem; color: var(--bs-secondary-color); }
    .li-mono, #li .mono { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .8rem; word-break: break-all; }
    #li .chips, .li-modal .chips { display: flex; flex-wrap: wrap; gap: .4rem; }
    #li .chip, .li-modal .chip { border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); color: var(--bs-body-color); border-radius: 999px;
        padding: .3rem .8rem; font-size: .85rem; font-weight: 500; display: inline-flex; align-items: center; gap: .4rem; cursor: pointer;
        transition: background .25s ease, color .25s ease, border-color .25s ease; }
    #li .chip:hover, .li-modal .chip:hover { border-color: var(--bs-primary); }
    #li .chip.is-on { background: var(--bs-primary); border-color: var(--bs-primary); color: #fff; }
    #li .chip .n { font-size: .72rem; padding: 0 .45rem; border-radius: 999px; background: var(--bs-secondary-bg); color: var(--bs-body-color); }
    #li .chip.is-on .n { background: rgb(255 255 255 / .25); color: #fff; }
    #li .chip.is-hot .n { background: var(--bs-danger); color: #fff; }
    .li-modal .chip.field { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .76rem; padding: .2rem .6rem; }
    #li .bar { display: flex; flex-wrap: wrap; gap: .75rem; align-items: center; margin-bottom: 1rem; }
    #li .bar .push { margin-left: auto; }
    #li .empty { text-align: center; color: var(--bs-secondary-color); padding: 2.5rem 1rem; border: 1px dashed var(--bs-border-color); border-radius: .75rem; }
    #li .empty i { font-size: 2.2rem; display: block; margin-bottom: .4rem; color: var(--bs-secondary-color); }
    #li .skel { height: 4rem; border-radius: .75rem; margin-bottom: .5rem;
        background: linear-gradient(90deg, var(--bs-secondary-bg) 0%, var(--bs-tertiary-bg) 50%, var(--bs-secondary-bg) 100%);
        background-size: 200% 100%; animation: liShim 1.2s linear infinite; }
    @keyframes liShim { to { background-position: -200% 0; } }
    #li .chart-box { min-height: 320px; }
    #li .card-title small { font-weight: 400; color: var(--bs-secondary-color); }
    /* Item cards (campaigns, posts, comments, rules) */
    #li .item { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: 1rem 1.1rem; margin-bottom: .75rem; background: var(--bs-body-bg); }
    #li .item:hover { border-color: rgb(var(--bs-primary-rgb) / .45); }
    #li .item h6 { margin: 0; font-size: .98rem; color: var(--bs-emphasis-color); }
    #li .item .meta { font-size: .78rem; color: var(--bs-secondary-color); }
    #li .item .actions { display: flex; flex-wrap: wrap; gap: .4rem; }
    #li .item .text { white-space: pre-wrap; word-break: break-word; color: var(--bs-body-color); font-size: .9rem; }
    #li .item .quote { white-space: pre-wrap; word-break: break-word; border-left: 3px solid var(--bs-border-color); padding: .2rem 0 .2rem .75rem; color: var(--bs-body-color); font-size: .9rem; }
    #li .item .reply { white-space: pre-wrap; word-break: break-word; background: var(--bs-tertiary-bg); border-radius: .6rem; padding: .55rem .75rem; font-size: .88rem; color: var(--bs-body-color); }
    /* Funnel bars */
    #li .funnel { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: .4rem; margin-top: .6rem; }
    #li .funnel div { background: var(--bs-tertiary-bg); border-radius: .5rem; padding: .35rem .5rem; text-align: center; min-width: 0; }
    #li .funnel b { display: block; font-size: 1rem; color: var(--bs-emphasis-color); }
    #li .funnel span { font-size: .68rem; color: var(--bs-secondary-color); text-transform: uppercase; letter-spacing: .03em; }
    /* Status strip at the top of the pages */
    #li .agent { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.25rem; padding: .85rem 1.1rem; border-radius: .9rem; background: var(--bs-tertiary-bg); margin-bottom: 1.25rem; }
    #li .agent .dot { width: .7rem; height: .7rem; border-radius: 50%; display: inline-block; background: var(--bs-secondary); flex: none; }
    #li .agent .dot.on { background: var(--bs-success); box-shadow: 0 0 0 .25rem rgb(var(--bs-success-rgb) / .18); }
    #li .agent .dot.warn { background: var(--bs-warning); }
    #li .agent .dot.bad { background: var(--bs-danger); }
    #li .agent b { color: var(--bs-emphasis-color); }
    #li .meter { height: .4rem; border-radius: 999px; background: var(--bs-secondary-bg); overflow: hidden; margin-top: .3rem; }
    #li .meter i { display: block; height: 100%; background: var(--bs-primary); border-radius: 999px; }
    #li .meter i.full { background: var(--bs-warning); }
    /* Activity feed */
    #li .feed { list-style: none; padding: 0; margin: 0; max-height: 28rem; overflow: auto; }
    #li .feed li { display: flex; gap: .7rem; padding: .55rem 0; border-bottom: 1px solid var(--bs-border-color-translucent); }
    #li .feed li:last-child { border-bottom: 0; }
    #li .feed i { font-size: 1.15rem; color: var(--bs-primary); margin-top: .1rem; }
    #li .feed .t { color: var(--bs-emphasis-color); font-size: .87rem; word-break: break-word; }
    /* Post composer */
    #li .composer textarea { min-height: 15rem; font-size: .95rem; line-height: 1.55; }
    #li .thumbs { display: flex; flex-wrap: wrap; gap: .5rem; }
    #li .thumb { position: relative; width: 5.5rem; height: 5.5rem; border-radius: .6rem; overflow: hidden; border: 1px solid var(--bs-border-color); background: var(--bs-tertiary-bg); }
    #li .thumb img { width: 100%; height: 100%; object-fit: cover; }
    #li .thumb button { position: absolute; top: .2rem; right: .2rem; width: 1.5rem; height: 1.5rem; border-radius: 50%; border: 0; background: rgb(0 0 0 / .6); color: #fff;
        display: grid; place-items: center; font-size: .9rem; line-height: 1; padding: 0; }
    #li .preview-card { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: 1rem; background: var(--bs-body-bg); }
    #li .preview-card .who { display: flex; gap: .6rem; align-items: center; margin-bottom: .6rem; }
    #li .preview-card .who .pic { width: 2.6rem; height: 2.6rem; border-radius: 50%; background: var(--bs-primary); color: #fff; display: grid; place-items: center; font-weight: 600; overflow: hidden; }
    #li .preview-card .who .pic img { width: 100%; height: 100%; object-fit: cover; }
    #li .preview-card .body { white-space: pre-wrap; word-break: break-word; font-size: .9rem; color: var(--bs-body-color); }
    #li .preview-card .body.clamped { max-height: 7.5rem; overflow: hidden; position: relative; }
    #li .preview-card .pics { display: grid; grid-template-columns: repeat(auto-fill, minmax(6rem, 1fr)); gap: .3rem; margin-top: .6rem; }
    #li .preview-card .pics img { width: 100%; aspect-ratio: 1; object-fit: cover; border-radius: .4rem; }
    /* Key box */
    #li .keybox { display: flex; gap: .5rem; align-items: center; background: var(--bs-tertiary-bg); border-radius: .6rem; padding: .6rem .8rem; }
    #li .keybox code { flex: 1 1 auto; word-break: break-all; color: var(--bs-emphasis-color); font-size: .85rem; }
    #li .steps { counter-reset: s; list-style: none; padding: 0; margin: 0; }
    #li .steps li { counter-increment: s; position: relative; padding: 0 0 .7rem 2.1rem; color: var(--bs-body-color); }
    #li .steps li::before { content: counter(s); position: absolute; left: 0; top: 0; width: 1.5rem; height: 1.5rem; border-radius: 50%; background: var(--bs-primary); color: #fff;
        font-size: .78rem; font-weight: 600; display: grid; place-items: center; }
    .li-modal .counter { font-size: .75rem; color: var(--bs-secondary-color); }
    .li-modal .counter.over { color: var(--bs-danger-text-emphasis); font-weight: 600; }
    .li-modal .sample { white-space: pre-wrap; word-break: break-word; background: var(--bs-tertiary-bg); border-radius: .6rem; padding: .6rem .8rem; font-size: .88rem; color: var(--bs-body-color); margin-bottom: .4rem; }
    .li-modal .form-text, #li .form-text { color: var(--bs-secondary-color); }
    .li-modal .sec { margin-top: 1.1rem; }
    .li-modal .sec h6 { font-size: .74rem; text-transform: uppercase; letter-spacing: .06em; color: var(--bs-secondary-color); margin-bottom: .5rem; }
    .li-modal .timeline { display: grid; gap: .45rem; border-left: 2px solid var(--bs-border-color); padding-left: .9rem; }
    .li-modal .timeline div span { display: block; font-size: .74rem; color: var(--bs-secondary-color); }
    .li-modal .pre { white-space: pre-wrap; word-break: break-word; background: var(--bs-tertiary-bg); border-radius: .5rem; padding: .6rem .75rem; font-size: .85rem; color: var(--bs-body-color); }
    @media (max-width: 767.98px) {
        #li .funnel { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        #li .bar .push { margin-left: 0; }
    }
    @media (prefers-reduced-motion: reduce) {
        #li .chip, .li-modal .chip { transition: none; }
        #li .skel { animation: none; }
    }
</style>
@include('aniSensoAdmin.partials.dark')
