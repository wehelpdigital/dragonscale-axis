{{-- Email flows' shared styles (scoped under #mf; .mf-modal for the modals). --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    #mf .stat { border-radius: .9rem; padding: .9rem 1rem; background: var(--bs-tertiary-bg); height: 100%; display: flex; gap: .8rem; align-items: center; }
    #mf .stat i { font-size: 1.6rem; color: var(--bs-primary); }
    #mf .stat b { display: block; font-size: 1.2rem; line-height: 1.2; color: var(--bs-emphasis-color); }
    #mf .stat span { font-size: .8rem; color: var(--bs-secondary-color); }
    #mf .flow-card { border: 1px solid var(--bs-border-color); border-radius: .8rem; padding: 1rem 1.1rem; height: 100%; display: flex; flex-direction: column; gap: .4rem;
        transition: box-shadow .2s ease, border-color .2s ease; }
    #mf .flow-card:hover { border-color: var(--bs-primary); box-shadow: 0 4px 16px rgb(0 0 0 / .06); }
    #mf .flow-card .nums { display: flex; flex-wrap: wrap; gap: .35rem .9rem; font-size: .82rem; color: var(--bs-secondary-color); }
    #mf .flow-card .nums b { color: var(--bs-emphasis-color); }
    #mf .tpl { border: 1px dashed var(--bs-border-color); border-radius: .8rem; padding: .9rem 1rem; height: 100%; cursor: pointer; transition: border-color .2s ease, background .2s ease; }
    #mf .tpl:hover, #mf .tpl:focus { border-color: var(--bs-primary); background: var(--bs-tertiary-bg); outline: none; }
    #mf .empty, .mf-modal .empty { text-align: center; padding: 2rem 1rem; }
    #mf .empty i, .mf-modal .empty i { font-size: 2.4rem; color: var(--bs-secondary-color); }
    #mf table td { vertical-align: middle; }
    .mf-modal .trail div { border-left: 2px solid var(--bs-border-color); padding: 0 0 .6rem .8rem; position: relative; }
    .mf-modal .trail div span { display: block; font-size: .74rem; color: var(--bs-secondary-color); }
    .mf-modal iframe.mail { width: 100%; height: 60vh; border: 1px solid var(--bs-border-color); border-radius: .5rem; background: #fff; }
    #mf .mf-builder .card-body { padding: 12px; }
</style>
