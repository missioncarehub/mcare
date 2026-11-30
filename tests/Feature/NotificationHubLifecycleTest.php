<?php

namespace Tests\Feature;

use App\Contracts\OfficialDocumentRenderer;
use App\Enums\NotificationCategory;
use App\Models\EnrollmentApplication;
use App\Models\ModuleProgress;
use App\Models\OfficialDocument;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Notifications\LmsModulePublished;
use App\Services\Notifications\NotificationHub;
use App\Services\OfficialDocumentManager;
use App\Support\Notifications\NotificationPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesLmsTestData;
use Tests\TestCase;

class NotificationHubLifecycleTest extends TestCase
{
    use CreatesLmsTestData;
    use RefreshDatabase;

    public function test_notification_hub_writes_database_synchronously_coalesces_unread_and_queues_outbound_mail(): void
    {
        Queue::fake();

        $trainee = User::factory()->create([
            'role' => 'trainee',
            'email' => 'sync-trainee@gmail.com',
        ]);

        $hub = app(NotificationHub::class);

        for ($i = 1; $i <= 3; $i++) {
            $hub->sendPayload(
                recipients: $trainee,
                payload: new NotificationPayload(
                    category: NotificationCategory::Classroom,
                    event: 'classroom.comment_posted',
                    title: 'Thread update #'.$i,
                    message: 'Comment #'.$i.' added to your module.',
                    url: route('trainee.dashboard'),
                    stage: 'training',
                    actionLabel: 'Open discussion',
                    icon: 'message-circle',
                    dedupeKey: 'classroom-comment:module:99:class',
                ),
                sendMail: true,
            );
        }

        $this->assertSame(1, $trainee->notifications()->count());

        $stored = $trainee->unreadNotifications()->firstOrFail();
        $this->assertSame(2, $stored->data['version']);
        $this->assertSame('classroom', $stored->data['category']);
        $this->assertSame(3, $stored->data['occurrences']);
        $this->assertSame('Thread update #3', $stored->data['title']);

        $stored->markAsRead();

        $hub->sendPayload(
            recipients: $trainee,
            payload: new NotificationPayload(
                category: NotificationCategory::Classroom,
                event: 'classroom.comment_posted',
                title: 'Thread update #4',
                message: 'Comment #4 added after reading.',
                url: route('trainee.dashboard'),
                stage: 'training',
                dedupeKey: 'classroom-comment:module:99:class',
            ),
            sendMail: false,
        );

        $this->assertSame(2, $trainee->notifications()->count());
        $this->assertSame(1, $trainee->unreadNotifications()->count());
        $this->assertSame(1, $trainee->unreadNotifications()->firstOrFail()->data['occurrences']);
    }

