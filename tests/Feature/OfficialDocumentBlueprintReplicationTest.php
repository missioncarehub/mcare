<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\DocumentStudio\DocumentStudioRenderer;
use App\Services\DocumentStudio\DocumentStudioService;
use App\Services\DocumentStudio\OfficialBlueprintBuilder;
use App\Services\DocumentStudio\PlaceholderRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OfficialDocumentBlueprintReplicationTest extends TestCase
{
    use RefreshDatabase;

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
}
