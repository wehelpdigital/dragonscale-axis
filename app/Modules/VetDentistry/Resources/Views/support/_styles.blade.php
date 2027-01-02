{{-- Email support's look (vds- classes), on top of Veterinary Dentistry's shared one. --}}
@include('vd::partials._css')
<style>
    .vds .nav-tabs .nav-link { color: #495057; }
    .vds .nav-tabs .nav-link.active { color: #0f766e; font-weight: 600; }
    .vds .vds-pills .btn { margin: 0 .25rem .35rem 0; }
    .vds .vds-pills .btn .badge { margin-left: .3rem; }
    .vds .vds-row { cursor: pointer; }
    .vds .vds-row:hover { background: #f8fafc; }
    .vds .vds-row.vds-unread td { background: #f0fdfa; }
    .vds .vds-row.vds-unread .vds-subj { font-weight: 600; }
    .vds .vds-dot { display: inline-block; width: .55rem; height: .55rem; border-radius: 50%; background: #0d9488; }
    .vds .vds-preview { color: #6c757d; font-size: .8rem; max-width: 38rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .vds .vds-num { font-family: SFMono-Regular, Menlo, Consolas, monospace; font-size: .78rem; }
    .vds .vds-msg { border: 1px solid #e9ebf0; border-radius: .6rem; padding: .8rem 1rem; margin-bottom: .75rem; background: #fff; }
    .vds .vds-msg.vds-out { background: #f0fdfa; border-color: #ccfbf1; margin-left: 2rem; }
    .vds .vds-msg.vds-note { background: #fffbeb; border-color: #fde68a; }
    .vds .vds-msg-head { display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: baseline; margin-bottom: .45rem; font-size: .82rem; }
    .vds .vds-msg-body { color: #212529; font-size: .9rem; overflow-wrap: anywhere; }
    .vds .vds-msg-body img { max-width: 100%; height: auto; }
    .vds .vds-msg-body blockquote { border-left: 3px solid #dee2e6; padding-left: .75rem; color: #495057; }
    .vds .vds-msg-body table { max-width: 100%; }
    .vds .vds-pre { white-space: pre-wrap; }
    .vds .vds-quoted { display: none; }
    .vds .vds-quoted.show { display: block; }
    .vds .vds-side .card-body { padding: 1rem; }
    .vds .vds-side h5 { font-size: .95rem; display: flex; align-items: center; gap: .4rem; margin-bottom: .6rem; }
    .vds .vds-side h5 i { color: #0f766e; font-size: 1.15rem; }
    .vds .vds-kv { display: grid; grid-template-columns: max-content 1fr; gap: .2rem .75rem; font-size: .84rem; }
    .vds .vds-kv dt { color: #6c757d; font-weight: 400; }
    .vds .vds-kv dd { margin: 0; color: #212529; overflow-wrap: anywhere; }
    .vds .vds-tag { display: inline-flex; align-items: center; gap: .25rem; background: #eef2ff; color: #3730a3; border-radius: 1rem; padding: .1rem .55rem; font-size: .76rem; margin: 0 .25rem .3rem 0; }
    .vds .vds-tag button { border: 0; background: transparent; color: #6366f1; padding: 0; line-height: 1; }
    .vds .vds-tag small { color: #6b7280; }
    .vds .vds-action { border: 1px solid #e9ebf0; border-radius: .5rem; padding: .55rem .7rem; margin-bottom: .5rem; background: #fff; font-size: .86rem; }
    .vds .vds-action.vds-done { background: #f0fdf4; border-color: #bbf7d0; }
    .vds .vds-action.vds-failed, .vds .vds-action.vds-unknown { background: #fef2f2; border-color: #fecaca; }
    .vds .vds-action.vds-rejected { opacity: .65; }
    .vds .vds-research li { margin-bottom: .35rem; font-size: .84rem; }
    .vds .vds-event { font-size: .8rem; padding: .3rem 0; border-bottom: 1px dashed #eceef2; }
    .vds .vds-event:last-child { border-bottom: 0; }
    .vds .vds-warn { background: #fff7ed; border: 1px solid #fed7aa; color: #7c2d12; border-radius: .5rem; padding: .55rem .75rem; font-size: .85rem; }
    .vds .vds-draft-box textarea { font-size: .9rem; line-height: 1.5; }
    .vds .vds-course { border: 1px solid #e9ebf0; border-radius: .5rem; padding: .55rem .7rem; margin-bottom: .5rem; }
    .vds .vds-course .progress { height: .4rem; }
    .vds .vds-prompt { border: 1px solid #e9ebf0; border-radius: .6rem; padding: .8rem 1rem; margin-bottom: .6rem; background: #fff; }
    .vds .vds-prompt.vds-off { background: #f8f9fa; }
    .vds .vds-prompt.vds-off .vds-prompt-title { color: #6c757d; }
    .vds .vds-prompt-title { font-weight: 600; color: #212529; }
    .vds .vds-prompt dl { margin: .4rem 0 0; font-size: .84rem; }
    .vds .vds-prompt dt { color: #0f766e; font-weight: 600; font-size: .76rem; text-transform: uppercase; letter-spacing: .02em; margin-top: .35rem; }
    .vds .vds-prompt dd { margin: 0; color: #343a40; white-space: pre-wrap; }
    .vds .vds-fields code { cursor: pointer; }
    .vds .vds-loading { color: #6c757d; font-size: .85rem; }
    .vds .vds-link-box { word-break: break-all; }
    .vds .vds-scroll { max-height: 22rem; overflow: auto; }
    .vds .form-text { color: #6c757d; }
    #vdsConfirm .modal-body, #vdsAsk .modal-body, #vdsPick .modal-body { color: #212529; }
</style>
