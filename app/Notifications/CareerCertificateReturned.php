<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Models\CareerInquiry;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CareerCertificateReturned extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public CareerInquiry $inquiry,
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
        $career = $this->inquiry->opportunity?->listingTitle() ?? 'your career placement';
        $remarks = trim((string) $this->inquiry->certificate_admin_notes);
        $message = 'MCARE returned your placement certificate for '.$career.' for resubmission.'
            .($remarks !== '' ? ' Remarks: '.$remarks : ' Please upload an updated certificate in Career history.');

        return (new NotificationPayload(
            category: NotificationCategory::Careers,
            event: 'career.certificate_returned',
            title: 'Placement certificate needs resubmission',
            message: $message,
            url: route('trainee.achievements'),
            stage: 'alumni',
            priority: 'high',
            actionLabel: 'Resubmit certificate',
            icon: 'file-text',
            meta: [
                'inquiry_id' => $this->inquiry->id,
                'opportunity_id' => $this->inquiry->career_opportunity_id,
            ],
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $career = $this->inquiry->opportunity?->listingTitle() ?? 'your career placement';
        $remarks = trim((string) $this->inquiry->certificate_admin_notes);

        $mail = (new MailMessage)
            ->subject('MCARE placement certificate needs resubmission')
            ->line('MCARE reviewed your placement certificate for '.$career.' and returned it for resubmission.');

        if ($remarks !== '') {
            $mail->line('Admin remarks: '.$remarks);
        }

        return $mail->action('Upload updated certificate', route('trainee.achievements'));
    }
}
