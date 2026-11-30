<?php

namespace App\Services;

use App\Enums\NotificationCategory;
use App\Services\Notifications\NotificationHub;
use Throwable;

class AdminOperationsNotifier
{
    /** @param array<string, mixed> $context */
    public function notify(
        string $title,
        string $message,
        string $url,
        string $icon = 'bell',
        string $event = 'operations.update',
        array $context = [],
        ?NotificationCategory $category = null,
        string $priority = 'normal',
        ?string $dedupeKey = null,
    ): void {
        try {
            app(NotificationHub::class)->notifyAdmins(
                title: $title,
                message: $message,
                url: $url,
                icon: $icon,
                event: $event,
                context: $context,
                category: $category,
                priority: $priority,
                dedupeKey: $dedupeKey,
            );
        } catch (Throwable $exception) {
            // A notification-center failure must not undo an enrollment or
            // payment record that was already accepted by the application.
            report($exception);
        }
    }
}
