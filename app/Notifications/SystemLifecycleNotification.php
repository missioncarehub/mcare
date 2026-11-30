<?php

namespace App\Notifications;

use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SystemLifecycleNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  list<string>  $mailLines
     */
    public function __construct(
        public readonly NotificationPayload $payload,
        public readonly bool $sendMail = false,
        public readonly ?string $mailSubject = null,
        public readonly array $mailLines = [],
    ) {
        $this->onQueue('mail');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($this->sendMail && filled($notifiable->email ?? null)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipientName = ($notifiable->name ?? null) ?: 'MCARE Member';
        $mail = (new MailMessage)
            ->subject($this->mailSubject ?: 'MCARE Update: '.$this->payload->title)
            ->greeting('Hello '.$recipientName.',');

        $lines = $this->mailLines !== [] ? $this->mailLines : [$this->payload->message];
        foreach ($lines as $line) {
            $mail->line($line);
        }

        return $mail
            ->action($this->payload->actionLabel, $this->payload->url)
            ->salutation('MCARE Training Center');
    }
}
