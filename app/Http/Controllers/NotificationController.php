<?php

namespace App\Http\Controllers;

use App\Enums\NotificationCategory;
use App\Support\AccountPortal;
use App\Support\Notifications\NotificationNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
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
        $availableCategories = NotificationCategory::forRole($user->role, $isGraduate);
        $activeFilter = $request->query('filter') === 'unread' ? 'unread' : 'all';
        $activeCategory = NotificationCategory::tryFrom((string) $request->query('category', ''));

        $totalUnreadCount = $user->unreadNotifications()->count();
        $categoryUnreadCounts = [];
        foreach ($availableCategories as $category) {
            $categoryUnreadCounts[$category->value] = NotificationNormalizer::applyCategoryScope(
                $user->unreadNotifications(),
                $category,
            )->count();
        }

        $query = $user->notifications()->latest();
        if ($activeFilter === 'unread') {
            $query->whereNull('read_at');
        }
        if ($activeCategory !== null) {
            NotificationNormalizer::applyCategoryScope($query, $activeCategory);
        }

        return view('notifications.index', [
            'notifications' => $query->paginate(20)->withQueryString(),
            'availableCategories' => $availableCategories,
            'activeCategory' => $activeCategory,
            'activeFilter' => $activeFilter,
            'totalUnreadCount' => $totalUnreadCount,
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
