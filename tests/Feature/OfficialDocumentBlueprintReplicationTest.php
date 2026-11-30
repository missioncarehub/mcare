<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\EnrollmentApplication;
use App\Models\OfficialDocument;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\DocumentStudio\DocumentStudioRenderer;
use App\Services\DocumentStudio\DocumentStudioService;
use App\Services\DocumentStudio\OfficialBlueprintBuilder;
use App\Services\DocumentStudio\PlaceholderRegistry;
use App\Services\OfficialDocumentManager;
use App\Support\RolePermissionMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesLmsTestData;
use Tests\TestCase;

class OfficialDocumentBlueprintReplicationTest extends TestCase
{
    use CreatesLmsTestData, RefreshDatabase;

    public function test_caregiving_nc_ii_cotc_and_tor_blueprints_are_ready_and_render_valid_pdfs(): void
    {
        Storage::fake('local');

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();

        $cotc = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->with(['activeVersion', 'assets'])
            ->firstOrFail();

        $tor = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_TOR)
            ->where('training_program_id', $nc2->id)
            ->with(['activeVersion', 'assets'])
            ->firstOrFail();

        $this->assertSame(OfficialBlueprintBuilder::COTC_PRESET, $cotc->draft_state['blueprint_preset'] ?? null);
        $this->assertSame('/assets/cotc-base-template.pdf', $cotc->draft_state['base_pdf_url'] ?? null);
        $this->assertTrue($studio->auditTemplate($cotc)['is_ready_for_issuance']);
        $this->assertTrue($cotc->assets->contains('name', 'official-logo'));
        $this->assertTrue($cotc->assets->contains('name', 'tesda-accredited-logo'));

        $this->assertSame(OfficialBlueprintBuilder::TOR_PRESET, $tor->draft_state['blueprint_preset'] ?? null);
        $this->assertSame('/assets/tor-base-template.pdf', $tor->draft_state['base_pdf_url'] ?? null);
        $this->assertTrue($studio->auditTemplate($tor)['is_ready_for_issuance']);
        $this->assertTrue($tor->assets->contains('name', 'official-logo'));

        $renderer = app(DocumentStudioRenderer::class);

        $cotcPdf = $renderer->renderVersionToPdf($cotc->activeVersion, PlaceholderRegistry::samplePayload('cotc'));
        $torPdf = $renderer->renderVersionToPdf($tor->activeVersion, PlaceholderRegistry::samplePayload('tor'));

