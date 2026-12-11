<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\EnrollmentApplication;
use App\Models\PaymentTransaction;
use App\Models\PublicSiteSetting;
use App\Models\TrainingBatch;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\StatementOfAccountPdfService;
use App\Support\RolePermissionMatrix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatementOfAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RolePermissionMatrix::ensureConfigured();
    }

    public function test_soa_pdf_renders_valid_pdf_and_respects_trainee_id_and_signatory_toggles(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);
        $application->update([
            'trainee_id_number' => '2026-0602-052',
            'total_program_fee' => 22150.00,
            'owwa_deduction' => 14500.00,
        ]);

        PaymentTransaction::create([
            'enrollment_application_id' => $application->id,
            'user_id' => $trainee->id,
            'amount' => 2000.00,
            'payment_channel' => 'onsite',
            'transaction_type' => 'downpayment',
            'or_number' => '0138',
            'physical_invoice_number' => '0240',
            'status' => PaymentTransaction::STATUS_VERIFIED,
            'paid_at' => now()->subDays(2),
        ]);

        $service = app(StatementOfAccountPdfService::class);
        $initialRevision = $service->revisionDigest($application);

        // Default toggles are OFF (hidden Trainee ID & hidden Signatories)
        $this->assertFalse(PublicSiteSetting::current()->soaShowTraineeId());
        $this->assertFalse(PublicSiteSetting::current()->soaShowSignatories());

        $pdfOff = $service->generate($application);
        $this->assertStringStartsWith('%PDF-', $pdfOff);
        $this->assertGreaterThan(1500, strlen($pdfOff));

        // Flip both toggle sliders ON via admin AJAX endpoint
        $this->actingAs($admin)
            ->patchJson(route('admin.payment-schedules.soa.settings'), [
                'soa_show_trainee_id' => true,
                'soa_show_signatories' => true,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'soa_show_trainee_id' => true,
                'soa_show_signatories' => true,
            ]);

        $this->assertTrue(PublicSiteSetting::current()->soaShowTraineeId());
        $this->assertTrue(PublicSiteSetting::current()->soaShowSignatories());
        $this->assertNotSame($initialRevision, $service->revisionDigest($application));

        $pdfOn = $service->generate($application);
        $this->assertStringStartsWith('%PDF-', $pdfOn);
        $this->assertGreaterThan(strlen($pdfOff), strlen($pdfOn));
    }

    public function test_soa_calculates_net_amount_due_with_owwa_deduction_and_rejects_excess_owwa(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        $application->update([
            'total_program_fee' => 22150.00,
            'owwa_deduction' => 14500.00,
        ]);

        $this->assertEquals(7650.00, $application->netAmountDue());
        $this->assertEquals(7650.00, $application->remainingBalance());

        PaymentTransaction::create([
            'enrollment_application_id' => $application->id,
            'user_id' => $trainee->id,
            'amount' => 2000.00,
            'payment_channel' => 'onsite',
            'transaction_type' => 'downpayment',
            'or_number' => '0240',
            'physical_invoice_number' => 'INV-0010',
            'status' => PaymentTransaction::STATUS_VERIFIED,
            'paid_at' => now(),
        ]);

        $application->recalculatePaymentStatus();
        $this->assertEquals(2000.00, (float) $application->total_paid_amount);
        $this->assertEquals(5650.00, $application->remainingBalance());
        $this->assertSame(EnrollmentApplication::PAYMENT_PARTIALLY_PAID, $application->payment_status);

        $this->actingAs($admin)
            ->patchJson(route('admin.payment-schedules.particulars.update', $application), [
                'total_program_fee' => 10000.00,
                'owwa_deduction' => 15000.00,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('owwa_deduction');
    }

    public function test_admin_payments_tab_stays_named_payments_and_soa_hub_renders_with_toggles_and_responsive_preview(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        $paymentsIndex = $this->actingAs($admin)->get(route('admin.payment-schedules.index'));
        $paymentsIndex->assertOk();
        $paymentsIndex->assertSee('>Payments<', false);
        $paymentsIndex->assertSee('Statements of Account (SOA)');
        $paymentsIndex->assertSee(route('admin.payment-schedules.soa.index'));

        $soaHub = $this->actingAs($admin)->get(route('admin.payment-schedules.soa.index'));
        $soaHub->assertOk();
        $soaHub->assertSee('id="soa-toggle-trainee-id"', false);
        $soaHub->assertSee('id="soa-toggle-signatories"', false);
        $soaHub->assertSee('data-pdf-auto-media="(min-width: 768px)"', false);
        $soaHub->assertSee('id="btn-open-admin-soa-mobile"', false);
        $soaHub->assertSee('id="admin-soa-mobile-modal"', false);
        $soaHub->assertSee($application->enrollment_number);

        $traineeShow = $this->actingAs($admin)->get(route('admin.learning.trainees.show', $application));
        $traineeShow->assertOk();
        $traineeShow->assertSee('View SOA');
        $traineeShow->assertSee(route('admin.payment-schedules.soa.index', ['application_id' => $application->id]), false);
        $traineeShow->assertSee(route('admin.payment-schedules.soa', $application), false);
    }

    public function test_admin_can_record_and_inline_update_both_or_number_and_physical_invoice_number(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        $this->actingAs($admin)
            ->post(route('admin.payment-schedules.transactions.store', $application), [
                'amount' => 2000.00,
                'transaction_type' => 'downpayment',
                'paid_at' => now()->toDateString(),
                'or_number' => '0240',
                'physical_invoice_number' => '0088',
                'notes' => 'Cash payment at cashier window.',
            ])
            ->assertRedirect()
            ->assertSessionHas('saved');

        $transaction = PaymentTransaction::query()
            ->where('enrollment_application_id', $application->id)
            ->firstOrFail();

        $this->assertSame('0240', $transaction->or_number);
        $this->assertSame('0088', $transaction->physical_invoice_number);
        $this->assertNotNull($transaction->physical_invoice_issued_at);
        $this->assertSame($admin->id, $transaction->physical_invoice_issued_by_id);

        $this->actingAs($admin)
            ->patch(route('admin.payment-schedules.transactions.or-number', $transaction), [
                'or_number' => '0245',
            ])
            ->assertRedirect()
            ->assertSessionHas('saved');

        $this->actingAs($admin)
            ->patch(route('admin.payment-schedules.transactions.physical-invoice', $transaction), [
                'physical_invoice_number' => '0099',
            ])
            ->assertRedirect()
            ->assertSessionHas('saved');

        $transaction->refresh();
        $this->assertSame('0245', $transaction->or_number);
        $this->assertSame('0099', $transaction->physical_invoice_number);
        $this->assertSame('0245', $application->refresh()->payment_receipt_number);
    }

    public function test_admin_particulars_ajax_preserves_existing_trainee_id_when_omitted(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);
        $application->update(['trainee_id_number' => '2026-0602-052']);

        // When Show Trainee ID is OFF, the form omits trainee_id_number; existing value must not be wiped.
        $this->actingAs($admin)
            ->patchJson(route('admin.payment-schedules.particulars.update', $application), [
                'total_program_fee' => 25000.00,
                'owwa_deduction' => 5000.00,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'trainee_id_number' => '2026-0602-052',
                'total_program_fee' => 25000.00,
                'owwa_deduction' => 5000.00,
                'net_amount_due' => 20000.00,
                'remaining_balance' => 20000.00,
            ]);

        $this->assertSame('2026-0602-052', $application->refresh()->trainee_id_number);
    }

    public function test_trainee_payments_shows_transactions_first_desktop_auto_preview_and_phone_click_modal(): void
    {
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        PaymentTransaction::create([
            'enrollment_application_id' => $application->id,
            'user_id' => $trainee->id,
            'amount' => 2000.00,
            'payment_channel' => 'onsite',
            'transaction_type' => 'downpayment',
            'or_number' => 'OR-7711',
            'physical_invoice_number' => 'INV-0412',
            'status' => PaymentTransaction::STATUS_VERIFIED,
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($trainee)->get(route('trainee.payments'));
        $response->assertOk();
        $response->assertSee('OR-7711');
        $response->assertSee('INV-0412');
        $response->assertSee('id="trainee-soa-desktop-viewer"', false);
        $response->assertSee('data-pdf-auto-media="(min-width: 768px)"', false);
        $response->assertSee('id="btn-open-trainee-soa"', false);
        $response->assertSee('id="trainee-soa-modal"', false);
        $response->assertSee('data-pdf-lazy', false);

        // On mobile vertical flow, Payment History & Receipt Ledger appears BEFORE the SOA preview panel
        $html = $response->getContent();
        $ledgerPos = strpos($html, 'Payment History &amp; Receipt Ledger');
        $soaViewerPos = strpos($html, 'id="trainee-soa-desktop-viewer"');
        $soaButtonPos = strpos($html, 'id="btn-open-trainee-soa"');
        $this->assertNotFalse($ledgerPos);
        $this->assertNotFalse($soaViewerPos);
        $this->assertNotFalse($soaButtonPos);
        $this->assertLessThan($soaViewerPos, $ledgerPos);
        $this->assertLessThan($soaButtonPos, $ledgerPos);

        // Revision endpoint returns opaque digest with hardened headers
        $revResponse = $this->actingAs($trainee)
            ->getJson(route('trainee.payments.soa.revision', ['enrollment_id' => $application->id]));
        $revResponse->assertOk()->assertJsonStructure(['revision']);
        $this->assertSame('nosniff', $revResponse->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $revResponse->headers->get('Cache-Control'));
    }

    public function test_graduated_alumni_retains_read_only_soa_access_and_idor_is_blocked(): void
    {
        $graduate = $this->createTrainee();
        $otherTrainee = $this->createTrainee();
        $batch = $this->createBatch();

        $graduatedApp = $this->createApprovedApplication($graduate, $batch);
        $graduatedApp->update(['learning_status' => EnrollmentApplication::LEARNING_GRADUATED]);

        $otherApp = $this->createApprovedApplication($otherTrainee, $batch);

        // Graduate can view read-only payment summary & SOA (no payment submission forms)
        $page = $this->actingAs($graduate)->get(route('trainee.payments'));
        $page->assertOk();
        $page->assertSee('Payment summary');
        $page->assertSee('Statement of Account (SOA)');
        $page->assertDontSee(route('trainee.payments.tickets.store'));
        $page->assertDontSee(route('trainee.payments.checkout'));

        // Graduate can preview & download their SOA PDF with hardened headers
        $preview = $this->actingAs($graduate)
            ->get(route('trainee.payments.soa.preview', ['enrollment_id' => $graduatedApp->id]));
        $preview->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('nosniff', $preview->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));
        $this->assertStringContainsString('inline;', (string) $preview->headers->get('Content-Disposition'));

        $download = $this->actingAs($graduate)
            ->get(route('trainee.payments.soa', ['enrollment_id' => $graduatedApp->id]));
        $download->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('attachment;', (string) $download->headers->get('Content-Disposition'));

        // IDOR protection: cannot access another trainee's enrollment SOA or revision
        $this->actingAs($graduate)
            ->get(route('trainee.payments.soa', ['enrollment_id' => $otherApp->id]))
            ->assertNotFound();
        $this->actingAs($graduate)
            ->get(route('trainee.payments.soa.preview', ['enrollment_id' => $otherApp->id]))
            ->assertNotFound();
        $this->actingAs($graduate)
            ->getJson(route('trainee.payments.soa.revision', ['enrollment_id' => $otherApp->id]))
            ->assertNotFound();
    }

    public function test_document_studio_re_enables_program_specific_soa_and_editor_toggles(): void
    {
        $admin = $this->createAdmin();
        $program = TrainingProgram::create([
            'name' => 'Caregiving NC II',
            'code' => 'CG-SOA-TEST',
            'tuition_fee' => 22000,
        ]);

        $index = $this->actingAs($admin)->get(route('admin.document-studio.index', ['program_id' => $program->id]));
        $index->assertOk();
        $index->assertSee('Statement of Account (SOA)');
        $index->assertSee('Customize Program SOA');

        $soaTemplate = DocumentTemplate::create([
            'name' => 'SOA — Caregiving NC II',
            'slug' => 'soa-caregiving-nc-ii-custom',
            'document_kind' => DocumentTemplate::KIND_SOA,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'training_program_id' => $program->id,
            'draft_revision' => 1,
            'draft_state' => [
                'schema_version' => '1.0',
                'engine' => 'pdfme',
                'page' => ['width_mm' => 215.9, 'height_mm' => 279.4],
                'schemas' => [[
                    ['name' => 'trainee_name', 'type' => 'text', 'content' => '{{trainee_name}}', 'position' => ['x' => 16, 'y' => 50], 'width' => 120, 'height' => 10],
                    ['name' => 'soa_ledger', 'type' => 'table', 'binding' => '{{soa_ledger}}', 'content' => '[]', 'position' => ['x' => 16, 'y' => 110], 'width' => 180, 'height' => 60],
                ]],
            ],
            'created_by_id' => $admin->id,
        ]);

        $editor = $this->actingAs($admin)->get(route('admin.document-studio.edit', $soaTemplate));
        $editor->assertOk();
        $editor->assertSee('id="toggle-soa-editor-trainee-id"', false);
        $editor->assertSee('id="toggle-soa-editor-signatories"', false);
    }

    public function test_soa_pdf_uses_revision_disk_cache_etag_304_and_invalidates_on_transaction_change(): void
    {
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        $service = app(StatementOfAccountPdfService::class);
        $initialRevision = $service->revisionDigest($application);

        // 1st request: unpinned URL generates & caches on disk (miss) and preserves no-store
        $first = $this->actingAs($trainee)
            ->get(route('trainee.payments.soa.preview', ['enrollment_id' => $application->id]));
        $first->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-MCARE-SOA-Cache', 'miss')
            ->assertHeader('ETag', '"'.$initialRevision.'"');
        $this->assertStringContainsString('no-store', (string) $first->headers->get('Cache-Control'));

        // 2nd request with revision-pinned URL: instant server disk cache hit with matching ETag
        $second = $this->actingAs($trainee)
            ->get(route('trainee.payments.soa.preview', [
                'enrollment_id' => $application->id,
                'v' => $initialRevision,
            ]));
        $second->assertOk()
            ->assertHeader('X-MCARE-SOA-Cache', 'hit')
            ->assertHeader('ETag', '"'.$initialRevision.'"');
        $this->assertStringContainsString('private', (string) $second->headers->get('Cache-Control'));
        $this->assertSame($first->getContent(), $second->getContent());

        // 3rd request with matching If-None-Match: 304 Not Modified
        $notModified = $this->actingAs($trainee)
            ->withHeader('If-None-Match', '"'.$initialRevision.'"')
            ->get(route('trainee.payments.soa.preview', [
                'enrollment_id' => $application->id,
                'v' => $initialRevision,
            ]));
        $notModified->assertStatus(304)
            ->assertHeader('ETag', '"'.$initialRevision.'"')
            ->assertHeader('X-MCARE-SOA-Cache', '304');

        // Recording a new transaction immediately changes revision and busts cache cleanly
        PaymentTransaction::create([
            'enrollment_application_id' => $application->id,
            'user_id' => $trainee->id,
            'amount' => 3000.00,
            'transaction_type' => PaymentTransaction::TYPE_INSTALLMENT,
            'payment_channel' => PaymentTransaction::CHANNEL_ONSITE,
            'or_number' => 'OR-CACHE-01',
            'physical_invoice_number' => 'INV-CACHE-01',
            'status' => PaymentTransaction::STATUS_VERIFIED,
            'paid_at' => now(),
        ]);
        $application->recalculatePaymentStatus();
        $application->refresh();

        $nextRevision = $service->revisionDigest($application);
        $this->assertNotSame($initialRevision, $nextRevision);

        $refreshed = $this->actingAs($trainee)
            ->withHeader('If-None-Match', '"'.$initialRevision.'"')
            ->get(route('trainee.payments.soa.preview', [
                'enrollment_id' => $application->id,
                'v' => $nextRevision,
            ]));
        $refreshed->assertOk()
            ->assertHeader('X-MCARE-SOA-Cache', 'miss')
            ->assertHeader('ETag', '"'.$nextRevision.'"');
    }

    public function test_default_soa_uses_official_blueprint_and_custom_soa_renders_via_php_pdfme_without_node(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        $studio = app(\App\Services\DocumentStudio\DocumentStudioService::class);
        $studio->ensureDefaultTemplates();

        $defaultSoa = DocumentTemplate::where('slug', 'default-soa')->firstOrFail();
        $this->assertSame(\App\Services\DocumentStudio\OfficialBlueprintBuilder::SOA_PRESET, $defaultSoa->draft_state['blueprint_preset'] ?? null);
        $this->assertGreaterThan(30, count($defaultSoa->draft_state['schemas'][0] ?? []));

        // Publish a custom program-specific SOA template
        $customSoa = $studio->createTemplate([
            'name' => 'Custom Caregiving SOA',
            'document_kind' => DocumentTemplate::KIND_SOA,
            'engine' => DocumentTemplate::ENGINE_PDFME,
            'training_program_id' => $batch->training_program_id,
            'initial_state' => [
                'schema_version' => '1.0',
                'engine' => DocumentTemplate::ENGINE_PDFME,
                'page' => ['width_mm' => 215.9, 'height_mm' => 279.4],
                'schemas' => [[
                    ['name' => 'custom_banner', 'type' => 'text', 'position' => ['x' => 16, 'y' => 20], 'width' => 183.9, 'height' => 8, 'fontSize' => 13, 'fontName' => 'Montserrat-Bold', 'fontColor' => '#4b1b5f', 'alignment' => 'center', 'content' => 'MCARE CUSTOM PROGRAM SOA 2026'],
                    ['name' => 'trainee_name', 'type' => 'text', 'position' => ['x' => 16, 'y' => 40], 'width' => 180, 'height' => 8, 'fontSize' => 10, 'content' => '{{trainee_name}}'],
                    ['name' => 'soa_ledger', 'type' => 'table', 'binding' => '{{soa_ledger}}', 'content' => '[]', 'position' => ['x' => 16, 'y' => 60], 'width' => 183.9, 'height' => 60],
                    ['name' => 'balance', 'type' => 'text', 'position' => ['x' => 16, 'y' => 135], 'width' => 180, 'height' => 8, 'fontSize' => 10, 'content' => 'Balance: {{outstanding_balance}}'],
                ]],
            ],
        ], $admin);
        $studio->publishVersion($customSoa, 'Custom SOA layout', true, $admin);

        // Simulate shared hosting (Hostinger) without Node.js binary
        config(['official_documents.browsershot.node_binary' => '/nonexistent/node-binary-for-test']);

        // 1. Live SOA PDF renders the custom template accurately via PhpPdfmeSoaRenderer
        $pdfBytes = app(StatementOfAccountPdfService::class)->generate($application);
        $this->assertStringStartsWith('%PDF-', $pdfBytes);
        $plain = $this->extractPlainPdfStrings($pdfBytes);
        $this->assertStringContainsString('MCARE CUSTOM PROGRAM SOA 2026', $plain);
        $this->assertStringContainsString('JUAN DELA CRUZ', $plain);

        // 2. Document Studio Preview renders the exact custom PDFme layout cleanly (200, php-pdfme) instead of 422
        $preview = $this->actingAs($admin)->get(route('admin.document-studio.preview', ['template' => $customSoa, 'fresh' => 1]));
        $preview->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-MCARE-Preview-Renderer', 'php-pdfme');
        $this->assertStringStartsWith('%PDF-', $preview->getContent());
        $this->assertStringContainsString('MCARE CUSTOM PROGRAM SOA 2026', $this->extractPlainPdfStrings($preview->getContent()));
    }

    public function test_mobile_navigation_payments_ledger_soa_hub_and_document_studio_expose_mobile_safe_layouts(): void
    {
        $admin = $this->createAdmin();
        $trainee = $this->createTrainee();
        $batch = $this->createBatch();
        $application = $this->createApprovedApplication($trainee, $batch);

        // 1. Admin SOA Hub: 5-col bottom nav with Payments, grouped More sheet, clean mobile title, pill switches, mobile-first enrollee ordering
        $soaResponse = $this->actingAs($admin)
            ->get(route('admin.payment-schedules.soa.index', ['application_id' => $application->id]))
            ->assertOk()
            ->assertSee('grid-template-columns: repeat(5, minmax(0, 1fr))', false)
            ->assertSee('dashboard-title-mobile', false)
            ->assertSee('dashboard-mobile-menu-group', false)
            ->assertSee('Learning system')
            ->assertSee('Alumni')
            ->assertSee('Configuration')
            ->assertSee('data-soa-switch-track', false)
            ->assertSee('order-1 md:order-2 md:col-span-7 lg:col-span-8 space-y-4', false)
            ->assertSee('order-2 md:order-1 md:col-span-5 lg:col-span-4 space-y-3', false);
        $this->assertSame(2, substr_count($soaResponse->getContent(), 'data-soa-switch-track'));

        // 2. Admin Payments Ledger: mobile enrollee cards + desktop table + separate mobile/desktop filter forms without duplicate input names per form
        $ledgerHtml = $this->actingAs($admin)
            ->get(route('admin.payment-schedules.index'))
            ->assertOk()
            ->assertSee('data-admin-payments-stats', false)
            ->assertSee('id="payment-search-mobile"', false)
            ->assertSee('id="payment-search"', false)
            ->assertSee('class="divide-y divide-slate-200 md:hidden"', false)
            ->assertSee('class="hidden md:block overflow-auto max-h-[72vh]" tabindex="0" role="region" aria-label="Payment schedules table"', false)
            ->getContent();
        $this->assertStringContainsString('Dela Cruz, Juan', $ledgerHtml);
        if (preg_match_all('/<form\b[^>]*data-auto-filter[^>]*>.*?<\/form>/s', $ledgerHtml, $filterForms)) {
            $this->assertCount(2, $filterForms[0], 'Expected separate mobile and desktop filter forms on Admin Payments Ledger.');
            foreach ($filterForms[0] as $formHtml) {
                $this->assertSame(1, substr_count($formHtml, 'name="program_id"'), 'Filter form should not contain duplicate program_id fields.');
            }
        } else {
            $this->fail('Expected two data-auto-filter forms on Admin Payments Ledger.');
        }

        // 3. Active Trainee & Graduate Payments: 5-col active bar, 4-col graduate bar (no wrapping), 1-tap mobile Preview SOA in ledger header
        $this->actingAs($trainee)
            ->get(route('trainee.payments'))
            ->assertOk()
            ->assertSee('grid-template-columns: repeat(5, minmax(0, 1fr))', false)
            ->assertSee('data-open-trainee-soa', false)
            ->assertSee('id="trainee-soa-modal"', false);

        $application->forceFill([
            'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
        ])->save();

        $this->actingAs($trainee->fresh())
            ->get(route('trainee.payments'))
            ->assertOk()
            ->assertSee('grid-template-columns: repeat(5, minmax(0, 1fr))', false)
            ->assertSee('Graduate portal')
            ->assertSee('dashboard-mobile-menu-graduate', false)
            ->assertSee('data-open-trainee-soa', false);

        // 4. Document Studio Index & SOA Editor: scrollable tabs + pill switches protected from admin_official.css radius override
        app(\App\Services\DocumentStudio\DocumentStudioService::class)->ensureDefaultTemplates();
        $defaultSoa = DocumentTemplate::where('slug', 'default-soa')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.document-studio.index'))
            ->assertOk()
            ->assertSee('overflow-x-auto', false)
            ->assertSee('flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between', false);

        $this->actingAs($admin)
            ->get(route('admin.document-studio.edit', $defaultSoa))
            ->assertOk()
            ->assertSee('data-soa-switch-track', false);

        // 5. CSS safeguards: pill switches preserved + safe-area scroll-padding-bottom for fixed mobile bar
        $adminCss = file_get_contents(resource_path('css/admin_official.css'));
        $dashboardCss = file_get_contents(resource_path('css/universal_dashboard_design.css'));
        $this->assertIsString($adminCss);
        $this->assertIsString($dashboardCss);
        $this->assertStringContainsString('[data-soa-switch-track]', $adminCss);
        $this->assertStringContainsString('scroll-padding-bottom', $adminCss);
        $this->assertStringContainsString('env(safe-area-inset-bottom', $dashboardCss);
        $this->assertStringContainsString('.dashboard-mobile-menu-group', $dashboardCss);
    }

    private function extractPlainPdfStrings(string $pdfBytes): string
    {
        $text = $pdfBytes;
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBytes, $matches)) {
            foreach ($matches[1] as $stream) {
                $inflated = @gzuncompress($stream);
                if (is_string($inflated)) {
                    $text .= "\n".$inflated;
                }
            }
        }

        return $text;
    }

    private function createAdmin(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        RolePermissionMatrix::syncUser($admin);

        return $admin;
    }

    private function createTrainee(): User
    {
        $trainee = User::factory()->create(['role' => 'trainee']);
        RolePermissionMatrix::syncUser($trainee);

        return $trainee;
    }

    private function createBatch(): TrainingBatch
    {
        $program = TrainingProgram::firstOrCreate(
            ['code' => 'CG-NCII'],
            [
                'name' => 'Caregiving NC II',
                'tuition_fee' => 22000,
                'is_active' => true,
            ],
        );

        return TrainingBatch::create([
            'training_program_id' => $program->id,
            'name' => 'Batch 2',
            'year' => 2026,
            'status' => 'active',
            'am_capacity' => 25,
            'pm_capacity' => 25,
            'enrollment_starts_at' => now()->subMonths(2),
            'enrollment_ends_at' => now()->addMonth(),
        ]);
    }

    private function createApprovedApplication(User $user, TrainingBatch $batch): EnrollmentApplication
    {
        return EnrollmentApplication::create([
            'user_id' => $user->id,
            'training_program_id' => $batch->training_program_id,
            'training_batch_id' => $batch->id,
            'email' => $user->email,
            'program' => 'Caregiving NC II',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'birth_date' => '1998-05-12',
            'gender' => 'Male',
            'contact_number' => '09180000000',
            'schedule_preference' => 'AM',
            'street' => 'San Jose St.',
            'barangay' => 'Poblacion',
            'city' => 'Naga City',
            'province' => 'Camarines Sur',
            'zip_code' => '4400',
            'educational_attainment' => 'College Graduate',
            'school_name' => 'University of Nueva Caceres',
            'year_graduated' => 2022,
            'birth_certificate_path' => 'enrollment-documents/test/birth-certificate.pdf',
            'education_document_path' => 'enrollment-documents/test/education-document.pdf',
            'good_moral_certificate_path' => 'enrollment-documents/test/good-moral-certificate.pdf',
            'id_photo_path' => 'enrollment-documents/test/id-photo.jpg',
            'signature_path' => 'enrollment-documents/test/signature.png',
            'document_review' => [
                'birth-certificate' => ['status' => 'accepted', 'note' => null],
                'education-document' => ['status' => 'accepted', 'note' => null],
                'good-moral-certificate' => ['status' => 'accepted', 'note' => null],
                'id-photo' => ['status' => 'accepted', 'note' => null],
                'signature' => ['status' => 'accepted', 'note' => null],
            ],
            'documents_reviewed_at' => now(),
            'status' => EnrollmentApplication::STATUS_APPROVED,
            'review_released_at' => now(),
            'total_program_fee' => 22000.00,
            'downpayment_amount' => 2000.00,
            'total_paid_amount' => 0.00,
            'payment_status' => EnrollmentApplication::PAYMENT_ONSITE_PENDING,
            'payment_method' => 'onsite',
        ]);
    }
}
