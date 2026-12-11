@extends('trainee.layouts.app', ['title' => 'Graduate Home | MCARE'])

@section('content')
<section class="space-y-7">
    <header class="border-b border-slate-200 pb-6">
        <p class="dashboard-section-kicker">Graduate account</p>
        <div class="mt-3 flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
            <div><h1 class="dashboard-section-title">Welcome back, {{ $application->first_name }}.</h1><p class="mt-2 max-w-2xl text-sm leading-6 text-slate-600">Your MCARE training history, completion records, and graduate opportunities stay in the same account.</p></div>
            <a href="{{ route('trainee.career-hub') }}" class="primary-action inline-flex w-full items-center justify-center gap-2 sm:w-auto sm:self-start"><x-dashboard-icon name="briefcase" class="h-4 w-4" />Open Career Hub</a>
        </div>
    </header>

    @if (($pendingCertificateCount ?? 0) > 0)
        <div class="flex flex-col gap-3 rounded-xl border border-sky-200 bg-sky-50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm font-bold text-sky-950">Placement certificate action required</p>
                <p class="mt-0.5 text-sm text-sky-900/80">You have {{ $pendingCertificateCount }} approved {{ str('placement')->plural($pendingCertificateCount) }} awaiting a placement certificate upload.</p>
            </div>
            <a href="{{ route('trainee.achievements') }}" class="primary-action shrink-0 text-sm">Upload certificate →</a>
        </div>
    @endif

    @if (isset($alumniProfile) && $alumniProfile)
        <section class="dashboard-panel flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between" aria-labelledby="availability-title">
            <div>
                <p id="availability-title" class="dashboard-section-kicker">Caregiver availability</p>
                <p class="mt-1 text-lg font-black text-slate-950">{{ $alumniProfile->is_available_for_duty ? 'Available for Duty' : 'Currently unavailable' }}</p>
                <p class="mt-0.5 text-xs text-slate-500">{{ $alumniProfile->availability_updated_at ? 'Updated '.$alumniProfile->availability_updated_at->diffForHumans() : 'Toggle to let MCARE know you are ready for placement.' }}</p>
            </div>
            @include('trainee.partials.career-availability-toggle', [
                'action' => route('trainee.career-hub.availability'),
                'alumniProfile' => $alumniProfile,
            ])
        </section>
    @endif

    <div class="grid grid-cols-2 gap-3 xl:grid-cols-3" data-trainee-stat-cards>
        <article class="dashboard-panel flex items-start justify-between gap-3" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="text-xs font-black uppercase tracking-wide text-slate-500">Training status</p>
                <p class="mt-2 text-xl font-black text-slate-950">{{ $application->learningStatusLabel() }}</p>
                <p class="mt-1 text-sm text-slate-500">Your account keeps its training record.</p>
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-emerald-50 text-emerald-700 ring-1 ring-emerald-100" data-trainee-stat-icon><x-dashboard-icon name="award" /></span>
        </article>
        <article class="dashboard-panel flex items-start justify-between gap-3" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="text-xs font-black uppercase tracking-wide text-slate-500">Course grades</p>
                <p class="mt-2 text-xl font-black text-slate-950">{{ $application->program ?: 'Caregiving NC II' }}</p>
                <p class="mt-1 text-sm text-slate-500">{{ $evaluatedGradeCount }} trainer-validated {{ str('grade')->plural($evaluatedGradeCount) }}</p>
                <a href="{{ route('trainee.grades') }}" class="mt-2 inline-flex min-h-10 items-center text-sm font-bold text-purple-700 hover:text-purple-900">View Grades →</a>
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-purple-50 text-purple-700 ring-1 ring-purple-100" data-trainee-stat-icon><x-dashboard-icon name="chart-column" /></span>
        </article>
        <article class="dashboard-panel col-span-2 xl:col-span-1 flex items-start justify-between gap-3" data-trainee-stat-card>
            <div class="min-w-0" data-trainee-stat-body>
                <p class="text-xs font-black uppercase tracking-wide text-slate-500">Documents</p>
                <p class="mt-2 text-xl font-black text-slate-950">{{ $stats['documents'] }} files</p>
                <a href="{{ route('trainee.documents') }}" class="mt-1 inline-flex min-h-10 items-center text-sm font-bold text-purple-700 hover:text-purple-900">View certificates and records →</a>
            </div>
            <span class="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-sky-50 text-sky-700 ring-1 ring-sky-100" data-trainee-stat-icon><x-dashboard-icon name="file-text" /></span>
        </article>
    </div>

    <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_22rem]">
        <section class="dashboard-panel" aria-labelledby="graduate-history-title">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"><div class="min-w-0"><p class="dashboard-section-kicker">Completed training</p><h2 id="graduate-history-title" class="mt-1 text-2xl font-black text-slate-950">Your MCARE history</h2></div><span class="self-start rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">{{ $batch ? 'Graduated in this batch' : 'Verified graduate' }}</span></div>
            <div class="mt-5 grid gap-3 sm:grid-cols-2">
                <div class="rounded-xl border border-slate-100 bg-slate-50 p-4"><p class="text-xs font-bold uppercase text-slate-500">Program</p><p class="mt-1 font-bold text-slate-950">{{ $application->program }}</p></div>
                <div class="rounded-xl border border-slate-100 bg-slate-50 p-4"><p class="text-xs font-bold uppercase text-slate-500">Batch</p><p class="mt-1 font-bold text-slate-950">{{ $batch ? $batch->name.' '.$batch->year : 'Recorded training batch' }}</p></div>
            </div>
            <p class="mt-5 text-sm leading-6 text-slate-600">Uploaded learning modules, quizzes, progress controls, and classroom posting close after graduation. Only grades formally evaluated by a trainer remain visible under Grades, while certificates and official records stay under Documents.</p>
        </section>
        <section class="dashboard-panel" aria-labelledby="graduate-jobs-title">
            <div class="flex flex-wrap items-center justify-between gap-2"><h2 id="graduate-jobs-title" class="text-xl font-black text-slate-950">Latest opportunities</h2><a href="{{ route('trainee.career-hub') }}" class="inline-flex min-h-10 items-center text-sm font-bold text-purple-700 hover:text-purple-900">View all →</a></div>
            <div class="mt-4 space-y-3">
                @forelse($careerJobs as $job)
                    <a href="{{ route('trainee.career-hub.apply-form', $job) }}" class="block rounded-xl border border-slate-100 bg-slate-50 p-4 transition hover:border-purple-200 hover:bg-purple-50/40"><p class="font-bold text-slate-950">{{ $job->listingTitle() }}</p><p class="mt-1 text-sm text-slate-600">{{ $job->estimated_salary ?: 'Salary not listed' }} · Start {{ $job->estimated_start_date->format('M d, Y') }}</p></a>
                @empty
                    <p class="text-sm leading-6 text-slate-500">No open careers yet.</p>
                @endforelse
            </div>
        </section>
    </div>
</section>
@endsection
