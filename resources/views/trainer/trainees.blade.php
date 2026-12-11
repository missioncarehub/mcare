@extends('trainer.layouts.app', ['title' => 'Trainees | MCARE Trainer'])

@section('content')
<div class="w-full space-y-7">
    <header class="border-b border-stone-200 pb-6">
        <p class="dashboard-section-kicker">Trainees</p>
        <h1 class="dashboard-section-title mt-2 text-3xl">Approved learner roster</h1>
        <p class="mt-2 text-stone-600">Your roster is limited to the current batch assigned by the administrator. Review LMS module progress and training state, and export summaries.</p>
    </header>

    <form method="GET" action="{{ route('trainer.trainees') }}" class="dashboard-panel grid gap-4 md:grid-cols-4">
        <div class="md:col-span-2">
            <label class="mb-2 block text-xs font-bold uppercase text-slate-500">Search</label>
            <input name="search" value="{{ $search }}" class="form-field" placeholder="Search name or email">
        </div>
        <div>
            <label class="mb-2 block text-xs font-bold uppercase text-slate-500">Assigned batch</label>
            <select name="batch_id" class="form-field">
                <option value="">Current assignment</option>
                @foreach($batches as $batch)
                    <option value="{{ $batch->id }}" @selected($batchId === $batch->id)>{{ $batch->name }} {{ $batch->year }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="mb-2 block text-xs font-bold uppercase text-slate-500">Schedule</label>
            <select name="schedule" class="form-field">
                <option value="">AM and PM</option>
                <option value="AM" @selected($schedule === 'AM')>AM</option>
                <option value="PM" @selected($schedule === 'PM')>PM</option>
            </select>
        </div>
        <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap md:col-span-4">
            <button class="primary-action justify-center">Apply filters</button>
            <a href="{{ route('trainer.trainees') }}" class="secondary-action justify-center">Reset</a>
            <a href="{{ route('trainer.trainees.export', request()->query()) }}" class="secondary-action col-span-2 sm:col-span-1 justify-center">Export trainee summary</a>
        </div>
    </form>

    <div class="dashboard-table-wrap">
        <!-- Mobile Roster Cards (<md) -->
        <div class="divide-y divide-stone-200 md:hidden">
            @forelse($trainees as $trainee)
                @php $isGraduated = $trainee->learning_status === \App\Models\EnrollmentApplication::LEARNING_GRADUATED; @endphp
                <article class="space-y-3 bg-white p-4">
                    <div class="flex items-start justify-between gap-2.5">
                        <div class="flex min-w-0 items-center gap-2.5">
                            <x-user-avatar :user="$trainee->user" :name="trim($trainee->first_name.' '.$trainee->last_name)" class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-purple-100 text-xs font-black text-purple-800" />
                            <div class="min-w-0">
                                <p class="truncate font-bold text-stone-950">{{ $trainee->last_name }}, {{ $trainee->first_name }}</p>
                                <p class="truncate text-xs text-stone-500">{{ $trainee->email }}</p>
                                @if($trainee->contact_number)
                                    <p class="mt-0.5 text-[11px] text-stone-400">Tel: {{ $trainee->contact_number }}</p>
                                @endif
                            </div>
                        </div>
                        <span class="shrink-0 inline-flex items-center rounded-full px-2.5 py-1 text-[11px] font-bold ring-1 {{ $isGraduated ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-amber-50 text-amber-800 ring-amber-200' }}">
                            {{ $isGraduated ? 'Graduated' : 'In progress' }}
                        </span>
                    </div>
                    <x-graduate-batch-badge :application="$trainee" />
                    <div class="grid grid-cols-3 gap-2 rounded-lg bg-stone-50 p-2.5 text-center text-[11px]">
                        <div><p class="text-emerald-700">Complete</p><p class="font-bold text-emerald-800">{{ $trainee->moduleProgress->where('status', 'completed')->count() }}</p></div>
                        <div><p class="text-amber-700">Evaluating</p><p class="font-bold text-amber-800">{{ $trainee->moduleProgress->where('status', 'awaiting_evaluation')->count() }}</p></div>
                        <div><p class="text-stone-500">Active</p><p class="font-bold text-stone-800">{{ $trainee->moduleProgress->whereIn('status', ['not_started', 'in_progress', 'needs_remediation'])->count() }}</p></div>
                    </div>
                    <p class="text-xs text-stone-600">
                        <strong>{{ $trainee->batch ? $trainee->batch->name.' '.$trainee->batch->year : 'Unassigned' }}</strong>
                        · {{ $trainee->schedule_preference }} · {{ $trainee->batch?->scheduleLabelFor($trainee->schedule_preference) ?? 'Schedule pending' }}
                    </p>
                </article>
            @empty
                <div class="px-5 py-10 text-center text-stone-600">No approved trainees found.</div>
            @endforelse
        </div>

        <div class="hidden overflow-x-auto md:block">
            <table class="dashboard-table w-full min-w-[52rem]">
            <thead>
                <tr>
                    <th>Trainee</th>
                    <th>Batch / Schedule</th>
                    <th>Module progress</th>
                    <th>Training state</th>
                </tr>
            </thead>
            <tbody>
                @forelse($trainees as $trainee)
                    @php
                        $isGraduated = $trainee->learning_status === \App\Models\EnrollmentApplication::LEARNING_GRADUATED;
                    @endphp
                    <tr class="align-top">
                        <td>
                            <div class="flex items-center gap-3">
                                <x-user-avatar
                                    :user="$trainee->user"
                                    :name="trim($trainee->first_name.' '.$trainee->last_name)"
                                    class="grid h-10 w-10 place-items-center rounded-full bg-purple-100 text-xs font-black text-purple-800"
                                />
                                <div class="min-w-0">
                                    <p class="font-bold text-stone-950">{{ $trainee->last_name }}, {{ $trainee->first_name }}</p>
                                    <p class="truncate text-xs text-stone-500">{{ $trainee->email }}</p>
                                    <x-graduate-batch-badge :application="$trainee" class="mt-1.5" />
                                    <p class="mt-1 text-[11px] text-stone-400">Tel: {{ $trainee->contact_number }}</p>
                                </div>
                            </div>
                        </td>
                        <td>
                            <p class="font-bold text-stone-900">{{ $trainee->batch ? $trainee->batch->name.' '.$trainee->batch->year : 'Unassigned' }}</p>
                            <p class="mt-1 text-xs text-stone-600">{{ $trainee->schedule_preference }} · {{ $trainee->batch?->scheduleLabelFor($trainee->schedule_preference) ?? 'Schedule pending' }}</p>
                        </td>
                        <td>
                            <span class="font-bold text-emerald-700">{{ $trainee->moduleProgress->where('status', 'completed')->count() }} complete</span>
                            <p class="text-xs text-amber-700">{{ $trainee->moduleProgress->where('status', 'awaiting_evaluation')->count() }} awaiting evaluation</p>
                            <p class="text-xs text-stone-500">{{ $trainee->moduleProgress->whereIn('status', ['not_started', 'in_progress', 'needs_remediation'])->count() }} active or for remediation</p>
                        </td>
                        <td>
                            @if($isGraduated)
                                <span class="inline-flex items-center rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-800 ring-1 ring-emerald-200">Graduated</span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-amber-50 px-3 py-1 text-xs font-bold text-amber-800 ring-1 ring-amber-200">In progress</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="px-5 py-10 text-center text-stone-600">No approved trainees found.</td>
                    </tr>
                @endforelse
            </tbody>
            </table>
        </div>
    </div>
    {{ $trainees->links() }}
</div>
@endsection