    public function test_notification_center_filters_legacy_v1_and_v2_categories_and_open_route_guards_redirects(): void
    {
        $batch = $this->lmsBatch();
        ['user' => $trainee] = $this->lmsTrainee($batch);
        ['user' => $otherTrainee] = $this->lmsTrainee($batch);

        // Legacy v1 notification (no data.category or version)
        $legacyId = (string) Str::uuid();
        $trainee->notifications()->create([
            'id' => $legacyId,
            'type' => LmsModulePublished::class,
            'data' => [
                'title' => 'Legacy Module Handout',
                'message' => 'Uploaded before v2 schema.',
                'url' => route('trainee.modules.index'),
                'icon' => 'book-open',
            ],
            'read_at' => null,
        ]);

        // v2 Credentials notification with an untrusted external URL to test open-redirect defense
        app(NotificationHub::class)->sendPayload(
            recipients: $trainee,
            payload: new NotificationPayload(
                category: NotificationCategory::Credentials,
                event: 'credential.cotc_released',
                title: 'Official Certificate (COTC) released',
                message: 'Your certificate is ready.',
                url: 'https://evil.example/phishing',
                stage: 'graduation',
                priority: 'high',
                actionLabel: 'Download certificate',
                icon: 'award',
            ),
        );

        $this->actingAs($trainee)
            ->get(route('notifications.index', ['category' => 'classroom']))
            ->assertOk()
            ->assertSee('Legacy Module Handout')
            ->assertDontSee('Official Certificate (COTC) released');

        $this->actingAs($trainee)
            ->get(route('notifications.index', ['category' => 'credentials']))
            ->assertOk()
            ->assertSee('Official Certificate (COTC) released')
            ->assertDontSee('Legacy Module Handout');

        $credentialNotification = $trainee->notifications()
            ->where('data->category', 'credentials')
            ->firstOrFail();

        $this->actingAs($otherTrainee)
            ->get(route('notifications.open', $credentialNotification))
            ->assertNotFound();

        $this->actingAs($trainee)
            ->get(route('notifications.open', $credentialNotification))
            ->assertRedirect(route('trainee.dashboard'));

        $this->assertNotNull($credentialNotification->fresh()->read_at);

        $legacyNotification = $trainee->notifications()->findOrFail($legacyId);
        $this->actingAs($trainee)
            ->get(route('notifications.open', $legacyNotification))
            ->assertRedirect(route('trainee.modules.index'));

        $this->assertNotNull($legacyNotification->fresh()->read_at);
    }

    public function test_applicant_status_page_shows_admissions_updates_without_exposing_security_alerts(): void
    {
        $applicantUser = User::factory()->create([
            'role' => 'applicant',
            'email' => 'juan.applicant@gmail.com',
        ]);

        $admission = $this->makeApprovedAdmission([
            'application_number' => 'MCA-2026-ABCDEF',
            'email' => 'juan.applicant@gmail.com',
        ]);

        EnrollmentApplication::create([
            'user_id' => $applicantUser->id,
            'admission_application_id' => $admission->id,
            'enrollment_number' => 'MCE-2026-ABCDEF',
            'email' => $applicantUser->email,
            'program' => 'Caregiving NC II',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'birth_date' => '2000-01-01',
            'gender' => 'Male',
            'contact_number' => '09171234567',
            'schedule_preference' => 'AM',
            'street' => '1 Main St',
            'barangay' => 'San Jose',
            'city' => 'Iriga City',
            'province' => 'Camarines Sur',
            'zip_code' => '4431',
            'educational_attainment' => 'College Level',
            'school_name' => 'MCARE College',
            'year_graduated' => 2023,
            'status' => EnrollmentApplication::STATUS_PROFILE_SUBMITTED,
        ]);

        $hub = app(NotificationHub::class);
        $hub->sendPayload(
            recipients: $applicantUser,
            payload: new NotificationPayload(
                category: NotificationCategory::Admissions,
                event: 'enrollment.documents_revise_requested',
                title: 'Documents need changes',
                message: 'Please re-upload a clearer Birth Certificate.',
                url: route('applications.status', ['application_number' => $admission->application_number]),
                stage: 'application',
                priority: 'high',
                icon: 'clipboard-check',
            ),
        );

        $hub->sendPayload(
            recipients: $applicantUser,
            payload: new NotificationPayload(
                category: NotificationCategory::Operations,
                event: 'security.password_changed',
                title: 'Password changed from 203.0.113.9',
                message: 'Sensitive account security notice.',
                url: route('account.settings'),
                stage: 'operations',
            ),
        );

        $this->get(route('applications.status', ['application_number' => $admission->application_number]))
            ->assertOk()
            ->assertSee('Recent application updates')
            ->assertSee('Documents need changes')
            ->assertSee('Please re-upload a clearer Birth Certificate.')
            ->assertDontSee('Password changed from 203.0.113.9');
    }

