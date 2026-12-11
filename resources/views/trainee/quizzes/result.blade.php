@extends('trainee.layouts.app', ['title' => 'Quiz Result | MCARE Trainee'])

@section('content')
@php
    $answerReviewAvailable = $answerReviewAvailable ?? false;
    $isPendingReview = $attempt->isPendingReview();
    $moduleReturnUrl = $quiz->training_module_id
        ? route('trainee.modules.show', $quiz->training_module_id).'#assessments'
        : route('trainee.modules.index');
@endphp

<div class="lms-page" data-quiz-result>
    <header class="lms-class-header">
        <div class="min-w-0">
            <p class="lms-eyebrow">Attempt {{ $attempt->attempt_number }} {{ $isPendingReview ? 'submission' : 'result' }}</p>
            <h1>{{ $quiz->title }}</h1>
            <p>Submitted {{ $attempt->submitted_at?->format('M d, Y g:i A') }}</p>
        </div>
        <a href="{{ $moduleReturnUrl }}" class="secondary-action">Back to module</a>
    </header>

    @if(session('saved'))
        <div class="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900" role="status">
            {{ session('saved') }}
        </div>
    @endif

    <section class="lms-result-hero {{ $isPendingReview ? 'is-review' : ($attempt->passed ? 'is-passed' : 'is-review') }}">
        <div class="lms-result-score">
            @if($isPendingReview)
                <span>Review status</span>
                <strong>Pending</strong>
                <small>{{ number_format((float) $attempt->earned_points, 1) }} auto-graded of {{ number_format((float) $attempt->total_points, 1) }} points · Attempt {{ $attempt->attempt_number }}</small>
            @else
                <span>Your score</span>
                <strong>{{ number_format((float) $attempt->score_percent, 1) }}%</strong>
                <small>{{ number_format((float) $attempt->earned_points, 1) }} of {{ number_format((float) $attempt->total_points, 1) }} points · Attempt {{ $attempt->attempt_number }} of {{ $gradedAttemptCount ?? $attempt->attempt_number }}</small>
            @endif
        </div>
        <div>
            @if($isPendingReview)
                <p class="lms-eyebrow">Awaiting trainer review</p>
                <h2>Your submission was received by your trainer.</h2>
                <p>Written/enumeration responses and activity uploads are checked manually before your final score (passing: {{ number_format((float) $quiz->passing_score_percent) }}%) is finalized.</p>
            @else
                <p class="lms-eyebrow">{{ $attempt->passed ? 'Passed' : 'Keep learning' }}</p>
                <h2>{{ $attempt->passed ? 'Great work - you reached the passing score.' : 'Your score has been recorded.' }}</h2>
                <p>The passing score for this quiz is {{ number_format((float) $quiz->passing_score_percent) }}%.</p>
                @if($attempt->trainer_feedback)
                    <p class="mt-2 rounded-lg border border-slate-200 bg-white/80 px-3 py-2 text-sm text-slate-800">
                        <strong>Trainer remarks:</strong> {{ $attempt->trainer_feedback }}
                    </p>
                @endif
            @endif
        </div>
    </section>

    <section class="lms-review-list" aria-labelledby="answer-review-title">
        <div class="lms-section-heading">
            <div>
                <p class="lms-eyebrow">Answer review</p>
                <h2 id="answer-review-title">{{ $answerReviewAvailable ? 'Questions and answers' : 'Your submitted answers' }}</h2>
                @if($isPendingReview)
                    <p>Your trainer will review and score the written/uploaded items below.</p>
                @elseif(! $answerReviewAvailable)
                    <p>Correctness and answer keys unlock after the deadline or your final allowed attempt.</p>
                @endif
            </div>
        </div>

        @foreach($quiz->questions as $questionIndex => $question)
            @php
                $rawAnswer = $attempt->answerFor($question->id);
                $textAnswer = $attempt->answerText($question->id);
                $fileAnswer = $attempt->answerFile($question->id);
                $maxPoints = round((float) $question->points, 2);
                $awardedPoints = $attempt->manualAwardedPoints($question->id);
                $itemFeedback = $attempt->manualFeedback($question->id);
                $selectedIndex = (! $question->requiresManualGrading() && is_numeric($rawAnswer)) ? (int) $rawAnswer : null;
                $selectedOption = $selectedIndex !== null ? data_get($question->options, $selectedIndex) : null;
                $correctOption = $answerReviewAvailable && $question->requiresOptions()
                    ? data_get($question->options, (int) $question->correct_option)
                    : null;
                $isCorrect = $answerReviewAvailable && ! $question->requiresManualGrading()
                    ? ($selectedIndex !== null && $selectedIndex === (int) $question->correct_option)
                    : false;
                $manualScoredFull = $question->requiresManualGrading() && $awardedPoints !== null && $awardedPoints >= $maxPoints;
                $manualScoredPartial = $question->requiresManualGrading() && $awardedPoints !== null && $awardedPoints > 0 && $awardedPoints < $maxPoints;
            @endphp
            <article class="lms-review-card {{ $question->requiresManualGrading() ? ($awardedPoints !== null ? ($awardedPoints > 0 ? 'is-correct' : 'is-incorrect') : '') : ($answerReviewAvailable ? ($isCorrect ? 'is-correct' : 'is-incorrect') : '') }}">
                <header class="flex flex-wrap items-center justify-between gap-2">
                    <span>Question {{ $questionIndex + 1 }}</span>
                    @if($question->requiresManualGrading())
                        @if($isPendingReview || $awardedPoints === null)
                            <span class="lms-status-chip is-amber">Pending trainer check</span>
                        @else
                            <span class="lms-status-chip {{ $manualScoredFull ? 'is-green' : ($manualScoredPartial ? 'is-amber' : 'is-red') }}">
                                {{ rtrim(rtrim(number_format($awardedPoints, 2), '0'), '.') }} / {{ rtrim(rtrim(number_format($maxPoints, 2), '0'), '.') }} pts
                            </span>
                        @endif
                    @elseif($answerReviewAvailable)
                        <span class="lms-status-chip {{ $isCorrect ? 'is-green' : 'is-red' }}">{{ $isCorrect ? 'Completed' : 'Incorrect' }}</span>
                    @else
                        <span class="lms-status-chip is-neutral">Recorded</span>
                    @endif
                </header>
                <h3>{{ $question->prompt }}</h3>
                <dl>
                    <div>
                        <dt>Your answer</dt>
                        <dd>
                            @if($textAnswer !== null)
                                <p class="whitespace-pre-line break-words text-slate-800">{{ $textAnswer }}</p>
                            @endif
                            @if($fileAnswer !== null)
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-slate-800">{{ $fileAnswer['original_name'] ?? 'Submitted Document' }}</span>
                                    <a href="{{ route('trainee.quiz-attempts.download', ['attempt' => $attempt, 'question' => $question->id]) }}" class="inline-flex min-h-10 items-center gap-1.5 rounded-md bg-purple-100 px-3 py-1.5 text-xs font-bold text-purple-800 hover:bg-purple-200">
                                        Download File
                                    </a>
                                </div>
                            @endif
                            @if($textAnswer === null && $fileAnswer === null)
                                {{ $selectedOption ?? 'No answer' }}
                            @endif
                        </dd>
                    </div>
                    @if($answerReviewAvailable && ! $question->requiresManualGrading() && ! $isCorrect && $correctOption)
                        <div><dt>Correct answer</dt><dd>{{ $correctOption }}</dd></div>
                    @endif
                    @if($itemFeedback !== null)
                        <div><dt>Trainer feedback</dt><dd class="whitespace-pre-line text-slate-700">{{ $itemFeedback }}</dd></div>
                    @endif
                </dl>
            </article>
        @endforeach
    </section>
</div>
@endsection
