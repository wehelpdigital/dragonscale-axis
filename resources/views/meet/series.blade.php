{{-- A room's public episodes, newest first (MeetPublicController@series): no login, no sidebar. --}}
@php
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
    <title>{{ $missing ? 'Not found' : $room->title . ($brand ? ' · ' . $brand->name : '') }}</title>
    @unless ($missing)
        <meta name="description" content="{{ \Illuminate\Support\Str::limit((string) $room->description, 200) }}">
        <meta property="og:title" content="{{ $room->title }}">
    @endunless
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --bg: #f6f7fb; --card: #ffffff; --ink: #141629; --soft: #4a4f66; --line: #e3e6ef; --accent: {{ $accent }}; --accent-ink: color-mix(in srgb, var(--accent) 85%, #000); }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0f1117; --card: #171a23; --ink: #eef0f6; --soft: #a9afc3; --line: #2a2f3d; --accent-ink: color-mix(in srgb, var(--accent) 50%, #fff); }
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body { background: var(--bg); color: var(--ink); font: 16px/1.6 Inter, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        a { color: inherit; text-decoration: none; }
        .wrap { max-width: 1080px; margin: 0 auto; padding: 0 16px; }
        .hero { padding: 36px 0 20px; }
        .brand { display: flex; align-items: center; gap: 10px; color: var(--soft); font-weight: 600; }
        .brand img { height: 32px; width: auto; border-radius: 8px; }
        h1 { font-size: clamp(28px, 5vw, 44px); line-height: 1.15; margin: 12px 0 8px; letter-spacing: -0.02em; }
        .lead { color: var(--soft); max-width: 720px; white-space: pre-line; }
        .list { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 20px; margin: 24px 0 48px; }
        .ep { display: flex; flex-direction: column; background: var(--card); border: 1px solid var(--line); border-radius: 14px; overflow: hidden; transition: transform .15s ease, box-shadow .15s ease; }
        .ep:hover, .ep:focus-visible { transform: translateY(-2px); box-shadow: 0 14px 36px rgba(20, 22, 41, .14); }
        .pic { aspect-ratio: 16 / 9; background: #0f1117; display: grid; place-items: center; color: #fff; }
        .pic img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .pic span { font-size: 40px; opacity: .7; }
        .body { padding: 14px 16px 16px; }
        .body h2 { font-size: 17px; line-height: 1.35; margin: 0 0 4px; }
        .meta { color: var(--soft); font-size: 13px; }
        .sum { color: var(--soft); font-size: 14px; margin-top: 8px; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
        .play { color: var(--accent-ink); font-weight: 600; font-size: 14px; margin-top: 10px; }
        .empty { background: var(--card); border: 1px dashed var(--line); border-radius: 14px; padding: 40px 16px; text-align: center; color: var(--soft); margin: 24px 0 48px; }
        .missing { min-height: 100vh; display: grid; place-items: center; text-align: center; padding: 16px; }
    </style>
</head>
<body>
@if ($missing)
    <div class="missing">
        <div>
            <h1 style="font-size: 28px">This page is not available</h1>
            <p style="color: var(--soft)">The link may be old, or the series is private now.</p>
        </div>
    </div>
@else
    <div class="wrap">
        <div class="hero">
            @if ($brand)
                <div class="brand">@if ($logoUrl)<img src="{{ $logoUrl }}" alt="" onerror="this.remove()">@endif<span>{{ $brand->name }}</span></div>
            @endif
            <h1>{{ $room->title }}</h1>
            @if ($room->description)<div class="lead">{{ $room->description }}</div>@endif
        </div>
        @if ($episodes->isEmpty())
            <div class="empty">No episodes yet. Come back soon.</div>
        @else
            <div class="list">
                @foreach ($episodes as $ep)
                    <a class="ep" href="{{ $ep['url'] }}">
                        <div class="pic">@if ($ep['thumb'])<img src="{{ $ep['thumb'] }}" alt="" loading="lazy">@else<span>&#9654;</span>@endif</div>
                        <div class="body">
                            <h2>{{ $ep['title'] }}</h2>
                            <div class="meta">{{ $ep['date'] }}@if ($ep['length']) · {{ $ep['length'] }}@endif</div>
                            @if ($ep['summary'] !== '')<div class="sum">{{ $ep['summary'] }}</div>@endif
                            <div class="play">Watch &rarr;</div>
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
@endif
</body>
</html>
