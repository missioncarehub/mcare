@extends('admin.layouts.app', ['title' => 'Statements of Account (SOA) | MCARE Admin'])

@section('content')
    @php
        $paymentBadgeClasses = [
            'onsite_pending' => 'bg-amber-50 text-amber-800 ring-amber-200',
            'online_pending' => 'bg-purple-50 text-purple-800 ring-purple-200',
            'partially_paid' => 'bg-sky-50 text-sky-800 ring-sky-200',
            'paid' => 'bg-emerald-50 text-emerald-800 ring-emerald-200',
            'expired' => 'bg-red-50 text-red-800 ring-red-200',
        ];
        $activeFilterCount = collect([
            $filters['program_id'] ?? null,
            $filters['batch_id'] ?? null,
            $filters['status'] ?? null,
            trim((string) ($filters['search'] ?? '')) !== '' ? $filters['search'] : null,
        ])->filter()->count();
    @endphp

    <x-dashboard-toasts />

    <section class="space-y-4 sm:space-y-6">
        <!-- Native MCARE Payments Sub-Navigation (Sidebar tab stays "Payments") -->
        <nav class="grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 border-b border-slate-200 pb-3" aria-label="Payment views">
            <a href="{{ route('admin.payment-schedules.index', array_filter(['program_id' => $filters['program_id'] ?? null, 'batch_id' => $filters['batch_id'] ?? null])) }}"
               class="inline-flex min-h-[44px] items-center justify-center gap-1.5 sm:gap-2 rounded-xl border border-slate-200 bg-white px-2.5 sm:px-4 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50 transition text-center">
                <x-dashboard-icon name="credit-card" class="h-4 w-4 shrink-0 text-slate-500" />
                <span class="hidden sm:inline">Payment Schedules &amp; Ledger</span>
                <span class="sm:hidden truncate">Payment Ledger</span>
            </a>
            <a href="{{ route('admin.payment-schedules.soa.index', array_filter(['program_id' => $filters['program_id'] ?? null, 'batch_id' => $filters['batch_id'] ?? null])) }}"
               aria-current="page"
               class="inline-flex min-h-[44px] items-center justify-center gap-1.5 sm:gap-2 rounded-xl bg-purple-700 px-2.5 sm:px-4 py-2 text-xs font-bold text-white shadow-xs transition text-center">
                <x-dashboard-icon name="file-text" class="h-4 w-4 shrink-0" />
                <span class="hidden sm:inline">Statements of Account (SOA)</span>
                <span class="sm:hidden truncate">SOA</span>
                <span class="rounded-full bg-white/20 px-1.5 sm:px-2 py-0.5 text-[11px] font-extrabold shrink-0">{{ $totalSoaCount }}</span>
            </a>
        </nav>

        <header class="flex flex-col gap-3 sm:gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div class="space-y-1">
                <h1 class="text-xl font-black text-slate-900 sm:text-3xl">Statements of Account</h1>
                <p class="text-xs sm:text-sm text-slate-600">Preview official account ledgers, update tuition/OWWA particulars, and download certified PDF statements.</p>
            </div>
            <div class="flex flex-col gap-2.5 sm:flex-row sm:flex-wrap sm:items-center">
                <!-- Toggle Sliders: Show Trainee ID & Show Signatories -->
                <div class="grid grid-cols-2 sm:flex sm:flex-wrap items-center gap-2 sm:gap-3 rounded-xl border border-slate-200 bg-white px-3 py-2 shadow-xs">
                    <label class="inline-flex min-h-[38px] items-center justify-between sm:justify-start gap-2 cursor-pointer text-xs font-semibold text-slate-700">
                        <span class="leading-tight">Show Trainee ID</span>
                        <span class="relative inline-flex shrink-0 items-center">
                            <input
                                type="checkbox"
                                role="switch"
                                id="soa-toggle-trainee-id"
                                data-soa-setting-toggle="soa_show_trainee_id"
                                data-settings-url="{{ route('admin.payment-schedules.soa.settings') }}"
                                @checked($soaShowTraineeId)
                                class="peer sr-only"
                            >
                            <span data-soa-switch-track class="h-5 w-9 rounded-full bg-slate-300 peer-checked:bg-purple-700 peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500 peer-focus-visible:ring-offset-1 transition-colors after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:shadow-xs after:transition-transform peer-checked:after:translate-x-4"></span>
                        </span>
                    </label>
                    <span class="hidden sm:inline-block h-4 w-px bg-slate-200" aria-hidden="true"></span>
                    <label class="inline-flex min-h-[38px] items-center justify-between sm:justify-start gap-2 cursor-pointer text-xs font-semibold text-slate-700 border-l border-slate-200 pl-2.5 sm:border-0 sm:pl-0">
                        <span class="leading-tight">Show Signatories</span>
                        <span class="relative inline-flex shrink-0 items-center">
                            <input
                                type="checkbox"
                                role="switch"
                                id="soa-toggle-signatories"
                                data-soa-setting-toggle="soa_show_signatories"
                                data-settings-url="{{ route('admin.payment-schedules.soa.settings') }}"
                                @checked($soaShowSignatories)
                                class="peer sr-only"
                            >
                            <span data-soa-switch-track class="h-5 w-9 rounded-full bg-slate-300 peer-checked:bg-purple-700 peer-focus-visible:ring-2 peer-focus-visible:ring-purple-500 peer-focus-visible:ring-offset-1 transition-colors after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:h-4 after:w-4 after:rounded-full after:bg-white after:shadow-xs after:transition-transform peer-checked:after:translate-x-4"></span>
                        </span>
                    </label>
                </div>

                @if (auth()->user()?->is_super_admin || auth()->user()?->can('official-documents.manage'))
                    <a href="{{ route('admin.document-studio.index', array_filter(['program_id' => $filters['program_id'] ?? null])) }}" class="secondary-action w-full sm:w-auto justify-center text-xs">
                        <x-dashboard-icon name="pencil" class="h-4 w-4 text-purple-700" />
                        <span>Customize SOA Design</span>
                    </a>
                @endif

                @if ($activeApplication)
                    <a href="{{ route('admin.payment-schedules.soa', $activeApplication) }}" target="_blank" rel="noopener noreferrer" class="hidden md:inline-flex primary-action bg-emerald-700 hover:bg-emerald-800 ring-emerald-300 text-xs">
                        <x-dashboard-icon name="download" class="h-4 w-4" />
                        <span>Download Active SOA</span>
                    </a>
                @endif
            </div>
        </header>

        <!-- Native MCARE Quick Trainee Selector & Collapsible Mobile Filters -->
        <div class="dashboard-panel space-y-3 sm:space-y-4">
            <!-- Quick Select Trainee (always immediately accessible on phone) -->
            <div>
                <label for="quick-trainee-select" class="mb-1.5 block text-xs font-bold uppercase text-slate-500">
                    Quick Select Trainee
                </label>
                <select id="quick-trainee-select" class="form-field font-medium text-sm" onchange="if(this.value) window.location.href=this.value;">
                    <option value="">-- Choose a trainee ({{ $allDropdownEnrollees->count() }} available) --</option>
                    @foreach ($allDropdownEnrollees as $dropdownApp)
                        @php
                            $idBadge = ($soaShowTraineeId && $dropdownApp->trainee_id_number)
                                ? $dropdownApp->trainee_id_number
                                : $dropdownApp->enrollment_number;
                            $batchName = $dropdownApp->batch ? $dropdownApp->batch->name.' '.$dropdownApp->batch->year : 'Unassigned';
                            $isSelected = $activeApplication && $activeApplication->id === $dropdownApp->id;
                            $optionParams = array_filter([
                                'program_id' => $filters['program_id'] ?? null,
                                'batch_id' => $filters['batch_id'] ?? null,
                                'status' => $filters['status'] ?? null,
                                'search' => $filters['search'] ?? null,
                                'application_id' => $dropdownApp->id,
                            ]);
                        @endphp
                        <option value="{{ route('admin.payment-schedules.soa.index', $optionParams) }}" @selected($isSelected)>
                            [{{ $idBadge }}] {{ $dropdownApp->last_name }}, {{ $dropdownApp->first_name }} · {{ $batchName }}
                        </option>
                    @endforeach
                </select>
            </div>

            <!-- Mobile Collapsible Filters (<md) / Always Visible Grid (md+) -->
            <details class="group border-t border-slate-100 pt-3 md:hidden" @if($activeFilterCount > 0) open @endif>
                <summary class="flex min-h-[40px] cursor-pointer list-none items-center justify-between gap-2 text-xs font-bold uppercase tracking-wide text-slate-600 select-none">
                    <span class="inline-flex items-center gap-2">
                        <x-dashboard-icon name="sliders" class="h-4 w-4 text-purple-700" />
                        <span>Search &amp; Filter Trainees</span>
                        @if ($activeFilterCount > 0)
                            <span class="rounded bg-purple-100 px-1.5 py-0.5 text-[10px] font-extrabold text-purple-800">{{ $activeFilterCount }} active</span>
                        @endif
                    </span>
                    <x-dashboard-icon name="chevron-down" class="h-4 w-4 text-slate-400 transition group-open:rotate-180" />
                </summary>
                <form method="GET" action="{{ route('admin.payment-schedules.soa.index') }}" data-auto-filter class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="soa-search-mobile" class="mb-1 block text-xs font-bold uppercase text-slate-500">Search</label>
                        <input id="soa-search-mobile" name="search" value="{{ $filters['search'] ?? '' }}" class="form-field text-sm" placeholder="Name, Enrollment #, OR #, Invoice #">
                    </div>
                    <div>
                        <label for="soa-program-mobile" class="mb-1 block text-xs font-bold uppercase text-slate-500">Program</label>
                        <select id="soa-program-mobile" name="program_id" class="form-field text-sm">
                            <option value="">All programs</option>
                            @foreach ($programs as $program)
                                <option value="{{ $program->id }}" @selected((int) ($filters['program_id'] ?? 0) === $program->id)>{{ $program->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="soa-batch-mobile" class="mb-1 block text-xs font-bold uppercase text-slate-500">Batch</label>
                        <select id="soa-batch-mobile" name="batch_id" class="form-field text-sm">
                            <option value="">All batches</option>
                            @foreach ($batches as $batch)
                                <option value="{{ $batch->id }}" @selected((int) ($filters['batch_id'] ?? 0) === $batch->id)>{{ $batch->name }} {{ $batch->year }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="soa-status-mobile" class="mb-1 block text-xs font-bold uppercase text-slate-500">Payment Status</label>
                        <select id="soa-status-mobile" name="status" class="form-field text-sm">
                            <option value="">All statuses</option>
                            @foreach ($paymentStatuses as $value => $label)
                                @if ($value !== 'not_selected')
                                    <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                                @endif
                            @endforeach
                        </select>
                    </div>
                    <div class="flex items-center gap-2 sm:col-span-2">
                        <button type="submit" class="primary-action flex-1 justify-center text-xs">Apply Filters</button>
                        @if ($activeFilterCount > 0)
                            <a href="{{ route('admin.payment-schedules.soa.index') }}" class="secondary-action justify-center text-xs">Reset</a>
                        @endif
                    </div>
                </form>
            </details>

            <form method="GET" action="{{ route('admin.payment-schedules.soa.index') }}" data-auto-filter class="hidden md:grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12 items-end border-t border-slate-100 pt-3">
                <div class="lg:col-span-3">
                    <label for="soa-program" class="mb-1.5 block text-xs font-bold uppercase text-slate-500">Program</label>
                    <select id="soa-program" name="program_id" class="form-field text-sm">
                        <option value="">All programs</option>
                        @foreach ($programs as $program)
                            <option value="{{ $program->id }}" @selected((int) ($filters['program_id'] ?? 0) === $program->id)>{{ $program->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="lg:col-span-3">
                    <label for="soa-batch" class="mb-1.5 block text-xs font-bold uppercase text-slate-500">Batch</label>
                    <select id="soa-batch" name="batch_id" class="form-field text-sm">
                        <option value="">All batches</option>
                        @foreach ($batches as $batch)
                            <option value="{{ $batch->id }}" @selected((int) ($filters['batch_id'] ?? 0) === $batch->id)>{{ $batch->name }} {{ $batch->year }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="lg:col-span-2">
                    <label for="soa-status" class="mb-1.5 block text-xs font-bold uppercase text-slate-500">Payment Status</label>
                    <select id="soa-status" name="status" class="form-field text-sm">
                        <option value="">All statuses</option>
                        @foreach ($paymentStatuses as $value => $label)
                            @if ($value !== 'not_selected')
                                <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                            @endif
                        @endforeach
                    </select>
                </div>
                <div class="lg:col-span-4">
                    <label for="soa-search" class="mb-1.5 block text-xs font-bold uppercase text-slate-500">Search</label>
                    <div class="flex gap-2">
                        <input id="soa-search" name="search" value="{{ $filters['search'] ?? '' }}" class="form-field text-sm flex-1" placeholder="Name, Enrollment #, OR #, Invoice #, or email">
                        <button type="submit" class="primary-action shrink-0 px-3.5 text-xs">Filter</button>
                    </div>
                </div>
            </form>
        </div>

        <!-- Split View: On Phone (<md), Selected Trainee Summary & Preview SOA appear FIRST (order-1); Directory below (order-2). On Tablet/Laptop (md+), Directory Left (4 cols) & Live Preview Right (8 cols). -->
        <div class="grid grid-cols-1 gap-5 md:gap-6 md:grid-cols-12 items-start">
            <!-- Trainee Directory Column -->
            <div class="order-2 md:order-1 md:col-span-5 lg:col-span-4 space-y-3">
                <div class="flex items-center justify-between px-1">
                    <h2 class="text-xs font-bold uppercase tracking-wider text-slate-500">Enrolled Trainees ({{ $enrollees->total() }})</h2>
                    <span class="text-[11px] text-slate-400">Tap to switch</span>
                </div>

                <div class="space-y-2.5 max-h-[52vh] md:max-h-[75vh] overflow-y-auto pr-1">
                    @forelse ($enrollees as $enrollee)
                        @php
                            $isActive = $activeApplication && $activeApplication->id === $enrollee->id;
                            $enrolleeBalance = $enrollee->remainingBalance();
                            $enrolleePaid = (float) $enrollee->total_paid_amount;
                        @endphp
                        <a href="{{ route('admin.payment-schedules.soa.index', array_merge(request()->query(), ['application_id' => $enrollee->id])) }}"
                           data-dir-app-id="{{ $enrollee->id }}"
                           class="block rounded-xl border p-3.5 transition {{ $isActive ? 'border-purple-500 bg-purple-50/70 ring-2 ring-purple-300 shadow-sm' : 'border-slate-200 bg-white hover:border-purple-200 hover:bg-slate-50/60' }}">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="font-bold text-sm text-slate-900 truncate">{{ $enrollee->last_name }}, {{ $enrollee->first_name }}</p>
                                    <p class="text-xs text-slate-500 mt-0.5 truncate">{{ $enrollee->email }}</p>
                                </div>
                                <span class="shrink-0 rounded-md px-2 py-0.5 text-[10px] font-bold ring-1 ring-inset {{ $paymentBadgeClasses[$enrollee->payment_status] ?? 'bg-slate-100 text-slate-700 ring-slate-200' }}">
                                    {{ $enrollee->paymentStatusLabel() }}
                                </span>
                            </div>

                            <div class="mt-2 flex flex-wrap items-center gap-1.5 text-[11px]">
                                <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono font-semibold text-slate-700">{{ $enrollee->enrollment_number }}</span>
                                <span class="trainee-id-badge rounded bg-purple-100 px-1.5 py-0.5 font-mono font-bold text-purple-900" data-trainee-id-visible @if (! $soaShowTraineeId || ! $enrollee->trainee_id_number) hidden @endif>
                                    ID: {{ $enrollee->trainee_id_number }}
                                </span>
                                <span class="text-slate-400">·</span>
                                <span class="text-slate-600 truncate">{{ $enrollee->batch ? $enrollee->batch->name.' '.$enrollee->batch->year : 'Unassigned' }}</span>
                            </div>

                            <div class="mt-2 flex items-center justify-between border-t border-slate-100 pt-2 text-xs">
                                <span class="text-slate-500">Paid: <strong class="text-emerald-700 trainee-paid-val">₱{{ number_format($enrolleePaid, 2) }}</strong></span>
                                <span class="text-slate-500">Bal: <strong class="{{ $enrolleeBalance <= 0 ? 'text-emerald-700' : 'text-amber-700' }} trainee-bal-val">₱{{ number_format($enrolleeBalance, 2) }}</strong></span>
                            </div>
                        </a>
                    @empty
                        <div class="rounded-xl border border-dashed border-slate-200 bg-white p-8 text-center text-sm text-slate-500">
                            No trainees found matching your filter criteria.
                        </div>
                    @endforelse
                </div>

                @if ($enrollees->hasPages())
                    <div class="pt-2">{{ $enrollees->links() }}</div>
                @endif
            </div>

            <!-- SOA Preview Column (FIRST on phone so selected trainee summary & Preview SOA are immediately visible) -->
            <div class="order-1 md:order-2 md:col-span-7 lg:col-span-8 space-y-4">
                @if ($activeApplication)
                    @php
                        $traineeFullName = trim(($activeApplication->first_name ?? '').' '.($activeApplication->middle_name ? $activeApplication->middle_name.' ' : '').($activeApplication->last_name ?? ''));
                        $totalFee = (float) ($activeApplication->total_program_fee ?? 22000.00);
                        $owwaDeduction = (float) ($activeApplication->owwa_deduction ?? 0.00);
                        $netDue = $activeApplication->netAmountDue();
                        $totalPaid = (float) ($activeApplication->total_paid_amount ?? 0.00);
                        $balance = $activeApplication->remainingBalance();
                        $verifiedTransactions = $activeApplication->paymentTransactions->where('status', 'verified');
                        $soaPreviewUrl = route('admin.payment-schedules.soa.preview', $activeApplication);
                        $soaDownloadUrl = route('admin.payment-schedules.soa', $activeApplication);
                    @endphp

                    <!-- Top Action Bar for Selected Enrollee -->
                    <div class="flex flex-col gap-3 md:flex-row md:flex-wrap md:items-center md:justify-between rounded-xl border border-purple-200 bg-purple-50/50 p-3.5 sm:p-4">
                        <div class="min-w-0">
                            <p class="text-[10.5px] font-bold uppercase tracking-wider text-purple-700 md:hidden">Selected Enrollee</p>
                            <h2 class="text-base font-bold text-purple-950 truncate">{{ $traineeFullName }}</h2>
                            <p class="text-xs text-purple-800 mt-0.5 break-words">
                                Enrollment #: <strong class="font-mono">{{ $activeApplication->enrollment_number }}</strong>
                                <span id="soa-header-trainee-id-wrap" data-trainee-id-visible @if (! $soaShowTraineeId || ! $activeApplication->trainee_id_number) hidden @endif>
                                    · Trainee ID: <strong class="font-mono" id="soa-header-trainee-id">{{ $activeApplication->trainee_id_number }}</strong>
                                </span>
                            </p>
                        </div>
                        <div class="grid grid-cols-2 gap-2 md:flex md:flex-wrap md:items-center">
                            <button
                                type="button"
                                id="btn-open-admin-soa-mobile"
                                class="col-span-2 md:hidden primary-action bg-purple-700 hover:bg-purple-800 text-xs py-2.5 justify-center inline-flex items-center gap-1.5"
                                aria-haspopup="dialog"
                                aria-controls="admin-soa-mobile-modal"
                            >
                                <x-dashboard-icon name="eye" class="h-4 w-4" />
                                <span>Preview Statement of Account (PDF)</span>
                            </button>

                            <button
                                type="button"
                                class="inline-flex min-h-[42px] items-center justify-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50 transition"
                                data-edit-particulars
                                data-app-id="{{ $activeApplication->id }}"
                                data-app-name="{{ $activeApplication->last_name }}, {{ $activeApplication->first_name }}"
                                data-app-trainee-id="{{ $activeApplication->trainee_id_number ?? '' }}"
                                data-app-fee="{{ $totalFee }}"
                                data-app-owwa="{{ $owwaDeduction }}"
                                data-app-paid="{{ $totalPaid }}"
                                data-action-url="{{ route('admin.payment-schedules.particulars.update', $activeApplication) }}"
                            >
                                <x-dashboard-icon name="pencil" class="h-3.5 w-3.5 shrink-0 text-slate-500" />
                                <span>Edit Particulars</span>
                            </button>

                            <a href="{{ $soaDownloadUrl }}" target="_blank" rel="noopener noreferrer" class="primary-action bg-emerald-700 hover:bg-emerald-800 ring-emerald-300 text-xs py-2 justify-center min-h-[42px]">
                                <x-dashboard-icon name="download" class="h-3.5 w-3.5 shrink-0" />
                                <span>Download PDF</span>
                            </a>

                            <a href="{{ $soaPreviewUrl }}" target="_blank" rel="noopener noreferrer" class="col-span-2 md:col-span-1 secondary-action text-xs py-2 justify-center min-h-[42px]">
                                <x-dashboard-icon name="arrow-up-right-from-square" class="h-3.5 w-3.5 shrink-0" />
                                <span>Open PDF in New Tab</span>
                            </a>
                        </div>
                    </div>

                    <!-- Phone-First Summary & Verified Transactions (Click "Preview SOA" above to open PDF modal on phone) -->
                    <div class="md:hidden rounded-2xl border border-slate-200 bg-white p-4 shadow-xs space-y-4">
                        <div class="grid grid-cols-2 gap-3 text-xs">
                            <div class="rounded-lg bg-slate-50 p-3">
                                <p class="text-slate-500">Program Fee</p>
                                <p class="mt-1 font-bold text-slate-900">₱{{ number_format($totalFee, 2) }}</p>
                            </div>
                            <div class="rounded-lg bg-emerald-50 p-3">
                                <p class="text-emerald-700">Paid to Date</p>
                                <p class="mt-1 font-bold text-emerald-900">₱{{ number_format($totalPaid, 2) }}</p>
                            </div>
                            @if ($owwaDeduction > 0)
                                <div class="rounded-lg bg-sky-50 p-3">
                                    <p class="text-sky-700">Less OWWA</p>
                                    <p class="mt-1 font-bold text-sky-900">-₱{{ number_format($owwaDeduction, 2) }}</p>
                                </div>
                            @endif
                            <div class="rounded-lg {{ $balance <= 0 ? 'bg-emerald-50' : 'bg-amber-50' }} p-3">
                                <p class="{{ $balance <= 0 ? 'text-emerald-700' : 'text-amber-800' }}">Remaining Balance</p>
                                <p class="mt-1 font-bold {{ $balance <= 0 ? 'text-emerald-900' : 'text-amber-950' }}">₱{{ number_format($balance, 2) }}</p>
                            </div>
                        </div>

                        <div class="space-y-2">
                            <h3 class="text-xs font-bold uppercase tracking-wide text-slate-500">Verified Transactions ({{ $verifiedTransactions->count() }})</h3>
                            @forelse ($verifiedTransactions as $tx)
                                <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-2.5 text-xs flex items-center justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="font-mono font-bold text-slate-900 truncate">
                                            {{ $tx->or_number ? 'OR# '.$tx->or_number : ($tx->reference_number ?: 'Verified') }}
                                            @if ($tx->physical_invoice_number)
                                                · Inv# {{ $tx->physical_invoice_number }}
                                            @endif
                                        </p>
                                        <p class="text-[11px] text-slate-500">{{ $tx->paid_at?->format('M d, Y') ?? $tx->created_at->format('M d, Y') }}</p>
                                    </div>
                                    <strong class="shrink-0 text-emerald-700">₱{{ number_format((float) $tx->amount, 2) }}</strong>
                                </div>
                            @empty
                                <p class="text-xs text-slate-500">No verified transactions recorded yet.</p>
                            @endforelse
                        </div>
                    </div>

                    <!-- Laptop & Tablet Automatic Live SOA Preview (auto-loads at >= 768px) -->
                    <div class="hidden md:flex rounded-2xl border border-slate-200 bg-white p-2 shadow-sm overflow-hidden flex-col">
                        <div class="flex items-center justify-between px-3 py-2 border-b border-slate-100 bg-slate-50 text-xs text-slate-600 font-semibold rounded-t-xl">
                            <div class="flex items-center gap-2">
                                <x-dashboard-icon name="file-text" class="h-4 w-4 text-purple-700" />
                                <span>Live Statement of Account Preview — {{ $activeApplication->enrollment_number }}</span>
                            </div>
                            <span class="rounded bg-emerald-50 px-2 py-0.5 text-[11px] font-bold text-emerald-800 ring-1 ring-inset ring-emerald-200">Auto-Synced PDF</span>
                        </div>
                        <div class="h-[820px] flex flex-col">
                            <x-soa-preview
                                id="admin-soa-desktop-viewer"
                                :url="$soaPreviewUrl"
                                auto-media="(min-width: 768px)"
                                :lazy="false"
                                :revision="$soaRevision ?? ''"
                                class="rounded-t-none"
                            />
                        </div>
                    </div>

                    <!-- Phone Click-to-Preview SOA Modal -->
                    <dialog id="admin-soa-mobile-modal" closedby="any" aria-labelledby="admin-soa-mobile-title" class="fixed inset-0 z-50 m-auto h-[94dvh] max-h-[94dvh] w-[calc(100vw-1rem)] max-w-3xl overflow-hidden rounded-2xl border border-slate-200 bg-white p-0 shadow-2xl backdrop:bg-slate-950/60 open:flex open:flex-col">
                        <div class="flex items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-3.5 py-2.5 sm:px-4 sm:py-3">
                            <div class="min-w-0">
                                <h3 id="admin-soa-mobile-title" class="text-sm font-bold text-slate-900 truncate">Statement of Account</h3>
                                <p class="text-[11px] text-slate-500 truncate">{{ $traineeFullName }} · {{ $activeApplication->enrollment_number }}</p>
                            </div>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <a href="{{ $soaDownloadUrl }}" target="_blank" rel="noopener noreferrer" class="primary-action bg-emerald-700 hover:bg-emerald-800 text-xs py-1.5 px-2.5 min-h-[40px]">
                                    <x-dashboard-icon name="download" class="h-3.5 w-3.5" />
                                    <span class="hidden xs:inline">PDF</span>
                                </a>
                                <button type="button" data-close-admin-soa-mobile class="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-100" aria-label="Close SOA preview">
                                    <x-dashboard-icon name="xmark" class="h-4 w-4" />
                                </button>
                            </div>
                        </div>
                        <div class="flex min-h-0 flex-1 flex-col p-1.5 sm:p-2.5">
                            <x-soa-preview
                                id="admin-soa-mobile-viewer"
                                :url="$soaPreviewUrl"
                                :lazy="true"
                                :revision="$soaRevision ?? ''"
                            />
                        </div>
                    </dialog>
                @else
                    <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-12 text-center space-y-3">
                        <x-dashboard-icon name="file-text" class="h-12 w-12 mx-auto text-slate-300" />
                        <h3 class="text-base font-bold text-slate-700">No Trainee Selected</h3>
                        <p class="text-sm text-slate-500 max-w-md mx-auto">
                            Choose a trainee from the list on the left or use the quick dropdown picker above to preview and download their Statement of Account.
                        </p>
                    </div>
                @endif
            </div>
        </div>

        <!-- Edit Particulars & OWWA Modal -->
        <dialog id="edit-particulars-dialog" closedby="any" class="dashboard-dialog fixed inset-0 m-auto max-w-xl w-[min(94vw,36rem)] max-h-[92dvh] overflow-y-auto p-0 rounded-2xl border border-slate-200 bg-white text-slate-900 shadow-2xl backdrop:bg-slate-950/45" aria-labelledby="particulars-dialog-title">
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 p-4 sm:p-6">
                <div class="min-w-0">
                    <h2 id="particulars-dialog-title" class="font-display text-lg sm:text-xl font-bold text-slate-950">Edit Account Particulars</h2>
                    <p class="mt-0.5 text-xs text-slate-500">Update tuition fee and OWWA scholarship deduction; the SOA preview refreshes automatically.</p>
                </div>
                <button type="button" data-particulars-close class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-slate-500 hover:bg-slate-50 hover:text-slate-900" aria-label="Close dialog">
                    <x-dashboard-icon name="xmark" class="h-4 w-4" />
                </button>
            </div>

            <form id="edit-particulars-form" method="POST" action="#" class="p-4 sm:p-6 space-y-4 sm:space-y-5">
                @csrf
                @method('PATCH')

                <div class="rounded-xl border border-purple-200 bg-purple-50/70 p-3.5 text-xs text-purple-950">
                    <p class="font-bold text-sm" id="particulars-enrollee-name">Enrollee Name</p>
                    <p class="mt-1 text-slate-600" id="particulars-enrollee-paid">Payments credited to date: ₱0.00</p>
                </div>

                <!-- Optional Trainee ID Section (shown only when Show Trainee ID slider is ON) -->
                <div id="particulars-trainee-id-section" data-trainee-id-visible @if (! $soaShowTraineeId) hidden @endif class="space-y-2 rounded-xl border border-slate-200 bg-slate-50/50 p-4">
                    <label for="particulars-trainee-id" class="text-xs font-bold uppercase text-slate-700 block">Trainee ID Number</label>
                    <input id="particulars-trainee-id" name="trainee_id_number" type="text" maxlength="50" class="form-field font-mono text-sm uppercase" placeholder="e.g. 2026-0602-052" @disabled(! $soaShowTraineeId)>
                    <p class="text-[11px] text-slate-500">Optional institutional ID printed when "Show Trainee ID" is enabled.</p>
                </div>

                <!-- Financial Particulars -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="particulars-total-fee" class="mb-1 block text-xs font-bold uppercase text-slate-700">Total Tuition Fee (₱)</label>
                        <input id="particulars-total-fee" name="total_program_fee" type="number" step="0.01" min="0" max="500000" class="form-field font-semibold text-sm" required>
                    </div>
                    <div>
                        <label for="particulars-owwa-deduction" class="mb-1 block text-xs font-bold uppercase text-slate-700">Less OWWA Subsidy (₱)</label>
                        <input id="particulars-owwa-deduction" name="owwa_deduction" type="number" step="0.01" min="0" max="500000" class="form-field font-semibold text-sm" placeholder="0.00">
                    </div>
                </div>

                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs space-y-1">
                    <div class="flex justify-between text-slate-600">
                        <span>Net Amount Due:</span>
                        <strong class="font-bold text-slate-900" id="particulars-calc-net">₱0.00</strong>
                    </div>
                    <div class="flex justify-between text-slate-600">
                        <span>Estimated Remaining Balance:</span>
                        <strong class="font-bold text-purple-900" id="particulars-calc-balance">₱0.00</strong>
                    </div>
                </div>

                <div class="flex flex-col-reverse gap-2.5 border-t border-slate-200 pt-4 sm:flex-row sm:items-center sm:justify-end sm:gap-3">
                    <button type="button" data-particulars-close class="secondary-action w-full justify-center sm:w-auto">Cancel</button>
                    <button type="submit" class="primary-action w-full justify-center sm:w-auto">Save Changes</button>
                </div>
            </form>
        </dialog>
    </section>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

            const refreshSoaViewers = (nextRevision = null) => {
                const revision = typeof nextRevision === 'string' && nextRevision !== ''
                    ? nextRevision
                    : `rev-${Date.now()}`;
                document.querySelectorAll('#admin-soa-desktop-viewer, #admin-soa-mobile-viewer').forEach((viewer) => {
                    viewer.dispatchEvent(new CustomEvent('pdf-viewer:refresh', { detail: { revision } }));
                });
            };

            // Toggle sliders: Show Trainee ID & Show Signatories
            document.querySelectorAll('[data-soa-setting-toggle]').forEach((toggle) => {
                toggle.addEventListener('change', async () => {
                    const key = toggle.dataset.soaSettingToggle;
                    const url = toggle.dataset.settingsUrl;
                    const nextValue = Boolean(toggle.checked);
                    toggle.disabled = true;

                    try {
                        const response = await fetch(url, {
                            method: 'PATCH',
                            credentials: 'same-origin',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': csrfToken,
                            },
                            body: JSON.stringify({ [key]: nextValue }),
                        });
                        const data = await response.json();
                        if (!response.ok || !data.success) {
                            throw new Error(data.message || 'Could not save SOA display setting.');
                        }

                        if (key === 'soa_show_trainee_id') {
                            const idInput = document.getElementById('particulars-trainee-id');
                            if (idInput) idInput.disabled = !data.soa_show_trainee_id;
                            document.querySelectorAll('[data-trainee-id-visible]').forEach((el) => {
                                if (el.id === 'particulars-trainee-id-section') {
                                    el.hidden = !data.soa_show_trainee_id;
                                } else if (el.textContent.trim().replace('ID:', '').trim() !== '') {
                                    el.hidden = !data.soa_show_trainee_id;
                                }
                            });
                        }

                        refreshSoaViewers(data.revision || null);
                        if (typeof window.dispatchToast === 'function') {
                            window.dispatchToast('success', data.message || 'SOA display setting saved.', 4000);
                        }
                    } catch (err) {
                        toggle.checked = !nextValue;
                        if (typeof window.dispatchToast === 'function') {
                            window.dispatchToast('error', err.message || 'Failed to save toggle.', 6000);
                        }
                    } finally {
                        toggle.disabled = false;
                    }
                });
            });

            // Mobile Click-to-Preview SOA modal
            const mobileModal = document.getElementById('admin-soa-mobile-modal');
            const mobileViewer = document.getElementById('admin-soa-mobile-viewer');
            document.getElementById('btn-open-admin-soa-mobile')?.addEventListener('click', () => {
                if (!mobileModal || typeof mobileModal.showModal !== 'function') return;
                mobileModal.showModal();
                mobileViewer?.dispatchEvent(new CustomEvent('pdf-viewer:open'));
            });
            document.querySelectorAll('[data-close-admin-soa-mobile]').forEach((btn) => {
                btn.addEventListener('click', () => mobileModal?.close());
            });

            // Edit Particulars Dialog
            const dialog = document.getElementById('edit-particulars-dialog');
            const form = document.getElementById('edit-particulars-form');
            const nameEl = document.getElementById('particulars-enrollee-name');
            const paidEl = document.getElementById('particulars-enrollee-paid');
            const traineeIdInput = document.getElementById('particulars-trainee-id');
            const feeInput = document.getElementById('particulars-total-fee');
            const owwaInput = document.getElementById('particulars-owwa-deduction');
            const calcNetEl = document.getElementById('particulars-calc-net');
            const calcBalEl = document.getElementById('particulars-calc-balance');
            let currentPaid = 0;

            const formatMoney = (value) => '₱' + Number(value || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const recalculate = () => {
                const fee = parseFloat(feeInput?.value || '0') || 0;
                const owwa = parseFloat(owwaInput?.value || '0') || 0;
                const net = Math.max(0, fee - owwa);
                const bal = Math.max(0, net - currentPaid);
                if (calcNetEl) calcNetEl.textContent = formatMoney(net);
                if (calcBalEl) calcBalEl.textContent = formatMoney(bal);
            };

            feeInput?.addEventListener('input', recalculate);
            owwaInput?.addEventListener('input', recalculate);

            document.querySelectorAll('[data-edit-particulars]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    if (!form || !dialog) return;
                    form.action = btn.dataset.actionUrl || '#';
                    form.dataset.activeAppId = btn.dataset.appId || '';
                    currentPaid = parseFloat(btn.dataset.appPaid || '0') || 0;
                    if (nameEl) nameEl.textContent = btn.dataset.appName || 'Enrollee';
                    if (paidEl) paidEl.textContent = `Payments credited to date: ${formatMoney(currentPaid)}`;
                    if (traineeIdInput) traineeIdInput.value = btn.dataset.appTraineeId || '';
                    if (feeInput) feeInput.value = parseFloat(btn.dataset.appFee || '22000') || 0;
                    if (owwaInput) owwaInput.value = parseFloat(btn.dataset.appOwwa || '0') || 0;
                    recalculate();
                    dialog.showModal();
                });
            });

            document.querySelectorAll('[data-particulars-close]').forEach((btn) => {
                btn.addEventListener('click', () => dialog?.close());
            });

            form?.addEventListener('submit', async (event) => {
                event.preventDefault();
                const submitBtn = form.querySelector('button[type="submit"]');
                const originalText = submitBtn?.textContent || 'Save Changes';
                if (submitBtn) {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Saving...';
                }
                try {
                    const response = await fetch(form.action, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: new FormData(form),
                    });
                    const data = await response.json();
                    if (!response.ok || !data.success) {
                        const errMsg = data.errors ? Object.values(data.errors).flat().join(' ') : (data.message || 'Failed to update particulars.');
                        throw new Error(errMsg);
                    }

                    dialog?.close();
                    const activeAppId = form.dataset.activeAppId;
                    if (data.remaining_balance !== undefined) {
                        const dirBal = document.querySelector(`[data-dir-app-id="${activeAppId}"] .trainee-bal-val`);
                        if (dirBal) {
                            const balVal = parseFloat(data.remaining_balance);
                            dirBal.textContent = formatMoney(balVal);
                            dirBal.className = `${balVal <= 0 ? 'text-emerald-700' : 'text-amber-700'} trainee-bal-val font-bold`;
                        }
                    }
                    const editBtn = document.querySelector(`[data-edit-particulars][data-app-id="${activeAppId}"]`);
                    if (editBtn) {
                        if (data.trainee_id_number !== undefined) editBtn.dataset.appTraineeId = data.trainee_id_number || '';
                        if (data.total_program_fee !== undefined) editBtn.dataset.appFee = data.total_program_fee;
                        if (data.owwa_deduction !== undefined) editBtn.dataset.appOwwa = data.owwa_deduction;
                    }
                    if (data.trainee_id_number) {
                        const headerIdEl = document.getElementById('soa-header-trainee-id');
                        if (headerIdEl) headerIdEl.textContent = data.trainee_id_number;
                    }
                    refreshSoaViewers(data.revision || null);
                    if (typeof window.dispatchToast === 'function') {
                        window.dispatchToast('success', data.message || 'SOA updated.', 5000);
                    }
                } catch (err) {
                    if (typeof window.dispatchToast === 'function') {
                        window.dispatchToast('error', err.message || 'Update failed.', 7000);
                    }
                } finally {
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.textContent = originalText;
                    }
                }
            });
        });
    </script>
@endsection
