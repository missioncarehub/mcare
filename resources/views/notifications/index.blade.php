@php
    $viewer = auth()->user();
    $notificationLayout = match ($viewer?->role) {
        'admin' => 'admin.layouts.app',
        'trainer' => 'trainer.layouts.app',
        'trainee', 'alumni' => 'trainee.layouts.app',
        default => 'trainee.layouts.app',
    };
    $availableCategories = $availableCategories ?? [];
    $activeCategory = $activeCategory ?? null;
    $activeFilter = $activeFilter ?? 'all';
    $totalCount = $totalCount ?? $notifications->total();
    $totalUnreadCount = $totalUnreadCount ?? 0;
    $categoryTotalCounts = $categoryTotalCounts ?? [];
    $categoryUnreadCounts = $categoryUnreadCounts ?? [];
@endphp

@extends($notificationLayout, ['title' => 'Notifications | MCARE'])

@section('content')
<section class="space-y-6">
    <header class="flex flex-col gap-4 border-b border-slate-200 pb-6 sm:flex-row sm:items-end sm:justify-between">
        @unless ($viewer?->role === 'admin')
            <div>
                <p class="dashboard-section-kicker">Account updates</p>
                <h1 class="mt-2 dashboard-section-title text-2xl sm:text-3xl">Notification center</h1>
                <p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Track admissions, classroom activity, official credentials, Career Hub decisions, and account updates in one place.</p>
            </div>
        @else
            <p class="max-w-2xl text-sm leading-6 text-slate-600">Review admissions, classroom operations, official credentials, Career Hub inquiries, and system alerts.</p>
        @endunless

        @if ($totalUnreadCount > 0)
            <form method="POST" action="{{ route('notifications.read-all') }}">
                @csrf
                <button type="submit" class="secondary-action inline-flex min-h-11 items-center justify-center gap-2">
                    <x-dashboard-icon name="circle-check" class="h-4 w-4" />
                    <span>Mark all as read</span>
                </button>
            </form>
        @endif
    </header>

    @if (session('saved'))
        <div class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800" role="status" aria-live="polite">
            <x-dashboard-icon name="circle-check" class="h-4 w-4 shrink-0 text-emerald-700" />
            <span>{{ session('saved') }}</span>
        </div>
    @endif

    <div class="space-y-3">
        <nav aria-label="Notification categories" class="-mx-1 flex items-center gap-2 overflow-x-auto px-1 pb-1">
            @php
                $isAllActive = $activeCategory === null && $activeFilter === 'all';
                $isUnreadTabActive = $activeCategory === null && $activeFilter === 'unread';
                $tabBaseClass = 'inline-flex min-h-11 flex-none items-center gap-2 rounded-xl border px-3.5 py-2 text-sm font-bold whitespace-nowrap transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-purple-600';
                $tabActiveClass = 'border-purple-700 bg-purple-700 text-white shadow-sm ring-2 ring-purple-700/20';
                $tabIdleClass = 'border-slate-200 bg-white text-slate-700 hover:border-purple-200 hover:bg-purple-50/60 hover:text-purple-900';
            @endphp

            <a
                href="{{ route('notifications.index') }}"
                class="{{ $tabBaseClass }} {{ $isAllActive ? $tabActiveClass : $tabIdleClass }}"
                @if ($isAllActive) aria-current="page" @endif
            >
                <x-dashboard-icon name="bell" class="h-4 w-4 shrink-0" />
                <span>All</span>
                @if ($totalCount > 0)
                    <span class="inline-flex min-w-5 items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-extrabold leading-none {{ $isAllActive ? 'bg-white/20 text-white' : 'bg-slate-100 text-slate-600' }}">
                        {{ $totalCount > 99 ? '99+' : $totalCount }}
                    </span>
                @endif
            </a>

            <a
                href="{{ route('notifications.index', ['filter' => 'unread']) }}"
                class="{{ $tabBaseClass }} {{ $isUnreadTabActive ? $tabActiveClass : $tabIdleClass }}"
                @if ($isUnreadTabActive) aria-current="page" @endif
            >
                <span>Unread</span>
                @if ($totalUnreadCount > 0)
                    <span class="inline-flex min-w-5 items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-extrabold leading-none {{ $isUnreadTabActive ? 'bg-white/20 text-white' : 'bg-purple-100 text-purple-800' }}">
                        {{ $totalUnreadCount > 99 ? '99+' : $totalUnreadCount }}
                    </span>
                @endif
            </a>

            @foreach ($availableCategories as $category)
                @php
                    $isCategoryActive = $activeCategory === $category;
                    $catUnread = (int) ($categoryUnreadCounts[$category->value] ?? 0);
                    $catTotal = (int) ($categoryTotalCounts[$category->value] ?? 0);
                    $catBadgeCount = $catUnread > 0 ? $catUnread : $catTotal;
                    $catParams = ['category' => $category->value];
                    if ($activeCategory !== null && $activeFilter === 'unread') {
                        $catParams['filter'] = 'unread';
                    }
                @endphp
                <a
                    href="{{ route('notifications.index', $catParams) }}"
                    class="{{ $tabBaseClass }} {{ $isCategoryActive ? $tabActiveClass : $tabIdleClass }}"
                    @if ($isCategoryActive) aria-current="page" @endif
                >
                    <x-dashboard-icon :name="$category->icon()" class="h-4 w-4 shrink-0" />
                    <span>{{ $category->label() }}</span>
                    @if ($catBadgeCount > 0)
                        <span
                            title="{{ $catUnread > 0 ? $catUnread.' unread of '.$catTotal : $catTotal.' total' }}"
                            class="inline-flex min-w-5 items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-extrabold leading-none {{ $isCategoryActive ? 'bg-white/20 text-white' : ($catUnread > 0 ? 'bg-purple-100 text-purple-800' : 'bg-slate-100 text-slate-600') }}"
                        >
                            {{ $catBadgeCount > 99 ? '99+' : $catBadgeCount }}
                        </span>
                    @endif
                </a>
            @endforeach
        </nav>

        @if ($activeCategory !== null)
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs font-semibold text-slate-600">
                <span>
                    Showing <strong class="text-slate-900">{{ $activeCategory->label() }}</strong>
                    ({{ $notifications->total() }} {{ Str::plural('notification', $notifications->total()) }}{{ $activeFilter === 'unread' ? ', unread only' : '' }})
                </span>
                <div class="flex items-center gap-2">
                    @if ($activeFilter === 'unread')
                        <a href="{{ route('notifications.index', ['category' => $activeCategory->value]) }}" class="inline-flex min-h-10 items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 font-bold text-slate-700 hover:border-purple-200 hover:text-purple-800">Show all in category</a>
                    @else
                        <a href="{{ route('notifications.index', ['category' => $activeCategory->value, 'filter' => 'unread']) }}" class="inline-flex min-h-10 items-center rounded-lg border border-slate-200 bg-white px-3 py-1.5 font-bold text-slate-700 hover:border-purple-200 hover:text-purple-800">Unread only</a>
                    @endif
                </div>
            </div>
        @endif
    </div>

    <section class="dashboard-panel overflow-hidden p-0" aria-label="Notifications">
        @if ($notifications->isNotEmpty())
            <ul role="list" class="divide-y divide-slate-100">
                @foreach ($notifications as $notification)
                    @php
                        $item = \App\Support\Notifications\NotificationNormalizer::present($notification, $viewer);
                        $isHighPriority = in_array($item['priority'], ['high', 'urgent'], true);
                    @endphp
                    <li class="flex flex-col gap-3 p-4 sm:flex-row sm:items-start sm:justify-between sm:gap-4 sm:p-5 {{ $item['is_unread'] ? 'border-l-4 border-l-purple-600 bg-purple-50/40' : 'bg-white' }}">
                        <div class="flex min-w-0 gap-3 sm:gap-4">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl {{ $item['is_unread'] ? 'bg-purple-100 text-purple-700' : 'bg-slate-100 text-slate-600' }}">
                                <x-dashboard-icon :name="$item['icon']" class="h-5 w-5" />
                            </span>
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-bold text-slate-700">
                                        {{ $item['category_label'] }}
                                    </span>
                                    @if ($isHighPriority)
                                        <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-0.5 text-[11px] font-bold text-amber-900 ring-1 ring-amber-200">
                                            Action update
                                        </span>
                                    @endif
                                    @if ($item['occurrences'] > 1)
                                        <span class="inline-flex items-center rounded-full bg-purple-100 px-2 py-0.5 text-[11px] font-extrabold text-purple-800">
                                            ×{{ $item['occurrences'] }} updates
                                        </span>
                                    @endif
                                    @if ($item['is_unread'])
                                        <span class="inline-flex items-center gap-1 text-[11px] font-extrabold text-purple-800">
                                            <span aria-hidden="true" class="h-2 w-2 rounded-full bg-purple-600"></span>
                                            Unread
                                        </span>
                                    @endif
                                </div>

                                <h2 class="mt-1.5 font-bold text-slate-950">{{ $item['title'] }}</h2>
                                <p class="mt-1 text-sm leading-6 text-slate-600">{{ $item['message'] }}</p>
                                <p class="mt-2 text-xs font-semibold text-slate-400" title="{{ $item['created_exact'] }}">
                                    {{ $item['created_human'] }} · {{ $item['created_exact'] }}
                                </p>
                            </div>
                        </div>

                        <div class="flex w-full shrink-0 flex-col items-stretch gap-2 sm:w-auto sm:flex-row sm:items-center">
                            <a
                                href="{{ route('notifications.open', $notification) }}"
                                aria-label="{{ $item['action_label'] }}: {{ $item['title'] }}"
                                class="secondary-action inline-flex min-h-11 items-center justify-center text-sm"
                            >
                                {{ $item['action_label'] }}
                            </a>

                            @if ($item['is_unread'])
                                <form method="POST" action="{{ route('notifications.read', $notification) }}" class="w-full sm:w-auto">
                                    @csrf
                                    @method('PATCH')
                                    <button
                                        type="submit"
                                        aria-label="Mark read: {{ $item['title'] }}"
                                        class="primary-action min-h-11 w-full text-sm sm:w-auto"
                                    >
                                        Mark read
                                    </button>
                                </form>
                            @else
                                <span class="inline-flex items-center justify-center px-2 text-xs font-bold text-emerald-700">Read</span>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @else
            <div class="py-16 text-center">
                <x-dashboard-icon name="bell" class="mx-auto h-9 w-9 text-slate-300" />
                <h2 class="mt-4 text-lg font-bold text-slate-900">
                    @if ($activeFilter === 'unread')
                        No unread notifications
                    @elseif ($activeCategory)
                        No {{ strtolower($activeCategory->label()) }} updates yet
                    @else
                        You are all caught up
                    @endif
                </h2>
                <p class="mx-auto mt-2 max-w-md text-sm leading-6 text-slate-500">
                    @if ($activeCategory || $activeFilter === 'unread')
                        Switch back to All to browse earlier notifications on this account.
                    @else
                        New MCARE updates will appear in this notification center.
                    @endif
                </p>
            </div>
        @endif
    </section>

    @if ($notifications->hasPages())
        <div class="dashboard-panel py-4">{{ $notifications->links() }}</div>
    @endif
</section>
@endsection
