@props([
    'primaryItems' => [],
    'moreItems' => [],
    'moreGroups' => [],
    'label' => 'Mobile navigation',
    'menuTitle' => 'More destinations',
    'role' => 'account',
])

@php
    $menuId = 'dashboard-mobile-menu-'.str($role)->slug();
    $normalizedGroups = collect($moreGroups)
        ->filter(fn (array $group): bool => ! empty($group['items']))
        ->values();
    $flatMoreItems = $normalizedGroups->isNotEmpty()
        ? $normalizedGroups->flatMap(fn (array $group) => $group['items'])->values()
        : collect($moreItems)->values();
    $hasMore = $flatMoreItems->isNotEmpty();
    $moreIsActive = $flatMoreItems->contains(fn (array $item): bool => (bool) ($item['active'] ?? false));
    $columnCount = max(1, min(5, count($primaryItems) + ($hasMore ? 1 : 0)));
@endphp

<nav class="dashboard-mobile-bar" style="grid-template-columns: repeat({{ $columnCount }}, minmax(0, 1fr));" aria-label="{{ $label }}">
    @foreach ($primaryItems as $item)
        <a href="{{ $item['href'] }}" data-dashboard-prefetch data-dashboard-nav-key="{{ $role }}-mobile-{{ str($item['label'])->slug() }}" class="dashboard-mobile-link {{ ($item['active'] ?? false) ? 'is-active' : '' }}" @if($item['active'] ?? false) aria-current="page" @endif>
            <x-dashboard-icon :name="$item['icon']" />
            <span class="max-w-full truncate">{{ $item['short'] ?? $item['label'] }}</span>
            @if(($item['badge'] ?? 0) > 0)
                <b class="dashboard-nav-badge is-mobile">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</b>
            @endif
        </a>
    @endforeach

    @if ($hasMore)
        <button type="button" class="dashboard-mobile-link {{ $moreIsActive ? 'is-active' : '' }}" data-dashboard-mobile-menu-open="{{ $menuId }}" aria-haspopup="dialog" aria-controls="{{ $menuId }}">
            <x-dashboard-icon name="bars" />
            <span>More</span>
        </button>
    @endif
</nav>

@if ($hasMore)
    <dialog id="{{ $menuId }}" closedby="any" class="dashboard-mobile-menu" data-dashboard-mobile-menu aria-labelledby="{{ $menuId }}-title">
        <section class="dashboard-mobile-menu-card">
            <header class="dashboard-mobile-menu-header">
                <div class="min-w-0">
                    <p class="dashboard-section-kicker">{{ str($role)->headline() }} portal</p>
                    <h2 id="{{ $menuId }}-title" class="dashboard-mobile-menu-title truncate">{{ $menuTitle }}</h2>
                </div>
                <button type="button" class="dashboard-mobile-menu-close" data-dashboard-mobile-menu-close aria-label="Close navigation menu">
                    <x-dashboard-icon name="xmark" />
                </button>
            </header>

            <nav class="dashboard-mobile-menu-list" aria-label="{{ $menuTitle }}">
                @if ($normalizedGroups->isNotEmpty())
                    @foreach ($normalizedGroups as $group)
                        <div class="dashboard-mobile-menu-group">
                            @if (! empty($group['label']))
                                <p class="dashboard-mobile-menu-group-label">{{ $group['label'] }}</p>
                            @endif
                            <div class="grid gap-1.5">
                                @foreach ($group['items'] as $item)
                                    <a href="{{ $item['href'] }}" data-dashboard-prefetch data-dashboard-nav-key="{{ $role }}-more-{{ str($item['label'])->slug() }}" class="dashboard-mobile-menu-link {{ ($item['active'] ?? false) ? 'is-active' : '' }}" @if($item['active'] ?? false) aria-current="page" @endif>
                                        <span class="dashboard-mobile-menu-icon"><x-dashboard-icon :name="$item['icon']" /></span>
                                        <span class="min-w-0 flex-1 truncate">{{ $item['label'] }}</span>
                                        @if (($item['badge'] ?? 0) > 0)
                                            <b class="dashboard-nav-badge">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</b>
                                        @endif
                                        <x-dashboard-icon name="chevron-right" class="ml-auto shrink-0 text-slate-400" />
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                @else
                    @foreach ($flatMoreItems as $item)
                        <a href="{{ $item['href'] }}" data-dashboard-prefetch data-dashboard-nav-key="{{ $role }}-more-{{ str($item['label'])->slug() }}" class="dashboard-mobile-menu-link {{ ($item['active'] ?? false) ? 'is-active' : '' }}" @if($item['active'] ?? false) aria-current="page" @endif>
                            <span class="dashboard-mobile-menu-icon"><x-dashboard-icon :name="$item['icon']" /></span>
                            <span class="min-w-0 flex-1 truncate">{{ $item['label'] }}</span>
                            @if (($item['badge'] ?? 0) > 0)
                                <b class="dashboard-nav-badge">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</b>
                            @endif
                            <x-dashboard-icon name="chevron-right" class="ml-auto shrink-0 text-slate-400" />
                        </a>
                    @endforeach
                @endif
            </nav>
        </section>
    </dialog>
@endif
