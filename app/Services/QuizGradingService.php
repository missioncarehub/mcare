<?php

namespace App\Services;

use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuizGradingService
{
    /**
     * Persist a submitted attempt using only server-owned answer keys.
     * Quizzes with enumeration or file-upload items enter pending_review
     * so the trainer can inspect and score the trainee's outputs before
     * pass/fail status is finalized.
     *
     * @param  array<int|string, mixed>  $answers
     */
    public function grade(QuizAttempt $attempt, array $answers): QuizAttempt
    {
        return DB::transaction(function () use ($attempt, $answers): QuizAttempt {
            $lockedAttempt = QuizAttempt::query()
                ->lockForUpdate()
                ->findOrFail($attempt->getKey());

            // Retried submissions are idempotent and never overwrite a submitted/final score.
            if ($lockedAttempt->isSubmitted()) {
                return $lockedAttempt;
            }

            $quiz = Quiz::query()
                ->with('questions')
                ->findOrFail($lockedAttempt->quiz_id);
            $result = $this->calculate($quiz, $answers);
            $submittedAt = now();
            $requiresManualReview = $result['requires_manual_review'];

            $lockedAttempt->forceFill([
                'status' => $requiresManualReview
                    ? QuizAttempt::STATUS_PENDING_REVIEW
                    : QuizAttempt::STATUS_GRADED,
                'answers' => $result['answers'],
                'earned_points' => $result['earned_points'],
                'total_points' => $result['total_points'],
                'score_percent' => $result['score_percent'],
                'passed' => $requiresManualReview ? false : $result['passed'],
                'started_at' => $lockedAttempt->started_at ?: $submittedAt,
                'submitted_at' => $submittedAt,
                'graded_at' => $requiresManualReview ? null : $submittedAt,
            ])->save();

            return $lockedAttempt->refresh();
        });
    }

    /**
     * Apply trainer/admin manual grading for enumeration and file-upload items,
     * recomputing objective items from server answer keys so totals stay exact.
     *
     * @param  array<int|string, mixed>  $questionScores
     * @param  array<int|string, mixed>  $questionFeedback
     */
    public function gradeManual(
        QuizAttempt $attempt,
        User $grader,
        array $questionScores,
        array $questionFeedback = [],
        ?string $overallFeedback = null,
    ): QuizAttempt {
        return DB::transaction(function () use (
            $attempt,
            $grader,
            $questionScores,
            $questionFeedback,
            $overallFeedback,
        ): QuizAttempt {
            $lockedAttempt = QuizAttempt::query()
                ->lockForUpdate()
                ->findOrFail($attempt->getKey());

            if (! $lockedAttempt->isSubmitted()) {
                throw ValidationException::withMessages([
                    'attempt' => 'This attempt is still in progress and cannot be graded yet.',
                ]);
            }

            $quiz = Quiz::query()
                ->with('questions')
                ->findOrFail($lockedAttempt->quiz_id);

            $storedAnswers = is_array($lockedAttempt->answers) ? $lockedAttempt->answers : [];
            $updatedAnswers = [];
            $earnedPoints = 0.0;
            $totalPoints = 0.0;
            $errors = [];

            foreach ($quiz->questions as $question) {
                $qId = $question->getKey();
                $key = (string) $qId;
                $maxPoints = round((float) $question->points, 2);
                $totalPoints += $maxPoints;
                $rawAnswer = $storedAnswers[$qId] ?? $storedAnswers[$key] ?? null;

                if (! $question->requiresManualGrading()) {
                    $normalized = $question->normalizedOptionIndex($rawAnswer);
                    $updatedAnswers[$key] = $normalized;

                    if ($question->isCorrectOption($normalized)) {
                        $earnedPoints += $maxPoints;
                    }

                    continue;
                }

                $submittedScore = $questionScores[$qId] ?? $questionScores[$key] ?? null;
                if ($submittedScore === null || $submittedScore === '' || ! is_numeric($submittedScore)) {
                    $errors["scores.{$qId}"] = "Enter a valid score between 0 and {$maxPoints}.";

                    continue;
                }

                $awarded = round((float) $submittedScore, 2);
                if ($awarded < 0 || $awarded > $maxPoints + 0.0001) {
                    $errors["scores.{$qId}"] = "Score must be between 0 and {$maxPoints} points.";

                    continue;
                }
                $awarded = min($awarded, $maxPoints);

                $feedback = trim((string) ($questionFeedback[$qId] ?? $questionFeedback[$key] ?? ''));
                $entry = is_array($rawAnswer)
                    ? $rawAnswer
                    : (is_string($rawAnswer) && filled(trim($rawAnswer))
                        ? ['type' => 'text', 'content' => trim($rawAnswer)]
                        : ['type' => 'empty']);

                $entry['awarded_points'] = $awarded;
                if ($feedback !== '') {
                    $entry['trainer_feedback'] = $feedback;
                } else {
                    unset($entry['trainer_feedback']);
                }

                $updatedAnswers[$key] = $entry;
                $earnedPoints += $awarded;
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $earnedPoints = round($earnedPoints, 2);
            $totalPoints = round($totalPoints, 2);
            $scorePercent = $totalPoints > 0
                ? round(($earnedPoints / $totalPoints) * 100, 2)
                : 0.0;
            $passed = $totalPoints > 0
                ? ($scorePercent >= (float) $quiz->passing_score_percent)
                : true;

            $lockedAttempt->forceFill([
                'status' => QuizAttempt::STATUS_GRADED,
                'answers' => $updatedAnswers,
                'earned_points' => $earnedPoints,
                'total_points' => $totalPoints,
                'score_percent' => $scorePercent,
                'passed' => $passed,
                'graded_at' => now(),
                'graded_by_id' => $grader->id,
                'trainer_feedback' => filled($overallFeedback) ? trim((string) $overallFeedback) : null,
            ])->save();

            return $lockedAttempt->refresh();
        });
    }

    /**
     * Finalize any abandoned in-progress attempts whose deadline + grace window
     * has elapsed so they surface cleanly on trainer/admin submission lists.
     */
    public function finalizeExpiredAttemptsFor(Quiz $quiz): int
    {
        $finalized = 0;

        $openAttempts = $quiz->attempts()
            ->with('quiz')
            ->where('status', QuizAttempt::STATUS_IN_PROGRESS)
            ->get();

        foreach ($openAttempts as $attempt) {
            if ($attempt->isExpiredAt() && ! $attempt->acceptsExpirationSubmissionAt()) {
                $this->grade($attempt, $attempt->answers ?? []);
                $finalized++;
            }
        }

        return $finalized;
    }

    /**
     * Calculate a score without trusting client-provided points or answer keys.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array{
     *     answers: array<int|string, mixed>,
     *     earned_points: float,
     *     total_points: float,
     *     score_percent: float,
     *     passed: bool,
     *     requires_manual_review: bool
     * }
     */
    public function calculate(Quiz $quiz, array $answers): array
    {
        $quiz->loadMissing('questions');

        $normalizedAnswers = [];
        $earnedPoints = 0.0;
        $totalPoints = 0.0;
        $requiresManualReview = false;

        $quiz->questions->each(function (QuizQuestion $question) use (
            $answers,
            &$normalizedAnswers,
            &$earnedPoints,
            &$totalPoints,
            &$requiresManualReview,
        ): void {
            $questionId = $question->getKey();
            $answer = $answers[$questionId] ?? $answers[(string) $questionId] ?? null;
            $points = (float) $question->points;
            $totalPoints += $points;

            if ($question->isFileUpload()) {
                $requiresManualReview = true;
                if (is_array($answer) && ($answer['type'] ?? null) === 'file' && filled($answer['file_path'] ?? null)) {
                    $normalizedAnswers[(string) $questionId] = $answer;
                } else {
                    $normalizedAnswers[(string) $questionId] = null;
                }
            } elseif ($question->isEnumeration()) {
                $requiresManualReview = true;
                if (is_array($answer) && ($answer['type'] ?? null) === 'composite') {
                    $content = trim((string) ($answer['content'] ?? ''));
                    $hasFile = filled($answer['file_path'] ?? null);
                    if ($content !== '' && $hasFile) {
                        $normalizedAnswers[(string) $questionId] = array_merge($answer, [
                            'type' => 'composite',
                            'content' => $content,
                        ]);
                    } elseif ($hasFile) {
                        $normalizedAnswers[(string) $questionId] = [
                            'type' => 'file',
                            'file_path' => $answer['file_path'],
                            'original_name' => $answer['original_name'] ?? 'submission',
                            'mime_type' => $answer['mime_type'] ?? null,
                            'file_size' => $answer['file_size'] ?? null,
                        ];
                    } elseif ($content !== '') {
                        $normalizedAnswers[(string) $questionId] = ['type' => 'text', 'content' => $content];
                    } else {
                        $normalizedAnswers[(string) $questionId] = null;
                    }
                } elseif (is_array($answer) && ($answer['type'] ?? null) === 'file' && filled($answer['file_path'] ?? null)) {
                    $normalizedAnswers[(string) $questionId] = $answer;
                } elseif (is_array($answer) && ($answer['type'] ?? null) === 'text' && filled(trim((string) ($answer['content'] ?? '')))) {
                    $normalizedAnswers[(string) $questionId] = [
                        'type' => 'text',
                        'content' => trim((string) $answer['content']),
                    ];
                } elseif (is_string($answer) && filled(trim($answer))) {
                    $normalizedAnswers[(string) $questionId] = ['type' => 'text', 'content' => trim($answer)];
                } else {
                    $normalizedAnswers[(string) $questionId] = null;
                }
            } else {
                $normalizedAnswer = $question->normalizedOptionIndex($answer);
                $normalizedAnswers[(string) $questionId] = $normalizedAnswer;

                if ($question->isCorrectOption($normalizedAnswer)) {
                    $earnedPoints += $points;
                }
            }
        });

        $earnedPoints = round($earnedPoints, 2);
        $totalPoints = round($totalPoints, 2);
        $scorePercent = $totalPoints > 0
            ? round(($earnedPoints / $totalPoints) * 100, 2)
            : 0.0;

        return [
            'answers' => $normalizedAnswers,
            'earned_points' => $earnedPoints,
            'total_points' => $totalPoints,
            'score_percent' => $scorePercent,
            'passed' => $requiresManualReview
                ? false
                : ($totalPoints > 0 ? ($scorePercent >= (float) $quiz->passing_score_percent) : true),
            'requires_manual_review' => $requiresManualReview,
        ];
    }
}
