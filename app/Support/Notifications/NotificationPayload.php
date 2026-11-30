<?php

namespace App\Support\Notifications;

use App\Enums\NotificationCategory;

final readonly class NotificationPayload
{
    public const VERSION = 2;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public NotificationCategory $category,
        public string $event,
        public string $title,
        public string $message,
        public string $url,
        public string $stage = 'operations',
        public string $priority = 'normal',
        public string $actionLabel = 'Open',
        public string $icon = 'bell',
        public ?string $dedupeKey = null,
        public array $meta = [],
    ) {}

    /**
     * Convert into the canonical database notification array while preserving
     * domain keys at the top level for backward compatibility.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $canonical = [
            'version' => self::VERSION,
            'category' => $this->category->value,
            'stage' => $this->stage,
            'event' => $this->event,
            'priority' => in_array($this->priority, ['normal', 'high', 'urgent'], true) ? $this->priority : 'normal',
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
            'action_label' => $this->actionLabel,
            'icon' => $this->icon,
            'dedupe_key' => $this->dedupeKey,
            'meta' => $this->meta,
        ];

        foreach ($this->meta as $key => $value) {
            if (is_string($key) && ! array_key_exists($key, $canonical)) {
                $canonical[$key] = $value;
            }
        }

        return $canonical;
    }
}
