@props([
    'mastheadAside' => 'Caregiving NC II · Official public information',
    'navLabel' => 'Site navigation',
    'secondaryHref' => null,
    'secondaryLabel' => 'Public site',
    'secondaryCompactHide' => false,
    'primaryHref' => null,
    'primaryLabel' => null,
])

@php
    $homeUrl = route('landing');
    $statusUrl = route('applications.status');
    $showStatusLink = ! request()->routeIs('applications.status');
    $showPrimaryLink = $primaryHref && $primaryLabel && $primaryHref !== $statusUrl;
    $showSecondaryLink = $secondaryHref && $secondaryLabel && $secondaryHref !== $homeUrl && $secondaryHref !== $statusUrl && $secondaryHref !== $primaryHref && ! $secondaryCompactHide;
@endphp

{{-- Public inner pages keep a single Home control. Extra destinations stay on the landing page. --}}
<header {{ $attributes->class('auth-site-header') }} data-header-scroll-border>
    <div class="landing-masthead">
        <p class="landing-masthead-kicker">TESDA-Accredited Training and Assessment Center</p>
        <p class="landing-masthead-aside">{{ $mastheadAside }}</p>
    </div>
    <nav class="auth-topnav" aria-label="{{ $navLabel }}">
        <a href="{{ $homeUrl }}" class="flex min-w-0 shrink items-center gap-2 sm:gap-3" aria-label="MCARE Home">
            <img src="{{ asset('assets/images/logoicon.png') }}" alt="MCARE Hub" class="landing-brand-mark">
            <span class="mcare-brand">
                <span class="mcare-mark">MCARE</span>
                <p class="mcare-brand-name">Mission Care</p>
            </span>
        </a>
        <div class="auth-topnav-links flex flex-wrap items-center justify-end gap-1.5 sm:gap-2.5">
            <a href="{{ $homeUrl }}" class="auth-topnav-link hidden sm:inline-flex">Home</a>
            @if ($showStatusLink)
                <a href="{{ $statusUrl }}" class="inline-flex min-h-[38px] sm:min-h-[40px] items-center gap-1 rounded-lg border border-purple-200 bg-purple-50/80 px-2.5 sm:px-3 py-1.5 text-xs sm:text-sm font-bold text-purple-700 hover:bg-purple-100 transition whitespace-nowrap">
                    <x-dashboard-icon name="magnifying-glass" class="w-3.5 h-3.5 shrink-0" />
                    <span>Check status</span>
                </a>
            @endif
            @if ($showPrimaryLink)
                <a href="{{ $primaryHref }}" class="primary-action min-h-[38px] sm:min-h-[40px] text-xs sm:text-sm px-2.5 sm:px-4 py-1.5 whitespace-nowrap">{{ $primaryLabel }}</a>
            @endif
            @if ($showSecondaryLink)
                <a href="{{ $secondaryHref }}" class="secondary-action hidden sm:inline-flex min-h-[40px] text-xs sm:text-sm px-3 sm:px-4 py-1.5 whitespace-nowrap">{{ $secondaryLabel }}</a>
            @endif
        </div>
    </nav>
</header>
