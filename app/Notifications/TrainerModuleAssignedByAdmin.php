<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Models\TrainingModule;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TrainerModuleAssignedByAdmin extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public TrainingModule $module,
    ) {
        $this->onQueue('mail');
    }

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
            event: 'lms.trainer_module_assigned',
            title: 'Module assigned: '.$this->module->title,
            message: 'MCARE administration assigned this learning module to you for '.$this->batchLabel().'.',
            url: route('trainer.modules.show', $this->module),
            stage: 'training',
            actionLabel: 'Open module',
            icon: 'book-open',
            meta: [
                'module_id' => $this->module->id,
            ],
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $status = $this->module->is_published ? 'published' : 'saved as a draft';

        return (new MailMessage)
            ->subject('MCARE Module Assigned: '.$this->module->title)
            ->greeting('Hello '.$notifiable->name.',')
            ->line('MCARE administration assigned a learning module to your trainer account.')
            ->line('**'.$this->module->title.'**')
            ->line('Batch: '.$this->batchLabel())
            ->line('Status: '.str($status)->headline())
            ->action('Open Module Hub', route('trainer.modules.show', $this->module))
            ->line('You can review the uploaded lesson file and manage its classwork from the MCARE Trainer portal.')
            ->salutation('MCARE Training Center');
    }

    private function batchLabel(): string
    {
        $batch = $this->module->batch;

        return $batch ? trim($batch->name.' '.$batch->year) : 'the assigned training batch';
    }
}
