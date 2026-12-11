<!DOCTYPE html>
<html lang="en" class="scroll-smooth bg-[#faf9f7]">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'MCARE Trainee' }}</title>
    <x-dashboard-theme-head />
    <script>
        try {
            if (window.localStorage.getItem('mcare-trainee-sidebar-collapsed') === '1') {
                document.documentElement.classList.add('is-admin-sidebar-collapsed');
            }
        } catch (error) {
            // Keep the sidebar expanded when storage is unavailable.
        }
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="dashboard-shell universal-dashboard" data-dashboard-role="trainee">
    <div class="dashboard-navigation-progress" aria-hidden="true"></div>
    @php
        $authUser = auth()->user();
        $authUser?->loadMissing('enrollmentApplication');
        $navItem = 'dashboard-nav-link';
        $traineeName = $authUser?->name ?? 'Trainee';
        $isGraduate = $authUser?->isGraduate() ?? false;
        // Path: resources/views/trainee/layouts/app.blade.php | Label: Hide LMS links until admin approves the enrollment
        $isApprovedTrainee = $authUser?->hasApprovedEnrollment() ?? false;
        $unreadAnnouncementCount = $isGraduate ? 0 : ($authUser?->unreadNotifications()
            ->whereIn('type', [
                \App\Notifications\AdminAnnouncementNotification::class,
                \App\Notifications\LmsAnnouncementPublished::class,
            ])
            ->count() ?? 0);
        $traineeStreamHref = \Illuminate\Support\Facades\Route::has('trainee.stream')
            ? route('trainee.stream')
            : route('trainee.dashboard');
        $traineePrimaryNav = $isGraduate ? [
            ['label' => 'Career Hub', 'short' => 'Careers', 'icon' => 'fa-briefcase', 'href' => route('trainee.career-hub'), 'active' => request()->routeIs('trainee.career-hub', 'trainee.career-hub.*', 'alumni.dashboard')],
            ['label' => 'Applications', 'short' => 'Applied', 'icon' => 'clipboard-list', 'href' => route('trainee.applications'), 'active' => request()->routeIs('trainee.applications', 'trainee.applications.*')],
            ['label' => 'Career History', 'short' => 'History', 'icon' => 'fa-award', 'href' => route('trainee.achievements'), 'active' => request()->routeIs('trainee.achievements', 'trainee.achievements.*')],
            ['label' => 'Grades', 'short' => 'Grades', 'icon' => 'fa-chart-column', 'href' => route('trainee.grades'), 'active' => request()->routeIs('trainee.grades')],
            ['label' => 'Calendar', 'short' => 'Calendar', 'icon' => 'fa-calendar-days', 'href' => route('trainee.schedule'), 'active' => request()->routeIs('trainee.schedule')],
        ] : ($isApprovedTrainee ? [
            ['label' => 'Stream', 'short' => 'Stream', 'icon' => 'fa-bell', 'href' => $traineeStreamHref, 'active' => request()->routeIs('trainee.stream'), 'badge' => $unreadAnnouncementCount],
            ['label' => 'Classwork', 'short' => 'Modules', 'icon' => 'fa-book-open', 'href' => route('trainee.modules.index'), 'active' => request()->routeIs('trainee.modules.*', 'trainee.quizzes.*', 'trainee.quiz-attempts.*')],
            ['label' => 'Calendar', 'short' => 'Calendar', 'icon' => 'fa-calendar-days', 'href' => route('trainee.schedule'), 'active' => request()->routeIs('trainee.schedule')],
        ] : [
            // Path: resources/views/trainee/layouts/app.blade.php | Label: Pre-approval nav (no LMS / classwork)
            ['label' => 'Calendar', 'short' => 'Calendar', 'icon' => 'fa-calendar-days', 'href' => route('trainee.schedule'), 'active' => request()->routeIs('trainee.schedule')],
        ]);
        $traineeSecondaryNav = $isGraduate ? [
            ['label' => 'Home', 'short' => 'Home', 'icon' => 'fa-house', 'href' => route('trainee.dashboard'), 'active' => request()->routeIs('trainee.dashboard')],
            ['label' => 'Payments', 'short' => 'Payments', 'icon' => 'fa-credit-card', 'href' => route('trainee.payments'), 'active' => request()->routeIs('trainee.payments')],
            ['label' => 'Documents', 'short' => 'Docs', 'icon' => 'fa-folder-open', 'href' => route('trainee.documents'), 'active' => request()->routeIs('trainee.documents')],
        ] : [
            ['label' => 'Home', 'short' => 'Home', 'icon' => 'fa-house', 'href' => route('trainee.dashboard'), 'active' => request()->routeIs('trainee.dashboard')],
            ['label' => 'Payments', 'short' => 'Payments', 'icon' => 'fa-credit-card', 'href' => route('trainee.payments'), 'active' => request()->routeIs('trainee.payments')],
            ['label' => 'Documents', 'short' => 'Docs', 'icon' => 'fa-folder-open', 'href' => route('trainee.documents'), 'active' => request()->routeIs('trainee.documents')],
        ];
        $traineeUnreadNotifications = $authUser?->unreadNotifications()->count() ?? 0;
        $traineeAllNav = collect(array_merge($traineePrimaryNav, $traineeSecondaryNav))->keyBy('label');
        $traineeMobileLabels = $isGraduate
            ? ['Home', 'Career Hub', 'Applications', 'Payments']
            : ($isApprovedTrainee ? ['Home', 'Stream', 'Classwork', 'Payments'] : ['Home', 'Calendar', 'Payments', 'Documents']);
        $traineeMobilePrimary = collect($traineeMobileLabels)
            ->map(fn (string $label) => $traineeAllNav->get($label))
            ->filter()
            ->values()
            ->all();
        $traineeMobileMoreGroups = [
            [
                'label' => $isGraduate ? 'Career & Records' : 'Classroom',
                'items' => collect($traineePrimaryNav)
                    ->reject(fn (array $item) => in_array($item['label'], $traineeMobileLabels, true))
                    ->values()
                    ->all(),
            ],
            [
                'label' => 'My account',
                'items' => array_values(array_filter(array_merge(
                    collect($traineeSecondaryNav)
                        ->reject(fn (array $item) => in_array($item['label'], $traineeMobileLabels, true))
                        ->values()
                        ->all(),
                    [
                        \Illuminate\Support\Facades\Route::has('notifications.index')
                            ? ['label' => 'Notifications', 'icon' => 'message-circle', 'href' => route('notifications.index'), 'active' => request()->routeIs('notifications.*'), 'badge' => $traineeUnreadNotifications]
                            : null,
                        ['label' => 'Settings', 'icon' => 'gear', 'href' => route('account.settings'), 'active' => request()->routeIs('account.settings')],
                        ['label' => 'Help', 'icon' => 'circle-question', 'href' => route('account.help'), 'active' => request()->routeIs('account.help')],
                    ],
                ))),
            ],
        ];
    @endphp

    <aside id="trainee-dashboard-sidebar" class="dashboard-sidebar" data-dashboard-sidebar>
        <div class="dashboard-sidebar-header">
            <div class="dashboard-brand flex-1 min-w-0">
                <img src="{{ asset('assets/images/logoicon.png') }}" alt="MCARE Hub" class="dashboard-brand-mark">
                <span class="min-w-0">
                    <span class="dashboard-brand-title">MCARE Hub</span>
                    <span class="dashboard-brand-subtitle">{{ $isGraduate ? 'Graduate Portal' : 'Trainee Portal' }}</span>
                </span>
            </div>
            <x-dashboard-sidebar-collapse sidebar-id="trainee-dashboard-sidebar" />
        </div>

        <nav class="dashboard-nav" aria-label="{{ $isGraduate ? 'Graduate navigation' : 'Trainee navigation' }}">
            <div>
                <p class="px-3 text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-400">{{ $isGraduate ? 'Career & Records' : 'Classroom' }}</p>
                <div class="mt-2 space-y-1">
                    @foreach ($traineePrimaryNav as $item)
                        <a href="{{ $item['href'] }}" data-dashboard-prefetch data-dashboard-nav-key="trainee-{{ str($item['label'])->slug() }}" class="{{ $navItem }} {{ $item['active'] ? 'is-active' : '' }}" @if($item['active']) aria-current="page" @endif>
                            <x-dashboard-icon :name="$item['icon']" class="dashboard-nav-icon" />
                            <span>{{ $item['label'] }}</span>
                            @if(($item['badge'] ?? 0) > 0)
                                <b class="dashboard-nav-badge">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</b>
                            @endif
                        </a>
                    @endforeach
                </div>
            </div>
            <div>
                <p class="px-3 text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-400">My account</p>
                <div class="mt-2 space-y-1">
                    @foreach ($traineeSecondaryNav as $item)
                        <a href="{{ $item['href'] }}" data-dashboard-prefetch data-dashboard-nav-key="trainee-{{ str($item['label'])->slug() }}" class="{{ $navItem }} {{ $item['active'] ? 'is-active' : '' }}" @if($item['active']) aria-current="page" @endif>
                            <x-dashboard-icon :name="$item['icon']" class="dashboard-nav-icon" />
                            <span>{{ $item['label'] }}</span>
                            @if(($item['badge'] ?? 0) > 0)
                                <b class="dashboard-nav-badge">{{ $item['badge'] > 99 ? '99+' : $item['badge'] }}</b>
                            @endif
                        </a>
                    @endforeach
                </div>
            </div>
        </nav>

        <details class="dashboard-sidebar-footer" data-dashboard-account>
            <summary class="dashboard-account-summary">
                <x-user-avatar :user="auth()->user()" :name="$traineeName" class="dashboard-account-avatar" />
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-bold text-slate-950">{{ $traineeName }}</span>
                    <span class="block text-xs text-slate-500">{{ \App\Support\AccountPortal::roleLabelFor(auth()->user()) }}</span>
                </span>
                <x-dashboard-icon name="chevron-up" class="dashboard-chevron text-xs text-slate-400 transition" />
            </summary>
            <div class="dashboard-account-menu">
                <x-dashboard-account-actions :logout-route="route('logout')" :role-label="$isGraduate ? 'Graduate' : 'Trainee'" />
            </div>
        </details>
    </aside>

    <div class="dashboard-layout">
        <div class="admin-masthead">
            <p class="admin-masthead-kicker">TESDA-Accredited Training and Assessment Center</p>
            <p class="admin-masthead-aside">{{ $isGraduate ? 'Official graduate Career Hub & records' : 'Official trainee learning system · Enrolled learners only' }}</p>
        </div>
        <header class="dashboard-topbar">
            <div class="dashboard-topbar-inner">
                <div class="flex min-w-0 items-center gap-3">
                    <div class="min-w-0">
                        <p class="dashboard-header-kicker">Mission Care Training and Assessment Center</p>
                        <h1 class="dashboard-header-title">
                            <span class="dashboard-title-desktop">{{ $title ?? ($isGraduate ? 'MCARE Graduate' : 'MCARE Trainee') }}</span>
                            <span class="dashboard-title-mobile">{{ str($title ?? ($isGraduate ? 'MCARE Graduate' : 'MCARE Trainee'))->before('|')->trim() }}</span>
                        </h1>
                    </div>
                </div>
                <details class="relative shrink-0 justify-self-end" data-dashboard-account>
                    <summary class="dashboard-account-summary">
                        <x-user-avatar :user="auth()->user()" :name="$traineeName" class="dashboard-account-avatar h-9 w-9" />
                        <span class="hidden max-w-36 truncate sm:block">{{ $traineeName }}</span>
                        <x-dashboard-icon name="chevron-down" class="dashboard-chevron text-xs text-slate-400 transition" />
                    </summary>
                    <div class="absolute right-0 z-50 mt-2 w-56 rounded-xl border border-slate-200 bg-white p-2 shadow-lg">
                        <x-dashboard-account-actions :logout-route="route('logout')" :role-label="$isGraduate ? 'Graduate' : 'Trainee'" />
                    </div>
                </details>
            </div>
        </header>

        <main class="dashboard-main" data-trainee-page>
            @yield('content')
        </main>
        <footer class="admin-colophon">
            <p>Mission Care Training and Assessment Center · Caregiving NC II</p>
            <p>{{ $isGraduate ? 'Official institutional records and graduate placement hub.' : 'Official institutional records. Use of this system is restricted to enrolled MCARE trainees.' }}</p>
        </footer>
    </div>

    <x-dashboard-mobile-navigation
        :primary-items="$traineeMobilePrimary"
        :more-groups="$traineeMobileMoreGroups"
        label="{{ $isGraduate ? 'Mobile graduate navigation' : 'Mobile trainee navigation' }}"
        menu-title="{{ $isGraduate ? 'Graduate destinations' : 'Trainee destinations' }}"
        :role="$isGraduate ? 'graduate' : 'trainee'"
    />

    <dialog class="lms-confirm-dialog" data-lms-confirm-dialog aria-labelledby="lms-confirm-title">
        <form method="dialog" class="lms-confirm-card">
            <span class="lms-confirm-icon" aria-hidden="true">!</span>
            <h2 id="lms-confirm-title">Confirm action</h2>
            <p data-lms-confirm-message>This action cannot be undone.</p>
            <p data-lms-confirm-detail hidden></p>
            <div class="lms-confirm-actions">
                <button value="cancel" class="secondary-action">Cancel</button>
                <button value="confirm" class="lms-danger-action" data-lms-confirm-action>Continue</button>
            </div>
        </form>
    </dialog>
    <x-dashboard-toasts />
</body>
</html>