        $this->assertStringStartsWith('%PDF-', $cotcPdf);
        $this->assertStringStartsWith('%PDF-', $torPdf);
        $this->assertGreaterThan(5000, strlen($cotcPdf));
        $this->assertGreaterThan(5000, strlen($torPdf));
    }

    public function test_admin_can_apply_official_blueprint_to_an_existing_template(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['role' => 'admin']);
        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $tor = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_TOR)
            ->where('training_program_id', $nc2->id)
            ->firstOrFail();

        // Simulate an older custom draft state without the official blueprint preset
        $tor->update([
            'draft_revision' => 5,
            'draft_state' => [
                'schema_version' => '1.0',
                'engine' => DocumentTemplate::ENGINE_PDFME,
                'page' => ['size' => 'a4', 'orientation' => 'portrait', 'width_mm' => 210.0, 'height_mm' => 297.0],
                'schemas' => [[
                    ['name' => 'custom_text', 'type' => 'text', 'position' => ['x' => 15, 'y' => 15], 'width' => 100, 'height' => 10, 'content' => '{{trainee_name}}'],
                ]],
            ],
        ]);

        // Auto-upgrade must NOT clobber manually edited templates
        $studio->ensureProgramSpecificTemplates($nc2);
        $this->assertNull($tor->fresh()->draft_state['blueprint_preset'] ?? null);

        // Explicit admin click on "MCARE Original" applies and publishes the authentic TOR layout
        $this->actingAs($admin)
            ->post(route('admin.document-studio.apply-official-blueprint', $tor), ['publish' => '1'])
            ->assertRedirect(route('admin.document-studio.edit', $tor));

        $updated = $tor->fresh(['activeVersion']);
        $this->assertSame(OfficialBlueprintBuilder::TOR_PRESET, $updated->draft_state['blueprint_preset'] ?? null);
        $this->assertSame(OfficialBlueprintBuilder::TOR_PRESET, $updated->activeVersion?->editor_state['blueprint_preset'] ?? null);
    }

    public function test_legacy_enrollment_without_training_program_id_resolves_to_program_specific_cotc_and_tor_templates(): void
    {
        Storage::fake('local');

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $batch = $this->lmsBatch(['training_program_id' => null]);
        ['application' => $enrollment] = $this->lmsTrainee($batch, [
            'training_program_id' => null,
            'program' => 'Caregiving NC II',
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        $manager = app(OfficialDocumentManager::class);
        $this->assertSame($nc2->id, $manager->resolveProgramIdForApplication($enrollment));

        $cotcVersion = $manager->resolveActiveTemplateVersionFor($enrollment, OfficialDocument::TYPE_COTC);
        $torVersion = $manager->resolveActiveTemplateVersionFor($enrollment, OfficialDocument::TYPE_TOR);

        $this->assertSame($nc2->id, $cotcVersion?->template?->training_program_id);
        $this->assertSame($nc2->id, $torVersion?->template?->training_program_id);
    }

    public function test_unreleased_document_with_older_template_shows_update_action_and_refreshes_to_active_version(): void
    {
        Storage::fake('local');
        RolePermissionMatrix::ensureConfigured();

        $admin = $this->lmsUser('admin');
        RolePermissionMatrix::syncUser($admin);

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $cotcTemplate = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->firstOrFail();
        $v1 = $cotcTemplate->activeVersion;

        $batch = $this->lmsBatch(['training_program_id' => $nc2->id]);
        ['application' => $enrollment] = $this->lmsTrainee($batch, [
            'training_program_id' => $nc2->id,
            'program' => 'Caregiving NC II',
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        $document = app(OfficialDocumentManager::class)->queue($enrollment, OfficialDocument::TYPE_COTC, $admin);
        $this->assertSame($v1->id, $document->document_template_version_id);
        $this->assertSame(OfficialDocument::STATUS_GENERATED, $document->status);

        // Publish a newer active version on Caregiving NC II COTC
        $v2 = $studio->publishVersion($cotcTemplate->fresh(), 'Updated layout v2', true, $admin);
        $this->assertNotSame($v1->id, $v2->id);

        // Training Records page keeps the layout clean (no Active issuance templates panel)
        // while flagging Older design + Update to latest design on the trainee's row
        $this->actingAs($admin)
            ->get(route('admin.learning.certificates', ['tab' => 'graduates']))
            ->assertOk()
            ->assertDontSee('Active issuance templates')
            ->assertSee('Older design')
            ->assertSee('Update to latest design');

        // Document Studio editor hides the MCARE Original button for now while focusing on dynamic templates
        $this->actingAs($admin)
            ->get(route('admin.document-studio.edit', $cotcTemplate))
            ->assertOk()
            ->assertDontSee('MCARE Original');

        // Clicking "Update to latest design" refreshes unreleased PDF in place to v2
        $this->actingAs($admin)
            ->post(route('admin.learning.documents.refresh-template', $document))
            ->assertRedirect()
            ->assertSessionHas('saved');

        $refreshed = $document->fresh();
        $this->assertSame($v2->id, $refreshed->document_template_version_id);
        $this->assertSame(OfficialDocument::STATUS_GENERATED, $refreshed->status);
        $this->assertTrue(Storage::disk($refreshed->storage_disk)->exists($refreshed->file_path));
        $this->assertStringStartsWith('%PDF-', Storage::disk($refreshed->storage_disk)->get($refreshed->file_path));

        // Publishing v3 and clicking Review PDF (preview) automatically syncs unreleased document to v3
        $v3 = $studio->publishVersion($cotcTemplate->fresh(), 'Updated layout v3', true, $admin);
        $this->actingAs($admin)
            ->get(route('admin.learning.documents.preview', $refreshed))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame($v3->id, $refreshed->fresh()->document_template_version_id);
    }

    public function test_refresh_template_rejects_already_released_documents(): void
    {
        Storage::fake('local');
        RolePermissionMatrix::ensureConfigured();

        $admin = $this->lmsUser('admin');
        RolePermissionMatrix::syncUser($admin);

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $cotcTemplate = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->firstOrFail();

        $batch = $this->lmsBatch(['training_program_id' => $nc2->id]);
        ['application' => $enrollment] = $this->lmsTrainee($batch, [
            'training_program_id' => $nc2->id,
            'program' => 'Caregiving NC II',
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        $manager = app(OfficialDocumentManager::class);
        $document = $manager->queue($enrollment, OfficialDocument::TYPE_COTC, $admin);
        $manager->releaseCotc($document, $admin);

        $studio->publishVersion($cotcTemplate->fresh(), 'Updated layout v2', true, $admin);

        $this->actingAs($admin)
            ->post(route('admin.learning.documents.refresh-template', $document))
            ->assertSessionHasErrors('document');
    }

    public function test_render_payload_and_store_rendered_pdf_bridge_syncs_browser_pdfme_design_for_trainees(): void
    {
        Storage::fake('local');
        RolePermissionMatrix::ensureConfigured();

        $admin = $this->lmsUser('admin');
        RolePermissionMatrix::syncUser($admin);

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $cotcTemplate = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->firstOrFail();
        $cotcVersion = $cotcTemplate->activeVersion;

        $batch = $this->lmsBatch(['training_program_id' => $nc2->id]);
        ['application' => $enrollment] = $this->lmsTrainee($batch, [
            'training_program_id' => $nc2->id,
            'program' => 'Caregiving NC II',
            'first_name' => 'Kevin',
            'last_name' => 'Ortega',
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        $manager = app(OfficialDocumentManager::class);
        $cotc = $manager->queue($enrollment, OfficialDocument::TYPE_COTC, $admin);

        // Simulate shared hosting where server Node fell back to FPDF
        $cotc->update([
            'metadata' => [
                'rendered_via_fallback' => true,
                'fallback_renderer' => 'fpdf',
                'needs_browser_pdfme_render' => true,
            ],
        ]);

        // 1. Render payload returns the active published PDFme schema + authoritative trainee values
        $payloadResponse = $this->actingAs($admin)
            ->getJson(route('admin.learning.documents.render-payload', $cotc))
            ->assertOk()
            ->assertJsonPath('document_id', $cotc->id)
            ->assertJsonPath('template_version_id', $cotcVersion->id)
            ->assertJsonPath('templateState.document_kind', 'cotc')
            ->assertJsonPath('values.trainee_name', 'KEVIN ORTEGA');

        $this->assertNotEmpty($payloadResponse->json('templateState.schemas'));

        // 2. Uploading the browser-rendered PDFme PDF replaces the fallback file and clears fallback flags
        $fakePdfmeBytes = '%PDF-1.7 browser rendered pdfme cotc for kevin ortega';
        $uploadedPdf = UploadedFile::fake()->createWithContent('MCARE-COTC.pdf', $fakePdfmeBytes);

        $this->actingAs($admin)
            ->postJson(route('admin.learning.documents.store-rendered-pdf', $cotc), [
                'pdf' => $uploadedPdf,
                'template_version_id' => $cotcVersion->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('version_number', $cotcVersion->version_number);

        $stored = $cotc->fresh();
        $this->assertSame($fakePdfmeBytes, Storage::disk($stored->storage_disk)->get($stored->file_path));
        $this->assertSame(hash('sha256', $fakePdfmeBytes), $stored->sha256);
        $this->assertSame('browser_pdfme', data_get($stored->metadata, 'rendered_by'));
        $this->assertNull(data_get($stored->metadata, 'rendered_via_fallback'));
        $this->assertNull(data_get($stored->metadata, 'needs_browser_pdfme_render'));

        // 3. Rejects invalid non-PDF uploads
        $badUpload = UploadedFile::fake()->createWithContent('fake.pdf', 'NOT A REAL PDF');
        $this->actingAs($admin)
            ->postJson(route('admin.learning.documents.store-rendered-pdf', $stored), [
                'pdf' => $badUpload,
                'template_version_id' => $cotcVersion->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pdf');

        // 4. Rejects overwriting an already finalized released document
        $stored->update(['status' => OfficialDocument::STATUS_RELEASED, 'released_at' => now()]);
        $anotherPdf = UploadedFile::fake()->createWithContent('overwrite.pdf', '%PDF-1.7 attempt');
        $this->actingAs($admin)
            ->postJson(route('admin.learning.documents.store-rendered-pdf', $stored), [
                'pdf' => $anotherPdf,
                'template_version_id' => $cotcVersion->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('document');
    }
}
