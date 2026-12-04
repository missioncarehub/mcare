<?php

namespace Tests\Feature\Lms;

use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesLmsTestData;
use Tests\TestCase;

class QuizOutputReviewAndUploadSecurityTest extends TestCase
{
    use CreatesLmsTestData;
    use RefreshDatabase;

    public function test_malicious_and_spoofed_quiz_file_uploads_are_rejected_without_storing_files(): void
    {
        Storage::fake('local');

        $trainer = $this->lmsUser('trainer');
        $batch = $this->lmsBatch(['trainer_id' => $trainer->id]);
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch);
        $module = $this->lmsModule($trainer, $batch);
        $quiz = $this->makeQuiz($trainer->id, $batch->id, $module->id);

        $fileQuestion = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_FILE_UPLOAD,
            'prompt' => 'Upload your safe caregiving activity sheet.',
            'options' => [],
            'correct_option' => null,
            'points' => 10,
            'position' => 0,
        ]);

        $validPng = UploadedFile::fake()->image('clean.png', 20, 20);
        $pngBytes = file_get_contents($validPng->getRealPath());

        $maliciousPayloads = [
            'double_ext_php' => UploadedFile::fake()->createWithContent(
                'shell.php.pdf',
                "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF"
            ),
            'double_ext_exe' => UploadedFile::fake()->createWithContent(
                'payload.exe.png',
                $pngBytes
            ),
            'spoofed_php_as_pdf' => UploadedFile::fake()->createWithContent(
                'notes.pdf',
                "<?php system(\$_GET['cmd']); ?>"
            ),
            'pdf_with_javascript' => UploadedFile::fake()->createWithContent(
                'js-attack.pdf',
                "%PDF-1.4\n1 0 obj<< /Type /Catalog /OpenAction << /S /JavaScript /JS (app.alert('xss')) >> >>endobj\n%%EOF"
            ),
            'pdf_with_hex_obfuscated_javascript' => UploadedFile::fake()->createWithContent(
                'hex-attack.pdf',
                "%PDF-1.4\n1 0 obj<< /Type /Catalog /OpenAction << /S /Java#53cript >> >>endobj\n%%EOF"
            ),
            'pdf_with_launch_command' => UploadedFile::fake()->createWithContent(
                'launch.pdf',
                "%PDF-1.4\n1 0 obj<< /S /Launch /F (cmd.exe) >>endobj\n%%EOF"
            ),
            'pdf_with_embedded_file' => UploadedFile::fake()->createWithContent(
                'embedded.pdf',
                "%PDF-1.4\n1 0 obj<< /Type /EmbeddedFile >>endobj\n%%EOF"
            ),
            'png_php_polyglot' => UploadedFile::fake()->createWithContent(
                'polyglot.png',
                $pngBytes."\n<?php echo shell_exec('id'); ?>"
            ),
            'svg_xss_script' => UploadedFile::fake()->createWithContent(
                'vector.svg',
                '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
            ),
            'empty_pdf' => UploadedFile::fake()->createWithContent('empty.pdf', ''),
        ];

        foreach ($maliciousPayloads as $case => $badFile) {
            $attempt = QuizAttempt::create([
                'quiz_id' => $quiz->id,
                'enrollment_application_id' => $application->id,
                'attempt_number' => QuizAttempt::where('quiz_id', $quiz->id)->count() + 1,
                'status' => QuizAttempt::STATUS_IN_PROGRESS,
                'started_at' => now(),
            ]);

            $response = $this->actingAs($trainee)
                ->from(route('trainee.quiz-attempts.show', $attempt))
                ->post(route('trainee.quiz-attempts.submit', $attempt), [
                    'file_answers' => [$fileQuestion->id => $badFile],
                ]);

            $response->assertSessionHasErrors('file_answers.'.$fileQuestion->id, errorBag: 'default');
            $this->assertSame(
                QuizAttempt::STATUS_IN_PROGRESS,
                $attempt->fresh()->status,
                "Malicious upload case [{$case}] must not submit the attempt."
            );
        }

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles('activity-submissions'),
            'No rejected upload may be stored on disk.'
        );
    }

    public function test_mixed_enumeration_composite_and_file_quiz_requires_trainer_check_and_supports_full_grading(): void
    {
        Storage::fake('local');

        $trainer = $this->lmsUser('trainer');
        $otherTrainer = $this->lmsUser('trainer');
        $batch = $this->lmsBatch(['trainer_id' => $trainer->id]);
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch, [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
        ]);
        $module = $this->lmsModule($trainer, $batch);
        $quiz = $this->makeQuiz($trainer->id, $batch->id, $module->id, [
            'title' => 'Hand Hygiene & Enumeration Assessment',
            'passing_score_percent' => 75,
            'attempt_limit' => 2,
        ]);

        $mcq = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_MULTIPLE_CHOICE,
            'prompt' => 'First step before touching a patient?',
            'options' => ['Perform hand hygiene', 'Skip gloves'],
            'correct_option' => 0,
            'points' => 2,
            'position' => 0,
        ]);
        $enum = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_ENUMERATION,
            'prompt' => 'Enumerate the 5 steps of handwashing.',
            'options' => [],
            'correct_option' => null,
            'points' => 5,
            'position' => 1,
        ]);
        $upload = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_FILE_UPLOAD,
            'prompt' => 'Upload your caregiving chart PDF.',
            'options' => [],
            'correct_option' => null,
            'points' => 3,
            'position' => 2,
        ]);

        $attempt = QuizAttempt::create([
            'quiz_id' => $quiz->id,
            'enrollment_application_id' => $application->id,
            'attempt_number' => 1,
            'status' => QuizAttempt::STATUS_IN_PROGRESS,
            'started_at' => now(),
        ]);

        $enumImage = UploadedFile::fake()->image('notes-photo.png', 40, 40);
        $chartPdf = UploadedFile::fake()->createWithContent(
            'care-chart.pdf',
            "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\ntrailer<<>>\n%%EOF"
        );

        // Submit MCQ + Enumeration with BOTH typed text AND attached image + File Upload PDF
        $this->actingAs($trainee)
            ->post(route('trainee.quiz-attempts.submit', $attempt), [
                'answers' => [$mcq->id => 0],
                'text_answers' => [
                    $enum->id => "1. Wet hands\n2. Apply soap\n3. Scrub 20s <script>alert(1)</script>\n4. Rinse\n5. Dry",
                ],
                'file_answers' => [
                    $enum->id => $enumImage,
                    $upload->id => $chartPdf,
                ],
            ])
            ->assertRedirect(route('trainee.quiz-attempts.result', $attempt));

        $attempt->refresh();

        // Attempt enters pending_review — NEVER blindly auto-passes before trainer inspects
        $this->assertSame(QuizAttempt::STATUS_PENDING_REVIEW, $attempt->status);
        $this->assertFalse($attempt->passed);
        $this->assertNull($attempt->graded_at);
        $this->assertEquals(2.0, (float) $attempt->earned_points); // MCQ auto-graded only
        $this->assertEquals(10.0, (float) $attempt->total_points);

        // BOTH typed text AND file on the enumeration item are preserved!
        $this->assertStringContainsString('1. Wet hands', (string) $attempt->answerText($enum->id));
        $this->assertNotNull($attempt->answerFile($enum->id));
        $this->assertSame('notes-photo.png', $attempt->answerFile($enum->id)['original_name']);
        $this->assertNotNull($attempt->answerFile($upload->id));
        $this->assertSame('care-chart.pdf', $attempt->answerFile($upload->id)['original_name']);

        // Trainer receives notification pointing straight to the attempt inspection page
        $trainerNotif = $trainer->unreadNotifications()
            ->where('data->event', 'lms.quiz_submitted')
            ->first();
        $this->assertNotNull($trainerNotif);
        $this->assertSame(
            route('trainer.quizzes.attempts.show', [$quiz, $attempt]),
            $trainerNotif->data['url']
        );

        // Trainer sees pending status + written badge + files on results and resources tabs
        $this->actingAs($trainer)
            ->get(route('trainer.quizzes.results', $quiz))
            ->assertOk()
            ->assertSee('Maria Santos')
            ->assertSee('1 written')
            ->assertSee('Pending review')
            ->assertSee('Check &amp; grade', false);

        $this->actingAs($trainer)
            ->get(route('trainer.resources'))
            ->assertOk()
            ->assertSee('Maria Santos')
            ->assertSee('1 written')
            ->assertSee('Pending review');

        // Trainer inspects the attempt and sees escaped enumeration text + both downloadable files
        $reviewResponse = $this->actingAs($trainer)
            ->get(route('trainer.quizzes.attempts.show', [$quiz, $attempt]))
            ->assertOk()
            ->assertSee('1. Wet hands')
            ->assertSee('notes-photo.png')
            ->assertSee('care-chart.pdf')
            ->assertDontSee('<script>alert(1)</script>', false);

        // Trainer downloads both the composite enumeration image and PDF safely
        $this->actingAs($trainer)
            ->get(route('trainer.quizzes.attempts.download', [$quiz, $attempt, $enum->id]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', 'sandbox');

        // Another unassigned trainer cannot view or grade this attempt
        $this->actingAs($otherTrainer)
            ->get(route('trainer.quizzes.attempts.show', [$quiz, $attempt]))
            ->assertForbidden();
        $this->actingAs($otherTrainer)
            ->patch(route('trainer.quizzes.attempts.grade', [$quiz, $attempt]), [
                'scores' => [$enum->id => 5, $upload->id => 3],
            ])
            ->assertForbidden();

        // Out-of-range score (> max points) is rejected
        $this->actingAs($trainer)
            ->from(route('trainer.quizzes.attempts.show', [$quiz, $attempt]))
            ->patch(route('trainer.quizzes.attempts.grade', [$quiz, $attempt]), [
                'scores' => [$enum->id => 9, $upload->id => 3],
            ])
            ->assertSessionHasErrors('scores.'.$enum->id);

        // Trainer grades valid scores: MCQ (2/2) + Enum (4/5) + Upload (2.5/3) = 8.5/10 = 85% (Passed!)
        $this->actingAs($trainer)
            ->patch(route('trainer.quizzes.attempts.grade', [$quiz, $attempt]), [
                'scores' => [
                    $enum->id => 4,
                    $upload->id => 2.5,
                ],
                'question_feedback' => [
                    $enum->id => 'Great steps, mention lathering between fingers.',
                    $upload->id => 'Clear layout.',
                ],
                'trainer_feedback' => 'Well done overall, Maria!',
            ])
            ->assertRedirect(route('trainer.quizzes.attempts.show', [$quiz, $attempt]));

        $attempt->refresh();
        $this->assertSame(QuizAttempt::STATUS_GRADED, $attempt->status);
        $this->assertEquals(8.5, (float) $attempt->earned_points);
        $this->assertEquals(10.0, (float) $attempt->total_points);
        $this->assertEquals(85.0, (float) $attempt->score_percent);
        $this->assertTrue($attempt->passed);
        $this->assertSame($trainer->id, (int) $attempt->graded_by_id);
        $this->assertSame('Well done overall, Maria!', $attempt->trainer_feedback);

        // Trainee receives graded notification & sees final score + item feedback on result page
        $traineeNotif = $trainee->unreadNotifications()
            ->where('data->event', 'lms.quiz_graded')
            ->first();
        $this->assertNotNull($traineeNotif);
        $this->assertStringContainsString('85.0%', (string) $traineeNotif->data['message']);

        $this->actingAs($trainee)
            ->get(route('trainee.quiz-attempts.result', $attempt))
            ->assertOk()
            ->assertSee('85.0%')
            ->assertSee('Well done overall, Maria!')
            ->assertSee('Great steps, mention lathering between fingers.')
            ->assertSee('notes-photo.png')
            ->assertSee('care-chart.pdf');
    }

    public function test_reassigned_batch_trainer_and_admin_can_receive_inspect_and_grade_submissions(): void
    {
        $admin = $this->lmsUser('admin');
        $newTrainer = $this->lmsUser('trainer');
        $batch = $this->lmsBatch(['trainer_id' => $newTrainer->id]);
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch, [
            'first_name' => 'Jose',
            'last_name' => 'Rizal',
        ]);
        $module = $this->lmsModule($admin, $batch);

        // Admin-authored quiz (trainer_id = admin, batch->trainer_id = newTrainer)
        $quiz = $this->makeQuiz($admin->id, $batch->id, $module->id, [
            'title' => 'Admin Authored Enumeration Quiz',
        ]);
        $enum = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_ENUMERATION,
            'prompt' => 'List three vital signs.',
            'options' => [],
            'correct_option' => null,
            'points' => 6,
            'position' => 0,
        ]);

        $attempt = QuizAttempt::create([
            'quiz_id' => $quiz->id,
            'enrollment_application_id' => $application->id,
            'attempt_number' => 1,
            'status' => QuizAttempt::STATUS_IN_PROGRESS,
            'started_at' => now(),
        ]);

        $this->actingAs($trainee)
            ->post(route('trainee.quiz-attempts.submit', $attempt), [
                'text_answers' => [$enum->id => 'Temperature, Pulse, Respiration'],
            ])
            ->assertRedirect(route('trainee.quiz-attempts.result', $attempt));

        // Current batch trainer gets notified AND can access results & attempt inspection
        $this->assertNotNull(
            $newTrainer->unreadNotifications()->where('data->event', 'lms.quiz_submitted')->first()
        );

        $this->actingAs($newTrainer)
            ->get(route('trainer.quizzes.attempts.show', [$quiz, $attempt]))
            ->assertOk()
            ->assertSee('Temperature, Pulse, Respiration');

        // Admin unified submissions tab shows real points (0.0 / 6.0 pts), pending review, and inspect link
        $this->actingAs($admin)
            ->get(route('admin.learning.modules', ['tab' => 'submissions', 'result' => 'pending_review']))
            ->assertOk()
            ->assertSee('Jose Rizal')
            ->assertSee('0.0 / 6.0 pts')
            ->assertSee('Pending review')
            ->assertSee('1 written');

        // Admin can also grade the submission directly
        $this->actingAs($admin)
            ->patch(route('admin.learning.quizzes.attempts.grade', [$quiz, $attempt]), [
                'scores' => [$enum->id => 6],
                'trainer_feedback' => 'All three vital signs accurate.',
            ])
            ->assertRedirect(route('admin.learning.quizzes.attempts.show', [$quiz, $attempt]));

        $attempt->refresh();
        $this->assertSame(QuizAttempt::STATUS_GRADED, $attempt->status);
        $this->assertEquals(100.0, (float) $attempt->score_percent);
        $this->assertTrue($attempt->passed);
    }

    public function test_expired_late_upload_does_not_leak_files_and_abandoned_expired_attempt_auto_finalizes_for_trainer(): void
    {
        Storage::fake('local');

        $trainer = $this->lmsUser('trainer');
        $batch = $this->lmsBatch(['trainer_id' => $trainer->id]);
        ['user' => $trainee, 'application' => $application] = $this->lmsTrainee($batch);
        $module = $this->lmsModule($trainer, $batch);
        $quiz = $this->makeQuiz($trainer->id, $batch->id, $module->id, [
            'time_limit_minutes' => 1,
            'attempt_limit' => 2,
        ]);
        $upload = QuizQuestion::create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_FILE_UPLOAD,
            'prompt' => 'Upload sheet.',
            'options' => [],
            'correct_option' => null,
            'points' => 5,
            'position' => 0,
        ]);

        // Attempt 1: Trainee submits a valid PDF well after expiration + grace window
        $lateAttempt = QuizAttempt::create([
            'quiz_id' => $quiz->id,
            'enrollment_application_id' => $application->id,
            'attempt_number' => 1,
            'status' => QuizAttempt::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(5),
        ]);
        $validPdf = UploadedFile::fake()->createWithContent(
            'late.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF"
        );

        $this->actingAs($trainee)
            ->post(route('trainee.quiz-attempts.submit', $lateAttempt), [
                'file_answers' => [$upload->id => $validPdf],
            ])
            ->assertRedirect(route('trainee.quiz-attempts.result', $lateAttempt));

        $this->assertSame([], Storage::disk('local')->allFiles('activity-submissions'));
        $this->assertNull($lateAttempt->fresh()->answerFile($upload->id));

        // Attempt 2: Abandoned expired attempt auto-finalizes when trainer opens results
        $abandoned = QuizAttempt::create([
            'quiz_id' => $quiz->id,
            'enrollment_application_id' => $application->id,
            'attempt_number' => 2,
            'status' => QuizAttempt::STATUS_IN_PROGRESS,
            'started_at' => now()->subMinutes(10),
        ]);

        $this->actingAs($trainer)
            ->get(route('trainer.quizzes.results', $quiz))
            ->assertOk();

        $this->assertTrue($abandoned->fresh()->isSubmitted());
    }

    private function makeQuiz(int $trainerId, int $batchId, int $moduleId, array $overrides = []): Quiz
    {
        return Quiz::create(array_merge([
            'trainer_id' => $trainerId,
            'training_batch_id' => $batchId,
            'training_module_id' => $moduleId,
            'title' => 'Safety Check Quiz',
            'instructions' => 'Complete all questions carefully.',
            'is_published' => true,
            'published_at' => now()->subHour(),
            'available_at' => now()->subHour(),
            'due_at' => now()->addWeek(),
            'time_limit_minutes' => 30,
            'attempt_limit' => 20,
            'passing_score_percent' => 75,
        ], $overrides));
    }
}
