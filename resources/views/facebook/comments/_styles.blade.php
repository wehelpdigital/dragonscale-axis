{{-- Facebook > Comments manager: the look shared by its pages (fbc- classes, scoped under .fbc; .fbc-modal for the modals), and toastr's. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .fbc, .fbc-modal { --fbc-blue: #1877F2; --fbc-deep: #0B4FB3; --fbc-soft: #eaf2fe; --fbc-ink: #191919; --fbc-ink2: #5b6270; --fbc-line: #e6e9ef; }
    .fbc-nav { gap: 4px; }
    .fbc-nav .nav-link { color: var(--fbc-ink2); }
    .fbc-nav .nav-link.active { color: var(--fbc-blue); font-weight: 600; }
    .fbc-nav .badge { font-size: 10px; vertical-align: 1px; }
    .fbc-hero { display: grid; grid-template-columns: auto 1fr auto; gap: 14px 18px; align-items: center; }
    @media (max-width: 991.98px) { .fbc-hero { grid-template-columns: auto 1fr; } .fbc-hero .acts { grid-column: 1 / -1; } }
    .fbc-dot { width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center; font-size: 24px; color: #fff; background: #74788d; }
    .fbc-dot.is-on { background: linear-gradient(135deg, #5AA6FF, var(--fbc-blue) 55%, var(--fbc-deep)); }
    .fbc-dot.is-paused { background: #f1b44c; color: #2a3042; }
    .fbc-headline { color: var(--fbc-ink); font-size: 17px; font-weight: 600; margin: 0 0 2px; }
    .fbc-facts { display: flex; flex-wrap: wrap; gap: 4px 16px; color: var(--fbc-ink2); font-size: 13px; }
    .fbc-facts b { color: var(--fbc-ink); font-weight: 600; }
    .fbc-hero .acts { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: flex-end; }
    .fbc-plan { display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; font-size: 13px; margin-top: 12px; padding-top: 12px; border-top: 1px solid #f0f1f4; }
    .fbc-note { border-radius: 8px; padding: 9px 13px; font-size: 13px; margin-top: 10px; background: var(--fbc-soft); border: 1px solid #cfe0fb; color: #1d3557; }
    .fbc-note.is-warn { background: #fff8e6; border-color: #f6dfa5; color: #5c4410; }
    .fbc-note.is-bad { background: #fdf1f1; border-color: #f3c7c7; color: #7a2323; }
    .fbc-note a { font-weight: 600; }
    .fbc-tabs { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .fbc-chip { border: 1px solid #d5dbe5; background: #fff; color: var(--fbc-ink2); border-radius: 999px; padding: 4px 12px; font-size: 13px; line-height: 1.4; }
    .fbc-chip:hover { border-color: var(--fbc-blue); color: var(--fbc-blue); }
    .fbc-chip.is-on { background: var(--fbc-blue); border-color: var(--fbc-blue); color: #fff; }
    .fbc-chip .n { font-weight: 600; margin-left: 4px; }
    .fbc-search { position: relative; margin-left: auto; min-width: 200px; }
    .fbc-search i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: var(--fbc-ink2); }
    .fbc-search input { padding-left: 30px; }
    .fbc-card { border: 1px solid var(--fbc-line); border-radius: 12px; background: #fff; padding: 14px 16px; margin-bottom: 12px; transition: box-shadow .2s ease, border-color .2s ease; }
    .fbc-card:hover { border-color: #c9d6ea; box-shadow: 0 4px 16px rgb(0 0 0 / .05); }
    .fbc-card.is-focus { border-color: var(--fbc-blue); box-shadow: 0 0 0 3px rgb(24 119 242 / .15); }
    .fbc-post { background: #f6f7f9; border-radius: 8px; padding: 8px 11px; font-size: 12.5px; color: var(--fbc-ink2); margin-bottom: 10px; white-space: pre-line; max-height: 4.8em; overflow: hidden; position: relative; cursor: pointer; }
    .fbc-post.is-open { max-height: none; }
    .fbc-post:not(.is-open)::after { content: ''; position: absolute; left: 0; right: 0; bottom: 0; height: 1.6em; background: linear-gradient(transparent, #f6f7f9); }
    .fbc-post b { color: var(--fbc-ink); }
    .fbc-who { display: flex; gap: 10px; align-items: flex-start; }
    .fbc-av { flex: 0 0 36px; width: 36px; height: 36px; border-radius: 50%; display: grid; place-items: center; background: var(--fbc-soft); color: var(--fbc-blue); font-weight: 700; font-size: 13px; }
    .fbc-bubble { background: #f0f2f5; border-radius: 14px; padding: 7px 12px; display: inline-block; max-width: 100%; }
    .fbc-bubble .name { font-weight: 600; color: var(--fbc-ink); font-size: 13px; }
    .fbc-bubble .text { color: var(--fbc-ink); font-size: 14px; white-space: pre-line; word-break: break-word; }
    .fbc-meta { font-size: 12px; color: var(--fbc-ink2); margin: 3px 0 0 12px; display: flex; flex-wrap: wrap; gap: 4px 10px; }
    .fbc-reply { margin: 10px 0 0 46px; }
    .fbc-reply textarea { font-size: 14px; }
    .fbc-reply .sent { background: var(--fbc-soft); border-radius: 14px; padding: 7px 12px; color: var(--fbc-ink); font-size: 14px; white-space: pre-line; display: inline-block; }
    .fbc-advice { font-size: 12.5px; border-radius: 6px; padding: 5px 9px; margin-top: 6px; background: #fff8e6; color: #5c4410; }
    .fbc-err { font-size: 12.5px; border-radius: 6px; padding: 5px 9px; margin-top: 6px; background: #fdf1f1; color: #7a2323; }
    .fbc-acts { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 8px; }
    .fbc-acts .btn { padding: 3px 10px; font-size: 13px; }
    .fbc-acts .count { font-size: 12px; color: var(--fbc-ink2); margin-left: auto; }
    .fbc-log { list-style: none; margin: 0; padding: 0; }
    .fbc-log li { display: grid; grid-template-columns: 22px 1fr; gap: 8px; padding: 7px 0; border-bottom: 1px solid #f0f1f4; font-size: 13px; color: var(--fbc-ink); }
    .fbc-log li:last-child { border-bottom: 0; }
    .fbc-log li i { font-size: 16px; color: var(--fbc-ink2); margin-top: 1px; }
    .fbc-log li small { display: block; color: var(--fbc-ink2); }
    .fbc-log li.is-error i, .fbc-log li.is-limit i { color: #f46a6a; }
    .fbc-empty { text-align: center; padding: 32px 12px; }
    .fbc-empty i { font-size: 2.4rem; color: #74788d; }
    .fbc-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; }
    .fbc-kpi { border-radius: .9rem; padding: .9rem 1rem; background: var(--bs-tertiary-bg); display: flex; gap: .8rem; align-items: center; }
    .fbc-kpi i { font-size: 1.6rem; color: var(--fbc-blue); }
    .fbc-kpi b { display: block; font-size: 1.25rem; line-height: 1.2; color: var(--fbc-ink); font-variant-numeric: tabular-nums; }
    .fbc-kpi span { font-size: .8rem; color: var(--fbc-ink2); }
    .fbc-people { width: 100%; font-size: 13px; }
    .fbc-people td { padding: 7px 6px; border-bottom: 1px solid #f0f1f4; vertical-align: middle; }
    .fbc-skel { height: 96px; border-radius: 12px; margin-bottom: 12px; background: linear-gradient(90deg, #f3f5f8 25%, #e9edf2 50%, #f3f5f8 75%); background-size: 200% 100%; animation: fbc-shimmer 1.2s linear infinite; }
    @keyframes fbc-shimmer { to { background-position: -200% 0; } }
    @media (prefers-reduced-motion: reduce) { .fbc-skel { animation: none; } }
</style>
