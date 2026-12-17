{{-- Facebook > Friend finder: the page tabs (Flow, People, Reports, Settings), or why nothing shows yet. --}}
<ul class="nav nav-tabs nav-tabs-custom fbf-nav mb-3" role="navigation" aria-label="Friend finder pages">
    @foreach ([
        'flow' => ['fb-friends.index', 'bx bx-git-merge', 'Flow'],
        'people' => ['fb-friends.people', 'bx bx-group', 'People'],
        'reports' => ['fb-friends.reports', 'bx bx-bar-chart-alt-2', 'Reports'],
        'settings' => ['fb-friends.settings', 'bx bx-cog', 'Settings'],
    ] as $key => [$route, $icon, $label])
        <li class="nav-item">
            <a class="nav-link{{ $tab === $key ? ' active' : '' }}" href="{{ route($route) }}" @if ($tab === $key) aria-current="page" @endif><i class="{{ $icon }} me-1"></i>{{ $label }}</a>
        </li>
    @endforeach
</ul>

@unless ($installed)
    <div class="card">
        <div class="card-body text-center py-5">
            <img src="{{ asset('images/ventures/facebook.svg') }}" alt="" width="56" height="56">
            <h5 class="text-dark mt-3">The friend finder is not installed on this server yet</h5>
            <p class="text-secondary mb-0">Its tables are made by the migration <code>2026_12_17_970000_create_fb_friend_finder</code> (<code>php artisan migrate</code>).</p>
        </div>
    </div>
@endunless
