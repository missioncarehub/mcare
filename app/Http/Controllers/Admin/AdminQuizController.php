<?php

namespace App\Http\Controllers\Admin;

use App\Enums\NotificationCategory;
use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\TrainingModule;
use App\Services\ModuleSubmoduleService;
use App\Services\Notifications\NotificationHub;
use App\Services\QuizGradingService;
use App\Services\QuizQuestionImporter;
use App\Support\Notifications\NotificationPayload;
use App\Support\QuizSubmissionFileSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminQuizController extends Controller
{
    public function index(TrainingModule $module, ModuleSubmoduleService $submodules): View
    {
        $this->authorize('viewAny', Quiz::class);

        if ($module->requiresEvaluation()) {
            $submodules->ensureStructure($module);
        }

        $module->load([
            'trainer',
            'batch',
            'submodules',
            'quizzes' => fn ($query) => $query->with(['trainingSubmodule', 'trainer'])->withCount([
                'questions',
                'attempts as graded_attempts_count' => fn ($q) => $q->whereIn('status', QuizAttempt::submittedStatuses()),
                'attempts as pending_review_count' => fn ($q) => $q->where('status', QuizAttempt::STATUS_PENDING_REVIEW),
            ]),
        ]);

        return view('admin.learning.quizzes', [
            'module' => $module,
        ]);
    }

    public function store(
        Request $request,
        TrainingModule $module,
        QuizQuestionImporter $importer,
    ): RedirectResponse {
        $this->authorize('create', Quiz::class);

        if (! $module->requiresEvaluation()) {
            throw ValidationException::withMessages([
                'quiz' => 'This is a learning-material-only module. Create an assessed module before adding a quiz.',
            ]);
        }

        $validated = $request->validate([
            'training_submodule_id' => [
                'required',
                'integer',
                Rule::exists('training_submodules', 'id')->where(
                    fn ($query) => $query->where('training_module_id', $module->id)
                ),
            ],
            'title' => ['required', 'string', 'max:160'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'time_limit_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'passing_score_percent' => ['nullable', 'numeric', 'min:50', 'max:100'],
            'question_file' => ['nullable', 'file', 'max:256', 'extensions:txt,text,csv,json'],
        ]);

        $importedQuestions = $request->hasFile('question_file')
            ? $importer->import($request->file('question_file'), 'question_file')
            : null;

        $quiz = DB::transaction(function () use ($request, $module, $validated, $importedQuestions): Quiz {
            $created = Quiz::create([
                'trainer_id' => $module->trainer_id ?: $request->user()->id,
                'training_batch_id' => $module->training_batch_id,
                'target_enrollment_application_id' => $module->target_enrollment_application_id,
                'training_module_id' => $module->id,
                'training_submodule_id' => $validated['training_submodule_id'],
                'title' => $validated['title'],
                'instructions' => $validated['instructions'] ?? null,
                'time_limit_minutes' => $validated['time_limit_minutes'] ?? 20,
                'passing_score_percent' => $validated['passing_score_percent'] ?? 75,
                'is_published' => false,
                'published_at' => null,
            ]);

            if ($importedQuestions !== null) {
                $created->questions()->createMany($importedQuestions);
            }

            return $created;
        });

        AdminActivityLog::record($request->user(), 'admin.quiz.created', $quiz, [
            'title' => $quiz->title,
            'module_id' => $module->id,
            'question_count' => $importedQuestions === null ? 0 : count($importedQuestions),
        ]);

        return redirect()
            ->route('admin.learning.quizzes.edit', $quiz)
            ->with('saved', $importedQuestions === null
                ? 'Quiz created. Import a question file or add questions below.'
                : 'Imported '.count($importedQuestions).' '.str('question')->plural(count($importedQuestions)).'. Review them, then save.');
    }

    public function results(Request $request, Quiz $quiz, QuizGradingService $gradingService): View
    {
        $this->authorize('viewAny', Quiz::class);

        $gradingService->finalizeExpiredAttemptsFor($quiz);
        $gradedAttempts = $quiz->attempts()->where('status', QuizAttempt::STATUS_GRADED);
        $pendingReviewCount = $quiz->attempts()->where('status', QuizAttempt::STATUS_PENDING_REVIEW)->count();

        return view('admin.learning.quiz-results', [
            'quiz' => $quiz->load(['batch', 'targetTrainee', 'questions', 'trainingModule']),
            'attempts' => $quiz->attempts()
                ->with(['application.user', 'gradedBy'])
                ->submitted()
                ->orderByRaw("CASE WHEN status = 'pending_review' THEN 0 ELSE 1 END")
                ->latest('submitted_at')
                ->paginate(20),
            'classSummary' => [
                'average' => (clone $gradedAttempts)->avg('score_percent'),
                'highest' => (clone $gradedAttempts)->max('score_percent'),
                'lowest' => (clone $gradedAttempts)->min('score_percent'),
                'passed' => (clone $gradedAttempts)->where('passed', true)->count(),
                'pending_review' => $pendingReviewCount,
            ],
        ]);
    }

    public function showAttempt(Request $request, Quiz $quiz, QuizAttempt $attempt): View
    {
        $this->authorize('viewAny', Quiz::class);
        abort_unless((int) $attempt->quiz_id === (int) $quiz->id && $attempt->isSubmitted(), 404);

        $quiz->load(['batch', 'targetTrainee', 'trainingModule', 'questions']);
        $attempt->load(['application.user', 'gradedBy']);

        return view('admin.learning.quiz-attempt-show', [
            'quiz' => $quiz,
            'attempt' => $attempt,
            'isAdminView' => true,
        ]);
    }

    public function gradeAttempt(
        Request $request,
        Quiz $quiz,
        QuizAttempt $attempt,
        QuizGradingService $gradingService,
    ): RedirectResponse {
        $this->authorize('grade', $attempt);
        abort_unless((int) $attempt->quiz_id === (int) $quiz->id && $attempt->isSubmitted(), 404);

        $validated = $request->validate([
            'scores' => ['nullable', 'array'],
            'scores.*' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'question_feedback' => ['nullable', 'array'],
            'question_feedback.*' => ['nullable', 'string', 'max:2000'],
            'trainer_feedback' => ['nullable', 'string', 'max:4000'],
        ]);

        $graded = $gradingService->gradeManual(
            $attempt,
            $request->user(),
            $validated['scores'] ?? [],
            $validated['question_feedback'] ?? [],
            $validated['trainer_feedback'] ?? null,
        );

        $graded->load(['application.user', 'quiz']);
        AdminActivityLog::record($request->user(), 'admin.quiz_attempt.graded', $graded, [
            'quiz_id' => $quiz->id,
            'quiz_title' => $quiz->title,
            'attempt_number' => $graded->attempt_number,
            'earned_points' => $graded->earned_points,
            'total_points' => $graded->total_points,
            'score_percent' => $graded->score_percent,
            'passed' => $graded->passed,
        ]);

        if ($graded->application?->user) {
            $statusLabel = $graded->passed ? 'Passed' : 'Did not pass';
            app(NotificationHub::class)->sendPayload(
                recipients: $graded->application->user,
                payload: new NotificationPayload(
                    category: NotificationCategory::Classroom,
                    event: 'lms.quiz_graded',
                    title: 'Quiz graded: '.$quiz->title,
                    message: 'Your submission for '.$quiz->title.' was checked. Final score: '.number_format((float) $graded->score_percent, 1).'% ('.$statusLabel.').',
                    url: route('trainee.quiz-attempts.result', $graded),
                    stage: 'training',
                    actionLabel: 'View graded result',
                    icon: 'clipboard-check',
                    dedupeKey: 'trainee-quiz-graded:'.$graded->id,
                    meta: [
                        'quiz_id' => $quiz->id,
                        'quiz_attempt_id' => $graded->id,
                        'score_percent' => (float) $graded->score_percent,
                        'passed' => (bool) $graded->passed,
                    ],
                ),
                sendMail: false,
            );
        }

        return redirect()
            ->route('admin.learning.quizzes.attempts.show', [$quiz, $graded])
            ->with('saved', 'Quiz score and feedback saved. Final score: '.number_format((float) $graded->score_percent, 1).'%.');
    }

    public function downloadAttemptSubmission(
        Request $request,
        Quiz $quiz,
        QuizAttempt $attempt,
        int $question,
    ): BinaryFileResponse {
        $this->authorize('viewAny', Quiz::class);
        abort_unless((int) $attempt->quiz_id === (int) $quiz->id, 404);

        $fileMeta = $attempt->answerFile($question);
        abort_unless($fileMeta !== null, 404);

        return QuizSubmissionFileSecurity::downloadResponse($fileMeta);
    }
}
