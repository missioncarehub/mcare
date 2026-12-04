<?php

namespace App\Http\Controllers\Trainee;

use App\Enums\NotificationCategory;
use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\EnrollmentApplication;
use App\Models\QuizAttempt;
use App\Rules\SafeQuizSubmissionFile;
use App\Services\Notifications\NotificationHub;
use App\Services\QuizGradingService;
use App\Support\Notifications\NotificationPayload;
use App\Support\QuizSubmissionFileSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class QuizAttemptController extends Controller
{
    public function show(
        Request $request,
        QuizAttempt $attempt,
        QuizGradingService $gradingService,
    ): View|RedirectResponse {
        if ($attempt->isSubmitted()) {
            $this->authorize('view', $attempt);

            return redirect()->route('trainee.quiz-attempts.result', $attempt);
        }

        $this->authorize('update', $attempt);
        $attempt->load(['quiz.questions', 'application']);
        $this->ensureAttemptIsAvailable($attempt);

        if ($attempt->isExpiredAt()) {
            $gradedAttempt = $gradingService->grade($attempt, $attempt->answers ?? []);
            if ($gradedAttempt->wasChanged('status')) {
                $this->recordSubmission($request, $gradedAttempt, true);
            }

            return redirect()
                ->route('trainee.quiz-attempts.result', $gradedAttempt)
                ->with('saved', 'The quiz time ended and this attempt was finalized.');
        }

        return view('trainee.quizzes.take', [
            'application' => $attempt->application,
            'quiz' => $attempt->quiz,
            'attempt' => $attempt,
            'remainingSeconds' => $attempt->remainingSeconds(),
        ]);
    }

    public function submit(
        Request $request,
        QuizAttempt $attempt,
        QuizGradingService $gradingService,
    ): RedirectResponse {
        if ($attempt->isSubmitted()) {
            $this->authorize('view', $attempt);

            return redirect()->route('trainee.quiz-attempts.result', $attempt);
        }

        $this->authorize('submit', $attempt);
        $attempt->load(['quiz.questions', 'application']);
        $this->ensureAttemptIsAvailable($attempt);

        $validated = $request->validate([
            'answers' => ['nullable', 'array'],
            'answers.*' => ['nullable', 'integer', 'min:0', 'max:10'],
            'text_answers' => ['nullable', 'array'],
            'text_answers.*' => ['nullable', 'string', 'max:5000'],
            'file_answers' => ['nullable', 'array'],
            'file_answers.*' => [
                'nullable',
                'file',
                'max:20480',
                new SafeQuizSubmissionFile,
            ],
        ]);

        $expired = $attempt->isExpiredAt();
        $acceptIncomingAnswers = ! ($expired && ! $attempt->acceptsExpirationSubmissionAt());

        // A short grace window accepts the browser's automatic submission at
        // zero. Later requests cannot store files or use answers chosen after
        // the deadline.
        if (! $acceptIncomingAnswers) {
            $processedAnswers = $attempt->answers ?? [];
        } else {
            $processedAnswers = $validated['answers'] ?? [];
            $questionsById = $attempt->quiz->questions->keyBy('id');

            $storedFiles = [];
            $files = $request->file('file_answers', []);
            foreach ($files as $qId => $file) {
                $question = $questionsById->get((int) $qId);
                if (! $question || ! $question->requiresManualGrading()) {
                    continue;
                }

                if ($file && $file->isValid()) {
                    $storedFiles[(string) $qId] = QuizSubmissionFileSecurity::store(
                        $file,
                        (int) $attempt->enrollment_application_id,
                        (int) $attempt->quiz_id,
                    );
                }
            }

            foreach ($storedFiles as $qKey => $fileMeta) {
                $processedAnswers[$qKey] = $fileMeta;
            }

            foreach (($validated['text_answers'] ?? []) as $qId => $text) {
                $question = $questionsById->get((int) $qId);
                if (! $question || ! $question->isEnumeration()) {
                    continue;
                }

                $trimmed = trim((string) $text);
                if ($trimmed === '') {
                    continue;
                }

                $qKey = (string) $qId;
                if (isset($storedFiles[$qKey])) {
                    // Preserve BOTH the typed enumeration text AND the attached file.
                    $processedAnswers[$qKey] = array_merge($storedFiles[$qKey], [
                        'type' => 'composite',
                        'content' => $trimmed,
                    ]);
                } else {
                    $processedAnswers[$qKey] = [
                        'type' => 'text',
                        'content' => $trimmed,
                    ];
                }
            }
        }

        $gradedAttempt = $gradingService->grade($attempt, $processedAnswers);
        if ($gradedAttempt->wasChanged('status')) {
            $this->recordSubmission($request, $gradedAttempt, $expired);
        }

        $response = redirect()->route('trainee.quiz-attempts.result', $gradedAttempt);

        if ($expired) {
            $response->with('saved', 'The quiz time ended and this attempt was finalized.');
        } elseif ($gradedAttempt->isPendingReview()) {
            $response->with('saved', 'Your submission was received and sent to your trainer for checking.');
        }

        return $response;
    }

    public function downloadSubmission(
        Request $request,
        QuizAttempt $attempt,
        int $questionId,
    ): BinaryFileResponse {
        $this->authorize('view', $attempt);

        $fileMeta = $attempt->answerFile($questionId);
        abort_unless($fileMeta !== null, 404);

        return QuizSubmissionFileSecurity::downloadResponse($fileMeta);
    }

    public function result(Request $request, QuizAttempt $attempt): View|RedirectResponse
    {
        $this->authorize('view', $attempt);

        if (! $attempt->isSubmitted()) {
            return redirect()->route('trainee.quiz-attempts.show', $attempt);
        }

        $attempt->load(['quiz.trainer', 'quiz.batch', 'quiz.questions', 'application', 'gradedBy']);
        $quiz = $attempt->quiz;
        $submittedAttemptCount = $quiz->attempts()
            ->where('enrollment_application_id', $attempt->enrollment_application_id)
            ->submitted()
            ->count();
        $gradedAttemptCount = $quiz->attempts()
            ->where('enrollment_application_id', $attempt->enrollment_application_id)
            ->where('status', QuizAttempt::STATUS_GRADED)
            ->count();
        $answerReviewAvailable = $attempt->isGraded() && (
            ($quiz->due_at !== null && $quiz->due_at->lte(now()))
            || $gradedAttemptCount >= $quiz->attempt_limit
        );

        return view('trainee.quizzes.result', [
            'quiz' => $quiz,
            'attempt' => $attempt,
            'answerReviewAvailable' => $answerReviewAvailable,
            'gradedAttemptCount' => $submittedAttemptCount,
        ]);
    }

    private function ensureAttemptIsAvailable(QuizAttempt $attempt): void
    {
        abort_unless(
            $attempt->application->status === EnrollmentApplication::STATUS_APPROVED
                && $attempt->quiz->isReleasedAt()
                && $attempt->quiz->targets($attempt->application),
            404
        );
    }

    private function recordSubmission(
        Request $request,
        QuizAttempt $attempt,
        bool $expired,
    ): void {
        $attempt->loadMissing(['quiz.trainer', 'quiz.batch.trainer', 'application']);

        AdminActivityLog::record(
            $request->user(),
            $expired ? 'trainee.quiz.expired-finalized' : 'trainee.quiz.submitted',
            $attempt,
            [
                'quiz_id' => $attempt->quiz_id,
                'quiz_title' => $attempt->quiz->title,
                'attempt_number' => $attempt->attempt_number,
                'status' => $attempt->status,
                'score_percent' => $attempt->score_percent,
                'passed' => $attempt->passed,
                'expired' => $expired,
            ]
        );

        $recipients = collect([
            $attempt->quiz?->trainer,
            $attempt->quiz?->batch?->trainer,
        ])
            ->filter()
            ->unique('id')
            ->values();

        if ($recipients->isNotEmpty()) {
            $traineeName = trim(($attempt->application?->first_name ?? '').' '.($attempt->application?->last_name ?? ''))
                ?: ($request->user()?->name ?? 'A trainee');
            $submittedCount = $attempt->quiz->attempts()->submitted()->count();
            $pendingCount = $attempt->quiz->attempts()
                ->where('status', QuizAttempt::STATUS_PENDING_REVIEW)
                ->count();

            $needsReview = $attempt->isPendingReview();
            $message = $needsReview
                ? "{$traineeName} submitted {$attempt->quiz->title} for checking ({$pendingCount} pending ".str('review')->plural($pendingCount).", {$submittedCount} total)."
                : "{$traineeName} submitted {$attempt->quiz->title} ({$submittedCount} ".str('submission')->plural($submittedCount).' recorded).';

            app(NotificationHub::class)->sendPayload(
                recipients: $recipients,
                payload: new NotificationPayload(
                    category: NotificationCategory::Classroom,
                    event: 'lms.quiz_submitted',
                    title: ($needsReview ? 'Quiz check needed: ' : 'Quiz submission: ').$attempt->quiz->title,
                    message: $message,
                    url: $needsReview
                        ? route('trainer.quizzes.attempts.show', [$attempt->quiz, $attempt])
                        : route('trainer.quizzes.results', $attempt->quiz),
                    stage: 'training',
                    actionLabel: $needsReview ? 'Check & grade output' : 'Review submissions',
                    icon: 'clipboard-check',
                    dedupeKey: $needsReview
                        ? 'trainer-quiz-review:'.$attempt->quiz->id.':'.$attempt->id
                        : 'trainer-quiz-submissions:'.$attempt->quiz->id,
                    meta: [
                        'quiz_id' => $attempt->quiz->id,
                        'quiz_attempt_id' => $attempt->id,
                        'requires_manual_review' => $needsReview,
                    ],
                ),
                sendMail: false,
            );
        }
    }
}
