{{-- TouristGuidePh > Store traffic: the look its pages share. --}}
<style>
    .st-tabs .nav-link { padding: .45rem .8rem; font-weight: 500; color: #495057; }
    .st-tabs .nav-link.active { background: #556ee6; color: #fff; }
    .st-tabs .nav-link i { margin-right: .3rem; }
    .st-kpi .card-body { padding: 1rem 1.1rem; }
    .st-kpi__label { font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; color: #555b6d; font-weight: 600; }
    .st-kpi__value { font-size: 1.45rem; font-weight: 700; color: #343a40; line-height: 1.2; }
    .st-kpi__sub { font-size: .78rem; color: #555b6d; }
    .st-bar { height: 6px; border-radius: 3px; background: #eef0f7; overflow: hidden; min-width: 60px; }
    .st-bar > span { display: block; height: 100%; border-radius: 3px; background: #257de0; }
    .st-path { font-family: SFMono-Regular, Consolas, monospace; font-size: .78rem; color: #1757ac; word-break: break-all; }
    .st-muted { color: #555b6d; font-size: .78rem; }
    .st-help { font-size: .8rem; color: #555b6d; }
    .st-chip { display: inline-block; padding: .12rem .5rem; border-radius: 999px; background: #eef0f7; color: #495057; font-size: .72rem; margin: 0 .2rem .2rem 0; }
    .st-chip--this { background: #dbeafc; color: #0e3d7e; font-weight: 600; }
    .st-list { list-style: none; padding: 0; margin: 0; }
    .st-list li { padding: .4rem 0; border-bottom: 1px solid #eff2f7; font-size: .84rem; color: #343a40; }
    .st-list li:last-child { border-bottom: 0; }
    .st-table td, .st-table th { vertical-align: middle; }
    .st-table th a { color: inherit; }
    .st-cover { width: 56px; height: 56px; border-radius: 10px; object-fit: cover; background: #eef0f7; flex-shrink: 0; }
    .st-hours { border-collapse: separate; border-spacing: 2px; width: 100%; table-layout: fixed; }
    .st-hours td { height: 20px; border-radius: 3px; padding: 0; }
    .st-hours th { font-size: .7rem; color: #555b6d; font-weight: 500; text-align: center; white-space: nowrap; }
    .st-hours th.st-day { text-align: left; width: 38px; }
    .st-legend { display: inline-flex; gap: 2px; vertical-align: middle; }
    .st-legend span { width: 16px; height: 10px; border-radius: 2px; display: inline-block; }
    .st-empty { text-align: center; padding: 2rem 1rem; }
    .st-site { min-width: 220px; max-width: 100%; }
</style>