    public function test_quiz_submission_graduation_and_official_document_milestones_dispatch_notifications(): void
    {
        Storage::fake('local');
        Queue::fake();

        $this->app->bind(OfficialDocumentRenderer::class, fn () => new class implements OfficialDocumentRenderer
        {
            public function render(OfficialDocument $document): string
            {
                return '%PDF-1.4 '.$document->document_number;
            }
        });

        $admin = $this->lmsUser('admin');
        $trainer = $this->lmsUser('trainer');
        $batch = $this->lmsBatch(['trainer_id' => $trainer->id]);
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch, [
            'payment_status' => EnrollmentApplication::PAYMENT_PAID,
            'total_paid_amount' => 15000,
            'payment_verified_at' => now(),
        ]);

        $module = $this->lmsModule($trainer, $batch, [
            'title' => 'Vital Signs Monitoring',
        ]);
        $submodule = $this->lmsSubmodule($module);

        $quiz = Quiz::create([
            'trainer_id' => $trainer->id,
            'training_batch_id' => $batch->id,
            'training_module_id' => $module->id,
            'training_submodule_id' => $submodule->id,
            'title' => 'Vital Signs Check',
            'passing_score_percent' => 75,
            'attempt_limit' => 2,
            'is_published' => true,
            'published_at' => now()->subHour(),
        ]);

