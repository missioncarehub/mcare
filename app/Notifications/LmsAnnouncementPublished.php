<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Models\TrainerAnnouncement;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LmsAnnouncementPublished extends Notification
{
    public function __construct(
        public TrainerAnnouncement $announcement,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email)
            ? ['database', 'mail']
            : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return (new NotificationPayload(
            category: NotificationCategory::Classroom,
            event: 'lms.announcement_published',
            title: $this->announcement->title,
            message: str($this->announcement->message)->limit(140)->toString(),
            url: route('trainee.stream'),
            stage: 'training',
            actionLabel: 'Open stream',
            icon: 'bell',
            meta: [
                'announcement_id' => $this->announcement->id,
            ],
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $trainerName = $this->announcement->trainer?->name ?? 'Your Trainer';

        return (new MailMessage)
            ->subject('MCARE Class Announcement: '.$this->announcement->title)
            ->greeting('Hello '.$notifiable->name.',')
            ->line($trainerName.' posted a new classroom update:')
            ->line('**'.$this->announcement->title.'**')
            ->line($this->announcement->message)
            ->action('Open Classroom Stream', route('trainee.stream'))
            ->line('Stay up to date with your class schedule and learning announcements.')
            ->salutation('MCARE Training Center');
    }
}
