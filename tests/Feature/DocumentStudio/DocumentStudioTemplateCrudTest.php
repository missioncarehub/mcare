<?php

namespace Tests\Feature\DocumentStudio;

use App\Models\DocumentTemplate;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Support\RolePermissionMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DocumentStudioTemplateCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RolePermissionMatrix::ensureConfigured();
    }

    public function test_admin_can_access_document_studio_index(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $response = $this->actingAs($admin)->get(route('admin.document-studio.index'));

        $response->assertOk();
        $response->assertSee('Document Studio');
        $response->assertSee('COTC');
    }

    public function test_trainer_and_trainee_cannot_access_document_studio(): void
    {
        $trainer = User::factory()->create(['role' => 'trainer']);
        RolePermissionMatrix::syncUser($trainer);

        $this->actingAs($trainer)->get(route('admin.document-studio.index'))->assertForbidden();

        $trainee = User::factory()->create(['role' => 'trainee']);
        RolePermissionMatrix::syncUser($trainee);

        $this->actingAs($trainee)->get(route('admin.document-studio.index'))->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.document-studio.index'))->assertRedirect(route('login'));
    }

    public function test_admin_can_create_new_template(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $program = TrainingProgram::create([
            'name' => 'Caregiving NC II',
            'code' => 'CG-NCII',
            'tuition_fee' => 25000,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.document-studio.store'), [
            'name' => 'Custom Caregiving Certificate',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_FABRIC,
            'training_program_id' => $program->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('document_templates', [
            'name' => 'Custom Caregiving Certificate',
            'document_kind' => 'cotc',
            'engine' => 'fabric',
            'training_program_id' => $program->id,
        ]);
    }

    public function test_admin_can_save_draft_with_optimistic_concurrency(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $template = DocumentTemplate::create([
            'name' => 'Draft Template',
            'slug' => 'draft-template',
            'document_kind' => DocumentTemplate::KIND_GENERAL,
            'engine' => DocumentTemplate::ENGINE_FABRIC,
            'draft_revision' => 1,
            'draft_state' => ['elements' => []],
        ]);

        // Successful save with matching revision 1
        $response = $this->actingAs($admin)->patchJson(route('admin.document-studio.draft.save', $template), [
            'draft_state' => [
                'elements' => [
                    ['id' => '1', 'type' => 'text', 'text' => 'Updated text'],
                ],
            ],
            'draft_revision' => 1,
        ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'draft_revision' => 2,
        ]);

        $template->refresh();
        $this->assertSame(2, $template->draft_revision);
        $this->assertSame('Updated text', $template->draft_state['elements'][0]['text']);

        // Stale save with old revision 1 should trigger concurrency validation conflict
        $conflictResponse = $this->actingAs($admin)->patchJson(route('admin.document-studio.draft.save', $template), [
            'draft_state' => ['elements' => []],
            'draft_revision' => 1,
        ]);

        $conflictResponse->assertStatus(422);
        $conflictResponse->assertJsonValidationErrors(['revision']);
    }

    public function test_admin_can_publish_and_activate_new_version(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $template = DocumentTemplate::create([
            'name' => 'Publishable Template',
            'slug' => 'publishable-template',
            'document_kind' => DocumentTemplate::KIND_TOR,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text'],
                    ['name' => 'training_program', 'type' => 'text'],
                    ['name' => 'tor_competencies', 'type' => 'table'],
                ]],
            ],
        ]);

        $response = $this->actingAs($admin)->postJson(route('admin.document-studio.publish', $template), [
            'changelog' => 'First official publication',
            'make_active' => true,
            'draft_revision' => 1,
        ]);

        $response->assertOk();
        $response->assertJsonStructure([
            'success',
            'version' => ['id', 'version_number', 'sha256'],
        ]);

        $template->refresh();
        $this->assertNotNull($template->active_version_id);
        $version = $template->activeVersion;
        $this->assertSame(1, $version->version_number);
        $this->assertSame('First official publication', $version->changelog);
    }

    public function test_admin_can_export_and_import_template_json(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $template = DocumentTemplate::create([
            'name' => 'Portable Template',
            'slug' => 'portable-template',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'draft_revision' => 1,
            'draft_state' => [
                'elements' => [['id' => 'name', 'type' => 'text', 'binding' => '{{trainee_name}}']],
            ],
        ]);

        // Export
        $exportResponse = $this->actingAs($admin)->get(route('admin.document-studio.export', $template));
        $exportResponse->assertOk();
        $exportedData = $exportResponse->json();
        $this->assertSame('Portable Template', $exportedData['name']);

        // Import
        $file = UploadedFile::fake()->createWithContent(
            'imported_template.json',
            json_encode($exportedData)
        );

        $importResponse = $this->actingAs($admin)->post(route('admin.document-studio.import'), [
            'template_file' => $file,
        ]);

        $importResponse->assertRedirect();
        $this->assertDatabaseHas('document_templates', [
            'name' => 'Portable Template (Imported)',
            'document_kind' => 'cotc',
        ]);
    }

    public function test_working_drafts_tab_filters_untouched_published_and_surfaces_modified_or_unpublished_drafts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $unpublished = DocumentTemplate::create([
            'name' => 'Scratch Certificate Draft',
            'slug' => 'scratch-certificate-draft',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[['name' => 'trainee_name', 'type' => 'text']]],
            ],
        ]);

        $cleanPublished = DocumentTemplate::create([
            'name' => 'Clean Published Certificate',
            'slug' => 'clean-published-certificate',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'is_active' => true,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[['name' => 'trainee_name', 'type' => 'text']]],
            ],
        ]);

        $this->actingAs($admin)->postJson(route('admin.document-studio.publish', $cleanPublished), [
            'changelog' => 'Initial active release',
            'make_active' => true,
            'draft_revision' => 1,
        ])->assertOk();

        $dirtyPublished = DocumentTemplate::create([
            'name' => 'Modified Published Certificate',
            'slug' => 'modified-published-certificate',
            'document_kind' => DocumentTemplate::KIND_TOR,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'is_active' => true,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text'],
                    ['name' => 'training_program', 'type' => 'text'],
                    ['name' => 'tor_competencies', 'type' => 'table'],
                ]],
            ],
        ]);

        $this->actingAs($admin)->postJson(route('admin.document-studio.publish', $dirtyPublished), [
            'changelog' => 'Initial TOR release',
            'make_active' => true,
            'draft_revision' => 1,
        ])->assertOk();

        $dirtyPublished->refresh();
        $this->actingAs($admin)->patchJson(route('admin.document-studio.draft.save', $dirtyPublished), [
            'draft_revision' => $dirtyPublished->draft_revision,
            'draft_state' => [
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text'],
                    ['name' => 'training_program', 'type' => 'text'],
                    ['name' => 'tor_competencies', 'type' => 'table'],
                    ['name' => 'issued_date', 'type' => 'text'],
                ]],
            ],
        ])->assertOk();

        $workingView = $this->actingAs($admin)->get(route('admin.document-studio.index', ['view' => 'drafts']));
        $workingView->assertOk()
            ->assertSee('Scratch Certificate Draft')
            ->assertSee('Unpublished Draft')
            ->assertSee('Modified Published Certificate')
            ->assertSee('Unsaved Edits')
            ->assertDontSee('Clean Published Certificate');

        $allView = $this->actingAs($admin)->get(route('admin.document-studio.index', [
            'view' => 'drafts',
            'draft_scope' => 'all',
        ]));
        $allView->assertOk()
            ->assertSee('Scratch Certificate Draft')
            ->assertSee('Modified Published Certificate')
            ->assertSee('Clean Published Certificate');

        // Also open published index view and published template editor to verify activeVersion eager-loads
        // never select non-existent columns (e.g. published_at) on document_template_versions.
        $this->actingAs($admin)->withoutExceptionHandling()
            ->get(route('admin.document-studio.index', ['view' => 'published']))
            ->assertOk();

        $activePublished = DocumentTemplate::query()
            ->where('is_active', true)
            ->whereNotNull('active_version_id')
            ->firstOrFail();

        $this->actingAs($admin)->withoutExceptionHandling()
            ->get(route('admin.document-studio.edit', $activePublished))
            ->assertOk()
            ->assertSee('id="studio-doc-lifecycle-badge"', false)
            ->assertSee('Published v'.$activePublished->activeVersion->version_number);
    }

    public function test_admin_can_discard_unpublished_draft_but_cannot_delete_published_template(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $unpublished = DocumentTemplate::create([
            'name' => 'Discardable Draft',
            'slug' => 'discardable-draft',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'draft_revision' => 1,
            'draft_state' => ['schemas' => [[]]],
        ]);

        $deleteDraftResponse = $this->actingAs($admin)
            ->from(route('admin.document-studio.edit', $unpublished))
            ->delete(route('admin.document-studio.destroy', $unpublished));
        $deleteDraftResponse->assertRedirect(route('admin.document-studio.index', ['view' => 'drafts']));
        $deleteDraftResponse->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('document_templates', ['id' => $unpublished->id]);

        $published = DocumentTemplate::create([
            'name' => 'Protected Published Template',
            'slug' => 'protected-published-template',
            'document_kind' => DocumentTemplate::KIND_TOR,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'is_active' => true,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text'],
                    ['name' => 'training_program', 'type' => 'text'],
                    ['name' => 'tor_competencies', 'type' => 'table'],
                ]],
            ],
        ]);

        $this->actingAs($admin)->postJson(route('admin.document-studio.publish', $published), [
            'changelog' => 'Locked version',
            'make_active' => true,
            'draft_revision' => 1,
        ])->assertOk();

        $this->actingAs($admin)
            ->delete(route('admin.document-studio.destroy', $published))
            ->assertRedirect()
            ->assertSessionHasErrors('template');

        $this->actingAs($admin)
            ->deleteJson(route('admin.document-studio.destroy', $published))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['template']);

        $this->assertDatabaseHas('document_templates', ['id' => $published->id]);
    }

    public function test_admin_can_reset_modified_published_draft_back_to_active_version(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        $publishedState = [
            'schemas' => [[['name' => 'trainee_name', 'type' => 'text', 'text' => 'Original']]],
        ];

        $template = DocumentTemplate::create([
            'name' => 'Revertable Certificate',
            'slug' => 'revertable-certificate',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'is_active' => true,
            'draft_revision' => 1,
            'draft_state' => $publishedState,
        ]);

        $this->actingAs($admin)->postJson(route('admin.document-studio.publish', $template), [
            'changelog' => 'Baseline v1',
            'make_active' => true,
            'draft_revision' => 1,
        ])->assertOk();

        $template->refresh();
        $dirtyState = [
            'schemas' => [[['name' => 'trainee_name', 'type' => 'text', 'text' => 'Dirty Unsaved Edit']]],
        ];

        $this->actingAs($admin)->patchJson(route('admin.document-studio.draft.save', $template), [
            'draft_revision' => $template->draft_revision,
            'draft_state' => $dirtyState,
        ])->assertOk();

        $resetResponse = $this->actingAs($admin)->post(route('admin.document-studio.reset-draft', $template));
        $resetResponse->assertRedirect();

        $template->refresh();
        $this->assertSame($publishedState, $template->draft_state);

        $this->actingAs($admin)->get(route('admin.document-studio.index', ['view' => 'drafts']))
            ->assertOk()
            ->assertDontSee('Revertable Certificate');
    }

    public function test_download_buttons_deliver_pdf_instead_of_json_and_versions_retains_json_export(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        app(\App\Services\DocumentStudio\DocumentStudioService::class)->ensureDefaultTemplates();

        $draft = DocumentTemplate::create([
            'name' => 'Downloadable PDF Draft',
            'slug' => 'downloadable-pdf-draft',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'is_active' => false,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[['name' => 'trainee_name', 'type' => 'text', 'text' => '{{trainee_name}}']]],
            ],
        ]);

        // Index (published + drafts) and Editor must bind download controls to PDF, never Export JSON
        $publishedHtml = $this->actingAs($admin)
            ->get(route('admin.document-studio.index', ['view' => 'published']))
            ->assertOk()
            ->assertSee('data-document-download=', false)
            ->assertDontSee('title="Export JSON"', false)
            ->getContent();
        $this->assertStringContainsString('download=1', $publishedHtml);

        $draftsHtml = $this->actingAs($admin)
            ->get(route('admin.document-studio.index', ['view' => 'drafts']))
            ->assertOk()
            ->assertSee('Downloadable PDF Draft')
            ->assertSee('data-document-download=', false)
            ->assertDontSee('title="Export JSON"', false)
            ->getContent();
        $this->assertStringContainsString('downloadable-pdf-draft.pdf', $draftsHtml);

        $this->actingAs($admin)
            ->get(route('admin.document-studio.edit', $draft))
            ->assertOk()
            ->assertSee('id="btn-download-pdf"', false)
            ->assertDontSee('title="Export Template JSON"', false);

        // Version History retains an explicit Export JSON button for backup/portability
        $this->actingAs($admin)
            ->get(route('admin.document-studio.versions', $draft))
            ->assertOk()
            ->assertSee(route('admin.document-studio.export', $draft), false)
            ->assertSee('Export JSON');

        // Preview endpoint with ?download=1 returns a PDF attachment, not JSON
        $pdfResponse = $this->actingAs($admin)->get(route('admin.document-studio.preview', [
            'template' => $draft,
            'mode' => 'draft',
            'download' => 1,
        ]));
        $pdfResponse->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $pdfResponse->headers->get('content-type'));
        $disposition = (string) $pdfResponse->headers->get('content-disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString('downloadable-pdf-draft.pdf', $disposition);
        $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());
    }

    public function test_inactive_published_draft_hides_discard_and_studio_icons_have_zero_fallbacks(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        app(\App\Services\DocumentStudio\DocumentStudioService::class)->ensureDefaultTemplates();
        $program = \App\Models\TrainingProgram::query()->firstOrFail();

        $draft = DocumentTemplate::create([
            'name' => 'Inactive Versioned COTC',
            'slug' => 'inactive-versioned-cotc',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'training_program_id' => $program->id,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'is_active' => false,
            'draft_revision' => 1,
            'draft_state' => [
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text', 'content' => '{{trainee_name}}'],
                ]],
            ],
        ]);

        // Before publishing, editor shows #form-discard-draft and clean xmark close buttons (no fallback ? icons inside main content)
        $beforePublishEditor = $this->actingAs($admin)
            ->get(route('admin.document-studio.edit', $draft))
            ->assertOk()
            ->assertSee('id="form-discard-draft"', false)
            ->assertSee('aria-label="Close publish dialog"', false)
            ->assertSee('aria-label="Close upload dialog"', false)
            ->getContent();
        $editorMain = substr($beforePublishEditor, (int) strpos($beforePublishEditor, '<main'));
        $this->assertStringNotContainsString('M9.6 9a2.6 2.6 0 1 1 3.2 2.5', $editorMain, 'Editor main content must not render fallback circle-question icon paths.');

        // Publish WITHOUT setting active (make_active = false), then make a new unsaved draft edit
        $this->actingAs($admin)->postJson(route('admin.document-studio.publish', $draft), [
            'changelog' => 'Staged v1 release',
            'make_active' => false,
            'draft_revision' => 1,
        ])->assertOk();

        $draft->refresh();
        $this->actingAs($admin)->patchJson(route('admin.document-studio.draft.save', $draft), [
            'draft_revision' => $draft->draft_revision,
            'draft_state' => [
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text', 'content' => '{{trainee_name}}'],
                    ['name' => 'release_date', 'type' => 'text', 'content' => '{{release_date}}'],
                ]],
            ],
        ])->assertOk();

        // Active Credentials card and Editor must NOT offer Discard once version history exists
        $publishedIndexHtml = $this->actingAs($admin)
            ->get(route('admin.document-studio.index', ['view' => 'published', 'program_id' => $program->id]))
            ->assertOk()
            ->assertDontSee('action="'.route('admin.document-studio.destroy', $draft).'"', false)
            ->getContent();
        $indexMain = substr($publishedIndexHtml, (int) strpos($publishedIndexHtml, '<main'));
        $this->assertStringNotContainsString('M9.6 9a2.6 2.6 0 1 1 3.2 2.5', $indexMain, 'Studio index main content must not render fallback circle-question icon paths.');

        $this->actingAs($admin)
            ->get(route('admin.document-studio.edit', $draft))
            ->assertOk()
            ->assertDontSee('id="form-discard-draft"', false);

        // Permanent guardrail: every static <x-dashboard-icon name="..."> across resources/views resolves to a defined icon
        $iconComponent = file_get_contents(resource_path('views/components/dashboard-icon.blade.php'));
        preg_match_all("/'([a-z0-9-]+)'\s*=>/", (string) $iconComponent, $definedMatches);
        $definedIcons = array_flip($definedMatches[1] ?? []);

        $missing = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $blade = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/<x-dashboard-icon\s+name="([^"$]+)"/', $blade, $usages)) {
                foreach ($usages[1] as $rawName) {
                    $normalized = (string) preg_replace('/^fa-/', '', $rawName);
                    if (! isset($definedIcons[$normalized])) {
                        $missing[] = $file->getFilename().': '.$normalized;
                    }
                }
            }
        }
        $this->assertSame([], array_values(array_unique($missing)), 'Undefined <x-dashboard-icon> keys found in Blade views.');
    }
}
