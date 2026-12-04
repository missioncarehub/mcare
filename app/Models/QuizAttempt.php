<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class QuizAttempt extends Model
{
    use HasFactory;

    public const EXPIRATION_SUBMISSION_GRACE_SECONDS = 15;

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_GRADED = 'graded';

    protected $fillable = [
        'quiz_id',
        'enrollment_application_id',
        'attempt_number',
        'status',
        'answers',
        'earned_points',
        'total_points',
        'score_percent',
        'passed',
        'started_at',
        'submitted_at',
        'graded_at',
        'graded_by_id',
        'trainer_feedback',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'answers' => 'array',
            'earned_points' => 'decimal:2',
            'total_points' => 'decimal:2',
            'score_percent' => 'decimal:2',
            'passed' => 'boolean',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'graded_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public static function submittedStatuses(): array
    {
        return [
            self::STATUS_PENDING_REVIEW,
            self::STATUS_GRADED,
        ];
    }

    public function scopeSubmitted(Builder $query): Builder
    {
        return $query->whereIn('status', self::submittedStatuses());
    }

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(Quiz::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(EnrollmentApplication::class, 'enrollment_application_id');
    }

    public function gradedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by_id');
    }

    public function isGraded(): bool
    {
        return $this->status === self::STATUS_GRADED;
    }

    public function isPendingReview(): bool
    {
        return $this->status === self::STATUS_PENDING_REVIEW;
    }

    public function isSubmitted(): bool
    {
        return in_array($this->status, self::submittedStatuses(), true);
    }

    public function answerFor(int $questionId): mixed
    {
        $answers = $this->answers ?? [];

        return $answers[$questionId] ?? $answers[(string) $questionId] ?? null;
    }

    public function answerText(int $questionId): ?string
    {
        $answer = $this->answerFor($questionId);

        if (is_string($answer) && filled(trim($answer))) {
            return trim($answer);
        }

        if (is_array($answer) && in_array($answer['type'] ?? null, ['text', 'composite'], true)) {
            $content = trim((string) ($answer['content'] ?? ''));

            return $content !== '' ? $content : null;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function answerFile(int $questionId): ?array
    {
        $answer = $this->answerFor($questionId);

        if (! is_array($answer)) {
            return null;
        }

        if (($answer['type'] ?? null) === 'file' && filled($answer['file_path'] ?? null)) {
            return $answer;
        }

        if (($answer['type'] ?? null) === 'composite' && filled($answer['file_path'] ?? null)) {
            return [
                'type' => 'file',
                'file_path' => $answer['file_path'],
                'original_name' => $answer['original_name'] ?? 'submission',
                'mime_type' => $answer['mime_type'] ?? null,
                'file_size' => $answer['file_size'] ?? null,
            ];
        }

        return null;
    }

    public function manualAwardedPoints(int $questionId): ?float
    {
        $answer = $this->answerFor($questionId);

        if (is_array($answer) && array_key_exists('awarded_points', $answer) && is_numeric($answer['awarded_points'])) {
            return round((float) $answer['awarded_points'], 2);
        }

        return null;
    }

    public function manualFeedback(int $questionId): ?string
    {
        $answer = $this->answerFor($questionId);

        if (is_array($answer) && is_string($answer['trainer_feedback'] ?? null) && trim($answer['trainer_feedback']) !== '') {
            return trim($answer['trainer_feedback']);
        }

        return null;
    }

    /** @return Collection<int|string, array<string, mixed>> */
    public function submittedFiles(): Collection
    {
        return collect($this->answers ?? [])
            ->filter(fn ($ans): bool => is_array($ans)
                && in_array($ans['type'] ?? null, ['file', 'composite'], true)
                && filled($ans['file_path'] ?? null));
    }

    /** @return Collection<int|string, string> */
    public function submittedTexts(): Collection
    {
        return collect($this->answers ?? [])
            ->map(function ($ans): ?string {
                if (is_string($ans) && filled(trim($ans))) {
                    return trim($ans);
                }
                if (is_array($ans) && in_array($ans['type'] ?? null, ['text', 'composite'], true)) {
                    $content = trim((string) ($ans['content'] ?? ''));

                    return $content !== '' ? $content : null;
                }

                return null;
            })
            ->filter(fn ($text): bool => is_string($text) && $text !== '');
    }

    /** @return list<string> */
    public function storedFilePaths(): array
    {
        return $this->submittedFiles()
            ->pluck('file_path')
            ->filter(fn ($path): bool => is_string($path) && str_starts_with($path, 'activity-submissions/') && ! str_contains($path, '..'))
            ->values()
            ->all();
    }

    public function deleteStoredFiles(): void
    {
        $paths = $this->storedFilePaths();
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }
    }

    public function effectiveEndsAt(): ?CarbonInterface
    {
        $quiz = $this->quiz;
        $endsAt = $quiz->due_at?->copy();
        $startedAt = $this->started_at ?? $this->created_at;

        if ($quiz->time_limit_minutes && $startedAt) {
            $timerEndsAt = $startedAt->copy()->addMinutes($quiz->time_limit_minutes);

            if (! $endsAt || $timerEndsAt->lt($endsAt)) {
                $endsAt = $timerEndsAt;
            }
        }

        return $endsAt;
    }

    public function remainingSeconds(?CarbonInterface $at = null): ?int
    {
        $endsAt = $this->effectiveEndsAt();

        if (! $endsAt) {
            return null;
        }

        $at ??= now();

        return max(0, (int) floor($at->diffInSeconds($endsAt, false)));
    }

    public function isExpiredAt(?CarbonInterface $at = null): bool
    {
        $endsAt = $this->effectiveEndsAt();

        if (! $endsAt) {
            return false;
        }

        return $endsAt->lte($at ?? now());
    }

    public function acceptsExpirationSubmissionAt(?CarbonInterface $at = null): bool
    {
        $endsAt = $this->effectiveEndsAt();

        if (! $endsAt) {
            return true;
        }

        $at ??= now();

        return $at->lte($endsAt->copy()->addSeconds(self::EXPIRATION_SUBMISSION_GRACE_SECONDS));
    }
}
