<?php

namespace App\Policies;

use App\Models\QuizAttempt;
use App\Models\User;

class QuizAttemptPolicy
{
    public function view(User $user, QuizAttempt $attempt): bool
    {
        if ($user->hasRole('admin') && $user->hasPermissionTo('grades.view')) {
            return true;
        }

        if ($this->trainerCanReview($user, $attempt)) {
            return true;
        }

        return $user->hasPermissionTo('grades.view')
            && (int) $attempt->application()->value('user_id') === $user->getKey();
    }

    public function update(User $user, QuizAttempt $attempt): bool
    {
        return $this->traineeOwnsOpenAttempt($user, $attempt);
    }

    public function submit(User $user, QuizAttempt $attempt): bool
    {
        return $this->traineeOwnsOpenAttempt($user, $attempt);
    }

    public function grade(User $user, QuizAttempt $attempt): bool
    {
        if (! $user->hasPermissionTo('grades.view')) {
            return false;
        }

        return $user->hasRole('admin') || $this->trainerCanReview($user, $attempt);
    }

    private function trainerCanReview(User $user, QuizAttempt $attempt): bool
    {
        if (! ($user->hasRole('trainer') && $user->hasPermissionTo('grades.view'))) {
            return false;
        }

        $quiz = $attempt->relationLoaded('quiz')
            ? $attempt->quiz
            : $attempt->quiz()->with('batch')->first();

        if (! $quiz) {
            return false;
        }

        if ((int) $quiz->trainer_id === $user->getKey()) {
            return true;
        }

        $batchTrainerId = $quiz->relationLoaded('batch')
            ? $quiz->batch?->trainer_id
            : $quiz->batch()->value('trainer_id');

        return $batchTrainerId !== null && (int) $batchTrainerId === $user->getKey();
    }

    private function traineeOwnsOpenAttempt(User $user, QuizAttempt $attempt): bool
    {
        return $user->hasRole('trainee')
            && $user->hasPermissionTo('quizzes.take')
            && ! $attempt->isSubmitted()
            && (int) $attempt->application()->value('user_id') === $user->getKey();
    }
}
