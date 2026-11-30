<?php

namespace App\Notifications;

use App\Enums\NotificationCategory;
use App\Models\EnrollmentApplication;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Path: app/Notifications/EnrollmentDocumentsReviseRequestedNotification.php
 * Label: Applicant email notifying that submitted documents need revision.
 *
 * Sent from the admin document-review page whenever the administrator marks
 * one or more enrollment documents as "Needs replacement" and clicks
 * "Request revisions". The email includes a signed link to the applicant's
 * document revision page so they can replace only the flagged files.
 */
class EnrollmentDocumentsReviseRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  list<string>  $documentsNeedingRevision  Human labels of documents flagged for replacement.
     */
    public function __construct(
        public EnrollmentApplication $application,
        public array $documentsNeedingRevision,
        public ?string $remark = null,
    ) {
        $this->onQueue('mail');
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $channels = ['mail'];
        if ($notifiable instanceof \App\Models\User) {
            $channels[] = 'database';
        }

        return $channels;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return (new NotificationPayload(
            category: NotificationCategory::Admissions,
            event: 'enrollment.revision_requested',
            title: 'Enrollment documents need revision',
            message: 'MCARE administration asked you to revise '
                .count($this->documentsNeedingRevision).' enrollment '
                .Str::plural('document', count($this->documentsNeedingRevision))
                .'. Open the document revision page to re-upload only the files marked for replacement.',
            url: route('enrollment.documents.revise', $this->application),
            stage: 'enrollment',
            priority: 'high',
            actionLabel: 'Revise documents',
            icon: 'clipboard-list',
            dedupeKey: 'enrollment-revision:'.$this->application->id,
            meta: [
                'enrollment_application_id' => $this->application->id,
                'documents' => $this->documentsNeedingRevision,
                'remark' => $this->remark,
            ],
        ))->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recipientName = ($notifiable instanceof \App\Models\User ? $notifiable->name : null)
            ?: trim(($this->application->first_name ?? '').' '.($this->application->last_name ?? ''))
            ?: 'Applicant';
        $listLine = $this->documentsNeedingRevision === []
            ? 'One or more of your submitted enrollment documents need to be revised.'
            : 'The following documents need to be re-uploaded: '.implode(', ', $this->documentsNeedingRevision).'.';

        $intro = 'MCARE administration reviewed your enrollment documents and requires revisions before your enrollment can proceed. '
            .$listLine;

        return (new MailMessage)
            ->subject('Please revise your MCARE enrollment documents')
            ->view('mail.enrollment-status', [
                'title' => 'MCARE enrollment: documents need revision',
                'heading' => 'Please revise your enrollment documents',
                'recipientName' => $recipientName,
                'intro' => $intro,
                'enrollmentNumber' => $this->application->enrollment_number,
                'adminNotes' => $this->remark,
                'actionLabel' => 'Open document revision page',
                'actionUrl' => $this->revisionUrl(),
                'secondaryActionLabel' => null,
                'secondaryActionUrl' => null,
                'closing' => 'The link opens a revision page where you can replace only the documents marked Needs replacement. Accepted files stay unchanged.',
            ]);
    }

    public function revisionUrl(): string
    {
        return URL::temporarySignedRoute(
            'enrollment.documents.revise',
            now()->addDays(14),
            ['enrollmentApplication' => $this->application],
        );
    }
}
