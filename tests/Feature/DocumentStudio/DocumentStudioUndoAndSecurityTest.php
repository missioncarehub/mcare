<?php

namespace Tests\Feature\DocumentStudio;

use App\Models\DocumentAsset;
use App\Models\DocumentTemplate;
use App\Models\User;
use App\Services\DocumentStudio\DocumentStudioRenderer;
use App\Support\RolePermissionMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentStudioUndoAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        RolePermissionMatrix::ensureConfigured();
        Storage::fake('local');

        $this->admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($this->admin);
    }

    public function test_editor_renders_undo_and_redo_toolbar_controls(): void
    {
        $template = DocumentTemplate::create([
            'name' => 'Caregiving II Certificate Draft',
            'slug' => 'caregiving-ii-certificate-draft',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'draft_state' => [
                'schema_version' => '1.0',
                'engine' => 'pdfme',
                'page' => ['width_mm' => 279.4, 'height_mm' => 215.9],
                'schemas' => [[
                    [
                        'name' => 'trainee_name',
                        'type' => 'text',
                        'content' => '{{trainee_name}}',
                        'binding' => '{{trainee_name}}',
                        'position' => ['x' => 40, 'y' => 80],
                        'width' => 180,
                        'height' => 18,
                        'fontName' => 'NotoSans',
                        'fontSize' => 24,
                    ],
                ]],
            ],
            'draft_revision' => 1,
            'created_by_id' => $this->admin->id,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.document-studio.edit', $template));

        $response->assertOk();
        $response->assertSee('id="btn-studio-undo"', false);
        $response->assertSee('id="btn-studio-redo"', false);
        $response->assertSee('Undo (Ctrl+Z)', false);
        $response->assertSee('Redo (Ctrl+Y / Ctrl+Shift+Z)', false);
    }

    public function test_double_extension_image_and_pdf_uploads_are_rejected(): void
    {
        $doubleImage = UploadedFile::fake()->image('shell.php.png', 100, 100);
        $this->actingAs($this->admin)
            ->postJson(route('admin.document-studio.assets.upload'), [
                'file' => $doubleImage,
                'type' => DocumentAsset::TYPE_IMAGE,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        $doublePdf = UploadedFile::fake()->createWithContent('payload.exe.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");
        $this->actingAs($this->admin)
            ->postJson(route('admin.document-studio.assets.upload'), [
                'file' => $doublePdf,
                'type' => DocumentAsset::TYPE_PDF_BASE,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_hex_obfuscated_javascript_and_embedded_file_pdfs_are_rejected(): void
    {
        $obfuscatedJsPdf = "%PDF-1.4\n1 0 obj\n<< /S /Java#53cript /JS (app.alert(1)) >>\nendobj\n%%EOF";
        $file1 = UploadedFile::fake()->createWithContent('certificate.pdf', $obfuscatedJsPdf);

        $this->actingAs($this->admin)
            ->postJson(route('admin.document-studio.assets.upload'), [
                'file' => $file1,
                'type' => DocumentAsset::TYPE_PDF_BASE,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        $embeddedFilePdf = "%PDF-1.4\n1 0 obj\n<< /Type /EmbeddedFile >>\nendobj\n%%EOF";
        $file2 = UploadedFile::fake()->createWithContent('embedded.pdf', $embeddedFilePdf);

        $this->actingAs($this->admin)
            ->postJson(route('admin.document-studio.assets.upload'), [
                'file' => $file2,
                'type' => DocumentAsset::TYPE_PDF_BASE,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_png_polyglot_with_embedded_php_is_rejected(): void
    {
        $cleanPng = UploadedFile::fake()->image('logo.png', 80, 80);
        $polyglotBytes = file_get_contents($cleanPng->getRealPath())."\n<?php system(\$_GET['cmd']); ?>";
        $polyglotPath = tempnam(sys_get_temp_dir(), 'polyglot_png_');
        file_put_contents($polyglotPath, $polyglotBytes);

        try {
            $upload = new UploadedFile($polyglotPath, 'logo.png', 'image/png', null, true);

            $this->actingAs($this->admin)
                ->postJson(route('admin.document-studio.assets.upload'), [
                    'file' => $upload,
                    'type' => DocumentAsset::TYPE_IMAGE,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('file');
        } finally {
            @unlink($polyglotPath);
        }
    }

    public function test_extension_spoofed_image_is_rejected_and_clean_png_succeeds(): void
    {
        $realJpeg = UploadedFile::fake()->image('photo.jpg', 80, 80);
        $spoofPath = tempnam(sys_get_temp_dir(), 'spoof_png_');
        copy($realJpeg->getRealPath(), $spoofPath);

        try {
            $spoofed = new UploadedFile($spoofPath, 'spoofed.png', 'image/png', null, true);
            $this->actingAs($this->admin)
                ->postJson(route('admin.document-studio.assets.upload'), [
                    'file' => $spoofed,
                    'type' => DocumentAsset::TYPE_IMAGE,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('file');
        } finally {
            @unlink($spoofPath);
        }

        $cleanPng = UploadedFile::fake()->image('mcare-cert.v2.png', 120, 90);
        $this->actingAs($this->admin)
            ->postJson(route('admin.document-studio.assets.upload'), [
                'file' => $cleanPng,
                'type' => DocumentAsset::TYPE_IMAGE,
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_asset_stream_blocks_path_outside_document_studio_storage(): void
    {
        Storage::disk('local')->put('outside-secret.png', 'secret-bytes');

        $asset = DocumentAsset::create([
            'name' => 'Escaped',
            'type' => DocumentAsset::TYPE_IMAGE,
            'disk' => 'local',
            'file_path' => 'outside-secret.png',
            'mime_type' => 'image/png',
            'file_size' => 12,
            'sha256' => hash('sha256', 'secret-bytes'),
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.document-studio.assets.stream', $asset))
            ->assertNotFound();
    }

    public function test_export_and_preview_enforce_hardened_security_headers(): void
    {
        $template = DocumentTemplate::create([
            'name' => 'Secure Certificate',
            'slug' => 'secure-certificate',
            'document_kind' => DocumentTemplate::KIND_COTC,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'draft_state' => [
                'schema_version' => '1.0',
                'engine' => 'pdfme',
                'page' => ['width_mm' => 279.4, 'height_mm' => 215.9],
                'schemas' => [[
                    [
                        'name' => 'trainee_name',
                        'type' => 'text',
                        'content' => '{{trainee_name}}',
                        'position' => ['x' => 40, 'y' => 80],
                        'width' => 180,
                        'height' => 18,
                    ],
                ]],
            ],
            'draft_revision' => 1,
            'created_by_id' => $this->admin->id,
        ]);

        $exportResponse = $this->actingAs($this->admin)->get(route('admin.document-studio.export', $template));
        $exportResponse->assertOk();
        $this->assertSame('nosniff', $exportResponse->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $exportResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $exportResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('secure-certificate-template.json', (string) $exportResponse->headers->get('Content-Disposition'));

        $mockRenderer = $this->mock(DocumentStudioRenderer::class);
        $mockRenderer->shouldReceive('renderPayloadToPdf')
            ->once()
            ->andReturn("%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF");

        $previewResponse = $this->actingAs($this->admin)->get(route('admin.document-studio.preview', [$template, 'draft' => 1]));
        $previewResponse->assertOk();
        $this->assertSame('nosniff', $previewResponse->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $previewResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $previewResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('secure-certificate-preview.pdf', (string) $previewResponse->headers->get('Content-Disposition'));
    }
}
