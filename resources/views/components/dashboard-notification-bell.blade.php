@php
    $bellUser = auth()->user();
    $bellUnreadCount = ($bellUser && in_array($bellUser->role, ['admin', 'trainer', 'trainee', 'alumni'], true))
        ? $bellUser->unreadNotifications()->count()
        : 0;
    $bellActive = request()->routeIs('notifications.*');
@endphp

@if ($bellUser && in_array($bellUser->role, ['admin', 'trainer', 'trainee', 'alumni'], true) && Route::has('notifications.index'))
    <a
        href="{{ route('notifications.index') }}"
        class="relative inline-flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-xl border transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-purple-600 {{ $bellActive ? 'border-purple-400 bg-purple-50 text-purple-900 ring-2 ring-purple-600/30' : 'border-slate-200 bg-white text-slate-600 hover:border-purple-200 hover:bg-purple-50/60 hover:text-purple-800' }}"
        aria-label="{{ $bellUnreadCount > 0 ? 'Notifications, '.$bellUnreadCount.' unread' : 'Notifications' }}"
        @if ($bellActive) aria-current="page" @endif
    >
        <x-dashboard-icon name="bell" class="h-5 w-5" />
        @if ($bellUnreadCount > 0)
            <span
                aria-hidden="true"
                class="absolute -right-1 -top-1 inline-flex min-w-5 items-center justify-center rounded-full bg-purple-700 px-1.5 py-0.5 text-[10px] font-black leading-none text-white ring-2 ring-white"
            >
                {{ $bellUnreadCount > 99 ? '99+' : $bellUnreadCount }}
            </span>
        @endif
    </a>
@endif
