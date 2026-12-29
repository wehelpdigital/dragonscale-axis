{{-- Sales & Orders' and Settings' shared styles, scoped under #so. Colours come from Bootstrap's variables, so the admin's dark mode dresses them too. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    #so .stat { border-radius: .9rem; padding: .9rem 1rem; background: var(--bs-tertiary-bg); height: 100%; display: flex; gap: .8rem; align-items: center; color: inherit; text-decoration: none; }
    #so a.stat { transition: box-shadow .2s ease; }
    #so a.stat:hover { box-shadow: 0 0 0 1px var(--bs-primary) inset; }
    #so .stat i { font-size: 1.6rem; color: var(--bs-primary); }
    #so .stat b { display: block; font-size: 1.3rem; line-height: 1.2; color: var(--bs-emphasis-color); word-break: break-word; }
    #so .stat span { font-size: .8rem; color: var(--bs-secondary-color); }
    #so .stat.is-hot { background: var(--bs-warning-bg-subtle); }
    #so .stat.is-hot i { color: var(--bs-warning-text-emphasis); }
    #so .filters .form-label { font-size: .75rem; margin-bottom: .2rem; color: var(--bs-secondary-color); }
    #so .table td { vertical-align: middle; }
    #so .sub { font-size: .76rem; color: var(--bs-secondary-color); }
    #so .mono { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .8rem; }
    #so .chips { display: flex; flex-wrap: wrap; gap: .4rem; }
    #so .chip { border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); color: var(--bs-body-color); border-radius: 999px;
        padding: .3rem .8rem; font-size: .85rem; font-weight: 500; display: inline-flex; align-items: center; gap: .4rem; text-decoration: none;
        transition: background .25s ease, color .25s ease, border-color .25s ease; }
    #so .chip:hover { border-color: var(--bs-primary); }
    #so .chip.is-on { background: var(--bs-primary); border-color: var(--bs-primary); color: #fff; }
    #so .chip .n { font-size: .72rem; padding: 0 .45rem; border-radius: 999px; background: var(--bs-secondary-bg); color: var(--bs-body-color); }
    #so .chip.is-on .n { background: rgb(255 255 255 / .25); color: #fff; }
    #so .chip.is-hot .n { background: var(--bs-danger); color: #fff; }
    #so .chip.is-aside { border-style: dashed; }
    #so .chip.is-aside.is-on { border-style: solid; background: var(--bs-dark); border-color: var(--bs-dark); }
    #so .so-tick { width: 2.25rem; }
    #so .so-bulk { position: sticky; top: 70px; z-index: 3; display: flex; flex-wrap: wrap; align-items: center; gap: .5rem;
        padding: .5rem .75rem; margin-bottom: .5rem; border-radius: .5rem; background: var(--bs-primary-bg-subtle); border: 1px solid var(--bs-primary-border-subtle); }
    #so .empty { text-align: center; color: var(--bs-secondary-color); padding: 2.5rem 1rem; border: 1px dashed var(--bs-border-color); border-radius: .75rem; }
    #so .empty i { font-size: 2.2rem; display: block; margin-bottom: .4rem; }
    #so .facts { display: grid; grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr)); gap: .6rem 1rem; }
    #so .facts div { min-width: 0; }
    #so .facts span { display: block; font-size: .74rem; color: var(--bs-secondary-color); }
    #so .facts b { font-weight: 600; word-break: break-word; color: var(--bs-emphasis-color); }
    #so .sec-title { font-size: .74rem; text-transform: uppercase; letter-spacing: .06em; color: var(--bs-secondary-color); margin-bottom: .6rem; font-weight: 600; }
    #so .proof img { max-width: 100%; max-height: 34rem; border-radius: .6rem; border: 1px solid var(--bs-border-color); cursor: zoom-in; display: block; }
    #so .verdict { display: block; padding: .6rem .8rem; border-radius: .6rem; }
    #so .verdict.pass { background: var(--bs-success-bg-subtle); color: var(--bs-success-text-emphasis); }
    #so .verdict.fail { background: var(--bs-danger-bg-subtle); color: var(--bs-danger-text-emphasis); }
    #so .verdict.unsure, #so .verdict.error, #so .verdict.running { background: var(--bs-warning-bg-subtle); color: var(--bs-warning-text-emphasis); }
    #so .verdict.skipped { background: var(--bs-secondary-bg); color: var(--bs-body-color); }
    #so .checks { margin-top: .6rem; display: grid; gap: .45rem; }
    #so .check { display: flex; gap: .55rem; align-items: flex-start; }
    #so .check i { flex: none; width: 1.35rem; height: 1.35rem; border-radius: 999px; display: grid; place-items: center; font-style: normal; font-size: .75rem; font-weight: 700; margin-top: .1rem; }
    #so .check i.y { background: var(--bs-success-bg-subtle); color: var(--bs-success-text-emphasis); }
    #so .check i.n { background: var(--bs-danger-bg-subtle); color: var(--bs-danger-text-emphasis); }
    #so .check i.q { background: var(--bs-warning-bg-subtle); color: var(--bs-warning-text-emphasis); }
    #so .check small { display: block; color: var(--bs-secondary-color); }
    #so .qr-preview { width: 5.5rem; aspect-ratio: 1; border-radius: .6rem; border: 1px solid var(--bs-border-color); object-fit: contain; background: #fff; padding: .2rem; flex: none; }
    #so .qr-none { width: 5.5rem; aspect-ratio: 1; border-radius: .6rem; border: 1px dashed var(--bs-border-color); display: grid; place-items: center; color: var(--bs-secondary-color); flex: none; font-size: .72rem; text-align: center; padding: .3rem; }
    #so .acct { display: flex; gap: .9rem; align-items: center; padding: .8rem 0; border-top: 1px solid var(--bs-border-color); }
    #so .acct:first-child { border-top: 0; padding-top: 0; }
    #so .acct.is-off { opacity: .62; }
    #so .acct .who { min-width: 0; flex: 1; }
    #so .acct .who b { color: var(--bs-emphasis-color); }
    #so .acct .tools { display: flex; align-items: center; gap: .35rem; flex-wrap: wrap; justify-content: flex-end; }
    #so .acct .tools form { margin: 0; }
    #so .biz { display: inline-flex; align-items: center; gap: .4rem; font-weight: 600; color: var(--bs-emphasis-color); white-space: nowrap; }
    #so .biz .dot { width: .6rem; height: .6rem; border-radius: 999px; flex: none; }
    #so tr.is-review td { background: var(--bs-warning-bg-subtle); }
    #so .so-tabs .nav-link { font-weight: 500; }
    #so .more-filters { border-top: 1px dashed var(--bs-border-color); padding-top: .75rem; margin-top: .25rem; }
    #so .pick { display: flex; flex-wrap: wrap; gap: .25rem .9rem; }
    #so .pick .form-check { margin: 0; }
    #so .state-line { font-size: .78rem; color: var(--bs-secondary-color); }
    .so-zoom { position: fixed; inset: 0; z-index: 1090; background: rgb(0 0 0 / .85); display: grid; place-items: center; padding: 1rem; opacity: 0;
        pointer-events: none; transition: opacity .25s ease; cursor: zoom-out; }
    .so-zoom.is-on { opacity: 1; pointer-events: auto; }
    .so-zoom img { max-width: 100%; max-height: 100%; border-radius: .5rem; }
    @media (max-width: 575.98px) {
        #so .acct { flex-wrap: wrap; }
        #so .acct .tools { width: 100%; justify-content: flex-start; }
    }
    @media (prefers-reduced-motion: reduce) {
        #so .chip, .so-zoom, #so a.stat { transition: none; }
    }
</style>
@include('aniSensoAdmin.partials.dark')
<style>
    [data-bs-theme="dark"] #so .qr-preview { background: #fff; }
</style>
