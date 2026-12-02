<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Models\CareerOpportunity;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CareerOpportunityPublished extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public CareerOpportunity $opportunity,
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
        return (new NotificationPayload(
            category: NotificationCategory::Careers,
            event: 'career.opportunity_published',
            title: 'New career available',
            message: $this->opportunity->listingTitle().' · Estimated start '.$this->opportunity->estimated_start_date?->format('M d, Y').'. Open the Career Hub for the approved care summary.',
            url: route('trainee.career-hub'),
            stage: 'alumni',
            actionLabel: 'Open Career Hub',
            icon: 'briefcase',
            meta: [
                'opportunity_id' => $this->opportunity->id,
            ],
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('New MCARE career opportunity: '.$this->opportunity->listingTitle())
            ->line('A privacy-reviewed career is available in the MCARE Career Hub: '.$this->opportunity->listingTitle().'.');

        $details = array_values(array_filter([
            filled($this->opportunity->estimated_salary) ? 'Estimated salary: '.$this->opportunity->estimated_salary : null,
            $this->opportunity->estimated_start_date ? 'Estimated start: '.$this->opportunity->estimated_start_date->format('M d, Y') : null,
        ]));

        if ($details !== []) {
            $mail->line(implode(' · ', $details));
        }

        return $mail->action('Open Career Hub', route('trainee.career-hub'));
    }
}
