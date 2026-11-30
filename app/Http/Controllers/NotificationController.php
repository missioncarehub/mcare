<?php

namespace App\Http\Controllers;

use App\Enums\NotificationCategory;
use App\Support\AccountPortal;
use App\Support\Notifications\NotificationNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if (! in_array($user?->role, ['admin', 'trainer', 'trainee', 'alumni'], true)) {
            return redirect()->to(AccountPortal::urlFor($user));
        }

        $isGraduate = method_exists($user, 'isGraduate') && $user->isGraduate();
        $activeFilter = $request->query('filter') === 'unread' ? 'unread' : 'all';
        $activeCategory = NotificationCategory::tryFrom((string) $request->query('category', ''));

        $allNotifications = $user->notifications()->latest()->get();

        $totalCount = $allNotifications->count();
        $totalUnreadCount = 0;
        $categoryTotalCounts = [];
        $categoryUnreadCounts = [];

        foreach (NotificationCategory::cases() as $case) {
            $categoryTotalCounts[$case->value] = 0;
            $categoryUnreadCounts[$case->value] = 0;
        }

        /** @var array<string, NotificationCategory> $resolvedById */
        $resolvedById = [];

        foreach ($allNotifications as $notification) {
            $data = is_array($notification->data) ? $notification->data : [];
            $resolved = NotificationNormalizer::resolveCategory($notification->type, $data);
            $resolvedById[(string) $notification->getKey()] = $resolved;

            $categoryTotalCounts[$resolved->value]++;
            if ($notification->read_at === null) {
                $totalUnreadCount++;
                $categoryUnreadCounts[$resolved->value]++;
            }
        }

        $availableCategories = NotificationCategory::forRole($user->role, $isGraduate);
        foreach (NotificationCategory::cases() as $case) {
            if (($categoryTotalCounts[$case->value] ?? 0) > 0 && ! in_array($case, $availableCategories, true)) {
                $availableCategories[] = $case;
            }
        }

        $filtered = $allNotifications->filter(function (DatabaseNotification $notification) use ($activeFilter, $activeCategory, $resolvedById): bool {
            if ($activeFilter === 'unread' && $notification->read_at !== null) {
                return false;
            }

            if ($activeCategory !== null) {
                $resolved = $resolvedById[(string) $notification->getKey()] ?? NotificationCategory::Operations;
                if ($resolved !== $activeCategory) {
                    return false;
                }
            }

            return true;
        })->values();

        $perPage = 20;
        $currentPage = max(1, Paginator::resolveCurrentPage('page'));
        $paginated = new LengthAwarePaginator(
            items: $filtered->forPage($currentPage, $perPage)->values(),
            total: $filtered->count(),
            perPage: $perPage,
            currentPage: $currentPage,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'query' => $request->query(),
            ],
        );

        return view('notifications.index', [
            'notifications' => $paginated,
            'availableCategories' => $availableCategories,
            'activeCategory' => $activeCategory,
            'activeFilter' => $activeFilter,
            'totalCount' => $totalCount,
            'totalUnreadCount' => $totalUnreadCount,
            'categoryTotalCounts' => $categoryTotalCounts,
            'categoryUnreadCounts' => $categoryUnreadCounts,
        ]);
    }

    public function open(Request $request, DatabaseNotification $notification): RedirectResponse
    {
        $this->ensureOwnedBy($request, $notification);

        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        $data = is_array($notification->data) ? $notification->data : [];

        return redirect()->to(
            NotificationNormalizer::safeRedirectUrl(
                is_string($data['url'] ?? null) ? $data['url'] : null,
                $request->user(),
            )
        );
    }

    public function markRead(Request $request, DatabaseNotification $notification): RedirectResponse
    {
        $this->ensureOwnedBy($request, $notification);
        $notification->markAsRead();

        return back()->with('saved', 'Notification marked as read.');
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        // The relationship scopes this update to the current signed-in account.
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('saved', 'All notifications marked as read.');
    }

    private function ensureOwnedBy(Request $request, DatabaseNotification $notification): void
    {
        abort_unless(
            $request->user()->notifications()->whereKey($notification->getKey())->exists(),
            404
        );
    }
}
