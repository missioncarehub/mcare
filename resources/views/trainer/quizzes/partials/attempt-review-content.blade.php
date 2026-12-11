@php
    $learner = $attempt->application;
    $learnerName = $learner
        ? trim($learner->first_name.' '.$learner->last_name)
        : ($learner?->user?->name ?? 'Trainee');
    $resultsUrl = $isAdminView
        ? route('admin.learning.quizzes.results', $quiz)
        : route('trainer.quizzes.results', $quiz);
    $gradeAction = $isAdminView
        ? route('admin.learning.quizzes.attempts.grade', [$quiz, $attempt])
        : route('trainer.quizzes.attempts.grade', [$quiz, $attempt]);
    $downloadRouteName = $isAdminView
        ? 'admin.learning.quizzes.attempts.download'
        : 'trainer.quizzes.attempts.download';
    $hasManualQuestions = $quiz->requiresManualGrading();
    $isPendingReview = $attempt->isPendingReview();
@endphp

<div class="lms-page space-y-6" data-quiz-attempt-review>
    <header class="flex flex-col gap-4 border-b border-slate-200 pb-6 sm:flex-row sm:items-end sm:justify-between">
        <div class="min-w-0">
            <p class="text-xs font-bold uppercase tracking-wider text-purple-700">
                Quiz output check · Attempt #{{ $attempt->attempt_number }}
            </p>
            <h1 class="mt-1 text-2xl font-bold text-slate-950 sm:text-3xl">{{ $quiz->title }}</h1>
            <p class="mt-1 text-sm text-slate-600">
                Submitted by <strong class="text-slate-900">{{ $learnerName }}</strong>
                @if($learner?->email) ({{ $learner->email }}) @endif
                · {{ $attempt->submitted_at?->format('M d, Y g:i A') ?? '—' }}
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ $resultsUrl }}" class="secondary-action">Back to quiz results</a>
        </div>
    </header>

    @if(session('saved'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900" role="status">
            {{ session('saved') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900" role="alert">
            <strong class="font-bold">Please check the scores below:</strong>
            <span class="ml-1">{{ $errors->first() }}</span>
        </div>
    @endif

    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Attempt summary">
        <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <span class="text-xs font-bold uppercase tracking-wider text-slate-500">Review status</span>
            <div class="mt-2">
                @if($isPendingReview)
                    <span class="inline-flex items-center rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800 ring-1 ring-amber-200">
                        Pending trainer review
                    </span>
                @elseif($attempt->passed)
                    <span class="inline-flex items-center rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800 ring-1 ring-emerald-200">
                        Graded · Passed
                    </span>
                @else
                    <span class="inline-flex items-center rounded-full bg-rose-50 px-3 py-1 text-xs font-bold text-rose-800 ring-1 ring-rose-200">
                        Graded · Did not pass
                    </span>
                @endif
            </div>
            @if($attempt->graded_at)
                <small class="mt-2 block text-xs text-slate-500">
                    Checked {{ $attempt->graded_at->format('M d, Y g:i A') }}
                    @if($attempt->gradedBy) by {{ $attempt->gradedBy->name }} @endif
                </small>
            @endif
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <span class="text-xs font-bold uppercase tracking-wider text-slate-500">Points</span>
            <strong class="mt-1 block text-2xl font-bold text-slate-950">
                {{ number_format((float) $attempt->earned_points, 2) }} / {{ number_format((float) $attempt->total_points, 2) }}
            </strong>
            <small class="text-xs text-slate-500">{{ $isPendingReview ? 'Auto-graded items only so far' : 'Final total points' }}</small>
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <span class="text-xs font-bold uppercase tracking-wider text-sky-700">Percentage</span>
            <strong class="mt-1 block text-2xl font-bold text-sky-950">
                {{ $isPendingReview ? 'Pending' : number_format((float) $attempt->score_percent, 1).'%' }}
            </strong>
            <small class="text-xs text-slate-500">Passing score: {{ rtrim(rtrim(number_format((float) $quiz->passing_score_percent, 2), '0'), '.') }}%</small>
        </article>

        <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
            <span class="text-xs font-bold uppercase tracking-wider text-purple-700">Outputs submitted</span>
            <strong class="mt-1 block text-2xl font-bold text-purple-950">
                {{ $attempt->submittedTexts()->count() }} written · {{ $attempt->submittedFiles()->count() }} {{ \Illuminate\Support\Str::plural('file', $attempt->submittedFiles()->count()) }}
            </strong>
            <small class="text-xs text-slate-500">{{ $quiz->questions->count() }} total {{ \Illuminate\Support\Str::plural('question', $quiz->questions->count()) }}</small>
        </article>
    </section>

    <form method="POST" action="{{ $gradeAction }}" class="space-y-5">
        @csrf
        @method('PATCH')

        <div class="space-y-4">
            @foreach($quiz->questions as $questionIndex => $question)
                @php
                    $rawAnswer = $attempt->answerFor($question->id);
                    $textAnswer = $attempt->answerText($question->id);
                    $fileAnswer = $attempt->answerFile($question->id);
                    $maxPoints = round((float) $question->points, 2);
                    $existingScore = $attempt->manualAwardedPoints($question->id);
                    $existingFeedback = $attempt->manualFeedback($question->id);
                    $selectedIndex = (! $question->requiresManualGrading() && is_numeric($rawAnswer)) ? (int) $rawAnswer : null;
                    $selectedOption = $selectedIndex !== null ? data_get($question->options, $selectedIndex) : null;
                    $correctOption = $question->requiresOptions() ? data_get($question->options, (int) $question->correct_option) : null;
                    $isObjectiveCorrect = ! $question->requiresManualGrading()
                        && $selectedIndex !== null
                        && $selectedIndex === (int) $question->correct_option;
                @endphp

                <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-review-question="{{ $question->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 pb-3">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-xs font-bold uppercase tracking-wider text-slate-500">Question {{ $questionIndex + 1 }}</span>
                                <span class="rounded-md bg-purple-50 px-2 py-0.5 text-[11px] font-bold text-purple-800 ring-1 ring-purple-200">
                                    {{ $question->typeLabel() }}
                                </span>
                                <span class="text-xs font-semibold text-slate-500">Max {{ rtrim(rtrim(number_format($maxPoints, 2), '0'), '.') }} {{ \Illuminate\Support\Str::plural('pt', $maxPoints) }}</span>
                            </div>
                            <h2 class="mt-2 text-base font-bold text-slate-950">{{ $question->prompt }}</h2>
                        </div>

                        @if(! $question->requiresManualGrading())
                            <span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-bold ring-1 {{ $isObjectiveCorrect ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-rose-50 text-rose-800 ring-rose-200' }}">
                                {{ $isObjectiveCorrect ? 'Correct · '.rtrim(rtrim(number_format($maxPoints, 2), '0'), '.').' / '.rtrim(rtrim(number_format($maxPoints, 2), '0'), '.').' pts' : 'Incorrect · 0 / '.rtrim(rtrim(number_format($maxPoints, 2), '0'), '.').' pts' }}
                            </span>
                        @elseif($existingScore !== null)
                            <span class="inline-flex items-center rounded-full bg-sky-50 px-3 py-1 text-xs font-bold text-sky-900 ring-1 ring-sky-200">
                                Scored: {{ rtrim(rtrim(number_format($existingScore, 2), '0'), '.') }} / {{ rtrim(rtrim(number_format($maxPoints, 2), '0'), '.') }} pts
                            </span>
                        @else
                            <span class="inline-flex items-center rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800 ring-1 ring-amber-200">
                                Needs trainer check
                            </span>
                        @endif
                    </div>

                    <div class="mt-4 space-y-4">
                        @if(! $question->requiresManualGrading())
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                                    <p class="text-[11px] font-bold uppercase tracking-wide text-slate-500">Trainee answer</p>
                                    <p class="mt-1 text-sm font-semibold text-slate-900">
                                        @if($selectedOption !== null)
                                            {{ chr(65 + $selectedIndex) }}. {{ $selectedOption }}
                                        @else
                                            <span class="text-slate-400 italic">No answer selected</span>
                                        @endif
                                    </p>
                                </div>
                                <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-3">
                                    <p class="text-[11px] font-bold uppercase tracking-wide text-emerald-700">Answer key</p>
                                    <p class="mt-1 text-sm font-semibold text-emerald-950">
                                        {{ chr(65 + (int) $question->correct_option) }}. {{ $correctOption }}
                                    </p>
                                </div>
                            </div>
                        @else
                            @if($textAnswer !== null)
                                <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                                    <p class="text-[11px] font-bold uppercase tracking-wide text-slate-500">Trainee written / enumeration answer</p>
                                    <div class="mt-2 whitespace-pre-line break-words text-sm leading-6 text-slate-900">{{ $textAnswer }}</div>
                                </div>
                            @endif

                            @if($fileAnswer !== null)
                                <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-purple-200 bg-purple-50/60 p-4">
                                    <div class="flex min-w-0 items-center gap-3">
                                        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-purple-100 text-purple-700">
                                            <x-dashboard-icon name="document" class="h-5 w-5" />
                                        </span>
                                        <div class="min-w-0">
                                            <p class="text-[11px] font-bold uppercase tracking-wide text-purple-700">Uploaded activity file (verified safe)</p>
                                            <p class="truncate text-sm font-bold text-slate-900">{{ $fileAnswer['original_name'] ?? 'Submitted file' }}</p>
                                            <p class="text-xs text-slate-500">
                                                {{ $fileAnswer['mime_type'] ?? 'File' }}
                                                @if(! empty($fileAnswer['file_size']))
                                                    · {{ \App\Support\TrainingModuleFiles::formatBytes((int) $fileAnswer['file_size']) }}
                                                @endif
                                            </p>
                                        </div>
                                    </div>
                                    <a href="{{ route($downloadRouteName, ['quiz' => $quiz, 'attempt' => $attempt, 'question' => $question->id]) }}"
                                       class="primary-action text-xs py-2 px-3.5">
                                        Download &amp; inspect file
                                    </a>
                                </div>
                            @endif

                            @if($textAnswer === null && $fileAnswer === null)
                                <div class="rounded-xl border border-dashed border-slate-300 bg-slate-50 p-4 text-sm italic text-slate-500">
                                    No written response or file was submitted for this item.
                                </div>
                            @endif

                            <div class="grid gap-4 rounded-xl border border-amber-200/80 bg-amber-50/40 p-4 sm:grid-cols-[14rem_minmax(0,1fr)]">
                                <div>
                                    <label for="score-{{ $question->id }}" class="block text-xs font-bold uppercase tracking-wide text-slate-700">
                                        Points awarded (0 – {{ rtrim(rtrim(number_format($maxPoints, 2), '0'), '.') }})
                                    </label>
                                    <input
                                        id="score-{{ $question->id }}"
                                        type="number"
                                        name="scores[{{ $question->id }}]"
                                        value="{{ old('scores.'.$question->id, $existingScore !== null ? $existingScore : (($textAnswer === null && $fileAnswer === null) ? 0 : '')) }}"
                                        min="0"
                                        max="{{ $maxPoints }}"
                                        step="0.25"
                                        required
                                        class="form-field mt-1.5 w-full bg-white font-bold"
                                        placeholder="0 to {{ rtrim(rtrim(number_format($maxPoints, 2), '0'), '.') }}"
                                    >
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        <button type="button" class="inline-flex min-h-10 items-center justify-center rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-100" data-quick-score-target="score-{{ $question->id }}" data-quick-score="0">0</button>
                                        <button type="button" class="inline-flex min-h-10 items-center justify-center rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-100" data-quick-score-target="score-{{ $question->id }}" data-quick-score="{{ round($maxPoints / 2, 2) }}">Half</button>
                                        <button type="button" class="inline-flex min-h-10 items-center justify-center rounded-md border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-800 hover:bg-emerald-100" data-quick-score-target="score-{{ $question->id }}" data-quick-score="{{ $maxPoints }}">Full ({{ rtrim(rtrim(number_format($maxPoints, 2), '0'), '.') }})</button>
                                    </div>
                                    @error('scores.'.$question->id)
                                        <p class="mt-1 text-xs font-semibold text-rose-700">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div>
                                    <label for="feedback-{{ $question->id }}" class="block text-xs font-bold uppercase tracking-wide text-slate-700">
                                        Item remarks / feedback (Optional)
                                    </label>
                                    <textarea
                                        id="feedback-{{ $question->id }}"
                                        name="question_feedback[{{ $question->id }}]"
                                        rows="2"
                                        maxlength="2000"
                                        class="form-field mt-1.5 w-full bg-white text-sm"
                                        placeholder="Explain missing items, corrections, or commendations..."
                                    >{{ old('question_feedback.'.$question->id, $existingFeedback) }}</textarea>
                                    @error('question_feedback.'.$question->id)
                                        <p class="mt-1 text-xs font-semibold text-rose-700">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>

        @if($hasManualQuestions)
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm space-y-4">
                <div>
                    <label for="overall-trainer-feedback" class="block text-xs font-bold uppercase tracking-wide text-slate-700">
                        Overall trainer remarks (Optional)
                    </label>
                    <textarea
                        id="overall-trainer-feedback"
                        name="trainer_feedback"
                        rows="3"
                        maxlength="4000"
                        class="form-field mt-1.5 w-full text-sm"
                        placeholder="Add an overall note for the trainee about their submission..."
                    >{{ old('trainer_feedback', $attempt->trainer_feedback) }}</textarea>
                    @error('trainer_feedback')
                        <p class="mt-1 text-xs font-semibold text-rose-700">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                    <p class="text-xs text-slate-500">
                        Saving recalculates the final percentage against the {{ rtrim(rtrim(number_format((float) $quiz->passing_score_percent, 2), '0'), '.') }}% passing score and notifies the trainee.
                    </p>
                    <div class="flex w-full flex-col-reverse gap-2 sm:w-auto sm:flex-row sm:items-center">
                        <a href="{{ $resultsUrl }}" class="secondary-action w-full justify-center sm:w-auto">Cancel</a>
                        <button type="submit" class="primary-action w-full justify-center sm:w-auto">
                            {{ $isPendingReview ? 'Save & finalize grade' : 'Update grade & feedback' }}
                        </button>
                    </div>
                </div>
            </section>
        @endif
    </form>
</div>

<script>
    document.querySelectorAll('[data-quick-score-target]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = document.getElementById(btn.dataset.quickScoreTarget);
            if (target) {
                target.value = btn.dataset.quickScore ?? '';
                target.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
    });
</script>
