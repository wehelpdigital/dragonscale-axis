{{-- Veterinary Dentistry's sidebar group (2027-01-02). Each entry shows only to an account that may open it
     (App\Support\ModuleAccess); a sub account with the Group Poster but not the whole Studio gets Studio's
     pages here, because Studio's own group is hidden from it. --}}
@php
    $vdMa = \App\Support\ModuleAccess::class;
    $vdStudioHere = $vdMa::can('vd.poster') && ! $vdMa::can('studio');
    $vdStudioPages = $vdStudioHere ? array_filter([
        ['studio-design.index', 'studio-design*', 'Post designer', 'bx-palette'],
        ['studio-scheduler.index', 'studio-scheduler*', 'Scheduler', 'bx-calendar'],
        ['studio-posts.index', 'studio-posts*', 'Post library', 'bx-collection'],
        ['studio-drafts.index', 'studio-drafts*', 'Drafts', 'bx-edit'],
        ['studio-media-library.index', 'studio-media-library*', 'Media library', 'bx-images'],
        ['studio-logs.index', 'studio-logs*', 'Logs', 'bx-list-ul'],
        ['studio-settings.index', 'studio-settings*', 'Groups & settings', 'bx-cog'],
    ], fn ($p) => \Illuminate\Support\Facades\Route::has($p[0])) : [];
    $vdStudioOpen = $vdStudioHere && request()->is('studio*');
    $vdWaiting = 0;
    if ($vdMa::can('vd.support') && class_exists(\App\Modules\VetDentistry\Services\Support\SupportTickets::class)) {
        try { $vdWaiting = (int) \App\Modules\VetDentistry\Services\Support\SupportTickets::waitingCount(); } catch (\Throwable $e) { $vdWaiting = 0; }
    }
    $vdCm = 0;
    if ($vdMa::can('vd.classmarker') && class_exists(\App\Modules\VetDentistry\Services\Classmarker\ClassmarkerStatus::class)) {
        try { $vdCm = (int) \App\Modules\VetDentistry\Services\Classmarker\ClassmarkerStatus::needsYou(); } catch (\Throwable $e) { $vdCm = 0; }
    }
    $vdOpen = request()->is('vd-*') || $vdStudioOpen;
    $vdRoute = fn (string $name) => \Illuminate\Support\Facades\Route::has($name);
@endphp
<li class="{{ $vdOpen ? 'mm-active' : '' }}">
    <a href="javascript: void(0);" class="has-arrow waves-effect {{ $vdOpen ? 'mm-active' : '' }}">
        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/vetdentistry.svg') }}" alt=""></i>
        <span key="t-vd">Veterinary Dentistry</span>
        @if ($vdWaiting > 0)<span class="badge rounded-pill bg-danger float-end ms-auto me-2" title="Support tickets waiting for an answer">{{ $vdWaiting }}</span>@endif
    </a>
    <ul class="sub-menu {{ $vdOpen ? 'mm-show' : '' }}" aria-expanded="{{ $vdOpen ? 'true' : 'false' }}">
        <li class="{{ request()->is('vd-home') ? 'mm-active' : '' }}">
            <a href="{{ route('vd.home') }}" class="waves-effect {{ request()->is('vd-home') ? 'active' : '' }}">
                <i class="bx bx-home-circle"></i><span key="t-vd-home">Dashboard</span>
            </a>
        </li>
        @if ($vdMa::can('vd.poster'))
        <li class="{{ request()->is('vd-poster*') ? 'mm-active' : '' }}">
            <a href="{{ route('vd.poster') }}" class="waves-effect {{ request()->is('vd-poster*') ? 'active' : '' }}">
                <i class="bx bx-group"></i><span key="t-vd-poster">Group Poster</span>
            </a>
        </li>
        @foreach ($vdStudioPages as [$vdName, $vdIs, $vdLabel, $vdIcon])
        <li class="{{ request()->is($vdIs) ? 'mm-active' : '' }}">
            <a href="{{ route($vdName) }}" class="waves-effect ps-5 {{ request()->is($vdIs) ? 'active' : '' }}">
                <i class="bx {{ $vdIcon }}"></i><span>{{ $vdLabel }}</span>
            </a>
        </li>
        @endforeach
        @endif
        @if ($vdMa::can('vd.seo'))
        <li class="{{ request()->is('vd-seo*') ? 'mm-active' : '' }}">
            <a href="{{ route('vd.seo') }}" class="waves-effect {{ request()->is('vd-seo*') ? 'active' : '' }}">
                <i class="bx bx-search-alt"></i><span key="t-vd-seo">SEO Manager</span>
            </a>
        </li>
        @endif
        @if ($vdMa::can('vd.support') && $vdRoute('vd-support.index'))
        <li class="{{ request()->is('vd-support*') ? 'mm-active' : '' }}">
            <a href="{{ route('vd-support.index') }}" class="waves-effect {{ request()->is('vd-support*') ? 'active' : '' }}">
                <i class="bx bx-support"></i><span key="t-vd-support">Email support</span>
                @if ($vdWaiting > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $vdWaiting }}</span>@endif
            </a>
        </li>
        @endif
        @if ($vdMa::can('vd.events') && $vdRoute('vd-events.index'))
        <li class="{{ request()->is('vd-events*') ? 'mm-active' : '' }}">
            <a href="{{ route('vd-events.index') }}" class="waves-effect {{ request()->is('vd-events*') ? 'active' : '' }}">
                <i class="bx bx-calendar-event"></i><span key="t-vd-events">AI Event Creator</span>
            </a>
        </li>
        @endif
        @if ($vdMa::can('vd.classmarker') && $vdRoute('vd-classmarker.index'))
        <li class="{{ request()->is('vd-classmarker*') ? 'mm-active' : '' }}">
            <a href="{{ route('vd-classmarker.index') }}" class="waves-effect {{ request()->is('vd-classmarker*') ? 'active' : '' }}">
                <i class="bx bx-spreadsheet"></i><span key="t-vd-classmarker">ClassMarker</span>
                @if ($vdCm > 0)<span class="badge rounded-pill bg-warning text-dark float-end ms-auto" title="Rows of last month's rosters to check">{{ $vdCm }}</span>@endif
            </a>
        </li>
        @endif
        @if ($vdMa::canAny(['vd.seo', 'vd.support']))
        <li class="{{ request()->is('vd-wordpress*') ? 'mm-active' : '' }}">
            <a href="{{ route('vd-wordpress.index') }}" class="waves-effect {{ request()->is('vd-wordpress*') ? 'active' : '' }}">
                <i class="bx bxl-wordpress"></i><span key="t-vd-wordpress">WordPress sites</span>
            </a>
        </li>
        @endif
    </ul>
</li>
