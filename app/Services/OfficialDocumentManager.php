<?php

namespace App\Services;

use App\Contracts\OfficialDocumentRenderer;
use App\Enums\NotificationCategory;
use App\Models\AdminActivityLog;
use App\Models\CertificateTemplate;
use App\Models\DocumentTemplateVersion;
use App\Models\EnrollmentApplication;
use App\Models\OfficialDocument;
use App\Models\TraineeCompetencyRecord;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\DocumentStudio\DocumentStudioRenderer;
use App\Services\DocumentStudio\DocumentStudioService;
use App\Services\Notifications\NotificationHub;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class OfficialDocumentManager
{
    public function __construct(
        private readonly CompletionEligibilityService $eligibility,
        private readonly OfficialDocumentRenderer $renderer,
    ) {}

    public function generate(
        EnrollmentApplication $application,
        string $type,
        User $admin,
    ): OfficialDocument {
        $document = $this->generateNow($this->findOrCreateQueued($application, $type, $admin));
        AdminActivityLog::record($admin, 'admin.official-document.generated', $document, [
            'requested_type' => $type,
            'application_id' => $application->id,
            'version' => $document->version,
        ]);

        return $document;
    }

    public function queue(
        EnrollmentApplication $application,
        string $type,
        User $admin,
    ): OfficialDocument {
        $type = $this->validatedType($type);
        $this->assertEligible($application, $type);

        $document = DB::transaction(function () use ($application, $type, $admin): OfficialDocument {
            $current = $this->currentDocumentQuery($application, $type)
                ->lockForUpdate()
                ->first();

            if ($current && $current->status !== OfficialDocument::STATUS_FAILED) {
                return $current;
            }

            return $this->createVersion($application, $type, $admin);
        });

        if ($document->status === OfficialDocument::STATUS_QUEUED) {
            $document = $this->generateNow($document);
        } elseif ($document->status === OfficialDocument::STATUS_GENERATED) {
            $activeVersion = $this->resolveActiveTemplateVersionFor($application, $type);
            if ($activeVersion && (int) $document->document_template_version_id !== (int) $activeVersion->id) {
                $document = $this->refreshUnreleasedWithActiveTemplate($document, $admin);
            } elseif ($document->type === OfficialDocument::TYPE_COTC) {
                $document = $this->refreshClippedCotcPdf($document);
            }
        } elseif ($document->type === OfficialDocument::TYPE_COTC) {
            $document = $this->refreshClippedCotcPdf($document);
        }

        AdminActivityLog::record($admin, 'admin.official-document.generated', $document, [
            'requested_type' => $type,
            'generated_type' => $document->type,
            'application_id' => $application->id,
            'version' => $document->version,
        ]);

        return $document;
    }

    public function findOrCreateQueued(
        EnrollmentApplication $application,
        string $type,
        User $admin,
        ?DocumentTemplateVersion $templateVersion = null,
    ): OfficialDocument {
        $type = $this->validatedType($type);
        $this->assertEligible($application, $type);

        return DB::transaction(function () use ($application, $type, $admin, $templateVersion): OfficialDocument {
            $application = EnrollmentApplication::query()->lockForUpdate()->findOrFail($application->id);
            $this->assertEligible($application, $type);
            $current = $this->currentDocumentQuery($application, $type)
                ->lockForUpdate()
                ->first();

            if ($current && $current->status !== OfficialDocument::STATUS_FAILED && $current->status !== OfficialDocument::STATUS_REVOKED) {
                return $current;
            }

            return $this->createVersion($application, $type, $admin, $templateVersion);
        });
    }

    public function generateForBatch(
        EnrollmentApplication $application,
        string $type,
        User $admin,
    ): OfficialDocument {
        $document = $this->findOrCreateQueued($application, $type, $admin);

        return $this->generateNow($document);
    }

    public function reissue(
        EnrollmentApplication $application,
        string $type,
        User $admin,
        string $reason,
    ): OfficialDocument {
        $type = $this->validatedType($type);
        $this->assertEligible($application, $type);

        $document = DB::transaction(function () use ($application, $type, $admin, $reason): OfficialDocument {
            $current = $this->currentDocumentQuery($application, $type)
                ->lockForUpdate()
                ->first();

            if ($current) {
                $current->update([
                    'status' => OfficialDocument::STATUS_REVOKED,
                    'revoked_at' => now(),
                    'revocation_reason' => $reason,
                ]);
            }

            return $this->createVersion($application, $type, $admin);
        });

        $document = $this->generateNow($document);
        AdminActivityLog::record($admin, 'admin.official-document.reissued', $document, [
            'requested_type' => $type,
            'generated_type' => $document->type,
            'application_id' => $application->id,
            'version' => $document->version,
            'reason' => $reason,
        ]);

        return $document;
    }

    public function refreshUnreleasedWithActiveTemplate(OfficialDocument $document, User $admin): OfficialDocument
    {
        if ($document->status !== OfficialDocument::STATUS_GENERATED) {
            throw ValidationException::withMessages([
                'document' => 'Only unreleased generated documents can be refreshed in place. Use Reissue for released or downloaded documents.',
            ]);
        }

        $document->loadMissing(['application.batch', 'application.trainingProgram']);
        $application = $document->application;
        if (! $application) {
            throw ValidationException::withMessages(['document' => 'Associated enrollment record was not found.']);
        }

        $activeVersion = $this->resolveActiveTemplateVersionFor($application, $document->type);
        if (! $activeVersion) {
            throw ValidationException::withMessages(['template' => 'No active published Document Studio template was found for this program.']);
        }

        $previousVersionId = $document->document_template_version_id;
        $document->update([
            'document_template_version_id' => $activeVersion->id,
            'status' => OfficialDocument::STATUS_QUEUED,
            'generation_error' => null,
        ]);

        $refreshed = $this->generateNow($document->fresh());

        AdminActivityLog::record($admin, 'admin.official-document.template-refreshed', $refreshed, [
            'application_id' => $refreshed->enrollment_application_id,
            'type' => $refreshed->type,
            'previous_template_version_id' => $previousVersionId,
            'new_template_version_id' => $activeVersion->id,
        ]);

        return $refreshed;
    }

    public function storeRenderedStudioPdf(
        OfficialDocument $document,
        string $pdfBytes,
        int $templateVersionId,
        User $admin,
    ): OfficialDocument {
        if (! str_starts_with($pdfBytes, '%PDF-') || strlen($pdfBytes) > 50 * 1024 * 1024) {
            throw ValidationException::withMessages([
                'pdf' => 'The rendered file is not a valid PDF document.',
            ]);
        }

        $stored = DB::transaction(function () use ($document, $pdfBytes, $templateVersionId): OfficialDocument {
            $locked = OfficialDocument::query()->lockForUpdate()->findOrFail($document->id);

            $needsBrowserSync = (bool) data_get($locked->metadata, 'needs_browser_pdfme_render', false)
                || (bool) data_get($locked->metadata, 'rendered_via_fallback', false);

            if ($locked->status !== OfficialDocument::STATUS_GENERATED && ! $needsBrowserSync) {
                throw ValidationException::withMessages([
                    'document' => 'Released or finalized documents cannot be overwritten. Use Reissue to create a new version.',
                ]);
            }

            if ((int) $locked->document_template_version_id !== $templateVersionId) {
                throw ValidationException::withMessages([
                    'template_version_id' => 'The template version changed before the PDF finished rendering. Please retry.',
                ]);
            }

            $disk = $locked->storage_disk ?: (string) config('official_documents.disk', 'local');
            $path = filled($locked->file_path) ? $locked->file_path : $this->documentPath($locked);

            if (! Storage::disk($disk)->put($path, $pdfBytes)) {
                throw new \RuntimeException('The rendered Document Studio PDF could not be stored.');
            }

            $metadata = is_array($locked->metadata) ? $locked->metadata : [];
            unset(
                $metadata['rendered_via_fallback'],
                $metadata['fallback_renderer'],
                $metadata['fallback_reason'],
                $metadata['needs_browser_pdfme_render'],
            );
            $metadata['rendered_by'] = 'browser_pdfme';

            $locked->update([
                'storage_disk' => $disk,
                'file_path' => $path,
                'sha256' => hash('sha256', $pdfBytes),
                'generated_at' => $locked->generated_at ?? now(),
                'generation_error' => null,
                'metadata' => $metadata,
            ]);

            return $locked->fresh();
        });

        AdminActivityLog::record($admin, 'admin.official-document.studio-pdf-stored', $stored, [
            'application_id' => $stored->enrollment_application_id,
            'type' => $stored->type,
            'template_version_id' => $templateVersionId,
            'sha256' => $stored->sha256,
        ]);

        return $stored;
    }

    public function syncUnreleasedToActiveTemplate(OfficialDocument $document, User $admin): OfficialDocument
    {
        if ($document->status !== OfficialDocument::STATUS_GENERATED) {
            return $document;
        }

        $document->loadMissing(['application.batch', 'application.trainingProgram']);
        $application = $document->application;
        if (! $application) {
            return $document;
        }

        $activeVersion = $this->resolveActiveTemplateVersionFor($application, $document->type);
        $wasFallback = (bool) data_get($document->metadata, 'rendered_via_fallback', false);

        if ($activeVersion && ((int) $document->document_template_version_id !== (int) $activeVersion->id || $wasFallback)) {
            return $this->refreshUnreleasedWithActiveTemplate($document, $admin);
        }

        return $document;
    }

    public function resolveProgramIdForApplication(EnrollmentApplication $application): ?int
    {
        $application->loadMissing('batch');
        $programId = $application->training_program_id ?? $application->batch?->training_program_id;
        if ($programId !== null) {
            return (int) $programId;
        }

        $programName = preg_replace('/\s+/', ' ', trim((string) ($application->program ?? ''))) ?? '';
        if ($programName === '') {
            return null;
        }

        $normalized = strtolower($programName);
        $matchedId = TrainingProgram::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normalized])
            ->orWhereRaw('LOWER(TRIM(code)) = ?', [$normalized])
            ->value('id');

        return $matchedId !== null ? (int) $matchedId : null;
    }

    public function resolveActiveTemplateVersionFor(EnrollmentApplication $application, string $type): ?DocumentTemplateVersion
    {
        $programId = $this->resolveProgramIdForApplication($application);

        return app(DocumentStudioService::class)->resolveActiveVersion($type, $programId);
    }

    public function refreshClippedCotcPdf(OfficialDocument $document): OfficialDocument
    {
        if ($document->type !== OfficialDocument::TYPE_COTC) {
            return $document;
        }

        if (! in_array($document->status, [
            OfficialDocument::STATUS_GENERATED,
            OfficialDocument::STATUS_RELEASED,
            OfficialDocument::STATUS_DOWNLOADED,
        ], true)) {
            return $document;
        }

        if (! filled($document->file_path)
            || ! Storage::disk($document->storage_disk)->exists($document->file_path)) {
            return $document;
        }

        $pdf = Storage::disk($document->storage_disk)->get($document->file_path);
        if (! is_string($pdf) || ! $this->cotcPdfIsClippedPortrait($pdf)) {
            return $document;
        }

        $status = $document->status;
        $releasedAt = $document->released_at;
        $downloadedAt = $document->downloaded_at;
        $downloadCount = $document->download_count;

        $document->update([
            'status' => OfficialDocument::STATUS_QUEUED,
            'generation_error' => null,
        ]);

        $generated = $this->generateNow($document->fresh());
        $generated->update([
            'status' => $status,
            'released_at' => $releasedAt,
            'downloaded_at' => $downloadedAt,
            'download_count' => $downloadCount,
        ]);

        return $generated->fresh();
    }

    public function generateNow(OfficialDocument $document): OfficialDocument
    {
        $this->validatedType($document->type);

        $document = DB::transaction(function () use ($document): OfficialDocument {
            $locked = OfficialDocument::query()->lockForUpdate()->findOrFail($document->id);

            if (in_array($locked->status, [
                OfficialDocument::STATUS_GENERATED,
                OfficialDocument::STATUS_RELEASED,
                OfficialDocument::STATUS_DOWNLOADED,
            ], true)) {
                return $locked;
            }

            if ($locked->status === OfficialDocument::STATUS_REVOKED) {
                throw ValidationException::withMessages([
                    'document' => 'A revoked document cannot be generated.',
                ]);
            }

            $locked->update([
                'status' => OfficialDocument::STATUS_GENERATING,
                'generation_error' => null,
            ]);

            return $locked;
        });

        if ($document->status !== OfficialDocument::STATUS_GENERATING) {
            return $document;
        }

        try {
            $metadata = is_array($document->metadata) ? $document->metadata : [];
            unset(
                $metadata['rendered_via_fallback'],
                $metadata['fallback_renderer'],
                $metadata['fallback_reason'],
                $metadata['needs_browser_pdfme_render'],
                $metadata['rendered_by'],
            );
            $document->metadata = $metadata;

            if ($document->document_template_version_id !== null) {
                $pdf = app(DocumentStudioRenderer::class)->render($document);
            } else {
                $pdf = $this->renderer->render($document);
            }
            $disk = $document->storage_disk;
            $path = $this->documentPath($document);

            if (! Storage::disk($disk)->put($path, $pdf)) {
                throw new \RuntimeException('The generated PDF could not be stored.');
            }

            $renderedMetadata = is_array($document->metadata) ? $document->metadata : [];
            if ($document->document_template_version_id !== null
                && ! ($renderedMetadata['rendered_via_fallback'] ?? false)) {
                $renderedMetadata['rendered_by'] = 'server_pdfme';
            }

            $generated = DB::transaction(function () use ($document, $path, $pdf, $renderedMetadata): OfficialDocument {
                $locked = OfficialDocument::query()->lockForUpdate()->findOrFail($document->id);
                $locked->update([
                    'status' => OfficialDocument::STATUS_GENERATED,
                    'file_path' => $path,
                    'sha256' => hash('sha256', $pdf),
                    'generated_at' => now(),
                    'generation_error' => null,
                    'metadata' => $renderedMetadata,
                ]);

                TraineeCompetencyRecord::query()
                    ->where('enrollment_application_id', $locked->enrollment_application_id)
                    ->whereNull('locked_at')
                    ->update(['locked_at' => now()]);

                return $locked->fresh();
            });

            $this->notifyGeneratedDocument($generated);

            return $generated;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            OfficialDocument::query()->whereKey($document->id)->update([
                'status' => OfficialDocument::STATUS_FAILED,
                'generation_error' => str($exception->getMessage())->limit(2000)->toString(),
            ]);

            throw ValidationException::withMessages([
                'document' => 'The official document could not be generated. '.$this->publicRenderError($exception),
            ]);
        }
    }

    public function generateTorForExport(
        EnrollmentApplication $application,
        User $admin,
    ): ?OfficialDocument {
        if (! $this->eligibility->canIssueTor($application)) {
            return null;
        }

        $document = DB::transaction(function () use ($application, $admin): OfficialDocument {
            $current = $this->currentDocumentQuery($application, OfficialDocument::TYPE_TOR)
                ->lockForUpdate()
                ->first();

            return $current ?? $this->createVersion($application, OfficialDocument::TYPE_TOR, $admin);
        });

        return $this->generateNow($document);
    }

    public function releaseCotc(OfficialDocument $document, User $admin): OfficialDocument
    {
        $released = DB::transaction(function () use ($document, $admin): OfficialDocument {
            $locked = OfficialDocument::query()->lockForUpdate()->findOrFail($document->id);

            if ($locked->type !== OfficialDocument::TYPE_COTC
                || $locked->status !== OfficialDocument::STATUS_GENERATED) {
                throw ValidationException::withMessages([
                    'document' => 'Only a generated COTC can be released to a trainee.',
                ]);
            }

            $locked->update([
                'status' => OfficialDocument::STATUS_RELEASED,
                'released_by_id' => $admin->id,
                'released_at' => now(),
            ]);

            return $locked->fresh();
        });

        // Re-render custom Studio templates upon release so {{release_date}}, {{issued_date}}, and live signatory fields match the exact release action timestamp.
        if ($released->document_template_version_id !== null && filled($released->file_path)) {
            try {
                $priorMetadata = is_array($released->metadata) ? $released->metadata : [];
                $releaseProbe = clone $released;
                $probeMeta = $priorMetadata;
                unset($probeMeta['rendered_via_fallback'], $probeMeta['fallback_renderer'], $probeMeta['fallback_reason'], $probeMeta['needs_browser_pdfme_render']);
                $releaseProbe->metadata = $probeMeta;

                $refreshedPdf = app(DocumentStudioRenderer::class)->render($releaseProbe);
                $usedFallbackOnRelease = (bool) data_get($releaseProbe->metadata, 'rendered_via_fallback', false);

                if (! $usedFallbackOnRelease
                    && str_starts_with($refreshedPdf, '%PDF-')
                    && Storage::disk($released->storage_disk)->put($released->file_path, $refreshedPdf)) {
                    $probeMeta['rendered_by'] = 'server_pdfme';
                    $released->forceFill([
                        'sha256' => hash('sha256', $refreshedPdf),
                        'metadata' => $probeMeta,
                    ])->save();
                    $released = $released->fresh();
                } elseif ($usedFallbackOnRelease) {
                    // Never clobber an existing PDFme file on disk with FPDF fallback; trigger browser PDFme sync for exact release date.
                    $updatedMeta = array_merge($priorMetadata, [
                        'needs_browser_pdfme_render' => true,
                    ]);
                    $released->forceFill(['metadata' => $updatedMeta])->save();
                    $released = $released->fresh();
                }
            } catch (\Throwable $exception) {
                Log::warning('Could not refresh custom Studio PDF upon COTC release.', [
                    'document_id' => $released->id,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        AdminActivityLog::record($admin, 'admin.cotc.released', $released, [
            'application_id' => $released->enrollment_application_id,
            'document_number' => $released->document_number,
        ]);

        $this->notifyReleasedCotc($released);

        return $released;
    }

    private function notifyGeneratedDocument(OfficialDocument $document): void
    {
        if ($document->type !== OfficialDocument::TYPE_TOR) {
            return;
        }

        try {
            $document->loadMissing('application.user');
            $recipient = $document->application?->user;
            if (! $recipient) {
                return;
            }

            app(NotificationHub::class)->sendPayload(
                recipients: $recipient,
                payload: new NotificationPayload(
                    category: NotificationCategory::Credentials,
                    event: 'credential.tor_generated',
                    title: 'Official Transcript of Records (TOR) recorded',
                    message: 'Your official Transcript of Records ('.$document->document_number.') has been generated and added to your academic file.',
                    url: route('trainee.documents'),
                    stage: 'graduation',
                    actionLabel: 'View documents',
                    icon: 'file-text',
                    dedupeKey: 'tor-ready:'.$document->enrollment_application_id,
                    meta: [
                        'official_document_id' => $document->id,
                        'document_number' => $document->document_number,
                        'version' => $document->version,
                    ],
                ),
                sendMail: false,
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function notifyReleasedCotc(OfficialDocument $released): void
    {
        try {
            $released->loadMissing('application.user');
            $recipient = $released->application?->user;
            if (! $recipient) {
                return;
            }

            $isReissue = (int) $released->version > 1;

            app(NotificationHub::class)->sendPayload(
                recipients: $recipient,
                payload: new NotificationPayload(
                    category: NotificationCategory::Credentials,
                    event: $isReissue ? 'credential.cotc_reissued' : 'credential.cotc_released',
                    title: $isReissue ? 'Updated Official Certificate (COTC) released' : 'Official Certificate (COTC) released',
                    message: 'Your Certificate of Training Completion ('.$released->document_number.') has been officially released by MCARE and is ready for download.',
                    url: route('trainee.documents'),
                    stage: 'graduation',
                    priority: 'high',
                    actionLabel: 'Download certificate',
                    icon: 'award',
                    dedupeKey: 'cotc-released:'.$released->enrollment_application_id.':v'.$released->version,
                    meta: [
                        'official_document_id' => $released->id,
                        'document_number' => $released->document_number,
                        'version' => $released->version,
                    ],
                ),
                sendMail: true,
                mailSubject: 'MCARE Official Certificate (COTC) Ready for Download',
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function createVersion(
        EnrollmentApplication $application,
        string $type,
        User $admin,
        ?DocumentTemplateVersion $templateVersion = null,
    ): OfficialDocument {
        $lastVersion = OfficialDocument::query()
            ->where('enrollment_application_id', $application->id)
            ->where('type', $type)
            ->max('version') ?? 0;
        $version = $lastVersion + 1;
        $year = $application->batch?->year ?? now()->year;
        $activeTemplate = CertificateTemplate::activeFor($type);

        $programId = $this->resolveProgramIdForApplication($application);
        $activeStudioVersion = $templateVersion ?? app(DocumentStudioService::class)
            ->resolveActiveVersion($type, $programId);
        if ($activeStudioVersion && ($activeStudioVersion->template?->document_kind !== $type
            || ($activeStudioVersion->template->training_program_id
                && $programId !== null
                && (int) $activeStudioVersion->template->training_program_id !== (int) $programId))) {
            throw ValidationException::withMessages(['template' => 'This template does not apply to this enrollment.']);
        }
        $activeStudioVersionId = $activeStudioVersion?->id;

        $prefix = strtoupper((string) config('official_documents.download_name_prefix', 'MCARE'));
        $documentNumber = sprintf(
            '%s-%s-%s-%05d-V%d',
            $prefix,
            strtoupper($type),
            $year,
            $application->id,
            $version,
        );

        return OfficialDocument::create([
            'enrollment_application_id' => $application->id,
            'training_batch_id' => $application->training_batch_id,
            'type' => $type,
            'version' => $version,
            'document_number' => $documentNumber,
            'status' => OfficialDocument::STATUS_QUEUED,
            'storage_disk' => config('official_documents.disk', 'local'),
            'template_version' => $activeTemplate ? 'v'.$activeTemplate->version : (string) config('official_documents.template_version', '1.0'),
            'document_template_version_id' => $activeStudioVersionId,
            'generated_by_id' => $admin->id,
            'metadata' => [
                'eligibility' => $this->eligibility->evaluate($application),
                'trainee_name' => trim("{$application->first_name} {$application->middle_name} {$application->last_name}"),
                'certificate_template_id' => $activeTemplate?->id,
                'certificate_template_version' => $activeTemplate?->version,
                'document_template_version_id' => $activeStudioVersionId,
            ],
        ]);
    }

    private function currentDocumentQuery(EnrollmentApplication $application, string $type)
    {
        return OfficialDocument::query()
            ->where('enrollment_application_id', $application->id)
            ->where('type', $type)
            ->where('status', '!=', OfficialDocument::STATUS_REVOKED)
            ->latest('version');
    }

    private function assertEligible(EnrollmentApplication $application, string $type): void
    {
        $eligibility = $this->eligibility->evaluate($application);

        if ($type === OfficialDocument::TYPE_TOR) {
            if (! $this->eligibility->canIssueTor($application, $eligibility)) {
                throw ValidationException::withMessages([
                    'eligibility' => $this->eligibility->torIssuanceMessage($application, $eligibility),
                ]);
            }

            return;
        }

        if ($eligibility['eligible']) {
            return;
        }

        if ($application->status === EnrollmentApplication::STATUS_APPROVED
            && $application->learning_status === EnrollmentApplication::LEARNING_GRADUATED) {
            return;
        }

        $blocked = collect($eligibility['checks'])
            ->where('passed', false)
            ->pluck('label')
            ->implode(', ');

        throw ValidationException::withMessages([
            'eligibility' => 'Document generation is blocked: '.$blocked.'.',
        ]);
    }

    private function validatedType(mixed $type): string
    {
        return validator(['type' => $type], [
            'type' => ['required', Rule::in(OfficialDocument::supportedTypes())],
        ])->validate()['type'];
    }

    private function cotcPdfIsClippedPortrait(string $pdf): bool
    {
        if (! preg_match('/\/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)\s*\]/', $pdf, $matches)) {
            return false;
        }

        return ((float) $matches[1] + 1) < (float) $matches[2];
    }

    private function documentPath(OfficialDocument $document): string
    {
        return sprintf(
            'official-documents/%s/%d/%s.pdf',
            $document->type,
            $document->training_batch_id ?? 0,
            strtolower($document->document_number),
        );
    }

    private function publicRenderError(Throwable $exception): string
    {
        $message = $exception->getMessage();

        if (str_contains($message, 'command not found')
            || str_contains($message, 'Browser PDF rendering needs Node.js')) {
            return 'This server cannot run the browser PDF engine. Official documents now use the PHP PDF engine after deploy, or set OFFICIAL_DOCUMENT_PDF_ENGINE=fpdf.';
        }

        return str($message)->limit(240)->toString();
    }
}
