<?php

namespace App\Services\Notifications;

use App\Enums\NotificationCategory;
use App\Models\User;
use App\Notifications\AdminOperationsNotification;
use App\Notifications\SystemLifecycleNotification;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Throwable;

class NotificationHub
{
    /**
     * Dispatch a notification cleanly:
     * - Preserves Laravel Notification::fake() compatibility for tests.
     * - Writes in-app database notifications synchronously (never blocked by mail queue lag)
     *   with optional unread deduplication via dedupe_key.
     * - Queues or dispatches outbound channels (mail) without risking caller transactions.
     *
     * @param  object|iterable<object>  $recipients
     */
    public function send(object|iterable $recipients, Notification $notification, ?string $dedupeKey = null): int
    {
        $list = is_iterable($recipients) ? $recipients : [$recipients];
        $dispatcher = app(NotificationDispatcher::class);

        if ($dispatcher instanceof NotificationFake) {
            $targets = [];
            foreach ($list as $recipient) {
                if ($recipient !== null) {
                    $targets[] = $recipient;
                }
            }
            if ($targets !== []) {
                $dispatcher->send($targets, $notification);
            }

            return count($targets);
        }

        $delivered = 0;

        foreach ($list as $recipient) {
            if ($recipient === null) {
                continue;
            }

            try {
                $channels = method_exists($notification, 'via')
                    ? (array) $notification->via($recipient)
                    : ['database'];
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            if ($channels === []) {
                continue;
            }

            $wroteAny = false;

            if (in_array('database', $channels, true)) {
                try {
                    if ($recipient instanceof User && $this->coalesceUnread($recipient, $notification, $dedupeKey)) {
                        $wroteAny = true;
                    } else {
                        $dispatcher->sendNow([$recipient], clone $notification, ['database']);
                        $wroteAny = true;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            $outboundChannels = array_values(array_diff($channels, ['database']));
            if ($outboundChannels !== []) {
                try {
                    $this->dispatchOutbound($dispatcher, $recipient, clone $notification, $outboundChannels);
                    $wroteAny = true;
                } catch (Throwable $exception) {
                    report($exception);
                }
            }

            if ($wroteAny) {
                $delivered++;
            }
        }

        return $delivered;
    }

    /**
     * Send a standardized SystemLifecycleNotification from a NotificationPayload.
     *
     * @param  object|iterable<object>  $recipients
     * @param  list<string>  $mailLines
     */
    public function sendPayload(
        object|iterable $recipients,
        NotificationPayload $payload,
        bool $sendMail = false,
        ?string $mailSubject = null,
        array $mailLines = [],
    ): int {
        return $this->send(
            $recipients,
            new SystemLifecycleNotification(
                payload: $payload,
                sendMail: $sendMail,
                mailSubject: $mailSubject,
                mailLines: $mailLines,
            ),
            $payload->dedupeKey,
        );
    }

    /**
     * Broadcast an operational notification to all administrator accounts.
     *
     * @param  array<string, mixed>  $context
     */
    public function notifyAdmins(
        string $title,
        string $message,
        string $url,
        string $icon = 'bell',
        string $event = 'operations.update',
        array $context = [],
        ?NotificationCategory $category = null,
        string $priority = 'normal',
        ?string $dedupeKey = null,
    ): int {
        $admins = User::query()->where('role', 'admin')->get();
        if ($admins->isEmpty()) {
            return 0;
        }

        return $this->send(
            $admins,
            new AdminOperationsNotification(
                title: $title,
                message: $message,
                url: $url,
                icon: $icon,
                event: $event,
                context: $context,
                category: $category?->value,
                priority: $priority,
                dedupeKey: $dedupeKey,
            ),
            $dedupeKey,
        );
    }

    private function coalesceUnread(User $recipient, Notification $notification, ?string $explicitDedupeKey): bool
    {
        if (! method_exists($notification, 'toDatabase')) {
            return false;
        }

        $data = $notification->toDatabase($recipient);
        if (! is_array($data)) {
            return false;
        }

        $key = $explicitDedupeKey ?? ($data['dedupe_key'] ?? null);
        if (! is_string($key) || trim($key) === '') {
            return false;
        }

        $existing = $recipient->unreadNotifications()
            ->latest()
            ->limit(100)
            ->get()
            ->first(fn ($item): bool => is_array($item->data) && ($item->data['dedupe_key'] ?? null) === $key);

        if (! $existing) {
            $data['dedupe_key'] = $key;
            $data['occurrences'] = 1;
            $recipient->notifications()->create([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'type' => $notification::class,
                'data' => $data,
                'read_at' => null,
            ]);

            return true;
        }

        $previousData = is_array($existing->data) ? $existing->data : [];
        $occurrences = max(1, (int) ($previousData['occurrences'] ?? 1)) + 1;
        $merged = array_merge($previousData, $data, [
            'dedupe_key' => $key,
            'occurrences' => $occurrences,
        ]);

        $existing->forceFill([
            'data' => $merged,
            'created_at' => now(),
            'updated_at' => now(),
        ])->save();

        return true;
    }

    /**
     * @param  list<string>  $outboundChannels
     */
    private function dispatchOutbound(
        NotificationDispatcher $dispatcher,
        object $recipient,
        Notification $notification,
        array $outboundChannels,
    ): void {
        if ($notification instanceof ShouldQueue) {
            $job = (new SendQueuedNotifications($recipient, $notification, $outboundChannels))
                ->onConnection($notification->connection ?? null)
                ->onQueue($notification->queue ?? 'mail');

            app(BusDispatcher::class)->dispatch($job);

            return;
        }

        $dispatcher->sendNow([$recipient], $notification, $outboundChannels);
    }
}
