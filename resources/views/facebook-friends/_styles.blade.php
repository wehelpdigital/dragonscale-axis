{{-- Facebook > Friend finder: the look shared by its pages (fbf- classes; the batches' in public/fbf-app/fbf.css), and toastr's. --}}
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" type="text/css" />
<link href="{{ asset('fbf-app/fbf.css') }}?v=1.1.0" rel="stylesheet" type="text/css" />
<style>
    .fbf { --fbf-blue: #1877F2; --fbf-deep: #0B4FB3; --fbf-soft: #eaf2fe; --fbf-ink: #191919; --fbf-ink2: #5b6270; }
    .fbf-nav { gap: 4px; }
    .fbf-nav .nav-link { color: var(--fbf-ink2); }
    .fbf-nav .nav-link.active { color: var(--fbf-blue); font-weight: 600; }
    .fbf-status { display: grid; grid-template-columns: auto 1fr auto; gap: 16px 20px; align-items: center; }
    @media (max-width: 991.98px) { .fbf-status { grid-template-columns: 1fr; } }
    .fbf-dot { width: 46px; height: 46px; border-radius: 14px; display: grid; place-items: center; font-size: 24px; color: #fff; background: #74788d; }
    .fbf-dot.is-on { background: linear-gradient(135deg, #5AA6FF, var(--fbf-blue) 55%, var(--fbf-deep)); }
    .fbf-dot.is-paused { background: #f1b44c; color: #2a3042; }
    .fbf-dot.is-on i { animation: fbf-breathe 2.4s ease-in-out infinite; }
    @keyframes fbf-breathe { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.12); } }
    .fbf-headline { color: var(--fbf-ink); font-size: 17px; font-weight: 600; margin: 0 0 2px; }
    .fbf-facts { display: flex; flex-wrap: wrap; gap: 6px 16px; color: var(--fbf-ink2); font-size: 13px; }
    .fbf-facts b { color: var(--fbf-ink); font-weight: 600; }
    .fbf-meter { display: inline-block; width: 90px; height: 6px; background: #eef0f4; border-radius: 3px; overflow: hidden; vertical-align: middle; margin-left: 6px; }
    .fbf-meter span { display: block; height: 100%; background: var(--fbf-blue); border-radius: 3px; transition: width .6s ease; }
    .fbf-safety { background: var(--fbf-soft); border: 1px solid #cfe0fb; border-radius: 8px; padding: 10px 14px; color: #1d3557; font-size: 13px; }
    .fbf-safety i { color: var(--fbf-blue); }
    .fbf-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    .fbf-chip { border: 1px solid #d5dbe5; background: #fff; color: var(--fbf-ink2); border-radius: 999px; padding: 4px 12px; font-size: 13px; line-height: 1.4; }
    .fbf-chip:hover { border-color: var(--fbf-blue); color: var(--fbf-blue); }
    .fbf-chip.is-on { background: var(--fbf-blue); border-color: var(--fbf-blue); color: #fff; }
    .fbf-chip .fbf-now { font-size: 10px; text-transform: uppercase; letter-spacing: .04em; margin-left: 4px; padding: 1px 5px; border-radius: 4px; background: #34c38f; color: #fff; }
    .fbf-flow { min-height: 420px; }
    .fbf-log { list-style: none; margin: 0; padding: 0; }
    .fbf-log li { display: grid; grid-template-columns: 22px 1fr; gap: 8px; padding: 7px 0; border-bottom: 1px solid #f0f1f4; font-size: 13px; }
    .fbf-log li:last-child { border-bottom: 0; }
    .fbf-log li i { font-size: 16px; color: var(--fbf-ink2); margin-top: 1px; }
    .fbf-log li.is-limit i { color: #f46a6a; }
    .fbf-log li.is-rotate i { color: var(--fbf-blue); }
    .fbf-ind { border: 1px solid #e6e9ef; border-radius: 10px; padding: 12px 14px; height: 100%; }
    .fbf-ind.is-current { border-color: var(--fbf-blue); box-shadow: 0 0 0 3px rgba(24, 119, 242, .12); }
    .fbf-ind-name { color: var(--fbf-ink); font-weight: 600; margin: 0; }
    .fbf-ind-nums { display: flex; gap: 14px; margin-top: 8px; font-size: 12px; color: var(--fbf-ink2); }
    .fbf-ind-nums b { display: block; font-size: 17px; color: var(--fbf-ink); font-weight: 600; font-variant-numeric: tabular-nums; }
    .fbf-person { display: flex; gap: 10px; align-items: flex-start; min-width: 220px; }
    .fbf-avatar { width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center; flex: none; background: var(--fbf-soft); color: var(--fbf-deep); font-weight: 600; font-size: 13px; }
    .fbf-score { display: inline-grid; place-items: center; width: 40px; height: 40px; border-radius: 50%; font-weight: 700; font-size: 14px; color: var(--fbf-ink); background: conic-gradient(var(--fbf-blue) calc(var(--v) * 1%), #e9edf3 0); position: relative; }
    .fbf-score::before { content: ''; position: absolute; inset: 4px; border-radius: 50%; background: #fff; }
    .fbf-score span { position: relative; }
    .fbf-table td { vertical-align: top; }
    .fbf-bulk { position: sticky; bottom: 0; z-index: 3; background: #2a3042; color: #fff; border-radius: 8px; padding: 8px 12px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .fbf-empty { text-align: center; padding: 36px 12px; }
    .fbf-empty i { font-size: 2.4rem; color: #74788d; }
    .fbf-loading { opacity: .55; transition: opacity .2s; }
    .fbf-groups { max-height: 220px; overflow: auto; border: 1px solid #e6e9ef; border-radius: 6px; padding: 8px 10px; }
    .fbf-set h6 { color: var(--fbf-ink); font-weight: 600; margin-bottom: 10px; }
    .fbf-set .form-text { color: var(--fbf-ink2); }
    @media (prefers-reduced-motion: reduce) { .fbf-dot.is-on i { animation: none; } .fbf-meter span { transition: none; } }
</style>
