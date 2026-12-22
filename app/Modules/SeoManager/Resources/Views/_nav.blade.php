{{-- SEO Manager's own page links (the same in the sidebar). $active = the route name of this page. --}}
@php
    $seoPages = [
        'seo.dashboard' => ['Dashboard', 'bx-home-circle'],
        'seo.sites' => ['Sites', 'bx-globe'],
        'seo.plans' => ['Action plan', 'bx-task'],
        'seo.keywords' => ['Keywords', 'bx-key'],
        'seo.research' => ['Ubersuggest', 'bx-bulb'],
        'seo.growth' => ['Content growth', 'bx-trending-up'],
        'seo.reports' => ['Reports', 'bx-line-chart'],
        'seo.goals' => ['Goals', 'bx-target-lock'],
        'seo.behavior' => ['Visitor behavior', 'bx-mouse'],
        'seo.settings' => ['Settings', 'bx-cog'],
    ];
@endphp
<nav class="d-flex flex-wrap gap-2 mb-3" aria-label="SEO Manager pages">
    @foreach ($seoPages as $r => [$label, $icon])
        <a href="{{ route($r) }}" class="btn btn-sm {{ ($active ?? '') === $r ? 'btn-primary' : 'btn-light' }}" @if (($active ?? '') === $r) aria-current="page" @endif>
            <i class="bx {{ $icon }} me-1" aria-hidden="true"></i>{{ $label }}
        </a>
    @endforeach
</nav>
