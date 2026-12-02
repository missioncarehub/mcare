<?php

namespace Tests\Feature\DocumentStudio;

use App\Models\DocumentAsset;
use App\Models\DocumentTemplate;
use App\Models\EnrollmentApplication;
use App\Models\OfficialDocument;
use App\Models\TrainingProgram;
use App\Services\DocumentStudio\AssetSecurityService;
use App\Services\DocumentStudio\DocumentStudioService;
use App\Services\OfficialDocumentManager;
use App\Support\RolePermissionMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesLmsTestData;
use Tests\TestCase;

class DocumentStudioDraftSwitchSimulationTest extends TestCase
{
    use CreatesLmsTestData, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RolePermissionMatrix::ensureConfigured();
        Storage::fake('local');
    }

    public function test_repeatedly_switching_published_drafts_back_and_forth_generates_cotc_without_errors(): void
    {
        $admin = $this->lmsUser('admin');
        RolePermissionMatrix::syncUser($admin);

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $templateA = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->with('activeVersion')
            ->firstOrFail();
        $versionA1 = $templateA->activeVersion;

        $batch = $this->lmsBatch(['training_program_id' => $nc2->id]);
        ['application' => $kevin] = $this->lmsTrainee($batch, [
            'training_program_id' => $nc2->id,
            'program' => 'Caregiving NC II',
            'first_name' => 'Kevin',
            'last_name' => 'Ortega',
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);
        ['application' => $maria] = $this->lmsTrainee($batch, [
            'training_program_id' => $nc2->id,
            'program' => 'Caregiving NC II',
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ]);

        // Round 1: Generate COTC for Kevin on Template A v1
        $this->actingAs($admin)
            ->post(route('admin.learning.documents.generate', [$kevin, OfficialDocument::TYPE_COTC]))
            ->assertRedirect()
            ->assertSessionHas('saved');

        $kevinCotc = OfficialDocument::query()
            ->where('enrollment_application_id', $kevin->id)
            ->where('type', OfficialDocument::TYPE_COTC)
            ->sole();
        $this->assertSame($versionA1->id, $kevinCotc->document_template_version_id);
        $this->assertStringStartsWith('%PDF-', Storage::disk($kevinCotc->storage_disk)->get($kevinCotc->file_path));

        // Round 2: Start Draft B from Template A, upload custom background & logo, edit text, and Publish Draft B
        $startBResponse = $this->actingAs($admin)
            ->post(route('admin.document-studio.start-draft', $templateA))
            ->assertRedirect();

        $draftB = DocumentTemplate::query()->whereKeyNot($templateA->id)
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->latest('id')
            ->firstOrFail();
        $startBResponse->assertRedirect(route('admin.document-studio.edit', $draftB));

        $bgAsset = app(AssetSecurityService::class)->storeUploadedFile(
            UploadedFile::fake()->image('custom-cert-bg.png', 1200, 900),
            DocumentAsset::TYPE_IMAGE,
            $draftB->id,
            $admin,
        );
        $stateB = $draftB->draft_state;
        $stateB['background_asset_id'] = $bgAsset->id;
        unset($stateB['base_pdf_url']);
        $stateB['schemas'][0][] = [
            'name' => 'draft_b_badge',
            'type' => 'text',
            'position' => ['x' => 20, 'y' => 15],
            'width' => 120,
            'height' => 10,
            'fontSize' => 14,
            'content' => 'DRAFT B EDITION - {{trainee_name}}',
        ];

        $this->actingAs($admin)
            ->postJson(route('admin.document-studio.publish', $draftB), [
                'draft_state' => $stateB,
                'draft_revision' => $draftB->draft_revision,
                'make_active' => true,
                'changelog' => 'Switch active COTC to Draft B',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $draftB->refresh();
        $versionB1 = $draftB->activeVersion;
        $this->assertTrue($draftB->is_active);
        $this->assertFalse($templateA->fresh()->is_active);
        $this->assertSame(1, DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->where('is_active', true)
            ->count());

        // Kevin's unreleased COTC automatically syncs to Draft B v1 on preview without errors
        $previewB = $this->actingAs($admin)
            ->get(route('admin.learning.documents.preview', $kevinCotc))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $previewB->streamedContent());
        $this->assertSame($versionB1->id, $kevinCotc->fresh()->document_template_version_id);

        // Fresh generation & release for Maria uses Draft B v1 cleanly
        $this->actingAs($admin)
            ->post(route('admin.learning.documents.generate', [$maria, OfficialDocument::TYPE_COTC]))
            ->assertRedirect()
            ->assertSessionHas('saved');
        $mariaCotc = OfficialDocument::query()
            ->where('enrollment_application_id', $maria->id)
            ->where('type', OfficialDocument::TYPE_COTC)
            ->sole();
        $this->assertSame($versionB1->id, $mariaCotc->document_template_version_id);
        app(OfficialDocumentManager::class)->releaseCotc($mariaCotc, $admin);
        $this->assertSame(OfficialDocument::STATUS_RELEASED, $mariaCotc->fresh()->status);

        // Round 3: Start Draft C from Draft B (verify name doesn't accumulate duplicate "— Draft" suffixes) and Publish Draft C
        $this->actingAs($admin)
            ->post(route('admin.document-studio.start-draft', $draftB))
            ->assertRedirect();

        $draftC = DocumentTemplate::query()
            ->whereNotIn('id', [$templateA->id, $draftB->id])
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertStringNotContainsString('— Draft — Draft', $draftC->name);

        $stateC = $draftC->draft_state;
        $stateC['schemas'][0][] = [
            'name' => 'draft_c_marker',
            'type' => 'text',
            'position' => ['x' => 20, 'y' => 25],
            'width' => 140,
            'height' => 10,
            'fontSize' => 12,
            'content' => 'DRAFT C EDITION',
        ];

        $this->actingAs($admin)
            ->postJson(route('admin.document-studio.publish', $draftC), [
                'draft_state' => $stateC,
                'draft_revision' => $draftC->draft_revision,
                'make_active' => true,
                'changelog' => 'Switch active COTC to Draft C',
            ])
            ->assertOk();

        $versionC1 = $draftC->fresh()->activeVersion;
        $this->assertFalse($draftB->fresh()->is_active);
        $this->assertTrue($draftC->fresh()->is_active);

        // Browser PDFme bridge (render-payload + store-rendered-pdf) seamlessly tracks Draft C
        $payloadC = $this->actingAs($admin)
            ->getJson(route('admin.learning.documents.render-payload', $kevinCotc))
            ->assertOk()
            ->assertJsonPath('template_version_id', $versionC1->id);
        $this->assertNotEmpty($payloadC->json('assets'));

        $browserBytesC = '%PDF-1.7 browser rendered draft C for kevin';
        $this->actingAs($admin)
            ->postJson(route('admin.learning.documents.store-rendered-pdf', $kevinCotc), [
                'pdf' => UploadedFile::fake()->createWithContent('draft-c.pdf', $browserBytesC),
                'template_version_id' => $versionC1->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertSame($versionC1->id, $kevinCotc->fresh()->document_template_version_id);

        // Round 4: Switch BACK to Template A v1 via activateVersion!
        $this->actingAs($admin)
            ->post(route('admin.document-studio.versions.activate', [$templateA, $versionA1]))
            ->assertRedirect()
            ->assertSessionHas('saved');

        $this->assertTrue($templateA->fresh()->is_active);
        $this->assertFalse($draftB->fresh()->is_active);
        $this->assertFalse($draftC->fresh()->is_active);
        $this->assertSame(1, DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_COTC)
            ->where('training_program_id', $nc2->id)
            ->where('is_active', true)
            ->count());

        // Kevin's unreleased COTC switches cleanly BACK to Template A v1 with zero errors
        $this->actingAs($admin)
            ->post(route('admin.learning.documents.refresh-template', $kevinCotc))
            ->assertRedirect()
            ->assertSessionHas('saved');
        $this->assertSame($versionA1->id, $kevinCotc->fresh()->document_template_version_id);
        $this->assertStringStartsWith('%PDF-', Storage::disk($kevinCotc->storage_disk)->get($kevinCotc->fresh()->file_path));

        // Maria's already-released COTC stayed pinned on Draft B v1 until Reissued; Reissue immediately picks up active Template A v1
        $this->assertSame($versionB1->id, $mariaCotc->fresh()->document_template_version_id);
        $this->actingAs($admin)
            ->post(route('admin.learning.documents.reissue', [$maria, OfficialDocument::TYPE_COTC]), [
                'reason' => 'Reissuing with switched active published template design',
            ])
            ->assertRedirect()
            ->assertSessionHas('saved');

        $mariaReissued = OfficialDocument::query()
            ->where('enrollment_application_id', $maria->id)
            ->where('type', OfficialDocument::TYPE_COTC)
            ->latest('version')
            ->firstOrFail();
        $this->assertSame(2, $mariaReissued->version);
        $this->assertSame($versionA1->id, $mariaReissued->document_template_version_id);
        $this->assertStringStartsWith('%PDF-', Storage::disk($mariaReissued->storage_disk)->get($mariaReissued->file_path));
    }

    public function test_switching_tor_drafts_back_and_forth_preserves_table_and_generates_clean_pdfs(): void
    {
        $admin = $this->lmsUser('admin');
        RolePermissionMatrix::syncUser($admin);

        $studio = app(DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $nc2 = TrainingProgram::query()->where('code', 'CAREGIVING-NC-II')->firstOrFail();
        $torA = DocumentTemplate::query()
            ->where('document_kind', DocumentTemplate::KIND_TOR)
            ->where('training_program_id', $nc2->id)
            ->with('activeVersion')
            ->firstOrFail();
        $torA1 = $torA->activeVersion;

        // Clone TOR Draft B, edit header label, publish Draft B
        $this->actingAs($admin)
            ->post(route('admin.document-studio.start-draft', $torA))
            ->assertRedirect();

        $torB = DocumentTemplate::query()
            ->whereKeyNot($torA->id)
            ->where('document_kind', DocumentTemplate::KIND_TOR)
            ->where('training_program_id', $nc2->id)
            ->latest('id')
            ->firstOrFail();

        $stateB = $torB->draft_state;
        $stateB['schemas'][0][] = [
            'name' => 'tor_custom_note',
            'type' => 'text',
            'position' => ['x' => 15, 'y' => 270],
            'width' => 180,
            'height' => 6,
            'fontSize' => 8,
            'content' => 'Custom TOR Draft B Footer',
        ];

        $this->actingAs($admin)
            ->postJson(route('admin.document-studio.publish', $torB), [
                'draft_state' => $stateB,
                'draft_revision' => $torB->draft_revision,
                'make_active' => true,
                'changelog' => 'Publish TOR Draft B',
            ])
            ->assertOk();

        $torB1 = $torB->fresh()->activeVersion;
        $this->assertSame($torB1->id, $studio->resolveActiveVersion(DocumentTemplate::KIND_TOR, $nc2->id)?->id);

        // Preview TOR Draft B renders valid PDF
        $pdfB = $this->actingAs($admin)
            ->get(route('admin.document-studio.preview', ['template' => $torB, 'version_id' => $torB1->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfB);

        // Switch back to TOR A v1 and verify preview renders cleanly again
        $this->actingAs($admin)
            ->post(route('admin.document-studio.versions.activate', [$torA, $torA1]))
            ->assertRedirect();

        $this->assertSame($torA1->id, $studio->resolveActiveVersion(DocumentTemplate::KIND_TOR, $nc2->id)?->id);
        $pdfA = $this->actingAs($admin)
            ->get(route('admin.document-studio.preview', ['template' => $torA, 'version_id' => $torA1->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfA);
    }
}
