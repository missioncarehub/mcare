<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateBatchTorExport;
use App\Models\AdminActivityLog;
use App\Models\BatchDocumentExport;
use App\Models\DocumentAsset;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateVersion;
use App\Models\EnrollmentApplication;
use App\Models\OfficialDocument;
use App\Models\OfficialDocumentDownload;
use App\Models\TrainingBatch;
use App\Services\CompletionEligibilityService;
use App\Services\DocumentStudio\DocumentStudioService;
use App\Services\DocumentStudio\PlaceholderRegistry;
use App\Services\OfficialDocumentManager;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificationController extends Controller
{
    public function index(
        Request $request,
        CompletionEligibilityService $eligibility,
        DocumentStudioService $studio,
        OfficialDocumentManager $manager,
    ): View {
        $validated = $request->validate([
            'batch_id' => ['nullable', 'integer', 'exists:training_batches,id'],
            'schedule' => ['nullable', Rule::in(['AM', 'PM'])],
            'eligibility' => ['nullable', Rule::in(['eligible', 'blocked'])],
            'tab' => ['nullable', Rule::in(['active', 'graduates'])],
        ]);
        $activeTab = ($validated['tab'] ?? 'active') === 'graduates' ? 'graduates' : 'active';
        $filters = collect($validated)->except('tab')->all();

        $activeVersionCache = [];
        $resolveActiveVersion = function (EnrollmentApplication $application, string $type) use ($manager, $studio, &$activeVersionCache): ?DocumentTemplateVersion {
            $programId = $manager->resolveProgramIdForApplication($application);
            $cacheKey = ($programId ?? 'global').':'.$type;
            if (! array_key_exists($cacheKey, $activeVersionCache)) {
                $activeVersionCache[$cacheKey] = $studio->resolveActiveVersion($type, $programId);
            }

            return $activeVersionCache[$cacheKey];
        };

        $records = EnrollmentApplication::query()
            ->with([
                'batch',
                'trainingProgram',
                'officialDocuments' => fn ($query) => $query->with('documentTemplateVersion')->latest('version'),
            ])
            ->where('status', EnrollmentApplication::STATUS_APPROVED)
            ->when($filters['batch_id'] ?? null, fn ($query, $batchId) => $query
                ->where('training_batch_id', $batchId))
            ->when($filters['schedule'] ?? null, fn ($query, $schedule) => $query
                ->where('schedule_preference', $schedule))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->transform(function ($application) use ($eligibility, $resolveActiveVersion) {
                $eval = $eligibility->evaluate($application);
                $eval['can_issue_tor'] = $eligibility->canIssueTor($application, $eval);
                $application->completion_eligibility = $eval;
                $application->active_template_versions = [
                    OfficialDocument::TYPE_COTC => $resolveActiveVersion($application, OfficialDocument::TYPE_COTC),
                    OfficialDocument::TYPE_TOR => $resolveActiveVersion($application, OfficialDocument::TYPE_TOR),
                ];

                return $application;
            });

        if (isset($filters['eligibility'])) {
            $wanted = $filters['eligibility'] === 'eligible';
            $records = $records->filter(
                fn ($application) => $application->completion_eligibility['eligible'] === $wanted
            )->values();
        }

        $graduates = $records
            ->filter(fn ($application) => $application->learning_status === EnrollmentApplication::LEARNING_GRADUATED)
            ->values();
        $activeTrainees = $records
            ->reject(fn ($application) => $application->learning_status === EnrollmentApplication::LEARNING_GRADUATED)
            ->values();

        return view('admin.learning.certificates', [
            'activeTab' => $activeTab,
            'activeTrainees' => $activeTrainees,
            'graduates' => $graduates,
            'filters' => $filters,
            'batches' => TrainingBatch::query()->orderByDesc('year')->orderBy('name')->get(),
            'exports' => BatchDocumentExport::query()
                ->with(['batch', 'requestedBy'])
                ->latest()
                ->take(8)
                ->get(),
        ]);
    }

    public function generate(
        Request $request,
        EnrollmentApplication $enrollmentApplication,
        string $type,
        OfficialDocumentManager $manager,
    ): RedirectResponse {
        $document = $manager->queue($enrollmentApplication, $type, $request->user());

        return $this->documentGenerationRedirect($document, 'generated successfully');
    }

    public function refreshTemplate(
        Request $request,
        OfficialDocument $officialDocument,
        OfficialDocumentManager $manager,
    ): RedirectResponse {
        $document = $manager->refreshUnreleasedWithActiveTemplate($officialDocument, $request->user());

        return $this->documentGenerationRedirect($document, 'updated to the active template design');
    }

    public function release(
        Request $request,
        OfficialDocument $officialDocument,
        OfficialDocumentManager $manager,
    ): RedirectResponse {
        $officialDocument = $manager->syncUnreleasedToActiveTemplate($officialDocument, $request->user());
        $released = $manager->releaseCotc($officialDocument, $request->user());

        if (data_get($released->metadata, 'needs_browser_pdfme_render') === true) {
            return back()
                ->with('saved', 'COTC released. Applying your active Document Studio design...')
                ->with('pending_studio_render_document_id', $released->id);
        }

        return back()->with('saved', 'COTC released. The trainee now has one download.');
    }

    public function renderPayload(
        OfficialDocument $officialDocument,
        OfficialDocumentManager $manager,
        CompletionEligibilityService $eligibility,
    ): JsonResponse {
        $this->assertTorIssuable($officialDocument, $eligibility);
        $officialDocument->loadMissing(['application', 'documentTemplateVersion.template.assets']);
        abort_unless($officialDocument->application, 404);

        if ($officialDocument->status === OfficialDocument::STATUS_GENERATED) {
            $activeVersion = $manager->resolveActiveTemplateVersionFor($officialDocument->application, $officialDocument->type);
            if ($activeVersion && (int) $officialDocument->document_template_version_id !== (int) $activeVersion->id) {
                $officialDocument->update(['document_template_version_id' => $activeVersion->id]);
                $officialDocument->load('documentTemplateVersion.template.assets');
            }
        }

        $version = $officialDocument->documentTemplateVersion;
        if (! $version
            || $version->engine !== DocumentTemplate::ENGINE_PDFME
            || ! $version->verifyChecksum()) {
            return response()->json([
                'message' => 'No valid published PDFme template version is active for this document.',
            ], 422);
        }

        $templateState = is_array($version->editor_state) ? $version->editor_state : [];
        unset($templateState['_asset_integrity']);
        $templateState['document_kind'] = $officialDocument->type;

        $assets = $version->template
            ? $version->template->assets
                ->where('type', '!=', DocumentAsset::TYPE_PDF_SOURCE)
                ->values()
                ->map(fn (DocumentAsset $asset): array => [
                    'id' => $asset->id,
                    'url' => route('admin.document-studio.assets.stream', $asset, false),
                ])
                ->all()
            : [];

        $values = PlaceholderRegistry::resolveForEnrollment(
            $officialDocument->application,
            $officialDocument->type,
            $officialDocument,
        );

        return response()->json([
            'document_id' => $officialDocument->id,
            'document_number' => $officialDocument->document_number,
            'type' => $officialDocument->type,
            'status' => $officialDocument->status,
            'template_version_id' => $version->id,
            'template_version_number' => $version->version_number,
            'templateState' => $templateState,
            'values' => $values,
            'assets' => $assets,
            'storeUrl' => route('admin.learning.documents.store-rendered-pdf', $officialDocument, false),
        ]);
    }

    public function storeRenderedPdf(
        Request $request,
        OfficialDocument $officialDocument,
        OfficialDocumentManager $manager,
        CompletionEligibilityService $eligibility,
    ): JsonResponse {
        $this->assertTorIssuable($officialDocument, $eligibility);
        $validated = $request->validate([
            'pdf' => ['required', 'file', 'max:51200'],
            'template_version_id' => ['required', 'integer', 'min:1'],
        ]);

        $pdfBytes = file_get_contents($request->file('pdf')->getRealPath());
        if (! is_string($pdfBytes)) {
            return response()->json(['message' => 'Could not read uploaded PDF bytes.'], 422);
        }

        $stored = $manager->storeRenderedStudioPdf(
            $officialDocument,
            $pdfBytes,
            (int) $validated['template_version_id'],
            $request->user(),
        );
        $stored->loadMissing('documentTemplateVersion');

        return response()->json([
            'ok' => true,
            'document_id' => $stored->id,
            'document_number' => $stored->document_number,
            'version_number' => $stored->documentTemplateVersion?->version_number,
            'sha256' => $stored->sha256,
        ]);
    }

    public function preview(
        Request $request,
        OfficialDocument $officialDocument,
        OfficialDocumentManager $manager,
        CompletionEligibilityService $eligibility,
    ): StreamedResponse {
        $this->assertTorIssuable($officialDocument, $eligibility);
        $officialDocument = $manager->syncUnreleasedToActiveTemplate($officialDocument, $request->user());
        $officialDocument = $manager->refreshClippedCotcPdf($officialDocument);
        $this->assertAvailable($officialDocument);
        $stream = Storage::disk($officialDocument->storage_disk)->readStream($officialDocument->file_path);
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $officialDocument->document_number.'.pdf',
            ),
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function reissue(
        Request $request,
        EnrollmentApplication $enrollmentApplication,
        string $type,
        OfficialDocumentManager $manager,
    ): RedirectResponse {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);
        $document = $manager->reissue($enrollmentApplication, $type, $request->user(), $validated['reason']);

        return $this->documentGenerationRedirect($document, 'reissued successfully');
    }

    private function documentGenerationRedirect(OfficialDocument $document, string $actionPhrase): RedirectResponse
    {
        if (data_get($document->metadata, 'needs_browser_pdfme_render') === true) {
            return back()
                ->with('saved', strtoupper($document->type).' '.$actionPhrase.' as '.$document->document_number.' — applying your active Document Studio design...')
                ->with('pending_studio_render_document_id', $document->id);
        }

        if (data_get($document->metadata, 'rendered_via_fallback') === true) {
            return back()->with(
                'warning',
                strtoupper($document->type).' was rendered as '.$document->document_number.' using the fallback PDF layout because Document Studio could not render the active template. Review the template in Document Studio or check the server render logs.',
            );
        }

        $document->loadMissing('documentTemplateVersion');
        $versionSuffix = $document->documentTemplateVersion
            ? ' (Document Studio v'.$document->documentTemplateVersion->version_number.')'
            : '';

        return back()->with(
            'saved',
            strtoupper($document->type).' '.$actionPhrase.' as '.$document->document_number.$versionSuffix.'.',
        );
    }

    public function download(
        Request $request,
        OfficialDocument $officialDocument,
        OfficialDocumentManager $manager,
        CompletionEligibilityService $eligibility,
    ): StreamedResponse {
        $this->assertTorIssuable($officialDocument, $eligibility);
        $officialDocument = $manager->syncUnreleasedToActiveTemplate($officialDocument, $request->user());
        $officialDocument = $manager->refreshClippedCotcPdf($officialDocument);
        $this->assertAvailable($officialDocument);

        OfficialDocumentDownload::create([
            'official_document_id' => $officialDocument->id,
            'user_id' => $request->user()->id,
            'actor_role' => 'admin',
            'ip_address' => $request->ip(),
            'user_agent' => str($request->userAgent() ?? '')->limit(1000)->toString(),
            'downloaded_at' => now(),
        ]);
        AdminActivityLog::record($request->user(), 'admin.official-document.downloaded', $officialDocument, [
            'document_number' => $officialDocument->document_number,
            'type' => $officialDocument->type,
        ]);

        return $this->documentDisk($officialDocument->storage_disk)->download(
            $officialDocument->file_path,
            $officialDocument->document_number.'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    private function assertTorIssuable(OfficialDocument $officialDocument, CompletionEligibilityService $eligibility): void
    {
        if ($officialDocument->type !== OfficialDocument::TYPE_TOR) {
            return;
        }

        $officialDocument->loadMissing('application');
        abort_unless($officialDocument->application, 404);
        abort_unless(
            $eligibility->canIssueTor($officialDocument->application),
            403,
            $eligibility->torIssuanceMessage($officialDocument->application),
        );
    }

    private function assertAvailable(OfficialDocument $officialDocument): void
    {
        abort_unless(
            in_array($officialDocument->type, OfficialDocument::supportedTypes(), true)
            && in_array($officialDocument->status, [
                OfficialDocument::STATUS_GENERATED,
                OfficialDocument::STATUS_RELEASED,
                OfficialDocument::STATUS_DOWNLOADED,
            ], true)
            && filled($officialDocument->file_path)
            && Storage::disk($officialDocument->storage_disk)->exists($officialDocument->file_path),
            404,
        );
    }

    public function requestBatchTorExport(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'training_batch_id' => ['required', 'integer', 'exists:training_batches,id'],
        ]);
        $export = BatchDocumentExport::create([
            'training_batch_id' => $validated['training_batch_id'],
            'type' => OfficialDocument::TYPE_TOR,
            'status' => BatchDocumentExport::STATUS_QUEUED,
            'storage_disk' => config('official_documents.disk', 'local'),
            'requested_by_id' => $request->user()->id,
        ]);

        GenerateBatchTorExport::dispatch($export->id);
        AdminActivityLog::record($request->user(), 'admin.tor.batch-export.queued', $export, [
            'training_batch_id' => $export->training_batch_id,
        ]);

        return back()->with('saved', 'Batch TOR export queued. Refresh this page to see its progress.');
    }

    public function downloadBatchExport(
        Request $request,
        BatchDocumentExport $batchDocumentExport,
    ): StreamedResponse {
        abort_unless(
            $batchDocumentExport->isDownloadable()
            && Storage::disk($batchDocumentExport->storage_disk)->exists($batchDocumentExport->file_path),
            404,
        );
        AdminActivityLog::record($request->user(), 'admin.tor.batch-export.downloaded', $batchDocumentExport, [
            'training_batch_id' => $batchDocumentExport->training_batch_id,
        ]);

        return $this->documentDisk($batchDocumentExport->storage_disk)->download(
            $batchDocumentExport->file_path,
            'MCARE-batch-'.$batchDocumentExport->training_batch_id.'-TOR.zip',
            ['Content-Type' => 'application/zip'],
        );
    }

    private function documentDisk(string $disk): FilesystemAdapter
    {
        /** @var FilesystemAdapter $filesystem */
        $filesystem = Storage::disk($disk);

        return $filesystem;
    }
}
