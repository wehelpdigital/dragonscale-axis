{{-- The CRM's look (scoped under #crm). --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    #crm .crm-tile { border: 1px solid var(--bs-border-color); border-radius: .85rem; padding: .85rem 1rem; height: 100%; display: flex; gap: .8rem; align-items: center;
        background: var(--bs-body-bg); cursor: pointer; transition: border-color .15s ease, box-shadow .15s ease; text-align: left; width: 100%; }
    #crm .crm-tile:hover, #crm .crm-tile:focus-visible { border-color: var(--bs-primary); box-shadow: 0 4px 14px rgb(0 0 0 / .06); outline: none; }
    #crm .crm-tile i { font-size: 1.6rem; color: var(--bs-primary); }
    #crm .crm-tile b { display: block; font-size: 1.25rem; line-height: 1.2; color: var(--bs-emphasis-color); }
    #crm .crm-tile span { font-size: .8rem; color: var(--bs-secondary-color); }
    #crm .crm-pill { border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); border-radius: 2rem; padding: .3rem .75rem; font-size: .82rem; color: var(--bs-body-color);
        display: inline-flex; align-items: center; gap: .35rem; margin: 0 .3rem .4rem 0; cursor: pointer; }
    #crm .crm-pill.on { background: #343a40; border-color: #343a40; color: #fff; }
    #crm .crm-pill .n { font-size: .72rem; opacity: .75; }
    #crm .crm-dot { display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; flex: 0 0 auto; }
    #crm .crm-chip { display: inline-flex; align-items: center; gap: .3rem; border-radius: 1rem; padding: .1rem .55rem; font-size: .74rem; margin: 0 .25rem .25rem 0;
        background: var(--bs-tertiary-bg); color: var(--bs-body-color); border: 1px solid var(--bs-border-color); white-space: nowrap; }
    #crm .crm-chip button { border: 0; background: none; padding: 0; line-height: 1; color: var(--bs-secondary-color); }
    #crm .crm-chip button:hover { color: var(--bs-danger); }
    #crm .crm-table td, #crm .crm-table th { vertical-align: middle; }
    #crm .crm-table tr.ticked td { background: #eef2ff; }
    #crm .crm-table .crm-name { font-weight: 600; color: var(--bs-emphasis-color); }
    #crm .crm-table .crm-sub { font-size: .78rem; color: var(--bs-secondary-color); }
    #crm .crm-bulk { position: sticky; top: 70px; z-index: 5; background: #343a40; color: #fff; border-radius: .7rem; padding: .55rem .8rem; display: none;
        align-items: center; gap: .5rem; flex-wrap: wrap; margin-bottom: .75rem; box-shadow: 0 6px 18px rgb(0 0 0 / .15); }
    #crm .crm-bulk.show { display: flex; }
    #crm .crm-bulk .btn { --bs-btn-padding-y: .25rem; --bs-btn-font-size: .8rem; }
    #crm .crm-bulk a { color: #ffd166; }
    #crm .crm-filters { border: 1px dashed var(--bs-border-color); border-radius: .8rem; padding: 1rem; margin-bottom: 1rem; background: var(--bs-tertiary-bg); }
    #crm .crm-filters .form-label { font-size: .8rem; margin-bottom: .2rem; color: var(--bs-body-color); }
    #crm .crm-check-list { max-height: 11rem; overflow: auto; }
    #crm .crm-kv { display: grid; grid-template-columns: max-content 1fr; gap: .25rem .9rem; font-size: .86rem; margin: 0; }
    #crm .crm-kv dt { color: var(--bs-secondary-color); font-weight: 400; }
    #crm .crm-kv dd { margin: 0; color: var(--bs-emphasis-color); overflow-wrap: anywhere; }
    #crm .crm-side h5 { font-size: .95rem; display: flex; align-items: center; gap: .4rem; margin-bottom: .7rem; color: var(--bs-emphasis-color); }
    #crm .crm-side h5 i { color: var(--bs-primary); font-size: 1.15rem; }
    #crm .crm-event { display: flex; gap: .7rem; padding: .6rem 0; border-bottom: 1px solid var(--bs-border-color-translucent); }
    #crm .crm-event:last-child { border-bottom: 0; }
    #crm .crm-event .ico { width: 2rem; height: 2rem; border-radius: 50%; background: var(--bs-tertiary-bg); display: flex; align-items: center; justify-content: center; flex: 0 0 auto; }
    #crm .crm-event .ico i { font-size: 1.05rem; color: var(--bs-primary); }
    #crm .crm-event .body { white-space: pre-wrap; font-size: .85rem; color: var(--bs-body-color); margin-top: .2rem; overflow-wrap: anywhere; }
    #crm .crm-mail { border: 1px solid var(--bs-border-color); border-radius: .6rem; padding: .7rem .9rem; margin-bottom: .6rem; background: var(--bs-body-bg); }
    #crm .crm-mail.in { border-color: #a7f3d0; background: #f0fdf4; }
    #crm .crm-mail.bounce { border-color: #fecaca; background: #fef2f2; }
    #crm .crm-mail .txt { white-space: pre-wrap; font-size: .85rem; display: none; margin-top: .5rem; color: var(--bs-body-color); overflow-wrap: anywhere; }
    #crm .crm-mail.open .txt { display: block; }
    #crm .crm-empty { text-align: center; padding: 2rem 1rem; }
    #crm .crm-empty i { font-size: 2.4rem; color: var(--bs-secondary-color); }
    .crm-modal .form-label { font-size: .85rem; color: var(--bs-body-color); }
    .crm-modal .crm-tokens .btn { --bs-btn-padding-y: .1rem; --bs-btn-padding-x: .45rem; --bs-btn-font-size: .74rem; margin: 0 .2rem .25rem 0; }
    .crm-modal .crm-map td, .crm-modal .crm-map th { font-size: .82rem; vertical-align: middle; }
    .crm-modal .crm-map .sample { color: var(--bs-secondary-color); max-width: 16rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    @media (max-width: 767.98px) { #crm .crm-bulk { top: 60px; } }
</style>
