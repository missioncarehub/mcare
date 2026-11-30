<?php

namespace App\Notifications;

use App\Support\Notifications\NotificationNormalizer;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AdminOperationsNotification extends Notification
{
    use Queueable;

    /** @param array<string, mixed> $context */
    public function __construct(
        public string $title,
        public string $message,
        public string $url,
        public string $icon = 'bell',
        public string $event = 'operations.update',
        public array $context = [],
        public ?string $category = null,
        public string $priority = 'normal',
        public ?string $dedupeKey = null,
        public string $actionLabel = 'Open',
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        // Operational alerts must appear in the admin portal immediately and
        // must not wait for the separate email queue worker.
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $resolvedCategory = NotificationNormalizer::resolveCategory(self::class, [
            'category' => $this->category,
            'event' => $this->event,
        ]);

        return (new NotificationPayload(
            category: $resolvedCategory,
            event: $this->event,
            title: $this->title,
            message: $this->message,
            url: $this->url,
            stage: 'operations',
            priority: $this->priority,
            actionLabel: $this->actionLabel,
            icon: $this->icon,
            dedupeKey: $this->dedupeKey,
            meta: [
                'context' => $this->context,
            ],
        ))->toArray();
    }
}
