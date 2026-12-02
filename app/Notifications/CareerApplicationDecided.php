<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Models\CareerInquiry;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CareerApplicationDecided extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public CareerInquiry $inquiry,
        public string $decision,
    ) {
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
        $career = $this->inquiry->opportunity?->listingTitle() ?? 'the career';
        $selected = $this->decision === 'approved';

        return (new NotificationPayload(
            category: NotificationCategory::Careers,
            event: 'career.application_decided',
            title: $selected
                ? 'Career application approved'
                : ($this->decision === 'rejected' ? 'Career application not approved' : 'Career application not selected'),
            message: $selected
                ? 'MCARE approved your application for '.$career.'. Upload your placement certificate in Career history.'
                : ($this->decision === 'rejected'
                    ? 'Your application for '.$career.' was not approved.'
                    : 'The opening for '.$career.' was filled. Your application was not selected.'),
            url: $selected ? route('trainee.achievements') : route('trainee.applications'),
            stage: 'alumni',
            priority: 'high',
            actionLabel: $selected ? 'Upload certificate' : 'View applications',
            icon: $selected ? 'circle-check' : 'briefcase',
            meta: [
                'inquiry_id' => $this->inquiry->id,
                'opportunity_id' => $this->inquiry->career_opportunity_id,
            ],
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $career = $this->inquiry->opportunity?->listingTitle() ?? 'the career';
        $selected = $this->decision === 'approved';

        $mail = (new MailMessage)
            ->subject($selected ? 'MCARE career application approved' : 'MCARE career application update')
            ->line($selected
                ? 'Your application for '.$career.' was approved. Upload your placement certificate so MCARE can review it.'
                : ($this->decision === 'rejected'
                    ? 'Your application for '.$career.' was not approved.'
                    : 'The opening for '.$career.' was filled. Your application was not selected.'));

        return $mail->action(
            $selected ? 'Open career history' : 'View your applications',
            $selected ? route('trainee.achievements') : route('trainee.applications'),
        );
    }
}
