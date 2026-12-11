<?php

namespace Tests\Feature\Lms;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesLmsTestData;
use Tests\TestCase;

class LmsResponsiveRenderingTest extends TestCase
{
    use CreatesLmsTestData;
    use RefreshDatabase;

    public function test_shared_dialog_backdrop_handler_ignores_clicks_from_file_controls(): void
    {
        $script = file_get_contents(resource_path('js/app.js'));

        $this->assertIsString($script);
        $this->assertStringContainsString('if (event.target !== dialog) return;', $script);
    }

    public function test_mobile_quiz_footer_cannot_cover_activity_file_controls(): void
    {
        $css = file_get_contents(resource_path('css/universal_dashboard_design.css'));

        $this->assertIsString($css);
        $this->assertStringContainsString('.universal-dashboard .lms-activity-file-input', $css);
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 700px\).*?\.universal-dashboard \.lms-sticky-submit \{.*?position: static;.*?bottom: auto;/s',
            $css,
        );
    }

    public function test_quiz_builder_cards_are_square_and_do_not_cover_the_form(): void
    {
        $css = file_get_contents(resource_path('css/admin_official.css'));

        $this->assertIsString($css);
        $this->assertStringContainsString('[data-quiz-builder] .lms-builder-section', $css);
        $this->assertMatchesRegularExpression(
            '/\[data-quiz-builder\] \.lms-sticky-submit \{[^}]*position: static;[^}]*bottom: auto;/s',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\[data-quiz-builder\] \.lms-builder-section,[^}]*border-radius: 0;/s',
            $css,
        );
        $this->assertStringContainsString('.lms-quiz-overview', $css);
        $this->assertDoesNotMatchRegularExpression(
            '/\[data-quiz-builder\][^{]*\.lms-quiz-overview \{[^}]*border-radius: 1[26]px;/',
            $css,
        );
        $this->assertMatchesRegularExpression(
            '/\[data-quiz-builder\] \.primary-action,[^}]*border-radius: 0 !important;/',
            $css,
        );
        $this->assertStringContainsString('.lms-quiz-taking-page', $css);

        $takingCss = file_get_contents(resource_path('css/universal_dashboard_design.css'));
        $this->assertIsString($takingCss);
        $this->assertMatchesRegularExpression(
            '/\.lms-quiz-taking-page \.lms-answer-option \{[^}]*border: 0;[^}]*background: transparent;/s',
            $takingCss,
        );
        $this->assertMatchesRegularExpression(
            '/@media \(max-width: 700px\).*?\.lms-quiz-taking-page \.lms-sticky-submit \{.*?flex-direction: column;/s',
            $takingCss,
        );
        $this->assertStringContainsString('.lms-take-question-heading', $takingCss);
    }

    public function test_trainer_lms_pages_expose_stable_mobile_safe_structure(): void
    {
        $trainer = $this->lmsUser('trainer');
        $trainer->forceFill(['avatar_url' => 'https://example.test/trainer-avatar.jpg'])->save();

        $this->actingAs($trainer)
            ->get(route('trainer.stream'))
            ->assertOk()
            ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1.0">', false)
            ->assertSee('data-lms-stream', false)
            ->assertSee('data-lms-role="trainer"', false)
            ->assertSee('data-announcement-composer', false)
            ->assertSee('https://example.test/trainer-avatar.jpg', false)
            ->assertSee('data-dashboard-mobile-menu-open="dashboard-mobile-menu-trainer"', false)
            ->assertSee('Teaching Day')
            ->assertSee('Competency Records')
            ->assertSee('Certificates')
            ->assertSee('Reports');

        $this->actingAs($trainer)
            ->get(route('trainer.resources'))
            ->assertOk()
            ->assertSee('data-lms-classwork', false)
            ->assertSee('id="module-creator-dialog"', false)
            ->assertSee('id="quiz-creator-dialog"', false)
            ->assertSee('lms-workflow-dialog is-landscape', false)
            ->assertSee('data-dashboard-dialog', false)
            ->assertSee('PDF or image')
            ->assertSee('.pdf,.jpg,.jpeg,.png,.webp,.gif', false)
            ->assertDontSee('PPTX, Video')
            ->assertDontSee('data-classwork-tab="all"', false)
            ->assertDontSee('Attached Assessments');

        $this->actingAs($trainer)
            ->get(route('trainer.assessments'))
            ->assertRedirect(route('trainer.resources'));
    }

    public function test_trainee_stream_and_quiz_pages_expose_mobile_safe_structure(): void
    {
        $batch = $this->lmsBatch();
        ['user' => $trainee] = $this->lmsTrainee($batch);
        $trainee->forceFill(['avatar_url' => 'https://example.test/trainee-avatar.jpg'])->save();

        $this->actingAs($trainee)
            ->get(route('trainee.stream'))
            ->assertOk()
            ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1.0">', false)
            ->assertSee('data-lms-stream', false)
            ->assertSee('data-lms-role="trainee"', false)
            ->assertSee('data-dashboard-mobile-menu-open="dashboard-mobile-menu-trainee"', false)
            ->assertSee('https://example.test/trainee-avatar.jpg', false)
            ->assertSee('Home')
            ->assertSee('Payments')
            ->assertSee('Documents');

        $this->actingAs($trainee)
            ->get(route('trainee.quizzes.index'))
            ->assertRedirect(route('trainee.modules.index'));
    }

    public function test_trainee_payments_page_exposes_mobile_safe_structure(): void
    {
        $batch = $this->lmsBatch();
        ['user' => $trainee] = $this->lmsTrainee($batch);

        $this->actingAs($trainee)
            ->get(route('trainee.payments'))
            ->assertOk()
            ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1.0">', false)
            ->assertSee('data-trainee-page', false)
            ->assertSee('data-trainee-payments', false)
            ->assertSee('data-trainee-stat-cards', false)
            ->assertSee('data-trainee-stat-card', false)
            ->assertSee('data-trainee-stat-icon', false)
            ->assertSee('data-trainee-stat-body', false)
            ->assertSee('grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4', false)
            ->assertSee('grid-cols-1 gap-6 md:grid-cols-12', false)
            ->assertSee('Generate On-Site Payment Ticket')
            ->assertSee('Receipt Ledger');

        $css = file_get_contents(resource_path('css/admin_official.css'));
        $this->assertIsString($css);
        $this->assertStringContainsString('[data-trainee-payments] .dashboard-stat-value', $css);
        $this->assertStringContainsString('[data-trainee-page]', $css);
        $this->assertStringContainsString('[data-trainee-stat-cards]', $css);
        $this->assertStringContainsString('repeat(2, minmax(0, 1fr))', $css);
        $this->assertStringContainsString('[data-trainee-stat-body]', $css);
        $this->assertStringContainsString('overflow-wrap: anywhere', $css);
    }

    public function test_trainee_pages_expose_mobile_safe_stat_and_card_structure(): void
    {
        $batch = $this->lmsBatch();
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch);

        foreach ([
            'trainee.dashboard',
            'trainee.stream',
            'trainee.modules.index',
            'trainee.schedule',
            'trainee.payments',
            'trainee.documents',
            'notifications.index',
        ] as $routeName) {
            $this->actingAs($trainee)
                ->get(route($routeName))
                ->assertOk()
                ->assertSee('<meta name="viewport" content="width=device-width, initial-scale=1.0">', false)
                ->assertSee('data-trainee-page', false);
        }

        $this->actingAs($trainee)
            ->get(route('trainee.dashboard'))
            ->assertSee('data-trainee-stat-cards', false)
            ->assertSee('data-trainee-stat-card', false)
            ->assertSee('data-trainee-stat-icon', false)
            ->assertSee('data-trainee-stat-body', false)
            ->assertSee('grid-cols-2 gap-3 xl:grid-cols-4', false);

        $application->forceFill([
            'learning_status' => \App\Models\EnrollmentApplication::LEARNING_GRADUATED,
        ])->save();
        $trainee->refresh();

        $this->actingAs($trainee)
            ->get(route('trainee.dashboard'))
            ->assertOk()
            ->assertSee('data-trainee-page', false)
            ->assertSee('data-trainee-stat-cards', false)
            ->assertSee('data-trainee-stat-card', false)
            ->assertSee('grid-cols-2 gap-3 xl:grid-cols-3', false);

        $this->actingAs($trainee)
            ->get(route('trainee.grades'))
            ->assertOk()
            ->assertSee('data-trainee-page', false)
            ->assertSee('data-trainee-grade-chips', false);

        $this->actingAs($trainee)
            ->get(route('trainee.career-hub'))
            ->assertOk()
            ->assertSee('data-trainee-page', false)
            ->assertSee('text-2xl font-black text-slate-950 sm:text-3xl', false);
    }

    public function test_module_and_roster_surfaces_render_google_account_avatars_for_both_roles(): void
    {
        $trainer = $this->lmsUser('trainer');
        $trainer->forceFill(['avatar_url' => 'https://example.test/module-trainer-avatar.jpg'])->save();
        $batch = $this->lmsBatch(['trainer_id' => $trainer->id]);
        ['user' => $trainee] = $this->lmsTrainee($batch);
        $trainee->forceFill(['avatar_url' => 'https://example.test/module-trainee-avatar.jpg'])->save();
        $module = $this->lmsModule($trainer, $batch);

        $this->actingAs($trainee)
            ->get(route('trainee.modules.index'))
            ->assertOk()
            ->assertSee('https://example.test/module-trainer-avatar.jpg', false);

        $this->actingAs($trainee)
            ->get(route('trainee.modules.show', $module))
            ->assertOk()
            ->assertSee('https://example.test/module-trainer-avatar.jpg', false);

        $this->actingAs($trainer)
            ->get(route('trainer.modules.show', $module))
            ->assertOk()
            ->assertSee('lms-module-back', false)
            ->assertSee('Back to Classwork')
            ->assertDontSee('Classwork and trainer evaluation required')
            ->assertDontSee('Learning Materials & Files')
            ->assertSee('data-module-file-preview', false)
            ->assertSee('data-pdf-fit-mode="page"', false);

        $this->actingAs($trainer)
            ->get(route('trainer.modules.show', ['module' => $module, 'tab' => 'evaluations']))
            ->assertOk()
            ->assertSee('https://example.test/module-trainee-avatar.jpg', false)
            ->assertDontSee('data-module-file-preview', false);

        $this->actingAs($trainer)
            ->get(route('trainer.trainees'))
            ->assertOk()
            ->assertSee('https://example.test/module-trainee-avatar.jpg', false)
            ->assertSee('class="w-full space-y-7"', false)
            ->assertDontSee('mx-auto max-w-7xl', false);
    }

    public function test_pdf_canvas_stage_keeps_horizontal_overflow_scrollable_in_both_directions(): void
    {
        $css = file_get_contents(resource_path('css/universal_dashboard_design.css'));
        $script = file_get_contents(resource_path('js/app.js'));
        $traineeShow = file_get_contents(resource_path('views/trainee/modules/show.blade.php'));
        $preview = file_get_contents(resource_path('views/components/module-file-preview.blade.php'));

        $this->assertIsString($css);
        $this->assertIsString($script);
        $this->assertMatchesRegularExpression(
            '/\[data-pdf-canvas-container\] \[data-pdf-scroll-sizer\] \{[^}]*min-width:\s*100%/s',
            $css,
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\.universal-dashboard \.lms-module-pdf-stage \{[^}]*justify-content:\s*center/s',
            $css,
        );
        $this->assertStringContainsString('syncHorizontalPan', $script);
        $this->assertStringContainsString('containerWrapper.scrollLeft', $script);
        $this->assertStringContainsString('/vendor/pdfjs/pdf.worker.min.js', $script);
        $this->assertStringContainsString('watermarkHtml', $script);
        $this->assertStringNotContainsString('pdf.worker.min.mjs?url', $script);
        $this->assertFileExists(public_path('vendor/pdfjs/pdf.worker.min.js'));
        $this->assertStringContainsString('data-pdf-scroll-sizer', $traineeShow);
        $this->assertStringNotContainsString('pdf-page-watermark', $traineeShow);
        $this->assertStringNotContainsString('pdf-page-watermark', $preview);
        $this->assertStringNotContainsString('items-start justify-center overflow-auto', $preview);
    }

    public function test_trainer_trainee_graduate_and_public_portals_expose_system_wide_mobile_safeguards(): void
    {
        // 1. Global CSS safeguards: sticky-safe overflow-x: clip, shared form-label/form-error, stacked mobile tables, notifications p-0 protection
        $dashboardCss = file_get_contents(resource_path('css/universal_dashboard_design.css'));
        $appCss = file_get_contents(resource_path('css/app.css'));
        $adminCss = file_get_contents(resource_path('css/admin_official.css'));
        $landingCss = file_get_contents(resource_path('css/landing_official.css'));
        $this->assertIsString($dashboardCss);
        $this->assertIsString($appCss);
        $this->assertIsString($adminCss);
        $this->assertIsString($landingCss);
        $this->assertStringContainsString('overflow-x: clip;', $dashboardCss);
        $this->assertStringNotContainsString('::-webkit-scrollbar:horizontal', $dashboardCss);
        $this->assertStringContainsString('.lms-responsive-table td::before', $dashboardCss);
        $this->assertStringContainsString('.lms-module-mark-done', $dashboardCss);
        $this->assertStringContainsString('.form-label', $appCss);
        $this->assertStringContainsString('.form-error', $appCss);
        $this->assertStringContainsString(':is(.dashboard-panel, .dashboard-card):not(.p-0)', $adminCss);
        $this->assertStringContainsString('.landing-chat.is-open .landing-chat-panel', $landingCss);

        // 2. Trainer portal: 5-col bottom bar outside sticky header, grouped More sheet with Notifications (no bell icon), attendance icons & roll-call, competency mobile cards
        $trainer = $this->lmsUser('trainer');
        $batch = $this->lmsBatch(['trainer_id' => $trainer->id]);
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch);

        $trainerStreamHtml = $this->actingAs($trainer)
            ->get(route('trainer.stream'))
            ->assertOk()
            ->assertSee('grid-template-columns: repeat(5, minmax(0, 1fr))', false)
            ->assertSee('dashboard-mobile-menu-group', false)
            ->assertSee('Account &amp; Site', false)
            ->assertSee('Notifications')
            ->getContent();
        $this->assertGreaterThan(
            strpos($trainerStreamHtml, '</header>'),
            strpos($trainerStreamHtml, 'class="dashboard-mobile-bar"'),
            'Trainer mobile bottom bar should be rendered outside the sticky topbar header stacking context.',
        );

        $this->actingAs($trainer)
            ->get(route('trainer.attendance.index', ['batch_id' => $batch->id]))
            ->assertOk()
            ->assertDontSee('fa-solid', false)
            ->assertSee('Mark All as Present');

        $this->actingAs($trainer)
            ->get(route('trainer.competencies.index', ['batch_id' => $batch->id]))
            ->assertOk()
            ->assertSee('md:grid-cols-2 lg:grid-cols-[minmax(13rem,1fr)_minmax(12rem,1fr)_10rem_auto]', false);

        // 3. Trainee & Graduate portal: fixed Class Details grid span, mobile bottom bar outside header, Graduate role label, calendar AM/PM legend
        $traineeDashHtml = $this->actingAs($trainee)
            ->get(route('trainee.dashboard'))
            ->assertOk()
            ->assertDontSee('md:col-span-3', false)
            ->assertSee('sm:col-span-2 xl:col-span-3', false)
            ->getContent();
        $this->assertGreaterThan(
            strpos($traineeDashHtml, '</header>'),
            strpos($traineeDashHtml, 'class="dashboard-mobile-bar"'),
            'Trainee mobile bottom bar should be rendered outside the sticky topbar header stacking context.',
        );

        $this->actingAs($trainee)
            ->get(route('trainee.schedule'))
            ->assertOk()
            ->assertSee('Schedule dot legend', false);

        $application->forceFill([
            'learning_status' => \App\Models\EnrollmentApplication::LEARNING_GRADUATED,
        ])->save();

        $this->actingAs($trainee->fresh())
            ->get(route('trainee.dashboard'))
            ->assertOk()
            ->assertSee('dashboard-mobile-menu-graduate', false)
            ->assertSee('Graduate portal')
            ->assertSee('id="availability-title"', false)
            ->assertSee('col-span-2 xl:col-span-1', false);

        // 4. Public / Admissions / Alumni Claim / QR Verification mobile safeguards
        $applyHtml = $this->get(route('applications.create'))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<header\b[^>]*>.*?<\/header>/s', $applyHtml);
        preg_match('/<header\b[^>]*>.*?<\/header>/s', $applyHtml, $headerMatch);
        $this->assertSame(1, substr_count($headerMatch[0] ?? '', 'Check status'), 'Public header should not duplicate Check status on applications.create.');

        $this->get(route('alumni.claim.create'))
            ->assertOk()
            ->assertSee('<div class="hidden md:block"></div>', false);

        $this->get(route('credential.verify', ['documentNumber' => 'MCARE-TEST-2026-0001']))
            ->assertOk()
            ->assertSee('break-all', false)
            ->assertSee('min-h-11', false);
    }
}
