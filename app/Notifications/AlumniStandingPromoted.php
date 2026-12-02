<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AlumniStandingPromoted extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue('mail');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (filled($notifiable->email ?? null)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return (new NotificationPayload(
            category: NotificationCategory::Careers,
            event: 'alumni.standing_promoted',
            title: 'Promoted to Senior Alumni',
            message: 'MCARE has updated your standing to Senior Alumni. You will now receive priority SMS alerts for immediate caregiving opportunities.',
            url: route('trainee.career-hub'),
            stage: 'alumni',
            priority: 'high',
            actionLabel: 'Open Career Hub',
            icon: 'award',
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('MCARE Senior Alumni Standing')
            ->line('Congratulations! MCARE administration has promoted your alumni standing to Senior Alumni.')
            ->line('You are now included in priority SMS notifications for immediate caregiving placements.')
            ->action('Open Career Hub', route('trainee.career-hub'));
    }
}