        $question = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'position' => 0,
            'type' => QuizQuestion::TYPE_TRUE_FALSE,
            'prompt' => 'Normal adult pulse is 60-100 bpm.',
            'options' => ['True', 'False'],
            'correct_option' => 0,
            'points' => 10,
        ]);

        $attempt = QuizAttempt::create([
            'quiz_id' => $quiz->id,
            'enrollment_application_id' => $application->id,
            'attempt_number' => 1,
            'status' => QuizAttempt::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(5),
        ]);

        // 1. Trainee submits quiz -> Trainer receives Classroom submission alert
        $this->actingAs($trainee)
            ->post(route('trainee.quiz-attempts.submit', $attempt), [
                'answers' => [$question->id => 0],
            ])
            ->assertRedirect(route('trainee.quiz-attempts.result', $attempt));

        $trainerAlert = $trainer->unreadNotifications()
            ->where('data->event', 'lms.quiz_submitted')
            ->first();
        $this->assertNotNull($trainerAlert);
        $this->assertSame('classroom', $trainerAlert->data['category']);

        // 2. Patching Graduated before required core competency modules are completed holds as Pending Graduate ->graduation.pending alert
        $this->actingAs($admin)
            ->patch(route('admin.learning.trainees.status', $application), [
                'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
                'learning_status_notes' => 'Initial graduation check.',
            ])
            ->assertRedirect();

        $pendingGradAlert = $trainee->unreadNotifications()
            ->where('data->event', 'graduation.pending')
            ->first();
        $this->assertNotNull($pendingGradAlert);
        $this->assertSame('credentials', $pendingGradAlert->data['category']);

        // 3. Complete required core competency modules and graduate officially -> graduation.completed alert
        $coreCodes = \App\Models\CompetencyUnit::query()
            ->where('program_code', \App\Support\CaregivingNcIiCatalog::PROGRAM_CODE)
            ->where('category', \App\Models\TrainingModule::CATEGORY_CORE)
            ->where('is_required', true)
            ->pluck('code');

        foreach ($coreCodes as $code) {
            $coreModule = $this->lmsModule($trainer, $batch, [
                'title' => 'Core '.$code,
                'module_code' => $code,
                'competency_category' => \App\Models\TrainingModule::CATEGORY_CORE,
            ]);

            ModuleProgress::query()->updateOrCreate(
                [
                    'training_module_id' => $coreModule->id,
                    'enrollment_application_id' => $application->id,
                ],
                [
                    'user_id' => $trainee->id,
                    'status' => ModuleProgress::STATUS_COMPLETED,
                    'progress_percent' => 100,
                    'competency_outcome' => ModuleProgress::OUTCOME_COMPETENT,
                    'practical_rating' => ModuleProgress::RATING_COMPETENT,
                    'evaluated_by_id' => $trainer->id,
                    'evaluated_at' => now(),
                    'completed_at' => now(),
                ],
            );
        }

        $this->actingAs($admin)
            ->patch(route('admin.learning.trainees.status', $application), [
                'learning_status' => EnrollmentApplication::LEARNING_GRADUATED,
                'learning_status_notes' => 'Completed all caregiving competencies.',
            ])
            ->assertRedirect();

        $graduationAlert = $trainee->unreadNotifications()
            ->where('data->event', 'graduation.completed')
            ->first();
        $this->assertNotNull($graduationAlert);
        $this->assertSame('credentials', $graduationAlert->data['category']);

        // 4. Official TOR generation + COTC release notify the graduate
        $application->refresh();
        $manager = app(OfficialDocumentManager::class);
        $tor = $manager->generate($application, OfficialDocument::TYPE_TOR, $admin);
        $cotc = $manager->generate($application, OfficialDocument::TYPE_COTC, $admin);
        $manager->releaseCotc($cotc, $admin);

        $this->assertNotNull($tor);
        $this->assertNotNull(
            $trainee->unreadNotifications()->where('data->event', 'credential.tor_generated')->first()
        );
        $this->assertNotNull(
            $trainee->unreadNotifications()->where('data->event', 'credential.cotc_released')->first()
        );
    }

    public function test_legacy_admin_operations_notifications_distribute_accurately_across_category_tabs(): void
    {
        $admin = $this->lmsUser('admin');

        $legacyFixtures = [
            [
                'title' => 'New training application',
                'message' => 'Maria Santos submitted application MCA-2026-000001.',
                'url' => '/admin/applications/1',
                'event' => 'admission.submitted',
            ],
            [
                'title' => 'Paid application ready for review',
                'message' => 'Verified payment ready for account review.',
                'url' => '/admin/enrollments/10',
                'event' => 'enrollment.review.released',
            ],
            [
                'title' => 'Historical alumni claim submitted',
                'message' => 'A graduate submitted an on-site claim.',
                'url' => '/admin/historical-alumni',
                'event' => 'historical-alumni.claim.submitted',
            ],
            [
                'title' => 'Career application received',
                'message' => 'Elena Reyes applied for Private Duty Nurse.',
                'url' => '/admin/learning/alumni-jobs',
                'event' => 'career.application.received',
            ],
            [
                'title' => 'Contact admin message',
                'message' => 'Trainee sent a support inquiry.',
                'url' => '/admin/contact-messages',
                'event' => 'account.contact.received',
            ],
        ];

        foreach ($legacyFixtures as $fixture) {
            $admin->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => \App\Notifications\AdminOperationsNotification::class,
                'data' => $fixture, // Legacy v1 row: no 'category' or 'version'
                'read_at' => null,
            ]);
        }

        // Admissions tab shows the 2 admissions/enrollment items and excludes careers/operations
        $this->actingAs($admin)
            ->get(route('notifications.index', ['category' => 'admissions']))
            ->assertOk()
            ->assertSee('New training application')
            ->assertSee('Paid application ready for review')
            ->assertDontSee('Career application received')
            ->assertDontSee('Contact admin message');

        // Careers tab shows both career applications AND historical alumni claims
        $this->actingAs($admin)
            ->get(route('notifications.index', ['category' => 'careers']))
            ->assertOk()
            ->assertSee('Historical alumni claim submitted')
            ->assertSee('Career application received')
            ->assertDontSee('New training application')
            ->assertDontSee('Contact admin message');

        // System & Operations tab shows only genuine system/contact items
        $this->actingAs($admin)
            ->get(route('notifications.index', ['category' => 'operations']))
            ->assertOk()
            ->assertSee('Contact admin message')
            ->assertDontSee('New training application')
            ->assertDontSee('Historical alumni claim submitted');
    }
}
