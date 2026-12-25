{{-- Facebook > Marketplace manager: the look shared by its pages (fbm- classes, scoped under .fbm; .fbm-modal for the modals), and toastr's. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<style>
    .fbm, .fbm-modal { --fbm-blue: #1877F2; --fbm-deep: #0B4FB3; --fbm-soft: #eaf2fe; --fbm-ink: #191919; --fbm-ink2: #5b6270; --fbm-line: #e6e9ef; }
    .fbm-nav { gap: 4px; }
    .fbm-nav .nav-link { color: var(--fbm-ink2); }
    .fbm-nav .nav-link.active { color: var(--fbm-blue); font-weight: 600; }
    .fbm-nav .badge { font-size: 10px; vertical-align: 1px; }
    .fbm-status { display: grid; grid-template-columns: auto 1fr auto; gap: 16px 20px; align-items: center; }
    @media (max-width: 991.98px) { .fbm-status { grid-template-columns: 1fr; } }
    .fbm-dot { width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center; font-size: 24px; color: #fff; background: #74788d; }
    .fbm-dot.is-on { background: linear-gradient(135deg, #5AA6FF, var(--fbm-blue) 55%, var(--fbm-deep)); }
    .fbm-dot.is-paused { background: #f1b44c; color: #2a3042; }
    .fbm-dot.is-on i { animation: fbm-breathe 2.4s ease-in-out infinite; }
    @keyframes fbm-breathe { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.12); } }
    .fbm-headline { color: var(--fbm-ink); font-size: 17px; font-weight: 600; margin: 0 0 2px; }
    .fbm-facts { display: flex; flex-wrap: wrap; gap: 6px 16px; color: var(--fbm-ink2); font-size: 13px; }
    .fbm-facts b { color: var(--fbm-ink); font-weight: 600; }
    .fbm-stat { border-radius: .9rem; padding: .9rem 1rem; background: var(--bs-tertiary-bg); height: 100%; display: flex; gap: .8rem; align-items: center; }
    .fbm-stat i { font-size: 1.6rem; color: var(--fbm-blue); }
    .fbm-stat b { display: block; font-size: 1.25rem; line-height: 1.2; color: var(--fbm-ink); font-variant-numeric: tabular-nums; }
    .fbm-stat span { font-size: .8rem; color: var(--fbm-ink2); }
    .fbm-stat.is-alert i { color: #f46a6a; }
    .fbm-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    .fbm-chip { border: 1px solid #d5dbe5; background: #fff; color: var(--fbm-ink2); border-radius: 999px; padding: 4px 12px; font-size: 13px; line-height: 1.4; }
    .fbm-chip:hover { border-color: var(--fbm-blue); color: var(--fbm-blue); }
    .fbm-chip.is-on { background: var(--fbm-blue); border-color: var(--fbm-blue); color: #fff; }
    .fbm-chip .n { font-weight: 600; margin-left: 4px; }
    /* (2026-12-24) Inbox filters on top of the chips */
    .fbm-toggle { display: inline-flex; align-items: center; gap: 4px; border: 1px solid #d5dbe5; background: #fff; color: var(--fbm-ink2); border-radius: 6px; padding: 3px 10px; font-size: 12.5px; line-height: 1.5; }
    .fbm-toggle:hover { border-color: var(--fbm-blue); color: var(--fbm-blue); }
    .fbm-toggle.is-on { background: var(--fbm-soft); border-color: var(--fbm-blue); color: var(--fbm-blue); font-weight: 600; }
    .fbm-toggle .n { font-weight: 600; }
    .fbm-toggle .n:not(:empty)::before { content: '· '; font-weight: 400; }
    .fbm-filters #fbmItem { flex: 1 1 auto; min-width: 0; }
    .fbm-filters .fbm-sort { flex: 0 0 auto; width: auto; }
    /* (2026-12-25) "Check the inbox now" above the chips */
    .fbm-check { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; padding: 0 4px; }
    .fbm-check #fbmCheckBtn { white-space: nowrap; }
    @media (max-width: 767.98px) { .fbm-inbox .form-select { padding-right: 36px; } }   /* the phones' form rule leaves no room for the arrow */
    .fbm-log { list-style: none; margin: 0; padding: 0; }
    .fbm-log li { display: grid; grid-template-columns: 22px 1fr auto; gap: 8px; padding: 7px 0; border-bottom: 1px solid #f0f1f4; font-size: 13px; color: var(--fbm-ink); }
    .fbm-log li:last-child { border-bottom: 0; }
    .fbm-log li i { font-size: 16px; color: var(--fbm-ink2); margin-top: 1px; }
    .fbm-log li small { color: var(--fbm-ink2); white-space: nowrap; }
    .fbm-log li.is-handoff i, .fbm-log li.is-error i, .fbm-log li.is-limit i { color: #f46a6a; }
    .fbm-empty { text-align: center; padding: 32px 12px; }
    .fbm-empty i { font-size: 2.4rem; color: #74788d; }
    .fbm-note { background: var(--fbm-soft); border: 1px solid #cfe0fb; border-radius: 8px; padding: 10px 14px; color: #1d3557; font-size: 13px; }
    .fbm-note i { color: var(--fbm-blue); }
    /* listings */
    /* listings: compact cards (a small square photo, the facts beside it) */
    .fbm-item { border: 1px solid var(--fbm-line); border-radius: 12px; height: 100%; display: flex; flex-direction: column; background: #fff; transition: box-shadow .2s ease, border-color .2s ease; }
    .fbm-item:hover { border-color: #c9d6ea; box-shadow: 0 4px 16px rgb(0 0 0 / .06); }
    .fbm-item .top { display: flex; gap: 12px; padding: 12px 12px 8px; min-width: 0; }
    .fbm-item .pic { flex: 0 0 88px; width: 88px; height: 88px; border-radius: 10px; overflow: hidden; background: #f3f5f8; position: relative; border: 1px solid #eef0f4; }
    .fbm-item .pic img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .fbm-item .pic .count { position: absolute; right: 4px; bottom: 4px; background: rgb(0 0 0 / .62); color: #fff; border-radius: 5px; padding: 0 5px; font-size: 11px; line-height: 17px; }
    .fbm-item .pic.is-empty { display: grid; place-items: center; color: #9aa1ad; font-size: 1.8rem; }
    .fbm-item .body { display: flex; flex-direction: column; gap: 2px; flex: 1; min-width: 0; }
    .fbm-item .line1 { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
    .fbm-item .line1 .badge { font-size: 10.5px; }
    .fbm-item .price { font-size: 1rem; font-weight: 700; color: var(--fbm-ink); margin-right: 2px; }
    .fbm-item .title { color: var(--fbm-ink); font-weight: 600; line-height: 1.3; font-size: 13.5px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .fbm-item .meta { font-size: 12px; color: var(--fbm-ink2); }
    .fbm-item .meta.one { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .fbm-item .meta.note { padding: 0 12px 6px; }
    .fbm-item .err { font-size: 12px; color: #b03a3a; background: #fdf1f1; border-radius: 6px; padding: 5px 8px; margin: 0 12px 8px; }
    .fbm-item .acts { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 8px 12px; border-top: 1px solid #f0f1f4; margin-top: auto; }
    .fbm-item .acts .btn { padding: 2px 9px; font-size: 12.5px; }
    .fbm-item .acts .dropdown-item { font-size: 13px; }
    .fbm-photos { display: flex; flex-wrap: wrap; gap: 8px; }
    .fbm-photo { width: 92px; height: 92px; border-radius: 8px; background: #f3f5f8; position: relative; border: 1px solid var(--fbm-line); overflow: hidden; }
    .fbm-photo.is-gone { opacity: .35; }
    .fbm-photo button { z-index: 2; position: absolute; right: 4px; top: 4px; width: 24px; height: 24px; border-radius: 50%; border: 0; background: rgb(0 0 0 / .65); color: #fff; display: grid; place-items: center; padding: 0; font-size: 15px; }
    .fbm-photo .tag { z-index: 2; position: absolute; left: 4px; bottom: 4px; background: var(--fbm-blue); color: #fff; font-size: 10px; border-radius: 4px; padding: 0 5px; }
    .fbm-drop { width: 92px; height: 92px; border-radius: 8px; border: 2px dashed #c4ccd8; display: grid; place-items: center; color: var(--fbm-ink2); cursor: pointer; text-align: center; font-size: 12px; }
    .fbm-drop:hover, .fbm-drop:focus-within { border-color: var(--fbm-blue); color: var(--fbm-blue); }
    /* inbox */
    .fbm-inbox { display: grid; grid-template-columns: minmax(280px, 380px) 1fr; gap: 16px; }
    @media (max-width: 991.98px) { .fbm-inbox { grid-template-columns: 1fr; } }
    .fbm-list { max-height: calc(100vh - 300px); min-height: 360px; overflow: auto; }
    .fbm-chat-row { display: block; width: 100%; text-align: left; border: 0; border-bottom: 1px solid #f0f1f4; background: #fff; padding: 10px 12px; }
    .fbm-chat-row:hover { background: #f7f9fc; }
    .fbm-chat-row.is-open { background: var(--fbm-soft); }
    /* (2026-12-25) Select: picked chats, the bar with Archive / Bring back */
    .fbm-chat-row.is-picked { background: var(--fbm-soft); box-shadow: inset 3px 0 0 var(--fbm-blue); }
    .fbm-pick-box { width: 20px; height: 20px; flex: none; margin-top: 9px; border: 1.5px solid #b8c1cf; border-radius: 5px; display: grid; place-items: center; color: transparent; background: #fff; }
    .fbm-chat-row.is-picked .fbm-pick-box { background: var(--fbm-blue); border-color: var(--fbm-blue); color: #fff; }
    .fbm-pickbar { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; padding: 6px 8px; border: 1px solid var(--fbm-line); border-radius: 8px; background: #f7f9fc; }
    .fbm-chat-row .who { color: var(--fbm-ink); font-weight: 600; }
    .fbm-chat-row.is-unread .who::after { content: ''; display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: var(--fbm-blue); margin-left: 6px; vertical-align: 1px; }
    .fbm-chat-row .line { font-size: 12.5px; color: var(--fbm-ink2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .fbm-avatar { width: 38px; height: 38px; border-radius: 50%; display: grid; place-items: center; flex: none; background: var(--fbm-soft); color: var(--fbm-deep); font-weight: 600; font-size: 14px; }
    .fbm-msgs { display: flex; flex-direction: column; gap: 8px; max-height: calc(100vh - 430px); min-height: 260px; overflow: auto; padding: 6px 2px; }
    .fbm-msg { max-width: 78%; border-radius: 16px; padding: 8px 12px; font-size: 14px; line-height: 1.4; white-space: pre-wrap; word-wrap: break-word; }
    .fbm-msg.in { align-self: flex-start; background: #f0f2f5; color: var(--fbm-ink); border-bottom-left-radius: 4px; }
    .fbm-msg.out { align-self: flex-end; background: var(--fbm-blue); color: #fff; border-bottom-right-radius: 4px; }
    .fbm-msg.out.is-waiting { background: #fff; color: var(--fbm-ink); border: 2px dashed #9fc1f5; }
    .fbm-msg.out.is-review { background: #fff8e6; color: var(--fbm-ink); border: 2px solid #f1b44c; }
    .fbm-msg.out.is-bad { background: #fdf1f1; color: var(--fbm-ink); border: 1px solid #f3c1c1; }
    .fbm-msg.out.is-cancelled { background: #f3f4f6; color: #6b7280; text-decoration: line-through; }
    .fbm-msg-meta { font-size: 11.5px; color: var(--fbm-ink2); margin-top: -4px; }
    .fbm-msg-meta.out { align-self: flex-end; text-align: right; }
    .fbm-msg-meta.in { align-self: flex-start; }
    .fbm-chat-item { display: flex; align-items: center; gap: 12px; border: 1px solid var(--fbm-line); border-radius: 10px; padding: 8px 10px; margin-bottom: 10px; background: #fff; flex-wrap: wrap; }
    .fbm-chat-item img, .fbm-chat-item .ph { width: 52px; height: 52px; border-radius: 8px; object-fit: cover; flex: none; background: var(--fbm-soft); }
    .fbm-chat-item .ph { display: grid; place-items: center; color: var(--fbm-deep); font-size: 22px; }
    .fbm-chat-item .t { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .fbm-trail div { border-left: 2px solid var(--fbm-line); padding: 0 0 .6rem .8rem; font-size: 13px; color: var(--fbm-ink); }
    .fbm-trail div span { display: block; font-size: .74rem; color: var(--fbm-ink2); }
    /* flows */
    .fbm-flow-card { border: 1px solid var(--fbm-line); border-radius: .8rem; padding: 1rem 1.1rem; height: 100%; display: flex; flex-direction: column; gap: .4rem; transition: box-shadow .2s ease, border-color .2s ease; }
    .fbm-flow-card:hover { border-color: var(--fbm-blue); box-shadow: 0 4px 16px rgb(0 0 0 / .06); }
    .fbm-flow-card .nums { display: flex; flex-wrap: wrap; gap: .35rem .9rem; font-size: .82rem; color: var(--fbm-ink2); }
    .fbm-flow-card .nums b { color: var(--fbm-ink); }
    .fbm-tpl { border: 1px dashed #c4ccd8; border-radius: .8rem; padding: .9rem 1rem; height: 100%; cursor: pointer; transition: border-color .2s ease, background .2s ease; background: #fff; text-align: left; width: 100%; }
    .fbm-tpl:hover, .fbm-tpl:focus { border-color: var(--fbm-blue); background: var(--bs-tertiary-bg); outline: none; }
    .fbm-builder .card-body { padding: 12px; }
    .fbm-set h6 { color: var(--fbm-ink); font-weight: 600; margin-bottom: 10px; }
    /* what is on Facebook already, brought in (Overview) */
    .fbm-dot.is-import { background: linear-gradient(135deg, #34c38f, #1f9d6f); }
    .fbm-steps { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
    @media (max-width: 767.98px) { .fbm-steps { grid-template-columns: 1fr; } }
    .fbm-step { border: 1px solid var(--fbm-line); border-radius: 10px; padding: 10px 12px; display: flex; gap: 10px; align-items: flex-start; background: #fff; }
    .fbm-step i { font-size: 20px; color: #9aa1ad; margin-top: 1px; }
    .fbm-step b { display: block; color: var(--fbm-ink); font-size: 13.5px; }
    .fbm-step small { color: var(--fbm-ink2); font-size: 12.5px; }
    .fbm-step.is-done i { color: #34c38f; }
    .fbm-step.is-now { border-color: #9fc1f5; background: var(--fbm-soft); }
    .fbm-step.is-now i { color: var(--fbm-blue); }
    .fbm-bar { height: 6px; border-radius: 3px; background: #e6e9ef; overflow: hidden; margin-top: 6px; }
    .fbm-bar span { display: block; height: 100%; background: var(--fbm-blue); border-radius: 3px; transition: width .4s ease; }
    .fbm-loading { opacity: .55; transition: opacity .2s; }
    /* (2026-12-24, the user: "have a loader when images are being loaded"): a picture's box shimmers until it is in; a broken one shows an icon (fbmImg() in _helpers) */
    .fbm-ph { position: relative; display: block; width: 100%; height: 100%; overflow: hidden; background: #eef1f5; }
    .fbm-ph::before { content: ''; position: absolute; inset: 0; background: linear-gradient(90deg, transparent, rgb(255 255 255 / .7), transparent); transform: translateX(-100%); animation: fbm-shimmer 1.15s ease-in-out infinite; }
    .fbm-ph > img { width: 100%; height: 100%; object-fit: cover; display: block; opacity: 0; transition: opacity .25s ease; }
    .fbm-ph.is-loaded { background: #f3f5f8; }
    .fbm-ph.is-loaded::before, .fbm-ph.is-failed::before { display: none; }
    .fbm-ph.is-loaded > img { opacity: 1; }
    .fbm-ph.is-failed { display: grid; place-items: center; color: #9aa1ad; font-size: 1.5rem; background: #f3f5f8; }
    @keyframes fbm-shimmer { 100% { transform: translateX(100%); } }
    /* (2026-12-24) listings: inventory, its flow, not needed */
    .fbm-item.is-off { background: #fafbfc; }
    .fbm-item.is-off .pic { filter: grayscale(1); opacity: .7; }
    .fbm-stock { display: inline-flex; align-items: center; border: 1px solid var(--fbm-line); border-radius: 6px; overflow: hidden; font-size: 12px; }
    .fbm-stock span { padding: 1px 8px; color: var(--fbm-ink); white-space: nowrap; font-variant-numeric: tabular-nums; }
    .fbm-stock span.is-low { color: #b03a3a; font-weight: 600; }
    .fbm-stock button { border: 0; background: #f3f5f8; color: var(--fbm-ink); padding: 1px 8px; line-height: 20px; font-size: 12px; }
    .fbm-stock button:hover:not(:disabled) { background: var(--fbm-soft); color: var(--fbm-blue); }
    .fbm-stock button:disabled { color: #b5bac3; }
    .fbm-flowline { font-size: 12px; color: var(--fbm-ink2); display: flex; align-items: center; gap: 5px; min-width: 0; }
    .fbm-flowline a { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .fbm-onoff { display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #b5bac3; flex: none; }
    .fbm-onoff.is-on { background: #34c38f; }
    .fbm-form-sec { border: 1px solid var(--fbm-line); border-radius: 10px; padding: 12px 14px; background: #fbfcfe; }
    .fbm-form-sec h6 { font-size: 13.5px; color: var(--fbm-ink); font-weight: 600; margin: 0 0 8px; }
    /* (2026-12-24) Overview, redone (the user: "fix how the dashboard looks, it looks bad") */
    .fbm-hero { display: flex; flex-wrap: wrap; gap: 14px 20px; align-items: center; }
    .fbm-hero .grow { flex: 1 1 320px; min-width: 0; }
    .fbm-hero .acts { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .fbm-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
    @media (max-width: 1199.98px) { .fbm-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 575.98px) { .fbm-kpis { grid-template-columns: 1fr; } }
    .fbm-kpi { border: 1px solid var(--fbm-line); border-radius: 12px; background: #fff; padding: 14px 16px; display: flex; flex-direction: column; gap: 2px; text-decoration: none; transition: border-color .2s ease, box-shadow .2s ease; min-width: 0; }
    a.fbm-kpi:hover { border-color: #b9cdee; box-shadow: 0 4px 14px rgb(0 0 0 / .05); }
    .fbm-kpi .lbl { font-size: 12.5px; color: var(--fbm-ink2); display: flex; align-items: center; gap: 6px; }
    .fbm-kpi .lbl i { font-size: 16px; color: var(--fbm-blue); }
    .fbm-kpi .val { font-size: 1.6rem; font-weight: 700; color: var(--fbm-ink); line-height: 1.15; font-variant-numeric: tabular-nums; }
    .fbm-kpi .sub { font-size: 12px; color: var(--fbm-ink2); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .fbm-kpi.is-alert { border-color: #f3c1c1; background: #fffafa; }
    .fbm-kpi.is-alert .lbl i { color: #f46a6a; }
    .fbm-card-h { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
    .fbm-card-h h5 { font-size: 15px; color: var(--fbm-ink); font-weight: 600; margin: 0; }
    .fbm-card-h a, .fbm-card-h .btn-link { font-size: 12.5px; }
    .fbm-rows { list-style: none; margin: 0; padding: 0; }
    .fbm-rows > li { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid #f0f1f4; min-width: 0; }
    .fbm-rows > li:last-child { border-bottom: 0; }
    .fbm-rows .thumb { flex: 0 0 40px; width: 40px; height: 40px; border-radius: 8px; overflow: hidden; border: 1px solid #eef0f4; }
    .fbm-rows .main { flex: 1; min-width: 0; }
    .fbm-rows .main b { display: block; color: var(--fbm-ink); font-size: 13.5px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .fbm-rows .main small { display: block; color: var(--fbm-ink2); font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .fbm-rows .side { flex: none; text-align: right; font-size: 12px; color: var(--fbm-ink2); }
    .fbm-jobs { list-style: none; margin: 0; padding: 0; }
    .fbm-jobs li { display: grid; grid-template-columns: 28px 1fr auto; gap: 8px; align-items: start; padding: 8px 0; border-bottom: 1px solid #f0f1f4; }
    .fbm-jobs li:last-child { border-bottom: 0; }
    .fbm-jobs li > i { width: 28px; height: 28px; border-radius: 8px; display: grid; place-items: center; background: var(--fbm-soft); color: var(--fbm-blue); font-size: 15px; }
    .fbm-jobs li.is-off > i { background: #f3f4f6; color: #9aa1ad; }
    .fbm-jobs b { display: block; color: var(--fbm-ink); font-size: 13px; font-weight: 600; }
    .fbm-jobs small { color: var(--fbm-ink2); font-size: 12px; }
    .fbm-jobs .when { font-size: 12px; color: var(--fbm-ink); white-space: nowrap; text-align: right; }
    .fbm-jobs .when.is-due { color: var(--fbm-blue); font-weight: 600; }
    .fbm-sync { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; }
    .fbm-sync .grow { flex: 1 1 260px; min-width: 0; }
    /* Inbox: the buyer's profile */
    .fbm-buyer { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 4px; }
    .fbm-buyer .badge { font-weight: 500; font-size: 11.5px; }
    .fbm-rate { color: #b7791f; font-weight: 600; white-space: nowrap; }
    .fbm-held { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-size: 12.5px; color: var(--fbm-ink2); }
    /* Reply flows: one row per listing */
    .fbm-lrow { display: grid; grid-template-columns: 52px minmax(0, 1fr) auto; gap: 12px; align-items: center; padding: 10px 4px; border-bottom: 1px solid #f0f1f4; }
    .fbm-lrow:last-child { border-bottom: 0; }
    @media (max-width: 767.98px) { .fbm-lrow { grid-template-columns: 44px minmax(0, 1fr); } .fbm-lrow .acts { grid-column: 1 / -1; } }
    .fbm-lrow .thumb { width: 52px; height: 52px; border-radius: 10px; overflow: hidden; border: 1px solid #eef0f4; }
    @media (max-width: 767.98px) { .fbm-lrow .thumb { width: 44px; height: 44px; } }
    .fbm-lrow .t { color: var(--fbm-ink); font-weight: 600; font-size: 13.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .fbm-lrow .m { font-size: 12px; color: var(--fbm-ink2); display: flex; flex-wrap: wrap; gap: 4px 12px; }
    .fbm-lrow .m b { color: var(--fbm-ink); font-weight: 600; }
    .fbm-lrow .acts { display: flex; flex-wrap: wrap; gap: 6px; justify-content: flex-end; align-items: center; }
    .fbm-lrow .acts .btn { padding: 2px 10px; font-size: 12.5px; }
    .fbm-pick { max-height: 280px; overflow: auto; border: 1px solid var(--fbm-line); border-radius: 8px; padding: 4px 10px; }
    .fbm-pick .form-check { padding: 6px 0 6px 1.8em; border-bottom: 1px solid #f3f4f6; margin: 0; }
    .fbm-pick .form-check:last-child { border-bottom: 0; }
    /* (2026-12-24, the user: "when replying add option to reply images as well"): photos in a reply, the Inbox's and a flow step's */
    .fbm-tiles { display: flex; flex-wrap: wrap; gap: 6px; }
    .fbm-tile { position: relative; width: 64px; height: 64px; border-radius: 8px; overflow: hidden; border: 2px solid transparent; padding: 0; background: #f3f5f8; flex: none; }
    button.fbm-tile { cursor: pointer; }
    button.fbm-tile:focus-visible { outline: 2px solid var(--fbm-blue); outline-offset: 2px; }
    .fbm-tile.is-on { border-color: var(--fbm-blue); }
    .fbm-tile .chk { z-index: 2; position: absolute; right: 3px; top: 3px; width: 20px; height: 20px; border-radius: 50%; background: rgb(255 255 255 / .9); border: 1px solid #c4ccd8; display: grid; place-items: center; font-size: 14px; color: transparent; }
    .fbm-tile.is-on .chk { background: var(--fbm-blue); border-color: var(--fbm-blue); color: #fff; }
    .fbm-tile .del { z-index: 2; position: absolute; right: 3px; top: 3px; width: 22px; height: 22px; border-radius: 50%; border: 0; background: rgb(0 0 0 / .65); color: #fff; display: grid; place-items: center; padding: 0; font-size: 14px; }
    .fbm-tile.is-busy { display: grid; place-items: center; color: var(--fbm-blue); font-size: 20px; border: 1px dashed #c4ccd8; }
    .fbm-tile-add { width: 64px; height: 64px; border-radius: 8px; border: 2px dashed #c4ccd8; display: grid; place-items: center; color: var(--fbm-ink2); cursor: pointer; text-align: center; font-size: 11px; line-height: 1.15; margin: 0; flex: none; background: #fff; }
    .fbm-tile-add:hover, .fbm-tile-add:focus-within { border-color: var(--fbm-blue); color: var(--fbm-blue); }
    .fbm-tile-add i { display: block; font-size: 18px; }
    .fbm-step-photos .sec { font-size: 12.5px; color: var(--fbm-ink2); margin: 8px 0 4px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .fbm-step-photos .sec .btn-link { font-size: 12px; padding: 0; }
    .fbm-attach { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 6px; }
    .fbm-attach:empty { display: none; }
    .fbm-reply-tools { display: flex; flex-direction: column; gap: 4px; }
    .fbm-reply-tools .btn { padding: 4px 8px; }
    .fbm-lpick { border: 1px solid var(--fbm-line); border-radius: 10px; padding: 8px 10px; margin-bottom: 6px; background: #fbfcfe; }
    .fbm-msg-pics { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 4px; }
    .fbm-msg-pics a { width: 96px; height: 96px; border-radius: 10px; overflow: hidden; display: block; flex: none; }
    .fbm-msg-pics.only { margin-bottom: 0; }
    .fbm-msg.has-pics { padding: 4px; }
    .fbm-msg.has-pics .words { padding: 4px 8px 4px; display: block; }
    @media (max-width: 575.98px) { .fbm-msg-pics a { width: 72px; height: 72px; } }
    @media (prefers-reduced-motion: reduce) { .fbm-dot.is-on i { animation: none; } .fbm-ph::before { animation: none; } }
</style>
