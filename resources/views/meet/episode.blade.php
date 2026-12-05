{{-- A public episode (MeetPublicController@episode): no login, no sidebar. $embed: only the player, for an iframe. --}}
@php
    $clock = function ($sec) {
        $sec = max(0, (int) floor((float) $sec));
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;
        return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    };
    $accent = '#4f6bed';
    if (! $missing && $brand && $brand->theme && preg_match('/^#[0-9a-f]{6}$/i', (string) ($brand->theme->colors['primary'] ?? ''))) {
        $accent = $brand->theme->colors['primary'];
    }
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    @if ($missing)
        <title>Episode not found</title>
    @else
        <title>{{ $rec->title }}{{ $brand ? ' · ' . $brand->name : '' }}</title>
        <meta name="description" content="{{ \Illuminate\Support\Str::limit((string) ($notes['summary'] ?? $about), 200) }}">
        <meta property="og:type" content="video.other">
        <meta property="og:title" content="{{ $rec->title }}">
        <meta property="og:description" content="{{ \Illuminate\Support\Str::limit((string) ($notes['summary'] ?? $about), 200) }}">
        <meta property="og:url" content="{{ $pageUrl }}">
        @if ($posterUrl)<meta property="og:image" content="{{ $posterUrl }}">@endif
    @endif
    @unless (! $missing && $embed)
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @endunless
    <style>
        :root { --bg: #f6f7fb; --card: #ffffff; --ink: #141629; --soft: #4a4f66; --line: #e3e6ef; --accent: {{ $accent }}; --accent-ink: color-mix(in srgb, var(--accent) 85%, #000); }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0f1117; --card: #171a23; --ink: #eef0f6; --soft: #a9afc3; --line: #2a2f3d; --accent-ink: color-mix(in srgb, var(--accent) 50%, #fff); }
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body { background: var(--bg); color: var(--ink); font: 16px/1.6 Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        a { color: var(--accent-ink); }
        .wrap { max-width: 980px; margin: 0 auto; padding: 0 16px; }
        header.top { display: flex; align-items: center; gap: 12px; padding: 18px 0; }
        header.top img { height: 36px; width: auto; border-radius: 8px; }
        header.top .who { font-weight: 700; }
        header.top .room { color: var(--soft); font-size: 14px; }
        h1 { font-size: clamp(24px, 4vw, 36px); line-height: 1.2; margin: 8px 0 6px; letter-spacing: -0.01em; }
        .meta { color: var(--soft); font-size: 14px; margin-bottom: 18px; }
        .player { background: #000; border-radius: 16px; overflow: hidden; box-shadow: 0 18px 50px rgba(20, 22, 41, .18); }
        .player video { display: block; width: 100%; max-height: 72vh; background: #000; }
        .grid { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 28px; margin: 28px 0 40px; }
        @media (max-width: 820px) { .grid { grid-template-columns: minmax(0, 1fr); } .grid aside { order: -1; } }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 20px; }
        .card + .card { margin-top: 18px; }
        h2 { font-size: 17px; margin: 0 0 12px; }
        .about { white-space: pre-line; color: var(--ink); }
        .chapters { list-style: none; margin: 0; padding: 0; }
        .chapters li + li { border-top: 1px solid var(--line); }
        .chapters button, .line button { all: unset; cursor: pointer; }
        .chapters button { display: flex; gap: 12px; width: 100%; padding: 9px 2px; }
        .chapters button:hover .t, .chapters button:focus-visible .t { text-decoration: underline; }
        .t { color: var(--accent-ink); font-variant-numeric: tabular-nums; font-weight: 600; min-width: 52px; }
        ul.points { margin: 0; padding-left: 20px; }
        ul.points li + li { margin-top: 6px; }
        blockquote { margin: 0; padding: 0 0 0 14px; border-left: 3px solid var(--accent); }
        blockquote + blockquote { margin-top: 14px; }
        blockquote cite { display: block; color: var(--soft); font-size: 14px; font-style: normal; margin-top: 4px; }
        details summary { cursor: pointer; font-weight: 700; font-size: 17px; }
        .transcript { margin-top: 14px; max-height: 70vh; overflow: auto; }
        .line { display: grid; grid-template-columns: 60px minmax(0, 1fr); gap: 10px; padding: 6px 0; }
        .line .who { font-weight: 700; margin-right: 6px; }
        .tags { display: flex; flex-wrap: wrap; gap: 6px; }
        .tags span { background: var(--bg); border: 1px solid var(--line); border-radius: 999px; padding: 2px 10px; font-size: 13px; color: var(--soft); }
        footer { color: var(--soft); font-size: 13px; padding: 24px 0 40px; border-top: 1px solid var(--line); }
        .missing { min-height: 100vh; display: grid; place-items: center; text-align: center; padding: 16px; }
        .missing h1 { font-size: 28px; }
        body.embed { background: #000; }
        body.embed, body.embed html { height: 100%; }
        body.embed video { position: fixed; inset: 0; width: 100%; height: 100%; object-fit: contain; background: #000; }
    </style>
</head>
@if ($missing)
<body>
    <div class="missing">
        <div>
            <h1>This episode is not available</h1>
            <p style="color: var(--soft)">The link may be old, or the episode is private now.</p>
        </div>
    </div>
</body>
@elseif ($embed)
<body class="embed">
    <video src="{{ $videoUrl }}" controls playsinline preload="metadata" @if ($posterUrl) poster="{{ $posterUrl }}" @endif title="{{ $rec->title }}"></video>
</body>
@else
<body>
    <div class="wrap">
        <header class="top">
            @if ($logoUrl)<img src="{{ $logoUrl }}" alt="" onerror="this.remove()">@endif
            <div>
                @if ($brand)<div class="who">{{ $brand->name }}</div>@endif
                @if ($room)<div class="room">{{ $room->title }}@if ($seriesUrl) · <a href="{{ $seriesUrl }}">All episodes</a>@endif</div>@endif
            </div>
        </header>

        <h1>{{ $rec->title }}</h1>
        @php $lengthSec = isset($lengthSec) ? (float) $lengthSec : $rec->durationMs / 1000; @endphp
        <div class="meta">{{ $date }}@if ($lengthSec > 0) · {{ \App\Http\Controllers\Meet\MeetPublicController::length($lengthSec) }}@endif</div>

        <div class="player">
            <video id="ep" src="{{ $videoUrl }}" controls playsinline preload="metadata" @if ($posterUrl) poster="{{ $posterUrl }}" @endif></video>
        </div>

        <div class="grid">
            <main>
                @if ($about !== '')
                    <section class="card">
                        <h2>About this episode</h2>
                        <div class="about">{{ $about }}</div>
                    </section>
                @endif
                @if (! empty($notes['takeaways']))
                    <section class="card">
                        <h2>Takeaways</h2>
                        <ul class="points">
                            @foreach ((array) $notes['takeaways'] as $point)
                                <li>{{ $point }}</li>
                            @endforeach
                        </ul>
                    </section>
                @endif
                @if (! empty($notes['quotes']))
                    <section class="card">
                        <h2>Quotes</h2>
                        @foreach ((array) $notes['quotes'] as $q)
                            <blockquote>
                                “{{ $q['text'] ?? '' }}”
                                <cite>@if (! empty($q['speaker'])){{ $q['speaker'] }}@endif @if (isset($q['t']) && $q['t'] !== null)· <button type="button" class="seek-link" data-t="{{ $q['t'] }}" style="all: unset; cursor: pointer; color: var(--accent-ink)">{{ $clock($q['t']) }}</button>@endif</cite>
                            </blockquote>
                        @endforeach
                    </section>
                @endif
                @if ($transcript)
                    <section class="card">
                        <details>
                            <summary>Transcript</summary>
                            <div class="transcript">
                                @foreach ($transcript as $seg)
                                    <div class="line">
                                        <button type="button" class="t" data-t="{{ $seg['s'] ?? 0 }}">{{ $clock($seg['s'] ?? 0) }}</button>
                                        <div>@if (! empty($seg['speaker']))<span class="who">{{ $seg['speaker'] }}</span>@endif{{ $seg['text'] ?? '' }}</div>
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    </section>
                @endif
            </main>
            <aside>
                @if (! empty($notes['chapters']))
                    <section class="card">
                        <h2>Chapters</h2>
                        <ol class="chapters">
                            @foreach ((array) $notes['chapters'] as $c)
                                <li><button type="button" data-t="{{ $c['t'] ?? 0 }}"><span class="t">{{ $clock($c['t'] ?? 0) }}</span><span>{{ $c['title'] ?? '' }}</span></button></li>
                            @endforeach
                        </ol>
                    </section>
                @endif
                @if (! empty($notes['tags']))
                    <section class="card">
                        <h2>Topics</h2>
                        <div class="tags">
                            @foreach ((array) $notes['tags'] as $tag)
                                <span>{{ $tag }}</span>
                            @endforeach
                        </div>
                    </section>
                @endif
            </aside>
        </div>

        <footer>
            {{ $brand ? $brand->name : ($room ? $room->title : '') }}@if ($seriesUrl) · <a href="{{ $seriesUrl }}">More episodes</a>@endif
        </footer>
    </div>
    <script>
        (function () {
            var video = document.getElementById('ep');
            document.addEventListener('click', function (e) {
                var el = e.target.closest('[data-t]');
                if (!el || !video) return;
                var t = parseFloat(el.getAttribute('data-t')) || 0;
                video.currentTime = t;
                var p = video.play();
                if (p && p.catch) p.catch(function () {});
                video.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });
        })();
    </script>
</body>
@endif
</html>
